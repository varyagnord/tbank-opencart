<?php
namespace OpenCarter\Acquiring\Core;
/** Domain activation via the existing Strizh gateway. Only the admin enable action calls the network. */
abstract class DomainActivation
{
    const MODULE = '';
    const ENDPOINT = 'https://spb-api.wellsoft.levchatkin.ru/api/v1/license/lease/issue';
    const PUBLIC_KEY = "-----BEGIN PUBLIC KEY-----\nMFYwEAYHKoZIzj0CAQYFK4EEAAoDQgAEJixass1CCLGUATDyQd+SNPWeGFoStYqm\npoxH6Sco6LyNREt4j86iFgNbyM2RYCo6GFgZM6B+MF//qesiV2ZGsA==\n-----END PUBLIC KEY-----";

    public static function domain($url)
    {
        $url = trim((string)$url);
        $host = parse_url(strpos($url, '://') === false ? 'https://' . $url : $url, PHP_URL_HOST);
        $host = strtolower(rtrim((string)$host, '.'));
        if (preg_match('/[^\x00-\x7f]/', $host) && function_exists('idn_to_ascii') && defined('INTL_IDNA_VARIANT_UTS46')) {
            $host = strtolower((string)idn_to_ascii($host, 0, INTL_IDNA_VARIANT_UTS46));
        }
        if (strpos($host, 'www.') === 0) $host = substr($host, 4);
        return strlen($host) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) ? $host : '';
    }

    private static function licenseId($domain)
    {
        return substr(hash('sha256', $domain . '|' . static::MODULE), 0, 32);
    }

    // A fresh lease proves the purchase at first enable. The stored proof of that event
    // remains valid for payments on the same domain after the short server lease expires.
    public static function validReceipt($token, $domain, $fresh = false, $key = self::PUBLIC_KEY)
    {
        if (!$domain || !is_string($token) || strlen($token) > 8192 || substr_count($token, '.') !== 1 || !function_exists('openssl_verify')) return false;
        list($body, $signature) = explode('.', $token, 2);
        $body = base64_decode($body, true);
        $signature = base64_decode($signature, true);
        if ($body === false || $signature === false || openssl_verify($body, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) return false;
        $data = json_decode($body, true);
        return isset($data['domain'], $data['module'], $data['license_id'], $data['iat'], $data['exp'])
            && $data['domain'] === $domain && $data['module'] === static::MODULE && $data['license_id'] === self::licenseId($domain)
            && is_int($data['iat']) && is_int($data['exp']) && $data['iat'] > 0 && $data['iat'] <= time() + 60
            && $data['exp'] > $data['iat'] && (!$fresh || $data['exp'] > time());
    }

    public static function activate($domain, $version)
    {
        if ($domain === '') return ['error' => 'domain'];
        if (!function_exists('openssl_verify')) return ['error' => 'openssl'];
        $payload = json_encode(['license_id' => self::licenseId($domain), 'domain' => $domain,
            'module' => static::MODULE, 'module_version' => $version]);
        $options = ['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $payload, 'timeout' => 5, 'follow_location' => 0, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]];
        if (function_exists('curl_init')) {
            $ch = curl_init(self::ENDPOINT);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
            $body = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (PHP_VERSION_ID < 80500) curl_close($ch);
        } else {
            $stream = @fopen(self::ENDPOINT, 'rb', false, stream_context_create($options));
            if ($stream === false) return ['error' => 'unavailable'];
            $metadata = stream_get_meta_data($stream);
            $body = stream_get_contents($stream, 16384);
            fclose($stream);
            $status = preg_match('~^HTTP/\S+ (\d{3})~', (string)($metadata['wrapper_data'][0] ?? ''), $match) ? (int)$match[1] : 0;
        }
        $reply = json_decode((string)$body, true);
        if ($status === 404 && ($reply['error'] ?? '') === 'license_not_found') return ['error' => 'purchase'];
        if ($status === 403 && in_array($reply['error'] ?? '', ['license_inactive', 'license_quarantined'], true)) return ['error' => 'inactive'];
        if ($status !== 200 || ($reply['status'] ?? '') !== 'ok' || !self::validReceipt($reply['lease_token'] ?? '', $domain, true)) return ['error' => 'unavailable'];
        return ['receipt' => $reply['lease_token']];
    }
}

/** Only new checkout starts are gated. Historical orders and notifications remain serviceable. */
trait ShopActivation
{
    public function activationDomain()
    {
        $url=$this->config->get('config_url');
        if (!$url && defined('HTTP_CATALOG')) $url=HTTP_CATALOG;
        if (!$url && defined('HTTP_SERVER')) $url=HTTP_SERVER;
        return ProductActivation::domain($url);
    }

    private function activationReceipt()
    {
        $key=$this->prefix.'activation_receipt';
        if (method_exists($this->config,'has') && !$this->config->has($key)) return null;
        return $this->config->get($key);
    }

    public function activated()
    {
        return !ProductActivation::MODULE || ProductActivation::validReceipt($this->activationReceipt(),$this->activationDomain());
    }

    private function activationAllowsCheckout()
    {
        // Shops enabled before the upgrade retain service until their first settings save.
        return $this->activationReceipt()===null || $this->activated();
    }

    public function prepareActivation()
    {
        if (!ProductActivation::MODULE) return;
        $domain=$this->activationDomain();
        $proof=(string)$this->activationReceipt();
        if (!empty($this->values[$this->prefix.'status']) && !$this->activated()) {
            $grant=ProductActivation::activate($domain,self::VERSION);
            if (!isset($grant['receipt'])) {
                $messages=[
                    'domain'=>'Проверьте адрес магазина в настройках OpenCart.',
                    'openssl'=>'Для активации модуля включите расширение OpenSSL.',
                    'purchase'=>'Покупка для домена '.$domain.' не найдена. Проверьте домен в заказе на площадке.',
                    'inactive'=>'Лицензия для '.$domain.' неактивна. Обратитесь в поддержку через заказ на площадке.'
                ];
                throw new \DomainException($messages[$grant['error']] ?? 'Сервис активации временно недоступен. Повторите сохранение позже.');
            }
            $proof=$grant['receipt'];
        }
        $this->values[$this->prefix.'activation_receipt']=$proof;
    }
}
