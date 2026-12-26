<?php
namespace OpenCarter\Acquiring\Core;

/** KOMTET Kassa v2. The task id is a positive integer, not a receipt UUID. */
final class KomtetRegister extends RegisterClient implements RegisterSession
{
    const BASE='https://kassa.komtet.ru/api/shop/v2/';
    public function __construct($id,array $config,$http)
    {
        parent::__construct($id,$config,$http);
        if (!preg_match('/^[1-9][0-9]{0,17}$/D',$config['group'] ?? '') ||
            !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$config['login'])) throw new \DomainException('Проверьте ID магазина и очереди КОМТЕТ');
    }
    private function call($path,$body=null)
    {
        $url=self::BASE.$path;
        $payload=$body===null ? null : json_encode($body);
        if ($payload===false) throw new \DomainException('Кодировка документа');
        $signature=hash_hmac('md5',($body===null ? 'GET' : 'POST').$url.$payload,$this->config['password']);
        return $this->http->request($url,$payload,['Authorization: '.$this->config['login'],'X-HMAC-Signature: '.$signature]);
    }
    public function authenticate()
    {
        $r=$this->call('queues/'.$this->config['group']);
        if (($r['state'] ?? '')!=='active' || (string)($r['id'] ?? '')!==$this->config['group']) throw new \DomainException('Не удалось подтвердить очередь КОМТЕТ');
    }
    public function compose(array $sale,$kind,$permission)
    {
        $p=FiscalPlan::prepare($sale,$kind,$this->group(),$permission);
        $objects=[1=>'product',3=>'work',4=>'service',32=>'tnm',33=>'tm'];
        $sno=['osn'=>0,'usn_income'=>1,'usn_income_outcome'=>2,'esn'=>4,'patent'=>5];
        $lines=[];
        foreach ($p['items'] as $unit) {
            $rate=$unit['vat']==='none' ? 'no' : substr($unit['vat'],3);
            $line=['name'=>$unit['name'],'price'=>$unit['price']/100,'quantity'=>$unit['quantity'],
                'total'=>$unit['price']*$unit['quantity']/100,'measure'=>0,
                'payment_method'=>$p['advance'] ? 'pre_payment_full' : 'full_payment',
                'payment_object'=>$objects[$unit['object']],
                'vat'=>$p['advance'] && (int)$rate>0 ? (string)(100+(int)$rate) : $rate];
            if (isset($unit['code'])) {
                $encoded=base64_encode($unit['code']);
                if (strlen($encoded)>200) throw new \DomainException('Код выходит за пределы формата КОМТЕТ');
                $line['mark_code']=['gs1m'=>$encoded];
                $line['planned_status']=$p['refund'] ? 3 : 1;
                if (isset($unit['sector'])) {
                    $s=$unit['sector'];
                    $line['sectoral_item_props']=[['federal_id'=>$s['FederalId'],'date'=>implode('.',array_reverse(explode('-',$s['Date']))),
                        'number'=>$s['Number'],'value'=>$s['Value']]];
                }
            }
            $lines[]=$line;
        }
        return ['intent'=>$p['refund'] ? 'sellReturn' : 'sell','print'=>false,'internet'=>true,
            'client'=>['email'=>$sale['email']],'company'=>['inn'=>$this->config['inn'],'payment_address'=>$sale['site'],'sno'=>$sno[$sale['tax']]],
            'positions'=>$lines,'payments'=>[['type'=>$p['offset'] ? 'prepayment' : 'card','sum'=>$p['total']/100]]];
    }
    private function task($value)
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,17}$/D',(string)$value)) throw new \DomainException('Проверьте номер задачи КОМТЕТ');
        return (string)$value;
    }
    public function submit($key,array $document)
    {
        $this->checkKey($key);
        $r=$this->call('queues/'.$this->config['group'].'/task',['external_id'=>$key]+$document);
        if (($r['external_id'] ?? null)!==$key || (string)($r['print_queue_id'] ?? '')!==$this->config['group']) throw new \DomainException('Проверьте очередь и номер документа');
        return ['state'=>'pending','reference'=>$this->task($r['id'] ?? null)];
    }
    public function lookup($key,$reference,$kind,$amount)
    {
        $this->checkKey($key);
        $reference=$this->task($reference);
        $r=$this->call('tasks/'.$reference);
        if ($this->task($r['id'] ?? null)!==$reference || ($r['external_id'] ?? '')!==$key) throw new \DomainException('Чужая задача КОМТЕТ');
        $state=$r['state'] ?? '';
        if ($state==='new' || $state==='error') return ['state'=>$state==='new' ? 'pending' : 'failed','reference'=>$reference];
        $p=$r['fiscal_data'] ?? [];
        $body=$r['body'] ?? [];
        $refund=in_array($kind,['return','returnAdvance'],true);
        $date=\DateTime::createFromFormat('!Ymd\THi',$p['t'] ?? '');
        if ($state!=='done' || !$date || $date->format('Ymd\THi')!==$p['t'] || Money::minor($p['s'] ?? '')!==$amount
            || ($body['company']['inn'] ?? '')!==$this->config['inn'] || ($body['external_id'] ?? '')!==$key
            || ($body['intent'] ?? '')!==($refund ? 'sellReturn' : 'sell') || (int)($p['n'] ?? 0)!==($refund ? 2 : 1)) {
            throw new \DomainException('Чек КОМТЕТ не совпадает с заказом');
        }
        return $this->proof($reference,$p['i'] ?? '',$p['fn'] ?? '',$p['fp'] ?? '',$date->format('Y-m-d H:i:s'));
    }
}

/** Ferma v2.82. Status alone has no amount. Verify the registration against its receipt register. */
final class FermaRegister extends RegisterClient implements RegisterSession
{
    const HOST='https://ferma.ofd.ru/api/';
    private $token;
    public function authenticate()
    {
        if ($this->token) return;
        $r=$this->http->request(self::HOST.'Authorization/CreateAuthToken',['Login'=>$this->config['login'],'Password'=>$this->config['password']]);
        if (($r['Status'] ?? null)!=='Success') throw new \DomainException('Проверьте авторизацию OFD Ferma');
        $this->checkId($r['Data']['AuthToken'] ?? null);
        $this->token=$r['Data']['AuthToken'];
    }
    private function call($path,array $data)
    {
        $this->authenticate();
        $r=$this->http->request(self::HOST.'kkt/cloud/'.$path.'?AuthToken='.rawurlencode($this->token),['Request'=>$data]);
        if (($r['Status'] ?? '')!=='Success' || !is_array($r['Data'] ?? null)) throw new \DomainException('Нет подтверждения OFD Ferma');
        return $r['Data'];
    }
    public function compose(array $sale,$kind,$permission)
    {
        $p=FiscalPlan::prepare($sale,$kind,$this->group(),$permission);
        $sno=['osn'=>'Common','usn_income'=>'SimpleIn','usn_income_outcome'=>'SimpleInOut','esn'=>'UnifiedAgricultural','patent'=>'Patent'];
        $lines=[];
        foreach ($p['items'] as $unit) {
            $rate=$unit['vat']==='none' ? 'No' : substr($unit['vat'],3);
            $line=['Label'=>$unit['name'],'Price'=>$unit['price']/100,'Quantity'=>$unit['quantity'],
                'Amount'=>$unit['price']*$unit['quantity']/100,'Measure'=>'PIECE',
                'PaymentMethod'=>$p['advance'] ? 1 : 4,'PaymentType'=>$unit['object'],
                'Vat'=>$p['advance'] && (int)$rate>0 ? 'CalculatedVat'.$rate.(100+(int)$rate) : 'Vat'.$rate];
            if (isset($unit['code'])) {
                $line['MarkingCodeData']=['Type'=>'GS1M','Code'=>$unit['code'],'PlannedStatus'=>$p['refund'] ? 'PIECE_PRODUCT_RETURN' : 'PIECE_PRODUCT_INCOME'];
                if (isset($unit['sector'])) {
                    $s=$unit['sector'];
                    $line['IndustryItemRequisite']=['FoivId'=>$s['FederalId'],'DocDate'=>implode('.',array_reverse(explode('-',$s['Date']))),
                        'DocNumber'=>$s['Number'],'Value'=>$s['Value']];
                }
            }
            $lines[]=$line;
        }
        return ['Type'=>$p['refund'] ? 'IncomeReturn' : 'Income','Inn'=>$this->config['inn'],
            'CustomerReceipt'=>['TaxationSystem'=>$sno[$sale['tax']],'Email'=>$sale['email'],'BillAddress'=>$sale['site'],
                'IsInternet'=>true,'Timezone'=>$sale['timezone'],'Items'=>$lines,
                'PaymentItems'=>[['PaymentType'=>$p['offset'] ? 2 : 1,'Sum'=>$p['total']/100]]]];
    }
    public function submit($key,array $document)
    {
        $this->checkKey($key);
        $r=$this->call('receipt',['InvoiceId'=>$key]+$document);
        $this->checkId($r['ReceiptId'] ?? null);
        return ['state'=>'pending','reference'=>$r['ReceiptId']];
    }
    public function lookup($key,$reference,$kind,$amount)
    {
        $this->checkKey($key);
        $this->checkId($reference);
        $rows=$this->call('list',['ReceiptId'=>$reference]);
        if (count($rows)!==1 || ($rows[0]['ReceiptId'] ?? '')!==$reference || ($rows[0]['InvoiceId'] ?? '')!==$key) throw new \DomainException('Проверьте документ OFD Ferma');
        $r=$rows[0];
        $state=$r['StatusCode'] ?? null;
        if ($state===0 || $state===3) return ['state'=>$state===0 ? 'pending' : 'failed','reference'=>$reference];
        $body=$r['Receipt'] ?? [];
        $p=$body['cashboxInfoHolder'] ?? [];
        $refund=in_array($kind,['return','returnAdvance'],true);
        if (!in_array($state,[1,2],true) || ($body['InvoiceId'] ?? '')!==$key || ($body['Inn'] ?? '')!==$this->config['inn']
            || ($body['Type'] ?? '')!==($refund ? 'IncomeReturn' : 'Income') || Money::minor($p['totalSum'] ?? '')!==$amount) {
            throw new \DomainException('Чек OFD Ferma не совпадает с заказом');
        }
        return $this->proof($reference,$p['FDN'] ?? '',$p['FN'] ?? '',$p['FPD'] ?? '',$r['ReceiptDateUtc'] ?? '');
    }
}
