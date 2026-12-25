<?php
namespace OpenCarter\Tbank\Provider;

final class Settings
{
    /** Preserve old configuration keys for both native and legacy stores. */
    public static function defaults($prefix, array $smartStatuses, $defaultDeferredStatusId, $defaultAllowedPayStatuses,
        $defaultClosingMode, $fallbackEmail)
    {
        $specific = [
            'terminal_key'                 => '1700000000000DEMO',
            'secret_key'                   => '',
            'environment'                  => 'production_tinkoff',
            'custom_api_url'               => '',
            'custom_pem_path'              => '',
            'flow_mode'                    => 'immediate',
            'allow_pay_later'              => 0,
            'deferred_status_id'           => $defaultDeferredStatusId,
            'allowed_pay_statuses'         => $defaultAllowedPayStatuses,
            'pay_link_subject'             => 'Заказ №{order_id} подтверждён — ссылка на оплату ({store_name})',
            'pay_link_body'                => 'Здравствуйте, {customer_name}!

Ваш заказ №{order_id} на сумму {total} подтверждён и готов к оплате.
Перейдите по защищённой ссылке, чтобы оплатить заказ банковской картой, через СБП или T-Pay:
{pay_url}

С уважением, команда {store_name}.',
            'prepayment_percent'           => 30,
            'prepayment_fixed'             => 1000,
            'admin_only'                   => 0,
            'customer_groups'              => [],
            'shipping_codes'               => '',
            'checkout_instruction'         => '',
            'success_text'                 => '',
            'fail_text'                    => '',
            'auto_confirm_status_id'       => $smartStatuses['confirm_trigger'],
            'enable_saved_cards'           => 0,
            'link_ttl'                     => 60,
            'ffd_version'                  => '1.2',
            'taxation'                     => 'usn_income',
            'vat_mode'                     => 'single',
            'default_vat'                  => 'vat105',
            'shipping_vat'                 => 'vat105',
            'tax_class_map'                => [],
            'payment_method'               => 'full_prepayment',
            'payment_object'               => 'commodity',
            'measurement_unit'             => 'шт',
            'receipt_item_name_mode'       => 'name_options',
            'send_basket_items'            => 1,
            'order_summary_name'           => 'Оплата заказа №{order_id}',
            'shipping_receipt_name'        => '',
            'normalize_phone_e164'         => 1,
            'email_company'                => '',
            'marking_enabled'              => 0,
            'auto_closing_receipt'         => 1,
            'closing_receipt_mode'         => $defaultClosingMode,
            'closing_receipt_status_id'    => $smartStatuses['closing'],
            'fallback_email'               => $fallbackEmail,
            'order_status_new'             => $smartStatuses['new'],
            'order_status_authorized'      => $smartStatuses['authorized'],
            'order_status_confirmed'       => $smartStatuses['confirmed'],
            'order_status_partial_refund'  => $smartStatuses['partial_refund'],
            'order_status_refunded'        => $smartStatuses['refunded'],
            'order_status_rejected'        => $smartStatuses['rejected'],
            'notify_authorized'            => 0,
            'notify_confirmed'             => 1,
            'logging_enabled'              => 1,
            'mask_sensitive'               => 1,
            'cron_token'                   => '',
            'min_total'                    => 0,
            'max_total'                    => 0,
            'geo_zone_id'                  => 0,
        ];
        $values = Bank::module()->defaults($prefix);
        foreach ($specific as $name=>$value) $values[$prefix.$name] = $value;
        return $values;
    }
}
