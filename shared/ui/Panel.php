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
        $vault='';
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
                if ($active!=='transactions' && $active!=='logs') $active = $section;
                $warning = '<p role="alert">Сохранённый вариант недоступен. Проверьте подключение или выберите другой вариант.</p>';
                $inputs[$key] = str_replace('<select ', '<select aria-invalid="true" ', $inputs[$key]);
                $inputs[$key] = preg_replace('/(<select[^>]*>)/', '$1<option value="" selected>Выберите вариант</option>', $inputs[$key]);
            }
            if (!$rules && strpos($key,'class_')===0) {
                $rules = true;
                $controls .= '<details><summary>Правила налоговых классов</summary>';
            }
            if (isset($profile['groups'][$key])) $controls .= '<hr><h2>'.Controls::escape($profile['groups'][$key]).'</h2>';
            if (isset($profile['credential']) && $key===$profile['credential']['before']) {
                $c=$profile['credential'];
                $placeholder=!empty($c['managed']) ? 'Ключ подключён' : (!empty($c['saved']) ? 'Ключ сохранён · вставьте новый для замены' : 'Вставьте ключ из интернет-банка');
                $input='<input type="password" class="form-control" name="api_key" data-discovery="'.Controls::escape(json_encode(isset($c['discovery']) ? ['company'=>$prefix.$c['discovery'][0],'outlet'=>$prefix.$c['discovery'][1]] : null)).'" data-saved="'.(!empty($c['saved']) ? 1 : 0).'" autocomplete="new-password" spellcheck="false" maxlength="8192" placeholder="'.$placeholder.'"'.(!empty($c['managed']) ? ' disabled' : '').'>'
                    .'<a class="acq-key-guide" href="'.Controls::escape($c['link']).'" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Где взять ключ? ↗</a>';
                $controls.=Controls::settingsRow('acq-api-key',$c['label'],$input,'api_key','api_key');
            }
            $help[$key] = ['title'=>$field['label'],'summary'=>$field['help'],
                'cases'=>[['title'=>'Пример','text'=>$field['example']]],'options'=>[]];
            foreach (($field['choices'] ?? []) as $value=>$label) {
                $help[$key]['options'][] = ['value'=>(string)$value,'label'=>$label,
                    'description'=>(string)$value===(string)$field['default'] ? 'Выбрано по умолчанию.' : 'Можно выбрать в настройках.'];
            }
            $hint = '<span data-mark-help="'.$key.'" data-control="[name='.$prefix.$key.']"></span>';
            $depends = isset($field['visible_if']) ? ' data-when="'.Controls::escape(json_encode($field['visible_if'])).'"' : '';
            if (isset($field['choice_when'])) $depends .= ' data-choices="'.Controls::escape(json_encode($field['choice_when'])).'"';
            if ($key==='fiscal' && $editable && !empty($profile['vault'])) {
                $inputs[$key].=CashboxPanel::render($profile['vault'],$help,$url,$vault);
            }
            if (!empty($field['note'])) $inputs[$key] .= '<p class="acq-note">'.Controls::escape($field['note']).'</p>';
            $controls .= $field['type']==='checkbox'
                ? '<div class="acq-field"'.$depends.'><div class="acq-checkline">'.$inputs[$key].$hint.'</div></div>'
                : Controls::settingsRow('acq-'.$key,$field['label'],$inputs[$key],$key,$prefix.$key,$depends);
        }
        unset($controls);
        if ($rules) $blocks['fiscal'] .= '</details>';
        $summary='';
        if (!empty($profile['issues'])) {
            $summary='<div class="acq-issues" role="alert"><strong>Настройки не сохранены</strong><ul>';
            foreach ($profile['issues'] as $name=>$reason) {
                $section=$profile['field_sections'][$name] ?? 'connection';
                $control=isset($profile['credential']) && $name==='api_key' ? $name : $prefix.$name;
                $summary.='<li><a href="#tab-'.Controls::escape($section).'" data-focus-field="'.Controls::escape($control).'">'.Controls::escape($reason).'</a></li>';
            }
            $summary.='</ul></div>';
        }
        $saveHelp = isset($help['save']) ? '<span data-mark-help="save"></span>' : '';
        $json = json_encode($help, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $assets = file_get_contents($library.'/Presentation/navigation.css').file_get_contents($library.'/Presentation/panel.css').file_get_contents($library.'/admin-help.css');
        $script = str_replace(strtoupper($profile['code']).'_HELP_DATA', $json, file_get_contents($library.'/admin-help.js'));
        $script .= ';(function () {'.file_get_contents($library.'/Presentation/settings.js')
            .'bindAcquiringSettings(window.jQuery, document.getElementById("form-payment-'.$profile['code'].'"), {});})();';
        $script .= file_get_contents($library.'/Presentation/navigation.js').file_get_contents($library.'/Presentation/operations.js');
        $disabled = $editable ? '' : ' disabled';
        $test = '';
        if ($module->allows('simulate')) {
            $test = '<section><h2>Проверка оплаты</h2><p>Проверьте выбранный ответ на сумме 10 ₽. Сохранять настройки не нужно.</p>'
                .'<button class="acq-btn" name="command" value="simulate"'.$disabled.'>Проверить оплату</button>'.$result.'</section>';
        }
        $visible = $blocks+$tools;
        if (!isset($visible[$active])) $active = 'connection';
        $nav = count($visible)>1 ? Controls::navigation($module,$profile['code'],$profile,$visible,$active) : '';
        $body = '';
        foreach ($module->sections() as $id=>$requires) {
            if (!isset($visible[$id])) continue;
            $controls = isset($blocks[$id]) ? '<section><fieldset'.$disabled.'>'.$blocks[$id].'</fieldset></section>' : '';
            $layout = $controls!=='' && isset($tools[$id]) ? ' acq-layout' : '';
            $body .= '<div class="acq-pane'.$layout.'" id="tab-'.$id.'"'.($nav ? ' role="tabpanel" aria-labelledby="acq-link-'.$id.'"' : '').'>'
                .$controls.($tools[$id] ?? '').($id==='connection' ? $test : '').'</div>';
        }
        $save = '<div class="acq-save"><button class="btn btn-primary acq-btn acq-primary" name="command" value="save"'.$disabled.'><i class="fa fa-save" aria-hidden="true"></i> Сохранить</button>'.$saveHelp.'</div>';
        $actions='';
        if (!empty($profile['toolbar'])) {
            $form=' form="form-payment-'.Controls::escape($profile['code']).'" name="command"'.$disabled;
            // Native button default preserves the submitter. OC3 common.js force-submits explicit submit buttons without their value.
            $actions='<div class="acq-save acq-toolbar">'
                .'<button class="btn btn-success acq-btn" value="apply"'.$form.'><i class="fa fa-check" aria-hidden="true"></i> Применить</button>'
                .'<button class="btn btn-primary acq-btn" value="save"'.$form.'><i class="fa fa-save" aria-hidden="true"></i> Сохранить</button></div>';
            $save='';
        }
        return '<div id="content"><style>'.$assets.'</style><main class="acq-page container-fluid">'
            .'<div class="page-header acq-head"><h1>'.Controls::escape($profile['name']).'</h1>'.$actions.'</div>'
            .Controls::panelStart('Настройки платёжного модуля '.$profile['name'])
            .(!empty($profile['notice']) ? '<p>'.Controls::escape($profile['notice']).'</p>' : '')
            .($message!=='' ? '<div class="acq-result" role="status">'.Controls::escape($message).'</div>' : '')
            .$summary.$warning.$vault.(isset($tools['transactions']) ? Workspace::searchForm($url) : '').'<form id="form-payment-'.$profile['code'].'"'.(!empty($profile['fixed']) ? ' data-section-fixed="1"' : '').' method="post" action="'.Controls::escape($url).'">'
            .'<input type="hidden" name="active_section" value="'.Controls::escape($active).'">'
            .$nav.$body.$save.'</form></div></div></main><script>'.$script.'</script></div>';
    }
}

final class CashboxPanel
{
    public static function render(array $v,array &$help,$url,&$form)
    {
        $names=[''=>'Без профиля']+$v['items'];
        $caption=$v['active']!=='' ? 'Профиль кассы · '.$names[$v['active']] : ($v['items'] ? 'Выбрать кассу' : 'Подключить отдельную кассу');
        $operators=array_map(function ($op) { return $op['label']; },$v['accounts']);
        $html='<details class="acq-vault"'.(!empty($v['open']) ? ' open' : '').'><summary><span>'.Controls::escape($caption)
            .'<small>'.Controls::escape(implode(' · ',$operators)).'</small></span></summary>';
        if (!$v['enabled']) return $html.'<p>'.($v['valid']
            ? 'Недоступно защищённое хранилище. Проверьте OpenSSL и доступ к закрытому каталогу хранения OpenCart.'
            : 'Не удалось прочитать профили. Восстановите исходный ключ хранилища.').'</p></details>';
        $form='<form id="acq-box" method="post" action="'.Controls::escape($url).'"><input type="hidden" name="command" value="cashbox">'
            .'<input type="hidden" name="active_section" value="fiscal"><input type="hidden" name="box[revision]" value="'.$v['revision'].'"></form>';
        $ops=['create'=>'Добавить кассу'];
        if ($v['items']) $ops=['activate'=>'Выбрать кассу','test'=>'Проверить доступ','rotate'=>'Сменить пароль']+$ops;
        $fields=[
            'operation'=>['Действие','Профили сохраняются отдельно от настроек оплаты.','Сначала добавьте кассу, затем выберите её при выключенном способе оплаты.',$ops],
            'profile'=>['Профиль','Старые заказы сохраняют исходную кассу.','Выберите «Без профиля», чтобы отменить выбор отдельной кассы.',$names],
            'provider'=>['Оператор','Выберите сервис по договору с кассой.','Для Ferma выберите ОФД Ферма.',array_map(function ($a) { return $a['label']; },$v['accounts'])],
            'title'=>['Название','Укажите уникальное название для сотрудников.','Склад Москва'],
            'inn'=>['ИНН','Укажите ИНН продавца из кабинета оператора.','У организации он состоит из 10 цифр.'],
            'group'=>['Группа или очередь','Скопируйте идентификатор из личного кабинета кассы.','Для КОМТЕТ нужен номер очереди.'],
            'email'=>['Почта продавца','Адрес для чеков магазина.','sales@example.org'],
            'login'=>['Логин API','Возьмите реквизиты интеграции у оператора.','Для CloudKassir укажите Public ID.'],
            'password'=>['Пароль или ключ API','Прежнее значение не показывается.','При ротации вставьте новый секрет из кабинета кассы.'],
            'marking'=>['Маркировка','Включайте только с подключённой проверкой кодов.','Для обычных товаров оставьте выключенной.',['0'=>'Выключена','1'=>'Проверять коды']]
        ];
        foreach ($fields as $key=>$f) {
            $id='box_'.$key;
            $help[$id]=['title'=>$f[0],'summary'=>$f[1],'cases'=>[['title'=>'Пример','text'=>$f[2]]],'options'=>[]];
            $attr=' form="acq-box" class="form-control" name="box['.$key.']"';
            if (isset($f[3])) {
                $input='<select'.$attr.'>';
                foreach ($f[3] as $k=>$label) $input.='<option value="'.Controls::escape($k).'"'.($key==='profile' && $k===$v['active'] ? ' selected' : '').'>'.Controls::escape($label).'</option>';
                $input.='</select>';
            } else $input='<input'.$attr.' required type="'.($key==='password' ? 'password' : ($key==='email' ? 'email' : 'text')).'" autocomplete="'.($key==='password' ? 'new-password' : 'off').'">';
            $visibility=[];
            foreach ($v['accounts'] as $name=>$spec) {
                if (in_array($key,['title','provider'],true) || in_array($key,$spec['fields'],true) || ($key==='marking' && $spec['marking'])) $visibility[]='create-'.$name;
            }
            if ($key==='password') $visibility[]='rotate';
            if ($key==='profile') $visibility=['test','activate','rotate'];
            $html.=Controls::settingsRow($id,$f[0],$input,$id,$id,' data-box="'.implode(' ',$visibility).'"');
        }
        $help['box_apply']=$help['box_operation'];
        return $html.'<p>Сначала добавьте кассу, затем выберите её при выключенной оплате. Изменения в других полях сохраните заранее.</p>'
            .'<button class="btn btn-primary" form="acq-box">Применить</button> <span data-mark-help="box_apply"></span></details>';
    }
}
