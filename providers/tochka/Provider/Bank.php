<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__.'/Webhook.php';
require_once dirname(__DIR__).'/Application/Registers.php';
require_once dirname(__DIR__).'/Application/BankTrust.php';

require_once dirname(__DIR__).'/Application/Credentials.php';

final class BankAccess
{
    const PURPOSE = 'tochka-api-v1';

    public static function read($config)
    {
        if (getenv('TOCHKA_TOKEN')) return getenv('TOCHKA_TOKEN');
        $prefix=version_compare(VERSION,'3','<') ? 'tochka_' : 'payment_tochka_';
        $cipher=(string)$config->get($prefix.'api_cipher');
        if ($cipher==='') return '';
        try {
            return Credentials::open($cipher,(int)$config->get('config_store_id'),self::PURPOSE);
        } catch (\Exception $e) { return ''; }
    }

    public static function candidate($config,$input)
    {
        if (!is_string($input)) throw new \InvalidArgumentException('Ключ API');
        $input=trim($input);
        if ($input==='') return self::read($config);
        if (getenv('TOCHKA_TOKEN')) throw new \DomainException('Ключ задан на сервере. Замените его в конфигурации сервера.');
        $input=preg_replace('/^Bearer +/i','',$input);
        if (strlen($input)>8192 || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D',$input)) {
            throw new \DomainException('Скопируйте JWT-ключ целиком из раздела «Интеграции и API» Точка Банка.');
        }
        return $input;
    }

    public static function seal($config,$input)
    {
        $store=(int)$config->get('config_store_id');
        $cipher=Credentials::seal($input,$store,self::PURPOSE);
        if (!hash_equals($input,Credentials::open($cipher,$store,self::PURPOSE))) throw new \RuntimeException('Key storage');
        return $cipher;
    }
}

final class Bank implements ProviderFactory
{
    public function connect($client)
    {
        $prefix = version_compare(VERSION,'3','<') ? 'tochka_' : 'payment_tochka_';
        $http = new SecureJson();
        $api = new Uapi(Uapi::transport(),$client->get($prefix.'client_code'),$client->get($prefix.'retailer'),BankAccess::read($client));
        $ports = ['verify'=>new Webhook(),'capture'=>$api,'refund'=>$api,'lookup'=>$api,'diagnose'=>$api];
        $store=(int)$client->get('config_store_id');
        $binding=$client->get($prefix.'marked_register');
        $register=$station=null;
        if (getenv($store ? 'TOCHKA_'.$store.'_REGISTER' : 'TOCHKA_REGISTER')) {
            try {
                list($register,$station)=(new FiscalRegistry())->installed('TOCHKA',$store,$binding);
            } catch (\DomainException $badProfile) {
                // Invalid direct credentials must not prevent the merchant opening settings.
                $register=$station=null;
            }
        } elseif (getenv('DK_GROUP') && getenv('DK_LOGIN') && getenv('DK_PASSWORD')) {
            $register=new DigitalKassa($http,getenv('DK_GROUP'),getenv('DK_LOGIN'),getenv('DK_PASSWORD'));
            $station=$binding instanceof PrecheckedRegister ? $binding : new DigitalKassaRegistration();
            if ($station->handlesIndustryDetails($register->group())!==true) $station=null;
        }
        return new Provider($api,$api,$ports,[
            'capture'=>['phases'=>['held'],'partial'=>false],
            'refund'=>['phases'=>['paid'],'partial'=>true]
        ],new CommerceServices($api,$api,$register,$register,$station));
    }
}

final class Uapi implements PaymentCreator, PaymentReader, PaymentRecovery, HoldCapturer, PaymentRefunder,
    ConnectionTester, SettlementReader, SubscriptionProvider
{
    private $http;
    private $client;
    private $merchant;
    private $token;
    private $modes = ['card','sbp','tinkoff','dolyame'];

    // Optional operator-managed trust bundle for the bank only. Never reuse it for the fiscal service.
    public static function transport()
    {
        $path = defined('DIR_STORAGE') ? DIR_STORAGE.'tochka/ca.pem' : '';
        $directory = $path ? dirname($path) : (defined('DIR_CACHE') ? DIR_CACHE.'tochka-trust' : null);
        return new SecureJson($path !== '' && is_file($path) ? $path : BankTrust::bundle($directory));
    }

    public function __construct(callable $http,$client,$merchant,$token)
    {
        $this->http = $http;
        $this->client = $client;
        $this->merchant = $merchant;
        $this->token = $token;
    }

    private function call($path,$method='GET',$data=null)
    {
        if (!$this->token || !preg_match('/^[a-zA-Z0-9]{9}$/D',(string)$this->client)
            || ($path!=='retailers?customerCode='.$this->client && !preg_match('/^\d{15}$/D',(string)$this->merchant))) throw new \DomainException('Проверьте реквизиты подключения');
        list($status,$body) = call_user_func($this->http,$method,'https://enter.tochka.com/uapi/acquiring/v1.0/'.$path,
            'Bearer '.$this->token,$data===null ? null : ['Data'=>$data]);
        if (strpos($path,'retailers?')===0 && in_array((int)$status,[401,403],true)) {
            throw new \DomainException('Банк отклонил доступ. Проверьте срок ключа, компанию и право «Создание платёжных ссылок».');
        }
        if ($status!==200 || !is_array($body['Data'] ?? null)) throw new \DomainException('Нужна сверка с банком');
        return $body['Data'];
    }

    private function id($id)
    {
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$id)) throw new \DomainException('Номер операции');
        return $id;
    }

    public function companies()
    {
        if (!$this->token) throw new \DomainException('Вставьте ключ API из интернет-банка.');
        list($status,$body)=call_user_func($this->http,'GET','https://enter.tochka.com/uapi/open-banking/v1.0/customers','Bearer '.$this->token,null);
        if ((int)$status===401) throw new \DomainException('Проверьте ключ API и срок его действия.');
        if ((int)$status===403) throw new \DomainException('Ключ не даёт доступа к списку компаний. Введите код клиента вручную и повторите поиск.');
        if ($status!==200 || !is_array($body['Data']['Customer'] ?? null)) throw new \DomainException('Не удалось получить список компаний. Введите код клиента вручную.');
        $items=[];
        foreach ($body['Data']['Customer'] as $row) {
            $id=$row['customerCode'] ?? '';
            if (($row['customerType'] ?? '')!=='Business' || !is_string($id) || !preg_match('/^[A-Za-z0-9]{9}$/D',$id)) continue;
            $name=$row['shortName'] ?? ($row['fullName'] ?? '');
            $items[$id]=is_string($name) && $name!=='' ? $name.' · '.$id : $id;
        }
        if (!$items) throw new \DomainException('Нет доступных компаний. Укажите код клиента вручную.');
        return $items;
    }

    public function retailers()
    {
        $data = $this->call('retailers?customerCode='.$this->client);
        $list = [];
        foreach (($data['Retailer'] ?? []) as $r) {
            $id = $r['merchantId'] ?? '';
            if (!is_string($id) || !preg_match('/^\d{15}$/D',$id) || ($r['status'] ?? '')!=='REG' ||
                ($r['isActive'] ?? false)!==true || !is_array($r['paymentModes'] ?? null)) continue;
            $modes = array_intersect($this->modes,$r['paymentModes']);
            if (!$modes) continue;
            if (isset($list[$id])) throw new \DomainException('Повтор идентификатора точки');
            $list[$id] = ($r['name'] ?? 'Точка').' · '.$id.' · '.implode(', ',$modes);
        }
        if (!$list) throw new \DomainException('Активные точки не найдены');
        return $list;
    }

    public function diagnose()
    {
        $data = $this->call('retailers?customerCode='.$this->client);
        $match = [];
        foreach (($data['Retailer'] ?? []) as $r) if (($r['merchantId'] ?? '')===$this->merchant) $match[] = $r;
        if (count($match)!==1 || $match[0]['status']!=='REG' || $match[0]['isActive']!==true) {
            throw new \DomainException('Нет активной торговой точки');
        }
        return $match[0];
    }

    public static function options(array $terminal)
    {
        if (!isset($terminal['paymentModes']) || !is_array($terminal['paymentModes'])) {
            throw new \DomainException('Не удалось проверить способы оплаты точки');
        }
        return ['channel'=>array_values(array_intersect(['card','sbp','tinkoff','dolyame'],array_filter($terminal['paymentModes'],'is_string'))),
            'fiscal'=>!empty($terminal['cashbox']) ? ['bank'] : ['sale','advance']];
    }

    private function base(array $intent)
    {
        $amount = $intent['amount'];
        if (!is_int($amount) || $amount<1 || strlen($this->id($intent['ref']))>45) throw new \DomainException('Сумма или ссылка');
        $data = ['customerCode'=>$this->client,'merchantId'=>$this->merchant,'amount'=>$amount/100,
            'paymentLinkId'=>$intent['ref'],'purpose'=>'Заказ '.$intent['ref']];
        if (isset($intent['return'])) {
            if (strpos($intent['return'],'https://')!==0 || !filter_var($intent['return'],FILTER_VALIDATE_URL)) throw new \DomainException('Нужен HTTPS');
            $data['redirectUrl'] = $data['failRedirectUrl'] = $intent['return'];
        }
        if ($intent['route']==='bank') {
            if (!filter_var($intent['email'],FILTER_VALIDATE_EMAIL) || ReceiptPlan::total($intent['items'])!==$amount) {
                throw new \DomainException('Состав чека или email');
            }
            $data['Client'] = ['email'=>$intent['email']];
            $data['taxSystemCode'] = $intent['tax'];
            foreach ($intent['items'] as $line) {
                if (!in_array($line['type'],['goods','service','work'],true) || isset($line['codes'])) throw new \DomainException('Проверьте тип товара');
                $data['Items'][] = ['name'=>$line['name'],'quantity'=>$line['quantity'],'amount'=>$line['price']/100,
                    'vatType'=>$line['vat'],'paymentObject'=>$line['type'],'paymentMethod'=>'full_payment','measure'=>'шт.'];
            }
        }
        return $data;
    }

    public function create(array $intent)
    {
        $data = $this->base($intent);
        $type = $intent['mode'];
        if (!in_array($type,$this->modes,true) || ($intent['hold'] && $type!=='card')) throw new \DomainException('Способ оплаты');
        $data['paymentMode'] = [$type];
        $data['ttl'] = 1440;
        if ($intent['hold']) $data['preAuthorization'] = true;
        $r = $this->call(isset($data['Items']) ? 'payments_with_receipt' : 'payments','POST',$data);
        $url = $r['paymentLink'] ?? '';
        if (!filter_var($url,FILTER_VALIDATE_URL) || strpos($url,'https://')!==0 || parse_url($url,PHP_URL_USER)!==null
            || Money::minor($r['amount'] ?? '')!==$intent['amount'] || ($r['merchantId'] ?? $this->merchant)!==$this->merchant
            || ($r['paymentLinkId'] ?? $intent['ref'])!==$intent['ref']) throw new \DomainException('Проверьте ответ банка');
        return ['id'=>$this->id($r['operationId'] ?? ''),'url'=>$url];
    }

    private function owned(array $row)
    {
        return ($row['customerCode'] ?? '')===$this->client && ($row['merchantId'] ?? '')===$this->merchant;
    }

    public function lookup($reference)
    {
        $matches = [];
        for ($page=1;$page<=50;$page++) {
            $data = $this->call('payments?customerCode='.$this->client.'&page='.$page.'&perPage=100');
            $rows = $data['Operation'] ?? null;
            if (!is_array($rows)) break;
            foreach ($rows as $row) {
                if (($row['paymentLinkId'] ?? '')===$reference && $this->owned($row)) $matches[] = $this->id($row['operationId']);
            }
            if (count($rows)<100) {
                if (count($matches)===1) return $matches[0];
                break;
            }
        }
        throw new \DomainException('Не удалось однозначно определить платёж');
    }

    public function read($id)
    {
        $data = $this->call('payments/'.$this->id($id));
        $found = [];
        foreach (($data['Operation'] ?? []) as $row) if (($row['operationId'] ?? '')===$id) $found[] = $row;
        if (count($found)!==1 || !$this->owned($found[0])) throw new \DomainException('Проверьте владельца операции');
        $row = $found[0];
        $phases = ['APPROVED'=>'paid','AUTHORIZED'=>'held','REFUNDED_PARTIALLY'=>'part_refunded',
            'REFUNDED'=>'refunded','ON-REFUND'=>'refunding','CREATED'=>'pending','WAIT_FULL_PAYMENT'=>'pending','EXPIRED'=>'expired'];
        $amount = Money::minor($row['amount']);
        $phase = $phases[$row['status']] ?? 'unknown';
        $refunds = [];
        foreach (($row['Order'] ?? []) as $entry) {
            if ($entry['type']!=='refund') continue;
            $key = $this->id($entry['orderId']);
            $value = Money::minor($entry['amount']);
            if (!$value || (isset($refunds[$key]) && $refunds[$key]!==$value)) throw new \DomainException('Конфликт возвратов');
            $refunds[$key] = $value;
        }
        $total = array_sum($refunds);
        if (!$amount || $total>$amount || ($phase==='refunded' && $total!==$amount)
            || ($phase==='part_refunded' && (!$total || $total===$amount))
            || ($total && !in_array($phase,['part_refunded','refunded','refunding'],true))) throw new \DomainException('Сверьте возвраты');
        return new Observation($phase,$amount,['id'=>$id,'ref'=>$row['paymentLinkId'] ?? '',
            'type'=>$row['paymentType'] ?? '', 'paidAt'=>$row['paidAt'] ?? '', 'returned'=>$total,'url'=>$row['paymentLink'] ?? '']);
    }

    public function capture(Adjustment $command)
    {
        if ($command->amount()!==null) throw new \DomainException('Только полное списание');
        return $this->call('payments/'.$this->id($command->id()).'/capture','POST');
    }

    public function refund(Adjustment $command)
    {
        if (!$command->amount()) throw new \DomainException('Сумма возврата');
        return $this->call('payments/'.$this->id($command->id()).'/refund','POST',['amount'=>$command->amount()/100]);
    }

    public function settlements($source)
    {
        if (!preg_match('/^\d{4}-\d\d-\d\d$/D',$source) || date('Y-m-d',strtotime($source))!==$source) throw new \DomainException('Дата');
        $data = $this->call('registry?customerCode='.$this->client.'&merchantId='.$this->merchant.'&date='.$source);
        if (!is_array($data['Registry'] ?? null)) throw new \DomainException('Реестр недоступен');
        $rows = [];
        foreach ($data['Registry'] as $group) foreach ($group['payments'] as $payment) {
            $rows[] = ['id'=>$this->id($payment['operationId']),'amount'=>Money::minor($payment['amount']),
                'fee'=>Money::minor($payment['commission']),'net'=>Money::minor($payment['enrollmentAmount']),
                'status'=>$payment['status'] ?? '', 'time'=>$payment['time'],'number'=>$payment['number']];
        }
        return $rows;
    }

    public function subscribe(array $intent)
    {
        if (empty($intent['consent']) || !empty($intent['hold'])) throw new \DomainException('Проверьте согласие');
        $data = $this->base($intent);
        if ($intent['billing']==='merchant' && !isset($intent['schedule'])) {
            $data['recurring'] = true;
        } elseif ($intent['billing']==='bank' && isset($intent['schedule'])) {
            $opt = $intent['schedule'];
            $limits = ['Day'=>100,'Month'=>84,'Year'=>10];
            $period = $opt['period'];
            $n = $opt['trancheCount'];
            if (!isset($limits[$period]) || !is_int($n) || $n<1 || $n>$limits[$period] ||
                (isset($opt['daysInPeriod']) && ($period!=='Day' || !is_int($opt['daysInPeriod']) || $opt['daysInPeriod']<1))) throw new \DomainException('Расписание');
            $data['Options'] = array_intersect_key($opt,array_flip(['period','trancheCount','daysInPeriod']));
        } else throw new \DomainException('Режим подписки');
        return $this->call(isset($data['Items']) ? 'subscriptions_with_receipt' : 'subscriptions','POST',$data);
    }

    public function subscriptions($page,$recurring)
    {
        if (!is_int($page) || $page<1 || !is_bool($recurring)) throw new \DomainException('Страница подписок');
        $data = $this->call('subscriptions?customerCode='.$this->client.'&page='.$page.'&perPage=100&recurring='.($recurring ? 'true' : 'false'));
        if (!is_array($data['Subscription'] ?? null)) throw new \DomainException('Список подписок недоступен');
        $rows = [];
        foreach ($data['Subscription'] as $entry) {
            if (!$this->owned($entry)) continue;
            $rows[] = ['id'=>$this->id($entry['operationId']),'reference'=>$entry['paymentLinkId'] ?? '',
                'amount'=>Money::minor($entry['amount']),'hasItems'=>!empty($entry['Items'])];
        }
        return $rows;
    }

    public function subscription($id) { return $this->call('subscriptions/'.$this->id($id).'/status'); }
    public function cancelSchedule($id) { return $this->call('subscriptions/'.$this->id($id).'/status','POST',['status'=>'Cancelled']); }
    public function chargeCycle($id,$amount)
    {
        if (!is_int($amount) || $amount<=0) throw new \DomainException('Сумма');
        return $this->call('subscriptions/'.$this->id($id).'/charge','POST',['amount'=>$amount/100]);
    }
}
return new Bank();
