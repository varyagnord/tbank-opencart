<?php
namespace OpenCarter\Acquiring\Core;

/** Only bank transports opt into the additional trust anchor. No credentials in renewal requests. */
final class BankTrust
{
    const ROOT = 'd26d2d0231b7c39f92cc738512ba54103519e4405d68b5bd703e9788ca8ecf31';
    const SOURCE = 'https://gu-st.ru/content/lending/russian_trusted_sub_ca_pem.crt';
    private static $scheduled = [];

    public static function bundle($directory)
    {
        $seed = __DIR__.'/national-ca.pem';
        $base = self::validate(file_get_contents($seed));
        if (!$base) throw new \DomainException('Проверьте сертификаты модуля');
        if (!$directory) return $seed;
        $path = $directory.'/national-ca.pem';
        $cached = is_readable($path) ? self::validate(file_get_contents($path)) : false;
        $useCache = $cached && $cached[1]>=$base[1] && $cached[1]>time();
        $expiry = $useCache ? $cached[1] : $base[1];
        if ($expiry < time()+45*86400 && !isset(self::$scheduled[$path])) {
            self::$scheduled[$path] = true;
            register_shutdown_function(function () use ($directory) {
                try { self::refresh($directory); } catch (\Exception $e) { /* retain previous trust */ }
            });
        }
        return $useCache ? $path : $seed;
    }

    public static function validate($bundle)
    {
        if (!is_string($bundle) || strlen($bundle)>32768 ||
            !preg_match('~\A\s*(-----BEGIN CERTIFICATE-----[a-zA-Z0-9+/=\r\n]+-----END CERTIFICATE-----)\s*(-----BEGIN CERTIFICATE-----[a-zA-Z0-9+/=\r\n]+-----END CERTIFICATE-----)\s*\z~D',$bundle,$parts)) return false;
        if (!function_exists('openssl_x509_fingerprint') || @openssl_x509_fingerprint($parts[1],'sha256')!==self::ROOT) return false;
        $sub = @openssl_x509_parse($parts[2]);
        $root = openssl_x509_parse($parts[1]);
        if (!$sub || $sub['issuer']!=$root['subject'] || $sub['subject']==$root['subject']
            || $sub['validFrom_time_t']>time() || $root['validTo_time_t']<=time()
            || strpos($sub['extensions']['basicConstraints'] ?? '','CA:TRUE')!==0) return false;
        if (function_exists('openssl_x509_verify')) {
            if (@openssl_x509_verify($parts[2],openssl_pkey_get_public($parts[1]))!==1) return false;
        } elseif (@openssl_x509_fingerprint($parts[2],'sha256')!=='bbbde2103e790b999ec62bd03cf625a5a2e7c316e10afe6a490eedead8b3fd9b') {
            if (@openssl_x509_checkpurpose($parts[2],X509_PURPOSE_ANY,[__DIR__.'/national-ca.pem'])!==true) return false;
        }
        return [$parts[1],$sub['validTo_time_t']];
    }

    public static function refresh($directory)
    {
        if (!function_exists('curl_init') || (!is_dir($directory) && !@mkdir($directory,0700,true))) return false;
        $path = $directory.'/national-ca.pem';
        $lock = @fopen($path.'.lock','c+');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return false;
        try {
            if ((int)fgets($lock)>time()-86400) return false;
            rewind($lock);
            fwrite($lock,(string)time());
            $http = curl_init(self::SOURCE);
            curl_setopt_array($http,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6]);
            $sub = curl_exec($http);
            if (!$sub || curl_getinfo($http,CURLINFO_HTTP_CODE)!==200) return false;
            $base = self::validate(file_get_contents(__DIR__.'/national-ca.pem'));
            $old = is_readable($path) ? self::validate(file_get_contents($path)) : false;
            $data = $base[0]."\n".trim($sub)."\n";
            $new = self::validate($data);
            if (!$new || $new[1]<=max(time(),$base[1],$old ? $old[1] : 0)) return false;
            $temp = @tempnam($directory,'trust-');
            if (!$temp) return false;
            if (@file_put_contents($temp,$data)===strlen($data) && @rename($temp,$path)) return true;
            @unlink($temp);
            return false;
        } finally { fclose($lock); }
    }
}
