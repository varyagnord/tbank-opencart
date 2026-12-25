<?php
namespace OpenCarter\Acquiring\Core;

final class Webhook implements NotificationVerifier
{
    // Pinned from https://enter.tochka.com/doc/openapi/static/keys/public
    const PUBLIC_KEY = '
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEArwm77av7GIttq+JF1itE
gLCGEZW/zz16RlUQVYlLbJtyRSu61fCec/rroP6PxjXU2uLzUOaGaLgAPeUZAJrG
uVp9nryKgbZceHckdHDYgJd9TsdJ1MYUsXaOb9joN9vmsCscBx1lwSlFQyNQsHUs
rjuDk+opf6RCuazRQ9gkoDCX70HV8WBMFoVm+YWQKJHZEaIQxg/DU4gMFyKRkDGK
sYKA0POL+UgWA1qkg6nHY5BOMKaqxbc5ky87muWB5nNk4mfmsckyFv9j1gBiXLKe
kA/y4UwG2o1pbOLpJS3bP/c95rm4M9ZBmGXqfOQhbjz8z+s9C11i+jmOQ2ByohS+
ST3E5sqBzIsxxrxyQDTw++bZNhzpbciyYW4GfkkqyeYoOPd/84jPTBDKQXssvj8Z
Oj2XboS77tvEO1n1WlwUzh8HPCJod5/fEgSXuozpJtOggXBv0C2ps7yXlDZf+7Ja
r0UYc/NJEHJF+xShlqd6Q3sVL02PhSCM+ibn9DN9BKmDAgMBAAE=
-----END PUBLIC KEY-----
';
    private function decode($segment)
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D',$segment)) return false;
        return base64_decode(strtr($segment,'-_','+/'),true);
    }

    /** The signed event can only wake up an existing attempt. Status is always re-read. */
    public function verify(array $message)
    {
        $raw = $message['raw'] ?? '';
        if (!is_string($raw) || strlen($raw)>16384 || !function_exists('openssl_verify')) return false;
        $parts = explode('.',$raw);
        if (count($parts)!==3) return false;
        $header = json_decode($this->decode($parts[0]),true,8);
        $signature = $this->decode($parts[2]);
        if (($header['alg'] ?? '')!=='RS256' || !$signature || isset($header['crit'])
            || openssl_verify($parts[0].'.'.$parts[1],$signature,trim(self::PUBLIC_KEY),OPENSSL_ALGO_SHA256)!==1) return false;
        $event = json_decode($this->decode($parts[1]),true,16,JSON_BIGINT_AS_STRING);
        if (($event['webhookType'] ?? '')!=='acquiringInternetPayment' ||
            !isset($event['operationId'],$event['customerCode'],$event['merchantId'],$event['amount'],$event['paymentLinkId'])
            || !is_string($event['operationId']) || !in_array($event['status'] ?? '',['APPROVED','AUTHORIZED'],true)) return false;
        return array_intersect_key($event,array_flip(['operationId','customerCode','merchantId','amount','paymentLinkId']));
    }
}
