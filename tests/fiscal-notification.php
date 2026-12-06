<?php
/** Run with PHP CLI. TBANK_TEST_UPLOAD can point at a generated OpenCart installation tree. */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$upload = getenv('TBANK_TEST_UPLOAD') ?: dirname(__DIR__) . '/upload';
define('VERSION', getenv('TBANK_TEST_OC_VERSION') ?: '3.0.3.8');
define('DIR_SYSTEM', $upload . '/system/');
define('DB_PREFIX', 'qa_');
define('TBANK_MARKING_KEY', 'local-fiscal-fixture-key');
require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';

class Controller {
    public $model_checkout_order, $model_extension_payment_tbank, $model_payment_tbank, $model_extension_tbank_payment_tbank;
    public $request, $response, $config, $load, $db;
}
class Model { public $config, $db; }

class FiscalFixtureModel {
    public $tx;
    public $logs = [];
    public function getTransactionByPaymentId($id) { return $this->tx; }
    public function getOrder($id) { return ['store_id' => 0]; }
    public function addLog($level, $method, $context, $order, $payment) {
        $this->logs[] = [$level, $method, $context, $order, $payment];
    }
    public function model($route) {}
    public function ensureClosingReceiptColumn() { return true; }
    public function acquireAdvisoryLock($key, $wait) { return true; }
    public function releaseAdvisoryLock($key) {}

    // The test fails immediately on any call that would change order, payment or stock.
}

class FiscalFixtureConfig {
    public $values = ['config_store_id' => 0, 'payment_tbank_terminal_key' => 'DEMO-FIXTURE',
        'payment_tbank_secret_key' => 'fixture-password', 'payment_tbank_ssl_mode' => 'system',
        'payment_tbank_logging_enabled' => true];
    public function get($key) {
        $key = preg_replace('/^tbank_/', 'payment_tbank_', $key);
        return isset($this->values[$key]) ? $this->values[$key] : null;
    }
    public function has($key) { return $this->get($key) !== null; }
}

class FiscalFixtureResponse {
    public $body;
    public function addHeader($header) {}
    public function setOutput($body) { $this->body = $body; }
}

function expectFiscal($actual, $expected, $message) {
    if ($actual !== $expected) {
        throw new RuntimeException($message . ': ' . var_export($actual, true));
    }
}

$route = 'extension/payment/tbank.php';
$controllerClass = 'ControllerExtensionPaymentTbank';
$modelClass = 'ModelExtensionPaymentTbank';
if (version_compare(VERSION, '4.0', '>=')) {
    define('DIR_EXTENSION', dirname($upload) . '/');
    class_alias('Controller', 'Opencart\System\Engine\Controller');
    class_alias('Model', 'Opencart\System\Engine\Model');
    $route = 'payment/tbank.php';
    $controllerClass = 'Opencart\Catalog\Controller\Extension\Tbank\Payment\Tbank';
    $modelClass = 'Opencart\Catalog\Model\Extension\Tbank\Payment\Tbank';
} elseif (!is_file($upload . '/catalog/controller/' . $route)) {
    $route = 'payment/tbank.php';
    $controllerClass = 'ControllerPaymentTbank';
    $modelClass = 'ModelPaymentTbank';
}
require_once $upload . '/catalog/controller/' . $route;
require_once $upload . '/catalog/model/' . $route;
$handler = new $controllerClass();
$model = new FiscalFixtureModel();
$handler->model_extension_payment_tbank = $handler->model_payment_tbank = $handler->model_checkout_order = $handler->load = $model;
$handler->model_extension_tbank_payment_tbank = $model;
$handler->request = (object)['server' => ['REQUEST_METHOD' => 'POST']];
$handler->response = new FiscalFixtureResponse();
$handler->config = new FiscalFixtureConfig();
$handler->db = new FiscalFixtureDb();

$tx = ['payment_id' => '90000000001', 'order_id' => 42, 'terminal_key' => 'DEMO-FIXTURE',
    'tbank_order_id' => '42_1700000000', 'amount' => 100000, 'amount_mode' => 'order',
    'status' => 'CONFIRMED', 'closing_receipt_sent' => 0, 'confirmed_amount' => 100000, 'refunded_amount' => 0];
$receipt = ['Items' => [['PaymentMethod' => 'full_payment']], 'Payments' => [['AdvancePayment' => 100000]],
    'Email' => 'private@example.invalid'];
$event = ['Amount' => 100000, 'TerminalKey' => 'DEMO-FIXTURE', 'OrderId' => '42_1700000000',
    'Success' => true, 'Status' => 'RECEIPT', 'PaymentId' => '90000000001', 'ErrorCode' => '0',
    'ErrorMessage' => '', 'FiscalNumber' => 18, 'ShiftNumber' => 7, 'ReceiptDatetime' => '2026-01-01T10:00:00',
    'FnNumber' => '7281440501255111', 'EcrRegNumber' => '0007842449046123', 'FiscalDocumentNumber' => 24,
    'FiscalDocumentAttribute' => '3891234567', 'Type' => 'sell', 'Ofd' => 'Sample OFD',
    'Url' => 'https://example.invalid/private-receipt', 'QrCodeUrl' => 'https://example.invalid/private-qr',
    'CalculationPlace' => 'example.invalid', 'CashierName' => 'Private name', 'SettlePlace' => 'Private place',
    'Receipt' => $receipt];
// Known independent SHA-256 vector over the root scalars, including URLs and bool, excluding Receipt.
$event['Token'] = 'baa465be15c171c7481d57f8f9c927d641e5d1580f76ae5a59422a1b2dbb6b82';
$api = new TbankApi(['terminal_key' => 'DEMO-FIXTURE', 'secret_key' => 'fixture-password', 'ssl_mode' => 'system']);
$run = function ($payload, $local, $code, $body, $method) use ($handler, $model) {
    $model->logs = [];
    $model->tx = $local;
    $handler->request->post = $payload;
    $handler->webhook();
    expectFiscal(http_response_code(), $code, 'HTTP status');
    expectFiscal($handler->response->body, $body, 'Response');
    expectFiscal($model->tx, $local, 'Financial fields unchanged');
    expectFiscal(count($model->logs), 1, 'Only the intended event was logged');
    expectFiscal($model->logs[0][1], $method, 'Event');
    return $model->logs[0];
};
$details = ['Success' => true, 'ErrorCode' => '0', 'FnNumber' => '7281440501255111',
    'FiscalDocumentNumber' => '24', 'FiscalDocumentAttribute' => '3891234567'];
$good = ['INFO', 'WEBHOOK_RECEIPT', $details, 42, '90000000001'];
expectFiscal($run($event, $tx, 200, 'OK', 'WEBHOOK_RECEIPT'), $good, 'Only signed fiscal evidence was retained');
$storedDocuments = $handler->db->fiscalDocuments;
$document = $storedDocuments['7281440501255111-24'];
expectFiscal([$document['fn'], $document['fp'], $document['url'], $document['date'], $document['amount']],
    ['7281440501255111','3891234567',$event['Url'],$event['ReceiptDatetime'],'100000'], 'Webhook archived signed document fields');
expectFiscal(isset($document['kind']) || isset($document['Receipt']), false, 'Unsigned details never enter document archive');
$altered = $event;
$altered['Receipt'] = ['Email' => 'changed@example.invalid'];
expectFiscal($run($altered, $tx, 200, 'OK', 'WEBHOOK_RECEIPT'), $good, 'Unsigned nested receipt is ignored on redelivery');
$altered = $event;
$altered['FiscalDocumentNumber']++;
$run($altered, $tx, 403, 'INVALID_TOKEN', 'WEBHOOK_INVALID_TOKEN');
expectFiscal($handler->db->fiscalDocuments, $storedDocuments, 'Forged and nested changes did not affect the document');
$run($event, null, 503, 'PAYMENT_NOT_READY', 'WEBHOOK_RECEIPT_AWAITING_PAYMENT');
$run($event, array_replace($tx, ['amount_mode' => 'unverified_webhook']), 503, 'PAYMENT_NOT_READY', 'WEBHOOK_RECEIPT_AWAITING_PAYMENT');
$run($event, array_replace($tx, ['terminal_key' => 'ANOTHER']), 403, 'TERMINAL_MISMATCH', 'WEBHOOK_TERMINAL_MISMATCH');
$run($event, array_replace($tx, ['tbank_order_id' => '42_different']), 403, 'RECEIPT_IDENTITY_MISMATCH', 'WEBHOOK_RECEIPT_IDENTITY_MISMATCH');
$run($event, array_replace($tx, ['payment_id' => '90000000002']), 403, 'RECEIPT_IDENTITY_MISMATCH', 'WEBHOOK_RECEIPT_IDENTITY_MISMATCH');
$failure = array_replace($event, ['Success' => false, 'ErrorCode' => '9999', 'FnNumber' => [],
    'FiscalDocumentNumber' => 'private text', 'FiscalDocumentAttribute' => 1.5]);
unset($failure['OrderId']);
$failure['Token'] = $api->generateToken($failure);
expectFiscal($run($failure, $tx, 200, 'OK', 'WEBHOOK_RECEIPT'),
    ['WARNING', 'WEBHOOK_RECEIPT', ['Success' => false, 'ErrorCode' => '9999'], 42, '90000000001'],
    'Failure without OrderId is recorded without invalid fiscal fields');
$handler->config->values['payment_tbank_terminal_key'] = 'CURRENT-FIXTURE';
$handler->config->values['payment_tbank_secret_key'] = 'current-fixture-password';
$historyGroup = TbankStoreSettings::HISTORY_GROUP;
$historyKey = $historyGroup . '_' . substr(hash('sha256', 'DEMO-FIXTURE'), 0, 40);
require_once DIR_SYSTEM . 'library/tbank/TbankMarkingCredentials.php';
$handler->db->history[] = ['key' => $historyKey, 'serialized' => 0, 'value' => TbankMarkingCredentials::seal(
    json_encode(['terminal_key' => 'DEMO-FIXTURE', 'secret_key' => 'fixture-password', 'ssl_mode' => 'system']), 0, $historyGroup)];
$run($event, $tx, 200, 'OK', 'WEBHOOK_RECEIPT');
expectFiscal(array_values($handler->db->fiscalEvidence), [$details], 'Authenticated delivery from the former terminal was retained');
$forged = $event;
$forged['TerminalKey'] = 'CURRENT-FIXTURE';
$run($forged, $tx, 403, 'TERMINAL_MISMATCH', 'WEBHOOK_TERMINAL_MISMATCH');
$handler->config->values['payment_tbank_terminal_key'] = 'DEMO-FIXTURE';
$handler->config->values['payment_tbank_secret_key'] = 'fixture-password';
// Exercise the real model's storage path with both masking settings. A normal PAN scrubber
// would redact a valid 16-digit FN here and make the document impossible to look up.
class FiscalFixtureDb {
    public $lastPayload, $fiscalEvidence, $fiscalDocuments, $history = [];
    public function escape($value) { return addslashes($value); }
    public function query($sql) {
        if (strpos($sql, TbankStoreSettings::HISTORY_GROUP) !== false) {
            return (object)['rows' => $this->history];
        }
        if (preg_match("/.fiscal_documents_json. = '([^']*)'/", $sql, $docs)) {
            $this->fiscalDocuments = json_decode(stripslashes($docs[1]), true);
        }
        if (preg_match("/`fiscal_evidence_json` = '([^']*)'/", $sql, $evidence)) {
            $this->fiscalEvidence = json_decode(stripslashes($evidence[1]), true);
        }
        if (preg_match("/`payload` = '([^']*)'/", $sql, $match)) {
            $this->lastPayload = json_decode(stripslashes($match[1]), true);
        }
        return (object)['row' => []];
    }
}
$storage = new $modelClass();
$storage->config = $handler->config;
$storage->db = new FiscalFixtureDb();
foreach ([true, false] as $mask) {
    $storage->config->values['payment_tbank_mask_sensitive'] = $mask;
    $storage->addLog('INFO', 'WEBHOOK_RECEIPT', $event, 42, '90000000001');
    expectFiscal($storage->db->lastPayload, $details, 'Persisted fields with masking=' . (int)$mask);
}

class HoldNotificationFixtureModel extends FiscalFixtureModel {
    public $checkpoints = 0;
    public function acquireAdvisoryLock($key, $wait) { return true; }
    public function releaseAdvisoryLock($key) {}
    public function ensureClosingReceiptColumn() {}
    public function updateTransaction($payment, $fields) { $this->tx = array_replace($this->tx, $fields); }
    public function markOrderSyncCompleted($id, $status, $confirmed, $cancelled) {
        $this->tx['order_sync_status'] = $status;
        $this->tx['order_sync_confirmed'] = $confirmed;
        $this->tx['order_sync_refunded'] = $cancelled;
        $this->tx['reconcile_required'] = 0;
        $this->checkpoints++;
    }
}
$ledger = new HoldNotificationFixtureModel();
$ledger->tx = array_replace($tx, ['pay_type' => 'T', 'status' => 'AUTHORIZED', 'amount' => 104000,
    'confirmed_amount' => 0, 'released_amount' => 0, 'capture_receipt_review' => 0, 'sale_refund_receipt' => 'original']);
$handler->model_extension_payment_tbank = $handler->model_payment_tbank = $handler->model_checkout_order = $handler->load = $ledger;
$handler->model_extension_tbank_payment_tbank = $ledger;
foreach (['confirmed', 'partial_refund', 'refunded', 'authorized'] as $setting) {
    $handler->config->values['payment_tbank_order_status_' . $setting] = '0';
}
$notify = function ($status, $amount, $extra = [], $response = 'OK') use ($handler, $api) {
    $payload = array_replace(['Success' => true, 'ErrorCode' => '0', 'TerminalKey' => 'DEMO-FIXTURE',
        'PaymentId' => '90000000001', 'OrderId' => '42_1700000000', 'Status' => $status, 'Amount' => $amount], $extra);
    $payload['Token'] = $api->generateToken($payload);
    $handler->request->post = $payload;
    $handler->webhook();
    expectFiscal($handler->response->body, $response, $status . ' notification');
};
$notify('PARTIAL_REVERSED', 49000, ['NewAmount' => 55000]);
$notify('PARTIAL_REVERSED', 49000, ['NewAmount' => 55000]);
expectFiscal([$ledger->tx['released_amount'], $ledger->tx['refunded_amount'], $ledger->checkpoints],
    [49000, 0, 1], 'Duplicate partial release updates one hold checkpoint');
$ledger->tx['reconcile_required'] = 1;
$notify('AUTHORIZED', 104000);
expectFiscal($ledger->tx['reconcile_required'], 1, 'Stale hold delivery preserves pending reconciliation');
$notify('CONFIRMED', 55000);
expectFiscal([$ledger->tx['confirmed_amount'], $ledger->tx['released_amount'], $ledger->tx['refunded_amount'], $ledger->tx['capture_receipt_review']],
    [55000, 49000, 0, 1], 'Actual signed external confirmation separates capture, release and fiscal review');
$notify('REVERSED', 104000);
expectFiscal($ledger->tx['status'], 'CONFIRMED', 'A delayed full hold reversal cannot cancel captured funds');
$notify('PARTIAL_REFUNDED', 5000, ['NewAmount' => 50000, 'OrderId' => 'wrong'], 'PAYMENT_IDENTITY_MISMATCH');
expectFiscal($ledger->tx['refunded_amount'], 0, 'Different order on a signed notification is rejected');
$notify('PARTIAL_REFUNDED', 5000, ['NewAmount' => 50000]);
$notify('PARTIAL_REFUNDED', 5000, ['NewAmount' => 50000]);
expectFiscal([$ledger->tx['released_amount'], $ledger->tx['refunded_amount'], $ledger->checkpoints],
    [49000, 5000, 3], 'Repeated actual refund is independent of the earlier release');
echo "Fiscal notification authentication, identity, redelivery and state isolation passed.\n";
echo "Hold notifications, redelivery, capture and subsequent refunds passed.\n";
