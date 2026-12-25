<?php
// Only provider-specific declarations. Shared defaults and form controls live in shared/.
return [
    'code'=>'tbank',
    'name'=>'Т-Банк (Карта, СБП, T-Pay)',
    'sections'=>['connection'=>[],'payment'=>['create'],'statuses'=>['read'],'fiscal'=>['create'],
        'transactions'=>['read'],'logs'=>[],'guide'=>[]],
    'fields'=>[
        'pay_type'=>['label'=>'Схема оплаты','type'=>'select','default'=>'O','id'=>'input-tbank-pay-type','choice_requires'=>['T'=>['capture','release']],'choices'=>[
            'O'=>'Одностадийная (O) — мгновенное списание',
            'T'=>'Двухстадийная (T) — холдирование с подтверждением из админки',
        ]],
        'form_mode'=>['help_id'=>'payment_form_mode','label'=>'Форма оплаты банковской картой','type'=>'select','default'=>'redirect','id'=>'input-tbank-form-mode','choices'=>[
            'redirect'=>'Переход на защищённую страницу Т-Банка (редирект · по умолчанию)',
            'iframe'=>'Встроенная платёжная форма на сайте (iFrame · без редиректа, PCI DSS)',
        ]],
        'auto_confirm_mode'=>['label'=>'Подтверждение холда','type'=>'select','default'=>'manual','id'=>'input-tbank-auto-confirm-mode','requires'=>['capture'],'choices'=>[
            'manual'=>'Только вручную (по кнопке «Списать» в карточке заказа)',
            'auto_on_status'=>'Автоматически при смене статуса заказа (и вручную)',
        ]],
        'language'=>['help_id'=>'language','label'=>'Язык платёжной формы','type'=>'select','default'=>'ru','choices'=>[
            'ru'=>'Русский (ru)',
            'en'=>'English (en)',
        ]],
        'amount_mode'=>['label'=>'Сумма платежа','type'=>'select','default'=>'full','id'=>'input-tbank-amount-mode','choices'=>[
            'full'=>'Полная сумма заказа (100%)',
            'without_shipping'=>'Без учёта стоимости доставки',
            'percent'=>'Частичная предоплата (% от заказа)',
            'fixed'=>'Фиксированная предоплата (₽)',
        ]],
        'auto_email_pay_link'=>['label'=>'Отправка ссылки','type'=>'select','default'=>0,'id'=>'input-tbank-auto-email-pay-link','choices'=>[
            '0'=>'Только вручную из карточки заказа (рекомендуется по умолчанию)',
            '1'=>'Автоматически отправлять письмо при переводе в разрешённый статус (и вручную)',
        ]],
        'fiscal_enabled'=>['label'=>'Фискализация','type'=>'select','default'=>1,'id'=>'input-tbank-fiscal-enabled','choices'=>[
            '1'=>'Да, формировать и передавать чеки в облачную кассу',
            '0'=>'Нет, фискализация отключена',
        ]],
        'ssl_mode'=>['help_id'=>'ssl_mode','label'=>'Проверка TLS-сертификата','type'=>'select','default'=>'mincifry_bundle','id'=>'input-tbank-ssl-mode','choices'=>[
            'mincifry_bundle'=>'Минцифры РФ (автообновляемая связка · рекомендуется)',
            'system'=>'Системное хранилище CA хостинга',
            'custom_pem'=>'Собственный путь к .pem/.crt файлу',
        ]],
        'status'=>['default'=>1,'help_id'=>'module_status'],
        'title'=>['help_id'=>'checkout_title'],
        'repeat_pay'=>['type'=>'checkbox','default'=>1,'label'=>'Кнопка оплаты неоплаченного заказа в личном кабинете покупателя'],
    ],
    'channels'=>[
        'card'=>['title'=>'Картой или Mir Pay','label'=>'Банковская карта / Mir Pay (МИР, Visa, Mastercard)','minimum'=>1,'icon'=>['card.svg',26,22]],
        'sbp_qr'=>['title'=>'СБП','label'=>'СБП (динамический QR-код с проверкой статуса без перезагрузки)','minimum'=>1000,'icon'=>['sbp.svg',20,24],'requires'=>['qr']],
        'tpay'=>['title'=>'T-Pay','label'=>'T-Pay (быстрая оплата в приложении Т-Банк)','minimum'=>1,'icon'=>['tpay.svg',48,20],'requires'=>['wallet']],
    ],
    'action_commands'=>['capture'=>'confirm', 'release'=>'cancel', 'refund'=>'cancel'],
    'commands'=>[
        'confirm'=>['capture'], 'cancel'=>[], 'sync'=>['read'], 'reconcile_order'=>['read'],
        'closing_receipt'=>['close'], 'resolve_closing_receipt'=>['close'],
    ],
];
