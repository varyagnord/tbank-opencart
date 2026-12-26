<?php
/** Run with php tests/domain-activation.php. Only disposable local signing keys are used. */
require_once dirname(__DIR__) . '/upload/system/library/tbank/TbankActivation.php';
function checkActivation($condition, $case) {
    if (!$condition) throw new RuntimeException($case);
}
$domain = TbankActivation::domain('https://WWW.Store.Example.:443/catalog/');
checkActivation($domain === 'store.example', 'canonical domain');
checkActivation(TbankActivation::domain('https://sub.store.example/') !== $domain, 'separate subdomain');
checkActivation(TbankActivation::domain('') === '', 'missing store');
checkActivation(TbankActivation::isTest('123Demo', 'production_tinkoff', ''), 'demo terminal');
checkActivation(TbankActivation::isTest('123', 'test', ''), 'dedicated test gateway');
checkActivation(TbankActivation::isTest('123', 'custom', 'https://rest-api-test.tinkoff.ru/v2/'), 'known test endpoint');
checkActivation(!TbankActivation::isTest('123', 'custom', 'https://securepay.tinkoff.ru/v2/'), 'live custom endpoint');

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp256k1']);
if (!$key) throw new RuntimeException('Fixture signing key not available');
$public = openssl_pkey_get_details($key)['key'];
$now = time();
$claims = ['domain' => $domain, 'module' => TbankActivation::MODULE,
    'license_id' => substr(hash('sha256', $domain . '|' . TbankActivation::MODULE), 0, 32),
    'iat' => $now - 100, 'exp' => $now + 100];
$sign = static function ($data) use ($key) {
    $payload = json_encode($data);
    if (!openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signing failed');
    return base64_encode($payload) . '.' . base64_encode($signature);
};
$receipt = $sign($claims);
checkActivation(TbankActivation::validReceipt($receipt, $domain, true, $public), 'live grant');
checkActivation(!TbankActivation::validReceipt($receipt, $domain), 'wrong signing key');
checkActivation(!TbankActivation::validReceipt($receipt, 'other.example', false, $public), 'copy to another site');
foreach (['module' => 'another_module', 'license_id' => 'different', 'iat' => $now + 300] as $field => $value) {
    checkActivation(!TbankActivation::validReceipt($sign(array_replace($claims, [$field => $value])), $domain, true, $public), 'invalid ' . $field);
}
$old = $sign(array_replace($claims, ['exp' => $now - 1]));
checkActivation(!TbankActivation::validReceipt($old, $domain, true, $public), 'expired first activation');
checkActivation(TbankActivation::validReceipt($old, $domain, false, $public), 'already activated shop stays online');
checkActivation(!TbankActivation::validReceipt('', $domain, false, $public), 'no grant');
echo "Domain normalization, test terminals, signature and offline activation passed.\n";

final class FixtureActivation extends \OpenCarter\Acquiring\Core\DomainActivation
{
    const MODULE = 'tochka_acquiring';
}
checkActivation(!FixtureActivation::validReceipt($receipt,$domain,true,$public),'different product');
$claims['module']=FixtureActivation::MODULE;
$claims['license_id']=substr(hash('sha256',$domain.'|'.$claims['module']),0,32);
$claims['exp']=time()+100;
$claims['iat']=time()-1;
$second=$sign($claims);
checkActivation(FixtureActivation::validReceipt($second,$domain,true,$public),'independent activation');
checkActivation(!TbankActivation::validReceipt($second,$domain,true,$public),'reverse isolation');
