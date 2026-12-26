<?php
namespace OpenCarter\Acquiring\Core;
use RuntimeException;

/** Encrypt provider secrets in oc_setting using a key outside the database dump. */
class Credentials
{
    /** Local vaults are available only in the shop's private storage outside its public tree. */
    private static function vaultPath($id)
    {
        if (!defined('DIR_STORAGE') || !defined('DIR_SYSTEM') ||
            !preg_match('/^acq_box_[a-z][a-z0-9_]{0,20}_[0-9]+$/D',$id)) return '';
        $storage=realpath(DIR_STORAGE);
        $system=realpath(DIR_SYSTEM);
        if (!$storage || !$system || !is_dir($storage) || (fileperms($storage) & 0022)!==0) return '';
        $roots=[dirname($system)];
        if (!empty($_SERVER['DOCUMENT_ROOT'])) $roots[]=$_SERVER['DOCUMENT_ROOT'];
        foreach ($roots as $root) {
            $root=realpath($root);
            if (!$root || strpos($storage.DIRECTORY_SEPARATOR,rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)===0) return '';
        }
        return $storage.DIRECTORY_SEPARATOR.'.'.$id.'.key';
    }

    public static function localVaultAvailable($id)
    {
        $path=self::vaultPath($id);
        if ($path==='' || is_link($path)) return false;
        return file_exists($path) ? (is_file($path) && is_readable($path) && filesize($path)===32 && !(fileperms($path)&0077))
            : is_writable(dirname($path));
    }

    public static function prepareLocalVault($id)
    {
        $path=self::vaultPath($id);
        if (!self::localVaultAvailable($id)) throw new RuntimeException('Недоступно хранилище касс');
        if (is_file($path)) return;
        $secret=openssl_random_pseudo_bytes(32,$strong);
        if (!$strong || $secret===false) throw new RuntimeException('Не удалось создать ключ кассы');
        $file=@fopen($path,'xb');
        if (!$file) throw new RuntimeException('Обновите страницу профилей');
        try {
            if (!chmod($path,0600) || fwrite($file,$secret)!==32 || !fflush($file)) {
                throw new RuntimeException('Не удалось записать ключ кассы');
            }
        } finally { fclose($file); }
        clearstatcache(true,$path);
        if (!self::localVaultAvailable($id) || file_get_contents($path)!==$secret) throw new RuntimeException('Проверьте хранилище касс');
    }

    private static function key($store, $purpose, $namespace)
    {
        $base = defined('TBANK_MARKING_KEY') ? TBANK_MARKING_KEY : (defined('DB_PASSWORD') ? DB_PASSWORD : '');
        if (strpos($namespace,'acq-local:')===0) {
            $id=substr($namespace,10);
            $path=self::vaultPath($id);
            if (!self::localVaultAvailable($id) || !is_file($path)) throw new RuntimeException('Нет ключа кассы');
            $base=file_get_contents($path);
            if (!is_string($base) || strlen($base)!==32) throw new RuntimeException('Проверьте ключ кассы');
        } elseif (strpos($namespace,'acq-vault:')===0) {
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
