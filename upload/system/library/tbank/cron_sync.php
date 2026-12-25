<?php
// Internal PHP CLI Cron Script: Reconcile pending T-Bank transactions via GetState
// without external HTTP requests (immune to WAF / Cloudflare / DDoS / anti-bot rules).
//
// Usage in hosting Cron / Crontab (every 10 minutes):
//   */10 * * * * php /path/to/store/system/library/tbank/cron_sync.php > /dev/null 2>&1
//
// Optional CLI flags:
//   --config=/custom/path/to/config.php   Explicit OpenCart root config.php path
//   --registry-stdin                      Read-only CSV comparison instead of synchronization
//   --limit=30                            Max pending transactions per run (1..100)
//   --store-id=0                          OpenCart multi-store ID (default: 0)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('CLI execution only.');
}

if (trim((string)ini_get('date.timezone')) === '') {
    date_default_timezone_set('UTC');
}

// Parse optional CLI arguments (including --store-id=N BEFORE flock so stores can sync in parallel)
$customConfigPath = '';
$batchLimit       = 30;
$storeId          = 0;
foreach (array_slice($argv ?? [], 1) as $arg) {
    $argStr = (string)$arg;
    if (strpos($argStr, '--config=') === 0) {
        $customConfigPath = trim(substr($argStr, 9));
    } elseif (strpos($argStr, '--limit=') === 0) {
        $batchLimit = max(1, min(100, (int)substr($argStr, 8)));
    } elseif (preg_match('/^--store-id=(\d+)$/', $argStr, $sm)) {
        $storeId = (int)$sm[1];
    }
}

$configCandidates = [];
if ($customConfigPath !== '') {
    $configCandidates[] = $customConfigPath;
}
$configCandidates[] = dirname(__DIR__, 3) . '/config.php';
$configCandidates[] = dirname(__DIR__, 4) . '/config.php';

$loadedConfig = '';
foreach ($configCandidates as $candidate) {
    if ($candidate !== '' && is_file($candidate) && is_readable($candidate)) {
        $loadedConfig = $candidate;
        break;
    }
}

if ($loadedConfig === '') {
    fwrite(STDERR, json_encode([
        'ok'    => false,
        'mode'  => 'cli',
        'error' => 'OpenCart config.php not found. Pass --config=/path/to/config.php.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}

require_once $loadedConfig;
require_once __DIR__ . '/TbankApi.php';

if (!class_exists('mysqli')) {
    fwrite(STDERR, json_encode([
        'ok'    => false,
        'mode'  => 'cli',
        'error' => 'PHP mysqli extension is required for CLI cron sync.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}

// Non-blocking exclusive per-store lock to prevent overlapping cron runs for the same storefront
$lockDir  = TbankApi::getWritableCertDir();
$lockFile = rtrim($lockDir, '/\\') . '/.cron_sync_store_' . $storeId . '.lock';
$lockFp   = @fopen($lockFile, 'c');
if ($lockFp !== false && !@flock($lockFp, LOCK_EX | LOCK_NB)) {
    @fclose($lockFp);
    echo json_encode([
        'ok'       => true,
        'mode'     => 'cli',
        'store_id' => $storeId,
        'skipped'  => true,
        'reason'   => 'Another cron_sync.php instance is already running for store_id=' . $storeId . '.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

$dbHost = defined('DB_HOSTNAME') ? (string)DB_HOSTNAME : 'localhost';
$dbUser = defined('DB_USERNAME') ? (string)DB_USERNAME : '';
$dbPass = defined('DB_PASSWORD') ? (string)DB_PASSWORD : '';
$dbName = defined('DB_DATABASE') ? (string)DB_DATABASE : '';
$dbPort = defined('DB_PORT') && (int)DB_PORT > 0 ? (int)DB_PORT : 3306;
$prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : 'oc_';

mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
if ($db->connect_errno) {
    if ($lockFp !== false) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    fwrite(STDERR, json_encode([
        'ok'    => false,
        'mode'  => 'cli',
        'error' => 'DB connection failed: ' . $db->connect_error,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}

if (!$db->set_charset('utf8mb4')) {
    @$db->set_charset('utf8');
}

if (in_array('--registry-stdin', $argv, true)) {
    try {
        $reader = new \OpenCarter\Tbank\Provider\RegistryCsv();
        $rows = $reader->settlements(STDIN);
        $expected = [];
        $ids = [];
        foreach ($rows as $item) {
            $id = explode('/', $item['id'])[0];
            $ids[$id] = "'".$db->real_escape_string($id)."'";
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $res = $db->query("SELECT t.payment_id,t.confirmed_amount,t.refunded_amount FROM `".$prefix."tbank_transaction` t "
                ."INNER JOIN `".$prefix."order` o ON o.order_id=t.order_id WHERE o.store_id=".(int)$storeId
                ." AND t.payment_id IN (".implode(',', $chunk).")");
            if (!$res) throw new \RuntimeException('Registry unavailable');
            while ($tx = $res->fetch_assoc()) {
                foreach (['payment'=>'confirmed_amount','refund'=>'refunded_amount'] as $type=>$column) {
                    if ($tx[$column]>0) $expected[$tx['payment_id'].'/'.$type] = (int)$tx[$column];
                }
            }
        }
        echo json_encode(\OpenCarter\Acquiring\Core\Reconciliation::compare($expected,$rows)).PHP_EOL;
        exit(0);
    } catch (\Exception $error) {
        fwrite(STDERR,"Cannot compare registry. Check CSV and database.\n");
        exit(1);
    }
}

// Load payment_tbank settings and OpenCart core stock status sets for selected store_id (falling back to store_id = 0)
$paymentByStore = [];
$previousByStore = [];
$storeCoreCfg   = [];
$resSettings = $db->query(
    "SELECT `store_id`, `code`, `key`, `value`, `serialized` FROM `" . $db->real_escape_string($prefix) . "setting` " .
    "WHERE (`code` IN ('payment_tbank','payment_tbank_history') OR (`code` = 'config' AND `key` IN ('config_processing_status', 'config_complete_status', 'config_affiliate_auto', 'config_email'))) " .
    "AND `store_id` IN (0, " . (int)$storeId . ") ORDER BY `store_id` ASC"
);
if ($resSettings instanceof mysqli_result) {
    while ($row = $resSettings->fetch_assoc()) {
        $c = (string)$row['code'];
        $k = (string)$row['key'];
        $v = (string)$row['value'];
        $decoded = !empty($row['serialized']) ? json_decode($v, true) : $v;
        if ($c === 'payment_tbank') {
            $paymentByStore[(int)$row['store_id']][$k] = $decoded;
        } elseif ($c === 'payment_tbank_history') {
            $previousByStore[(int)$row['store_id']][$k] = $decoded;
        } else {
            $storeCoreCfg[$k] = $decoded;
        }
    }
    $resSettings->free();
}

require_once __DIR__ . '/TbankStoreSettings.php';
$settings = TbankStoreSettings::mergePayment('payment_tbank', $paymentByStore[0] ?? [], $storeId > 0 ? ($paymentByStore[$storeId] ?? []) : []);

$stockDeductStatusIds = [];
$completeStatusIds    = [];
foreach (['config_processing_status', 'config_complete_status'] as $cfgKey) {
    if (!empty($storeCoreCfg[$cfgKey]) && is_array($storeCoreCfg[$cfgKey])) {
        foreach ($storeCoreCfg[$cfgKey] as $sid) {
            $sidInt = (int)$sid;
            if ($sidInt > 0) {
                $stockDeductStatusIds[] = $sidInt;
                if ($cfgKey === 'config_complete_status') {
                    $completeStatusIds[] = $sidInt;
                }
            }
        }
    }
}
$stockDeductStatusIds = array_values(array_unique($stockDeductStatusIds));
$completeStatusIds    = array_values(array_unique($completeStatusIds));
if (empty($completeStatusIds)) {
    $completeStatusIds = [5];
}
$affiliateAuto = !empty($storeCoreCfg['config_affiliate_auto']);

$loggingEnabled = !empty($settings['payment_tbank_logging_enabled']);
$maskSensitive  = !isset($settings['payment_tbank_mask_sensitive']) || !empty($settings['payment_tbank_mask_sensitive']);
$maskRecursive  = null;
$maskRecursive  = static function ($val) use (&$maskRecursive) {
    if (!is_array($val)) {
        return $val;
    }
    $out = [];
    foreach ($val as $k => $v) {
        $lk = strtolower((string)$k);
        if (in_array($lk, ['password', 'secret', 'secret_key', 'token', 'pan', 'rebillid', 'rebill_id', 'cardid', 'card_id', 'expdate', 'exp_date'], true)) {
            $out[$k] = '[MASKED]';
        } elseif (is_array($v)) {
            $out[$k] = $maskRecursive($v);
        } else {
            $out[$k] = $v;
        }
    }
    return $out;
};
$logCallback = static function (string $level, string $method, array $context, ?int $orderId = null, ?string $paymentId = null) use ($db, $prefix, $loggingEnabled, $maskSensitive): void {
    if (!$loggingEnabled && strtoupper($level) !== 'ERROR' && strtoupper($level) !== 'WARNING') {
        return;
    }
    $safeCtx = TbankApi::sanitizeLogContext($context, $maskSensitive);
    $json = (string)json_encode($safeCtx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $sql  = "INSERT INTO `" . $db->real_escape_string($prefix) . "tbank_log` SET " .
        "`level` = '" . $db->real_escape_string($level) . "', " .
        "`method` = '" . $db->real_escape_string($method) . "', " .
        "`order_id` = " . ($orderId ? (int)$orderId : 'NULL') . ", " .
        "`payment_id` = " . ($paymentId ? "'" . $db->real_escape_string($paymentId) . "'" : 'NULL') . ", " .
        "`payload` = '" . $db->real_escape_string($json) . "', " .
        "`date_added` = NOW()";
    @$db->query($sql);
};

// Keep Mincifry TLS CA bundle fresh automatically (< 0.1ms when valid)
$sslMode = trim((string)($settings['payment_tbank_ssl_mode'] ?? ''));
if ($sslMode === '') {
    $sslMode = 'mincifry_bundle';
}
if ($sslMode === 'mincifry_bundle') {
    TbankApi::maybeRefreshMincifrySilently($logCallback);
}

$terminalKey = trim((string)($settings['payment_tbank_terminal_key'] ?? ''));
$secretKey   = trim((string)($settings['payment_tbank_secret_key'] ?? ''));
$apiByTerminal = [];
if ($terminalKey !== '' && $secretKey !== '') {
    $apiByTerminal[$terminalKey] = \OpenCarter\Tbank\Provider\Bank::client([
        'terminal_key' => $terminalKey, 'secret_key' => $secretKey,
        'environment' => (string)($settings['payment_tbank_environment'] ?? 'production_tinkoff'),
        'custom_api_url' => (string)($settings['payment_tbank_custom_api_url'] ?? ''),
        'ssl_mode' => $sslMode, 'custom_pem_path' => (string)($settings['payment_tbank_custom_pem_path'] ?? ''),
        'logging_enabled' => $loggingEnabled, 'mask_sensitive' => $maskSensitive,
    ], $logCallback);
}

$gatewayForTerminal = static function (string $rowTerminal) use (&$apiByTerminal, $previousByStore,
    $storeId, $loggingEnabled, $maskSensitive, $logCallback) {
    if (!array_key_exists($rowTerminal, $apiByTerminal)) {
        try {
            $options = TbankStoreSettings::archivedOptions($previousByStore[$storeId] ?? [], $storeId, $rowTerminal);
            if (!$options && $storeId > 0) {
                $options = TbankStoreSettings::archivedOptions($previousByStore[0] ?? [], 0, $rowTerminal);
            }
            $apiByTerminal[$rowTerminal] = $options ? \OpenCarter\Tbank\Provider\Bank::client($options + [
                'logging_enabled' => $loggingEnabled, 'mask_sensitive' => $maskSensitive,
            ], $logCallback) : null;
        } catch (\RuntimeException $error) {
            $apiByTerminal[$rowTerminal] = null;
        }
    }
    return $apiByTerminal[$rowTerminal];
};

$mapOrderStatus = static function (string $status) use ($settings): int {
    return TbankApi::resolveOrderStatusIdForBankStatus($status, $settings);
};

// Dynamic lookback window aligned with payment_tbank_link_ttl (up to 30 days + 1 day buffer, min 7 days)
$linkTtlMin   = max(1440, min(43200, (int)($settings['payment_tbank_link_ttl'] ?? 10080)));
$lookbackDays = max(7, min(60, (int)ceil($linkTtlMin / 1440) + 1));

// Detect whether v3.11.17 order-sync checkpoint, per-step stock movement ledger, and reconcile backoff columns exist
$txTableCols = [];
$resCols = @$db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($prefix) . "tbank_transaction`");
if ($resCols instanceof mysqli_result) {
    while ($cRow = $resCols->fetch_assoc()) {
        if (!empty($cRow['Field'])) {
            $txTableCols[(string)$cRow['Field']] = $cRow;
        }
    }
    $resCols->free();
}
// Migrate the payment ledger even when CLI cron is the first entry point after upgrading files.
if (($txTableCols['released_amount']['Null'] ?? '') !== 'NO' || !isset($txTableCols['capture_receipt_review'])) {
    TbankApi::migrateHoldAccounting(static function ($sql) use ($db) {
        if (!$db->query($sql)) {
            throw new \RuntimeException('Не удалось обновить учёт холдов в базе магазина.');
        }
    }, $db->real_escape_string($prefix), $txTableCols);
}
$hasOrderSyncCols = isset($txTableCols['order_sync_status']);
$hasReconcileCol  = isset($txTableCols['reconcile_required']);
$hasProgressCol   = isset($txTableCols['order_sync_progress']);
$hasBackoffCols   = isset($txTableCols['reconcile_attempts']) && isset($txTableCols['next_reconcile_at']);
$hasAmountModeCol = isset($txTableCols['amount_mode']);

require_once __DIR__ . '/TbankCliDb.php';
require_once __DIR__ . '/TbankOperations.php';
require_once __DIR__ . '/TbankInitRecovery.php';
require_once __DIR__ . '/TbankTransactionWriter.php';
require_once __DIR__ . '/TbankClosingWorker.php';

$operationsDb = new TbankCliDb($db);
TbankOperations::install($operationsDb);
$operations = new TbankOperations($operationsDb);
$writer = new TbankTransactionWriter($operationsDb, $logCallback);
foreach ($operations->dueInits($storeId) as $due) {
    $orderId = (int)$due['order_id'];
    $lock = 'tbank_pay_' . $orderId;
    $locked = $operationsDb->query("SELECT GET_LOCK('" . $lock . "', 0) AS lck")->row;
    if (empty($locked['lck'])) {
        continue;
    }
    try {
        $intent = $operations->pendingInit($orderId);
        if (!$intent || $intent !== $due) {
            continue;
        }
        $operations->postponeInit($intent);
        $snapshot = TbankInitRecovery::snapshot($intent);
        if (!$snapshot) {
            continue;
        }
        $api = $gatewayForTerminal($snapshot['terminal_key']);
        if (!$api) {
            continue;
        }
        $resolved = TbankInitRecovery::lookup($api, $intent, $snapshot);
        if ($resolved['state'] === 'absent') {
            $operations->finishInit($intent);
        } elseif ($resolved['state'] === 'found') {
            $writer->createTransaction(TbankInitRecovery::transaction($resolved, $snapshot));
            if (TbankInitRecovery::canResume($resolved, $snapshot)) {
                $operations->finishInit($intent);
            }
        }
    } catch (\Throwable $error) {
        $logCallback('WARNING', 'INIT_RECOVERY_FAILED', [], $orderId);
    } finally {
        $operationsDb->query("SELECT RELEASE_LOCK('" . $lock . "')");
    }
}

$trackedOrderStatuses = TbankApi::RESOLVED_CHARGE_STATUSES;

// Multi-store safe Fair 4-Bucket Queue (fresh buyer payments, active/unsynced, secondary partials, due reconcile_required with backoff)
// Prevents stuck reconcile_required refunds from starving NEW / active checkout payments.
$selectSyncCols = ($hasOrderSyncCols ? ", t.`order_sync_status`, t.`order_sync_confirmed`, t.`order_sync_refunded`" : "")
    . ($hasReconcileCol ? ", t.`reconcile_required`" : "")
    . ($hasProgressCol ? ", t.`order_sync_progress`" : "")
    . ($hasBackoffCols ? ", t.`reconcile_attempts`, t.`next_reconcile_at`" : "")
    . ($hasAmountModeCol ? ", t.`amount_mode`" : "");

$escPrefix = $db->real_escape_string($prefix);
$baseSql   = "SELECT t.`transaction_id`, t.`order_id`, t.`payment_id`, t.`terminal_key`, t.`pay_type`, t.`amount`, t.`confirmed_amount`, t.`released_amount`, t.`refunded_amount`, t.`status`" . $selectSyncCols . " " .
    "FROM `" . $escPrefix . "tbank_transaction` t " .
    "INNER JOIN `" . $escPrefix . "order` o ON o.`order_id` = t.`order_id` " .
    "WHERE o.`store_id` = '" . (int)$storeId . "' " .
    "AND (t.`date_added` >= DATE_SUB(NOW(), INTERVAL " . (int)$lookbackDays . " DAY)"
    . " OR t.`status` IN ('NEW','FORM_SHOWED','AUTHORIZING','CONFIRMING','3DS_CHECKING','3DS_CHECKED','REVERSING','REFUNDING','AUTHORIZED','PARTIAL_REVERSED')"
    . ($hasProgressCol ? " OR COALESCE(t.`order_sync_progress`, '') <> ''" : "")
    . ($hasReconcileCol ? " OR t.`reconcile_required` = 1" : "")
    . (isset($txTableCols['payment_channel'])
        ? " OR (t.`payment_channel` = 'saved_card' AND t.`status` NOT IN ('" . implode("','", $trackedOrderStatuses) . "'))"
        : "")
    . ") ";

$unsyncedCond = "";
if ($hasOrderSyncCols) {
    $unsyncedCond = " OR (t.`status` IN ('AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED', 'REFUNDED', 'REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED') " .
        "AND (t.`order_sync_status` <> t.`status` OR t.`order_sync_confirmed` <> t.`confirmed_amount` OR t.`order_sync_refunded` <> CASE WHEN t.`status` IN ('REVERSED','PARTIAL_REVERSED') THEN t.`released_amount` ELSE t.`refunded_amount` END" .
        ($hasProgressCol ? " OR COALESCE(t.`order_sync_progress`, '') <> ''" : "") . "))";
}
$notReconcileSql = $hasReconcileCol ? "AND t.`reconcile_required` = '0' " : "";

$fetchBucket = static function (string $whereExtra, string $orderSql, int $lim, array &$seenPids) use ($db, $baseSql): array {
    if ($lim <= 0) {
        return [];
    }
    $excludeSql = '';
    if (!empty($seenPids)) {
        $escaped = [];
        foreach (array_keys($seenPids) as $sp) {
            $escaped[] = "'" . $db->real_escape_string((string)$sp) . "'";
        }
        $excludeSql = "AND t.`payment_id` NOT IN (" . implode(',', $escaped) . ") ";
    }
    $rows = [];
    $res  = $db->query($baseSql . $whereExtra . $excludeSql . $orderSql . " LIMIT " . (int)$lim);
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $pid = (string)$row['payment_id'];
            $seenPids[$pid] = true;
            $rows[] = $row;
        }
        $res->free();
    }
    return $rows;
};

$quotas   = TbankApi::computeQueueBucketQuotas($batchLimit);
$seenPids = [];
$pending  = [];

$pollOrder = $hasBackoffCols
    ? "ORDER BY COALESCE(t.`next_reconcile_at`, t.`date_modified`) ASC, t.`date_modified` ASC, t.`transaction_id` ASC"
    : "ORDER BY t.`date_modified` ASC, t.`transaction_id` ASC";

// Bucket 1: Fresh buyer checkout payments (guaranteed 35% of batch — NEVER starved by CONFIRMING or reconcile_required)
$savedCardPending = isset($txTableCols['payment_channel'])
    ? " OR (t.`payment_channel` = 'saved_card' AND t.`status` NOT IN ('" . implode("','", $trackedOrderStatuses) . "'))"
    : '';
$freshWhere = $notReconcileSql . "AND (t.`status` IN ('NEW', 'FORM_SHOWED', 'AUTHORIZING', '3DS_CHECKING', '3DS_CHECKED')" . $savedCardPending . ") ";
$pending = array_merge($pending, $fetchBucket($freshWhere, $pollOrder, (int)$quotas['fresh'], $seenPids));

// Bucket 2: In-flight bank transitions & unsynced / interrupted order syncs (30% of batch)
$inflightWhere = $notReconcileSql . "AND (t.`status` IN ('CONFIRMING', 'REVERSING', 'REFUNDING')" . $unsyncedCond . ") ";
$pending = array_merge($pending, $fetchBucket($inflightWhere, $pollOrder, (int)$quotas['inflight'], $seenPids));

// Bucket 3: Long-lived monitoring states (15% of batch)
$secondaryWhere = $notReconcileSql . "AND t.`status` IN ('AUTHORIZED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED') ";
$pending = array_merge($pending, $fetchBucket($secondaryWhere, $pollOrder, (int)$quotas['secondary'], $seenPids));

// Bucket 4: Due reconcile_required=1 rows respecting exponential backoff (capped at 20% of batch)
$reconcileWhere = '';
$reconcileOrder = "ORDER BY t.`date_modified` ASC, t.`transaction_id` ASC";
if ($hasReconcileCol) {
    $dueCond = $hasBackoffCols ? "AND (t.`next_reconcile_at` IS NULL OR t.`next_reconcile_at` <= NOW()) " : "";
    $reconcileWhere = "AND t.`reconcile_required` = '1' " . $dueCond;
    if ($hasBackoffCols) {
        $reconcileOrder = "ORDER BY COALESCE(t.`next_reconcile_at`, t.`date_modified`) ASC, t.`reconcile_attempts` ASC, t.`date_modified` ASC";
    }
    $pending = array_merge($pending, $fetchBucket($reconcileWhere, $reconcileOrder, (int)$quotas['reconcile'], $seenPids));
}

// Work-stealing fill: if any bucket had fewer rows than its quota, fill leftover capacity (fresh -> inflight -> secondary -> due reconcile)
$leftover = $batchLimit - count($pending);
if ($leftover > 0) {
    $pending  = array_merge($pending, $fetchBucket($freshWhere, $pollOrder, $leftover, $seenPids));
    $leftover = $batchLimit - count($pending);
}
if ($leftover > 0) {
    $pending  = array_merge($pending, $fetchBucket($inflightWhere, $pollOrder, $leftover, $seenPids));
    $leftover = $batchLimit - count($pending);
}
if ($leftover > 0) {
    $pending  = array_merge($pending, $fetchBucket($secondaryWhere, $pollOrder, $leftover, $seenPids));
    $leftover = $batchLimit - count($pending);
}
if ($leftover > 0 && $hasReconcileCol) {
    $pending = array_merge($pending, $fetchBucket($reconcileWhere, $reconcileOrder, $leftover, $seenPids));
}

$updated = 0;
$errors  = 0;

// Advances next_reconcile_at (+60s soft poll rotation) so unchanged rows always rotate strictly behind never-polled rows,
// even when Cron runs multiple times within the same second.
$touchTx = static function (string $pid) use ($db, $escPrefix, $hasBackoffCols): void {
    $extraSet = $hasBackoffCols ? ", `next_reconcile_at` = DATE_ADD(NOW(), INTERVAL 60 SECOND)" : "";
    @$db->query(
        "UPDATE `" . $escPrefix . "tbank_transaction` " .
        "SET `date_modified` = NOW()" . $extraSet . " WHERE `payment_id` = '" . $db->real_escape_string($pid) . "'"
    );
};

$recordBackoff = static function (string $pid, int $prevAttempts) use ($db, $escPrefix, $hasBackoffCols): void {
    $nextAttempts = max(0, $prevAttempts) + 1;
    $delaySec     = TbankApi::computeReconcileBackoffSeconds($prevAttempts);
    if ($hasBackoffCols) {
        @$db->query(
            "UPDATE `" . $escPrefix . "tbank_transaction` SET " .
            "`reconcile_attempts` = '" . $nextAttempts . "', " .
            "`next_reconcile_at` = DATE_ADD(NOW(), INTERVAL " . $delaySec . " SECOND), " .
            "`date_modified` = NOW() " .
            "WHERE `payment_id` = '" . $db->real_escape_string($pid) . "'"
        );
    } else {
        @$db->query(
            "UPDATE `" . $escPrefix . "tbank_transaction` SET `date_modified` = NOW() " .
            "WHERE `payment_id` = '" . $db->real_escape_string($pid) . "'"
        );
    }
};

$saveProgress = static function (string $pid, array $plan) use ($db, $escPrefix, $hasProgressCol): bool {
    if (!$hasProgressCol) {
        return true;
    }
    $json = (string)json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return (bool)$db->query(
        "UPDATE `" . $escPrefix . "tbank_transaction` " .
        "SET `order_sync_progress` = '" . $db->real_escape_string($json) . "', `date_modified` = NOW() " .
        "WHERE `payment_id` = '" . $db->real_escape_string($pid) . "'"
    );
};

$dbSelect = static function (string $sql) use ($db) {
    $res = $db->query($sql);
    if (!($res instanceof mysqli_result)) {
        return false;
    }
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $res->free();
    return $rows;
};

$dbExecute = static function (string $sql) use ($db): bool {
    return (bool)$db->query($sql);
};

$dbEscape = static function (string $val) use ($db): string {
    return $db->real_escape_string($val);
};

foreach ($pending as $tx) {
    $paymentId    = (string)$tx['payment_id'];
    $orderId      = (int)$tx['order_id'];
    $oldStatus    = strtoupper((string)$tx['status']);
    $isReconcileQ = $hasReconcileCol && !empty($tx['reconcile_required']);
    $prevAttempts = $hasBackoffCols ? (int)($tx['reconcile_attempts'] ?? 0) : 0;

    // Acquire same per-PaymentId MySQL advisory lock as webhook() to avoid race conditions & duplicate history/stock deduction
    $whLockName = 'tbank_wh_' . substr($paymentId, 0, 32);
    $gotLock    = false;
    $resLock    = @$db->query("SELECT GET_LOCK('" . $db->real_escape_string($whLockName) . "', 2) AS lck");
    if ($resLock instanceof mysqli_result) {
        $lckRow  = $resLock->fetch_assoc();
        $gotLock = is_array($lckRow) && ((int)($lckRow['lck'] ?? 0) === 1);
        $resLock->free();
    }
    if (!$gotLock) {
        $logCallback('WARNING', 'CLI_CRON_LOCK_BUSY', [
            'payment_id' => $paymentId,
            'order_id'   => $orderId,
        ], $orderId, $paymentId);
        continue;
    }

    try {
        // Re-read current DB row inside lock in case webhook or HTTP cron already transitioned this payment
        $freshRow = null;
        $resFresh = $db->query(
            "SELECT `order_id`, `terminal_key`, `status`, `pay_type`, `amount`, `confirmed_amount`, `refunded_amount`, `released_amount`, (`sale_refund_receipt` IS NOT NULL AND `sale_refund_receipt` = '') AS no_fiscal_receipt"
            . ($hasOrderSyncCols ? ", `order_sync_status`, `order_sync_confirmed`, `order_sync_refunded`" : "")
            . ($hasReconcileCol ? ", `reconcile_required`" : "")
            . ($hasProgressCol ? ", `order_sync_progress`" : "")
            . ($hasBackoffCols ? ", `reconcile_attempts`" : "")
            . ($hasAmountModeCol ? ", `amount_mode`" : "") . " " .
            "FROM `" . $escPrefix . "tbank_transaction` " .
            "WHERE `payment_id` = '" . $db->real_escape_string($paymentId) . "' LIMIT 1"
        );
        if ($resFresh instanceof mysqli_result) {
            $freshRow = $resFresh->fetch_assoc();
            $resFresh->free();
            if ($freshRow !== null) {
                $oldStatus              = strtoupper((string)$freshRow['status']);
                $tx['pay_type']         = (string)($freshRow['pay_type'] ?? ($tx['pay_type'] ?? 'O'));
                $tx['amount']           = (int)$freshRow['amount'];
                $tx['confirmed_amount'] = (int)$freshRow['confirmed_amount'];
                $tx['refunded_amount']  = (int)$freshRow['refunded_amount'];
                $tx['released_amount']  = $freshRow['released_amount'];
                $tx['sale_refund_receipt'] = !empty($freshRow['no_fiscal_receipt']) ? '' : null;
                if ($hasOrderSyncCols) {
                    $tx['order_sync_status']    = (string)($freshRow['order_sync_status'] ?? '');
                    $tx['order_sync_confirmed'] = (int)($freshRow['order_sync_confirmed'] ?? 0);
                    $tx['order_sync_refunded']  = (int)($freshRow['order_sync_refunded'] ?? 0);
                }
                if ($hasReconcileCol) {
                    $tx['reconcile_required'] = (int)($freshRow['reconcile_required'] ?? 0);
                }
                if ($hasProgressCol) {
                    $tx['order_sync_progress'] = (string)($freshRow['order_sync_progress'] ?? '');
                }
                if ($hasBackoffCols) {
                    $prevAttempts = (int)($freshRow['reconcile_attempts'] ?? 0);
                }
                if ($hasAmountModeCol) {
                    $tx['amount_mode'] = (string)($freshRow['amount_mode'] ?? 'full');
                }
            }
        }

        if (!$freshRow || (int)$freshRow['order_id'] !== $orderId
            || (string)$freshRow['terminal_key'] !== (string)$tx['terminal_key']) {
            $errors++;
            continue;
        }
        $isReconcileQ = $hasReconcileCol && !empty($tx['reconcile_required']);
        $rowTerminal = (string)$tx['terminal_key'];
        $api = $gatewayForTerminal($rowTerminal);
        $state = $api ? \OpenCarter\Tbank\Provider\Bank::forClient($api)->read($paymentId)->evidence() : [];
        if (empty($state['Success']) || empty($state['Status'])) {
            $errors++;
            if ($isReconcileQ) {
                $recordBackoff($paymentId, $prevAttempts);
            } else {
                $touchTx($paymentId);
            }
            continue;
        }

        $rawBankStatus = strtoupper(trim((string)$state['Status']));
        $newStatus     = $rawBankStatus;

        $txAmount        = (int)$tx['amount'];
        $txPayType       = strtoupper((string)($tx['pay_type'] ?? 'O'));
        $txAmountMode    = strtolower(trim((string)($tx['amount_mode'] ?? 'full')));
        $confirmedBefore = (int)($tx['confirmed_amount'] ?? 0);
        $refundedBefore  = TbankApi::cancelledAmount($tx, $rawBankStatus);
        $effectiveBase   = ($confirmedBefore > 0 && $confirmedBefore <= $txAmount) ? $confirmedBefore : $txAmount;

        // Guard: quarantined unverified webhook rows (no saved local Init attempt) MUST stay held for manual/operator review
        if ($txAmountMode === 'unverified_webhook' || $txAmount <= 0) {
            $logCallback('WARNING', 'CLI_CRON_UNVERIFIED_TX_HELD', [
                'payment_id'   => $paymentId,
                'order_id'     => $orderId,
                'bank_status'  => $rawBankStatus,
                'bank_amount'  => isset($state['Amount']) ? (int)$state['Amount'] : 0,
                'amount_mode'  => $txAmountMode,
            ], $orderId, $paymentId);
            $recordBackoff($paymentId, $prevAttempts);
            continue;
        }

        // Strict bank-confirmed amount verification on AUTHORIZED / CONFIRMED against saved local Init attempt
        // (missing, non-numeric, zero, or mismatched Amount MUST stay on reconciliation — NEVER substitute local $txAmount!)
        $stateAmtKop = TbankApi::extractGatewayAmountKop($state);
        $amtCheck    = TbankApi::validateTransactionAmount($tx, $rawBankStatus, $stateAmtKop);
        if (TbankApi::unknownRefundBase($tx, $rawBankStatus)) {
            $amtCheck = ['ok' => false, 'reason' => 'unknown_captured_amount'];
        }
        if (empty($amtCheck['ok'])) {
            $logCode = (($amtCheck['code'] ?? '') === 'mismatch') ? 'CLI_CRON_AMOUNT_MISMATCH' : 'CLI_CRON_AMOUNT_MISSING';
            $logCallback('ERROR', $logCode, [
                'payment_id' => $paymentId,
                'order_id'   => $orderId,
                'expected'   => $txAmount,
                'received'   => $stateAmtKop,
                'reason'     => (string)($amtCheck['reason'] ?? 'invalid_amount'),
                'pay_type'   => $txPayType,
                'status'     => $rawBankStatus,
            ], $orderId, $paymentId);
            if ($hasReconcileCol) {
                @$db->query(
                    "UPDATE `" . $escPrefix . "tbank_transaction` SET `reconcile_required` = '1', `date_modified` = NOW() " .
                    "WHERE `payment_id` = '" . $db->real_escape_string($paymentId) . "'"
                );
            }
            $recordBackoff($paymentId, $prevAttempts);
            continue;
        }

        $nextConfirmed = $confirmedBefore;
        $nextRefunded  = $refundedBefore;
        $holdOrderSync = false;
        $conflictNote  = '';

        if (in_array($rawBankStatus, ['REFUNDED', 'REVERSED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
            $recBase = in_array($rawBankStatus, ['REVERSED', 'PARTIAL_REVERSED'], true) ? $txAmount : $effectiveBase;
            $rec     = TbankApi::reconcileRefundState($rawBankStatus, $recBase, $refundedBefore, null, null, $state);
            $newStatus     = (string)$rec['status'];
            $nextRefunded  = (int)$rec['refunded_amount'];
            $holdOrderSync = !empty($rec['hold_order_sync']);
            if (!empty($rec['conflict'])) {
                $conflictNote = (string)$rec['reason'];
                $logCallback('WARNING', 'CLI_CRON_REFUND_STATUS_CONFLICT', [
                    'payment_id'      => $paymentId,
                    'order_id'        => $orderId,
                    'bank_status'     => $rawBankStatus,
                    'bank_amount'     => $state['Amount'] ?? null,
                    'reconciled_to'   => $newStatus,
                    'refunded_amount' => $nextRefunded,
                    'reason'          => $conflictNote,
                ], $orderId, $paymentId);
            }
        }

        if (TbankApi::isStatusRegression($oldStatus, $newStatus)) {
            $touchTx($paymentId);
            continue;
        }

        if ($newStatus === 'CONFIRMED') {
            // $stateAmtKop is already strictly validated (> 0 and matched) by validateConfirmedGatewayAmount()
            $nextConfirmed = (int)$stateAmtKop;
        } elseif (in_array($newStatus, ['REFUNDED', 'PARTIAL_REFUNDED'], true) && $confirmedBefore <= 0 && $txAmount > 0) {
            $nextConfirmed = $txAmount;
        }

        $isTracked     = in_array($newStatus, $trackedOrderStatuses, true);
        if (!\OpenCarter\Acquiring\Core\ApplyObservation::needsWork(
            $tx,
            new \OpenCarter\Acquiring\Core\Settlement($oldStatus, $confirmedBefore, $refundedBefore),
            new \OpenCarter\Acquiring\Core\Settlement($newStatus, $nextConfirmed, $nextRefunded),
            $holdOrderSync, $isTracked, $hasOrderSyncCols
        )) {
            $touchTx($paymentId);
            continue;
        }

        $setParts = [
            "`status` = '" . $db->real_escape_string($newStatus) . "'",
            "`date_modified` = NOW()",
        ];
        if ($newStatus === 'CONFIRMED' && $nextConfirmed !== $confirmedBefore) {
            foreach (TbankApi::captureAccounting($tx, $nextConfirmed) as $column => $value) {
                $setParts[] = "`" . $column . "` = " . ($value === null ? 'NULL' : (string)(int)$value);
            }
        } elseif ($nextConfirmed !== $confirmedBefore) {
            $setParts[] = "`confirmed_amount` = '" . $nextConfirmed . "'";
        }
        if ($nextRefunded !== $refundedBefore) {
            $setParts[] = "`" . TbankApi::cancellationColumn($newStatus) . "` = '" . $nextRefunded . "'";
        }
        if (in_array($newStatus, ['REFUNDED', 'REVERSED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
            $setParts[] = "`admin_refunded_pending` = '0'";
        }
        if ($hasReconcileCol && $holdOrderSync) {
            $setParts[] = "`reconcile_required` = '1'";
        }

        $stored = $db->query(
            "UPDATE `" . $escPrefix . "tbank_transaction` SET " .
            implode(', ', $setParts) .
            " WHERE `payment_id` = '" . $db->real_escape_string($paymentId) . "'"
        );

        if ($holdOrderSync) {
            $recordBackoff($paymentId, $prevAttempts);
        }

        if (!$stored) {
            $errors++;
            continue;
        }
        $settlement = new \OpenCarter\Acquiring\Core\Settlement($newStatus, $nextConfirmed, $nextRefunded);
        $orderWriteOk = $settlement->apply(static function () use (
            $mapOrderStatus, $newStatus, $orderId, $db, $escPrefix, $paymentId, $logCallback, $holdOrderSync,
            $conflictNote, $nextConfirmed, $nextRefunded, $prefix, $stockDeductStatusIds, $hasProgressCol, $tx,
            $dbSelect, $dbExecute, $dbEscape, $saveProgress, $completeStatusIds, $affiliateAuto, $hasReconcileCol,
            $recordBackoff, $prevAttempts
        ) {
            $orderWriteOk   = true;
            $targetOcStatus = $mapOrderStatus($newStatus);
            if ($orderId <= 0) return false;
            // Stale-attempt guard: never downgrade an order that already has another paid transaction
            $skipOrderStatusOverwrite = false;
            if (in_array($newStatus, ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'], true)) {
                $resPaid = $db->query(
                    "SELECT `transaction_id` FROM `" . $escPrefix . "tbank_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' " .
                    "AND `payment_id` != '" . $db->real_escape_string($paymentId) . "' " .
                    "AND `status` IN ('AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED') LIMIT 1"
                );
                if (!$resPaid) return false;
                if ($resPaid instanceof mysqli_result) {
                    $skipOrderStatusOverwrite = ($resPaid->num_rows > 0);
                    $resPaid->free();
                }
            }

            if ($skipOrderStatusOverwrite) {
                $logCallback('INFO', 'CLI_CRON_SKIP_STALE_FAIL', [
                    'payment_id' => $paymentId,
                    'order_id'   => $orderId,
                    'status'     => $newStatus,
                ], $orderId, $paymentId);
            } else {
                $currentOcStatus = -1;
                $resOrder = $db->query(
                    "SELECT `order_status_id` FROM `" . $escPrefix . "order` " .
                    "WHERE `order_id` = '" . $orderId . "' LIMIT 1"
                );
                if ($resOrder instanceof mysqli_result) {
                    $oRow = $resOrder->fetch_assoc();
                    if ($oRow !== null) {
                        $currentOcStatus = (int)$oRow['order_status_id'];
                    }
                    $resOrder->free();
                }

                if ($currentOcStatus < 0) return false;
                if ($holdOrderSync) {
                    // Contradictory refund response: record audit note ONCE and keep reconcile_required=1 (NEVER mark order_sync_status done!)
                    if ($currentOcStatus > 0) {
                        $dupNote = false;
                        $resDup = @$db->query(
                            "SELECT `order_history_id` FROM `" . $escPrefix . "order_history` " .
                            "WHERE `order_id` = '" . $orderId . "' " .
                            "AND `comment` LIKE '%" . $db->real_escape_string('PaymentId #' . $paymentId) . "%' " .
                            "AND `comment` LIKE '%до сверки%' LIMIT 1"
                        );
                        if ($resDup instanceof mysqli_result) {
                            $dupNote = ($resDup->num_rows > 0);
                            $resDup->free();
                        }
                        if (!$dupNote) {
                            $comment = 'Т-Банк CLI Cron GetState (PaymentId #' . $paymentId . '): ' . ($conflictNote !== '' ? $conflictNote : ('требуется сверка статуса ' . $newStatus . ' до сверки'));
                            $orderWriteOk = (bool)$db->query(
                                "INSERT INTO `" . $escPrefix . "order_history` SET " .
                                "`order_id` = '" . $orderId . "', " .
                                "`order_status_id` = '" . $currentOcStatus . "', " .
                                "`notify` = 0, " .
                                "`comment` = '" . $db->real_escape_string($comment) . "', " .
                                "`date_added` = NOW()"
                            );
                        }
                    }
                } elseif ($currentOcStatus >= 0 && ($targetOcStatus > 0 || $currentOcStatus > 0)) {
                    // Shared atomic per-product (pd) and per-option (od) Write-Ahead Plan engine (identical to HTTP recovery)
                    $planKey = \OpenCarter\Acquiring\Core\Settlement::planKey($newStatus, $targetOcStatus, $nextConfirmed, $nextRefunded);
                    $comment = ($targetOcStatus > 0)
                        ? ('Т-Банк CLI Cron GetState (PaymentId #' . $paymentId . '): статус обновлён на ' . $newStatus)
                        : ('Т-Банк CLI Cron GetState (PaymentId #' . $paymentId . '): статус ' . $newStatus . ' (статус заказа не изменялся по настройке модуля)');

                    $planRes = TbankApi::executeOrderSyncPlan([
                        'db_prefix'              => $prefix,
                        'order_id'               => $orderId,
                        'payment_id'             => $paymentId,
                        'plan_key'               => $planKey,
                        'current_oc_status'      => $currentOcStatus,
                        'target_oc_status'       => $targetOcStatus,
                        'stock_status_ids'       => $stockDeductStatusIds,
                        'existing_progress_json' => $hasProgressCol ? (string)($tx['order_sync_progress'] ?? '') : '',
                        'history_comment'        => $comment,
                    ], [
                        'select'        => $dbSelect,
                        'execute'       => $dbExecute,
                        'escape'        => $dbEscape,
                        'save_progress' => static function (array $planState) use ($saveProgress, $paymentId): bool {
                            return $saveProgress($paymentId, $planState);
                        },
                    ]);
                    $orderWriteOk = !empty($planRes['ok']);
                    if ($orderWriteOk && !empty($planRes['plan']) && is_array($planRes['plan']) && !empty($planRes['plan']['nr'])) {
                        $recToStatus = (int)($planRes['plan']['to'] ?? $targetOcStatus);
                        $extrasRes   = TbankApi::reconcileOpenCartOrderExtras([
                            'db_prefix'           => $prefix,
                            'order_id'            => $orderId,
                            'from_status_id'      => (int)($planRes['plan']['fr'] ?? 0),
                            'to_status_id'        => $recToStatus > 0 ? $recToStatus : $targetOcStatus,
                            'stock_status_ids'    => $stockDeductStatusIds,
                            'complete_status_ids' => $completeStatusIds,
                            'affiliate_auto'      => $affiliateAuto,
                        ], [
                            'select'  => $dbSelect,
                            'execute' => $dbExecute,
                            'escape'  => $dbEscape,
                        ]);
                        if (empty($extrasRes['ok'])) {
                            $orderWriteOk = false;
                            if ($hasReconcileCol) {
                                @$db->query(
                                    "UPDATE `" . $escPrefix . "tbank_transaction` SET `reconcile_required` = '1', `date_modified` = NOW() " .
                                    "WHERE `payment_id` = '" . $db->real_escape_string($paymentId) . "'"
                                );
                            }
                            $recordBackoff($paymentId, $prevAttempts);
                            $logCallback('ERROR', 'CLI_CRON_ORDER_EXTRAS_FAILED', [
                                'payment_id' => $paymentId,
                                'order_id'   => $orderId,
                                'stage'      => (string)($extrasRes['stage'] ?? 'order_extras_failed'),
                                'errors'     => $extrasRes['errors'] ?? [],
                            ], $orderId, $paymentId);
                        }
                    }
                    if (!$orderWriteOk && !empty($planRes['needs_reconcile'])) {
                        if ($hasReconcileCol) {
                            @$db->query(
                                "UPDATE `" . $escPrefix . "tbank_transaction` SET `reconcile_required` = '1', `date_modified` = NOW() " .
                                "WHERE `payment_id` = '" . $db->real_escape_string($paymentId) . "'"
                            );
                        }
                        $recordBackoff($paymentId, $prevAttempts);
                        $logCallback('WARNING', 'CLI_CRON_STOCK_RECONCILE_REQUIRED', [
                            'payment_id' => $paymentId,
                            'order_id'   => $orderId,
                            'stage'      => (string)($planRes['stage'] ?? 'ambiguous_myisam_stock'),
                        ], $orderId, $paymentId);
                    }
                }
            }
            return $orderWriteOk;
        }, static function ($newStatus, $nextConfirmed, $nextRefunded) use (
            $hasOrderSyncCols, $db, $hasReconcileCol, $hasProgressCol, $hasBackoffCols, $escPrefix, $paymentId
        ) {
            if (!$hasOrderSyncCols) return true;
            $doneSets = [
                "`order_sync_status` = '" . $db->real_escape_string($newStatus) . "'",
                "`order_sync_confirmed` = '" . $nextConfirmed . "'",
                "`order_sync_refunded` = '" . $nextRefunded . "'",
                "`date_modified` = NOW()",
            ];
            if ($hasReconcileCol) {
                $doneSets[] = "`reconcile_required` = '0'";
            }
            if ($hasProgressCol) {
                $doneSets[] = "`order_sync_progress` = ''";
            }
            if ($hasBackoffCols) {
                $doneSets[] = "`reconcile_attempts` = '0'";
                $doneSets[] = "`next_reconcile_at` = NULL";
            }
            return (bool)$db->query(
                "UPDATE `" . $escPrefix . "tbank_transaction` SET " .
                implode(', ', $doneSets) .
                " WHERE `payment_id` = '" . $db->real_escape_string($paymentId) . "'"
            );
        }, $holdOrderSync, $isTracked);

        if (!$orderWriteOk) {
            $errors++;
            $logCallback('ERROR', 'CLI_CRON_ORDER_SYNC_FAILED', [
                'payment_id' => $paymentId,
                'order_id'   => $orderId,
                'status'     => $newStatus,
                'db_error'   => $db->error,
            ], $orderId, $paymentId);
            continue;
        }

        $logCallback('INFO', 'CLI_CRON_SYNC', [
            'payment_id'      => $paymentId,
            'order_id'        => $orderId,
            'from'            => $oldStatus,
            'to'              => $newStatus,
            'hold_order_sync' => $holdOrderSync,
        ], $orderId, $paymentId);

        $updated++;
    } finally {
        if ($gotLock) {
            $resRel = @$db->query("SELECT RELEASE_LOCK('" . $db->real_escape_string($whLockName) . "')");
            if ($resRel instanceof mysqli_result) {
                $resRel->free();
            }
        }
    }
}

$settings['payment_tbank_email_company'] = !empty($settings['payment_tbank_email_company'])
    ? $settings['payment_tbank_email_company'] : ($storeCoreCfg['config_email'] ?? '');
$closingWorker = new TbankClosingWorker($operationsDb);
foreach ($operations->dueClosings($storeId) as $job) {
    try {
        $closingWorker->run($job, $settings, $gatewayForTerminal, $logCallback);
    } catch (\Throwable $error) {
        $operations->postponeClosing($job);
        $logCallback('WARNING', 'CLOSING_JOB_WAITING', [], (int)$job['order_id']);
    }
}

// Routine log rotation (30 days TTL, preserving PayLinkEmail:Sent audit records)
@$db->query(
    "DELETE FROM `" . $db->real_escape_string($prefix) . "tbank_log` " .
    "WHERE `method` <> 'PayLinkEmail:Sent' AND `date_added` < DATE_SUB(NOW(), INTERVAL 30 DAY)"
);

$db->close();
if ($lockFp !== false) {
    @flock($lockFp, LOCK_UN);
    @fclose($lockFp);
}

echo json_encode([
    'ok'      => true,
    'mode'    => 'cli',
    'checked' => count($pending),
    'updated' => $updated,
    'errors'  => $errors,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit(0);
