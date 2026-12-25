<?php
namespace OpenCarter\Acquiring\Core;

/** Render trusted field types only. Merchant values are encoded once at output. */
final class Panel
{
    public static function render($library, array $profile, PaymentModule $module, $prefix, array $values, $url, $message, $result, $editable, array $tools = [])
    {
        $inputs = Controls::inputs($module, $prefix, $values);
        $help = [];
        foreach (($profile['help'] ?? []) as $id=>$item) {
            $help[$id] = ['title'=>$item[0],'summary'=>$item[1],'cases'=>[['title'=>'Пример','text'=>$item[2]]],'options'=>[]];
        }
        $rules = false;
        $blocks = [];
        $warning = '';
        $active = is_string($profile['active'] ?? null) ? $profile['active'] : 'connection';
        foreach ($module->fields() as $key=>$field) {
            $section = $profile['field_sections'][$key] ?? 'connection';
            if (!isset($module->sections()[$section])) throw new \LogicException('Unbound section');
            if (!isset($blocks[$section])) $blocks[$section] = '';
            $controls = &$blocks[$section];
            $selected = $values[$prefix.$key] ?? $field['default'];
            if ($field['type']==='select' && !isset($field['choices'][$selected])) {
                $active = $section;
                $warning = '<p role="alert">Сохранённый вариант недоступен. Проверьте подключение или выберите другой вариант.</p>';
                $inputs[$key] = str_replace('<select ', '<select aria-invalid="true" ', $inputs[$key]);
                $inputs[$key] = preg_replace('/(<select[^>]*>)/', '$1<option value="" selected>Выберите вариант</option>', $inputs[$key]);
            }
            if (!$rules && strpos($key,'class_')===0) {
                $rules = true;
                $controls .= '<details><summary>Правила налоговых классов</summary>';
            }
            if (isset($profile['groups'][$key])) $controls .= '<hr><h2>'.Controls::escape($profile['groups'][$key]).'</h2>';
            $help[$key] = ['title'=>$field['label'],'summary'=>$field['help'],
                'cases'=>[['title'=>'Пример','text'=>$field['example']]],'options'=>[]];
            foreach (($field['choices'] ?? []) as $value=>$label) {
                $help[$key]['options'][] = ['value'=>(string)$value,'label'=>$label,
                    'description'=>(string)$value===(string)$field['default'] ? 'Выбрано по умолчанию.' : 'Можно выбрать в настройках.'];
            }
            $hint = '<span data-mark-help="'.$key.'" data-control="[name='.$prefix.$key.']"></span>';
            $depends = isset($field['visible_if']) ? ' data-when="'.Controls::escape(json_encode($field['visible_if'])).'"' : '';
            if (isset($field['choice_when'])) $depends .= ' data-choices="'.Controls::escape(json_encode($field['choice_when'])).'"';
            $controls .= '<div class="acq-field"'.$depends.'>'.($field['type']==='checkbox' ? $inputs[$key].$hint :
                '<label for="acq-'.$key.'">'.Controls::escape($field['label']).'</label>'.$hint
                .preg_replace('/<(input|select) /', '<$1 id="acq-'.$key.'" ', $inputs[$key], 1)).'</div>';
        }
        unset($controls);
        if ($rules) $blocks['fiscal'] .= '</details>';
        $saveHelp = isset($help['save']) ? '<span data-mark-help="save"></span>' : '';
        $json = json_encode($help, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $assets = file_get_contents($library.'/Presentation/panel.css').file_get_contents($library.'/admin-help.css');
        $script = str_replace(strtoupper($profile['code']).'_HELP_DATA', $json, file_get_contents($library.'/admin-help.js'));
        $script .= file_get_contents($library.'/Presentation/operations.js');
        $disabled = $editable ? '' : ' disabled';
        $test = '';
        if ($module->allows('simulate')) {
            $test = '<section><h2>Проверка оплаты</h2><p>Проверьте выбранный ответ на сумме 10 ₽. Сохранять настройки не нужно.</p>'
                .'<button class="acq-btn" name="command" value="simulate"'.$disabled.'>Проверить оплату</button>'.$result.'</section>';
        }
        $visible = $blocks+$tools;
        if (!isset($visible[$active])) $active = 'connection';
        $nav = count($visible)>1 ? Controls::navigation($module,$profile['code'],[],$visible,$active) : '';
        $body = '';
        foreach ($module->sections() as $id=>$requires) {
            if (!isset($visible[$id])) continue;
            $controls = isset($blocks[$id]) ? '<section><fieldset'.$disabled.'>'.$blocks[$id].'</fieldset></section>' : '';
            $layout = $controls!=='' && isset($tools[$id]) ? ' acq-layout' : '';
            $body .= '<div class="acq-pane'.$layout.'" id="tab-'.$id.'"'.($nav ? ' role="tabpanel" aria-labelledby="acq-link-'.$id.'"' : '').'>'
                .$controls.($tools[$id] ?? '').($id==='connection' ? $test : '').'</div>';
        }
        $save = '<div class="acq-save"><button class="acq-btn acq-primary" name="command" value="save"'.$disabled.'>Сохранить</button>'.$saveHelp.'</div>';
        return '<div id="content"><style>'.$assets.'</style><main class="acq-page"><div class="acq-label">OpenCarter · Платежи</div>'
            .'<h1>'.Controls::escape($profile['name']).'</h1>'
            .(!empty($profile['notice']) ? '<p>'.Controls::escape($profile['notice']).'</p>' : '')
            .($message!=='' ? '<div class="acq-result" role="status">'.Controls::escape($message).'</div>' : '')
            .$warning.'<form id="form-payment-'.$profile['code'].'" method="post" action="'.Controls::escape($url).'">'
            .'<input type="hidden" name="active_section" value="'.Controls::escape($active).'">'
            .$nav.$body.$save.'</form></main><script>'.$script.'</script></div>';
    }
}
