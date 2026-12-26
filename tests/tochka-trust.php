<?php
/** Run inside the disposable platform matrix after loading the assembled product. */
use OpenCarter\Tochka\Core as C;

if (PHP_SAPI !== 'cli' || getenv('TOCHKA_DISPOSABLE') !== 'yes' || defined('DIR_STORAGE')) exit(2);
$storage = sys_get_temp_dir().'/tochka-test-'.bin2hex(openssl_random_pseudo_bytes(8)).'/';
if (!mkdir($storage.'tochka',0700,true)) throw new Exception('Test storage');
define('DIR_STORAGE',$storage);

$root=rtrim($storage,'/');
mkdir($root.'/public/system',0700,true);
define('DIR_SYSTEM',$root.'/public/system/');
$localKey=DIR_STORAGE.'.acq_box_sample_0.key';
try {
    $_SERVER['DOCUMENT_ROOT']=$root;
    check410(!C\Credentials::localVaultAvailable('acq_box_sample_0'),'public storage refused');
    $_SERVER['DOCUMENT_ROOT']=$root.'/public';
    $local=new C\CashboxProfiles('sample',$db);
    check410($local->enabled() && !file_exists($localKey),'no key on GET');
    $local->save($db,$db,$initial,false);
    $local=new C\CashboxProfiles('sample',$db);
    check410(count($local->view()['items'])===1 && (fileperms($localKey)&0777)===0600,'local encrypted profiles');
    unlink($localKey);
    check410(!(new C\CashboxProfiles('sample',$db))->enabled() && !file_exists($localKey),'missing local key');
    check410(!(new C\CashboxProfiles('tochka',$db))->enabled(),'no implicit key migration');
} finally {
    if (file_exists($localKey)) unlink($localKey);
    rmdir(DIR_SYSTEM);
    rmdir($root.'/public');
    unset($_SERVER['DOCUMENT_ROOT']);
}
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
