<?php
namespace OpenCarter\Acquiring\Core;
/** One code per unit, or one code for a single explicitly specified fraction. */
final class MarkQuantity
{
    public static function matches($quantity, array $entry)
    {
        $qty = (float)$quantity;
        if ($qty <= 0 || count($entry['codes'] ?? []) !== (int)ceil($qty)) return false;
        $num = $entry['numerator'] ?? 0;
        $den = $entry['denominator'] ?? 0;
        if (!is_int($num) || !is_int($den)) return false;
        if ($qty === floor($qty)) return $num === 0 && $den === 0;
        return $qty < 1 && $num > 0 && $num < $den && abs($num / $den - $qty) <= 0.00001;
    }
}
