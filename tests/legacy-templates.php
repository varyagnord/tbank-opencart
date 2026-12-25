<?php
/** Compare every byte of the native OpenCart 2 templates with the reference OpenCart 3 renderer. */
if (PHP_SAPI !== 'cli' || $argc !== 3) exit(2);
require $argv[1];
define('DIR_SYSTEM', realpath($argv[2]) . '/system/');

require_once DIR_SYSTEM.'library/tbank/Provider/Bank.php';
function nativeTemplate($file, $values) {
    extract($values, EXTR_SKIP);
    ob_start();
    include $file;
    return ob_get_clean();
}

$methods = ['card', 'sbp_qr', 'tpay'];
preg_match('/^\[tbank-acquiring\]: (\S+)$/m', file_get_contents(dirname(__DIR__) . '/README.md'), $referral);
if (empty($referral[1])) throw new RuntimeException('Acquiring referral link is missing from README');
$referralHref = 'href="' . htmlspecialchars($referral[1], ENT_QUOTES, 'UTF-8') . '"';
$contexts = [[], [
    'header'=>'<header>Магазин</header>', 'column_left'=>'<aside></aside>',
    'tbank_controller_version'=>'3.15.4', 'tbank_view_version'=>2, 'payment_tbank_fiscal_enabled'=>true,
    'payment_tbank_environment'=>'test', 'saved_gateway'=>'test',
    'checkout_instruction'=>"первая строка & <условие>\nвторая", 'text_confirm'=>"Купить 🛒 ' \" < & /",
    'url_pay'=>'https://example.invalid/?p=1&x=2', 'csrf_token'=>'token', 'default_selected_card_id'=>5,
    'effective_flow_mode'=>'immediate', 'enable_card'=>true, 'enable_saved_cards'=>true,
    'customer_logged'=>true, 'enable_sbp_qr'=>true, 'enable_tpay'=>true,
    'saved_cards'=>[['card_id'=>5,'pan'=>'430000******0001','is_default'=>true]],
    'store_id'=>0, 'stores'=>[['store_id'=>0,'name'=>'Main'],['store_id'=>1,'name'=>'Second']],
    'can_manage_documents'=>true, 'receipt_email'=>'buyer@example.invalid',
    'transactions'=>[['receipt_icons'=>[['id'=>'001-2','title'=>'Чек «Товар»','json'=>'{"url":"https://receipts.ru/test?a=1&b=2"}']], 'amount'=>10101,'confirmed_amount'=>10000,'refunded_amount'=>101,'hold_info'=>['is_hold_active'=>1],'status'=>'AUTHORIZED']],
    'tx_page'=>2, 'tx_total_pages'=>3, 'payment_tbank_tax_class_map'=>[2=>'vat20'],
    'tax_classes'=>[['tax_class_id'=>2,'title'=>'Tax']], 'order_statuses'=>[['order_status_id'=>1,'name'=>'New']],
    'payment_tbank_payment_method'=>'prepayment', 'cert_info'=>['valid'=>true,'needs_auto_refresh'=>true],
    'cards'=>[['card_id'=>5,'exp_formatted'=>'12/39','is_default'=>1],['card_id'=>6,'is_expired'=>1]],
    'allowed_pay_status_names'=>['One','Two'], 'pay_link_url'=>'https://example.invalid/a',
    'breadcrumbs'=>[['text'=>'Home','href'=>'/']], 'recent_logs'=>[['level'=>'warning','method'=>'Init']],
]];
foreach ($methods as $channel) $contexts[] = array_merge($contexts[1], ['default_channel'=>$channel, 'tbank_referral_url'=>'https://example.invalid/']);
$contexts[] = array_merge($contexts[1], ['effective_flow_mode'=>'deferred','deferred_reason'=>'stock_check',
    'stock_shortages'=>[['name'=>'Запчасть','quantity'=>2]], 'tx_page'=>0,'cards'=>[],'allow_pay_later'=>true]);
$contexts[] = array_merge($contexts[1], ['saved_gateway'=>'custom','payment_tbank_environment'=>'custom']);
$contexts[] = array_merge($contexts[1], ['saved_gateway'=>'production_tbank','payment_tbank_environment'=>'production_tbank']);
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[2]));
$count = 0;
foreach ($iterator as $file) {
    if ($file->getExtension() !== 'twig') continue;
    $name = $file->getFilename();
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader([$name=>file_get_contents($file->getPathname())]), ['autoescape'=>false]);
    foreach ($contexts as $i=>$context) {
        $context += \OpenCarter\Tbank\Provider\Bank::form('payment_tbank_', $context);
        $reference = $twig->render($name, $context);
        $native = nativeTemplate(substr($file->getPathname(), 0, -5) . '.tpl', $context);
        if ($name === 'tbank.twig' && strpos($file->getPathname(), '/admin/') !== false) {
            if (substr_count($reference, $referralHref) !== 2) {
                throw new RuntimeException('Unexpected acquiring links in the admin guide');
            }
            $saved = $context['saved_gateway'] ?? '';
            $legacy = in_array($saved, ['test', 'custom'], true);
            $found = preg_match('/<select\b[^>]*\bid="input-tbank-environment"[^>]*>(.*?)<\/select>/s', $reference, $select);
            if ((bool)$found !== $legacy || ($legacy && (!preg_match('/<option value="' . $saved . '" selected/', $select[1])
                || substr_count($select[1], '<option ') !== 2))
                || strpos($reference, 'name="payment_tbank_custom_api_url"') !== false
                || strpos($reference, 'name="payment_tbank_http_transport"') !== false
                || strpos($reference, 'name="payment_tbank_bank_currency"') !== false
                || strpos($reference, 'Рубли (RUB)') === false
                || (strpos($reference, 'id="tbank-stale-controller-notice"') === false) !== ($i !== 0)
                || strpos($reference, 'id="btn-tbank-test-api"') === false
                || strpos($reference, 'HTTPS-запрос · рекомендуется') === false
                || strpos($reference, 'CLI-команда (рекомендуется)') !== false) {
                throw new RuntimeException("Unexpected connection or Cron controls in context $i");
            }
        }
        if ($native !== $reference) {
            for ($offset=0; $offset < min(strlen($native), strlen($reference)) && $native[$offset] === $reference[$offset]; $offset++) {}
            throw new RuntimeException("$name, context $i, offset $offset: " . json_encode([substr($reference,$offset,80),substr($native,$offset,80)], JSON_UNESCAPED_UNICODE));
        }
        if ($name === 'tbank_order_tab.twig' && $i === 1) {
            $context['fragment_only'] = true;
            $context['order_id'] = 42;
            $context['order_status_id'] = 17;
            $fragment = $twig->render($name, $context);
            if ($fragment !== nativeTemplate(substr($file->getPathname(), 0, -5) . '.tpl', $context)
                || !preg_match('/^\s*<div id="tbank-order-panel" data-order-id="42" data-order-status="17"/', $fragment)
                || preg_match('/<(script|style)\b|id="tbank-order-tx-modal"/', $fragment)) {
                throw new RuntimeException('Unexpected AJAX order panel fragment');
            }
        }
        $count++;
    }
}
if ($count !== 4 * count($contexts)) throw new RuntimeException("Unexpected rendering count $count");
echo "$count byte-identical template renders\n";
