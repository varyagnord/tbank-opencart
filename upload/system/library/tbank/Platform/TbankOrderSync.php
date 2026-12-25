<?php

final class TbankOrderSync
{
    /**
     * Builds a lightweight pre-transition snapshot before invoking OpenCart's native ModelCheckoutOrder::addOrderHistory().
     * Capturing initial product & option stock quantities BEFORE addOrderHistory() allows the normal webhook/HTTP flow
     * to execute 100% native OpenCart logic (coupons, gift vouchers, reward points, affiliate commissions, events, e-mails),
     * while guaranteeing exact crash recovery with zero double-deduction if addOrderHistory() aborts midway on MyISAM.
     */
    public static function buildNativeTransitionSnapshot(array $ctx, array $adapter): array
    {
        $prefix          = (string)($ctx['db_prefix'] ?? '');
        $orderId         = (int)($ctx['order_id'] ?? 0);
        $planKey         = (string)($ctx['plan_key'] ?? '');
        $currentOcStatus = (int)($ctx['current_oc_status'] ?? 0);
        $targetOcStatus  = (int)($ctx['target_oc_status'] ?? 0);
        $stockStatusIds  = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];

        $selectFn  = $adapter['select'];
        $escapeFn  = $adapter['escape'];
        $escPrefix = $escapeFn($prefix);

        $needStatus = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
        $stockSign  = 0;
        if ($needStatus) {
            $wasInStockSet    = ($currentOcStatus > 0 && in_array($currentOcStatus, $stockStatusIds, true));
            $willBeInStockSet = in_array($targetOcStatus, $stockStatusIds, true);
            if (!$wasInStockSet && $willBeInStockSet) {
                $stockSign = -1;
            } elseif ($wasInStockSet && !$willBeInStockSet) {
                $stockSign = 1;
            }
        }

        $prodSnap = [];
        $optSnap  = [];
        if ($stockSign !== 0 && $orderId > 0) {
            $prodRows = $selectFn(
                "SELECT op.`order_product_id`, op.`product_id`, op.`quantity`, p.`quantity` AS `stock_qty`, p.`subtract` " .
                "FROM `" . $escPrefix . "order_product` op " .
                "LEFT JOIN `" . $escPrefix . "product` p ON p.`product_id` = op.`product_id` " .
                "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
            );
            if (is_array($prodRows)) {
                foreach ($prodRows as $op) {
                    $opId = (int)($op['order_product_id'] ?? 0);
                    $pid  = (int)($op['product_id'] ?? 0);
                    $qty  = (int)($op['quantity'] ?? 0);
                    if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                        continue;
                    }
                    if (isset($op['subtract']) && (int)$op['subtract'] === 1) {
                        $prodSnap[(string)$opId] = [
                            'pid' => $pid,
                            'qty' => $qty,
                            'q0'  => (int)($op['stock_qty'] ?? 0),
                        ];
                    }
                    $optRows = $selectFn(
                        "SELECT oo.`order_option_id`, oo.`product_option_value_id`, pov.`quantity` AS `stock_qty`, pov.`subtract` " .
                        "FROM `" . $escPrefix . "order_option` oo " .
                        "LEFT JOIN `" . $escPrefix . "product_option_value` pov ON pov.`product_option_value_id` = oo.`product_option_value_id` " .
                        "WHERE oo.`order_id` = '" . $orderId . "' AND oo.`order_product_id` = '" . $opId . "' " .
                        "AND oo.`product_option_value_id` > 0 ORDER BY oo.`order_option_id` ASC"
                    );
                    if (is_array($optRows)) {
                        foreach ($optRows as $oo) {
                            $ooId   = (int)($oo['order_option_id'] ?? 0);
                            $povId  = (int)($oo['product_option_value_id'] ?? 0);
                            $optKey = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                            if ($povId > 0 && isset($oo['subtract']) && (int)$oo['subtract'] === 1) {
                                $optSnap[(string)$optKey] = [
                                    'op_id'  => $opId,
                                    'pov_id' => $povId,
                                    'qty'    => $qty,
                                    'q0'     => (int)($oo['stock_qty'] ?? 0),
                                ];
                            }
                        }
                    }
                }
            }
        }

        return [
            'v'  => 2,
            'm'  => 'native',
            'k'  => $planKey,
            'fr' => $currentOcStatus,
            'to' => $targetOcStatus,
            'st' => $needStatus ? 0 : 1,
            'sk' => ($stockSign === 0) ? 1 : 0,
            'hd' => 0,
            'ss' => $stockSign,
            'pd' => [],
            'od' => [],
            'sp' => $prodSnap,
            'so' => $optSnap,
        ];
    }

    /**
     * Ensures the dedicated per-movement stock ledger table oc_tbank_stock_move exists.
     * Used by executeOrderSyncPlan() to confirm individual product/option stock mutations independently
     * of concurrent external restocks/sales (critical on non-transactional MyISAM tables).
     */
    public static function ensureStockMoveTable(string $prefix, callable $executeFn, callable $escapeFn): bool
    {
        static $checked = [];
        if (array_key_exists($prefix, $checked)) {
            return $checked[$prefix];
        }
        $escPrefix = $escapeFn($prefix);
        $sql = "CREATE TABLE IF NOT EXISTS `" . $escPrefix . "tbank_stock_move` (" .
            "`move_id` BIGINT(20) NOT NULL AUTO_INCREMENT, " .
            "`payment_id` VARCHAR(64) NOT NULL, " .
            "`order_id` INT(11) NOT NULL, " .
            "`plan_key` VARCHAR(96) NOT NULL, " .
            "`item_type` CHAR(1) NOT NULL, " .
            "`item_key` BIGINT(20) NOT NULL, " .
            "`row_id` INT(11) NOT NULL, " .
            "`delta` INT(11) NOT NULL, " .
            "`status` VARCHAR(16) NOT NULL DEFAULT 'pending', " .
            "`date_added` DATETIME NOT NULL, " .
            "`date_applied` DATETIME NULL DEFAULT NULL, " .
            "PRIMARY KEY (`move_id`), " .
            "UNIQUE KEY `uniq_tbank_stock_move` (`payment_id`, `plan_key`, `item_type`, `item_key`), " .
            "KEY `idx_tbank_stock_move_order` (`order_id`, `status`)" .
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $ok = (bool)$executeFn($sql);
        $checked[$prefix] = $ok;
        return $ok;
    }

    /**
     * Shared crash-safe Write-Ahead Plan engine for OpenCart order synchronization across CLI, HTTP Cron, Webhook, and Admin.
     *
     * Guarantees ZERO double stock deduction on BOTH transactional (InnoDB) and non-transactional (MyISAM) engines:
     * - Dedicated stock movement ledger (oc_tbank_stock_move) updated atomically in the SAME single SQL statement
     *   (UPDATE product/option STRAIGHT_JOIN oc_tbank_stock_move SET quantity = ..., m.status = 'applied' WHERE m.status = 'pending').
     *   Because STRAIGHT_JOIN updates the stock row first under simultaneous table locks, a failed stock trigger leaves
     *   m.status = 'pending', while a failed post-mutation save_progress leaves m.status = 'applied' permanently on disk —
     *   so even if an independent external restock returns stock to q0 before retry, the retry reads m.status = 'applied'
     *   and NEVER deducts stock a second time!
     * - InnoDB: additionally wraps every elementary (stock+ledger UPDATE + save_progress) pair inside START TRANSACTION /
     *   COMMIT / ROLLBACK so a failed checkpoint write atomically rolls back both stock and ledger.
     * - Native crash recovery: ALWAYS adopts interrupted m='native' snapshots created before OpenCart's addOrderHistory(),
     *   even if addOrderHistory() crashed mid-option BEFORE updating oc_order.order_status_id.
     *
     * $adapter keys:
     * - select(string $sql): array|false
     * - execute(string $sql): bool
     * - escape(string $val): string
     * - save_progress(array $plan): bool
     * - write_history(array $plan, int $histStatusId): bool  (optional; falls back to direct INSERT oc_order_history)
     * - is_transactional(string $tableA, string $tableB): bool (optional override; auto-detects via INFORMATION_SCHEMA)
     */
    public static function executeOrderSyncPlan(array $ctx, array $adapter): array
    {
        $prefix           = (string)($ctx['db_prefix'] ?? '');
        $orderId          = (int)($ctx['order_id'] ?? 0);
        $paymentId        = trim((string)($ctx['payment_id'] ?? ''));
        if ($paymentId === '') {
            $paymentId = 'order:' . $orderId;
        }
        $planKey          = (string)($ctx['plan_key'] ?? '');
        $currentOcStatus  = (int)($ctx['current_oc_status'] ?? 0);
        $targetOcStatus   = (int)($ctx['target_oc_status'] ?? 0);
        $stockStatusIds   = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];
        $existingJson     = trim((string)($ctx['existing_progress_json'] ?? ''));
        $historyComment   = (string)($ctx['history_comment'] ?? '');

        $selectFn   = $adapter['select'];
        $executeFn  = $adapter['execute'];
        $escapeFn   = $adapter['escape'];
        $saveFn     = $adapter['save_progress'];
        $historyFn  = isset($adapter['write_history']) && is_callable($adapter['write_history'])
            ? $adapter['write_history']
            : null;
        $txCheckFn  = isset($adapter['is_transactional']) && is_callable($adapter['is_transactional'])
            ? $adapter['is_transactional']
            : null;

        $escPrefix    = $escapeFn($prefix);
        $escPaymentId = $escapeFn(substr($paymentId, 0, 64));
        $txEngineCache = [];
        $ledgerReady   = self::ensureStockMoveTable($prefix, $executeFn, $escapeFn);

        $isTransactionalPair = static function (string $tableA, string $tableB) use (&$txEngineCache, $selectFn, $escapeFn, $txCheckFn): bool {
            $cacheKey = $tableA . '|' . $tableB;
            if (array_key_exists($cacheKey, $txEngineCache)) {
                return $txEngineCache[$cacheKey];
            }
            if ($txCheckFn !== null) {
                $txEngineCache[$cacheKey] = (bool)$txCheckFn($tableA, $tableB);
                return $txEngineCache[$cacheKey];
            }
            $rows = $selectFn(
                "SELECT `TABLE_NAME`, `ENGINE` FROM `INFORMATION_SCHEMA`.`TABLES` " .
                "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('" . $escapeFn($tableA) . "', '" . $escapeFn($tableB) . "')"
            );
            if (!is_array($rows) || count($rows) < 2) {
                $txEngineCache[$cacheKey] = false;
                return false;
            }
            foreach ($rows as $r) {
                $eng = strtoupper(trim((string)($r['ENGINE'] ?? '')));
                if ($eng !== 'INNODB') {
                    $txEngineCache[$cacheKey] = false;
                    return false;
                }
            }
            $txEngineCache[$cacheKey] = true;
            return true;
        };

        $readLedgerStatus = static function (string $activePlanKey, string $itemType, int $itemKey) use ($ledgerReady, $escPrefix, $escPaymentId, $escapeFn, $selectFn): ?string {
            if (!$ledgerReady) {
                return null;
            }
            $escKey = $escapeFn(substr($activePlanKey, 0, 96));
            $rows = $selectFn(
                "SELECT `status` FROM `" . $escPrefix . "tbank_stock_move` " .
                "WHERE `payment_id` = '" . $escPaymentId . "' " .
                "AND `plan_key` = '" . $escKey . "' " .
                "AND `item_type` = '" . $escapeFn($itemType) . "' " .
                "AND `item_key` = '" . $itemKey . "' LIMIT 1"
            );
            if ($rows === false || !is_array($rows) || empty($rows)) {
                return null;
            }
            return strtolower(trim((string)($rows[0]['status'] ?? '')));
        };

        // Reconcile an interrupted m='native' snapshot (from a mid-addOrderHistory crash) strictly by confirmed
        // per-order movements in oc_tbank_stock_move — NEVER by guessing from live oc_product.quantity vs q0!
        // On MyISAM (and any un-logged addOrderHistory crash), live stock equality qNow === q0 is indistinguishable
        // from "deducted by this order + external restock", so any stock-subtracting item without a confirmed
        // 'applied' ledger record MUST fail closed into reconciliation rather than risking double stock deduction.
        $adoptNativeSnapshot = static function (array &$nativePlan, int $liveOcStatus) use ($escPrefix, $selectFn, $saveFn, $readLedgerStatus): array {
            $stockSign     = (int)($nativePlan['ss'] ?? 0);
            $activePlanKey = (string)($nativePlan['k'] ?? '');
            $snapToStatus  = (int)($nativePlan['to'] ?? 0);
            $doneProd      = is_array($nativePlan['pd'] ?? null) ? array_map('intval', $nativePlan['pd']) : [];
            $doneOpt       = is_array($nativePlan['od'] ?? null) ? array_map('intval', $nativePlan['od']) : [];
            $sp            = is_array($nativePlan['sp'] ?? null) ? $nativePlan['sp'] : [];
            $so            = is_array($nativePlan['so'] ?? null) ? $nativePlan['so'] : [];

            if ($stockSign !== 0) {
                if (!empty($sp)) {
                    uksort($sp, static function ($a, $b): int {
                        return (int)$a <=> (int)$b;
                    });
                    foreach ($sp as $opIdStr => $info) {
                        $opId = (int)$opIdStr;
                        $pid  = (int)($info['pid'] ?? 0);
                        $qty  = (int)($info['qty'] ?? 0);
                        if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                            continue;
                        }
                        if (in_array($opId, $doneProd, true) || $readLedgerStatus($activePlanKey, 'p', $opId) === 'applied') {
                            $doneProd[] = $opId;
                            continue;
                        }
                        $curRows = $selectFn(
                            "SELECT `quantity`, `subtract` FROM `" . $escPrefix . "product` WHERE `product_id` = '" . $pid . "' LIMIT 1"
                        );
                        if ($curRows === false || !is_array($curRows) || empty($curRows)) {
                            return ['ok' => false, 'stage' => 'native_product_select'];
                        }
                        if ((int)($curRows[0]['subtract'] ?? 0) !== 1) {
                            $doneProd[] = $opId;
                            continue;
                        }
                        // Cannot prove whether native addOrderHistory() already deducted/restocked this item before crashing
                        // without a confirmed per-order ledger row (external restock/sale can make qNow look unchanged or shifted).
                        return [
                            'ok'              => false,
                            'stage'           => 'ambiguous_myisam_stock',
                            'needs_reconcile' => true,
                        ];
                    }
                }

                if (!empty($so)) {
                    uksort($so, static function ($a, $b): int {
                        return (int)$a <=> (int)$b;
                    });
                    foreach ($so as $optKeyStr => $info) {
                        $optKey = (int)$optKeyStr;
                        $povId  = (int)($info['pov_id'] ?? 0);
                        $qty    = (int)($info['qty'] ?? 0);
                        if ($optKey <= 0 || $povId <= 0 || $qty <= 0) {
                            continue;
                        }
                        if (in_array($optKey, $doneOpt, true) || $readLedgerStatus($activePlanKey, 'o', $optKey) === 'applied') {
                            $doneOpt[] = $optKey;
                            continue;
                        }
                        $curRows = $selectFn(
                            "SELECT `quantity`, `subtract` FROM `" . $escPrefix . "product_option_value` WHERE `product_option_value_id` = '" . $povId . "' LIMIT 1"
                        );
                        if ($curRows === false || !is_array($curRows) || empty($curRows)) {
                            return ['ok' => false, 'stage' => 'native_option_select'];
                        }
                        if ((int)($curRows[0]['subtract'] ?? 0) !== 1) {
                            $doneOpt[] = $optKey;
                            continue;
                        }
                        return [
                            'ok'              => false,
                            'stage'           => 'ambiguous_myisam_stock',
                            'needs_reconcile' => true,
                        ];
                    }
                }
            }

            $nativePlan['m']  = 'plan';
            $nativePlan['nr'] = 1; // native recovery flag so HTTP Step 3 idempotently reconciles order totals & affiliate commission
            $nativePlan['st'] = ($snapToStatus > 0 && $liveOcStatus === $snapToStatus) ? 1 : 0;
            $nativePlan['pd'] = array_values(array_unique($doneProd));
            $nativePlan['od'] = array_values(array_unique($doneOpt));
            unset($nativePlan['sp'], $nativePlan['so']);
            if (!$saveFn($nativePlan)) {
                return ['ok' => false, 'stage' => 'save_native_adopt'];
            }
            return ['ok' => true, 'stage' => 'native_adopted'];
        };

        $applyAtomicStockItem = static function (
            array &$plan,
            string $itemType,
            int $itemKey,
            string $tableShort,
            string $idCol,
            int $rowId,
            int $qty,
            int $stockSign
        ) use (
            $prefix,
            $escPrefix,
            $escPaymentId,
            $orderId,
            $planKey,
            $ledgerReady,
            $selectFn,
            $executeFn,
            $escapeFn,
            $saveFn,
            $isTransactionalPair,
            $readLedgerStatus
        ): array {
            $doneField     = ($itemType === 'p') ? 'pd' : 'od';
            $stagePrefix   = ($itemType === 'p') ? 'product' : 'option';
            $opSign        = $stockSign > 0 ? '+' : '-';
            $signedDelta   = $stockSign * $qty;
            $activePlanKey = (string)($plan['k'] ?? $planKey);
            $escActiveKey  = $escapeFn(substr($activePlanKey, 0, 96));
            $escType       = $escapeFn($itemType);

            $promoteDone = static function (string $okStage) use (&$plan, $doneField, $itemKey, $stagePrefix, $saveFn): array {
                $prevInf  = $plan['inf'] ?? null;
                $prevDone = $plan[$doneField];
                $plan['inf'] = null;
                $plan[$doneField][] = $itemKey;
                $plan[$doneField]   = array_values(array_unique(array_map('intval', $plan[$doneField])));
                if (!$saveFn($plan)) {
                    $plan['inf']      = $prevInf;
                    $plan[$doneField] = $prevDone;
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_progress'];
                }
                return ['ok' => true, 'stage' => $okStage];
            };

            // Step 0: Authoritative ledger check — confirms whether THIS exact movement was already applied
            // regardless of any concurrent external restocks or sales that happened after a save_progress crash!
            $initialLedgerStatus = $ledgerReady ? $readLedgerStatus($activePlanKey, $itemType, $itemKey) : null;
            if ($initialLedgerStatus === 'applied') {
                return $promoteDone($stagePrefix . '_ledger_recovered');
            }

            $curRows = $selectFn(
                "SELECT `quantity`, `subtract` FROM `" . $escPrefix . $tableShort . "` " .
                "WHERE `" . $idCol . "` = '" . $rowId . "' LIMIT 1"
            );
            if ($curRows === false || !is_array($curRows)) {
                return ['ok' => false, 'stage' => $stagePrefix . '_select'];
            }
            if (empty($curRows) || (int)($curRows[0]['subtract'] ?? 0) !== 1) {
                return $promoteDone($stagePrefix . '_noop');
            }

            $qNow  = (int)($curRows[0]['quantity'] ?? 0);
            $useTx = $isTransactionalPair($prefix . 'tbank_transaction', $prefix . $tableShort);

            if ($useTx) {
                // Transactional InnoDB path: stock UPDATE (+ ledger row) + checkpoint UPDATE commit or roll back atomically
                if (!$executeFn('START TRANSACTION')) {
                    return ['ok' => false, 'stage' => 'tx_begin_' . $stagePrefix];
                }
                if ($ledgerReady) {
                    $okIns = (bool)$executeFn(
                        "INSERT IGNORE INTO `" . $escPrefix . "tbank_stock_move` " .
                        "(`payment_id`, `order_id`, `plan_key`, `item_type`, `item_key`, `row_id`, `delta`, `status`, `date_added`) " .
                        "VALUES ('" . $escPaymentId . "', '" . $orderId . "', '" . $escActiveKey . "', '" . $escType . "', '" . $itemKey . "', '" . $rowId . "', '" . $signedDelta . "', 'pending', NOW())"
                    );
                    if (!$okIns) {
                        $executeFn('ROLLBACK');
                        return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_ledger_pending'];
                    }
                    $okStock = (bool)$executeFn(
                        "UPDATE `" . $escPrefix . $tableShort . "` t " .
                        "STRAIGHT_JOIN `" . $escPrefix . "tbank_stock_move` m " .
                        "ON m.`payment_id` = '" . $escPaymentId . "' " .
                        "AND m.`plan_key` = '" . $escActiveKey . "' " .
                        "AND m.`item_type` = '" . $escType . "' " .
                        "AND m.`item_key` = '" . $itemKey . "' " .
                        "AND m.`status` IN ('pending', 'executing') " .
                        "SET t.`quantity` = (t.`quantity` " . $opSign . " " . $qty . "), " .
                        "m.`status` = 'applied', m.`date_applied` = NOW() " .
                        "WHERE t.`" . $idCol . "` = '" . $rowId . "' AND t.`subtract` = '1'"
                    );
                } else {
                    $okStock = (bool)$executeFn(
                        "UPDATE `" . $escPrefix . $tableShort . "` " .
                        "SET `quantity` = (`quantity` " . $opSign . " " . $qty . ") " .
                        "WHERE `" . $idCol . "` = '" . $rowId . "' AND `subtract` = '1'"
                    );
                }
                if (!$okStock) {
                    $executeFn('ROLLBACK');
                    return ['ok' => false, 'stage' => $stagePrefix . '_stock'];
                }
                if ($ledgerReady && $readLedgerStatus($activePlanKey, $itemType, $itemKey) !== 'applied') {
                    $executeFn('ROLLBACK');
                    return [
                        'ok'              => false,
                        'stage'           => 'save_' . $stagePrefix . '_ledger_applied',
                        'needs_reconcile' => true,
                    ];
                }
                $prevDone = $plan[$doneField];
                $plan['inf'] = null;
                $plan[$doneField][] = $itemKey;
                $plan[$doneField]   = array_values(array_unique(array_map('intval', $plan[$doneField])));
                if (!$saveFn($plan)) {
                    $executeFn('ROLLBACK');
                    $plan[$doneField] = $prevDone;
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_progress'];
                }
                if (!$executeFn('COMMIT')) {
                    $executeFn('ROLLBACK');
                    $plan[$doneField] = $prevDone;
                    return ['ok' => false, 'stage' => 'tx_commit_' . $stagePrefix];
                }
                return ['ok' => true, 'stage' => $stagePrefix . '_tx_done'];
            }

            // Non-transactional MyISAM path (3-state ledger: pending -> executing -> applied + post-failure qAfter check)
            $inf = is_array($plan['inf'] ?? null) ? $plan['inf'] : null;
            $hasMatchingIntent = (
                $inf !== null
                && ($inf['t'] ?? '') === $itemType
                && (int)($inf['k'] ?? 0) === $itemKey
                && (int)($inf['id'] ?? 0) === $rowId
            );

            if ($ledgerReady) {
                // If a previous MyISAM attempt left status='executing' (mid-statement crash or ledger write error),
                // NEVER guess from shared oc_product/option quantity (another order's deduction or an external restock
                // can move qNow independently of THIS order!). Always fail closed into operator reconciliation.
                if ($initialLedgerStatus === 'executing') {
                    return [
                        'ok'              => false,
                        'stage'           => 'ambiguous_myisam_stock',
                        'needs_reconcile' => true,
                    ];
                }

                // Step A1: Register pending stock movement row in oc_tbank_stock_move (idempotent via UNIQUE KEY)
                $okPending = (bool)$executeFn(
                    "INSERT IGNORE INTO `" . $escPrefix . "tbank_stock_move` " .
                    "(`payment_id`, `order_id`, `plan_key`, `item_type`, `item_key`, `row_id`, `delta`, `status`, `date_added`) " .
                    "VALUES ('" . $escPaymentId . "', '" . $orderId . "', '" . $escActiveKey . "', '" . $escType . "', '" . $itemKey . "', '" . $rowId . "', '" . $signedDelta . "', 'pending', NOW())"
                );
                if (!$okPending) {
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_ledger_pending'];
                }

                // Re-check status in case another worker or prior statement already marked it 'applied' or 'executing'
                $curLedgerStatus = $readLedgerStatus($activePlanKey, $itemType, $itemKey);
                if ($curLedgerStatus === 'applied') {
                    return $promoteDone($stagePrefix . '_ledger_recovered');
                }
                if ($curLedgerStatus === 'executing') {
                    return [
                        'ok'              => false,
                        'stage'           => 'ambiguous_myisam_stock',
                        'needs_reconcile' => true,
                    ];
                }

                // Step A2: Record Write-Ahead Intent (q0) BEFORE moving ledger to 'executing' or touching stock
                $q0Baseline = $hasMatchingIntent ? (int)($inf['q0'] ?? $qNow) : $qNow;
                if (!$hasMatchingIntent) {
                    $plan['inf'] = [
                        't'  => $itemType,
                        'k'  => $itemKey,
                        'id' => $rowId,
                        'q0' => $qNow,
                        'd'  => $signedDelta,
                    ];
                    if (!$saveFn($plan)) {
                        $plan['inf'] = null;
                        $executeFn(
                            "DELETE FROM `" . $escPrefix . "tbank_stock_move` " .
                            "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                            "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                        );
                        return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_intent'];
                    }
                }

                // Step A3: Pre-flight write transition pending -> executing on oc_tbank_stock_move BEFORE touching stock.
                // If oc_tbank_stock_move cannot be updated (trigger/read-only/table fault), stock remains 100% untouched!
                $okExecuting = (bool)$executeFn(
                    "UPDATE `" . $escPrefix . "tbank_stock_move` " .
                    "SET `status` = 'executing' " .
                    "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                    "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                );
                if (!$okExecuting) {
                    $executeFn(
                        "DELETE FROM `" . $escPrefix . "tbank_stock_move` " .
                        "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                        "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                    );
                    $plan['inf'] = null;
                    $saveFn($plan);
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_ledger_executing'];
                }

                // Step B: Single-statement STRAIGHT_JOIN UPDATE updates stock and flips m.status = 'applied'
                // in the same statement ONLY IF m.status = 'executing'.
                $okStock = (bool)$executeFn(
                    "UPDATE `" . $escPrefix . $tableShort . "` t " .
                    "STRAIGHT_JOIN `" . $escPrefix . "tbank_stock_move` m " .
                    "ON m.`payment_id` = '" . $escPaymentId . "' " .
                    "AND m.`plan_key` = '" . $escActiveKey . "' " .
                    "AND m.`item_type` = '" . $escType . "' " .
                    "AND m.`item_key` = '" . $itemKey . "' " .
                    "AND m.`status` = 'executing' " .
                    "SET t.`quantity` = (t.`quantity` " . $opSign . " " . $qty . "), " .
                    "m.`status` = 'applied', m.`date_applied` = NOW() " .
                    "WHERE t.`" . $idCol . "` = '" . $rowId . "' AND t.`subtract` = '1'"
                );
                if (!$okStock) {
                    // MyISAM has NO rollback across multi-table UPDATE! Never blindly delete ledger/inf on failure:
                    // inspect BOTH ledger status AND live post-failure stock quantity (qAfter)!
                    if ($readLedgerStatus($activePlanKey, $itemType, $itemKey) !== 'applied') {
                        $afterRows = $selectFn(
                            "SELECT `quantity` FROM `" . $escPrefix . $tableShort . "` " .
                            "WHERE `" . $idCol . "` = '" . $rowId . "' LIMIT 1"
                        );
                        if ($afterRows === false || !is_array($afterRows) || empty($afterRows)) {
                            return [
                                'ok'              => false,
                                'stage'           => 'ambiguous_myisam_stock',
                                'needs_reconcile' => true,
                            ];
                        }
                        $qAfter = (int)($afterRows[0]['quantity'] ?? 0);
                        // Case 1: Live stock differs from q0Baseline after a failed MyISAM STRAIGHT_JOIN.
                        // NEVER auto-promote m.status='applied' from qAfter <= q0 + delta: a concurrent order could
                        // have caused the stock drop while our statement failed before mutating stock! Fail closed.
                        if ($qAfter !== $q0Baseline) {
                            return [
                                'ok'              => false,
                                'stage'           => 'ambiguous_myisam_stock',
                                'needs_reconcile' => true,
                            ];
                        }
                        // Case 2: Stock is still at q0Baseline — verify ledger is healthy before rolling back pending intent.
                        // If ledger itself cannot be updated back to 'pending', fail closed!
                        $okRevert = (bool)$executeFn(
                            "UPDATE `" . $escPrefix . "tbank_stock_move` " .
                            "SET `status` = 'pending' " .
                            "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                            "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'executing'"
                        );
                        if (!$okRevert) {
                            return [
                                'ok'              => false,
                                'stage'           => 'ambiguous_myisam_stock',
                                'needs_reconcile' => true,
                            ];
                        }
                        $executeFn(
                            "DELETE FROM `" . $escPrefix . "tbank_stock_move` " .
                            "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                            "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                        );
                        $plan['inf'] = null;
                        $saveFn($plan);
                        return ['ok' => false, 'stage' => $stagePrefix . '_stock'];
                    }
                }

                // Invariant check: NEVER promote pd/od or close sync unless oc_tbank_stock_move.status === 'applied' on disk!
                if ($readLedgerStatus($activePlanKey, $itemType, $itemKey) !== 'applied') {
                    return [
                        'ok'              => false,
                        'stage'           => 'verify_' . $stagePrefix . '_ledger_applied',
                        'needs_reconcile' => true,
                    ];
                }

                // Step C: Promote checkpoint & clear intent (if this fails, m.status = 'applied' stays permanently on disk,
                // so retry confirms the exact movement via Step 0 even if an external restock returned stock to q0!)
                return $promoteDone($stagePrefix . '_done');
            }

            // Restricted-privilege fallback (when CREATE TABLE oc_tbank_stock_move is disallowed on MyISAM):
            // ALWAYS fail closed whenever a prior Write-Ahead Intent remains unresolved — NEVER guess from
            // shared oc_product/option quantity (another order's sale or external restock invalidates qNow vs q0!).
            if ($hasMatchingIntent) {
                return [
                    'ok'              => false,
                    'stage'           => 'ambiguous_myisam_stock',
                    'needs_reconcile' => true,
                ];
            }

            $plan['inf'] = [
                't'  => $itemType,
                'k'  => $itemKey,
                'id' => $rowId,
                'q0' => $qNow,
                'd'  => $signedDelta,
            ];
            if (!$saveFn($plan)) {
                $plan['inf'] = null;
                return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_intent'];
            }

            $okStock = (bool)$executeFn(
                "UPDATE `" . $escPrefix . $tableShort . "` " .
                "SET `quantity` = (`quantity` " . $opSign . " " . $qty . ") " .
                "WHERE `" . $idCol . "` = '" . $rowId . "' AND `subtract` = '1'"
            );
            if (!$okStock) {
                $plan['inf'] = null;
                $saveFn($plan);
                return ['ok' => false, 'stage' => $stagePrefix . '_stock'];
            }

            $prevInf  = $plan['inf'];
            $prevDone = $plan[$doneField];
            $plan['inf'] = null;
            $plan[$doneField][] = $itemKey;
            $plan[$doneField]   = array_values(array_unique(array_map('intval', $plan[$doneField])));
            if (!$saveFn($plan)) {
                $plan['inf']      = $prevInf;
                $plan[$doneField] = $prevDone;
                return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_progress'];
            }
            return ['ok' => true, 'stage' => $stagePrefix . '_done'];
        };

        $runStockStep = static function (array &$plan) use ($orderId, $escPrefix, $selectFn, $saveFn, $applyAtomicStockItem): array {
            $stockSign = (int)($plan['ss'] ?? 0);
            if (!empty($plan['sk']) || $stockSign === 0) {
                $plan['sk']  = 1;
                $plan['inf'] = null;
                return ['ok' => true, 'stage' => 'stock_noop'];
            }

            $legacyOps = is_array($plan['ops'] ?? null) ? array_map('intval', $plan['ops']) : [];
            if (!isset($plan['pd']) || !is_array($plan['pd'])) {
                $plan['pd'] = [];
            }
            if (!isset($plan['od']) || !is_array($plan['od'])) {
                $plan['od'] = [];
            }

            $prodRows = $selectFn(
                "SELECT `order_product_id`, `product_id`, `quantity` FROM `" . $escPrefix . "order_product` " .
                "WHERE `order_id` = '" . $orderId . "' ORDER BY `order_product_id` ASC"
            );
            if ($prodRows === false || !is_array($prodRows)) {
                return ['ok' => false, 'stage' => 'product_select'];
            }

            foreach ($prodRows as $op) {
                $opId = (int)($op['order_product_id'] ?? 0);
                $pid  = (int)($op['product_id'] ?? 0);
                $qty  = (int)($op['quantity'] ?? 0);
                if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                    continue;
                }
                // Backwards compatibility with v3.11.10 v1 plans where ops listed fully finished order_product_ids
                if (in_array($opId, $legacyOps, true)) {
                    continue;
                }

                // 2a. Atomic product stock update (ledger + STRAIGHT_JOIN, plus InnoDB tx when supported)
                if (!in_array($opId, array_map('intval', $plan['pd']), true)) {
                    $pRes = $applyAtomicStockItem($plan, 'p', $opId, 'product', 'product_id', $pid, $qty, $stockSign);
                    if (empty($pRes['ok'])) {
                        return $pRes;
                    }
                }

                // 2b. Atomic per-option stock update (ledger + STRAIGHT_JOIN, plus InnoDB tx when supported)
                $optRows = $selectFn(
                    "SELECT `order_option_id`, `product_option_value_id` FROM `" . $escPrefix . "order_option` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `order_product_id` = '" . $opId . "' " .
                    "AND `product_option_value_id` > 0 ORDER BY `order_option_id` ASC"
                );
                if ($optRows === false || !is_array($optRows)) {
                    return ['ok' => false, 'stage' => 'option_select'];
                }

                foreach ($optRows as $oo) {
                    $ooId   = (int)($oo['order_option_id'] ?? 0);
                    $povId  = (int)($oo['product_option_value_id'] ?? 0);
                    $optKey = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                    if ($povId <= 0 || in_array($optKey, array_map('intval', $plan['od']), true)) {
                        continue;
                    }
                    $oRes = $applyAtomicStockItem($plan, 'o', $optKey, 'product_option_value', 'product_option_value_id', $povId, $qty, $stockSign);
                    if (empty($oRes['ok'])) {
                        return $oRes;
                    }
                }
            }

            $plan['sk']  = 1;
            $plan['inf'] = null;
            if (!$saveFn($plan)) {
                return ['ok' => false, 'stage' => 'save_stock_done'];
            }
            return ['ok' => true, 'stage' => 'stock_done'];
        };

        $decodedPlan = $existingJson !== '' ? json_decode($existingJson, true) : null;
        $plan        = null;

        if (is_array($decodedPlan)) {
            $isNativeSnap = (($decodedPlan['m'] ?? '') === 'native');
            $snapToStatus = (int)($decodedPlan['to'] ?? 0);
            $snapFrStatus = (int)($decodedPlan['fr'] ?? -1);

            if (($decodedPlan['k'] ?? '') === $planKey) {
                if ($isNativeSnap) {
                    // ALWAYS adopt an interrupted m='native' snapshot by comparing sp/so against live stock —
                    // even if oc_order.order_status_id is still at fr (OpenCart 3 updates stock & coupons BEFORE oc_order!).
                    $adoptRes = $adoptNativeSnapshot($decodedPlan, $currentOcStatus);
                    if (empty($adoptRes['ok'])) {
                        return [
                            'ok'              => false,
                            'stage'           => (string)$adoptRes['stage'],
                            'needs_reconcile' => !empty($adoptRes['needs_reconcile']),
                            'plan'            => $decodedPlan,
                        ];
                    }
                    $plan = $decodedPlan;
                } else {
                    $plan = $decodedPlan;
                    if (!isset($plan['pd']) || !is_array($plan['pd'])) {
                        $plan['pd'] = [];
                    }
                    if (!isset($plan['od']) || !is_array($plan['od'])) {
                        $plan['od'] = [];
                    }
                }
            } else {
                // Different plan key: finish any orphaned prior transition's stock plan BEFORE applying a newer transition
                $orphanCommittedStatus = !empty($decodedPlan['st']) || ($snapToStatus > 0 && $currentOcStatus === $snapToStatus);
                if ($isNativeSnap && empty($decodedPlan['sk']) && (int)($decodedPlan['ss'] ?? 0) !== 0) {
                    $adoptRes = $adoptNativeSnapshot($decodedPlan, $currentOcStatus);
                    if (empty($adoptRes['ok'])) {
                        return [
                            'ok'              => false,
                            'stage'           => 'orphan_' . (string)$adoptRes['stage'],
                            'needs_reconcile' => !empty($adoptRes['needs_reconcile']),
                            'plan'            => $decodedPlan,
                        ];
                    }
                    $hadPartialStock = !empty($decodedPlan['pd']) || !empty($decodedPlan['od']);
                    if ($orphanCommittedStatus || $hadPartialStock) {
                        if (empty($decodedPlan['st']) && $snapToStatus > 0) {
                            $okOrphanSt = (bool)$executeFn(
                                "UPDATE `" . $escPrefix . "order` SET " .
                                "`order_status_id` = '" . $snapToStatus . "', `date_modified` = NOW() " .
                                "WHERE `order_id` = '" . $orderId . "'"
                            );
                            if (!$okOrphanSt) {
                                return ['ok' => false, 'stage' => 'orphan_order_status', 'plan' => $decodedPlan];
                            }
                            $decodedPlan['st'] = 1;
                            $currentOcStatus   = $snapToStatus;
                            $saveFn($decodedPlan);
                        }
                        $orphanRes = $runStockStep($decodedPlan);
                        if (empty($orphanRes['ok'])) {
                            return [
                                'ok'              => false,
                                'stage'           => 'orphan_' . (string)$orphanRes['stage'],
                                'needs_reconcile' => !empty($orphanRes['needs_reconcile']),
                                'plan'            => $decodedPlan,
                            ];
                        }
                    }
                } elseif ($orphanCommittedStatus && empty($decodedPlan['sk']) && (int)($decodedPlan['ss'] ?? 0) !== 0) {
                    if (!isset($decodedPlan['pd']) || !is_array($decodedPlan['pd'])) {
                        $decodedPlan['pd'] = [];
                    }
                    if (!isset($decodedPlan['od']) || !is_array($decodedPlan['od'])) {
                        $decodedPlan['od'] = [];
                    }
                    $orphanRes = $runStockStep($decodedPlan);
                    if (empty($orphanRes['ok'])) {
                        return [
                            'ok'              => false,
                            'stage'           => 'orphan_' . (string)$orphanRes['stage'],
                            'needs_reconcile' => !empty($orphanRes['needs_reconcile']),
                            'plan'            => $decodedPlan,
                        ];
                    }
                }
            }
        }

        if ($plan === null) {
            $needStatus = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
            $stockSign  = 0;
            if ($needStatus) {
                $wasInStockSet    = ($currentOcStatus > 0 && in_array($currentOcStatus, $stockStatusIds, true));
                $willBeInStockSet = in_array($targetOcStatus, $stockStatusIds, true);
                if (!$wasInStockSet && $willBeInStockSet) {
                    $stockSign = -1;
                } elseif ($wasInStockSet && !$willBeInStockSet) {
                    $stockSign = 1;
                }
            }
            $plan = [
                'v'   => 2,
                'm'   => 'plan',
                'k'   => $planKey,
                'fr'  => $currentOcStatus,
                'to'  => $targetOcStatus,
                'st'  => $needStatus ? 0 : 1,
                'sk'  => ($stockSign === 0) ? 1 : 0,
                'hd'  => 0,
                'ss'  => $stockSign,
                'pd'  => [],
                'od'  => [],
                'inf' => null,
            ];
            if (!$saveFn($plan)) {
                return ['ok' => false, 'stage' => 'save_initial_plan', 'plan' => $plan];
            }
        }

        // Step 1: Update oc_order.order_status_id FIRST (idempotent if retried after save_status_done failure)
        if (empty($plan['st']) && $targetOcStatus > 0) {
            $okOrder = (bool)$executeFn(
                "UPDATE `" . $escPrefix . "order` SET " .
                "`order_status_id` = '" . $targetOcStatus . "', `date_modified` = NOW() " .
                "WHERE `order_id` = '" . $orderId . "'"
            );
            if (!$okOrder) {
                return ['ok' => false, 'stage' => 'order_status', 'plan' => $plan];
            }
            $plan['st'] = 1;
            if (!$saveFn($plan)) {
                return ['ok' => false, 'stage' => 'save_status_done', 'plan' => $plan];
            }
        }

        // Step 2: Granular per-product and per-option atomic stock reconciliation
        if (empty($plan['sk'])) {
            $stockRes = $runStockStep($plan);
            if (empty($stockRes['ok'])) {
                return [
                    'ok'              => false,
                    'stage'           => (string)$stockRes['stage'],
                    'needs_reconcile' => !empty($stockRes['needs_reconcile']),
                    'plan'            => $plan,
                ];
            }
        }

        // Step 3: Independent oc_order_history step (deduplicated & resumable even if Step 1+2 already completed)
        if (empty($plan['hd'])) {
            $histStatusId = $targetOcStatus > 0 ? $targetOcStatus : $currentOcStatus;
            if ($histStatusId > 0) {
                if ($historyFn !== null) {
                    $okHist = (bool)$historyFn($plan, $histStatusId);
                    if (!$okHist) {
                        return ['ok' => false, 'stage' => 'order_history', 'plan' => $plan];
                    }
                    $plan['hd'] = 1;
                    $saveFn($plan);
                } else {
                    $escComment  = $escapeFn($historyComment);
                    $existingHis = $selectFn(
                        "SELECT `order_history_id` FROM `" . $escPrefix . "order_history` " .
                        "WHERE `order_id` = '" . $orderId . "' AND `order_status_id` = '" . $histStatusId . "' " .
                        "AND `comment` = '" . $escComment . "' LIMIT 1"
                    );
                    if (is_array($existingHis) && !empty($existingHis)) {
                        $plan['hd'] = 1;
                        $saveFn($plan);
                    } else {
                        $okHist = (bool)$executeFn(
                            "INSERT INTO `" . $escPrefix . "order_history` SET " .
                            "`order_id` = '" . $orderId . "', " .
                            "`order_status_id` = '" . $histStatusId . "', " .
                            "`notify` = 0, " .
                            "`comment` = '" . $escComment . "', " .
                            "`date_added` = NOW()"
                        );
                        if (!$okHist) {
                            return ['ok' => false, 'stage' => 'order_history', 'plan' => $plan];
                        }
                        $plan['hd'] = 1;
                        $saveFn($plan);
                    }
                }
            } else {
                $plan['hd'] = 1;
            }
        }

        $completed = (!empty($plan['st']) && !empty($plan['sk']) && !empty($plan['hd']));
        return [
            'ok'    => $completed,
            'stage' => $completed ? 'completed' : 'incomplete',
            'plan'  => $plan,
        ];
    }

    /**
     * First-class operator reconciliation engine for orders paused in 'ambiguous_myisam_stock' / 'reconcile_required'.
     *
     * After a warehouse/store operator verifies actual stock movements on disk:
     * - Items listed in applied_products / applied_options are recorded as status='applied' in oc_tbank_stock_move
     *   and promoted into plan['pd'] / plan['od'] WITHOUT mutating stock a second time.
     * - Items listed in pending_products / pending_options (including any stuck in 'executing') are explicitly reset
     *   to 'pending' so executeOrderSyncPlan() atomically deducts/restores ONLY those remaining items.
     * - Every unresolved subtract=1 product/option MUST be explicitly classified (never guessed silently),
     *   and already-'applied' ledger rows can never be downgraded to 'pending'.
     * - Finally executes executeOrderSyncPlan() to finish remaining stock moves, update oc_order.order_status_id,
     *   record order history, and trigger idempotent coupon/voucher/reward/affiliate reconciliation.
     *
     * @param array $ctx            Same context as executeOrderSyncPlan()
     * @param array $confirmedMoves ['applied_products' => int[], 'pending_products' => int[], 'applied_options' => int[], 'pending_options' => int[]]
     * @param array $adapter        Same adapter as executeOrderSyncPlan()
     * @return array{ok: bool, stage: string, plan?: array, error?: string, unclassified?: array}
     */
    public static function confirmReconciledStockPlan(array $ctx, array $confirmedMoves, array $adapter): array
    {
        $prefix          = (string)($ctx['db_prefix'] ?? '');
        $orderId         = (int)($ctx['order_id'] ?? 0);
        $paymentId       = trim((string)($ctx['payment_id'] ?? ''));
        if ($paymentId === '') {
            $paymentId = 'order:' . $orderId;
        }
        $planKey         = (string)($ctx['plan_key'] ?? '');
        $currentTxStatus = strtoupper(trim((string)($ctx['current_tx_status'] ?? '')));
        if ($currentTxStatus === '' && $planKey !== '') {
            $pkParts         = explode(':', $planKey);
            $currentTxStatus = strtoupper(trim((string)($pkParts[0] ?? '')));
        }
        $currentOcStatus = (int)($ctx['current_oc_status'] ?? 0);
        $targetOcStatus  = (int)($ctx['target_oc_status'] ?? 0);
        $stockStatusIds  = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];
        $existingJson    = trim((string)($ctx['existing_progress_json'] ?? ''));

        $selectFn  = $adapter['select'];
        $executeFn = $adapter['execute'];
        $escapeFn  = $adapter['escape'];
        $saveFn    = $adapter['save_progress'];

        $escPrefix    = $escapeFn($prefix);
        $escPaymentId = $escapeFn(substr($paymentId, 0, 64));
        $ledgerReady  = self::ensureStockMoveTable($prefix, $executeFn, $escapeFn);

        $normalizeIds = static function ($list): array {
            if (!is_array($list)) {
                return [];
            }
            $out = [];
            foreach ($list as $v) {
                $iv = (int)$v;
                if ($iv > 0) {
                    $out[] = $iv;
                }
            }
            return array_values(array_unique($out));
        };

        $appliedProds = $normalizeIds($confirmedMoves['applied_products'] ?? []);
        $pendingProds = $normalizeIds($confirmedMoves['pending_products'] ?? []);
        $appliedOpts  = $normalizeIds($confirmedMoves['applied_options'] ?? []);
        $pendingOpts  = $normalizeIds($confirmedMoves['pending_options'] ?? []);

        if (!empty(array_intersect($appliedProds, $pendingProds)) || !empty(array_intersect($appliedOpts, $pendingOpts))) {
            return [
                'ok'    => false,
                'stage' => 'conflicting_stock_decision',
                'error' => 'Одна и та же позиция указана одновременно как списанная и не списанная.',
            ];
        }

        $readLedgerStatusForKey = static function (string $keyStr, string $itemType, int $itemKey) use ($ledgerReady, $escPrefix, $escPaymentId, $escapeFn, $selectFn): ?string {
            if (!$ledgerReady || $keyStr === '') {
                return null;
            }
            $rows = $selectFn(
                "SELECT `status` FROM `" . $escPrefix . "tbank_stock_move` " .
                "WHERE `payment_id` = '" . $escPaymentId . "' " .
                "AND `plan_key` = '" . $escapeFn(substr($keyStr, 0, 96)) . "' " .
                "AND `item_type` = '" . $escapeFn($itemType) . "' " .
                "AND `item_key` = '" . $itemKey . "' LIMIT 1"
            );
            if ($rows === false || !is_array($rows) || empty($rows)) {
                return null;
            }
            return strtolower(trim((string)($rows[0]['status'] ?? '')));
        };

        $markLedgerAppliedForKey = static function (string $keyStr, string $itemType, int $itemKey, int $rowId, int $delta) use ($ledgerReady, $escPrefix, $escPaymentId, $orderId, $escapeFn, $executeFn, $readLedgerStatusForKey): bool {
            if (!$ledgerReady || $keyStr === '') {
                return true;
            }
            $escKey  = $escapeFn(substr($keyStr, 0, 96));
            $escType = $escapeFn($itemType);
            $ok = (bool)$executeFn(
                "INSERT INTO `" . $escPrefix . "tbank_stock_move` " .
                "(`payment_id`, `order_id`, `plan_key`, `item_type`, `item_key`, `row_id`, `delta`, `status`, `date_added`, `date_applied`) " .
                "VALUES ('" . $escPaymentId . "', '" . $orderId . "', '" . $escKey . "', '" . $escType . "', '" . $itemKey . "', '" . $rowId . "', '" . $delta . "', 'applied', NOW(), NOW()) " .
                "ON DUPLICATE KEY UPDATE `status` = 'applied', `date_applied` = NOW()"
            );
            return $ok && $readLedgerStatusForKey($keyStr, $itemType, $itemKey) === 'applied';
        };

        $resetLedgerExecutingForKey = static function (string $keyStr, string $itemType, int $itemKey) use ($ledgerReady, $escPrefix, $escPaymentId, $escapeFn, $executeFn, $readLedgerStatusForKey): bool {
            if (!$ledgerReady || $keyStr === '') {
                return true;
            }
            $cur = $readLedgerStatusForKey($keyStr, $itemType, $itemKey);
            if ($cur !== 'executing') {
                return true;
            }
            $escKey  = $escapeFn(substr($keyStr, 0, 96));
            $escType = $escapeFn($itemType);
            $ok = (bool)$executeFn(
                "UPDATE `" . $escPrefix . "tbank_stock_move` " .
                "SET `status` = 'pending' " .
                "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escKey . "' " .
                "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'executing'"
            );
            return $ok && $readLedgerStatusForKey($keyStr, $itemType, $itemKey) === 'pending';
        };

        $decodedPlan   = $existingJson !== '' ? json_decode($existingJson, true) : null;
        $oldPlanKey    = is_array($decodedPlan) ? trim((string)($decodedPlan['k'] ?? '')) : '';
        $oldParts      = $oldPlanKey !== '' ? explode(':', $oldPlanKey) : [];
        $oldPlanStatus = strtoupper(trim((string)($oldParts[0] ?? '')));
        $oldPlanFr     = is_array($decodedPlan) && isset($decodedPlan['fr']) ? (int)$decodedPlan['fr'] : $currentOcStatus;
        $oldPlanTo     = is_array($decodedPlan) && isset($decodedPlan['to']) ? (int)$decodedPlan['to'] : 0;
        if (is_array($decodedPlan) && isset($decodedPlan['ss'])) {
            $oldPlanSign = (int)$decodedPlan['ss'];
        } else {
            $oldWasIn    = ($oldPlanFr > 0 && in_array($oldPlanFr, $stockStatusIds, true));
            $oldWillBeIn = ($oldPlanTo > 0 && in_array($oldPlanTo, $stockStatusIds, true));
            $oldPlanSign = (!$oldWasIn && $oldWillBeIn) ? -1 : (($oldWasIn && !$oldWillBeIn) ? 1 : 0);
        }

        $targetInStock = ($targetOcStatus > 0 && in_array($targetOcStatus, $stockStatusIds, true));
        $isStalePlan   = is_array($decodedPlan) && (
            ($oldPlanStatus !== '' && $currentTxStatus !== '' && $oldPlanStatus !== $currentTxStatus)
            || ($oldPlanTo > 0 && $targetOcStatus > 0 && $oldPlanTo !== $targetOcStatus)
        );

        // Superseded plan with opposite stock direction (e.g., crashed CONFIRMED deduction plan followed by full REFUNDED/REVERSED):
        // NEVER execute the stale CONFIRMED plan or leave the order Paid!
        // Instead, classify what actually happened during the old crashed attempt:
        // - Items confirmed as 'applied' (actually deducted on disk) -> restored back to stock (+qty) under the NEW current plan key.
        // - Items confirmed as 'pending' (never deducted on disk) -> skipped (pre-marked in new plan's pd/od, zero net change).
        // - Order status transitions directly to the CURRENT $targetOcStatus (e.g. Refunded), and extras are reversed/unconfirmed.
        $isRestoreDeductedOnly = ($isStalePlan && $oldPlanSign < 0 && !$targetInStock);
        $isDeductRestoredOnly  = ($isStalePlan && $oldPlanSign > 0 && $targetInStock);

        if ($isRestoreDeductedOnly || $isDeductRestoredOnly) {
            $oldDoneProds = (is_array($decodedPlan['pd'] ?? null)) ? array_values(array_unique(array_map('intval', $decodedPlan['pd']))) : [];
            $oldDoneOpts  = (is_array($decodedPlan['od'] ?? null)) ? array_values(array_unique(array_map('intval', $decodedPlan['od']))) : [];

            $prodRows = $selectFn(
                "SELECT op.`order_product_id`, op.`product_id`, op.`quantity`, p.`subtract` " .
                "FROM `" . $escPrefix . "order_product` op " .
                "LEFT JOIN `" . $escPrefix . "product` p ON (p.`product_id` = op.`product_id`) " .
                "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
            );
            if ($prodRows === false || !is_array($prodRows)) {
                return ['ok' => false, 'stage' => 'reconcile_product_select', 'error' => 'Не удалось прочитать товары заказа.'];
            }

            $unclassified         = [];
            $toMarkOldApplied     = [];
            $toResetOldPending    = [];
            $actuallyAppliedProds = [];
            $actuallyAppliedOpts  = [];
            $skipNextProds        = [];
            $skipNextOpts         = [];

            foreach ($prodRows as $op) {
                $opId     = (int)($op['order_product_id'] ?? 0);
                $pid      = (int)($op['product_id'] ?? 0);
                $qty      = (int)($op['quantity'] ?? 0);
                $subtract = (int)($op['subtract'] ?? 0);
                if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                    continue;
                }
                $oldLedgerSt = $readLedgerStatusForKey($oldPlanKey, 'p', $opId);
                if ($oldLedgerSt === 'applied' && in_array($opId, $pendingProds, true)) {
                    return [
                        'ok'    => false,
                        'stage' => 'cannot_downgrade_applied_move',
                        'error' => 'Позиция товара #' . $opId . ' уже подтверждена в журнале старого плана — отменить подтверждение нельзя.',
                    ];
                }
                if ($subtract !== 1) {
                    $skipNextProds[] = $opId;
                } elseif (in_array($opId, $oldDoneProds, true) || $oldLedgerSt === 'applied') {
                    $actuallyAppliedProds[] = $opId;
                } elseif (in_array($opId, $appliedProds, true)) {
                    $actuallyAppliedProds[] = $opId;
                    $toMarkOldApplied[]     = ['type' => 'p', 'key' => $opId, 'row_id' => $pid, 'delta' => $oldPlanSign * $qty];
                } elseif (in_array($opId, $pendingProds, true)) {
                    $skipNextProds[]     = $opId;
                    $toResetOldPending[] = ['type' => 'p', 'key' => $opId];
                } else {
                    $unclassified[] = 'p:' . $opId;
                }

                $optRows = $selectFn(
                    "SELECT oo.`order_option_id`, oo.`product_option_value_id`, pov.`subtract` " .
                    "FROM `" . $escPrefix . "order_option` oo " .
                    "LEFT JOIN `" . $escPrefix . "product_option_value` pov ON (pov.`product_option_value_id` = oo.`product_option_value_id`) " .
                    "WHERE oo.`order_id` = '" . $orderId . "' AND oo.`order_product_id` = '" . $opId . "' " .
                    "AND oo.`product_option_value_id` > 0 ORDER BY oo.`order_option_id` ASC"
                );
                if ($optRows === false || !is_array($optRows)) {
                    return ['ok' => false, 'stage' => 'reconcile_option_select', 'error' => 'Не удалось прочитать опции заказа.'];
                }
                foreach ($optRows as $oo) {
                    $ooId        = (int)($oo['order_option_id'] ?? 0);
                    $povId       = (int)($oo['product_option_value_id'] ?? 0);
                    $optKey      = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                    $optSubtract = (int)($oo['subtract'] ?? 0);
                    if ($povId <= 0) {
                        continue;
                    }
                    $oldOptLedgerSt = $readLedgerStatusForKey($oldPlanKey, 'o', $optKey);
                    if ($oldOptLedgerSt === 'applied' && in_array($optKey, $pendingOpts, true)) {
                        return [
                            'ok'    => false,
                            'stage' => 'cannot_downgrade_applied_move',
                            'error' => 'Опция #' . $optKey . ' уже подтверждена в журнале старого плана — отменить подтверждение нельзя.',
                        ];
                    }
                    if ($optSubtract !== 1) {
                        $skipNextOpts[] = $optKey;
                    } elseif (in_array($optKey, $oldDoneOpts, true) || $oldOptLedgerSt === 'applied') {
                        $actuallyAppliedOpts[] = $optKey;
                    } elseif (in_array($optKey, $appliedOpts, true)) {
                        $actuallyAppliedOpts[] = $optKey;
                        $toMarkOldApplied[]    = ['type' => 'o', 'key' => $optKey, 'row_id' => $povId, 'delta' => $oldPlanSign * $qty];
                    } elseif (in_array($optKey, $pendingOpts, true)) {
                        $skipNextOpts[]      = $optKey;
                        $toResetOldPending[] = ['type' => 'o', 'key' => $optKey];
                    } else {
                        $unclassified[] = 'o:' . $optKey;
                    }
                }
            }

            if (!empty($unclassified)) {
                return [
                    'ok'           => false,
                    'stage'        => 'unclassified_stock_item',
                    'unclassified' => $unclassified,
                    'error'        => 'Укажите фактическое состояние всех спорных позиций заказа перед завершением сверки.',
                ];
            }

            foreach ($toMarkOldApplied as $item) {
                if (!$markLedgerAppliedForKey($oldPlanKey, $item['type'], $item['key'], $item['row_id'], $item['delta'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'save_reconcile_ledger_applied',
                        'error' => 'Не удалось зафиксировать подтверждённое движение в складском журнале oc_tbank_stock_move.',
                    ];
                }
            }
            foreach ($toResetOldPending as $item) {
                if (!$resetLedgerExecutingForKey($oldPlanKey, $item['type'], $item['key'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'reset_reconcile_ledger_pending',
                        'error' => 'Не удалось перевести незавершённую запись складского журнала в статус pending.',
                    ];
                }
            }

            $needReverseStock = (!empty($actuallyAppliedProds) || !empty($actuallyAppliedOpts));
            $reverseSign      = $needReverseStock ? ($isRestoreDeductedOnly ? 1 : -1) : 0;
            $needStatusUpd    = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
            $effectiveFromId  = ($oldPlanTo > 0) ? $oldPlanTo : $currentOcStatus;

            $newPlan = [
                'v'   => 2,
                'm'   => 'plan',
                'nr'  => 1,
                'k'   => $planKey,
                'fr'  => $effectiveFromId,
                'to'  => $targetOcStatus,
                'st'  => $needStatusUpd ? 0 : 1,
                'sk'  => ($reverseSign === 0) ? 1 : 0,
                'hd'  => 0,
                'ss'  => $reverseSign,
                'pd'  => array_values(array_unique(array_map('intval', $skipNextProds))),
                'od'  => array_values(array_unique(array_map('intval', $skipNextOpts))),
                'inf' => null,
            ];

            if (!$saveFn($newPlan)) {
                return [
                    'ok'    => false,
                    'stage' => 'save_reconciled_plan',
                    'error' => 'Не удалось сохранить актуальный план сверки заказа.',
                ];
            }

            $nextCtx                           = $ctx;
            $nextCtx['plan_key']               = $planKey;
            $nextCtx['target_oc_status']       = $targetOcStatus;
            $nextCtx['existing_progress_json'] = (string)json_encode($newPlan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $execRes = self::executeOrderSyncPlan($nextCtx, $adapter);
            $execRes['was_superseded']           = true;
            $execRes['superseded_from_status']   = $oldPlanStatus;
            $execRes['superseded_effect']        = $isRestoreDeductedOnly ? 'restore_deducted_only' : 'deduct_restored_only';
            $execRes['effective_from_status_id'] = $effectiveFromId;
            $execRes['effective_to_status_id']   = $targetOcStatus;
            return $execRes;
        }

        // Standard (matching plan) OR stale plan with SAME stock direction (e.g. AUTHORIZED -> CONFIRMED or CONFIRMED -> PARTIAL_REFUNDED)
        $migratedFromOldKey = '';
        if (is_array($decodedPlan) && !($isStalePlan && $oldPlanSign === 0)) {
            $plan = $decodedPlan;
            if ($isStalePlan) {
                $migratedFromOldKey = $oldPlanKey;
                $activePlanKey      = $planKey !== '' ? $planKey : $oldPlanKey;
            } else {
                $activePlanKey = ($oldPlanKey !== '') ? $oldPlanKey : $planKey;
            }
            $plan['k']   = $activePlanKey;
            $isWasNative = (($plan['m'] ?? '') === 'native');
            $plan['m']   = 'plan';
            if ($isWasNative || !empty($plan['nr'])) {
                $plan['nr'] = 1;
            }
            if (!isset($plan['fr'])) {
                $plan['fr'] = $currentOcStatus;
            }
            if ($isStalePlan && $targetOcStatus > 0) {
                $plan['to'] = $targetOcStatus;
                $plan['hd'] = 0;
            } elseif (!isset($plan['to']) || (int)$plan['to'] <= 0) {
                $plan['to'] = $targetOcStatus;
            }
            if (!isset($plan['pd']) || !is_array($plan['pd'])) {
                $plan['pd'] = [];
            }
            if (!isset($plan['od']) || !is_array($plan['od'])) {
                $plan['od'] = [];
            }
            $plan['pd'] = array_values(array_unique(array_map('intval', $plan['pd'])));
            $plan['od'] = array_values(array_unique(array_map('intval', $plan['od'])));
            unset($plan['sp'], $plan['so']);
            $plan['inf'] = null;
            if (!isset($plan['ss'])) {
                $fr = (int)$plan['fr'];
                $to = (int)$plan['to'];
                $wasIn    = ($fr > 0 && in_array($fr, $stockStatusIds, true));
                $willBeIn = ($to > 0 && in_array($to, $stockStatusIds, true));
                $plan['ss'] = (!$wasIn && $willBeIn) ? -1 : (($wasIn && !$willBeIn) ? 1 : 0);
            }
            $planTo = (int)$plan['to'];
            $plan['st'] = ($planTo > 0 && $currentOcStatus === $planTo) ? 1 : 0;
            $plan['sk'] = ((int)$plan['ss'] === 0) ? 1 : 0;
            if (!isset($plan['hd'])) {
                $plan['hd'] = 0;
            }
        } else {
            $needStatus = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
            $stockSign  = 0;
            if ($needStatus) {
                $wasIn    = ($currentOcStatus > 0 && in_array($currentOcStatus, $stockStatusIds, true));
                $willBeIn = in_array($targetOcStatus, $stockStatusIds, true);
                if (!$wasIn && $willBeIn) {
                    $stockSign = -1;
                } elseif ($wasIn && !$willBeIn) {
                    $stockSign = 1;
                }
            }
            $activePlanKey = $planKey;
            $plan = [
                'v'   => 2,
                'm'   => 'plan',
                'nr'  => 1,
                'k'   => $activePlanKey,
                'fr'  => $currentOcStatus,
                'to'  => $targetOcStatus,
                'st'  => $needStatus ? 0 : 1,
                'sk'  => ($stockSign === 0) ? 1 : 0,
                'hd'  => 0,
                'ss'  => $stockSign,
                'pd'  => [],
                'od'  => [],
                'inf' => null,
            ];
        }

        $stockSign    = (int)($plan['ss'] ?? 0);
        $activeKeyStr = (string)$plan['k'];

        $readLedgerStatus = static function (string $itemType, int $itemKey) use ($activeKeyStr, $migratedFromOldKey, $readLedgerStatusForKey): ?string {
            $cur = $readLedgerStatusForKey($activeKeyStr, $itemType, $itemKey);
            if ($cur !== null) {
                return $cur;
            }
            if ($migratedFromOldKey !== '' && $migratedFromOldKey !== $activeKeyStr) {
                return $readLedgerStatusForKey($migratedFromOldKey, $itemType, $itemKey);
            }
            return null;
        };

        $markLedgerApplied = static function (string $itemType, int $itemKey, int $rowId, int $delta) use ($activeKeyStr, $migratedFromOldKey, $markLedgerAppliedForKey): bool {
            if ($migratedFromOldKey !== '' && $migratedFromOldKey !== $activeKeyStr) {
                $markLedgerAppliedForKey($migratedFromOldKey, $itemType, $itemKey, $rowId, $delta);
            }
            return $markLedgerAppliedForKey($activeKeyStr, $itemType, $itemKey, $rowId, $delta);
        };

        $resetLedgerExecutingToPending = static function (string $itemType, int $itemKey) use ($activeKeyStr, $migratedFromOldKey, $resetLedgerExecutingForKey): bool {
            if ($migratedFromOldKey !== '' && $migratedFromOldKey !== $activeKeyStr) {
                if (!$resetLedgerExecutingForKey($migratedFromOldKey, $itemType, $itemKey)) {
                    return false;
                }
            }
            return $resetLedgerExecutingForKey($activeKeyStr, $itemType, $itemKey);
        };

        if ($stockSign !== 0) {
            $prodRows = $selectFn(
                "SELECT op.`order_product_id`, op.`product_id`, op.`quantity`, p.`subtract` " .
                "FROM `" . $escPrefix . "order_product` op " .
                "LEFT JOIN `" . $escPrefix . "product` p ON (p.`product_id` = op.`product_id`) " .
                "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
            );
            if ($prodRows === false || !is_array($prodRows)) {
                return ['ok' => false, 'stage' => 'reconcile_product_select', 'error' => 'Не удалось прочитать товары заказа.'];
            }

            $unclassified   = [];
            $toMarkApplied  = [];
            $toResetPending = [];

            foreach ($prodRows as $op) {
                $opId     = (int)($op['order_product_id'] ?? 0);
                $pid      = (int)($op['product_id'] ?? 0);
                $qty      = (int)($op['quantity'] ?? 0);
                $subtract = (int)($op['subtract'] ?? 0);
                if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                    continue;
                }
                $ledgerSt = $readLedgerStatus('p', $opId);
                if ($ledgerSt === 'applied' && in_array($opId, $pendingProds, true)) {
                    return [
                        'ok'    => false,
                        'stage' => 'cannot_downgrade_applied_move',
                        'error' => 'Позиция товара #' . $opId . ' уже подтверждена как списанная в журнале — повторное списание запрещено.',
                    ];
                }
                if ($subtract !== 1 || in_array($opId, $plan['pd'], true) || $ledgerSt === 'applied') {
                    $plan['pd'][] = $opId;
                } elseif (in_array($opId, $appliedProds, true)) {
                    $toMarkApplied[] = ['type' => 'p', 'key' => $opId, 'row_id' => $pid, 'delta' => $stockSign * $qty];
                } elseif (in_array($opId, $pendingProds, true)) {
                    $toResetPending[] = ['type' => 'p', 'key' => $opId];
                } else {
                    $unclassified[] = 'p:' . $opId;
                }

                $optRows = $selectFn(
                    "SELECT oo.`order_option_id`, oo.`product_option_value_id`, pov.`subtract` " .
                    "FROM `" . $escPrefix . "order_option` oo " .
                    "LEFT JOIN `" . $escPrefix . "product_option_value` pov ON (pov.`product_option_value_id` = oo.`product_option_value_id`) " .
                    "WHERE oo.`order_id` = '" . $orderId . "' AND oo.`order_product_id` = '" . $opId . "' " .
                    "AND oo.`product_option_value_id` > 0 ORDER BY oo.`order_option_id` ASC"
                );
                if ($optRows === false || !is_array($optRows)) {
                    return ['ok' => false, 'stage' => 'reconcile_option_select', 'error' => 'Не удалось прочитать опции заказа.'];
                }
                foreach ($optRows as $oo) {
                    $ooId        = (int)($oo['order_option_id'] ?? 0);
                    $povId       = (int)($oo['product_option_value_id'] ?? 0);
                    $optKey      = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                    $optSubtract = (int)($oo['subtract'] ?? 0);
                    if ($povId <= 0) {
                        continue;
                    }
                    $optLedgerSt = $readLedgerStatus('o', $optKey);
                    if ($optLedgerSt === 'applied' && in_array($optKey, $pendingOpts, true)) {
                        return [
                            'ok'    => false,
                            'stage' => 'cannot_downgrade_applied_move',
                            'error' => 'Опция #' . $optKey . ' уже подтверждена как списанная в журнале — повторное списание запрещено.',
                        ];
                    }
                    if ($optSubtract !== 1 || in_array($optKey, $plan['od'], true) || $optLedgerSt === 'applied') {
                        $plan['od'][] = $optKey;
                    } elseif (in_array($optKey, $appliedOpts, true)) {
                        $toMarkApplied[] = ['type' => 'o', 'key' => $optKey, 'row_id' => $povId, 'delta' => $stockSign * $qty];
                    } elseif (in_array($optKey, $pendingOpts, true)) {
                        $toResetPending[] = ['type' => 'o', 'key' => $optKey];
                    } else {
                        $unclassified[] = 'o:' . $optKey;
                    }
                }
            }

            if (!empty($unclassified)) {
                return [
                    'ok'           => false,
                    'stage'        => 'unclassified_stock_item',
                    'unclassified' => $unclassified,
                    'error'        => 'Укажите фактическое состояние всех спорных позиций заказа перед завершением сверки.',
                ];
            }

            foreach ($toMarkApplied as $item) {
                if (!$markLedgerApplied($item['type'], $item['key'], $item['row_id'], $item['delta'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'save_reconcile_ledger_applied',
                        'error' => 'Не удалось зафиксировать подтверждённое движение в складском журнале oc_tbank_stock_move.',
                    ];
                }
                if ($item['type'] === 'p') {
                    $plan['pd'][] = $item['key'];
                } else {
                    $plan['od'][] = $item['key'];
                }
            }

            foreach ($toResetPending as $item) {
                if (!$resetLedgerExecutingToPending($item['type'], $item['key'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'reset_reconcile_ledger_pending',
                        'error' => 'Не удалось перевести незавершённую запись складского журнала в статус pending.',
                    ];
                }
            }

            $plan['pd'] = array_values(array_unique(array_map('intval', $plan['pd'])));
            $plan['od'] = array_values(array_unique(array_map('intval', $plan['od'])));
        }

        if (!$saveFn($plan)) {
            return [
                'ok'    => false,
                'stage' => 'save_reconciled_plan',
                'error' => 'Не удалось сохранить подтверждённый план синхронизации заказа.',
            ];
        }

        $nextCtx = $ctx;
        $nextCtx['plan_key']               = (string)$plan['k'];
        $nextCtx['target_oc_status']       = (int)($plan['to'] ?? $targetOcStatus);
        $nextCtx['existing_progress_json'] = (string)json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $execRes = self::executeOrderSyncPlan($nextCtx, $adapter);
        $execRes['was_superseded']           = $isStalePlan;
        $execRes['effective_from_status_id'] = (int)($plan['fr'] ?? $currentOcStatus);
        $execRes['effective_to_status_id']   = (int)($plan['to'] ?? $targetOcStatus);
        return $execRes;
    }

    /**
     * Idempotently reconciles OpenCart 3 order extras (coupon_history, voucher_history, customer_reward,
     * store credit, and affiliate commission in oc_customer_transaction) after crash recovery or admin reconciliation.
     * Strictly honors OpenCart's config_affiliate_auto setting and NEVER swallows DB read/write errors.
     *
     * @return array{ok: bool, stage: string, applied: array{coupon: bool, voucher: bool, reward: bool, credit: bool, affiliate: bool}, errors: string[]}
     */
    public static function reconcileOpenCartOrderExtras(array $ctx, array $adapter): array
    {
        $applied = [
            'coupon'    => false,
            'voucher'   => false,
            'reward'    => false,
            'credit'    => false,
            'affiliate' => false,
        ];
        $errors            = [];
        $prefix            = (string)($ctx['db_prefix'] ?? '');
        $orderId           = (int)($ctx['order_id'] ?? 0);
        $fromStatusId      = (int)($ctx['from_status_id'] ?? 0);
        $toStatusId        = (int)($ctx['to_status_id'] ?? 0);
        $affiliateAuto     = !empty($ctx['affiliate_auto']);
        $forceUnconfirm    = !empty($ctx['force_unconfirm']);
        $stockStatusIds    = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];
        $completeStatusIds = is_array($ctx['complete_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['complete_status_ids'])))
            : [5];

        if ($orderId <= 0 || $toStatusId <= 0 || ($fromStatusId === $toStatusId && !$forceUnconfirm)) {
            return ['ok' => true, 'stage' => 'noop', 'applied' => $applied, 'errors' => []];
        }

        $wasIn          = ($fromStatusId > 0 && in_array($fromStatusId, $stockStatusIds, true));
        $willBeIn       = in_array($toStatusId, $stockStatusIds, true);
        $wasComplete    = ($fromStatusId > 0 && in_array($fromStatusId, $completeStatusIds, true));
        $willBeComplete = in_array($toStatusId, $completeStatusIds, true);

        $shouldConfirm    = !$forceUnconfirm && (($fromStatusId === 0 && $toStatusId > 0 && $willBeIn) || (!$wasIn && $willBeIn));
        $shouldUnconfirm  = ($wasIn && !$willBeIn) || ($forceUnconfirm && !$willBeIn);
        $shouldCreditAff  = $affiliateAuto && !$forceUnconfirm && ((!$wasIn && $willBeIn) || (!$wasComplete && $willBeComplete));
        $shouldReverseAff = ($wasIn && !$willBeIn) || ($forceUnconfirm && !$willBeIn);

        if (!$shouldConfirm && !$shouldUnconfirm && !$shouldCreditAff && !$shouldReverseAff) {
            return ['ok' => true, 'stage' => 'noop', 'applied' => $applied, 'errors' => []];
        }

        $selectFn  = $adapter['select'];
        $executeFn = $adapter['execute'];
        $escapeFn  = $adapter['escape'];
        $escPrefix = $escapeFn($prefix);

        $oRows = $selectFn(
            "SELECT `customer_id`, `affiliate_id`, `commission` FROM `" . $escPrefix . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1"
        );
        if ($oRows === false || !is_array($oRows)) {
            return [
                'ok'      => false,
                'stage'   => 'extras_order_select_failed',
                'applied' => $applied,
                'errors'  => ['order_select_failed'],
            ];
        }
        if (empty($oRows)) {
            return ['ok' => true, 'stage' => 'noop', 'applied' => $applied, 'errors' => []];
        }
        $orderCustId = (int)($oRows[0]['customer_id'] ?? 0);
        $affiliateId = (int)($oRows[0]['affiliate_id'] ?? 0);
        $commission  = (float)($oRows[0]['commission'] ?? 0);

        if ($shouldConfirm || $shouldUnconfirm) {
            $totals = $selectFn(
                "SELECT `code`, `title`, `value` FROM `" . $escPrefix . "order_total` WHERE `order_id` = '" . $orderId . "' ORDER BY `sort_order` ASC"
            );
            if ($totals === false || !is_array($totals)) {
                $errors[] = 'order_total_select_failed';
            } else {
                foreach ($totals as $ot) {
                    $code  = preg_replace('/[^a-z0-9_]/i', '', (string)($ot['code'] ?? ''));
                    $title = (string)($ot['title'] ?? '');
                    $value = (float)($ot['value'] ?? 0);
                    if ($code === 'coupon') {
                        if ($shouldConfirm) {
                            $chk = $selectFn("SELECT `coupon_history_id` FROM `" . $escPrefix . "coupon_history` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'coupon_check_select_failed';
                            } elseif (empty($chk) && preg_match('/\(([^()]+)\)/', $title, $m)) {
                                $cRows = $selectFn(
                                    "SELECT `coupon_id` FROM `" . $escPrefix . "coupon` WHERE `code` = '" . $escapeFn(trim($m[1])) . "' LIMIT 1"
                                );
                                if ($cRows === false || !is_array($cRows)) {
                                    $errors[] = 'coupon_lookup_select_failed';
                                } elseif (!empty($cRows)) {
                                    $couponId = (int)($cRows[0]['coupon_id'] ?? 0);
                                    if ($couponId > 0) {
                                        $ok = (bool)$executeFn(
                                            "INSERT INTO `" . $escPrefix . "coupon_history` SET " .
                                            "`coupon_id` = '" . $couponId . "', " .
                                            "`order_id` = '" . $orderId . "', " .
                                            "`customer_id` = '" . $orderCustId . "', " .
                                            "`amount` = '" . (float)$value . "', " .
                                            "`date_added` = NOW()"
                                        );
                                        if ($ok) {
                                            $applied['coupon'] = true;
                                        } else {
                                            $errors[] = 'coupon_history_write_failed';
                                        }
                                    }
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn("DELETE FROM `" . $escPrefix . "coupon_history` WHERE `order_id` = '" . $orderId . "'");
                            if ($ok) {
                                $applied['coupon'] = true;
                            } else {
                                $errors[] = 'coupon_unconfirm_write_failed';
                            }
                        }
                    } elseif ($code === 'voucher') {
                        if ($shouldConfirm) {
                            $chk = $selectFn("SELECT `voucher_history_id` FROM `" . $escPrefix . "voucher_history` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'voucher_check_select_failed';
                            } elseif (empty($chk) && preg_match('/\(([^()]+)\)/', $title, $m)) {
                                $vRows = $selectFn(
                                    "SELECT `voucher_id` FROM `" . $escPrefix . "voucher` WHERE `code` = '" . $escapeFn(trim($m[1])) . "' LIMIT 1"
                                );
                                if ($vRows === false || !is_array($vRows)) {
                                    $errors[] = 'voucher_lookup_select_failed';
                                } elseif (!empty($vRows)) {
                                    $voucherId = (int)($vRows[0]['voucher_id'] ?? 0);
                                    if ($voucherId > 0) {
                                        $ok = (bool)$executeFn(
                                            "INSERT INTO `" . $escPrefix . "voucher_history` SET " .
                                            "`voucher_id` = '" . $voucherId . "', " .
                                            "`order_id` = '" . $orderId . "', " .
                                            "`amount` = '" . (float)$value . "', " .
                                            "`date_added` = NOW()"
                                        );
                                        if ($ok) {
                                            $applied['voucher'] = true;
                                        } else {
                                            $errors[] = 'voucher_history_write_failed';
                                        }
                                    }
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn("DELETE FROM `" . $escPrefix . "voucher_history` WHERE `order_id` = '" . $orderId . "'");
                            if ($ok) {
                                $applied['voucher'] = true;
                            } else {
                                $errors[] = 'voucher_unconfirm_write_failed';
                            }
                        }
                    } elseif ($code === 'reward' && $orderCustId > 0) {
                        if ($shouldConfirm) {
                            $chk = $selectFn("SELECT `customer_reward_id` FROM `" . $escPrefix . "customer_reward` WHERE `order_id` = '" . $orderId . "' AND `points` < 0 LIMIT 1");
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'reward_check_select_failed';
                            } elseif (empty($chk) && preg_match('/\(([0-9]+)\)/', $title, $m)) {
                                $pts = (int)$m[1];
                                if ($pts > 0) {
                                    $ok = (bool)$executeFn(
                                        "INSERT INTO `" . $escPrefix . "customer_reward` SET " .
                                        "`customer_id` = '" . $orderCustId . "', " .
                                        "`order_id` = '" . $orderId . "', " .
                                        "`description` = '" . $escapeFn('Order ID: #' . $orderId) . "', " .
                                        "`points` = '" . (-$pts) . "', " .
                                        "`date_added` = NOW()"
                                    );
                                    if ($ok) {
                                        $applied['reward'] = true;
                                    } else {
                                        $errors[] = 'reward_history_write_failed';
                                    }
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn("DELETE FROM `" . $escPrefix . "customer_reward` WHERE `order_id` = '" . $orderId . "' AND `points` < 0");
                            if ($ok) {
                                $applied['reward'] = true;
                            } else {
                                $errors[] = 'reward_unconfirm_write_failed';
                            }
                        }
                    } elseif ($code === 'credit' && $orderCustId > 0) {
                        if ($shouldConfirm && $value < 0) {
                            $chk = $selectFn(
                                "SELECT `customer_transaction_id` FROM `" . $escPrefix . "customer_transaction` " .
                                "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $orderCustId . "' AND `amount` < 0 LIMIT 1"
                            );
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'credit_check_select_failed';
                            } elseif (empty($chk)) {
                                $ok = (bool)$executeFn(
                                    "INSERT INTO `" . $escPrefix . "customer_transaction` SET " .
                                    "`customer_id` = '" . $orderCustId . "', " .
                                    "`order_id` = '" . $orderId . "', " .
                                    "`description` = '" . $escapeFn('Order ID: #' . $orderId) . "', " .
                                    "`amount` = '" . (float)$value . "', " .
                                    "`date_added` = NOW()"
                                );
                                if ($ok) {
                                    $applied['credit'] = true;
                                } else {
                                    $errors[] = 'credit_write_failed';
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn(
                                "DELETE FROM `" . $escPrefix . "customer_transaction` " .
                                "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $orderCustId . "' AND `amount` < 0"
                            );
                            if ($ok) {
                                $applied['credit'] = true;
                            } else {
                                $errors[] = 'credit_unconfirm_write_failed';
                            }
                        }
                    }
                }
            }
        }

        if ($affiliateId > 0 && $commission > 0) {
            if ($shouldCreditAff) {
                $affChk = $selectFn(
                    "SELECT `customer_transaction_id` FROM `" . $escPrefix . "customer_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $affiliateId . "' AND `amount` > 0 LIMIT 1"
                );
                if ($affChk === false || !is_array($affChk)) {
                    $errors[] = 'affiliate_check_select_failed';
                } elseif (empty($affChk)) {
                    $ok = (bool)$executeFn(
                        "INSERT INTO `" . $escPrefix . "customer_transaction` SET " .
                        "`customer_id` = '" . $affiliateId . "', " .
                        "`order_id` = '" . $orderId . "', " .
                        "`description` = '" . $escapeFn('Order ID: #' . $orderId) . "', " .
                        "`amount` = '" . (float)$commission . "', " .
                        "`date_added` = NOW()"
                    );
                    if ($ok) {
                        $applied['affiliate'] = true;
                    } else {
                        $errors[] = 'affiliate_credit_write_failed';
                    }
                }
            } elseif ($shouldReverseAff) {
                $ok = (bool)$executeFn(
                    "DELETE FROM `" . $escPrefix . "customer_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $affiliateId . "' AND `amount` > 0"
                );
                if ($ok) {
                    $applied['affiliate'] = true;
                } else {
                    $errors[] = 'affiliate_reverse_write_failed';
                }
            }
        }

        return [
            'ok'      => empty($errors),
            'stage'   => empty($errors) ? 'completed' : ('extras_' . $errors[0]),
            'applied' => $applied,
            'errors'  => $errors,
        ];
    }
}
