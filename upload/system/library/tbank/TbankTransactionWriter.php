<?php

/** Inserts payment attempts and links signed notifications that arrived ahead of Init. */
final class TbankTransactionWriter
{
    private $db;
    private $log;

    public function __construct($db, callable $log)
    {
        $this->db = $db;
        $this->log = $log;
    }

    private function lock(string $name): bool
    {
        try {
            $result = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($name) . "', 5) AS lck");
            return (int)($result->row['lck'] ?? 0) === 1;
        } catch (\Throwable $error) {
            return false;
        }
    }

    private function unlock(string $name): void
    {
        try {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($name) . "')");
        } catch (\Throwable $error) {
            // The connection also releases the lock on close.
        }
    }

    public function createTransaction(array $data, bool $alreadyLocked = false): string
    {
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
        $pricingSql = isset($data['pricing_json']) ? "'" . $this->db->escape($data['pricing_json']) . "'" : "NULL";
        $basketSql = isset($data['confirmed_items_json']) ? "'" . $this->db->escape($data['confirmed_items_json']) . "'" : "NULL";

        $lockKey       = 'tbank_wh_' . substr($paymentId, 0, 32);
        $acquiredLocal = false;
        if (!$alreadyLocked && $paymentId !== '') {
            $acquiredLocal = $this->lock($lockKey);
        }

        $linkOrResolveExisting = function (array $existing) use ($data, $paymentId, $orderId, $terminalKey, $incomingAmount, $amountMode, $incomingIsUnv, $receiptSql, $refundSql, $basketSql, $pricingSql): string {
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
                    "`pricing_json` = " . $pricingSql . ", " .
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
                call_user_func($this->log, 'INFO', 'INIT_LINKED_EARLY_WEBHOOK', [
                    'payment_id'      => $paymentId,
                    'order_id'        => $orderId,
                    'amount'          => $incomingAmount,
                    'amount_mode'     => $amountMode,
                    'payment_channel' => (string)$data['payment_channel'],
                ], $orderId, $paymentId);
                return 'linked';
            }

            // Idempotent duplicate Init save with identical identity & amount
            if (!$existingIsUnv && $identityMatches && $existingAmount === $incomingAmount
                && (string)$existing['tbank_order_id'] === (string)$data['tbank_order_id']) {
                // CheckOrder can recover the form after an earlier response was saved without it.
                $url = (string)($data['payment_url'] ?? '');
                if ($url !== '' && empty($existing['payment_url'])) {
                    $this->db->query("UPDATE `" . DB_PREFIX . "tbank_transaction` SET `payment_url`='"
                        . $this->db->escape($url) . "' WHERE `payment_id`='" . $this->db->escape($paymentId)
                        . "' AND COALESCE(`payment_url`, '') = ''");
                }
                return 'exists';
            }

            // Hard conflict: different order_id, terminal_key, or mismatched existing real Init amount
            call_user_func($this->log, 'ERROR', 'INIT_DUPLICATE_PAYMENT_CONFLICT', [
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
                    "`pricing_json` = " . $pricingSql . ", " .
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
                $this->unlock($lockKey);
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
}
