<?php
/** Exercises the refund controller and bank payloads with an in-process HTTPS fixture. */
// The in-process HTTPS fixture must receive every request, including on hosts with cURL installed.
if (function_exists('curl_init')) {
    passthru(escapeshellarg(PHP_BINARY) . ' -d disable_functions=curl_init ' . escapeshellarg($_SERVER['SCRIPT_FILENAME']), $status);
    exit($status);
}
define('DIR_SYSTEM', dirname(__DIR__, 2) . '/upload/system/');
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
    public static $methods = [];
    public $context;
    private $body;
    private $offset = 0;

    public function stream_open($url, $mode, $options, &$openedPath)
    {
        verifyRefund(in_array(basename($url), ['Cancel', 'GetState', 'Confirm', 'SendClosingReceipt'], true), 'Unexpected bank endpoint');
        verifyRefund(self::$responses !== [], 'Unexpected bank call');
        $http = stream_context_get_options($this->context)['http'];
        $request = json_decode($http['content'], true);
        verifyRefund($http['method'] === 'POST' && $request['PaymentId'] === self::PAYMENT_ID && !empty($request['Token']), 'Unexpected bank request');
        self::$methods[] = basename($url);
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
        'order_id' => 42, 'terminal_key' => '12345DEMO', 'payment_id' => RefundBankFixture::PAYMENT_ID, 'amount' => 104000,
        'confirmed_amount' => 104000, 'status' => 'CONFIRMED', 'refunded_amount' => 0,
    ];
    public $output;
    public $fiscal = true;
    public $shipping = true;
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
    public function escape($value) { return addslashes($value); }
    public function query($sql) {
        verifyRefund(strpos($sql, 'setting') !== false, 'Unexpected fixture query');
        return (object)['rows' => []];
    }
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
    public function getOrder($id) { return ['store_id' => 0, 'payment_code' => 'tbank', 'total' => $this->shipping ? 1040 : 550, 'email' => 'buyer@example.invalid']; }
    public function getOrderProductsWithTaxClass($id)
    {
        return [['order_product_id' => 89, 'product_id' => 1855, 'name' => 'Товар', 'quantity' => 1, 'price' => 550, 'total' => 550]];
    }
    public function getOrderTotals($id)
    {
        $totals = [['code' => 'sub_total', 'value' => 550]];
        if ($this->shipping) {
            $totals[] = ['code' => 'shipping', 'title' => 'Доставка', 'value' => 490];
        }
        $totals[] = ['code' => 'total', 'value' => $this->shipping ? 1040 : 550];
        return $totals;
    }
    public function getOrderVouchers($id) { return []; }
    public function getOrderStatuses() { return []; }
    public function getStockReconcileSnapshot() { return []; }
    public function addSilentOrderHistoryNote($orderId, $comment) {}
    public function markOrderSyncCompleted($paymentId, $status, $confirmed, $refunded)
    {
        $this->updateTransaction($paymentId, ['order_sync_status' => $status, 'order_sync_confirmed' => $confirmed,
            'order_sync_refunded' => $refunded, 'reconcile_required' => 0]);
    }
    public function addLog($level, $method, $context, $orderId = 0, $paymentId = '') {}
}

function verifyRefund($condition, $case)
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
}

function refundRequest(RefundOrderFixture $fixture, string $endpoint, array $post = [], $db = null): array
{
    $controller = new ControllerExtensionPaymentTbank();
    foreach (['config', 'currency', 'db', 'load', 'response', 'user', 'model_extension_payment_tbank', 'model_localisation_order_status', 'model_sale_order'] as $name) {
        $controller->$name = $fixture;
    }
    if ($db !== null) {
        $controller->db = $db;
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
