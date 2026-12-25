<?php
namespace OpenCarter\Acquiring\Core;

/** Deterministic proportional allocation with per-line lower bounds. */
final class Allocation
{
    public static function distribute(array $weights, array $floors, int $targetTotal, array $tieKeys = []): array
    {
        $n = count($weights);
        if ($n === 0) {
            return [];
        }

        $sumWeights = 0;
        $sumFloors  = 0;
        foreach ($weights as $i => $w) {
            $sumWeights += max(0, (int)$w);
            $sumFloors  += max(1, (int)($floors[$i] ?? 1));
        }

        // If targetTotal is strictly below the mathematical minimum sum of unit floors,
        // fall back to naive proportional so validateReceiptTotals() rejects it with a clear explanation.
        if ($targetTotal < $sumFloors) {
            $ratio = $sumWeights > 0 ? ($targetTotal / $sumWeights) : 1.0;
            $out   = [];
            foreach ($weights as $i => $w) {
                $out[$i] = max(1, (int)round(max(0, (int)$w) * $ratio));
            }
            return $out;
        }

        if ($targetTotal === $sumFloors) {
            $out = [];
            foreach ($weights as $i => $_) {
                $out[$i] = max(1, (int)($floors[$i] ?? 1));
            }
            return $out;
        }

        // Water-filling projection onto {x_i >= floor_i, sum(x_i) = targetTotal}.
        // Evaluates ALL active items in each pass against the immutable $passPool snapshot so
        // the resulting allocation is 100% invariant to item permutation!
        $fixed   = [];
        $active  = array_keys($weights);
        $remPool = $targetTotal;

        while (!empty($active)) {
            $activeWeightSum = 0;
            foreach ($active as $idx) {
                $activeWeightSum += max(0, (int)$weights[$idx]);
            }

            $passPool        = $remPool;
            $activeCount     = count($active);
            $clampedFloorSum = 0;
            $clampedAny      = false;
            $nextActive      = [];

            foreach ($active as $idx) {
                $floor = max(1, (int)($floors[$idx] ?? 1));
                $w     = max(0, (int)$weights[$idx]);
                $ideal = $activeWeightSum > 0
                    ? ($passPool * ($w / $activeWeightSum))
                    : ($passPool / $activeCount);
                if ($ideal < ($floor - 1e-9)) {
                    $fixed[$idx]      = $floor;
                    $clampedFloorSum += $floor;
                    $clampedAny       = true;
                } else {
                    $nextActive[] = $idx;
                }
            }

            if (!$clampedAny) {
                break;
            }
            $remPool -= $clampedFloorSum;
            $active   = $nextActive;
        }

        // Distribute remaining $remPool across unclamped active items using Largest Remainder respecting floors
        $result = $fixed;
        if (!empty($active)) {
            $activeWeightSum = 0;
            foreach ($active as $idx) {
                $activeWeightSum += max(0, (int)$weights[$idx]);
            }

            $fracs = [];
            $used  = 0;
            foreach ($active as $idx) {
                $floor = max(1, (int)($floors[$idx] ?? 1));
                $w     = max(0, (int)$weights[$idx]);
                $exact = $activeWeightSum > 0
                    ? ($remPool * ($w / $activeWeightSum))
                    : ($remPool / count($active));
                $base  = max($floor, (int)floor($exact + 1e-12));
                $result[$idx] = $base;
                $used        += $base;
                $fracs[$idx]  = $exact - $base;
            }

            $leftover = $remPool - $used;
            if ($leftover > 0) {
                $order = $active;
                usort($order, static function ($a, $b) use ($fracs, $weights, $floors, $tieKeys) {
                    $fa = $fracs[$a] ?? 0.0;
                    $fb = $fracs[$b] ?? 0.0;
                    if (abs($fb - $fa) > 1e-12) {
                        return ($fb > $fa) ? 1 : -1;
                    }
                    $wCmp = ((int)$weights[$b]) <=> ((int)$weights[$a]);
                    if ($wCmp !== 0) {
                        return $wCmp;
                    }
                    $fCmp = ((int)($floors[$b] ?? 1)) <=> ((int)($floors[$a] ?? 1));
                    if ($fCmp !== 0) {
                        return $fCmp;
                    }
                    $tkCmp = strcmp((string)($tieKeys[$a] ?? ''), (string)($tieKeys[$b] ?? ''));
                    if ($tkCmp !== 0) {
                        return $tkCmp;
                    }
                    return (string)$a <=> (string)$b;
                });
                $cnt = count($order);
                for ($k = 0; $k < $leftover; $k++) {
                    $pick = $order[$k % $cnt];
                    $result[$pick]++;
                }
            } elseif ($leftover < 0) {
                // Rare rounding overshoot when floor clamp bumped a value up: trim from largest surplus lines
                $order = $active;
                usort($order, static function ($a, $b) use ($result, $floors, $weights, $tieKeys) {
                    $sa = ($result[$a] ?? 0) - max(1, (int)($floors[$a] ?? 1));
                    $sb = ($result[$b] ?? 0) - max(1, (int)($floors[$b] ?? 1));
                    if ($sb !== $sa) {
                        return $sb <=> $sa;
                    }
                    $wCmp = ((int)$weights[$b]) <=> ((int)$weights[$a]);
                    if ($wCmp !== 0) {
                        return $wCmp;
                    }
                    $tkCmp = strcmp((string)($tieKeys[$a] ?? ''), (string)($tieKeys[$b] ?? ''));
                    if ($tkCmp !== 0) {
                        return $tkCmp;
                    }
                    return (string)$a <=> (string)$b;
                });
                $needTrim = -$leftover;
                foreach ($order as $idx) {
                    if ($needTrim <= 0) {
                        break;
                    }
                    $floor = max(1, (int)($floors[$idx] ?? 1));
                    $avail = max(0, ($result[$idx] ?? 0) - $floor);
                    if ($avail <= 0) {
                        continue;
                    }
                    $take = min($avail, $needTrim);
                    $result[$idx] -= $take;
                    $needTrim     -= $take;
                }
            }
        }

        // Preserve input key ordering consistently
        $ordered = [];
        foreach (array_keys($weights) as $idx) {
            $ordered[$idx] = (int)($result[$idx] ?? max(1, (int)($floors[$idx] ?? 1)));
        }
        return $ordered;
    }
}
