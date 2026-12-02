<?php
// The standalone cron loads the store config without executing either front controller.
$tbankPlatformCatalog = defined('DIR_CATALOG') ? DIR_CATALOG : (defined('DIR_APPLICATION') ? DIR_APPLICATION : '');
$tbankPlatformLegacy = defined('VERSION')
    ? version_compare(VERSION, '3.0.0.0', '<')
    : ($tbankPlatformCatalog !== '' && is_file($tbankPlatformCatalog . 'model/extension/extension.php') && !is_file($tbankPlatformCatalog . 'model/setting/extension.php'));

define('TBANK_OC2', $tbankPlatformLegacy);
define('TBANK_SETTINGS', $tbankPlatformLegacy ? 'tbank' : 'payment_tbank');
define('TBANK_ADMIN_TOKEN', $tbankPlatformLegacy ? 'token' : 'user_token');
define('TBANK_EXTENSIONS_ROUTE', $tbankPlatformLegacy ? 'extension/extension' : 'marketplace/extension');
define('TBANK_MODIFICATIONS_ROUTE', $tbankPlatformLegacy ? 'extension/modification' : 'marketplace/modification');
define('TBANK_MAIL_ENGINE', $tbankPlatformLegacy ? 'config_mail_protocol' : 'config_mail_engine');
define('TBANK_AFFILIATE_TABLE', $tbankPlatformLegacy ? 'affiliate_transaction' : 'customer_transaction');
define('TBANK_AFFILIATE_ROW_ID', $tbankPlatformLegacy ? 'affiliate_transaction_id' : 'customer_transaction_id');
define('TBANK_AFFILIATE_ID', $tbankPlatformLegacy ? 'affiliate_id' : 'customer_id');
if (defined('DIR_STORAGE') && DIR_STORAGE !== '') {
    define('TBANK_STORAGE_ROOT', DIR_STORAGE);
} elseif ($tbankPlatformLegacy && defined('DIR_CACHE') && DIR_CACHE !== '') {
    define('TBANK_STORAGE_ROOT', dirname(rtrim(DIR_CACHE, '/\\')) . '/');
}
unset($tbankPlatformLegacy, $tbankPlatformCatalog);
