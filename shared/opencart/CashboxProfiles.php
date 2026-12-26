<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__.'/Credentials.php';

/** One sealed settings row per product and store, outside the payment module's replace-all settings group. */
final class CashboxProfiles
{
    private $store;
    private $key;
    private $cipher;
    private $profiles=[];
    private $active='';
    private $valid=true;
    public function __construct($code,$config)
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,20}$/D',$code)) throw new \LogicException('Product');
        $this->store=(int)$config->get('config_store_id');
        $this->key='acq_box_'.$code.'_'.$this->store;
        $this->cipher=(string)$config->get($this->key);
        if ($this->cipher==='') return;
        try {
            $data=json_decode(Credentials::open($this->cipher,$this->store,'acq-vault:'.$this->key),true);
            if (!isset($data['profiles'],$data['active']) || !is_array($data['profiles']) ||
                ($data['active']!=='' && !isset($data['profiles'][$data['active']]))) {
                $this->valid=false;
                return;
            }
            $this->profiles=$data['profiles'];
            $this->active=$data['active'];
        } catch (\Exception $error) { $this->valid=false; }
    }
    public function enabled()
    {
        return $this->valid && strlen((string)getenv('ACQUIRING_VAULT_KEY'))>=32 && function_exists('openssl_encrypt') && function_exists('openssl_decrypt');
    }
    public function revision() { return hash('sha256',$this->cipher); }
    public function view()
    {
        $items=[];
        foreach ($this->profiles as $id=>$p) $items[$id]=$p['title'];
        return ['revision'=>$this->revision(),'active'=>$this->active,'items'=>$items,'valid'=>$this->valid,'enabled'=>$this->enabled(),
            'accounts'=>FiscalRegistry::accounts()];
    }
    public function resolve(Provider $provider,$group=null)
    {
        if (!$this->valid) return $provider->withCashbox(null,null);
        $registry=new FiscalRegistry();
        if ($group===null) {
            if ($this->active==='') return $provider;
            list($register,$station)=$registry->account($this->profiles[$this->active]);
            return $provider->withCashbox($register,$station);
        }
        foreach ($this->profiles as $p) {
            list($register,$station)=$registry->account($p);
            if ($register->group()===$group) return $provider->withCashbox($register,$station);
        }
        return $provider;
    }
    private function field(array $data,$name,$max=128)
    {
        $v=$data[$name] ?? null;
        if (!is_string($v) || trim($v)==='' || strlen($v)>$max || preg_match('/[\x00-\x1f\x7f]/',$v)) throw new \DomainException('Проверьте поля профиля кассы');
        return $name==='password' ? $v : trim($v);
    }
    private function change(array $data,$live)
    {
        $op=$this->field($data,'operation');
        $id=$data['profile'] ?? '';
        if (!is_string($id) || ($id!=='' && !isset($this->profiles[$id]))) throw new \DomainException('Выберите профиль кассы');
        if ($op==='activate') {
            if ($live) throw new \DomainException('Перед сменой кассы выключите способ оплаты и сохраните настройки.');
            $this->active=$id;
            return;
        }
        $registry=new FiscalRegistry();
        if ($op==='rotate' || $op==='test') {
            if ($id==='') throw new \DomainException('Выберите сохранённую кассу');
            $p=$this->profiles[$id];
            if ($op==='rotate') $p['password']=$this->field($data,'password',512);
            list($register)=$registry->account($p);
            if ($register instanceof RegisterSession) $register->authenticate();
            elseif ($op==='test') throw new \DomainException('Формат реквизитов верен. Доступ проверьте у оператора. Чек не отправлялся.');
            $this->profiles[$id]=$p;
            return;
        }
        if ($op!=='create' || count($this->profiles)>=16) throw new \DomainException('Невозможно добавить профиль');
        $code=$this->field($data,'provider');
        $accounts=FiscalRegistry::accounts();
        if (!isset($accounts[$code])) throw new \DomainException('Выберите кассового оператора');
        $p=['provider'=>$code,'title'=>$this->field($data,'title',90),'group'=>''];
        foreach ($accounts[$code]['fields'] as $name) $p[$name]=$this->field($data,$name,$name==='password' ? 512 : 128);
        $p['marking']=$accounts[$code]['marking'] && ($data['marking'] ?? '')==='1';
        list($register)=$registry->account($p);
        $id=substr(hash('sha256',$register->group()),0,24);
        if (isset($this->profiles[$id])) throw new \DomainException('Эта касса уже добавлена. Для смены пароля выберите её профиль.');
        foreach ($this->profiles as $other) if ($other['title']===$p['title']) throw new \DomainException('Укажите другое название профиля');
        $this->profiles[$id]=$p;
    }
    public function save($db,$config,array $data,$live)
    {
        if (!$this->enabled() || ($data['revision'] ?? '')!==$this->revision()) throw new \DomainException('Проверьте ключ хранилища и обновите страницу');
        $next=clone $this;
        $next->change($data,$live);
        if ($data['operation']==='test') return 'Касса подтвердила доступ. Чек не отправлялся.';
        $plain=json_encode(['profiles'=>$next->profiles,'active'=>$next->active]);
        if ($plain===false) throw new \DomainException('Кодировка профиля');
        $cipher=Credentials::seal($plain,$this->store,'acq-vault:'.$this->key);
        $table=DB_PREFIX.'setting';
        $where="store_id=".$this->store." AND `code`='".$this->key."' AND `key`='".$this->key."'";
        $lock='acq_'.sha1($table.$this->key);
        if ((int)$db->query("SELECT GET_LOCK('".$lock."',3) AS held")->row['held']!==1) throw new \DomainException('Настройки заняты. Повторите позже.');
        try {
            $rows=$db->query("SELECT value FROM `".$table."` WHERE ".$where." LIMIT 2")->rows;
            if (count($rows)>1 || ($rows[0]['value'] ?? '')!==$this->cipher) throw new \DomainException('Профили изменились. Обновите страницу.');
            $value=$db->escape($cipher);
            $db->query($rows ? "UPDATE `".$table."` SET value='".$value."' WHERE ".$where :
                "INSERT INTO `".$table."` SET store_id=".$this->store.",`code`='".$this->key."',`key`='".$this->key."',value='".$value."',serialized=0");
            if ($db->countAffected()!==1) throw new \DomainException('Не удалось сохранить кассу');
        } finally { $db->query("SELECT RELEASE_LOCK('".$lock."')"); }
        $config->set($this->key,$cipher);
        return $data['operation']==='activate' ? 'Профиль выбран. Проверьте способ выдачи чека и сохраните настройки оплаты.' : 'Профиль сохранён.';
    }
}
