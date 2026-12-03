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
    amount_mode VARCHAR(32), payment_url TEXT, fiscal_receipt_json TEXT, sale_refund_receipt MEDIUMTEXT,
    checkout_fingerprint VARCHAR(64), checkout_expires_at INT, date_added DATETIME, date_modified DATETIME NULL
)");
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
