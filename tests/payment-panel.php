<?php
use OpenCarter\Tochka\Core as C;
define('VERSION','3.0.3.7');
if (PHP_SAPI!=="cli") exit(2);
$lib=$argv[1];
require $lib.'/Module.php';
class Config {
    public function get($name) {return null;}
}
putenv('DK_GROUP=demo');putenv('DK_LOGIN=demo');putenv('DK_PASSWORD=demo');
$lost=isset($argv[2]) && $argv[2]==='recover';
if ($lost) {
    foreach ([''=>'cloud','_INN'=>'7708806062','_LOGIN'=>'example','_PASSWORD'=>'privateFixture'] as $suffix=>$value) {
        putenv('TOCHKA_REGISTER'.$suffix.'='.$value);
    }
} elseif (isset($argv[2])) putenv("DK_MARKING_AT_REGISTRATION_GROUP=demo");
if (isset($argv[2]) && $argv[2]==='vault') {
    putenv('ACQUIRING_VAULT_KEY='.str_repeat('x',40));
    foreach (['DK_GROUP','DK_LOGIN','DK_PASSWORD','DK_MARKING_AT_REGISTRATION_GROUP'] as $name) putenv($name);
}
$app=new C\Module(new Config());
$profile=$app->profile;
$profile["toolbar"]=true;
$profile['active']='transactions';
if (isset($argv[2]) && $argv[2]==='vault') {
    $profile['vault']=$app->cashboxes->view();
    $profile['active']='fiscal';
}
if (getenv('ACQ_TEST_ISSUES')) {
    $profile['issues']=$app->module->settingsIssues([$app->prefix.'status'=>'1',$app->prefix.'enable_checkout'=>'1'],$app->prefix,[]);
}
$profile['fixed']=true;
$profile['notice']='';
$scan=isset($argv[2]) && !$lost;
$row=['order'=>42012,'amount'=>122000,'returned'=>0,'phase'=>'paid','fingerprint'=>'ok','rev'=>4,'route'=>$scan?'advance':'bank',
'items'=>[['type'=>$scan?'marked':'goods','price'=>61000,'quantity'=>2,'name'=>'Крем для рук','gtin'=>'00036000291452']]];
if ($scan) $row['docs']=['advance'=>['state'=>'registered','number'=>'524']];
if ($lost) {
    $row['route']='sale';
    $row['ref']='QA123';
    $row['docs']=['sale'=>['state'=>'pending','tracked'=>true]];
}
$panels=C\Workspace::panels($app->module,[
'checks'=>['Код и точка'=>false,'Ключ планировщика'=>false,'Статус заказа'=>false],'connection'=>'Вставьте ключ API и нажмите «Найти точки».','commands'=>['discover'=>1,'registry'=>1,'sync'=>1],
'guide'=>$profile['guide'],'orders'=>1,'id'=>42012,'row'=>$row,'recent'=>[$row,['order'=>42011,'amount'=>268000],['order'=>42010,'amount'=>79400]],'reason'=>'',
'day'=>'2026-12-24','report'=>[],'events'=>[],'actions'=>['refund'=>!$lost,'close'=>$scan,'capture'=>false],'log'=>[]],'/admin');
$dir=getenv('OC3_ROOT').'/admin/view';
echo '<!doctype html><html lang="ru"><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
foreach (['bootstrap','stylesheet','fork-awesome'] as $name) echo '<link rel="stylesheet" href="file://'.$dir.'/stylesheet/'.$name.'.css">';
echo '<script src="file://'.$dir.'/javascript/jquery/jquery-2.1.1.min.js"></script><body>';
echo C\Panel::render($lib,$profile,$app->module,$app->prefix,$app->values,'/admin','','',true,$panels);
