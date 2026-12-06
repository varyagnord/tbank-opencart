<?php
/** Uses a connection-local temporary MariaDB table. Same environment as tests/payment-attempts.php. */
if (PHP_SAPI !== 'cli') exit(1);
$core = rtrim((string)getenv('OC3_ROOT'), '/');
if (!is_file($core . '/system/library/db/mysqli.php') || !getenv('TBANK_TEST_DATABASE')) {
    fwrite(STDERR, "Set OC3_ROOT and TBANK_TEST_DATABASE.\n");
    exit(2);
}
require $core . '/system/library/db.php';
require $core . '/system/library/db/mysqli.php';
require dirname(__DIR__) . '/upload/system/library/tbank/TbankClosingReceipt.php';
require dirname(__DIR__) . '/upload/system/library/tbank/TbankReceiptBuilder.php';
define('DB_PREFIX', 'qa_fiscal_');
$db = new DB('mysqli', getenv('TBANK_TEST_HOST') ?: 'localhost', getenv('TBANK_TEST_USER') ?: 'root',
    (string)getenv('TBANK_TEST_PASSWORD'), getenv('TBANK_TEST_DATABASE'), (int)(getenv('TBANK_TEST_PORT') ?: 3306));
$table = DB_PREFIX . 'tbank_transaction';
$db->query("CREATE TEMPORARY TABLE `$table` (payment_id varchar(64) PRIMARY KEY,
    closing_receipt_state varchar(64) NOT NULL DEFAULT '', closing_receipt_sent tinyint NOT NULL DEFAULT 0,
    marking_data TEXT, closing_refund_receipt TEXT, date_modified DATETIME, closing_receipt_ref CHAR(32) NOT NULL DEFAULT '', fiscal_evidence_json MEDIUMTEXT)");
$gateway = new class {
    public $calls = 0;
    public $response;
    public function sendClosingReceipt($id, $receipt) {
        ++$this->calls;
        if ($this->response instanceof Throwable) throw $this->response;
        return $this->response;
    }
};
function checkFiscalDelivery($test, $description) {
    if (!$test) throw new RuntimeException($description);
}
$receipt = ['FfdVersion' => '1.2', 'Taxation' => 'osn', 'Email' => 'fixture@example.invalid',
    'Items' => [['Name' => 'Товар', 'Price' => 789, 'Amount' => 789, 'Quantity' => 1, 'Tax' => 'none', 'PaymentMethod' => 'full_payment']]];
checkFiscalDelivery(strpos(TbankClosingReceipt::cashboxMessage(['terminal_key' => 'exampleDEMO']), 'карту из задания') !== false, 'Missing DEMO test guidance');
checkFiscalDelivery(TbankClosingReceipt::cashboxMessage(['terminal_key' => 'example']) === TbankClosingReceipt::CASHBOX_MESSAGE, 'Wrong production cashbox guidance');
$id = 0;
foreach ([
    [['Success' => true, 'ErrorCode' => '0'], 'accepted'],
    [['Success' => false, 'ErrorCode' => '315'], 'cashbox_missing'],
    [['Success' => false, 'ErrorCode' => '9999', 'Message' => 'receiptRequestDTOTmp: !rs.cashbox.not.found!'], 'cashbox_missing'],
    [['Success' => false, 'ErrorCode' => '9999', 'Details' => 'rs.cashbox.not.found', '_http_status' => 500], 'cashbox_missing'],
    [['Success' => false, 'ErrorCode' => '9999'], 'review'],
    [['Success' => true, 'ErrorCode' => '0', '_http_status' => 502], 'review'],
    [['Success' => true, 'ErrorCode' => '0', 'PaymentId' => 'other'], 'review'],
    [['Success' => 'false', 'ErrorCode' => '0'], 'review'],
    [['Success' => true], 'review'],
    [['Success' => false, 'ErrorCode' => 'INVALID_JSON'], 'review'],
    [new RuntimeException('Timeout'), 'review'],
] as $case) {
    list($gateway->response, $expected) = $case;
    ++$id;
    $db->query("INSERT INTO `$table` SET payment_id = '$id'");
    $read = function () use ($db, $table, $id) {
        return $db->query("SELECT * FROM `$table` WHERE payment_id = '$id'")->row;
    };
    $before = $read();
    $calls = $gateway->calls;
    $result = TbankClosingReceipt::deliver($db, $gateway, $before, $receipt, true);
    checkFiscalDelivery($result['receipt_outcome'] === $expected, 'Incorrect manager-facing delivery outcome');
    $after = $read();
    $current = $after['closing_receipt_state'];
    $saved = json_decode($after['closing_refund_receipt'], true);
    checkFiscalDelivery($saved['Items'] === $receipt['Items'] && !isset($saved['Email']), 'Closing receipt lines were not saved with the attempt');
    checkFiscalDelivery($expected === 'review' ? TbankClosingReceipt::needsReview($current) : $current === $expected, 'Wrong state in case '.$id);
    checkFiscalDelivery((bool)$result['Success'] === ($expected === 'accepted'), 'Unexpected outcome');
    TbankClosingReceipt::deliver($db, $gateway, $before, $receipt, true);
    TbankClosingReceipt::deliver($db, $gateway, $after, $receipt, true);
    checkFiscalDelivery($calls + 1 === $gateway->calls, 'Automatic or stale retry reached the cash register');
    if ($expected === 'review') {
        TbankClosingReceipt::deliver($db, $gateway, $after, $receipt, false);
        checkFiscalDelivery($calls + 1 === $gateway->calls, 'Manual retry before reconciliation');
        $outcome = $id % 2 === 0 ? 'found' : 'absent';
        checkFiscalDelivery(TbankClosingReceipt::resolve($db, $after, TbankClosingReceipt::reviewKey($after), $outcome), 'Reconciliation failed');
        checkFiscalDelivery(!TbankClosingReceipt::resolve($db, $after, TbankClosingReceipt::reviewKey($after), 'absent'), 'Stale reconciliation succeeded');
        TbankClosingReceipt::deliver($db, $gateway, $read(), $receipt, true);
        checkFiscalDelivery($calls + 1 === $gateway->calls, 'Reconciliation triggered an automatic send');
        $expected = $outcome === 'found' ? 'verified' : 'manual_retry';
    }
    if ($expected === 'accepted') {
        $key = TbankClosingReceipt::reviewKey($after);
        TbankClosingReceipt::recordEvidence($db, $after, ['Success' => true, 'FiscalDocumentNumber' => '23']);
        $pending = $read();
        checkFiscalDelivery(TbankClosingReceipt::pendingVerification($pending), 'A success event without document type falsely verified the closing receipt');
        checkFiscalDelivery(!TbankClosingReceipt::resolve($db, $pending, $key, 'absent'), 'Stale evidence allowed retry');
        TbankClosingReceipt::recordEvidence($db, $pending, ['Success' => false, 'ErrorCode' => '9999']);
        $failed = $read();
        TbankClosingReceipt::recordEvidence($db, $failed, ['Success' => false, 'ErrorCode' => '9999']);
        checkFiscalDelivery($failed === $read() && $failed['closing_receipt_state'] === 'accepted_review'
            && count(json_decode($failed['fiscal_evidence_json'], true)) === 2, 'Fiscal failures or duplicates were lost');
        checkFiscalDelivery(TbankClosingReceipt::resolve($db, $failed, TbankClosingReceipt::reviewKey($failed), 'found'), 'Manual verification failed');
    }
    $retry = in_array($expected, ['cashbox_missing', 'manual_retry'], true);
    $gateway->response = ['Success' => true, 'ErrorCode' => '0'];
    TbankClosingReceipt::deliver($db, $gateway, $read(), $receipt, false);
    checkFiscalDelivery($calls + ($retry ? 2 : 1) === $gateway->calls, 'Wrong number of final attempts');
    checkFiscalDelivery((int)$read()['closing_receipt_sent'] === 1, 'Completion not recorded');
}
$registration = ['denied_code'=>'123','denied_message'=>'mark not authorized'];
foreach (['mark_denied','review'] as $expected) {
    $id++;
    $db->query("INSERT INTO `$table` SET payment_id = '$id'");
    $gateway->response = ['Success'=>false, 'ErrorCode'=>'123', 'Message'=>$expected === 'mark_denied' ? 'mark not authorized' : 'different reason'];
    $tx = ['payment_id'=>(string)$id];
    $result = TbankClosingReceipt::deliver($db,$gateway,$tx,$receipt,false,[1=>['codes'=>['marked-item']]],$registration);
    $saved = $db->query("SELECT * FROM `$table` WHERE payment_id='$id'")->row;
    checkFiscalDelivery($result['receipt_outcome'] === $expected && !(int)$saved['closing_receipt_sent'], 'Delegated rejection must not complete the receipt');
    checkFiscalDelivery($expected === 'review' ? TbankClosingReceipt::needsReview($saved['closing_receipt_state'])
        : $saved['closing_receipt_state'] === 'manual_retry', 'Only a proven refusal allows a new attempt');
}
require dirname(__DIR__) . '/upload/system/library/tbank/TbankStoreSettings.php';
define('TBANK_MARKING_KEY', 'local-fixture-key');
$db->query("CREATE TEMPORARY TABLE `" . DB_PREFIX . "setting` (setting_id INT AUTO_INCREMENT PRIMARY KEY,
    store_id INT, code VARCHAR(64), `key` VARCHAR(96), `value` TEXT, serialized TINYINT)");
$config = new class {
    public function has($key) { return $this->get($key) !== null; }
    public function get($key) {
        return ['config_store_id' => 0, 'payment_tbank_terminal_key' => 'CURRENT',
            'payment_tbank_secret_key' => 'current-password'][$key] ?? null;
    }
};
$settings = new TbankStoreSettings($db, $config, 'payment_tbank');
$settings->retainTerminal(1, ['terminal_key' => 'PRIOR', 'secret_key' => 'first-secret', 'environment' => 'test']);
checkFiscalDelivery($settings->gatewayOptions(1, 'PRIOR')['secret_key'] === 'first-secret', 'Archive did not round-trip');
checkFiscalDelivery(!$settings->gatewayOptions(2, 'PRIOR') && !$settings->gatewayOptions(1, 'UNKNOWN'), 'History crossed a store boundary');
$settings->retainTerminal(1, ['terminal_key' => 'PRIOR', 'secret_key' => 'new-secret', 'environment' => 'test']);
$stored = $db->query("SELECT `value` FROM `" . DB_PREFIX . "setting`")->row;
checkFiscalDelivery($settings->gatewayOptions(1, 'PRIOR')['secret_key'] === 'new-secret' && strpos($stored['value'], 'new-secret') === false
    && $settings->gatewayOptions(0)['secret_key'] === 'current-password', 'History update, encryption or active pair failed');

echo "13 closing receipt and reconciliation cases and terminal history storage passed.\n";
