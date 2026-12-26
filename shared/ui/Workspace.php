<?php
namespace OpenCarter\Acquiring\Core;

/** The adapter supplies data and permissions. Only this presenter emits admin tools. */
final class Workspace
{
    private static function button($command,$label)
    {
        return '<button class="btn btn-default acq-btn" name="command" value="'.$command.'">'.$label
            .'</button><span data-mark-help="'.$command.'"></span>';
    }

    private static function report(array $report)
    {
        if (!$report) return '';
        $states = ['matched'=>'Сумма совпала','missing'=>'Нет в реестре','foreign'=>'Нет за эту дату в магазине',
            'duplicate'=>'Повтор','mismatch'=>'Расхождение'];
        $html = '<p>Строк в реестре · '.count($report['rows']).'</p>';
        foreach ($report['rows'] as $line) {
            $html .= '<p>'.Controls::escape($line['id']).' · '.$states[$report['match'][$line['id']]]
                .' · '.PaymentCard::money($line['amount']).' · комиссия '.PaymentCard::money($line['fee'])
                .' · к зачислению '.PaymentCard::money($line['net']).'</p>';
        }
        foreach ($report['match'] as $id=>$state) {
            if ($state==='missing') $html .= '<p>'.Controls::escape($id).' · '.$states[$state].'</p>';
        }
        return $html;
    }

    public static function panels(PaymentModule $module,array $view,$url)
    {
        $allowed = function ($command) use ($module,$view) {
            return !empty($view['commands'][$command]) && $module->allows($command);
        };
        $tools = '<aside class="acq-tools"><section><h2>Подключение</h2>';
        foreach ($view['checks'] as $label=>$ready) {
            $tools .= '<div class="acq-check"><span>'.Controls::escape($label).'</span><strong>'
                .($ready ? 'Задано' : 'Не задано').'</strong></div>';
        }
        $tools .= '<p data-connection-hint>'.Controls::escape($view['connection']).'</p>';
        if ($allowed('discover')) $tools .= self::button('discover','Найти точки');
        if ($allowed('diagnose')) $tools .= self::button('diagnose','Проверить связь');
        if (!empty($view['activation'])) $tools .= '<p>'.Controls::escape($view['activation']).'</p>';
        if (!empty($view['register'])) $tools .= '<p>'.Controls::escape($view['register']).'</p>';
        $panels = ['connection'=>$tools.'</section></aside>'];
        if (!empty($view['guide'])) {
            $html = Controls::documentation($module).'<details class="acq-doc-local"><summary>Краткая инструкция по подключению</summary><ol>';
            foreach ($view['guide'] as $step) $html .= '<li>'.Controls::escape($step).'</li>';
            $panels['guide'] = $html.'</ol></details>';
        }
        if (!$view['orders']) return $panels;
        $row = $view['row'];
        $tools = '<aside class="acq-tools acq-payments"><section id="acq-order"><h2>Платёж</h2><div class="acq-lookup">'
            .'<label>Номер заказа<input form="acq-find" class="form-control" type="number" min="1" required name="order_id" value="'
            .($view['id'] ?: '').'"></label><button form="acq-find" class="btn btn-default acq-btn">Открыть платёж</button>'
            .'<span data-mark-help="find"></span></div>';
        if ($row) {
            $tools .= PaymentCard::overview($row);
            if ($view['reason']) $tools .= '<p role="status">'.Controls::escape($view['reason']).'</p>';
            if ($allowed('sync')) {
                foreach (($row['docs'] ?? []) as $slot=>$doc) {
                    if (empty($doc['tracked']) || !empty($doc['reference']) || $doc['state']!=='pending') continue;
                    $tools .= '<p>Найдите документ в кассе по номеру <code>'.Controls::escape($row['ref'].$slot).'</code>.</p>'
                        .'<div class="acq-lookup acq-recovery"><label>ID чека в кассе<input class="form-control" name="receipt_reference" maxlength="36" autocomplete="off"></label>'
                        .'<span data-mark-help="receipt_reference"></span></div>';
                    break;
                }
                $tools .= '<input type="hidden" name="order_id" value="'.(int)$row['order'].'">'.self::button('sync','Обновить статус');
            }
            $tools .= '<div class="acq-actions">'.PaymentCard::controls($row,$view['actions']).'</div>'.PaymentCard::history($view['events']);
        } elseif ($view['id']) $tools .= '<p>Платёж не найден в этом магазине.</p>';
        $tools .= '</section><div class="acq-side">';
        if ($allowed('registry')) {
            $tools .= '<section><h2>Сверка с реестром</h2><label>Дата<span class="acq-day"><input class="form-control" type="date" name="day" value="'
                .Controls::escape($view['day']).'"><span aria-hidden="true"></span></span></label>'.self::button('registry','Сверить суммы').self::report($view['report']).'</section>';
        }
        $history = '';
        foreach ($view['recent'] as $record) {
            $link = Controls::escape($url.'&order_id='.(int)$record['order'].'#acq-order');
            $history .= '<p><a href="'.$link.'">№ '.(int)$record['order'].' · '.PaymentCard::money($record['amount'])
                .(isset($record['receiptReview']) || !empty($record['failure']) ? ' · нужна сверка' : '').'</a></p>';
        }
        if ($history) $tools .= '<section><h2>Последние операции</h2>'.$history.'</section>';
        $panels['transactions'] = $tools.'</div></aside>';
        $log = '';
        foreach ($view['log'] as $entry) {
            $log .= '<p><a href="'.Controls::escape($url.'&order_id='.(int)$entry['order_id'].'#acq-order').'">№ '
                .(int)$entry['order_id'].'</a> · '.Controls::escape($entry['happened']).' UTC · '.PaymentCard::eventName($entry['event']).'</p>';
        }
        $panels['logs'] = '<section><h2>Журнал операций</h2>'.($log ?: '<p>Операций пока нет.</p>').'</section>';
        return $panels;
    }

    public static function searchForm($url)
    {
        $query = [];
        parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
        $html = '<form id="acq-find" method="get" action="'.Controls::escape(explode('?',$url)[0]).'">';
        foreach ($query as $name=>$value) {
            if (is_string($value) && $name!=='order_id') $html .= '<input type="hidden" name="'.Controls::escape($name).'" value="'.Controls::escape($value).'">';
        }
        return $html.'</form>';
    }

    public static function orderCard($name,array $row,$url)
    {
        return '<div class="panel panel-default card mb-3"><div class="panel-body card-body"><strong>'.Controls::escape($name)
            .'</strong>'.PaymentCard::overview($row).'<a class="btn btn-primary" href="'.Controls::escape(str_replace('&amp;','&',$url))
            .'#acq-order">Открыть платёж</a></div></div>';
    }
}
