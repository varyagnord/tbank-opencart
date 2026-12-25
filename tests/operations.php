<?php
/** Durable queue and link integration tests. Run on a disposable MariaDB database. */
if (PHP_SAPI !== 'cli' || !getenv('TBANK_TEST_DATABASE')) {
    exit(2);
}
define('DB_PREFIX', 'qa_ops_' . bin2hex(random_bytes(5)) . '_');
require __DIR__ . '/../upload/system/library/tbank/TbankCliDb.php';
require __DIR__ . '/../upload/system/library/tbank/TbankPayLinks.php';
require __DIR__ . '/../upload/system/library/tbank/TbankClosingWorker.php';

function operationsConnection(): TbankCliDb
{
    return new TbankCliDb(new mysqli(getenv('TBANK_TEST_HOST') ?: 'localhost', getenv('TBANK_TEST_USER') ?: 'root',
        (string)getenv('TBANK_TEST_PASSWORD'), getenv('TBANK_TEST_DATABASE'), (int)(getenv('TBANK_TEST_PORT') ?: 3306)));
}

function assertOperations($test, string $reason): void
{
    if (!$test) {
        throw new RuntimeException($reason);
    }
}

$db = operationsConnection();
$other = operationsConnection();
$operations = new TbankOperations($db);
$parallel = new TbankOperations($other);
TbankOperations::install($db);
try {
    $data = ['order_id' => 42, 'tbank_order_id' => '42_ABC', 'amount' => 1500];
    assertOperations($operations->reserveInit(42, 4, $data), 'Unable to reserve the first attempt');
    assertOperations(!$parallel->reserveInit(42, 4, ['tbank_order_id' => '42_DEF'] + $data)
        && $parallel->pendingInit(42)['reference'] === '42_ABC', 'Concurrent Init replaced original attempt');
    $operations->finishInit(['reference' => '42_DEF', 'order_id' => 42]);
    assertOperations($operations->pendingInit(42) !== null, 'Stale worker released another attempt');
    $operations->finishInit($operations->pendingInit(42));
    assertOperations($parallel->pendingInit(42) === null, 'Completed Init persists as pending');

    assertOperations(!\OpenCarter\Acquiring\Core\OrderOwner::acquire($other,4,42,'another'),'Second bank accepted');
    assertOperations(\OpenCarter\Acquiring\Core\OrderOwner::acquire($other,4,43,'another')
        && !$operations->reserveInit(43,4,$data),'Other bank reservation ignored');
    $links = new TbankPayLinks($db);
    $linksFromCron = new TbankPayLinks($other);
    $order = ['order_id' => 42, 'email' => 'buyer@example.invalid'];
    $signature = $links->sign($order, 4);
    assertOperations($linksFromCron->verify($order, 4, $signature, ['rotated-terminal-password'])
        && !$links->verify($order, 5, $signature, [])
        && !$links->verify(['order_id' => 43] + $order, 4, $signature, []), 'Versioned link failed to bind the order and store');
    $legacy = hash_hmac('sha256', '42|buyer@example.invalid', 'old');
    assertOperations($links->verify($order, 4, $legacy, ['new', 'old'])
        && !$links->verify($order, 4, $legacy, ['new']), 'Legacy link did not honor available archived credentials');

    $orders = DB_PREFIX . 'order';
    $ledger = DB_PREFIX . 'tbank_transaction';
    $jobs = DB_PREFIX . 'tbank_closing_job';
    $db->query("CREATE TEMPORARY TABLE `$orders` (order_id INT PRIMARY KEY, store_id INT, order_status_id INT, email VARCHAR(256))");
    $db->query("CREATE TEMPORARY TABLE `$ledger` (order_id INT, status VARCHAR(32), payment_id VARCHAR(32),
        transaction_id INT AUTO_INCREMENT PRIMARY KEY, closing_receipt_sent INT NOT NULL DEFAULT 0,
        closing_receipt_state VARCHAR(64) NOT NULL DEFAULT '', terminal_key VARCHAR(64), amount INT,
        confirmed_amount INT, refunded_amount INT DEFAULT 0, fiscal_receipt_json TEXT,
        marking_data TEXT, closing_receipt_ref CHAR(32), closing_refund_receipt TEXT, date_modified DATETIME)");
    $db->query("CREATE TEMPORARY TABLE `" . DB_PREFIX . "order_product` (order_id INT, order_product_id INT, product_id INT)");
    $db->query("CREATE TEMPORARY TABLE `" . DB_PREFIX . "setting` (store_id INT, `key` VARCHAR(64), value TEXT)");
    $db->query("CREATE TEMPORARY TABLE `" . DB_PREFIX . "product` (product_id INT PRIMARY KEY)");
    $db->query("INSERT INTO `" . DB_PREFIX . "product` VALUES (101), (102), (103)");
    $db->query("INSERT INTO `" . DB_PREFIX . "order_product` VALUES (10,1,101), (11,1,102), (12,1,103)");
    $db->query("INSERT INTO `" . DB_PREFIX . "setting` VALUES (4, 'payment_tbank_mark_profile', '{\"marked\":[103]}')");
    $db->query("INSERT INTO `$orders` VALUES (10,4,8,'customer@example.invalid'), (11,4,8,'customer@example.invalid'), (12,4,8,'customer@example.invalid')");
    $receipt = ['FfdVersion' => '1.2', 'Taxation' => 'osn', 'Items' => [['Name' => 'fixture', 'Price' => 1500,
        'Quantity' => 1, 'Amount' => 1500, 'PaymentMethod' => 'full_prepayment', 'PaymentObject' => 'commodity', 'Tax' => 'vat120']]];
    foreach ([10 => 'plain', 11 => 'required', 12 => 'plain'] as $orderId => $rule) {
        $snapshot = TbankReceiptBuilder::snapshotForClosing($receipt, false, [1 => $rule]);
        $db->query("INSERT INTO `$ledger` (order_id,status,payment_id,terminal_key,amount,confirmed_amount,fiscal_receipt_json)
            VALUES (" . $orderId . ",'CONFIRMED','" . $orderId . "','ORIGINAL',1500,1500,'" . $db->escape($snapshot) . "')");
        $operations->queueClosing($orderId, 4, 8);
        $operations->queueClosing($orderId, 4, 8);
    }

    $worker = new TbankClosingWorker($db);
    $config = ['payment_tbank_fiscal_enabled' => true, 'payment_tbank_marking_enabled' => true,
        'payment_tbank_closing_receipt_mode' => 'auto_on_status'];
    $bank = new class {
        public $receipts = [];
        public function sendClosingReceipt($payment, $receipt) {
            $this->receipts[$payment][] = $receipt;
            return ['Success' => false, '_http_status' => 502];
        }
    };
    $gateway = static function (string $terminal) use ($bank) {
        assertOperations($terminal === 'ORIGINAL', 'Worker switched terminals');
        return $bank;
    };
    $log = static function () {};
    $job = $operations->closingJob(10);
    $other->query("SELECT GET_LOCK('tbank_wh_10', 0)");
    $worker->run($job, $config, $gateway, $log);
    $other->query("SELECT RELEASE_LOCK('tbank_wh_10')");
    assertOperations(!$bank->receipts && (int)$operations->closingJob(10)['attempts'] === 1,
        'A busy payment should leave a scheduled job');
    $operations->finishClosing($job);
    assertOperations((int)$operations->closingJob(10)['next_attempt'] > time(), 'A stale worker dropped a delayed job');
    $db->query("UPDATE `$jobs` SET next_attempt=1,delivery_date='2025-12-31' WHERE order_id=10");
    foreach ($operations->dueClosings(4) as $due) {
        $worker->run($due, $config, $gateway, $log);
        $worker->run($due, $config, $gateway, $log);
    }
    assertOperations(count($bank->receipts[10] ?? []) === 1 && empty($bank->receipts[11]) && empty($bank->receipts[12])
        && $bank->receipts[10][0]['Items'][0]['Tax'] === 'vat20', 'Wrong receipt for plain or marked delivery, or lost delivery date');
    $state = $db->query("SELECT closing_receipt_state FROM `$ledger` WHERE order_id=10")->row['closing_receipt_state'];
    assertOperations(TbankClosingReceipt::needsReview($state) && !$operations->dueClosings(4)
        && $operations->closingJob(10)['delivery_date'] === '2025-12-31', 'Uncertain delivery must wait for manual review');
    $db->query("ALTER TABLE `$ledger` ADD reconcile_required TINYINT DEFAULT 0, ADD admin_refunded_pending BIGINT DEFAULT 0,
        ADD capture_receipt_review TINYINT DEFAULT 0, ADD amount_mode VARCHAR(24) DEFAULT 'full', ADD order_sync_progress TEXT");
    $full = $db->escape(TbankReceiptBuilder::snapshotForClosing($receipt, false));
    $partial = $db->escape(TbankReceiptBuilder::snapshotForClosing($receipt, true));
    $db->query("INSERT INTO `$ledger` (order_id,status,payment_id,terminal_key,amount,confirmed_amount,refunded_amount,fiscal_receipt_json)
        VALUES (13,'CONFIRMED','13','ORIGINAL',1500,1500,0,'$partial'),
            (14,'PARTIAL_REFUNDED','14','ORIGINAL',1500,1500,100,'$full'),
            (15,'CONFIRMED','15','ORIGINAL',1500,1500,0,'$full')");
    class Model { public $db; }
    require __DIR__ . '/../upload/admin/model/extension/payment/tbank.php';
    $admin = new ModelExtensionPaymentTbank();
    $admin->db = $db;
    $filter = new ReflectionMethod($admin, 'buildTransactionsWhere');
    $filter->setAccessible(true);
    foreach (['need_closing' => [11,12,15], 'external_fiscal' => [13,14], 'fiscal_review' => [10]] as $bucket => $expected) {
        $where = $filter->invoke($admin, ['filter_bucket' => $bucket, 'can_send_closing' => true]);
        $rows = $db->query("SELECT order_id FROM `$ledger` t " . $where . " ORDER BY order_id")->rows;
        assertOperations(array_map('intval', array_column($rows, 'order_id')) === $expected, 'Wrong manager queue for ' . $bucket);
    }
    echo "Durable Init, scoped payment links, busy closing queue, marking and one-time uncertain delivery verified.\n";
} finally {
    foreach (['tbank_init','tbank_closing_job','tbank_link_key','acquiring_owner'] as $table) {
        $db->query("DROP TABLE `" . DB_PREFIX . $table . "`");
    }
}
