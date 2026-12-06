<?php
/**
 * Admin Model for T-Bank Acquiring API v2 (OpenCart 3.0.x)
 * Manages oc_tbank_transaction and oc_tbank_log tables.
 */

class ModelExtensionPaymentTbank extends Model
{
    private const DB_SCHEMA_VERSION = '3.15.3';

    private $closingColChecked = false;
    private $savedCardsChecked = false;

    private function isDbSchemaCurrent(): bool
    {
        if ((string)$this->config->get('payment_tbank_db_version') === self::DB_SCHEMA_VERSION) {
            return true;
        }
        try {
            $q = $this->db->query(
                "SELECT `value` FROM `" . DB_PREFIX . "setting` " .
                "WHERE `store_id` = '0' AND `code` = 'payment_tbank_meta' AND `key` = 'payment_tbank_db_version' LIMIT 1"
            );
            if (!empty($q->num_rows) && (string)($q->row['value'] ?? '') === self::DB_SCHEMA_VERSION) {
                $this->config->set('payment_tbank_db_version', self::DB_SCHEMA_VERSION);
                return true;
            }
        } catch (\Throwable $ignored) {
        }
        return false;
    }

    public function install(): void
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tbank_transaction` (
                `transaction_id` INT(11) NOT NULL AUTO_INCREMENT,
                `order_id` INT(11) NOT NULL,
                `tbank_order_id` VARCHAR(64) NOT NULL,
                `payment_id` VARCHAR(64) NOT NULL,
                `terminal_key` VARCHAR(64) NOT NULL,
                `pay_type` CHAR(1) NOT NULL DEFAULT 'O',
                `payment_channel` VARCHAR(32) NOT NULL DEFAULT 'card',
                `amount` BIGINT(20) NOT NULL DEFAULT 0,
                `fee_amount` BIGINT(20) NOT NULL DEFAULT 0,
                `amount_mode` VARCHAR(24) NOT NULL DEFAULT 'full',
                `confirmed_amount` BIGINT(20) NOT NULL DEFAULT 0,
                `refunded_amount` BIGINT(20) NOT NULL DEFAULT 0,
                `released_amount` BIGINT(20) NOT NULL DEFAULT 0,
                `capture_receipt_review` TINYINT(1) NOT NULL DEFAULT 0,
                `admin_refunded_pending` BIGINT(20) NOT NULL DEFAULT 0,
                `status` VARCHAR(32) NOT NULL DEFAULT 'NEW',
                `order_sync_status` VARCHAR(32) NOT NULL DEFAULT '',
                `order_sync_confirmed` BIGINT(20) NOT NULL DEFAULT 0,
                `order_sync_refunded` BIGINT(20) NOT NULL DEFAULT 0,
                `reconcile_required` TINYINT(1) NOT NULL DEFAULT 0,
                `order_sync_progress` TEXT NULL,
                `reconcile_attempts` INT(11) NOT NULL DEFAULT 0,
                `next_reconcile_at` DATETIME NULL DEFAULT NULL,
                `payment_url` TEXT NULL,
                `checkout_fingerprint` CHAR(64) NOT NULL DEFAULT '',
                `checkout_expires_at` BIGINT NOT NULL DEFAULT 0,
                `pan` VARCHAR(32) NULL,
                `card_id` VARCHAR(64) NULL,
                `rebill_id` VARCHAR(64) NULL,
                `error_code` VARCHAR(32) NOT NULL DEFAULT '0',
                `closing_receipt_sent` TINYINT(1) NOT NULL DEFAULT 0,
                `closing_receipt_state` VARCHAR(64) NOT NULL DEFAULT '',
                `closing_receipt_ref` CHAR(32) NOT NULL DEFAULT '',
                `fiscal_evidence_json` MEDIUMTEXT NULL,
                `fiscal_documents_json` MEDIUMTEXT NULL,
                `pricing_json` TEXT NULL,
                `confirmed_items_json` MEDIUMTEXT NULL,
                `refund_balance_json` MEDIUMTEXT NULL,
                `sale_refund_receipt` MEDIUMTEXT NULL,
                `closing_refund_receipt` MEDIUMTEXT NULL,
                `fiscal_receipt_json` MEDIUMTEXT NULL,
                `marking_data` MEDIUMTEXT NULL,
                `refunded_marking_data` MEDIUMTEXT NULL,
                `date_added` DATETIME NOT NULL,
                `date_modified` DATETIME NOT NULL,
                PRIMARY KEY (`transaction_id`),
                UNIQUE KEY `idx_payment_id` (`payment_id`),
                KEY `idx_order_id` (`order_id`),
                KEY `idx_status` (`status`),
                KEY `idx_tbank_tx_term_status_date` (`terminal_key`, `status`, `date_added`),
                KEY `idx_tbank_tx_order_status_id` (`order_id`, `status`, `transaction_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tbank_log` (
                `log_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
                `level` VARCHAR(16) NOT NULL DEFAULT 'INFO',
                `method` VARCHAR(64) NOT NULL,
                `order_id` INT(11) NULL,
                `payment_id` VARCHAR(64) NULL,
                `payload` MEDIUMTEXT NULL,
                `date_added` DATETIME NOT NULL,
                PRIMARY KEY (`log_id`),
                KEY `idx_date_added` (`date_added`),
                KEY `idx_payment_id` (`payment_id`),
                KEY `idx_tbank_log_order_method` (`order_id`, `method`, `log_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        require_once DIR_SYSTEM . 'library/tbank/TbankOperations.php';
        \TbankOperations::install($this->db);
        $this->ensureStockMoveTable();
        $this->ensureSavedCardsTable();
        $this->ensureEvents();
    }

    public function ensureStockMoveTable(): void
    {
        try {
            $this->db->query(
                "CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tbank_stock_move` (" .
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
                ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (\Throwable $e) {
            // Non-fatal on restricted DB privileges
        }
    }

    /**
     * Creates oc_tbank_card table for customer Saved Cards / 1-click Recurrent payments (CoF),
     * isolated by terminal_key so test/prod or multi-store terminals never collide.
     */
    public function ensureSavedCardsTable(): void
    {
        if ($this->savedCardsChecked) {
            return;
        }
        $this->savedCardsChecked = true;
        try {
            $this->db->query("
                CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tbank_card` (
                    `card_id` INT(11) NOT NULL AUTO_INCREMENT,
                    `customer_id` INT(11) NOT NULL,
                    `terminal_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `customer_key` VARCHAR(64) NOT NULL,
                    `tbank_card_id` VARCHAR(64) NOT NULL,
                    `rebill_id` VARCHAR(64) NOT NULL,
                    `pan` VARCHAR(32) NOT NULL,
                    `exp_date` VARCHAR(8) NULL,
                    `status` VARCHAR(16) NOT NULL DEFAULT 'A',
                    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
                    `date_added` DATETIME NOT NULL,
                    `date_modified` DATETIME NOT NULL,
                    PRIMARY KEY (`card_id`),
                    UNIQUE KEY `uniq_customer_term_card` (`customer_id`, `terminal_key`, `tbank_card_id`),
                    KEY `idx_customer_term` (`customer_id`, `terminal_key`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            if (!$this->isDbSchemaCurrent()) {
                $colCheck = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "tbank_card` LIKE 'terminal_key'");
                if (empty($colCheck->num_rows)) {
                    $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_card` ADD COLUMN `terminal_key` VARCHAR(64) NOT NULL DEFAULT '' AFTER `customer_id`");
                    $activeTerm = trim((string)$this->config->get('payment_tbank_terminal_key'));
                    if ($activeTerm !== '') {
                        $this->db->query("UPDATE `" . DB_PREFIX . "tbank_card` SET `terminal_key` = '" . $this->db->escape($activeTerm) . "' WHERE `terminal_key` = ''");
                    }
                }
                $oldIdx = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "tbank_card` WHERE Key_name = 'idx_customer_tbank_card'");
                if (!empty($oldIdx->num_rows)) {
                    $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_card` DROP INDEX `idx_customer_tbank_card`");
                }
                $newIdx = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "tbank_card` WHERE Key_name = 'uniq_customer_term_card'");
                if (empty($newIdx->num_rows)) {
                    $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_card` ADD UNIQUE KEY `uniq_customer_term_card` (`customer_id`, `terminal_key`, `tbank_card_id`)");
                }
                $ctIdx = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "tbank_card` WHERE Key_name = 'idx_customer_term'");
                if (empty($ctIdx->num_rows)) {
                    $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_card` ADD KEY `idx_customer_term` (`customer_id`, `terminal_key`)");
                }
            }
        } catch (\Throwable $e) {
            // Never break admin page render if CREATE/ALTER fails
        }
    }

    /**
     * Self-healing registration of all 4 OpenCart 3 native Events (Zero-OCMOD architecture):
     * 1) tbank_auto_closing_receipt -> catalog/model/checkout/order/addOrderHistory/after
     * 2) tbank_admin_order_tab      -> admin/view/sale/order_info/before
     * 3) tbank_account_order_repay  -> catalog/view/account/order_info/after
     * 4) tbank_account_cards_link   -> catalog/view/account/account/after
     */
    public function ensureEvents(): void
    {
        $events = [
            [
                'code'    => 'tbank_auto_closing_receipt',
                'trigger' => 'catalog/model/checkout/order/addOrderHistory/after',
                'action'  => 'extension/payment/tbank/onOrderHistoryAfter',
            ],
            [
                'code'    => 'tbank_admin_order_tab',
                'trigger' => 'admin/view/sale/order_info/before',
                'action'  => 'extension/payment/tbank/onAdminOrderInfoBefore',
            ],
            [
                'code'    => 'tbank_account_order_repay',
                'trigger' => 'catalog/view/account/order_info/after',
                'action'  => 'extension/payment/tbank/onAccountOrderInfoAfter',
            ],
            [
                'code'    => 'tbank_account_cards_link',
                'trigger' => 'catalog/view/account/account/after',
                'action'  => 'extension/payment/tbank/onAccountMenuAfter',
            ],
        ];

        try {
            $hasSortOrder = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "event` LIKE 'sort_order'");
            $withSort     = !empty($hasSortOrder->num_rows);

            foreach ($events as $ev) {
                $existing = $this->db->query(
                    "SELECT `event_id`, `trigger`, `action`, `status` FROM `" . DB_PREFIX . "event` WHERE `code` = '" . $this->db->escape($ev['code']) . "' LIMIT 1"
                );

                if (!empty($existing->num_rows)) {
                    $row = $existing->row;
                    if (($row['trigger'] ?? '') !== $ev['trigger'] || ($row['action'] ?? '') !== $ev['action'] || (int)($row['status'] ?? 0) !== 1) {
                        $this->db->query(
                            "UPDATE `" . DB_PREFIX . "event` SET " .
                            "`trigger` = '" . $this->db->escape($ev['trigger']) . "', " .
                            "`action` = '" . $this->db->escape($ev['action']) . "', " .
                            "`status` = '1' " .
                            "WHERE `event_id` = '" . (int)$row['event_id'] . "'"
                        );
                    }
                } else {
                    $sql = "INSERT INTO `" . DB_PREFIX . "event` SET " .
                        "`code` = '" . $this->db->escape($ev['code']) . "', " .
                        "`trigger` = '" . $this->db->escape($ev['trigger']) . "', " .
                        "`action` = '" . $this->db->escape($ev['action']) . "', " .
                        "`status` = '1'";
                    if ($withSort) {
                        $sql .= ", `sort_order` = '0'";
                    }
                    $this->db->query($sql);
                }
            }
        } catch (\Throwable $e) {
            // Never break admin page render if event table is unavailable
        }
    }

    /**
     * Backward-compatible alias for ensureEvents().
     */
    public function ensureOrderHistoryEvent(): void
    {
        $this->ensureEvents();
    }

    public function deleteEvents(): void
    {
        try {
            $this->db->query(
                "DELETE FROM `" . DB_PREFIX . "event` WHERE `code` IN ('tbank_auto_closing_receipt', 'tbank_admin_order_tab', 'tbank_account_order_repay', 'tbank_account_cards_link')"
            );
        } catch (\Throwable $e) {
            // Ignore cleanup errors on uninstall
        }
    }

    public function hasLegacyOcmod(): bool
    {
        try {
            $q = $this->db->query("SELECT `modification_id` FROM `" . DB_PREFIX . "modification` WHERE `code` = 'tbank_acquiring_pro' LIMIT 1");
            return !empty($q->num_rows);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Creates dedicated order status "Оплата заморожена на карте" (26 chars <= VARCHAR(32))
     * across all installed store languages if not already present. Never deleted on uninstall.
     *
     * @return array{order_status_id: int, name: string, created: bool}
     */
    public function ensureAuthorizedHoldStatus(): array
    {
        $existing = $this->db->query(
            "SELECT `order_status_id`, `name` FROM `" . DB_PREFIX . "order_status` " .
            "WHERE LOWER(`name`) LIKE '%заморож%' OR LOWER(`name`) LIKE '%холд%' OR LOWER(`name`) LIKE '%payment authorized%' " .
            "ORDER BY `order_status_id` ASC LIMIT 1"
        );
        if (!empty($existing->num_rows)) {
            return [
                'order_status_id' => (int)$existing->row['order_status_id'],
                'name'            => (string)$existing->row['name'],
                'created'         => false,
            ];
        }

        $maxLen = 32;
        try {
            $colInfo = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "order_status` LIKE 'name'");
            if (!empty($colInfo->row['Type']) && preg_match('/varchar\((\d+)\)/i', (string)$colInfo->row['Type'], $m)) {
                $maxLen = max(16, (int)$m[1]);
            }
        } catch (\Throwable $ignored) {
            $maxLen = 32;
        }

        $ruLabel = 'Оплата заморожена на карте'; // 26 chars (<= 32)
        $enLabel = 'Payment Authorized (Hold)';  // 25 chars (<= 32)
        if (function_exists('mb_substr')) {
            $ruLabel = mb_substr($ruLabel, 0, $maxLen, 'UTF-8');
            $enLabel = mb_substr($enLabel, 0, $maxLen, 'UTF-8');
        } else {
            $ruLabel = substr($ruLabel, 0, $maxLen);
            $enLabel = substr($enLabel, 0, $maxLen);
        }

        $maxQ   = $this->db->query("SELECT COALESCE(MAX(`order_status_id`), 0) AS max_id FROM `" . DB_PREFIX . "order_status`");
        $nextId = (int)($maxQ->row['max_id'] ?? 0) + 1;

        $langs = $this->db->query("SELECT `language_id`, `code` FROM `" . DB_PREFIX . "language`");
        $currentLangId = (int)$this->config->get('config_language_id');
        $displayName   = $ruLabel;

        if (!empty($langs->rows)) {
            foreach ($langs->rows as $langRow) {
                $langId = (int)$langRow['language_id'];
                $code   = strtolower((string)($langRow['code'] ?? ''));
                $isRu   = (strpos($code, 'ru') === 0 || strpos($code, 'uk') === 0 || strpos($code, 'be') === 0 || strpos($code, 'kk') === 0);
                $label  = $isRu ? $ruLabel : $enLabel;
                if ($langId === $currentLangId) {
                    $displayName = $label;
                }
                $this->db->query(
                    "INSERT INTO `" . DB_PREFIX . "order_status` SET " .
                    "`order_status_id` = '" . $nextId . "', " .
                    "`language_id` = '" . $langId . "', " .
                    "`name` = '" . $this->db->escape($label) . "'"
                );
            }
        } else {
            $this->db->query(
                "INSERT INTO `" . DB_PREFIX . "order_status` SET " .
                "`order_status_id` = '" . $nextId . "', " .
                "`language_id` = '" . max(1, $currentLangId) . "', " .
                "`name` = '" . $this->db->escape($ruLabel) . "'"
            );
        }

        $this->cache->delete('order_status');

        return [
            'order_status_id' => $nextId,
            'name'            => $displayName,
            'created'         => true,
        ];
    }

    public function hasPaidTransaction(int $orderId, string $excludePaymentId = ''): bool
    {
        if ($orderId <= 0) {
            return false;
        }
        $sql = "SELECT `transaction_id` FROM `" . DB_PREFIX . "tbank_transaction` "
            . "WHERE `order_id` = '" . $orderId . "' "
            . "AND `status` IN ('AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'PARTIAL_REVERSED') ";
        if ($excludePaymentId !== '') {
            $sql .= "AND `payment_id` <> '" . $this->db->escape($excludePaymentId) . "' ";
        }
        $sql .= "LIMIT 1";
        $query = $this->db->query($sql);
        return !empty($query->num_rows);
    }

    /**
     * Updates oc_order.order_status_id and records a history entry directly (no recursive events).
     * Reconciles OpenCart product & option stock consistently with addOrderHistory():
     * - 0 -> paid status: deducts stock where subtract = 1
     * - paid status -> non-paid status with $restoreStock = true (REFUNDED/REVERSED): restores stock where subtract = 1
     */
    public function updateOrderStatusSilently(int $orderId, int $orderStatusId, string $comment, array $paidStatusIds = [], bool $restoreStock = false): void
    {
        if ($orderId <= 0 || $orderStatusId <= 0) {
            return;
        }
        $prevQ = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
        $prevStatusId = (int)($prevQ->row['order_status_id'] ?? 0);

        $this->db->query(
            "UPDATE `" . DB_PREFIX . "order` SET `order_status_id` = '" . $orderStatusId . "', `date_modified` = NOW() " .
            "WHERE `order_id` = '" . $orderId . "'"
        );
        $this->db->query(
            "INSERT INTO `" . DB_PREFIX . "order_history` SET " .
            "`order_id` = '" . $orderId . "', " .
            "`order_status_id` = '" . $orderStatusId . "', " .
            "`notify` = '0', " .
            "`comment` = '" . $this->db->escape($comment) . "', " .
            "`date_added` = NOW()"
        );

        if (empty($paidStatusIds)) {
            $procS = $this->config->get('config_processing_status');
            $compS = $this->config->get('config_complete_status');
            $paidStatusIds = array_values(array_unique(array_filter(array_merge(
                is_array($procS) ? array_map('intval', $procS) : [],
                is_array($compS) ? array_map('intval', $compS) : []
            ))));
        }

        // Strict OpenCart core stock invariant (matches catalog/model/checkout/order::addOrderHistory):
        // Deduct when entering config_processing_status / config_complete_status; restore when leaving it.
        $wasInStockSet    = ($prevStatusId > 0 && in_array($prevStatusId, $paidStatusIds, true));
        $willBeInStockSet = in_array($orderStatusId, $paidStatusIds, true);
        $stockSign = 0;
        if (!$wasInStockSet && $willBeInStockSet) {
            $stockSign = -1;
        } elseif ($wasInStockSet && !$willBeInStockSet) {
            $stockSign = 1;
        }

        if ($stockSign !== 0) {
            $opSign = $stockSign > 0 ? '+' : '-';
            $opQ = $this->db->query("SELECT `order_product_id`, `product_id`, `quantity` FROM `" . DB_PREFIX . "order_product` WHERE `order_id` = '" . $orderId . "'");
            foreach ($opQ->rows as $op) {
                $qty = max(0, (int)($op['quantity'] ?? 0));
                if ($qty <= 0) {
                    continue;
                }
                $this->db->query(
                    "UPDATE `" . DB_PREFIX . "product` SET `quantity` = (`quantity` " . $opSign . " " . $qty . ") " .
                    "WHERE `product_id` = '" . (int)$op['product_id'] . "' AND `subtract` = '1'"
                );
                $ooQ = $this->db->query(
                    "SELECT `product_option_value_id` FROM `" . DB_PREFIX . "order_option` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `order_product_id` = '" . (int)$op['order_product_id'] . "' AND `product_option_value_id` > 0"
                );
                foreach ($ooQ->rows as $oo) {
                    $this->db->query(
                        "UPDATE `" . DB_PREFIX . "product_option_value` SET `quantity` = (`quantity` " . $opSign . " " . $qty . ") " .
                        "WHERE `product_option_value_id` = '" . (int)$oo['product_option_value_id'] . "' AND `subtract` = '1'"
                    );
                }
            }
        }
    }

    /**
     * Executes MyISAM-safe per-product & per-option Write-Ahead Plan v2 via shared TbankApi::executeOrderSyncPlan()
     * so Admin Sync / Confirm / Cancel shares exact stock recovery semantics with CLI cron_sync and HTTP webhook/cron.
     */
    public function executeOrderSyncWithPlan(
        string $paymentId,
        int $orderId,
        int $targetOcStatus,
        string $comment,
        array $stockStatusIds,
        string $planKey,
        string $existingProgress = '',
        array $completeStatusIds = [5],
        bool $affiliateAuto = false
    ): void {
        if ($orderId <= 0 || $paymentId === '') {
            return;
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $prevQ        = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
        $prevStatusId = (int)($prevQ->row['order_status_id'] ?? 0);

        $db      = $this->db;
        $model   = $this;
        $adapter = [
            'select'        => static function (string $sql) use ($db) {
                try {
                    $q = $db->query($sql);
                    return (is_object($q) && isset($q->rows) && is_array($q->rows)) ? $q->rows : false;
                } catch (\Throwable $e) {
                    return false;
                }
            },
            'execute'       => static function (string $sql) use ($db): bool {
                try {
                    return $db->query($sql) !== false;
                } catch (\Throwable $e) {
                    return false;
                }
            },
            'escape'        => static function (string $val) use ($db): string {
                return $db->escape($val);
            },
            'save_progress' => static function (array $plan) use ($model, $paymentId): bool {
                return $model->saveOrderSyncProgress($paymentId, $plan);
            },
        ];

        $res = TbankApi::executeOrderSyncPlan([
            'db_prefix'              => DB_PREFIX,
            'order_id'               => $orderId,
            'payment_id'             => $paymentId,
            'plan_key'               => $planKey,
            'current_oc_status'      => $prevStatusId,
            'target_oc_status'       => $targetOcStatus,
            'stock_status_ids'       => $stockStatusIds,
            'existing_progress_json' => $existingProgress,
            'history_comment'        => $comment,
        ], $adapter);

        if (empty($res['ok'])) {
            if (!empty($res['needs_reconcile'])) {
                $this->updateTransaction($paymentId, ['reconcile_required' => 1]);
                $this->addLog('WARNING', 'ADMIN_STOCK_RECONCILE_REQUIRED', [
                    'payment_id' => $paymentId,
                    'order_id'   => $orderId,
                    'stage'      => (string)($res['stage'] ?? 'ambiguous_myisam_stock'),
                ], $orderId, $paymentId);
            }
            throw new \RuntimeException('Admin order sync plan failed at stage: ' . (string)($res['stage'] ?? 'unknown'));
        }

        if (!empty($res['plan']) && is_array($res['plan']) && !empty($res['plan']['nr'])) {
            $recTo     = (int)($res['plan']['to'] ?? $targetOcStatus);
            $extrasRes = TbankApi::reconcileOpenCartOrderExtras([
                'db_prefix'           => DB_PREFIX,
                'order_id'            => $orderId,
                'from_status_id'      => (int)($res['plan']['fr'] ?? $prevStatusId),
                'to_status_id'        => $recTo > 0 ? $recTo : $targetOcStatus,
                'stock_status_ids'    => $stockStatusIds,
                'complete_status_ids' => $completeStatusIds,
                'affiliate_auto'      => $affiliateAuto,
            ], $adapter);
            if (empty($extrasRes['ok'])) {
                $this->updateTransaction($paymentId, ['reconcile_required' => 1]);
                $this->addLog('ERROR', 'ADMIN_ORDER_EXTRAS_FAILED', [
                    'payment_id' => $paymentId,
                    'order_id'   => $orderId,
                    'stage'      => (string)($extrasRes['stage'] ?? 'order_extras_failed'),
                    'errors'     => $extrasRes['errors'] ?? [],
                ], $orderId, $paymentId);
                throw new \RuntimeException('Admin order extras reconciliation failed at stage: ' . (string)($extrasRes['stage'] ?? 'order_extras_failed'));
            }
        }
    }

    /**
     * Builds a structured per-item stock & extras reconciliation snapshot for the Admin "Завершить сверку" modal.
     */
    public function getStockReconcileSnapshot(
        string $paymentId,
        int $orderId,
        int $targetOcStatus,
        array $stockStatusIds,
        string $existingProgress = '',
        string $txStatus = '',
        array $completeStatusIds = [5],
        bool $affiliateAuto = false
    ): array {
        $orderQ = $this->db->query(
            "SELECT `order_status_id`, `customer_id`, `affiliate_id`, `commission` " .
            "FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1"
        );
        $curOcStatus = (int)($orderQ->row['order_status_id'] ?? 0);
        $affiliateId = (int)($orderQ->row['affiliate_id'] ?? 0);
        $commission  = (float)($orderQ->row['commission'] ?? 0);

        $normTxStatus  = strtoupper(trim($txStatus));
        $decoded       = trim($existingProgress) !== '' ? json_decode($existingProgress, true) : null;
        $planMode      = is_array($decoded) ? (string)($decoded['m'] ?? 'plan') : '';
        $planKey       = is_array($decoded) ? trim((string)($decoded['k'] ?? '')) : '';
        $oldParts      = $planKey !== '' ? explode(':', $planKey) : [];
        $oldPlanStatus = strtoupper(trim((string)($oldParts[0] ?? '')));
        $planFr        = is_array($decoded) && isset($decoded['fr']) ? (int)$decoded['fr'] : $curOcStatus;
        $oldPlanTo     = is_array($decoded) && !empty($decoded['to']) ? (int)$decoded['to'] : 0;
        $doneProd      = (is_array($decoded) && is_array($decoded['pd'] ?? null)) ? array_map('intval', $decoded['pd']) : [];
        $doneOpt       = (is_array($decoded) && is_array($decoded['od'] ?? null)) ? array_map('intval', $decoded['od']) : [];
        $sp            = (is_array($decoded) && is_array($decoded['sp'] ?? null)) ? $decoded['sp'] : [];
        $so            = (is_array($decoded) && is_array($decoded['so'] ?? null)) ? $decoded['so'] : [];
        $inf           = (is_array($decoded) && is_array($decoded['inf'] ?? null)) ? $decoded['inf'] : null;

        if (is_array($decoded) && isset($decoded['ss'])) {
            $stockSign = (int)$decoded['ss'];
        } else {
            $effTo     = $oldPlanTo > 0 ? $oldPlanTo : $targetOcStatus;
            $wasIn     = ($planFr > 0 && in_array($planFr, $stockStatusIds, true));
            $willBeIn  = ($effTo > 0 && in_array($effTo, $stockStatusIds, true));
            $stockSign = (!$wasIn && $willBeIn) ? -1 : (($wasIn && !$willBeIn) ? 1 : 0);
        }

        $targetInStock = ($targetOcStatus > 0 && in_array($targetOcStatus, $stockStatusIds, true));
        $isStalePlan   = is_array($decoded) && (
            ($oldPlanStatus !== '' && $normTxStatus !== '' && $oldPlanStatus !== $normTxStatus)
            || ($oldPlanTo > 0 && $targetOcStatus > 0 && $oldPlanTo !== $targetOcStatus)
        );
        $reconcileEffect = 'standard';
        if ($isStalePlan && $stockSign < 0 && !$targetInStock) {
            $reconcileEffect = 'restore_deducted_only';
        } elseif ($isStalePlan && $stockSign > 0 && $targetInStock) {
            $reconcileEffect = 'deduct_restored_only';
        }

        // Load ledger rows for this payment (best-effort if table exists)
        $ledgerMap = [];
        try {
            $sqlLedger = "SELECT `plan_key`, `item_type`, `item_key`, `status` FROM `" . DB_PREFIX . "tbank_stock_move` " .
                "WHERE `payment_id` = '" . $this->db->escape($paymentId) . "'";
            if ($planKey !== '') {
                $sqlLedger .= " AND `plan_key` = '" . $this->db->escape(substr($planKey, 0, 96)) . "'";
            }
            $lQ = $this->db->query($sqlLedger);
            if (is_object($lQ) && is_array($lQ->rows)) {
                foreach ($lQ->rows as $lr) {
                    $lk = (string)($lr['item_type'] ?? '') . ':' . (int)($lr['item_key'] ?? 0);
                    $ledgerMap[$lk] = strtolower(trim((string)($lr['status'] ?? '')));
                }
            }
        } catch (\Throwable $e) {
            $ledgerMap = [];
        }

        $items = [];
        $prodQ = $this->db->query(
            "SELECT op.`order_product_id`, op.`product_id`, op.`name`, op.`model`, op.`quantity` AS order_qty, " .
            "p.`quantity` AS live_qty, p.`subtract` " .
            "FROM `" . DB_PREFIX . "order_product` op " .
            "LEFT JOIN `" . DB_PREFIX . "product` p ON (p.`product_id` = op.`product_id`) " .
            "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
        );
        foreach ($prodQ->rows as $op) {
            $opId     = (int)($op['order_product_id'] ?? 0);
            $pid      = (int)($op['product_id'] ?? 0);
            $orderQty = (int)($op['order_qty'] ?? 0);
            $liveQty  = (int)($op['live_qty'] ?? 0);
            $subtract = ((int)($op['subtract'] ?? 0) === 1);
            if ($opId <= 0 || $pid <= 0 || $orderQty <= 0) {
                continue;
            }
            $delta = $stockSign * $orderQty;
            $q0    = null;
            if (isset($sp[(string)$opId]['q0'])) {
                $q0 = (int)$sp[(string)$opId]['q0'];
            } elseif ($inf !== null && ($inf['t'] ?? '') === 'p' && (int)($inf['k'] ?? 0) === $opId && isset($inf['q0'])) {
                $q0 = (int)$inf['q0'];
            }
            $lStatus  = $ledgerMap['p:' . $opId] ?? null;
            $isLocked = (!$subtract || $stockSign === 0 || $lStatus === 'applied' || in_array($opId, $doneProd, true));
            $items[] = [
                'type'          => 'p',
                'item_key'      => $opId,
                'row_id'        => $pid,
                'name'          => (string)($op['name'] ?? ('Товар #' . $pid)),
                'meta'          => (string)($op['model'] ?? ''),
                'order_qty'     => $orderQty,
                'delta'         => $delta,
                'subtract'      => $subtract,
                'q0'            => $q0,
                'q_now'         => $liveQty,
                'ledger_status' => $lStatus,
                'locked_applied'=> $isLocked,
            ];

            $optQ = $this->db->query(
                "SELECT oo.`order_option_id`, oo.`product_option_value_id`, oo.`name` AS opt_name, oo.`value` AS opt_value, " .
                "pov.`quantity` AS live_qty, pov.`subtract` " .
                "FROM `" . DB_PREFIX . "order_option` oo " .
                "LEFT JOIN `" . DB_PREFIX . "product_option_value` pov ON (pov.`product_option_value_id` = oo.`product_option_value_id`) " .
                "WHERE oo.`order_id` = '" . $orderId . "' AND oo.`order_product_id` = '" . $opId . "' " .
                "AND oo.`product_option_value_id` > 0 ORDER BY oo.`order_option_id` ASC"
            );
            foreach ($optQ->rows as $oo) {
                $ooId        = (int)($oo['order_option_id'] ?? 0);
                $povId       = (int)($oo['product_option_value_id'] ?? 0);
                $optKey      = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                $optLiveQty  = (int)($oo['live_qty'] ?? 0);
                $optSubtract = ((int)($oo['subtract'] ?? 0) === 1);
                if ($povId <= 0) {
                    continue;
                }
                $oq0 = null;
                if (isset($so[(string)$optKey]['q0'])) {
                    $oq0 = (int)$so[(string)$optKey]['q0'];
                } elseif ($inf !== null && ($inf['t'] ?? '') === 'o' && (int)($inf['k'] ?? 0) === $optKey && isset($inf['q0'])) {
                    $oq0 = (int)$inf['q0'];
                }
                $olStatus  = $ledgerMap['o:' . $optKey] ?? null;
                $oIsLocked = (!$optSubtract || $stockSign === 0 || $olStatus === 'applied' || in_array($optKey, $doneOpt, true));
                $items[] = [
                    'type'          => 'o',
                    'item_key'      => $optKey,
                    'row_id'        => $povId,
                    'name'          => (string)($op['name'] ?? ('Товар #' . $pid)) . ' — ' . (string)($oo['opt_name'] ?? 'Опция') . ': ' . (string)($oo['opt_value'] ?? ('#' . $povId)),
                    'meta'          => 'Опция #' . $optKey,
                    'order_qty'     => $orderQty,
                    'delta'         => $delta,
                    'subtract'      => $optSubtract,
                    'q0'            => $oq0,
                    'q_now'         => $optLiveQty,
                    'ledger_status' => $olStatus,
                    'locked_applied'=> $oIsLocked,
                ];
            }
        }

        $affiliateCredited = false;
        if ($affiliateId > 0 && $commission > 0) {
            try {
                $affQ = $this->db->query(
                    "SELECT `customer_transaction_id` FROM `" . DB_PREFIX . "customer_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $affiliateId . "' AND `amount` > 0 LIMIT 1"
                );
                $affiliateCredited = !empty($affQ->num_rows);
            } catch (\Throwable $e) {
                $affiliateCredited = false;
            }
        }

        $couponApplied = false;
        try {
            $cQ = $this->db->query("SELECT `coupon_history_id` FROM `" . DB_PREFIX . "coupon_history` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
            $couponApplied = !empty($cQ->num_rows);
        } catch (\Throwable $e) {
            $couponApplied = false;
        }

        $willCreditAffiliate = (
            $affiliateAuto
            && $affiliateId > 0
            && $commission > 0
            && !$affiliateCredited
            && $reconcileEffect !== 'restore_deducted_only'
            && $targetOcStatus > 0
            && (in_array($targetOcStatus, $stockStatusIds, true) || in_array($targetOcStatus, $completeStatusIds, true))
        );

        return [
            'plan_mode'             => $planMode,
            'plan_key'              => $planKey,
            'stock_sign'            => $stockSign,
            'current_oc_status_id'  => $curOcStatus,
            'target_oc_status_id'   => $targetOcStatus,
            'stale_plan_detected'   => $isStalePlan,
            'stale_plan_status'     => $oldPlanStatus,
            'current_tx_status'     => $normTxStatus,
            'reconcile_effect'      => $reconcileEffect,
            'items'                 => $items,
            'affiliate_id'          => $affiliateId,
            'commission'            => $commission,
            'affiliate_auto'        => $affiliateAuto,
            'affiliate_credited'    => $affiliateCredited,
            'will_credit_affiliate' => $willCreditAffiliate,
            'coupon_applied'        => $couponApplied,
        ];
    }

    /**
     * Applies operator-confirmed actual stock movements via TbankApi::confirmReconciledStockPlan()
     * and idempotently reconciles OpenCart coupons, vouchers, rewards, store credit, and affiliate commissions
     * (honoring config_affiliate_auto and failing closed on DB write errors without losing progress!).
     */
    public function confirmReconciledOrderSync(
        string $paymentId,
        int $orderId,
        int $targetOcStatus,
        string $comment,
        array $stockStatusIds,
        array $completeStatusIds,
        string $planKey,
        string $existingProgress,
        array $confirmedMoves,
        bool $affiliateAuto = false,
        string $currentTxStatus = ''
    ): array {
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $prevQ        = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
        $prevStatusId = (int)($prevQ->row['order_status_id'] ?? 0);

        $db      = $this->db;
        $model   = $this;
        $adapter = [
            'select'        => static function (string $sql) use ($db) {
                try {
                    $q = $db->query($sql);
                    return (is_object($q) && isset($q->rows) && is_array($q->rows)) ? $q->rows : false;
                } catch (\Throwable $e) {
                    return false;
                }
            },
            'execute'       => static function (string $sql) use ($db): bool {
                try {
                    return $db->query($sql) !== false;
                } catch (\Throwable $e) {
                    return false;
                }
            },
            'escape'        => static function (string $val) use ($db): string {
                return $db->escape($val);
            },
            'save_progress' => static function (array $plan) use ($model, $paymentId): bool {
                return $model->saveOrderSyncProgress($paymentId, $plan);
            },
        ];

        $res = TbankApi::confirmReconciledStockPlan([
            'db_prefix'              => DB_PREFIX,
            'order_id'               => $orderId,
            'payment_id'             => $paymentId,
            'plan_key'               => $planKey,
            'current_tx_status'      => $currentTxStatus,
            'current_oc_status'      => $prevStatusId,
            'target_oc_status'       => $targetOcStatus,
            'stock_status_ids'       => $stockStatusIds,
            'existing_progress_json' => $existingProgress,
            'history_comment'        => $comment,
        ], $confirmedMoves, $adapter);

        if (empty($res['ok'])) {
            return $res;
        }

        $planArr        = is_array($res['plan'] ?? null) ? $res['plan'] : [];
        $frId           = isset($res['effective_from_status_id']) ? (int)$res['effective_from_status_id'] : (isset($planArr['fr']) ? (int)$planArr['fr'] : $prevStatusId);
        $toId           = isset($res['effective_to_status_id']) ? (int)$res['effective_to_status_id'] : (!empty($planArr['to']) ? (int)$planArr['to'] : $targetOcStatus);
        $resolvedToId   = $toId > 0 ? $toId : $targetOcStatus;
        $forceUnconfirm = !empty($res['was_superseded']) && !in_array($resolvedToId, $stockStatusIds, true);

        $extras = TbankApi::reconcileOpenCartOrderExtras([
            'db_prefix'           => DB_PREFIX,
            'order_id'            => $orderId,
            'from_status_id'      => $frId,
            'to_status_id'        => $resolvedToId,
            'stock_status_ids'    => $stockStatusIds,
            'complete_status_ids' => $completeStatusIds,
            'affiliate_auto'      => $affiliateAuto,
            'force_unconfirm'     => $forceUnconfirm,
        ], $adapter);

        if (empty($extras['ok'])) {
            $this->updateTransaction($paymentId, ['reconcile_required' => 1]);
            $errList = is_array($extras['errors'] ?? null) ? implode(', ', $extras['errors']) : 'unknown';
            return [
                'ok'     => false,
                'stage'  => (string)($extras['stage'] ?? 'order_extras_failed'),
                'error'  => 'Не удалось завершить запись доп. начислений заказа (купоны/бонусы/партнёрская комиссия: ' . $errList . '). Повторите сверку после устранения сбоя БД — остатки повторно не изменятся.',
                'plan'   => $planArr,
                'extras' => $extras,
            ];
        }

        $res['extras'] = $extras;
        return $res;
    }

    public function saveOrderSyncProgress(string $paymentId, array $plan): bool
    {
        $json = json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }
        try {
            $res = $this->db->query(
                "UPDATE `" . DB_PREFIX . "tbank_transaction` SET " .
                "`order_sync_progress` = '" . $this->db->escape($json) . "', `date_modified` = NOW() " .
                "WHERE `payment_id` = '" . $this->db->escape($paymentId) . "'"
            );
            return $res !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Adds an internal order history note preserving the current order_status_id.
     */
    public function addSilentOrderHistoryNote(int $orderId, string $comment): void
    {
        if ($orderId <= 0) {
            return;
        }
        $q = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
        $statusId = (int)($q->row['order_status_id'] ?? 0);
        if ($statusId <= 0) {
            return;
        }
        $this->db->query(
            "INSERT INTO `" . DB_PREFIX . "order_history` SET " .
            "`order_id` = '" . $orderId . "', " .
            "`order_status_id` = '" . $statusId . "', " .
            "`notify` = '0', " .
            "`comment` = '" . $this->db->escape($comment) . "', " .
            "`date_added` = NOW()"
        );
    }

    /**
     * Safe idempotent, version-cached schema migration for stores upgrading from earlier versions.
     */
    public function ensureClosingReceiptColumn(): bool
    {
        if ($this->closingColChecked || $this->isDbSchemaCurrent()) {
            return true;
        }
        try {
            $colsQ = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "tbank_transaction`");
            $cols  = [];
            foreach ($colsQ->rows as $cRow) {
                $cols[(string)($cRow['Field'] ?? '')] = $cRow;
            }
            if (!isset($cols['checkout_fingerprint'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `checkout_fingerprint` CHAR(64) NOT NULL DEFAULT ''");
            }
            if (!isset($cols['checkout_expires_at'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `checkout_expires_at` BIGINT NOT NULL DEFAULT 0");
            }
            if (!isset($cols['closing_receipt_sent'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `closing_receipt_sent` TINYINT(1) NOT NULL DEFAULT 0 AFTER `error_code`");
            }
            if (!isset($cols['fiscal_receipt_json'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `fiscal_receipt_json` MEDIUMTEXT NULL");
            }
            if (!isset($cols['closing_receipt_state'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `closing_receipt_state` VARCHAR(64) NOT NULL DEFAULT ''");
            }
            foreach (['closing_receipt_ref' => "CHAR(32) NOT NULL DEFAULT ''", 'fiscal_evidence_json' => 'MEDIUMTEXT NULL', 'fiscal_documents_json' => 'MEDIUMTEXT NULL', 'pricing_json' => 'TEXT NULL'] as $name => $definition) {
                if (!isset($cols[$name])) {
                    $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `" . $name . "` " . $definition);
                }
            }
            if (!isset($cols['confirmed_items_json'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `confirmed_items_json` MEDIUMTEXT NULL AFTER `closing_receipt_sent`");
            }
            foreach (['sale_refund_receipt', 'closing_refund_receipt'] as $column) {
                if (!isset($cols[$column])) {
                    $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `" . $column . "` MEDIUMTEXT NULL");
                }
            }
            if (!isset($cols['refund_balance_json'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `refund_balance_json` MEDIUMTEXT NULL");
            }
            if (!isset($cols['marking_data'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `marking_data` MEDIUMTEXT NULL AFTER `confirmed_items_json`");
            }
            if (!isset($cols['refunded_marking_data'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `refunded_marking_data` MEDIUMTEXT NULL AFTER `marking_data`");
            }
            if (!isset($cols['fee_amount'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `fee_amount` BIGINT(20) NOT NULL DEFAULT 0 AFTER `amount`");
            }
            if (!isset($cols['amount_mode'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `amount_mode` VARCHAR(24) NOT NULL DEFAULT 'full' AFTER `fee_amount`");
            }
            if (!isset($cols['admin_refunded_pending'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `admin_refunded_pending` BIGINT(20) NOT NULL DEFAULT 0 AFTER `refunded_amount`");
            }
            $addedOrderSyncCols = false;
            if (!isset($cols['order_sync_status'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_status` VARCHAR(32) NOT NULL DEFAULT '' AFTER `status`");
                $addedOrderSyncCols = true;
            }
            if (!isset($cols['order_sync_confirmed'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_confirmed` BIGINT(20) NOT NULL DEFAULT 0 AFTER `order_sync_status`");
            }
            if (!isset($cols['order_sync_refunded'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_refunded` BIGINT(20) NOT NULL DEFAULT 0 AFTER `order_sync_confirmed`");
            }
            $addedReconcileCol = false;
            if (!isset($cols['reconcile_required'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `reconcile_required` TINYINT(1) NOT NULL DEFAULT 0 AFTER `order_sync_refunded`");
                $addedReconcileCol = true;
            }
            if (!isset($cols['order_sync_progress'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_progress` TEXT NULL AFTER `reconcile_required`");
            }
            $addedBackoffCols = false;
            if (!isset($cols['reconcile_attempts'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `reconcile_attempts` INT(11) NOT NULL DEFAULT 0 AFTER `order_sync_progress`");
                $addedBackoffCols = true;
            }
            if (!isset($cols['next_reconcile_at'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `next_reconcile_at` DATETIME NULL DEFAULT NULL AFTER `reconcile_attempts`");
                $addedBackoffCols = true;
            }
            // Always run version-driven order-sync checkpoint audit on schema upgrade (even if columns already existed
            // from v3.11.11/v3.11.12) so any erroneously closed orders are reopened for Cron reconciliation.
            $this->ensureStockMoveTable();
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
            TbankApi::migrateHoldAccounting([$this->db, 'query'], $this->db->escape(DB_PREFIX), $cols);
            $this->backfillOrderSyncCheckpoints($addedOrderSyncCols);

            $txIdxQ = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "tbank_transaction`");
            $txIdx  = [];
            foreach ($txIdxQ->rows as $iRow) {
                $txIdx[(string)($iRow['Key_name'] ?? '')] = true;
            }
            if (!isset($txIdx['idx_tbank_tx_term_status_date'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD KEY `idx_tbank_tx_term_status_date` (`terminal_key`, `status`, `date_added`)");
            }
            if (!isset($txIdx['idx_tbank_tx_order_status_id'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD KEY `idx_tbank_tx_order_status_id` (`order_id`, `status`, `transaction_id`)");
            }

            $logIdxQ = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "tbank_log`");
            $logIdx  = [];
            foreach ($logIdxQ->rows as $lRow) {
                $logIdx[(string)($lRow['Key_name'] ?? '')] = true;
            }
            if (!isset($logIdx['idx_tbank_log_order_method'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_log` ADD KEY `idx_tbank_log_order_method` (`order_id`, `method`, `log_id`)");
            }
            if (!isset($logIdx['idx_date_added']) && !isset($logIdx['idx_tbank_log_date'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_log` ADD KEY `idx_date_added` (`date_added`)");
            }

            $this->ensureSavedCardsTable();

            require_once DIR_SYSTEM . 'library/tbank/TbankOperations.php';
            \TbankOperations::install($this->db);
            $this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'payment_tbank_meta' AND `key` = 'payment_tbank_db_version'");
            $this->db->query(
                "INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'payment_tbank_meta', " .
                "`key` = 'payment_tbank_db_version', `value` = '" . $this->db->escape(self::DB_SCHEMA_VERSION) . "', `serialized` = '0'"
            );
            $this->config->set('payment_tbank_db_version', self::DB_SCHEMA_VERSION);
            $this->closingColChecked = true;
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function acquireAdvisoryLock(string $name, int $timeoutSec = 5): bool
    {
        try {
            $q = $this->db->query("SELECT GET_LOCK('" . $this->db->escape(substr($name, 0, 60)) . "', " . max(1, min(30, $timeoutSec)) . ") AS lck");
            return !empty($q->row) && (int)($q->row['lck'] ?? 0) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function releaseAdvisoryLock(string $name): void
    {
        try {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape(substr($name, 0, 60)) . "')");
        } catch (\Throwable $e) {
            // Ignore lock release failures
        }
    }

    public function uninstall(): void
    {
        // Preserve financial transaction history & order statuses; clear only debug log table and OpenCart event registrations.
        $this->db->query("DROP TABLE IF EXISTS `" . DB_PREFIX . "tbank_log`");
        $this->deleteEvents();
    }

    private function buildTransactionsWhere(array $filter): string
    {
        $where = " WHERE 1=1";

        if (!empty($filter['filter_order_id'])) {
            $where .= " AND t.`order_id` = '" . (int)$filter['filter_order_id'] . "'";
        }

        if (!empty($filter['filter_status'])) {
            $where .= " AND t.`status` = '" . $this->db->escape((string)$filter['filter_status']) . "'";
        }

        if (isset($filter['filter_store_id']) && $filter['filter_store_id'] !== null && $filter['filter_store_id'] !== '') {
            $where .= " AND COALESCE(o.`store_id`, 0) = '" . (int)$filter['filter_store_id'] . "'";
        } elseif (!empty($filter['filter_terminal_key'])) {
            $where .= " AND t.`terminal_key` = '" . $this->db->escape((string)$filter['filter_terminal_key']) . "'";
        }

        $bucket = (string)($filter['filter_bucket'] ?? 'all');
        if ($bucket === 'hold') {
            $where .= " AND t.`status` IN ('AUTHORIZED', 'PARTIAL_REVERSED')";
        } elseif ($bucket === 'need_closing' || $bucket === 'external_fiscal') {
            $partialAdvance = "t.`fiscal_receipt_json` REGEXP '\"partial_prepayment\"[[:space:]]*:[[:space:]]*true'";
            $where .= " AND t.`closing_receipt_sent` = 0 AND t.`fiscal_receipt_json` <> ''";
            if ($bucket === 'need_closing') {
                if (array_key_exists('can_send_closing', $filter) && empty($filter['can_send_closing'])) {
                    return $where . " AND 1=0";
                }
                $where .= " AND t.`status` = 'CONFIRMED' AND t.`refunded_amount` = 0"
                    . " AND t.`reconcile_required` = 0 AND t.`admin_refunded_pending` = 0 AND t.`capture_receipt_review` = 0"
                    . " AND t.`amount_mode` <> 'unverified_webhook' AND COALESCE(t.`order_sync_progress`, '') = ''"
                    . " AND t.`closing_receipt_state` = '' AND NOT (" . $partialAdvance . ")";
            } else {
                $where .= " AND t.`closing_receipt_state` = '' AND ((t.`status` = 'CONFIRMED' AND (" . $partialAdvance . "))"
                    . " OR (t.`status` = 'PARTIAL_REFUNDED' AND t.`refunded_amount` > 0 AND t.`confirmed_amount` > t.`refunded_amount`))";
            }
        } elseif ($bucket === 'fiscal_review') {
            $where .= " AND (t.`closing_receipt_state` IN ('accepted','accepted_review','cashbox_missing','manual_retry') OR t.`closing_receipt_state` LIKE 'review:%')";
        } elseif ($bucket === 'reconcile') {
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
            $settled = implode("','", TbankApi::RESOLVED_CHARGE_STATUSES);
            $where .= " AND (t.`reconcile_required` = '1' OR (t.`order_sync_progress` IS NOT NULL AND t.`order_sync_progress` <> '')"
                . " OR t.`closing_receipt_state` = 'accepted_review' OR t.`closing_receipt_state` LIKE 'review:%'"
                . " OR (t.`payment_channel` = 'saved_card' AND t.`status` NOT IN ('" . $settled . "')))";
        } elseif ($bucket === 'errors') {
            $where .= " AND t.`status` IN ('REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED', 'REVERSED', 'REFUNDED')";
        }

        $qRaw = ltrim(trim((string)($filter['filter_q'] ?? '')), '#');
        if ($qRaw !== '') {
            $qEsc = addcslashes($qRaw, '%_\\');
            $like = $this->db->escape('%' . $qEsc . '%');
            $orParts = [
                "t.`payment_id` LIKE '" . $like . "'",
                "t.`pan` LIKE '" . $like . "'",
                "t.`status` LIKE '" . $like . "'",
                "t.`tbank_order_id` LIKE '" . $like . "'",
            ];
            if (ctype_digit($qRaw)) {
                $orParts[] = "t.`order_id` = '" . (int)$qRaw . "'";
            }
            $where .= " AND (" . implode(' OR ', $orParts) . ")";
        }

        return $where;
    }

    public function getTransactionsTotal(array $filter = []): int
    {
        $sql = "SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "tbank_transaction` t "
            . "LEFT JOIN `" . DB_PREFIX . "order` o ON (o.`order_id` = t.`order_id`)"
            . $this->buildTransactionsWhere($filter);
        $q   = $this->db->query($sql);
        return (int)($q->row['total'] ?? 0);
    }

    public function getTransactions(array $filter = []): array
    {
        $sql = "SELECT t.*, COALESCE(o.`store_id`, 0) AS `order_store_id`, o.`order_status_id` AS `current_order_status_id` "
            . "FROM `" . DB_PREFIX . "tbank_transaction` t "
            . "LEFT JOIN `" . DB_PREFIX . "order` o ON (o.`order_id` = t.`order_id`)"
            . $this->buildTransactionsWhere($filter)
            . " ORDER BY t.`transaction_id` DESC";

        $start = max(0, (int)($filter['start'] ?? 0));
        $limit = max(1, min(200, (int)($filter['limit'] ?? 25)));
        $sql .= " LIMIT " . $start . ", " . $limit;

        $query = $this->db->query($sql);
        return $query->rows;
    }

    /** Statuses already reached by orders on the current admin page. */
    public function getReachedOrderStatuses(array $orderIds): array
    {
        $ids = array_unique(array_map('intval', $orderIds));
        if (!$ids) {
            return [];
        }
        $rows = $this->db->query("SELECT DISTINCT order_id, order_status_id FROM `" . DB_PREFIX . "order_history`"
            . " WHERE order_id IN (" . implode(',', $ids) . ")")->rows;
        $reached = [];
        foreach ($rows as $row) {
            $reached[(int)$row['order_id']][(int)$row['order_status_id']] = true;
        }
        return $reached;
    }

    public function getTransactionsByOrderId(int $orderId): array
    {
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_transaction` WHERE `order_id` = '" . $orderId . "' ORDER BY `transaction_id` DESC"
        );
        return $query->rows;
    }

    public function getTransactionByPaymentId(string $paymentId): ?array
    {
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_transaction` WHERE `payment_id` = '" . $this->db->escape($paymentId) . "' LIMIT 1"
        );
        return $query->num_rows ? $query->row : null;
    }

    public function updateTransaction(string $paymentId, array $fields): void
    {
        $sets = [];
        $allowed = ['status', 'order_sync_status', 'order_sync_confirmed', 'order_sync_refunded', 'reconcile_required', 'order_sync_progress', 'reconcile_attempts', 'next_reconcile_at', 'confirmed_amount', 'refunded_amount', 'released_amount', 'capture_receipt_review', 'admin_refunded_pending', 'pan', 'card_id', 'rebill_id', 'error_code', 'closing_receipt_sent', 'confirmed_items_json', 'refund_balance_json', 'sale_refund_receipt', 'fiscal_receipt_json', 'marking_data', 'refunded_marking_data'];

        foreach ($allowed as $col) {
            if (array_key_exists($col, $fields)) {
                if (in_array($col, ['confirmed_amount', 'refunded_amount', 'released_amount', 'capture_receipt_review', 'admin_refunded_pending', 'closing_receipt_sent', 'order_sync_confirmed', 'order_sync_refunded', 'reconcile_required', 'reconcile_attempts'], true)) {
                    $sets[] = "`" . $col . "` = '" . (int)$fields[$col] . "'";
                } elseif (in_array($col, ['fiscal_receipt_json', 'refund_balance_json', 'sale_refund_receipt'], true) && $fields[$col] === null) {
                    $sets[] = "`" . $col . "` = NULL";
                } elseif ($col === 'next_reconcile_at' && ($fields[$col] === null || $fields[$col] === '')) {
                    $sets[] = "`next_reconcile_at` = NULL";
                } else {
                    $sets[] = "`" . $col . "` = '" . $this->db->escape((string)$fields[$col]) . "'";
                }
            }
        }

        if (empty($sets)) {
            return;
        }

        $sets[] = "`date_modified` = NOW()";

        $this->db->query(
            "UPDATE `" . DB_PREFIX . "tbank_transaction` SET " . implode(', ', $sets) .
            " WHERE `payment_id` = '" . $this->db->escape($paymentId) . "'"
        );
    }

    public function markOrderSyncCompleted(string $paymentId, string $status, int $confirmedKop, int $refundedKop): void
    {
        $this->updateTransaction($paymentId, [
            'order_sync_status'    => strtoupper(trim($status)),
            'order_sync_confirmed' => max(0, $confirmedKop),
            'order_sync_refunded'  => max(0, $refundedKop),
            'reconcile_required'   => 0,
            'order_sync_progress'  => '',
            'reconcile_attempts'   => 0,
            'next_reconcile_at'    => null,
        ]);
    }

    public function hasOrderHistoryWithMarker(int $orderId, string $paymentId, string $marker): bool
    {
        if ($orderId <= 0 || $paymentId === '') {
            return false;
        }
        $q = $this->db->query(
            "SELECT `order_history_id` FROM `" . DB_PREFIX . "order_history` " .
            "WHERE `order_id` = '" . $orderId . "' " .
            "AND `comment` LIKE '%" . $this->db->escape($paymentId) . "%' " .
            "AND `comment` LIKE '%" . $this->db->escape($marker) . "%' LIMIT 1"
        );
        return !empty($q->num_rows);
    }

    private function backfillOrderSyncCheckpoints(bool $isInitialOrderSyncMigration): void
    {
        try {
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
            $storeSettings = [];
            $stQ = $this->db->query(
                "SELECT `store_id`, `key`, `value`, `serialized` FROM `" . DB_PREFIX . "setting` " .
                "WHERE `code` IN ('payment_tbank', 'config') AND `key` IN (" .
                "'payment_tbank_order_status_authorized', 'payment_tbank_order_status_confirmed', " .
                "'payment_tbank_order_status_partial_refund', 'payment_tbank_order_status_refunded', " .
                "'payment_tbank_order_status_rejected', 'config_complete_status')"
            );
            foreach ($stQ->rows as $sr) {
                $sid = (int)$sr['store_id'];
                $val = !empty($sr['serialized']) ? json_decode((string)$sr['value'], true) : $sr['value'];
                $storeSettings[$sid][(string)$sr['key']] = $val;
            }
            $defaultStatusMap = [
                'payment_tbank_order_status_authorized'     => 2,
                'payment_tbank_order_status_confirmed'      => 15,
                'payment_tbank_order_status_partial_refund' => 11,
                'payment_tbank_order_status_refunded'       => 11,
                'payment_tbank_order_status_rejected'       => 10,
            ];
            $getStoreVal = static function (int $sid, string $key, $default) use ($storeSettings) {
                if (isset($storeSettings[$sid]) && array_key_exists($key, $storeSettings[$sid])) {
                    return $storeSettings[$sid][$key];
                }
                if (isset($storeSettings[0]) && array_key_exists($key, $storeSettings[0])) {
                    return $storeSettings[0][$key];
                }
                return $default;
            };

            $txQ = $this->db->query(
                "SELECT t.`payment_id`, t.`order_id`, t.`status`, t.`confirmed_amount`, t.`refunded_amount`, t.`released_amount`, t.`order_sync_status`, " .
                "o.`store_id`, o.`order_status_id` " .
                "FROM `" . DB_PREFIX . "tbank_transaction` t " .
                "INNER JOIN `" . DB_PREFIX . "order` o ON (o.`order_id` = t.`order_id`) " .
                "WHERE t.`status` IN ('AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED', 'REFUNDED', 'REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED')"
            );

            foreach ($txQ->rows as $row) {
                $pid      = (string)$row['payment_id'];
                $oid      = (int)$row['order_id'];
                $sid      = (int)$row['store_id'];
                $st       = strtoupper((string)$row['status']);
                $ocStatus = (int)$row['order_status_id'];
                $curSync  = strtoupper((string)($row['order_sync_status'] ?? ''));

                $mergedSettings = array_merge($defaultStatusMap, $storeSettings[0] ?? [], $storeSettings[$sid] ?? []);
                $expectedOc     = TbankApi::resolveOrderStatusIdForBankStatus($st, $mergedSettings);

                $completeRaw = $getStoreVal($sid, 'config_complete_status', [5]);
                $completeIds = is_array($completeRaw) ? array_map('intval', $completeRaw) : [5];

                $histStatusFilter = "`comment` LIKE '%" . $this->db->escape($st) . "%'";
                if (in_array($st, ['PARTIAL_REFUNDED', 'REFUNDED'], true)) {
                    $histStatusFilter = "(" . $histStatusFilter . " OR `comment` LIKE '%Возврат%')";
                } elseif (in_array($st, ['PARTIAL_REVERSED', 'REVERSED'], true)) {
                    $histStatusFilter = "(" . $histStatusFilter . " OR `comment` LIKE '%Отмена холда%' OR `comment` LIKE '%Возврат%')";
                }
                $histQ = $this->db->query(
                    "SELECT `order_history_id` FROM `" . DB_PREFIX . "order_history` " .
                    "WHERE `order_id` = '" . $oid . "' AND `comment` LIKE '%" . $this->db->escape($pid) . "%' " .
                    "AND " . $histStatusFilter . " LIMIT 1"
                );
                $hasHistoryForPayment = !empty($histQ->num_rows);

                $isOrderConsistent = false;
                if ($expectedOc > 0 && $ocStatus === $expectedOc) {
                    $isOrderConsistent = true;
                } elseif ($hasHistoryForPayment && $ocStatus > 0) {
                    $isOrderConsistent = true;
                } elseif (in_array($st, ['AUTHORIZED', 'CONFIRMED'], true) && $ocStatus > 0 && in_array($ocStatus, $completeIds, true)) {
                    $isOrderConsistent = true;
                } elseif (in_array($st, ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'], true) && $this->hasPaidTransaction($oid, $pid)) {
                    $isOrderConsistent = true;
                }

                if ($isOrderConsistent) {
                    if ($curSync !== $st) {
                        $this->db->query(
                            "UPDATE `" . DB_PREFIX . "tbank_transaction` SET " .
                            "`order_sync_status` = '" . $this->db->escape($st) . "', " .
                            "`order_sync_confirmed` = '" . (int)$row['confirmed_amount'] . "', " .
                            "`order_sync_refunded` = '" . TbankApi::cancelledAmount($row, $row['status']) . "' " .
                            "WHERE `payment_id` = '" . $this->db->escape($pid) . "'"
                        );
                    }
                } elseif (!$isInitialOrderSyncMigration && $curSync === $st) {
                    $this->db->query(
                        "UPDATE `" . DB_PREFIX . "tbank_transaction` SET " .
                        "`order_sync_status` = '', `order_sync_confirmed` = '0', `order_sync_refunded` = '0', " .
                        "`next_reconcile_at` = NULL " .
                        "WHERE `payment_id` = '" . $this->db->escape($pid) . "'"
                    );
                }
            }
        } catch (\Throwable $e) {
            // Never break migration on restricted DB permissions
        }
    }

    public function addLog(string $level, string $method, array $context, ?int $orderId = null, ?string $paymentId = null): void
    {
        $maskSensitive = $this->config->has('payment_tbank_mask_sensitive')
            ? (bool)$this->config->get('payment_tbank_mask_sensitive')
            : true;
        $safeContext = $this->maskLogValue($context, $maskSensitive);
        $json = json_encode($safeContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->db->query(
            "INSERT INTO `" . DB_PREFIX . "tbank_log` SET " .
            "`level` = '" . $this->db->escape($level) . "', " .
            "`method` = '" . $this->db->escape($method) . "', " .
            "`order_id` = " . ($orderId ? (int)$orderId : 'NULL') . ", " .
            "`payment_id` = " . ($paymentId ? "'" . $this->db->escape($paymentId) . "'" : 'NULL') . ", " .
            "`payload` = '" . $this->db->escape((string)$json) . "', " .
            "`date_added` = NOW()"
        );

        if (mt_rand(1, 50) === 1) {
            $this->pruneOldLogs(30, 2500);
        }
    }

    public function pruneOldLogs(int $days = 30, int $maxRows = 2500): void
    {
        try {
            $days = max(7, min(365, $days));
            $this->db->query(
                "DELETE FROM `" . DB_PREFIX . "tbank_log` " .
                "WHERE `method` <> 'PayLinkEmail:Sent' AND `date_added` < DATE_SUB(NOW(), INTERVAL " . $days . " DAY)"
            );
            $cntQ = $this->db->query("SELECT COUNT(*) AS cnt FROM `" . DB_PREFIX . "tbank_log` WHERE `method` <> 'PayLinkEmail:Sent'");
            $cnt  = (int)($cntQ->row['cnt'] ?? 0);
            if ($cnt > $maxRows) {
                $cutQ = $this->db->query(
                    "SELECT `log_id` FROM `" . DB_PREFIX . "tbank_log` WHERE `method` <> 'PayLinkEmail:Sent' " .
                    "ORDER BY `log_id` DESC LIMIT " . $maxRows . ", 1"
                );
                if (!empty($cutQ->row['log_id'])) {
                    $this->db->query(
                        "DELETE FROM `" . DB_PREFIX . "tbank_log` WHERE `method` <> 'PayLinkEmail:Sent' AND `log_id` <= '" . (int)$cutQ->row['log_id'] . "'"
                    );
                }
            }
        } catch (\Throwable $e) {
            // Non-blocking log maintenance
        }
    }

    /**
     * Strict allowlist log sanitizer: delegates to TbankApi::sanitizeLogContext
     * so Email, Phone, DATA, Receipt PII, tokens, secrets, PAN, and Card/Rebill IDs never leak into oc_tbank_log.
     *
     * @param mixed $value
     * @param bool  $maskSensitive
     * @return mixed
     */
    private function maskLogValue($value, bool $maskSensitive = true)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!class_exists('TbankApi', false)) {
            $apiFile = DIR_SYSTEM . 'library/tbank/TbankApi.php';
            if (is_file($apiFile)) {
                require_once $apiFile;
            }
        }
        if (class_exists('TbankApi', false) && method_exists('TbankApi', 'sanitizeLogContext')) {
            return TbankApi::sanitizeLogContext($value, $maskSensitive);
        }
        $allowed = [
            'order_id', 'orderid', 'payment_id', 'paymentid', 'status', 'bank_status', 'current_status',
            'incoming_status', 'reconciled_to', 'amount', 'bank_amount', 'expected_amount', 'refunded_amount',
            'error_code', 'errorcode', 'success', 'http_code', 'reason', 'stage', 'source', 'sent', 'store_id',
        ];
        $out = [];
        foreach ($value as $k => $v) {
            $lk = is_string($k) ? strtolower($k) : '';
            if ($lk !== '' && in_array($lk, $allowed, true) && is_scalar($v)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    public function getLogs(int $limit = 60): array
    {
        $limit = max(1, min(300, $limit));
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_log` ORDER BY `log_id` DESC LIMIT " . $limit
        );
        return $query->rows;
    }

    public function getLastPayLinkEmailLog(int $orderId): ?array
    {
        $query = $this->db->query(
            "SELECT `payload`, `date_added` FROM `" . DB_PREFIX . "tbank_log` " .
            "WHERE `order_id` = '" . $orderId . "' AND `method` = 'PayLinkEmail:Sent' " .
            "ORDER BY `log_id` DESC LIMIT 1"
        );
        if (empty($query->row)) {
            return null;
        }
        $payload = json_decode((string)($query->row['payload'] ?? ''), true);
        return [
            'email'      => is_array($payload) ? (string)($payload['email'] ?? '') : '',
            'source'     => is_array($payload) ? (string)($payload['source'] ?? '') : '',
            'date_added' => (string)($query->row['date_added'] ?? ''),
        ];
    }

    public function getOrderProductsWithTaxClass(int $orderId): array
    {
        $query = $this->db->query(
            "SELECT op.*, COALESCE(p.`tax_class_id`, 0) AS `tax_class_id` " .
            "FROM `" . DB_PREFIX . "order_product` op " .
            "LEFT JOIN `" . DB_PREFIX . "product` p ON (p.`product_id` = op.`product_id`) " .
            "WHERE op.`order_id` = '" . $orderId . "' " .
            "ORDER BY op.`order_product_id` ASC"
        );
        $rows = $query->rows;
        if (empty($rows)) {
            return [];
        }

        // Batch-load all selected product options for the order in a single query (no N+1)
        $optQuery = $this->db->query(
            "SELECT `order_product_id`, `name`, `value`, `type` " .
            "FROM `" . DB_PREFIX . "order_option` " .
            "WHERE `order_id` = '" . $orderId . "' " .
            "ORDER BY `order_option_id` ASC"
        );
        $optionsByOrderProduct = [];
        foreach ($optQuery->rows as $optRow) {
            $opId = (int)($optRow['order_product_id'] ?? 0);
            if ($opId > 0) {
                $optionsByOrderProduct[$opId][] = $optRow;
            }
        }

        foreach ($rows as &$row) {
            $opId = (int)($row['order_product_id'] ?? 0);
            $row['options'] = $optionsByOrderProduct[$opId] ?? [];
        }
        unset($row);

        return $rows;
    }

    public function getOrderVouchers(int $orderId): array
    {
        if ($orderId <= 0) {
            return [];
        }
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "order_voucher` WHERE `order_id` = '" . $orderId . "' ORDER BY `order_voucher_id` ASC"
        );
        return $query->rows;
    }

    public function clearLogs(): void
    {
        // Preserve PayLinkEmail:Sent audit records so auto-email deduplication is never reset when clearing debug logs
        $this->db->query("DELETE FROM `" . DB_PREFIX . "tbank_log` WHERE `method` <> 'PayLinkEmail:Sent'");
    }
}
