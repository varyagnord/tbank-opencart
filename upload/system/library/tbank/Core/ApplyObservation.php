<?php
namespace OpenCarter\Acquiring\Core;

/** Same normalized snapshot for the browser, notifications, admin actions and CLI workers. */
final class Settlement
{
    private $state;
    private $confirmed;
    private $returned;

    public function __construct($state, $confirmed, $returned)
    {
        $this->state = $state;
        $this->confirmed = $confirmed;
        $this->returned = $returned;
    }

    public function equals(Settlement $other)
    {
        return $this->state === $other->state
            && $this->confirmed === $other->confirmed && $this->returned === $other->returned;
    }

    public static function planKey($state, $target, $confirmed, $returned)
    {
        return strtoupper(trim($state)) . ':' . (int)$target . ':' . (int)$confirmed . ':' . (int)$returned;
    }

    /** Execute under the payment lock. Only explicit success may retire the recovery marker. */
    public function apply(callable $effects, callable $checkpoint, $conflict = false, $tracked = true)
    {
        if (!$tracked) return true;
        if ($effects() !== true) return false;
        if ($conflict) return true;
        return $checkpoint($this->state, $this->confirmed, $this->returned) !== false;
    }

    public function recorded(array $row)
    {
        return PaymentPolicy::applied($row, $this->state, $this->confirmed, $this->returned);
    }
}

final class ApplyObservation
{
    /** A conflict must reach the review path even if balances match. */
    public static function needsWork(array $row, Settlement $before, Settlement $after,
        $conflict, $tracked = true, $hasCheckpoint = true)
    {
        if ($conflict || !$before->equals($after)) return true;
        if (!$tracked) return false;
        if ($hasCheckpoint) return !$after->recorded($row);
        return !empty($row['reconcile_required']) || trim((string)($row['order_sync_progress'] ?? '')) !== '';
    }
}
