<?php

require_once __DIR__ . '/TbankOperations.php';

/** Versioned payment links use an installation key separate from merchant credentials. */
final class TbankPayLinks
{
    private $operations;

    public function __construct($db)
    {
        $this->operations = new TbankOperations($db);
    }

    private static function identity(array $order): string
    {
        return (int)$order['order_id'] . '|' . (string)($order['email'] ?? '');
    }

    public function sign(array $order, int $storeId): string
    {
        return 'v2.' . hash_hmac('sha256', 'repay|' . $storeId . '|' . self::identity($order), $this->operations->linkKey($storeId));
    }

    public function verify(array $order, int $storeId, string $signature, array $legacyKeys): bool
    {
        if (preg_match('/^v2\.[a-f0-9]{64}$/D', $signature)) {
            return hash_equals($this->sign($order, $storeId), $signature);
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $signature)) {
            return false;
        }
        foreach ($legacyKeys as $secret) {
            if ($secret !== '' && hash_equals(hash_hmac('sha256', self::identity($order), $secret), $signature)) {
                return true;
            }
        }
        return false;
    }
}
