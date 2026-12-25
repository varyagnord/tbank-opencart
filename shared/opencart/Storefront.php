<?php
namespace OpenCarter\Acquiring\Core;

/** Reusable boundary for settings and the native OpenCart payment-method model. */
final class Storefront
{
    public static function settings(PaymentModule $module, $config, $prefix)
    {
        $values = $module->defaults($prefix);
        foreach ($values as $key=>$fallback) {
            // OpenCart 4 returns an empty string even when the setting has never existed.
            if (method_exists($config,'has') && !$config->has($key)) continue;
            $saved = $config->get($key);
            if (is_scalar($saved)) $values[$key] = $saved;
        }
        return $values;
    }

    public static function channels(PaymentModule $module, $prefix, callable $setting, $amount)
    {
        $enabled = [];
        $thresholds = $module->thresholds();
        foreach ($thresholds as $code=>$limit) {
            $enabled[$code] = (bool)$setting($prefix.'enable_'.$code, true);
        }
        return PaymentPolicy::channels($thresholds, $enabled, $amount);
    }

    public static function method($code, $name, $sort, $modern)
    {
        $common = ['code'=>$code, 'sort_order'=>(int)$sort];
        if (!$modern) return $common + ['title'=>$name, 'terms'=>''];
        return $common + ['name'=>$name, 'option'=>[$code=>['code'=>$code.'.'.$code,'name'=>$name]]];
    }
}
