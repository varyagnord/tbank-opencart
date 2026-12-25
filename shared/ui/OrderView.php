<?php
namespace OpenCarter\Acquiring\Core;

final class OrderView
{
    public static function flags(PaymentModule $module, $phase)
    {
        $actions = $module->actions($phase);
        return ['can_capture'=>$actions['capture'], 'can_refund'=>$actions['refund'], 'can_release'=>$actions['release']];
    }

    public static function result(Observation $result)
    {
        $messages = ['paid'=>'Оплата подтверждена','declined'=>'В оплате отказано','pending'=>'Ждём подтверждения'];
        $phase = $result->phase();
        return '<div class="acq-result" role="status" data-phase="'.Controls::escape($phase).'">'
            . ($messages[$phase] ?? 'Статус неизвестен') . ($result->amount() !== null ? ' · '.number_format($result->amount()/100, 2, ',', ' ').' ₽' : '').'</div>';
    }
}
