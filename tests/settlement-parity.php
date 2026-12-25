<?php
/** Deterministic reference generated against f1e58ac. No credentials, IO or HTTP. */
$upload = getenv('TBANK_TEST_UPLOAD') ?: dirname(__DIR__) . '/upload';
define('VERSION', getenv('TBANK_TEST_OC_VERSION') ?: '3.0.3.8');
define('DIR_SYSTEM', $upload . '/system/');
require DIR_SYSTEM . 'library/tbank/TbankApi.php';
require DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
$states = ['NEW','FORM_SHOWED','AUTHORIZING','3DS_CHECKING','3DS_CHECKED','AUTHORIZED',
    'REVERSING','PARTIAL_REVERSED','CONFIRMING','CONFIRMED','REFUNDING','PARTIAL_REFUNDED',
    'REFUNDED','REVERSED','CANCELED','REJECTED','DEADLINE_EXPIRED','ATTEMPTS_EXPIRED',''];
$hash = hash_init('sha256');
$count = 0;
$add = function ($value) use ($hash, &$count) {
    $data = json_encode($value);
    if ($data === false) throw new RuntimeException('JSON fixture failed');
    hash_update($hash, $data . "\n");
    ++$count;
};
foreach ($states as $state) {
    foreach ($states as $incoming) $add(TbankApi::isStatusRegression($state, $incoming));
    foreach (['O','T'] as $mode) {
        foreach ([null,0,1,999,1000,1001] as $amount) {
            $add(TbankApi::validateConfirmedGatewayAmount($state, $amount, 1000, $mode));
        }
    }
}
foreach (['REFUNDED','REVERSED','PARTIAL_REFUNDED','PARTIAL_REVERSED'] as $state) {
    foreach ([0,1,500,999,1000] as $previous) {
        foreach ([null,0,1,499,500,501,999,1000,1001] as $new) {
            foreach ([null,0,1,500,1000] as $operation) {
                foreach ([null, ['Success'=>true,'Status'=>$state,'Amount'=>500]] as $lookup) {
                    $add(TbankApi::reconcileRefundState($state,1000,$previous,$new,$operation,$lookup));
                }
            }
        }
    }
}
$allocation = new ReflectionMethod('TbankReceiptBuilder', 'allocateProportionalAmounts');
if (PHP_VERSION_ID < 80100) $allocation->setAccessible(true);
for ($i=1; $i<=200; ++$i) {
    $add($allocation->invoke(null, [1,$i,9,$i%11], [1,1,2,1], $i*9, ['a','b','c','d']));
}
$actual = hash_final($hash);
if ($actual !== 'aa94790a9bf39b0eaefb787be97f302e28c0441665bb6f70033e69cc13e73d82') throw new RuntimeException("Unexpected settlement or rounding result: $actual");
echo "$count settlement, transition and rounding outcomes match 3.15.4.\n";
