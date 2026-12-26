<?php
namespace OpenCarter\Acquiring\Core;
require_once dirname(__DIR__).(is_dir(dirname(__DIR__).'/Core') ? '/Core/' : '/core/').'FiscalPlan.php';
require_once __DIR__.'/FiscalGateway.php';
require_once __DIR__.'/MarkingProviders.php';

/** One verifier per shop and register. Approval is consumed by the exact item and final price. */
final class ScanStation implements IndustryProof
{
    private $group;
    private $adapter;
    private $auth=[];
    private $proof=[];
    private $deadline;
    public function __construct($group,array $profile,$http)
    {
        $this->group=$group;
        $this->adapter=MarkingProviders::create($profile,$http);
    }
    public function handlesIndustryDetails($group) { return $group===$this->group; }
    public function productGtin($id,$ean) { return $ean; }
    public function verifyReturn(array $item,$code)
    {
        // Original sale and serial are matched by MarkedUnits::bind, never re-authorise a sold item.
        return MarkedUnits::scan($code,$item['gtin'])===$code;
    }
    public function verifySale(array $item,$code)
    {
        $this->proof=[];
        if (!$this->deadline) $this->deadline=microtime(true)+18;
        if (microtime(true)>$this->deadline) throw new \DomainException('Проверка заняла слишком долго. Разделите выдачу.');
        $result=[];
        try {
            for ($n=0;$n<5;$n++) {
                $result=$this->adapter->verify($code,$result,$this->auth,$item['price']);
                if (!empty($result['sector']) || empty($result['uuid'])) break;
                usleep(300000);
            }
        } catch (\RuntimeException $error) {
            throw new \DomainException('Касса не подтвердила код. Проверьте упаковку и подключение.');
        }
        if (!MarkingProviders::accepts($result,$item['price'])) return false;
        $this->proof=[$code,$item['price'],$result['sector']];
        return true;
    }
    public function sectorFor(array $item,$code)
    {
        $proof=$this->proof;
        $this->proof=[];
        if (!$proof || $proof[0]!==$code || $proof[1]!==$item['price']) throw new \DomainException('Повторите проверку марки');
        return $proof[2];
    }
}

final class RegisterHttp extends CashboxHttp
{
    protected function decode($host,$status,$res)
    {
        if ($status<200 || $status>=300 || !is_array($res)) {
            throw new \DomainException('Нет подтверждения кассы. Проверьте доступ и состояние документа.');
        }
        return $res;
    }
}

abstract class RegisterClient implements TrackedReceipt
{
    protected $http;
    protected $config;
    protected $provider;
    protected $identity;
    public function __construct($id,array $config,$http)
    {
        foreach (['login','password','inn'] as $name) {
            if (empty($config[$name]) || !is_string($config[$name]) || preg_match('/[\r\n]/',$config[$name])) throw new \DomainException('Проверьте доступ к кассе');
        }
        if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$config['inn'])) throw new \DomainException('Проверьте ИНН кассы');
        $this->config=$config;
        $this->provider=$id;
        $this->http=$http;
        $this->identity=$id.':'.hash('sha256',serialize([$config['inn'],$config['group'] ?? '',$config['login']]));
    }
    public function group() { return $this->identity; }
    public function label() { return MarkingProviders::NAMES[$this->provider]; }
    protected function checkKey($key)
    {
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$key)) throw new \DomainException('Идентификатор документа');
    }
    protected function proof($reference,$number,$fn,$sign,$time)
    {
        foreach ([$number,$fn,$sign] as $v) {
            if ((!is_string($v) && !is_int($v)) || !preg_match('/^\d{1,20}$/D',(string)$v) || !trim((string)$v,'0')) throw new \DomainException('Проверьте реквизиты чека');
        }
        if (!is_string($time) || !preg_match('/^(?:\d{2}\.\d{2}\.\d{4} |\d{4}-\d{2}-\d{2}[T ])\d{2}:\d{2}:\d{2}/',$time) || !strtotime($time)) {
            throw new \DomainException('Проверьте время чека');
        }
        return ['state'=>'registered','reference'=>$reference,'number'=>(string)$number,'fn'=>(string)$fn,'sign'=>(string)$sign,'time'=>$time];
    }
    protected function checkId($id)
    {
        if (!is_string($id) || !preg_match('/^(?:[0-9a-f]{32}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/iD',$id)) throw new \DomainException('Проверьте идентификатор кассы');
    }
}

final class PosV5 extends RegisterClient implements RegisterSession
{
    private $base;
    private $token;
    public function __construct($id,array $config,$http)
    {
        parent::__construct($id,$config,$http);
        $hosts=['atol'=>'online.atol.ru','evotor'=>'fiscalization.evotor.ru'];
        if (!isset($hosts[$id]) || !filter_var($config['email'] ?? '',FILTER_VALIDATE_EMAIL)
            || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$config['group'] ?? '')) throw new \DomainException('Проверьте группу касс и почту отправителя');
        $this->base='https://'.$hosts[$id].'/possystem/v5/';
    }
    public function authenticate()
    {
        if (!$this->token) {
            $response=$this->http->request($this->base.'getToken',['login'=>$this->config['login'],'pass'=>$this->config['password']]);
            if (empty($response['token']) || !is_string($response['token']) || preg_match('/[\r\n]/',$response['token'])) throw new \DomainException('Касса отклонила доступ');
            $this->token=$response['token'];
        }
    }
    private function call($action,$body)
    {
        $this->authenticate();
        return $this->http->request($this->base.$this->config['group'].'/'.$action,$body,['Token: '.$this->token]);
    }
    public function compose(array $sale,$kind,$permission)
    {
        $plan=FiscalPlan::prepare($sale,$kind,$this->group(),$permission);
        $lines=[];
        $rates=['vat5'=>'vat105','vat7'=>'vat107','vat10'=>'vat110','vat22'=>'vat122'];
        foreach ($plan['items'] as $unit) {
            $vat=$unit['vat'];
            $line=['name'=>$unit['name'],'price'=>$unit['price']/100,'quantity'=>$unit['quantity'],'measure'=>0,
                'sum'=>$unit['price']*$unit['quantity']/100,'payment_object'=>$unit['object'],
                'payment_method'=>$plan['advance'] ? 'full_prepayment' : 'full_payment',
                'vat'=>['type'=>$plan['advance'] ? ($rates[$vat] ?? $vat) : $vat]];
            if (isset($unit['code'])) {
                $line['mark_code']=['gs1m'=>base64_encode($unit['code'])];
                $line['mark_processing_mode']='0';
                if ($this->provider==='atol') $line['planned_status']=$plan['refund'] ? 3 : 1;
                if (isset($unit['sector'])) {
                    $s=$unit['sector'];
                    $line['sectoral_item_props']=[['federal_id'=>$s['FederalId'],'date'=>implode('.',array_reverse(explode('-',$s['Date']))),
                        'number'=>$s['Number'],'value'=>$s['Value']]];
                }
            }
            $lines[]=$line;
        }
        $receipt=['client'=>['email'=>$sale['email']],'company'=>['email'=>$this->config['email'],'inn'=>$this->config['inn'],
            'payment_address'=>$sale['site'],'sno'=>$sale['tax']],'internet'=>true,'timezone'=>$sale['timezone'],
            'items'=>$lines,'payments'=>[['type'=>$plan['offset'] ? 2 : 1,'sum'=>$plan['total']/100]],'total'=>$plan['total']/100];
        return ['operation'=>$plan['refund'] ? 'sell_refund' : 'sell','receipt'=>$receipt];
    }
    public function submit($key,array $document)
    {
        $this->checkKey($key);
        if (!in_array($document['operation'],['sell','sell_refund'],true)) throw new \DomainException('Тип чека');
        $reply=$this->call($document['operation'],['timestamp'=>date('d.m.Y H:i:s'),'external_id'=>$key,'receipt'=>$document['receipt']]);
        $this->checkId($reply['uuid'] ?? null);
        if (!empty($reply['error']) || !in_array($reply['status'] ?? '',['wait','done'],true)) throw new \DomainException('Проверьте документ в кассе');
        return ['state'=>'pending','reference'=>$reply['uuid']];
    }
    public function lookup($key,$reference,$kind,$amount)
    {
        $this->checkKey($key);
        $this->checkId($reference);
        $r=$this->call('report/'.$reference,null);
        if (($r['uuid'] ?? null)!==$reference) throw new \DomainException('Касса вернула другой документ');
        if (($r['status'] ?? '')==='fail' && ($r['external_id'] ?? '')===$key && ($r['group_code'] ?? '')===$this->config['group']) {
            return ['state'=>'failed','reference'=>$reference];
        }
        if (($r['status'] ?? '')==='wait') return ['state'=>'pending','reference'=>$reference];
        $p=$r['payload'] ?? [];
        if (($r['status'] ?? '')!=='done' || !empty($r['error']) || ($r['group_code'] ?? '')!==$this->config['group']
            || ($r['external_id'] ?? '')!==$key || Money::minor($p['total'] ?? '')!==$amount) throw new \DomainException('Сверьте реквизиты чека в кассе');
        return $this->proof($reference,$p['fiscal_document_number'] ?? '',$p['fn_number'] ?? '',$p['fiscal_document_attribute'] ?? '',$p['receipt_datetime'] ?? '');
    }
}

final class CloudRegister extends RegisterClient
{
    const BASE='https://api.cloudpayments.ru/kkt/receipt';
    private function call($path,array $body,$id='')
    {
        $headers=['Authorization: Basic '.base64_encode($this->config['login'].':'.$this->config['password'])];
        if ($id!=='') $headers[]='X-Request-ID: '.$id;
        $r=$this->http->request(self::BASE.$path,$body,$headers);
        if (($r['Success'] ?? null)!==true || !isset($r['Model'])) throw new \DomainException('Проверьте состояние чека CloudKassir');
        return $r['Model'];
    }
    public function compose(array $sale,$kind,$permission)
    {
        $plan=FiscalPlan::prepare($sale,$kind,$this->group(),$permission);
        $tax=['osn'=>0,'usn_income'=>1,'usn_income_outcome'=>2,'esn'=>4,'patent'=>5];
        $lines=[];
        foreach ($plan['items'] as $unit) {
            $vat=$unit['vat']==='none' ? null : (int)substr($unit['vat'],3);
            $line=['Label'=>$unit['name'],'Price'=>$unit['price']/100,'Quantity'=>$unit['quantity'],
                'Amount'=>$unit['price']*$unit['quantity']/100,'Vat'=>$plan['advance'] && $vat ? 100+$vat : $vat,
                'UnitCode'=>0,'Method'=>$plan['advance'] ? 1 : 4,'Object'=>$unit['object']];
            if (isset($unit['code'])) {
                $line['RawMarkCode']=$unit['code'];
                $line['ExpectedMarkItemStatus']=$plan['refund'] ? 3 : 1;
                if (isset($unit['sector'])) {
                    $s=$unit['sector'];
                    $line['IndustryRequisiteCollection']=[['Code'=>$s['FederalId'],'DocumentDate'=>$s['Date'].'T00:00:00',
                        'DocumentNumber'=>$s['Number'],'RequisiteValue'=>$s['Value']]];
                }
            }
            $lines[]=$line;
        }
        return ['Inn'=>$this->config['inn'],'Type'=>$plan['refund'] ? 'IncomeReturn' : 'Income',
            'CustomerReceipt'=>['Items'=>$lines,'TaxationSystem'=>$tax[$sale['tax']],'CalculationPlace'=>$sale['site'],
                'Email'=>$sale['email'],'IsInternetPayment'=>true,'RussiaTimeZone'=>$sale['timezone'],
                'Amounts'=>[($plan['offset'] ? 'AdvancePayment' : 'Electronic')=>$plan['total']/100]]];
    }
    public function submit($key,array $document)
    {
        $this->checkKey($key);
        $r=$this->call('',['InvoiceId'=>$key]+$document,$key);
        $this->checkId($r['Id'] ?? null);
        return ['state'=>'pending','reference'=>$r['Id']];
    }
    public function lookup($key,$reference,$kind,$amount)
    {
        $this->checkKey($key);
        $this->checkId($reference);
        $state=$this->call('/status/get',['Id'=>$reference]);
        if ($state==='Error') return ['state'=>'failed','reference'=>$reference];
        if ($state==='Queued') return ['state'=>'pending','reference'=>$reference];
        if ($state!=='Processed') throw new \DomainException('Неизвестный статус CloudKassir. Сверьте документ у оператора.');
        $r=$this->call('/get',['Id'=>$reference]);
        $p=$r['AdditionalData'] ?? [];
        $type=in_array($kind,['return','returnAdvance'],true) ? 'IncomeReturn' : 'Income';
        if (($p['Id'] ?? '')!==$reference || ($p['InvoiceId'] ?? '')!==$key || ($p['Type'] ?? '')!==$type
            || ($p['OrganizationInn'] ?? '')!==$this->config['inn'] || Money::minor($p['Amount'] ?? '')!==$amount) throw new \DomainException('Чек не совпадает с заказом');
        return $this->proof($reference,$p['DocumentNumber'] ?? '',$p['FiscalNumber'] ?? '',$p['FiscalSign'] ?? '',$p['DateTime'] ?? '');
    }
}

require_once __DIR__.'/AdditionalRegisters.php';
require_once __DIR__.'/CashboxProfiles.php';

/** One active direct account per store. Provider IDs never resolve to merchant-supplied classes. */
final class FiscalRegistry
{
    private $factories=[];
    public function __construct()
    {
        foreach (['atol','evotor'] as $name) {
            $this->add($name,function ($config,$http) use ($name) { return new PosV5($name,$config,$http); });
        }
        $this->add('ferma',function ($config,$http) { return new FermaRegister('ferma',$config,$http); });
        $this->add('komtet',function ($config,$http) { return new KomtetRegister('komtet',$config,$http); });
        $this->add('cloud',function ($config,$http) { return new CloudRegister('cloud',$config,$http); });
        $this->add('digital',function ($config,$http) {
            return new DigitalKassa($http,$config['group'],$config['login'],$config['password']);
        });
    }
    public function add($code,callable $factory)
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D',$code) || isset($this->factories[$code])) throw new \LogicException('Регистрация кассы');
        $this->factories[$code]=$factory;
    }
    public function create($name,array $config,$http)
    {
        if (!isset($this->factories[$name])) throw new \DomainException('Неизвестная касса');
        $register=call_user_func($this->factories[$name],$config,$http);
        if (!($register instanceof ReceiptComposer && $register instanceof FiscalSubmitter && ($register instanceof FiscalReader || $register instanceof TrackedReceipt))) {
            throw new \LogicException('Неполный адаптер кассы');
        }
        return $register;
    }
    public static function accounts()
    {
        $map=[];
        foreach (['atol','evotor','cloud','ferma','komtet','digital'] as $name) {
            $fields=['login','password'];
            if ($name!=='digital') $fields[]='inn';
            if (!in_array($name,['cloud','ferma'],true)) $fields[]='group';
            if (in_array($name,['atol','evotor'],true)) $fields[]='email';
            $map[$name]=['label'=>$name==='digital' ? 'DigitalKassa' : MarkingProviders::NAMES[$name],
                'fields'=>$fields,'marking'=>array_key_exists($name,MarkingProviders::ADAPTERS),
                'probe'=>in_array($name,['atol','evotor','komtet','ferma'],true)];
        }
        return $map;
    }
    public function account(array $profile,$station=null)
    {
        $name=$profile['provider'];
        $register=$this->create($name,$profile,$name==='digital' ? new SecureJson() : new RegisterHttp());
        if ($station instanceof PrecheckedRegister && $station->handlesIndustryDetails($register->group())) return [$register,$station];
        if (!empty($profile['marking']) && array_key_exists($name,MarkingProviders::ADAPTERS)) {
            return [$register,new ScanStation($register->group(),$profile,new MarkingHttp())];
        }
        if ($name==='digital' && (new DigitalKassaRegistration())->handlesIndustryDetails($register->group())) return [$register,new DigitalKassaRegistration()];
        return [$register,null];
    }
    public function installed($scope,$store,$station=null)
    {
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/D',$scope) || $store<0) throw new \LogicException('Настройки кассы');
        $prefix=$scope.($store ? '_'.(int)$store : '').'_REGISTER';
        $name=getenv($prefix);
        if ($name===false || $name==='') return [null,null];
        $profile=['provider'=>$name];
        foreach (['group','login','password','inn','email'] as $k) $profile[$k]=getenv($prefix.'_'.strtoupper($k));
        $profile['marking']=getenv($prefix.'_MARKING')===$name;
        return $this->account($profile,$station);
    }
}
