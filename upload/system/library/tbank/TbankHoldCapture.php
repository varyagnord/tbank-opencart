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
        $result = \OpenCarter\Tbank\Provider\Bank::adjust(
            $api, $model, $tx, 'capture',
            new \OpenCarter\Acquiring\Core\Adjustment($id, $amount < $original ? $amount : null, $receipt), $amount
        );
        if ($result->state() === \OpenCarter\Acquiring\Core\AdjustmentResult::REJECTED) {
            return $result->evidence();
        }
        if ($result->state() !== \OpenCarter\Acquiring\Core\AdjustmentResult::ACCEPTED) {
            return ['Success' => false, 'error' => 'Банк не подтвердил результат списания. Сверьте платёж перед повторной операцией.',
                'reconcile_required' => true];
        }
        $model->updateTransaction($id, $captured);
        return $result->evidence();
    }
}
