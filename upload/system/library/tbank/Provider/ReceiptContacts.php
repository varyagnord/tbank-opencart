<?php
namespace OpenCarter\Tbank\Provider;

/** The merchant's address is never a substitute for the buyer's delivery contact. */
final class ReceiptContacts
{
    public static function fields(array $order, array $config)
    {
        $fields = [];
        $email = trim((string)($order['email'] ?? ''));
        if (strlen($email) <= 64 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $fields['Email'] = $email;
        }
        $phone = self::phone(trim((string)($order['telephone'] ?? '')), !empty($config['normalize_phone_e164']));
        if ($phone !== null) $fields['Phone'] = $phone;
        if (!$fields) {
            throw new \RuntimeException('Для электронного чека укажите email покупателя или номер телефона с кодом страны.');
        }
        $company = trim((string)($config['email_company'] ?? ''));
        if (filter_var($company, FILTER_VALIDATE_EMAIL)) $fields['EmailCompany'] = $company;
        return $fields;
    }

    private static function phone($raw, $normalize)
    {
        if ($normalize) {
            $raw = preg_replace('/[ ()\x{00a0}\x{202f}.\-]/u', '', $raw);
            if (!is_string($raw)) return null;
            if (preg_match('/^[0-9]{10}$/D', $raw)) {
                $raw = '+7'.$raw;
            } elseif (preg_match('/^[78][0-9]{10}$/D', $raw)) {
                $raw = '+7'.substr($raw, 1);
            } elseif (preg_match('/^[1-9][0-9]{10,14}$/D', $raw)) {
                $raw = '+'.$raw;
            }
        }
        if (!preg_match('/^\+[1-9][0-9]{6,14}$/D', $raw)) return null;
        if (substr($raw, 0, 2) === '+7' && strlen($raw) !== 12) return null;
        return $raw;
    }
}
