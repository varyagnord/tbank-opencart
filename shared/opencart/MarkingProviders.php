<?php
namespace OpenCarter\Acquiring\Core;
use RuntimeException;
use DateTimeImmutable;

class MarkingProviders
{
    const TTL = 300;
    const NAMES = [
        'cloud' => 'CloudKassir', 'atol' => 'АТОЛ Онлайн', 'evotor' => 'Эвотор',
        'business' => 'Бизнес.Ру Онлайн-Чеки', 'aqsi' => 'aQsi Online', 'digital' => 'digitalkassa',
        'initpro' => 'Инитпро', 'ecom' => 'Ecomkassa', 'ferma' => 'OFD Ferma', 'komtet' => 'КОМТЕТ Касса',
        'kit' => 'Kit Online', 'orange' => 'Orange Data', 'nano' => 'Nanokassa',
    ];

    const ADAPTERS = [
        'cloud' => 'CloudMarking', 'atol' => 'AtolMarking', 'evotor' => 'EvotorMarking',
        'business' => 'BusinessMarking', 'ferma' => 'FermaMarking', 'komtet' => 'KomtetMarking',
    ];

    /** Apply the same deadline and final unit price rules at every receipt boundary. */
    public static function accepts(array $result,$price)
    {
        if (empty($result['sector']['Value']) || !is_string($result['sector']['Value']) || ($result['valid_until'] ?? PHP_INT_MAX)<=time()
            || ($result['minimum_price'] ?? 0)>$price || ($result['exact_price'] ?? $price)!==$price
            || ($result['checked_price'] ?? $price)!==$price) return false;
        if (preg_match('/(?:^|&)Time=(\d{13})(?:&|$)/',$result['sector']['Value'],$match)) {
            $issued=(int)substr($match[1],0,10);
            if ($issued>time()+60 || $issued+MarkingProviders::TTL<=time()) return false;
        }
        return true;
    }

    public static function create(array $profile, $http)
    {
        $id = $profile['provider'] ?? '';
        if ($id === '') {
            throw new RuntimeException('Выберите кассу в настройках маркировки этой витрины и укажите доступы для проверки при сканировании.');
        }
        if (!array_key_exists($id, self::ADAPTERS)) {
            throw new RuntimeException('Для этой кассы требуется проверка интеграции. Обратитесь к разработчику в настройках маркировки.');
        }
        $class = __NAMESPACE__ . '\\' . self::ADAPTERS[$id];
        return new $class($profile, $http);
    }
}

interface MarkingProvider
{
    /** Return a pending report reference or the fiscal proof for this single scanned code. */
    public function verify($code, array $previous, array &$auth, $unitPrice = null);
}

abstract class CashboxHttp
{
    public function request($url, $data, array $headers = [])
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для связи с кассой установите расширение PHP cURL.');
        }
        $host = parse_url($url, PHP_URL_HOST);
        $timeout = in_array($host, ['ferma.ofd.ru', 'kassa.komtet.ru', 'check.business.ru'], true) ? 20 : 9;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json; charset=utf-8'], $headers),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => $timeout,
        ]);
        if ($data !== null) {
            $payload=is_string($data) ? $data : json_encode($data);
            if ($payload===false) throw new RuntimeException('Проверьте кодировку данных кассы');
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $res = is_string($body) ? json_decode($body, true, 32, JSON_BIGINT_AS_STRING) : null;
        return $this->decode($host,$status,$res);
    }
    abstract protected function decode($host,$status,$res);
}

class MarkingHttp extends CashboxHttp
{
    protected function decode($host,$status,$res)
    {
        if ($status === 403 && (string)($res['Error']['Code'] ?? '') === '1091'
            && in_array($host, ['ferma.ofd.ru', 'ferma-test.ofd.ru'], true)) {
            throw new RuntimeException('OFD Ferma закрыла доступ к проверке (1091). Проверьте подключение тарифа Ferma ПИоТ Ultra в личном кабинете.');
        }
        if ($status !== 200 || !is_array($res) || !empty($res['error'])) {
            throw new RuntimeException(($status === 401 || $status === 403)
                ? 'Касса отклонила авторизацию. Проверьте доступы выбранной витрины.'
                : 'Касса не подтвердила проверку. Проверьте подключение и повторите.');
        }
        return $res;
    }
}

abstract class MarkingAdapter implements MarkingProvider
{
    protected $p;
    protected $http;
    const DENIED = 'Продажа по этому коду не подтверждена кассой. Проверьте упаковку и пересканируйте код.';

    public function __construct(array $p, $http)
    {
        $this->p = $p;
        $this->http = $http;
    }

    protected static function uuid($value)
    {
        return is_string($value) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $value);
    }

    protected static function reportProof(array $report, $offline, array $limits)
    {
        $ts = $report['reqTimestamp'] ?? '';
        $sector = self::sector($report['reqId'] ?? '', $ts, $offline, $report['inst'] ?? '', $report['version'] ?? '');
        // Providers may return a cached answer. The five-minute window starts at the actual check.
        $issued = (int)substr((string)$ts, 0, 10);
        $until = min($issued + MarkingProviders::TTL, $limits['valid_until'] ?? PHP_INT_MAX);
        if ($until <= time() || $issued > time() + 60) {
            throw new RuntimeException('Время проверки кассы вне допустимого интервала. Сверьте часы сервера и повторите проверку.');
        }
        $limits['valid_until'] = $until;
        return ['sector' => $sector] + $limits;
    }

    protected static function sector($id, $ts, $offline, $inst, $version)
    {
        if (!self::uuid($id) || !(is_int($ts) || is_string($ts)) || !preg_match('/^\d{13}$/D', (string)$ts) || !is_bool($offline)
            || ($offline && (!self::uuid($inst) || !self::uuid($version)))) {
            throw new RuntimeException('Касса вернула неполные реквизиты проверки. Повторите проверку.');
        }
        $value = 'UUID=' . $id . '&Time=' . $ts;
        if ($offline) {
            $value .= '&Inst=' . $inst . '&Ver=' . $version;
        }
        // SendClosingReceipt.Items.SectoralItemProps.Date uses the OpenAPI date format.
        return ['FederalId' => '030', 'Date' => '2023-11-21', 'Number' => '1944', 'Value' => $value];
    }
}

class CloudMarking extends MarkingAdapter
{
    public function verify($code, array $previous, array &$auth, $unitPrice = null)
    {
        $p = $this->p;
        if (!preg_match('/^(?:\d{10}|\d{12})$/D', $p['inn'])) {
            throw new RuntimeException('Укажите ИНН владельца CloudKassir.');
        }
        $res = $this->http->request('https://api.cloudpayments.ru/kkt/validate-mark-code',
            ['Inn' => $p['inn'], 'MarkCode' => $code], ['Authorization: Basic ' . base64_encode($p['login'] . ':' . $p['password'])]);
        $r = $res['IndustryRequisite'] ?? [];
        if (($res['Success'] ?? null) !== true || ($res['IsValid'] ?? null) !== true
            || !preg_match('/^\d{3}$/D', $r['Code'] ?? '') || !preg_match('/^\d{4}-\d{2}-\d{2}(?:$|[T ])/', $r['DocumentDate'] ?? '')
            || empty($r['DocumentNumber']) || strlen($r['DocumentNumber']) > 32 || empty($r['RequisiteValue']) || strlen($r['RequisiteValue']) > 256) {
            throw new RuntimeException(self::DENIED);
        }
        return ['sector' => ['FederalId' => $r['Code'], 'Date' => substr($r['DocumentDate'], 0, 10),
            'Number' => (string)$r['DocumentNumber'], 'Value' => $r['RequisiteValue']]];
    }
}

abstract class TokenMarking extends MarkingAdapter
{
    protected function headers($tokenHost, array &$auth)
    {
        $p = $this->p;
        if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $p['group'])) {
            throw new RuntimeException('Укажите код группы касс в настройках витрины.');
        }
        return $this->tokenHeaders($tokenHost . '/possystem/v5/getToken', $auth);
    }

    protected function tokenHeaders($url, array &$auth)
    {
        $p = $this->p;
        if (empty($auth['token']) || ($auth['expires'] ?? 0) <= time()) {
            $res = $this->http->request($url, ['login' => $p['login'], 'pass' => $p['password']]);
            if (empty($res['token']) || !is_string($res['token']) || preg_match('/[\r\n]/', $res['token'])) {
                throw new RuntimeException('Касса отклонила доступ. Проверьте логин и пароль.');
            }
            $auth = ['token' => $res['token'], 'expires' => time() + MarkingProviders::TTL];
        }
        return ['Token: ' . $auth['token']];
    }
}

class AtolMarking extends TokenMarking
{
    public function verify($code, array $previous, array &$auth, $unitPrice = null)
    {
        $p = $this->p;
        $headers = $this->headers('https://online.atol.ru', $auth);
        $res = $this->http->request('https://online.atol.ru/tspiot/v1/' . $p['group'] . '/codes/check', ['codes' => [base64_encode($code)]], $headers);
        $g = $res['result'][0] ?? [];
        $c = $g['codes'][0] ?? [];
        if (!empty($res['error']) || count($res['result'] ?? []) !== 1 || count($g['codes'] ?? []) !== 1
            || ($g['code'] ?? null) !== 0 || ($c['cis'] ?? null) !== $code) {
            throw new RuntimeException(self::DENIED);
        }
        $offline = $g['is_checked_offline'] ?? null;
        // The TS PIoT decides if the sale is permitted. Some permitted codes carry realizable=false.
        if (($c['can_be_sold'] ?? null) !== true || !empty($c['error_code']) || !empty($c['is_blocked']) || !empty($c['sold'])) {
            throw new RuntimeException(self::DENIED);
        }
        $proof = ['sector' => self::sector($g['req_id'] ?? '', $g['req_timestamp'] ?? '', $offline, $g['inst'] ?? '', $g['version'] ?? '')];
        if (!empty($c['expire_date'])) {
            $proof['valid_until'] = strtotime($c['expire_date']);
            if ($proof['valid_until'] <= time()) {
                throw new RuntimeException('Истёк срок годности товара по данным кассы.');
            }
        }
        $groups = $c['group_ids'] ?? [];
        if (!empty($c['mrp']) && in_array(3, $groups)) {
            $proof['exact_price'] = (int)$c['mrp'];
        }
        $minimum = !empty($c['mrp']) && in_array(16, $groups) ? (int)$c['mrp'] : 0;
        $proof['minimum_price'] = max($minimum, (int)($c['smp'] ?? 0) * max(1, (int)($c['package_quantity'] ?? 1)));
        return $proof;
    }
}

class EvotorMarking extends TokenMarking
{
    public function verify($code, array $previous, array &$auth, $unitPrice = null)
    {
        $tokenHost = 'https://fiscalization.evotor.ru';
        $headers = $this->headers($tokenHost, $auth);
        $path = '/tspiot/v1/' . $this->p['group'];
        $uuid = $previous['uuid'] ?? '';
        if ($uuid === '') {
            $res = $this->http->request($tokenHost . $path . '/check-codes', ['codes' => [base64_encode($code)]], $headers);
            if (($res['status'] ?? '') !== 'wait' || !self::uuid($res['uuid'] ?? '')) {
                throw new RuntimeException('Эвотор не зарегистрировал проверку. Проверьте код группы касс.');
            }
            return ['uuid' => $res['uuid']];
        }
        $res = $this->http->request($tokenHost . $path . '/report/' . rawurlencode($uuid), null, $headers);
        if (($res['uuid'] ?? '') !== $uuid) {
            throw new RuntimeException('Эвотор вернул результат другого запроса. Повторите проверку.');
        }
        if (($res['status'] ?? '') === 'wait') {
            return ['uuid' => $uuid];
        }
        $rows = $res['payload']['codesResponse'] ?? [];
        $r = $rows[0] ?? [];
        if (($res['status'] ?? '') !== 'done' || count($rows) !== 1 || ($r['allowed'] ?? null) !== true || ($r['code'] ?? null) !== 0) {
            throw new RuntimeException(self::DENIED);
        }
        return ['sector' => self::sector($r['reqId'] ?? '', $r['reqTimestamp'] ?? '', $r['isCheckedOffline'] ?? null, $r['inst'] ?? '', $r['version'] ?? '')];
    }
}

require_once __DIR__ . '/PiotMarking.php';
