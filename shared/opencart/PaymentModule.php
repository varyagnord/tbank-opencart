<?php
namespace OpenCarter\Acquiring\Core;

/** The product owns its metadata. Its adapter is the upper bound on exposed capabilities. */
final class PaymentModule
{
    private $profile;
    private $provider;

    public function __construct(Provider $provider, array $profile)
    {
        if (!isset($profile['code'], $profile['fields'], $profile['channels'])
            || !preg_match('/^[a-z][a-z0-9_]*$/D', $profile['code'])) {
            throw new \LogicException('Invalid payment profile');
        }
        $this->provider = $provider;
        $this->profile = $profile;
    }

    private function supported(array $item)
    {
        foreach (($item['requires'] ?? []) as $port) {
            if (!$this->provider->supports($port)) return false;
        }
        return true;
    }

    public function channels()
    {
        return array_filter($this->profile['channels'], function ($channel) {
            return $this->supported($channel);
        });
    }

    public function thresholds()
    {
        $limits = [];
        foreach ($this->channels() as $key => $channel) $limits[$key] = $channel['minimum'];
        return $limits;
    }

    public function fields()
    {
        $fields = [
            'status' => ['type'=>'select','label'=>'Статус','default'=>0,'choices'=>[1=>'Включено',0=>'Отключено'],
                'help'=>'Разрешает новые оплаты. История сохраняется.', 'example'=>'Оставьте выключенным до завершения настройки.'],
            'title' => ['type'=>'text','label'=>'Название при оформлении','default'=>$this->profile['name'],
                'help'=>'Название способа оплаты для покупателя.', 'example'=>'Укажите короткое название, например «Картой».'],
            'sort_order' => ['type'=>'number','label'=>'Порядок сортировки','default'=>1,
                'help'=>'Меньшие числа поднимают способ оплаты в списке.', 'example'=>'Значение 1 ставит способ выше способа с номером 2.'],
        ];
        foreach ($this->profile['fields'] as $name=>$spec) {
            $fields[$name] = array_replace($fields[$name] ?? [], $spec);
        }
        foreach ($this->channels() as $code=>$channel) {
            $fields['enable_'.$code] = ['type'=>'checkbox','default'=>1,'label'=>$channel['label'],
                'help'=>'Показывает способ оплаты при оформлении заказа.', 'example'=>'Отключите, чтобы временно скрыть этот способ.'];
        }
        foreach ($fields as $key=>$field) {
            if (!$this->supported($field)) {
                unset($fields[$key]);
                continue;
            }
            foreach (($field['choice_requires'] ?? []) as $choice=>$ports) {
                if (!$this->supported(['requires'=>$ports])) unset($fields[$key]['choices'][$choice]);
            }
            if ($field['type']==='select' && !array_key_exists($field['default'], $fields[$key]['choices'])) {
                throw new \LogicException('Unavailable default option for '.$key);
            }
        }
        return $fields;
    }

    public function defaults($prefix)
    {
        $result = [];
        foreach ($this->fields() as $key=>$field) $result[$prefix.$key] = $field['default'];
        return $result;
    }

    public function checkboxes($prefix)
    {
        $keys = [];
        foreach ($this->fields() as $key=>$field) {
            if ($field['type']==='checkbox') $keys[] = $prefix.$key;
        }
        return $keys;
    }

    /** Only known controls can be stored. Specialised providers validate their own extra panels. */
    public function normalize(array $post, $prefix)
    {
        $values = [];
        foreach ($this->fields() as $key=>$field) {
            $name = $prefix.$key;
            $value = $post[$name] ?? ($field['type']==='checkbox' ? 0 : $field['default']);
            if (!is_scalar($value)) throw new \InvalidArgumentException($field['label']);
            $value = trim((string)$value);
            switch ($field['type']) {
                case 'checkbox':
                    if (!in_array($value, ['0','1'], true)) throw new \InvalidArgumentException($field['label']);
                    $value = (int)$value;
                    break;
                case 'select':
                    if (!array_key_exists($value, $field['choices'])) throw new \InvalidArgumentException($field['label']);
                    break;
                case 'number':
                    if (!preg_match('/^-?[0-9]{1,8}$/D', $value)) throw new \InvalidArgumentException($field['label']);
                    $value = (int)$value;
                    break;
                case 'text':
                    if ($value === '' || strlen($value)>240 || preg_match('/[<>\\x00-\\x1f]/', $value)) throw new \InvalidArgumentException($field['label']);
                    break;
                default: throw new \LogicException('Unknown field type');
            }
            $values[$name] = $value;
        }
        return $values;
    }

    public function actions($phase)
    {
        return PaymentPolicy::actions($this->provider, $phase);
    }

    /** Resolve only explicit bindings. Do not construct PHP method names from the HTTP request. */
    public function allows($action)
    {
        $required = $this->profile['commands'][$action] ?? null;
        return $required !== null && $this->supported(['requires'=>$required]);
    }

    public function dispatch($action, array $handlers)
    {
        if (!$this->allows($action) || !isset($handlers[$action])) {
            throw new \DomainException('Действие недоступно.');
        }
        return $handlers[$action]();
    }
}
