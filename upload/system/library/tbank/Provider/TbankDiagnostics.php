<?php

trait TbankDiagnostics
{
    private function writeLog(string $level, string $method, array $context): void
    {
        if (!$this->loggingEnabled) {
            return;
        }

        $safeContext = self::sanitizeLogContext($context, $this->maskSensitive);

        if ($this->logCallback !== null) {
            try {
                call_user_func($this->logCallback, $level, $method, $safeContext);
            } catch (\Throwable $e) {
                // Never break payment flow due to logging failure
            }
        }

        if (defined('DIR_LOGS')) {
            $logFile = DIR_LOGS . 'tbank_acquiring.log';
            // Automatic 5 MB file rotation to prevent unbounded disk growth
            if (is_file($logFile) && @filesize($logFile) > 5242880) {
                @rename($logFile, $logFile . '.1');
            }
            $line    = sprintf(
                "[%s] [%s] [%s] %s\n",
                date('Y-m-d H:i:s'),
                $level,
                $method,
                json_encode($safeContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
        }
    }

    /** Fiscal identifiers must retain leading zeroes, including a 16-digit FN resembling a PAN. */
    public static function fiscalNotificationLogContext(array $payload): array
    {
        $details = [];
        $success = $payload['Success'] ?? null;
        if (in_array($success, [true, false, 'true', 'false'], true)) {
            $details['Success'] = $success === true || $success === 'true';
        }
        foreach ([
            'ErrorCode'               => '/\A-?[0-9]{1,10}\z/',
            'FnNumber'                => '/\A(?!0{16}\z)[0-9]{16}\z/',
            'FiscalDocumentNumber'    => '/\A(?!0+\z)[0-9]{1,10}\z/',
            'FiscalDocumentAttribute' => '/\A[0-9]{1,10}\z/',
        ] as $key => $pattern) {
            $value = $payload[$key] ?? null;
            if ((is_int($value) || is_string($value)) && preg_match($pattern, (string)$value)) {
                $details[$key] = (string)$value;
            }
        }
        return $details;
    }

    /**
     * Strict allowlist-based diagnostic log sanitizer shared by TbankApi, Catalog/Admin models, and CLI Cron.
     *
     * - Always drops authentication secrets and raw payment card identifiers (Password, Secret, Token,
     *   Pan, CardId, RebillId, ExpDate, CVV, CustomerKey, Authorization, CSRF/Cron tokens).
     * - When $maskSensitive is true (default), retains ONLY explicitly allowlisted technical/diagnostic
     *   fields — completely excluding customer PII (Email, Phone, EmailCompany, DATA, Customer, Name,
     *   Address, INN, IP, MarkCode) and scrubbing any accidental email/phone/PAN patterns inside messages.
     */
    public static function sanitizeLogContext(array $data, bool $maskSensitive = true, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }

        static $alwaysForbidden = [
            'password' => true, 'secret' => true, 'secret_key' => true, 'secretkey' => true,
            'token' => true, 'authorization' => true, 'pan' => true,
            'cardid' => true, 'card_id' => true, 'rebillid' => true, 'rebill_id' => true,
            'expdate' => true, 'exp_date' => true, 'cvv' => true, 'cvc' => true,
            'customerkey' => true, 'customer_key' => true, 'csrf_token' => true,
            'cron_token' => true, 'sig' => true, 'signature' => true,
        ];

        static $piiForbidden = [
            'email' => true, 'e-mail' => true, 'mail' => true,
            'emailcompany' => true, 'email_company' => true,
            'phone' => true, 'telephone' => true, 'tel' => true, 'mobile' => true, 'fax' => true,
            'data' => true, 'customer' => true, 'customer_name' => true,
            'firstname' => true, 'lastname' => true, 'fio' => true,
            'address' => true, 'shipping_address' => true, 'payment_address' => true,
            'inn' => true, 'customerinn' => true, 'customer_inn' => true, 'passport' => true,
            'ip' => true, 'client_ip' => true, 'remote_addr' => true, 'user_agent' => true,
            'markcode' => true, 'mark_code' => true, 'description' => true, 'name' => true,
            'paymenturl' => true, 'payment_url' => true, 'redirect' => true,
            'notificationurl' => true, 'notification_url' => true,
            'successurl' => true, 'success_url' => true, 'failurl' => true, 'fail_url' => true,
        ];

        static $allowedKeys = [
            'paymentid' => true, 'payment_id' => true, 'payment' => true,
            'orderid' => true, 'order_id' => true, 'tbank_order_id' => true,
            'terminalkey' => true, 'terminal_key' => true,
            'store_id' => true, 'status' => true, 'prev_status' => true,
            'current_status' => true, 'incoming_status' => true, 'bank_status' => true,
            'reconciled_to' => true, 'order_status_id' => true,
            'success' => true, 'ok' => true, 'valid' => true, 'sent' => true,
            'errorcode' => true, 'error_code' => true, 'message' => true, 'details' => true,
            'error' => true, 'reason' => true, 'stage' => true, 'method' => true,
            'http' => true, 'http_code' => true, 'http_status' => true, 'curl_errno' => true, 'transport' => true,
            'attempts' => true, 'attempt' => true, 'channel' => true, 'payment_code' => true,
            'pay_type' => true, 'paytype' => true, 'amount_mode' => true,
            'source' => true, 'mode' => true, 'engine' => true, 'version' => true,
            'amount' => true, 'newamount' => true, 'new_amount' => true,
            'original_amount' => true, 'confirmed_amount' => true, 'refunded_amount' => true,
            'remaining_kop' => true, 'remaining_amount' => true,
            'expected' => true, 'expected_order_kop' => true, 'expected_max' => true,
            'received' => true, 'received_amount' => true, 'fee_amount' => true,
            'bank_amount' => true, 'bank_new_amount' => true,
            'items_count' => true, 'count' => true, 'checked' => true,
            'processed' => true, 'updated' => true, 'skipped' => true, 'failed' => true,
            'ttl' => true, 'elapsed_ms' => true,
            'hold_order_sync' => true, 'reconcile_required' => true, 'needs_reconcile' => true,
            'conflict' => true, 'request' => true, 'response' => true, 'get_state' => true,
            'receipt' => true, 'payments' => true, 'taxation' => true,
            'ffdversion' => true, 'ffd_version' => true,
            'electronic' => true, 'advancepayment' => true, 'advance_payment' => true,
            'cash' => true, 'credit' => true, 'provision' => true,
            'cert_valid' => true, 'expires_at' => true, 'days_left' => true,
            'url_host' => true, 'endpoint' => true, 'sent_at' => true,
        ];

        $out = [];
        foreach ($data as $k => $v) {
            $keyStr = is_string($k) ? $k : (string)$k;
            $lower  = strtolower($keyStr);

            if (isset($alwaysForbidden[$lower])) {
                continue;
            }
            if ($maskSensitive) {
                if (isset($piiForbidden[$lower])) {
                    continue;
                }
                if (is_string($k) && !isset($allowedKeys[$lower])) {
                    continue;
                }
            }

            if ($lower === 'receipt' && is_array($v)) {
                $rcptSafe = [];
                if (isset($v['FfdVersion'])) {
                    $rcptSafe['FfdVersion'] = (string)$v['FfdVersion'];
                }
                if (isset($v['Taxation'])) {
                    $rcptSafe['Taxation'] = (string)$v['Taxation'];
                }
                if (isset($v['Items']) && is_array($v['Items'])) {
                    $rcptSafe['items_count'] = count($v['Items']);
                }
                if (isset($v['Payments']) && is_array($v['Payments'])) {
                    $paySafe = [];
                    foreach (['Electronic', 'AdvancePayment', 'Cash', 'Credit', 'Provision'] as $pk) {
                        if (isset($v['Payments'][$pk]) && is_numeric($v['Payments'][$pk])) {
                            $paySafe[$pk] = (int)$v['Payments'][$pk];
                        }
                    }
                    if (!empty($paySafe)) {
                        $rcptSafe['Payments'] = $paySafe;
                    }
                }
                $out[$k] = $rcptSafe;
            } elseif (is_array($v)) {
                $nested = self::sanitizeLogContext($v, $maskSensitive, $depth + 1);
                if (!empty($nested)) {
                    $out[$k] = $nested;
                }
            } elseif (is_string($v)) {
                $out[$k] = $maskSensitive ? self::scrubDiagnosticString($v) : $v;
            } elseif (is_int($v) || is_float($v) || is_bool($v) || $v === null) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private static function scrubDiagnosticString(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $clean = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $text);
        if (!is_string($clean)) {
            $clean = $text;
        }
        $clean2 = preg_replace('/(?<!\d)(?:\+?7|8)[\s\-\(\)]*(?:\d[\s\-\(\)]*){10}(?!\d)/', '[REDACTED_PHONE]', $clean);
        if (is_string($clean2)) {
            $clean = $clean2;
        }
        $clean3 = preg_replace('/(?<!\d)(?:\d[\s\-]?){13,19}(?!\d)/', '[REDACTED_PAN]', $clean);
        if (is_string($clean3)) {
            $clean = $clean3;
        }
        return $clean;
    }

    private function maskArray(array $data): array
    {
        return self::sanitizeLogContext($data, true);
    }
}
