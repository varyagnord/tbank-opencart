<?php
/** Regression scenarios for checkout validation before contacting the payment gateway. */
if (function_exists('curl_init')) {
    passthru(escapeshellarg(PHP_BINARY) . ' -d disable_functions=curl_init ' . escapeshellarg($_SERVER['SCRIPT_FILENAME']), $status);
    exit($status);
}
define('VERSION', '3.0.3.8');
define('DIR_SYSTEM', dirname(__DIR__) . '/upload/system/');
define('DB_PREFIX', 'qa_');
define('TBANK_MARKING_KEY', 'checkout-fixture-key');

class Controller
{
    public $model_checkout_order, $model_extension_payment_tbank, $config, $currency, $db, $url, $load;
}

require DIR_SYSTEM . '../catalog/controller/extension/payment/tbank.php';
require DIR_SYSTEM . 'library/tbank/TbankMarkingCredentials.php';

final class CheckoutFixture
{
    public $buyerEmail = 'buyer@example.invalid';
    public $values = [
        'config_store_id' => 0, 'config_currency' => 'USD', 'config_name' => 'QA',
        'config_email' => 'merchant@example.invalid', 'payment_tbank_fiscal_enabled' => true,
        'payment_tbank_terminal_key' => 'FIXTUREDEMO', 'payment_tbank_secret_key' => 'fixture',
        'payment_tbank_ssl_mode' => 'system', 'payment_tbank_enable_sbp_qr' => true,
        'payment_tbank_fee_mode' => 'surcharge_percent', 'payment_tbank_fee_percent' => 5,
        'payment_tbank_sbp_discount_percent' => 10, 'payment_tbank_send_basket_items' => true,
        'payment_tbank_closing_receipt_mode' => 'manual', 'payment_tbank_marking_enabled' => true,
    ];
    public $unitPrice = 100, $quantity = 1, $delivery = 0, $ordinary = false, $deleted = false, $lastLog, $rubRate = 0.0;
    public $transaction, $pending;
    private $affected = 0;
    public $profile = [
        'mode' => 'scan', 'provider' => 'atol', 'login' => 'merchant', 'cipher' => 'fixture', 'group' => 'store',
        'marked' => [1], 'default_plain' => true,
    ];

    public function get($key) { return $this->values[$key] ?? null; }
    public function has($key) { return $key === 'RUB' ? $this->rubRate > 0 : ($key === 'USD' || isset($this->values[$key])); }
    public function getValue($code) { return $code === 'RUB' ? $this->rubRate : 1.0; }
    public function convert($amount, $from, $to) { return $amount * $this->getValue($to) / $this->getValue($from); }
    public function getOrder($id) {
        return ['order_id' => $id, 'store_id' => 0, 'order_status_id' => 1,
            'total' => $this->quantity * $this->unitPrice + $this->delivery + ($this->ordinary ? 20 : 0), 'email' => $this->buyerEmail];
    }
    public function getOrderProducts($id) {
        $items = [['order_product_id' => 1, 'product_id' => 1, 'name' => 'Marked', 'quantity' => $this->quantity,
            'price' => $this->unitPrice, 'total' => $this->quantity * $this->unitPrice]];
        if ($this->ordinary) {
            $items[] = ['order_product_id' => 2, 'product_id' => 2, 'name' => 'Other', 'quantity' => 1, 'price' => 20, 'total' => 20];
        }
        return $items;
    }
    public function getOrderTotals($id) {
        return $this->delivery > 0 ? [['code' => 'shipping', 'title' => 'Delivery', 'value' => $this->delivery]] : [];
    }
    public function getOrderVouchers($id) { return []; }
    public function countTransactionsByOrderId($id) { return 0; }
    public function ensureClosingReceiptColumn() { return true; }
    public function getOpenCheckoutAttempts($id) { return []; }
    public function createTransaction($data) { $this->transaction = $data; }
    public function getTransactionByPaymentId($id) { return $this->transaction; }
    public function countAffected() { return $this->affected; }
    public function addLog($level, $method, $context) { $this->lastLog = [$method, $context]; }
    public function model($route) {}
    public function link($route, $args, $secure) { return 'https://shop.invalid/?route=' . urlencode($route) . '&' . $args; }
    public function escape($value) { return addslashes($value); }
    public function query($sql) {
        if (strpos($sql, 'qa_acquiring_owner') !== false) return (object)['row'=>['store_id'=>0,'provider'=>'tbank'],'num_rows'=>1];
        if (strpos($sql, 'qa_tbank_init') !== false) {
            if (strpos($sql, 'INSERT') === 0) {
                $this->affected = $this->pending ? 0 : 1;
                $this->pending = true;
            } elseif (strpos($sql, 'DELETE') === 0) {
                $this->pending = false;
            }
            return (object)['row' => [], 'rows' => [], 'num_rows' => 0];
        }
        if (strpos($sql, 'qa_setting') !== false) {
            return (object)['row' => ['value' => json_encode($this->profile)]];
        }
        if (strpos($sql, 'qa_product') !== false) {
            return (object)['rows' => [['product_id' => 1], ['product_id' => 2]]];
        }
        if (strpos($sql, 'qa_attribute') !== false && $this->deleted) {
            return (object)['row' => [], 'num_rows' => 0];
        }
        throw new LogicException('Unexpected fixture query: ' . $sql);
    }
}

final class CheckoutGatewayFixture
{
    public static $writes = [], $fixture, $responseBody;
    public $context;
    private $offset = 0;
    private $response;

    public function stream_open($url, $mode, $options, &$openedPath) {
        verifyCheckout(basename($url) === 'Init', 'Unexpected checkout endpoint');
        $request = stream_context_get_options($this->context)['http'];
        verifyCheckout(!empty(self::$fixture->pending), 'Bank request preceded the durable reservation');
        self::$writes[] = json_decode($request['content'], true);
        $this->response = self::$responseBody ?? '{"Success":true,"ErrorCode":"0","PaymentId":"42","Status":"NEW","PaymentURL":"https://pay.example.invalid/42"}';
        return true;
    }
    public function stream_stat() { return []; }
    public function stream_eof() { return $this->offset >= strlen($this->response); }
    public function stream_read($count) {
        $chunk = substr($this->response, $this->offset, $count);
        $this->offset += strlen($chunk);
        return $chunk;
    }
}

function verifyCheckout($condition, $case)
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
}

$c = new ControllerExtensionPaymentTbank();
$f = new CheckoutFixture();
foreach (['config','currency','db','load','url','model_checkout_order','model_extension_payment_tbank'] as $name) {
    $c->$name = $f;
}
$price = new ReflectionMethod($c, 'calculatePayableDetails');
$price->setAccessible(true);
$init = new ReflectionMethod($c, 'initOrderPayment');
$init->setAccessible(true);
$result = $init->invoke($c, 1, 'card');
verifyCheckout(!$result['success'] && $f->lastLog[0] === 'CHECKOUT_BANK_RATE_MISSING', 'Missing RUB must stop checkout');

$f->rubRate = 88.4;
$f->values['payment_tbank_bank_currency'] = 'store';
$card = $price->invoke($c, $f->getOrder(1), 'card');
$sbp = $price->invoke($c, $f->getOrder(1), 'sbp_qr');
$tpay = $price->invoke($c, $f->getOrder(1), 'tpay');
verifyCheckout($card === $sbp && $card === $tpay && $card['final_kop'] === 884000 && $card['fee_kop'] === 0, 'Incorrect rate or payment channel changes price');
$f->values['config_currency'] = 'RUB';
$f->profile['cipher'] = TbankMarkingCredentials::seal('not-a-production-password', 0);
$f->profile['attribute'] = 42;
$f->deleted = true;
$result = $init->invoke($c, 1, 'card');
verifyCheckout(!$result['success'] && $f->lastLog[0] === 'CHECKOUT_MARKING_NOT_READY'
    && strpos($f->lastLog[1]['reason'], 'атрибут удалён') !== false, 'Deleted attribute must return a checkout error with merchant diagnostics');
unset($f->profile['attribute']);

foreach ([['quantity' => 101], ['quantity' => 100, 'delivery' => 30],
    ['quantity' => 99, 'delivery' => 30, 'ordinary' => true]] as $case) {
    $f->quantity = $case['quantity'];
    $f->delivery = $case['delivery'] ?? 0;
    $f->ordinary = !empty($case['ordinary']);
    $result = $init->invoke($c, 1, 'card');
    verifyCheckout(!$result['success'] && strpos($result['error'], 'разделите покупку') !== false,
        'An over-limit basket reached the payment gateway: ' . json_encode($case));
}

$builder = new TbankReceiptBuilder(['ffd_version' => '1.2', 'payment_method' => 'full_prepayment']);
foreach ([[99, 30, 100], [100, 0, 100], [0.5, 0, 1], [0.25, 0, 1]] as $case) {
    list($f->quantity, $f->delivery, $count) = $case;
    $f->ordinary = false;
    $order = $f->getOrder(1);
    $lines = $f->getOrderProducts(1);
    $totals = $f->getOrderTotals(1);
    $amount = (int)round($order['total'] * 100);
    $source = $builder->build($order, $lines, $totals, $amount);
    $basket = $builder->prepareOrderBreakdown($lines, $totals, $amount);
    verifyCheckout($builder->previewClosingRows($order, $basket, $source, [1 => 'required']) === $count, 'Wrong closing row count');
    if ($f->quantity === 0.5) {
        $receipt = $builder->buildCapturedReceipt($order, $basket, $basket, $source,
            [1 => ['codes' => ['fixture123'], 'numerator' => 1, 'denominator' => 2]], true);
        $line = $receipt['Items'][0];
        verifyCheckout($line['MeasurementUnit'] === '0' && (float)$line['Quantity'] === 0.5
            && $line['MarkQuantity'] === ['Numerator' => 1, 'Denominator' => 2], 'Incorrect fractional marking fields');
    }
}

verifyCheckout(stream_wrapper_unregister('https') && stream_wrapper_register('https', CheckoutGatewayFixture::class), 'Could not isolate bank traffic');
try {
    CheckoutGatewayFixture::$fixture = $f;
    $f->quantity = 99;
    $f->delivery = 30;
    $f->buyerEmail = '';
    $missing = $init->invoke($c, 1, 'card');
    verifyCheckout(!$missing['success'] && !CheckoutGatewayFixture::$writes && !$f->pending, 'Invalid receipt started a bank payment');
    $f->buyerEmail = 'buyer@example.invalid';
    $reply = $init->invoke($c, 1, 'card');
    $sent = CheckoutGatewayFixture::$writes[0] ?? [];
    verifyCheckout(!$f->pending, 'A saved payment must release the Init journal');
    $pricing = json_decode($f->transaction['pricing_json'] ?? '', true);
    verifyCheckout(($sent['Recurrent'] ?? '') === 'N' && ($sent['DATA']['OperationInitiatorType'] ?? '') === '0'
        && $reply['success'] && count($sent['Receipt']['Items'] ?? []) === 2
        && $f->transaction['terminal_key'] === 'FIXTUREDEMO' && (int)($pricing['rate'] ?? 0) === 1
        && $pricing['amount'] === 993000 && $pricing['currency'] === 'RUB', 'A valid payment did not use the active terminal and a frozen price');

    $init->invoke($c, 1, 'card', ['save_card' => true, 'customer_key' => '0-42']);
    $saving = end(CheckoutGatewayFixture::$writes);
    verifyCheckout(($saving['Recurrent'] ?? '') === 'Y' && ($saving['DATA']['OperationInitiatorType'] ?? '') === '1', 'Wrong first CIT');
    $init->invoke($c, 1, 'card', ['saved_charge' => true, 'customer_key' => '0-42']);
    $saved = end(CheckoutGatewayFixture::$writes);
    verifyCheckout(($saved['Recurrent'] ?? '') === 'N' && ($saved['DATA']['OperationInitiatorType'] ?? '') === '2', 'Wrong recurring CIT');

    $f->quantity = 1;
    $f->delivery = 0;
    $f->unitPrice = 9;
    $calls = count(CheckoutGatewayFixture::$writes);
    $belowMinimum = $init->invoke($c, 1, 'sbp_qr');
    verifyCheckout(!$belowMinimum['success'] && strpos($belowMinimum['error'], '10 ₽') !== false
        && count(CheckoutGatewayFixture::$writes) === $calls, 'A low-amount SBP request reached the bank');
    $f->values['payment_tbank_enable_card'] = 0;
    $f->values['payment_tbank_enable_sbp_qr'] = 0;
    $f->values['payment_tbank_enable_tpay'] = 0;
    $disabled = $init->invoke($c, 1, 'card');
    verifyCheckout(!$disabled['success'] && count(CheckoutGatewayFixture::$writes) === $calls, 'All disabled channels enabled a fallback card');
    $f->values['payment_tbank_enable_card'] = 1;
    CheckoutGatewayFixture::$responseBody = '{"Success":true';
    $unknown = $init->invoke($c, 1, 'card');
    $second = $init->invoke($c, 1, 'card');
    verifyCheckout(!empty($unknown['pending']) && !empty($second['pending']) && $f->pending
        && count(CheckoutGatewayFixture::$writes) === $calls + 1, 'Ambiguous Init did not reserve the order');
} finally {
    stream_wrapper_restore('https');
}

echo "Currency, price parity, catalog diagnostics, receipt limits and fractional marking passed.\n";
