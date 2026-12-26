<?php
use OpenCarter\Tochka\Core as C;
if (PHP_SAPI!=='cli' || getenv('TOCHKA_DISPOSABLE')!=='yes') exit(2);
$db->query('DELETE FROM test_acquiring_tochka_operations_units');
$db->query('INSERT INTO test_acquiring_order VALUES(4,0,"RUB","tochka",1220,1),(5,0,"RUB","tochka",1220,1)');
$db->query('INSERT INTO test_acquiring_order_product VALUES(4,5,1,2,1220,0,"MK"),(5,6,1,2,1220,0,"MK")');
$db->query('ALTER TABLE test_acquiring_product ADD ean VARCHAR(14)');
$db->query('UPDATE test_acquiring_product SET ean="036000291452"');
$db->rules = ['class_1_object'=>'marked'];
$order['order_id'] = 4;
blocked410(function () use ($service,$order) { $service->basket($order,122000); });
putenv('DK_MARKING_AT_REGISTRATION_GROUP=qa');
$app = new C\Module($db);
check410(isset($app->module->fields()['object']['choices']['marked']),'configured group');
$app->provider = new C\Provider($api,$api,['diagnose'=>$api,'lookup'=>$api,'refund'=>$api],
    ['refund'=>['phases'=>['paid'],'partial'=>true]],new C\CommerceServices($api,$api,$dk,$dk,new C\DigitalKassaRegistration()));
$service = new C\Payments($app,$db);
$payment['operationId']='op4';
$payment['status']='APPROVED';
$payment['Order']=[];
$service->start($order,122000,'https://shop.example.org','https://shop.example.org/return');
$service->sync(4);
$advance = end($docs);
check410($advance['items'][0]['type']===32 && !isset($advance['items'][0]['marking']),'advance without code');
$a = "010003600029145221Unit01\x1d93Crypto";
$b = str_replace('Unit01','Unit02',$a);
$demo = $journal->get(4);
$delivery = C\MarkedUnits::bind($demo['items'],[$a."\n".$b],[],'close');
$demo['items'] = $delivery;
class DeniedStation implements C\PrecheckedRegister {
    public function productGtin($id,$code) { return $code; }
    public function handlesIndustryDetails($group) { return true; }
    public function verifySale(array $item,$code) { return false; }
    public function verifyReturn(array $item,$code) { return false; }
}
blocked410(function () use ($demo,$dk) { $dk->compose($demo,'close',new DeniedStation()); });
blocked410(function () use ($demo,$dk) { $dk->compose($demo,'close',null); });
blocked410(function () use ($demo,$dk) { $dk->compose(array_replace($demo,['group'=>'foreign']),'close',new C\DigitalKassaRegistration()); });
$count = count($docs);
foreach (['',$a,$a."\n]d2".$a,$a."\n".str_replace('Crypto','Other',$a),$a."\n".str_replace('1452','2452',$b)] as $bad) {
    blocked410(function () use ($service,$bad) { $service->sync(4,'close',[0=>2],null,'auto',[$bad]); });
}
check410(count($docs)===$count,'invalid scans blocked before submission');
$timeout=true;
blocked410(function () use ($service,$a,$b) { $service->sync(4,'close',[0=>2],null,'auto',[$a."\n".$b]); });
$service->sync(4);
$closed=end($docs);
check410(count($docs)===$count+1 && count($closed['items'])===2 && $closed['items'][1]['marking']===['code'=>$b,'item_status'=>1],'registered units after lost reply');
blocked410(function () use ($service,$b) { $service->sync(4,'refund',[0=>1],null,'delivered',[str_replace('Crypto','Other',$b)]); });
$service->sync(4,'refund',[0=>1],null,'delivered',[$b]);
$payment['status']='REFUNDED_PARTIALLY';
$payment['Order']=[['type'=>'refund','amount'=>610,'orderId'=>'refund4']];
$service->sync(4);
$back=end($docs);
check410($back['type']===2 && $back['items'][0]['marking']===['code'=>$b,'item_status'=>3],'return original code');
check410(strpos(json_encode($journal->get(4)),'Unit02')===false,'redacted completed snapshot');
check410(strpos(json_encode($journal->timeline(4)),'Unit02')===false,'redacted units');
$order['order_id']=5;
$payment['operationId']='op5';
$payment['status']='APPROVED';
$payment['Order']=[];
$service->start($order,122000,'https://shop.example.org','https://shop.example.org/return');
$service->sync(5);
$count=count($docs);
blocked410(function () use ($service,$a) { $service->sync(5,'close',[0=>1],null,'auto',[$a]); });
check410(count($docs)===$count && empty($journal->get(5)['deliveries']),'cross-order replay rollback');
putenv('DK_MARKING_AT_REGISTRATION_GROUP');
blocked410(function () use ($service,$b) { $service->sync(5,'close',[0=>1],null,'auto',[str_replace('Unit02','Unit03',$b)]); });

// A separate register must never result in a second receipt from the bank.
$db->query('INSERT INTO test_acquiring_order VALUES(6,0,"RUB","tochka",1220,1)');
$db->query('INSERT INTO test_acquiring_order_product VALUES(6,7,1,2,1220,0,"QA")');
$db->rules=[];
$params=['login'=>'fixture','password'=>'secret','group'=>'shop','inn'=>'7708806062','email'=>'cash@example.org'];
putenv('TOCHKA_REGISTER=atol');
foreach ($params as $k=>$v) putenv('TOCHKA_REGISTER_'.strtoupper($k).'='.$v);
$app=new C\Module($db);
check410(!$app->available(122000),'register changes require a save');
$db->rules['register_binding']=$app->registerBinding();
check410($app->available(122000) && strpos($app->registerBinding(),'atol:')===0,'direct binding');
class DirectFixture {
    public $posts=0;
    public $key;
    public $uuid='390d820e-25fb-4b9e-9865-69136ed91fab';
    public function request($url,$body,$headers=[]) {
        if (basename($url)==='getToken') return ['token'=>'fixture'];
        if (basename($url)==='sell') {
            $this->posts++;
            $this->key=$body['external_id'];
            return ['uuid'=>$this->uuid,'status'=>'wait'];
        }
        check410(basename($url)===$this->uuid && $body===null,'read only status');
        return ['uuid'=>$this->uuid,'status'=>'done','group_code'=>'shop','external_id'=>$this->key,
            'payload'=>['total'=>1220,'fn_number'=>'9990000000000001','fiscal_document_number'=>111,
            'fiscal_document_attribute'=>'43576123','receipt_datetime'=>'01.02.2026 10:11:12']];
    }
}
$fixture=new DirectFixture();
$direct=(new C\FiscalRegistry())->create('atol',$params,$fixture);
$app->provider=new C\Provider($api,$api,['lookup'=>$api,'diagnose'=>$api],[],new C\CommerceServices($api,$api,$direct,$direct));
$service=new C\Payments($app,$db);
$order['order_id']=6;
$payment['operationId']='op6';
$payment['status']='APPROVED';
$payment['Order']=[];
$service->start($order,122000,'https://shop.example.org','https://shop.example.org/return');
check410(end($posts)==='payments' && !isset($requests[count($requests)-1][1]['Data']['Items']),'bank without receipt');
blocked410(function () use ($service) { $service->sync(6); });
check410($journal->get(6)['docs']['advance']['reference']===$fixture->uuid,'persist before polling');
$service->sync(6);
$service->sync(6);
check410($fixture->posts===1 && $journal->get(6)['docs']['advance']['state']==='registered','exactly one submit');
putenv('TOCHKA_REGISTER');
foreach ($params as $k=>$v) putenv('TOCHKA_REGISTER_'.strtoupper($k));

$db->query("CREATE TEMPORARY TABLE ".DB_PREFIX."setting (store_id int,code varchar(64),`key` varchar(64),value text,serialized int)");
putenv('ACQUIRING_VAULT_KEY='.str_repeat('q',40));
$box=new C\CashboxProfiles('tochka',$db);
$initial=['operation'=>'create','provider'=>'ferma','title'=>'QA','login'=>'api-user','inn'=>'7708806062','password'=>'secret-check','revision'=>$box->revision()];
$box->save($db,$db,$initial,true);
blocked410(function () use ($box,$db,$initial) { $box->save($db,$db,$initial,true); });
$box=new C\CashboxProfiles('tochka',$db);
check410(strpos($db->query("SELECT value FROM ".DB_PREFIX."setting")->row['value'],'secret-check')===false && strpos(json_encode($box->view()),'api-user')===false,'encrypted only');
$ids=array_keys($box->view()['items']);
$activate=['operation'=>'activate','profile'=>$ids[0],'revision'=>$box->revision()];
blocked410(function () use ($box,$db,$activate) { $box->save($db,$db,$activate,true); });
$box->save($db,$db,$activate,false);
$merchant=new C\Module($db);
$group=$merchant->provider->services()->port('receiptComposer')->group();
check410(strpos($group,'ferma:')===0 && !$merchant->provider->services()->supports('marking'),'explicit marking only');
$merchant->cashboxes->save($db,$db,['operation'=>'activate','profile'=>'','revision'=>$merchant->cashboxes->revision()],false);
$merchant=new C\Module($db);
check410($merchant->forOrder(['route'=>'advance','group'=>$group])->services()->port('receiptComposer')->group()===$group,'historical binding');
putenv('ACQUIRING_VAULT_KEY');
$box=new C\CashboxProfiles('tochka',$db);
check410(!$box->view()['valid'] && !$box->resolve($merchant->provider)->services()->supports('receiptComposer'),'lost vault key');
$narrow=new C\CashboxProfiles('other',$db,['operators'=>['ferma'],'direct'=>['sale'],'marking'=>true]);
check410(array_keys($narrow->view()['accounts'])===['ferma'] && !$narrow->view()['accounts']['ferma']['marking'],'operator scope and sale-only policy');
