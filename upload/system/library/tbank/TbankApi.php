<?php
require_once __DIR__ . '/Application/BankTrust.php';
require_once __DIR__ . '/Provider/TbankTransport.php';
require_once __DIR__ . '/Provider/TbankDiagnostics.php';
require_once __DIR__ . '/Provider/Bank.php';
require_once __DIR__ . '/Provider/TbankSettlement.php';
require_once __DIR__ . '/Core/QueuePolicy.php';
require_once __DIR__ . '/Platform/TbankOrderSync.php';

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
    use TbankTransport, TbankDiagnostics;

    public const MODULE_VERSION = '4.2.1';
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

        return $bestPath !== null ? $bestPath : \OpenCarter\Acquiring\Core\BankTrust::bundle(
            defined('DIR_STORAGE') ? DIR_STORAGE.'tbank_certs' : null
        );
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

        if ($source==='auto_gu_st') {
            $verified = \OpenCarter\Acquiring\Core\BankTrust::validate(implode("\n",$validPems));
            if (!$verified || $verified[1]<=time()) {
                return ['success'=>false,'error'=>'Не удалось подтвердить цепочку НУЦ. Сохранены прежние сертификаты.',
                    'info'=>self::inspectMincifryBundle(true)];
            }
        }
        if (empty($validPems)) {
            $err = 'Загруженный файл не содержит валидных X.509 сертификатов (PEM / CRT / CER).';
            self::writeCertStatusMeta(['last_error' => $err, 'source' => $source]);
            self::logCertEvent('ERROR', 'TLS_CERT_VALIDATION', ['error' => $err, 'source' => $source], $logCallback);
            return ['success' => false, 'error' => $err, 'info' => self::inspectMincifryBundle(true)];
        }

        // A forced automatic repair may rewrite a damaged copy but must never lower its expiry.
        if ($source === 'auto_gu_st' && $candidateMinValid !== null) {
            $existingInfo = self::inspectMincifryBundle(false);
            $existingCertCount = is_array($existingInfo['mincifry_certs'] ?? null) ? count($existingInfo['mincifry_certs']) : 0;
            if ($existingInfo['valid'] && $existingCertCount >= 2 && ((int)$existingInfo['valid_to_ts'] > $candidateMinValid || (!$force && (int)$existingInfo['valid_to_ts'] === $candidateMinValid))) {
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

    public const HOLD_SCHEMA_MESSAGE = TbankSettlement::HOLD_SCHEMA_MESSAGE;
    public const RESOLVED_CHARGE_STATUSES = TbankSettlement::RESOLVED_CHARGE_STATUSES;
    public static function hasHoldAccounting(array $tx): bool
    {
        return TbankSettlement::hasHoldAccounting($tx);
    }

    public static function cancellationColumn(string $status): string
    {
        return TbankSettlement::cancellationColumn($status);
    }

    public static function cancelledAmount(array $tx, string $status): int
    {
        return TbankSettlement::cancelledAmount($tx, $status);
    }

    public static function unknownRefundBase(array $tx, string $status): bool
    {
        return TbankSettlement::unknownRefundBase($tx, $status);
    }

    public static function validateTransactionAmount(array $tx, string $status, ?int $bankAmount): array
    {
        return TbankSettlement::validateTransactionAmount($tx, $status, $bankAmount);
    }

    public static function captureAccounting(array $tx, int $captured, bool $localReceipt = false): array
    {
        return TbankSettlement::captureAccounting($tx, $captured, $localReceipt);
    }

    public static function migrateHoldAccounting(callable $query, string $escapedPrefix, array $columns): void
    {
        TbankSettlement::migrateHoldAccounting($query, $escapedPrefix, $columns);
    }

    public static function isSavedCardChargePending(array $tx): bool
    {
        return TbankSettlement::isSavedCardChargePending($tx);
    }

    public static function isStatusRegression(string $currentStatus, string $incomingStatus): bool
    {
        return TbankSettlement::isStatusRegression($currentStatus, $incomingStatus);
    }

    public static function reconcileRefundState(
        string $reportedStatus,
        int $effectiveBaseKop,
        int $prevRefundedKop,
        ?int $bankNewAmountKop = null,
        ?int $bankOpAmountKop = null,
        ?array $getStateRes = null
    ): array {
        return TbankSettlement::reconcileRefundState($reportedStatus, $effectiveBaseKop, $prevRefundedKop, $bankNewAmountKop, $bankOpAmountKop, $getStateRes);
    }

    public static function getOrderStatusSettingKey(string $bankStatus): string
    {
        return TbankSettlement::getOrderStatusSettingKey($bankStatus);
    }

    public static function resolveOrderStatusIdForBankStatus(string $bankStatus, array $settingsMap): int
    {
        return TbankSettlement::resolveOrderStatusIdForBankStatus($bankStatus, $settingsMap);
    }

    public static function extractGatewayAmountKop(array $payload): ?int
    {
        return TbankSettlement::extractGatewayAmountKop($payload);
    }

    public static function validateConfirmedGatewayAmount(
        string $bankStatus,
        ?int $bankAmountKop,
        int $expectedAmountKop,
        string $payType
    ): array {
        return TbankSettlement::validateConfirmedGatewayAmount($bankStatus, $bankAmountKop, $expectedAmountKop, $payType);
    }

    public static function computeReconcileBackoffSeconds(int $attempts): int
    {
        return \OpenCarter\Acquiring\Core\QueuePolicy::computeReconcileBackoffSeconds($attempts);
    }

    public static function computeQueueBucketQuotas(int $totalLimit): array
    {
        return \OpenCarter\Acquiring\Core\QueuePolicy::computeQueueBucketQuotas($totalLimit);
    }

    public static function buildNativeTransitionSnapshot(array $ctx, array $adapter): array
    {
        return TbankOrderSync::buildNativeTransitionSnapshot($ctx, $adapter);
    }

    public static function ensureStockMoveTable(string $prefix, callable $executeFn, callable $escapeFn): bool
    {
        return TbankOrderSync::ensureStockMoveTable($prefix, $executeFn, $escapeFn);
    }

    public static function executeOrderSyncPlan(array $ctx, array $adapter): array
    {
        return TbankOrderSync::executeOrderSyncPlan($ctx, $adapter);
    }

    public static function confirmReconciledStockPlan(array $ctx, array $confirmedMoves, array $adapter): array
    {
        return TbankOrderSync::confirmReconciledStockPlan($ctx, $confirmedMoves, $adapter);
    }

    public static function reconcileOpenCartOrderExtras(array $ctx, array $adapter): array
    {
        return TbankOrderSync::reconcileOpenCartOrderExtras($ctx, $adapter);
    }

}
