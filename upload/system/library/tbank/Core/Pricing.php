<?php
namespace OpenCarter\Acquiring\Core;

/** Exactly the same quote for checkout, saved-card charges and the receipt preview. */
final class Pricing
{
    public static function quote($full, $mode, array $totals, $rate, $percent, $fixed, $minimum = 100)
    {
        $base = $full;
        $note = '';
        if ($mode === 'without_shipping') {
            $shipping = 0;
            foreach ($totals as $row) {
                if (($row['code'] ?? '') === 'shipping') {
                    $shipping += (int)round((float)($row['value'] ?? 0) * $rate * 100);
                }
            }
            if ($shipping > 0 && $full > $shipping) {
                $base = max($minimum, $full - $shipping);
                $note = 'Без учёта стоимости доставки';
            }
        } elseif ($mode === 'percent') {
            $percent = max(1.0, min(100.0, $percent));
            $base = max($minimum, (int)round($full * ($percent / 100.0)));
            if ($percent < 99.99) {
                $note = 'Предоплата ' . rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.') . '%';
            }
        } elseif ($mode === 'fixed') {
            $base = min($full, max($minimum, (int)round($fixed * 100)));
            if ($base < $full) $note = 'Фиксированная предоплата';
        }
        return ['amount' => min($base, $full), 'note' => $note];
    }
}
