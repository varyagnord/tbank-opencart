<?php

trait TbankTransport
{
    /**
     * Execute signed HTTP request to T-Bank API v2 via cURL or HTTPS stream wrapper with TLS 1.2+ & strict cert verification.
     * Automatically self-heals missing/expired Mincifry CA bundles and retries once on SSL verify errors.
     */
    private function request(string $httpMethod, string $endpoint, array $payload, bool $sign, array &$meta = [], bool $isSslRetry = false): array
    {
        if ($this->baseUrl === '' || (strcasecmp(substr($this->terminalKey, -4), 'DEMO') === 0
            && strcasecmp(rtrim((string)parse_url($this->baseUrl, PHP_URL_HOST), '.'), 'rest-api-test.tinkoff.ru') === 0)) {
            return ['Success' => false, 'ErrorCode' => 'GATEWAY_CONFIGURATION',
                'Message' => 'Проверьте сохранённый адрес подключения или выберите стандартное подключение Т-Банка.',
                '_transport_error' => true];
        }

        if ($sign && !$isSslRetry) {
            $payload['Token'] = $this->generateToken($payload);
        }

        // Ultra-fast (< 0.1ms) runtime check in mincifry_bundle mode:
        // - If missing/expired: refresh immediately so payment succeeds even after months of inactivity
        // - If expiring within 30 days: schedule silent post-response renewal (zero checkout latency, no Cron needed)
        if ($this->sslMode === 'mincifry_bundle' && !$isSslRetry) {
            $certState = self::inspectMincifryBundle(false);
            if (!$certState['exists'] || $certState['expired']) {
                self::ensureMincifryCertificates(false, $this->logCallback);
            } elseif ($certState['expiring_soon']) {
                self::scheduleBackgroundCertMaintenance($this->logCallback);
            }
        }

        $url = $this->resolveEndpointUrl($endpoint);

        $caBundleUsed = 'system';
        if ($this->sslMode === 'mincifry_bundle') {
            $bundlePath = self::getMincifryBundlePath();
            if (is_file($bundlePath) && is_readable($bundlePath) && filesize($bundlePath) > 512) {
                $caBundleUsed = $bundlePath;
            }
        } elseif ($this->sslMode === 'custom_pem') {
            $safeCustomPem = self::validateCustomPemPath($this->customPemPath);
            if ($safeCustomPem !== null) {
                $caBundleUsed = $safeCustomPem;
            } else {
                self::logCertEvent('WARNING', 'SSL_CUSTOM_PEM_FALLBACK', [
                    'configured_path' => $this->customPemPath,
                    'fallback'        => 'system',
                    'message'         => 'Custom PEM bundle is missing, unreadable, or outside allowed directories; falling back to system CA.',
                ], $this->logCallback);
            }
        }

        $ch = function_exists('curl_init') ? curl_init() : false;
        if ($ch === false) {
            return $this->requestViaStream($httpMethod, $endpoint, $url, $payload, $caBundleUsed, $meta, $isSslRetry);
        }

        $headers = [
            'Accept: application/json',
            'User-Agent: OpenCart-TBank-Module/' . self::MODULE_VERSION,
        ];

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeoutSeconds);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_CERTINFO, true);

        if (defined('CURL_SSLVERSION_TLSv1_2')) {
            curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        }

        if ($caBundleUsed !== 'system') {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundleUsed);
        }

        if ($httpMethod === 'POST') {
            $jsonBody  = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json; charset=utf-8';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $rawResponse = curl_exec($ch);
        $curlErrno   = curl_errno($ch);
        $curlError   = curl_error($ch);
        $httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $sentBytes   = curl_getinfo($ch, CURLINFO_REQUEST_SIZE);
        $certInfo    = curl_getinfo($ch, CURLINFO_CERTINFO);
        unset($ch);

        // One-shot automatic SSL self-recovery if T-Bank rotated certs or local bundle became invalid
        if (!$isSslRetry && $sentBytes === 0 && $this->sslMode === 'mincifry_bundle' && in_array($curlErrno, [60, 77, 51, 35], true)) {
            self::logCertEvent('WARNING', 'TLS_CERT_AUTO_RECOVERY', [
                'endpoint'   => $endpoint,
                'curl_errno' => $curlErrno,
                'curl_error' => $curlError,
            ], $this->logCallback);
            $refreshed = self::ensureMincifryCertificates(true, $this->logCallback);
            if (!empty($refreshed['success'])) {
                return $this->request($httpMethod, $endpoint, $payload, $sign, $meta, true);
            }
        }

        $certIssuer = '';
        if (is_array($certInfo) && !empty($certInfo[0]['Issuer'])) {
            $certIssuer = (string)$certInfo[0]['Issuer'];
        }

        $meta = [
            'http_code'   => $httpCode,
            'curl_errno'  => $curlErrno,
            'curl_error'  => $curlError,
            'ca_bundle'   => $caBundleUsed,
            'cert_issuer' => $certIssuer,
            'transport'   => 'curl',
        ];

        if ($curlErrno !== 0 || $rawResponse === false) {
            // Retry writes only when cURL positively reports failure before sending any HTTP request.
            $beforeSend = $sentBytes === 0 && in_array($curlErrno, [2, 5, 6, 7], true);
            if (ini_get('allow_url_fopen') && ($beforeSend || self::isStatusLookup($httpMethod, $endpoint))) {
                return $this->requestViaStream($httpMethod, $endpoint, $url, $payload, $caBundleUsed, $meta, $isSslRetry);
            }

            $result = [
                'Success'          => false,
                'ErrorCode'        => 'CURL_' . $curlErrno,
                'Message'          => 'TLS/Network error: ' . $curlError,
                '_transport_error' => true,
            ];
            $this->writeLog('ERROR', $endpoint, [
                'url'      => $url,
                'request'  => $payload,
                'response' => $result,
                'meta'     => $meta,
            ]);
            return $result;
        }

        $decoded = self::decodeBankResponse((string)$rawResponse, $httpCode);

        $level = (!empty($decoded['Success']) || ($httpCode >= 200 && $httpCode < 300 && !isset($decoded['Success'])))
            ? 'INFO'
            : 'WARNING';

        $this->writeLog($level, $endpoint, [
            'url'      => $url,
            'http'     => $httpCode,
            'request'  => $payload,
            'response' => $decoded,
        ]);

        return $decoded;
    }

    private static function isStatusLookup(string $method, string $endpoint): bool
    {
        if ($method === 'GET') {
            return preg_match('#^TinkoffPay/terminals/[^/]+/status$#D', $endpoint) === 1;
        }
        return $method === 'POST' && in_array($endpoint, ['GetState', 'GetCardList', 'CheckOrder'], true);
    }

    private function requestViaStream(
        string $httpMethod,
        string $endpoint,
        string $url,
        array $payload,
        string $caBundleUsed,
        array &$meta,
        bool $isSslRetry = false
    ): array {
        if (!ini_get('allow_url_fopen')) {
            $meta = [
                'http_code'   => 0,
                'curl_errno'  => -1,
                'curl_error'  => 'allow_url_fopen is disabled',
                'ca_bundle'   => $caBundleUsed,
                'cert_issuer' => '',
                'transport'   => 'stream',
            ];
            return [
                'Success'          => false,
                'ErrorCode'        => 'STREAM_DISABLED',
                'Message'          => 'PHP stream wrapper disabled (allow_url_fopen=0)',
                '_transport_error' => true,
            ];
        }

        $headers = [
            'Accept: application/json',
            'User-Agent: OpenCart-TBank-Module/' . self::MODULE_VERSION,
        ];
        $httpOpts = [
            'method'          => $httpMethod,
            'timeout'         => $this->timeoutSeconds,
            'ignore_errors'   => true,
            'follow_location' => 0,
        ];
        if ($httpMethod === 'POST') {
            $headers[]           = 'Content-Type: application/json; charset=utf-8';
            $httpOpts['content'] = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $httpOpts['header'] = implode("\r\n", $headers);

        $sslOpts = [
            'crypto_method'    => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0),
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ];
        if ($caBundleUsed !== 'system' && is_file($caBundleUsed)) {
            $sslOpts['cafile'] = $caBundleUsed;
        }

        $context = stream_context_create(['http' => $httpOpts, 'ssl' => $sslOpts]);
        if (function_exists('error_clear_last')) {
            error_clear_last();
        }
        $stream = @fopen($url, 'rb', false, $context);
        $rawResponse = false;
        $responseHeaders = [];
        if (is_resource($stream)) {
            $streamInfo = stream_get_meta_data($stream);
            $responseHeaders = $streamInfo['wrapper_data'] ?? [];
            $rawResponse = @stream_get_contents($stream);
            $lastPhpErr = error_get_last();
            fclose($stream);
        } else {
            $lastPhpErr = error_get_last();
        }
        $streamErr   = ($rawResponse === false && is_array($lastPhpErr) && !empty($lastPhpErr['message']))
            ? trim((string)$lastPhpErr['message'])
            : '';

        // Always take the LAST HTTP status header (handles proxy CONNECT / intermediate responses cleanly)
        $httpCode = 0;
        if (is_array($responseHeaders)) {
            foreach ($responseHeaders as $hdr) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', (string)$hdr, $m)) {
                    $httpCode = (int)$m[1];
                }
            }
        }

        // Only auto-retry on explicit SSL/TLS certificate/handshake failure — never retry mutating POSTs on read timeouts or transient network drops
        $isStreamSslError = ($streamErr !== '' && (bool)preg_match('/(ssl|tls|certificate|verify|crypto|handshake|cafile)/i', $streamErr));
        if ($rawResponse === false && !$isSslRetry && self::isStatusLookup($httpMethod, $endpoint) && $isStreamSslError && $this->sslMode === 'mincifry_bundle') {
            self::logCertEvent('WARNING', 'TLS_STREAM_AUTO_RECOVERY', [
                'endpoint' => $endpoint,
                'error'    => $streamErr,
            ], $this->logCallback);
            $refreshed = self::ensureMincifryCertificates(true, $this->logCallback);
            if (!empty($refreshed['success'])) {
                $bundlePath = self::getMincifryBundlePath();
                $retryCa    = (is_file($bundlePath) && is_readable($bundlePath) && filesize($bundlePath) > 512)
                    ? $bundlePath
                    : $caBundleUsed;
                return $this->requestViaStream($httpMethod, $endpoint, $url, $payload, $retryCa, $meta, true);
            }
        }

        $meta = [
            'http_code'   => $httpCode,
            'curl_errno'  => $rawResponse === false ? -2 : 0,
            'curl_error'  => $rawResponse === false ? ($streamErr !== '' ? $streamErr : 'stream request failed') : '',
            'ca_bundle'   => $caBundleUsed,
            'cert_issuer' => '',
            'transport'   => 'stream',
        ];

        if ($rawResponse === false) {
            $result = [
                'Success'          => false,
                'ErrorCode'        => 'STREAM_ERROR',
                'Message'          => 'HTTPS stream transport error' . ($streamErr !== '' ? (': ' . $streamErr) : ''),
                '_transport_error' => true,
            ];
            $this->writeLog('ERROR', $endpoint, [
                'url'      => $url,
                'request'  => $payload,
                'response' => $result,
                'meta'     => $meta,
            ]);
            return $result;
        }

        $decoded = self::decodeBankResponse((string)$rawResponse, $httpCode);

        $level = (!empty($decoded['Success']) || ($httpCode >= 200 && $httpCode < 300 && !isset($decoded['Success'])))
            ? 'INFO'
            : 'WARNING';
        $this->writeLog($level, $endpoint, [
            'url'      => $url,
            'http'     => $httpCode,
            'request'  => $payload,
            'response' => $decoded,
        ]);

        return $decoded;
    }

    private static function decodeBankResponse(string $body, int $httpCode): array
    {
        $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($decoded)) {
            return ['Success' => false, 'ErrorCode' => 'INVALID_JSON',
                'Message' => 'Unexpected non-JSON response (HTTP ' . $httpCode . ')', 'Raw' => substr($body, 0, 500)];
        }
        // A redirect or proxy/server failure cannot acknowledge a banking operation.
        if (($httpCode >= 300 && $httpCode < 400) || $httpCode >= 500
            || ($httpCode >= 400 && !empty($decoded['Success']))) {
            return ['Success' => false, 'ErrorCode' => 'HTTP_' . $httpCode,
                'Message' => 'Unexpected API response (HTTP ' . $httpCode . ')', '_transport_error' => true];
        }
        return $decoded;
    }

    private function resolveEndpointUrl(string $endpoint): string
    {
        if (strpos($endpoint, '../') === 0) {
            $rel = ltrim(substr($endpoint, 3), '/');
            if (preg_match('#/v2/?$#i', $this->baseUrl)) {
                $root = preg_replace('#/v2/?$#i', '/', $this->baseUrl);
                return rtrim((string)$root, '/') . '/' . $rel;
            }
            $parts = parse_url($this->baseUrl);
            if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
                $origin = $parts['scheme'] . '://' . $parts['host'] . (!empty($parts['port']) ? ':' . (int)$parts['port'] : '');
                return $origin . '/' . $rel;
            }
            return rtrim($this->baseUrl, '/') . '/' . $rel;
        }
        return rtrim($this->baseUrl, '/') . '/' . ltrim($endpoint, '/');
    }
}
