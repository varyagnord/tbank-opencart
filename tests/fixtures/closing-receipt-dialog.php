<?php
// Render the same two Twig entry points the shop uses, with a fictional payment.
if (PHP_SAPI !== 'cli') exit(1);
require getenv('TWIG_AUTOLOAD');
$upload = dirname(__DIR__, 2) . '/upload/';
require dirname(__DIR__,2).'/scripts/compose-admin.php';
$views = [];
foreach (['tbank.twig','tbank_order_tab.twig'] as $name) {
    $views[$name] = composeAdminTemplate(file_get_contents($upload.'admin/view/template/extension/payment/'.$name),'tbank','Tbank');
}
$engine = new Twig\Environment(new Twig\Loader\ArrayLoader($views), ['autoescape' => false]);
$order = $argv[1] === 'order';
echo '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/bootstrap.css"><script src="/jquery.js"></script><script src="/bootstrap.js"></script>';
$settings = [];
if ($argv[1] === 'settings') {
    require_once $upload . 'system/library/tbank/TbankMarkingProviders.php';
    $settings = [
        'payment_tbank_fiscal_enabled'=>true, 'payment_tbank_ffd_version'=>'1.2',
        'payment_tbank_send_basket_items'=>true, 'payment_tbank_marking_enabled'=>true,
        'mark_issues'=>['Проверьте реквизиты кассы.'],
        'mark_cfg'=>['provider'=>'atol','mode'=>'scan','attribute'=>0],
        'mark_columns'=>['erp_marked'], 'mark_attributes'=>[['attribute_id'=>2,'name'=>'Маркировка']],
        'mark_categories'=>[['category_id'=>3,'name'=>'Обувь']], 'mark_search_url'=>'/product-search',
        'mark_registration_name'=>($argv[2] ?? '') === 'verified' ? 'АТОЛ Онлайн' : '',
    ];
    foreach (TbankMarkingProviders::NAMES as $id=>$name) {
        $settings['mark_providers'][] = ['id'=>$id,'name'=>$name,'supported'=>isset(TbankMarkingProviders::ADAPTERS[$id])];
    }
}
$receiptIcons = [];
if ($order && ($argv[2] ?? '') === 'documents') {
    echo '<h1>Заказ №1</h1><h2>Т-Банк</h2>';
    require_once $upload . 'system/library/tbank/TbankFiscalDocuments.php';
    foreach (['23'=>'prepayment', '24'=>'closing', '25'=>''] as $fd=>$kind) {
        $doc = ['fn'=>'0000000000000001', 'fd'=>(string)$fd, 'fp'=>'0017', 'kind'=>$kind, 'amount'=>'73000',
            'date'=>'2026-03-15T12:15:00+03:00', 'operation'=>'sell', 'ofd'=>'ОФД'];
        if ($kind !== '') $doc['url'] = 'https://receipts.ru/fixture' . $fd;
        $view = TbankFiscalDocuments::view($doc);
        $receiptIcons[] = ['id'=>$doc['fn'] . '-' . $fd, 'title'=>$view['title'], 'json'=>json_encode($view)];
    }
}
require_once $upload . 'system/library/tbank/Provider/Bank.php';
$settings += [ 'payment_tbank_title'=>'', 'payment_tbank_sort_order'=>'', 'payment_tbank_status'=>0,
    'payment_tbank_enable_card'=>0, 'payment_tbank_enable_tpay'=>0, 'payment_tbank_enable_sbp_qr'=>0,
    'payment_tbank_repeat_pay'=>0 ];
if (($argv[2] ?? '') === 'legacy-vat') {
    $settings += ['payment_tbank_default_vat'=>'vat120', 'payment_tbank_shipping_vat'=>'vat20',
        'payment_tbank_payment_method'=>'full_prepayment', 'payment_tbank_vat_mode'=>'by_tax_class',
        'payment_tbank_tax_class_map'=>[2=>'vat20'], 'tax_classes'=>[['tax_class_id'=>2,'title'=>'Test']]];
    $settings = \OpenCarter\Tbank\Provider\Settings::currentRates($settings, 'payment_tbank_');
}
$settings += \OpenCarter\Tbank\Provider\Bank::form('payment_tbank_', $settings);
if (($argv[2] ?? '') === 'release-only') {
    $settings['transactions'] = [['order_id'=>1, 'payment_id'=>'77', 'status'=>'AUTHORIZED', 'pay_type'=>'T',
        'amount'=>1000, 'remaining_kop'=>1000, 'can_release'=>true, 'can_capture'=>false, 'can_refund'=>false]];
}
echo $engine->render($order ? 'tbank_order_tab.twig' : 'tbank.twig', $settings + [
    'admin_help_js' => file_get_contents($upload . 'system/library/tbank/admin-help.js'),
    'payment_state_css' => file_get_contents($upload . 'system/library/tbank/payment-state.css'),
    'admin_help_css' => file_get_contents($upload . 'system/library/tbank/admin-help.css'),
    'marking_help_json' => file_get_contents($upload . 'system/library/tbank/marking-help.json'),
    'tbank_view_version' => 2,
    'order_id' => 1, 'order_status_id' => 2, 'is_order_paid' => true,
    'transactions' => [['order_id' => 1, 'payment_id' => '42', 'status' => 'CONFIRMED', 'can_refund' => true, 'needs_closing' => true,
        'receipt_icons'=>$receiptIcons, 'amount' => 104000, 'confirmed_amount' => 104000, 'remaining_kop' => 104000]],
    'receipt_documents_js'=>file_get_contents($upload . 'system/library/tbank/receipt-documents.js'),
    'can_manage_documents'=>true, 'receipt_email'=>'buyer@example.invalid', 'url_receipt_document'=>'/document',
    'url_tx_items' => '/items', 'url_tx_action' => '/action', 'url_order_panel' => '/panel', 'url_tx_list' => '/list',
    'mark_check_js' => file_get_contents($upload . 'system/library/tbank/marking-check.js'),
    'closing_receipt_result_js' => file_get_contents($upload . 'system/library/tbank/closing-receipt-result.js'),
]);
