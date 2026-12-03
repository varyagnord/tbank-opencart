<?php
/** Exercises the refund controller and bank payloads with an in-process HTTPS fixture. */
// The in-process HTTPS fixture must receive every request, including on hosts with cURL installed.
if (function_exists('curl_init')) {
    passthru(escapeshellarg(PHP_BINARY) . ' -d disable_functions=curl_init ' . escapeshellarg(__FILE__), $status);
    exit($status);
}
define('DIR_SYSTEM', dirname(__DIR__) . '/upload/system/');
define('DB_PREFIX', 'qa_');

class Controller
{
    public $config, $currency, $db, $load, $request, $response, $user;
    public $model_extension_payment_tbank, $model_localisation_order_status, $model_sale_order;
}
require DIR_SYSTEM . '../admin/controller/extension/payment/tbank.php';
require DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';

final class RefundBankFixture
{
    public const PAYMENT_ID = '123456789';
    public static $requests = [];
    public static $responses = [];
    public $context;
    private $body;
    private $offset = 0;

    public function stream_open($url, $mode, $options, &$openedPath)
    {
        verifyRefund(in_array(basename($url), ['Cancel', 'GetState'], true), 'Unexpected bank endpoint');
        verifyRefund(self::$responses !== [], 'Unexpected bank call');
        $http = stream_context_get_options($this->context)['http'];
        $request = json_decode($http['content'], true);
        verifyRefund($http['method'] === 'POST' && $request['PaymentId'] === self::PAYMENT_ID && !empty($request['Token']), 'Unexpected bank request');
        self::$requests[] = $request;
        $this->body = json_encode(array_shift(self::$responses));
        return true;
    }

    public function stream_stat() { return []; }
    public function stream_eof() { return $this->offset >= strlen($this->body); }
    public function stream_read($count)
    {
        $chunk = substr($this->body, $this->offset, $count);
        $this->offset += strlen($chunk);
        return $chunk;
    }
}

final class RefundOrderFixture
{
    public $transaction = [
        'order_id' => 42, 'payment_id' => RefundBankFixture::PAYMENT_ID, 'amount' => 104000,
        'confirmed_amount' => 104000, 'status' => 'CONFIRMED', 'refunded_amount' => 0,
    ];
    public $output;
    public $fiscal = true;
    private $locked = false;

    public function get($key)
    {
        return [
            'config_store_id' => 0, 'config_currency' => 'RUB',
            'payment_tbank_terminal_key' => '12345DEMO', 'payment_tbank_secret_key' => 'fixture',
            'payment_tbank_environment' => 'production_tbank', 'payment_tbank_ssl_mode' => 'system',
            'payment_tbank_fiscal_enabled' => $this->fiscal, 'payment_tbank_closing_receipt_mode' => 'manual',
        ][$key] ?? null;
    }
    public function has($key) { return $this->get($key) !== null; }
    public function model($route) {}
    public function getSymbolRight($currency) { return '₽'; }
    public function getSymbolLeft($currency) { return ''; }
    public function hasPermission($permission, $route) { return true; }
    public function addHeader($header) {}
    public function setOutput($output) { $this->output = json_decode($output, true); }
    public function ensureClosingReceiptColumn() {}
    public function getTransactionByPaymentId($id) { return $this->transaction; }
    public function acquireAdvisoryLock($key, $seconds)
    {
        verifyRefund(!$this->locked && $key === 'tbank_wh_' . RefundBankFixture::PAYMENT_ID, 'Missing per-payment lock');
        return $this->locked = true;
    }
    public function releaseAdvisoryLock($key) { $this->locked = false; }
    public function updateTransaction($paymentId, $values)
    {
        verifyRefund($this->locked, 'Refund balance updated outside payment lock');
        $this->transaction = array_replace($this->transaction, $values);
    }
    public function getOrder($id) { return ['store_id' => 0, 'payment_code' => 'tbank', 'total' => 1040, 'email' => 'buyer@example.invalid']; }
    public function getOrderProductsWithTaxClass($id)
    {
        return [['order_product_id' => 89, 'product_id' => 1855, 'name' => 'Товар', 'quantity' => 1, 'price' => 550, 'total' => 550]];
    }
    public function getOrderTotals($id)
    {
        return [
            ['code' => 'sub_total', 'value' => 550],
            ['code' => 'shipping', 'title' => 'Доставка', 'value' => 490],
            ['code' => 'total', 'value' => 1040],
        ];
    }
    public function getOrderVouchers($id) { return []; }
    public function getOrderStatuses() { return []; }
    public function getStockReconcileSnapshot() { return []; }
    public function addSilentOrderHistoryNote($orderId, $comment) {}
    public function markOrderSyncCompleted($paymentId, $status, $confirmed, $refunded) {}
    public function addLog($level, $method, $context, $orderId = 0, $paymentId = '') {}
}

function verifyRefund($condition, $case)
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
}

function refundRequest(RefundOrderFixture $fixture, string $endpoint, array $post = []): array
{
    $controller = new ControllerExtensionPaymentTbank();
    foreach (['config', 'currency', 'db', 'load', 'response', 'user', 'model_extension_payment_tbank', 'model_localisation_order_status', 'model_sale_order'] as $name) {
        $controller->$name = $fixture;
    }
    $controller->request = (object)[
        'server' => ['REQUEST_METHOD' => 'POST', 'SERVER_PROTOCOL' => 'HTTP/1.1'],
        'post' => $post + ['operation' => 'cancel', 'action' => 'cancel', 'payment_id' => RefundBankFixture::PAYMENT_ID],
    ];
    $controller->$endpoint();
    return $fixture->output;
}

function selectRefundRows(RefundOrderFixture $fixture, array $rows, int $remaining, array $extra = []): array
{
    $state = refundRequest($fixture, 'transactionItems');
    return refundRequest($fixture, 'transactionAction', $extra + [
        'mode' => 'items', 'refund_source' => $state['transaction']['refund_source'],
        'selected_items' => json_encode(['items' => $rows]),
        'expected_remaining_kop' => $remaining,
    ]);
}

function returnShipping(RefundOrderFixture $fixture, int $remaining): array
{
    return selectRefundRows($fixture, [['order_product_id' => 2, 'quantity' => 1]], $remaining);
}

verifyRefund(stream_wrapper_unregister('https') && stream_wrapper_register('https', RefundBankFixture::class), 'Could not isolate bank traffic');
try {
    $fixture = new RefundOrderFixture();
    require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
    $line = ['Name' => 'Товар из чека', 'Price' => 55000, 'Quantity' => 1, 'Amount' => 55000,
        'PaymentMethod' => 'prepayment', 'Tax' => 'vat110', 'PaymentObject' => 'commodity', 'MeasurementUnit' => 'шт'];
    $shipping = array_replace($line, ['Name' => 'Доставка', 'Price' => 49000, 'Amount' => 49000, 'PaymentObject' => 'service']);
    $source = ['FfdVersion' => '1.2', 'Taxation' => 'osn', 'Items' => [$line, $shipping], 'Email' => 'old@example.invalid'];
    $fixture->transaction['sale_refund_receipt'] = TbankReceiptBuilder::refundSnapshot($source);
    verifyRefund(strpos($fixture->transaction['sale_refund_receipt'], 'old@example.invalid') === false, 'Snapshot contains customer contacts');
    $partial = clone $fixture;
    $partial->transaction['status'] = 'PARTIAL_REFUNDED';
    $partial->transaction['refunded_amount'] = 49000;
    $beforeCalls = count(RefundBankFixture::$requests);
    $preview = refundRequest($partial, 'transactionItems', ['operation' => 'closing_receipt']);
    $send = refundRequest($partial, 'transactionAction', ['action' => 'closing_receipt', 'mode' => 'full']);
    verifyRefund(!$preview['success'] && !$send['Success'] && $preview['error'] === TbankReceiptBuilder::PARTIAL_REFUND_CLOSING_MESSAGE
        && $send['error'] === $preview['error'] && $beforeCalls === count(RefundBankFixture::$requests), 'Stale closing form must stop before calling the bank');
    $fixture->fiscal = false; // The sale had a receipt; disabling the store setting later must not suppress a refund receipt.
    $initial = refundRequest($fixture, 'transactionItems');
    verifyRefund($initial['transaction']['refund_itemized'] && $initial['items'][1]['line_total_kop'] === 49000, 'Initial shipping is not available');
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'PARTIAL_REFUNDED', 'NewAmount' => 55000];
    $firstReply = returnShipping($fixture, 104000);
    verifyRefund($firstReply['Success'], 'First shipping refund failed: ' . ($firstReply['Message'] ?? $firstReply['error'] ?? ''));
    $sent = RefundBankFixture::$requests[0];
    verifyRefund($sent['Amount'] === 49000 && $sent['Receipt']['Items'] === [$shipping] && $sent['Receipt']['Taxation'] === 'osn' && $sent['Receipt']['Payments']['Electronic'] === 49000, 'Shipping refund receipt includes other positions');

    $next = refundRequest($fixture, 'transactionItems');
    verifyRefund($next['transaction']['refund_itemized'] && $next['transaction']['remaining_kop'] === 55000
        && !$next['shipping']['available'] && array_column($next['items'], 'order_product_id') === [1], 'Returned shipping is present in the new modal');
    verifyRefund(!returnShipping($fixture, 104000)['Success'], 'A stale refund dialog was accepted');
    verifyRefund(!returnShipping($fixture, 55000)['Success'] && count(RefundBankFixture::$requests) === 1,
        'A duplicate shipping refund reached the bank despite fitting the payment balance');

    $legacy = clone $fixture;
    unset($legacy->transaction['refund_balance_json']);
    $unknown = refundRequest($legacy, 'transactionItems');
    verifyRefund(!$unknown['transaction']['refund_itemized'] && $unknown['transaction']['refund_blocked'] && $unknown['items'] === [],
        'Unknown refund composition was inferred with fiscalization enabled');
    unset($legacy->transaction['sale_refund_receipt']);
    $legacy->fiscal = false;
    $unknown = refundRequest($legacy, 'transactionItems');
    verifyRefund(!$unknown['transaction']['refund_itemized'] && !$unknown['transaction']['refund_blocked'] && $unknown['items'] === [],
        'Unknown composition should still support an amount-only refund without fiscalization');

    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'REFUNDED', 'NewAmount' => 0];
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'REFUNDED', 'Amount' => 0];
    verifyRefund(refundRequest($fixture, 'transactionAction', ['mode' => 'full', 'expected_remaining_kop' => 55000])['Success'],
        'Refunding the remainder failed');
    $sent = RefundBankFixture::$requests[1];
    verifyRefund($sent['Amount'] === 55000 && array_column($sent['Receipt']['Items'], 'Name') === ['Товар из чека'], 'Final receipt includes previously refunded shipping');
    $last = refundRequest($fixture, 'transactionItems');
    verifyRefund($last['transaction']['remaining_kop'] === 0 && $last['items'] === [] && !$last['shipping']['available'], 'Fully refunded order has selectable positions');

    $upgraded = new RefundOrderFixture();
    $upgraded->fiscal = false;
    $original = refundRequest($upgraded, 'transactionItems');
    $returned = TbankRefundItems::select($original, [], true, false);
    $upgraded->transaction['refund_balance_json'] = TbankRefundItems::record($original, 'refund', $original, $returned, 49000);
    $upgraded->transaction['refunded_amount'] = 49000;
    $upgraded->transaction['status'] = 'PARTIAL_REFUNDED';
    $oldSource = $source;
    $oldSource['Items'][0]['Name'] = 'Товар';
    $upgraded->transaction['fiscal_receipt_json'] = TbankReceiptBuilder::snapshotForClosing($oldSource, false);
    $migrated = refundRequest($upgraded, 'transactionItems');
    verifyRefund($migrated['transaction']['refund_itemized'] && array_column($migrated['items'], 'name') === ['Товар'], 'An identifiable pre-upgrade refund lost its remaining item');
    $upgraded->transaction['fiscal_receipt_json'] = TbankReceiptBuilder::snapshotForClosing($source, false);
    verifyRefund(!refundRequest($upgraded, 'transactionItems')['transaction']['refund_itemized'], 'Ambiguous old line identity was guessed');

    $marked = new RefundOrderFixture();
    $code = "010123456789012321ABC\x1D93test";
    $markedLine = array_replace($line, ['Name' => 'Одинаковое название', 'PaymentMethod' => 'full_payment', 'Tax' => 'vat10',
        'MarkProcessingMode' => '0', 'MarkCode' => ['MarkCodeType' => 'GS1M', 'Value' => $code]]);
    $other = array_replace($markedLine, ['Amount' => 49000, 'Price' => 49000, 'MarkCode' => ['MarkCodeType' => 'GS1M', 'Value' => '010123456789012321XYZ']]);
    $marked->transaction['closing_receipt_sent'] = 1;
    $marked->transaction['marking_data'] = json_encode([89 => ['codes' => [$code, $other['MarkCode']['Value']]]]);
    $marked->transaction['closing_refund_receipt'] = TbankReceiptBuilder::refundSnapshot(array_replace($source, ['Items' => [$markedLine, $other]]));
    $row = [['order_product_id' => 1, 'quantity' => 1]];
    $requestCount = count(RefundBankFixture::$requests);
    verifyRefund(!selectRefundRows($marked, $row, 104000, ['marking_json' => '{"89":{"codes":["another-code"]}}'])['Success'], 'Foreign mark accepted');
    verifyRefund(!selectRefundRows($marked, $row, 104000, ['refund_source' => 'old'])['Success'], 'Expired fiscal source accepted');
    verifyRefund(!selectRefundRows($marked, [['order_product_id' => 1, 'quantity' => 0.5]], 104000)['Success'], 'Partial sale of a marked unit accepted');
    verifyRefund(!refundRequest($marked, 'transactionAction', ['mode' => 'custom', 'amount_rub' => '10'])['Success'], 'Unattributed discount on a marked unit accepted');
    verifyRefund(count(RefundBankFixture::$requests) === $requestCount, 'Rejected requests reached the bank');
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'PARTIAL_REFUNDED', 'NewAmount' => 49000];
    verifyRefund(selectRefundRows($marked, $row, 104000)['Success'], 'Marked item refund failed');
    verifyRefund(end(RefundBankFixture::$requests)['Receipt']['Items'] === [$markedLine], 'Codes, price or VAT did not match the selected marked unit');
    verifyRefund(json_decode($marked->transaction['refunded_marking_data'], true)[89]['codes'] === [$code], 'Marked returns audit disagrees with transmitted receipt');
    verifyRefund(!selectRefundRows($marked, $row, 49000)['Success'], 'Returned marked item became available again');

    $custom = new RefundOrderFixture();
    $custom->transaction['sale_refund_receipt'] = TbankReceiptBuilder::refundSnapshot($source);
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'PARTIAL_REFUNDED', 'NewAmount' => 93600];
    verifyRefund(refundRequest($custom, 'transactionAction', ['mode' => 'custom', 'amount_rub' => '104'])['Success'], 'Compensation failed');
    $actual = end(RefundBankFixture::$requests)['Receipt']['Items'];
    $left = refundRequest($custom, 'transactionItems')['items'];
    foreach ($actual as $i => $item) {
        verifyRefund($item['Name'] === $source['Items'][$i]['Name'] && !isset($item['_refund_line'])
            && $item['Amount'] + $left[$i]['line_total_kop'] === $source['Items'][$i]['Amount'], 'Compensation attribution or payload incorrect');
    }
    $nextAmount = $left[0]['line_total_kop'];
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'PARTIAL_REFUNDED', 'NewAmount' => 93600 - $nextAmount];
    verifyRefund(selectRefundRows($custom, $row, 93600)['Success'] && end(RefundBankFixture::$requests)['Receipt']['Items'][0]['Price'] === $nextAmount,
        'Product refund after compensation used its original sale price again');
    $fee = new RefundOrderFixture();
    $document105 = ['FfdVersion' => '1.05', 'Taxation' => 'usn_income_outcome', 'Items' => [
        ['Name' => 'Детали', 'Price' => 50000, 'Quantity' => 2, 'Amount' => 100000, 'Tax' => 'none', 'PaymentMethod' => 'full_payment', 'PaymentObject' => 'commodity'],
        ['Name' => 'Комиссия', 'Price' => 4000, 'Quantity' => 1, 'Amount' => 4000, 'Tax' => 'vat5', 'PaymentMethod' => 'full_payment', 'PaymentObject' => 'service'],
    ]];
    $fee->transaction['sale_refund_receipt'] = TbankReceiptBuilder::refundSnapshot($document105);
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'PARTIAL_REFUNDED', 'NewAmount' => 100000];
    verifyRefund(selectRefundRows($fee, [['order_product_id' => 2, 'quantity' => 1]], 104000)['Success'], 'Fee refund failed');
    $sent = end(RefundBankFixture::$requests);
    verifyRefund($sent['Receipt']['Items'] === [$document105['Items'][1]] && $sent['Receipt']['FfdVersion'] === '1.05'
        && !isset($sent['Receipt']['Payments']), 'Fee payload changed the original FFD 1.05 line');
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'PARTIAL_REFUNDED', 'NewAmount' => 50000];
    verifyRefund(selectRefundRows($fee, $row, 100000)['Success'] && end(RefundBankFixture::$requests)['Receipt']['Items'][0]['Amount'] === 50000,
        'Partial quantity refund after fee did not preserve the original unit price');

    foreach (['AUTHORIZED', 'CONFIRMED'] as $status) {
        $mirror = new RefundOrderFixture();
        $mirror->transaction['status'] = $status;
        $mirror->transaction['sale_refund_receipt'] = TbankReceiptBuilder::refundSnapshot($source);
        RefundBankFixture::$responses[] = ['Success' => true, 'Status' => $status === 'CONFIRMED' ? 'REFUNDED' : 'REVERSED', 'NewAmount' => 0];
        verifyRefund(refundRequest($mirror, 'transactionAction', ['mode' => 'full'])['Success'], 'Full cancel failed');
        $sent = end(RefundBankFixture::$requests);
        verifyRefund(!isset($sent['Receipt']) && !isset($sent['Amount']), 'Unexpected receipt or amount on bank-mirrored refund or void');
    }

    $fault = new RefundOrderFixture();
    $fault->transaction['sale_refund_receipt'] = TbankReceiptBuilder::refundSnapshot($source);
    RefundBankFixture::$responses[] = ['Success' => true, 'PaymentId' => 'wrong-id', 'Status' => 'PARTIAL_REFUNDED', 'NewAmount' => 55000];
    verifyRefund(!returnShipping($fault, 104000)['Success'] && $fault->transaction['refunded_amount'] === 0
        && $fault->transaction['reconcile_required'] === 1, 'Unrelated gateway response booked a refund');
    verifyRefund(!returnShipping($fault, 104000)['Success'], 'Ambiguous payment could be retried without reconciliation');
    $fault->transaction['terminal_key'] = 'different';
    verifyRefund(strpos(refundRequest($fault, 'transactionItems')['transaction']['refund_blocked'], 'терминал') !== false, 'Wrong terminal accepted');
    $tooMany = array_replace($source, ['Items' => array_fill(0, 101, $line)]);
    verifyRefund(!TbankReceiptBuilder::validateReceiptTotals($tooMany, 101 * 55000)['valid'], 'Exceeded the bank limit after line splitting');
    $paid = [
        'items' => [
            ['order_product_id' => 1, 'quantity' => 3, 'line_total_kop' => 1000],
            ['order_product_id' => 2, 'quantity' => 1, 'line_total_kop' => 333],
        ],
        'shipping' => ['available' => false, 'amount_kop' => 0],
        'fee' => ['available' => true, 'amount_kop' => 40],
    ];
    $first = TbankRefundItems::select($paid, [1 => 1], false, true);
    verifyRefund(TbankRefundItems::total($first) === 373, 'Incorrect prorated unit or fee');
    $saved = TbankRefundItems::record($paid, 'refund', $paid, $first, 373);
    $left = TbankRefundItems::remaining($paid, 'refund', 373, $saved);
    verifyRefund($left['items'][0]['quantity'] === 2.0 && $left['items'][0]['line_total_kop'] === 667
        && $left['items'][1]['line_total_kop'] === 333 && !$left['fee']['available'], 'Residual quantities, identical-price position or fee is wrong');
    verifyRefund(TbankRefundItems::select($left, [1 => 3, 2 => 1], false, false) === null, 'Stale product quantity was accepted');
    verifyRefund(TbankRefundItems::select($left, [2 => 1], false, true) === null, 'Stale fee was accepted');
    verifyRefund(TbankRefundItems::remaining($paid, 'refund', 400, $saved) === null, 'External refund incorrectly preserved itemized availability');
    verifyRefund(TbankRefundItems::remaining($paid, 'hold', 373, $saved) === null, 'Captured refund balance was reused for a hold');
    echo "Itemized refunds, duplicate and stale selections, legacy refunds, fiscal receipts and balance invariants passed.\n";
} finally {
    stream_wrapper_restore('https');
}
