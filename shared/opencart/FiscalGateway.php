<?php
namespace OpenCarter\Acquiring\Core;
require_once dirname(__DIR__).(is_dir(dirname(__DIR__).'/Core') ? '/Core/' : '/core/').'Commerce.php';

final class SecureJson
{
    private $caFile;

    public function __construct($caFile = null)
    {
        $this->caFile = $caFile;
    }

    public function __invoke($verb, $url, $auth, $body)
    {
        if (!function_exists('curl_init') || preg_match('/[\r\n]/',$auth)) throw new \DomainException('Настройка подключения');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>15, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Authorization: '.$auth,'Content-Type: application/json','Accept: application/json'],
            CURLOPT_CUSTOMREQUEST=>$verb
        ]);
        if ($this->caFile !== null && (!is_readable($this->caFile)
            || !curl_setopt($ch,CURLOPT_CAINFO,$this->caFile))) {
            curl_close($ch);
            throw new \DomainException('Недоступен файл доверенных сертификатов');
        }
        if ($body!==null) {
            $json = json_encode($body);
            if ($json===false) throw new \DomainException('Некорректный запрос');
            curl_setopt($ch,CURLOPT_POSTFIELDS,$json);
        }
        $reply = curl_exec($ch);
        $status = curl_getinfo($ch,CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($reply) ? json_decode($reply,true,64,JSON_BIGINT_AS_STRING) : null;
        if ($status<200 || $status>=300 || (!is_array($data) && $status!==202)) {
            throw new \DomainException('Нет подтверждения операции. Выполните сверку.');
        }
        return [$status,$data];
    }
}

/** Explicit opt-in for a group contracted to enforce permission and industry tags on the register.
 * This is not a local approval. Only a registered fiscal document completes a delivery.
 */
final class DigitalKassaRegistration implements MarkedRegister
{
    public function handlesIndustryDetails($group)
    {
        return is_string($group) && $group!=='' && $group===getenv('DK_GROUP')
            && $group===getenv('DK_MARKING_AT_REGISTRATION_GROUP');
    }
    public function productGtin($productId,$catalogCode) { return $catalogCode; }
}

final class DigitalKassa implements FiscalSubmitter, FiscalReader, ReceiptComposer
{
    private $transport;
    private $group;
    private $auth;

    public function __construct(callable $transport, $group, $login, $password)
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D',$group) || !$login || !$password) throw new \DomainException('Подключение кассы');
        $this->group = $group;
        $this->auth = 'Basic '.base64_encode($login.':'.$password);
        $this->transport = $transport;
    }

    public function group() { return $this->group; }

    public function compose(array $sale,$kind,$permission)
    {
        if (($sale['group'] ?? null)!==$this->group) throw new \DomainException('Проверьте группу касс');
        return self::document($sale,$kind,$permission);
    }

    public static function document(array $sale, $kind, $permission = null)
    {
        $methods = ['sale'=>4,'advance'=>1,'close'=>4,'return'=>4,'returnAdvance'=>1];
        $tax = ['osn'=>1,'usn_income'=>2,'usn_income_outcome'=>4,'esn'=>16,'patent'=>32];
        $vat = ['none'=>[6,6],'vat0'=>[5,5],'vat5'=>[7,9],'vat7'=>[8,10],'vat10'=>[2,4],'vat22'=>[11,12]];
        $types = ['service'=>4,'work'=>3,'goods'=>1,'marked'=>32];
        if (!isset($methods[$kind],$tax[$sale['tax']]) || !filter_var($sale['email'], FILTER_VALIDATE_EMAIL)
            || !filter_var($sale['site'],FILTER_VALIDATE_URL) || strpos($sale['site'],'https://')!==0) throw new \DomainException('Реквизиты чека');
        $items = MarkedUnits::lines($sale['items'],$kind);
        foreach ($items as $item) {
            if ($item['type']==='marked' && (!($permission instanceof MarkedRegister)
                || $permission->handlesIndustryDetails($sale['group'] ?? '')!==true)) throw new \DomainException('Не подключена проверка маркировки');
        }
        if ($permission instanceof DigitalKassaRegistration) {
            // Validate unit codes in lines() before projecting amounts for deferred verification.
            $amounts = $items;
            foreach ($amounts as $index=>$unit) {
                if ($unit['type']==='marked') unset($amounts[$index]['code']);
            }
            $total = ReceiptPlan::total($amounts);
        } else {
            if ($permission!==null && !($permission instanceof MarkPermission)) throw new \DomainException('Проверка маркировки недоступна');
            $total = ReceiptPlan::total($items,$permission,$kind==='return');
        }
        if ($total!==$sale['amount']) throw new \DomainException('Состав чека');
        $split = ReceiptPlan::payments($total,$kind==='close');
        $lines = [];
        foreach ($items as $item) {
            if (!isset($types[$item['type']], $vat[$item['vat']])) throw new \DomainException('Тип позиции или НДС');
            $line = ['name'=>$item['name'],'type'=>$types[$item['type']],'quantity'=>$item['quantity'],'unit'=>0,
                'price'=>$item['price']/100,'amount'=>$item['price']*$item['quantity']/100,
                'payment_method'=>$methods[$kind],'vat'=>$vat[$item['vat']][$methods[$kind]===1 ? 1 : 0]];
            if (isset($item['code'])) {
                if ($kind!=='close' && $kind!=='sale' && ($kind!=='return' || $item['type']!=='marked')) throw new \DomainException('Проверьте маркировку');
                $line['type'] = 33;
                $line['marking'] = ['code'=>$item['code'],'item_status'=>$kind==='return' ? 3 : 1];
            }
            $lines[] = $line;
        }
        return ['type'=>in_array($kind,['return','returnAdvance'],true) ? 2 : 1,'items'=>$lines,
            'taxation'=>$tax[$sale['tax']],'is_internet'=>1,'timezone'=>$sale['timezone'] ?? 2,
            'notify'=>['emails'=>[$sale['email']]],'loc'=>['billing_place'=>$sale['site']],
            'amount'=>$split['cashless'] ? ['cashless'=>$total/100] : ['prepayment'=>$total/100]];
    }

    public function submit($key, array $document) { return $this->request($key,$document); }
    public function status($key) { return $this->request($key,null); }

    private function request($key,$document)
    {
        if (!preg_match('/^[A-Za-z0-9]{1,64}$/D',$key)) throw new \DomainException('Номер чека');
        list($status,$data) = call_user_func($this->transport,$document===null ? 'GET' : 'POST',
            'https://api.digitalkassa.ru/v2.1/c_groups/'.$this->group.'/receipts/'.$key,$this->auth,$document);
        $proof = ['number'=>$data['doc']['fiscal_num'] ?? '', 'sign'=>$data['doc']['fiscal_sign'] ?? '',
            'fn'=>$data['cashbox']['fn_num'] ?? '', 'time'=>$data['doc']['reg_time'] ?? ''];
        if ($status===202 || !is_string($proof['time']) || !strtotime($proof['time'])) return ['state'=>'pending'];
        foreach (['fn','number','sign'] as $field) if (!preg_match('/^[0-9]+$/D',(string)$proof[$field])) return ['state'=>'pending'];
        return ['state'=>'registered']+$proof;
    }
}
