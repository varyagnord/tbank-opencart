<?php
// Render the same two Twig entry points the shop uses, with a fictional payment.
if (PHP_SAPI !== 'cli') exit(1);
require getenv('TWIG_AUTOLOAD');
$upload = dirname(__DIR__, 2) . '/upload/';
$engine = new Twig\Environment(new Twig\Loader\FilesystemLoader($upload . 'admin/view/template/extension/payment'), ['autoescape' => false]);
$order = $argv[1] === 'order';
echo '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/bootstrap.css"><script src="/jquery.js"></script><script src="/bootstrap.js"></script>';
$settings = [];
if ($argv[1] === 'settings') {
    require_once $upload . 'system/library/tbank/TbankMarkingProviders.php';
    $settings = [
        'payment_tbank_fiscal_enabled'=>true, 'payment_tbank_ffd_version'=>'1.2',
        'payment_tbank_send_basket_items'=>true, 'payment_tbank_marking_enabled'=>true,
        'mark_cfg'=>['provider'=>'atol','mode'=>'scan','attribute'=>0],
        'mark_columns'=>['erp_marked'], 'mark_attributes'=>[['attribute_id'=>2,'name'=>'Маркировка']],
        'mark_categories'=>[['category_id'=>3,'name'=>'Обувь']], 'mark_search_url'=>'/product-search',
        'mark_registration_name'=>($argv[2] ?? '') === 'verified' ? 'АТОЛ Онлайн' : '',
    ];
    foreach (TbankMarkingProviders::NAMES as $id=>$name) {
        $settings['mark_providers'][] = ['id'=>$id,'name'=>$name,'supported'=>isset(TbankMarkingProviders::ADAPTERS[$id])];
    }
}
echo $engine->render($order ? 'tbank_order_tab.twig' : 'tbank.twig', $settings + [
    'admin_help_js' => file_get_contents($upload . 'system/library/tbank/admin-help.js'),
    'admin_help_css' => file_get_contents($upload . 'system/library/tbank/admin-help.css'),
    'marking_help_json' => file_get_contents($upload . 'system/library/tbank/marking-help.json'),
    'order_id' => 1, 'order_status_id' => 2, 'is_order_paid' => true,
    'transactions' => [['order_id' => 1, 'payment_id' => '42', 'status' => 'CONFIRMED', 'needs_closing' => true,
        'amount' => 104000, 'confirmed_amount' => 104000, 'remaining_kop' => 104000]],
    'url_tx_items' => '/items', 'url_tx_action' => '/action', 'url_order_panel' => '/panel', 'url_tx_list' => '/list',
    'mark_check_js' => file_get_contents($upload . 'system/library/tbank/marking-check.js'),
    'closing_receipt_result_js' => file_get_contents($upload . 'system/library/tbank/closing-receipt-result.js'),
]);
