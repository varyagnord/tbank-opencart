<?php
use OpenCarter\Acquiring\Core\PaymentModule;
use OpenCarter\Acquiring\Core\Controls;
require_once __DIR__.'/../shared/core/Provider.php';
require_once __DIR__.'/../shared/opencart/PaymentModule.php';
require_once __DIR__.'/../shared/ui/Controls.php';
$factory = require __DIR__.'/../providers/acqdemo/Provider/Bank.php';
$profile = require __DIR__.'/../providers/acqdemo/Provider/profile.php';
$profile['channels']['qr'] = ['requires'=>['qr']];
$profile['fields']['secret'] = ['requires'=>['verify']];
$profile['fields']['scenario']['choice_requires'] = ['paid'=>['preview'], 'declined'=>['refund']];
$profile['commands']['refund'] = ['refund'];
$app = new PaymentModule($factory->connect(null), $profile);
$values = $app->normalize(['p_enable_qr'=>1, 'p_secret'=>'x', 'p_fake'=>1], 'p_');
if (isset($values['p_enable_qr']) || isset($values['p_secret']) || isset($values['p_fake'])
    || $values['p_enable_sample'] || !$app->allows('simulate') || $app->allows('refund')) {
    throw new Exception('Capability or field filter failed');
}
foreach (['refund','unknown'] as $action) {
    try {
        $app->dispatch($action, [$action=>function () { throw new Exception('Unexpected dispatch'); }]);
        throw new Exception('Unsupported command accepted');
    } catch (DomainException $ok) {}
}
foreach (['scenario'=>'declined','title'=>'<script>', 'sort_order'=>[], 'enable_sample'=>2] as $key=>$value) {
    try {
        $app->normalize(['p_'.$key=>$value], 'p_');
        throw new Exception('Invalid field accepted '.$key);
    } catch (InvalidArgumentException $ok) {}
}
if (Controls::escape('"<') !== '&quot;&lt;') throw new Exception('HTML escaping');
echo "Shared profile and command guards passed.\n";
