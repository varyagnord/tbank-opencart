<?php
require_once __DIR__ . '/Provider/Bank.php';

final class TbankClosingReceipt
{
    const REVIEW_MESSAGE = 'Результат отправки неизвестен. Сверьте закрывающий чек по этому платежу в кассе или у ОФД. Перед повтором касса должна подтвердить отсутствие документа и запроса в очереди.';
    const CASHBOX_MESSAGE = 'Т-Банк не нашёл кассу для терминала этого платежа. Проверьте подключение в Т-Бизнесе в разделе «Интернет-эквайринг → Магазины → Онлайн-касса» и соответствие ФФД. После подключения отправьте закрывающий чек вручную по тому же платежу.';

    public static function cashboxMessage(array $tx): string
    {
        if (strcasecmp(substr((string)($tx['terminal_key'] ?? ''), -4), 'DEMO') === 0) {
            return 'Т-Банк не нашёл кассу для тестового терминала этого платежа. Для теста «Формирование чека» используйте карту из задания в Т-Бизнесе. Для проверки закрывающего чека уточните в Т-Банке доступность SendClosingReceipt на этом терминале.';
        }
        return self::CASHBOX_MESSAGE;
    }

    public static function needsReview(string $state): bool
    {
        return preg_match('/^review:[0-9a-f]{32}$/D', $state) === 1;
    }

    // Both entry points hold the same payment lock. The conditional write also protects stale requests.
    private static function transition($db, string $paymentId, string $from, string $to, bool $sent, $marking = null, $refundReceipt = null, ?string $reference = null, bool $wasSent = false): bool
    {
        $sets = "`closing_receipt_state` = '" . $db->escape($to) . "', `closing_receipt_sent` = '" . (int)$sent . "', `date_modified` = NOW()";
        if ($marking !== null) {
            $sets .= ", `marking_data` = '" . $db->escape($marking) . "'";
        }
        if ($refundReceipt !== null) {
            $sets .= ", `closing_refund_receipt` = '" . $db->escape($refundReceipt) . "'";
        }
        if ($reference !== null) {
            $sets .= ", `closing_receipt_ref` = '" . $db->escape($reference) . "'";
        }
        $db->query("UPDATE `" . DB_PREFIX . "tbank_transaction` SET " . $sets
            . " WHERE `payment_id` = '" . $db->escape($paymentId) . "' AND `closing_receipt_sent` = " . (int)$wasSent
            . " AND `closing_receipt_state` = '" . $db->escape($from) . "'");
        return $db->countAffected() === 1;
    }

    public static function deliver($db, $api, array $tx, array $receipt, bool $automatic, array $marking = [], array $registration = []): array
    {
        $state = (string)($tx['closing_receipt_state'] ?? '');
        if (!empty($tx['closing_receipt_sent'])) {
            return ['Success' => false, 'receipt_outcome' => 'stale', 'Message' => 'Закрывающий чек уже отправлен.'];
        }
        if (self::needsReview($state)) {
            return ['Success' => false, 'receipt_outcome' => 'review', 'Message' => self::REVIEW_MESSAGE];
        }
        if ($state !== '' && ($automatic || !in_array($state, ['cashbox_missing', 'manual_retry'], true))) {
            return ['Success' => false, 'receipt_outcome' => 'stale', 'Message' => 'Для этого платежа требуется ручная проверка в карточке заказа.'];
        }

        $paymentId = (string)$tx['payment_id'];
        $attempt = 'review:' . bin2hex(random_bytes(16));
        $markingJson = $marking ? json_encode($marking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        if ($markingJson === false || !self::transition($db, $paymentId, $state, $attempt, false, $markingJson, TbankReceiptBuilder::refundSnapshot($receipt), substr($attempt, 7))) {
            return ['Success' => false, 'receipt_outcome' => 'stale', 'Message' => 'Состояние чека изменилось. Обновите карточку заказа и проверьте результат.'];
        }

        try {
            $response = \OpenCarter\Tbank\Provider\Bank::forClient($api)->port('close')->close($paymentId, $receipt);
        } catch (\Throwable $e) {
            return ['Success' => false, 'receipt_outcome' => 'review', 'Message' => self::REVIEW_MESSAGE];
        }
        $code = isset($response['ErrorCode']) && is_scalar($response['ErrorCode']) ? (string)$response['ErrorCode'] : '';
        $identityMatches = !isset($response['PaymentId']) || (is_scalar($response['PaymentId']) && (string)$response['PaymentId'] === $paymentId);
        $http = (int)($response['_http_status'] ?? 200);
        $validResponse = empty($response['_transport_error']) && $identityMatches && $http >= 200 && $http < 600;
        if ($validResponse && $http < 300 && ($response['Success'] ?? null) === true && $code === '0') {
            if (self::transition($db, $paymentId, $attempt, 'accepted', true)) {
                return ['Success' => true, 'receipt_outcome' => 'accepted', 'ErrorCode' => '0'];
            }
        } elseif ($validResponse && ($http < 300 || $http >= 400) && ($response['Success'] ?? null) === false) {
            $reason = (is_string($response['Message'] ?? null) ? $response['Message'] : '')
                . ' ' . (is_string($response['Details'] ?? null) ? $response['Details'] : '');
            // Only a tested, definitive refusal allows correcting the codes and submitting again.
            if ($registration && $http < 500 && $code === $registration['denied_code']
                && ($response['Message'] ?? '') === $registration['denied_message']
                && self::transition($db, $paymentId, $attempt, 'manual_retry', false)) {
                return ['Success' => false, 'receipt_outcome' => 'mark_denied', 'ErrorCode' => $code,
                    'Message' => 'Касса запретила продажу маркированного товара. Чек не зарегистрирован. Проверьте коды на упаковках перед повторной отправкой.'];
            }
            if ($code === '315' || ($code === '9999' && stripos($reason, 'rs.cashbox.not.found') !== false)) {
                if (self::transition($db, $paymentId, $attempt, 'cashbox_missing', false)) {
                    return ['Success' => false, 'ErrorCode' => $code, 'receipt_outcome' => 'cashbox_missing', 'Message' => self::cashboxMessage($tx)];
                }
            }
        }
        // A timeout, an unexpected answer, or a duplicate may follow acceptance. Keep the durable attempt for reconciliation.
        return ['Success' => false, 'ErrorCode' => $validResponse && ($response['Success'] ?? null) === false ? $code : '', 'receipt_outcome' => 'review', 'Message' => self::REVIEW_MESSAGE];
    }

    public static function canResolve(array $tx): bool
    {
        $state = (string)($tx['closing_receipt_state'] ?? '');
        return self::needsReview($state) || in_array($state, ['accepted', 'accepted_review'], true);
    }

    public static function reviewKey(array $tx): string
    {
        return hash('sha256', serialize([
            $tx['payment_id'], $tx['closing_receipt_state'] ?? '', $tx['closing_receipt_ref'] ?? '',
            $tx['fiscal_evidence_json'] ?? '', !empty($tx['closing_receipt_sent']),
        ]));
    }

    /** Notifications identify the payment, but do not identify our closing-receipt attempt. */
    public static function recordEvidence($db, array $tx, array $details): void
    {
        $history = json_decode((string)($tx['fiscal_evidence_json'] ?? ''), true);
        $history = is_array($history) ? $history : [];
        $id = hash('sha256', json_encode($details));
        if (isset($history[$id])) {
            return;
        }

        $history[$id] = $details;
        $failure = ($details['Success'] ?? null) === false
            || (isset($details['ErrorCode']) && $details['ErrorCode'] !== '0');
        $state = (string)($tx['closing_receipt_state'] ?? '');
        $next = $failure && $state === 'accepted' ? 'accepted_review' : $state;
        $db->query("UPDATE `" . DB_PREFIX . "tbank_transaction` SET `fiscal_evidence_json` = '"
            . $db->escape(json_encode(array_slice($history, -24, null, true))) . "', `closing_receipt_state` = '"
            . $db->escape($next) . "' WHERE `payment_id` = '" . $db->escape((string)$tx['payment_id']) . "'");
    }

    public static function evidenceLabel(array $tx, bool $errorsOnly = false): string
    {
        $history = json_decode((string)($tx['fiscal_evidence_json'] ?? ''), true);
        if (!is_array($history) || !$history) {
            return '';
        }
        $latest = end($history);
        if (($latest['Success'] ?? null) === false
            || (isset($latest['ErrorCode']) && $latest['ErrorCode'] !== '0')) {
            return 'Последнее уведомление о чеках: ошибка' . (isset($latest['ErrorCode']) ? ' ' . $latest['ErrorCode'] : '') . '.';
        }
        if (!$errorsOnly && !empty($latest['FiscalDocumentNumber'])) {
            return 'Последнее уведомление о чеках: ФД ' . $latest['FiscalDocumentNumber']
                . (!empty($latest['FiscalDocumentAttribute']) ? ', ФП ' . $latest['FiscalDocumentAttribute'] : '') . '.';
        }
        return '';
    }

    public static function pendingVerification(array $tx): bool
    {
        return in_array((string)($tx['closing_receipt_state'] ?? ''), ['accepted', 'accepted_review'], true);
    }

    public static function resolve($db, array $tx, string $attempt, string $outcome): bool
    {
        if (!self::canResolve($tx) || !hash_equals(self::reviewKey($tx), $attempt)
            || !in_array($outcome, ['found', 'absent'], true)) {
            return false;
        }
        $found = $outcome === 'found';
        return self::transition($db, (string)$tx['payment_id'], (string)$tx['closing_receipt_state'],
            $found ? 'verified' : 'manual_retry', $found, null, null, null, !empty($tx['closing_receipt_sent']));
    }
}
