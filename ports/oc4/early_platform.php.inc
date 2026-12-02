<?php

final class TbankPlatform4
{
    public static function usesFlatMethods(): bool
    {
        return version_compare(VERSION, '4.0.2.0', '<');
    }

    /** Format a controller action. Plain controller names need no conversion. */
    public static function route(string $route): string
    {
        return self::usesFlatMethods() ? str_replace('.', '|', $route) : $route;
    }

    public static function paymentCode(): string
    {
        return self::usesFlatMethods() ? 'tbank' : 'tbank.tbank';
    }

    public static function orderPaymentCode(array $order): string
    {
        return (string)(self::usesFlatMethods() ? ($order['payment_code'] ?? '') : ($order['payment_method']['code'] ?? ''));
    }

    public static function selectedCode($method): string
    {
        return is_array($method) ? (string)($method['code'] ?? '') : (string)$method;
    }

    public static function mail(string $engine, array $options): \Opencart\System\Library\Mail
    {
        if (!self::usesFlatMethods()) {
            return new \Opencart\System\Library\Mail($engine, $options);
        }
        $mail = new \Opencart\System\Library\Mail($engine);
        foreach ($options as $name => $value) {
            $mail->{$name} = $value;
        }
        return $mail;
    }
}
