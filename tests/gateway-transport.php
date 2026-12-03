<?php
/** Count signed requests and simulate network outcomes without opening a socket. */
if (!defined('CURLOPT_URL')) {
    fwrite(STDERR, "Run this fixture with the PHP cURL extension loaded.\n");
    exit(2);
}
if (!in_array('curl_exec', explode(',', ini_get('disable_functions')), true)) {
    $disabled = 'curl_init,curl_setopt,curl_exec,curl_getinfo,curl_errno,curl_error';
    passthru(escapeshellarg(PHP_BINARY) . ' -d disable_functions=' . $disabled . ' ' . escapeshellarg(__FILE__), $status);
    exit($status);
}
require dirname(__DIR__) . '/upload/system/library/tbank/TbankApi.php';
final class GatewayWire {
    public static $errno, $sent, $code, $reply, $attempts;
    public $context;
    private $remaining = '{"Success":true}';

    public function stream_open($url, $mode, $options, &$opened) {
        $context = stream_context_get_options($this->context);
        checkWire($context['ssl']['verify_peer'] && $context['ssl']['verify_peer_name'], 'stream certificate verification');
        checkWire(!$context['http']['follow_location'], 'stream redirects');
        self::$attempts[] = ['stream', $url, $context['http']['content'] ?? ''];
        return true;
    }
    public function stream_read($length) {
        $part = substr($this->remaining, 0, $length);
        $this->remaining = substr($this->remaining, $length);
        return $part;
    }
    public function stream_eof() { return $this->remaining === ''; }
    public function stream_stat() { return []; }
}
function checkWire($pass, $case) { if (!$pass) throw new RuntimeException($case); }
// Conditional declarations allow the parent process to start with the real extension loaded.
if (!function_exists('curl_exec')) {
    function curl_init() { return new ArrayObject(); }
    function curl_setopt($ch, $key, $value) { $ch[$key] = $value; return true; }
    function curl_errno($ch) { return GatewayWire::$errno; }
    function curl_error($ch) { return GatewayWire::$errno ? 'fixture network error' : ''; }
    function curl_getinfo($ch, $key) {
        if ($key === CURLINFO_REQUEST_SIZE) return GatewayWire::$sent;
        if ($key === CURLINFO_HTTP_CODE) return GatewayWire::$code;
        return [];
    }
    function curl_exec($ch) {
        checkWire($ch[CURLOPT_SSL_VERIFYPEER] && $ch[CURLOPT_SSL_VERIFYHOST] === 2 && !$ch[CURLOPT_FOLLOWLOCATION], 'cURL TLS/redirect policy');
        GatewayWire::$attempts[] = ['curl', $ch[CURLOPT_URL], $ch[CURLOPT_POSTFIELDS] ?? ''];
        return GatewayWire::$errno ? false : GatewayWire::$reply;
    }
}
checkWire(stream_wrapper_unregister('https') && stream_wrapper_register('https', GatewayWire::class), 'fixture wrapper');
$options = ['terminal_key' => 'exampleDEMO', 'secret_key' => 'fixture', 'ssl_mode' => 'system'];
$api = new TbankApi($options + ['environment'=>'production_tbank']);
foreach ([
    ['cancel', 0, 100, 200, '{"Success":true}', 1, true],
    ['cancel', 0, 100, 200, '{"Success":false,"ErrorCode":"123"}', 1, false],
    ['cancel', 0, 100, 403, '<html/>', 1, false],
    ['cancel', 0, 100, 503, '<html/>', 1, false],
    ['cancel', 0, 100, 502, '{"Success":true}', 1, false],
    ['cancel', 0, 100, 302, '{"Success":true}', 1, false],
    ['cancel', 0, 100, 403, '{"Success":true}', 1, false],
    ['cancel', 6, 0, 0, '', 2, true],
    ['cancel', 7, 0, 0, '', 2, true],
    ['cancel', 7, 100, 0, '', 1, false],
    ['cancel', 28, 0, 0, '', 1, false],
    ['cancel', 56, 100, 0, '', 1, false],
    ['cancel', 60, 0, 0, '', 1, false],
    ['getState', 28, 100, 0, '', 2, true],
    ['getQr', 28, 100, 0, '', 1, false],
    ['init', 52, 100, 0, '', 1, false],
    ['confirm', 56, 100, 0, '', 1, false],
    ['charge', 28, 100, 0, '', 1, false],
    ['sendClosingReceipt', 56, 100, 0, '', 1, false],
] as list($method, GatewayWire::$errno, GatewayWire::$sent, GatewayWire::$code, GatewayWire::$reply, $count, $success)) {
    GatewayWire::$attempts = [];
    $args = $method === 'init' ? [['OrderId'=>'fixture']] : ['123'];
    if ($method === 'charge') $args[] = '456';
    if ($method === 'sendClosingReceipt') $args[] = ['Items'=>[]];
    $res = $api->$method(...$args);
    checkWire(count(GatewayWire::$attempts) === $count && !empty($res['Success']) === $success, $method . ' errno ' . GatewayWire::$errno);
    $first = GatewayWire::$attempts[0];
    checkWire(parse_url($first[1], PHP_URL_HOST) === 'securepay.tinkoff.ru', 'standard host');
    checkWire(isset(json_decode($first[2], true)['Token']), 'signed body');
    if ($count === 2) checkWire(GatewayWire::$attempts[1] === ['stream', $first[1], $first[2]], 'same signed request and host');
}
foreach ([['environment'=>'test'], ['environment'=>'custom','custom_api_url'=>'https://127.0.0.1/'], ['environment'=>'invalid']] as $legacy) {
    GatewayWire::$attempts = [];
    $response = (new TbankApi($options + $legacy))->getState('123');
    checkWire($response['ErrorCode'] === 'GATEWAY_CONFIGURATION' && !GatewayWire::$attempts, 'invalid configuration sent traffic');
}
echo "Transport selection, write replay boundaries, TLS and host isolation passed.\n";
