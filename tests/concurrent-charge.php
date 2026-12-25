<?php
declare(strict_types=1);
// Two independent database sessions race to reserve the same dispatch. No bank calls.
if (PHP_SAPI !== 'cli' || !getenv('TBANK_TEST_DATABASE') || !getenv('OC3_ROOT')) exit(2);
foreach (['engine/registry', 'engine/model', 'library/config', 'library/db', 'library/db/mysqli'] as $entry) {
    require_once getenv('OC3_ROOT') . '/system/' . $entry . '.php';
}
$child = isset($argv[1]);
$prefix = $child ? $argv[1] : 'qa_race_' . bin2hex(random_bytes(8)) . '_';
if (!preg_match('/^qa_race_[0-9a-f]{16}_$/D', $prefix)) exit(2);
define('DB_PREFIX', $prefix);
define('DIR_SYSTEM', dirname(__DIR__) . '/upload/system/');
require_once dirname(__DIR__) . '/upload/catalog/model/extension/payment/tbank.php';
$db = new DB('mysqli', getenv('TBANK_TEST_HOST') ?: 'localhost', getenv('TBANK_TEST_USER') ?: 'root',
    (string)getenv('TBANK_TEST_PASSWORD'), getenv('TBANK_TEST_DATABASE'), (int)(getenv('TBANK_TEST_PORT') ?: 3306));
$table = DB_PREFIX . 'tbank_transaction';
if ($child) {
    $registry = new Registry();
    $registry->set('db', $db);
    $model = new ModelExtensionPaymentTbank($registry);
    echo "ready\n";
    flush();
    if (fgets(STDIN) !== "go\n") exit(3);
    echo (int)$model->beginSavedCardCharge(20, '2001');
    exit;
}
foreach (['InnoDB', 'MyISAM'] as $engine) {
    $db->query("CREATE TABLE `$table` (payment_id VARCHAR(32) PRIMARY KEY, order_id INT, payment_channel VARCHAR(32),
        status VARCHAR(32), reconcile_required TINYINT, next_reconcile_at DATETIME NULL, date_modified DATETIME NULL) ENGINE=$engine");
    $workers = [];
    try {
        $db->query("INSERT INTO `$table` VALUES ('2001', 20, 'card', 'NEW', 0, NULL, NULL)");
        for ($i = 0; $i < 2; $i++) {
            $worker = proc_open([PHP_BINARY, __FILE__, $prefix], [['pipe','r'], ['pipe','w'], STDERR], $pipes);
            if (!$worker) throw new RuntimeException('Cannot start PHP worker');
            $workers[] = [$worker, $pipes];
        }
        foreach ($workers as list($worker, $pipes)) {
            stream_set_timeout($pipes[1], 10);
            if (fgets($pipes[1]) !== "ready\n") throw new RuntimeException('Worker startup failed');
        }
        foreach ($workers as list($worker, $pipes)) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }
        $results = [];
        foreach ($workers as list($worker, $pipes)) {
            $results[] = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($worker) !== 0) throw new RuntimeException('Worker failed');
        }
        sort($results);
        $row = $db->query("SELECT * FROM `$table` WHERE payment_id = '2001'")->row;
        if ($results !== ['0','1'] || $row['payment_channel'] !== 'saved_card' || (int)$row['reconcile_required'] !== 1) {
            throw new RuntimeException('Expected exactly one reservation and a durable reconciliation marker');
        }
        echo "PASS $engine two concurrent workers, one saved-card reservation, recovery marker persisted\n";
    } finally {
        foreach ($workers as list($worker, $pipes)) {
            if (is_resource($worker)) { proc_terminate($worker); proc_close($worker); }
        }
        $db->query("DROP TABLE `$table`");
    }
}
