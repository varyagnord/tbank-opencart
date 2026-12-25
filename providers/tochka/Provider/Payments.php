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
        $r = $this->bank->port('diagnose')->diagnose();
        if (!in_array($this->app->value('channel'),$r['paymentModes'],true)) throw new \DomainException('Способ оплаты не подключён');
        if (($this->app->value('fiscal')==='bank')!==!empty($r['cashbox'])) throw new \DomainException('Проверьте кассу торговой точки');
    }

    public function basket(array $order,$amount)
    {
        $id = (int)$order['order_id'];
        $rate = (float)$order['currency_value'];
        $rows = [];
        foreach ($this->db->query("SELECT * FROM ".DB_PREFIX."order_product WHERE order_id=".$id." ORDER BY order_product_id")->rows as $item) {
            $qty = (int)$item['quantity'];
            if ($qty<1 || $qty!=(float)$item['quantity']) throw new \DomainException('Количество товара');
            $rows[] = ['name'=>$item['name'],'quantity'=>$qty,'type'=>$this->app->value('object'),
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
                $items[] = ['name'=>$row['name'],'quantity'=>$count,'price'=>$price+$inc,'vat'=>$this->app->value('vat'),'type'=>$row['type']];
            }
        }
        if (ReceiptPlan::total($items)!==$amount) throw new \DomainException('Проверьте сумму');
        return $items;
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
        if (!$app->available($amount) || $this->journal->get($id)) throw new \DomainException('Проверьте существующий платёж');
        $this->check();
        $row = ['order'=>$id,'store'=>(int)$order['store_id'],'amount'=>$amount,'owner'=>$app->identity(),
            'route'=>$app->value('fiscal'),'mode'=>$app->value('channel'),'hold'=>$app->value('flow')==='hold',
            'ref'=>bin2hex(random_bytes(16)),'phase'=>'pending','busy'=>'create','returned'=>0,
            'tax'=>$app->value('tax'),'timezone'=>(int)$app->value('timezone'),'email'=>$order['email'],'site'=>$site,'paid'=>(int)$app->value('paid'),
            'group'=>$app->value('fiscal')==='bank' ? '' : getenv('DK_GROUP'),'items'=>$this->basket($order,$amount)];
        if (!filter_var($order['email'],FILTER_VALIDATE_EMAIL) || strpos($return,'https://')!==0) throw new \DomainException('Проверьте email и HTTPS');
        if ($row['route']!=='bank') DigitalKassa::document($row,$row['route']);
        $this->journal->save($row);
        $created = $this->bank->port('create')->create($row+['return'=>$return]);
        $row['id'] = $created['id'];
        $row['busy'] = '';
        $this->journal->save($row);
        return $created['url'];
    }

    private function fiscal(array &$row,$kind,array $sale,$slot=null)
    {
        if ($row['group']!==getenv('DK_GROUP')) throw new \DomainException('Проверьте группу касс');
        if ($slot===null) $slot = $kind;
        $old = $row['docs'][$slot] ?? [];
        if (($old['state'] ?? '')==='registered') return;
        $key = $row['ref'].$slot;
        if (!$old) {
            $body = DigitalKassa::document($sale,$kind);
            $row['settled'] = false;
            $row['docs'][$slot] = ['state'=>'pending'];
            $this->journal->save($row);
            $proof = $this->bank->services()->port('fiscalSubmit')->submit($key,$body);
        } else {
            $proof = $this->bank->services()->port('fiscalStatus')->status($key);
        }
        $row['docs'][$slot] = $proof;
        $this->journal->save($row);
        if ($proof['state']!=='registered') throw new \DomainException('Ожидаем подтверждение кассы');
    }

    public function sync($order,$action='sync',$selection=[])
    {
        $row = $this->journal->get($order);
        if (!$row || $row['owner']!==$this->app->identity()) throw new \DomainException('Заказ не найден для этой точки');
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
        $row['id'] = $id;
        $row['settled'] = $phase==='expired';
        $row['phase'] = $phase;
        $row['returned'] = $ev['returned'];
        if ($row['busy']==='create' || ($row['busy']==='capture' && $phase==='paid') ||
            ($row['busy']==='refund' && in_array($phase,['part_refunded','refunded'],true)
            && $row['refund']['amount']===$row['returned'])) $row['busy'] = '';
        $this->journal->save($row);
        if ($row['busy']!=='') throw new \DomainException('Ожидаем подтверждение банка. Не повторяйте операцию.');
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
                $kind = 'return';
                if ($row['route']==='advance') {
                    $kinds = [];
                    foreach ($selection as $key=>$qty) {
                        $sent = $row['delivered'][$key] ?? 0;
                        if ($sent && $sent!==$row['items'][$key]['quantity']) throw new \DomainException('Сверьте частичную передачу позиции');
                        $kinds[$sent ? 'return' : 'returnAdvance'] = true;
                    }
                    if (count($kinds)!==1) throw new \DomainException('Разные способы расчёта в возврате');
                    $kind = key($kinds);
                }
                $row['refund'] = ['items'=>$items,'amount'=>$amount,'kind'=>$kind];
            }
            $row['busy'] = $action;
            $this->journal->save($row);
            $this->bank->adjust($action,new Adjustment($id,$amount));
        }
        if (!$row['busy'] && (($phase==='paid' && ($row['applied'] ?? '')==='done') ||
            in_array($phase,['part_refunded','refunded'],true))) {
            $row['settled'] = true;
            $this->journal->save($row);
        }
        return $row;
    }

    public function apply(array $row,callable $history)
    {
        if ($row['phase']!=='paid' || !empty($row['busy']) || isset($row['applied'])) return;
        $row['applied'] = 'started';
        $this->journal->save($row);
        $history($row);
        $row['applied'] = 'done';
        $row['settled'] = true;
        $this->journal->save($row);
    }
}
