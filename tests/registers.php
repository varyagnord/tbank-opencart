<?php
use OpenCarter\Acquiring\Core as C;
$lib=(getenv('TBANK_TEST_UPLOAD') ?: dirname(__DIR__).'/upload').'/system/library/tbank/';
require_once $lib.'Core/Provider.php';
require_once $lib.'Application/Registers.php';
function registerAssert($ok,$label) { if (!$ok) throw new Exception($label); }
function mustReject($task) {
    try { $task(); } catch (DomainException $ok) { return; }
    throw new Exception('Invalid receipt accepted');
}
class RegisterHttpFixture {
    public $answers=[];
    public $calls=[];
    function request($url,$payload,$headers=[]) {
        $this->calls[]=[$url,$payload,$headers];
        if (!$this->answers) throw new Exception('Unexpected request '.$url);
        $reply=array_shift($this->answers);
        if ($reply===false) throw new DomainException('timeout');
        return $reply;
    }
}
$registry=new C\FiscalRegistry();
$uuid='390d820e-25fb-4b9e-9865-69136ed91fab';
$cfg=['login'=>'fixture','password'=>'secret','group'=>'shop','inn'=>'7708806062','email'=>'cash@example.org'];
$http=new RegisterHttpFixture();
foreach (['atol','evotor','cloud','ferma','komtet','business'] as $name) {
    registerAssert(C\MarkingProviders::create(['provider'=>$name]+$cfg,$http) instanceof C\MarkingProvider,'missing adapter');
}
mustReject(function () use ($registry,$cfg,$http) { $registry->create('unknown',$cfg,$http); });
$mark="010003600029145221Unit01\x1d93Crypto";
foreach (['atol','evotor','cloud'] as $name) {
    $cloud=$name==='cloud';
    $http=new RegisterHttpFixture();
    $register=$registry->create($name,$cfg,$http);
    $services=new C\CommerceServices(null,null,$register,$register);
    $unit=['type'=>'goods','name'=>'Пример','vat'=>'vat22','price'=>12099,'quantity'=>2];
    $sale=['group'=>$register->group(),'ref'=>'Q1','site'=>'https://shop.example.org','timezone'=>2,
        'email'=>'buyer@example.org','amount'=>24198,'tax'=>'osn','items'=>[$unit]];
    foreach (['sale','advance','close','return','returnAdvance'] as $kind) {
        $data=$register->compose($sale,$kind,null);
        $advance=in_array($kind,['advance','returnAdvance'],true);
        $refund=in_array($kind,['return','returnAdvance'],true);
        $offset=$kind==='close';
        if ($cloud) {
            $r=$data['CustomerReceipt'];
            registerAssert($data['Type']===($refund?'IncomeReturn':'Income') && $r['Items'][0]['Vat']===($advance?122:22)
                && $r['Items'][0]['Method']===($advance?1:4) && $r['Amounts']===[($offset?'AdvancePayment':'Electronic')=>241.98],'cloud mapping');
        } else {
            $r=$data['receipt'];
            registerAssert($data['operation']===($refund?'sell_refund':'sell') && $r['items'][0]['vat']['type']===($advance?'vat122':'vat22')
                && $r['items'][0]['payment_method']===($advance?'full_prepayment':'full_payment')
                && $r['payments']===[['type'=>$offset?2:1,'sum'=>241.98]],'pos mapping');
        }
    }
    mustReject(function () use ($register,$sale) { $register->compose(['amount'=>1]+$sale,'sale',null); });
    mustReject(function () use ($register,$sale) { $register->compose(['group'=>'different']+$sale,'sale',null); });
    $row=$sale;
    $row['failure']=9;
    $events=[];
    $save=function (&$row,$event) use (&$events) { $events[]=$event; };
    $check=function () {};
    $submitted=$cloud ? ['Success'=>true,'Model'=>['Id'=>$uuid]] : ['uuid'=>$uuid,'status'=>'wait'];
    $http->answers=$cloud ? [$submitted] : [['token'=>'sample'],$submitted];
    mustReject(function () use ($services,&$row,$sale,$save,$check) {
        C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check);
    });
    registerAssert(!isset($row['failure']),'valid pending receipt resumes polling');
    registerAssert($events===['receipt_queued','receipt_pending'] && $row['docs']['sale']['reference']===$uuid,'persist remote reference');
    $call=end($http->calls);
    if ($cloud) {
        registerAssert($call[1]['InvoiceId']==='Q1sale' && in_array('X-Request-ID: Q1sale',$call[2]),'cloud idempotency');
    } else {
        registerAssert($call[1]['external_id']==='Q1sale' && $call[2]===['Token: sample'] && strpos($call[0],'/shop/sell')!==false,'v5 endpoint');
    }
    $processed=['Success'=>true,'Model'=>'Processed'];
    $proof=$cloud ? ['Success'=>true,'Model'=>['AdditionalData'=>['Id'=>$uuid,'InvoiceId'=>'Q1sale','Type'=>'Income',
        'OrganizationInn'=>$cfg['inn'],'DocumentNumber'=>124,'FiscalSign'=>'9012','FiscalNumber'=>'9999078902013061',
        'DateTime'=>'2026-01-05T11:00:00','Amount'=>241.98]]] :
        ['uuid'=>$uuid,'status'=>'done','external_id'=>'Q1sale','group_code'=>'shop','payload'=>['total'=>241.98,
            'fiscal_document_number'=>124,'fn_number'=>'9999078902013061','fiscal_document_attribute'=>9012,'receipt_datetime'=>'05.01.2026 11:00:00']];
    foreach ([['other',24198],['Q1sale',12099]] as $wrong) {
        $http->answers=$cloud ? [$processed,$proof] : [$proof];
        mustReject(function () use ($register,$uuid,$wrong) { $register->lookup($wrong[0],$uuid,'sale',$wrong[1]); });
    }
    $http->answers=$cloud ? [$processed,$proof] : [$proof];
    C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check);
    C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check);
    registerAssert($row['docs']['sale']['number']==='124' && count($events)===3,'registered once');
    $http->answers=$cloud ? [['Success'=>true,'Model'=>'Error']] : [['uuid'=>$uuid,'status'=>'fail','external_id'=>'Q1sale','group_code'=>'shop']];
    registerAssert($register->lookup('Q1sale',$uuid,'sale',24198)['state']==='failed','rejected document');
    if (!$cloud) {
        $fresh=$registry->create($name,$cfg,$http);
        $freshServices=new C\CommerceServices(null,null,$fresh,$fresh);
        $before=$sale;
        $http->answers=[false];
        mustReject(function () use ($freshServices,&$before,$sale,$save,$check) {
            C\FiscalWorkflow::process($freshServices,$before,'sale',$sale,'sale',$save,$check);
        });
        registerAssert(!isset($before['docs']),'token failure must not create an uncertain submission');
    }
    $row=$sale;
    $row['docs']['sale']=['state'=>'pending','reference'=>$uuid,'started'=>time()-1801];
    if ($cloud) {
        $http->answers=[['Success'=>true,'Model'=>'FutureState']];
        mustReject(function () use ($register,$uuid) { $register->lookup('Q1sale',$uuid,'sale',24198); });
    }
    $http->answers=$cloud ? [['Success'=>true,'Model'=>'Queued']] : [['uuid'=>$uuid,'status'=>'wait']];
    mustReject(function () use ($services,&$row,$sale,$save,$check) { C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check); });
    registerAssert($row['receiptReview']==='sale' && end($events)==='receipt_review','late receipt review');
    $http->answers=$cloud ? [$processed,$proof] : [$proof];
    C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check);
    registerAssert(!isset($row['receiptReview']) && $row['docs']['sale']['state']==='registered','manual recovery');
    $row=$sale;
    $http->answers=[false];
    mustReject(function () use ($services,&$row,$sale,$save,$check) { C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check); });
    mustReject(function () use ($services,&$row,$sale,$save,$check) { C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check); });
    $http->answers=$cloud ? [$processed,$proof] : [$proof];
    C\FiscalWorkflow::process($services,$row,'sale',$sale,'sale',$save,$check,$uuid);
    registerAssert($row['docs']['sale']['state']==='registered','recover by ID');
    $station=new C\ScanStation($register->group(),['provider'=>$name]+$cfg,$http);
    $marked=['items'=>[['type'=>'marked','quantity'=>1,'codes'=>[$mark],'gtin'=>'00036000291452']+$unit],'amount'=>12099]+$sale;
    $ts=time().'000';
    if ($cloud) {
        $http->answers=[['Success'=>true,'IsValid'=>true,'IndustryRequisite'=>['Code'=>'030','DocumentDate'=>'2023-11-21',
            'DocumentNumber'=>'1944','RequisiteValue'=>'UUID='.$uuid.'&Time='.$ts]]];
    } elseif ($name==='atol') {
        $http->answers=[['token'=>'test'],['result'=>[['code'=>0,'req_id'=>$uuid,'req_timestamp'=>$ts,'is_checked_offline'=>false,
            'codes'=>[['cis'=>$mark,'can_be_sold'=>true,'sold'=>false]]]]]];
    } else {
        $http->answers=[['token'=>'test'],['uuid'=>$uuid,'status'=>'wait'],['uuid'=>$uuid,'status'=>'done',
            'payload'=>['codesResponse'=>[['allowed'=>true,'code'=>0,'reqId'=>$uuid,'reqTimestamp'=>$ts,'isCheckedOffline'=>false]]]]];
    }
    $out=$register->compose($marked,'close',$station);
    $back=$register->compose($marked,'return',$station);
    if ($cloud) {
        $line=$out['CustomerReceipt']['Items'][0];
        registerAssert($line['RawMarkCode']===$mark && $line['Object']===33 && $line['IndustryRequisiteCollection'][0]['Code']==='030'
            && $back['CustomerReceipt']['Items'][0]['ExpectedMarkItemStatus']===3,'cloud mark');
    } else {
        $line=$out['receipt']['items'][0];
        registerAssert($line['mark_code']['gs1m']===base64_encode($mark) && $line['payment_object']===33
            && $line['sectoral_item_props'][0]['date']==='21.11.2023' && $back['operation']==='sell_refund','pos mark');
    }
    mustReject(function () use ($register,$marked) { $register->compose($marked,'close',null); });
}
foreach (['komtet','ferma'] as $name) {
    $http=new RegisterHttpFixture();
    $register=$registry->create($name,['group'=>'42']+$cfg,$http);
    $sale['group']=$register->group();
    $sale['items']=[$unit];
    $kom=$name==='komtet';
    $http->answers[]=$kom ? ['id'=>42,'state'=>'active'] : ['Status'=>'Success','Data'=>['AuthToken'=>$uuid]];
    $register->authenticate();
    $station=new C\ScanStation($register->group(),['provider'=>$name,'group'=>'42']+$cfg,$http);
    $marked['group']=$register->group();
    $item=['cis'=>$mark,'found'=>true,'valid'=>true,'verified'=>true,'realizable'=>true,'utilised'=>true,
        'sold'=>false,'isBlocked'=>false,'groupIds'=>[2],'errorCode'=>0,'isCanBeSold'=>true];
    $report=['code'=>0,'reqId'=>$uuid,'reqTimestamp'=>time().'000','codes'=>[$item]];
    $http->answers=$kom ? [['codesResponse'=>[['isCheckedOffline'=>false]+$report],'isCanBeSold'=>true]]
        : [['Status'=>'Success','Data'=>['AuthToken'=>$uuid]],['Status'=>'Success','Data'=>['conclusion'=>true,'details'=>$report]]];
    $out=$register->compose($marked,'close',$station);
    $back=$register->compose($marked,'return',$station);
    if ($kom) {
        registerAssert($out['positions'][0]['mark_code']['gs1m']===base64_encode($mark) &&
            $out['positions'][0]['sectoral_item_props'][0]['federal_id']==='030' && $back['positions'][0]['planned_status']===3,'KOMTET marked sale and return');
    } else {
        $line=$out['CustomerReceipt']['Items'][0];
        registerAssert($line['MarkingCodeData']['Code']===$mark && $line['IndustryItemRequisite']['FoivId']==='030' &&
            $back['CustomerReceipt']['Items'][0]['MarkingCodeData']['PlannedStatus']==='PIECE_PRODUCT_RETURN','Ferma marked sale and return');
    }
    mustReject(function () use ($register,$marked) { $register->compose($marked,'close',null); });
    foreach (['sale','advance','close','return','returnAdvance'] as $kind) {
        $key='order-42-'.$kind;
        $doc=$register->compose($sale,$kind,null);
        $refund=in_array($kind,['return','returnAdvance'],true);
        $advance=in_array($kind,['advance','returnAdvance'],true);
        if ($kom) {
            registerAssert($doc['positions'][0]['vat']===($advance ? '122' : '22') &&
                $doc['payments'][0]['type']===($kind==='close' ? 'prepayment' : 'card'),'Komtet VAT or offset');
            $ack=['external_id'=>$key,'id'=>33,'print_queue_id'=>42];
            $done=$ack+['state'=>'done','body'=>['external_id'=>$key]+$doc,'fiscal_data'=>['t'=>'20261226T1030','s'=>'241.98','i'=>48,'fn'=>'123456','fp'=>123,'n'=>$refund ? 2 : 1]];
            $ref='33';
        } else {
            registerAssert($doc['CustomerReceipt']['Items'][0]['Vat']===($advance ? 'CalculatedVat22122' : 'Vat22') &&
                $doc['CustomerReceipt']['PaymentItems'][0]['PaymentType']===($kind==='close' ? 2 : 1),'Ferma VAT or offset');
            $ack=['Status'=>'Success','Data'=>['ReceiptId'=>$uuid]];
            $done=['Status'=>'Success','Data'=>[['ReceiptId'=>$uuid,'InvoiceId'=>$key,'StatusCode'=>2,'ReceiptDateUtc'=>'2026-12-26T10:30:01Z',
                'Receipt'=>['InvoiceId'=>$key,'cashboxInfoHolder'=>['totalSum'=>241.98,'FDN'=>48,'FN'=>'123456','FPD'=>123]]+$doc]]];
            $ref=$uuid;
        }
        $http->answers=[$ack,$done,$done,$done,$done];
        $result=$register->submit($key,$doc);
        registerAssert($result['reference']===$ref && $result['state']==='pending','registration is asynchronous');
        registerAssert($register->lookup($key,$ref,$kind,24198)['state']==='registered','confirmed receipt');
        mustReject(function () use ($register,$key,$ref,$kind) { $register->lookup($key,$ref,$kind,24199); });
        mustReject(function () use ($register,$ref,$kind) { $register->lookup('another',$ref,$kind,24198); });
        mustReject(function () use ($register,$key,$ref,$refund) { $register->lookup($key,$ref,$refund ? 'sale' : 'return',24198); });
    }
}
echo "Shared six scanners, five direct registers, amounts, proofs, retries and recovery passed.\n";
