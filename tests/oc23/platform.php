<?php
/**
 * php platform.php /path/to/installed/storefront expected_major
 * Tests the combined package from CLI, with no front-controller VERSION constant.
 */
if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[2], array('2', '3'), true)) {
    exit(2);
}
require rtrim($argv[1], '/') . '/config.php';
require DIR_SYSTEM . 'library/tbank/TbankApi.php';
$old = $argv[2] === '2';
$group = $old ? 'tbank' : 'payment_tbank';
if (TBANK_OC2 !== $old || TBANK_SETTINGS !== $group ||
    TBANK_ADMIN_TOKEN !== ($old ? 'token' : 'user_token') ||
    TBANK_AFFILIATE_TABLE !== ($old ? 'affiliate_transaction' : 'customer_transaction') ||
    TBANK_EXTENSIONS_ROUTE !== ($old ? 'extension/extension' : 'marketplace/extension') ||
    TBANK_MAIL_ENGINE !== ($old ? 'config_mail_protocol' : 'config_mail_engine')) {
    throw new RuntimeException('Wrong runtime bindings for the installed OpenCart core');
}
foreach (array('AUTHORIZED'=>'authorized','CONFIRMED'=>'confirmed','REFUNDED'=>'refunded','REJECTED'=>'rejected') as $status=>$setting) {
    if (TbankApi::getOrderStatusSettingKey($status) !== $group . '_order_status_' . $setting) {
        throw new RuntimeException('Unexpected setting for ' . $status);
    }
}
echo "CLI core detection and native status settings passed.\n";
