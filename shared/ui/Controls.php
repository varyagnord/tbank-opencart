<?php
namespace OpenCarter\Acquiring\Core;

final class Controls
{
    public static function escape($text)
    {
        return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function field(array $spec, $name, $value)
    {
        $name = self::escape($name);
        $type = $spec['type'];
        if ($type === 'select') {
            $id = isset($spec['id']) ? ' id="'.self::escape($spec['id']).'"' : '';
            $html = '<select name="'.$name.'"'.$id.' class="form-control">';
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
