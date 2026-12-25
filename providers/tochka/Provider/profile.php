<?php
$choice = static function ($label,$values,$help,$example) {
    return ['label'=>$label,'type'=>'select','choices'=>$values,'default'=>key($values),'help'=>$help,'example'=>$example];
};
return [
    'code'=>'tochka','name'=>'Точка Банк',
    'notice'=>'Для подключения задайте TOCHKA_TOKEN на сервере. Сохраните реквизиты и проверьте связь перед включением.',
    'channels'=>['checkout'=>['minimum'=>1,'label'=>'Показывать на витрине','title'=>'Оплатить']],
    'sections'=>['connection'=>[],'payment'=>['create'],'statuses'=>['read'],'fiscal'=>['create'],'transactions'=>['read']],
    'field_sections'=>['title'=>'payment','sort_order'=>'payment','enable_checkout'=>'payment','channel'=>'payment',
        'flow'=>'payment','paid'=>'statuses','fiscal'=>'fiscal','timezone'=>'fiscal','tax'=>'fiscal','vat'=>'fiscal',
        'object'=>'fiscal','checked'=>'fiscal'],
    'commands'=>['save'=>[],'sync'=>['read'],'discover'=>['diagnose'],'diagnose'=>['diagnose'],
        'capture'=>['capture'],'refund'=>['refund'],'close'=>['service.fiscalSubmit','service.fiscalStatus'],
        'registry'=>['service.settlements']],
    'groups'=>['client_code'=>'Торговая точка','fiscal'=>'Фискализация','paid'=>'Обработка заказа'],
    'fields'=>[
        'client_code'=>['type'=>'text','default'=>'','label'=>'Код клиента','help'=>'Код компании в Точке.','example'=>'Девять символов из профиля компании.'],
        'retailer'=>['type'=>'text','default'=>'','label'=>'Идентификатор точки','help'=>'merchantId из списка торговых точек.','example'=>'Введите все 15 цифр, включая ведущие нули.'],
        'channel'=>$choice('Способ оплаты',['card'=>'Карта','sbp'=>'СБП','tinkoff'=>'T-Pay','dolyame'=>'Долями'],
            'Банк должен подключить способ для выбранной точки.','Выберите СБП для оплаты по QR на странице банка.'),
        'flow'=>$choice('Списание',['direct'=>'Сразу','hold'=>'После подтверждения'],
            'Для холда доступна только карта.','Подтвердите всю сумму после проверки наличия.')
            + ['choice_requires'=>['hold'=>['capture']],'choice_when'=>['hold'=>['channel'=>['card']]]],
        'fiscal'=>$choice('Чеки',['bank'=>'Через Точку · полный расчёт','sale'=>'DigitalKassa · полный расчёт','advance'=>'DigitalKassa · предоплата и зачёт'],
            'Для отдельной кассы нужны DK_GROUP, DK_LOGIN и DK_PASSWORD на сервере.','При предоплате оформите зачёт при передаче товара.')
            + ['choice_requires'=>['sale'=>['service.fiscalSubmit','service.fiscalStatus'],
                'advance'=>['service.fiscalSubmit','service.fiscalStatus']]],
        'timezone'=>$choice('Часовой пояс кассы',[2=>'Москва · UTC+3',1=>'Калининград · UTC+2',3=>'Самара · UTC+4',
            4=>'Екатеринбург · UTC+5',5=>'Омск · UTC+6',6=>'Красноярск · UTC+7',7=>'Иркутск · UTC+8',
            8=>'Якутск · UTC+9',9=>'Владивосток · UTC+10',10=>'Магадан · UTC+11',11=>'Камчатка · UTC+12'],
            'Для прямого подключения DigitalKassa.','Укажите часовой пояс места расчёта.')
            + ['requires'=>['service.fiscalSubmit'],'visible_if'=>['fiscal'=>['sale','advance']]],
        'tax'=>$choice('Налогообложение',['osn'=>'ОСН','usn_income'=>'УСН доходы','usn_income_outcome'=>'УСН доходы минус расходы','esn'=>'ЕСХН','patent'=>'Патент'],
            'Система должна быть подключена на кассе.','Сверьте с карточкой регистрации ККТ.'),
        'vat'=>$choice('НДС',['none'=>'Без НДС','vat0'=>'0%','vat5'=>'5%','vat7'=>'7%','vat10'=>'10%','vat22'=>'22%'],
            'Ставка по умолчанию для товаров и доставки.','Для предоплаты расчётная ставка определяется автоматически.'),
        'object'=>$choice('Предмет расчёта',['goods'=>'Товар без маркировки','service'=>'Услуга','work'=>'Работа'],
            'Для отдельных налоговых классов можно изменить тип.','Доставка всегда передаётся как услуга.'),
        'paid'=>['type'=>'number','default'=>0,'label'=>'ID статуса оплаченного заказа','help'=>'Применяется после проверки в банке.','example'=>'Укажите ID статуса «Оплачен» из настроек магазина.'],
        'checked'=>['type'=>'checkbox','default'=>0,'label'=>'Я проверил ставки НДС и исключил товары с маркировкой','help'=>'Проверьте правила всех налоговых классов магазина.','example'=>'Для маркировки нужна отдельная проверка разрешения продажи.']
    ]
];
