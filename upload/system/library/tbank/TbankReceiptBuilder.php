<?php
/**
 * 54-FZ Online Fiscal Receipt Builder (FFD 1.05 & FFD 1.2) for T-Bank Acquiring API v2
 *
 * Features:
 * - Supports FFD 1.05 and FFD 1.2 (MeasurementUnit, Payments block)
 * - Supports modern Russian VAT rates including 2025/2026 USN rates:
 *   none, vat0, vat5, vat7, vat10, vat20, vat22, vat105, vat107, vat110, vat120, vat122
 * - Proportional discount & coupon distribution across cart items
 * - Exact kopek rounding reconciliation so sum(Items.Amount) === OrderTotalKopeks
 */

class TbankReceiptBuilder
{
    const ITEMS_LIMIT_MESSAGE = 'Т-Банк принимает не более 100 строк в одном чеке.';
    const MAX_ITEMS = 100;
    const CAPTURE_REVIEW_MESSAGE = 'Состав чека списания требует проверки. Сверьте сформированный документ в кассе с фактической продажей и при необходимости оформите исправление и зачёт через кассу.';
    const PARTIAL_REFUND_CLOSING_MESSAGE = 'После частичного возврата Т-Банк не принимает закрывающий чек через API. При передаче товара сверьте чеки и оформите зачёт оставшейся предоплаты через кассу.';

    private const DIRECT_TO_PREPAYMENT = [
        'vat5'  => 'vat105',
        'vat7'  => 'vat107',
        'vat10' => 'vat110',
        'vat20' => 'vat120',
        'vat22' => 'vat122',
    ];

    private const PREPAYMENT_TO_DIRECT = [
        'vat105' => 'vat5',
        'vat107' => 'vat7',
        'vat110' => 'vat10',
        'vat120' => 'vat20',
        'vat122' => 'vat22',
    ];

    private const ALLOWED_VATS = [
        'none', 'vat0', 'vat5', 'vat7', 'vat10', 'vat20', 'vat22',
        'vat105', 'vat107', 'vat110', 'vat120', 'vat122',
    ];

    /** @var array */
    private $config;

    public function __construct(array $config)
    {
        $this->config = array_merge([
            'ffd_version'           => '1.2',
            'taxation'              => 'usn_income',
            'vat_mode'              => 'single',
            'default_vat'           => 'vat105',
            'shipping_vat'          => 'vat105',
            'tax_class_map'         => [],
            'payment_method'        => 'full_prepayment',
            'payment_object'        => 'commodity',
            'measurement_unit'      => 'шт',
            'item_name_mode'        => 'name_options',
            'send_basket_items'     => true,
            'order_summary_name'    => 'Оплата заказа №{order_id}',
            'shipping_receipt_name' => '',
            'normalize_phone_e164'  => true,
            'email_company'         => '',
            'fallback_email'        => 'shop@example.ru',
        ], $config);
    }

    public static function isPrepaymentMethod(string $method): bool
    {
        return in_array($method, ['full_prepayment', 'prepayment', 'advance'], true);
    }

    /** Only fiscal fields are retained. The API request and customer contacts stay outside the snapshot. */
    public static function refundSnapshot(?array $receipt): string
    {
        if ($receipt === null) {
            return '';
        }
        $json = json_encode(array_intersect_key($receipt, array_flip(['FfdVersion', 'Taxation', 'Items'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Не удалось сохранить позиции чека для возврата.');
        }
        return $json;
    }

    /** Store only the fiscal lines required for settlement. NULL in the DB means the source is unknown. */
    public static function snapshotForClosing(?array $receipt, bool $partialPrepayment, ?array $markRules = null, array $markGtins = [], bool $gtinRequired = false): string
    {
        if (!self::containsPrepayment($receipt['Items'] ?? [])) {
            return '';
        }
        $snapshot = [
            'FfdVersion' => $receipt['FfdVersion'],
            'Taxation' => $receipt['Taxation'],
            'Items' => $receipt['Items'],
            'partial_prepayment' => $partialPrepayment,
        ];
        if ($markRules !== null) {
            $snapshot['marking_rules'] = $markRules;
            $snapshot['marking_gtins'] = $markGtins;
            $snapshot['marking_gtin_required'] = $gtinRequired;
        }
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Не удалось сохранить состав исходного чека.');
        }
        return $json;
    }

    private static function containsPrepayment(array $items): bool
    {
        foreach ($items as $item) {
            if (self::isPrepaymentMethod((string)($item['PaymentMethod'] ?? ''))) {
                return true;
            }
        }
        return false;
    }

    /** NULL means the original fiscal document is unavailable. Do not infer it from today's store settings. */
    public static function recordedPrepayment(array $tx): ?bool
    {
        $raw = $tx['fiscal_receipt_json'] ?? $tx['sale_refund_receipt'] ?? null;
        if ($raw === '') {
            return false;
        }
        $receipt = json_decode((string)$raw, true);
        if (empty($receipt['Items']) || !is_array($receipt['Items'])) {
            return null;
        }
        foreach ($receipt['Items'] as $item) {
            if (empty($item['PaymentMethod'])) {
                return null;
            }
        }
        return self::containsPrepayment($receipt['Items']);
    }

    public static function snapshotAfterConfirm(array $tx, ?array $receipt): ?string
    {
        if ($receipt === null) {
            return $tx['fiscal_receipt_json'] ?? null;
        }
        $init = json_decode((string)($tx['fiscal_receipt_json'] ?? ''), true);
        $partial = isset($init['partial_prepayment']) ? $init['partial_prepayment'] : in_array($tx['amount_mode'] ?? '', ['percent', 'fixed'], true);
        return self::snapshotForClosing($receipt, $partial, $init['marking_rules'] ?? null,
            $init['marking_gtins'] ?? [], !empty($init['marking_gtin_required']));
    }

    public static function closingSource(array $tx, string $terminal): array
    {
        if (!empty($tx['capture_receipt_review'])) {
            throw new \RuntimeException(self::CAPTURE_REVIEW_MESSAGE);
        }
        if (($tx['status'] ?? '') === 'PARTIAL_REFUNDED') {
            throw new \RuntimeException(self::PARTIAL_REFUND_CLOSING_MESSAGE);
        }
        if (($tx['status'] ?? '') !== 'CONFIRMED' || (int)($tx['refunded_amount'] ?? 0) > 0) {
            throw new \RuntimeException('Т-Банк принимает чек зачёта только по платежу в статусе CONFIRMED без возврата.');
        }
        if ($terminal === '' || !hash_equals((string)($tx['terminal_key'] ?? ''), $terminal)) {
            throw new \RuntimeException('Терминал в настройках магазина отличается от терминала платежа. Проверьте терминал исходного платежа.');
        }
        if (!empty($tx['reconcile_required']) || !empty($tx['admin_refunded_pending']) || !empty($tx['order_sync_progress']) || ($tx['amount_mode'] ?? '') === 'unverified_webhook') {
            throw new \RuntimeException('Сначала сверьте платёж с Т-Банком и завершите сверку заказа.');
        }
        if (($tx['fiscal_receipt_json'] ?? null) === '') {
            throw new \RuntimeException('При оплате не передавался чек с предоплатой или авансом.');
        }
        $source = json_decode((string)($tx['fiscal_receipt_json'] ?? ''), true);
        $confirmed = (int)($tx['confirmed_amount'] ?? 0);
        $amount = $confirmed > 0 ? $confirmed : (int)($tx['amount'] ?? 0);
        if (!is_array($source) || empty($source['Items']) || !is_array($source['Items'])
            || !self::containsPrepayment($source['Items']) || empty($source['Taxation'])
            || !in_array($source['FfdVersion'] ?? '', ['1.05', '1.2'], true)
            || $amount <= 0 || $amount > (int)($tx['amount'] ?? 0)
            || empty(self::validateReceiptTotals($source, $amount)['valid'])) {
            throw new \RuntimeException('Состав исходного чека на подтверждённую сумму неизвестен. Сверьте чек в личном кабинете кассы и при необходимости оформите зачёт через кассу.');
        }
        if (!empty($source['partial_prepayment'])) {
            throw new \RuntimeException('Получена только часть стоимости заказа. При вручении оформите в кассе полный расчёт с фактической стоимостью товаров, зачётом аванса и доплатой покупателя.');
        }
        return $source;
    }

    /** Use the fiscal details actually sent at Init/Confirm, even if the order or store settings changed. */
    public function buildClosingFromSource(array $source, array $orderInfo, int $amount, ?string $deliveryDate = null): array
    {
        $items = $source['Items'];
        foreach ($items as &$item) {
            $item['PaymentMethod'] = 'full_payment';
            $item['Tax'] = self::normalizeCurrentVat($item['Tax'], 'full_payment', $deliveryDate);
        }
        unset($item);
        $receipt = $this->receiptWithContacts($source['FfdVersion'], $source['Taxation'], $items, $orderInfo);
        $receipt['Payments'] = ['Electronic' => 0, 'AdvancePayment' => $amount];
        $check = self::validateReceiptTotals($receipt, $amount);
        if (!$check['valid']) {
            throw new \RuntimeException($check['error']);
        }
        return $receipt;
    }

    /** Retain the exact Init document even when the seller edited the order or the tax settings later. */
    public function fullCaptureReceipt(array $source, array $order, int $amount): array
    {
        if (!isset($source['FfdVersion'], $source['Taxation'], $source['Items']) ||
            !self::validateReceiptTotals($source, $amount)['valid']) {
            throw new \RuntimeException('Не удалось проверить сохранённый состав исходного чека.');
        }
        $receipt = $this->receiptWithContacts($source['FfdVersion'], $source['Taxation'], $source['Items'], $order);
        if ($source['FfdVersion'] === '1.2') {
            $receipt['Payments'] = ['Electronic' => $amount];
        }
        return $receipt;
    }

    /**
     * Match the original order rows to the receipt sent to the bank. Adjacent fiscal lines may
     * represent one order line split across two unit prices to allocate the final kopek.
     */
    public function buildCapturedReceipt(array $order, array $original, array $selected, ?array $source,
        array $marking = [], bool $closing = false, ?string $deliveryDate = null): array
    {
        $qtyMap = array_column($selected['items'], 'quantity', 'order_product_id');
        if ($source === null) {
            $built = $this->buildFromBreakdown($order, $selected, $qtyMap, !empty($selected['shipping']['available']),
                $closing ? 'full_payment' : null, $closing, $marking, !empty($selected['fee']['available']), null, $deliveryDate);
            if (empty($built['receipt'])) {
                throw new \RuntimeException('Не удалось сформировать чек по выбранным позициям.');
            }
            return $built['receipt'];
        }
        $originalLines = $original['items'];
        $chosen = array_column($selected['items'], null, 'order_product_id');
        foreach (['shipping', 'fee'] as $key) {
            if (empty($original[$key]['available'])) {
                continue;
            }
            $row = ['name' => $original[$key]['title'], 'quantity' => 1,
                'line_total_kop' => $original[$key]['amount_kop'], 'order_product_id' => $key];
            $originalLines[] = $row;
            if (!empty($selected[$key]['available'])) {
                $row['line_total_kop'] = $selected[$key]['amount_kop'];
                $chosen[$key] = $row;
            }
        }
        $lines = $source['Items'] ?? [];
        $cursor = 0;
        $output = [];
        $error = 'Исходный чек и состав заказа различаются. Сверьте позиции и суммы по кассовому чеку.';
        foreach ($originalLines as $row) {
            $id = $row['order_product_id'];
            $quantity = 0.0;
            $amount = 0;
            $template = null;
            $prototype = [];
            while ($quantity + 0.0000001 < (float)$row['quantity']) {
                $line = $lines[$cursor] ?? [];
                $cursor++;
                if (($line['Name'] ?? '') !== $row['name'] || (float)($line['Quantity'] ?? 0) <= 0
                    || !isset($line['Price'], $line['Amount'], $line['Tax'], $line['PaymentMethod'])) {
                    throw new \RuntimeException($error);
                }
                if ($template === null) {
                    $prototype = $line;
                }
                $attributes = $line;
                unset($attributes['Price'], $attributes['Quantity'], $attributes['Amount']);
                if ($template !== null && $attributes != $template) {
                    throw new \RuntimeException($error);
                }
                $template = $attributes;
                $quantity += (float)$line['Quantity'];
                $amount += (int)$line['Amount'];
            }
            if (abs($quantity - (float)$row['quantity']) > 0.0000001 || $amount !== (int)$row['line_total_kop']) {
                throw new \RuntimeException($error);
            }
            if (!isset($chosen[$id])) {
                continue;
            }
            $line = $prototype;
            $line['Quantity'] = $chosen[$id]['quantity'];
            $line['Amount'] = (int)$chosen[$id]['line_total_kop'];
            if (isset($line['MarkCode']) && ((float)$line['Quantity'] !== $quantity || $line['Amount'] !== $amount)) {
                throw new \RuntimeException('Для маркированной позиции подтвердите исходную единицу товара целиком.');
            }
            $line['Price'] = max(1, (int)round($line['Amount'] / $line['Quantity']));
            if ($closing) {
                $line['PaymentMethod'] = 'full_payment';
                $line['Tax'] = self::normalizeCurrentVat($line['Tax'], 'full_payment', $deliveryDate);
            }
            if (isset($marking[$id])) {
                if ($source['FfdVersion'] !== '1.2' || isset($line['MarkCode'])) {
                    throw new \RuntimeException($error);
                }
                $output = array_merge($output, self::expandItemWithMarking($line, $marking[$id]));
                unset($marking[$id]);
            } else {
                $output[] = $line;
            }
            unset($chosen[$id]);
        }
        if ($cursor !== count($lines) || $chosen || $marking || !$output) {
            throw new \RuntimeException($error);
        }
        return $this->finishSelectedReceipt($output, array_sum(array_column($output, 'Amount')), null,
            $source['FfdVersion'], $source['Taxation'], $order, $closing)['receipt'];
    }

    /** Preview the final itemized layout without asking the shopper for real marks. */
    public function previewClosingRows(array $order, array $original, array $source, array $rules): int
    {
        $marking = [];
        $count = 0;
        foreach ($original['items'] as $row) {
            $id = (int)$row['order_product_id'];
            if (!empty($row['is_voucher']) || ($rules[$id] ?? '') !== 'required') {
                continue;
            }

            $quantity = (float)$row['quantity'];
            $units = (int)ceil($quantity);
            $count += $units;
            if ($count > self::MAX_ITEMS) {
                throw new \RuntimeException(self::ITEMS_LIMIT_MESSAGE);
            }
            if ($quantity > 1 && $quantity !== floor($quantity)) {
                throw new \RuntimeException('Дробную маркированную позицию свыше упаковки нужно разбить на целые упаковки и остаток.');
            }
            $marking[$id] = ['codes' => array_fill(0, $units, 'PREVIEW-CODE')];
            if ($quantity < 1) {
                $marking[$id]['numerator'] = 1;
                $marking[$id]['denominator'] = 2;
            }
        }

        // Use the same receipt builder, including rounding and separate delivery lines.
        $preview = $this->buildCapturedReceipt($order, $original, $original, $source, $marking, true);
        return count($preview['Items']);
    }

    public static function isValidVat(string $vat): bool
    {
        return in_array($vat, self::ALLOWED_VATS, true);
    }

    public static function toDirectVat(string $vat): string
    {
        return self::PREPAYMENT_TO_DIRECT[$vat] ?? $vat;
    }

    public static function toPrepaymentVat(string $vat): string
    {
        return self::DIRECT_TO_PREPAYMENT[$vat] ?? $vat;
    }

    /**
     * Enforces FNS 54-FZ VAT rules:
     * - Prepayment/advance receipts use calculated VAT (5/105, 7/107, 10/110, 20/120, 22/122)
     * - Full payment & closing receipts use direct VAT (5%, 7%, 10%, 20%, 22%)
     * - none and vat0 remain unchanged across all payment methods
     */
    public static function normalizeVatForMethod(string $vat, string $paymentMethod): string
    {
        $clean = self::isValidVat($vat) ? $vat : 'none';
        return self::isPrepaymentMethod($paymentMethod)
            ? self::toPrepaymentVat($clean)
            : self::toDirectVat($clean);
    }

    /** A new payment or a new transfer is a separate fiscal event from the original sale. */
    public static function normalizeCurrentVat(string $vat, string $method, ?string $date = null): string
    {
        $effective = $date ?? date('Y-m-d');
        if ($effective >= '2026-01-01' && in_array($vat, ['vat20', 'vat120'], true)) {
            $vat = 'vat22';
        }
        return self::normalizeVatForMethod($vat, $method);
    }

    public function build(
        array $orderInfo,
        array $orderProducts,
        array $orderTotals,
        int $targetKopeks,
        float $rubRate = 1.0,
        ?string $overrideMethod = null,
        bool $isClosingReceipt = false,
        int $feeKopeks = 0,
        bool $excludeShipping = false,
        array $markingMap = [],
        array $orderVouchers = []
    ): array {
        $targetKopeks  = max(1, $targetKopeks);
        $feeKopeks     = max(0, min($targetKopeks - 1, $feeKopeks));
        $rubRate       = $rubRate > 0 ? $rubRate : 1.0;
        $ffdVersion    = in_array((string)$this->config['ffd_version'], ['1.05', '1.2'], true)
            ? (string)$this->config['ffd_version']
            : '1.2';
        $paymentMethod = $isClosingReceipt
            ? 'full_payment'
            : ($overrideMethod ?: (string)$this->config['payment_method']);
        $paymentObject = (string)$this->config['payment_object'];
        $vatMode       = (string)($this->config['vat_mode'] ?? 'single');
        $taxClassMap   = is_array($this->config['tax_class_map'] ?? null) ? $this->config['tax_class_map'] : [];
        $defaultVat    = self::normalizeCurrentVat((string)$this->config['default_vat'], $paymentMethod);
        $shippingVat   = self::normalizeCurrentVat((string)$this->config['shipping_vat'], $paymentMethod);
        $unit          = (string)$this->config['measurement_unit'];
        $sendBasket    = !isset($this->config['send_basket_items']) || !empty($this->config['send_basket_items']);

        $customShippingName = $this->cleanText((string)($this->config['shipping_receipt_name'] ?? ''));
        $shippingKopeks     = 0;
        $shippingTitle      = $customShippingName !== '' ? $this->truncateUtf8($customShippingName, 128) : 'Доставка заказа';
        $voucherPosKopeks   = 0;

        foreach ($orderTotals as $totalRow) {
            $code = (string)($totalRow['code'] ?? '');
            $val  = (float)($totalRow['value'] ?? 0);
            if ($code === 'shipping' && $val > 0 && !$excludeShipping) {
                $shippingKopeks += (int)round($val * $rubRate * 100);
                if ($customShippingName === '' && !empty($totalRow['title'])) {
                    $shippingTitle = $this->sanitizeName((string)$totalRow['title']);
                }
            } elseif ($code === 'voucher' && $val > 0) {
                $voucherPosKopeks += (int)round($val * $rubRate * 100);
            }
        }

        $items = [];
        $goodsAndFeeRemainder = max(1, $targetKopeks - $feeKopeks);

        // Never collapse basket when Chestny Znak DataMatrix codes are present (54-FZ FFD 1.2 requires item-level MarkCode)
        if (!$sendBasket && empty($markingMap)) {
            $orderId  = (int)($orderInfo['order_id'] ?? 0);
            $tpl      = trim((string)($this->config['order_summary_name'] ?? ''));
            $sumTitle = $tpl !== ''
                ? str_replace('{order_id}', (string)$orderId, $tpl)
                : ('Оплата заказа №' . $orderId);
            $sumItem = [
                'Name'          => $this->sanitizeName($sumTitle),
                'Price'         => $goodsAndFeeRemainder,
                'Quantity'      => 1,
                'Amount'        => $goodsAndFeeRemainder,
                'Tax'           => $defaultVat,
                'PaymentMethod' => $paymentMethod,
                'PaymentObject' => $paymentObject,
            ];
            if ($ffdVersion === '1.2') {
                $sumItem['MeasurementUnit'] = $unit;
            }
            $items[] = $sumItem;
        } else {
            $rawItems = [];
            $grossProductsKopeks = 0;

            foreach ($orderProducts as $product) {
                $qty = max(0.001, (float)$product['quantity']);
                $lineTotalKopeks = (int)round(((float)$product['total'] + (float)($product['tax'] ?? 0) * $qty) * $rubRate * 100);
                if ($lineTotalKopeks <= 0) {
                    continue;
                }
                $grossProductsKopeks += $lineTotalKopeks;

                $itemVat = $defaultVat;
                if ($vatMode === 'by_tax_class' && !empty($taxClassMap)) {
                    $taxClassId = isset($product['tax_class_id']) ? (int)$product['tax_class_id'] : 0;
                    if ($taxClassId > 0) {
                        $mappedVat = $taxClassMap[$taxClassId] ?? ($taxClassMap[(string)$taxClassId] ?? '');
                        if (is_string($mappedVat) && $mappedVat !== '' && self::isValidVat($mappedVat)) {
                            $itemVat = self::normalizeCurrentVat($mappedVat, $paymentMethod);
                        }
                    }
                }

                $rawItems[] = [
                    'order_product_id' => (int)($product['order_product_id'] ?? 0),
                    'product_id'       => (int)($product['product_id'] ?? 0),
                    'name'             => $this->formatProductName($product),
                    'quantity'         => $qty,
                    'line_total'       => $lineTotalKopeks,
                    'vat'              => $itemVat,
                ];
            }

            if (!empty($orderVouchers)) {
                foreach ($orderVouchers as $voucher) {
                    $vKop = (int)round((float)($voucher['amount'] ?? 0) * $rubRate * 100);
                    if ($vKop <= 0) {
                        continue;
                    }
                    $grossProductsKopeks += $vKop;
                    $vTitle = trim((string)($voucher['description'] ?? ''));
                    $rawItems[] = [
                        'order_product_id' => 0,
                        'product_id'       => (int)($voucher['order_voucher_id'] ?? 0),
                        'name'             => $this->sanitizeName($vTitle !== '' ? $vTitle : 'Подарочный сертификат'),
                        'quantity'         => 1.0,
                        'line_total'       => $vKop,
                        'vat'              => $defaultVat,
                        'is_voucher'       => true,
                    ];
                }
            } elseif ($voucherPosKopeks > 0) {
                $grossProductsKopeks += $voucherPosKopeks;
                $rawItems[] = [
                    'order_product_id' => 0,
                    'product_id'       => 0,
                    'name'             => 'Подарочный сертификат',
                    'quantity'         => 1.0,
                    'line_total'       => $voucherPosKopeks,
                    'vat'              => $defaultVat,
                    'is_voucher'       => true,
                ];
            }

            // Compute minimum 54-FZ floor per product line (1 kopek per integer unit, 1 kopek for weighted line)
            $productFloors  = [];
            $productWeights = [];
            $productTieKeys = [];
            $totalMinProducts = 0;
            foreach ($rawItems as $rIdx => $raw) {
                $rQty      = (float)$raw['quantity'];
                $rIsInt    = ($rQty >= 1.0 && abs($rQty - round($rQty)) < 0.0001);
                $rFloor    = $rIsInt ? (int)round($rQty) : 1;
                $productFloors[$rIdx]  = $rFloor;
                $productWeights[$rIdx] = max(0, (int)$raw['line_total']);
                $productTieKeys[$rIdx] = self::buildStableLineTieKey(
                    (int)($raw['order_product_id'] ?? 0),
                    (int)($raw['product_id'] ?? 0),
                    (string)($raw['vat'] ?? ''),
                    (string)($raw['name'] ?? ''),
                    $rQty
                );
                $totalMinProducts     += $rFloor;
            }

            // Scale shipping proportionally for prepayments / discounts / SBP discount / partial operations,
            // ensuring shipping NEVER steals kopeks below the minimum floor required by product lines.
            $grossOrderKopeks = $grossProductsKopeks + $shippingKopeks;
            if ($shippingKopeks > 0 && $grossOrderKopeks > 0 && $goodsAndFeeRemainder !== $grossOrderKopeks) {
                $shippingKopeks = (int)round($shippingKopeks * ($goodsAndFeeRemainder / $grossOrderKopeks));
            }
            if ($shippingKopeks > 0 && !empty($rawItems)) {
                $maxAllowedShip = max(0, $goodsAndFeeRemainder - $totalMinProducts);
                if ($shippingKopeks > $maxAllowedShip) {
                    $shippingKopeks = $maxAllowedShip;
                }
                if ($shippingKopeks >= $goodsAndFeeRemainder) {
                    $shippingKopeks = 0;
                }
            }

            $targetProductsKopeks = max(0, $goodsAndFeeRemainder - $shippingKopeks);
            $allocatedProducts    = self::allocateProportionalAmounts($productWeights, $productFloors, $targetProductsKopeks, $productTieKeys);

            foreach ($rawItems as $rIdx => $raw) {
                $adjustedAmount = (int)($allocatedProducts[$rIdx] ?? 1);
                $unitPrice      = max(1, (int)round($adjustedAmount / $raw['quantity']));
                $isVoucherRow   = !empty($raw['is_voucher']);

                $item = [
                    'Name'          => $raw['name'],
                    'Price'         => $unitPrice,
                    'Quantity'      => $raw['quantity'],
                    'Amount'        => $adjustedAmount,
                    'Tax'           => $raw['vat'],
                    'PaymentMethod' => $paymentMethod,
                    'PaymentObject' => $isVoucherRow ? 'payment' : $paymentObject,
                ];

                if ($ffdVersion === '1.2') {
                    $item['MeasurementUnit'] = $isVoucherRow ? 'шт' : $unit;
                }

                $opId      = (int)($raw['order_product_id'] ?? 0);
                $markEntry = ($ffdVersion === '1.2' && $opId > 0)
                    ? ($markingMap[$opId] ?? ($markingMap[(string)$opId] ?? null))
                    : null;
                if (is_array($markEntry) && !empty($markEntry['codes']) && is_array($markEntry['codes'])) {
                    foreach ($this->expandItemWithMarking($item, $markEntry) as $markedItem) {
                        $items[] = $markedItem;
                    }
                } else {
                    $items[] = $item;
                }
            }

            if ($shippingKopeks > 0) {
                $shipItem = [
                    'Name'          => $shippingTitle,
                    'Price'         => $shippingKopeks,
                    'Quantity'      => 1,
                    'Amount'        => $shippingKopeks,
                    'Tax'           => $shippingVat,
                    'PaymentMethod' => $paymentMethod,
                    'PaymentObject' => 'service',
                ];
                if ($ffdVersion === '1.2') {
                    // OKEI code 0 ("шт") is universally accepted for services/shipping across all FFD 1.2 cloud cashboxes
                    $shipItem['MeasurementUnit'] = 'шт';
                }
                $items[] = $shipItem;
            }
        }

        if ($feeKopeks > 0) {
            $feeItem = [
                'Name'          => 'Комиссия платёжного сервиса',
                'Price'         => $feeKopeks,
                'Quantity'      => 1,
                'Amount'        => $feeKopeks,
                'Tax'           => $shippingVat,
                'PaymentMethod' => $paymentMethod,
                'PaymentObject' => 'service',
            ];
            if ($ffdVersion === '1.2') {
                $feeItem['MeasurementUnit'] = 'шт';
            }
            $items[] = $feeItem;
        }

        if (empty($items)) {
            $fallback = [
                'Name'          => 'Оплата заказа #' . (int)($orderInfo['order_id'] ?? 0),
                'Price'         => $targetKopeks,
                'Quantity'      => 1,
                'Amount'        => $targetKopeks,
                'Tax'           => $defaultVat,
                'PaymentMethod' => $paymentMethod,
                'PaymentObject' => $paymentObject,
            ];
            if ($ffdVersion === '1.2') {
                $fallback['MeasurementUnit'] = $unit;
            }
            $items[] = $fallback;
        }

        $items = $this->reconcileKopekDelta($items, $targetKopeks);

        $receipt = $this->receiptWithContacts($ffdVersion, (string)$this->config['taxation'], $items, $orderInfo);

        if ($isClosingReceipt) {
            // T-Bank SendClosingReceipt: offset 100% of prior prepayment via AdvancePayment (Electronic = 0)
            $receipt['Payments'] = [
                'Electronic'     => 0,
                'AdvancePayment' => $targetKopeks,
            ];
        } elseif ($ffdVersion === '1.2') {
            $receipt['Payments'] = [
                'Electronic' => $targetKopeks,
            ];
        }

        $check = self::validateReceiptTotals($receipt, $targetKopeks);
        if (empty($check['valid'])) {
            throw new \RuntimeException((string)$check['error']);
        }

        return $receipt;
    }

    /**
     * Validates every receipt line (Price * Quantity === Amount for integer quantities, rounded check for fractional weights),
     * overall sum(Items.Amount) === expectedKopeks, and Payments block consistency.
     * Blocks invalid 54-FZ receipts (e.g. 0.01 RUB across 2 items, or 0.02 RUB for Quantity=3 units).
     */
    public static function validateReceiptTotals(array $receipt, int $expectedKopeks): array
    {
        $items = isset($receipt['Items']) && is_array($receipt['Items']) ? $receipt['Items'] : [];
        if (empty($items)) {
            return [
                'valid'       => false,
                'items_sum'   => 0,
                'expected'    => $expectedKopeks,
                'items_count' => 0,
                'error'       => 'Чек 54-ФЗ не содержит ни одной позиции.',
            ];
        }

        if (count($items) > self::MAX_ITEMS) {
            return ['valid' => false, 'items_sum' => array_sum(array_column($items, 'Amount')), 'expected' => $expectedKopeks,
                'items_count' => count($items), 'error' => self::ITEMS_LIMIT_MESSAGE];
        }
        $sum            = 0;
        $minPossibleSum = 0;
        foreach ($items as $idx => $item) {
            $amt      = (int)($item['Amount'] ?? 0);
            $prc      = (int)($item['Price'] ?? 0);
            $qty      = (float)($item['Quantity'] ?? 0);
            $isIntQty = ($qty >= 1.0 && abs($qty - round($qty)) < 0.0001);
            $qtyInt   = $isIntQty ? (int)round($qty) : 1;
            $minPossibleSum += $isIntQty ? $qtyInt : 1;

            if ($amt < 1 || $prc < 1 || $qty <= 0) {
                return [
                    'valid'       => false,
                    'items_sum'   => $sum,
                    'expected'    => $expectedKopeks,
                    'items_count' => count($items),
                    'error'       => 'Некорректная позиция #' . ($idx + 1) . ' в чеке 54-ФЗ: цена, количество и сумма должны быть больше 0.',
                ];
            }

            // Strict per-line check: Price * Quantity must equal Amount (exact for integer qty, <=1 kop rounding for weighted qty)
            if ($isIntQty) {
                $expectedLine = $prc * $qtyInt;
                if ($expectedLine !== $amt) {
                    $lineErr = ($amt < $qtyInt)
                        ? sprintf(
                            'Невозможно распределить сумму %.2f ₽ (%d коп.) для позиции #%d в количестве %d шт. (минимум 0.01 ₽ за единицу, от %.2f ₽). Увеличьте сумму операции или включите свёрнутый чек одной позицией.',
                            $amt / 100,
                            $amt,
                            $idx + 1,
                            $qtyInt,
                            $qtyInt / 100
                        )
                        : sprintf(
                            'Ошибка в строке #%d чека 54-ФЗ: цена %.2f ₽ × кол-во %d = %.2f ₽, но сумма строки %.2f ₽. Отправка некорректного чека заблокирована.',
                            $idx + 1,
                            $prc / 100,
                            $qtyInt,
                            $expectedLine / 100,
                            $amt / 100
                        );
                    return [
                        'valid'       => false,
                        'items_sum'   => $sum + $amt,
                        'expected'    => $expectedKopeks,
                        'items_count' => count($items),
                        'error'       => $lineErr,
                    ];
                }
            } else {
                $roundedLine = (int)round($prc * $qty);
                if (abs($amt - $roundedLine) > 1) {
                    return [
                        'valid'       => false,
                        'items_sum'   => $sum + $amt,
                        'expected'    => $expectedKopeks,
                        'items_count' => count($items),
                        'error'       => sprintf(
                            'Ошибка в весовой строке #%d чека 54-ФЗ: цена %.2f ₽ × кол-во %.3f ≈ %.2f ₽, но сумма строки %.2f ₽.',
                            $idx + 1,
                            $prc / 100,
                            $qty,
                            $roundedLine / 100,
                            $amt / 100
                        ),
                    ];
                }
            }

            $sum += $amt;
        }

        if ($expectedKopeks > 0 && $sum !== $expectedKopeks) {
            if ($expectedKopeks < $minPossibleSum) {
                $err = sprintf(
                    'Невозможно распределить сумму %.2f ₽ (%d коп.) по позициям чека 54-ФЗ (минимум 0.01 ₽ за единицу, от %.2f ₽). Увеличьте сумму операции или включите свёрнутый чек одной позицией.',
                    $expectedKopeks / 100,
                    $expectedKopeks,
                    $minPossibleSum / 100
                );
            } else {
                $err = sprintf(
                    'Итог позиций чека 54-ФЗ (%.2f ₽) расходится с суммой операции (%.2f ₽). Отправка некорректного чека заблокирована.',
                    $sum / 100,
                    $expectedKopeks / 100
                );
            }
            return [
                'valid'       => false,
                'items_sum'   => $sum,
                'expected'    => $expectedKopeks,
                'items_count' => count($items),
                'error'       => $err,
            ];
        }

        if (!empty($receipt['Payments']) && is_array($receipt['Payments']) && $expectedKopeks > 0) {
            $paySum = 0;
            foreach ($receipt['Payments'] as $pv) {
                $paySum += max(0, (int)$pv);
            }
            if ($paySum !== $expectedKopeks) {
                return [
                    'valid'       => false,
                    'items_sum'   => $sum,
                    'expected'    => $expectedKopeks,
                    'items_count' => count($items),
                    'error'       => sprintf(
                        'Сумма блока Payments (%.2f ₽) расходится с суммой операции (%.2f ₽).',
                        $paySum / 100,
                        $expectedKopeks / 100
                    ),
                ];
            }
        }

        return [
            'valid'       => true,
            'items_sum'   => $sum,
            'expected'    => $expectedKopeks,
            'items_count' => count($items),
            'error'       => '',
        ];
    }

    public static function orderProductIdentity(array $row): string
    {
        $options = [];
        foreach ($row['options'] ?? [] as $option) {
            $options[] = [(string)($option['type'] ?? ''), (string)($option['name'] ?? ''), (string)($option['value'] ?? '')];
        }
        return hash('sha256', serialize([(int)($row['product_id'] ?? 0), (string)($row['name'] ?? ''),
            (string)($row['model'] ?? ''), $options]));
    }

    /**
     * Computes discount-adjusted, kopek-reconciled line items and shipping for a paid order total.
     * Shared by both the admin itemized modal (UI preview) and buildFromSelection() (server-authoritative receipt).
     */
    public function prepareOrderBreakdown(
        array $orderProducts,
        array $orderTotals,
        int $paidTotalKopeks,
        float $rubRate = 1.0,
        bool $excludeShipping = false,
        int $feeKopeks = 0,
        array $orderVouchers = []
    ): array {
        $paidTotalKopeks = max(0, $paidTotalKopeks);
        $feeKopeks       = max(0, min($paidTotalKopeks, $feeKopeks));
        $goodsAndShipTargetKop = max(0, $paidTotalKopeks - $feeKopeks);
        $rubRate         = $rubRate > 0 ? $rubRate : 1.0;
        $vatMode         = (string)($this->config['vat_mode'] ?? 'single');
        $taxClassMap     = is_array($this->config['tax_class_map'] ?? null) ? $this->config['tax_class_map'] : [];
        $defaultVatRaw   = self::isValidVat((string)$this->config['default_vat'])
            ? (string)$this->config['default_vat']
            : 'none';
        $shippingVatRaw  = self::isValidVat((string)$this->config['shipping_vat'])
            ? (string)$this->config['shipping_vat']
            : $defaultVatRaw;

        $customShippingName = $this->cleanText((string)($this->config['shipping_receipt_name'] ?? ''));
        $shippingKopeks     = 0;
        $voucherPosKopeks   = 0;
        $shippingTitle      = $customShippingName !== '' ? $this->truncateUtf8($customShippingName, 128) : 'Доставка заказа';
        foreach ($orderTotals as $totalRow) {
            $code = (string)($totalRow['code'] ?? '');
            $val  = (float)($totalRow['value'] ?? 0);
            if (!$excludeShipping && $code === 'shipping' && $val > 0) {
                $shippingKopeks += (int)round($val * $rubRate * 100);
                if ($customShippingName === '' && !empty($totalRow['title'])) {
                    $shippingTitle = $this->sanitizeName((string)$totalRow['title']);
                }
            } elseif ($code === 'voucher' && $val > 0) {
                $voucherPosKopeks += (int)round($val * $rubRate * 100);
            }
        }

        $rawItems = [];
        $grossProductsKopeks = 0;
        foreach ($orderProducts as $product) {
            $qty = max(0.001, (float)($product['quantity'] ?? 1));
            $grossLine = (int)round(((float)($product['total'] ?? 0) + (float)($product['tax'] ?? 0) * $qty) * $rubRate * 100);
            if ($grossLine <= 0) {
                continue;
            }
            $grossProductsKopeks += $grossLine;

            $itemVatRaw = $defaultVatRaw;
            if ($vatMode === 'by_tax_class' && !empty($taxClassMap)) {
                $taxClassId = isset($product['tax_class_id']) ? (int)$product['tax_class_id'] : 0;
                if ($taxClassId > 0) {
                    $mappedVat = $taxClassMap[$taxClassId] ?? ($taxClassMap[(string)$taxClassId] ?? '');
                    if (is_string($mappedVat) && $mappedVat !== '' && self::isValidVat($mappedVat)) {
                        $itemVatRaw = $mappedVat;
                    }
                }
            }

            $rawItems[] = [
                'order_product_id' => (int)($product['order_product_id'] ?? 0),
                'product_id'       => (int)($product['product_id'] ?? 0),
                'name'             => $this->formatProductName($product),
                'identity'         => self::orderProductIdentity($product),
                'model'            => $this->sanitizeName((string)($product['model'] ?? '')),
                'quantity'         => $qty,
                'gross_line_kop'   => $grossLine,
                'vat_base'         => $itemVatRaw,
                'is_voucher'       => false,
            ];
        }

        if (!empty($orderVouchers)) {
            foreach ($orderVouchers as $vIdx => $voucher) {
                $vKop = (int)round((float)($voucher['amount'] ?? 0) * $rubRate * 100);
                if ($vKop <= 0) {
                    continue;
                }
                $grossProductsKopeks += $vKop;
                $vId    = (int)($voucher['order_voucher_id'] ?? ($vIdx + 1));
                $vTitle = trim((string)($voucher['description'] ?? ''));
                $rawItems[] = [
                    'order_product_id' => 900000000 + max(1, $vId),
                    'product_id'       => $vId,
                    'name'             => $this->sanitizeName($vTitle !== '' ? $vTitle : 'Подарочный сертификат'),
                    'model'            => 'VOUCHER',
                    'quantity'         => 1.0,
                    'gross_line_kop'   => $vKop,
                    'vat_base'         => $defaultVatRaw,
                    'is_voucher'       => true,
                ];
            }
        } elseif ($voucherPosKopeks > 0) {
            $grossProductsKopeks += $voucherPosKopeks;
            $rawItems[] = [
                'order_product_id' => 900000001,
                'product_id'       => 0,
                'name'             => 'Подарочный сертификат',
                'model'            => 'VOUCHER',
                'quantity'         => 1.0,
                'gross_line_kop'   => $voucherPosKopeks,
                'vat_base'         => $defaultVatRaw,
                'is_voucher'       => true,
            ];
        }

        $productFloors    = [];
        $productWeights   = [];
        $productTieKeys   = [];
        $totalMinProducts = 0;
        foreach ($rawItems as $rIdx => $raw) {
            $rQty   = (float)$raw['quantity'];
            $rIsInt = ($rQty >= 1.0 && abs($rQty - round($rQty)) < 0.0001);
            $rFloor = $rIsInt ? (int)round($rQty) : 1;
            $productFloors[$rIdx]  = $rFloor;
            $productWeights[$rIdx] = max(0, (int)$raw['gross_line_kop']);
            $productTieKeys[$rIdx] = self::buildStableLineTieKey(
                (int)($raw['order_product_id'] ?? 0),
                (int)($raw['product_id'] ?? 0),
                (string)($raw['vat_base'] ?? ''),
                (string)($raw['name'] ?? ''),
                $rQty
            );
            $totalMinProducts     += $rFloor;
        }

        $grossOrderKopeks = $grossProductsKopeks + $shippingKopeks;
        $rawShippingKop   = $shippingKopeks;
        if ($shippingKopeks > 0 && $grossOrderKopeks > 0 && $goodsAndShipTargetKop !== $grossOrderKopeks) {
            $shippingKopeks = (int)round($shippingKopeks * ($goodsAndShipTargetKop / $grossOrderKopeks));
            if ($shippingKopeks <= 0) {
                $shippingKopeks = 0;
            }
        }

        if ($shippingKopeks > 0 && !empty($rawItems)) {
            $maxAllowedShip = max(0, $goodsAndShipTargetKop - $totalMinProducts);
            if ($shippingKopeks > $maxAllowedShip) {
                $shippingKopeks = $maxAllowedShip;
            }
            if ($shippingKopeks >= $goodsAndShipTargetKop) {
                $shippingKopeks = 0;
            }
        }

        $targetProductsKopeks = max(0, $goodsAndShipTargetKop - $shippingKopeks);
        $allocatedProducts    = self::allocateProportionalAmounts($productWeights, $productFloors, $targetProductsKopeks, $productTieKeys);

        $items = [];
        foreach ($rawItems as $rIdx => $raw) {
            $lineKop = (int)($allocatedProducts[$rIdx] ?? 1);
            $unitKop = ($raw['quantity'] == 1.0) ? $lineKop : max(1, (int)round($lineKop / $raw['quantity']));
            $items[] = [
                'order_product_id' => $raw['order_product_id'],
                'name'             => $raw['name'],
                'model'            => $raw['model'],
                'identity'         => $raw['identity'] ?? '',
                'quantity'         => $raw['quantity'],
                'unit_price_kop'   => $unitKop,
                'line_total_kop'   => $lineKop,
                'vat_base'         => $raw['vat_base'],
                'vat_prepay'       => self::toPrepaymentVat($raw['vat_base']),
                'vat_direct'       => self::toDirectVat($raw['vat_base']),
                'is_voucher'       => !empty($raw['is_voucher']),
                'measurement_unit' => !empty($raw['is_voucher']) ? 'шт' : (string)$this->config['measurement_unit'],
            ];
        }

        return [
            'items' => $items,
            'shipping' => [
                'available'  => ($shippingKopeks > 0),
                'title'      => $shippingTitle,
                'amount_kop' => $shippingKopeks,
                'vat_base'   => $shippingVatRaw,
                'vat_prepay' => self::toPrepaymentVat($shippingVatRaw),
                'vat_direct' => self::toDirectVat($shippingVatRaw),
            ],
            'fee' => [
                'available'  => ($feeKopeks > 0),
                'title'      => 'Комиссия платёжного сервиса',
                'amount_kop' => $feeKopeks,
                'vat_base'   => $shippingVatRaw,
                'vat_prepay' => self::toPrepaymentVat($shippingVatRaw),
                'vat_direct' => self::toDirectVat($shippingVatRaw),
            ],
            'paid_total_kop' => $paidTotalKopeks,
            'discount_kop'   => max(0, ($grossProductsKopeks + $rawShippingKop) - $goodsAndShipTargetKop),
        ];
    }

    /**
     * Builds an exact 54-FZ Receipt strictly for the manager-selected products (order_product_id => qty),
     * optional shipping and optional payment service fee, preserving per-product VAT rates and order-level discounts.
     *
     * @return array{amount_kop: int, receipt: array|null}
     */
    public function buildFromSelection(
        array $orderInfo,
        array $orderProducts,
        array $orderTotals,
        int $paidTotalKopeks,
        array $selectedQtyMap,
        bool $includeShipping,
        float $rubRate = 1.0,
        ?string $overrideMethod = null,
        bool $isClosingReceipt = false,
        array $markingMap = [],
        bool $excludeShipping = false,
        bool $includeFee = false,
        int $feeKopeks = 0,
        ?int $targetTotalKopeks = null,
        array $orderVouchers = []
    ): array {
        $breakdown = $this->prepareOrderBreakdown($orderProducts, $orderTotals, $paidTotalKopeks, $rubRate, $excludeShipping, $feeKopeks, $orderVouchers);
        return $this->buildFromBreakdown($orderInfo, $breakdown, $selectedQtyMap, $includeShipping, $overrideMethod, $isClosingReceipt, $markingMap, $includeFee, $targetTotalKopeks);
    }

    public function buildFromBreakdown(
        array $orderInfo,
        array $breakdown,
        array $selectedQtyMap,
        bool $includeShipping,
        ?string $overrideMethod = null,
        bool $isClosingReceipt = false,
        array $markingMap = [],
        bool $includeFee = false,
        ?int $targetTotalKopeks = null,
        ?string $deliveryDate = null
    ): array {
        $ffdVersion    = in_array((string)$this->config['ffd_version'], ['1.05', '1.2'], true)
            ? (string)$this->config['ffd_version']
            : '1.2';
        $paymentMethod = $isClosingReceipt
            ? 'full_payment'
            : ($overrideMethod ?: (string)$this->config['payment_method']);
        $paymentObject = (string)$this->config['payment_object'];
        $unit          = (string)$this->config['measurement_unit'];

        $items = [];
        $resolveVat = static function (string $vat) use ($paymentMethod, $isClosingReceipt, $deliveryDate): string {
            return $isClosingReceipt ? self::normalizeCurrentVat($vat, $paymentMethod, $deliveryDate) : self::normalizeVatForMethod($vat, $paymentMethod);
        };
        $totalKopeks = 0;

        foreach ($breakdown['items'] as $row) {
            $opId = (int)$row['order_product_id'];
            $rawQty = $selectedQtyMap[$opId] ?? ($selectedQtyMap[(string)$opId] ?? 0);
            $selQty = (float)$rawQty;
            if ($selQty <= 0.0001) {
                continue;
            }
            $maxQty = (float)$row['quantity'];
            $selQty = min($maxQty, $selQty);

            if ($selQty >= $maxQty - 0.0001) {
                $selAmount = (int)$row['line_total_kop'];
            } else {
                $selAmount = max(1, (int)round($row['line_total_kop'] * ($selQty / $maxQty)));
            }
            $selUnitPrice = ($selQty == 1.0) ? $selAmount : max(1, (int)round($selAmount / $selQty));
            $totalKopeks += $selAmount;

            $isVoucherRow = !empty($row['is_voucher']);
            $item = [
                'Name'          => $row['name'],
                'Price'         => $selUnitPrice,
                'Quantity'      => $selQty,
                'Amount'        => $selAmount,
                'Tax'           => $resolveVat((string)$row['vat_base']),
                'PaymentMethod' => $paymentMethod,
                'PaymentObject' => $isVoucherRow ? 'payment' : $paymentObject,
            ];
            if ($ffdVersion === '1.2') {
                $item['MeasurementUnit'] = $isVoucherRow ? 'шт' : $unit;
            }

            $markEntry = ($ffdVersion === '1.2')
                ? ($markingMap[$opId] ?? ($markingMap[(string)$opId] ?? null))
                : null;
            if (is_array($markEntry)) {
                foreach (self::expandItemWithMarking($item, $markEntry) as $expandedItem) {
                    $items[] = $expandedItem;
                }
            } else {
                $items[] = $item;
            }
        }

        if ($includeShipping && !empty($breakdown['shipping']['available']) && (int)$breakdown['shipping']['amount_kop'] > 0) {
            $shipKop = (int)$breakdown['shipping']['amount_kop'];
            $totalKopeks += $shipKop;
            $shipItem = [
                'Name'          => (string)$breakdown['shipping']['title'],
                'Price'         => $shipKop,
                'Quantity'      => 1,
                'Amount'        => $shipKop,
                'Tax'           => $resolveVat((string)$breakdown['shipping']['vat_base']),
                'PaymentMethod' => $paymentMethod,
                'PaymentObject' => 'service',
            ];
            if ($ffdVersion === '1.2') {
                $shipItem['MeasurementUnit'] = 'шт';
            }
            $items[] = $shipItem;
        }

        if ($includeFee && !empty($breakdown['fee']['available']) && (int)$breakdown['fee']['amount_kop'] > 0) {
            $feeKop = (int)$breakdown['fee']['amount_kop'];
            $totalKopeks += $feeKop;
            $feeItem = [
                'Name'          => (string)$breakdown['fee']['title'],
                'Price'         => $feeKop,
                'Quantity'      => 1,
                'Amount'        => $feeKop,
                'Tax'           => $resolveVat((string)$breakdown['fee']['vat_base']),
                'PaymentMethod' => $paymentMethod,
                'PaymentObject' => 'service',
            ];
            if ($ffdVersion === '1.2') {
                $feeItem['MeasurementUnit'] = 'шт';
            }
            $items[] = $feeItem;
        }

        return $this->finishSelectedReceipt($items, $totalKopeks, $targetTotalKopeks, $ffdVersion, (string)$this->config['taxation'], $orderInfo, $isClosingReceipt);
    }

    /** The positions are taken verbatim from the document used for payment or final settlement. */
    public function buildRefundFromSource(array $source, array $selection, array $order, ?int $target, array &$allocation): array
    {
        $items = [];
        foreach ($selection['items'] as $row) {
            $line = $source['Items'][$row['order_product_id'] - 1];
            if (!empty($line['MarkCode']) && (float)$row['quantity'] !== (float)$line['Quantity']) {
                throw new \RuntimeException('Верните целиком строку с выбранным кодом маркировки.');
            }
            $line['Quantity'] = $row['quantity'];
            $line['Amount'] = $row['line_total_kop'];
            if ((int)round($line['Price'] * $line['Quantity']) !== $line['Amount']) {
                $line['Price'] = max(1, (int)round($line['Amount'] / $line['Quantity']));
            }
            $line['_refund_line'] = $row['order_product_id'];
            $items[] = $line;
        }
        $built = $this->finishSelectedReceipt($items, array_sum(array_column($items, 'Amount')), $target,
            $source['FfdVersion'], $source['Taxation'], $order, false);
        if (!$built['receipt'] || count($built['receipt']['Items']) > 100) {
            throw new \RuntimeException('Чек возврата должен содержать от 1 до 100 строк.');
        }
        $allocation = [];
        foreach ($built['receipt']['Items'] as &$item) {
            $id = $item['_refund_line'];
            $allocation[$id] = ($allocation[$id] ?? 0) + $item['Amount'];
            unset($item['_refund_line']);
        }
        unset($item);
        return $built['receipt'];
    }

    private function finishSelectedReceipt(array $items, int $totalKopeks, ?int $targetTotalKopeks, string $ffdVersion, string $taxation, array $orderInfo, bool $isClosingReceipt): array
    {
        if (empty($items) || $totalKopeks <= 0) {
            return ['amount_kop' => 0, 'receipt' => null];
        }

        if ($targetTotalKopeks !== null && $targetTotalKopeks > 0 && $targetTotalKopeks !== $totalKopeks) {
            $scWeights = [];
            $scFloors  = [];
            $scTieKeys = [];
            foreach ($items as $sIdx => $scItem) {
                $scQty   = max(0.001, (float)$scItem['Quantity']);
                $scIsInt = ($scQty >= 1.0 && abs($scQty - round($scQty)) < 0.0001);
                $scWeights[$sIdx] = max(0, (int)$scItem['Amount']);
                $scFloors[$sIdx]  = $scIsInt ? (int)round($scQty) : 1;
                $scTieKeys[$sIdx] = self::buildStableLineTieKey(
                    0,
                    0,
                    (string)($scItem['Tax'] ?? ''),
                    (string)($scItem['Name'] ?? ''),
                    $scQty,
                    (string)($scItem['PaymentObject'] ?? '')
                );
            }
            $allocatedScale = self::allocateProportionalAmounts($scWeights, $scFloors, $targetTotalKopeks, $scTieKeys);
            foreach ($items as $sIdx => &$scItem) {
                $scAmt = (int)($allocatedScale[$sIdx] ?? 1);
                $scQty = max(0.001, (float)$scItem['Quantity']);
                $scItem['Amount'] = $scAmt;
                $scItem['Price']  = ($scQty == 1.0) ? $scAmt : max(1, (int)round($scAmt / $scQty));
            }
            unset($scItem);
            $totalKopeks = $targetTotalKopeks;
        }

        $items = $this->reconcileKopekDelta($items, $totalKopeks);

        $receipt = $this->receiptWithContacts($ffdVersion, $taxation, $items, $orderInfo);

        if ($isClosingReceipt) {
            $receipt['Payments'] = [
                'Electronic'     => 0,
                'AdvancePayment' => $totalKopeks,
            ];
        } elseif ($ffdVersion === '1.2') {
            $receipt['Payments'] = [
                'Electronic' => $totalKopeks,
            ];
        }

        $check = self::validateReceiptTotals($receipt, $totalKopeks);
        if (empty($check['valid'])) {
            throw new \RuntimeException((string)$check['error']);
        }

        return [
            'amount_kop' => $totalKopeks,
            'receipt'    => $receipt,
        ];
    }

    /**
     * Builds a canonical, order-independent tie-breaking key for a receipt line so equal-weight / equal-remainder
     * kopek rounding NEVER shifts kopeks between VAT rates when input rows are permuted.
     */
    private static function buildStableLineTieKey(
        int $orderProductId,
        int $productId,
        string $vat,
        string $name,
        float $qty,
        string $paymentObject = ''
    ): string {
        $idPart = $orderProductId > 0
            ? ('op:' . sprintf('%012d', $orderProductId))
            : ($productId > 0 ? ('p:' . sprintf('%012d', $productId)) : 'i:0');
        return $idPart . '|' . strtolower(trim($vat)) . '|' . trim($name) . '|' . strtolower(trim($paymentObject)) . '|' . sprintf('%.4f', $qty);
    }

    /**
     * Water-filling minimum-first proportional allocation with Largest Remainder (Hamilton) rounding
     * and deterministic canonical tie-breaking ($tieKeys).
     * Guarantees every line receives at least its minimum floor whenever targetTotal >= sum(floors)
     * and produces 100% permutation-invariant results even when two lines have identical weights & floors.
     *
     * @param array<int,int>    $weights
     * @param array<int,int>    $floors
     * @param array<int,string> $tieKeys
     * @return array<int,int>
     */
    private static function allocateProportionalAmounts(array $weights, array $floors, int $targetTotal, array $tieKeys = []): array
    {
        $n = count($weights);
        if ($n === 0) {
            return [];
        }

        $sumWeights = 0;
        $sumFloors  = 0;
        foreach ($weights as $i => $w) {
            $sumWeights += max(0, (int)$w);
            $sumFloors  += max(1, (int)($floors[$i] ?? 1));
        }

        // If targetTotal is strictly below the mathematical minimum sum of unit floors,
        // fall back to naive proportional so validateReceiptTotals() rejects it with a clear explanation.
        if ($targetTotal < $sumFloors) {
            $ratio = $sumWeights > 0 ? ($targetTotal / $sumWeights) : 1.0;
            $out   = [];
            foreach ($weights as $i => $w) {
                $out[$i] = max(1, (int)round(max(0, (int)$w) * $ratio));
            }
            return $out;
        }

        if ($targetTotal === $sumFloors) {
            $out = [];
            foreach ($weights as $i => $_) {
                $out[$i] = max(1, (int)($floors[$i] ?? 1));
            }
            return $out;
        }

        // Water-filling projection onto {x_i >= floor_i, sum(x_i) = targetTotal}.
        // Evaluates ALL active items in each pass against the immutable $passPool snapshot so
        // the resulting allocation is 100% invariant to item permutation!
        $fixed   = [];
        $active  = array_keys($weights);
        $remPool = $targetTotal;

        while (!empty($active)) {
            $activeWeightSum = 0;
            foreach ($active as $idx) {
                $activeWeightSum += max(0, (int)$weights[$idx]);
            }

            $passPool        = $remPool;
            $activeCount     = count($active);
            $clampedFloorSum = 0;
            $clampedAny      = false;
            $nextActive      = [];

            foreach ($active as $idx) {
                $floor = max(1, (int)($floors[$idx] ?? 1));
                $w     = max(0, (int)$weights[$idx]);
                $ideal = $activeWeightSum > 0
                    ? ($passPool * ($w / $activeWeightSum))
                    : ($passPool / $activeCount);
                if ($ideal < ($floor - 1e-9)) {
                    $fixed[$idx]      = $floor;
                    $clampedFloorSum += $floor;
                    $clampedAny       = true;
                } else {
                    $nextActive[] = $idx;
                }
            }

            if (!$clampedAny) {
                break;
            }
            $remPool -= $clampedFloorSum;
            $active   = $nextActive;
        }

        // Distribute remaining $remPool across unclamped active items using Largest Remainder respecting floors
        $result = $fixed;
        if (!empty($active)) {
            $activeWeightSum = 0;
            foreach ($active as $idx) {
                $activeWeightSum += max(0, (int)$weights[$idx]);
            }

            $fracs = [];
            $used  = 0;
            foreach ($active as $idx) {
                $floor = max(1, (int)($floors[$idx] ?? 1));
                $w     = max(0, (int)$weights[$idx]);
                $exact = $activeWeightSum > 0
                    ? ($remPool * ($w / $activeWeightSum))
                    : ($remPool / count($active));
                $base  = max($floor, (int)floor($exact + 1e-12));
                $result[$idx] = $base;
                $used        += $base;
                $fracs[$idx]  = $exact - $base;
            }

            $leftover = $remPool - $used;
            if ($leftover > 0) {
                $order = $active;
                usort($order, static function ($a, $b) use ($fracs, $weights, $floors, $tieKeys) {
                    $fa = $fracs[$a] ?? 0.0;
                    $fb = $fracs[$b] ?? 0.0;
                    if (abs($fb - $fa) > 1e-12) {
                        return ($fb > $fa) ? 1 : -1;
                    }
                    $wCmp = ((int)$weights[$b]) <=> ((int)$weights[$a]);
                    if ($wCmp !== 0) {
                        return $wCmp;
                    }
                    $fCmp = ((int)($floors[$b] ?? 1)) <=> ((int)($floors[$a] ?? 1));
                    if ($fCmp !== 0) {
                        return $fCmp;
                    }
                    $tkCmp = strcmp((string)($tieKeys[$a] ?? ''), (string)($tieKeys[$b] ?? ''));
                    if ($tkCmp !== 0) {
                        return $tkCmp;
                    }
                    return (string)$a <=> (string)$b;
                });
                $cnt = count($order);
                for ($k = 0; $k < $leftover; $k++) {
                    $pick = $order[$k % $cnt];
                    $result[$pick]++;
                }
            } elseif ($leftover < 0) {
                // Rare rounding overshoot when floor clamp bumped a value up: trim from largest surplus lines
                $order = $active;
                usort($order, static function ($a, $b) use ($result, $floors, $weights, $tieKeys) {
                    $sa = ($result[$a] ?? 0) - max(1, (int)($floors[$a] ?? 1));
                    $sb = ($result[$b] ?? 0) - max(1, (int)($floors[$b] ?? 1));
                    if ($sb !== $sa) {
                        return $sb <=> $sa;
                    }
                    $wCmp = ((int)$weights[$b]) <=> ((int)$weights[$a]);
                    if ($wCmp !== 0) {
                        return $wCmp;
                    }
                    $tkCmp = strcmp((string)($tieKeys[$a] ?? ''), (string)($tieKeys[$b] ?? ''));
                    if ($tkCmp !== 0) {
                        return $tkCmp;
                    }
                    return (string)$a <=> (string)$b;
                });
                $needTrim = -$leftover;
                foreach ($order as $idx) {
                    if ($needTrim <= 0) {
                        break;
                    }
                    $floor = max(1, (int)($floors[$idx] ?? 1));
                    $avail = max(0, ($result[$idx] ?? 0) - $floor);
                    if ($avail <= 0) {
                        continue;
                    }
                    $take = min($avail, $needTrim);
                    $result[$idx] -= $take;
                    $needTrim     -= $take;
                }
            }
        }

        // Preserve input key ordering consistently
        $ordered = [];
        foreach (array_keys($weights) as $idx) {
            $ordered[$idx] = (int)($result[$idx] ?? max(1, (int)($floors[$idx] ?? 1)));
        }
        return $ordered;
    }

    private function reconcileKopekDelta(array $items, int $targetKopeks): array
    {
        if (empty($items)) {
            return $items;
        }

        $sum = 0;
        foreach ($items as $item) {
            $sum += (int)$item['Amount'];
        }

        $itemTieKey = static function (array $it): string {
            return self::buildStableLineTieKey(
                0,
                0,
                (string)($it['Tax'] ?? ''),
                (string)($it['Name'] ?? ''),
                (float)($it['Quantity'] ?? 1.0),
                (string)($it['PaymentObject'] ?? '')
            );
        };
        $isBetterCandidate = static function (array $cand, array $best) use ($itemTieKey): bool {
            $cAmt = (int)$cand['Amount'];
            $bAmt = (int)$best['Amount'];
            if ($cAmt !== $bAmt) {
                return $cAmt > $bAmt;
            }
            return strcmp($itemTieKey($cand), $itemTieKey($best)) < 0;
        };

        $delta = $targetKopeks - $sum;
        if ($delta !== 0) {
            // 1. Prefer adjusting an unmarked Quantity == 1 line first, then any Quantity == 1 line,
            // so Price * Quantity === Amount stays exact under FFD 1.2 without disturbing marked prices when avoidable.
            $singleUnmarkedIdx = null;
            $singleAnyIdx      = null;
            foreach ($items as $idx => $item) {
                if ((float)$item['Quantity'] == 1.0 && ((int)$item['Amount'] + $delta) >= 1) {
                    if ($singleAnyIdx === null || $isBetterCandidate($item, $items[$singleAnyIdx])) {
                        $singleAnyIdx = $idx;
                    }
                    if (empty($item['MarkCode'])) {
                        if ($singleUnmarkedIdx === null || $isBetterCandidate($item, $items[$singleUnmarkedIdx])) {
                            $singleUnmarkedIdx = $idx;
                        }
                    }
                }
            }
            $singleIdx = $singleUnmarkedIdx !== null ? $singleUnmarkedIdx : $singleAnyIdx;

            if ($singleIdx !== null) {
                $newAmount = (int)$items[$singleIdx]['Amount'] + $delta;
                $items[$singleIdx]['Amount'] = $newAmount;
                $items[$singleIdx]['Price']  = $newAmount;
            } else {
                // 2. Split the largest integer-quantity line (>= 2) into (qty - 1) + 1 so every line satisfies Price * Quantity === Amount
                $splitIdx = null;
                foreach ($items as $idx => $item) {
                    $q = (float)$item['Quantity'];
                    if ($q >= 2.0 && abs($q - round($q)) < 0.0001 && empty($item['MarkCode']) && ((int)$item['Amount'] + $delta) >= (int)round($q)) {
                        if ($splitIdx === null || $isBetterCandidate($item, $items[$splitIdx])) {
                            $splitIdx = $idx;
                        }
                    }
                }

                if ($splitIdx !== null) {
                    $orig    = $items[$splitIdx];
                    $qtyInt  = (int)round((float)$orig['Quantity']);
                    $newTot  = (int)$orig['Amount'] + $delta;
                    $unit    = max(1, (int)floor($newTot / $qtyInt));
                    $bulkAmt = $unit * ($qtyInt - 1);
                    $lastAmt = $newTot - $bulkAmt;

                    $bulkItem             = $orig;
                    $bulkItem['Quantity'] = $qtyInt - 1;
                    $bulkItem['Price']    = $unit;
                    $bulkItem['Amount']   = $bulkAmt;

                    $tailItem             = $orig;
                    $tailItem['Quantity'] = 1;
                    $tailItem['Price']    = $lastAmt;
                    $tailItem['Amount']   = $lastAmt;

                    array_splice($items, $splitIdx, 1, [$bulkItem, $tailItem]);
                } elseif ($delta > 0) {
                    // 3a. Positive delta fallback for fractional weight lines
                    $maxIdx = 0;
                    foreach ($items as $idx => $item) {
                        if ($idx !== $maxIdx && $isBetterCandidate($item, $items[$maxIdx])) {
                            $maxIdx = $idx;
                        }
                    }
                    $newAmount = max(1, (int)$items[$maxIdx]['Amount'] + $delta);
                    $items[$maxIdx]['Amount'] = $newAmount;
                    $qty = (float)$items[$maxIdx]['Quantity'];
                    $items[$maxIdx]['Price'] = ($qty == 1.0) ? $newAmount : max(1, (int)round($newAmount / $qty));
                } else {
                    // 3b. Iterative negative delta distribution across all lines with Amount > 1
                    // (unmarked lines first, largest Amount first, canonical tie-key deterministic fallback)
                    $remainingDrop = -$delta;
                    $indices = array_keys($items);
                    usort($indices, static function ($a, $b) use ($items, $itemTieKey): int {
                        $aMarked = !empty($items[$a]['MarkCode']) ? 1 : 0;
                        $bMarked = !empty($items[$b]['MarkCode']) ? 1 : 0;
                        if ($aMarked !== $bMarked) {
                            return $aMarked - $bMarked;
                        }
                        $amtCmp = (int)$items[$b]['Amount'] - (int)$items[$a]['Amount'];
                        if ($amtCmp !== 0) {
                            return $amtCmp;
                        }
                        return strcmp($itemTieKey($items[$a]), $itemTieKey($items[$b]));
                    });
                    foreach ($indices as $idx) {
                        if ($remainingDrop <= 0) {
                            break;
                        }
                        $curAmt    = (int)$items[$idx]['Amount'];
                        $qty       = (float)$items[$idx]['Quantity'];
                        $minLine   = ($qty >= 2.0 && abs($qty - round($qty)) < 0.0001) ? (int)round($qty) : 1;
                        $reducible = max(0, $curAmt - $minLine);
                        if ($reducible <= 0) {
                            continue;
                        }
                        $take      = min($reducible, $remainingDrop);
                        $newAmount = $curAmt - $take;
                        $items[$idx]['Amount'] = $newAmount;
                        $items[$idx]['Price'] = ($qty == 1.0) ? $newAmount : max(1, (int)round($newAmount / $qty));
                        $remainingDrop -= $take;
                    }
                }
            }
        }

        // Guarantee Price * Quantity === Amount on every non-marked integer-quantity line (strict FFD 1.2 compliance).
        // Uses balanced (qty - rem) * unit + rem * (unit + 1) split so unit prices differ by at most 1 kopek.
        $normalized = [];
        foreach ($items as $item) {
            $q   = (float)$item['Quantity'];
            $amt = (int)$item['Amount'];
            if ($q >= 2.0 && abs($q - round($q)) < 0.0001 && empty($item['MarkCode'])) {
                $qtyInt = (int)round($q);
                if ((int)$item['Price'] * $qtyInt !== $amt && $amt >= $qtyInt) {
                    $unit = (int)floor($amt / $qtyInt);
                    $rem  = $amt - ($unit * $qtyInt);
                    if ($rem === 0) {
                        $item['Price'] = $unit;
                        $normalized[]  = $item;
                    } else {
                        $lowQty = $qtyInt - $rem;
                        $bulkItem             = $item;
                        $bulkItem['Quantity'] = $lowQty;
                        $bulkItem['Price']    = $unit;
                        $bulkItem['Amount']   = $unit * $lowQty;

                        $tailItem             = $item;
                        $tailItem['Quantity'] = $rem;
                        $tailItem['Price']    = $unit + 1;
                        $tailItem['Amount']   = ($unit + 1) * $rem;

                        $normalized[] = $bulkItem;
                        $normalized[] = $tailItem;
                    }
                    continue;
                }
            }
            $normalized[] = $item;
        }

        return $normalized;
    }

    public static function detectMarkCodeType(string $code): string
    {
        $trimmed = trim($code);
        if (preg_match('/^[A-Z0-9]{2}-[0-9]{6}-[A-Z0-9]{10}$/i', $trimmed)) {
            return 'FUR';
        }
        if (strlen($trimmed) === 150 && preg_match('/^[A-Z0-9]+$/i', $trimmed)) {
            return 'EGAIS30';
        }
        if (strlen($trimmed) === 68 && preg_match('/^[A-Z0-9]+$/i', $trimmed)) {
            return 'EGAIS20';
        }
        if (preg_match('/^01\d{14}21/', $trimmed) || strlen($trimmed) > 29) {
            return 'GS1M';
        }
        return 'SHORT';
    }

    /**
     * Attaches T-Bank API v2 FFD 1.2 Chestny Znak fields (MarkProcessingMode, MarkCode, optional MarkQuantity).
     * Strictly guarantees FFD 1.2 compliance: never attaches MarkCode to a Quantity > 1 line without MarkQuantity.
     * Splits marked units into Quantity=1 lines (plus an unmarked remainder line if fewer codes than Quantity)
     * while preserving the exact total kopek sum.
     */
    private static function expandItemWithMarking(array $baseItem, array $markEntry): array
    {
        $rawCodes = isset($markEntry['codes']) && is_array($markEntry['codes']) ? $markEntry['codes'] : [];
        $codes = [];
        foreach ($rawCodes as $rawCode) {
            $cleaned = trim((string)$rawCode, " \t\r\n");
            if (strlen($cleaned) >= 6) {
                $codes[] = $cleaned;
            }
        }
        if (empty($codes)) {
            return [$baseItem];
        }

        $num = isset($markEntry['numerator']) ? (int)$markEntry['numerator'] : 0;
        $den = isset($markEntry['denominator']) ? (int)$markEntry['denominator'] : 0;
        $markQty = ($num > 0 && $den > 1 && $num < $den)
            ? ['Numerator' => $num, 'Denominator' => $den]
            : null;

        $baseQty     = max(0.001, (float)($baseItem['Quantity'] ?? 1));
        $totalAmount = max(1, (int)$baseItem['Amount']);

        // Cap excess DataMatrix codes to ordered integer quantity so extra codes never inflate item count
        $maxAssignableUnits = max(1, (int)floor($baseQty + 0.0001));
        if ($markQty === null && count($codes) > $maxAssignableUnits) {
            $codes = array_slice($codes, 0, $maxAssignableUnits);
        }

        // Single code for qty=1 or fractional unit with explicit MarkQuantity
        if (count($codes) === 1 && ($baseQty <= 1.0001 || $markQty !== null)) {
            $single = $baseItem;
            $single['MarkProcessingMode'] = '0';
            $single['MarkCode'] = [
                'MarkCodeType' => self::detectMarkCodeType($codes[0]),
                'Value'        => $codes[0],
            ];
            if ($markQty !== null) {
                $single['MeasurementUnit'] = '0';
                $single['MarkQuantity'] = $markQty;
            }
            return [$single];
        }

        // Strict FFD 1.2 split: each DataMatrix code MUST occupy its own Quantity=1 line.
        // If fewer codes than Quantity were supplied, keep the unmarked remainder on a separate clean line.
        $markedCount = count($codes);
        $unmarkedQty = max(0.0, $baseQty - $markedCount);
        $hasUnmarked = ($unmarkedQty > 0.0001);

        $totalUnitsForSplit = $hasUnmarked ? $baseQty : (float)$markedCount;
        $markedTotalKop = $hasUnmarked
            ? max($markedCount, min($totalAmount - 1, (int)round($totalAmount * ($markedCount / $totalUnitsForSplit))))
            : max($markedCount, $totalAmount);
        $unmarkedKop = $hasUnmarked ? max(1, $totalAmount - $markedTotalKop) : 0;

        $baseUnit  = (int)floor($markedTotalKop / $markedCount);
        $remainder = $markedTotalKop - ($baseUnit * $markedCount);

        $out = [];
        foreach ($codes as $idx => $code) {
            $lineAmount = $baseUnit + ($idx === $markedCount - 1 ? $remainder : 0);
            $splitItem = $baseItem;
            $splitItem['Price'] = $lineAmount;
            $splitItem['Quantity'] = 1;
            $splitItem['Amount'] = $lineAmount;
            $splitItem['MarkProcessingMode'] = '0';
            $splitItem['MarkCode'] = [
                'MarkCodeType' => self::detectMarkCodeType($code),
                'Value'        => $code,
            ];
            if ($markQty !== null) {
                $splitItem['MeasurementUnit'] = '0';
                $splitItem['MarkQuantity'] = $markQty;
            }
            $out[] = $splitItem;
        }

        if ($hasUnmarked && $unmarkedKop > 0) {
            $remItem = $baseItem;
            $remItem['Quantity'] = (abs($unmarkedQty - round($unmarkedQty)) < 0.0001) ? (int)round($unmarkedQty) : round($unmarkedQty, 3);
            $remItem['Amount']   = $unmarkedKop;
            $remItem['Price']    = ($remItem['Quantity'] == 1) ? $unmarkedKop : max(1, (int)round($unmarkedKop / $remItem['Quantity']));
            $out[] = $remItem;
        }

        return $out;
    }

    private function receiptWithContacts(string $ffdVersion, string $taxation, array $items, array $orderInfo): array
    {
        $email = trim((string)($orderInfo['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = (string)$this->config['fallback_email'];
        }

        $receipt = [
            'FfdVersion' => $ffdVersion,
            'Email'      => $email,
            'Taxation'   => $taxation,
            'Items'      => $items,
        ];

        $emailCompany = $this->resolveEmailCompany();
        if ($emailCompany !== null) {
            $receipt['EmailCompany'] = $emailCompany;
        }

        $rawTel = trim((string)($orderInfo['telephone'] ?? ''));
        $phone  = !empty($this->config['normalize_phone_e164'])
            ? $this->normalizePhone($rawTel)
            : ($rawTel !== '' ? $rawTel : null);
        if ($phone !== null) {
            $receipt['Phone'] = $phone;
        }

        return $receipt;
    }

    private function resolveEmailCompany(): ?string
    {
        $raw = trim((string)($this->config['email_company'] ?? ''));
        if ($raw !== '' && filter_var($raw, FILTER_VALIDATE_EMAIL)) {
            return $raw;
        }
        return null;
    }

    /**
     * Formats product name with optional model and OpenCart selected options strictly within 128 chars.
     * Reserves room for distinguishing suffix so options/model are preserved even on long product titles.
     */
    private function formatProductName(array $product): string
    {
        $maxLen = 128;
        $base   = $this->cleanText((string)($product['name'] ?? ''));
        if ($base === '') {
            $base = 'Товар';
        }

        $mode = (string)($this->config['item_name_mode'] ?? 'name_options');
        if (!in_array($mode, ['name', 'name_options', 'name_model', 'name_model_options'], true)) {
            $mode = 'name_options';
        }

        if ($mode === 'name') {
            return $this->truncateUtf8($base, $maxLen);
        }

        $suffixParts = [];

        if ($mode === 'name_model' || $mode === 'name_model_options') {
            $model = $this->cleanText((string)($product['model'] ?? ''));
            if ($model !== '') {
                $baseLower  = function_exists('mb_strtolower') ? mb_strtolower($base, 'UTF-8') : strtolower($base);
                $modelLower = function_exists('mb_strtolower') ? mb_strtolower($model, 'UTF-8') : strtolower($model);
                if (strpos($baseLower, $modelLower) === false) {
                    $suffixParts[] = '[' . $this->truncateUtf8($model, 32) . ']';
                }
            }
        }

        if (($mode === 'name_options' || $mode === 'name_model_options') && !empty($product['options']) && is_array($product['options'])) {
            $optChunks = [];
            foreach ($product['options'] as $opt) {
                $optType = strtolower((string)($opt['type'] ?? ''));
                if ($optType === 'file') {
                    continue;
                }
                $optName = $this->cleanText((string)($opt['name'] ?? ''));
                $optVal  = $this->cleanText((string)($opt['value'] ?? ''));
                if ($optVal === '') {
                    continue;
                }
                if ($this->utf8Len($optVal) > 40) {
                    $optVal = $this->truncateUtf8($optVal, 40);
                }
                $optChunks[] = ($optName !== '') ? ($optName . ': ' . $optVal) : $optVal;
            }
            if (!empty($optChunks)) {
                $suffixParts[] = '(' . implode(', ', $optChunks) . ')';
            }
        }

        if (empty($suffixParts)) {
            return $this->truncateUtf8($base, $maxLen);
        }

        $suffix   = implode(' ', $suffixParts);
        $combined = $base . ' ' . $suffix;
        if ($this->utf8Len($combined) <= $maxLen) {
            return $combined;
        }

        $maxSuffixLen = 60;
        if ($this->utf8Len($suffix) > $maxSuffixLen) {
            $closesParen = (substr($suffix, -1) === ')');
            $cutLen = $maxSuffixLen - ($closesParen ? 2 : 1);
            $suffixHead = function_exists('mb_substr')
                ? rtrim(mb_substr($suffix, 0, $cutLen, 'UTF-8'))
                : rtrim(substr($suffix, 0, $cutLen));
            $suffix = $suffixHead . '…' . ($closesParen ? ')' : '');
        }

        $allowedBaseLen = max(8, $maxLen - $this->utf8Len($suffix) - 1);
        $trimmedBase    = $this->truncateUtf8($base, $allowedBaseLen);
        return $this->truncateUtf8($trimmedBase . ' ' . $suffix, $maxLen);
    }

    private function cleanText(string $text): string
    {
        $clean = trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$clean);
        $clean = preg_replace('/\s+/u', ' ', (string)$clean);
        return trim((string)$clean);
    }

    private function utf8Len(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    private function truncateUtf8(string $text, int $maxLen): string
    {
        if ($this->utf8Len($text) <= $maxLen) {
            return $text;
        }
        $sliceLen = max(1, $maxLen - 1);
        $head = function_exists('mb_substr')
            ? rtrim(mb_substr($text, 0, $sliceLen, 'UTF-8'))
            : rtrim(substr($text, 0, $sliceLen));
        return ($head !== '' ? $head : 'Товар') . '…';
    }

    private function sanitizeName(string $name): string
    {
        $clean = $this->cleanText($name);
        if ($clean === '') {
            return 'Товар';
        }
        return $this->truncateUtf8($clean, 128);
    }

    private function normalizePhone(string $rawPhone): ?string
    {
        $digits = preg_replace('/\D+/', '', $rawPhone);
        if (strlen((string)$digits) === 11 && strpos((string)$digits, '8') === 0) {
            $digits = '7' . substr((string)$digits, 1);
        } elseif (strlen((string)$digits) === 10) {
            $digits = '7' . $digits;
        }

        if (strlen((string)$digits) >= 11 && strlen((string)$digits) <= 15) {
            return '+' . $digits;
        }

        return null;
    }
}
