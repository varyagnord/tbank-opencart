<?php
/**
 * Run against an isolated OpenCart 2.3 installation with sample localization and voucher themes:
 * php recovery.php /path/to/storefront expected_fixture_database
 * Exercises the real Proxy, total extensions and affiliate model. No bank credentials are needed.
 */
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(2);
}
require rtrim($argv[1], '/') . '/config.php';
if (DB_DATABASE !== $argv[2] || !preg_match('/^[a-zA-Z0-9_]*$/D', DB_PREFIX)) {
    throw new RuntimeException('Unexpected fixture database');
}
define('VERSION', '2.3.0.2');
$_SERVER['PHP_SELF'] = 'index.php';
$_SERVER['SERVER_PORT'] = 80;
require DIR_SYSTEM . 'startup.php';
require DIR_APPLICATION . 'controller/extension/payment/tbank.php';

function checkValue($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$registry = new Registry();
$registry->set('db', $db);
$config = new Config();
$registry->set('config', $config);
$registry->set('event', new Event($registry));
$load = new Loader($registry);
$registry->set('load', $load);
$fixtureTag = 'tb' . substr(sha1(uniqid('', true)), 0, 7);
$prefix = DB_PREFIX;
$theme = $db->query("SELECT voucher_theme_id, language_id FROM `{$prefix}voucher_theme_description` LIMIT 1")->row;
checkValue(!empty($theme), 'Sample voucher theme required');
$language = $db->query("SELECT code FROM `{$prefix}language` WHERE language_id=" . (int)$theme['language_id'])->row['code'];
$currency = $db->query("SELECT code FROM `{$prefix}currency` WHERE status=1 LIMIT 1")->row['code'];
foreach (array('config_language_id'=>(int)$theme['language_id'], 'config_language'=>$language,
    'config_currency'=>$currency, 'config_email'=>'orders@example.invalid', 'config_name'=>'Recovery QA',
    'config_complete_status'=>array(5), 'config_fraud_status_id'=>8, 'config_mail_protocol'=>'smtp',
    'config_mail_smtp_hostname'=>'127.0.0.1', 'config_mail_smtp_port'=>1, 'config_mail_smtp_timeout'=>1) as $key=>$value) {
    $config->set($key, $value);
}
$registry->set('language', new Language($language));
$registry->set('currency', new Cart\Currency($registry));
class TbankFixtureCart {
    public function getSubTotal() { return 100; }
    public function getProducts() { return array(); }
}
class TbankFixtureCustomer {
    private $id;
    public function __construct($id) { $this->id = $id; }
    public function getId() { return $this->id; }
}
$registry->set('cart', new TbankFixtureCart());
$load->model('checkout/order');
$load->model('extension/payment/tbank');
$load->model('extension/total/coupon');
$proxy = $registry->get('model_extension_total_coupon');
checkValue($proxy instanceof Proxy && property_exists($proxy,'confirm') && !method_exists($proxy,'confirm'),
    'Expected the native OpenCart 2.3 closure-backed total proxy');

$db->query("SET SESSION sql_mode=''");
$cleanup = array();
function insertFixture($table, $columns, $pk) {
    global $db, $prefix, $cleanup;
    $db->query("INSERT INTO `{$prefix}{$table}` SET {$columns}");
    $id = (int)$db->getLastId();
    $cleanup[] = "DELETE FROM `{$prefix}{$table}` WHERE `{$pk}`={$id}";
    return $id;
}
function history($order) {
    global $db, $prefix;
    $values = array();
    foreach (array('coupon_history'=>'amount', 'voucher_history'=>'amount', 'customer_reward'=>'points',
        'customer_transaction'=>'amount', 'affiliate_transaction'=>'amount') as $table=>$amount) {
        $row = $db->query("SELECT COUNT(*) AS n, SUM(`{$amount}`) AS amount FROM `{$prefix}{$table}` WHERE order_id={$order}")->row;
        $values[$table] = array((int)$row['n'], (float)$row['amount']);
    }
    return $values;
}
try {
    $buyer = insertFixture('customer', "email='{$fixtureTag}@example.invalid',status=1", 'customer_id');
    $registry->set('customer', new TbankFixtureCustomer($buyer));
    $partner = insertFixture('affiliate', "email='{$fixtureTag}@example.invalid',status=1,approved=1", 'affiliate_id');
    $order = insertFixture('order', "customer_id={$buyer},affiliate_id={$partner},commission=13,payment_code='tbank',language_id=" . (int)$theme['language_id'], 'order_id');
    foreach (array('coupon_history','voucher_history','customer_reward','customer_transaction','affiliate_transaction') as $table) {
        $cleanup[] = "DELETE FROM `{$prefix}{$table}` WHERE order_id={$order}";
    }
    insertFixture('customer_reward', "customer_id={$buyer},order_id=0,points=100,date_added=NOW()", 'customer_reward_id');
    insertFixture('customer_transaction', "customer_id={$buyer},order_id=0,amount=100,date_added=NOW()", 'customer_transaction_id');
    insertFixture('coupon', "name='Test',code='{$fixtureTag}',type='F',discount=1,uses_total=0,uses_customer=0,status=1,date_start=CURDATE(),date_end=CURDATE()+INTERVAL 1 DAY", 'coupon_id');
    insertFixture('voucher', "code='{$fixtureTag}',voucher_theme_id=" . (int)$theme['voucher_theme_id'] . ",amount=100,status=1,date_added=NOW()", 'voucher_id');
    foreach (array('coupon'=>$fixtureTag,'voucher'=>$fixtureTag,'reward'=>'7','credit'=>'3') as $code=>$arg) {
        insertFixture('order_total', "order_id={$order},code='{$code}',title='Test ({$arg})',value=-3", 'order_total_id');
    }
    $controller = new ControllerExtensionPaymentTbank($registry);
    $recover = new ReflectionMethod($controller,'reconcileOrderTotalsAfterCrash');
    $recover->setAccessible(true);
    $expected = array('coupon_history'=>array(1,-3.0),'voucher_history'=>array(1,-3.0),
        'customer_reward'=>array(1,-7.0),'customer_transaction'=>array(1,-3.0),'affiliate_transaction'=>array(1,13.0));
    // The local SMTP failure happens after the native affiliate model writes its commission.
    // Reconciliation must adopt the recorded commission, including on the next replay.
    $smtpFailures = 0;
    set_error_handler(function ($severity, $message, $file) use (&$smtpFailures) {
        if (basename($file) === 'mail.php' && strpos($message, 'fsockopen()') !== false
            && strpos($message, '127.0.0.1:1') !== false) {
            ++$smtpFailures;
            return true;
        }
        return false;
    });
    try {
        foreach (array(1,2,3) as $attempt) {
            try {
                $recover->invoke($controller,$order,1,5,array(2,5),array(5),true);
            } catch (Exception $failure) {
                if ($attempt !== 1 || $smtpFailures !== 1) {
                    throw $failure;
                }
            }
            $actual = history($order);
            checkValue($actual === $expected, 'Forward replay ' . $attempt . ': ' . json_encode($actual));
        }
    } finally {
        restore_error_handler();
    }
    checkValue($smtpFailures === 1, 'Expected exactly one native affiliate notification attempt');
    foreach (array(1,2) as $attempt) {
        $recover->invoke($controller,$order,5,11,array(2,5),array(5),true);
        foreach (history($order) as $table=>$rows) {
            checkValue($rows === array(0,0.0), $table . ' was not reversed on replay ' . $attempt);
        }
    }
    $db->query("UPDATE `{$prefix}coupon` SET status=0 WHERE code='{$fixtureTag}'");
    $failed = false;
    try {
        $recover->invoke($controller,$order,1,5,array(2,5),array(5),false);
    } catch (Exception $expectedFailure) {
        $failed = true;
    }
    checkValue($failed, 'Native coupon rejection was ignored');
    $db->query("UPDATE `{$prefix}coupon` SET status=1 WHERE code='{$fixtureTag}'");
    unset($proxy->confirm);
    $failed = false;
    try {
        $recover->invoke($controller,$order,1,5,array(2,5),array(5),false);
    } catch (Exception $expectedFailure) {
        $failed = true;
    }
    checkValue($failed, 'Missing native coupon callback was ignored');
    echo "Native coupon, voucher, reward, credit and affiliate recovery passed after failure, replay and reversal.\n";
} finally {
    foreach (array_reverse($cleanup) as $sql) { $db->query($sql); }
}
