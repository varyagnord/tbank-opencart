<?php
// Render the same two Twig entry points the shop uses, with a fictional payment.
if (PHP_SAPI !== 'cli') exit(1);
require getenv('TWIG_AUTOLOAD');
$upload = dirname(__DIR__, 2) . '/upload/';
$engine = new Twig\Environment(new Twig\Loader\FilesystemLoader($upload . 'admin/view/template/extension/payment'), ['autoescape' => false]);
$order = $argv[1] === 'order';
echo '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/bootstrap.css"><script src="/jquery.js"></script><script src="/bootstrap.js"></script>';
echo $engine->render($order ? 'tbank_order_tab.twig' : 'tbank.twig', [
    'order_id' => 1, 'order_status_id' => 2, 'is_order_paid' => true,
    'transactions' => [['order_id' => 1, 'payment_id' => '42', 'status' => 'CONFIRMED', 'needs_closing' => true,
        'amount' => 104000, 'confirmed_amount' => 104000, 'remaining_kop' => 104000]],
    'url_tx_items' => '/items', 'url_tx_action' => '/action', 'url_order_panel' => '/panel', 'url_tx_list' => '/list',
    'mark_check_js' => file_get_contents($upload . 'system/library/tbank/marking-check.js'),
    'closing_receipt_result_js' => file_get_contents($upload . 'system/library/tbank/closing-receipt-result.js'),
]);
