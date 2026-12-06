<?php

require __DIR__ . '/../upload/system/library/tbank/TbankApi.php';
require __DIR__ . '/../upload/system/library/tbank/TbankInitRecovery.php';
require __DIR__ . '/../upload/system/library/tbank/TbankGtin.php';
require __DIR__ . '/../upload/system/library/tbank/TbankReceiptBuilder.php';

function checkBoundary($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$expected = '00036000291452';
foreach (['036000291452', '0036000291452', $expected] as $variant) {
    checkBoundary(TbankGtin::normalize($variant) === $expected, 'Equivalent GS1 identifiers must normalize identically');
}
checkBoundary(TbankGtin::normalize('96385074') === '00000096385074', 'GTIN-8');
foreach (['00000000', '046000291452', '03600-291452', '36000291452'] as $invalid) {
    checkBoundary(TbankGtin::normalize($invalid) === null, 'Invalid GTIN was accepted: ' . $invalid);
}
$raw = '01' . $expected . "21Unit01\x1d93Crypto";
foreach ([$raw, ']d2' . $raw, "\x1d" . $raw,
    '01' . $expected . "\x1d21Unit01\x1d93Crypto", '(01)' . $expected . '(21)Unit01(93)Crypto'] as $scan) {
    checkBoundary(TbankGtin::scannerData($scan) === $raw && TbankGtin::fromMark($scan) === $expected
        && TbankGtin::markIdentity($scan) === TbankGtin::markIdentity($raw), 'Scanner transport changed the code or identifier');
}
checkBoundary(TbankGtin::fromMark('21serial' . $raw) === null, 'AI 01 must not be matched inside a serial number');
checkBoundary(TbankGtin::fromMark('01' . $expected . '21') === null, 'GTIN without a serial must not count as a mark');
checkBoundary(TbankGtin::markIdentity('01' . $expected . "21Unit01\x1d93NewCrypto") === TbankGtin::markIdentity($raw),
    'The same serial must not count twice when the crypto part differs');
try {
    TbankGtin::assertMatch(['gtin' => '00000096385074'], $raw);
    throw new LogicException('A code from another package passed');
} catch (RuntimeException $error) {
    checkBoundary(strpos($error->getMessage(), 'другому товару') !== false, 'Wrong error for mismatched GTIN');
}

$bank = new class extends TbankApi {
    public $answer, $state;
    public function __construct() {}
    public function checkOrder(string $reference): array { return $this->answer; }
    public function getState(string $paymentId, ?string $ip = null): array { return $this->state; }
};
$snapshot = ['order_id' => 42, 'terminal_key' => 'DEMO', 'payment_channel' => 'card',
    'tbank_order_id' => '42_ABC', 'amount' => 1500];
$intent = ['order_id' => 42, 'reference' => '42_ABC', 'created_at' => time() - 60, 'snapshot' => json_encode($snapshot)];
checkBoundary(TbankInitRecovery::snapshot($intent) === $snapshot
    && TbankInitRecovery::snapshot(['reference' => 'wrong'] + $intent) === null, 'The journal identity must match its snapshot');
$answer = ['_http_status' => 200, 'Success' => true, 'OrderId' => '42_ABC', 'TerminalKey' => 'DEMO',
    'Payments' => [['PaymentId' => '12345']]];
$state = ['Success' => true, 'OrderId' => '42_ABC', 'TerminalKey' => 'DEMO',
    'PaymentId' => '12345', 'Amount' => 1500, 'Status' => 'NEW'];
$bank->answer = $answer;
$bank->state = $state;
$found = TbankInitRecovery::lookup($bank, $intent, $snapshot);
checkBoundary($found['state'] === 'found' && !TbankInitRecovery::canResume($found, $snapshot)
    && TbankInitRecovery::transaction($found, $snapshot)['payment_id'] === '12345', 'An unknown payment URL must block a second Init');
checkBoundary(TbankInitRecovery::canResume($found, ['payment_channel' => 'sbp_qr'] + $snapshot), 'SBP can fetch the recovered QR by payment id');
foreach (['PaymentId' => '98765', 'OrderId' => '43_ABC', 'TerminalKey' => 'OTHER', 'Amount' => 1501] as $field => $value) {
    $bank->state = [$field => $value] + $state;
    checkBoundary(TbankInitRecovery::lookup($bank, $intent, $snapshot)['state'] === 'pending', 'An unrelated payment was recovered: ' . $field);
}
$bank->answer = ['_http_status' => 200, 'Success' => false, 'ErrorCode' => '335'];
checkBoundary(TbankInitRecovery::lookup($bank, $intent, $snapshot)['state'] === 'absent'
    && TbankInitRecovery::lookup($bank, ['created_at' => time()] + $intent, $snapshot)['state'] === 'pending',
    'Only confirmed absence after the grace period can release the order');
$bank->answer['_http_status'] = 503;
checkBoundary(TbankInitRecovery::lookup($bank, $intent, $snapshot)['state'] === 'pending', 'A gateway error must not release the order');
checkBoundary(!TbankInitRecovery::definitiveRejection(['_http_status' => 200, 'Success' => false, 'ErrorCode' => '20']),
    'Duplicate OrderId must be reconciled');

checkBoundary(TbankReceiptBuilder::normalizeCurrentVat('vat120', 'full_payment', '2025-12-31') === 'vat20'
    && TbankReceiptBuilder::normalizeCurrentVat('vat120', 'full_payment', '2026-01-01') === 'vat22'
    && TbankReceiptBuilder::normalizeCurrentVat('vat20', 'full_prepayment', '2026-01-01') === 'vat122',
    'VAT transition must use the date and type of settlement');
echo "GS1 scanner formats, serial identity, Init recovery and VAT transition passed.\n";
