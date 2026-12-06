<?php
/** Admin Cancel → Confirm → closing receipt → refund. Uses the same isolated MariaDB setup as fiscal-delivery.php. */
require __DIR__ . '/fixtures/refund-controller.php';
require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';

$core = rtrim((string)getenv('OC3_ROOT'), '/');
if (!is_file($core . '/system/library/db/mysqli.php') || !getenv('TBANK_TEST_DATABASE')) {
    fwrite(STDERR, "Set OC3_ROOT and TBANK_TEST_DATABASE to run the hold integration test.\n");
    exit(2);
}
require $core . '/system/library/db.php';
require $core . '/system/library/db/mysqli.php';
$db = new DB('mysqli', getenv('TBANK_TEST_HOST') ?: 'localhost', getenv('TBANK_TEST_USER') ?: 'root',
    (string)getenv('TBANK_TEST_PASSWORD'), getenv('TBANK_TEST_DATABASE'), (int)(getenv('TBANK_TEST_PORT') ?: 3306));
$db->query("CREATE TEMPORARY TABLE `" . DB_PREFIX . "tbank_closing_job` (order_id INT PRIMARY KEY, delivery_date DATE)");
// Only the receipt delivery CAS uses SQL here. The table disappears with this connection.
$table = DB_PREFIX . 'tbank_transaction';
$db->query("CREATE TEMPORARY TABLE `$table` (payment_id varchar(64) PRIMARY KEY,
    closing_receipt_state varchar(64) NOT NULL DEFAULT '', closing_receipt_sent tinyint NOT NULL DEFAULT 0,
    marking_data TEXT, closing_refund_receipt TEXT, date_modified DATETIME, closing_receipt_ref CHAR(32) NOT NULL DEFAULT '', fiscal_evidence_json MEDIUMTEXT)");
$db->query("INSERT INTO `$table` SET payment_id = '" . RefundBankFixture::PAYMENT_ID . "'");

function checkHoldRequest(string $method, ?int $expectedAmount, array $result): array
{
    verifyRefund(!empty($result['Success']), $method . ' failed: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
    verifyRefund(end(RefundBankFixture::$methods) === $method && RefundBankFixture::$responses === [], $method . ' was not called exactly as expected');
    $req = end(RefundBankFixture::$requests);
    if ($expectedAmount !== null) {
        verifyRefund(($req['Amount'] ?? null) === $expectedAmount, $method . ' amount differs from expected');
    }
    return $req;
}

verifyRefund(stream_wrapper_unregister('https') && stream_wrapper_register('https', RefundBankFixture::class), 'Could not isolate bank traffic');
try {
    $fixture = new RefundOrderFixture();
    $fixture->transaction = array_replace($fixture->transaction, [
        'pay_type' => 'T', 'amount_mode' => 'full', 'status' => 'AUTHORIZED', 'confirmed_amount' => 0,
        'released_amount' => 0, 'capture_receipt_review' => 0, 'terminal_key' => '12345DEMO',
    ]);
    $builder = new TbankReceiptBuilder([]);
    $initReceipt = $builder->build($fixture->getOrder(42), $fixture->getOrderProductsWithTaxClass(42), $fixture->getOrderTotals(42), 104000);
    $fixture->transaction['fiscal_receipt_json'] = TbankReceiptBuilder::snapshotForClosing($initReceipt, false);
    $fixture->transaction['sale_refund_receipt'] = TbankReceiptBuilder::refundSnapshot($initReceipt);

    require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
    $edited = clone $fixture;
    $original = $builder->prepareOrderBreakdown($edited->getOrderProductsWithTaxClass(42), $edited->getOrderTotals(42), 104000);
    $key = TbankRefundItems::orderKey($edited->getOrder(42), $edited->getOrderProductsWithTaxClass(42), $edited->getOrderTotals(42), []);
    $edited->transaction['confirmed_items_json'] = json_encode(['mode' => 'hold', 'key' => $key, 'breakdown' => $original]);
    $edited->shipping = false;
    $changed = refundRequest($edited, 'transactionItems', ['operation' => 'confirm']);
    verifyRefund($changed['transaction']['confirm_order_changed'] && $changed['transaction']['confirm_requires_items']
        && !$changed['shipping']['available'] && $changed['items'][0]['line_total_kop'] === 55000,
        'Editing the order offered the stale amount or retained removed delivery');
    $post = ['action' => 'confirm', 'operation' => 'confirm', 'mode' => 'full', 'expected_remaining_kop' => 104000,
        'confirm_source' => $changed['transaction']['confirm_source']];
    $calls = count(RefundBankFixture::$requests);
    verifyRefund(empty(refundRequest($edited, 'transactionAction', $post)['Success']) && count(RefundBankFixture::$requests) === $calls,
        'Captured a full hold after the order price changed');
    $post['mode'] = 'items';
    $post['selected_items'] = json_encode(['items' => [['order_product_id' => 89, 'quantity' => 1]]]);
    verifyRefund(empty(refundRequest($edited, 'transactionAction', $post)['Success']) && count(RefundBankFixture::$requests) === $calls,
        'An edited order did not require an explicit composition check');
    $post['confirm_composition_verified'] = '1';
    RefundBankFixture::$responses[] = ['Success' => true, 'Status' => 'CONFIRMED', 'Amount' => 55000];
    $request = checkHoldRequest('Confirm', 55000, refundRequest($edited, 'transactionAction', $post));
    verifyRefund(array_column($request['Receipt']['Items'], 'Amount') === [55000], 'Edited order charged a deleted service');

    $custom = ['action' => 'cancel', 'mode' => 'custom', 'amount_rub' => '490'];
    $before = count(RefundBankFixture::$requests);
    foreach (['NEW', 'FORM_SHOWED', 'AUTHORIZED'] as $status) {
        $test = clone $fixture;
        $test->transaction['status'] = $status;
        $preview = refundRequest($test, 'transactionItems');
        verifyRefund(!$preview['transaction']['refund_custom_allowed'] && empty(refundRequest($test, 'transactionAction', $custom)['Success']), 'Amount-only cancellation accepted for fiscal or unpaid session');
        if ($status !== 'AUTHORIZED') {
            verifyRefund(!$preview['transaction']['refund_itemized'], 'Unpaid payment offered partial cancellation');
        }
    }
    $unknown = clone $fixture;
    unset($unknown->transaction['sale_refund_receipt'], $unknown->transaction['fiscal_receipt_json']);
    $legacy = refundRequest($unknown, 'transactionItems');
    verifyRefund(!$legacy['transaction']['refund_itemized'] && !$legacy['transaction']['refund_custom_allowed'] && count(RefundBankFixture::$requests) === $before,
        'A fiscal hold without a known Init receipt offered a partial cancellation');

    $cancel = refundRequest($fixture, 'transactionItems');
    RefundBankFixture::$responses[] = ['Success' => true, 'ErrorCode' => '0', 'Status' => 'PARTIAL_REVERSED', 'NewAmount' => 55000];
    $cancelRequest = checkHoldRequest('Cancel', 49000, refundRequest($fixture, 'transactionAction', [
        'mode' => 'items', 'operation' => 'cancel', 'action' => 'cancel', 'expected_remaining_kop' => 104000,
        'selected_items' => json_encode(['items' => [], 'include_shipping' => true]), 'refund_source' => $cancel['transaction']['refund_source'],
    ]));
    verifyRefund($cancelRequest['Receipt']['Items'] == [$initReceipt['Items'][1]] && $cancelRequest['Receipt']['Payments']['Electronic'] === 49000, 'Partial hold cancellation must contain only the released shipping line with its original price and VAT');
    $releaseId = $cancelRequest['ExternalRequestId'] ?? '';
    verifyRefund(preg_match('/^[0-9a-f]{30}$/D', $releaseId) === 1, 'Hold cancellation missing bank idempotency key');
    verifyRefund((int)$fixture->transaction['released_amount'] === 49000 && (int)$fixture->transaction['refunded_amount'] === 0, 'Released hold incorrectly booked as refunded money');

    $confirm = refundRequest($fixture, 'transactionItems', ['operation' => 'confirm']);
    verifyRefund($confirm['transaction']['remaining_kop'] === 55000 && empty($confirm['shipping']['available']), 'Canceled shipping is still available in capture UI');
    $confirmPost = ['action' => 'confirm', 'operation' => 'confirm', 'mode' => 'full', 'expected_remaining_kop' => 55000, 'confirm_source' => $confirm['transaction']['confirm_source']];
    foreach ([
        ['Success' => true, 'ErrorCode' => '0', 'Status' => 'CONFIRMED', 'Amount' => 99999],
        ['Success' => true, 'ErrorCode' => '0', 'Status' => 'CONFIRMED', 'PaymentId' => '987'],
    ] as $uncertain) {
        $wrong = clone $fixture;
        RefundBankFixture::$responses[] = $uncertain;
        $calls = count(RefundBankFixture::$requests);
        $failure = refundRequest($wrong, 'transactionAction', $confirmPost);
        verifyRefund(empty($failure['Success']) && (int)$wrong->transaction['reconcile_required'] === 1 && count(RefundBankFixture::$requests) === $calls + 1,
            'A confirmation with a different amount or payment ID was recorded');
        verifyRefund($wrong->transaction['sale_refund_receipt'] === $fixture->transaction['sale_refund_receipt']
            && $wrong->transaction['refund_balance_json'] === $fixture->transaction['refund_balance_json'], 'An ambiguous capture overwrote original fiscal evidence');
        $retry = refundRequest($wrong, 'transactionAction', $confirmPost);
        verifyRefund(empty($retry['Success']) && count(RefundBankFixture::$requests) === $calls + 1, 'Ambiguous capture could be repeated before reconciliation');
    }
    RefundBankFixture::$responses[] = ['Success' => false, 'ErrorCode' => '8', 'Message' => 'Declined'];
    $snapshot = $fixture->transaction;
    $declined = refundRequest($fixture, 'transactionAction', $confirmPost);
    verifyRefund(empty($declined['Success']) && empty($fixture->transaction['reconcile_required']) && $fixture->transaction['status'] === 'PARTIAL_REVERSED'
        && $fixture->transaction['sale_refund_receipt'] === $snapshot['sale_refund_receipt'] && $fixture->transaction['refund_balance_json'] === $snapshot['refund_balance_json'],
        'A definite bank rejection discarded the original hold or receipt');
    $before = count(RefundBankFixture::$requests);
    $stale = refundRequest($fixture, 'transactionAction', array_replace($confirmPost, ['expected_remaining_kop' => 104000]));
    verifyRefund(empty($stale['Success']) && count(RefundBankFixture::$requests) === $before, 'Stale capture of original hold reached bank');
    RefundBankFixture::$responses[] = ['Success' => true, 'ErrorCode' => '0', 'Status' => 'CONFIRMED', 'Amount' => 55000];
    $req = checkHoldRequest('Confirm', 55000, refundRequest($fixture, 'transactionAction', $confirmPost));
    $items = $req['Receipt']['Items'];
    verifyRefund(count($items) === 1 && $items[0]['Name'] === 'Товар' && $items[0]['Amount'] === 55000 && $items[0]['Price'] === 55000 && (float)$items[0]['Quantity'] === 1.0, 'Canceled shipping leaked into the bank receipt');
    verifyRefund(json_decode($fixture->transaction['sale_refund_receipt'], true)['Items'] === $items && (int)$fixture->transaction['confirmed_amount'] === 55000, 'Stored capture does not match sent receipt');
    verifyRefund(empty(refundRequest($fixture, 'transactionAction', $confirmPost)['Success']) && count(RefundBankFixture::$requests) === $before + 1, 'Duplicate confirm replayed');
    $refund = refundRequest($fixture, 'transactionItems');
    verifyRefund($refund['transaction']['remaining_kop'] === 55000 && $refund['transaction']['refund_itemized'] && count($refund['items']) === 1 && $refund['items'][0]['line_total_kop'] === 55000, 'Refundable amount differs from the actual capture');

    // The full refund before delivery uses the captured receipt and the explicit reduced amount.
    $beforeDelivery = clone $fixture;
    RefundBankFixture::$responses[] = ['Success' => true, 'ErrorCode' => '0', 'Status' => 'REFUNDED', 'NewAmount' => 0];
    $mirror = checkHoldRequest('Cancel', 55000, refundRequest($beforeDelivery, 'transactionAction', ['mode' => 'full', 'expected_remaining_kop' => 55000]));
    verifyRefund(!isset($mirror['Receipt']) && isset($mirror['ExternalRequestId']) && $mirror['ExternalRequestId'] !== $releaseId && (int)$beforeDelivery->transaction['refunded_amount'] === 55000, 'Full refund of reduced capture passed an ambiguous amount or rebuilt its basket');

    $closingPost = ['operation' => 'closing_receipt', 'action' => 'closing_receipt', 'mode' => 'full'];
    RefundBankFixture::$responses[] = ['Success' => true, 'ErrorCode' => '0', 'PaymentId' => RefundBankFixture::PAYMENT_ID];
    // A user-defined PHP stream cannot provide native HTTP response headers. That is a genuine
    // ambiguous delivery. Verify its exact payload, then reconcile the found document in the cash register.
    $reply = refundRequest($fixture, 'transactionAction', $closingPost, $db);
    verifyRefund(empty($reply['Success']) && end(RefundBankFixture::$methods) === 'SendClosingReceipt'
        && RefundBankFixture::$responses === [], 'Missing HTTP status did not require checking fiscal delivery');
    $closing = end(RefundBankFixture::$requests)['Receipt'];
    verifyRefund(count($closing['Items']) === 1 && $closing['Items'][0]['Name'] === $items[0]['Name'] && $closing['Items'][0]['Amount'] === 55000 && $closing['Items'][0]['PaymentMethod'] === 'full_payment'
        && $closing['Payments']['AdvancePayment'] === 55000 && $closing['Payments']['Electronic'] === 0, 'Closing receipt should settle exactly the confirmed item and amount');
    $read = function () use ($db, $table) {
        return $db->query("SELECT closing_receipt_sent, closing_receipt_state, closing_refund_receipt, closing_receipt_ref, fiscal_evidence_json, date_modified FROM `$table`")->row;
    };
    $pending = $read();
    verifyRefund(TbankClosingReceipt::needsReview($pending['closing_receipt_state']), 'Unverified delivery was not saved');
    $fixture->transaction = array_replace($fixture->transaction, $pending);
    verifyRefund(TbankClosingReceipt::resolve($db, $fixture->transaction, TbankClosingReceipt::reviewKey($fixture->transaction), 'found'), 'Could not reconcile confirmed fiscal document');
    $delivered = $read();
    verifyRefund($delivered['closing_receipt_state'] === 'verified' && (int)$delivered['closing_receipt_sent'] === 1, 'Closing receipt result not persisted');
    $fixture->transaction = array_replace($fixture->transaction, $delivered);
    $before = count(RefundBankFixture::$requests);
    verifyRefund(empty(refundRequest($fixture, 'transactionAction', $closingPost, $db)['Success']) && count(RefundBankFixture::$requests) === $before, 'Duplicate closing receipt reached bank');
    RefundBankFixture::$responses[] = ['Success' => true, 'ErrorCode' => '0', 'Status' => 'REFUNDED', 'NewAmount' => 0];
    $req = checkHoldRequest('Cancel', 55000, refundRequest($fixture, 'transactionAction', ['mode' => 'full', 'expected_remaining_kop' => 55000]));
    verifyRefund($req['Receipt']['Items'] === $closing['Items'] && (int)$fixture->transaction['refunded_amount'] === 55000 && (int)$fixture->transaction['released_amount'] === 49000, 'Post-capture refund mixed released hold into money or items');
    verifyRefund(refundRequest($fixture, 'transactionItems')['transaction']['remaining_kop'] === 0, 'Refunded order still has money to return');
    echo "Partial hold cancellation, itemized capture, residual refund, fiscal closing and duplicate protection passed.\n";
} finally {
    stream_wrapper_restore('https');
}
