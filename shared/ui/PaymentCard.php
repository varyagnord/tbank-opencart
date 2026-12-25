<?php
namespace OpenCarter\Acquiring\Core;

final class PaymentCard
{
    public static function money($amount)
    {
        return number_format($amount/100,2,',',' ').' ₽';
    }

    public static function overview(array $row)
    {
        $names = ['pending'=>'Ожидает оплаты','paid'=>'Оплачен','held'=>'Сумма заблокирована','expired'=>'Срок истёк',
            'refunding'=>'Возврат в обработке','refunded'=>'Возвращён','part_refunded'=>'Частичный возврат'];
        $amount = $row['amount'];
        $returned = $row['returned'];
        $paid = in_array($row['phase'],['paid','refunding','refunded','part_refunded'],true);
        $html = '<h3>Заказ № '.(int)$row['order'].' <span class="acq-phase" data-state="'.Controls::escape($row['phase']).'">'.$names[$row['phase']].'</span></h3><dl class="acq-amounts">';
        foreach (['Сумма заказа'=>$amount,'Получено'=>$paid ? $amount : 0,'Возвращено'=>$returned,
            'Остаток'=>$paid ? $amount-$returned : 0] as $label=>$value) {
            $html .= '<div><dt>'.$label.'</dt><dd>'.self::money($value).'</dd></div>';
        }
        $html .= '</dl>';
        $labels = ['sale'=>'Расчёт','advance'=>'Предоплата','close'=>'Зачёт','return'=>'Возврат','returnAdvance'=>'Возврат предоплаты'];
        foreach (($row['docs'] ?? []) as $kind=>$doc) {
            $type = strpos($kind,'close')===0 ? 'close' : $kind;
            $name = $labels[$type] ?? 'Документ';
            $html .= '<p>'.$name.' · '.($doc['state']==='registered' ? 'ФД '.Controls::escape($doc['number']) : ($doc['state']==='failed' ? 'Касса отклонила чек' : 'Ожидаем кассу')).'</p>';
        }
        if (!empty($row['busy']) || !empty($row['failure']) || empty($row['fingerprint']) || ($row['applied'] ?? '')==='started') {
            $html .= '<p role="status">Нужна сверка. Не повторяйте операцию до подтверждения.</p>';
        }
        if (isset($row['receiptReview']) || ($row['failure'] ?? 0)>=10) {
            $html .= '<p role="alert" class="acq-review"><strong>Нужна сверка</strong><br>Автопроверка приостановлена. Проверьте операцию у поставщика и обновите статус. Не повторяйте оплату.</p>';
        }
        return $html;
    }

    public static function controls(array $row,array $actions)
    {
        if (!in_array(true,$actions,true)) return '';
        $html = '<input type="hidden" name="claim" value="'.$row['order'].'-'.$row['rev'].'">';
        $confirm = '<label class="acq-confirm"><input type="checkbox" name="confirmed" value="1"> Подтверждаю действие с заказом № '.$row['order'].'</label>';
        if ($actions['capture']) return $html.$confirm.'<button class="acq-btn" name="command" value="capture">Списать '.self::money($row['amount']).'</button><span data-mark-help="capture"></span>';
        if ($row['route']==='bank' && $actions['refund']) {
            foreach ($row['items'] as $i=>$item) {
                $html .= '<input type="hidden" name="qty['.(int)$i.']" value="'.(int)$item['quantity'].'">';
            }
            return $html.'<p>Для встроенного чека доступен только полный возврат.</p>'.$confirm
                .'<button class="acq-btn" name="command" value="refund">Вернуть '.self::money($row['amount']).'</button><span data-mark-help="refund"></span>';
        }
        $html .= '<div class="acq-selection"><p>Выберите количество по каждой позиции.</p>';
        $left = Fulfilment::remaining($row);
        foreach ($row['items'] as $i=>$item) {
            $limit = $actions['refund'] ? $item['quantity'] : $left[$i];
            $html .= '<label>'.Controls::escape($item['name']).' · '.self::money($item['price']).' × '.$item['quantity'];
            if ($row['route']==='advance') $html .= '<small>Передано '.($row['delivered'][$i] ?? 0).' · осталось '.$left[$i].'</small>';
            $html .= '<input class="form-control" type="number" min="0" max="'.$limit.'" data-price="'.$item['price'].'" name="qty['.(int)$i.']" value="0"></label>';
            if (($item['type'] ?? '')==='marked') {
                $html .= '<div class="acq-scan" data-gtin="'.Controls::escape($item['gtin']).'"><label for="scan-'.(int)$i.'">Data Matrix · GTIN '.Controls::escape($item['gtin']).'</label>'
                    .'<span data-mark-help="scan"></span><textarea class="form-control" rows="3" autocomplete="off" spellcheck="false" id="scan-'.(int)$i
                    .'" name="scans['.(int)$i.']" placeholder="Один код в строке"></textarea><small role="status">Нет кодов</small><p>Передайте товар после регистрации чека кассой.</p></div>';
            }
        }
        $html .= '<p>Выбрано на <strong aria-live="polite" data-selected>0 ₽</strong></p>';
        if ($row['route']==='advance' && $actions['refund']) {
            $html .= '<label>При возврате<select class="form-control" name="scope"><option value="auto">По состоянию передачи</option>'
                .'<option value="waiting">Вернуть предоплату</option><option value="delivered">Вернуть переданный товар</option></select></label>';
        }
        $html .= $confirm;
        if ($actions['close']) $html .= '<button class="acq-btn" name="command" value="close">Зачесть предоплату</button><span data-mark-help="close"></span>';
        if ($actions['refund']) $html .= '<button class="acq-btn" name="command" value="refund">Вернуть выбранное</button><span data-mark-help="refund"></span>';
        return $html.'</div>';
    }

    public static function eventName($name)
    {
        $labels = ['init'=>'Создание платежа','linked'=>'Ссылка создана','review'=>'Требуется сверка','receipt_queued'=>'Чек в очереди',
            'receipt_review'=>'Нужна сверка чека','receipt_failed'=>'Чек отклонён','receipt_registered'=>'Чек зарегистрирован','receipt_pending'=>'Ожидаем кассу','capture_queued'=>'Запрос списания',
            'refund_queued'=>'Запрос возврата','history_started'=>'Заказ обновляется','history_done'=>'Заказ обновлён',
            'recovered'=>'Сверка завершена','bank_paid'=>'Банк подтвердил оплату','bank_held'=>'Холд подтверждён',
            'bank_pending'=>'Ожидание оплаты','bank_expired'=>'Срок истёк','bank_refunding'=>'Ожидаем возврат',
            'bank_part_refunded'=>'Частичный возврат','bank_refunded'=>'Возврат подтверждён'];
        return $labels[$name] ?? 'Изменение состояния';
    }

    public static function history(array $events)
    {
        if (!$events) return '';
        $html = '<details><summary>История операций · UTC</summary>';
        foreach ($events as $entry) {
            $html .= '<p>'.Controls::escape($entry['happened']).' · '.self::eventName($entry['event']).'</p>';
        }
        return $html.'</details>';
    }
}
