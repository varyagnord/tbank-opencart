<?php
/** Exercise the real admin presenter with stored receipts and store-specific automation settings. */
$upload = dirname(__DIR__) . '/upload';
define('DIR_SYSTEM', $upload . '/system/');
class Controller { public $config, $currency, $db, $model_extension_payment_tbank, $session; }
require $upload . '/admin/controller/extension/payment/tbank.php';
class PaymentStateFixture {
    public $settings = ['payment_tbank_terminal_key' => 'qa', 'payment_tbank_secret_key' => 'qa-fixture', 'payment_tbank_order_status_rejected'=>16,
        'payment_tbank_order_status_confirmed'=>23, 'payment_tbank_order_status_refunded'=>8,
        'payment_tbank_fiscal_enabled'=>true, 'payment_tbank_closing_receipt_mode'=>'manual',
        'payment_tbank_closing_receipt_status_id'=>21, 'payment_tbank_auto_confirm_status_id'=>21];
    public $history = [], $reads = 0;
    public function getSymbolLeft($code) { return ''; }
    public function getSymbolRight($code) { return '₽'; }
    public function has($key) { return isset($this->settings[$key]); }
    public function get($key) { return $this->has($key) ? $this->settings[$key] : null; }
    public function getReachedOrderStatuses($orderIds) { $this->reads++; return $this->history; }
}
$c = new ControllerExtensionPaymentTbank;
$f = new PaymentStateFixture();
$c->currency = $c->config = $c->model_extension_payment_tbank = $f;
$c->session = (object)['data'=>[]];
$method = new ReflectionMethod($c, 'enrichTransactionsForUi');
$method->setAccessible(true);
$receipt = json_encode(['Items'=>[['Name'=>'Деталь','Price'=>100,'Amount'=>100,'Quantity'=>1,'PaymentMethod'=>'full_prepayment','Tax'=>'none']],
    'Taxation'=>'usn_income','FfdVersion'=>'1.2']);
$base = ['order_id'=>1,'payment_id'=>'1','status'=>'CONFIRMED','terminal_key'=>'qa','amount'=>100,'confirmed_amount'=>100,'pay_type'=>'O','fiscal_receipt_json'=>$receipt];
$count = 0;
$check = function ($tone, $label, $overrides = [], $order = 23, $allowed = true) use ($method, $c, $base, &$count) {
    $rows = $method->invoke($c, [array_replace($base, $overrides)], $allowed, 0, $order);
    $got = [$rows[0]['payment_tone'], $rows[0]['payment_label']];
    if ($got !== [$tone, $label]) throw new RuntimeException(json_encode([$overrides, $got, $tone, $label], JSON_UNESCAPED_UNICODE));
    $state = $rows[0]['status'];
    $locked = !empty($overrides['reconcile_required']) || in_array($overrides['closing_receipt_state'] ?? '',
        ['accepted','accepted_review','review:'.str_repeat('a',32)], true);
    if ($rows[0]['can_release'] !== in_array($state, ['AUTHORIZED','PARTIAL_REVERSED'], true)
        || $rows[0]['can_capture'] !== in_array($state, ['AUTHORIZED','PARTIAL_REVERSED'], true)
        || $rows[0]['can_refund'] !== (!$locked && in_array($state, ['CONFIRMED','PARTIAL_REFUNDED'], true))) {
        throw new RuntimeException('Unexpected admin actions for ' . $state);
    }
    $count++;
    return $rows[0];
};
$manual = $check('attention','Оплачено · нужен закрывающий чек');
if ($manual['fiscal_summary'] !== '') throw new RuntimeException('Unexpected secondary text on manual closing');
$check('complete','Оплачено',['fiscal_receipt_json'=>'']);
$check('attention','Оплачено · проверить зачёт в кассе',[],23,false);
$check('attention','Оплачено · сверить исходный чек',['fiscal_receipt_json'=>null]);
$check('attention','Оплачено · сверить исходный чек',['fiscal_receipt_json'=>'{broken']);
$check('pending','Чек принят · ждёт подтверждения',['closing_receipt_sent'=>1,'closing_receipt_state'=>'accepted']);
$check('attention','Ошибка фискализации · нужна сверка',['closing_receipt_sent'=>1,'closing_receipt_state'=>'accepted_review']);
$check('complete','Оплачено · чек подтверждён',['closing_receipt_sent'=>1,'closing_receipt_state'=>'verified']);
$check('attention','Требуется сверка платежа',['closing_receipt_sent'=>1,'reconcile_required'=>1]);
$check('attention','Требуется сверка платежа',['status'=>'REFUNDED','order_sync_progress'=>'pending']);
$check('attention','Сверить сумму возврата',['closing_receipt_sent'=>1,'refunded_amount'=>50]);
$check('attention','Оплачено · сверить чек в кассе',['closing_receipt_state'=>'review:'.str_repeat('a',32)]);
$check('attention','Оплачено · повторить отправку чека',['closing_receipt_state'=>'manual_retry']);
$missing = $check('attention','Оплачено · проверить подключение кассы',['closing_receipt_state'=>'cashbox_missing']);
if ($missing['fiscal_summary'] === '') throw new RuntimeException('Missing cashbox instructions');
$check('attention','Сверить состав чека',['capture_receipt_review'=>1]);
$check('negative','Оплата отклонена',['status'=>'REJECTED']);
$check('negative','Платёж отменён',['status'=>'CANCELED']);
$check('negative','Холд отменён',['status'=>'REVERSED']);
$check('negative','Полный возврат',['status'=>'REFUNDED'],8);
$check('negative','Частичный возврат',['status'=>'PARTIAL_REFUNDED','refunded_amount'=>20,'closing_receipt_sent'=>1]);
$check('attention','Частичный возврат · сверить зачёт',['status'=>'PARTIAL_REFUNDED','refunded_amount'=>20]);
$check('attention','Сверить платёж со статусом заказа',['closing_receipt_sent'=>1],16);
$check('pending','Ожидает оплаты',['status'=>'NEW']);
$check('pending','Возврат в обработке',['status'=>'REFUNDING']);
$check('attention','Сверить статус платежа',['status'=>'UNKNOWN']);
$f->settings['payment_tbank_closing_receipt_mode']='auto_on_status';
$auto = $check('pending','Оплачено · чек отправится по статусу заказа');
if ($auto['fiscal_summary'] !== '') throw new RuntimeException('Unexpected secondary text on automatic closing');
$check('attention','Оплачено · нужен закрывающий чек',[],21);
$f->history=[1=>[21=>true]];
$check('attention','Оплачено · нужен закрывающий чек',[],32);
$f->history=[];
$f->settings['payment_tbank_order_status_rejected']=23;
$check('complete','Оплачено',['fiscal_receipt_json'=>'']);
$hold = ['status'=>'AUTHORIZED','released_amount'=>0,'confirmed_amount'=>0,'capture_receipt_review'=>0,'pay_type'=>'T','date_added'=>date('Y-m-d H:i:s')];
$check('attention','Холд ожидает списания',$hold);
$f->settings['payment_tbank_pay_type']='T';$f->settings['payment_tbank_auto_confirm_mode']='auto_on_status';
$check('pending','Списание по статусу заказа',$hold);
$check('attention','Холд ожидает списания',array_replace($hold,['date_added'=>date('Y-m-d H:i:s',time()-6*86400)]));
foreach ([['released_amount'=>100], ['reconcile_required'=>1], ['amount_mode'=>'unverified_webhook']] as $block) {
    $row = $method->invoke($c, [array_replace($base,$hold,$block)], true, 0, 23)[0];
    if ($row['can_release'] || $row['can_capture'] || $row['can_refund']) throw new RuntimeException('Blocked action still visible');
}
$f->reads=0;
$method->invoke($c,[$base, $base],true,0,23);
if ($f->reads!==1) throw new RuntimeException('Expected one history lookup for the page');
echo "$count payment outcome cases and batched history passed.\n";
