<?php
require __DIR__ . '/../upload/system/library/tbank/TbankMarkingCheck.php';
require __DIR__ . '/../upload/system/library/tbank/TbankMarkingPolicy.php';
require __DIR__ . '/../upload/system/library/tbank/TbankReceiptBuilder.php';
define('TBANK_MARKING_KEY', 'local-test-key-outside-database');

function verifyThat($condition, $case) {
    if (!$condition) throw new Exception($case);
}
function refuses($fn) {
    try { $fn(); } catch (RuntimeException $e) { return; }
    throw new Exception('Expected rejection');
}

class MarkingTransportFixture {
    public $answers, $requests = [];
    public function __construct($answers) { $this->answers = $answers; }
    public function request($url, $data, $headers = []) {
        $this->requests[] = [$url,$data,$headers];
        if (!$this->answers) throw new Exception('Unexpected provider request');
        return array_shift($this->answers);
    }
}
$raw = "010462930887704421DzkcYt2\x1d8005090000\x1d93dGVz";
$uuid = '390d820e-25fb-4b9e-9865-69136ed91fab';
$group = 'c9819680-601c-4861-bc50-49859f6982d3';
$cfg = ['provider'=>'evotor','group'=>$group,'login'=>'demo','password'=>'secret'];
$issuedMs=time().'000';
$allowed = ['allowed'=>true, 'code'=>0, 'reqId'=>$uuid,'reqTimestamp'=>$issuedMs,'isCheckedOffline'=>false];
$pending = ['uuid'=>$uuid,'status'=>'wait'];
$auth = [];
$mock = new MarkingTransportFixture([['token'=>'auth'], $pending, $pending,
    ['uuid'=>$uuid,'status'=>'done','payload'=>['codesResponse'=>[$allowed]]]]);
$provider = new TbankMarkingCheck($cfg, $mock);
$r = $provider->verify($raw, [], $auth);
$r = $provider->verify($raw, $r, $auth);
verifyThat(!isset($r['sector']), 'Pending report must not authorize a receipt');
$r = $provider->verify($raw, $r, $auth);
verifyThat($r['sector']['Date'] === '2023-11-21' && $mock->requests[1][1]['codes'] === [base64_encode($raw)], 'Evotor fiscal proof and GS bytes');
verifyThat(count($mock->requests) === 4 && $mock->requests[2][1] === null, 'Poll same UUID without resubmitting scan');

foreach ([array_merge($allowed,['allowed'=>false]), array_merge($allowed,['reqId'=>'']), array_merge($allowed,['code'=>514])] as $bad) {
    $checker = new TbankMarkingCheck($cfg, new MarkingTransportFixture([['uuid'=>$uuid,'status'=>'done','payload'=>['codesResponse'=>[$bad]]]]));
    refuses(function() use ($checker,$raw,$pending,&$auth) { $checker->verify($raw,$pending,$auth); });
}

$cloud = ['provider'=>'cloud','inn'=>'7708806062'] + $cfg;
$result = ['Success'=>true,'IsValid'=>true,'IndustryRequisite'=>['Code'=>'030','DocumentDate'=>'2023-11-21T00:00:00',
    'DocumentNumber'=>'1944','RequisiteValue'=>'UUID='.$uuid.'&Time='.$issuedMs]];
$mock = new MarkingTransportFixture([$result, array_merge($result,['IsValid'=>false])]);
$checker = new TbankMarkingCheck($cloud,$mock);
$proof = $checker->verify($raw, [], $auth);
verifyThat($proof === $r && $mock->requests[0][1]['MarkCode'] === $raw, 'CloudKassir raw code, date and proof');
refuses(function() use ($checker,$raw,&$auth) { $checker->verify($raw, [], $auth); });

$c = ['cis'=>$raw,'can_be_sold'=>true,'found'=>true,'verified'=>true,'valid'=>true,'utilised'=>true,
    'sold'=>false,'is_blocked'=>false,'realizable'=>true, 'mrp'=>9200,'group_ids'=>[3]];
$g = ['code'=>0,'req_id'=>$uuid,'req_timestamp'=>$issuedMs,'is_checked_offline'=>false,'codes'=>[$c]];
$mock = new MarkingTransportFixture([['result'=>[$g]],['result'=>[array_merge($g,['codes'=>[array_merge($c,['sold'=>true])]])]]]);
$atol = new TbankMarkingCheck(['provider'=>'atol'] + $cfg,$mock);
$rp = $atol->verify($raw, [], $auth);
verifyThat($rp['sector'] === $proof['sector'] && $rp['exact_price'] === 9200, 'ATOL price restrictions and proof');
refuses(function() use ($atol,$raw,&$auth) { $atol->verify($raw, [], $auth); });
$codes = [87=>['codes'=>[$raw]]];
$items = [['order_product_id'=>87,'quantity'=>2,'name'=>'Кроссовки']];
refuses(function() use ($items,$codes) { TbankMarkingPolicy::assertItems($items,[87=>'required'],$codes); });
refuses(function() use ($items) { TbankMarkingPolicy::assertItems($items,[],[]); });
TbankMarkingPolicy::assertItems($items,[87=>'plain'],[]);
refuses(function() use ($items) { TbankMarkingPolicy::assertBasket($items,$items,[],[87=>'required']); });
TbankMarkingPolicy::assertBasket($items,[],[],[87=>'required']); // A fully excluded hold line was not sold.
$rkey = $atol->key('42',87,$raw);
$receipt = ['Items'=>[['MarkCode'=>['Value'=>$raw], 'Price'=>9200, 'PaymentObject'=>'commodity']]];
$checks = [$rkey => $rp + ['expires'=>time()+30]];
refuses(function() use ($atol,$receipt,$codes,$checks,$rkey) { $checks[$rkey]["sector"]["Value"]="Time=".(time()-301)."000"; $atol->attach($receipt,$codes,$checks,"42"); });
$atol->attach($receipt,$codes,$checks,'42');
verifyThat($receipt['Items'][0]['PaymentObject'] === 'goods_with_marking_code' && $receipt['Items'][0]['SectoralItemProps'] === [$proof['sector']], 'Verified fiscal payload');
refuses(function() use ($atol,$receipt,$codes,$checks) { $atol->attach($receipt,$codes,$checks,'43'); });
refuses(function() use ($atol,$receipt,$codes,$checks,$rkey) { $checks[$rkey]['expires']=time(); $atol->attach($receipt,$codes,$checks,'42'); });
refuses(function() use ($atol,$receipt,$codes,$checks) { $receipt['Items'][0]['Price']--; $atol->attach($receipt,$codes,$checks,'42'); });

$unsupported = array_diff(array_keys(TbankMarkingProviders::NAMES), ['cloud','evotor','atol','business','komtet','ferma']);
verifyThat(count($unsupported) === 7, 'Exactly seven providers awaiting support verification');
foreach ($unsupported as $key) {
    $checker = new TbankMarkingCheck(['provider'=>$key]+$cfg, new MarkingTransportFixture([]));
    refuses(function() use ($checker,$raw,&$auth) { $checker->verify($raw,[],$auth); });
}
$profile = TbankMarkingPolicy::form($cloud + ['attribute'=>'is_marked','yes'=>'1','no'=>'0','marked'=>'10, 11'], []);
$encoded = TbankMarkingPolicy::encode($profile, 1);
verifyThat(strpos($encoded,'secret') === false && TbankMarkingPolicy::decode($encoded,1)['password'] === 'secret'
    && TbankMarkingPolicy::decode($encoded,2)['password'] === '', 'Password at rest and separate store keys');
refuses(function() use ($cloud) { TbankMarkingPolicy::form($cloud+['marked'=>'1,2','plain'=>'2'],[]); });
verifyThat($profile['column']==='is_marked' && $profile['marked'] === [10,11], 'Bulk product and ERP column mapping');
$doc=['Items'=>[['PaymentMethod'=>'full_prepayment']],'FfdVersion'=>'1.2','Taxation'=>'osn'];
$snapshot=TbankReceiptBuilder::snapshotForClosing($doc,false,[87=>'required']);
verifyThat(json_decode(TbankReceiptBuilder::snapshotAfterConfirm(['fiscal_receipt_json'=>$snapshot],$doc), true)['marking_rules'][87]==='required','Classification survives hold confirmation');
echo "Marking providers, rejection paths, receipt binding, catalog policy and secret isolation passed.\n";

function verifyPiotFixture($cfg, $responses, $scan, &$requests, $price = 85020)
{
    $http = new MarkingTransportFixture($responses);
    $auth = [];
    $service = new TbankMarkingCheck($cfg, $http);
    $result = $service->verify($scan, [], $auth, $price);
    $requests = $http->requests;
    return $result;
}
function rejectsPiot($cfg, $responses, $scan)
{
    refuses(function() use ($cfg, $responses, $scan) {
        $requests = [];
        verifyPiotFixture($cfg, $responses, $scan, $requests);
    });
}

$ferma = ['provider'=>'ferma','login'=>'fixture','password'=>'secret'];
$komtet = ['provider'=>'komtet','login'=>'42','password'=>'secret'];
$business = ['provider'=>'business','login'=>'fixture','password'=>'secret','group'=>'110','integration'=>'api-yandex'];
$nowMs = time() . '000';
$onlineItem = ['cis'=>$raw, 'found'=>true, 'valid'=>true, 'verified'=>true, 'realizable'=>true, 'utilised'=>true,
    'sold'=>false, 'isBlocked'=>false, 'groupIds'=>[2], 'errorCode'=>0];
$report = ['code'=>0,'reqId'=>$uuid,'reqTimestamp'=>$nowMs,'codes'=>[$onlineItem]];
$local = ['inst'=>$group,'version'=>$uuid,'codes'=>[['cis'=>explode(chr(29),$raw)[0],'sold'=>false,'isBlocked'=>false]]] + $report;
$authAnswer = ['Status'=>'Success','Data'=>['AuthToken'=>$uuid]];
function fermaAnswer($report, $allow = true) {
    return ['Status'=>'Success','Data'=>['conclusion'=>$allow,'details'=>$report]];
}
function komtetAnswer($report, $allow = true) {
    return ['codesResponse'=>[$report], 'isCanBeSold'=>$allow];
}
function businessAnswer($report) {
    return ['codesResponse'=>['codesResponse'=>[$report]]];
}
$requests = [];
foreach ([$uuid, str_replace('-', '', $uuid)] as $token) {
    $proof = verifyPiotFixture($ferma, [['Status'=>'Success','Data'=>['AuthToken'=>$token]], fermaAnswer($report)], $raw, $requests);
    verifyThat($proof['sector']['Value'] === 'UUID='.$uuid.'&Time='.$nowMs && $requests[1][1] === ['codes'=>[$raw]]
        && $requests[0][1] === ['Login'=>'fixture','Password'=>'secret']
        && $requests[1][0] === 'https://ferma.ofd.ru/api/kkt/cloud/mc/piot/check/getdata?AuthToken='.$token, 'Ferma wire contract, both issued token forms');
}
$proof = verifyPiotFixture($ferma, [$authAnswer,fermaAnswer(['results'=>[$local]])], $raw, $requests);
verifyThat(strpos($proof['sector']['Value'],'&Inst='.$group.'&Ver='.$uuid)!==false, 'Ferma offline short CIS and fiscal proof');
foreach ([fermaAnswer($report,false),fermaAnswer(['results'=>[$local,$local]]),
    fermaAnswer(['results'=>[array_merge($local,['version'=>''])]]),fermaAnswer(['results'=>[['codes'=>[['cis'=>'010','sold'=>false]]] + $local]]),
    fermaAnswer(['reqTimestamp'=>(time()-301).'000'] + $report),fermaAnswer(['reqTimestamp'=>(time()+90).'000'] + $report),
    fermaAnswer(['codes'=>[['isBlocked'=>true] + $onlineItem]] + $report),fermaAnswer(['code'=>204]+$report)] as $bad) {
    rejectsPiot($ferma, [$authAnswer,$bad], $raw);
}

$kReport = ['isCheckedOffline'=>false,'codes'=>[['isCanBeSold'=>true]+$onlineItem]] + $report;
$okKomtet = komtetAnswer($kReport);
$proof = verifyPiotFixture($komtet, [$okKomtet], $raw, $requests);
list($url,$body,$headers) = $requests[0];
verifyThat(json_decode($body,true) === ['codes'=>[['code'=>base64_encode($raw),'price'=>850.2]]]
    && $headers === ['Authorization: 42','X-HMAC-Signature: '.hash_hmac('md5','POST'.$url.$body,'secret')]
    && $proof['checked_price'] === 85020, 'Signed KOMTET request uses exact wire bytes and receipt price');
$localKomtet = ['isCheckedOffline'=>true, 'codes'=>[['isCanBeSold'=>true]+$local['codes'][0]]] + $local;
$offlineProof = verifyPiotFixture($komtet, [komtetAnswer($localKomtet)], $raw, $requests);
verifyThat(strpos($offlineProof['sector']['Value'], '&Inst=') !== false, 'KOMTET offline reported identifiers');
foreach ([komtetAnswer($kReport,false),komtetAnswer(['code'=>203,'codes'=>[]]+$kReport),
    komtetAnswer(['codes'=>[['isCanBeSold'=>false]+$onlineItem]]+$kReport),
    komtetAnswer(['isCheckedOffline'=>true]+$kReport),komtetAnswer(['codes'=>[['cis'=>'wrong-cis']+$kReport['codes'][0]]]+$kReport)] as $bad) {
    rejectsPiot($komtet,[$bad],$raw);
}
$mock = new MarkingTransportFixture([$okKomtet,komtetAnswer($kReport,false)]);
$checker = new TbankMarkingCheck($komtet,$mock);
$receipt = ['Items'=>[['MarkCode'=>['Value'=>$raw], 'Price'=>85021]]];
$cache = [$checker->key('42',87,$raw)=>$proof+['expires'=>time()+60]];
$checker->attach($receipt,$codes,$cache,'42');
verifyThat(json_decode($mock->requests[0][1],true)['codes'][0]['price']===850.21, 'KOMTET rechecks rounding difference at the actual closing price');
refuses(function() use ($checker,$receipt,$codes,$cache) { $checker->attach($receipt,$codes,$cache,'42'); });

$bizReport = ['isCheckedOffline'=>false] + $report;
$businessToken = ['token'=>'test'];
$proof = verifyPiotFixture($business, [$businessToken,businessAnswer($bizReport)], $raw, $requests);
verifyThat($requests[0] === ['https://check.business.ru/api-yandex/v5/getToken',['login'=>'fixture','pass'=>'secret'],[]]
    && $requests[1] === ['https://check.business.ru/api-yandex/v5/null/crpt/codes/check',
        ['mark_code'=>['gs1m'=>[base64_encode($raw)]],'cashbox_id'=>110],['Token: test']], 'Business.Ru v5 login, integration and cashbox');
$short = $onlineItem;
unset($short['utilised'],$short['realizable'],$short['groupIds']);
foreach ([$short, ['sold'=>true]+$onlineItem,['found'=>false]+$onlineItem,['utilised'=>false]+$onlineItem,
    ['realizable'=>false]+$onlineItem,['errorCode'=>3]+$onlineItem,['groupIds'=>[8]]+$onlineItem,
    ['groupIds'=>[3],'mrp'=>9200]+$onlineItem,['expireDate'=>'2000-01-01T12:05:00Z']+$onlineItem] as $bad) {
    rejectsPiot($business,[$businessToken,businessAnswer(['codes'=>[$bad]]+$bizReport)],$raw);
}
rejectsPiot(['integration'=>'bad/path']+$business, [], $raw);
rejectsPiot(['group'=>'1.5']+$business, [], $raw);
verifyPiotFixture(['group'=>'']+$business, [$businessToken,businessAnswer($bizReport)], $raw, $requests);
verifyThat(!isset($requests[1][1]['cashbox_id']), 'Optional Business.Ru cashbox');
$offlineProof = verifyPiotFixture($business, [$businessToken,businessAnswer(['isCheckedOffline'=>true]+$local)], $raw, $requests);
verifyThat(strpos($offlineProof['sector']['Value'], '&Ver=') !== false, 'Complete Business.Ru offline proof');
echo "Additional TS PIoT contracts, rejection paths, request signatures and fiscal proof verified.\n";

// Registration is available only for the tested terminal and store, independently of form input.
$record = ['provider'=>'atol', 'allowed_test'=>'receipt-A', 'denied_test'=>'receipt-B',
    'denied_code'=>'123', 'denied_message'=>'fixture rejection'];
define('TBANK_VERIFIED_MARKING_REGISTRATIONS', json_encode([3=>['fixture-terminal'=>$record,
    'incomplete'=>['denied_test'=>'']+$record], 4=>['other'=>$record]]));
$connection = TbankMarkingPolicy::registration(3, 'fixture-terminal', 'production_tinkoff');
verifyThat($connection['provider'] === 'atol' && TbankMarkingPolicy::mode([], $connection) === 'scan', 'Existing profiles default to scan');
foreach ([[0,'fixture-terminal',''],[3,'other',''],[3,'incomplete',''],[3,'fixture-terminal','custom']] as $identity) {
    verifyThat(!call_user_func_array(['TbankMarkingPolicy','registration'], $identity), 'Unconfirmed connection exposed');
}
$scan = TbankMarkingPolicy::form(['provider'=>'cloud','login'=>'prior','password'=>'saved'], []);
$input = ['mode'=>'registration', 'registration_binding'=>$connection['binding'], 'provider'=>'evotor', 'password'=>'unrelated'];
$delegated = TbankMarkingPolicy::form($input, $scan, $connection);
verifyThat(TbankMarkingPolicy::mode($delegated, $connection)==='registration' && $delegated['password']==='saved'
    && $delegated['provider']==='cloud', 'Delegated mode preserves the isolated scan credentials');
refuses(function() use ($input,$scan) { TbankMarkingPolicy::form($input,$scan); });
refuses(function() use ($connection) { TbankMarkingPolicy::form(['mode'=>'registration'], [], $connection); });
refuses(function() use ($delegated) { TbankMarkingPolicy::mode($delegated, TbankMarkingPolicy::registration(4,'other','')); });
refuses(function() { TbankMarkingPolicy::form(['mode'=>'unknown'],[]); });
$codes = [87=>['codes'=>[$raw,'another-mark']]];
$items = [['order_product_id'=>87,'quantity'=>2,'name'=>'Обувь']];
$check = new TbankMarkingCheck($delegated,new MarkingTransportFixture([]));
TbankMarkingPolicy::assertItems($items,[87=>'required'],$codes);
refuses(function() use ($items,$raw) { TbankMarkingPolicy::assertItems($items,[87=>'required'],[87=>['codes'=>[$raw]]]); });
refuses(function() use ($items,$codes) { TbankMarkingPolicy::assertItems($items,[87=>'unknown'],$codes); });
$doc = ['Items'=>[['MarkCode'=>['Value'=>$raw],'Price'=>110],['MarkCode'=>['Value'=>'another-mark'],'Price'=>120]]];
$check->attach($doc,$codes,[],'42','registration');
verifyThat(!isset($doc['Items'][0]['SectoralItemProps']) && $doc['Items'][1]['PaymentObject']==='goods_with_marking_code','Delegation passes codes without fabricated fiscal proof');
refuses(function() use ($check,$codes,$doc) { $check->attach($doc,$codes,[],'42','scan'); });
refuses(function() use ($check,$raw,$doc) { $check->attach($doc,[87=>['codes'=>[$raw,$raw]]],[],'42','registration'); });
refuses(function() use ($check,$codes,$doc) { $doc['Items'][0]['MarkCode']['Value']='substitute'; $check->attach($doc,$codes,[],'42','registration'); });
refuses(function() use ($check,$codes,$doc) { $doc['Items'][0]['SectoralItemProps']=[['Value'=>'prior-proof']]; $check->attach($doc,$codes,[],'42','registration'); });
echo "Store-specific registration, credentials, mandatory marks, uniqueness and proof boundaries passed.\n";
