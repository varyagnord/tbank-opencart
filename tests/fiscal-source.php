<?php
/** Run against the source builder, or pass its path from an extracted installer as argv[1]. */
require_once isset($argv[1]) ? $argv[1] : dirname(__DIR__) . '/upload/system/library/tbank/TbankReceiptBuilder.php';

function checkFiscal($condition, $case)
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
    echo 'PASS ', $case, PHP_EOL;
}

function blockedFiscal($transaction, $terminal)
{
    try {
        TbankReceiptBuilder::closingSource($transaction, $terminal);
        return false;
    } catch (RuntimeException $exception) {
        return true;
    }
}

$builder = new TbankReceiptBuilder(['payment_method' => 'full_prepayment', 'default_vat' => 'vat110', 'taxation' => 'osn']);
$order = ['order_id' => 42, 'email' => 'receipt@example.org', 'telephone' => '89991234567'];
$products = [
    ['order_product_id' => 1, 'product_id' => 15, 'name' => 'Первая позиция', 'quantity' => 2, 'price' => 45, 'total' => 90],
    ['order_product_id' => 2, 'product_id' => 18, 'name' => 'Вторая позиция', 'quantity' => 1, 'price' => 10, 'total' => 10],
];
$init = $builder->build($order, $products, [], 10000);
$snapshot = TbankReceiptBuilder::snapshotForClosing($init, false);
checkFiscal(strpos($snapshot, '@') === false && strpos($snapshot, '9991234567') === false, 'Snapshot excludes receipt contact details');
$tx = ['status' => 'CONFIRMED', 'terminal_key' => 'fixture', 'amount' => 10000, 'confirmed_amount' => 10000, 'fiscal_receipt_json' => $snapshot];
$changed = new TbankReceiptBuilder(['payment_method' => 'full_payment', 'ffd_version' => '1.05', 'taxation' => 'usn_income', 'default_vat' => 'vat122']);
$source = TbankReceiptBuilder::closingSource($tx, 'fixture');
$close = $changed->buildClosingFromSource($source, $order, 10000);
checkFiscal($close['FfdVersion'] === '1.2' && $close['Taxation'] === 'osn' && $close['Email'] === $order['email'], 'Closing uses original fiscal details and resolves contacts from the order');
$items = $init['Items'];
foreach ($items as &$item) {
    $item['Tax'] = 'vat10';
    $item['PaymentMethod'] = 'full_payment';
}
unset($item);
checkFiscal(json_encode($close['Items']) === json_encode($items) && $close['Payments'] === ['Electronic' => 0, 'AdvancePayment' => 10000], 'Names, prices, quantities and amounts match original payment after settings change');
checkFiscal(TbankReceiptBuilder::snapshotForClosing(null, false) === '' && TbankReceiptBuilder::snapshotForClosing($close, false) === '', 'Init with no receipt or full payment requires no closing receipt');
checkFiscal(TbankReceiptBuilder::snapshotAfterConfirm($tx, null) === $snapshot, 'Confirm without its own receipt preserves the Init receipt');
$confirmed = $builder->buildFromSelection($order, $products, [], 10000, [2 => 1], false);
$tx['fiscal_receipt_json'] = TbankReceiptBuilder::snapshotAfterConfirm($tx, $confirmed['receipt']);
$tx['confirmed_amount'] = $confirmed['amount_kop'];
$close = $changed->buildClosingFromSource(TbankReceiptBuilder::closingSource($tx, 'fixture'), $order, $tx['confirmed_amount']);
checkFiscal(count($close['Items']) === 1 && $close['Items'][0]['Name'] === $confirmed['receipt']['Items'][0]['Name']
    && $close['Payments']['AdvancePayment'] === $confirmed['amount_kop'], 'A partially captured hold closes the exact Confirm receipt');
checkFiscal(blockedFiscal($tx, 'different-terminal'), 'Changed terminal blocks sending');
foreach ([
    ['status' => 'AUTHORIZED'], ['status' => 'PARTIAL_REFUNDED'], ['refunded_amount' => 1],
    ['amount_mode' => 'unverified_webhook'], ['reconcile_required' => 1], ['admin_refunded_pending' => 100],
    ['confirmed_amount' => 10000], ['fiscal_receipt_json' => null], ['fiscal_receipt_json' => ''],
    ['fiscal_receipt_json' => 'malformed'],
] as $difference) {
    checkFiscal(blockedFiscal(array_merge($tx, $difference), 'fixture'), 'Reject inconsistent or unsupported transaction ' . json_encode($difference));
}
$partial = TbankReceiptBuilder::snapshotForClosing($init, true);
checkFiscal(!empty(json_decode(TbankReceiptBuilder::snapshotAfterConfirm(['fiscal_receipt_json' => $partial], $confirmed['receipt']), true)['partial_prepayment']), 'Partial-prepayment intent survives the hold capture');

foreach ([
    [[], null], [['fiscal_receipt_json' => 'malformed'], null],
    [['fiscal_receipt_json' => ''], false], [['fiscal_receipt_json' => $snapshot], true],
    [['sale_refund_receipt' => TbankReceiptBuilder::refundSnapshot($close)], false],
    [['sale_refund_receipt' => TbankReceiptBuilder::refundSnapshot($init)], true],
] as list($documents, $expected)) {
    checkFiscal(TbankReceiptBuilder::recordedPrepayment($documents) === $expected, 'Classify stored payment terms for post-refund guidance');
}

require_once dirname(isset($argv[1]) ? $argv[1] : dirname(__DIR__) . '/upload/system/library/tbank/TbankReceiptBuilder.php') . '/TbankRefundItems.php';
$original = $builder->prepareOrderBreakdown($products, [], 10000);
$selection = TbankRefundItems::select($original, [2 => 1], false, false);
$exact = $changed->buildCapturedReceipt($order, $original, $selection, $init);
checkFiscal($exact['FfdVersion'] === $init['FfdVersion'] && $exact['Taxation'] === 'osn' && $exact['Items'] === [$init['Items'][1]],
    'Partial capture preserves the original item and its fiscal attributes after store settings changed');
$full = $changed->fullCaptureReceipt($init, $order, 10000);
checkFiscal($full['Items'] === $init['Items'] && $full['Payments'] === ['Electronic' => 10000], 'Full capture reuses the exact held invoice');
$drifted = $original;
$drifted['items'][0]['name'] = 'Другой товар';
try {
    $changed->buildCapturedReceipt($order, $drifted, $selection, $init);
    throw new UnexpectedValueException('Changed order accepted');
} catch (RuntimeException $error) {
    checkFiscal(!($error instanceof UnexpectedValueException), 'Changed order is blocked even when its total is unchanged');
}
$partialTx = array_replace($tx, ['fiscal_receipt_json' => $partial, 'confirmed_amount' => 10000]);
checkFiscal(blockedFiscal($partialTx, 'fixture'), 'A partial order advance cannot close as if the entire order were paid');
checkFiscal(blockedFiscal(array_replace($tx, ['capture_receipt_review' => 1]), 'fixture'), 'Previously misallocated capture is held for fiscal review');

$splitProducts = [['order_product_id' => 7, 'product_id' => 1, 'name' => 'Деталь', 'quantity' => 3, 'total' => 10]];
$invoice = $builder->build($order, $splitProducts, [], 1000);
$original = $builder->prepareOrderBreakdown($splitProducts, [], 1000);
$one = TbankRefundItems::select($original, [7 => 1], false, false);
$released = TbankRefundItems::record($original, 'hold', $original, $one, 333);
$left = TbankRefundItems::heldBasket(['amount' => 1000, 'status' => 'PARTIAL_REVERSED', 'refund_balance_json' => $released], $original, 667);
$invoice2 = $builder->buildCapturedReceipt($order, $original, $left, $invoice);
checkFiscal(array_sum(array_column($invoice2['Items'], 'Amount')) === 667 && array_sum(array_column($invoice2['Items'], 'Quantity')) == 2,
    'Residual cents and quantities survive split item pricing');
$confirmed = TbankRefundItems::capturedBasket(['confirmed_amount' => 667, 'confirmed_items_json' => TbankRefundItems::captureSnapshot($left)], []);
checkFiscal(TbankRefundItems::total($confirmed) === 667, 'Saved capture does not depend on later changes to the order');

$shipping = [['code' => 'shipping', 'title' => 'Доставка', 'value' => 490]];
$goods = [['order_product_id' => 91, 'product_id' => 135, 'name' => 'Запчасть', 'model' => 'ABC', 'quantity' => 1,
    'price' => 550, 'total' => 550, 'options' => [['type' => 'select', 'name' => 'Размер', 'value' => 'S']]]];
$before = $builder->prepareOrderBreakdown($goods, $shipping, 104000);
$after = $builder->prepareOrderBreakdown($goods, [], 55000);
$surviving = TbankRefundItems::commonBasket($before, $after);
checkFiscal(TbankRefundItems::orderKey(['total' => 1040], $goods, $shipping, []) !== TbankRefundItems::orderKey(['total' => 550], $goods, [], [])
    && TbankRefundItems::total($surviving) === 55000 && !$surviving['shipping']['available'],
    'Edited order invalidates automatic capture and exposes only the remaining product at its actual price');
$goods[0]['options'][0]['value'] = 'L';
$changedOption = $builder->prepareOrderBreakdown($goods, [], 55000);
checkFiscal(TbankRefundItems::total(TbankRefundItems::commonBasket($before, $changedOption)) === 0,
    'A substituted option cannot be captured even if its price is unchanged');
