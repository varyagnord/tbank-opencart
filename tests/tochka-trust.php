<?php
/** Run inside the disposable platform matrix after loading the assembled product. */
use OpenCarter\Tochka\Core as C;

if (PHP_SAPI !== 'cli' || getenv('TOCHKA_DISPOSABLE') !== 'yes' || defined('DIR_STORAGE')) exit(2);
$storage = sys_get_temp_dir().'/tochka-test-'.bin2hex(openssl_random_pseudo_bytes(8)).'/';
if (!mkdir($storage.'tochka',0700,true)) throw new Exception('Test storage');
define('DIR_STORAGE',$storage);
$file = DIR_STORAGE.'tochka/ca.pem';
$ca = new ReflectionProperty(C\SecureJson::class,'caFile');
if (PHP_VERSION_ID < 80100) $ca->setAccessible(true);
try {
    check410(is_readable($ca->getValue(C\Uapi::transport())),'packaged bank trust');
    $pem = file_get_contents($ca->getValue(C\Uapi::transport()));
    check410(C\BankTrust::validate($pem)!==false && !C\BankTrust::validate($pem.$pem)
        && !C\BankTrust::validate(str_replace('MII','NII',$pem)), 'pinned pair only');
    file_put_contents($storage.'tochka/national-ca.pem','invalid');
    check410(file_get_contents($ca->getValue(C\Uapi::transport()))===$pem,'broken cache fallback');
    unlink($storage.'tochka/national-ca.pem');
    if (!touch($file)) throw new Exception('Test CA');
    check410($ca->getValue(C\Uapi::transport()) === $file,'bank-specific CA');
    check410($ca->getValue(new C\SecureJson()) === null,'independent fiscal transport');
    $transport = C\Uapi::transport();
    unlink($file);
    blocked410(function () use ($transport) {
        $transport('GET','https://localhost.invalid/','Bearer fixture',null);
    });
} finally {
    if (file_exists($file)) unlink($file);
    rmdir($storage.'tochka');
    rmdir($storage);
}
