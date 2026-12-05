<?php
/**
 * Storefront Model for T-Bank Acquiring API v2 (OpenCart 3.0.x)
 */

class ModelExtensionPaymentTbank extends Model
{
    /** @var string Current DB schema migration version */
    private const DB_SCHEMA_VERSION = '3.12.9';
    /** @var bool */
    private $closingColChecked = false;
    /** @var bool */
    private $savedCardsChecked = false;

    private function isDbSchemaCurrent(): bool
    {
        if ((string)$this->config->get('payment_tbank_db_version') === self::DB_SCHEMA_VERSION) {
            return true;
        }
        try {
            // Multi-store secondary storefronts do not load store_id=0 meta keys automatically into $this->config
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

    public function ensureClosingReceiptColumn(): bool
    {
        if ($this->closingColChecked || $this->isDbSchemaCurrent()) {
            return true;
        }
        try {
            $colsQ = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "tbank_transaction`");
            $existingCols = [];
            foreach ($colsQ->rows as $colRow) {
                if (!empty($colRow['Field'])) {
                    $existingCols[(string)$colRow['Field']] = $colRow;
                }
            }
            if (!isset($existingCols['checkout_fingerprint'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `checkout_fingerprint` CHAR(64) NOT NULL DEFAULT ''");
            }
            if (!isset($existingCols['checkout_expires_at'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `checkout_expires_at` BIGINT NOT NULL DEFAULT 0");
            }
            if (!isset($existingCols['closing_receipt_sent'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `closing_receipt_sent` TINYINT(1) NOT NULL DEFAULT 0 AFTER `error_code`");
            }
            if (!isset($existingCols['fiscal_receipt_json'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `fiscal_receipt_json` MEDIUMTEXT NULL");
            }
            if (!isset($existingCols['closing_receipt_state'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `closing_receipt_state` VARCHAR(64) NOT NULL DEFAULT ''");
            }
            if (!isset($existingCols['confirmed_items_json'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `confirmed_items_json` MEDIUMTEXT NULL AFTER `closing_receipt_sent`");
            }
            foreach (['sale_refund_receipt', 'closing_refund_receipt'] as $column) {
                if (!isset($existingCols[$column])) {
                    $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `" . $column . "` MEDIUMTEXT NULL");
                }
            }
            if (!isset($existingCols['refund_balance_json'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `refund_balance_json` MEDIUMTEXT NULL");
            }
            if (!isset($existingCols['marking_data'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `marking_data` MEDIUMTEXT NULL AFTER `confirmed_items_json`");
            }
            if (!isset($existingCols['refunded_marking_data'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `refunded_marking_data` MEDIUMTEXT NULL AFTER `marking_data`");
            }
            if (!isset($existingCols['fee_amount'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `fee_amount` BIGINT(20) NOT NULL DEFAULT 0 AFTER `amount`");
            }
            if (!isset($existingCols['amount_mode'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `amount_mode` VARCHAR(24) NOT NULL DEFAULT 'full' AFTER `fee_amount`");
            }
            if (!isset($existingCols['admin_refunded_pending'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `admin_refunded_pending` BIGINT(20) NOT NULL DEFAULT 0 AFTER `refunded_amount`");
            }
            $addedOrderSyncCols = false;
            if (!isset($existingCols['order_sync_status'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_status` VARCHAR(32) NOT NULL DEFAULT '' AFTER `status`");
                $addedOrderSyncCols = true;
            }
            if (!isset($existingCols['order_sync_confirmed'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_confirmed` BIGINT(20) NOT NULL DEFAULT 0 AFTER `order_sync_status`");
            }
            if (!isset($existingCols['order_sync_refunded'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_refunded` BIGINT(20) NOT NULL DEFAULT 0 AFTER `order_sync_confirmed`");
            }
            $addedReconcileCol = false;
            if (!isset($existingCols['reconcile_required'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `reconcile_required` TINYINT(1) NOT NULL DEFAULT 0 AFTER `order_sync_refunded`");
                $addedReconcileCol = true;
            }
            if (!isset($existingCols['order_sync_progress'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `order_sync_progress` TEXT NULL AFTER `reconcile_required`");
            }
            $addedBackoffCols = false;
            if (!isset($existingCols['reconcile_attempts'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `reconcile_attempts` INT(11) NOT NULL DEFAULT 0 AFTER `order_sync_progress`");
                $addedBackoffCols = true;
            }
            if (!isset($existingCols['next_reconcile_at'])) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_transaction` ADD COLUMN `next_reconcile_at` DATETIME NULL DEFAULT NULL AFTER `reconcile_attempts`");
                $addedBackoffCols = true;
            }
            // Always run version-driven order-sync checkpoint audit on schema upgrade (even if columns already existed
            // from v3.11.11/v3.11.12) so any erroneously closed orders are reopened for Cron reconciliation.
            $this->ensureStockMoveTable();
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
            TbankApi::migrateHoldAccounting([$this->db, 'query'], $this->db->escape(DB_PREFIX), $existingCols);
            $this->backfillOrderSyncCheckpoints($addedOrderSyncCols);

            // Ensure composite indexes for Cron, order lookup, and log queries (avoid duplicating idx_date_added)
            $this->ensureIndex('tbank_transaction', 'idx_tbank_tx_term_status_date', "(`terminal_key`, `status`, `date_added`)");
            $this->ensureIndex('tbank_transaction', 'idx_tbank_tx_order_status_id', "(`order_id`, `status`, `transaction_id`)");
            $this->ensureIndex('tbank_log', 'idx_tbank_log_order_method', "(`order_id`, `method`)");
            $dateIdxQ = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "tbank_log` WHERE Key_name IN ('idx_date_added', 'idx_tbank_log_date')");
            if (empty($dateIdxQ->num_rows)) {
                $this->ensureIndex('tbank_log', 'idx_date_added', "(`date_added`)");
            }

            $this->ensureSavedCardsTable();
            $this->persistDbSchemaVersion();
            $this->closingColChecked = true;
            return true;
        } catch (\Throwable $e) {
            return false;
        }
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

    private function ensureIndex(string $tableSuffix, string $indexName, string $columnsSql, bool $unique = false): void
    {
        try {
            $idxQ = $this->db->query(
                "SHOW INDEX FROM `" . DB_PREFIX . $tableSuffix . "` WHERE Key_name = '" . $this->db->escape($indexName) . "'"
            );
            if (empty($idxQ->num_rows)) {
                $prefix = $unique ? 'ADD UNIQUE KEY' : 'ADD KEY';
                $this->db->query(
                    "ALTER TABLE `" . DB_PREFIX . $tableSuffix . "` " . $prefix . " `" . $indexName . "` " . $columnsSql
                );
            }
        } catch (\Throwable $e) {
            // Ignore index creation failure on restricted DB users
        }
    }

    private function persistDbSchemaVersion(): void
    {
        $ver = self::DB_SCHEMA_VERSION;
        $q = $this->db->query(
            "SELECT `setting_id` FROM `" . DB_PREFIX . "setting` " .
            "WHERE `store_id` = '0' AND `code` = 'payment_tbank_meta' AND `key` = 'payment_tbank_db_version' LIMIT 1"
        );
        if (!empty($q->num_rows)) {
            $this->db->query(
                "UPDATE `" . DB_PREFIX . "setting` SET `value` = '" . $this->db->escape($ver) . "', `serialized` = '0' " .
                "WHERE `setting_id` = '" . (int)$q->row['setting_id'] . "'"
            );
        } else {
            $this->db->query(
                "INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'payment_tbank_meta', " .
                "`key` = 'payment_tbank_db_version', `value` = '" . $this->db->escape($ver) . "', `serialized` = '0'"
            );
        }
        $this->config->set('payment_tbank_db_version', $ver);
    }

    public function ensureSavedCardsTable(): void
    {
        if ($this->savedCardsChecked) {
            return;
        }
        $this->savedCardsChecked = true;
        if ($this->isDbSchemaCurrent()) {
            return;
        }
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

            // Upgrade legacy v3.11.3 table lacking terminal_key isolation
            $colCheck = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "tbank_card` LIKE 'terminal_key'");
            if (empty($colCheck->num_rows)) {
                $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_card` ADD COLUMN `terminal_key` VARCHAR(64) NOT NULL DEFAULT '' AFTER `customer_id`");
                $curTerm = trim((string)$this->config->get('payment_tbank_terminal_key'));
                if ($curTerm !== '') {
                    $this->db->query(
                        "UPDATE `" . DB_PREFIX . "tbank_card` SET `terminal_key` = '" . $this->db->escape(substr($curTerm, 0, 64)) . "' WHERE `terminal_key` = ''"
                    );
                }
                // Drop old non-terminal unique key if present before adding terminal-scoped unique key
                try {
                    $oldIdx = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "tbank_card` WHERE Key_name = 'idx_customer_tbank_card'");
                    if (!empty($oldIdx->num_rows)) {
                        $this->db->query("ALTER TABLE `" . DB_PREFIX . "tbank_card` DROP INDEX `idx_customer_tbank_card`");
                    }
                } catch (\Throwable $ignored) {
                }
                $this->ensureIndex('tbank_card', 'uniq_customer_term_card', "(`customer_id`, `terminal_key`, `tbank_card_id`)", true);
                $this->ensureIndex('tbank_card', 'idx_customer_term', "(`customer_id`, `terminal_key`)");
            }
        } catch (\Throwable $e) {
            // Safe fallback
        }
    }

    public function getCustomerCards(int $customerId, string $terminalKey = ''): array
    {
        if ($customerId <= 0) {
            return [];
        }
        $term = trim($terminalKey !== '' ? $terminalKey : (string)$this->config->get('payment_tbank_terminal_key'));
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_card` " .
            "WHERE `customer_id` = '" . $customerId . "' AND `terminal_key` = '" . $this->db->escape(substr($term, 0, 64)) . "' AND `status` = 'A' " .
            "ORDER BY `is_default` DESC, `card_id` DESC"
        );
        return $query->rows;
    }

    public function getCustomerCard(int $cardId, int $customerId, string $terminalKey = ''): ?array
    {
        if ($cardId <= 0 || $customerId <= 0) {
            return null;
        }
        $term = trim($terminalKey !== '' ? $terminalKey : (string)$this->config->get('payment_tbank_terminal_key'));
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_card` " .
            "WHERE `card_id` = '" . $cardId . "' AND `customer_id` = '" . $customerId . "' AND `terminal_key` = '" . $this->db->escape(substr($term, 0, 64)) . "' AND `status` = 'A' LIMIT 1"
        );
        return $query->num_rows ? $query->row : null;
    }

    public function saveCustomerCard(array $data): void
    {
        $customerId  = (int)($data['customer_id'] ?? 0);
        $terminalKey = trim((string)($data['terminal_key'] ?? $this->config->get('payment_tbank_terminal_key')));
        $customerKey = trim((string)($data['customer_key'] ?? ''));
        $tbankCardId = trim((string)($data['tbank_card_id'] ?? ''));
        $rebillId    = trim((string)($data['rebill_id'] ?? ''));
        $pan         = trim((string)($data['pan'] ?? ''));
        $expDate     = trim((string)($data['exp_date'] ?? ''));

        if ($customerId <= 0 || $tbankCardId === '' || $rebillId === '' || $pan === '') {
            return;
        }
        $termEsc = $this->db->escape(substr($terminalKey, 0, 64));

        $countQ = $this->db->query(
            "SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "tbank_card` WHERE `customer_id` = '" . $customerId . "' AND `terminal_key` = '" . $termEsc . "' AND `status` = 'A'"
        );
        $isDefault = ((int)($countQ->row['total'] ?? 0) === 0) ? 1 : 0;

        // Atomic upsert prevents duplicate-key race conditions under concurrent webhook + redirect handling
        $this->db->query(
            "INSERT INTO `" . DB_PREFIX . "tbank_card` (" .
            "`customer_id`, `terminal_key`, `customer_key`, `tbank_card_id`, `rebill_id`, `pan`, `exp_date`, `status`, `is_default`, `date_added`, `date_modified`" .
            ") VALUES (" .
            "'" . $customerId . "', " .
            "'" . $termEsc . "', " .
            "'" . $this->db->escape($customerKey) . "', " .
            "'" . $this->db->escape($tbankCardId) . "', " .
            "'" . $this->db->escape($rebillId) . "', " .
            "'" . $this->db->escape($pan) . "', " .
            "'" . $this->db->escape($expDate) . "', " .
            "'A', " .
            "'" . $isDefault . "', " .
            "NOW(), NOW()" .
            ") ON DUPLICATE KEY UPDATE " .
            "`customer_key` = VALUES(`customer_key`), " .
            "`rebill_id` = VALUES(`rebill_id`), " .
            "`pan` = VALUES(`pan`), " .
            "`exp_date` = VALUES(`exp_date`), " .
            "`status` = 'A', " .
            "`date_modified` = NOW()"
        );
    }

    public function setDefaultCustomerCard(int $cardId, int $customerId, string $terminalKey = ''): void
    {
        if ($cardId <= 0 || $customerId <= 0) {
            return;
        }
        $term = trim($terminalKey !== '' ? $terminalKey : (string)$this->config->get('payment_tbank_terminal_key'));
        $termEsc = $this->db->escape(substr($term, 0, 64));
        $table = "`" . DB_PREFIX . "tbank_card`";
        $this->db->query(
            "UPDATE " . $table . " card JOIN " . $table . " chosen " .
            "ON chosen.`customer_id` = card.`customer_id` AND chosen.`terminal_key` = card.`terminal_key` " .
            "SET card.`is_default` = (card.`card_id` = chosen.`card_id`), card.`date_modified` = NOW() " .
            "WHERE card.`customer_id` = '" . $customerId . "' AND card.`terminal_key` = '" . $termEsc . "' " .
            "AND chosen.`card_id` = '" . $cardId . "' AND chosen.`status` = 'A'"
        );
    }

    public function deleteCustomerCard(int $cardId, int $customerId, string $terminalKey = ''): int
    {
        if ($cardId <= 0 || $customerId <= 0) {
            return 0;
        }
        $term    = trim($terminalKey !== '' ? $terminalKey : (string)$this->config->get('payment_tbank_terminal_key'));
        $termEsc = $this->db->escape(substr($term, 0, 64));
        $wasDefaultQ = $this->db->query(
            "SELECT `is_default` FROM `" . DB_PREFIX . "tbank_card` WHERE `card_id` = '" . $cardId . "' AND `customer_id` = '" . $customerId . "' AND `terminal_key` = '" . $termEsc . "' LIMIT 1"
        );
        $wasDefault = !empty($wasDefaultQ->row['is_default']);

        $this->db->query(
            "DELETE FROM `" . DB_PREFIX . "tbank_card` WHERE `card_id` = '" . $cardId . "' AND `customer_id` = '" . $customerId . "' AND `terminal_key` = '" . $termEsc . "'"
        );

        if ($wasDefault) {
            $nextQ = $this->db->query(
                "SELECT `card_id` FROM `" . DB_PREFIX . "tbank_card` WHERE `customer_id` = '" . $customerId . "' AND `terminal_key` = '" . $termEsc . "' AND `status` = 'A' ORDER BY `card_id` DESC LIMIT 1"
            );
            $nextId = (int)($nextQ->row['card_id'] ?? 0);
            if ($nextId > 0) {
                $this->db->query(
                    "UPDATE `" . DB_PREFIX . "tbank_card` SET `is_default` = '1', `date_modified` = NOW() WHERE `card_id` = '" . $nextId . "'"
                );
                return $nextId;
            }
        }

        return 0;
    }

    public function updateCustomerCardMeta(int $cardId, int $customerId, array $fields, string $terminalKey = ''): void
    {
        if ($cardId <= 0 || $customerId <= 0) {
            return;
        }
        $sets = [];
        if (isset($fields['pan']) && trim((string)$fields['pan']) !== '') {
            $sets[] = "`pan` = '" . $this->db->escape((string)$fields['pan']) . "'";
        }
        if (array_key_exists('exp_date', $fields)) {
            $sets[] = "`exp_date` = '" . $this->db->escape((string)$fields['exp_date']) . "'";
        }
        if (empty($sets)) {
            return;
        }
        $term = trim($terminalKey !== '' ? $terminalKey : (string)$this->config->get('payment_tbank_terminal_key'));
        $sets[] = "`date_modified` = NOW()";
        $this->db->query(
            "UPDATE `" . DB_PREFIX . "tbank_card` SET " . implode(', ', $sets) .
            " WHERE `card_id` = '" . $cardId . "' AND `customer_id` = '" . $customerId . "' AND `terminal_key` = '" . $this->db->escape(substr($term, 0, 64)) . "'"
        );
    }

    public function getMethod($address, $total): array
    {
        $this->load->language('extension/payment/tbank');

        require_once DIR_SYSTEM . 'library/tbank/TbankStoreSettings.php';
        $settings = new \TbankStoreSettings($this->db, $this->config, 'payment_tbank');
        if (!$settings->allowsNewPayment((int)$this->config->get('config_store_id'), (string)($this->request->server['HTTP_HOST'] ?? ''))) {
            return [];
        }

        // Admin-only mode: hide method at public storefront checkout while keeping Admin API & /repay links active
        $adminOnly = $this->config->has('payment_tbank_admin_only')
            ? (bool)$this->config->get('payment_tbank_admin_only')
            : false;
        if ($adminOnly && empty($this->session->data['api_id'])) {
            return [];
        }

        $minTotal = (float)$this->config->get('payment_tbank_min_total');
        $maxTotal = (float)$this->config->get('payment_tbank_max_total');

        $checkTotal = (float)$total;
        $storeCurrency = strtoupper(trim((string)($this->config->get('config_currency') ?: 'RUB')));
        $bankCurrency  = (string)($this->config->get('payment_tbank_bank_currency') ?: 'RUB');
        if ($bankCurrency !== 'store' && $storeCurrency !== 'RUB' && $storeCurrency !== 'RUR') {
            $targetCode = $this->currency->has('RUB') ? 'RUB' : ($this->currency->has('RUR') ? 'RUR' : '');
            if ($targetCode !== '') {
                $checkTotal = (float)$this->currency->convert($checkTotal, $storeCurrency, $targetCode);
            }
        }

        $status = true;
        if ($minTotal > 0 && $checkTotal < $minTotal) {
            $status = false;
        }
        if ($maxTotal > 0 && $checkTotal > $maxTotal) {
            $status = false;
        }

        // Customer groups restriction (empty = all groups allowed)
        if ($status) {
            $allowedGroups = $this->config->get('payment_tbank_customer_groups');
            if (is_array($allowedGroups) && !empty($allowedGroups)) {
                $allowedInt = array_values(array_filter(array_map('intval', $allowedGroups), static function ($id) {
                    return $id > 0;
                }));
                if (!empty($allowedInt)) {
                    $curGroupId = $this->customer->isLogged()
                        ? (int)$this->customer->getGroupId()
                        : (int)$this->config->get('config_customer_group_id');
                    if (!in_array($curGroupId, $allowedInt, true)) {
                        $status = false;
                    }
                }
            }
        }

        // Shipping method code restriction (e.g. "flat.flat, pickup")
        if ($status) {
            $shippingRulesRaw = trim((string)($this->config->has('payment_tbank_shipping_codes') ? $this->config->get('payment_tbank_shipping_codes') : ''));
            if ($shippingRulesRaw !== '') {
                $curShipCode = !empty($this->session->data['shipping_method']['code'])
                    ? strtolower(trim((string)$this->session->data['shipping_method']['code']))
                    : '';
                $patterns = preg_split('/[\r\n,;]+/', $shippingRulesRaw);
                if ($curShipCode !== '') {
                    $matched = false;
                    if (is_array($patterns)) {
                        foreach ($patterns as $pat) {
                            $p = strtolower(trim((string)$pat));
                            if ($p === '') {
                                continue;
                            }
                            if ($p === $curShipCode) {
                                $matched = true;
                                break;
                            }
                            if (strpos($p, '*') !== false) {
                                $regex = '/^' . str_replace('\\*', '.*', preg_quote($p, '/')) . '$/i';
                                if (preg_match($regex, $curShipCode)) {
                                    $matched = true;
                                    break;
                                }
                            } elseif (strpos($p, '.') === false && (strpos($curShipCode, $p . '.') === 0)) {
                                $matched = true;
                                break;
                            }
                        }
                    }
                    if (!$matched) {
                        $status = false;
                    }
                } elseif (!$this->cart->hasShipping()) {
                    $allowWildcard = false;
                    if (is_array($patterns)) {
                        foreach ($patterns as $pat) {
                            if (trim((string)$pat) === '*') {
                                $allowWildcard = true;
                                break;
                            }
                        }
                    }
                    if (!$allowWildcard) {
                        $status = false;
                    }
                }
            }
        }

        $geoZoneId = (int)$this->config->get('payment_tbank_geo_zone_id');
        if ($status && $geoZoneId > 0) {
            $query = $this->db->query(
                "SELECT * FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE geo_zone_id = '" . $geoZoneId . "' " .
                "AND country_id = '" . (int)($address['country_id'] ?? 0) . "' " .
                "AND (zone_id = '" . (int)($address['zone_id'] ?? 0) . "' OR zone_id = '0')"
            );
            if (!$query->num_rows) {
                $status = false;
            }
        }

        if (!$status) {
            return [];
        }

        $customTitle = trim((string)$this->config->get('payment_tbank_title'));

        return [
            'code'       => 'tbank',
            'title'      => $customTitle !== '' ? $customTitle : $this->language->get('text_title'),
            'terms'      => '',
            'sort_order' => (int)$this->config->get('payment_tbank_sort_order'),
        ];
    }

    /**
     * Checks whether all products (and subtract-tracked options) in the cart are sufficiently in stock
     * for immediate acquiring. Aggregates quantities across duplicate cart lines and respects subtract = 0.
     */
    public function checkCartStock(array $cartProducts): array
    {
        $shortages = [];
        if (empty($cartProducts)) {
            return $shortages;
        }

        $productRequested = [];
        $productNames     = [];
        $optionRequested  = [];
        $optionMeta       = [];

        foreach ($cartProducts as $p) {
            $pid = (int)($p['product_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $qty = max(1, (int)($p['quantity'] ?? 1));
            $productRequested[$pid] = ($productRequested[$pid] ?? 0) + $qty;
            if (!isset($productNames[$pid])) {
                $productNames[$pid] = (string)($p['name'] ?? ('Товар #' . $pid));
            }

            if (!empty($p['option']) && is_array($p['option'])) {
                foreach ($p['option'] as $opt) {
                    $povId = (int)($opt['product_option_value_id'] ?? 0);
                    if ($povId > 0) {
                        $optionRequested[$povId] = ($optionRequested[$povId] ?? 0) + $qty;
                        if (!isset($optionMeta[$povId])) {
                            $optName = trim((string)($opt['name'] ?? ''));
                            $optVal  = trim((string)($opt['value'] ?? ''));
                            $label   = $optName !== '' && $optVal !== '' ? ($optName . ': ' . $optVal) : ($optVal !== '' ? $optVal : $optName);
                            $optionMeta[$povId] = [
                                'product_id' => $pid,
                                'label'      => $label,
                            ];
                        }
                    }
                }
            }
        }

        $dbStocks = [];
        if (!empty($productRequested)) {
            $q = $this->db->query(
                "SELECT `product_id`, `quantity`, `subtract` FROM `" . DB_PREFIX . "product` " .
                "WHERE `product_id` IN (" . implode(',', array_map('intval', array_keys($productRequested))) . ")"
            );
            foreach ($q->rows as $row) {
                $dbStocks[(int)$row['product_id']] = [
                    'quantity' => (int)$row['quantity'],
                    'subtract' => !empty($row['subtract']),
                ];
            }
        }

        foreach ($productRequested as $pid => $requested) {
            if (!isset($dbStocks[$pid])) {
                continue;
            }
            if (!$dbStocks[$pid]['subtract']) {
                continue;
            }
            $available = (int)$dbStocks[$pid]['quantity'];
            if ($available < $requested) {
                $shortages[] = [
                    'product_id' => $pid,
                    'name'       => $productNames[$pid],
                    'requested'  => $requested,
                    'available'  => max(0, $available),
                ];
            }
        }

        if (!empty($optionRequested)) {
            $oq = $this->db->query(
                "SELECT `product_option_value_id`, `quantity`, `subtract` FROM `" . DB_PREFIX . "product_option_value` " .
                "WHERE `product_option_value_id` IN (" . implode(',', array_map('intval', array_keys($optionRequested))) . ")"
            );
            foreach ($oq->rows as $row) {
                $povId = (int)$row['product_option_value_id'];
                if (empty($row['subtract']) || !isset($optionRequested[$povId])) {
                    continue;
                }
                $available = (int)$row['quantity'];
                $requested = (int)$optionRequested[$povId];
                if ($available < $requested) {
                    $meta      = $optionMeta[$povId] ?? ['product_id' => 0, 'label' => ''];
                    $pid       = (int)$meta['product_id'];
                    $baseName  = $productNames[$pid] ?? ('Товар #' . $pid);
                    $fullName  = $meta['label'] !== '' ? ($baseName . ' (' . $meta['label'] . ')') : $baseName;
                    $shortages[] = [
                        'product_id' => $pid,
                        'name'       => $fullName,
                        'requested'  => $requested,
                        'available'  => max(0, $available),
                    ];
                }
            }
        }

        return $shortages;
    }

    public function createTransaction(array $data, bool $alreadyLocked = false): string
    {
        $this->ensureClosingReceiptColumn();
        $amountMode = strtolower(trim((string)($data['amount_mode'] ?? 'full')));
        if (!in_array($amountMode, ['full', 'without_shipping', 'percent', 'fixed', 'unverified_webhook'], true)) {
            $amountMode = 'full';
        }
        $paymentId      = trim((string)($data['payment_id'] ?? ''));
        $orderId        = (int)($data['order_id'] ?? 0);
        $terminalKey    = trim((string)($data['terminal_key'] ?? ''));
        $incomingAmount = max(0, (int)($data['amount'] ?? 0));
        $incomingIsUnv  = ($amountMode === 'unverified_webhook' || $incomingAmount <= 0);

        $receiptSql = isset($data['fiscal_receipt_json']) ? "'" . $this->db->escape($data['fiscal_receipt_json']) . "'" : "NULL";
        $refundSql = isset($data['sale_refund_receipt']) ? "'" . $this->db->escape($data['sale_refund_receipt']) . "'" : "NULL";
        $basketSql = isset($data['confirmed_items_json']) ? "'" . $this->db->escape($data['confirmed_items_json']) . "'" : "NULL";

        $lockKey       = 'tbank_wh_' . substr($paymentId, 0, 32);
        $acquiredLocal = false;
        if (!$alreadyLocked && $paymentId !== '') {
            $acquiredLocal = $this->acquireAdvisoryLock($lockKey, 5);
        }

        $linkOrResolveExisting = function (array $existing) use ($data, $paymentId, $orderId, $terminalKey, $incomingAmount, $amountMode, $incomingIsUnv, $receiptSql, $refundSql, $basketSql): string {
            $existingOrderId    = (int)($existing['order_id'] ?? 0);
            $existingTerm       = trim((string)($existing['terminal_key'] ?? ''));
            $existingAmount     = (int)($existing['amount'] ?? 0);
            $existingAmountMode = strtolower(trim((string)($existing['amount_mode'] ?? 'full')));
            $existingIsUnv      = ($existingAmountMode === 'unverified_webhook' || $existingAmount <= 0);

            // If incoming is an early-webhook quarantine insert and a row already exists (Init won the race), no-op cleanly
            if ($incomingIsUnv) {
                return 'exists';
            }

            $identityMatches = (
                $existingOrderId === $orderId
                && $existingTerm !== ''
                && $terminalKey !== ''
                && hash_equals($existingTerm, $terminalKey)
            );

            // Safe linking of an early signed webhook quarantine row with the real Init attempt!
            // Preserves reconcile_required = 1 and next_reconcile_at = NULL so Cron / checkStatus / success
            // immediately reconciles bank status & amount via GetState against the now-known Init expected amount.
            if ($existingIsUnv && $identityMatches) {
                $this->db->query(
                    "UPDATE `" . DB_PREFIX . "tbank_transaction` SET " .
                    "`tbank_order_id` = '" . $this->db->escape((string)$data['tbank_order_id']) . "', " .
                    "`pay_type` = '" . $this->db->escape((string)$data['pay_type']) . "', " .
                    "`payment_channel` = '" . $this->db->escape((string)$data['payment_channel']) . "', " .
                    "`amount` = '" . $incomingAmount . "', " .
                    "`fee_amount` = '" . max(0, (int)($data['fee_amount'] ?? 0)) . "', " .
                    "`amount_mode` = '" . $this->db->escape($amountMode) . "', " .
                    "`payment_url` = '" . $this->db->escape((string)$data['payment_url']) . "', " .
                    "`fiscal_receipt_json` = " . $receiptSql . ", " .
                    "`sale_refund_receipt` = " . $refundSql . ", " .
                    "`confirmed_items_json` = " . $basketSql . ", " .
                    "`checkout_fingerprint` = '" . $this->db->escape((string)($data['checkout_fingerprint'] ?? '')) . "', " .
                    "`checkout_expires_at` = '" . (int)($data['checkout_expires_at'] ?? 0) . "', " .
                    "`reconcile_required` = '1', " .
                    "`reconcile_attempts` = '0', " .
                    "`next_reconcile_at` = NULL, " .
                    "`date_modified` = NOW() " .
                    "WHERE `payment_id` = '" . $this->db->escape($paymentId) . "' " .
                    "AND `order_id` = '" . $orderId . "' " .
                    "AND (`amount_mode` = 'unverified_webhook' OR `amount` = '0')"
                );
                $this->addLog('INFO', 'INIT_LINKED_EARLY_WEBHOOK', [
                    'payment_id'      => $paymentId,
                    'order_id'        => $orderId,
                    'amount'          => $incomingAmount,
                    'amount_mode'     => $amountMode,
                    'payment_channel' => (string)$data['payment_channel'],
                ], $orderId, $paymentId);
                return 'linked';
            }

            // Idempotent duplicate Init save with identical identity & amount
            if (!$existingIsUnv && $identityMatches && $existingAmount === $incomingAmount) {
                return 'exists';
            }

            // Hard conflict: different order_id, terminal_key, or mismatched existing real Init amount
            $this->addLog('ERROR', 'INIT_DUPLICATE_PAYMENT_CONFLICT', [
                'payment_id'       => $paymentId,
                'order_id'         => $orderId,
                'existing_order'   => $existingOrderId,
                'existing_amount'  => $existingAmount,
                'incoming_amount'  => $incomingAmount,
                'existing_mode'    => $existingAmountMode,
                'terminal_matched' => ($existingTerm !== '' && $terminalKey !== '' && hash_equals($existingTerm, $terminalKey)),
            ], $orderId, $paymentId);
            throw new \RuntimeException('PaymentId conflict with existing transaction');
        };

        try {
            $existing = ($paymentId !== '') ? $this->getTransactionByPaymentId($paymentId) : null;
            if ($existing) {
                return $linkOrResolveExisting($existing);
            }

            try {
                $this->db->query(
                    "INSERT INTO `" . DB_PREFIX . "tbank_transaction` SET " .
                    "`order_id` = '" . $orderId . "', " .
                    "`tbank_order_id` = '" . $this->db->escape((string)$data['tbank_order_id']) . "', " .
                    "`payment_id` = '" . $this->db->escape($paymentId) . "', " .
                    "`terminal_key` = '" . $this->db->escape($terminalKey) . "', " .
                    "`pay_type` = '" . $this->db->escape((string)$data['pay_type']) . "', " .
                    "`payment_channel` = '" . $this->db->escape((string)$data['payment_channel']) . "', " .
                    "`amount` = '" . $incomingAmount . "', " .
                    "`fee_amount` = '" . max(0, (int)($data['fee_amount'] ?? 0)) . "', " .
                    "`amount_mode` = '" . $this->db->escape($amountMode) . "', " .
                    "`status` = '" . $this->db->escape((string)$data['status']) . "', " .
                    "`payment_url` = '" . $this->db->escape((string)$data['payment_url']) . "', " .
                    "`fiscal_receipt_json` = " . $receiptSql . ", " .
                    "`sale_refund_receipt` = " . $refundSql . ", " .
                    "`confirmed_items_json` = " . $basketSql . ", " .
                    "`checkout_fingerprint` = '" . $this->db->escape((string)($data['checkout_fingerprint'] ?? '')) . "', " .
                    "`checkout_expires_at` = '" . (int)($data['checkout_expires_at'] ?? 0) . "', " .
                    "`date_added` = NOW(), `date_modified` = NOW()"
                );
                return 'created';
            } catch (\Throwable $insertErr) {
                // Handle concurrent duplicate-key race if advisory lock was unavailable or another worker inserted just before us
                $raceExisting = ($paymentId !== '') ? $this->getTransactionByPaymentId($paymentId) : null;
                if ($raceExisting) {
                    return $linkOrResolveExisting($raceExisting);
                }
                throw $insertErr;
            }
        } finally {
            if ($acquiredLocal) {
                $this->releaseAdvisoryLock($lockKey);
            }
        }
    }

    public function getTransactionByPaymentId(string $paymentId): ?array
    {
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_transaction` WHERE `payment_id` = '" . $this->db->escape($paymentId) . "' LIMIT 1"
        );
        return $query->num_rows ? $query->row : null;
    }

    public function getLatestTransactionByOrderId(int $orderId): ?array
    {
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_transaction` WHERE `order_id` = '" . $orderId . "' ORDER BY `transaction_id` DESC LIMIT 1"
        );
        return $query->num_rows ? $query->row : null;
    }

    /**
     * Prioritizes active paid/settled transactions over newer abandoned/rejected retry attempts.
     */
    public function getPrimaryTransactionByOrderId(int $orderId): ?array
    {
        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_transaction` WHERE `order_id` = '" . $orderId . "' " .
            "ORDER BY CASE `status` " .
            "WHEN 'CONFIRMED' THEN 6 " .
            "WHEN 'PARTIAL_REFUNDED' THEN 5 " .
            "WHEN 'AUTHORIZED' THEN 4 " .
            "WHEN 'PARTIAL_REVERSED' THEN 3 " .
            "WHEN 'REFUNDED' THEN 2 " .
            "ELSE (CASE WHEN `reconcile_required` = '1' THEN 1 ELSE 0 END) END DESC, `transaction_id` DESC LIMIT 1"
        );
        return $query->num_rows ? $query->row : null;
    }

    /** More than one open row can exist on stores upgraded from an earlier release. */
    public function getOpenCheckoutAttempts(int $orderId): array
    {
        $this->ensureClosingReceiptColumn();
        return $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "tbank_transaction` WHERE `order_id` = '" . $orderId . "' " .
            "AND (`status` NOT IN ('CANCELED','REJECTED','DEADLINE_EXPIRED','ATTEMPTS_EXPIRED','REVERSED') " .
            "OR `reconcile_required` = 1 OR COALESCE(`order_sync_progress`, '') <> '') " .
            "ORDER BY `transaction_id` DESC LIMIT 2"
        )->rows;
    }

    public function countTransactionsByOrderId(int $orderId): int
    {
        $query = $this->db->query(
            "SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "tbank_transaction` WHERE `order_id` = '" . $orderId . "'"
        );
        return (int)$query->row['total'];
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

    /** Called under the order payment lock, immediately before sending Charge. */
    public function beginSavedCardCharge(int $orderId, string $paymentId): bool
    {
        $this->db->query(
            "UPDATE `" . DB_PREFIX . "tbank_transaction` SET `payment_channel` = 'saved_card', " .
            "`reconcile_required` = '1', `next_reconcile_at` = NULL, `date_modified` = NOW() " .
            "WHERE `payment_id` = '" . $this->db->escape($paymentId) . "' AND `order_id` = '" . $orderId . "' " .
            "AND `payment_channel` = 'card' AND `status` IN ('NEW', 'FORM_SHOWED') AND `reconcile_required` = '0'"
        );
        return $this->db->countAffected() === 1;
    }

    /**
     * Returns any unsettled / in-flight / reconciliation-pending transaction for the order that MUST block
     * launching a new Init or saved-card Charge until the first attempt is definitively resolved.
     */
    public function getBlockingUnsettledTransaction(int $orderId, string $excludePaymentId = ''): ?array
    {
        if ($orderId <= 0) {
            return null;
        }
        $this->ensureClosingReceiptColumn();
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $settled = implode("','", TbankApi::RESOLVED_CHARGE_STATUSES);
        $sql = "SELECT * FROM `" . DB_PREFIX . "tbank_transaction` "
            . "WHERE `order_id` = '" . $orderId . "' "
            . "AND (`reconcile_required` = '1' "
            . "OR (`payment_channel` = 'saved_card' AND `status` NOT IN ('" . $settled . "')) "
            . "OR `status` IN ('AUTHORIZING', 'CONFIRMING', '3DS_CHECKING', '3DS_CHECKED') "
            . "OR TRIM(COALESCE(`order_sync_progress`, '')) <> '') ";
        if ($excludePaymentId !== '') {
            $sql .= "AND `payment_id` <> '" . $this->db->escape($excludePaymentId) . "' ";
        }
        $sql .= "ORDER BY `reconcile_required` DESC, `transaction_id` DESC LIMIT 1";
        $query = $this->db->query($sql);
        return !empty($query->num_rows) ? $query->row : null;
    }

    public function getPendingTransactions(int $limit = 30, int $lookbackDays = 31, string $terminalKey = '', ?int $storeId = null): array
    {
        $this->ensureClosingReceiptColumn();
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';

        $maxLimit = max(1, (int)$limit);
        $days     = max(7, min(60, (int)$lookbackDays));
        $quotas   = TbankApi::computeQueueBucketQuotas($maxLimit);

        $commonWhere = "t.`date_added` >= DATE_SUB(NOW(), INTERVAL " . $days . " DAY) ";
        if ($storeId !== null) {
            $commonWhere .= "AND o.`store_id` = '" . (int)$storeId . "' ";
        }
        if ($terminalKey !== '') {
            $commonWhere .= "AND t.`terminal_key` = '" . $this->db->escape($terminalKey) . "' ";
        }

        $unsyncedCond = "(t.`status` IN ('AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED', 'REFUNDED', 'REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED') "
            . "AND (t.`order_sync_status` <> t.`status` OR t.`order_sync_confirmed` <> t.`confirmed_amount` OR t.`order_sync_refunded` <> CASE WHEN t.`status` IN ('REVERSED','PARTIAL_REVERSED') THEN t.`released_amount` ELSE t.`refunded_amount` END OR COALESCE(t.`order_sync_progress`, '') <> ''))";

        // Fair next-poll rotation order (NO FIELD(status) starvation): never-polled rows always sort strictly ahead of already-polled rows
        $pollOrder = "COALESCE(t.`next_reconcile_at`, t.`date_modified`) ASC, t.`date_modified` ASC, t.`transaction_id` ASC";

        // Bucket 1: Fresh buyer checkout payments (guaranteed 35% of batch — NEVER starved by CONFIRMING or reconcile_required)
        $settled = implode("','", TbankApi::RESOLVED_CHARGE_STATUSES);
        $freshWhere = "t.`reconcile_required` = '0' AND (t.`status` IN ('NEW', 'FORM_SHOWED', 'AUTHORIZING', '3DS_CHECKING', '3DS_CHECKED') "
            . "OR (t.`payment_channel` = 'saved_card' AND t.`status` NOT IN ('" . $settled . "')))";

        // Bucket 2: In-flight bank transitions & unsynced / interrupted order syncs (30% of batch)
        $inflightWhere = "t.`reconcile_required` = '0' AND (t.`status` IN ('CONFIRMING', 'REVERSING', 'REFUNDING') OR " . $unsyncedCond . ")";

        // Bucket 3: Long-lived monitoring states (15% of batch)
        $secondaryWhere = "t.`reconcile_required` = '0' AND t.`status` IN ('AUTHORIZED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED')";

        // Bucket 4: Due reconcile_required=1 rows respecting exponential backoff (capped at 20% of batch)
        $reconcileWhere = "t.`reconcile_required` = '1' AND (t.`next_reconcile_at` IS NULL OR t.`next_reconcile_at` <= NOW())";
        $reconcileOrder = "COALESCE(t.`next_reconcile_at`, t.`date_modified`) ASC, t.`reconcile_attempts` ASC, t.`date_modified` ASC";

        $fetchBucket = function (string $bucketWhere, string $orderBy, int $bucketLimit, array $excludePids) use ($commonWhere): array {
            if ($bucketLimit <= 0) {
                return [];
            }
            $sql = "SELECT t.* FROM `" . DB_PREFIX . "tbank_transaction` t "
                . "INNER JOIN `" . DB_PREFIX . "order` o ON (o.`order_id` = t.`order_id`) "
                . "WHERE " . $commonWhere . " AND (" . $bucketWhere . ") ";
            if (!empty($excludePids)) {
                $escaped = [];
                foreach ($excludePids as $ep) {
                    $escaped[] = "'" . $this->db->escape((string)$ep) . "'";
                }
                $sql .= "AND t.`payment_id` NOT IN (" . implode(',', $escaped) . ") ";
            }
            $sql .= "ORDER BY " . $orderBy . " LIMIT " . (int)$bucketLimit;
            $q = $this->db->query($sql);
            return $q->rows;
        };

        $selected    = [];
        $selectedIds = [];
        $appendRows  = static function (array $rows) use (&$selected, &$selectedIds): void {
            foreach ($rows as $row) {
                $pid = (string)($row['payment_id'] ?? '');
                if ($pid !== '' && !isset($selectedIds[$pid])) {
                    $selectedIds[$pid] = true;
                    $selected[]        = $row;
                }
            }
        };

        // Pass 1: Fair 4-bucket guaranteed quotas so neither reconcile_required NOR stuck CONFIRMING rows ever starve NEW payments
        $appendRows($fetchBucket($freshWhere, $pollOrder, (int)$quotas['fresh'], []));
        $appendRows($fetchBucket($inflightWhere, $pollOrder, (int)$quotas['inflight'], array_keys($selectedIds)));
        $appendRows($fetchBucket($secondaryWhere, $pollOrder, (int)$quotas['secondary'], array_keys($selectedIds)));
        $appendRows($fetchBucket($reconcileWhere, $reconcileOrder, (int)$quotas['reconcile'], array_keys($selectedIds)));

        // Pass 2: Work-stealing fill when any bucket has fewer rows than its reserved quota
        $remaining = $maxLimit - count($selected);
        if ($remaining > 0) {
            $appendRows($fetchBucket($freshWhere, $pollOrder, $remaining, array_keys($selectedIds)));
            $remaining = $maxLimit - count($selected);
        }
        if ($remaining > 0) {
            $appendRows($fetchBucket($inflightWhere, $pollOrder, $remaining, array_keys($selectedIds)));
            $remaining = $maxLimit - count($selected);
        }
        if ($remaining > 0) {
            $appendRows($fetchBucket($secondaryWhere, $pollOrder, $remaining, array_keys($selectedIds)));
            $remaining = $maxLimit - count($selected);
        }
        if ($remaining > 0) {
            $appendRows($fetchBucket($reconcileWhere, $reconcileOrder, $remaining, array_keys($selectedIds)));
        }

        return $selected;
    }

    /**
     * Advances date_modified and soft poll timestamp (+60s) so unchanged/polled rows always rotate
     * strictly behind never-polled transactions, even across multiple Cron invocations within the same second.
     */
    public function touchTransactionModified(string $paymentId): void
    {
        $this->db->query(
            "UPDATE `" . DB_PREFIX . "tbank_transaction` SET " .
            "`date_modified` = NOW(), " .
            "`next_reconcile_at` = CASE WHEN `reconcile_required` = '0' THEN DATE_ADD(NOW(), INTERVAL 60 SECOND) ELSE `next_reconcile_at` END " .
            "WHERE `payment_id` = '" . $this->db->escape($paymentId) . "'"
        );
    }

    /**
     * Records exponential backoff for a stuck reconcile_required=1 transaction so repeated GetState failures
     * do not monopolize Cron cycles.
     */
    public function recordReconcileBackoff(string $paymentId, int $prevAttempts): void
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $nextAttempts = max(1, $prevAttempts + 1);
        $delaySec     = TbankApi::computeReconcileBackoffSeconds($prevAttempts);
        $this->db->query(
            "UPDATE `" . DB_PREFIX . "tbank_transaction` SET " .
            "`reconcile_attempts` = '" . $nextAttempts . "', " .
            "`next_reconcile_at` = DATE_ADD(NOW(), INTERVAL " . $delaySec . " SECOND), " .
            "`date_modified` = NOW() " .
            "WHERE `payment_id` = '" . $this->db->escape($paymentId) . "'"
        );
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

    public function executeRawSelect(string $sql)
    {
        try {
            $q = $this->db->query($sql);
            return (is_object($q) && isset($q->rows) && is_array($q->rows)) ? $q->rows : false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function executeRawWrite(string $sql): bool
    {
        try {
            $res = $this->db->query($sql);
            return $res !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function escapeValue(string $val): string
    {
        return $this->db->escape($val);
    }

    public function updateTransaction(string $paymentId, array $fields): void
    {
        $sets    = [];
        $allowed = ['status', 'order_sync_status', 'order_sync_confirmed', 'order_sync_refunded', 'reconcile_required', 'order_sync_progress', 'reconcile_attempts', 'next_reconcile_at', 'confirmed_amount', 'refunded_amount', 'released_amount', 'capture_receipt_review', 'admin_refunded_pending', 'pan', 'card_id', 'rebill_id', 'error_code', 'closing_receipt_sent', 'confirmed_items_json', 'refund_balance_json', 'sale_refund_receipt', 'fiscal_receipt_json', 'marking_data'];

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

    /**
     * Records that OpenCart order status/history update succeeded for the given bank state.
     * Kept separate from transaction status write so webhook/cron retries resume unfinished MyISAM order updates.
     */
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

    /**
     * Verifies historical tbank_transaction rows against oc_order & oc_order_history during schema migration.
     * Uses shared TbankApi::resolveOrderStatusIdForBankStatus() so runtime and migration status keys never drift.
     * Marks rows synced ONLY when the order already reflects the payment; leaves genuinely unsynced orders open for Cron sync!
     */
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
                $pid       = (string)$row['payment_id'];
                $oid       = (int)$row['order_id'];
                $sid       = (int)$row['store_id'];
                $st        = strtoupper((string)$row['status']);
                $ocStatus  = (int)$row['order_status_id'];
                $curSync   = strtoupper((string)($row['order_sync_status'] ?? ''));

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
                    // Upgrading from earlier versions where an unsynced order was erroneously marked synced:
                    // reopen it and clear any delayed next_reconcile_at so Cron reconciles it immediately.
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

    /**
     * Inserts a silent internal note into oc_order_history without triggering addOrderHistory events or customer emails.
     */
    public function addSilentOrderHistory(int $orderId, int $orderStatusId, string $comment): void
    {
        $this->db->query(
            "INSERT INTO `" . DB_PREFIX . "order_history` SET " .
            "`order_id` = '" . $orderId . "', " .
            "`order_status_id` = '" . $orderStatusId . "', " .
            "`notify` = '0', " .
            "`comment` = '" . $this->db->escape($comment) . "', " .
            "`date_added` = NOW()"
        );
    }

    public function getOrderProducts(int $orderId): array
    {
        $query = $this->db->query(
            "SELECT op.*, COALESCE(p.`tax_class_id`, 0) AS `tax_class_id` " .
            "FROM `" . DB_PREFIX . "order_product` op " .
            "LEFT JOIN `" . DB_PREFIX . "product` p ON (p.`product_id` = op.`product_id`) " .
            "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
        );
        $rows = $query->rows;
        if (empty($rows)) {
            return [];
        }

        $optQuery = $this->db->query(
            "SELECT `order_product_id`, `name`, `value`, `type` " .
            "FROM `" . DB_PREFIX . "order_option` " .
            "WHERE `order_id` = '" . $orderId . "' ORDER BY `order_option_id` ASC"
        );
        $optionsByProduct = [];
        foreach ($optQuery->rows as $opt) {
            $opId = (int)($opt['order_product_id'] ?? 0);
            if ($opId > 0) {
                $optionsByProduct[$opId][] = [
                    'name'  => (string)($opt['name'] ?? ''),
                    'value' => (string)($opt['value'] ?? ''),
                    'type'  => (string)($opt['type'] ?? ''),
                ];
            }
        }

        foreach ($rows as &$row) {
            $opId = (int)($row['order_product_id'] ?? 0);
            $row['options'] = $optionsByProduct[$opId] ?? [];
        }
        unset($row);

        return $rows;
    }

    public function getOrderTotals(int $orderId): array
    {
        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_total` WHERE `order_id` = '" . $orderId . "' ORDER BY `sort_order` ASC");
        return $query->rows;
    }

    public function getOrderVouchers(int $orderId): array
    {
        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_voucher` WHERE `order_id` = '" . $orderId . "' ORDER BY `order_voucher_id` ASC");
        return $query->rows;
    }

    public function hasPayLinkEmailBeenSent(int $orderId): bool
    {
        $query = $this->db->query(
            "SELECT `log_id` FROM `" . DB_PREFIX . "tbank_log` " .
            "WHERE `order_id` = '" . $orderId . "' AND `method` = 'PayLinkEmail:Sent' LIMIT 1"
        );
        return !empty($query->num_rows);
    }

    public function recordPayLinkEmailSent(int $orderId, string $email, string $source): void
    {
        // Never persist customer e-mail in diagnostic log table; store only deduplication metadata
        $json = json_encode(['source' => $source, 'sent' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->query(
            "INSERT INTO `" . DB_PREFIX . "tbank_log` SET " .
            "`level` = 'INFO', " .
            "`method` = 'PayLinkEmail:Sent', " .
            "`order_id` = '" . $orderId . "', " .
            "`payment_id` = NULL, " .
            "`payload` = '" . $this->db->escape((string)$json) . "', " .
            "`date_added` = NOW()"
        );
    }

    public function acquireAdvisoryLock(string $name, int $timeoutSec = 5): bool
    {
        try {
            $q = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($name) . "', " . max(1, min(15, $timeoutSec)) . ") AS lck");
            return !empty($q->row) && (int)($q->row['lck'] ?? 0) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function releaseAdvisoryLock(string $name): void
    {
        try {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($name) . "')");
        } catch (\Throwable $e) {
            // Ignore lock release errors
        }
    }

    private function maskLogValue($val, bool $maskSensitive = true)
    {
        if (!is_array($val)) {
            return $val;
        }
        if (defined('DIR_SYSTEM') && is_file(DIR_SYSTEM . 'library/tbank/TbankApi.php')) {
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        }
        if (class_exists('TbankApi') && method_exists('TbankApi', 'sanitizeLogContext')) {
            return TbankApi::sanitizeLogContext($val, $maskSensitive);
        }
        $allowed = [
            'payment_id', 'paymentid', 'order_id', 'orderid', 'store_id', 'status', 'bank_status',
            'reconciled_to', 'order_status_id', 'success', 'ok', 'error_code', 'errorcode',
            'message', 'error', 'reason', 'stage', 'source', 'amount', 'new_amount', 'newamount',
            'expected', 'received', 'pay_type', 'amount_mode', 'reconcile_required', 'sent',
        ];
        $masked = [];
        foreach ($val as $k => $v) {
            $lk = strtolower((string)$k);
            if ($maskSensitive && is_string($k) && !in_array($lk, $allowed, true)) {
                continue;
            }
            $masked[$k] = is_array($v) ? $this->maskLogValue($v, $maskSensitive) : $v;
        }
        return $masked;
    }

    public function addLog(string $level, string $method, array $context, ?int $orderId = null, ?string $paymentId = null): void
    {
        if (!$this->config->get('payment_tbank_logging_enabled')) {
            return;
        }
        $shouldMask  = !$this->config->has('payment_tbank_mask_sensitive') || (bool)$this->config->get('payment_tbank_mask_sensitive');
        $safeContext = $method === 'WEBHOOK_RECEIPT'
            ? TbankApi::fiscalNotificationLogContext($context)
            : $this->maskLogValue($context, $shouldMask);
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
        // Lightweight probabilistic log rotation (keeps 30 days / max 2500 debug entries; never deletes PayLinkEmail:Sent)
        if (mt_rand(1, 50) === 1) {
            $this->pruneOldLogs(30, 2500);
        }
    }

    public function pruneOldLogs(int $retentionDays = 30, int $maxRows = 2500): void
    {
        try {
            $days = max(7, min(365, $retentionDays));
            $this->db->query(
                "DELETE FROM `" . DB_PREFIX . "tbank_log` " .
                "WHERE `method` <> 'PayLinkEmail:Sent' AND `date_added` < DATE_SUB(NOW(), INTERVAL " . $days . " DAY)"
            );
            $cap = max(200, min(20000, $maxRows));
            $cutQ = $this->db->query(
                "SELECT `log_id` FROM `" . DB_PREFIX . "tbank_log` " .
                "WHERE `method` <> 'PayLinkEmail:Sent' ORDER BY `log_id` DESC LIMIT 1 OFFSET " . $cap
            );
            if (!empty($cutQ->row['log_id'])) {
                $cutoffId = (int)$cutQ->row['log_id'];
                $this->db->query(
                    "DELETE FROM `" . DB_PREFIX . "tbank_log` " .
                    "WHERE `method` <> 'PayLinkEmail:Sent' AND `log_id` <= '" . $cutoffId . "'"
                );
            }
        } catch (\Throwable $e) {
            // Never interrupt payment flow on log cleanup
        }
    }
}
