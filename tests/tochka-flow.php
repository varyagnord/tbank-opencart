<?php
/** Disposable internal QA network only. No HTTP access, bank credentials or live receipts. */
use OpenCarter\Tochka\Core as C;
if (PHP_SAPI!=='cli' || getenv('TOCHKA_DISPOSABLE')!=='yes' || !preg_match('/^qa(21|56|74|3|4)$/D',$argv[1])) exit(2);
date_default_timezone_set('Europe/Moscow');
define('VERSION',$argv[2]);
define('DB_PREFIX','test_acquiring_');
putenv('TOCHKA_TOKEN=fixture');
putenv('DK_GROUP=qa');
require $argv[3].'/Module.php';

function check410($condition,$name)
{
    if (!$condition) throw new Exception($name);
}
function blocked410($call)
{
    try { $call(); } catch (DomainException $ok) { return; }
    throw new Exception('Missing guard');
}
class Fixture410
{
    public $sql;
    public $rules = [];
    public function set($key,$value) { $this->rules[$key]=$value; }
    public $failAudit = false;
    public function __construct($database) { $this->sql = new mysqli('qadb','root','',$database); }
    public function countAffected() { return $this->sql->affected_rows; }
    public function escape($s) { return $this->sql->real_escape_string($s); }
    public function query($s)
    {
        if ($this->failAudit && strpos($s,'INSERT INTO test_acquiring_tochka_operations_events')===0) {
            throw new DomainException('audit unavailable');
        }
        $r = $this->sql->query($s);
        if (!$r) throw new Exception($this->sql->error);
        if ($r===true) return;
        $rows = [];
        while ($row = $r->fetch_assoc()) $rows[] = $row;
        return (object)['rows'=>$rows,'num_rows'=>count($rows),'row'=>$rows ? $rows[0] : []];
    }
    public function get($key)
    {
        $values = ['client_code'=>'1234567ab','retailer'=>'200000000001097','status'=>1,'checked'=>1,'paid'=>2,'fiscal'=>'advance'];
        $key = preg_replace('/^(payment_)?tochka_/','',$key);
        if (isset($this->rules[$key])) return $this->rules[$key];
        return isset($values[$key]) ? $values[$key] : null;
    }
}
$db = new Fixture410($argv[1]);
class EmptySettings {
    public function has($key) { return false; }
    public function get($key) { return ''; }
}
$empty = new C\Module(new EmptySettings());
define('DB_PASSWORD','synthetic-test-database-password');
blocked410(function() use ($db) { C\BankAccess::candidate($db,'a.b.c'); });
putenv('TOCHKA_TOKEN');
$credential=C\BankAccess::candidate($db,'Bearer fixture.test.value');
check410($credential==='fixture.test.value','JWT input');
$cipher=C\BankAccess::seal($db,$credential);
check410(strpos($cipher,$credential)===false,'encrypted key');
$db->set('api_cipher',$cipher);
check410(C\BankAccess::candidate($db,'')===$credential,'blank input keeps key');
blocked410(function() use ($db) { C\BankAccess::candidate($db,'bad'); });
$companies=new C\Uapi(function($verb,$url,$auth,$body){
    check410($verb==='GET' && $url==='https://enter.tochka.com/uapi/open-banking/v1.0/customers' && $body===null && $auth==='Bearer fixture.test.value','company request');
    return [200,['Data'=>['Customer'=>[
        ['customerCode'=>'012345678','customerType'=>'Business','shortName'=>'Shop'],
        ['customerCode'=>'123456789','customerType'=>'Personal'],
        ['customerCode'=>'987654321','customerType'=>'Business']
    ]]]];
},'','',$credential);
check410(count($companies->companies())===2 && isset($companies->companies()['012345678']),'business companies only');
$rejected=new C\Uapi(function(){return [403,[]];},'123456789','',$credential);
blocked410(function() use ($rejected){$rejected->retailers();});
blocked410(function() use ($rejected){$rejected->companies();});
check410(C\BankAccess::read($db)===$credential,'failed lookup preserves key');
$db->set('config_store_id',3);
check410(C\BankAccess::read($db)==='','store isolation');
unset($db->rules['api_cipher'],$db->rules['config_store_id']);
putenv('TOCHKA_TOKEN=fixture');
check410($empty->value('fiscal')==='bank' && $empty->value('channel')==='card','fresh settings');
putenv('DK_LOGIN');
putenv('DK_PASSWORD');
$app = new C\Module($db);
$fields = $app->module->fields();
check410(!isset($fields['timezone']) && array_keys($fields['fiscal']['choices'])===['bank'], 'missing cash register');
check410(!$app->module->allows('close') && !$app->available(122000), 'disabled fiscal route');
try {
    $app->module->normalize($app->values,$app->prefix);
    throw new Exception('forged fiscal route accepted');
} catch (InvalidArgumentException $expected) {
    check410($expected->getMessage()==='Чеки','unexpected validation error');
}
putenv('DK_LOGIN=fixture');
putenv('DK_PASSWORD=fixture');
$app = new C\Module($db);
check410(C\ProductActivation::MODULE==='tochka_acquiring' && $app->available(122000),'existing payment before first save');
$db->rules['activation_receipt']='not-a-proof';
check410(!(new C\Module($db))->available(122000),'invalid activation blocks new payments');
$db->rules['activation_receipt']='';
$disabled=new C\Module($db);
$disabled->values[$disabled->prefix.'status']=0;
$disabled->prepareActivation();
check410($disabled->values[$disabled->prefix.'activation_receipt']==='' && !$disabled->activated(),'disabled without grant');
unset($db->rules['activation_receipt']);
check410($app->module->allows('close') && isset($app->module->fields()['timezone']), 'connected register');
check410(!$app->module->allows('unknown') && $app->module->allows('registry'), 'admin commands');
$invalid = $app->values;
$invalid[$app->prefix.'channel'] = 'sbp';
$invalid[$app->prefix.'flow'] = 'hold';
try {
    $app->module->normalize($invalid,$app->prefix);
    throw new Exception('invalid hold');
} catch (InvalidArgumentException $expected) {
    check410($expected->getMessage()==='Списание','expected channel rule');
}
$journal = new C\OperationJournal($db,'tochka');
$journal->install();
$journal->install();
foreach (['operations','operations_movements','operations_events','operations_inbox'] as $table) $db->query('DELETE FROM test_acquiring_tochka_'.$table);
$db->query('DELETE FROM test_acquiring_acquiring_owner');
$db->query('CREATE TEMPORARY TABLE test_acquiring_order AS SELECT 1 order_id,0 store_id,"RUB" currency_code,"tochka" payment_code,1220 total,1 currency_value');
$db->query('INSERT INTO test_acquiring_order VALUES(2,0,"RUB","tochka",1220,1)');
$db->query('CREATE TEMPORARY TABLE test_acquiring_order_option (order_id INT,order_option_id INT)');
$db->query('CREATE TEMPORARY TABLE test_acquiring_order_product AS SELECT 1 order_id, 2 order_product_id, 1 product_id, 2 quantity, 1220 total, 0 tax, "QA" name');
$db->query('CREATE TEMPORARY TABLE test_acquiring_product AS SELECT 1 product_id,1 tax_class_id');
$db->query('CREATE TEMPORARY TABLE test_acquiring_order_total AS SELECT 1 order_id,1 order_total_id,"total" code,1220 value');
$payment = ['customerCode'=>'1234567ab','merchantId'=>'200000000001097','operationId'=>'op1','amount'=>1220,'paymentType'=>'card',
    'status'=>'APPROVED','paidAt'=>'2026-01-01T22:30:00+03:00','Order'=>[],'paymentLink'=>'https://example.org/pay'];
$posts = [];
$requests = [];
$docs = [];
$timeout = true;
$http = function ($method,$url,$auth,$body) use (&$payment,&$posts,&$requests,&$docs,&$timeout) {
    $path = basename(parse_url($url,PHP_URL_PATH));
    if ($method==='POST') $posts[] = $path;
    if (strpos($url,'digitalkassa.ru')!==false) {
        if ($method==='POST') {
            $docs[] = $body;
            if ($timeout) { $timeout=false; throw new DomainException('timeout'); }
        }
        return [200,['doc'=>['reg_time'=>'2026-03-01T10:00:00','fiscal_num'=>123,'fiscal_sign'=>123456],'cashbox'=>['fn_num'=>'9999999999999999']]];
    }
    if ($method==='POST') $requests[] = [substr($url,strpos($url,'/acquiring/')),$body];
    if ($path==='retailers') $data = ['Retailer'=>[['merchantId'=>'200000000001097','status'=>'REG','isActive'=>true,'paymentModes'=>['card']]]];
    elseif (in_array($path,['payments','payments_with_receipt'],true) && $body) {
        $payment['paymentLinkId'] = $body['Data']['paymentLinkId'];
        $data = $payment;
    } elseif ($path==='status') $data = ['status'=>'Active'];
    elseif ($path==='subscriptions_with_receipt') $data = ['amount'=>1220,'operationId'=>$body['Data']['paymentLinkId'],'paymentLink'=>'https://example.org/sub'];
    elseif ($path==='registry') $data = ['Registry'=>[['payments'=>[$payment+['commission'=>20,'enrollmentAmount'=>1200,'number'=>1,'time'=>'12:00']]]]];
    else $data = ['Operation'=>[['operationId'=>'unrelated'],$payment]];
    return [200,['Data'=>$data]];
};
$api = new C\Uapi($http,'1234567ab','200000000001097','fake');
check410(count($api->retailers())===1,'retailer discovery');
$options = C\Uapi::options($api->diagnose());
$app->checkOptions($options);
$scoped = $app->module->restricted($options);
check410(array_keys($scoped->fields()['channel']['choices'])===['card'],'terminal contract');
check410(array_keys($scoped->fields()['fiscal']['choices'])===['sale','advance'],'external receipts');
check410(!$scoped->restricted(['channel'=>['sbp','unsupported']])->fields()['channel']['choices'],'scope cannot grant');
$forged = $app->values;
$forged[$app->prefix.'channel'] = 'sbp';
try {
    $scoped->normalize($forged,$app->prefix);
    throw new Exception('forged terminal channel');
} catch (InvalidArgumentException $expected) {
    check410($expected->getMessage()==='Способ оплаты','verified channel restriction');
}
blocked410(function () use ($app) { $app->checkOptions(['channel'=>['card'],'fiscal'=>['bank']]); });
$dk = new C\DigitalKassa($http,'qa','fixture','fake');
$app->provider = new C\Provider($api,$api,['diagnose'=>$api,'lookup'=>$api,'refund'=>$api,'capture'=>$api],
    ['refund'=>['phases'=>['paid'],'partial'=>true],'capture'=>['phases'=>['held'],'partial'=>false]],new C\CommerceServices($api,$api,$dk,$dk));
$service = new C\Payments($app,$db);
$order = ['order_id'=>1,'store_id'=>0,'email'=>'qa@example.org','currency_value'=>1];
$url = $service->start($order,122000,'https://shop.example.org','https://shop.example.org/return');
check410($url===$payment['paymentLink'],'redirect');
blocked410(function () use ($service,$order) { $service->start($order,122000,'https://shop.example.org','https://shop.example.org/return'); });
$lost = $journal->get(1);
check410($journal->hasOpenProfile($app->identity()),'guard profile switch');
$journal->wake($lost,'test');
$journal->wake($lost,'test');
check410($db->query('SELECT * FROM test_acquiring_tochka_operations_inbox')->num_rows===1,'duplicate webhook');
$db->query('UPDATE test_acquiring_order_product SET name="QB"');
blocked410(function () use ($service) { $service->sync(1); });
check410(!$docs,'changed basket must not issue receipt');
$db->query('UPDATE test_acquiring_order_product SET name="QA"');
unset($lost['id']);
$lost['busy'] = 'create';
$journal->save($lost);
blocked410(function () use ($service) { $service->sync(1); });
check410(count($docs)===1,'first receipt');
$paid = $service->sync(1);
check410($paid['docs']['advance']['state']==='registered' && count($docs)===1,'GET after timeout');
$history = 0;
$effect = function () use (&$history) { $history++; };
blocked410(function () use ($service,$paid,$effect) {
    $service->apply($paid,function ($row) use ($effect) { $effect(); throw new DomainException('process stopped'); });
});
$interrupted = $journal->get(1);
blocked410(function () use ($service,$interrupted,$effect) { $service->apply($interrupted,$effect,function () { return false; }); });
$service->apply($interrupted,$effect,function () { return true; });
check410($journal->get(1)['applied']==='done','recover history marker');
blocked410(function () use ($service,$paid,$effect) { $service->apply($paid,$effect); });
check410($history===1,'duplicate history');
$service->sync(1,'close',[0=>1]);
$service->sync(1,'close',[0=>1]);
blocked410(function () use ($service) { $service->sync(1,'close',[0=>1]); });
check410(count($docs)===3 && $docs[1]['amount']===['prepayment'=>610] && $docs[2]['amount']===$docs[1]['amount'],'split offset');
$service->sync(1,'refund',[0=>1]);
blocked410(function () use ($service) { $service->sync(1,'refund',[0=>1]); });
$payment['status'] = 'REFUNDED_PARTIALLY';
$movement = ['type'=>'refund','amount'=>610,'orderId'=>'refund1'];
$payment['Order'] = [$movement,$movement];
$row = $service->sync(1);
check410($row['returned']===61000 && count($docs)===4 && $docs[3]['type']===2,'duplicate movement');
blocked410(function () use ($service) { $service->sync(1,'refund',[0=>1]); });
$payment['Order'][1]['amount'] = 1;
blocked410(function () use ($service) { $service->sync(1); });
$payment['merchantId'] = 'invalid';
blocked410(function () use ($service) { $service->sync(1); });
check410(count(array_keys($posts,'refund'))===1,'single refund');
check410($journal->expected($app->identity(),'2026-01-01')===['op1'=>122000],'independent settlement snapshot');
$rows = $api->settlements('2026-01-01');
check410(C\Reconciliation::compare(['op1'=>122000],$rows)===['op1'=>'matched'],'report');
check410(C\Reconciliation::compare([],array_merge($rows,$rows))===['op1'=>'duplicate'],'duplicate report');
blocked410(function () use ($api) { $api->capture(new C\Adjustment('op1',200)); });
$plan = ['mode'=>'merchant','active'=>true,'consent'=>'consent1','amount'=>1000,'next'=>1,'due'=>time(),'id'=>'op1'];
$claim = function () { static $once = true; $result=$once; $once=false; return $result; };
C\BillingCycle::run($api,$plan,1,$claim);
blocked410(function () use ($api,$plan,$claim) { C\BillingCycle::run($api,$plan,1,$claim); });
blocked410(function () use ($api,$plan) { C\BillingCycle::run($api,$plan+['revoked'=>true],1,function () { return true; }); });
$subscription = array_replace($row,['route'=>'bank','billing'=>'merchant','consent'=>'consent1']);
$api->subscribe($subscription);
$api->subscribe(array_replace($subscription,['billing'=>'bank','schedule'=>['period'=>'Month','trancheCount'=>12]]));
$payment['merchantId'] = '200000000001097';
$api->create($subscription);
blocked410(function () use ($api,$subscription) { $api->create(array_replace($subscription,['mode'=>'sbp','hold'=>true])); });
blocked410(function () use ($row) { C\ReceiptPlan::total([$row['items'][0]+['marked'=>true]]); });
$db->query('UPDATE test_acquiring_tochka_operations SET due_at=UTC_TIMESTAMP()');
check410($journal->claimDue()===1 && !$journal->claimDue(),'exclusive worker');
$ledger = $app->billing($db);
$ledger->install();
$db->query('DELETE FROM test_acquiring_tochka_billing_proofs');
$db->query('DELETE FROM test_acquiring_tochka_billing_operations');
$db->query('DELETE FROM test_acquiring_tochka_billing_operations_events');
$subscription['ref'] = 'submerchant';
$ledger->enroll(10,$subscription,'v1',time()+120);
blocked410(function () use ($ledger) { $ledger->run(10,1); });
$plans = new C\OperationJournal($db,'tochka_billing');
$agreement = $plans->get(10);
$agreement['due'] = time()-10;
$plans->save($agreement);
$ledger->run(10,1);
blocked410(function () use ($ledger) { $ledger->run(10,1); });
blocked410(function () use ($ledger) { $ledger->settle(10,1,'p1',100,'receipt1',time()+1); });
$ledger->settle(10,1,'p1',122000,'receipt1',time()-1);
$ledger->revoke(10);
check410($ledger->refresh(10)==='Active','upstream can stay active');
$stored = (new C\OperationJournal($db,'tochka_billing'))->get(10);
check410(!$stored['active'] && $stored['revoked'],'revoked locally');
blocked410(function () use ($ledger) { $ledger->run(10,2); });
$subscription['ref'] = 'subbank';
$subscription['billing'] = 'bank';
$subscription['schedule'] = ['period'=>'Month','trancheCount'=>2];
$ledger->enroll(11,$subscription,'v1',time()+120);
blocked410(function () use ($ledger) { $ledger->revoke(11); });
$ledger->revoke(11);
check410(count(array_keys($posts,'status'))===1,'cancel once');
$payment['status'] = 'AUTHORIZED';
$payment['Order'] = [];
$payment['operationId'] = 'op2';
$payment['paymentLinkId'] = 'second';
$second = ['order'=>2,'owner'=>$app->identity(),'ref'=>'second','id'=>'op2','phase'=>'pending','busy'=>'',
    'amount'=>122000,'hold'=>true,'mode'=>'card','returned'=>0,'group'=>'qa','route'=>'advance',
    'email'=>'buyer@example.org','site'=>'https://shop.example.org','items'=>$row['items'],'tax'=>'osn'];
$second['fingerprint'] = $service->fingerprint(2,0,122000);
$second['store'] = 0;
$journal->save($second);
$service->sync(2,'capture');
blocked410(function () use ($service) { $service->sync(2,'capture'); });
$payment['status'] = 'APPROVED';
$service->sync(2);
check410(count(array_keys($posts,'capture'))===1,'capture once');
$service->sync(2,'refund',[0=>1]);
$payment['status'] = 'REFUNDED_PARTIALLY';
$payment['Order'] = [$movement];
$part = $service->sync(2);
check410($part['refund']['kind']==='returnAdvance','return unused');
blocked410(function () use ($service) { $service->sync(2,'close',[0=>2]); });
$part = $service->sync(2,'close',[0=>1]);
check410($part['deliveries']['close0']['amount']===61000,'offset remaining');
$events = $journal->timeline(1);
check410(count($events)>5 && strpos(json_encode($events),'example.org')===false,'redacted audit');
$split = ['route'=>'advance','delivered'=>[0=>1],'items'=>[['quantity'=>2]]];
check410(C\Fulfilment::refundKind($split,[0=>1],'waiting')==='returnAdvance','return waiting');
check410(C\Fulfilment::refundKind($split,[0=>1],'delivered')==='return','return delivered');
blocked410(function () use ($split) { C\Fulfilment::refundKind($split,[0=>1],'auto'); });
blocked410(function () use ($split) { C\Fulfilment::refundKind($split,[0=>2],'delivered'); });
$journal->postpone(1,1);
check410($journal->get(1)['rev']===(int)$events[0]['rev'],'stale lease');
$old = $journal->get(1);
$old['settled'] = false;
$journal->save($old,'recovery');
for ($i=0;$i<10;$i++) $journal->postpone(1,$journal->get(1)['rev']);
check410($db->query('SELECT due_at FROM test_acquiring_tochka_operations WHERE order_id=1')->row['due_at']===null,'manual review after repeated failures');
$db->query('INSERT INTO test_acquiring_order VALUES(3,0,"RUB","tochka",1220,1)');
$db->query('INSERT INTO test_acquiring_order_product VALUES(3,3,1,2,1220,0,"QA")');
$order['order_id'] = 3;
$payment['status'] = 'CREATED';
$payment['Order'] = [];
$payment['operationId'] = 'expired3';
$service->start($order,122000,'https://shop.example.org','https://shop.example.org/return');
$first = $journal->get(3);
blocked410(function () use ($service,$order) { $service->start($order,122000,'https://shop.example.org','https://shop.example.org/return'); });
$payment['status'] = 'EXPIRED';
$service->sync(3);
$payment['status'] = 'CREATED';
$payment['operationId'] = 'new3';
$service->start($order,122000,'https://shop.example.org','https://shop.example.org/return');
check410($journal->get(3)['ref']!==$first['ref'] && count($journal->timeline(3))===5,'new attempt only after expiration');
blocked410(function () use ($journal,$first) { $journal->save($first); });
$current = $journal->get(3);
$db->failAudit = true;
blocked410(function () use ($journal,$current) { $journal->save($current,'rollback'); });
$db->failAudit = false;
check410($journal->get(3)===$current && count($journal->timeline(3))===5,'atomic journal rollback');
$db->query('INSERT INTO test_acquiring_product VALUES(2,2)');
$db->query('INSERT INTO test_acquiring_order_product VALUES(3,4,2,1,100,0,"QC")');
$db->rules = ['class_2_vat'=>'vat22','class_2_object'=>'service'];
$basket = $service->basket($order,132000);
check410($basket[0]['vat']==='none' && $basket[1]['vat']==='vat22' && $basket[1]['type']==='service','mixed rates');
$body = C\DigitalKassa::document(['email'=>'qa@example.org','site'=>'https://shop.example.org','items'=>$basket,
    'amount'=>132000,'tax'=>'osn'],'advance');
check410($body['items'][0]['vat']===6 && $body['items'][1]['vat']===12,'mixed advance VAT');
$docs[] = $body;
$db->rules['class_2_object']='blocked';
blocked410(function () use ($service,$order) { $service->basket($order,132000); });
$expected = $reported = [];
for ($i=0;$i<10000;$i++) {
    $expected['movement'.$i] = $i+1;
    $reported[] = ['id'=>'movement'.$i,'amount'=>$i+1];
}
$counts = array_count_values(C\Reconciliation::compare($expected,$reported));
check410($counts===['matched'=>10000],'large report');
require __DIR__.'/tochka-units.php';
require __DIR__.'/tochka-trust.php';
echo json_encode(['requests'=>$requests,'receipts'=>$docs]),"\n";
