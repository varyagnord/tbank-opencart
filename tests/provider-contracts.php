<?php
use OpenCarter\Acquiring\Core as C;
use OpenCarter\Tbank\Provider as T;
$upload = getenv('TBANK_TEST_UPLOAD') ?: dirname(__DIR__) . '/upload';
define('VERSION', getenv('TBANK_TEST_OC_VERSION') ?: '3.0.3.8');
define('DIR_SYSTEM', $upload . '/system/');
$lib = DIR_SYSTEM . 'library/tbank/';
require_once $lib . 'TbankApi.php';
require_once $lib . 'TbankOperations.php';
require_once $lib . 'TbankRefundItems.php';
require_once $lib . 'TbankReceiptBuilder.php';
function expectContract($value, $message) {
    if (!$value) throw new RuntimeException($message);
}
class MinimalBank implements C\ProviderFactory, C\PaymentCreator, C\PaymentReader
{
    public $calls = 0, $timeout = false, $response = [];
    public function connect($client) { return new C\Provider($this, $this); }
    public function read($id) { return new C\Observation('pending', 101, []); }
    public function create(array $intent) {
        $this->calls++;
        if ($this->timeout) throw new RuntimeException('timeout');
        return $this->response;
    }
}
class GatewayFixture {
    public $calls = [];
    public function __call($method, $args) {
        $this->calls[] = [$method, $args];
        return ['Success'=>true, 'Status'=>'AUTHORIZED', 'Amount'=>101, 'PaymentId'=>'32'];
    }
}
$minimal = new MinimalBank();
$provider = (new C\Registry(['minimal'=>$minimal]))->connect('minimal', null);
expectContract($provider->read('foo')->amount() === 101, 'minimal read');
foreach (['capture','release','refund','close','qr','cards','lookup','wallet'] as $action) {
    expectContract(!$provider->supports($action), 'unexpected capability');
    try {
        $provider->port($action);
        throw new RuntimeException('unsupported action executed');
    } catch (DomainException $ok) {}
}
try {
    new C\Provider($minimal, $minimal, ['refund'=>$minimal]);
    throw new RuntimeException('missing handler accepted');
} catch (LogicException $ok) {}
try {
    (new C\Registry([]))->connect('minimal', null);
    throw new RuntimeException('uninstalled bank selected');
} catch (DomainException $ok) {}
expectContract(!array_filter(C\PaymentPolicy::actions($provider, 'held')), 'minimal profile displayed money actions');
$api = new GatewayFixture();
$provider = T\Bank::forClient($api);
expectContract($provider->read('32')->phase() === 'held', 'hold');
expectContract($provider->read('33')->phase() === 'unknown', 'payment mismatch');
$provider->adjust('capture', new C\Adjustment('32', 51, ['detail']));
$provider->adjust('release', new C\Adjustment('32', null, null, 'release-id'));
$provider->adjust('refund', new C\Adjustment('32', 13, ['detail'], 'refund-id'));
expectContract(array_slice($api->calls, 2) === [
    ['confirm', ['32', 51, ['detail']]],
    ['cancel', ['32', null, null, 'release-id']],
    ['cancel', ['32', 13, ['detail'], 'refund-id']],
], 'amount, document, key or number of requests changed');
foreach (['AUTHORIZED','PARTIAL_REVERSED','CONFIRMED','PARTIAL_REFUNDED','REFUNDED','REVERSED','NEW','unknown'] as $status) {
    $actions = T\Bank::actions($status);
    expectContract($actions['capture'] === in_array($status, ['AUTHORIZED','PARTIAL_REVERSED'],true), 'capture phase');
    expectContract($actions['refund'] === in_array($status, ['CONFIRMED','PARTIAL_REFUNDED'],true), 'refund phase');
}
expectContract(C\PaymentPolicy::limits(500, 300, 100)['remaining'] === 200, 'partial capture');
expectContract(array_sum(C\Allocation::distribute([2,2,2], [1,1,1], 100)) === 100, 'allocation');
expectContract(TbankApi::getOrderStatusSettingKey('AUTHORIZED') ===
    (version_compare(VERSION, '3', '<') ? 'tbank' : 'payment_tbank') . '_order_status_authorized', 'store keys');
echo "Provider isolation, mutation contracts, phase rules and allocation passed on ".VERSION."\n";

final class JournalFixture implements C\AdjustmentJournal
{
    public $pending = false;
    public function begin($id) {
        expectContract(!$this->pending, 'replayed adjustment');
        $this->pending = true;
    }
    public function rejected($id) { $this->pending = false; }
}
final class MutationFixture {
    public $journal, $response;
    public $calls = 0;
    public function cancel($id, $amount, $receipt, $key) {
        $this->calls++;
        expectContract($this->journal->pending, 'request sent before durable marker');
        return $this->response;
    }
}
$client = new MutationFixture();
$client->journal = new JournalFixture();
$handler = new C\AdjustPayment(T\Bank::forClient($client), $client->journal, new T\AdjustmentDecoder('shop', 42));
$command = new C\Adjustment('32', 42, null, 'return-1');
$client->response = ['Success'=>false, 'ErrorCode'=>'123'];
expectContract($handler->execute('refund', $command, 'paid', false)->state() === 'rejected' && !$client->journal->pending, 'rejection blocked future refund');
$client->response = ['Success'=>true, 'Status'=>'REFUNDED', 'TerminalKey'=>'other'];
expectContract($handler->execute('refund', $command, 'paid', false)->state() === 'unknown' && $client->journal->pending, 'foreign terminal trusted');
try {
    $handler->execute('refund', $command, 'paid', $client->journal->pending);
    throw new RuntimeException('refunded twice');
} catch (DomainException $ok) {}
expectContract($client->calls === 2, 'extra request');
$snapshot = ['order_sync_confirmed'=>500, 'order_sync_refunded'=>100, 'order_sync_status'=>'PARTIAL_REFUNDED'];
expectContract(C\PaymentPolicy::applied($snapshot, 'PARTIAL_REFUNDED', 500, 100), 'lost checkpoint');
expectContract(!C\PaymentPolicy::applied($snapshot, 'PARTIAL_REFUNDED', 500, 150), 'lost additional refund');
expectContract(!C\PaymentPolicy::applied(['order_sync_progress'=>'stock'] + $snapshot, 'PARTIAL_REFUNDED', 500, 100), 'lost interrupted work');
require_once $lib . 'Core/Pricing.php';
foreach (['full'=>1501, 'percent'=>450, 'fixed'=>300, 'without_shipping'=>1351] as $mode=>$target) {
    $quote = C\Pricing::quote(1501, $mode, [['code'=>'shipping', 'value'=>1.5]], 1, 30, 3);
    expectContract($quote['amount'] === $target, 'incorrect prepayment');
}
expectContract(C\Pricing::quote(57, 'percent', [], 1, 50, 100)['amount'] === 57, 'overcharged small order');
echo "Mutation journal, uncertain result, replay, incomplete stock work and pricing passed.\n";

$previous = new C\Settlement('PARTIAL_REFUNDED', 500, 100);
$changed = new C\Settlement('PARTIAL_REFUNDED', 500, 101);
expectContract(!C\ApplyObservation::needsWork($snapshot, $previous, $previous, false), 'duplicate update');
expectContract(C\ApplyObservation::needsWork($snapshot, $previous, $changed, false), 'same status with changed balance');
expectContract(C\ApplyObservation::needsWork($snapshot, $previous, $previous, true), 'unresolved conflict');
expectContract(C\ApplyObservation::needsWork(['order_sync_progress'=>'stock'], $previous, $previous, false, true, false), 'unfinished legacy sync');
expectContract(!C\ApplyObservation::needsWork([], $previous, $previous, false, true, false), 'completed legacy sync');
expectContract(C\PaymentPolicy::channels(['card'=>1,'qr'=>100], ['qr'=>true,'unsupported'=>true], 99) === ['card'=>false,'qr'=>false], 'channel threshold');
echo "Order replay, conflict, older schema and channel restrictions passed.\n";

$fullOnly = new C\Provider($minimal, $minimal, ['capture'=>new T\Gateway($api)],
    ['capture'=>['phases'=>['held'], 'partial'=>false]]);
expectContract($fullOnly->decision('capture', 'held', true) === 'full_only', 'partial capture not prohibited');
expectContract($fullOnly->decision('capture', 'held', false, ['store'=>false]) === 'store', 'store restriction ignored');
expectContract($fullOnly->decision('refund', 'paid') === 'unsupported', 'undeclared refund');
expectContract($fullOnly->decision('capture', 'paid') === 'wrong_phase', 'capture after payment');
expectContract($fullOnly->decision('capture', 'held') === 'allowed', 'full capture missing');

$effects = 0;
$checkpoints = 0;
$work = function () use (&$effects) { $effects++; return true; };
$done = function () use (&$checkpoints) { $checkpoints++; return true; };
expectContract($changed->apply($work, $done, false, false) && !$effects && !$checkpoints, 'untracked status has no order effects');
expectContract($changed->apply($work, $done, true) && $effects === 1 && !$checkpoints, 'conflict remains pending');
expectContract(!$changed->apply(function () { return false; }, $done) && !$checkpoints, 'failed stock work remains pending');
expectContract(!$changed->apply($work, function () { return false; }), 'failed checkpoint propagates');
expectContract($changed->apply($work, $done) && $checkpoints === 1, 'successful settlement is recorded');
expectContract(C\Settlement::planKey('confirmed', 5, 1200, 0) === 'CONFIRMED:5:1200:0', 'same order plan across all entry points');
$profile = require $lib . 'Provider/profile.php';
$disabled = new C\PaymentModule($minimal->connect(null), $profile);
expectContract(!$disabled->allows('cancel') && !$disabled->allows('confirm'), 'unbacked operations');
$releaseOnly = new C\Provider($minimal, $minimal, ['release'=>new T\Gateway($api)],
    ['release'=>['phases'=>['held'], 'partial'=>false]]);
$limited = new C\PaymentModule($releaseOnly, $profile);
$flags = C\OrderView::flags($limited, 'held');
expectContract($limited->allows('cancel') && !$flags['can_capture'] && $flags['can_release'] && !$flags['can_refund'], 'release requires capture');
unset($profile['commands']['cancel']);
$limited = new C\PaymentModule($releaseOnly, $profile);
expectContract(!array_filter($limited->actions('held')), 'removed command still visible');
foreach (['1 234,50'=>123450, '0.01'=>1, '1.2'=>120, '1,00'=>100] as $input=>$expected) {
    $request = C\PaymentModule::adjustmentInput(['amount_rub'=>$input]);
    expectContract($request === ['custom',$expected], 'inexact amount conversion');
}
$tx = ['payment_id'=>'77','status'=>'PARTIAL_REFUNDED','amount'=>1000,'confirmed_amount'=>800,'refunded_amount'=>300];
foreach ([['78',100,100], ['77',501,501], ['77',null,500], ['77',100,101]] as $bad) {
    try {
        T\Bank::adjust($api, null, $tx, 'refund', new C\Adjustment($bad[0], $bad[1]), $bad[2]);
        throw new RuntimeException('Invalid adjustment accepted');
    } catch (DomainException $ok) {}
}
echo "Order effects, conflicts, failed writes and completion checkpoints passed.\n";

class UnboundStateFixture {
    public function getState($id) { return ['Success'=>true, 'Status'=>'CONFIRMED', 'Amount'=>1000]; }
}
$unbound = T\Bank::forClient(new UnboundStateFixture())->read('32');
expectContract($unbound->phase() === 'unknown' && empty($unbound->evidence()['Success']), 'unbound bank state cannot advance a legacy caller');
