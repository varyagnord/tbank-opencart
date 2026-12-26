<?php
namespace OpenCarter\Acquiring\Core;

/** Standard OpenCart adapter. No UI unless the provider declares receipt routes. */
trait FiscalSettings
{
    public $cashboxes;
    private $baseProvider;
    public function forOrder(array $row)
    {
        if (!$this->cashboxes || ($row['route'] ?? 'bank')==='bank') return $this->provider;
        $current=$this->provider->services();
        if ($current->supports('receiptComposer') && $current->port('receiptComposer')->group()===$row['group']) return $this->provider;
        return $this->cashboxes->resolve($this->baseProvider,$row['group']);
    }

    private function configureReceipts($config)
    {
        if (empty($this->profile['receipts'])) return;
        $policy=$this->profile['receipts'];
        $this->baseProvider=$this->provider;
        $direct=$policy['direct'] ?? [];
        if (array_diff($direct,['sale','advance'])) throw new \LogicException('Unknown receipt mode');
        if ($direct) {
            require_once __DIR__.'/Registers.php';
            $this->cashboxes=new CashboxProfiles(self::CODE,$config,$policy);
            $this->provider=$this->cashboxes->resolve($this->baseProvider);
            $this->profile['commands']['cashbox']=[];
            $this->profile['command_sections']['cashbox']='fiscal';
            $this->profile['admin_requires']['cashbox']=['edit'];
        }
        $this->profile=ReceiptOptions::expand($this->profile,$this->provider);
    }

    public function receiptAdmin($editable,$opened=false)
    {
        if (!$this->cashboxes || !$editable || !$this->module->allows('cashbox')) return [];
        return ['vault'=>$this->cashboxes->view()+['open'=>$opened]];
    }

    public function saveCashbox($db,array $post)
    {
        if (!$this->cashboxes || !$this->module->allows('cashbox') || !is_array($post['box'] ?? null)) {
            throw new \DomainException('Проверьте профиль кассы');
        }
        $input=$post['box'];
        foreach ($input as $k=>$v) if (is_string($v)) $input[$k]=html_entity_decode($v,ENT_QUOTES,'UTF-8');
        return $this->cashboxes->save($db,$this->config,$input,(bool)$this->value('status'));
    }

    public function receiptsReady($verifyLive=false)
    {
        if (empty($this->profile['receipts'])) return true;
        if (!$this->value('checked') || !isset($this->module->fields()['fiscal']['choices'][$this->value('fiscal')])) return false;
        if ($this->value('fiscal')!=='bank' && !$this->provider->services()->supports('receiptComposer')) return false;
        if (!$verifyLive && $this->value('fiscal')!=='bank') {
            $saved=(string)$this->config->get($this->prefix.'register_binding');
            $active=$this->registerBinding();
            // Existing DigitalKassa installations acquire their first binding on the next save.
            if ($saved!==$active && !(!empty($this->profile['receipts']['legacy_digital']) && $saved==='' && strpos($active,'digital:')===0)) return false;
        }
        return true;
    }

    public function registerDiagnostic($probe=false)
    {
        if ($this->value('fiscal')==='bank') return 'Чек оформляет банк';
        $services=$this->provider->services();
        if (!$services->supports('receiptComposer')) return 'Проверьте подключение отдельной кассы';
        $register=$services->port('receiptComposer');
        $label=$register instanceof TrackedReceipt ? $register->label() : ($register instanceof DigitalKassa ? 'DigitalKassa' : 'Отдельная касса');
        if ($probe && $register instanceof RegisterSession) {
            $register->authenticate();
            return $label.' · авторизация успешна. Проверьте группу касс у оператора.';
        }
        return $label.' · реквизиты заданы. Доступ оператора не проверен.';
    }

    public function registerBinding()
    {
        $services=$this->provider->services();
        if (!$services->supports('receiptComposer')) return '';
        $register=$services->port('receiptComposer');
        return $register instanceof TrackedReceipt ? $register->group() : 'digital:'.hash('sha256',$register->group());
    }

    public function value($key) { return $this->values[$this->prefix.$key] ?? null; }
    public function productRule($taxClass)
    {
        $base = ['vat'=>$this->value('vat'),'object'=>$this->value('object')];
        foreach ($base as $key=>$fallback) {
            $saved = $this->config->get($this->prefix.'class_'.$taxClass.'_'.$key);
            if ($saved===null || $saved==='inherit') continue;
            if ($saved==='blocked' || !isset($this->profile['fields'][$key]['choices'][$saved])) {
                throw new \DomainException('Для налогового класса нужен отдельный маршрут фискализации');
            }
            $base[$key] = $saved;
        }
        if ($base['object']==='marked' && (empty($this->profile['receipts']['marking']) || $this->value('fiscal')!=='advance' || !$this->provider->services()->supports('marking'))) {
            throw new \DomainException('Для маркировки нужна отдельная касса с проверкой и предоплатой');
        }
        return $base;
    }

    public function taxClasses(array $classes)
    {
        if (empty($this->profile['receipts'])) return;
        foreach ($classes as $row) {
            foreach (['vat','object'] as $key) {
                $name = 'class_'.(int)$row['tax_class_id'].'_'.$key;
                $spec = $this->profile['fields'][$key];
                unset($spec['note']);
                $spec['default'] = 'inherit';
                $spec['choices'] = ['inherit'=>'Как в общих настройках','blocked'=>'Не принимать оплату']+$spec['choices'];
                $spec['label'] = $row['title'].' · '.$spec['label'];
                $spec['help'] = 'Правило налогового класса сохраняется в составе платежа.';
                $spec['example'] = 'Выберите «Не принимать оплату» для класса маркированной продукции.';
                $this->profile['fields'][$name] = $spec;
                $this->profile['field_sections'][$name] = 'fiscal';
                $saved = $this->config->get($this->prefix.$name);
                $this->values[$this->prefix.$name] = ($saved===null || $saved==='') ? 'inherit' : $saved;
            }
        }
        $this->module=new PaymentModule($this->provider,$this->profile);
    }

}

final class ReceiptOptions
{
    /** Filter declared payment paths before applying operator and terminal restrictions. */
    public static function expand(array $profile,Provider $provider)
    {
        $policy=$profile['receipts'];
        $services=$provider->services();
        $direct=$policy['direct'] ?? [];
        $choices=[];
        if (!empty($policy['bank'])) $choices['bank']=$policy['bank'];
        $register=$services->supports('receiptComposer') ? $services->port('receiptComposer') : null;
        $name=$register instanceof TrackedReceipt ? $register->label() : ($register instanceof DigitalKassa ? 'DigitalKassa' : 'Отдельная касса');
        $required=['service.fiscalSubmit','service.fiscalStatus','service.receiptComposer'];
        $ports=[];
        foreach ($direct as $route) {
            $choices[$route]=$name.($route==='advance' ? ' · предоплата и зачёт' : ' · полный расчёт');
            $ports[$route]=$required;
        }
        if (!$choices) throw new \LogicException('Missing receipt modes');
        $choice=static function ($label,$values,$help,$example) {
            return ['label'=>$label,'type'=>'select','choices'=>$values,'default'=>key($values),'help'=>$help,'example'=>$example];
        };
        $fields=[
            'fiscal'=>$choice('Чеки',$choices,'Выберите, кто оформляет чек. Доступны только способы, совместимые с настройками банка и кассы.','При предоплате оформите зачёт при передаче товара.')+['id'=>'acq-fiscal','choice_requires'=>$ports],
            'timezone'=>$choice('Часовой пояс кассы',[2=>'Москва · UTC+3',1=>'Калининград · UTC+2',3=>'Самара · UTC+4',
            4=>'Екатеринбург · UTC+5',5=>'Омск · UTC+6',6=>'Красноярск · UTC+7',7=>'Иркутск · UTC+8',
            8=>'Якутск · UTC+9',9=>'Владивосток · UTC+10',10=>'Магадан · UTC+11',11=>'Камчатка · UTC+12'],
            'Для прямого подключения кассы.','Укажите часовой пояс места расчёта.')
            + ['requires'=>['service.fiscalSubmit'],'visible_if'=>['fiscal'=>['sale','advance']]],
        'tax'=>$choice('Налогообложение',['osn'=>'ОСН','usn_income'=>'УСН доходы','usn_income_outcome'=>'УСН доходы минус расходы','esn'=>'ЕСХН','patent'=>'Патент'],
            'Система должна быть подключена на кассе.','Сверьте с карточкой регистрации ККТ.'),
        'vat'=>$choice('НДС',['none'=>'Без НДС','vat0'=>'0%','vat5'=>'5%','vat7'=>'7%','vat10'=>'10%','vat22'=>'22%'],
            'Ставка по умолчанию для товаров и доставки.','Для предоплаты расчётная ставка определяется автоматически.'),
        'object'=>$choice('Предмет расчёта',['goods'=>'Товар без маркировки','service'=>'Услуга','work'=>'Работа','marked'=>'Маркированный товар'],
            'Для отдельных налоговых классов можно изменить тип.','Доставка всегда передаётся как услуга. Маркировка доступна с предоплатой и подключённой проверкой кассы.')+
            ['choice_requires'=>['marked'=>['service.marking']],'choice_when'=>['marked'=>['fiscal'=>['advance']]]],
        'checked'=>['type'=>'checkbox','default'=>0,'label'=>'Я проверил НДС и правила для маркированных товаров','help'=>'Проверьте правила всех налоговых классов магазина.','example'=>'Для встроенных чеков исключите маркированные товары. Для отдельной кассы требуется проверка разрешения продажи.']
        ];
        if (!$direct) unset($fields['timezone']);
        if (!$direct || empty($policy['marking']) || !in_array('advance',$direct,true)) {
            unset($fields['object']['choices']['marked']);
        }
        $fields['object']['note']=isset($fields['object']['choices']['marked']) && $services->supports('marking')
            ? 'Для маркировки выберите предоплату с зачётом и сканируйте Data Matrix при выдаче.'
            : 'Проверка маркировки недоступна. Для таких товаров выберите «Не принимать оплату» в правилах налоговых классов.';
        if ($direct && !$register) $fields['fiscal']['note']='Чтобы выбрать другую схему, добавьте кассу и активируйте её профиль.';
        if ($direct && $register) $fields['fiscal']['note']='Подключена касса «'.$name.'». Для отдельных чеков нужна точка без встроенной кассы банка.';
        if (!isset($profile['sections'])) $profile['sections']=['connection'=>[]];
        if (!isset($profile['sections']['fiscal'])) $profile['sections']['fiscal']=[];
        $profile['groups']['fiscal']='Фискализация';
        foreach ($fields as $key=>$field) {
            $profile['fields'][$key]=$field;
            $profile['field_sections'][$key]='fiscal';
        }
        $profile['validation'][]=['field'=>'checked','active'=>true,'message'=>'Проверьте НДС и правила маркировки, затем подтвердите их на вкладке чеков.'];
        return $profile;
    }
}
