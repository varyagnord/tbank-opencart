<?php
declare(strict_types=1);

// Run with mysqli against a disposable test database. All tables are session-local.
require_once dirname(__DIR__) . '/upload/system/library/tbank/TbankApi.php';
function checkLedger($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS ', $message, PHP_EOL;
}
$hold = ['pay_type' => 'T', 'status' => 'PARTIAL_REVERSED', 'amount' => 104000, 'confirmed_amount' => 0,
    'released_amount' => 49000, 'refunded_amount' => 0, 'sale_refund_receipt' => 'initial'];
checkLedger(TbankApi::cancelledAmount($hold, 'PARTIAL_REVERSED') === 49000, 'Repeated reversal uses the released ledger');
checkLedger(TbankApi::cancelledAmount($hold, 'PARTIAL_REFUNDED') === 0, 'Refunds start at zero after a release');
checkLedger(!TbankApi::validateTransactionAmount($hold, 'CONFIRMED', 55001)['ok']
    && TbankApi::validateTransactionAmount($hold, 'CONFIRMED', 55000)['ok'], 'Cash cannot exceed the remaining hold');
$local = TbankApi::captureAccounting($hold, 55000, true);
$external = TbankApi::captureAccounting($hold, 55000);
checkLedger($local['released_amount'] === 49000 && $local['confirmed_amount'] === 55000
    && $local['refund_balance_json'] === null && $local['admin_refunded_pending'] === 0, 'Capture starts an independent item ledger');
checkLedger(empty($local['capture_receipt_review']) && $external['capture_receipt_review'] === 1,
    'Externally captured partial basket requires fiscal review');
$captured = array_replace($hold, $local, ['status' => 'CONFIRMED']);
checkLedger(!TbankApi::validateTransactionAmount($captured, 'CONFIRMED', 54000)['ok']
    && TbankApi::isStatusRegression('CONFIRMED', 'REVERSED'), 'Late notifications cannot replace a captured amount or reverse a settled payment');
checkLedger(!array_key_exists('refund_balance_json', TbankApi::captureAccounting($captured, 55000)),
    'A repeated capture cannot erase a later item ledger');
checkLedger(TbankApi::unknownRefundBase($hold, 'REFUNDED') && !TbankApi::unknownRefundBase($captured, 'REFUNDED'),
    'A partial capture is not inferred from a remaining refund balance');
$rec = TbankApi::reconcileRefundState('PARTIAL_REFUNDED', 55000, 0, null, null,
    ['Success' => true, 'Status' => 'PARTIAL_REFUNDED', 'Amount' => 55000]);
checkLedger($rec['hold_order_sync'] && $rec['needs_reconcile'], 'A partial refund with the entire original balance requires reconciliation');
$receipt = ['Items' => [['Name' => 'Shipping', 'Amount' => 49000]], 'Email' => 'qa@example.invalid'];
$key = TbankApi::cancellationRequestId('87', true, 0, 49000, $receipt);
$receipt['Email'] = 'updated@example.invalid';
checkLedger(strlen($key) === 30 && $key === TbankApi::cancellationRequestId('87', true, 0, 49000, $receipt)
    && $key !== TbankApi::cancellationRequestId('87', false, 0, 49000, $receipt)
    && $key !== TbankApi::cancellationRequestId('87', true, 100, 49000, $receipt), 'Cancel idempotency is scoped to the phase, items and ledger balance');
$database = (string)getenv('TBANK_TEST_DATABASE');
if ($database === '') {
    fwrite(STDERR, "Set TBANK_TEST_DATABASE to run migration checks.\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('TBANK_TEST_HOST') ?: 'localhost', getenv('TBANK_TEST_USER') ?: 'root',
    (string)getenv('TBANK_TEST_PASSWORD'), $database, (int)(getenv('TBANK_TEST_PORT') ?: 3306));
$prefix = 'hold_' . bin2hex(random_bytes(6)) . '_';
$table = $prefix . 'tbank_transaction';
$db->query("CREATE TEMPORARY TABLE `$table` (
    id int PRIMARY KEY, pay_type char(1), status varchar(32), amount bigint, confirmed_amount bigint, refunded_amount bigint,
    order_sync_refunded bigint, order_sync_status varchar(32), reconcile_required int DEFAULT 0, admin_refunded_pending bigint DEFAULT 0,
    sale_refund_receipt text)");
$db->query("INSERT INTO `$table` (id,pay_type,status,amount,confirmed_amount,refunded_amount,order_sync_refunded,order_sync_status,sale_refund_receipt) VALUES
    (1,'T','CONFIRMED',104000,55000,49000,49000,'CONFIRMED','stored'),
    (2,'T','PARTIAL_REVERSED',104000,0,49000,49000,'PARTIAL_REVERSED','original'),
    (3,'O','PARTIAL_REFUNDED',104000,104000,49000,49000,'PARTIAL_REFUNDED','original'),
    (4,'T','REFUNDED',104000,55000,55000,55000,'REFUNDED','stored'),
    (5,'T','PARTIAL_REFUNDED',104000,55000,49000,49000,'PARTIAL_REFUNDED','stored'),
    (6,'T','CONFIRMED',104000,55000,0,0,'CONFIRMED','selected')");
$migrate = static function () use ($db, $prefix, $table): void {
    $columns = [];
    $result = $db->query("SHOW COLUMNS FROM `$table`");
    while ($row = $result->fetch_assoc()) {
        $columns[$row['Field']] = $row;
    }
    TbankApi::migrateHoldAccounting([$db, 'query'], $prefix, $columns);
};
$migrate();
$rows = $db->query("SELECT released_amount,refunded_amount,capture_receipt_review,reconcile_required,order_sync_refunded FROM `$table` ORDER BY id")->fetch_all();
$expected = [
    [49000,0,1,0,0], [49000,0,0,0,49000], [0,49000,0,0,49000],
    [49000,55000,1,0,55000], [49000,0,1,1,49000], [49000,0,0,0,0],
];
checkLedger(array_map(static function ($row) { return array_map('intval', $row); }, $rows) === $expected,
    'Legacy order 87, active holds, genuine refunds and verified captures migrate separately');
$db->query("UPDATE `$table` SET refunded_amount=500 WHERE id=1");
$migrate();
checkLedger((int)$db->query("SELECT refunded_amount FROM `$table` WHERE id=1")->fetch_row()[0] === 500,
    'Repeated schema setup preserves new refunds');
