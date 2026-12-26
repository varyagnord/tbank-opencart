<?php
namespace OpenCarter\Acquiring\Core;

final class Controls
{
    public static function escape($text)
    {
        return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function panelStart($title)
    {
        return '<div class="panel panel-default card acq-settings"><div class="panel-heading card-header">'
            .'<h3 class="panel-title"><i class="fa fa-credit-card" aria-hidden="true"></i> '.self::escape($title)
            .'</h3></div><div class="panel-body card-body">';
    }

    /** One ordered catalogue for both the legacy form and the shared settings panel. */
    public static function navigation(PaymentModule $module, $code, array $labels, array $visible, $active, $count = null)
    {
        $catalog = [
            'connection'=>['plug','Подключение'], 'payment'=>['sliders','Детали и способы оплаты'],
            'statuses'=>['exchange','Статусы заказов'], 'fiscal'=>['file-text-o','54-ФЗ и Чеки'],
            'transactions'=>['list-alt','Транзакции'], 'logs'=>['bug','Журнал отладки'],
            'guide'=>['book','Документация']
        ];
        $short = ['connection'=>'Связь','payment'=>'Оплата','statuses'=>'Статусы','fiscal'=>'Чеки',
            'transactions'=>'Платежи','logs'=>'Журнал','guide'=>'Справка'];
        $tabs = array_intersect_key($catalog,$module->sections(),$visible);
        if (!isset($tabs[$active])) throw new \LogicException('Unavailable section');
        $code = self::escape($code);
        $html = '<ul class="nav nav-tabs '.$code.'-admin-nav acq-tabs" role="tablist">';
        foreach ($tabs as $id=>$spec) {
            $label = self::escape($labels['tab_'.$id] ?? $spec[1]);
            $badge = $id==='transactions' && $count!==null
                ? ' <span class="'.$code.'-tab-count" id="'.$code.'-tx-tab-count">'.(int)$count.'</span>' : '';
            $html .= '<li'.($active===$id ? ' class="active"' : '').'><a href="#tab-'.$id.'" data-toggle="tab"'
                .' role="tab" data-short="'.$short[$id].'" aria-label="'.$label.'" aria-controls="tab-'.$id.'" id="acq-link-'.$id.'"><i class="fa fa-'.$spec[0].'" aria-hidden="true"></i> '
                .$label.$badge.'</a></li>';
        }
        return $html.'</ul>';
    }

    /** Links are built from package metadata only. Never pass the admin URL or session token. */
    public static function documentation(PaymentModule $module)
    {
        $docs=$module->documentation();
        if (!$docs) return '';
        $url='https://docs.miropencart.ru/';
        if (!preg_match('/^[a-z0-9-]+$/D',$docs['slug'])) throw new \LogicException('Documentation path');
        $url.=$docs['slug'].'/';
        $external=' target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"';
        $arrow='<span aria-hidden="true" class="acq-doc-arrow">↗</span>';
        $html='<div class="acq-docs"><div class="acq-doc-head"><div>'
            .'<span class="acq-doc-brand">Мир OpenCart · Документация</span>'
            .'<h2>'.self::escape($docs['bank']).' для OpenCart</h2>'
            .'<p>Выберите тему или откройте всё руководство в новой вкладке.</p></div>'
            .'<a class="acq-doc-start" href="'.$url.'start"'.$external.'>Открыть руководство '.$arrow.'</a></div>'
            .'<div class="acq-doc-topics">';
        $icons=[
            'setup'=>'M3 7h3m4 0h11M3 17h11m4 0h3 M6 4h4v6H6z M14 14h4v6h-4z',
            'card'=>'M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z M2 10h20 M6 15h4',
            'receipt'=>'M5 3h14v18l-3.5-2-3.5 2-3.5-2L5 21z M9 8h6 M9 12h4',
            'scan'=>'M3 9V4h5 M16 4h5v5 M3 15v5h5 M16 20h5v-5 M7 9v6 M11 9v6 M15 9v6 M18 9v6',
            'refund'=>'M9 5l-6 6 6 6 M3 11h12a6 6 0 0 1 6 6v2',
        ];
        foreach ($docs['topics'] as $path=>$topic) {
            list($icon,$title,$text)=$topic;
            if (!isset($icons[$icon]) || !preg_match('/^[a-z0-9-]+$/D',$path)) throw new \LogicException('Documentation topic');
            $html.='<a href="'.$url.$path.'"'.$external.'><span class="acq-doc-icon acq-doc-'.self::escape($icon).'">'
                .'<svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'.$icons[$icon].'"/></svg></span>'
                .'<span><strong>'.self::escape($title).'</strong><small>'.self::escape($text).'</small></span>'.$arrow.'</a>';
        }
        return $html.'</div></div>';
    }

    public static function statusChoices(array $rows,$placeholder=null)
    {
        $choices = $placeholder===null ? [] : [0=>$placeholder];
        foreach ($rows as $item) {
            $id = (int)$item['order_status_id'];
            if ($id>0) $choices[$id] = $item['name'];
        }
        return $choices;
    }

    public static function statusFields(PaymentModule $module,$prefix,array $data,$code)
    {
        $result = [];
        foreach ($module->statusFields() as $key=>$item) {
            $placeholder = !empty($item['allow_none']) ? '— Не менять статус заказа (только запись в историю) —' : null;
            $choices = self::statusChoices($data['order_statuses'] ?? [],$placeholder);
            $spec = ['type'=>'select','choices'=>$choices,'id'=>'acq-'.$key,'class'=>'js-'.$code.'-order-status-select'];
            $item['key'] = $key;
            $item['name'] = $prefix.$key;
            $item['input'] = self::field($spec,$item['name'],$data[$item['name']] ?? 0);
            $result[] = $item;
        }
        return $result;
    }

    public static function settingsRows(PaymentModule $module,$prefix,array $inputs)
    {
        $rows = [];
        foreach ($module->fields() as $key=>$field) {
            if (!isset($field['help_id'])) continue;
            $rows[$key] = self::settingsRow($field['id'] ?? 'acq-'.$key,$field['label'],$inputs[$key],$field['help_id'],$prefix.$key);
        }
        return $rows;
    }

    public static function settingsRow($id,$title,$input,$help,$name,$attributes='')
    {
        $hint = '<span data-mark-help="'.self::escape($help).'" data-control="[name='.self::escape($name).']"></span>';
        if (strpos($input,' id="')===false) $input = preg_replace('/<(input|select) /','<$1 id="'.self::escape($id).'" ',$input,1);
        return '<div class="form-group acq-field"'.$attributes.'><div class="col-sm-3 control-label"><label for="'.self::escape($id).'">'
            .self::escape($title).'</label> '.$hint.'</div><div class="col-sm-9">'.$input.'</div></div>';
    }

    public static function field(array $spec, $name, $value)
    {
        $name = self::escape($name);
        $type = $spec['type'];
        if ($type === 'select') {
            $id = isset($spec['id']) ? ' id="'.self::escape($spec['id']).'"' : '';
            $extra = isset($spec['class']) ? ' '.self::escape($spec['class']) : '';
            $html = '<select name="'.$name.'"'.$id.' class="form-control'.$extra.'">';
            foreach ($spec['choices'] as $key=>$label) {
                $html .= '<option value="'.self::escape($key).'"'.((string)$key===(string)$value ? ' selected' : '').'>'.self::escape($label).'</option>';
            }
            return $html.'</select>';
        }
        if ($type === 'checkbox') {
            return '<div class="checkbox"><label><input type="checkbox" name="'.$name.'" value="1"'.($value ? ' checked' : '').' /> '.self::escape($spec['label']).'</label></div>';
        }
        if (!in_array($type, ['text','number'],true)) throw new \LogicException('Unsupported input');
        return '<input type="'.$type.'" name="'.$name.'" value="'.self::escape($value).'" class="form-control"'
            . ($type==='number' ? ' placeholder="'.self::escape($spec['label']).'"' : '').' />';
    }

    public static function inputs(PaymentModule $module, $prefix, array $values)
    {
        $html = [];
        foreach ($module->fields() as $key=>$spec) {
            $value = $values[$prefix.$key] ?? $spec['default'];
            if (is_bool($value)) $value = (int)$value;
            $html[$key] = self::field($spec, $prefix.$key, is_scalar($value) ? $value : $spec['default']);
        }
        return $html;
    }

    public static function choices(PaymentModule $module, array $enabled, $selected, $inputName, $assets)
    {
        $options = '';
        $count = 0;
        foreach ($module->channels() as $channel=>$item) {
            if (empty($enabled[$channel])) continue;
            $count++;
            $label = self::escape($item['title']);
            if (isset($item['icon'])) {
                list($icon,$width,$height) = $item['icon'];
                $label = '<img alt="" width="'.(int)$width.'" height="'.(int)$height.'" src="data:image/svg+xml;base64,'
                    .base64_encode(file_get_contents($assets.basename($icon))).'">'.$label;
            }
            $options .= '<label class="tb-option'.($channel===$selected ? ' is-selected' : '').'"><input type="radio" name="'.self::escape($inputName).'" value="'.self::escape($channel)
                .'"'.($channel===$selected ? ' checked' : '').'>'.$label.'</label>';
        }
        return '<fieldset class="tb-methods" data-tb-choice'.($count===1 ? ' hidden' : '')
            .'><legend>Чем оплатить?</legend><div class="tb-options">'.$options.'</div></fieldset>';
    }
}
