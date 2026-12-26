<?php
namespace OpenCarter\Acquiring\Core;
use RuntimeException;

/** Encrypt provider secrets in oc_setting using a key outside the database dump. */
class Credentials
{
    private static function key($store, $purpose, $namespace)
    {
        $base = defined('TBANK_MARKING_KEY') ? TBANK_MARKING_KEY : (defined('DB_PASSWORD') ? DB_PASSWORD : '');
        if (strpos($namespace,'acq-vault:')===0) {
            $base=getenv('ACQUIRING_VAULT_KEY');
            if (!is_string($base) || strlen($base)<32) throw new RuntimeException('Настройте ключ хранилища касс.');
        }
        if ($base === '' || !function_exists('openssl_encrypt')) {
            throw new RuntimeException('Для безопасного хранения пароля требуется OpenSSL и непустой DB_PASSWORD или TBANK_MARKING_KEY в конфигурации магазина.');
        }
        return hash_hmac('sha256', $namespace . '/' . (int)$store . '/' . $purpose, $base, true);
    }

    public static function seal($plain, $store, $namespace = 'tbank-marking-v1')
    {
        $key = self::key($store, 'enc', $namespace);
        $iv = openssl_random_pseudo_bytes(16, $strong);
        if ($iv === false || !$strong) {
            throw new RuntimeException('Не удалось безопасно сохранить пароль кассы.');
        }
        $encrypted = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($encrypted === false) {
            throw new RuntimeException('Не удалось зашифровать пароль кассы.');
        }
        $body = $iv . $encrypted;
        return base64_encode(hash_hmac('sha256', $body, self::key($store, 'mac', $namespace), true) . $body);
    }

    public static function open($cipher, $store, $namespace = 'tbank-marking-v1')
    {
        $data = base64_decode($cipher, true);
        $body = substr((string)$data, 32);
        if (!$data || strlen($body) < 32 || !hash_equals(hash_hmac('sha256', $body, self::key($store, 'mac', $namespace), true), substr($data, 0, 32))) {
            return '';
        }
        return (string)openssl_decrypt(substr($body, 16), 'aes-256-cbc', self::key($store, 'enc', $namespace), OPENSSL_RAW_DATA, substr($body, 0, 16));
    }
}
