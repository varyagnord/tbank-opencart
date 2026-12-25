<?php

/** Interprets an authenticated lookup for one previously persisted Init. */
final class TbankInitRecovery
{
    public static function snapshot(array $intent): ?array
    {
        $snapshot = json_decode((string)$intent['snapshot'], true);
        if (!is_array($snapshot) || ($snapshot['tbank_order_id'] ?? '') !== $intent['reference']
            || (int)($snapshot['order_id'] ?? 0) !== (int)$intent['order_id']
            || empty($snapshot['terminal_key']) || (int)($snapshot['amount'] ?? 0) <= 0) {
            return null;
        }
        return $snapshot;
    }

    public static function transaction(array $resolution, array $snapshot): array
    {
        return $snapshot + ['payment_id' => $resolution['payment_id'],
            'status' => 'NEW', 'payment_url' => $resolution['payment_url']];
    }

    public static function canResume(array $resolution, array $snapshot): bool
    {
        return !in_array($resolution['status'], ['NEW', 'FORM_SHOWED'], true)
            || $resolution['payment_url'] !== '' || $snapshot['payment_channel'] === 'sbp_qr';
    }

    public static function lookup(TbankApi $api, array $intent, array $snapshot): array
    {
        $reference = $intent['reference'];
        $terminal = $snapshot['terminal_key'];
        $answer = \OpenCarter\Tbank\Provider\Bank::forClient($api)->port('lookup')->lookup($reference);
        if (($answer['_http_status'] ?? 0) !== 200 || !empty($answer['_transport_error'])) {
            return ['state' => 'pending'];
        }
        if (($answer['Success'] ?? null) === false && (string)($answer['ErrorCode'] ?? '') === '335'
            && time() >= (int)$intent['created_at'] + 30) {
            // CheckOrder authenticated on the original terminal reports that the exact order does not exist.
            return ['state' => 'absent'];
        }
        if (($answer['Success'] ?? null) !== true || (string)($answer['OrderId'] ?? $reference) !== $reference
            || (string)($answer['TerminalKey'] ?? $terminal) !== $terminal || !is_array($answer['Payments'] ?? null)
            || count($answer['Payments']) !== 1) {
            return ['state' => 'pending'];
        }
        $payments = array_values($answer['Payments']);
        $payment = $payments[0];
        if (!is_array($payment)) {
            return ['state' => 'pending'];
        }
        $id = (string)($payment['PaymentId'] ?? '');
        if (!preg_match('/^[0-9]{1,32}$/D', $id)) {
            return ['state' => 'pending'];
        }
        $state = \OpenCarter\Tbank\Provider\Bank::forClient($api)->read($id)->evidence();
        if (($state['Success'] ?? null) !== true || (string)($state['PaymentId'] ?? '') !== $id
            || (string)($state['TerminalKey'] ?? '') !== $terminal || (string)($state['OrderId'] ?? '') !== $reference) {
            return ['state' => 'pending'];
        }
        $amount = TbankApi::extractGatewayAmountKop($state);
        $status = strtoupper((string)($state['Status'] ?? ''));
        if ($amount !== (int)$snapshot['amount'] || $status === '') {
            return ['state' => 'pending'];
        }
        $url = (string)($payment['PaymentURL'] ?? $state['PaymentURL'] ?? '');
        return ['state' => 'found', 'payment_id' => $id, 'status' => $status, 'amount' => $amount,
            'payment_url' => preg_match('#\Ahttps://[a-z0-9.-]+(/|\z)#i', $url) ? $url : ''];
    }

    public static function definitiveRejection(array $response): bool
    {
        $status = (int)($response['_http_status'] ?? 0);
        return empty($response['_transport_error']) && $status >= 200 && $status < 500 && ($response['Success'] ?? null) === false
            && empty($response['PaymentId']) && in_array((string)($response['ErrorCode'] ?? ''),
                ['1','2','12','17','251','253','258','261','308','322','329','331','334','501','1125','1126'], true);
    }
}
