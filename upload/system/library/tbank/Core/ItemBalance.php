<?php
namespace OpenCarter\Acquiring\Core;

/** Stable item identities, partial capture, selection and remaining quantities in minor units. */
abstract class ItemBalance
{
    /** Return only unchanged prices and identities present in both orders, bounded by the hold. */
    public static function commonBasket(array $held, array $current): array
    {
        $rows = array_column($current['items'], null, 'order_product_id');
        $selected = $held;
        $selected['items'] = [];
        foreach ($held['items'] as $row) {
            $other = $rows[$row['order_product_id']] ?? null;
            if ($other === null || $row['name'] !== $other['name'] || ($row['model'] ?? '') !== ($other['model'] ?? '')
                || ($row['identity'] ?? '') !== ($other['identity'] ?? '')) {
                continue;
            }
            $quantity = min((float)$row['quantity'], (float)$other['quantity']);
            $heldAmount = (int)round($row['line_total_kop'] * $quantity / $row['quantity']);
            $actual = (int)round($other['line_total_kop'] * $quantity / $other['quantity']);
            if ($actual > 0 && $actual === $heldAmount) {
                $row['quantity'] = $quantity;
                $row['line_total_kop'] = $actual;
                $row['unit_price_kop'] = max(1, (int)round($actual / $quantity));
                $selected['items'][] = $row;
            }
        }
        foreach (['shipping', 'fee'] as $key) {
            if ($current[$key]['amount_kop'] !== $held[$key]['amount_kop'] || $current[$key]['title'] !== $held[$key]['title']) {
                $selected[$key]['available'] = false;
                $selected[$key]['amount_kop'] = 0;
            }
        }
        return $selected;
    }

    /** The hold ledger is scoped to the original basket and the exact amount already released. */
    public static function heldBasket(array $tx, array $original, int $remaining): ?array
    {
        $amount = (int)$tx['amount'];
        if ($remaining <= 0 || $remaining > $amount || self::total($original) !== $amount
            || ($remaining === $amount && ($tx['status'] ?? '') === 'PARTIAL_REVERSED')) {
            return null;
        }
        return self::remaining($original, 'hold', $amount - $remaining, $tx['refund_balance_json'] ?? null);
    }

    /** Save the actual net line amounts, including the last kopek left after prior partial releases. */
    public static function captureSnapshot(array $basket): string
    {
        $amounts = self::amounts($basket);
        $items = array_column($basket['items'], 'quantity', 'order_product_id');
        $snapshot = json_encode(['mode' => 'items', 'items' => $items, 'include_shipping' => $amounts['shipping'] > 0,
            'include_fee' => $amounts['fee'] > 0, 'amount_kop' => self::total($basket), 'breakdown' => $basket],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($snapshot === false) {
            throw new \RuntimeException('Не удалось сохранить состав подтверждаемого холда.');
        }
        return $snapshot;
    }

    /** Older itemized captures have quantities only. Use them if they still reproduce the captured amount. */
    public static function capturedBasket(array $tx, array $original): ?array
    {
        $saved = json_decode((string)($tx['confirmed_items_json'] ?? ''), true);
        $captured = (int)($tx['confirmed_amount'] ?? 0);
        if (($saved['mode'] ?? '') !== 'items' || !is_array($saved['items'] ?? null) || $captured <= 0) {
            return null;
        }
        $basket = $saved['breakdown'] ?? null;
        if ($basket === null) {
            $basket = self::select($original, $saved['items'], !empty($saved['include_shipping']), !empty($saved['include_fee']));
        }
        return is_array($basket) && is_array($basket['items'] ?? null)
            && isset($basket['shipping']['amount_kop'], $basket['fee']['amount_kop'])
            && self::total($basket) === $captured ? $basket : null;
    }

    public static function total(array $breakdown): int
    {
        return array_sum(array_column($breakdown['items'], 'line_total_kop'))
            + (int)$breakdown['shipping']['amount_kop'] + (int)$breakdown['fee']['amount_kop'];
    }

    /**
     * The same selection builds the bank amount, the receipt and the saved item balance.
     * A stale selection must fail as a whole, including shipping and fee checkboxes.
     */
    public static function select(array $available, array $quantities, bool $shipping, bool $fee): ?array
    {
        $selection = $available;
        $selection['items'] = [];
        foreach ($available['items'] as $row) {
            $id = (int)$row['order_product_id'];
            if (!isset($quantities[$id])) {
                continue;
            }
            $quantity = (float)$quantities[$id];
            $limit = (float)$row['quantity'];
            if (!is_finite($quantity) || $quantity <= 0.0001 || $quantity > $limit + 0.0000001) {
                return null;
            }
            if ((!empty($row['mark_code']) && $quantity !== $limit)
                || (in_array($row['measurement_unit'] ?? '', ['шт', '0'], true) && floor($limit) === $limit && floor($quantity) !== $quantity)) {
                return null;
            }
            unset($quantities[$id]);
            $row['quantity'] = min($quantity, $limit);
            $row['line_total_kop'] = max(1, (int)round($row['line_total_kop'] * $row['quantity'] / $limit));
            $selection['items'][] = $row;
        }
        if ($quantities || ($shipping && empty($available['shipping']['available'])) || ($fee && empty($available['fee']['available']))) {
            return null;
        }
        foreach (['shipping' => $shipping, 'fee' => $fee] as $key => $included) {
            if (!$included) {
                $selection[$key]['available'] = false;
                $selection[$key]['amount_kop'] = 0;
            }
        }
        return $selection;
    }

    /**
     * A null result means the bank balance does not identify which lines were returned.
     * This covers older transactions, external refunds and amount-only compensation.
     */
    public static function remaining(array $paid, string $kind, int $bankRefunded, ?string $stored): ?array
    {
        if ($bankRefunded === 0 && ($stored === null || $stored === '')) {
            return $paid;
        }
        $saved = json_decode((string)$stored, true);
        if (!is_array($saved) || ($saved['basis'] ?? '') !== self::fingerprint($paid, $kind)
            || ($saved['refunded_kop'] ?? -1) !== $bankRefunded
            || !is_array($saved['balance']['items'] ?? null)) {
            return null;
        }

        $balance = $saved['balance'];
        $remaining = $paid;
        $remaining['items'] = [];
        foreach ($paid['items'] as $row) {
            $id = (int)$row['order_product_id'];
            $values = $balance['items'][$id] ?? [0, 0];
            if (!is_array($values) || array_keys($values) !== [0, 1] || !is_numeric($values[0]) || !is_int($values[1])) {
                return null;
            }
            $quantity = (float)$values[0];
            $amount = $values[1];
            if (!is_finite($quantity) || $quantity < 0 || $quantity > (float)$row['quantity'] || $amount < 0
                || $amount > $row['line_total_kop'] || ($amount > 0 && $quantity <= 0.0001)) {
                return null;
            }
            if ($amount > 0) {
                $row['quantity'] = $quantity;
                $row['line_total_kop'] = $amount;
                $row['unit_price_kop'] = max(1, (int)round($amount / $quantity));
                $remaining['items'][] = $row;
            }
        }
        foreach (['shipping', 'fee'] as $key) {
            $amount = $balance[$key] ?? null;
            if (!is_int($amount) || $amount < 0 || $amount > $paid[$key]['amount_kop']) {
                return null;
            }
            $remaining[$key]['amount_kop'] = $amount;
            $remaining[$key]['available'] = $amount > 0;
        }
        return self::total($paid) - self::total($remaining) === $bankRefunded ? $remaining : null;
    }

    public static function record(array $paid, string $kind, array $available, array $selected, int $bankRefunded): string
    {
        $balance = self::amounts($available);
        $returned = self::amounts($selected);
        foreach ($returned['items'] as $id => $values) {
            $balance['items'][$id][0] = round($balance['items'][$id][0] - $values[0], 8);
            $balance['items'][$id][1] -= $values[1];
            if ($balance['items'][$id][1] === 0) {
                unset($balance['items'][$id]);
            }
        }
        $balance['shipping'] -= $returned['shipping'];
        $balance['fee'] -= $returned['fee'];
        return (string)json_encode([
            'basis' => self::fingerprint($paid, $kind),
            'refunded_kop' => $bankRefunded,
            'balance' => $balance,
        ]);
    }

    private static function fingerprint(array $paid, string $kind): string
    {
        $amounts = self::amounts($paid);
        ksort($amounts['items']);
        return hash('sha256', (string)json_encode([$kind, $amounts]));
    }

    private static function amounts(array $breakdown): array
    {
        $items = [];
        foreach ($breakdown['items'] as $row) {
            $items[(int)$row['order_product_id']] = [(float)$row['quantity'], (int)$row['line_total_kop']];
        }
        return [
            'items' => $items,
            'shipping' => (int)$breakdown['shipping']['amount_kop'],
            'fee' => (int)$breakdown['fee']['amount_kop'],
        ];
    }
}
