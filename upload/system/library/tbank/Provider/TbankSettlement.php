<?php

final class TbankSettlement
{
    public static function phase($status)
    {
        if (!is_string($status)) return 'unknown';
        switch (strtoupper(trim($status))) {
            case 'NEW': case 'FORM_SHOWED': return 'pending';
            case 'AUTHORIZED': case 'PARTIAL_REVERSED': return 'held';
            case 'CONFIRMED': return 'paid';
            case 'PARTIAL_REFUNDED': return 'part_refunded';
            case 'REFUNDED': return 'refunded';
            case 'REVERSED': case 'CANCELED': case 'REJECTED':
            case 'DEADLINE_EXPIRED': case 'ATTEMPTS_EXPIRED': return 'closed';
            default: return 'unknown';
        }
    }

    public const HOLD_SCHEMA_MESSAGE = 'Учёт холдов ещё не обновлён. Проверьте права базы данных на обновление таблиц и откройте настройки модуля.';

    public static function hasHoldAccounting(array $tx): bool
    {
        return isset($tx['released_amount'], $tx['capture_receipt_review']);
    }

    /** Releasing a card authorization and returning captured funds are different bank operations. */
    public static function cancellationColumn(string $status): string
    {
        return in_array($status, ['AUTHORIZED', 'REVERSING', 'PARTIAL_REVERSED', 'REVERSED'], true)
            ? 'released_amount' : 'refunded_amount';
    }

    /** Amount already cancelled within the requested phase, also used in order-sync checkpoints. */
    public static function cancelledAmount(array $tx, string $status): int
    {
        $column = self::cancellationColumn($status);
        return (int)($tx[$column] ?? 0);
    }

    /** Refund balances only describe money remaining. They cannot establish an unknown partial capture. */
    public static function unknownRefundBase(array $tx, string $status): bool
    {
        return ($tx['pay_type'] ?? '') === 'T' && empty($tx['confirmed_amount'])
            && in_array($status, ['REFUNDED', 'PARTIAL_REFUNDED'], true);
    }

    /** Validate bank-reported capture against the available hold and prior confirmed amount. */
    public static function validateTransactionAmount(array $tx, string $status, ?int $bankAmount): array
    {
        $check = self::validateConfirmedGatewayAmount($status, $bankAmount, (int)($tx['amount'] ?? 0), (string)($tx['pay_type'] ?? 'O'));
        if (!$check['ok'] || $status !== 'CONFIRMED' || ($tx['pay_type'] ?? '') !== 'T') {
            return $check;
        }
        $captured = (int)($tx['confirmed_amount'] ?? 0);
        if (($captured > 0 && $bankAmount !== $captured)
            || $bankAmount > (int)$tx['amount'] - (int)($tx['released_amount'] ?? 0)) {
            return ['ok' => false, 'code' => 'mismatch', 'reason' => 'capture_exceeds_hold_or_conflicts_with_prior_capture'];
        }
        return $check;
    }

    public static function captureAccounting(array $tx, int $captured, bool $localReceipt = false): array
    {
        $fields = ['confirmed_amount' => $captured];
        if (($tx['pay_type'] ?? '') !== 'T') {
            return $fields;
        }
        $fields['released_amount'] = max(0, (int)$tx['amount'] - $captured);
        if ((int)($tx['confirmed_amount'] ?? 0) === 0) {
            $fields['refund_balance_json'] = null;
            $fields['admin_refunded_pending'] = 0;
            // A capture in the bank dashboard may use a different basket than the stored Init receipt.
            if (!$localReceipt && $fields['released_amount'] > 0 && ($tx['sale_refund_receipt'] ?? null) !== '') {
                $fields['capture_receipt_review'] = 1;
            }
        }
        return $fields;
    }

    /** A NULL release marks an existing row awaiting migration. New attempts receive zero. */
    public static function migrateHoldAccounting(callable $query, string $escapedPrefix, array $columns): void
    {
        $table = "`" . $escapedPrefix . "tbank_transaction`";
        if (isset($columns['confirmed_items_json']) && strtolower((string)$columns['confirmed_items_json']['Type']) === 'text') {
            $query("ALTER TABLE " . $table . " MODIFY COLUMN `confirmed_items_json` MEDIUMTEXT NULL");
        }
        if (($columns['released_amount']['Null'] ?? '') === 'NO' && isset($columns['capture_receipt_review'])) {
            return;
        }
        if (!isset($columns['capture_receipt_review'])) {
            $query("ALTER TABLE " . $table . " ADD COLUMN `capture_receipt_review` TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!isset($columns['released_amount'])) {
            $query("ALTER TABLE " . $table . " ADD COLUMN `released_amount` BIGINT(20) NULL DEFAULT NULL");
        }
        if (!isset($columns['released_amount']['Default'])) {
            $query("ALTER TABLE " . $table . " ALTER COLUMN `released_amount` SET DEFAULT 0");
        }
        $partialCapture = "(`pay_type` = 'T' AND `confirmed_amount` > 0 AND `confirmed_amount` < `amount`)";
        $hold = "(`status` IN ('AUTHORIZED','REVERSING','PARTIAL_REVERSED','REVERSED') AND `confirmed_amount` = 0)";
        // Keep the original receipt and item balance as evidence. Mixed legacy partial refunds need GetState.
        $query("UPDATE " . $table . " SET "
            . "`capture_receipt_review` = IF(" . $partialCapture . " AND `refunded_amount` > 0 "
                . "AND `status` IN ('CONFIRMED','PARTIAL_REFUNDED','REFUNDED') AND COALESCE(`sale_refund_receipt`, 'unknown') <> '', 1, `capture_receipt_review`), "
            . "`reconcile_required` = IF(" . $partialCapture . " AND `status` = 'PARTIAL_REFUNDED', 1, `reconcile_required`), "
            . "`order_sync_refunded` = IF(" . $partialCapture . " AND `status` = 'CONFIRMED' AND `order_sync_status` = 'CONFIRMED', 0, `order_sync_refunded`), "
            . "`admin_refunded_pending` = IF(" . $partialCapture . " AND `status` = 'CONFIRMED', 0, `admin_refunded_pending`), "
            . "`released_amount` = CASE WHEN " . $hold . " THEN `refunded_amount` WHEN " . $partialCapture . " THEN `amount` - `confirmed_amount` ELSE 0 END, "
            . "`refunded_amount` = CASE WHEN " . $hold . " OR (" . $partialCapture . " AND `status` IN ('CONFIRMED','PARTIAL_REFUNDED')) THEN 0 "
                . "WHEN " . $partialCapture . " AND `status` = 'REFUNDED' THEN `confirmed_amount` ELSE `refunded_amount` END "
            . "WHERE `released_amount` IS NULL");
        // The NOT NULL column records completion, including after an interrupted DDL/data upgrade.
        $query("ALTER TABLE " . $table . " MODIFY COLUMN `released_amount` BIGINT(20) NOT NULL DEFAULT 0");
    }

    /** Bank states in which the outcome of an attempted saved-card debit is known. */
    public const RESOLVED_CHARGE_STATUSES = [
        'AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'PARTIAL_REVERSED', 'REVERSED',
        'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED',
    ];

    public static function isSavedCardChargePending(array $tx): bool
    {
        return ($tx['payment_channel'] ?? '') === 'saved_card'
            && !in_array(strtoupper((string)($tx['status'] ?? '')), self::RESOLVED_CHARGE_STATUSES, true);
    }

    /**
     * Monotonic T-Bank payment state-machine guard.
     * Returns true when applying $incomingStatus over $currentStatus would be an out-of-order regression
     * (e.g. delayed CONFIRMED webhook arriving after REFUNDED/PARTIAL_REFUNDED, or REJECTED overwriting CONFIRMED).
     */
    public static function isStatusRegression(string $currentStatus, string $incomingStatus): bool
    {
        $cur = strtoupper(trim($currentStatus));
        $inc = strtoupper(trim($incomingStatus));

        if ($cur === '' || $inc === '' || $cur === $inc) {
            return false;
        }

        // Settled terminal exit states never regress to any other state
        if (in_array($cur, ['REFUNDED', 'REVERSED'], true)) {
            return true;
        }

        $failedStates = ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'];
        $capturedStates = ['CONFIRMED', 'REFUNDING', 'PARTIAL_REFUNDED'];
        if (in_array($cur, $capturedStates, true) && ($inc === 'REVERSED' || in_array($inc, $failedStates, true))) {
            return true;
        }

        $preAuthStates = ['NEW', 'FORM_SHOWED', 'AUTHORIZING', '3DS_CHECKING', '3DS_CHECKED'];
        if (in_array($cur, $failedStates, true) && in_array($inc, $preAuthStates, true)) {
            return true;
        }

        $ranks = [
            'NEW'              => 10,
            'FORM_SHOWED'      => 15,
            'AUTHORIZING'      => 20,
            '3DS_CHECKING'     => 25,
            '3DS_CHECKED'      => 28,
            'AUTHORIZED'       => 40,
            'REVERSING'        => 40,
            'PARTIAL_REVERSED' => 48,
            'CONFIRMING'       => 50,
            'CONFIRMED'        => 60,
            'REFUNDING'        => 60,
            'PARTIAL_REFUNDED' => 75,
            'REFUNDED'         => 90,
            'REVERSED'         => 90,
            'REJECTED'         => 90,
            'CANCELED'         => 90,
            'DEADLINE_EXPIRED' => 90,
            'ATTEMPTS_EXPIRED' => 90,
        ];

        if (isset($ranks[$cur], $ranks[$inc]) && $ranks[$inc] < $ranks[$cur]) {
            return true;
        }

        return false;
    }

    /**
     * Reconciles bank refund/reversal status against remaining balance and operation amount.
     * Guards against T-Bank DEMO/SBP responses that return Status=REFUNDED with NewAmount > 0 (e.g. partial SBP refund).
     * When bank status and amounts contradict each other, normalizes to PARTIAL_REFUNDED/PARTIAL_REVERSED
     * and sets hold_order_sync=true so OpenCart order status is not prematurely switched to full refund before review.
     */
    public static function reconcileRefundState(
        string $reportedStatus,
        int $effectiveBaseKop,
        int $prevRefundedKop,
        ?int $bankNewAmountKop = null,
        ?int $bankOpAmountKop = null,
        ?array $getStateRes = null
    ): array {
        $statusNorm    = strtoupper(trim($reportedStatus));
        $baseKop       = max(0, $effectiveBaseKop);
        $prevRefKop    = max(0, min($baseKop, $prevRefundedKop));

        // Defense-in-depth guard: non-refund statuses (e.g. CANCELED on unpaid payment, REVERSING, REFUNDING)
        // must NEVER be rewritten into PARTIAL_REFUNDED or mutate refunded_amount.
        if (!in_array($statusNorm, ['REFUNDED', 'REVERSED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
            return [
                'status'           => $statusNorm,
                'refunded_amount'  => $prevRefKop,
                'remaining_amount' => max(0, $baseKop - $prevRefKop),
                'conflict'         => false,
                'needs_reconcile'  => false,
                'hold_order_sync'  => false,
                'reason'           => '',
            ];
        }

        $isReversal    = in_array($statusNorm, ['REVERSED', 'PARTIAL_REVERSED'], true);
        $fullStatus    = $isReversal ? 'REVERSED' : 'REFUNDED';
        $partialStatus = $isReversal ? 'PARTIAL_REVERSED' : 'PARTIAL_REFUNDED';

        $stateValid     = is_array($getStateRes) && !empty($getStateRes['Success']);
        $stateStatus    = $stateValid ? strtoupper(trim((string)($getStateRes['Status'] ?? ''))) : '';
        // A later capture or refund can already have occurred while its earlier webhook was in transit.
        // Its amount describes a different operation and cannot establish the remaining hold.
        $stateAmountKop = $stateValid && in_array($stateStatus, [$partialStatus, $fullStatus], true)
            ? self::extractGatewayAmountKop($getStateRes) : null;

        // Extract authoritative remaining balance when strictly unambiguous.
        // Note: on full REFUNDED/REVERSED some T-Bank terminals echo GetState.Amount === OriginalAmount;
        // strictly 0 < GetState.Amount < baseKop is ALWAYS a remaining balance on a partial refund.
        $remainingKop    = null;
        $hasRemainingConflict = false;
        if ($bankNewAmountKop !== null) {
            $remainingKop = max(0, $bankNewAmountKop);
            if ($stateAmountKop !== null && $stateAmountKop > 0 && $stateAmountKop < $baseKop && $stateAmountKop !== $remainingKop) {
                $hasRemainingConflict = true;
                $remainingKop         = max($remainingKop, $stateAmountKop);
            }
        } elseif ($stateAmountKop !== null) {
            if ($stateAmountKop === 0 || ($stateAmountKop > 0 && $stateAmountKop < $baseKop)) {
                $remainingKop = $stateAmountKop;
            }
        }

        if ($statusNorm === $fullStatus) {
            // 1. Bank reports REFUNDED/REVERSED, yet remaining balance is strictly > 0 and < base (e.g. SBP partial refund 2.34 of 12.34 with NewAmount=1000)
            if ($remainingKop !== null && $remainingKop > 0 && $remainingKop < $baseKop) {
                $refunded = min($baseKop, max($prevRefKop, $baseKop - $remainingKop));
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $refunded,
                    'remaining_amount' => max(0, $baseKop - $refunded),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: статус %s при остатке %.2f ₽ из %.2f ₽ (возвращено %.2f ₽). Учтено как %s, смена статуса заказа приостановлена до сверки.',
                        $fullStatus,
                        $remainingKop / 100,
                        $baseKop / 100,
                        $refunded / 100,
                        $partialStatus
                    ),
                ];
            }

            // 2. Bank reports REFUNDED/REVERSED, yet NewAmount equals full base (nothing refunded)
            if ($bankNewAmountKop !== null && $bankNewAmountKop >= $baseKop && $baseKop > 0) {
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $prevRefKop,
                    'remaining_amount' => max(0, $baseKop - $prevRefKop),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: статус %s при полном остатке NewAmount=%.2f ₽. Смена статуса заказа приостановлена до сверки.',
                        $fullStatus,
                        $bankNewAmountKop / 100
                    ),
                ];
            }

            // 3. GetState itself reports PARTIAL_* while webhook/Cancel reported full REFUNDED/REVERSED.
            // Never blindly accumulate prevRefKop + bankOpAmountKop on retries when remaining balance is unknown.
            if ($stateValid && in_array($stateStatus, ['PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $prevRefKop,
                    'remaining_amount' => max(0, $baseKop - $prevRefKop),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: операция вернула %s, но GetState подтверждает %s без точного остатка. Сумма возврата не изменялась, смена статуса заказа приостановлена до сверки.',
                        $fullStatus,
                        $stateStatus
                    ),
                ];
            }

            // 4. Operation amount is strictly less than full base and remaining balance was NOT confirmed as 0
            // (and GetState did not confirm full refund completing remaining balance).
            // Keep prevRefKop unchanged so repeated webhook deliveries while GetState is down NEVER inflate refunded_amount!
            $confirmedFullViaGetState = (
                $stateValid
                && $stateStatus === $fullStatus
                && ($stateAmountKop === 0 || ($stateAmountKop === $baseKop && $bankOpAmountKop !== null && ($prevRefKop + $bankOpAmountKop) >= $baseKop))
            );
            if (
                $remainingKop !== 0
                && !$confirmedFullViaGetState
                && $bankOpAmountKop !== null
                && $bankOpAmountKop > 0
                && $bankOpAmountKop < $baseKop
            ) {
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $prevRefKop,
                    'remaining_amount' => max(0, $baseKop - $prevRefKop),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: статус %s при сумме операции %.2f ₽ из %.2f ₽ без подтверждённого остатка (NewAmount/GetState недоступны). Сумма возврата оставлена %.2f ₽ до сверки.',
                        $fullStatus,
                        $bankOpAmountKop / 100,
                        $baseKop / 100,
                        $prevRefKop / 100
                    ),
                ];
            }

            // Confirmed full refund/reversal
            return [
                'status'           => $fullStatus,
                'refunded_amount'  => $baseKop,
                'remaining_amount' => 0,
                'conflict'         => $hasRemainingConflict,
                'needs_reconcile'  => $hasRemainingConflict,
                'hold_order_sync'  => $hasRemainingConflict,
                'reason'           => '',
            ];
        }

        // PARTIAL_REFUNDED / PARTIAL_REVERSED
        if ($remainingKop !== null && $remainingKop < $baseKop) {
            if ($remainingKop === 0 && $baseKop > 0) {
                return [
                    'status'           => $fullStatus,
                    'refunded_amount'  => $baseKop,
                    'remaining_amount' => 0,
                    'conflict'         => true,
                    'needs_reconcile'  => false,
                    'hold_order_sync'  => false,
                    'reason'           => 'Остаток платежа равен 0.00 ₽ — статус нормализован в ' . $fullStatus . '.',
                ];
            }
            $refunded = min($baseKop, max($prevRefKop, max(0, $baseKop - $remainingKop)));
            return [
                'status'           => $partialStatus,
                'refunded_amount'  => $refunded,
                'remaining_amount' => max(0, $baseKop - $refunded),
                'conflict'         => $hasRemainingConflict,
                'needs_reconcile'  => $hasRemainingConflict,
                'hold_order_sync'  => $hasRemainingConflict,
                'reason'           => $hasRemainingConflict ? 'Расхождение между NewAmount и GetState.Amount — использован консервативный остаток.' : '',
            ];
        }

        // Neither NewAmount nor GetState provided an authoritative remaining balance for PARTIAL_*.
        // Never blindly accumulate prevRefKop + bankOpAmountKop across retries — keep prevRefKop and require reconciliation.
        return [
            'status'           => $partialStatus,
            'refunded_amount'  => $prevRefKop,
            'remaining_amount' => max(0, $baseKop - $prevRefKop),
            'conflict'         => true,
            'needs_reconcile'  => true,
            'hold_order_sync'  => true,
            'reason'           => sprintf(
                'Получен статус %s без подтверждённого остатка (NewAmount/GetState недоступны) — сумма возврата оставлена %.2f ₽ до сверки.',
                $partialStatus,
                $prevRefKop / 100
            ),
        ];
    }

    /**
     * Single source of truth for mapping T-Bank payment status to OpenCart payment_tbank_order_status_* setting key.
     * Shared across catalog controller, admin controller, CLI cron_sync, and DB schema migration backfill
     * so migration and runtime NEVER drift out of sync (e.g. PARTIAL_REVERSED -> authorized, PARTIAL_REFUNDED -> partial_refund).
     */
    public static function getOrderStatusSettingKey(string $bankStatus): string
    {
        switch (strtoupper(trim($bankStatus))) {
            case 'AUTHORIZED':
            case 'PARTIAL_REVERSED':
                return 'payment_tbank_order_status_authorized';
            case 'CONFIRMED':
                return 'payment_tbank_order_status_confirmed';
            case 'PARTIAL_REFUNDED':
                return 'payment_tbank_order_status_partial_refund';
            case 'REFUNDED':
            case 'REVERSED':
                return 'payment_tbank_order_status_refunded';
            case 'REJECTED':
            case 'CANCELED':
            case 'DEADLINE_EXPIRED':
            case 'ATTEMPTS_EXPIRED':
                return 'payment_tbank_order_status_rejected';
            default:
                return '';
        }
    }

    /**
     * Resolves OpenCart order_status_id for a T-Bank status from a store settings map (or getter callback).
     */
    public static function resolveOrderStatusIdForBankStatus(string $bankStatus, array $settingsMap): int
    {
        $key = self::getOrderStatusSettingKey($bankStatus);
        if ($key === '') {
            return 0;
        }
        return isset($settingsMap[$key]) ? (int)$settingsMap[$key] : 0;
    }

    /**
     * Strictly extracts a bank-confirmed integer amount in kopeks from a gateway payload (GetState / Webhook).
     * Returns null if Amount is omitted, null, empty, boolean, non-numeric, or non-integer — NEVER substitutes local DB amounts!
     */
    public static function extractGatewayAmountKop(array $payload): ?int
    {
        if (!array_key_exists('Amount', $payload) || $payload['Amount'] === null || $payload['Amount'] === '') {
            return null;
        }
        if (is_bool($payload['Amount']) || is_array($payload['Amount']) || is_object($payload['Amount'])) {
            return null;
        }
        $raw = trim((string)$payload['Amount']);
        if ($raw === '' || !preg_match('/^-?[0-9]+$/', $raw)) {
            return null;
        }
        return (int)$raw;
    }

    /**
     * Validates a bank-confirmed amount for AUTHORIZED / CONFIRMED transitions against the saved local Init attempt.
     * Requires a strictly present, positive bank Amount matching expectedAmountKop (or valid 2-stage partial Confirm <= expectedAmountKop).
     *
     * @return array{ok: bool, code: string, reason: string}
     */
    public static function validateConfirmedGatewayAmount(
        string $bankStatus,
        ?int $bankAmountKop,
        int $expectedAmountKop,
        string $payType
    ): array {
        $statusNorm = strtoupper(trim($bankStatus));
        if (!in_array($statusNorm, ['AUTHORIZED', 'CONFIRMED'], true)) {
            return ['ok' => true, 'code' => 'ok', 'reason' => ''];
        }
        if ($expectedAmountKop <= 0) {
            return ['ok' => false, 'code' => 'missing_expected', 'reason' => 'missing_local_expected_amount'];
        }
        if ($bankAmountKop === null) {
            return ['ok' => false, 'code' => 'missing', 'reason' => 'missing_bank_amount'];
        }
        if ($bankAmountKop <= 0) {
            return ['ok' => false, 'code' => 'non_positive', 'reason' => 'non_positive_bank_amount'];
        }
        $isValidPartialConfirm = (
            $statusNorm === 'CONFIRMED'
            && strtoupper(trim($payType)) === 'T'
            && $bankAmountKop <= $expectedAmountKop
        );
        if ($bankAmountKop !== $expectedAmountKop && !$isValidPartialConfirm) {
            return ['ok' => false, 'code' => 'mismatch', 'reason' => 'amount_mismatch'];
        }
        return ['ok' => true, 'code' => 'ok', 'reason' => ''];
    }
}
