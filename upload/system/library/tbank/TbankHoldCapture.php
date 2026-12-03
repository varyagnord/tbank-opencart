<?php

/** Runs under the caller's per-payment lock, shared with webhook and cron reconciliation. */
final class TbankHoldCapture
{
    public static function submit($model, TbankApi $api, array $tx, int $amount, ?array $receipt, string $items): array
    {
        if (!TbankApi::hasHoldAccounting($tx)) {
            throw new \RuntimeException(TbankApi::HOLD_SCHEMA_MESSAGE);
        }
        $id = (string)$tx['payment_id'];
        $original = (int)$tx['amount'];
        if ($amount <= 0 || $amount > $original ||
            ($receipt !== null && !TbankReceiptBuilder::validateReceiptTotals($receipt, $amount)['valid'])) {
            throw new \RuntimeException('Состав чека списания не соответствует подтверждаемой сумме.');
        }
        $captured = [
            'status' => 'CONFIRMED',
            'confirmed_items_json' => $items,
            'fiscal_receipt_json' => TbankReceiptBuilder::snapshotAfterConfirm($tx, $receipt),
            'sale_refund_receipt' => $receipt === null ? ($tx['sale_refund_receipt'] ?? null) : TbankReceiptBuilder::refundSnapshot($receipt),
            'capture_receipt_review' => 0,
            'reconcile_required' => 0,
        ] + TbankApi::captureAccounting($tx, $amount, true);
        // Persist before the request. After a lost response GetState determines if a retry is possible.
        // Keep the original receipt intact until an attributable capture has actually succeeded.
        $model->updateTransaction($id, ['reconcile_required' => 1]);
        $res = $api->confirm($id, $amount < $original ? $amount : null, $receipt);
        $uncertain = !empty($res['_transport_error']) || ($res['ErrorCode'] ?? '') === 'INVALID_JSON'
            || (isset($res['PaymentId']) && (string)$res['PaymentId'] !== $id)
            || (isset($res['TerminalKey']) && isset($tx['terminal_key']) && (string)$res['TerminalKey'] !== (string)$tx['terminal_key']);
        if (($res['Success'] ?? null) === false && !$uncertain && isset($res['ErrorCode']) && (string)$res['ErrorCode'] !== '0') {
            $model->updateTransaction($id, ['reconcile_required' => 0]);
            return $res;
        }
        if ($uncertain || ($res['Success'] ?? null) !== true || ($res['Status'] ?? '') !== 'CONFIRMED'
            || (string)($res['ErrorCode'] ?? '0') !== '0'
            || (isset($res['Amount']) && (string)$res['Amount'] !== (string)$amount)
            || (isset($res['NewAmount']) && (string)$res['NewAmount'] !== (string)$amount)) {
            return ['Success' => false, 'error' => 'Банк не подтвердил результат списания. Сверьте платёж перед повторной операцией.',
                'reconcile_required' => true];
        }
        $model->updateTransaction($id, $captured);
        return $res;
    }
}
