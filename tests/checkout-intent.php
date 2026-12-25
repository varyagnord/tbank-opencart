<?php
use OpenCarter\Acquiring\Core as C;
require __DIR__ . '/provider-contracts.php';
final class MemoryAttempts implements C\AttemptRepository
{
    public $pending = false;
    public function reserveInit(int $orderId, int $storeId, array $transaction): bool {
        if ($this->pending) return false;
        return $this->pending = true;
    }
    public function pendingInit(int $orderId): ?array { return $this->pending ? [] : null; }
    public function finishInit(array $intent): void { $this->pending = false; }
    public function postponeInit(array $intent): void {}
}
$attempts = new MemoryAttempts();
$checkout = new C\StartPayment($attempts, $minimal, new OpenCarter\Tbank\Provider\CreationDecoder());
$save = true;
$run = function () use ($checkout, &$save) {
    return $checkout->start(1, 0, 'abc', 'demo', 101, [], [], function ($result) use (&$save) {
        expectContract($result->id() === '321', 'wrong transaction');
        return $save;
    });
};
$minimal->response = ['Success'=>true, 'PaymentId'=>'321', 'Amount'=>101, 'TerminalKey'=>'demo', 'OrderId'=>'abc'];
expectContract($run()->state() === 'created' && !$attempts->pending, 'valid payment');
$save = false;
expectContract($run()->state() === 'pending' && $attempts->pending, 'failed storage');
foreach (['Amount'=>100, 'TerminalKey'=>'another', 'PaymentId'=>'invalid', 'OrderId'=>'old'] as $key=>$value) {
    $attempts->pending = false;
    $original = $minimal->response;
    $minimal->response[$key] = $value;
    expectContract($run()->state() === 'pending' && $attempts->pending, 'identity mismatch');
    $minimal->response = $original;
}
$attempts->pending = false;
$minimal->response = ['Success'=>false, '_http_status'=>400, 'ErrorCode'=>'1'];
expectContract($run()->state() === 'rejected' && !$attempts->pending, 'definitive rejection');
$minimal->timeout = true;
$count = $minimal->calls;
try { $run(); throw new RuntimeException('lost timeout'); }
catch (RuntimeException $error) { expectContract($error->getMessage() === 'timeout', 'wrong error'); }
expectContract($run()->state() === 'pending' && $minimal->calls === $count + 1, 'replayed creation');
echo "Checkout intent, response attribution and lost response protection passed.\n";

class Controller { public $model_extension_payment_tbank; }
require DIR_SYSTEM . '../catalog/controller/extension/payment/tbank.php';
final class UnshownStore {
    public $row = ['payment_id'=>'321', 'status'=>'NEW', 'terminal_key'=>'old', 'tbank_order_id'=>'order', 'amount'=>150];
    public $locked = false;
    public function acquireAdvisoryLock($lock, $timeout) { return $this->locked = true; }
    public function getTransactionByPaymentId($id) { return $this->row; }
    public function updateTransaction($id, $data) { $this->row = $data + $this->row; }
    public function releaseAdvisoryLock($lock) { $this->locked = false; }
    public function addLog() {}
}
final class UnshownGateway extends TbankApi {
    public $calls = 0, $timeout = false;
    public function getState(string $paymentId, ?string $ip = null): array {
        return ['Success'=>true, 'Status'=>'NEW', 'PaymentId'=>$paymentId, 'TerminalKey'=>'old', 'OrderId'=>'order'];
    }
    public function cancel(string $paymentId, ?int $amountKopeks = null, ?array $receipt = null, ?string $externalRequestId = null): array {
        $this->calls++;
        if ($this->timeout) throw new RuntimeException('timeout');
        return ['Success'=>true, 'Status'=>'CANCELED', 'PaymentId'=>$paymentId];
    }
}
$controller = new ControllerExtensionPaymentTbank();
$cancel = new ReflectionMethod($controller, 'cancelUnshownPayment');
if (PHP_VERSION_ID < 80100) $cancel->setAccessible(true);
foreach ([true,false] as $timeout) {
    $store = $controller->model_extension_payment_tbank = new UnshownStore();
    $gateway = new UnshownGateway([]);
    $gateway->timeout = $timeout;
    expectContract($cancel->invoke($controller, $gateway, '321') === !$timeout, 'unshown outcome');
    expectContract(!$cancel->invoke($controller, $gateway, '321') && $gateway->calls === 1, 'replayed cancellation');
    expectContract(!$store->locked && (bool)$store->row['reconcile_required'] === $timeout, 'recovery marker or lock');
}
echo "Unshown payment cancellation, timeout, lock release and retry protection passed.\n";
