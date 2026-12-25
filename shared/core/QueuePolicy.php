<?php
namespace OpenCarter\Acquiring\Core;

final class QueuePolicy
{
    /**
     * Exponential backoff intervals (in seconds) for stuck reconcile_required=1 rows
     * so unresponsive bank reconciliations back off smoothly instead of hammering GetState every Cron tick.
     */
    public static function computeReconcileBackoffSeconds(int $attempts): int
    {
        $schedule = [120, 300, 900, 1800, 3600];
        $idx      = max(0, min(count($schedule) - 1, $attempts));
        return $schedule[$idx];
    }

    /**
     * Computes fair 4-bucket batch quotas for Cron synchronization so neither stuck reconcile_required rows
     * NOR a backlog of CONFIRMING/REVERSING/REFUNDING rows can ever starve fresh checkout payments (NEW, FORM_SHOWED, AUTHORIZING, 3DS_*).
     *
     * @return array{fresh: int, inflight: int, secondary: int, reconcile: int}
     */
    public static function computeQueueBucketQuotas(int $totalLimit): array
    {
        $limit = max(1, $totalLimit);
        if ($limit === 1) {
            return ['fresh' => 1, 'inflight' => 0, 'secondary' => 0, 'reconcile' => 0];
        }
        if ($limit === 2) {
            return ['fresh' => 1, 'inflight' => 1, 'secondary' => 0, 'reconcile' => 0];
        }
        if ($limit === 3) {
            return ['fresh' => 1, 'inflight' => 1, 'secondary' => 0, 'reconcile' => 1];
        }
        $fresh     = max(1, (int)ceil($limit * 0.35));
        $inflight  = max(1, (int)floor($limit * 0.30));
        $reconcile = max(1, (int)floor($limit * 0.20));
        $secondary = max(0, $limit - $fresh - $inflight - $reconcile);
        return [
            'fresh'     => $fresh,
            'inflight'  => $inflight,
            'secondary' => $secondary,
            'reconcile' => $reconcile,
        ];
    }
}
