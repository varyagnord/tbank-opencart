<?php
namespace OpenCarter\Acquiring\Core;

final class Payments
{
    private $app;
    private $bank;
    private $journal;
    private $db;

    public function __construct(Module $app,$db)
    {
        $this->app = $app;
        $this->bank = $app->provider;
        $this->db = $db;
        $this->journal = new OperationJournal($db,Module::CODE);
    }

    public function check()
    {
        $options = Uapi::options($this->bank->port('diagnose')->diagnose());
        $this->app->checkOptions($options);
        return $options;
    }

    public function basket(array $order,$amount)
    {
        $id = (int)$order['order_id'];
        $rate = (float)$order['currency_value'];
        $rows = [];
        foreach ($this->db->query("SELECT op.*,p.tax_class_id FROM ".DB_PREFIX."order_product op LEFT JOIN ".DB_PREFIX."product p ON p.product_id=op.product_id WHERE op.order_id=".$id." ORDER BY op.order_product_id")->rows as $item) {
            $qty = (int)$item['quantity'];
            if ($qty<1 || $qty!=(float)$item['quantity']) throw new \DomainException('Количество товара');
            if (!isset($item['tax_class_id'])) throw new \DomainException('Не найден налоговый класс товара');
            $rule = $this->app->productRule((int)$item['tax_class_id']);
            $extra = [];
            if ($rule['object']==='marked') {
                $this->journal->requireUnitIndex();
                $productId = (int)$item['product_id'];
                $catalog = $this->db->query("SELECT ean FROM ".DB_PREFIX."product WHERE product_id=".$productId)->row;
                $gtin = $this->bank->services()->port('marking')->productGtin($productId,$catalog['ean'] ?? '');
                if (!is_string($gtin) || !Gtin::normalize($gtin)) throw new \DomainException('Укажите GTIN товара');
                $extra['gtin'] = Gtin::normalize($gtin);
            }
            $rows[] = $extra+['name'=>$item['name'],'quantity'=>$qty,'type'=>$rule['object'],'vat'=>$rule['vat'],
                'weight'=>(int)round(100*$rate*($item['total']+$qty*$item['tax']))];
        }
        foreach ($this->db->query("SELECT * FROM ".DB_PREFIX."order_total WHERE order_id=".$id)->rows as $row) {
            if ($row['code']==='shipping' && $row['value']>0) {
                $rows[] = ['name'=>'Доставка','quantity'=>1,'type'=>'service','weight'=>(int)round(100*$rate*$row['value'])];
            } elseif (!in_array($row['code'],['shipping','sub_total','total','tax','coupon','reward'],true) && (float)$row['value']!=0) {
                throw new \DomainException('Неподдерживаемая строка итогов');
            }
        }
        $weights = array_column($rows,'weight');
        if (!$rows || min($weights)<1 || $amount>array_sum($weights)) throw new \DomainException('Проверьте итоги заказа');
        $costs = Allocation::distribute($weights,array_column($rows,'quantity'),$amount);
        $items = [];
        foreach ($rows as $i=>$row) {
            $qty = $row['quantity'];
            $extra = $costs[$i]%$qty;
            $price = (int)floor($costs[$i]/$qty);
            foreach ([$qty-$extra,$extra] as $inc=>$count) if ($count) {
                $items[] = array_intersect_key($row,['gtin'=>true])+['name'=>$row['name'],'quantity'=>$count,'price'=>$price+$inc,'vat'=>$row['vat'] ?? $this->app->value('vat'),'type'=>$row['type']];
            }
        }
        if (ReceiptPlan::total($items)!==$amount) throw new \DomainException('Проверьте сумму');
        return $items;
    }

    public function fingerprint($id,$store,$amount)
    {
        $id = (int)$id;
        $order = $this->db->query("SELECT * FROM `".DB_PREFIX."order` WHERE order_id=".$id)->row;
        $method = $order['payment_code'] ?? '';
        if (!$method && !empty($order['payment_method'])) {
            $payment = json_decode($order['payment_method'],true);
            $method = $payment['code'] ?? '';
        }
        if (!$order || (int)$order['store_id']!==$store || $order['currency_code']!=='RUB'
            || !in_array($method,[Module::CODE,Module::CODE.'.'.Module::CODE],true)
            || (int)round(100*(float)$order['total']*(float)$order['currency_value'])!==$amount) {
            throw new \DomainException('Изменились параметры заказа. Нужна сверка.');
        }
        $parts = [array_intersect_key($order,array_flip(['store_id','customer_id','email','total','currency_code','currency_value']))];
        foreach (['order_product','order_option','order_total'] as $name) {
            $parts[] = $this->db->query("SELECT * FROM ".DB_PREFIX.$name." WHERE order_id=".$id." ORDER BY ".$name."_id")->rows;
        }
        $json = json_encode($parts);
        if (!$json) throw new \DomainException('Не удалось проверить состав заказа');
        return hash('sha256',$json);
    }

    private function unchanged(array $row)
    {
        if (empty($row['fingerprint']) || $row['fingerprint']!==$this->fingerprint($row['order'],$row['store'],$row['amount'])) {
            throw new \DomainException('Изменились позиции заказа. Проверьте исходную оплату.');
        }
    }

    public function start(array $order,$amount,$site,$return)
    {
        $id = (int)$order['order_id'];
        $app = $this->app;
        $old = DB_PREFIX.'tochka_transaction';
        if ($this->db->query("SHOW TABLES LIKE '".$this->db->escape($old)."'")->num_rows &&
            $this->db->query("SELECT order_id FROM ".$old." WHERE order_id=".$id." LIMIT 1")->num_rows) {
            throw new \DomainException('У заказа уже есть платёж');
        }
        foreach (['tbank_transaction','tbank_init'] as $name) {
            $table = DB_PREFIX.$name;
            if ($this->db->query("SHOW TABLES LIKE '".$this->db->escape($table)."'")->num_rows &&
                $this->db->query("SELECT order_id FROM ".$table." WHERE order_id=".$id." LIMIT 1")->num_rows) {
                throw new \DomainException('Уже есть попытка оплаты другим способом');
            }
        }
        $previous = $this->journal->get($id);
        if (!$app->available($amount) || ($previous && ($previous['phase']!=='expired' || $previous['owner']!==$app->identity()
            || !empty($previous['busy']) || !empty($previous['docs']) || !empty($previous['applied'])))) throw new \DomainException('Проверьте существующий платёж');
        $fingerprint = $this->fingerprint($id,(int)$order['store_id'],$amount);
        $this->check();
        $row = ['fingerprint'=>$fingerprint,'order'=>$id,'store'=>(int)$order['store_id'],'amount'=>$amount,'owner'=>$app->identity(),
            'route'=>$app->value('fiscal'),'mode'=>$app->value('channel'),'hold'=>$app->value('flow')==='hold',
            'ref'=>bin2hex(random_bytes(16)),'phase'=>'pending','busy'=>'create','returned'=>0,
            'tax'=>$app->value('tax'),'timezone'=>(int)$app->value('timezone'),'email'=>$order['email'],'site'=>$site,'paid'=>(int)$app->value('paid'),
            'group'=>$app->value('fiscal')==='bank' ? '' : $this->composer()->group(),'items'=>$this->basket($order,$amount)];
        if (!filter_var($order['email'],FILTER_VALIDATE_EMAIL) || strpos($return,'https://')!==0) throw new \DomainException('Проверьте email и HTTPS');
        if ($row['route']!=='bank') $this->composer()->compose($row,$row['route'],$this->station());
        $this->unchanged($row);
        if (!OrderOwner::acquire($this->db,$row['store'],$id,Module::CODE)) throw new \DomainException('Платёж уже начат через другой банк');
        if ($previous) $row['rev'] = $previous['rev'];
        $this->journal->save($row,'init');
        $created = $this->bank->port('create')->create($row+['return'=>$return]);
        $row['id'] = $created['id'];
        $row['busy'] = '';
        $this->journal->save($row,'linked');
        return $created['url'];
    }

    private function composer()
    {
        return $this->bank->services()->port('receiptComposer');
    }

    private function station()
    {
        $services = $this->bank->services();
        return $services->supports('marking') ? $services->port('marking') : null;
    }

    private function fiscal(array &$row,$kind,array $sale,$slot=null)
    {
        if ($row['group']!==$this->composer()->group()) throw new \DomainException('Проверьте группу касс');
        if ($slot===null) $slot = $kind;
        $old = $row['docs'][$slot] ?? [];
        if (($old['state'] ?? '')==='registered') return;
        $key = $row['ref'].$slot;
        if (!$old) {
            $this->unchanged($row);
            $body = $this->composer()->compose($sale,$kind,$this->station());
            $row['settled'] = false;
            $row['docs'][$slot] = ['state'=>'pending'];
            $this->journal->save($row,'receipt_queued');
            $proof = $this->bank->services()->port('fiscalSubmit')->submit($key,$body);
        } else {
            $proof = $this->bank->services()->port('fiscalStatus')->status($key);
        }
        $row['docs'][$slot] = $proof;
        $this->journal->save($row,'receipt_'.$proof['state']);
        if ($proof['state']!=='registered') throw new \DomainException('Ожидаем подтверждение кассы');
    }

    public function sync($order,$action='sync',$selection=[],$expected=null,$scope='auto',array $scans=[])
    {
        $row = $this->journal->get($order);
        if (!$row || $row['owner']!==$this->app->identity()) throw new \DomainException('Заказ не найден для этой точки');
        if (!OrderOwner::acquire($this->db,$row['store'],$row['order'],Module::CODE)) throw new \DomainException('Проверьте принадлежность заказа');
        if ($expected!==null && $expected!==$row['rev']) throw new \DomainException('Обновите данные платежа');
        $this->unchanged($row);
        $id = $row['id'] ?? $this->bank->port('lookup')->lookup($row['ref']);
        $obs = $this->bank->read($id);
        $ev = $obs->evidence();
        $phase = $obs->phase();
        $allowed = ['pending'=>['pending','held','paid','expired','refunded','refunding','part_refunded'],
            'held'=>['held','paid','expired','refunding','part_refunded','refunded'],'paid'=>['paid','refunding','part_refunded','refunded'],
            'refunding'=>['refunding','part_refunded','refunded'],'part_refunded'=>['part_refunded','refunding','refunded'],
            'refunded'=>['refunded'],'expired'=>['expired']];
        if ($obs->amount()!==$row['amount'] || ($ev['ref']!=='' && $ev['ref']!==$row['ref'])
            || (empty($row['id']) && $ev['ref']!==$row['ref']) || $ev['returned']<$row['returned']
            || !in_array($phase,$allowed[$row['phase']],true) || ($phase==='held' && (!$row['hold'] || $row['mode']!=='card'))) {
            throw new \DomainException('Несовпадение данных платежа');
        }
        if ($row['phase']!==$phase || $row['returned']!==$ev['returned']) unset($row['failure']);
        $row['id'] = $id;
        $row['settled'] = $phase==='expired';
        $row['verifiedMode'] = $ev['type'];
        if (!empty($ev['paidAt'])) $row['paidAt'] = $ev['paidAt'];
        $row['phase'] = $phase;
        $row['returned'] = $ev['returned'];
        if ($row['busy']==='create' || ($row['busy']==='capture' && $phase==='paid') ||
            ($row['busy']==='refund' && in_array($phase,['part_refunded','refunded'],true)
            && $row['refund']['amount']===$row['returned'])) $row['busy'] = '';
        $this->journal->save($row,'bank_'.$phase);
        if ($row['busy']!=='') throw new \DomainException('Ожидаем подтверждение банка. Не повторяйте операцию.');
        if ($action!=='sync') {
            $available = Fulfilment::actions($this->bank,$row,['close'=>true,'capture'=>true,'refund'=>true]);
            if (empty($available[$action])) throw new \DomainException('Действие недоступно. Обновите статус.');
        }
        if ($row['route']!=='bank') {
            if ($phase==='paid') $this->fiscal($row,$row['route'],$row);
            foreach (($row['deliveries'] ?? []) as $slot=>$delivery) {
                $this->fiscal($row,'close',array_replace($row,$delivery),$slot);
            }
            if (in_array($phase,['part_refunded','refunded'],true)) {
                if (empty($row['refund']) || $row['returned']!==$row['refund']['amount']) throw new \DomainException('Сверьте состав возврата');
                $this->fiscal($row,$row['refund']['kind'],array_replace($row,$row['refund']));
            }
            if ($action==='close') {
                if ($row['route']!=='advance' || ($row['docs']['advance']['state'] ?? '')!=='registered'
                    || !in_array($phase,['paid','part_refunded'],true)) throw new \DomainException('Зачёт недоступен');
                $used = $row['delivered'] ?? [];
                if (($row['refund']['kind'] ?? '')==='returnAdvance') {
                    foreach ($row['refund']['items'] as $key=>$item) $used[$key] = ($used[$key] ?? 0)+$item['quantity'];
                }
                $items = ReceiptPlan::select($row['items'],$used,$selection);
                $items = MarkedUnits::bind($items,$scans,$row['deliveries'] ?? [],'close');
                $slot = 'close'.count($row['deliveries'] ?? []);
                $delivery = ['amount'=>ReceiptPlan::total($items),'items'=>$items];
                $row['deliveries'][$slot] = $delivery;
                foreach ($selection as $key=>$qty) $row['delivered'][$key] = ($row['delivered'][$key] ?? 0)+$qty;
                $this->fiscal($row,'close',array_replace($row,$delivery),$slot);
            }
        } elseif ($action==='close') throw new \DomainException('Зачёт недоступен');
        if (in_array($action,['capture','refund'],true)) {
            if ($this->bank->decision($action,$phase)!=='allowed' || $ev['type']!==$row['mode']) throw new \DomainException('Операция недоступна');
            $amount = null;
            if ($action==='refund') {
                $items = ReceiptPlan::select($row['items'],[],$selection);
                $amount = ReceiptPlan::total($items);
                if ($row['route']==='bank' && $amount!==$row['amount']) throw new \DomainException('Нужна сверка состава чека с банком');
                $kind = Fulfilment::refundKind($row,$selection,$scope);
                $items = MarkedUnits::bind($items,$scans,$row['deliveries'] ?? [],$kind);
                if ($row['route']!=='bank') {
                    if ($row['group']!==$this->composer()->group()) throw new \DomainException('Проверьте группу касс');
                    $this->composer()->compose(array_replace($row,['items'=>$items,'amount'=>$amount]),$kind,$this->station());
                }
                $row['refund'] = ['items'=>$items,'amount'=>$amount,'kind'=>$kind];
            }
            $this->unchanged($row);
            $row['busy'] = $action;
            $this->journal->save($row,$action.'_queued');
            $this->bank->adjust($action,new Adjustment($id,$amount));
        }
        if ($action==='sync' && !empty($row['failure'])) {
            unset($row['failure']);
            $this->journal->save($row,'recovered');
        }
        if (!$row['busy'] && (($phase==='paid' && ($row['applied'] ?? '')==='done') ||
            in_array($phase,['part_refunded','refunded'],true))) {
            $row['settled'] = true;
            $this->journal->save($row);
        }
        return $row;
    }

    public function apply(array $row,callable $history,?callable $recorded=null)
    {
        if ($row['phase']!=='paid' || !empty($row['busy']) || ($row['applied'] ?? '')==='done') return;
        $this->unchanged($row);
        if (($row['applied'] ?? '')==='started') {
            if (!$recorded || !$recorded($row)) throw new \DomainException('Проверьте историю заказа перед продолжением');
        } else {
            $row['applied'] = 'started';
            $this->journal->save($row,'history_started');
            $history($row);
            if ($recorded && !$recorded($row)) throw new \DomainException('История заказа не подтверждена');
        }
        $row['applied'] = 'done';
        $row['settled'] = true;
        $this->journal->save($row,'history_done');
    }
}
