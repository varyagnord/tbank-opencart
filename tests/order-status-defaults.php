<?php
/** Run with php tests/order-status-defaults.php. */
class Controller {
    public $config;
}
require dirname(__DIR__) . '/upload/admin/controller/extension/payment/tbank.php';

$controller = new ControllerExtensionPaymentTbank();
$controller->config = new class {
    public function get($key) { return 1; }
};
$resolve = new ReflectionMethod($controller, 'resolveDefaultOrderStatuses');
if (PHP_VERSION_ID < 80100) {
    $resolve->setAccessible(true);
}

$cases = [
    [[2 => 'В обработке', 40 => 'Отправлен', 41 => 'Доставлен'], 40, 41],
    [[2 => 'В обработке', 40 => 'Отправлен', 41 => 'Вручён'], 40, 41],
    [[2 => 'В обработке', 40 => 'Отправлен', 41 => 'Доставлен в ПВЗ', 42 => 'Выдан покупателю'], 40, 42],
    [[2 => 'В обработке', 40 => 'Отгружен', 41 => 'Получен покупателем'], 40, 41],
    [[2 => 'В обработке', 40 => 'ЗАКАЗ ОТПРАВЛЕН ПОЧТОЙ РОССИИ'], 40, 0],
    [[2 => 'В обработке', 30 => 'Не отправлен', 31 => 'Частично отправлен', 32 => 'Отправлен запрос'], 2, 0],
    [[2 => 'В обработке', 40 => 'Отправлен', 41 => 'Собран'], 41, 0],
    [[2 => 'Не собран', 3 => 'Частично отгружен', 5 => 'Оплачен'], 0, 0],
    [[2 => 'Отправлен', 5 => 'Доставлен в ПВЗ'], 2, 0],
    [[2 => 'Processing', 5 => 'Delivered to pickup point', 10 => 'Delivered to customer'], 2, 10],
    [[2 => 'Processing', 3 => 'Shipped', 5 => 'Complete'], 3, 0],
];
foreach ($cases as list($names, $capture, $closing)) {
    $rows = [];
    foreach ($names as $id => $name) {
        $rows[] = ['order_status_id' => $id, 'name' => $name];
    }
    $result = $resolve->invoke($controller, $rows, []);
    if ($result['confirm_trigger'] !== $capture || $result['closing'] !== $closing) {
        throw new RuntimeException('Unexpected selection for ' . implode(', ', $names));
    }
}
echo "Order status defaults OK\n";
