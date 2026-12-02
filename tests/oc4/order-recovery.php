<?php
// Run from a disposable OpenCart 4 document root: php /path/to/order-recovery.php <QA order id>
if (PHP_SAPI !== 'cli' || empty($argv[1]) || !ctype_digit($argv[1]) || !is_file('config.php')) {
    exit(2);
}
$orderId = (int)$argv[1];
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/index.php?route=error/not_found';
$_GET['route'] = 'error/not_found';
ob_start();
require 'index.php';
ob_end_clean();
restore_exception_handler();

$load = $registry->get('load');
$db = $registry->get('db');
$order = $db->query("SELECT email FROM `" . DB_PREFIX . "order` WHERE order_id = " . $orderId)->row;
if (!str_ends_with($order['email'] ?? '', '@example.invalid')) {
    throw new RuntimeException('An isolated fixture order with an @example.invalid address is required');
}
$tables = [DB_PREFIX . 'order', DB_PREFIX . 'order_total', DB_PREFIX . 'customer_transaction'];
foreach ($tables as $table) {
    $engine = $db->query("SHOW TABLE STATUS WHERE Name = '" . $db->escape($table) . "'")->row['Engine'] ?? '';
    if ($engine !== 'InnoDB') {
        throw new RuntimeException('Fixture changes require tables with transaction support');
    }
}
$load->model('checkout/order');
$load->model('extension/tbank/payment/tbank');
$controller = new Opencart\Catalog\Controller\Extension\Tbank\Payment\Tbank($registry);
$recover = new ReflectionMethod($controller, 'reconcileOrderTotalsAfterCrash');

$db->query('START TRANSACTION');
try {
    $db->query("UPDATE `" . DB_PREFIX . "order` SET customer_id=731, affiliate_id=732, commission=2.25 WHERE order_id=" . $orderId);
    $db->query("DELETE FROM `" . DB_PREFIX . "customer_transaction` WHERE order_id=" . $orderId);
    $db->query("DELETE FROM `" . DB_PREFIX . "order_total` WHERE order_id=" . $orderId);
    $db->query("INSERT INTO `" . DB_PREFIX . "order_total` SET order_id=" . $orderId . ", extension='opencart', code='credit', title='Fixture credit', value=-3.50");
    for ($i = 0; $i < 2; $i++) {
        $recover->invoke($controller, $orderId, 1, 2, [2, 5], [5], true);
    }
    if ($db->query("SELECT customer_transaction_id FROM `" . DB_PREFIX . "customer_transaction` WHERE order_id=" . $orderId . " AND amount > 0")->num_rows) {
        throw new RuntimeException('Entering processing alone must not earn commission');
    }
    for ($i = 0; $i < 2; $i++) {
        $recover->invoke($controller, $orderId, 2, 5, [2, 5], [5], true);
    }
    $rows = $db->query("SELECT customer_id, amount FROM `" . DB_PREFIX . "customer_transaction` WHERE order_id=" . $orderId . " ORDER BY customer_id")->rows;
    if (count($rows) !== 2 || (int)$rows[0]['customer_id'] !== 731 || (float)$rows[0]['amount'] !== -3.50
        || (int)$rows[1]['customer_id'] !== 732 || (float)$rows[1]['amount'] !== 2.25) {
        throw new RuntimeException('Replaying recovery must record one store-credit debit and one affiliate commission');
    }
    $recover->invoke($controller, $orderId, 5, 2, [2, 5], [5], true);
    $rows = $db->query("SELECT customer_id FROM `" . DB_PREFIX . "customer_transaction` WHERE order_id=" . $orderId)->rows;
    if (count($rows) !== 1 || (int)$rows[0]['customer_id'] !== 731) {
        throw new RuntimeException('Leaving completed status must reverse only the commission');
    }
    $recover->invoke($controller, $orderId, 2, 11, [2, 5], [5], true);
    if ($db->query("SELECT customer_transaction_id FROM `" . DB_PREFIX . "customer_transaction` WHERE order_id=" . $orderId)->num_rows) {
        throw new RuntimeException('Refund must reverse both transactions');
    }
    $db->query("DELETE FROM `" . DB_PREFIX . "order_total` WHERE order_id=" . $orderId);
    $db->query("INSERT INTO `" . DB_PREFIX . "order_total` SET order_id=" . $orderId . ", extension='opencart', code='coupon', title='Coupon (tbank-qa-nonexistent)', value=-1");
    $registry->get('config')->set('config_fraud_status_id', 8);
    try {
        $recover->invoke($controller, $orderId, 1, 2, [2, 5], [5], false);
        throw new RuntimeException('An invalid coupon must leave the order pending reconciliation');
    } catch (RuntimeException $exception) {
        if (!str_ends_with($exception->getMessage(), 'coupon_declined')) {
            throw $exception;
        }
    }
    echo VERSION . " PASS native credit and affiliate commission, replay, reversal, and declined coupon\n";
} finally {
    $db->query('ROLLBACK');
}
