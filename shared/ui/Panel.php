<?php
namespace OpenCarter\Acquiring\Core;

/** Render trusted field types only. Merchant values are encoded once at output. */
final class Panel
{
    public static function render($library, array $profile, PaymentModule $module, $prefix, array $values, $url, $message, $result, $editable, $tools = "")
    {
        $inputs = Controls::inputs($module, $prefix, $values);
        $help = [];
        foreach (($profile['help'] ?? []) as $id=>$item) {
            $help[$id] = ['title'=>$item[0],'summary'=>$item[1],'cases'=>[['title'=>'Пример','text'=>$item[2]]],'options'=>[]];
        }
        $rules = false;
        $controls = '';
        foreach ($module->fields() as $key=>$field) {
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
            $controls .= '<div class="acq-field">'.($field['type']==='checkbox' ? $inputs[$key].$hint :
                '<label for="acq-'.$key.'">'.Controls::escape($field['label']).'</label>'.$hint
                .preg_replace('/<(input|select) /', '<$1 id="acq-'.$key.'" ', $inputs[$key], 1)).'</div>';
        }
        if ($rules) $controls .= '</details>';
        $saveHelp = isset($help['save']) ? '<span data-mark-help="save"></span>' : '';
        $json = json_encode($help, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $assets = file_get_contents($library.'/Presentation/panel.css').file_get_contents($library.'/admin-help.css');
        $script = str_replace(strtoupper($profile['code']).'_HELP_DATA', $json, file_get_contents($library.'/admin-help.js'));
        if (!empty($profile['help'])) $script .= file_get_contents($library.'/Presentation/operations.js');
        $disabled = $editable ? '' : ' disabled';
        $test = '';
        if ($module->allows('simulate')) {
            $test = '<section><h2>Проверка оплаты</h2><p>Проверьте выбранный ответ на сумме 10 ₽. Сохранять настройки не нужно.</p>'
                .'<button class="acq-btn" name="command" value="simulate"'.$disabled.'>Проверить оплату</button>'.$result.'</section>';
        }
        return '<div id="content"><style>'.$assets.'</style><main class="acq-page"><div class="acq-label">OpenCarter · Платежи</div>'
            .'<h1>'.Controls::escape($profile['name']).'</h1><p>'.Controls::escape($profile['notice']).'</p>'
            .($message!=='' ? '<div class="acq-result" role="status">'.Controls::escape($message).'</div>' : '')
            .'<form id="form-payment-'.$profile['code'].'" method="post" action="'.Controls::escape($url).'"><div class="acq-layout">'
            .'<section><h2>Настройки</h2><fieldset'.$disabled.'>'.$controls
            .'<button class="acq-btn acq-primary" name="command" value="save">Сохранить</button>'.$saveHelp.'</fieldset>'
            .'</section>'.$test.$tools.'</div></form></main><script>'.$script.'</script></div>';
    }
}
