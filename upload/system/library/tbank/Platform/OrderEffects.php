<?php
namespace OpenCarter\Tbank\Platform;

use OpenCarter\Acquiring\Core\Settlement;

final class OrderEffects
{
    /** OpenCart models signal failure by exception. Keep the existing lock until the checkpoint succeeds. */
    public static function apply($model, $id, $state, $confirmed, $returned, callable $effects)
    {
        $settlement = new Settlement($state, $confirmed, $returned);
        $ok = $settlement->apply(static function () use ($effects) {
            return $effects() !== false;
        }, static function ($status, $paid, $refunded) use ($model, $id) {
            return $model->markOrderSyncCompleted($id, $status, $paid, $refunded);
        });
        if (!$ok) throw new \RuntimeException('Не удалось завершить синхронизацию заказа.');
    }
}
