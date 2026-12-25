<?php
require_once __DIR__ . '/Core/ItemBalance.php';

/** Tracks the composition of confirmed refunds separately from the bank's aggregate balance. */
final class TbankRefundItems extends \OpenCarter\Acquiring\Core\ItemBalance
{
    /** NULL is a pre-upgrade or unknown document. An empty string explicitly records a payment without a receipt. */
    public static function document(array $tx): ?string
    {
        if (in_array($tx['closing_receipt_state'] ?? '', ['accepted', 'accepted_review'], true)) {
            return null;
        }
        if (!empty($tx['closing_receipt_sent'])) {
            return $tx['closing_refund_receipt'] ?? null;
        }
        if (isset($tx['sale_refund_receipt'])) {
            return $tx['sale_refund_receipt'];
        }
        return !empty($tx['fiscal_receipt_json']) ? $tx['fiscal_receipt_json'] : null;
    }

    public static function receiptBreakdown(array $source, int $paidAmount): ?array
    {
        if (!in_array($source['FfdVersion'] ?? '', ['1.05', '1.2'], true) || empty($source['Taxation'])
            || empty($source['Items']) || !is_array($source['Items']) || count($source['Items']) > 100
            || !TbankReceiptBuilder::validateReceiptTotals($source, $paidAmount)['valid']) {
            return null;
        }
        $rows = [];
        $marks = [];
        foreach ($source['Items'] as $index => $line) {
            if ($index !== count($rows) || !is_string($line['Name'] ?? null) || $line['Name'] === '' || !isset($line['Tax'])) {
                return null;
            }
            $mark = (string)($line['MarkCode']['Value'] ?? '');
            if ($mark !== '' && isset($marks[$mark])) {
                return null;
            }
            if ($mark !== '') {
                $marks[$mark] = true;
            }
            $rows[] = [
                'order_product_id' => $index + 1,
                'name' => $line['Name'],
                'quantity' => $line['Quantity'],
                'unit_price_kop' => $line['Price'],
                'line_total_kop' => $line['Amount'],
                'vat_direct' => $line['Tax'],
                'vat_prepay' => $line['Tax'],
                'mark_code' => $mark,
                'measurement_unit' => $line['MeasurementUnit'] ?? '',
            ];
        }
        $empty = ['available' => false, 'amount_kop' => 0];
        return ['items' => $rows, 'shipping' => $empty, 'fee' => $empty,
            'discount_kop' => 0, 'paid_total_kop' => $paidAmount];
    }

    /** Bridge 3.12.5 ledgers only where each fiscal line has exactly one matching order line. */
    public static function matchOrderBalance(array $fiscal, array $original, array $left): ?array
    {
        $byId = array_column($left['items'], null, 'order_product_id');
        $matches = [];
        foreach ($original['items'] as $row) {
            $key = serialize([$row['name'], (float)$row['quantity'], (int)$row['line_total_kop']]);
            $matches[$key][] = $byId[$row['order_product_id']] ?? null;
        }
        foreach (['shipping', 'fee'] as $service) {
            if ($original[$service]['available']) {
                $key = serialize([$original[$service]['title'], 1.0, (int)$original[$service]['amount_kop']]);
                $amount = $left[$service]['amount_kop'];
                $matches[$key][] = $amount ? ['quantity' => 1, 'line_total_kop' => $amount] : null;
            }
        }
        $available = $fiscal;
        $available['items'] = [];
        foreach ($fiscal['items'] as $row) {
            $key = serialize([$row['name'], (float)$row['quantity'], (int)$row['line_total_kop']]);
            if (count($matches[$key] ?? []) !== 1 || !empty($row['mark_code'])) {
                return null;
            }
            $balance = $matches[$key][0];
            unset($matches[$key]);
            if ($balance !== null) {
                $row['quantity'] = $balance['quantity'];
                $row['line_total_kop'] = $balance['line_total_kop'];
                $available['items'][] = $row;
            }
        }
        return !$matches && self::total($available) === self::total($left) ? $available : null;
    }

    /** The same stable representation is used by storefront Init, admin and order-history capture. */
    public static function orderKey(array $order, array $products, array $totals, array $vouchers): string
    {
        $items = [];
        foreach ($products as $row) {
            $items[(int)$row['order_product_id']] = [TbankReceiptBuilder::orderProductIdentity($row), (float)$row['quantity'],
                (float)$row['total'], (float)($row['tax'] ?? 0), (float)($row['price'] ?? 0)];
        }
        ksort($items);
        $charges = [];
        foreach ($totals as $row) {
            $charges[] = [(string)$row['code'], (string)($row['title'] ?? ''), (float)$row['value']];
        }
        sort($charges);
        $credits = [];
        foreach ($vouchers as $row) {
            $credits[(int)$row['order_voucher_id']] = [(string)($row['description'] ?? ''), (float)$row['amount']];
        }
        ksort($credits);
        return hash('sha256', serialize([(float)$order['total'], (string)($order['currency_code'] ?? ''),
            (float)($order['currency_value'] ?? 0), $items, $charges, $credits]));
    }
}
