<?php
/** Run once with "admin" and once with "catalog". Supports the same archive overrides as fiscal-notification.php. */
$side = isset($argv[1]) ? $argv[1] : '';
if (PHP_SAPI !== 'cli' || !in_array($side, ['admin', 'catalog'], true)) {
    exit(2);
}
$upload = getenv('TBANK_TEST_UPLOAD') ?: dirname(__DIR__) . '/upload';
define('VERSION', getenv('TBANK_TEST_OC_VERSION') ?: '3.0.3.8');
define('DIR_SYSTEM', $upload . '/system/');
define('DB_PREFIX', 'qa_');
require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
require_once DIR_SYSTEM . 'library/tbank/TbankHoldCapture.php';

class Model { public $db, $cache, $config; }
class LedgerSchemaFixture {
    public $readCount = 0, $inspectCount = 0, $cacheCalls = 0, $current, $dbVersion, $configValues = [];
    public function query($sql) {
        if (strpos($sql, 'SELECT `value` FROM') === 0) {
            $this->readCount++;
            return (object)['row' => ['value' => $this->dbVersion], 'num_rows' => 1];
        }
        if (strpos($sql, 'SHOW COLUMNS FROM') === 0) {
            $this->inspectCount++;
        }
        throw new RuntimeException('Simulated database privileges failure');
    }
    public function escape($value) { return $value; }
    public function get($key) {
        if ($key === 'tbank.db_schema_version') {
            $this->cacheCalls++;
            return $this->current;
        }
        return isset($this->configValues[$key]) ? $this->configValues[$key] : null;
    }
    public function set($key, $value) {
        if ($key === 'tbank.db_schema_version') {
            $this->cacheCalls++;
        }
        $this->configValues[$key] = $value;
    }
}
$route = 'extension/payment/tbank.php';
$modelClass = 'ModelExtensionPaymentTbank';
if (version_compare(VERSION, '4.0', '>=')) {
    define('DIR_EXTENSION', dirname($upload) . '/');
    class_alias('Model', 'Opencart\System\Engine\Model');
    $route = 'payment/tbank.php';
    $modelClass = 'Opencart\\' . ucfirst($side) . '\Model\Extension\Tbank\Payment\Tbank';
} elseif (!is_file($upload . '/' . $side . '/model/' . $route)) {
    $route = 'payment/tbank.php';
    $modelClass = 'ModelPaymentTbank';
}
require_once $upload . '/' . $side . '/model/' . $route;
$model = new $modelClass();
$fixture = new LedgerSchemaFixture();
$fixture->current = (new ReflectionClass($model))->getConstant('DB_SCHEMA_VERSION');
$fixture->dbVersion = 'old-backup';
$model->db = $model->cache = $model->config = $fixture;
if ($model->ensureClosingReceiptColumn() !== false || $model->ensureClosingReceiptColumn() !== false ||
    $fixture->inspectCount !== 2 || $fixture->readCount !== 2 || $fixture->cacheCalls !== 0) {
    throw new RuntimeException('A restored database bypassed schema migration, or a failed migration suppressed retries');
}
$fixture->dbVersion = $fixture->current;
if ($model->ensureClosingReceiptColumn() !== true || $model->ensureClosingReceiptColumn() !== true ||
    $fixture->readCount !== 3 || $fixture->cacheCalls !== 0) {
    throw new RuntimeException('Current schema marker was not read once from the database');
}
if ($model->acquireAdvisoryLock('fixture-payment') !== false) {
    throw new RuntimeException('Database error permitted a payment operation without its lock');
}
foreach ([[], ['released_amount' => null, 'capture_receipt_review' => 0], ['released_amount' => 0]] as $fields) {
    try {
        TbankHoldCapture::submit($model, new TbankApi([]), $fields, 55000, null, '');
        throw new RuntimeException('Captured payment despite an incomplete ledger');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== TbankApi::HOLD_SCHEMA_MESSAGE) {
            throw $error;
        }
    }
}
echo 'PASS ', VERSION, ' ', $side, ': restored DB, migration retry, database marker, payment lock and capture guard.', PHP_EOL;
