<?php
use OpenCarter\Acquiring\Core as C;
use OpenCarter\Tbank\Provider as T;
$upload = getenv('TBANK_TEST_UPLOAD') ?: dirname(__DIR__) . '/upload';
define('VERSION', getenv('TBANK_TEST_OC_VERSION') ?: '3.0.3.8');
define('DIR_SYSTEM', $upload . '/system/');
$lib = DIR_SYSTEM . 'library/tbank/';
require_once $lib . 'TbankApi.php';
require_once $lib . 'TbankReceiptBuilder.php';
use OpenCarter\Tbank\Provider\Settings;
use OpenCarter\Tbank\Provider\ReceiptContacts;

function receiptRule($valid, $message) {
    if (!$valid) throw new RuntimeException($message);
}
function rejectReceipt($operation) {
    try { $operation(); } catch (RuntimeException $error) { return; }
    throw new RuntimeException('Invalid receipt accepted');
}
$config = ['payment_method'=>'full_prepayment', 'default_vat'=>'vat120', 'shipping_vat'=>'vat20',
    'tax_class_map'=>[2=>'vat120', 3=>'vat0', 4=>'none'], 'email_company'=>'merchant@example.org',
    'fallback_email'=>'wrong@example.org', 'normalize_phone_e164'=>true];
$builder = new TbankReceiptBuilder($config);
$products = [['order_product_id'=>1, 'product_id'=>23, 'name'=>'QA', 'quantity'=>1, 'price'=>100, 'total'=>100]];
$order = ['order_id'=>1,'email'=>'invalid','telephone'=>'8 (999) 123-45-67'];
$receipt = $builder->build($order, $products, [], 10000);
receiptRule(!isset($receipt['Email']) && $receipt['Phone']==='+79991234567'
    && $receipt['EmailCompany']===$config['email_company'], 'Wrong delivery contact');
receiptRule($receipt['Items'][0]['Tax']==='vat122', 'Legacy sale rate');
$missing = ['order_id'=>1, 'email'=>str_repeat('a',55).'@example.org', 'telephone'=>'+7123'];
rejectReceipt(function() use ($builder,$products,$missing) { $builder->build($missing,$products,[],10000); });
rejectReceipt(function() use ($builder,$receipt,$missing) { $builder->buildClosingFromSource($receipt,$missing,10000); });
$buyer = ReceiptContacts::fields(['telephone'=>'bad','email'=>'client@example.org'], $config);
receiptRule(!isset($buyer['Phone']) && $buyer['Email']==='client@example.org','Invalid phone retained');
rejectReceipt(function() use ($order) { ReceiptContacts::fields($order, ['normalize_phone_e164'=>false]); });
receiptRule(ReceiptContacts::fields(['telephone'=>'+442079460000'],[])===['Phone'=>'+442079460000'], 'International phone');
$rates = Settings::currentRates($config, '');
receiptRule(Settings::validRates($rates,'') && $rates['default_vat']==='vat122' && $rates['shipping_vat']==='vat122'
    && $rates['tax_class_map']===[2=>'vat22',3=>'vat0',4=>'none'], 'Wrong tax class migration');
foreach (['default_vat'=>'foo','tax_class_map'=>[2=>[]], 'shipping_vat'=>'vat42', 'payment_method'=>[]] as $key=>$value) {
    receiptRule(!Settings::validRates([$key=>$value],''), 'Invalid setting accepted '.$key);
}
$receipt['Items'][0]['Tax'] = 'vat120';
$basket = $builder->prepareOrderBreakdown($products, [], 10000);
$refund = $builder->buildCapturedReceipt($order,$basket,$basket,$receipt);
$delivery = $builder->buildClosingFromSource($receipt,$order,10000,'2026-01-01');
receiptRule($refund['Items'][0]['Tax']==='vat120' && $delivery['Items'][0]['Tax']==='vat22', 'Refund or closing rate');
foreach ([['codes'=>['fixture1'],'numerator'=>1,'denominator'=>2], ['codes'=>['fixture1','fixture2']]] as $mark) {
    rejectReceipt(function() use ($builder,$order,$basket,$receipt,$mark) {
        $builder->buildCapturedReceipt($order,$basket,$basket,$receipt,[1=>$mark],true);
    });
}
receiptRule(!TbankMarkQuantity::matches(2,['codes'=>['fixture1']])
    && !TbankMarkQuantity::matches(0.25,['codes'=>['fixture1'],'numerator'=>1,'denominator'=>2])
    && TbankMarkQuantity::matches(0.25,['codes'=>['fixture1'],'numerator'=>1,'denominator'=>4]),'Fraction mismatch');
echo "Receipt contacts, rates, historic refunds and marked units passed.\n";
