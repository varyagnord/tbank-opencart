<?php
/** The order AJAX dispatcher and real document storage, with an in-memory mail transport. Runs against all three installers. */
if (PHP_SAPI !== 'cli') exit(1);
$upload = getenv('TBANK_TEST_UPLOAD') ?: dirname(__DIR__) . '/upload';
define('VERSION', getenv('TBANK_TEST_OC_VERSION') ?: '3.0.3.8');
define('DIR_SYSTEM', $upload . '/system/');
define('DB_PREFIX', 'qa_');
require DIR_SYSTEM . 'library/tbank/TbankFiscalDocuments.php';
class Controller {
    public $model_sale_order, $model_extension_payment_tbank, $model_payment_tbank, $model_extension_tbank_payment_tbank;
    public $db, $request, $session, $user, $response, $load, $config;
}
class Mail {
    public static $messages = [], $fail = false;
    public $parameter, $protocol, $smtp_hostname, $smtp_password, $smtp_username, $smtp_port, $smtp_timeout;
    public $body, $to;
    public function setTo($to) { $this->to = $to; }
    public function setText($body) { $this->body = $body; }
    public function setFrom($v) {}
    public function setSender($v) {}
    public function setSubject($v) {}
    public function send() { if (self::$fail) throw new RuntimeException('fixture failure'); self::$messages[] = [$this->to, $this->body]; }
}
$class = 'ControllerExtensionPaymentTbank';
$route = 'extension/payment/tbank.php';
if (version_compare(VERSION, '4', '>=')) {
    define('DIR_EXTENSION', dirname($upload) . '/');
    class_alias('Controller', 'Opencart\System\Engine\Controller');
    class_alias('Mail', 'Opencart\System\Library\Mail');
    $class = 'Opencart\Admin\Controller\Extension\Tbank\Payment\Tbank';
    $route = 'payment/tbank.php';
} elseif (!is_file($upload . '/admin/controller/' . $route)) {
    $class = 'ControllerPaymentTbank';
    $route = 'payment/tbank.php';
}
require $upload . '/admin/controller/' . $route;
function receiptExpect($ok, $case) { if (!$ok) throw new RuntimeException($case); }

class DocumentFixture {
    public $tx = ['payment_id'=>'270','order_id'=>7], $access = true, $modify = true, $locked = false, $result;
    public function model($route) {}
    public function hasPermission($permission, $route) { return $permission === 'modify' ? $this->modify : $this->access; }
    public function has($k) { return false; }
    public function get($k) { return null; }
    public function addHeader($v) {}
    public function setOutput($v) { $this->result = json_decode($v, true); }
    public function getOrder($id) { return ['payment_code'=>'tbank','payment_method'=>['code'=>'tbank.tbank'], 'store_id'=>0,'store_name'=>'Fixture','email'=>'buyer@example.invalid']; }
    public function ensureClosingReceiptColumn() { return true; }
    public function getTransactionByPaymentId($id) { return $this->tx; }
    public function acquireAdvisoryLock($key, $wait) {
        receiptExpect(!$this->locked && $key === 'tbank_wh_270', 'Lock identity');
        return $this->locked = true;
    }
    public function releaseAdvisoryLock($key) { $this->locked = false; }
    public function escape($v) { return addslashes($v); }
    public function query($sql) {
        receiptExpect(preg_match("/SET .fiscal_documents_json. = '(.*)' WHERE .payment_id. = '270' AND .order_id. = 7$/D", $sql, $m), 'Scoped document update');
        $this->tx['fiscal_documents_json'] = stripslashes($m[1]);
    }
}
$f = new DocumentFixture();
$event = ['Success'=>true,'ErrorCode'=>'0','FnNumber'=>'0000000000000001','FiscalDocumentNumber'=>'23','FiscalDocumentAttribute'=>'0123',
    'Type'=>'sell','Amount'=>1234,'ReceiptDatetime'=>'2026-04-04T10:00:00+03:00','Url'=>'https://receipts.ru/fixture23'];
$legacy = TbankApi::fiscalNotificationLogContext($event);
$f->tx['fiscal_evidence_json'] = json_encode([$legacy]);
$id = '0000000000000001-23';
receiptExpect(empty(TbankFiscalDocuments::forPayment($f->tx)[$id]['url']), 'Legacy document');
TbankFiscalDocuments::receive($f, $f->tx, array_replace($event, ['FiscalDocumentNumber'=>'24','Url'=>'https://receipts.ru/fixture24']));
TbankFiscalDocuments::receive($f, $f->tx, $event);
$before = $f->tx;
TbankFiscalDocuments::receive($f, $f->tx, $event + ['Receipt'=>['Items'=>[['PaymentMethod'=>'full_payment']]]]);
$docs = TbankFiscalDocuments::forPayment($f->tx);
receiptExpect($before === $f->tx && count($docs) === 2 && TbankFiscalDocuments::view($docs[$id])['kind'] === '', 'Delayed first document, duplicate and unsigned items');
foreach (['javascript:void(0)', 'https://receipt.taxcom.ru.evil.invalid/id', 'https://a@receipts.ru/id', 'https://receipts.ru:8888/id',
    'https://ofd.ru/rec/1234567890/123/0000000000000001/99/0123', 'https://receipts.ru/'] as $url) {
    receiptExpect(TbankFiscalDocuments::view(array_replace($docs[$id], ['url'=>$url]))['url'] === '', 'Unsupported link');
}
$admin = new $class();
foreach (['model_sale_order','model_extension_payment_tbank','model_payment_tbank','model_extension_tbank_payment_tbank','user','db','config','response','load'] as $attr) $admin->$attr = $f;
$key = version_compare(VERSION, '3', '<') ? 'token' : 'user_token';
$admin->session = (object)['data'=>[$key=>'fixture-token']];
$admin->request = (object)['server'=>['REQUEST_METHOD'=>'POST','SERVER_PROTOCOL'=>'HTTP/1.1'],'get'=>['tbank_ajax'=>'receipt_document',$key=>'fixture-token']];
$base = ['payment_id'=>'270','order_id'=>'7','document_id'=>$id,'action'=>'email','expected_email'=>'buyer@example.invalid'];
$call = function ($changes, $ok) use ($admin, $base, $f) {
    $admin->request->post = array_replace($base, $changes);
    $f->result = null;
    $admin->index();
    receiptExpect(isset($f->result['success']) && $f->result['success'] === $ok && !$f->locked, 'Order action: ' . json_encode($f->result));
    return $f->result;
};
foreach ([['order_id'=>'8'], ['payment_id'=>'270','document_id'=>'0000000000000001-25'], ['expected_email'=>'other@example.invalid']] as $bad) $call($bad, false);
$f->access = false; $call([], false); $f->access = true;
$f->modify = false; $call([], false); $f->modify = true;
$admin->request->get[$key] = 'expired'; $call([], false); $admin->request->get[$key] = 'fixture-token';
$admin->request->server['REQUEST_METHOD'] = 'GET'; $call([], false); $admin->request->server['REQUEST_METHOD'] = 'POST';
receiptExpect(!Mail::$messages, 'No unauthorized sends');
$set = ['action'=>'label','kind'=>'prepayment','previous_kind'=>''];
$result = $call($set, true);
receiptExpect($result['document']['title'] === 'Чек предоплаты · ФД 23', 'Label');
$call($set, false);
$call(array_replace($set, ['kind'=>'closing','document_id'=>'0000000000000001-24']), true);
$other = TbankFiscalDocuments::view(TbankFiscalDocuments::forPayment($f->tx)['0000000000000001-24']);
receiptExpect($other['title'] === 'Закрывающий чек · ФД 24', 'Independent labels on same payment');
$call(['email'=>'other@example.invalid','url'=>'https://other.invalid/private'], true);
$call([], false);
receiptExpect(count(Mail::$messages) === 1 && Mail::$messages[0][0] === 'buyer@example.invalid' && strpos(Mail::$messages[0][1], $event['Url']) !== false, 'Recipient, URL, duplicate suppression');
Mail::$fail = true;
$call(['document_id'=>'0000000000000001-24'], false);
$call(['document_id'=>'0000000000000001-24'], false);
TbankFiscalDocuments::receive($f, $f->tx, array_replace($event, ['FiscalDocumentAttribute'=>'999']));
$view = TbankFiscalDocuments::view(TbankFiscalDocuments::forPayment($f->tx)[$id]);
receiptExpect($view['conflict'] && !$view['url'] && !$view['editable'], 'Conflicting fiscal signature');
$call([], false);
echo 'Receipt documents, scoped actions, local mail and replay checks passed on ', VERSION, ".\n";
