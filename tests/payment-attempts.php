<?php
declare(strict_types=1);

/**
 * Run with PHP CLI and mysqli against a test database, for example:
 * OC3_ROOT=/path/to/opencart/upload TBANK_TEST_DATABASE=opencart_test TBANK_TEST_USER=test php tests/payment-attempts.php
 * Optional connection settings: TBANK_TEST_HOST, TBANK_TEST_PORT and TBANK_TEST_PASSWORD.
 * The test uses isolated table names and cleans up the card table after its self-join tests.
 * No bank credentials are used.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$core = rtrim((string)getenv('OC3_ROOT'), '/');
$database = (string)getenv('TBANK_TEST_DATABASE');
if (!is_file($core . '/system/library/db/mysqli.php') || $database === '') {
    fwrite(STDERR, "Set OC3_ROOT to an OpenCart 3 installation and TBANK_TEST_DATABASE to a test database.\n");
    exit(2);
}
foreach (['engine/registry', 'engine/model', 'engine/controller', 'library/config', 'library/db', 'library/db/mysqli'] as $entry) {
    require_once $core . '/system/' . $entry . '.php';
}
define('DB_PREFIX', 'qa_tbank_' . bin2hex(random_bytes(6)) . '_');
define('DIR_SYSTEM', dirname(__DIR__) . '/upload/system/');
require_once dirname(__DIR__) . '/upload/catalog/model/extension/payment/tbank.php';
$db = new DB('mysqli', getenv('TBANK_TEST_HOST') ?: 'localhost', getenv('TBANK_TEST_USER') ?: 'root',
    (string)getenv('TBANK_TEST_PASSWORD'), $database, (int)(getenv('TBANK_TEST_PORT') ?: 3306));
$table = DB_PREFIX . 'tbank_transaction';
$db->query("CREATE TEMPORARY TABLE `$table` (
    transaction_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    payment_id VARCHAR(32) NOT NULL UNIQUE,
    order_id INT NOT NULL,
    payment_channel VARCHAR(32) NOT NULL DEFAULT 'card',
    status VARCHAR(32) NOT NULL DEFAULT 'NEW',
    reconcile_required TINYINT NOT NULL DEFAULT 0,
    order_sync_progress TEXT,
    order_sync_status VARCHAR(32) NOT NULL DEFAULT '',
    order_sync_confirmed INT NOT NULL DEFAULT 0,
    order_sync_refunded INT NOT NULL DEFAULT 0,
    reconcile_attempts INT NOT NULL DEFAULT 0,
    next_reconcile_at DATETIME NULL,
    tbank_order_id VARCHAR(64), terminal_key VARCHAR(64), pay_type CHAR(1), amount INT, fee_amount INT,
    confirmed_amount BIGINT DEFAULT 0, released_amount BIGINT DEFAULT 0, refunded_amount BIGINT DEFAULT 0,
    amount_mode VARCHAR(32), payment_url TEXT, fiscal_receipt_json TEXT, sale_refund_receipt MEDIUMTEXT, confirmed_items_json MEDIUMTEXT, pricing_json TEXT,
    checkout_fingerprint VARCHAR(64), checkout_expires_at INT, date_added DATETIME, date_modified DATETIME NULL
)");
$db->query("CREATE TEMPORARY TABLE `" . DB_PREFIX . "tbank_init` (order_id INT PRIMARY KEY)");
$config = new Config();
$schema = (new ReflectionClass(ModelExtensionPaymentTbank::class))->getConstant('DB_SCHEMA_VERSION');
$config->set('payment_tbank_db_version', $schema);
$registry = new Registry();
$registry->set('config', $config);
$registry->set('db', $db);
$model = new ModelExtensionPaymentTbank($registry);

function verify(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo 'PASS ', $description, PHP_EOL;
}

$db->query("INSERT INTO `$table` (order_id, payment_id) VALUES (10, '1001'), (10, '1002'), (20, '2001')");
verify(array_column($model->getOpenCheckoutAttempts(10), 'payment_id') === ['1002', '1001'], 'Both outstanding checkout forms are visible');
$model->updateTransaction('1001', ['status' => 'CANCELED']);
verify(array_column($model->getOpenCheckoutAttempts(10), 'payment_id') === ['1002'], 'Only the open checkout form remains after a confirmed cancellation');
verify($model->getBlockingUnsettledTransaction(20) === null, 'Opening a card form does not dispatch a saved-card debit');
verify(!$model->beginSavedCardCharge(10, '2001'), 'A payment from another order cannot be claimed');
verify($model->beginSavedCardCharge(20, '2001'), 'The saved-card debit records its intent before the bank call');

// A fresh checkout request sees the committed dispatch even after a worker exits before it can store a bank response.
$nextRequest = new ModelExtensionPaymentTbank($registry);
verify(!$nextRequest->beginSavedCardCharge(20, '2001'), 'A second request cannot claim the same debit');
foreach (['NEW', 'FORM_SHOWED', 'AUTH_FAIL', 'AUTHORIZING'] as $bankStatus) {
    $nextRequest->updateTransaction('2001', ['status' => $bankStatus]);
    $nextRequest->markOrderSyncCompleted('2001', $bankStatus, 0, 0);
    $row = $nextRequest->getBlockingUnsettledTransaction(20);
    verify(($row['payment_id'] ?? '') === '2001' && (int)$row['reconcile_required'] === 0,
        'A completed status sync keeps the debit blocked at ' . $bankStatus);
}
$nextRequest->updateTransaction('2001', ['status' => 'REJECTED']);
$nextRequest->markOrderSyncCompleted('2001', 'REJECTED', 0, 0);
verify($nextRequest->getBlockingUnsettledTransaction(20) === null, 'A verified decline releases the order for another attempt');
verify($nextRequest->getOpenCheckoutAttempts(20) === [], 'A verified decline closes the previous checkout attempt');

$saleSnapshot = json_encode(['FfdVersion' => '1.05', 'Taxation' => 'osn', 'Items' => [
    ['Name' => 'Деталь', 'Quantity' => 1, 'Amount' => 1500, 'Price' => 1500, 'Tax' => 'none'],
]]);
$init = ['order_id' => 44, 'payment_id' => '4400', 'tbank_order_id' => 'fixture-44', 'pay_type' => 'O',
    'payment_channel' => 'card', 'terminal_key' => 'testDEMO', 'status' => 'NEW', 'payment_url' => '',
    'amount' => 1500, 'sale_refund_receipt' => $saleSnapshot];
$holdBasis = '{"mode":"hold","key":"initial-order-key"}';
$hold = array_replace($init, ['payment_id' => '4401', 'pay_type' => 'T', 'confirmed_items_json' => $holdBasis]);
verify($model->createTransaction($hold) === 'created' && $model->getTransactionByPaymentId('4401')['confirmed_items_json'] === $holdBasis,
    'Init persists the order identity until the hold is captured');
verify($model->createTransaction($init) === 'created' && $model->getTransactionByPaymentId('4400')['sale_refund_receipt'] === $saleSnapshot,
    'Init persists the source receipt for refunds');
verify($model->createTransaction(array_replace($init, ['sale_refund_receipt' => ''])) === 'exists'
    && $model->getTransactionByPaymentId('4400')['sale_refund_receipt'] === $saleSnapshot, 'Duplicate Init preserves the recorded receipt');

$cardTable = DB_PREFIX . 'tbank_card';
$db->query("CREATE TABLE `$cardTable` (
    card_id INT PRIMARY KEY, customer_id INT NOT NULL, terminal_key VARCHAR(64) NOT NULL,
    is_default TINYINT NOT NULL, status CHAR(1) NOT NULL, date_modified DATETIME
)");
try {
    $db->query("INSERT INTO `$cardTable` VALUES
        (1, 10, 'first', 1, 'A', NOW()), (2, 10, 'first', 0, 'A', NOW()),
        (3, 10, 'first', 0, 'D', NOW()), (4, 10, 'second', 1, 'A', NOW()),
        (5, 20, 'first', 1, 'A', NOW())");
    $model->setDefaultCustomerCard(2, 10, 'first');
    verify(array_map('intval', array_column($model->getCustomerCards(10, 'first'), 'is_default')) === [1, 0]
        && (int)$model->getCustomerCards(10, 'first')[0]['card_id'] === 2, 'The same statement changes both default flags');
    $model->setDefaultCustomerCard(3, 10, 'first');
    $model->setDefaultCustomerCard(99, 10, 'first');
    verify((int)$model->getCustomerCards(10, 'first')[0]['card_id'] === 2
        && (int)$model->getCustomerCards(10, 'first')[0]['is_default'] === 1, 'An inactive or missing card leaves the current default in place');
    verify((int)$model->getCustomerCards(10, 'second')[0]['is_default'] === 1
        && (int)$model->getCustomerCards(20, 'first')[0]['is_default'] === 1, 'Other customers and terminals keep their default cards');
} finally {
    $db->query("DROP TABLE `$cardTable`");
}

$orderTable = DB_PREFIX . 'order';
$db->query("CREATE TEMPORARY TABLE `$orderTable` (order_id INT PRIMARY KEY, store_id INT)");
$db->query("INSERT INTO `$orderTable` VALUES (31,0), (32,0), (33,1), (34,0), (35,0)");
$db->query("INSERT INTO `$table` (order_id,payment_id,payment_channel,status,reconcile_required,order_sync_progress,date_added,date_modified)
    VALUES (31,'3101','saved_card','AUTH_FAIL',0,'',DATE_SUB(NOW(), INTERVAL 180 DAY),NOW()),
        (32,'3201','card','DEADLINE_EXPIRED',1,'',DATE_SUB(NOW(), INTERVAL 180 DAY),NOW()),
        (33,'3301','card','AUTHORIZING',0,'',DATE_SUB(NOW(), INTERVAL 180 DAY),NOW()),
        (34,'3401','card','CONFIRMED',0,'',DATE_SUB(NOW(), INTERVAL 180 DAY),NOW()),
        (35,'3501','card','CONFIRMED',0,'{plan}',DATE_SUB(NOW(), INTERVAL 180 DAY),NOW())");
$pending = array_column($model->getPendingTransactions(30, 7, '', 0), 'payment_id');
verify(in_array('3101', $pending, true) && in_array('3201', $pending, true) && in_array('3501', $pending, true)
    && !in_array('3301', $pending, true) && !in_array('3401', $pending, true),
    'Old unresolved payments stay in the store queue and settled history stays outside');

require_once dirname(__DIR__) . '/upload/catalog/controller/extension/payment/tbank.php';
$registry->set('model_extension_payment_tbank', $model);
$registry->set('load', new class { public function model(string $route): void {} });
$registry->set('model_checkout_order', new class {
    public function getOrder(int $id): array { return ['order_id' => $id, 'store_id' => 0, 'payment_code' => 'tbank']; }
});
$registry->set('url', new class {
    public function link(string $route, string $query, bool $secure): string { return $route; }
});
$registry->set('response', $response = new class {
    public $body;
    public function addHeader(string $header): void {}
    public function setOutput(string $out): void { $this->body = json_decode($out, true); }
});
$registry->set('session', (object)['data' => ['order_id' => 20, 'tbank_checkout_csrf' => 'fixture-csrf-token']]);
$registry->set('request', (object)['server' => ['REQUEST_METHOD' => 'POST'], 'post' => ['csrf_token' => 'fixture-csrf-token']]);
$config->set('config_store_id', 0);
$config->set('payment_tbank_status', 1);
$checkout = new ControllerExtensionPaymentTbank($registry);
foreach ([
    ['REFUNDED', 0, false],
    ['PARTIAL_REFUNDED', 0, false],
    ['CONFIRMED', 1, false],
    ['CONFIRMED', 0, true],
] as [$status, $reconcile, $paid]) {
    $model->updateTransaction('2001', ['status' => $status, 'reconcile_required' => $reconcile]);
    $checkout->pay();
    verify(($response->body['paid'] ?? null) === $paid && isset($response->body['redirect']) === $paid,
        'Checkout displays the recorded ' . $status . ' result with reconciliation flag ' . $reconcile);
}

$session = $registry->get('session');
$request = $registry->get('request');
$session->data['tbank_repay_orders'] = [10 => time() + 60, 44 => time() - 10];
$session->data['tbank_repay_order_id'] = 10;
$model->updateTransaction('1002', ['status' => 'CONFIRMED']);
foreach ([
    [10, '1002', 'CONFIRMED'],
    [10, '2001', 'NOT_FOUND'],
    [44, '4400', 'UNKNOWN'],
    [20, '2001', 'UNKNOWN'],
] as [$tabOrder, $pid, $expected]) {
    $request->get = ['repay' => 1, 'order_id' => $tabOrder, 'payment_id' => $pid];
    $checkout->checkStatus();
    verify(($response->body['status'] ?? '') === $expected && $session->data['order_id'] === 20,
        'Payment link poll stays in the scope of its tab (' . $tabOrder . ', ' . $pid . ')');
}

$config->set('payment_tbank_pay_type', 'T');
$config->set('payment_tbank_auto_confirm_mode', 'auto_on_status');
$config->set('payment_tbank_auto_confirm_status_id', 7);
$config->set('payment_tbank_terminal_key', 'fixtureDEMO');
$config->set('payment_tbank_secret_key', 'fixture');
require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
$event = new class {
    public $order = ['order_id' => 87, 'store_id' => 0, 'order_status_id' => 7, 'payment_code' => 'tbank', 'total' => 1040];
    public $products = [['order_product_id' => 11, 'product_id' => 4, 'name' => 'Деталь', 'quantity' => 1, 'price' => 550, 'total' => 550]];
    public $totals = [['code' => 'shipping', 'title' => 'Почта', 'value' => 490]];
    public $tx;
    public $notes = [];
    public $updates = 0;
    public $locks = 0;
    public function acquireAdvisoryLock($key, $seconds) { $this->locks++; return true; }
    public function releaseAdvisoryLock($key) { $this->locks--; }
    public function ensureClosingReceiptColumn() {}
    public function getOrder($id) { return $this->order; }
    public function getOrderProducts($id) { return $this->products; }
    public function getOrderTotals($id) { return $this->totals; }
    public function getOrderVouchers($id) { return []; }
    public function getPrimaryTransactionByOrderId($id) { return $this->tx; }
    public function getTransactionByPaymentId($id) { return $this->tx; }
    public function addSilentOrderHistory($order, $status, $text) { $this->notes[] = $text; }
    public function addLog($level, $method, $payload) {}
    public function updateTransaction($id, $fields) {
        $this->updates++;
        throw new RuntimeException('Automatic capture attempted for an edited order');
    }
};
$before = TbankRefundItems::orderKey($event->order, $event->products, $event->totals, []);
$event->tx = ['payment_id' => '12341324', 'order_id' => 87, 'terminal_key' => 'fixtureDEMO',
    'amount' => 104000, 'pay_type' => 'T', 'status' => 'AUTHORIZED', 'confirmed_items_json' => json_encode(['mode' => 'hold', 'key' => $before])];
$event->order['total'] = 550;
$event->totals = [];
$registry->set('model_checkout_order', $event);
$registry->set('model_extension_payment_tbank', $event);
$route = 'checkout/order/addOrderHistory';
$args = [87, 7];
$controller = new ControllerExtensionPaymentTbank($registry);
$controller->onOrderHistoryAfter($route, $args);
verify($event->updates === 0 && $event->locks === 0 && count($event->notes) === 1 && strpos($event->notes[0], 'заказ изменён') !== false,
    'Order-history auto capture skips edited basket under lock before any bank request');
