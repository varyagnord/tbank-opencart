<?php

/** Manager-facing outcome of one payment attempt, including its fiscal follow-up. */
final class TbankPaymentState
{
    public static function describe(array $tx, ?bool $prepayment, bool $closingBlocked, bool $orderStopped, bool $awaitingTrigger): array
    {
        $status = strtoupper(trim((string)($tx['status'] ?? '')));
        if (!empty($tx['reconcile_required']) || !empty($tx['has_pending_sync']) || !empty($tx['admin_refunded_pending'])
            || ($tx['amount_mode'] ?? '') === 'unverified_webhook') {
            return ['attention', 'Требуется сверка платежа'];
        }
        if ($status === 'CONFIRMED' && (int)($tx['refunded_amount'] ?? 0) > 0) {
            return ['attention', 'Сверить сумму возврата'];
        }
        if (!empty($tx['closing_review']) && !in_array($tx['closing_receipt_state'] ?? '', ['accepted', 'accepted_review'], true)) {
            return ['attention', $status === 'CONFIRMED' ? 'Оплачено · сверить чек в кассе' : 'Сверить чек в кассе'];
        }

        $terminal = [
            'REFUNDED' => 'Полный возврат', 'REVERSED' => 'Холд отменён',
            'CANCELED' => 'Платёж отменён', 'REJECTED' => 'Оплата отклонена',
            'DEADLINE_EXPIRED' => 'Срок оплаты истёк', 'ATTEMPTS_EXPIRED' => 'Попытки исчерпаны',
        ];
        if (isset($terminal[$status])) {
            return ['negative', $terminal[$status]];
        }
        if ($status === 'REFUNDING' || $status === 'REVERSING') {
            return ['pending', $status === 'REFUNDING' ? 'Возврат в обработке' : 'Снятие холда в обработке'];
        }
        if ($orderStopped) {
            return ['attention', 'Сверить платёж со статусом заказа'];
        }
        if (!empty($tx['capture_receipt_review'])) {
            return ['attention', 'Сверить состав чека'];
        }

        if ($status === 'CONFIRMED' || $status === 'PARTIAL_REFUNDED') {
            $sent = !empty($tx['closing_receipt_sent']);
            $state = (string)($tx['closing_receipt_state'] ?? '');
            if (in_array($state, ['accepted', 'accepted_review'], true)) {
                return $state === 'accepted'
                    ? ['pending', 'Чек принят · ждёт подтверждения']
                    : ['attention', 'Ошибка фискализации · нужна сверка'];
            }
            if (!$sent && $state === 'cashbox_missing') {
                return ['attention', $status === 'CONFIRMED' ? 'Оплачено · проверить подключение кассы' : 'Частичный возврат · проверить подключение кассы'];
            }
            if ($status === 'PARTIAL_REFUNDED') {
                return !$sent && $prepayment !== false
                    ? ['attention', 'Частичный возврат · сверить зачёт']
                    : ['negative', 'Частичный возврат'];
            }
            if ($sent) {
                return ['complete', $state === 'verified' ? 'Оплачено · чек подтверждён' : 'Оплачено · чек отправлен'];
            }
            if ($state === 'manual_retry') {
                return ['attention', 'Оплачено · повторить отправку чека'];
            }
            if ($closingBlocked || $prepayment === null) {
                return ['attention', 'Оплачено · сверить исходный чек'];
            }
            if ($prepayment && $awaitingTrigger) {
                return ['pending', 'Оплачено · чек отправится по статусу заказа'];
            }
            if ($prepayment) {
                return ['attention', !empty($tx['needs_closing']) ? 'Оплачено · нужен закрывающий чек' : 'Оплачено · проверить зачёт в кассе'];
            }
            return ['complete', 'Оплачено'];
        }

        if ($status === 'PARTIAL_REVERSED' || ($status === 'AUTHORIZED' && ($tx['pay_type'] ?? '') === 'T')) {
            if (!empty($tx['hold_info']['is_expired'])) {
                return ['attention', 'Проверить срок холда'];
            }
            if ($awaitingTrigger && empty($tx['hold_info']['is_expiring_soon'])) {
                return ['pending', 'Списание по статусу заказа'];
            }
            return ['attention', $status === 'PARTIAL_REVERSED' ? 'Остаток на холде' : 'Холд ожидает списания'];
        }
        $pending = [
            'NEW' => 'Ожидает оплаты', 'FORM_SHOWED' => 'Ожидает оплаты', 'AUTHORIZING' => 'Проверка оплаты',
            '3DS_CHECKING' => 'Проверка 3-D Secure', '3DS_CHECKED' => 'Проверка оплаты',
            'AUTHORIZED' => 'Ожидает списания', 'CONFIRMING' => 'Списание в обработке',
        ];
        return isset($pending[$status]) ? ['pending', $pending[$status]] : ['attention', 'Сверить статус платежа'];
    }
}
