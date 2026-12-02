<?php
/** Operations used by the PHP 5.6 and 7.0/7.1 builds. */
final class TbankLegacyPhp {
    public static function randomBytes($length) {
        if (function_exists('random_bytes')) return random_bytes($length);
        $strong = false;
        $bytes = openssl_random_pseudo_bytes($length, $strong);
        if (!$strong || !is_string($bytes) || strlen($bytes) !== $length) {
            throw new RuntimeException('Secure random source unavailable');
        }
        return $bytes;
    }

    public static function hasValue($values, $key) {
        return isset($values[$key]);
    }

    public static function compare($left, $right) {
        if ($left == $right) return 0;
        return $left < $right ? -1 : 1;
    }
}
