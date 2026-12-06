<?php
/**
 * T-Bank Acquiring API v2 Client for OpenCart 3.0.x
 *
 * Safeguards & Capabilities:
 * - Modern endpoints: securepay.tinkoff.ru/v2, securepay.tbank.ru/v2, rest-api-test.tinkoff.ru/v2
 * - Strict SSRF protection on custom HTTPS endpoints (blocks private/loopback/reserved IP ranges)
 * - Russian Trusted CA (Минцифры РФ) TLS bundle with fast local X.509 expiry inspection,
 *   non-blocking auto-fetch & auto-renewal, plus manual PEM/CRT/CER upload with DER->PEM conversion
 * - Strict SHA-256 Token signing & timing-safe hash_equals() webhook verification
 * - One-stage (O) & Two-stage Hold (T), Partial/Full Confirm & Cancel/Refund
 * - SBP dynamic QR (GetQr), T-Pay status & deep-links, 54-FZ Closing Receipts, Charge
 * - Strict allowlist-based diagnostic logging (strips Email, Phone, PII, Password, Secret, Token, and Card data)
 */

class TbankApi
{
    public const MODULE_VERSION = '3.15.3';
    public const ENDPOINT_PROD_TINKOFF = 'https://securepay.tinkoff.ru/v2/';
    public const ENDPOINT_TEST         = 'https://rest-api-test.tinkoff.ru/v2/';

    public const MINCIFRY_ROOT_PEM_URL = 'https://gu-st.ru/content/lending/russian_trusted_root_ca_pem.crt';
    public const MINCIFRY_SUB_PEM_URL  = 'https://gu-st.ru/content/lending/russian_trusted_sub_ca_pem.crt';
    public const MINCIFRY_ROOT_DER_URL = 'https://gu-st.ru/content/lending/russian_trusted_root_ca.cer';
    public const MINCIFRY_SUB_DER_URL  = 'https://gu-st.ru/content/lending/russian_trusted_sub_ca.cer';

    /** Renew certificates automatically when fewer than this many days remain */
    public const CERT_EXPIRY_WARNING_DAYS = 30;

    /** Minimum interval (seconds) between proactive background renewals while cert is still valid (24 hours) */
    public const AUTO_RENEW_COOLDOWN_SECONDS = 86400;

    /** Minimum interval (seconds) between automatic retry attempts after a failure when cert is missing/expired (15 min) */
    public const AUTO_RETRY_COOLDOWN_SECONDS = 900;

    /** @var bool Prevent registering multiple shutdown hooks per PHP request */
    private static $shutdownRefreshRegistered = false;

    /** @var string */
    private $terminalKey;

    /** @var string */
    private $secretKey;

    /** @var string */
    private $baseUrl;

    /** @var string mincifry_bundle|system|custom_pem */
    private $sslMode;

    /** @var string */
    private $customPemPath;

    /** @var bool */
    private $loggingEnabled;

    /** @var bool */
    private $maskSensitive;

    /** @var int */
    private $timeoutSeconds;

    /** @var callable|null */
    private $logCallback;

    /**
     * @param array $options
     * @param callable|null $logCallback function(string $level, string $method, array $context): void
     */
    public function __construct(array $options, ?callable $logCallback = null)
    {
        $this->terminalKey    = trim((string)($options['terminal_key'] ?? ''));
        $this->secretKey      = trim((string)($options['secret_key'] ?? ''));
        $this->sslMode        = (string)($options['ssl_mode'] ?? 'mincifry_bundle');
        $this->customPemPath  = trim((string)($options['custom_pem_path'] ?? ''));
        $this->loggingEnabled = !empty($options['logging_enabled']);
        $this->maskSensitive  = !isset($options['mask_sensitive']) || !empty($options['mask_sensitive']);
        $this->timeoutSeconds = max(5, min(60, (int)($options['timeout'] ?? 25)));
        $this->logCallback    = $logCallback;

        $env = (string)($options['environment'] ?? 'production_tinkoff');
        $this->baseUrl = $this->resolveBaseUrl($env, (string)($options['custom_api_url'] ?? ''));
    }

    /**
     * Resolve API v2 base URL with SSRF protection for custom URLs.
     */
    public function resolveBaseUrl(string $environment, string $customUrl = ''): string
    {
        switch ($environment) {
            case 'test':
                return self::ENDPOINT_TEST;
            case 'custom':
                $validated = self::validateHttpsEndpoint($customUrl);
                if ($validated !== null) {
                    return rtrim($validated, '/') . '/';
                }
                return '';
            case '':
            case 'production_tbank':
            case 'production_tinkoff':
                return self::ENDPOINT_PROD_TINKOFF;
            default:
                return '';
        }
    }

    /**
     * Checks that an IPv4/IPv6 literal is strictly public (rejects private, loopback, link-local,
     * CGNAT 100.64.0.0/10, and IPv4-mapped IPv6 addresses like ::ffff:127.0.0.1).
     */
    private static function isPublicIpAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Unwrap IPv4-mapped IPv6 addresses (::ffff:a.b.c.d / ::ffff:xxxx:xxxx)
        if (strpos($ip, ':') !== false && function_exists('inet_pton')) {
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $mappedV4 = @inet_ntop(substr($packed, 12, 4));
                if (!is_string($mappedV4) || !self::isPublicIpAddress($mappedV4)) {
                    return false;
                }
            }
        }

        // Explicitly reject Carrier-Grade NAT 100.64.0.0/10 (RFC 6598)
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long === false || (($long & 0xFFC00000) === 0x64400000)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Strict HTTPS endpoint validation: allows standard HTTPS port 443 only and rejects
     * localhost, internal domains, private/reserved/CGNAT/IPv4-mapped IP ranges.
     */
    public static function validateHttpsEndpoint(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '' || strlen($trimmed) > 512) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        if (strtolower((string)$parts['scheme']) !== 'https') {
            return null;
        }

        if (isset($parts['port']) && (int)$parts['port'] !== 443) {
            return null;
        }

        if (!empty($parts['user']) || !empty($parts['pass'])) {
            return null;
        }

        $host = strtolower(trim((string)$parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal') {
            return null;
        }

        // If host is an IP literal, reject private/reserved/CGNAT/IPv4-mapped ranges directly
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicIpAddress($host)) {
                return null;
            }
            return $trimmed;
        }

        // Known official T-Bank hosts pass immediately; other hosts require public DNS resolution
        if (preg_match('/(^|\.)(tinkoff\.ru|tbank\.ru)$/i', $host)) {
            return $trimmed;
        }

        $resolvedIps = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $rec) {
                    if (!empty($rec['ip']) && is_string($rec['ip'])) {
                        $resolvedIps[] = $rec['ip'];
                    }
                    if (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                        $resolvedIps[] = $rec['ipv6'];
                    }
                }
            }
        }
        if (empty($resolvedIps)) {
            $fallbackIps = @gethostbynamel($host);
            if (is_array($fallbackIps)) {
                $resolvedIps = $fallbackIps;
            }
        }
        if (empty($resolvedIps)) {
            return null;
        }

        foreach ($resolvedIps as $ip) {
            if (!self::isPublicIpAddress((string)$ip)) {
                return null;
            }
        }

        return $trimmed;
    }

    /**
     * Validate custom PEM path: canonicalize, confine to allowed cert directories, check extension & X.509 syntax.
     */
    public static function validateCustomPemPath(string $path): ?string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || strpos($trimmed, "\0") !== false) {
            return null;
        }

        $real = realpath($trimmed);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            return null;
        }

        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pem', 'crt', 'cer'], true)) {
            return null;
        }

        $allowedBases = [
            realpath(__DIR__ . '/certs') ?: (__DIR__ . '/certs'),
            '/etc/ssl',
            '/etc/pki',
            '/usr/local/share/ca-certificates',
        ];
        if (defined('DIR_STORAGE') && realpath(DIR_STORAGE)) {
            $allowedBases[] = realpath(DIR_STORAGE);
        }

        $inAllowedDir = false;
        foreach ($allowedBases as $base) {
            $normBase = rtrim((string)$base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strpos($real, $normBase) === 0) {
                $inAllowedDir = true;
                break;
            }
        }

        if (!$inAllowedDir || filesize($real) > 1048576) {
            return null;
        }

        $content = (string)@file_get_contents($real);
        if (strpos($content, 'BEGIN CERTIFICATE') === false) {
            return null;
        }

        return $real;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Resolve writable directory for Mincifry CA bundle:
     * prefers library/tbank/certs, falls back to DIR_STORAGE/tbank_certs if library folder is read-only.
     */
    public static function getWritableCertDir(): string
    {
        $primary = __DIR__ . '/certs';
        if ((is_dir($primary) && is_writable($primary)) || (!is_dir($primary) && @mkdir($primary, 0755, true) && is_writable($primary))) {
            return $primary;
        }

        if (defined('DIR_STORAGE') && DIR_STORAGE !== '') {
            $storageDir = rtrim((string)DIR_STORAGE, '/\\') . '/tbank_certs';
            if ((is_dir($storageDir) && is_writable($storageDir)) || (!is_dir($storageDir) && @mkdir($storageDir, 0755, true) && is_writable($storageDir))) {
                return $storageDir;
            }
        }

        return $primary;
    }

    public static function getMincifryBundlePath(): string
    {
        $writablePath = self::getWritableCertDir() . '/russian_trusted_bundle.pem';
        $candidates   = [$writablePath, __DIR__ . '/certs/russian_trusted_bundle.pem'];
        if (defined('DIR_STORAGE') && DIR_STORAGE !== '') {
            $candidates[] = rtrim((string)DIR_STORAGE, '/\\') . '/tbank_certs/russian_trusted_bundle.pem';
        }
        $candidates = array_values(array_unique($candidates));

        $bestPath  = null;
        $bestMtime = -1;
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path) && filesize($path) > 512) {
                $mtime = (int)@filemtime($path);
                // Prefer the freshest bundle; tie-break in favor of writablePath (listed first)
                if ($bestPath === null || $mtime > $bestMtime) {
                    $bestPath  = $path;
                    $bestMtime = $mtime;
                }
            }
        }

        return $bestPath !== null ? $bestPath : $writablePath;
    }

    public static function getCertStatusPath(): string
    {
        $primaryDir = __DIR__ . '/certs';
        $primary    = $primaryDir . '/.cert_status.json';
        if ((is_file($primary) && is_writable($primary)) || (is_dir($primaryDir) && is_writable($primaryDir))) {
            return $primary;
        }
        return self::getWritableCertDir() . '/.cert_status.json';
    }

    public static function getCertLockPath(): string
    {
        return self::getWritableCertDir() . '/.cert_refresh.lock';
    }

    /**
     * Ultra-fast local inspection of russian_trusted_bundle.pem (< 0.1ms via cached valid_to_ts, zero network calls).
     * Parses embedded X.509 certificates only when bundle file mtime changes or cache is absent.
     */
    public static function inspectMincifryBundle(bool $skipCache = false): array
    {
        $bundlePath = self::getMincifryBundlePath();
        $meta       = self::readCertStatusMeta();
        $now        = time();

        $result = [
            'exists'             => false,
            'valid'              => false,
            'expired'            => false,
            'expiring_soon'      => false,
            'needs_auto_refresh' => true,
            'path'               => $bundlePath,
            'updated_at'         => '',
            'valid_to'           => '',
            'valid_to_ts'        => 0,
            'days_left'          => 0,
            'mincifry_certs'     => [],
            'total_certs'        => 0,
            'last_error'         => (string)($meta['last_error'] ?? ''),
            'last_attempt_at'    => (string)($meta['last_attempt_at'] ?? ''),
            'source'             => (string)($meta['source'] ?? ''),
        ];

        if (!is_file($bundlePath) || !is_readable($bundlePath) || filesize($bundlePath) < 512) {
            return $result;
        }

        $mtime                = (int)@filemtime($bundlePath);
        $result['exists']     = true;
        $result['updated_at'] = $mtime > 0 ? date('Y-m-d H:i:s', $mtime) : '';

        // Fast path: reuse cached valid_to_ts when bundle file has not changed (< 0.1ms, no file read / OpenSSL parse)
        $cachedMtime     = (int)($meta['bundle_mtime'] ?? 0);
        $cachedValidToTs = (int)($meta['valid_to_ts'] ?? 0);
        $cachedPath      = (string)($meta['bundle_path'] ?? '');
        if (!$skipCache && $mtime > 0 && $cachedMtime === $mtime && $cachedValidToTs > 0 && ($cachedPath === '' || $cachedPath === $bundlePath)) {
            $daysLeft                     = (int)floor(($cachedValidToTs - $now) / 86400);
            $result['valid_to_ts']        = $cachedValidToTs;
            $result['valid_to']           = date('Y-m-d', $cachedValidToTs);
            $result['days_left']          = $daysLeft;
            $result['expired']            = $cachedValidToTs <= $now || $daysLeft <= 0;
            $result['expiring_soon']      = !$result['expired'] && $daysLeft <= self::CERT_EXPIRY_WARNING_DAYS;
            $result['valid']              = !$result['expired'];
            $result['needs_auto_refresh'] = $result['expired'] || $result['expiring_soon'];
            $result['total_certs']        = (int)($meta['total_certs'] ?? 0);
            $result['mincifry_certs']     = is_array($meta['mincifry_certs'] ?? null) ? $meta['mincifry_certs'] : [];
            return $result;
        }

        $raw = (string)@file_get_contents($bundlePath);
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $raw, $matches);
        $blocks = $matches[0] ?? [];
        $result['total_certs'] = count($blocks);

        if (empty($blocks)) {
            return $result;
        }

        $minValidToTs  = null;
        $mincifryFound = [];
        $anyExpired    = false;

        foreach ($blocks as $pemBlock) {
            if (!function_exists('openssl_x509_parse')) {
                continue;
            }
            $parsed = @openssl_x509_parse($pemBlock);
            if (!is_array($parsed) || empty($parsed['validTo_time_t'])) {
                continue;
            }

            $cn = (string)($parsed['subject']['CN'] ?? '');
            $org = (string)($parsed['subject']['O'] ?? '');
            $isRussianTrusted = (stripos($cn, 'Russian Trusted') !== false)
                || (stripos($org, 'Ministry of Digital') !== false)
                || (stripos($cn, 'Минцифр') !== false);

            if ($isRussianTrusted) {
                $validToTs = (int)$parsed['validTo_time_t'];
                $daysLeft  = (int)floor(($validToTs - $now) / 86400);
                if ($validToTs <= $now) {
                    $anyExpired = true;
                }
                if ($minValidToTs === null || $validToTs < $minValidToTs) {
                    $minValidToTs = $validToTs;
                }
                $mincifryFound[] = [
                    'cn'        => $cn,
                    'valid_to'  => date('Y-m-d', $validToTs),
                    'days_left' => $daysLeft,
                    'expired'   => $validToTs <= $now,
                ];
            }
        }

        $result['mincifry_certs'] = $mincifryFound;

        // If OpenSSL extension is unavailable, treat non-empty bundle as valid fallback
        if (!function_exists('openssl_x509_parse')) {
            $result['valid']              = true;
            $result['needs_auto_refresh'] = false;
            return $result;
        }

        if (empty($mincifryFound)) {
            $result['valid']              = false;
            $result['needs_auto_refresh'] = true;
            return $result;
        }

        $daysLeft                     = (int)floor(($minValidToTs - $now) / 86400);
        $result['valid_to_ts']        = (int)$minValidToTs;
        $result['valid_to']           = date('Y-m-d', (int)$minValidToTs);
        $result['days_left']          = $daysLeft;
        $result['expired']            = $anyExpired || $daysLeft <= 0;
        $result['expiring_soon']      = !$result['expired'] && $daysLeft <= self::CERT_EXPIRY_WARNING_DAYS;
        $result['valid']              = !$result['expired'];
        $result['needs_auto_refresh'] = $result['expired'] || $result['expiring_soon'];

        // Cache parsed timestamps so future requests stay < 0.1ms without touching last_attempt_ts
        self::writeCertStatusMeta([
            'bundle_path'    => $bundlePath,
            'bundle_mtime'   => $mtime,
            'valid_to_ts'    => (int)$minValidToTs,
            'total_certs'    => $result['total_certs'],
            'mincifry_certs' => $mincifryFound,
        ], false);

        return $result;
    }

    /**
     * Auto-fetch on first run or proactively auto-renew when expired/expiring soon (< 30 days).
     * Uses non-blocking flock() and smart cooldowns (24h while valid, 15m after failure) to avoid delays or stampedes.
     */
    public static function ensureMincifryCertificates(bool $force = false, ?callable $logCallback = null): array
    {
        $info = self::inspectMincifryBundle($force);
        if (!$force && !$info['needs_auto_refresh']) {
            return [
                'success' => true,
                'action'  => 'up_to_date',
                'info'    => $info,
            ];
        }

        $now = time();
        if (!$force) {
            $meta          = self::readCertStatusMeta();
            $lastAttemptTs = (int)($meta['last_attempt_ts'] ?? 0);

            // While existing bundle is still valid (expiring within 30 days), check gu-st.ru at most once per 24h
            if ($info['valid'] && $lastAttemptTs > 0 && ($now - $lastAttemptTs) < self::AUTO_RENEW_COOLDOWN_SECONDS) {
                return [
                    'success' => true,
                    'action'  => 'up_to_date',
                    'info'    => $info,
                ];
            }

            // When missing/expired and previous attempt failed, respect 15-minute retry cooldown
            if (!$info['valid'] && $lastAttemptTs > 0 && ($now - $lastAttemptTs) < self::AUTO_RETRY_COOLDOWN_SECONDS && !empty($meta['last_error'])) {
                return [
                    'success' => false,
                    'action'  => 'throttled',
                    'error'   => (string)$meta['last_error'],
                    'info'    => $info,
                ];
            }
        }

        // Non-blocking lock prevents concurrent checkout / webhook requests from stampeding gu-st.ru
        $lockFp = @fopen(self::getCertLockPath(), 'c');
        if (is_resource($lockFp)) {
            if (!@flock($lockFp, LOCK_EX | LOCK_NB)) {
                @fclose($lockFp);
                return [
                    'success' => (bool)$info['valid'],
                    'action'  => 'locked',
                    'info'    => $info,
                ];
            }
        }

        try {
            return self::refreshMincifryCertificates($logCallback, $force);
        } finally {
            if (is_resource($lockFp)) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    /**
     * Zero-latency silent background check & renewal (safe to call after fastcgi_finish_request() or in shutdown).
     * Never throws exceptions or emits output.
     */
    public static function maybeRefreshMincifrySilently(?callable $logCallback = null): void
    {
        try {
            $info = self::inspectMincifryBundle(false);
            if (!$info['needs_auto_refresh']) {
                return;
            }
            self::ensureMincifryCertificates(false, $logCallback);
        } catch (\Throwable $e) {
            self::logCertEvent('ERROR', 'TLS_CERT_SILENT_REFRESH', [
                'error' => $e->getMessage(),
            ], $logCallback);
        }
    }

    /**
     * Register a once-per-request shutdown hook that flushes PHP-FPM response first, then renews expiring certs silently.
     */
    public static function scheduleBackgroundCertMaintenance(?callable $logCallback = null): void
    {
        if (self::$shutdownRefreshRegistered) {
            return;
        }

        $info = self::inspectMincifryBundle(false);
        if (!$info['needs_auto_refresh']) {
            return;
        }

        self::$shutdownRefreshRegistered = true;
        register_shutdown_function(static function () use ($logCallback): void {
            if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                @session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            self::maybeRefreshMincifrySilently($logCallback);
        });
    }

    /**
     * Downloads official Russian Trusted Root CA & Sub CA certificates from gu-st.ru (Минцифры РФ),
     * validates X.509 structure, and atomically writes russian_trusted_bundle.pem merged with system CA.
     */
    public static function refreshMincifryCertificates(?callable $logCallback = null, bool $force = false): array
    {
        $targetPath = self::getWritableCertDir() . '/russian_trusted_bundle.pem';
        $certDir    = dirname($targetPath);

        if (!is_dir($certDir) && !@mkdir($certDir, 0755, true)) {
            $err = 'Не удалось создать каталог сертификатов: ' . $certDir . '. Проверьте права записи (chmod 755).';
            self::writeCertStatusMeta(['last_error' => $err, 'source' => 'auto']);
            self::logCertEvent('ERROR', 'TLS_CERT_AUTO_UPDATE', ['error' => $err, 'dir' => $certDir], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        if (!is_writable($certDir)) {
            $err = 'Каталог ' . $certDir . ' недоступен для записи PHP. Установите права 755/775 или загрузите сертификат вручную.';
            self::writeCertStatusMeta(['last_error' => $err, 'source' => 'auto']);
            self::logCertEvent('ERROR', 'TLS_CERT_AUTO_UPDATE', ['error' => $err, 'dir' => $certDir], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        $rootFetch = self::fetchPublicFileWithFallback([self::MINCIFRY_ROOT_PEM_URL, self::MINCIFRY_ROOT_DER_URL]);
        $subFetch  = self::fetchPublicFileWithFallback([self::MINCIFRY_SUB_PEM_URL, self::MINCIFRY_SUB_DER_URL]);

        if (!$rootFetch['ok']) {
            $err = 'Не удалось загрузить корневой сертификат Минцифры с gu-st.ru (' . $rootFetch['error'] . '). Загрузите сертификат вручную.';
            self::writeCertStatusMeta(['last_error' => $err, 'source' => 'auto']);
            self::logCertEvent('ERROR', 'TLS_CERT_AUTO_UPDATE', ['stage' => 'root_ca', 'error' => $err, 'transport' => $rootFetch['error']], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        if (!$subFetch['ok']) {
            $err = 'Не удалось загрузить промежуточный сертификат Минцифры с gu-st.ru (' . $subFetch['error'] . '). Загрузите сертификат вручную.';
            self::writeCertStatusMeta(['last_error' => $err, 'source' => 'auto']);
            self::logCertEvent('ERROR', 'TLS_CERT_AUTO_UPDATE', ['stage' => 'sub_ca', 'error' => $err, 'transport' => $subFetch['error']], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        return self::writeValidatedBundle([$rootFetch['body'], $subFetch['body']], 'auto_gu_st', $logCallback, $force);
    }

    /**
     * Save manually uploaded certificate(s) (.pem / .crt / .cer, including binary DER auto-conversion).
     *
     * @param array<int,string> $rawContents Raw uploaded file bytes
     */
    public static function saveUploadedCertificates(array $rawContents, ?callable $logCallback = null): array
    {
        if (empty($rawContents)) {
            return ['success' => false, 'error' => 'Не передан файл сертификата.'];
        }

        return self::writeValidatedBundle($rawContents, 'manual_upload', $logCallback, true);
    }

    /**
     * Converts DER to PEM if needed, validates X.509 certificates, protects against downgrades, merges with system CA, and writes atomically.
     */
    private static function writeValidatedBundle(array $rawBlobs, string $source, ?callable $logCallback = null, bool $force = false): array
    {
        $validPems         = [];
        $candidateMinValid = null;

        foreach ($rawBlobs as $raw) {
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }
            if (strlen($raw) > 524288) {
                $err = 'Размер файла сертификата превышает допустимый лимит 512 КБ.';
                self::writeCertStatusMeta(['last_error' => $err, 'source' => $source]);
                self::logCertEvent('ERROR', 'TLS_CERT_VALIDATION', ['error' => $err, 'source' => $source], $logCallback);
                return ['success' => false, 'error' => $err];
            }

            // Extract PEM blocks or convert binary DER (.cer) to PEM
            if (strpos($raw, '-----BEGIN CERTIFICATE-----') !== false) {
                preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $raw, $m);
                $candidates = $m[0] ?? [];
            } else {
                $pem = "-----BEGIN CERTIFICATE-----\n"
                     . chunk_split(base64_encode($raw), 64, "\n")
                     . "-----END CERTIFICATE-----";
                $candidates = [$pem];
            }

            foreach ($candidates as $pemCandidate) {
                if (function_exists('openssl_x509_parse')) {
                    $parsed = @openssl_x509_parse($pemCandidate);
                    if (!is_array($parsed) || empty($parsed['validTo_time_t'])) {
                        continue;
                    }
                    $validToTs = (int)$parsed['validTo_time_t'];
                    if ($candidateMinValid === null || $validToTs < $candidateMinValid) {
                        $candidateMinValid = $validToTs;
                    }
                }
                $validPems[] = trim($pemCandidate);
            }
        }

        if (empty($validPems)) {
            $err = 'Загруженный файл не содержит валидных X.509 сертификатов (PEM / CRT / CER).';
            self::writeCertStatusMeta(['last_error' => $err, 'source' => $source]);
            self::logCertEvent('ERROR', 'TLS_CERT_VALIDATION', ['error' => $err, 'source' => $source], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        // On background proactive renewal (non-forced), never overwrite an existing healthy Root+Sub bundle with an older or identical-expiry one.
        // When $force === true (manual refresh / TLS_CERT_AUTO_RECOVERY) or existing bundle has fewer than 2 Mincifry certs, always rewrite atomically.
        if (!$force && $source === 'auto_gu_st' && $candidateMinValid !== null) {
            $existingInfo = self::inspectMincifryBundle(false);
            $existingCertCount = is_array($existingInfo['mincifry_certs'] ?? null) ? count($existingInfo['mincifry_certs']) : 0;
            if ($existingInfo['valid'] && $existingCertCount >= 2 && (int)$existingInfo['valid_to_ts'] >= $candidateMinValid) {
                self::writeCertStatusMeta(['last_error' => '', 'source' => $source]);
                return [
                    'success' => true,
                    'action'  => 'up_to_date',
                    'path'    => $existingInfo['path'],
                    'info'    => $existingInfo,
                ];
            }
        }

        $targetPath = self::getWritableCertDir() . '/russian_trusted_bundle.pem';
        $certDir    = dirname($targetPath);
        if (!is_dir($certDir)) {
            @mkdir($certDir, 0755, true);
        }

        $systemBundle = self::detectSystemCaBundle();
        $systemPem    = ($systemBundle && is_readable($systemBundle)) ? (string)@file_get_contents($systemBundle) : '';

        $header = "# Combined CA Bundle (System CA + Russian Trusted Root & Sub CA - Mincifry RF)\n"
                . "# Source: " . $source . " | Updated: " . gmdate('Y-m-d H:i:s') . " UTC\n\n";

        $combined = $header
            . ($systemPem !== '' ? trim($systemPem) . "\n\n" : '')
            . implode("\n\n", array_unique($validPems)) . "\n";

        // Atomic write via temp file + rename
        $tmpFile = @tempnam($certDir, 'tbank_ca_');
        if ($tmpFile === false || @file_put_contents($tmpFile, $combined, LOCK_EX) === false) {
            if ($tmpFile && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
            $err = 'Не удалось записать файл связки сертификатов: ' . $targetPath;
            self::writeCertStatusMeta(['last_error' => $err, 'source' => $source]);
            self::logCertEvent('ERROR', 'TLS_CERT_WRITE', ['error' => $err, 'path' => $targetPath], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        @chmod($tmpFile, 0644);
        if (!@rename($tmpFile, $targetPath)) {
            @unlink($tmpFile);
            $err = 'Не удалось обновить файл ' . $targetPath . ' (проверьте права доступа).';
            self::writeCertStatusMeta(['last_error' => $err, 'source' => $source]);
            self::logCertEvent('ERROR', 'TLS_CERT_WRITE', ['error' => $err, 'path' => $targetPath], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        self::writeCertStatusMeta(['last_error' => '', 'source' => $source]);
        $info = self::inspectMincifryBundle(true);

        self::logCertEvent('INFO', 'TLS_CERT_UPDATED', [
            'source'   => $source,
            'valid_to' => $info['valid_to'],
            'bytes'    => strlen($combined),
        ], $logCallback);

        return [
            'success'     => true,
            'action'      => 'updated',
            'path'        => $targetPath,
            'bytes'       => strlen($combined),
            'has_system'  => $systemPem !== '',
            'updated_utc' => gmdate('Y-m-d H:i:s'),
            'info'        => $info,
        ];
    }

    /**
     * Always log critical TLS certificate events to both DB log callback and tbank_acquiring.log.
     */
    public static function logCertEvent(string $level, string $method, array $context, ?callable $logCallback = null): void
    {
        if ($logCallback !== null) {
            try {
                call_user_func($logCallback, $level, $method, $context);
            } catch (\Throwable $e) {
                // Never break flow due to logging failure
            }
        }

        if (defined('DIR_LOGS')) {
            $logFile = DIR_LOGS . 'tbank_acquiring.log';
            if (is_file($logFile) && @filesize($logFile) > 5242880) {
                @rename($logFile, $logFile . '.1');
            }
            $line    = sprintf(
                "[%s] [%s] [%s] %s\n",
                date('Y-m-d H:i:s'),
                $level,
                $method,
                json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * Compute SHA-256 Token according to T-Bank Acquiring API v2 spec:
     * Only root-level scalar values are included; Token, Receipt, DATA, Shops and arrays/objects are excluded.
     */
    public function generateToken(array $params): string
    {
        $filtered = [];

        foreach ($params as $key => $value) {
            if ($key === 'Token' || $value === null || is_array($value) || is_object($value)) {
                continue;
            }
            if (is_bool($value)) {
                $filtered[$key] = $value ? 'true' : 'false';
            } else {
                $filtered[$key] = (string)$value;
            }
        }

        $filtered['Password'] = $this->secretKey;
        ksort($filtered, SORT_STRING);

        return hash('sha256', implode('', array_values($filtered)));
    }

    /**
     * Timing-safe webhook Token verification (rejects when secretKey is empty).
     */
    public function verifyToken(array $payload): bool
    {
        if ($this->secretKey === '' || empty($payload['Token']) || !is_string($payload['Token'])) {
            return false;
        }

        $receivedToken = strtolower(trim($payload['Token']));
        if (!preg_match('/^[0-9a-f]{64}$/', $receivedToken)) {
            return false;
        }

        $expectedToken = strtolower($this->generateToken($payload));

        return hash_equals($expectedToken, $receivedToken);
    }

    public function init(array $params): array
    {
        $payload = array_merge(['TerminalKey' => $this->terminalKey], $params);
        $meta = [];
        $response = $this->request('POST', 'Init', $payload, true, $meta);
        $response['_http_status'] = (int)($meta['http_code'] ?? 0);
        return $response;
    }

    public function checkOrder(string $reference): array
    {
        $meta = [];
        $response = $this->request('POST', 'CheckOrder', [
            'TerminalKey' => $this->terminalKey, 'OrderId' => $reference,
        ], true, $meta);
        $response['_http_status'] = (int)($meta['http_code'] ?? 0);
        return $response;
    }

    public function confirm(string $paymentId, ?int $amountKopeks = null, ?array $receipt = null): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'PaymentId'   => $paymentId,
        ];
        if ($amountKopeks !== null && $amountKopeks > 0) {
            $payload['Amount'] = $amountKopeks;
        }
        if ($receipt !== null) {
            $payload['Receipt'] = $receipt;
        }
        return $this->request('POST', 'Confirm', $payload, true);
    }

    /** Identical retries at the same ledger balance refer to one bank operation. The 30-character form also fits AlfaPay. */
    public static function cancellationRequestId(string $paymentId, bool $isHold, int $alreadyCancelled, int $amount, ?array $receipt): string
    {
        $items = json_encode($receipt['Items'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($items === false) {
            throw new \RuntimeException('Не удалось подготовить состав операции для отправки в банк.');
        }
        return substr(hash('sha256', implode('|', [$paymentId, $isHold ? 'release' : 'refund', $alreadyCancelled, $amount, $items])), 0, 30);
    }

    public function cancel(string $paymentId, ?int $amountKopeks = null, ?array $receipt = null, ?string $externalRequestId = null): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'PaymentId'   => $paymentId,
        ];
        if ($amountKopeks !== null && $amountKopeks > 0) {
            $payload['Amount'] = $amountKopeks;
        }
        if ($receipt !== null) {
            $payload['Receipt'] = $receipt;
        }
        if ($externalRequestId !== null) {
            $payload['ExternalRequestId'] = $externalRequestId;
        }
        return $this->request('POST', 'Cancel', $payload, true);
    }

    public function getState(string $paymentId, ?string $ip = null): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'PaymentId'   => $paymentId,
        ];
        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP)) {
            $payload['IP'] = $ip;
        }
        $result = $this->request('POST', 'GetState', $payload, true);
        if (!empty($result['Success']) && ((isset($result['PaymentId']) && (string)$result['PaymentId'] !== $paymentId)
            || (isset($result['TerminalKey']) && (string)$result['TerminalKey'] !== (string)$this->terminalKey))) {
            return ['Success' => false, 'ErrorCode' => 'STATE_IDENTITY_MISMATCH', 'Message' => 'Ответ банка относится к другому платежу или терминалу.'];
        }
        return $result;
    }

    public function getQr(string $paymentId, string $dataType = 'PAYLOAD'): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'PaymentId'   => $paymentId,
            'DataType'    => in_array($dataType, ['PAYLOAD', 'IMAGE'], true) ? $dataType : 'PAYLOAD',
        ];
        return $this->request('POST', 'GetQr', $payload, true);
    }

    public function getTinkoffPayStatus(): array
    {
        $path = 'TinkoffPay/terminals/' . rawurlencode($this->terminalKey) . '/status';
        return $this->request('GET', $path, [], false);
    }

    public function getTinkoffPayLink(string $paymentId, string $version = '2.0'): array
    {
        $path = 'TinkoffPay/transactions/' . rawurlencode($paymentId) . '/versions/' . rawurlencode($version) . '/link';
        return $this->request('GET', $path, [], false);
    }

    public function sendClosingReceipt(string $paymentId, array $receipt): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'PaymentId'   => $paymentId,
            'Receipt'     => $receipt,
        ];
        $meta = [];
        $response = $this->request('POST', '../cashbox/SendClosingReceipt', $payload, true, $meta);
        $response['_http_status'] = (int)($meta['http_code'] ?? 0);
        return $response;
    }

    public function charge(string $paymentId, string $rebillId, ?string $ip = null): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'PaymentId'   => $paymentId,
            'RebillId'    => $rebillId,
        ];
        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP)) {
            $payload['IP'] = $ip;
        }
        return $this->request('POST', 'Charge', $payload, true);
    }

    /**
     * Fetches saved cards bound to a merchant CustomerKey (/v2/GetCardList).
     */
    public function getCardList(string $customerKey): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'CustomerKey' => trim($customerKey),
        ];
        return $this->request('POST', 'GetCardList', $payload, true);
    }

    /**
     * Unbinds / removes a saved card for a CustomerKey (/v2/RemoveCard).
     */
    public function removeCard(string $customerKey, string $cardId): array
    {
        $payload = [
            'TerminalKey' => $this->terminalKey,
            'CustomerKey' => trim($customerKey),
            'CardId'      => trim($cardId),
        ];
        return $this->request('POST', 'RemoveCard', $payload, true);
    }

    public function testConnection(): array
    {
        $start = microtime(true);
        $meta  = [];
        $res   = $this->request('GET', 'TinkoffPay/terminals/' . rawurlencode($this->terminalKey) . '/status', [], false, $meta);
        $ms    = (int)round((microtime(true) - $start) * 1000);
        $certReady = ($this->sslMode === 'mincifry_bundle')
            ? !empty(self::inspectMincifryBundle(false)['valid'])
            : true;

        $transportOk    = empty($res['_transport_error']);
        $httpCode       = (int)($meta['http_code'] ?? 0);
        $probeJsonValid = is_array($res) && (string)($res['ErrorCode'] ?? '') !== 'INVALID_JSON';
        $probeIsApiJson = $probeJsonValid && (
            array_key_exists('Success', $res)
            || array_key_exists('ErrorCode', $res)
            || array_key_exists('Params', $res)
            || array_key_exists('TerminalKey', $res)
        );

        $tlsOk              = $transportOk;
        $jsonValid          = $probeIsApiJson;
        $apiReachable       = $transportOk && $probeIsApiJson && $httpCode >= 200 && $httpCode < 500;
        $hasKeys            = (trim($this->terminalKey) !== '' && trim($this->secretKey) !== '');
        $authOk             = false;
        $authStatus         = $hasKeys ? 'failed' : 'skipped';
        $authError          = $hasKeys ? '' : 'Не заполнены TerminalKey и/или Пароль терминала (Secret) — подпись SHA-256 не проверялась.';
        $authCheck          = null;
        $authMeta           = [];
        $operationErrorCode = '';
        $operationMessage   = '';
        $operationNote      = '';

        if (!$transportOk) {
            $authError = 'Сетевая или TLS-ошибка при подключении к API: ' . (string)($meta['curl_error'] ?? ($res['Message'] ?? 'нет ответа'));
        } elseif (!$hasKeys && !$probeIsApiJson) {
            $authError = 'Сервер вернул не-JSON ответ (HTTP ' . $httpCode . ', вероятно HTML-страница ошибки или WAF) — доступность API Т-Банк не подтверждена.';
        }

        if ($tlsOk && $hasKeys) {
            $authCheck = $this->request('POST', 'GetState', [
                'TerminalKey' => $this->terminalKey,
                'PaymentId'   => '0',
            ], true, $authMeta);

            $authHttpCode      = (int)($authMeta['http_code'] ?? 0);
            $authTransportOk   = empty($authCheck['_transport_error']);
            $authJsonValid     = is_array($authCheck) && (string)($authCheck['ErrorCode'] ?? '') !== 'INVALID_JSON';
            $authIsTbankJson   = $authJsonValid && (
                array_key_exists('Success', $authCheck)
                || array_key_exists('ErrorCode', $authCheck)
            );

            if (!$authTransportOk) {
                $tlsOk        = false;
                $apiReachable = false;
                $jsonValid    = false;
                $authOk       = false;
                $authStatus   = 'failed';
                $authError    = 'Ошибка транспорта/TLS при проверке подписи GetState: ' . (string)($authMeta['curl_error'] ?? ($authCheck['Message'] ?? 'нет ответа'));
            } elseif (!$authIsTbankJson) {
                // Reject HTML error pages, WAF/proxy pages, or arbitrary non-API responses instead of treating them as valid auth
                $apiReachable = false;
                $jsonValid    = false;
                $authOk       = false;
                $authStatus   = 'failed';
                $authError    = 'Сервер вернул некорректный не-JSON ответ на GetState (HTTP ' . $authHttpCode . ', вероятно HTML-страница ошибки/прокси) — авторизация и API не подтверждены.';
            } else {
                $apiReachable = true;
                $jsonValid    = true;

                $errCode = trim((string)($authCheck['ErrorCode'] ?? ''));
                $msgPart = trim((string)($authCheck['Message'] ?? ''));
                $detPart = trim((string)($authCheck['Details'] ?? ''));
                $errText = trim($msgPart . ' ' . $detPart);

                $operationErrorCode = $errCode;
                $operationMessage   = ($msgPart !== '' && $detPart !== '' && $detPart !== $msgPart)
                    ? ($msgPart . ' — ' . $detPart)
                    : ($msgPart !== '' ? $msgPart : $detPart);

                $isTokenError = (
                    $errCode === '204'
                    || stripos($errText, 'неверный токен') !== false
                    || stripos($errText, 'invalid token') !== false
                    || stripos($errText, 'подпись') !== false
                );
                // Only classify genuine terminal-not-found/disabled codes as invalid TerminalKey.
                // Do NOT treat operation-level errors on PaymentId=0 (such as DEMO ErrorCode 325 / 6 / 8 / 105 / 304) as bad TerminalKey.
                $isTerminalError = (
                    in_array($errCode, ['101', '309'], true)
                    || stripos($errText, 'терминал не найден') !== false
                    || stripos($errText, 'terminal not found') !== false
                    || stripos($errText, 'неверный терминал') !== false
                    || stripos($errText, 'invalid terminal') !== false
                    || stripos($errText, 'терминал заблокирован') !== false
                    || stripos($errText, 'доступ к терминалу') !== false
                );
                $isAccessDenied = (
                    in_array($authHttpCode, [401, 403], true)
                    || in_array($errCode, ['9', '104', '401', '403'], true)
                    || stripos($errText, 'access denied') !== false
                    || stripos($errText, 'forbidden') !== false
                    || stripos($errText, 'unauthorized') !== false
                    || stripos($errText, 'доступ запрещ') !== false
                    || stripos($errText, 'not allowed') !== false
                    || stripos($errText, 'ip не разреш') !== false
                );

                // Strict allowlist: confirm authorization ONLY on HTTP 200 with either Success=true (ErrorCode 0)
                // or a known T-Bank API v2 GetState(PaymentId=0) operation error code (6, 8, 105, 304, 325).
                $hasSuccessTrue = array_key_exists('Success', $authCheck)
                    && ($authCheck['Success'] === true || $authCheck['Success'] === 'true')
                    && ($errCode === '' || $errCode === '0');
                $isKnownOperationCode = array_key_exists('Success', $authCheck)
                    && ($authCheck['Success'] === false || $authCheck['Success'] === 'false')
                    && in_array($errCode, ['6', '8', '105', '304', '325'], true);

                if ($isTokenError) {
                    $authOk     = false;
                    $authStatus = 'failed';
                    $authError  = 'Неверный Пароль терминала (Secret) — подпись SHA-256 отклонена банком (ErrorCode ' . ($errCode !== '' ? $errCode : '204') . ').';
                } elseif ($isTerminalError) {
                    $authOk     = false;
                    $authStatus = 'failed';
                    $authError  = 'Неверный TerminalKey — терминал не найден или недоступен в выбранном окружении (ErrorCode ' . ($errCode !== '' ? $errCode : '309') . ').';
                } elseif ($isAccessDenied) {
                    $authOk     = false;
                    $authStatus = 'failed';
                    $authError  = 'Доступ к API отклонен (HTTP ' . $authHttpCode
                        . ($errCode !== '' ? (', ErrorCode ' . $errCode) : '')
                        . ($operationMessage !== '' ? (': ' . $operationMessage) : '')
                        . ') — авторизация не подтверждена.';
                } elseif ($authHttpCode !== 200) {
                    $authOk     = false;
                    $authStatus = 'failed';
                    $authError  = 'API вернул нестандартный HTTP ' . $authHttpCode
                        . ($errCode !== '' ? (' (ErrorCode ' . $errCode . ')') : '')
                        . ' — авторизация не подтверждена.';
                } elseif ($hasSuccessTrue || $isKnownOperationCode) {
                    $authOk     = true;
                    $authStatus = 'verified';
                    $authError  = '';
                    if ($errCode !== '' && $errCode !== '0') {
                        $operationNote = 'Тестовый запрос GetState(PaymentId=0) ожидаемо вернул ошибку операции ErrorCode ' . $errCode
                            . ($operationMessage !== '' ? (' (' . $operationMessage . ')') : '')
                            . ' — API доступен, TerminalKey и подпись SHA-256 приняты банком.';
                    } else {
                        $operationNote = 'Тестовый запрос GetState выполнен успешно.';
                    }
                } else {
                    $authOk     = false;
                    $authStatus = 'unverified';
                    $authError  = 'Ответ API не подтверждает авторизацию (ErrorCode '
                        . ($errCode !== '' ? $errCode : 'не указан')
                        . ($operationMessage !== '' ? (': ' . $operationMessage) : '')
                        . ') — проверьте ключи терминала, окружение и доступность метода GetState.';
                }
            }
        }

        return [
            'ok'                   => $tlsOk && $apiReachable && $jsonValid && $authOk,
            'tls_ok'               => $tlsOk,
            'api_reachable'        => $apiReachable,
            'json_valid'           => $jsonValid,
            'auth_ok'              => $authOk,
            'auth_status'          => $authStatus,
            'auth_error'           => $authError,
            'operation_error_code' => $operationErrorCode,
            'operation_message'    => $operationMessage,
            'operation_note'       => $operationNote,
            'endpoint'             => $this->baseUrl,
            'ssl_mode'             => $this->sslMode,
            'http_transport'       => $meta['transport'] ?? '',
            'ca_bundle_used'       => $meta['ca_bundle'] ?? 'system',
            'mincifry_ready'       => $certReady,
            'terminal_key_filled'  => trim($this->terminalKey) !== '',
            'secret_key_filled'    => trim($this->secretKey) !== '',
            'http_code'            => $httpCode,
            'auth_http_code'       => (int)($authMeta['http_code'] ?? 0),
            'latency_ms'           => $ms,
            'curl_error'           => $meta['curl_error'] ?? '',
            'cert_issuer'          => $meta['cert_issuer'] ?? '',
            'response'             => $res,
            'auth_response'        => $authCheck,
        ];
    }

    public static function detectSystemCaBundle(): ?string
    {
        $candidates = [
            ini_get('curl.cainfo') ?: '',
            ini_get('openssl.cafile') ?: '',
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/ca-bundle.pem',
            '/etc/ssl/cert.pem',
        ];

        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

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

    private static function fetchPublicFileWithFallback(array $urls): array
    {
        $lastErr = 'Нет доступных URL';
        foreach ($urls as $url) {
            $res = self::fetchPublicFile((string)$url);
            if (!empty($res['ok'])) {
                return $res;
            }
            $lastErr = (string)($res['error'] ?? $lastErr);
        }
        return ['ok' => false, 'body' => '', 'error' => $lastErr];
    }

    private static function fetchPublicFile(string $url): array
    {
        $curlErr = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; OpenCart-TBank-Module/' . self::MODULE_VERSION . ')');
            if (defined('CURL_HTTP_VERSION_1_1')) {
                curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
            }
            $body  = curl_exec($ch);
            $errno = curl_errno($ch);
            $err   = curl_error($ch);
            $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            if ($errno === 0 && $body !== false && $code === 200 && strlen((string)$body) > 128) {
                return ['ok' => true, 'body' => (string)$body, 'error' => ''];
            }
            $curlErr = ($errno !== 0) ? ('cURL #' . $errno . ': ' . $err) : ('HTTP ' . $code);
        } else {
            $curlErr = 'Расширение PHP cURL недоступно';
        }

        // Secondary fallback via PHP HTTPS stream wrapper if allow_url_fopen is enabled
        if (ini_get('allow_url_fopen')) {
            $ctx = stream_context_create([
                'http' => [
                    'method'  => 'GET',
                    'timeout' => 12,
                    'header'  => "User-Agent: Mozilla/5.0 (compatible; OpenCart-TBank-Module/" . self::MODULE_VERSION . ")\r\n",
                ],
                'ssl' => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $streamBody = @file_get_contents($url, false, $ctx);
            if (is_string($streamBody) && strlen($streamBody) > 128) {
                return ['ok' => true, 'body' => $streamBody, 'error' => ''];
            }
        }

        return ['ok' => false, 'body' => '', 'error' => $curlErr];
    }

    private static function readCertStatusMeta(): array
    {
        $path = self::getCertStatusPath();
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $decoded = json_decode((string)@file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function writeCertStatusMeta(array $fields, bool $recordAttempt = true): void
    {
        $path = self::getCertStatusPath();
        $dir  = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $extra = $recordAttempt ? [
            'last_attempt_ts' => time(),
            'last_attempt_at' => date('Y-m-d H:i:s'),
        ] : [];
        $data = array_merge(self::readCertStatusMeta(), $fields, $extra);
        @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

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

    public const HOLD_SCHEMA_MESSAGE = 'Учёт холдов ещё не обновлён. Проверьте права базы данных на обновление таблиц и откройте настройки модуля.';

    public static function hasHoldAccounting(array $tx): bool
    {
        return isset($tx['released_amount'], $tx['capture_receipt_review']);
    }

    /** Releasing a card authorization and returning captured funds are different bank operations. */
    public static function cancellationColumn(string $status): string
    {
        return in_array($status, ['AUTHORIZED', 'REVERSING', 'PARTIAL_REVERSED', 'REVERSED'], true)
            ? 'released_amount' : 'refunded_amount';
    }

    /** Amount already cancelled within the requested phase, also used in order-sync checkpoints. */
    public static function cancelledAmount(array $tx, string $status): int
    {
        $column = self::cancellationColumn($status);
        return (int)($tx[$column] ?? 0);
    }

    /** Refund balances only describe money remaining. They cannot establish an unknown partial capture. */
    public static function unknownRefundBase(array $tx, string $status): bool
    {
        return ($tx['pay_type'] ?? '') === 'T' && empty($tx['confirmed_amount'])
            && in_array($status, ['REFUNDED', 'PARTIAL_REFUNDED'], true);
    }

    /** Validate bank-reported capture against the available hold and prior confirmed amount. */
    public static function validateTransactionAmount(array $tx, string $status, ?int $bankAmount): array
    {
        $check = self::validateConfirmedGatewayAmount($status, $bankAmount, (int)($tx['amount'] ?? 0), (string)($tx['pay_type'] ?? 'O'));
        if (!$check['ok'] || $status !== 'CONFIRMED' || ($tx['pay_type'] ?? '') !== 'T') {
            return $check;
        }
        $captured = (int)($tx['confirmed_amount'] ?? 0);
        if (($captured > 0 && $bankAmount !== $captured)
            || $bankAmount > (int)$tx['amount'] - (int)($tx['released_amount'] ?? 0)) {
            return ['ok' => false, 'code' => 'mismatch', 'reason' => 'capture_exceeds_hold_or_conflicts_with_prior_capture'];
        }
        return $check;
    }

    public static function captureAccounting(array $tx, int $captured, bool $localReceipt = false): array
    {
        $fields = ['confirmed_amount' => $captured];
        if (($tx['pay_type'] ?? '') !== 'T') {
            return $fields;
        }
        $fields['released_amount'] = max(0, (int)$tx['amount'] - $captured);
        if ((int)($tx['confirmed_amount'] ?? 0) === 0) {
            $fields['refund_balance_json'] = null;
            $fields['admin_refunded_pending'] = 0;
            // A capture in the bank dashboard may use a different basket than the stored Init receipt.
            if (!$localReceipt && $fields['released_amount'] > 0 && ($tx['sale_refund_receipt'] ?? null) !== '') {
                $fields['capture_receipt_review'] = 1;
            }
        }
        return $fields;
    }

    /** A NULL release marks an existing row awaiting migration. New attempts receive zero. */
    public static function migrateHoldAccounting(callable $query, string $escapedPrefix, array $columns): void
    {
        $table = "`" . $escapedPrefix . "tbank_transaction`";
        if (isset($columns['confirmed_items_json']) && strtolower((string)$columns['confirmed_items_json']['Type']) === 'text') {
            $query("ALTER TABLE " . $table . " MODIFY COLUMN `confirmed_items_json` MEDIUMTEXT NULL");
        }
        if (($columns['released_amount']['Null'] ?? '') === 'NO' && isset($columns['capture_receipt_review'])) {
            return;
        }
        if (!isset($columns['capture_receipt_review'])) {
            $query("ALTER TABLE " . $table . " ADD COLUMN `capture_receipt_review` TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!isset($columns['released_amount'])) {
            $query("ALTER TABLE " . $table . " ADD COLUMN `released_amount` BIGINT(20) NULL DEFAULT NULL");
        }
        if (!isset($columns['released_amount']['Default'])) {
            $query("ALTER TABLE " . $table . " ALTER COLUMN `released_amount` SET DEFAULT 0");
        }
        $partialCapture = "(`pay_type` = 'T' AND `confirmed_amount` > 0 AND `confirmed_amount` < `amount`)";
        $hold = "(`status` IN ('AUTHORIZED','REVERSING','PARTIAL_REVERSED','REVERSED') AND `confirmed_amount` = 0)";
        // Keep the original receipt and item balance as evidence. Mixed legacy partial refunds need GetState.
        $query("UPDATE " . $table . " SET "
            . "`capture_receipt_review` = IF(" . $partialCapture . " AND `refunded_amount` > 0 "
                . "AND `status` IN ('CONFIRMED','PARTIAL_REFUNDED','REFUNDED') AND COALESCE(`sale_refund_receipt`, 'unknown') <> '', 1, `capture_receipt_review`), "
            . "`reconcile_required` = IF(" . $partialCapture . " AND `status` = 'PARTIAL_REFUNDED', 1, `reconcile_required`), "
            . "`order_sync_refunded` = IF(" . $partialCapture . " AND `status` = 'CONFIRMED' AND `order_sync_status` = 'CONFIRMED', 0, `order_sync_refunded`), "
            . "`admin_refunded_pending` = IF(" . $partialCapture . " AND `status` = 'CONFIRMED', 0, `admin_refunded_pending`), "
            . "`released_amount` = CASE WHEN " . $hold . " THEN `refunded_amount` WHEN " . $partialCapture . " THEN `amount` - `confirmed_amount` ELSE 0 END, "
            . "`refunded_amount` = CASE WHEN " . $hold . " OR (" . $partialCapture . " AND `status` IN ('CONFIRMED','PARTIAL_REFUNDED')) THEN 0 "
                . "WHEN " . $partialCapture . " AND `status` = 'REFUNDED' THEN `confirmed_amount` ELSE `refunded_amount` END "
            . "WHERE `released_amount` IS NULL");
        // The NOT NULL column records completion, including after an interrupted DDL/data upgrade.
        $query("ALTER TABLE " . $table . " MODIFY COLUMN `released_amount` BIGINT(20) NOT NULL DEFAULT 0");
    }

    /** Bank states in which the outcome of an attempted saved-card debit is known. */
    public const RESOLVED_CHARGE_STATUSES = [
        'AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'PARTIAL_REVERSED', 'REVERSED',
        'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED',
    ];

    public static function isSavedCardChargePending(array $tx): bool
    {
        return ($tx['payment_channel'] ?? '') === 'saved_card'
            && !in_array(strtoupper((string)($tx['status'] ?? '')), self::RESOLVED_CHARGE_STATUSES, true);
    }

    /**
     * Monotonic T-Bank payment state-machine guard.
     * Returns true when applying $incomingStatus over $currentStatus would be an out-of-order regression
     * (e.g. delayed CONFIRMED webhook arriving after REFUNDED/PARTIAL_REFUNDED, or REJECTED overwriting CONFIRMED).
     */
    public static function isStatusRegression(string $currentStatus, string $incomingStatus): bool
    {
        $cur = strtoupper(trim($currentStatus));
        $inc = strtoupper(trim($incomingStatus));

        if ($cur === '' || $inc === '' || $cur === $inc) {
            return false;
        }

        // Settled terminal exit states never regress to any other state
        if (in_array($cur, ['REFUNDED', 'REVERSED'], true)) {
            return true;
        }

        $failedStates = ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'];
        $capturedStates = ['CONFIRMED', 'REFUNDING', 'PARTIAL_REFUNDED'];
        if (in_array($cur, $capturedStates, true) && ($inc === 'REVERSED' || in_array($inc, $failedStates, true))) {
            return true;
        }

        $preAuthStates = ['NEW', 'FORM_SHOWED', 'AUTHORIZING', '3DS_CHECKING', '3DS_CHECKED'];
        if (in_array($cur, $failedStates, true) && in_array($inc, $preAuthStates, true)) {
            return true;
        }

        $ranks = [
            'NEW'              => 10,
            'FORM_SHOWED'      => 15,
            'AUTHORIZING'      => 20,
            '3DS_CHECKING'     => 25,
            '3DS_CHECKED'      => 28,
            'AUTHORIZED'       => 40,
            'REVERSING'        => 40,
            'PARTIAL_REVERSED' => 48,
            'CONFIRMING'       => 50,
            'CONFIRMED'        => 60,
            'REFUNDING'        => 60,
            'PARTIAL_REFUNDED' => 75,
            'REFUNDED'         => 90,
            'REVERSED'         => 90,
            'REJECTED'         => 90,
            'CANCELED'         => 90,
            'DEADLINE_EXPIRED' => 90,
            'ATTEMPTS_EXPIRED' => 90,
        ];

        if (isset($ranks[$cur], $ranks[$inc]) && $ranks[$inc] < $ranks[$cur]) {
            return true;
        }

        return false;
    }

    /**
     * Reconciles bank refund/reversal status against remaining balance and operation amount.
     * Guards against T-Bank DEMO/SBP responses that return Status=REFUNDED with NewAmount > 0 (e.g. partial SBP refund).
     * When bank status and amounts contradict each other, normalizes to PARTIAL_REFUNDED/PARTIAL_REVERSED
     * and sets hold_order_sync=true so OpenCart order status is not prematurely switched to full refund before review.
     */
    public static function reconcileRefundState(
        string $reportedStatus,
        int $effectiveBaseKop,
        int $prevRefundedKop,
        ?int $bankNewAmountKop = null,
        ?int $bankOpAmountKop = null,
        ?array $getStateRes = null
    ): array {
        $statusNorm    = strtoupper(trim($reportedStatus));
        $baseKop       = max(0, $effectiveBaseKop);
        $prevRefKop    = max(0, min($baseKop, $prevRefundedKop));

        // Defense-in-depth guard: non-refund statuses (e.g. CANCELED on unpaid payment, REVERSING, REFUNDING)
        // must NEVER be rewritten into PARTIAL_REFUNDED or mutate refunded_amount.
        if (!in_array($statusNorm, ['REFUNDED', 'REVERSED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
            return [
                'status'           => $statusNorm,
                'refunded_amount'  => $prevRefKop,
                'remaining_amount' => max(0, $baseKop - $prevRefKop),
                'conflict'         => false,
                'needs_reconcile'  => false,
                'hold_order_sync'  => false,
                'reason'           => '',
            ];
        }

        $isReversal    = in_array($statusNorm, ['REVERSED', 'PARTIAL_REVERSED'], true);
        $fullStatus    = $isReversal ? 'REVERSED' : 'REFUNDED';
        $partialStatus = $isReversal ? 'PARTIAL_REVERSED' : 'PARTIAL_REFUNDED';

        $stateValid     = is_array($getStateRes) && !empty($getStateRes['Success']);
        $stateStatus    = $stateValid ? strtoupper(trim((string)($getStateRes['Status'] ?? ''))) : '';
        // A later capture or refund can already have occurred while its earlier webhook was in transit.
        // Its amount describes a different operation and cannot establish the remaining hold.
        $stateAmountKop = $stateValid && in_array($stateStatus, [$partialStatus, $fullStatus], true)
            ? self::extractGatewayAmountKop($getStateRes) : null;

        // Extract authoritative remaining balance when strictly unambiguous.
        // Note: on full REFUNDED/REVERSED some T-Bank terminals echo GetState.Amount === OriginalAmount;
        // strictly 0 < GetState.Amount < baseKop is ALWAYS a remaining balance on a partial refund.
        $remainingKop    = null;
        $hasRemainingConflict = false;
        if ($bankNewAmountKop !== null) {
            $remainingKop = max(0, $bankNewAmountKop);
            if ($stateAmountKop !== null && $stateAmountKop > 0 && $stateAmountKop < $baseKop && $stateAmountKop !== $remainingKop) {
                $hasRemainingConflict = true;
                $remainingKop         = max($remainingKop, $stateAmountKop);
            }
        } elseif ($stateAmountKop !== null) {
            if ($stateAmountKop === 0 || ($stateAmountKop > 0 && $stateAmountKop < $baseKop)) {
                $remainingKop = $stateAmountKop;
            }
        }

        if ($statusNorm === $fullStatus) {
            // 1. Bank reports REFUNDED/REVERSED, yet remaining balance is strictly > 0 and < base (e.g. SBP partial refund 2.34 of 12.34 with NewAmount=1000)
            if ($remainingKop !== null && $remainingKop > 0 && $remainingKop < $baseKop) {
                $refunded = min($baseKop, max($prevRefKop, $baseKop - $remainingKop));
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $refunded,
                    'remaining_amount' => max(0, $baseKop - $refunded),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: статус %s при остатке %.2f ₽ из %.2f ₽ (возвращено %.2f ₽). Учтено как %s, смена статуса заказа приостановлена до сверки.',
                        $fullStatus,
                        $remainingKop / 100,
                        $baseKop / 100,
                        $refunded / 100,
                        $partialStatus
                    ),
                ];
            }

            // 2. Bank reports REFUNDED/REVERSED, yet NewAmount equals full base (nothing refunded)
            if ($bankNewAmountKop !== null && $bankNewAmountKop >= $baseKop && $baseKop > 0) {
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $prevRefKop,
                    'remaining_amount' => max(0, $baseKop - $prevRefKop),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: статус %s при полном остатке NewAmount=%.2f ₽. Смена статуса заказа приостановлена до сверки.',
                        $fullStatus,
                        $bankNewAmountKop / 100
                    ),
                ];
            }

            // 3. GetState itself reports PARTIAL_* while webhook/Cancel reported full REFUNDED/REVERSED.
            // Never blindly accumulate prevRefKop + bankOpAmountKop on retries when remaining balance is unknown.
            if ($stateValid && in_array($stateStatus, ['PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $prevRefKop,
                    'remaining_amount' => max(0, $baseKop - $prevRefKop),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: операция вернула %s, но GetState подтверждает %s без точного остатка. Сумма возврата не изменялась, смена статуса заказа приостановлена до сверки.',
                        $fullStatus,
                        $stateStatus
                    ),
                ];
            }

            // 4. Operation amount is strictly less than full base and remaining balance was NOT confirmed as 0
            // (and GetState did not confirm full refund completing remaining balance).
            // Keep prevRefKop unchanged so repeated webhook deliveries while GetState is down NEVER inflate refunded_amount!
            $confirmedFullViaGetState = (
                $stateValid
                && $stateStatus === $fullStatus
                && ($stateAmountKop === 0 || ($stateAmountKop === $baseKop && $bankOpAmountKop !== null && ($prevRefKop + $bankOpAmountKop) >= $baseKop))
            );
            if (
                $remainingKop !== 0
                && !$confirmedFullViaGetState
                && $bankOpAmountKop !== null
                && $bankOpAmountKop > 0
                && $bankOpAmountKop < $baseKop
            ) {
                return [
                    'status'           => $partialStatus,
                    'refunded_amount'  => $prevRefKop,
                    'remaining_amount' => max(0, $baseKop - $prevRefKop),
                    'conflict'         => true,
                    'needs_reconcile'  => true,
                    'hold_order_sync'  => true,
                    'reason'           => sprintf(
                        'Противоречивый ответ банка: статус %s при сумме операции %.2f ₽ из %.2f ₽ без подтверждённого остатка (NewAmount/GetState недоступны). Сумма возврата оставлена %.2f ₽ до сверки.',
                        $fullStatus,
                        $bankOpAmountKop / 100,
                        $baseKop / 100,
                        $prevRefKop / 100
                    ),
                ];
            }

            // Confirmed full refund/reversal
            return [
                'status'           => $fullStatus,
                'refunded_amount'  => $baseKop,
                'remaining_amount' => 0,
                'conflict'         => $hasRemainingConflict,
                'needs_reconcile'  => $hasRemainingConflict,
                'hold_order_sync'  => $hasRemainingConflict,
                'reason'           => '',
            ];
        }

        // PARTIAL_REFUNDED / PARTIAL_REVERSED
        if ($remainingKop !== null && $remainingKop < $baseKop) {
            if ($remainingKop === 0 && $baseKop > 0) {
                return [
                    'status'           => $fullStatus,
                    'refunded_amount'  => $baseKop,
                    'remaining_amount' => 0,
                    'conflict'         => true,
                    'needs_reconcile'  => false,
                    'hold_order_sync'  => false,
                    'reason'           => 'Остаток платежа равен 0.00 ₽ — статус нормализован в ' . $fullStatus . '.',
                ];
            }
            $refunded = min($baseKop, max($prevRefKop, max(0, $baseKop - $remainingKop)));
            return [
                'status'           => $partialStatus,
                'refunded_amount'  => $refunded,
                'remaining_amount' => max(0, $baseKop - $refunded),
                'conflict'         => $hasRemainingConflict,
                'needs_reconcile'  => $hasRemainingConflict,
                'hold_order_sync'  => $hasRemainingConflict,
                'reason'           => $hasRemainingConflict ? 'Расхождение между NewAmount и GetState.Amount — использован консервативный остаток.' : '',
            ];
        }

        // Neither NewAmount nor GetState provided an authoritative remaining balance for PARTIAL_*.
        // Never blindly accumulate prevRefKop + bankOpAmountKop across retries — keep prevRefKop and require reconciliation.
        return [
            'status'           => $partialStatus,
            'refunded_amount'  => $prevRefKop,
            'remaining_amount' => max(0, $baseKop - $prevRefKop),
            'conflict'         => true,
            'needs_reconcile'  => true,
            'hold_order_sync'  => true,
            'reason'           => sprintf(
                'Получен статус %s без подтверждённого остатка (NewAmount/GetState недоступны) — сумма возврата оставлена %.2f ₽ до сверки.',
                $partialStatus,
                $prevRefKop / 100
            ),
        ];
    }

    /**
     * Single source of truth for mapping T-Bank payment status to OpenCart payment_tbank_order_status_* setting key.
     * Shared across catalog controller, admin controller, CLI cron_sync, and DB schema migration backfill
     * so migration and runtime NEVER drift out of sync (e.g. PARTIAL_REVERSED -> authorized, PARTIAL_REFUNDED -> partial_refund).
     */
    public static function getOrderStatusSettingKey(string $bankStatus): string
    {
        switch (strtoupper(trim($bankStatus))) {
            case 'AUTHORIZED':
            case 'PARTIAL_REVERSED':
                return 'payment_tbank_order_status_authorized';
            case 'CONFIRMED':
                return 'payment_tbank_order_status_confirmed';
            case 'PARTIAL_REFUNDED':
                return 'payment_tbank_order_status_partial_refund';
            case 'REFUNDED':
            case 'REVERSED':
                return 'payment_tbank_order_status_refunded';
            case 'REJECTED':
            case 'CANCELED':
            case 'DEADLINE_EXPIRED':
            case 'ATTEMPTS_EXPIRED':
                return 'payment_tbank_order_status_rejected';
            default:
                return '';
        }
    }

    /**
     * Resolves OpenCart order_status_id for a T-Bank status from a store settings map (or getter callback).
     */
    public static function resolveOrderStatusIdForBankStatus(string $bankStatus, array $settingsMap): int
    {
        $key = self::getOrderStatusSettingKey($bankStatus);
        if ($key === '') {
            return 0;
        }
        return isset($settingsMap[$key]) ? (int)$settingsMap[$key] : 0;
    }

    /**
     * Exponential backoff intervals (in seconds) for stuck reconcile_required=1 rows
     * so unresponsive bank reconciliations back off smoothly instead of hammering GetState every Cron tick.
     */
    public static function computeReconcileBackoffSeconds(int $attempts): int
    {
        $schedule = [120, 300, 900, 1800, 3600];
        $idx      = max(0, min(count($schedule) - 1, $attempts));
        return $schedule[$idx];
    }

    /**
     * Computes fair 4-bucket batch quotas for Cron synchronization so neither stuck reconcile_required rows
     * NOR a backlog of CONFIRMING/REVERSING/REFUNDING rows can ever starve fresh checkout payments (NEW, FORM_SHOWED, AUTHORIZING, 3DS_*).
     *
     * @return array{fresh: int, inflight: int, secondary: int, reconcile: int}
     */
    public static function computeQueueBucketQuotas(int $totalLimit): array
    {
        $limit = max(1, $totalLimit);
        if ($limit === 1) {
            return ['fresh' => 1, 'inflight' => 0, 'secondary' => 0, 'reconcile' => 0];
        }
        if ($limit === 2) {
            return ['fresh' => 1, 'inflight' => 1, 'secondary' => 0, 'reconcile' => 0];
        }
        if ($limit === 3) {
            return ['fresh' => 1, 'inflight' => 1, 'secondary' => 0, 'reconcile' => 1];
        }
        $fresh     = max(1, (int)ceil($limit * 0.35));
        $inflight  = max(1, (int)floor($limit * 0.30));
        $reconcile = max(1, (int)floor($limit * 0.20));
        $secondary = max(0, $limit - $fresh - $inflight - $reconcile);
        return [
            'fresh'     => $fresh,
            'inflight'  => $inflight,
            'secondary' => $secondary,
            'reconcile' => $reconcile,
        ];
    }

    /**
     * Builds a lightweight pre-transition snapshot before invoking OpenCart's native ModelCheckoutOrder::addOrderHistory().
     * Capturing initial product & option stock quantities BEFORE addOrderHistory() allows the normal webhook/HTTP flow
     * to execute 100% native OpenCart logic (coupons, gift vouchers, reward points, affiliate commissions, events, e-mails),
     * while guaranteeing exact crash recovery with zero double-deduction if addOrderHistory() aborts midway on MyISAM.
     */
    public static function buildNativeTransitionSnapshot(array $ctx, array $adapter): array
    {
        $prefix          = (string)($ctx['db_prefix'] ?? '');
        $orderId         = (int)($ctx['order_id'] ?? 0);
        $planKey         = (string)($ctx['plan_key'] ?? '');
        $currentOcStatus = (int)($ctx['current_oc_status'] ?? 0);
        $targetOcStatus  = (int)($ctx['target_oc_status'] ?? 0);
        $stockStatusIds  = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];

        $selectFn  = $adapter['select'];
        $escapeFn  = $adapter['escape'];
        $escPrefix = $escapeFn($prefix);

        $needStatus = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
        $stockSign  = 0;
        if ($needStatus) {
            $wasInStockSet    = ($currentOcStatus > 0 && in_array($currentOcStatus, $stockStatusIds, true));
            $willBeInStockSet = in_array($targetOcStatus, $stockStatusIds, true);
            if (!$wasInStockSet && $willBeInStockSet) {
                $stockSign = -1;
            } elseif ($wasInStockSet && !$willBeInStockSet) {
                $stockSign = 1;
            }
        }

        $prodSnap = [];
        $optSnap  = [];
        if ($stockSign !== 0 && $orderId > 0) {
            $prodRows = $selectFn(
                "SELECT op.`order_product_id`, op.`product_id`, op.`quantity`, p.`quantity` AS `stock_qty`, p.`subtract` " .
                "FROM `" . $escPrefix . "order_product` op " .
                "LEFT JOIN `" . $escPrefix . "product` p ON p.`product_id` = op.`product_id` " .
                "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
            );
            if (is_array($prodRows)) {
                foreach ($prodRows as $op) {
                    $opId = (int)($op['order_product_id'] ?? 0);
                    $pid  = (int)($op['product_id'] ?? 0);
                    $qty  = (int)($op['quantity'] ?? 0);
                    if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                        continue;
                    }
                    if (isset($op['subtract']) && (int)$op['subtract'] === 1) {
                        $prodSnap[(string)$opId] = [
                            'pid' => $pid,
                            'qty' => $qty,
                            'q0'  => (int)($op['stock_qty'] ?? 0),
                        ];
                    }
                    $optRows = $selectFn(
                        "SELECT oo.`order_option_id`, oo.`product_option_value_id`, pov.`quantity` AS `stock_qty`, pov.`subtract` " .
                        "FROM `" . $escPrefix . "order_option` oo " .
                        "LEFT JOIN `" . $escPrefix . "product_option_value` pov ON pov.`product_option_value_id` = oo.`product_option_value_id` " .
                        "WHERE oo.`order_id` = '" . $orderId . "' AND oo.`order_product_id` = '" . $opId . "' " .
                        "AND oo.`product_option_value_id` > 0 ORDER BY oo.`order_option_id` ASC"
                    );
                    if (is_array($optRows)) {
                        foreach ($optRows as $oo) {
                            $ooId   = (int)($oo['order_option_id'] ?? 0);
                            $povId  = (int)($oo['product_option_value_id'] ?? 0);
                            $optKey = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                            if ($povId > 0 && isset($oo['subtract']) && (int)$oo['subtract'] === 1) {
                                $optSnap[(string)$optKey] = [
                                    'op_id'  => $opId,
                                    'pov_id' => $povId,
                                    'qty'    => $qty,
                                    'q0'     => (int)($oo['stock_qty'] ?? 0),
                                ];
                            }
                        }
                    }
                }
            }
        }

        return [
            'v'  => 2,
            'm'  => 'native',
            'k'  => $planKey,
            'fr' => $currentOcStatus,
            'to' => $targetOcStatus,
            'st' => $needStatus ? 0 : 1,
            'sk' => ($stockSign === 0) ? 1 : 0,
            'hd' => 0,
            'ss' => $stockSign,
            'pd' => [],
            'od' => [],
            'sp' => $prodSnap,
            'so' => $optSnap,
        ];
    }

    /**
     * Ensures the dedicated per-movement stock ledger table oc_tbank_stock_move exists.
     * Used by executeOrderSyncPlan() to confirm individual product/option stock mutations independently
     * of concurrent external restocks/sales (critical on non-transactional MyISAM tables).
     */
    /**
     * Strictly extracts a bank-confirmed integer amount in kopeks from a gateway payload (GetState / Webhook).
     * Returns null if Amount is omitted, null, empty, boolean, non-numeric, or non-integer — NEVER substitutes local DB amounts!
     */
    public static function extractGatewayAmountKop(array $payload): ?int
    {
        if (!array_key_exists('Amount', $payload) || $payload['Amount'] === null || $payload['Amount'] === '') {
            return null;
        }
        if (is_bool($payload['Amount']) || is_array($payload['Amount']) || is_object($payload['Amount'])) {
            return null;
        }
        $raw = trim((string)$payload['Amount']);
        if ($raw === '' || !preg_match('/^-?[0-9]+$/', $raw)) {
            return null;
        }
        return (int)$raw;
    }

    /**
     * Validates a bank-confirmed amount for AUTHORIZED / CONFIRMED transitions against the saved local Init attempt.
     * Requires a strictly present, positive bank Amount matching expectedAmountKop (or valid 2-stage partial Confirm <= expectedAmountKop).
     *
     * @return array{ok: bool, code: string, reason: string}
     */
    public static function validateConfirmedGatewayAmount(
        string $bankStatus,
        ?int $bankAmountKop,
        int $expectedAmountKop,
        string $payType
    ): array {
        $statusNorm = strtoupper(trim($bankStatus));
        if (!in_array($statusNorm, ['AUTHORIZED', 'CONFIRMED'], true)) {
            return ['ok' => true, 'code' => 'ok', 'reason' => ''];
        }
        if ($expectedAmountKop <= 0) {
            return ['ok' => false, 'code' => 'missing_expected', 'reason' => 'missing_local_expected_amount'];
        }
        if ($bankAmountKop === null) {
            return ['ok' => false, 'code' => 'missing', 'reason' => 'missing_bank_amount'];
        }
        if ($bankAmountKop <= 0) {
            return ['ok' => false, 'code' => 'non_positive', 'reason' => 'non_positive_bank_amount'];
        }
        $isValidPartialConfirm = (
            $statusNorm === 'CONFIRMED'
            && strtoupper(trim($payType)) === 'T'
            && $bankAmountKop <= $expectedAmountKop
        );
        if ($bankAmountKop !== $expectedAmountKop && !$isValidPartialConfirm) {
            return ['ok' => false, 'code' => 'mismatch', 'reason' => 'amount_mismatch'];
        }
        return ['ok' => true, 'code' => 'ok', 'reason' => ''];
    }

    public static function ensureStockMoveTable(string $prefix, callable $executeFn, callable $escapeFn): bool
    {
        static $checked = [];
        if (array_key_exists($prefix, $checked)) {
            return $checked[$prefix];
        }
        $escPrefix = $escapeFn($prefix);
        $sql = "CREATE TABLE IF NOT EXISTS `" . $escPrefix . "tbank_stock_move` (" .
            "`move_id` BIGINT(20) NOT NULL AUTO_INCREMENT, " .
            "`payment_id` VARCHAR(64) NOT NULL, " .
            "`order_id` INT(11) NOT NULL, " .
            "`plan_key` VARCHAR(96) NOT NULL, " .
            "`item_type` CHAR(1) NOT NULL, " .
            "`item_key` BIGINT(20) NOT NULL, " .
            "`row_id` INT(11) NOT NULL, " .
            "`delta` INT(11) NOT NULL, " .
            "`status` VARCHAR(16) NOT NULL DEFAULT 'pending', " .
            "`date_added` DATETIME NOT NULL, " .
            "`date_applied` DATETIME NULL DEFAULT NULL, " .
            "PRIMARY KEY (`move_id`), " .
            "UNIQUE KEY `uniq_tbank_stock_move` (`payment_id`, `plan_key`, `item_type`, `item_key`), " .
            "KEY `idx_tbank_stock_move_order` (`order_id`, `status`)" .
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $ok = (bool)$executeFn($sql);
        $checked[$prefix] = $ok;
        return $ok;
    }

    /**
     * Shared crash-safe Write-Ahead Plan engine for OpenCart order synchronization across CLI, HTTP Cron, Webhook, and Admin.
     *
     * Guarantees ZERO double stock deduction on BOTH transactional (InnoDB) and non-transactional (MyISAM) engines:
     * - Dedicated stock movement ledger (oc_tbank_stock_move) updated atomically in the SAME single SQL statement
     *   (UPDATE product/option STRAIGHT_JOIN oc_tbank_stock_move SET quantity = ..., m.status = 'applied' WHERE m.status = 'pending').
     *   Because STRAIGHT_JOIN updates the stock row first under simultaneous table locks, a failed stock trigger leaves
     *   m.status = 'pending', while a failed post-mutation save_progress leaves m.status = 'applied' permanently on disk —
     *   so even if an independent external restock returns stock to q0 before retry, the retry reads m.status = 'applied'
     *   and NEVER deducts stock a second time!
     * - InnoDB: additionally wraps every elementary (stock+ledger UPDATE + save_progress) pair inside START TRANSACTION /
     *   COMMIT / ROLLBACK so a failed checkpoint write atomically rolls back both stock and ledger.
     * - Native crash recovery: ALWAYS adopts interrupted m='native' snapshots created before OpenCart's addOrderHistory(),
     *   even if addOrderHistory() crashed mid-option BEFORE updating oc_order.order_status_id.
     *
     * $adapter keys:
     * - select(string $sql): array|false
     * - execute(string $sql): bool
     * - escape(string $val): string
     * - save_progress(array $plan): bool
     * - write_history(array $plan, int $histStatusId): bool  (optional; falls back to direct INSERT oc_order_history)
     * - is_transactional(string $tableA, string $tableB): bool (optional override; auto-detects via INFORMATION_SCHEMA)
     */
    public static function executeOrderSyncPlan(array $ctx, array $adapter): array
    {
        $prefix           = (string)($ctx['db_prefix'] ?? '');
        $orderId          = (int)($ctx['order_id'] ?? 0);
        $paymentId        = trim((string)($ctx['payment_id'] ?? ''));
        if ($paymentId === '') {
            $paymentId = 'order:' . $orderId;
        }
        $planKey          = (string)($ctx['plan_key'] ?? '');
        $currentOcStatus  = (int)($ctx['current_oc_status'] ?? 0);
        $targetOcStatus   = (int)($ctx['target_oc_status'] ?? 0);
        $stockStatusIds   = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];
        $existingJson     = trim((string)($ctx['existing_progress_json'] ?? ''));
        $historyComment   = (string)($ctx['history_comment'] ?? '');

        $selectFn   = $adapter['select'];
        $executeFn  = $adapter['execute'];
        $escapeFn   = $adapter['escape'];
        $saveFn     = $adapter['save_progress'];
        $historyFn  = isset($adapter['write_history']) && is_callable($adapter['write_history'])
            ? $adapter['write_history']
            : null;
        $txCheckFn  = isset($adapter['is_transactional']) && is_callable($adapter['is_transactional'])
            ? $adapter['is_transactional']
            : null;

        $escPrefix    = $escapeFn($prefix);
        $escPaymentId = $escapeFn(substr($paymentId, 0, 64));
        $txEngineCache = [];
        $ledgerReady   = self::ensureStockMoveTable($prefix, $executeFn, $escapeFn);

        $isTransactionalPair = static function (string $tableA, string $tableB) use (&$txEngineCache, $selectFn, $escapeFn, $txCheckFn): bool {
            $cacheKey = $tableA . '|' . $tableB;
            if (array_key_exists($cacheKey, $txEngineCache)) {
                return $txEngineCache[$cacheKey];
            }
            if ($txCheckFn !== null) {
                $txEngineCache[$cacheKey] = (bool)$txCheckFn($tableA, $tableB);
                return $txEngineCache[$cacheKey];
            }
            $rows = $selectFn(
                "SELECT `TABLE_NAME`, `ENGINE` FROM `INFORMATION_SCHEMA`.`TABLES` " .
                "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('" . $escapeFn($tableA) . "', '" . $escapeFn($tableB) . "')"
            );
            if (!is_array($rows) || count($rows) < 2) {
                $txEngineCache[$cacheKey] = false;
                return false;
            }
            foreach ($rows as $r) {
                $eng = strtoupper(trim((string)($r['ENGINE'] ?? '')));
                if ($eng !== 'INNODB') {
                    $txEngineCache[$cacheKey] = false;
                    return false;
                }
            }
            $txEngineCache[$cacheKey] = true;
            return true;
        };

        $readLedgerStatus = static function (string $activePlanKey, string $itemType, int $itemKey) use ($ledgerReady, $escPrefix, $escPaymentId, $escapeFn, $selectFn): ?string {
            if (!$ledgerReady) {
                return null;
            }
            $escKey = $escapeFn(substr($activePlanKey, 0, 96));
            $rows = $selectFn(
                "SELECT `status` FROM `" . $escPrefix . "tbank_stock_move` " .
                "WHERE `payment_id` = '" . $escPaymentId . "' " .
                "AND `plan_key` = '" . $escKey . "' " .
                "AND `item_type` = '" . $escapeFn($itemType) . "' " .
                "AND `item_key` = '" . $itemKey . "' LIMIT 1"
            );
            if ($rows === false || !is_array($rows) || empty($rows)) {
                return null;
            }
            return strtolower(trim((string)($rows[0]['status'] ?? '')));
        };

        // Reconcile an interrupted m='native' snapshot (from a mid-addOrderHistory crash) strictly by confirmed
        // per-order movements in oc_tbank_stock_move — NEVER by guessing from live oc_product.quantity vs q0!
        // On MyISAM (and any un-logged addOrderHistory crash), live stock equality qNow === q0 is indistinguishable
        // from "deducted by this order + external restock", so any stock-subtracting item without a confirmed
        // 'applied' ledger record MUST fail closed into reconciliation rather than risking double stock deduction.
        $adoptNativeSnapshot = static function (array &$nativePlan, int $liveOcStatus) use ($escPrefix, $selectFn, $saveFn, $readLedgerStatus): array {
            $stockSign     = (int)($nativePlan['ss'] ?? 0);
            $activePlanKey = (string)($nativePlan['k'] ?? '');
            $snapToStatus  = (int)($nativePlan['to'] ?? 0);
            $doneProd      = is_array($nativePlan['pd'] ?? null) ? array_map('intval', $nativePlan['pd']) : [];
            $doneOpt       = is_array($nativePlan['od'] ?? null) ? array_map('intval', $nativePlan['od']) : [];
            $sp            = is_array($nativePlan['sp'] ?? null) ? $nativePlan['sp'] : [];
            $so            = is_array($nativePlan['so'] ?? null) ? $nativePlan['so'] : [];

            if ($stockSign !== 0) {
                if (!empty($sp)) {
                    uksort($sp, static function ($a, $b): int {
                        return (int)$a <=> (int)$b;
                    });
                    foreach ($sp as $opIdStr => $info) {
                        $opId = (int)$opIdStr;
                        $pid  = (int)($info['pid'] ?? 0);
                        $qty  = (int)($info['qty'] ?? 0);
                        if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                            continue;
                        }
                        if (in_array($opId, $doneProd, true) || $readLedgerStatus($activePlanKey, 'p', $opId) === 'applied') {
                            $doneProd[] = $opId;
                            continue;
                        }
                        $curRows = $selectFn(
                            "SELECT `quantity`, `subtract` FROM `" . $escPrefix . "product` WHERE `product_id` = '" . $pid . "' LIMIT 1"
                        );
                        if ($curRows === false || !is_array($curRows) || empty($curRows)) {
                            return ['ok' => false, 'stage' => 'native_product_select'];
                        }
                        if ((int)($curRows[0]['subtract'] ?? 0) !== 1) {
                            $doneProd[] = $opId;
                            continue;
                        }
                        // Cannot prove whether native addOrderHistory() already deducted/restocked this item before crashing
                        // without a confirmed per-order ledger row (external restock/sale can make qNow look unchanged or shifted).
                        return [
                            'ok'              => false,
                            'stage'           => 'ambiguous_myisam_stock',
                            'needs_reconcile' => true,
                        ];
                    }
                }

                if (!empty($so)) {
                    uksort($so, static function ($a, $b): int {
                        return (int)$a <=> (int)$b;
                    });
                    foreach ($so as $optKeyStr => $info) {
                        $optKey = (int)$optKeyStr;
                        $povId  = (int)($info['pov_id'] ?? 0);
                        $qty    = (int)($info['qty'] ?? 0);
                        if ($optKey <= 0 || $povId <= 0 || $qty <= 0) {
                            continue;
                        }
                        if (in_array($optKey, $doneOpt, true) || $readLedgerStatus($activePlanKey, 'o', $optKey) === 'applied') {
                            $doneOpt[] = $optKey;
                            continue;
                        }
                        $curRows = $selectFn(
                            "SELECT `quantity`, `subtract` FROM `" . $escPrefix . "product_option_value` WHERE `product_option_value_id` = '" . $povId . "' LIMIT 1"
                        );
                        if ($curRows === false || !is_array($curRows) || empty($curRows)) {
                            return ['ok' => false, 'stage' => 'native_option_select'];
                        }
                        if ((int)($curRows[0]['subtract'] ?? 0) !== 1) {
                            $doneOpt[] = $optKey;
                            continue;
                        }
                        return [
                            'ok'              => false,
                            'stage'           => 'ambiguous_myisam_stock',
                            'needs_reconcile' => true,
                        ];
                    }
                }
            }

            $nativePlan['m']  = 'plan';
            $nativePlan['nr'] = 1; // native recovery flag so HTTP Step 3 idempotently reconciles order totals & affiliate commission
            $nativePlan['st'] = ($snapToStatus > 0 && $liveOcStatus === $snapToStatus) ? 1 : 0;
            $nativePlan['pd'] = array_values(array_unique($doneProd));
            $nativePlan['od'] = array_values(array_unique($doneOpt));
            unset($nativePlan['sp'], $nativePlan['so']);
            if (!$saveFn($nativePlan)) {
                return ['ok' => false, 'stage' => 'save_native_adopt'];
            }
            return ['ok' => true, 'stage' => 'native_adopted'];
        };

        $applyAtomicStockItem = static function (
            array &$plan,
            string $itemType,
            int $itemKey,
            string $tableShort,
            string $idCol,
            int $rowId,
            int $qty,
            int $stockSign
        ) use (
            $prefix,
            $escPrefix,
            $escPaymentId,
            $orderId,
            $planKey,
            $ledgerReady,
            $selectFn,
            $executeFn,
            $escapeFn,
            $saveFn,
            $isTransactionalPair,
            $readLedgerStatus
        ): array {
            $doneField     = ($itemType === 'p') ? 'pd' : 'od';
            $stagePrefix   = ($itemType === 'p') ? 'product' : 'option';
            $opSign        = $stockSign > 0 ? '+' : '-';
            $signedDelta   = $stockSign * $qty;
            $activePlanKey = (string)($plan['k'] ?? $planKey);
            $escActiveKey  = $escapeFn(substr($activePlanKey, 0, 96));
            $escType       = $escapeFn($itemType);

            $promoteDone = static function (string $okStage) use (&$plan, $doneField, $itemKey, $stagePrefix, $saveFn): array {
                $prevInf  = $plan['inf'] ?? null;
                $prevDone = $plan[$doneField];
                $plan['inf'] = null;
                $plan[$doneField][] = $itemKey;
                $plan[$doneField]   = array_values(array_unique(array_map('intval', $plan[$doneField])));
                if (!$saveFn($plan)) {
                    $plan['inf']      = $prevInf;
                    $plan[$doneField] = $prevDone;
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_progress'];
                }
                return ['ok' => true, 'stage' => $okStage];
            };

            // Step 0: Authoritative ledger check — confirms whether THIS exact movement was already applied
            // regardless of any concurrent external restocks or sales that happened after a save_progress crash!
            $initialLedgerStatus = $ledgerReady ? $readLedgerStatus($activePlanKey, $itemType, $itemKey) : null;
            if ($initialLedgerStatus === 'applied') {
                return $promoteDone($stagePrefix . '_ledger_recovered');
            }

            $curRows = $selectFn(
                "SELECT `quantity`, `subtract` FROM `" . $escPrefix . $tableShort . "` " .
                "WHERE `" . $idCol . "` = '" . $rowId . "' LIMIT 1"
            );
            if ($curRows === false || !is_array($curRows)) {
                return ['ok' => false, 'stage' => $stagePrefix . '_select'];
            }
            if (empty($curRows) || (int)($curRows[0]['subtract'] ?? 0) !== 1) {
                return $promoteDone($stagePrefix . '_noop');
            }

            $qNow  = (int)($curRows[0]['quantity'] ?? 0);
            $useTx = $isTransactionalPair($prefix . 'tbank_transaction', $prefix . $tableShort);

            if ($useTx) {
                // Transactional InnoDB path: stock UPDATE (+ ledger row) + checkpoint UPDATE commit or roll back atomically
                if (!$executeFn('START TRANSACTION')) {
                    return ['ok' => false, 'stage' => 'tx_begin_' . $stagePrefix];
                }
                if ($ledgerReady) {
                    $okIns = (bool)$executeFn(
                        "INSERT IGNORE INTO `" . $escPrefix . "tbank_stock_move` " .
                        "(`payment_id`, `order_id`, `plan_key`, `item_type`, `item_key`, `row_id`, `delta`, `status`, `date_added`) " .
                        "VALUES ('" . $escPaymentId . "', '" . $orderId . "', '" . $escActiveKey . "', '" . $escType . "', '" . $itemKey . "', '" . $rowId . "', '" . $signedDelta . "', 'pending', NOW())"
                    );
                    if (!$okIns) {
                        $executeFn('ROLLBACK');
                        return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_ledger_pending'];
                    }
                    $okStock = (bool)$executeFn(
                        "UPDATE `" . $escPrefix . $tableShort . "` t " .
                        "STRAIGHT_JOIN `" . $escPrefix . "tbank_stock_move` m " .
                        "ON m.`payment_id` = '" . $escPaymentId . "' " .
                        "AND m.`plan_key` = '" . $escActiveKey . "' " .
                        "AND m.`item_type` = '" . $escType . "' " .
                        "AND m.`item_key` = '" . $itemKey . "' " .
                        "AND m.`status` IN ('pending', 'executing') " .
                        "SET t.`quantity` = (t.`quantity` " . $opSign . " " . $qty . "), " .
                        "m.`status` = 'applied', m.`date_applied` = NOW() " .
                        "WHERE t.`" . $idCol . "` = '" . $rowId . "' AND t.`subtract` = '1'"
                    );
                } else {
                    $okStock = (bool)$executeFn(
                        "UPDATE `" . $escPrefix . $tableShort . "` " .
                        "SET `quantity` = (`quantity` " . $opSign . " " . $qty . ") " .
                        "WHERE `" . $idCol . "` = '" . $rowId . "' AND `subtract` = '1'"
                    );
                }
                if (!$okStock) {
                    $executeFn('ROLLBACK');
                    return ['ok' => false, 'stage' => $stagePrefix . '_stock'];
                }
                if ($ledgerReady && $readLedgerStatus($activePlanKey, $itemType, $itemKey) !== 'applied') {
                    $executeFn('ROLLBACK');
                    return [
                        'ok'              => false,
                        'stage'           => 'save_' . $stagePrefix . '_ledger_applied',
                        'needs_reconcile' => true,
                    ];
                }
                $prevDone = $plan[$doneField];
                $plan['inf'] = null;
                $plan[$doneField][] = $itemKey;
                $plan[$doneField]   = array_values(array_unique(array_map('intval', $plan[$doneField])));
                if (!$saveFn($plan)) {
                    $executeFn('ROLLBACK');
                    $plan[$doneField] = $prevDone;
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_progress'];
                }
                if (!$executeFn('COMMIT')) {
                    $executeFn('ROLLBACK');
                    $plan[$doneField] = $prevDone;
                    return ['ok' => false, 'stage' => 'tx_commit_' . $stagePrefix];
                }
                return ['ok' => true, 'stage' => $stagePrefix . '_tx_done'];
            }

            // Non-transactional MyISAM path (3-state ledger: pending -> executing -> applied + post-failure qAfter check)
            $inf = is_array($plan['inf'] ?? null) ? $plan['inf'] : null;
            $hasMatchingIntent = (
                $inf !== null
                && ($inf['t'] ?? '') === $itemType
                && (int)($inf['k'] ?? 0) === $itemKey
                && (int)($inf['id'] ?? 0) === $rowId
            );

            if ($ledgerReady) {
                // If a previous MyISAM attempt left status='executing' (mid-statement crash or ledger write error),
                // NEVER guess from shared oc_product/option quantity (another order's deduction or an external restock
                // can move qNow independently of THIS order!). Always fail closed into operator reconciliation.
                if ($initialLedgerStatus === 'executing') {
                    return [
                        'ok'              => false,
                        'stage'           => 'ambiguous_myisam_stock',
                        'needs_reconcile' => true,
                    ];
                }

                // Step A1: Register pending stock movement row in oc_tbank_stock_move (idempotent via UNIQUE KEY)
                $okPending = (bool)$executeFn(
                    "INSERT IGNORE INTO `" . $escPrefix . "tbank_stock_move` " .
                    "(`payment_id`, `order_id`, `plan_key`, `item_type`, `item_key`, `row_id`, `delta`, `status`, `date_added`) " .
                    "VALUES ('" . $escPaymentId . "', '" . $orderId . "', '" . $escActiveKey . "', '" . $escType . "', '" . $itemKey . "', '" . $rowId . "', '" . $signedDelta . "', 'pending', NOW())"
                );
                if (!$okPending) {
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_ledger_pending'];
                }

                // Re-check status in case another worker or prior statement already marked it 'applied' or 'executing'
                $curLedgerStatus = $readLedgerStatus($activePlanKey, $itemType, $itemKey);
                if ($curLedgerStatus === 'applied') {
                    return $promoteDone($stagePrefix . '_ledger_recovered');
                }
                if ($curLedgerStatus === 'executing') {
                    return [
                        'ok'              => false,
                        'stage'           => 'ambiguous_myisam_stock',
                        'needs_reconcile' => true,
                    ];
                }

                // Step A2: Record Write-Ahead Intent (q0) BEFORE moving ledger to 'executing' or touching stock
                $q0Baseline = $hasMatchingIntent ? (int)($inf['q0'] ?? $qNow) : $qNow;
                if (!$hasMatchingIntent) {
                    $plan['inf'] = [
                        't'  => $itemType,
                        'k'  => $itemKey,
                        'id' => $rowId,
                        'q0' => $qNow,
                        'd'  => $signedDelta,
                    ];
                    if (!$saveFn($plan)) {
                        $plan['inf'] = null;
                        $executeFn(
                            "DELETE FROM `" . $escPrefix . "tbank_stock_move` " .
                            "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                            "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                        );
                        return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_intent'];
                    }
                }

                // Step A3: Pre-flight write transition pending -> executing on oc_tbank_stock_move BEFORE touching stock.
                // If oc_tbank_stock_move cannot be updated (trigger/read-only/table fault), stock remains 100% untouched!
                $okExecuting = (bool)$executeFn(
                    "UPDATE `" . $escPrefix . "tbank_stock_move` " .
                    "SET `status` = 'executing' " .
                    "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                    "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                );
                if (!$okExecuting) {
                    $executeFn(
                        "DELETE FROM `" . $escPrefix . "tbank_stock_move` " .
                        "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                        "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                    );
                    $plan['inf'] = null;
                    $saveFn($plan);
                    return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_ledger_executing'];
                }

                // Step B: Single-statement STRAIGHT_JOIN UPDATE updates stock and flips m.status = 'applied'
                // in the same statement ONLY IF m.status = 'executing'.
                $okStock = (bool)$executeFn(
                    "UPDATE `" . $escPrefix . $tableShort . "` t " .
                    "STRAIGHT_JOIN `" . $escPrefix . "tbank_stock_move` m " .
                    "ON m.`payment_id` = '" . $escPaymentId . "' " .
                    "AND m.`plan_key` = '" . $escActiveKey . "' " .
                    "AND m.`item_type` = '" . $escType . "' " .
                    "AND m.`item_key` = '" . $itemKey . "' " .
                    "AND m.`status` = 'executing' " .
                    "SET t.`quantity` = (t.`quantity` " . $opSign . " " . $qty . "), " .
                    "m.`status` = 'applied', m.`date_applied` = NOW() " .
                    "WHERE t.`" . $idCol . "` = '" . $rowId . "' AND t.`subtract` = '1'"
                );
                if (!$okStock) {
                    // MyISAM has NO rollback across multi-table UPDATE! Never blindly delete ledger/inf on failure:
                    // inspect BOTH ledger status AND live post-failure stock quantity (qAfter)!
                    if ($readLedgerStatus($activePlanKey, $itemType, $itemKey) !== 'applied') {
                        $afterRows = $selectFn(
                            "SELECT `quantity` FROM `" . $escPrefix . $tableShort . "` " .
                            "WHERE `" . $idCol . "` = '" . $rowId . "' LIMIT 1"
                        );
                        if ($afterRows === false || !is_array($afterRows) || empty($afterRows)) {
                            return [
                                'ok'              => false,
                                'stage'           => 'ambiguous_myisam_stock',
                                'needs_reconcile' => true,
                            ];
                        }
                        $qAfter = (int)($afterRows[0]['quantity'] ?? 0);
                        // Case 1: Live stock differs from q0Baseline after a failed MyISAM STRAIGHT_JOIN.
                        // NEVER auto-promote m.status='applied' from qAfter <= q0 + delta: a concurrent order could
                        // have caused the stock drop while our statement failed before mutating stock! Fail closed.
                        if ($qAfter !== $q0Baseline) {
                            return [
                                'ok'              => false,
                                'stage'           => 'ambiguous_myisam_stock',
                                'needs_reconcile' => true,
                            ];
                        }
                        // Case 2: Stock is still at q0Baseline — verify ledger is healthy before rolling back pending intent.
                        // If ledger itself cannot be updated back to 'pending', fail closed!
                        $okRevert = (bool)$executeFn(
                            "UPDATE `" . $escPrefix . "tbank_stock_move` " .
                            "SET `status` = 'pending' " .
                            "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                            "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'executing'"
                        );
                        if (!$okRevert) {
                            return [
                                'ok'              => false,
                                'stage'           => 'ambiguous_myisam_stock',
                                'needs_reconcile' => true,
                            ];
                        }
                        $executeFn(
                            "DELETE FROM `" . $escPrefix . "tbank_stock_move` " .
                            "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escActiveKey . "' " .
                            "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'pending'"
                        );
                        $plan['inf'] = null;
                        $saveFn($plan);
                        return ['ok' => false, 'stage' => $stagePrefix . '_stock'];
                    }
                }

                // Invariant check: NEVER promote pd/od or close sync unless oc_tbank_stock_move.status === 'applied' on disk!
                if ($readLedgerStatus($activePlanKey, $itemType, $itemKey) !== 'applied') {
                    return [
                        'ok'              => false,
                        'stage'           => 'verify_' . $stagePrefix . '_ledger_applied',
                        'needs_reconcile' => true,
                    ];
                }

                // Step C: Promote checkpoint & clear intent (if this fails, m.status = 'applied' stays permanently on disk,
                // so retry confirms the exact movement via Step 0 even if an external restock returned stock to q0!)
                return $promoteDone($stagePrefix . '_done');
            }

            // Restricted-privilege fallback (when CREATE TABLE oc_tbank_stock_move is disallowed on MyISAM):
            // ALWAYS fail closed whenever a prior Write-Ahead Intent remains unresolved — NEVER guess from
            // shared oc_product/option quantity (another order's sale or external restock invalidates qNow vs q0!).
            if ($hasMatchingIntent) {
                return [
                    'ok'              => false,
                    'stage'           => 'ambiguous_myisam_stock',
                    'needs_reconcile' => true,
                ];
            }

            $plan['inf'] = [
                't'  => $itemType,
                'k'  => $itemKey,
                'id' => $rowId,
                'q0' => $qNow,
                'd'  => $signedDelta,
            ];
            if (!$saveFn($plan)) {
                $plan['inf'] = null;
                return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_intent'];
            }

            $okStock = (bool)$executeFn(
                "UPDATE `" . $escPrefix . $tableShort . "` " .
                "SET `quantity` = (`quantity` " . $opSign . " " . $qty . ") " .
                "WHERE `" . $idCol . "` = '" . $rowId . "' AND `subtract` = '1'"
            );
            if (!$okStock) {
                $plan['inf'] = null;
                $saveFn($plan);
                return ['ok' => false, 'stage' => $stagePrefix . '_stock'];
            }

            $prevInf  = $plan['inf'];
            $prevDone = $plan[$doneField];
            $plan['inf'] = null;
            $plan[$doneField][] = $itemKey;
            $plan[$doneField]   = array_values(array_unique(array_map('intval', $plan[$doneField])));
            if (!$saveFn($plan)) {
                $plan['inf']      = $prevInf;
                $plan[$doneField] = $prevDone;
                return ['ok' => false, 'stage' => 'save_' . $stagePrefix . '_progress'];
            }
            return ['ok' => true, 'stage' => $stagePrefix . '_done'];
        };

        $runStockStep = static function (array &$plan) use ($orderId, $escPrefix, $selectFn, $saveFn, $applyAtomicStockItem): array {
            $stockSign = (int)($plan['ss'] ?? 0);
            if (!empty($plan['sk']) || $stockSign === 0) {
                $plan['sk']  = 1;
                $plan['inf'] = null;
                return ['ok' => true, 'stage' => 'stock_noop'];
            }

            $legacyOps = is_array($plan['ops'] ?? null) ? array_map('intval', $plan['ops']) : [];
            if (!isset($plan['pd']) || !is_array($plan['pd'])) {
                $plan['pd'] = [];
            }
            if (!isset($plan['od']) || !is_array($plan['od'])) {
                $plan['od'] = [];
            }

            $prodRows = $selectFn(
                "SELECT `order_product_id`, `product_id`, `quantity` FROM `" . $escPrefix . "order_product` " .
                "WHERE `order_id` = '" . $orderId . "' ORDER BY `order_product_id` ASC"
            );
            if ($prodRows === false || !is_array($prodRows)) {
                return ['ok' => false, 'stage' => 'product_select'];
            }

            foreach ($prodRows as $op) {
                $opId = (int)($op['order_product_id'] ?? 0);
                $pid  = (int)($op['product_id'] ?? 0);
                $qty  = (int)($op['quantity'] ?? 0);
                if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                    continue;
                }
                // Backwards compatibility with v3.11.10 v1 plans where ops listed fully finished order_product_ids
                if (in_array($opId, $legacyOps, true)) {
                    continue;
                }

                // 2a. Atomic product stock update (ledger + STRAIGHT_JOIN, plus InnoDB tx when supported)
                if (!in_array($opId, array_map('intval', $plan['pd']), true)) {
                    $pRes = $applyAtomicStockItem($plan, 'p', $opId, 'product', 'product_id', $pid, $qty, $stockSign);
                    if (empty($pRes['ok'])) {
                        return $pRes;
                    }
                }

                // 2b. Atomic per-option stock update (ledger + STRAIGHT_JOIN, plus InnoDB tx when supported)
                $optRows = $selectFn(
                    "SELECT `order_option_id`, `product_option_value_id` FROM `" . $escPrefix . "order_option` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `order_product_id` = '" . $opId . "' " .
                    "AND `product_option_value_id` > 0 ORDER BY `order_option_id` ASC"
                );
                if ($optRows === false || !is_array($optRows)) {
                    return ['ok' => false, 'stage' => 'option_select'];
                }

                foreach ($optRows as $oo) {
                    $ooId   = (int)($oo['order_option_id'] ?? 0);
                    $povId  = (int)($oo['product_option_value_id'] ?? 0);
                    $optKey = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                    if ($povId <= 0 || in_array($optKey, array_map('intval', $plan['od']), true)) {
                        continue;
                    }
                    $oRes = $applyAtomicStockItem($plan, 'o', $optKey, 'product_option_value', 'product_option_value_id', $povId, $qty, $stockSign);
                    if (empty($oRes['ok'])) {
                        return $oRes;
                    }
                }
            }

            $plan['sk']  = 1;
            $plan['inf'] = null;
            if (!$saveFn($plan)) {
                return ['ok' => false, 'stage' => 'save_stock_done'];
            }
            return ['ok' => true, 'stage' => 'stock_done'];
        };

        $decodedPlan = $existingJson !== '' ? json_decode($existingJson, true) : null;
        $plan        = null;

        if (is_array($decodedPlan)) {
            $isNativeSnap = (($decodedPlan['m'] ?? '') === 'native');
            $snapToStatus = (int)($decodedPlan['to'] ?? 0);
            $snapFrStatus = (int)($decodedPlan['fr'] ?? -1);

            if (($decodedPlan['k'] ?? '') === $planKey) {
                if ($isNativeSnap) {
                    // ALWAYS adopt an interrupted m='native' snapshot by comparing sp/so against live stock —
                    // even if oc_order.order_status_id is still at fr (OpenCart 3 updates stock & coupons BEFORE oc_order!).
                    $adoptRes = $adoptNativeSnapshot($decodedPlan, $currentOcStatus);
                    if (empty($adoptRes['ok'])) {
                        return [
                            'ok'              => false,
                            'stage'           => (string)$adoptRes['stage'],
                            'needs_reconcile' => !empty($adoptRes['needs_reconcile']),
                            'plan'            => $decodedPlan,
                        ];
                    }
                    $plan = $decodedPlan;
                } else {
                    $plan = $decodedPlan;
                    if (!isset($plan['pd']) || !is_array($plan['pd'])) {
                        $plan['pd'] = [];
                    }
                    if (!isset($plan['od']) || !is_array($plan['od'])) {
                        $plan['od'] = [];
                    }
                }
            } else {
                // Different plan key: finish any orphaned prior transition's stock plan BEFORE applying a newer transition
                $orphanCommittedStatus = !empty($decodedPlan['st']) || ($snapToStatus > 0 && $currentOcStatus === $snapToStatus);
                if ($isNativeSnap && empty($decodedPlan['sk']) && (int)($decodedPlan['ss'] ?? 0) !== 0) {
                    $adoptRes = $adoptNativeSnapshot($decodedPlan, $currentOcStatus);
                    if (empty($adoptRes['ok'])) {
                        return [
                            'ok'              => false,
                            'stage'           => 'orphan_' . (string)$adoptRes['stage'],
                            'needs_reconcile' => !empty($adoptRes['needs_reconcile']),
                            'plan'            => $decodedPlan,
                        ];
                    }
                    $hadPartialStock = !empty($decodedPlan['pd']) || !empty($decodedPlan['od']);
                    if ($orphanCommittedStatus || $hadPartialStock) {
                        if (empty($decodedPlan['st']) && $snapToStatus > 0) {
                            $okOrphanSt = (bool)$executeFn(
                                "UPDATE `" . $escPrefix . "order` SET " .
                                "`order_status_id` = '" . $snapToStatus . "', `date_modified` = NOW() " .
                                "WHERE `order_id` = '" . $orderId . "'"
                            );
                            if (!$okOrphanSt) {
                                return ['ok' => false, 'stage' => 'orphan_order_status', 'plan' => $decodedPlan];
                            }
                            $decodedPlan['st'] = 1;
                            $currentOcStatus   = $snapToStatus;
                            $saveFn($decodedPlan);
                        }
                        $orphanRes = $runStockStep($decodedPlan);
                        if (empty($orphanRes['ok'])) {
                            return [
                                'ok'              => false,
                                'stage'           => 'orphan_' . (string)$orphanRes['stage'],
                                'needs_reconcile' => !empty($orphanRes['needs_reconcile']),
                                'plan'            => $decodedPlan,
                            ];
                        }
                    }
                } elseif ($orphanCommittedStatus && empty($decodedPlan['sk']) && (int)($decodedPlan['ss'] ?? 0) !== 0) {
                    if (!isset($decodedPlan['pd']) || !is_array($decodedPlan['pd'])) {
                        $decodedPlan['pd'] = [];
                    }
                    if (!isset($decodedPlan['od']) || !is_array($decodedPlan['od'])) {
                        $decodedPlan['od'] = [];
                    }
                    $orphanRes = $runStockStep($decodedPlan);
                    if (empty($orphanRes['ok'])) {
                        return [
                            'ok'              => false,
                            'stage'           => 'orphan_' . (string)$orphanRes['stage'],
                            'needs_reconcile' => !empty($orphanRes['needs_reconcile']),
                            'plan'            => $decodedPlan,
                        ];
                    }
                }
            }
        }

        if ($plan === null) {
            $needStatus = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
            $stockSign  = 0;
            if ($needStatus) {
                $wasInStockSet    = ($currentOcStatus > 0 && in_array($currentOcStatus, $stockStatusIds, true));
                $willBeInStockSet = in_array($targetOcStatus, $stockStatusIds, true);
                if (!$wasInStockSet && $willBeInStockSet) {
                    $stockSign = -1;
                } elseif ($wasInStockSet && !$willBeInStockSet) {
                    $stockSign = 1;
                }
            }
            $plan = [
                'v'   => 2,
                'm'   => 'plan',
                'k'   => $planKey,
                'fr'  => $currentOcStatus,
                'to'  => $targetOcStatus,
                'st'  => $needStatus ? 0 : 1,
                'sk'  => ($stockSign === 0) ? 1 : 0,
                'hd'  => 0,
                'ss'  => $stockSign,
                'pd'  => [],
                'od'  => [],
                'inf' => null,
            ];
            if (!$saveFn($plan)) {
                return ['ok' => false, 'stage' => 'save_initial_plan', 'plan' => $plan];
            }
        }

        // Step 1: Update oc_order.order_status_id FIRST (idempotent if retried after save_status_done failure)
        if (empty($plan['st']) && $targetOcStatus > 0) {
            $okOrder = (bool)$executeFn(
                "UPDATE `" . $escPrefix . "order` SET " .
                "`order_status_id` = '" . $targetOcStatus . "', `date_modified` = NOW() " .
                "WHERE `order_id` = '" . $orderId . "'"
            );
            if (!$okOrder) {
                return ['ok' => false, 'stage' => 'order_status', 'plan' => $plan];
            }
            $plan['st'] = 1;
            if (!$saveFn($plan)) {
                return ['ok' => false, 'stage' => 'save_status_done', 'plan' => $plan];
            }
        }

        // Step 2: Granular per-product and per-option atomic stock reconciliation
        if (empty($plan['sk'])) {
            $stockRes = $runStockStep($plan);
            if (empty($stockRes['ok'])) {
                return [
                    'ok'              => false,
                    'stage'           => (string)$stockRes['stage'],
                    'needs_reconcile' => !empty($stockRes['needs_reconcile']),
                    'plan'            => $plan,
                ];
            }
        }

        // Step 3: Independent oc_order_history step (deduplicated & resumable even if Step 1+2 already completed)
        if (empty($plan['hd'])) {
            $histStatusId = $targetOcStatus > 0 ? $targetOcStatus : $currentOcStatus;
            if ($histStatusId > 0) {
                if ($historyFn !== null) {
                    $okHist = (bool)$historyFn($plan, $histStatusId);
                    if (!$okHist) {
                        return ['ok' => false, 'stage' => 'order_history', 'plan' => $plan];
                    }
                    $plan['hd'] = 1;
                    $saveFn($plan);
                } else {
                    $escComment  = $escapeFn($historyComment);
                    $existingHis = $selectFn(
                        "SELECT `order_history_id` FROM `" . $escPrefix . "order_history` " .
                        "WHERE `order_id` = '" . $orderId . "' AND `order_status_id` = '" . $histStatusId . "' " .
                        "AND `comment` = '" . $escComment . "' LIMIT 1"
                    );
                    if (is_array($existingHis) && !empty($existingHis)) {
                        $plan['hd'] = 1;
                        $saveFn($plan);
                    } else {
                        $okHist = (bool)$executeFn(
                            "INSERT INTO `" . $escPrefix . "order_history` SET " .
                            "`order_id` = '" . $orderId . "', " .
                            "`order_status_id` = '" . $histStatusId . "', " .
                            "`notify` = 0, " .
                            "`comment` = '" . $escComment . "', " .
                            "`date_added` = NOW()"
                        );
                        if (!$okHist) {
                            return ['ok' => false, 'stage' => 'order_history', 'plan' => $plan];
                        }
                        $plan['hd'] = 1;
                        $saveFn($plan);
                    }
                }
            } else {
                $plan['hd'] = 1;
            }
        }

        $completed = (!empty($plan['st']) && !empty($plan['sk']) && !empty($plan['hd']));
        return [
            'ok'    => $completed,
            'stage' => $completed ? 'completed' : 'incomplete',
            'plan'  => $plan,
        ];
    }

    /**
     * First-class operator reconciliation engine for orders paused in 'ambiguous_myisam_stock' / 'reconcile_required'.
     *
     * After a warehouse/store operator verifies actual stock movements on disk:
     * - Items listed in applied_products / applied_options are recorded as status='applied' in oc_tbank_stock_move
     *   and promoted into plan['pd'] / plan['od'] WITHOUT mutating stock a second time.
     * - Items listed in pending_products / pending_options (including any stuck in 'executing') are explicitly reset
     *   to 'pending' so executeOrderSyncPlan() atomically deducts/restores ONLY those remaining items.
     * - Every unresolved subtract=1 product/option MUST be explicitly classified (never guessed silently),
     *   and already-'applied' ledger rows can never be downgraded to 'pending'.
     * - Finally executes executeOrderSyncPlan() to finish remaining stock moves, update oc_order.order_status_id,
     *   record order history, and trigger idempotent coupon/voucher/reward/affiliate reconciliation.
     *
     * @param array $ctx            Same context as executeOrderSyncPlan()
     * @param array $confirmedMoves ['applied_products' => int[], 'pending_products' => int[], 'applied_options' => int[], 'pending_options' => int[]]
     * @param array $adapter        Same adapter as executeOrderSyncPlan()
     * @return array{ok: bool, stage: string, plan?: array, error?: string, unclassified?: array}
     */
    public static function confirmReconciledStockPlan(array $ctx, array $confirmedMoves, array $adapter): array
    {
        $prefix          = (string)($ctx['db_prefix'] ?? '');
        $orderId         = (int)($ctx['order_id'] ?? 0);
        $paymentId       = trim((string)($ctx['payment_id'] ?? ''));
        if ($paymentId === '') {
            $paymentId = 'order:' . $orderId;
        }
        $planKey         = (string)($ctx['plan_key'] ?? '');
        $currentTxStatus = strtoupper(trim((string)($ctx['current_tx_status'] ?? '')));
        if ($currentTxStatus === '' && $planKey !== '') {
            $pkParts         = explode(':', $planKey);
            $currentTxStatus = strtoupper(trim((string)($pkParts[0] ?? '')));
        }
        $currentOcStatus = (int)($ctx['current_oc_status'] ?? 0);
        $targetOcStatus  = (int)($ctx['target_oc_status'] ?? 0);
        $stockStatusIds  = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];
        $existingJson    = trim((string)($ctx['existing_progress_json'] ?? ''));

        $selectFn  = $adapter['select'];
        $executeFn = $adapter['execute'];
        $escapeFn  = $adapter['escape'];
        $saveFn    = $adapter['save_progress'];

        $escPrefix    = $escapeFn($prefix);
        $escPaymentId = $escapeFn(substr($paymentId, 0, 64));
        $ledgerReady  = self::ensureStockMoveTable($prefix, $executeFn, $escapeFn);

        $normalizeIds = static function ($list): array {
            if (!is_array($list)) {
                return [];
            }
            $out = [];
            foreach ($list as $v) {
                $iv = (int)$v;
                if ($iv > 0) {
                    $out[] = $iv;
                }
            }
            return array_values(array_unique($out));
        };

        $appliedProds = $normalizeIds($confirmedMoves['applied_products'] ?? []);
        $pendingProds = $normalizeIds($confirmedMoves['pending_products'] ?? []);
        $appliedOpts  = $normalizeIds($confirmedMoves['applied_options'] ?? []);
        $pendingOpts  = $normalizeIds($confirmedMoves['pending_options'] ?? []);

        if (!empty(array_intersect($appliedProds, $pendingProds)) || !empty(array_intersect($appliedOpts, $pendingOpts))) {
            return [
                'ok'    => false,
                'stage' => 'conflicting_stock_decision',
                'error' => 'Одна и та же позиция указана одновременно как списанная и не списанная.',
            ];
        }

        $readLedgerStatusForKey = static function (string $keyStr, string $itemType, int $itemKey) use ($ledgerReady, $escPrefix, $escPaymentId, $escapeFn, $selectFn): ?string {
            if (!$ledgerReady || $keyStr === '') {
                return null;
            }
            $rows = $selectFn(
                "SELECT `status` FROM `" . $escPrefix . "tbank_stock_move` " .
                "WHERE `payment_id` = '" . $escPaymentId . "' " .
                "AND `plan_key` = '" . $escapeFn(substr($keyStr, 0, 96)) . "' " .
                "AND `item_type` = '" . $escapeFn($itemType) . "' " .
                "AND `item_key` = '" . $itemKey . "' LIMIT 1"
            );
            if ($rows === false || !is_array($rows) || empty($rows)) {
                return null;
            }
            return strtolower(trim((string)($rows[0]['status'] ?? '')));
        };

        $markLedgerAppliedForKey = static function (string $keyStr, string $itemType, int $itemKey, int $rowId, int $delta) use ($ledgerReady, $escPrefix, $escPaymentId, $orderId, $escapeFn, $executeFn, $readLedgerStatusForKey): bool {
            if (!$ledgerReady || $keyStr === '') {
                return true;
            }
            $escKey  = $escapeFn(substr($keyStr, 0, 96));
            $escType = $escapeFn($itemType);
            $ok = (bool)$executeFn(
                "INSERT INTO `" . $escPrefix . "tbank_stock_move` " .
                "(`payment_id`, `order_id`, `plan_key`, `item_type`, `item_key`, `row_id`, `delta`, `status`, `date_added`, `date_applied`) " .
                "VALUES ('" . $escPaymentId . "', '" . $orderId . "', '" . $escKey . "', '" . $escType . "', '" . $itemKey . "', '" . $rowId . "', '" . $delta . "', 'applied', NOW(), NOW()) " .
                "ON DUPLICATE KEY UPDATE `status` = 'applied', `date_applied` = NOW()"
            );
            return $ok && $readLedgerStatusForKey($keyStr, $itemType, $itemKey) === 'applied';
        };

        $resetLedgerExecutingForKey = static function (string $keyStr, string $itemType, int $itemKey) use ($ledgerReady, $escPrefix, $escPaymentId, $escapeFn, $executeFn, $readLedgerStatusForKey): bool {
            if (!$ledgerReady || $keyStr === '') {
                return true;
            }
            $cur = $readLedgerStatusForKey($keyStr, $itemType, $itemKey);
            if ($cur !== 'executing') {
                return true;
            }
            $escKey  = $escapeFn(substr($keyStr, 0, 96));
            $escType = $escapeFn($itemType);
            $ok = (bool)$executeFn(
                "UPDATE `" . $escPrefix . "tbank_stock_move` " .
                "SET `status` = 'pending' " .
                "WHERE `payment_id` = '" . $escPaymentId . "' AND `plan_key` = '" . $escKey . "' " .
                "AND `item_type` = '" . $escType . "' AND `item_key` = '" . $itemKey . "' AND `status` = 'executing'"
            );
            return $ok && $readLedgerStatusForKey($keyStr, $itemType, $itemKey) === 'pending';
        };

        $decodedPlan   = $existingJson !== '' ? json_decode($existingJson, true) : null;
        $oldPlanKey    = is_array($decodedPlan) ? trim((string)($decodedPlan['k'] ?? '')) : '';
        $oldParts      = $oldPlanKey !== '' ? explode(':', $oldPlanKey) : [];
        $oldPlanStatus = strtoupper(trim((string)($oldParts[0] ?? '')));
        $oldPlanFr     = is_array($decodedPlan) && isset($decodedPlan['fr']) ? (int)$decodedPlan['fr'] : $currentOcStatus;
        $oldPlanTo     = is_array($decodedPlan) && isset($decodedPlan['to']) ? (int)$decodedPlan['to'] : 0;
        if (is_array($decodedPlan) && isset($decodedPlan['ss'])) {
            $oldPlanSign = (int)$decodedPlan['ss'];
        } else {
            $oldWasIn    = ($oldPlanFr > 0 && in_array($oldPlanFr, $stockStatusIds, true));
            $oldWillBeIn = ($oldPlanTo > 0 && in_array($oldPlanTo, $stockStatusIds, true));
            $oldPlanSign = (!$oldWasIn && $oldWillBeIn) ? -1 : (($oldWasIn && !$oldWillBeIn) ? 1 : 0);
        }

        $targetInStock = ($targetOcStatus > 0 && in_array($targetOcStatus, $stockStatusIds, true));
        $isStalePlan   = is_array($decodedPlan) && (
            ($oldPlanStatus !== '' && $currentTxStatus !== '' && $oldPlanStatus !== $currentTxStatus)
            || ($oldPlanTo > 0 && $targetOcStatus > 0 && $oldPlanTo !== $targetOcStatus)
        );

        // Superseded plan with opposite stock direction (e.g., crashed CONFIRMED deduction plan followed by full REFUNDED/REVERSED):
        // NEVER execute the stale CONFIRMED plan or leave the order Paid!
        // Instead, classify what actually happened during the old crashed attempt:
        // - Items confirmed as 'applied' (actually deducted on disk) -> restored back to stock (+qty) under the NEW current plan key.
        // - Items confirmed as 'pending' (never deducted on disk) -> skipped (pre-marked in new plan's pd/od, zero net change).
        // - Order status transitions directly to the CURRENT $targetOcStatus (e.g. Refunded), and extras are reversed/unconfirmed.
        $isRestoreDeductedOnly = ($isStalePlan && $oldPlanSign < 0 && !$targetInStock);
        $isDeductRestoredOnly  = ($isStalePlan && $oldPlanSign > 0 && $targetInStock);

        if ($isRestoreDeductedOnly || $isDeductRestoredOnly) {
            $oldDoneProds = (is_array($decodedPlan['pd'] ?? null)) ? array_values(array_unique(array_map('intval', $decodedPlan['pd']))) : [];
            $oldDoneOpts  = (is_array($decodedPlan['od'] ?? null)) ? array_values(array_unique(array_map('intval', $decodedPlan['od']))) : [];

            $prodRows = $selectFn(
                "SELECT op.`order_product_id`, op.`product_id`, op.`quantity`, p.`subtract` " .
                "FROM `" . $escPrefix . "order_product` op " .
                "LEFT JOIN `" . $escPrefix . "product` p ON (p.`product_id` = op.`product_id`) " .
                "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
            );
            if ($prodRows === false || !is_array($prodRows)) {
                return ['ok' => false, 'stage' => 'reconcile_product_select', 'error' => 'Не удалось прочитать товары заказа.'];
            }

            $unclassified         = [];
            $toMarkOldApplied     = [];
            $toResetOldPending    = [];
            $actuallyAppliedProds = [];
            $actuallyAppliedOpts  = [];
            $skipNextProds        = [];
            $skipNextOpts         = [];

            foreach ($prodRows as $op) {
                $opId     = (int)($op['order_product_id'] ?? 0);
                $pid      = (int)($op['product_id'] ?? 0);
                $qty      = (int)($op['quantity'] ?? 0);
                $subtract = (int)($op['subtract'] ?? 0);
                if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                    continue;
                }
                $oldLedgerSt = $readLedgerStatusForKey($oldPlanKey, 'p', $opId);
                if ($oldLedgerSt === 'applied' && in_array($opId, $pendingProds, true)) {
                    return [
                        'ok'    => false,
                        'stage' => 'cannot_downgrade_applied_move',
                        'error' => 'Позиция товара #' . $opId . ' уже подтверждена в журнале старого плана — отменить подтверждение нельзя.',
                    ];
                }
                if ($subtract !== 1) {
                    $skipNextProds[] = $opId;
                } elseif (in_array($opId, $oldDoneProds, true) || $oldLedgerSt === 'applied') {
                    $actuallyAppliedProds[] = $opId;
                } elseif (in_array($opId, $appliedProds, true)) {
                    $actuallyAppliedProds[] = $opId;
                    $toMarkOldApplied[]     = ['type' => 'p', 'key' => $opId, 'row_id' => $pid, 'delta' => $oldPlanSign * $qty];
                } elseif (in_array($opId, $pendingProds, true)) {
                    $skipNextProds[]     = $opId;
                    $toResetOldPending[] = ['type' => 'p', 'key' => $opId];
                } else {
                    $unclassified[] = 'p:' . $opId;
                }

                $optRows = $selectFn(
                    "SELECT oo.`order_option_id`, oo.`product_option_value_id`, pov.`subtract` " .
                    "FROM `" . $escPrefix . "order_option` oo " .
                    "LEFT JOIN `" . $escPrefix . "product_option_value` pov ON (pov.`product_option_value_id` = oo.`product_option_value_id`) " .
                    "WHERE oo.`order_id` = '" . $orderId . "' AND oo.`order_product_id` = '" . $opId . "' " .
                    "AND oo.`product_option_value_id` > 0 ORDER BY oo.`order_option_id` ASC"
                );
                if ($optRows === false || !is_array($optRows)) {
                    return ['ok' => false, 'stage' => 'reconcile_option_select', 'error' => 'Не удалось прочитать опции заказа.'];
                }
                foreach ($optRows as $oo) {
                    $ooId        = (int)($oo['order_option_id'] ?? 0);
                    $povId       = (int)($oo['product_option_value_id'] ?? 0);
                    $optKey      = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                    $optSubtract = (int)($oo['subtract'] ?? 0);
                    if ($povId <= 0) {
                        continue;
                    }
                    $oldOptLedgerSt = $readLedgerStatusForKey($oldPlanKey, 'o', $optKey);
                    if ($oldOptLedgerSt === 'applied' && in_array($optKey, $pendingOpts, true)) {
                        return [
                            'ok'    => false,
                            'stage' => 'cannot_downgrade_applied_move',
                            'error' => 'Опция #' . $optKey . ' уже подтверждена в журнале старого плана — отменить подтверждение нельзя.',
                        ];
                    }
                    if ($optSubtract !== 1) {
                        $skipNextOpts[] = $optKey;
                    } elseif (in_array($optKey, $oldDoneOpts, true) || $oldOptLedgerSt === 'applied') {
                        $actuallyAppliedOpts[] = $optKey;
                    } elseif (in_array($optKey, $appliedOpts, true)) {
                        $actuallyAppliedOpts[] = $optKey;
                        $toMarkOldApplied[]    = ['type' => 'o', 'key' => $optKey, 'row_id' => $povId, 'delta' => $oldPlanSign * $qty];
                    } elseif (in_array($optKey, $pendingOpts, true)) {
                        $skipNextOpts[]      = $optKey;
                        $toResetOldPending[] = ['type' => 'o', 'key' => $optKey];
                    } else {
                        $unclassified[] = 'o:' . $optKey;
                    }
                }
            }

            if (!empty($unclassified)) {
                return [
                    'ok'           => false,
                    'stage'        => 'unclassified_stock_item',
                    'unclassified' => $unclassified,
                    'error'        => 'Укажите фактическое состояние всех спорных позиций заказа перед завершением сверки.',
                ];
            }

            foreach ($toMarkOldApplied as $item) {
                if (!$markLedgerAppliedForKey($oldPlanKey, $item['type'], $item['key'], $item['row_id'], $item['delta'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'save_reconcile_ledger_applied',
                        'error' => 'Не удалось зафиксировать подтверждённое движение в складском журнале oc_tbank_stock_move.',
                    ];
                }
            }
            foreach ($toResetOldPending as $item) {
                if (!$resetLedgerExecutingForKey($oldPlanKey, $item['type'], $item['key'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'reset_reconcile_ledger_pending',
                        'error' => 'Не удалось перевести незавершённую запись складского журнала в статус pending.',
                    ];
                }
            }

            $needReverseStock = (!empty($actuallyAppliedProds) || !empty($actuallyAppliedOpts));
            $reverseSign      = $needReverseStock ? ($isRestoreDeductedOnly ? 1 : -1) : 0;
            $needStatusUpd    = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
            $effectiveFromId  = ($oldPlanTo > 0) ? $oldPlanTo : $currentOcStatus;

            $newPlan = [
                'v'   => 2,
                'm'   => 'plan',
                'nr'  => 1,
                'k'   => $planKey,
                'fr'  => $effectiveFromId,
                'to'  => $targetOcStatus,
                'st'  => $needStatusUpd ? 0 : 1,
                'sk'  => ($reverseSign === 0) ? 1 : 0,
                'hd'  => 0,
                'ss'  => $reverseSign,
                'pd'  => array_values(array_unique(array_map('intval', $skipNextProds))),
                'od'  => array_values(array_unique(array_map('intval', $skipNextOpts))),
                'inf' => null,
            ];

            if (!$saveFn($newPlan)) {
                return [
                    'ok'    => false,
                    'stage' => 'save_reconciled_plan',
                    'error' => 'Не удалось сохранить актуальный план сверки заказа.',
                ];
            }

            $nextCtx                           = $ctx;
            $nextCtx['plan_key']               = $planKey;
            $nextCtx['target_oc_status']       = $targetOcStatus;
            $nextCtx['existing_progress_json'] = (string)json_encode($newPlan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $execRes = self::executeOrderSyncPlan($nextCtx, $adapter);
            $execRes['was_superseded']           = true;
            $execRes['superseded_from_status']   = $oldPlanStatus;
            $execRes['superseded_effect']        = $isRestoreDeductedOnly ? 'restore_deducted_only' : 'deduct_restored_only';
            $execRes['effective_from_status_id'] = $effectiveFromId;
            $execRes['effective_to_status_id']   = $targetOcStatus;
            return $execRes;
        }

        // Standard (matching plan) OR stale plan with SAME stock direction (e.g. AUTHORIZED -> CONFIRMED or CONFIRMED -> PARTIAL_REFUNDED)
        $migratedFromOldKey = '';
        if (is_array($decodedPlan) && !($isStalePlan && $oldPlanSign === 0)) {
            $plan = $decodedPlan;
            if ($isStalePlan) {
                $migratedFromOldKey = $oldPlanKey;
                $activePlanKey      = $planKey !== '' ? $planKey : $oldPlanKey;
            } else {
                $activePlanKey = ($oldPlanKey !== '') ? $oldPlanKey : $planKey;
            }
            $plan['k']   = $activePlanKey;
            $isWasNative = (($plan['m'] ?? '') === 'native');
            $plan['m']   = 'plan';
            if ($isWasNative || !empty($plan['nr'])) {
                $plan['nr'] = 1;
            }
            if (!isset($plan['fr'])) {
                $plan['fr'] = $currentOcStatus;
            }
            if ($isStalePlan && $targetOcStatus > 0) {
                $plan['to'] = $targetOcStatus;
                $plan['hd'] = 0;
            } elseif (!isset($plan['to']) || (int)$plan['to'] <= 0) {
                $plan['to'] = $targetOcStatus;
            }
            if (!isset($plan['pd']) || !is_array($plan['pd'])) {
                $plan['pd'] = [];
            }
            if (!isset($plan['od']) || !is_array($plan['od'])) {
                $plan['od'] = [];
            }
            $plan['pd'] = array_values(array_unique(array_map('intval', $plan['pd'])));
            $plan['od'] = array_values(array_unique(array_map('intval', $plan['od'])));
            unset($plan['sp'], $plan['so']);
            $plan['inf'] = null;
            if (!isset($plan['ss'])) {
                $fr = (int)$plan['fr'];
                $to = (int)$plan['to'];
                $wasIn    = ($fr > 0 && in_array($fr, $stockStatusIds, true));
                $willBeIn = ($to > 0 && in_array($to, $stockStatusIds, true));
                $plan['ss'] = (!$wasIn && $willBeIn) ? -1 : (($wasIn && !$willBeIn) ? 1 : 0);
            }
            $planTo = (int)$plan['to'];
            $plan['st'] = ($planTo > 0 && $currentOcStatus === $planTo) ? 1 : 0;
            $plan['sk'] = ((int)$plan['ss'] === 0) ? 1 : 0;
            if (!isset($plan['hd'])) {
                $plan['hd'] = 0;
            }
        } else {
            $needStatus = ($targetOcStatus > 0 && $currentOcStatus !== $targetOcStatus);
            $stockSign  = 0;
            if ($needStatus) {
                $wasIn    = ($currentOcStatus > 0 && in_array($currentOcStatus, $stockStatusIds, true));
                $willBeIn = in_array($targetOcStatus, $stockStatusIds, true);
                if (!$wasIn && $willBeIn) {
                    $stockSign = -1;
                } elseif ($wasIn && !$willBeIn) {
                    $stockSign = 1;
                }
            }
            $activePlanKey = $planKey;
            $plan = [
                'v'   => 2,
                'm'   => 'plan',
                'nr'  => 1,
                'k'   => $activePlanKey,
                'fr'  => $currentOcStatus,
                'to'  => $targetOcStatus,
                'st'  => $needStatus ? 0 : 1,
                'sk'  => ($stockSign === 0) ? 1 : 0,
                'hd'  => 0,
                'ss'  => $stockSign,
                'pd'  => [],
                'od'  => [],
                'inf' => null,
            ];
        }

        $stockSign    = (int)($plan['ss'] ?? 0);
        $activeKeyStr = (string)$plan['k'];

        $readLedgerStatus = static function (string $itemType, int $itemKey) use ($activeKeyStr, $migratedFromOldKey, $readLedgerStatusForKey): ?string {
            $cur = $readLedgerStatusForKey($activeKeyStr, $itemType, $itemKey);
            if ($cur !== null) {
                return $cur;
            }
            if ($migratedFromOldKey !== '' && $migratedFromOldKey !== $activeKeyStr) {
                return $readLedgerStatusForKey($migratedFromOldKey, $itemType, $itemKey);
            }
            return null;
        };

        $markLedgerApplied = static function (string $itemType, int $itemKey, int $rowId, int $delta) use ($activeKeyStr, $migratedFromOldKey, $markLedgerAppliedForKey): bool {
            if ($migratedFromOldKey !== '' && $migratedFromOldKey !== $activeKeyStr) {
                $markLedgerAppliedForKey($migratedFromOldKey, $itemType, $itemKey, $rowId, $delta);
            }
            return $markLedgerAppliedForKey($activeKeyStr, $itemType, $itemKey, $rowId, $delta);
        };

        $resetLedgerExecutingToPending = static function (string $itemType, int $itemKey) use ($activeKeyStr, $migratedFromOldKey, $resetLedgerExecutingForKey): bool {
            if ($migratedFromOldKey !== '' && $migratedFromOldKey !== $activeKeyStr) {
                if (!$resetLedgerExecutingForKey($migratedFromOldKey, $itemType, $itemKey)) {
                    return false;
                }
            }
            return $resetLedgerExecutingForKey($activeKeyStr, $itemType, $itemKey);
        };

        if ($stockSign !== 0) {
            $prodRows = $selectFn(
                "SELECT op.`order_product_id`, op.`product_id`, op.`quantity`, p.`subtract` " .
                "FROM `" . $escPrefix . "order_product` op " .
                "LEFT JOIN `" . $escPrefix . "product` p ON (p.`product_id` = op.`product_id`) " .
                "WHERE op.`order_id` = '" . $orderId . "' ORDER BY op.`order_product_id` ASC"
            );
            if ($prodRows === false || !is_array($prodRows)) {
                return ['ok' => false, 'stage' => 'reconcile_product_select', 'error' => 'Не удалось прочитать товары заказа.'];
            }

            $unclassified   = [];
            $toMarkApplied  = [];
            $toResetPending = [];

            foreach ($prodRows as $op) {
                $opId     = (int)($op['order_product_id'] ?? 0);
                $pid      = (int)($op['product_id'] ?? 0);
                $qty      = (int)($op['quantity'] ?? 0);
                $subtract = (int)($op['subtract'] ?? 0);
                if ($opId <= 0 || $pid <= 0 || $qty <= 0) {
                    continue;
                }
                $ledgerSt = $readLedgerStatus('p', $opId);
                if ($ledgerSt === 'applied' && in_array($opId, $pendingProds, true)) {
                    return [
                        'ok'    => false,
                        'stage' => 'cannot_downgrade_applied_move',
                        'error' => 'Позиция товара #' . $opId . ' уже подтверждена как списанная в журнале — повторное списание запрещено.',
                    ];
                }
                if ($subtract !== 1 || in_array($opId, $plan['pd'], true) || $ledgerSt === 'applied') {
                    $plan['pd'][] = $opId;
                } elseif (in_array($opId, $appliedProds, true)) {
                    $toMarkApplied[] = ['type' => 'p', 'key' => $opId, 'row_id' => $pid, 'delta' => $stockSign * $qty];
                } elseif (in_array($opId, $pendingProds, true)) {
                    $toResetPending[] = ['type' => 'p', 'key' => $opId];
                } else {
                    $unclassified[] = 'p:' . $opId;
                }

                $optRows = $selectFn(
                    "SELECT oo.`order_option_id`, oo.`product_option_value_id`, pov.`subtract` " .
                    "FROM `" . $escPrefix . "order_option` oo " .
                    "LEFT JOIN `" . $escPrefix . "product_option_value` pov ON (pov.`product_option_value_id` = oo.`product_option_value_id`) " .
                    "WHERE oo.`order_id` = '" . $orderId . "' AND oo.`order_product_id` = '" . $opId . "' " .
                    "AND oo.`product_option_value_id` > 0 ORDER BY oo.`order_option_id` ASC"
                );
                if ($optRows === false || !is_array($optRows)) {
                    return ['ok' => false, 'stage' => 'reconcile_option_select', 'error' => 'Не удалось прочитать опции заказа.'];
                }
                foreach ($optRows as $oo) {
                    $ooId        = (int)($oo['order_option_id'] ?? 0);
                    $povId       = (int)($oo['product_option_value_id'] ?? 0);
                    $optKey      = $ooId > 0 ? $ooId : ($opId * 1000000 + $povId);
                    $optSubtract = (int)($oo['subtract'] ?? 0);
                    if ($povId <= 0) {
                        continue;
                    }
                    $optLedgerSt = $readLedgerStatus('o', $optKey);
                    if ($optLedgerSt === 'applied' && in_array($optKey, $pendingOpts, true)) {
                        return [
                            'ok'    => false,
                            'stage' => 'cannot_downgrade_applied_move',
                            'error' => 'Опция #' . $optKey . ' уже подтверждена как списанная в журнале — повторное списание запрещено.',
                        ];
                    }
                    if ($optSubtract !== 1 || in_array($optKey, $plan['od'], true) || $optLedgerSt === 'applied') {
                        $plan['od'][] = $optKey;
                    } elseif (in_array($optKey, $appliedOpts, true)) {
                        $toMarkApplied[] = ['type' => 'o', 'key' => $optKey, 'row_id' => $povId, 'delta' => $stockSign * $qty];
                    } elseif (in_array($optKey, $pendingOpts, true)) {
                        $toResetPending[] = ['type' => 'o', 'key' => $optKey];
                    } else {
                        $unclassified[] = 'o:' . $optKey;
                    }
                }
            }

            if (!empty($unclassified)) {
                return [
                    'ok'           => false,
                    'stage'        => 'unclassified_stock_item',
                    'unclassified' => $unclassified,
                    'error'        => 'Укажите фактическое состояние всех спорных позиций заказа перед завершением сверки.',
                ];
            }

            foreach ($toMarkApplied as $item) {
                if (!$markLedgerApplied($item['type'], $item['key'], $item['row_id'], $item['delta'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'save_reconcile_ledger_applied',
                        'error' => 'Не удалось зафиксировать подтверждённое движение в складском журнале oc_tbank_stock_move.',
                    ];
                }
                if ($item['type'] === 'p') {
                    $plan['pd'][] = $item['key'];
                } else {
                    $plan['od'][] = $item['key'];
                }
            }

            foreach ($toResetPending as $item) {
                if (!$resetLedgerExecutingToPending($item['type'], $item['key'])) {
                    return [
                        'ok'    => false,
                        'stage' => 'reset_reconcile_ledger_pending',
                        'error' => 'Не удалось перевести незавершённую запись складского журнала в статус pending.',
                    ];
                }
            }

            $plan['pd'] = array_values(array_unique(array_map('intval', $plan['pd'])));
            $plan['od'] = array_values(array_unique(array_map('intval', $plan['od'])));
        }

        if (!$saveFn($plan)) {
            return [
                'ok'    => false,
                'stage' => 'save_reconciled_plan',
                'error' => 'Не удалось сохранить подтверждённый план синхронизации заказа.',
            ];
        }

        $nextCtx = $ctx;
        $nextCtx['plan_key']               = (string)$plan['k'];
        $nextCtx['target_oc_status']       = (int)($plan['to'] ?? $targetOcStatus);
        $nextCtx['existing_progress_json'] = (string)json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $execRes = self::executeOrderSyncPlan($nextCtx, $adapter);
        $execRes['was_superseded']           = $isStalePlan;
        $execRes['effective_from_status_id'] = (int)($plan['fr'] ?? $currentOcStatus);
        $execRes['effective_to_status_id']   = (int)($plan['to'] ?? $targetOcStatus);
        return $execRes;
    }

    /**
     * Idempotently reconciles OpenCart 3 order extras (coupon_history, voucher_history, customer_reward,
     * store credit, and affiliate commission in oc_customer_transaction) after crash recovery or admin reconciliation.
     * Strictly honors OpenCart's config_affiliate_auto setting and NEVER swallows DB read/write errors.
     *
     * @return array{ok: bool, stage: string, applied: array{coupon: bool, voucher: bool, reward: bool, credit: bool, affiliate: bool}, errors: string[]}
     */
    public static function reconcileOpenCartOrderExtras(array $ctx, array $adapter): array
    {
        $applied = [
            'coupon'    => false,
            'voucher'   => false,
            'reward'    => false,
            'credit'    => false,
            'affiliate' => false,
        ];
        $errors            = [];
        $prefix            = (string)($ctx['db_prefix'] ?? '');
        $orderId           = (int)($ctx['order_id'] ?? 0);
        $fromStatusId      = (int)($ctx['from_status_id'] ?? 0);
        $toStatusId        = (int)($ctx['to_status_id'] ?? 0);
        $affiliateAuto     = !empty($ctx['affiliate_auto']);
        $forceUnconfirm    = !empty($ctx['force_unconfirm']);
        $stockStatusIds    = is_array($ctx['stock_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['stock_status_ids'])))
            : [2, 5];
        $completeStatusIds = is_array($ctx['complete_status_ids'] ?? null)
            ? array_values(array_unique(array_map('intval', $ctx['complete_status_ids'])))
            : [5];

        if ($orderId <= 0 || $toStatusId <= 0 || ($fromStatusId === $toStatusId && !$forceUnconfirm)) {
            return ['ok' => true, 'stage' => 'noop', 'applied' => $applied, 'errors' => []];
        }

        $wasIn          = ($fromStatusId > 0 && in_array($fromStatusId, $stockStatusIds, true));
        $willBeIn       = in_array($toStatusId, $stockStatusIds, true);
        $wasComplete    = ($fromStatusId > 0 && in_array($fromStatusId, $completeStatusIds, true));
        $willBeComplete = in_array($toStatusId, $completeStatusIds, true);

        $shouldConfirm    = !$forceUnconfirm && (($fromStatusId === 0 && $toStatusId > 0 && $willBeIn) || (!$wasIn && $willBeIn));
        $shouldUnconfirm  = ($wasIn && !$willBeIn) || ($forceUnconfirm && !$willBeIn);
        $shouldCreditAff  = $affiliateAuto && !$forceUnconfirm && ((!$wasIn && $willBeIn) || (!$wasComplete && $willBeComplete));
        $shouldReverseAff = ($wasIn && !$willBeIn) || ($forceUnconfirm && !$willBeIn);

        if (!$shouldConfirm && !$shouldUnconfirm && !$shouldCreditAff && !$shouldReverseAff) {
            return ['ok' => true, 'stage' => 'noop', 'applied' => $applied, 'errors' => []];
        }

        $selectFn  = $adapter['select'];
        $executeFn = $adapter['execute'];
        $escapeFn  = $adapter['escape'];
        $escPrefix = $escapeFn($prefix);

        $oRows = $selectFn(
            "SELECT `customer_id`, `affiliate_id`, `commission` FROM `" . $escPrefix . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1"
        );
        if ($oRows === false || !is_array($oRows)) {
            return [
                'ok'      => false,
                'stage'   => 'extras_order_select_failed',
                'applied' => $applied,
                'errors'  => ['order_select_failed'],
            ];
        }
        if (empty($oRows)) {
            return ['ok' => true, 'stage' => 'noop', 'applied' => $applied, 'errors' => []];
        }
        $orderCustId = (int)($oRows[0]['customer_id'] ?? 0);
        $affiliateId = (int)($oRows[0]['affiliate_id'] ?? 0);
        $commission  = (float)($oRows[0]['commission'] ?? 0);

        if ($shouldConfirm || $shouldUnconfirm) {
            $totals = $selectFn(
                "SELECT `code`, `title`, `value` FROM `" . $escPrefix . "order_total` WHERE `order_id` = '" . $orderId . "' ORDER BY `sort_order` ASC"
            );
            if ($totals === false || !is_array($totals)) {
                $errors[] = 'order_total_select_failed';
            } else {
                foreach ($totals as $ot) {
                    $code  = preg_replace('/[^a-z0-9_]/i', '', (string)($ot['code'] ?? ''));
                    $title = (string)($ot['title'] ?? '');
                    $value = (float)($ot['value'] ?? 0);
                    if ($code === 'coupon') {
                        if ($shouldConfirm) {
                            $chk = $selectFn("SELECT `coupon_history_id` FROM `" . $escPrefix . "coupon_history` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'coupon_check_select_failed';
                            } elseif (empty($chk) && preg_match('/\(([^()]+)\)/', $title, $m)) {
                                $cRows = $selectFn(
                                    "SELECT `coupon_id` FROM `" . $escPrefix . "coupon` WHERE `code` = '" . $escapeFn(trim($m[1])) . "' LIMIT 1"
                                );
                                if ($cRows === false || !is_array($cRows)) {
                                    $errors[] = 'coupon_lookup_select_failed';
                                } elseif (!empty($cRows)) {
                                    $couponId = (int)($cRows[0]['coupon_id'] ?? 0);
                                    if ($couponId > 0) {
                                        $ok = (bool)$executeFn(
                                            "INSERT INTO `" . $escPrefix . "coupon_history` SET " .
                                            "`coupon_id` = '" . $couponId . "', " .
                                            "`order_id` = '" . $orderId . "', " .
                                            "`customer_id` = '" . $orderCustId . "', " .
                                            "`amount` = '" . (float)$value . "', " .
                                            "`date_added` = NOW()"
                                        );
                                        if ($ok) {
                                            $applied['coupon'] = true;
                                        } else {
                                            $errors[] = 'coupon_history_write_failed';
                                        }
                                    }
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn("DELETE FROM `" . $escPrefix . "coupon_history` WHERE `order_id` = '" . $orderId . "'");
                            if ($ok) {
                                $applied['coupon'] = true;
                            } else {
                                $errors[] = 'coupon_unconfirm_write_failed';
                            }
                        }
                    } elseif ($code === 'voucher') {
                        if ($shouldConfirm) {
                            $chk = $selectFn("SELECT `voucher_history_id` FROM `" . $escPrefix . "voucher_history` WHERE `order_id` = '" . $orderId . "' LIMIT 1");
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'voucher_check_select_failed';
                            } elseif (empty($chk) && preg_match('/\(([^()]+)\)/', $title, $m)) {
                                $vRows = $selectFn(
                                    "SELECT `voucher_id` FROM `" . $escPrefix . "voucher` WHERE `code` = '" . $escapeFn(trim($m[1])) . "' LIMIT 1"
                                );
                                if ($vRows === false || !is_array($vRows)) {
                                    $errors[] = 'voucher_lookup_select_failed';
                                } elseif (!empty($vRows)) {
                                    $voucherId = (int)($vRows[0]['voucher_id'] ?? 0);
                                    if ($voucherId > 0) {
                                        $ok = (bool)$executeFn(
                                            "INSERT INTO `" . $escPrefix . "voucher_history` SET " .
                                            "`voucher_id` = '" . $voucherId . "', " .
                                            "`order_id` = '" . $orderId . "', " .
                                            "`amount` = '" . (float)$value . "', " .
                                            "`date_added` = NOW()"
                                        );
                                        if ($ok) {
                                            $applied['voucher'] = true;
                                        } else {
                                            $errors[] = 'voucher_history_write_failed';
                                        }
                                    }
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn("DELETE FROM `" . $escPrefix . "voucher_history` WHERE `order_id` = '" . $orderId . "'");
                            if ($ok) {
                                $applied['voucher'] = true;
                            } else {
                                $errors[] = 'voucher_unconfirm_write_failed';
                            }
                        }
                    } elseif ($code === 'reward' && $orderCustId > 0) {
                        if ($shouldConfirm) {
                            $chk = $selectFn("SELECT `customer_reward_id` FROM `" . $escPrefix . "customer_reward` WHERE `order_id` = '" . $orderId . "' AND `points` < 0 LIMIT 1");
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'reward_check_select_failed';
                            } elseif (empty($chk) && preg_match('/\(([0-9]+)\)/', $title, $m)) {
                                $pts = (int)$m[1];
                                if ($pts > 0) {
                                    $ok = (bool)$executeFn(
                                        "INSERT INTO `" . $escPrefix . "customer_reward` SET " .
                                        "`customer_id` = '" . $orderCustId . "', " .
                                        "`order_id` = '" . $orderId . "', " .
                                        "`description` = '" . $escapeFn('Order ID: #' . $orderId) . "', " .
                                        "`points` = '" . (-$pts) . "', " .
                                        "`date_added` = NOW()"
                                    );
                                    if ($ok) {
                                        $applied['reward'] = true;
                                    } else {
                                        $errors[] = 'reward_history_write_failed';
                                    }
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn("DELETE FROM `" . $escPrefix . "customer_reward` WHERE `order_id` = '" . $orderId . "' AND `points` < 0");
                            if ($ok) {
                                $applied['reward'] = true;
                            } else {
                                $errors[] = 'reward_unconfirm_write_failed';
                            }
                        }
                    } elseif ($code === 'credit' && $orderCustId > 0) {
                        if ($shouldConfirm && $value < 0) {
                            $chk = $selectFn(
                                "SELECT `customer_transaction_id` FROM `" . $escPrefix . "customer_transaction` " .
                                "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $orderCustId . "' AND `amount` < 0 LIMIT 1"
                            );
                            if ($chk === false || !is_array($chk)) {
                                $errors[] = 'credit_check_select_failed';
                            } elseif (empty($chk)) {
                                $ok = (bool)$executeFn(
                                    "INSERT INTO `" . $escPrefix . "customer_transaction` SET " .
                                    "`customer_id` = '" . $orderCustId . "', " .
                                    "`order_id` = '" . $orderId . "', " .
                                    "`description` = '" . $escapeFn('Order ID: #' . $orderId) . "', " .
                                    "`amount` = '" . (float)$value . "', " .
                                    "`date_added` = NOW()"
                                );
                                if ($ok) {
                                    $applied['credit'] = true;
                                } else {
                                    $errors[] = 'credit_write_failed';
                                }
                            }
                        } elseif ($shouldUnconfirm) {
                            $ok = (bool)$executeFn(
                                "DELETE FROM `" . $escPrefix . "customer_transaction` " .
                                "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $orderCustId . "' AND `amount` < 0"
                            );
                            if ($ok) {
                                $applied['credit'] = true;
                            } else {
                                $errors[] = 'credit_unconfirm_write_failed';
                            }
                        }
                    }
                }
            }
        }

        if ($affiliateId > 0 && $commission > 0) {
            if ($shouldCreditAff) {
                $affChk = $selectFn(
                    "SELECT `customer_transaction_id` FROM `" . $escPrefix . "customer_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $affiliateId . "' AND `amount` > 0 LIMIT 1"
                );
                if ($affChk === false || !is_array($affChk)) {
                    $errors[] = 'affiliate_check_select_failed';
                } elseif (empty($affChk)) {
                    $ok = (bool)$executeFn(
                        "INSERT INTO `" . $escPrefix . "customer_transaction` SET " .
                        "`customer_id` = '" . $affiliateId . "', " .
                        "`order_id` = '" . $orderId . "', " .
                        "`description` = '" . $escapeFn('Order ID: #' . $orderId) . "', " .
                        "`amount` = '" . (float)$commission . "', " .
                        "`date_added` = NOW()"
                    );
                    if ($ok) {
                        $applied['affiliate'] = true;
                    } else {
                        $errors[] = 'affiliate_credit_write_failed';
                    }
                }
            } elseif ($shouldReverseAff) {
                $ok = (bool)$executeFn(
                    "DELETE FROM `" . $escPrefix . "customer_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $affiliateId . "' AND `amount` > 0"
                );
                if ($ok) {
                    $applied['affiliate'] = true;
                } else {
                    $errors[] = 'affiliate_reverse_write_failed';
                }
            }
        }

        return [
            'ok'      => empty($errors),
            'stage'   => empty($errors) ? 'completed' : ('extras_' . $errors[0]),
            'applied' => $applied,
            'errors'  => $errors,
        ];
    }
}
