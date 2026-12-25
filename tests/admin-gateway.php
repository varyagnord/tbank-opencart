<?php
/** Run with php tests/admin-gateway.php. Uses the OpenCart 3 admin save and AJAX entry points. */
define('DIR_SYSTEM', dirname(__DIR__) . '/upload/system/');
define('HTTP_CATALOG', 'https://store.example/');
define('DB_PREFIX', 'qa_');

class Controller {
    public $config, $db, $document, $language, $load, $model_extension_payment_tbank;
    public $model_localisation_order_status, $model_setting_setting, $model_setting_store, $request, $response, $session, $url, $user;
}
require DIR_SYSTEM . '../admin/controller/extension/payment/tbank.php';

class GatewayRedirect extends RuntimeException {}

class GatewayFixture {
    public $stores;
    public $output;
    public function get($key) { return $this->stores[0][$key] ?? null; }
    public function has($key) { return isset($this->stores[0][$key]); }
    public function getSetting($code, $id) { return $this->stores[$id]; }
    public function editSetting($code, $data, $id) { $this->stores[$id] = $data; }
    public function getOrderStatuses() { return [['order_status_id' => '40', 'name' => 'Отправлен']]; }
    public function getStores() { return [['store_id' => 1]]; }
    public function escape($value) { return $value; }
    public function query($sql) {
        if (!preg_match("/WHERE `store_id` = '(\\d+)' AND `code` = 'payment_tbank'/", $sql, $match)) {
            throw new RuntimeException('Unexpected settings query');
        }
        $rows = [];
        foreach ($this->stores[(int)$match[1]] as $key => $value) {
            $rows[] = ['key' => $key, 'value' => $value, 'serialized' => 0];
        }
        return (object)['rows' => $rows];
    }
    public function hasPermission($permission, $route) { return true; }
    public function language($route) {}
    public function model($route) {}
    public function setTitle($title) {}
    public function ensureEvents() {}
    public function addHeader($header) {}
    public function setOutput($output) { $this->output = json_decode($output, true); }
    public function link($route, $args, $ssl) { return $route; }
    public function redirect($url) { throw new GatewayRedirect($url); }
}

function expectGateway($condition, $case) {
    if (!$condition) {
        throw new RuntimeException($case);
    }
}

function gatewayController($storeZero, $post, $storeId = 0, $child = []) {
    $controller = new ControllerExtensionPaymentTbank();
    $fixture = new GatewayFixture();
    $fixture->stores = [0 => $storeZero, 1 => $child];
    foreach (['config', 'db', 'document', 'language', 'load', 'model_extension_payment_tbank',
              'model_setting_setting', 'model_setting_store', 'model_localisation_order_status', 'response', 'url', 'user'] as $name) {
        $controller->$name = $fixture;
    }
    $controller->session = (object)['data' => ['user_token' => 'fixture']];
    $controller->request = (object)['server' => ['REQUEST_METHOD' => 'POST'], 'get' => ['store_id' => $storeId], 'post' => $post];
    return $controller;
}

$env = 'payment_tbank_environment';
$url = 'payment_tbank_custom_api_url';
$terminal = 'payment_tbank_terminal_key';
$production = [$terminal => '12345DEMO', $env => 'production_tinkoff'];
$dedicated = [$terminal => '12345', $env => 'test'];
$legacyDemo = [$terminal => '12345DEMO', $env => 'test', 'payment_tbank_status' => 1, 'payment_tbank_secret_key' => 'fixture'];
$validate = new ReflectionMethod(ControllerExtensionPaymentTbank::class, 'validate');
if (PHP_VERSION_ID < 80100) {
    $validate->setAccessible(true);
}
$fiscal = ['payment_tbank_fiscal_enabled'=>1, 'payment_tbank_default_vat'=>'vat120',
    'payment_tbank_shipping_vat'=>'vat20', 'payment_tbank_tax_class_map'=>[2=>'vat120'],
    'payment_tbank_payment_method'=>'full_prepayment', 'payment_tbank_fallback_email'=>'legacy@example.org'];
foreach (['default_vat'=>'foo', 'shipping_vat'=>'vat42', 'tax_class_map'=>[2=>'invalid']] as $field=>$value) {
    $controller = gatewayController($production, ['payment_tbank_'.$field=>$value] + $fiscal);
    expectGateway(!$validate->invoke($controller, 0), 'Invalid VAT accepted: '.$field);
}
$controller = gatewayController($production, $fiscal);
try {
    $controller->index();
    throw new RuntimeException('Expected redirect after VAT migration');
} catch (GatewayRedirect $redirect) {}
$saved = $controller->model_setting_setting->stores[0];
expectGateway($saved['payment_tbank_default_vat']==='vat122' && $saved['payment_tbank_shipping_vat']==='vat122'
    && $saved['payment_tbank_tax_class_map'][2]==='vat22' && !isset($saved['payment_tbank_fallback_email']),
    'Unexpected fiscal settings after saving');

foreach ([
    [$production, [$env => 'test'], false],
    [$production, [$env => 'test', 'payment_tbank_status' => '0'], false],
    [$legacyDemo, [$terminal => '12345DEMO', 'payment_tbank_status' => '1'], false],
    [$dedicated, [$terminal => ' 54321demo '], false],
    [$production, [$env => 'custom', $url => 'https://REST-API-TEST.tinkoff.ru:443/v2/'], false],
    [$production, [$env => 'custom', $url => 'https://127.0.0.1/'], false],
    [$production, [$env => 'custom', $url => 'https://securepay.tinkoff.ru/v2/rest-api-test.tinkoff.ru'], false],
    [$production, [$env => 'production_tbank'], false],
    [[$env => 'custom', $url => 'https://securepay.tinkoff.ru/v2/'], [$url => 'https://securepay.tbank.ru/v2/'], false],
    [$dedicated, [$env => 'production_tinkoff'], true],
    [$legacyDemo, [$env => 'production_tinkoff'], true],
    [$production, [], true],
    [$dedicated, [], true],
    [$dedicated, [$terminal => 'DEMO12345'], true],
] as list($saved, $post, $valid)) {
    $controller = gatewayController($saved, $post);
    expectGateway($validate->invoke($controller, 0) === $valid, 'Unexpected save validation result');
    if (!$valid) {
        $controller->request->get['tbank_ajax'] = 'test_connection';
        $controller->index();
        $reply = $controller->response->output;
        expectGateway($reply['ok'] === false && !empty($reply['configuration_error']), 'Connection test must stop at local validation');
        $expectedText = 'securepay.tinkoff.ru';
        expectGateway(strpos($reply['configuration_error'], $expectedText) !== false, 'Missing gateway correction');
    }
}

$controller = gatewayController($legacyDemo, ['payment_tbank_status' => '0']);
$controller->request->get['tbank_ajax'] = 'test_connection';
$controller->index();
expectGateway(!empty($controller->response->output['configuration_error']), 'Disabling must not permit an outbound DEMO/stand test');
unset($controller->request->get['tbank_ajax']);
try {
    $controller->index();
    throw new RuntimeException('Expected redirect after disabling');
} catch (GatewayRedirect $redirect) {}
$disabled = $controller->model_setting_setting->stores[0];
expectGateway($disabled['payment_tbank_status'] === '0' && $disabled[$env] === 'test' && $disabled[$terminal] === '12345DEMO',
    'An existing DEMO/stand store must be able to disable checkout without switching gateways');

// editSetting replaces one store's rows. A partial save keeps existing local choices
// and leaves an inherited gateway unset so it still follows later parent changes.
foreach ([
    [$dedicated, [], 0],
    [$production, $dedicated, 1],
    [$dedicated, ['payment_tbank_status' => 0], 1],
    [[$terminal => '12345', $env => 'custom', $url => 'https://securepay.tbank.ru/v2/'], [], 0],
] as list($base, $child, $id)) {
    $controller = gatewayController($base, [], $id, $child);
    try {
        $controller->index();
        throw new RuntimeException('Expected redirect after save');
    } catch (GatewayRedirect $redirect) {}
    $before = $id ? $child : $base;
    $after = $controller->model_setting_setting->stores[$id];
    foreach ([$env, $url] as $key) {
        expectGateway(($after[$key] ?? null) === ($before[$key] ?? null), 'Partial save changed local gateway selection');
    }
}
// Inline Apply persists the same canonical settings and keeps the password server-side.
$secret = 'fixture&updated';
$controller = gatewayController($production, [
    'apply' => 'inline',
    $terminal => ' 54321DEMO ',
    $env => 'production_tinkoff',
    'payment_tbank_secret_key' => $secret,
    'payment_tbank_checkout_instruction' => '  Подсказка  ',
]);
$controller->index();
$reply = $controller->response->output;
expectGateway($reply['success'] && $reply['has_secret_saved'], 'Inline Apply did not acknowledge save');
expectGateway($reply['settings'][$terminal] === '54321DEMO' && $reply['settings']['payment_tbank_checkout_instruction'] === 'Подсказка', 'Inline Apply did not return normalized fields');
expectGateway(!array_key_exists('payment_tbank_secret_key', $reply['settings']) && strpos(json_encode($reply), $secret) === false, 'Inline Apply echoed the terminal password');
expectGateway($controller->model_setting_setting->stores[0]['payment_tbank_secret_key'] === $secret, 'Inline Apply did not persist the new password');

$controller = gatewayController($production, ['apply' => 'inline', $env => 'test']);
$controller->index();
expectGateway($controller->response->output['success'] === false && !empty($controller->response->output['errors']), 'Invalid inline settings do not report errors');
expectGateway($controller->model_setting_setting->stores[0] === $production, 'Invalid inline settings changed the store');

$controller = gatewayController($production, ['apply' => 'inline'], 9);
$controller->index();
expectGateway($controller->response->output['success'] === false && !empty($controller->response->output['errors']), 'Inline Apply did not report a deleted store');
expectGateway($controller->model_setting_setting->stores[0] === $production, 'Inline Apply changed the default store after a missing store');
foreach ([
    ['payment_tbank_closing_receipt_status_id', ['payment_tbank_fiscal_enabled' => 1, 'payment_tbank_closing_receipt_mode' => 'auto_on_status']],
    ['payment_tbank_auto_confirm_status_id', ['payment_tbank_pay_type' => 'T', 'payment_tbank_auto_confirm_mode' => 'auto_on_status']],
] as list($statusKey, $mode)) {
    foreach (['', 0, 99, '40x', ['40']] as $invalid) {
        $saved = $production + [$statusKey => 40];
        $controller = gatewayController($saved, $mode + [$statusKey => $invalid, 'apply' => 'inline']);
        $controller->index();
        expectGateway($controller->response->output['success'] === false && $controller->model_setting_setting->stores[0] === $saved,
            'Invalid automatic status changed the settings');
    }
    foreach ([[$production, [$statusKey => '40']], [$production + [$statusKey => 40], []]] as list($saved, $submitted)) {
        $controller = gatewayController($saved, $mode + $submitted + ['apply' => 'inline']);
        $controller->index();
        expectGateway($controller->response->output['success'] === true && $controller->model_setting_setting->stores[0][$statusKey] === 40,
            'Explicit or previously saved shipping status was lost');
    }
}
// Invalid forms must keep the submitted choices instead of restoring old settings.
class GatewayRedisplay extends RuntimeException {}
class GatewayInvalidForm extends ControllerExtensionPaymentTbank {
    protected function validate(int $storeId = 0): bool {
        expectGateway(!parent::validate($storeId), 'Missing terminal should prevent saving');
        throw new GatewayRedisplay();
    }
}
$invalid = new GatewayInvalidForm();
foreach (gatewayController($legacyDemo, [$terminal=>'', 'payment_tbank_status'=>'1', 'payment_tbank_enable_sbp_qr'=>'1']) as $key=>$value) {
    $invalid->$key = $value;
}
try {
    $invalid->index();
    throw new RuntimeException('Invalid form reached save');
} catch (GatewayRedisplay $stop) {
    foreach (['enable_card'=>0, 'enable_sbp_qr'=>1, 'enable_tpay'=>0, 'repeat_pay'=>0] as $key=>$expected) {
        expectGateway(($invalid->request->post['payment_tbank_'.$key] ?? null) === $expected, 'Lost checkbox '.$key);
    }
    expectGateway($invalid->model_setting_setting->stores[0] === $legacyDemo, 'Invalid submission persisted');
}
echo "Admin gateway validation, connection diagnostics and partial saves passed.\n";
