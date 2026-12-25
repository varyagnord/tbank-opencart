<?php
namespace OpenCarter\Acquiring\Core;

/** Only decide on the bank phase here. Fiscal, store and operator checks remain mandatory. */
final class PaymentPolicy
{
    public static function channels(array $thresholds, array $enabled, $amount)
    {
        $result = [];
        foreach ($thresholds as $code => $minimum) {
            $result[$code] = !empty($enabled[$code]) && ($amount === null || $amount >= $minimum);
        }
        return $result;
    }

    public static function actions(Provider $provider, $phase)
    {
        $actions = [];
        foreach (['capture', 'release', 'refund'] as $action) {
            $actions[$action] = $provider->decision($action, $phase) === 'allowed';
        }
        return $actions;
    }

    /** A replay can still advance a partial refund or resume interrupted stock work. */
    public static function applied(array $snapshot, $state, $confirmed, $returned, $blocked = false)
    {
        return !$blocked && empty($snapshot['reconcile_required'])
            && trim((string)($snapshot['order_sync_progress'] ?? '')) === ''
            && strtoupper((string)($snapshot['order_sync_status'] ?? '')) === $state
            && (int)($snapshot['order_sync_confirmed'] ?? 0) === $confirmed
            && (int)($snapshot['order_sync_refunded'] ?? 0) === $returned;
    }

    public static function limits($initial, $confirmed, $used)
    {
        $base = $confirmed > 0 && $confirmed <= $initial ? $confirmed : $initial;
        return ['base' => $base, 'remaining' => max(0, $base - $used)];
    }
}
