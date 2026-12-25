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
    public function __construct($database) { $this->sql = new mysqli('qadb','root','',$database); }
    public function countAffected() { return $this->sql->affected_rows; }
    public function escape($s) { return $this->sql->real_escape_string($s); }
    public function query($s)
    {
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
        return isset($values[$key]) ? $values[$key] : null;
    }
}
$db = new Fixture410($argv[1]);
$app = new C\Module($db);
$journal = new C\OperationJournal($db,'tochka');
$journal->install();
$journal->install();
$db->query('DELETE FROM test_acquiring_tochka_operations');
$db->query('CREATE TEMPORARY TABLE test_acquiring_order_product AS SELECT 1 order_id, 2 order_product_id, 2 quantity, 1220 total, 0 tax, "QA" name');
$db->query('CREATE TEMPORARY TABLE test_acquiring_order_total AS SELECT 1 order_id,"total" code,1220 value');
$payment = ['customerCode'=>'1234567ab','merchantId'=>'200000000001097','operationId'=>'op1','amount'=>1220,'paymentType'=>'card',
    'status'=>'APPROVED','Order'=>[],'paymentLink'=>'https://example.org/pay'];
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
$dk = new C\DigitalKassa($http,'qa','fixture','fake');
$app->provider = new C\Provider($api,$api,['diagnose'=>$api,'lookup'=>$api,'refund'=>$api,'capture'=>$api],
    ['refund'=>['phases'=>['paid'],'partial'=>true],'capture'=>['phases'=>['held'],'partial'=>false]],new C\CommerceServices($api,$api,$dk,$dk));
$service = new C\Payments($app,$db);
$order = ['order_id'=>1,'store_id'=>0,'email'=>'qa@example.org','currency_value'=>1];
$url = $service->start($order,122000,'https://shop.example.org','https://shop.example.org/return');
check410($url===$payment['paymentLink'],'redirect');
blocked410(function () use ($service,$order) { $service->start($order,122000,'https://shop.example.org','https://shop.example.org/return'); });
$lost = $journal->get(1);
unset($lost['id']);
$lost['busy'] = 'create';
$journal->save($lost);
blocked410(function () use ($service) { $service->sync(1); });
check410(count($docs)===1,'first receipt');
$paid = $service->sync(1);
check410($paid['docs']['advance']['state']==='registered' && count($docs)===1,'GET after timeout');
$history = 0;
$effect = function () use (&$history) { $history++; };
$service->apply($paid,$effect);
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
$db->query('DELETE FROM test_acquiring_tochka_billing_operations');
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
echo json_encode(['requests'=>$requests,'receipts'=>$docs]),"\n";
