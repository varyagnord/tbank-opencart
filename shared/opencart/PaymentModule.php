<?php
namespace OpenCarter\Acquiring\Core;

/** The product owns its metadata. Its adapter is the upper bound on exposed capabilities. */
final class PaymentModule
{
    private $profile;
    private $provider;
    private $limits = [];

    /** A verified connection can narrow existing options, never invent one. */
    public function restricted(array $choices)
    {
        $copy = clone $this;
        foreach ($choices as $key=>$values) {
            if (!is_array($values)) throw new \LogicException('Invalid option scope');
            foreach ($values as $value) {
                if (!is_string($value) && !is_int($value)) throw new \LogicException('Invalid option value');
            }
            $copy->limits[$key] = isset($this->limits[$key]) ? array_intersect($this->limits[$key],$values) : $values;
        }
        return $copy;
    }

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
            if (strpos($port,'service.')===0) {
                if (!$this->provider->services()->supports(substr($port,8))) return false;
            } elseif (!$this->provider->supports($port)) return false;
        }
        return true;
    }

    public function documentation()
    {
        return isset($this->sections()['guide']) ? ($this->profile['documentation'] ?? []) : [];
    }

    public function sections()
    {
        $sections = [];
        foreach (($this->profile['sections'] ?? ['connection'=>[]]) as $id=>$requires) {
            if ($this->supported(['requires'=>$requires])) $sections[$id] = true;
        }
        return $sections;
    }

    public function statusFields()
    {
        $fields = [];
        foreach (($this->profile['status_fields'] ?? []) as $key=>$field) {
            if ($this->supported($field)) $fields[$key] = $field;
        }
        return $fields;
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
        $sections = $this->sections();
        foreach ($fields as $key=>$field) {
            $section = $this->profile['field_sections'][$key] ?? 'connection';
            if (!isset($sections[$section])) {
                unset($fields[$key]);
                continue;
            }
            if (!$this->supported($field)) {
                unset($fields[$key]);
                continue;
            }
            foreach (($field['choice_requires'] ?? []) as $choice=>$ports) {
                if (!$this->supported(['requires'=>$ports])) unset($fields[$key]['choices'][$choice]);
            }
            if ($field['type']==='select' && !array_key_exists($field['default'], $fields[$key]['choices'])) {
                if ($key!=='fiscal' || empty($this->profile['receipts'])) throw new \LogicException('Unavailable default option for '.$key);
            }
            if ($field['type']==='select' && isset($this->limits[$key])) {
                $fields[$key]['choices'] = array_intersect_key($fields[$key]['choices'],array_flip($this->limits[$key]));
            }
        }
        if (isset($fields['fiscal']) && !empty($this->profile['receipts'])) {
            $routes=$fields['fiscal']['choices'];
            if (!$routes) {
                $fields['fiscal']['note']='Для этой торговой точки нет подходящей схемы. Проверьте подключение кассы и условия банка.';
            } elseif (isset($this->limits['fiscal']) && !array_diff($this->limits['fiscal'],['bank'])) {
                $fields['fiscal']['note']='Для этой торговой точки банк разрешил только встроенные чеки. Для отдельной кассы выберите другую точку.';
            }
            if (!isset($routes['advance'])) {
                foreach ($fields as $id=>$item) {
                    if (isset($item['choice_when']['marked']['fiscal'])) unset($fields[$id]['choices']['marked']);
                }
                if (isset($fields['object'])) $fields['object']['note']='Для маркированных товаров нужна предоплата с проверкой маркировки. Исключите такие товары в правилах налоговых классов.';
                if (!isset($routes['sale'])) unset($fields['timezone']);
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
    /** Profile-driven preflight. Secrets and remote data enter only as booleans. */
    public function settingsIssues(array $post,$prefix,array $facts)
    {
        $issues=[];
        $fields=$this->fields();
        $enabled=($post[$prefix.'status'] ?? '')==='1' || ($post[$prefix.'status'] ?? '')===1;
        foreach (($this->profile['validation'] ?? []) as $rule) {
            $name=$rule['field'];
            if (isset($issues[$name]) || (!empty($rule['active']) && !$enabled)) continue;
            $value=$post[$prefix.$name] ?? '';
            $value=is_scalar($value) ? trim((string)$value) : '';
            if (isset($rule['fact'])) {
                $ok=($facts[$rule['fact']] ?? false)===true;
            } elseif (!isset($fields[$name])) {
                continue;
            } elseif (isset($rule['pattern'])) {
                $ok=preg_match($rule['pattern'],$value)===1;
            } else {
                $ok=$value!=='' && $value!=='0';
            }
            if (!$ok) $issues[$name]=$rule['message'];
        }
        return $issues;
    }

    public function commandProblem($action,array $grants)
    {
        if (!is_string($action) || $action==='') return 'Форма не передала действие. Обновите страницу и нажмите нужную кнопку ещё раз.';
        if (!$this->allows($action)) return 'Действие недоступно для выбранного способа оплаты или кассы.';
        if (empty($grants[$action])) return 'Проверьте подключение и права на выполнение этой операции.';
        return '';
    }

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
        foreach ($this->fields() as $key=>$field) {
            $selected = $values[$prefix.$key];
            foreach (($field['choice_when'][$selected] ?? []) as $source=>$allowed) {
                if (!in_array($values[$prefix.$source] ?? null,$allowed,true)) throw new \InvalidArgumentException($field['label']);
            }
        }
        return $values;
    }

    /** Parse explicit bank operation amounts without floating point or silent rounding. */
    public static function adjustmentInput(array $post)
    {
        $mode = $post['mode'] ?? '';
        $raw = $post['amount_rub'] ?? '';
        if (!is_string($mode) || (!is_string($raw) && !is_int($raw))) {
            throw new \InvalidArgumentException('Проверьте режим и сумму операции.');
        }
        $amount = null;
        $raw = trim((string)$raw);
        if ($raw !== '') {
            if (!preg_match('/^([0-9]+|[0-9]{1,3}(?:[ \x{00a0}\x{202f}][0-9]{3})+)(?:[.,]([0-9]{1,2}))?$/uD', $raw, $parts)) {
                throw new \InvalidArgumentException('Укажите сумму в рублях с точностью до копейки, например 1500,50.');
            }
            $digits = ltrim(preg_replace('/[^0-9]/', '', $parts[1]).str_pad($parts[2] ?? '', 2, '0'), '0');
            $amount = (int)$digits;
            if ($amount <= 0 || (string)$amount !== $digits) {
                throw new \InvalidArgumentException('Проверьте сумму операции.');
            }
        }
        // Preserve the old amount-only request format. Never upgrade malformed input to a full operation.
        if (!array_key_exists('mode', $post) && $amount !== null) $mode = 'custom';
        if (!in_array($mode, ['full','items','custom'], true) || (($mode === 'custom') !== ($amount !== null))
            || ($mode !== 'items' && isset($post['selected_items']))) {
            throw new \InvalidArgumentException('Проверьте режим операции и выбранные позиции.');
        }
        return [$mode, $amount];
    }

    public function actions($phase)
    {
        $actions = PaymentPolicy::actions($this->provider, $phase);
        foreach ($actions as $port=>$allowed) {
            $command = $this->profile['action_commands'][$port] ?? $port;
            $actions[$port] = $allowed && $this->allows($command);
        }
        return $actions;
    }

    /** Resolve only explicit bindings. Do not construct PHP method names from the HTTP request. */
    public function allows($action)
    {
        $section = $this->profile['command_sections'][$action] ?? null;
        if ($section!==null && !isset($this->sections()[$section])) return false;
        $required = $this->profile['commands'][$action] ?? null;
        if ($required === null || !$this->supported(['requires'=>$required])) return false;
        // A shared command (e.g. Cancel) needs at least one backing port.
        // The current phase then determines which specific port may be used.
        $mapped = false;
        foreach (($this->profile['action_commands'] ?? []) as $port=>$command) {
            if ($command !== $action) continue;
            $mapped = true;
            if ($this->provider->supports($port)) return true;
        }
        return !$mapped;
    }

    /** The form and the POST handler share the same deny-by-default permission map. */
    public function adminCommands(array $context)
    {
        $allowed = [];
        foreach (($this->profile['admin_requires'] ?? []) as $command=>$requirements) {
            $allowed[$command] = $this->allows($command);
            foreach ($requirements as $key) {
                if (($context[$key] ?? false)!==true) $allowed[$command] = false;
            }
        }
        return $allowed;
    }

    public function dispatch($action, array $handlers)
    {
        if (!$this->allows($action) || !isset($handlers[$action])) {
            throw new \DomainException('Действие недоступно.');
        }
        return $handlers[$action]();
    }
}
