<?php
require dirname(__DIR__).'/scripts/compose-admin.php';

foreach (['tbank','tbank_order_tab'] as $name) {
    $source = file_get_contents(dirname(__DIR__).'/upload/admin/view/template/extension/payment/'.$name.'.twig');
    $html = composeAdminTemplate($source,'tbank','Tbank');
    if (substr_count($html,'function initPaymentDialog(')!==1 || strpos($html,'{% include')!==false) {
        throw new LogicException('Incomplete dialog in '.$name);
    }
}
$dialog = composeAdminTemplate("{% include 'common/transaction.twig' %}\n{% include 'common/transaction.js' %}",'sample','Sample');
if (stripos($dialog,'tbank')!==false || strpos($dialog,'sample-txm-')===false) {
    throw new LogicException('Provider leaked into common dialog');
}
foreach (["{% include 'provider/../connection.twig' %}", "{% include 'common/missing.twig' %}",
          "{% include variable %}", '@code@', '@namespace@'] as $invalid) {
    try {
        composeAdminTemplate($invalid,'tbank','Tbank');
    } catch (LogicException $expected) {
        continue;
    }
    throw new LogicException('Invalid component accepted');
}
echo "Admin component composition OK\n";
