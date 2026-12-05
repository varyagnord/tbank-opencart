<?php

/** Normalizes the per-code details returned by TS PIoT. Each request contains exactly one scan. */
class TbankPiotResult
{
    public static function single($rows)
    {
        if (!is_array($rows) || count($rows) !== 1 || !isset($rows[0]) || !is_array($rows[0])) {
            throw new RuntimeException(TbankMarkingAdapter::DENIED);
        }
        return $rows[0];
    }

    public static function item(array $report, $scan, $offline)
    {
        $item = self::single($report['codes'] ?? null);
        $cis = $item['cis'] ?? null;
        // A local module may return only the GS1 identification part (01 + GTIN + 21 + serial).
        $prefix = explode(chr(29), $scan, 2);
        $shortMatch = $offline === true && count($prefix) === 2 && $prefix[0] === $cis
            && preg_match('/^01[0-9]{14}21[!-~]{1,20}$/D', $prefix[0]);
        if (($report['code'] ?? null) !== 0 || !is_bool($offline) || ($cis !== $scan && !$shortMatch)
            || (array_key_exists('errorCode', $item) && $item['errorCode'] !== 0)
            || ($item['sold'] ?? null) !== false || ($item['isBlocked'] ?? false) !== false
            || !empty($item['ogvs']) || !empty($item['errorDescription'])) {
            throw new RuntimeException(TbankMarkingAdapter::DENIED);
        }
        foreach (['found', 'valid', 'verified', 'isCanBeSold', 'canBeSold', 'allowed'] as $field) {
            if (array_key_exists($field, $item) && $item[$field] !== true) {
                throw new RuntimeException(TbankMarkingAdapter::DENIED);
            }
        }
        return $item;
    }

    /** Retain constraints for the final discounted price and expiry at the moment the receipt is sent. */
    public static function restrictions(array $item, $priceChecked = false)
    {
        $proof = [];
        if (isset($item['expireDate'])) {
            // CRPT retail rules compare the labelled wall time to the local time of the outlet.
            $date = $item['expireDate'];
            if (!is_string($date) || !preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?$/D', $date, $parts)) {
                throw new RuntimeException('Касса вернула некорректный срок годности.');
            }
            $expiry = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $parts[1]);
            if (!$expiry || $expiry->format('Y-m-d\TH:i:s') !== $parts[1] || $expiry->getTimestamp() <= time()) {
                throw new RuntimeException('Проверьте срок годности товара по данным кассы.');
            }
            $proof['valid_until'] = $expiry->getTimestamp();
        }
        if ($priceChecked) {
            return $proof;
        }
        $groups = $item['groupIds'] ?? [];
        if (!is_array($groups)) {
            throw new RuntimeException(TbankMarkingAdapter::DENIED);
        }
        foreach (['mrp', 'smp', 'packageQuantity'] as $field) {
            if (isset($item[$field]) && (!is_int($item[$field]) || $item[$field] < 0)) {
                throw new RuntimeException(TbankMarkingAdapter::DENIED);
            }
        }
        foreach ($groups as $group) {
            if (!is_int($group) || $group < 1) {
                throw new RuntimeException(TbankMarkingAdapter::DENIED);
            }
        }
        $mrp = $item['mrp'] ?? 0;
        $tobacco = in_array(3, $groups, true);
        $nicotine = in_array(12, $groups, true) || in_array(16, $groups, true);
        if (($tobacco || $nicotine) && !$mrp) {
            throw new RuntimeException('Касса не передала цену для проверки маркированной продукции. Сверьте цену по кассе.');
        }
        if ($tobacco) {
            $proof['exact_price'] = $mrp;
        }
        // Some offline reports omit groupIds and supply a minimum nicotine price directly.
        $minimum = ($nicotine || !$groups) ? $mrp : 0;
        $proof['minimum_price'] = max($minimum, ($item['smp'] ?? 0) * max(1, $item['packageQuantity'] ?? 1));
        return $proof;
    }
}

class TbankFermaMarking extends TbankMarkingAdapter
{
    const HOST = 'https://ferma.ofd.ru';

    public function verify($code, array $previous, array &$auth, $unitPrice = null)
    {
        if (empty($auth['token']) || ($auth['expires'] ?? 0) <= time()) {
            $r = $this->http->request(self::HOST . '/api/Authorization/CreateAuthToken',
                ['Login' => $this->p['login'], 'Password' => $this->p['password']]);
            $token = $r['Data']['AuthToken'] ?? '';
            if (($r['Status'] ?? null) !== 'Success' || !is_string($token) || (!self::uuid($token) && !preg_match('/^[a-f0-9]{32}$/iD', $token))) {
                throw new RuntimeException('OFD Ferma отклонила авторизацию. Проверьте логин и пароль API.');
            }
            $auth = ['token' => $token, 'expires' => time() + TbankMarkingCheck::TTL];
        }
        $res = $this->http->request(self::HOST . '/api/kkt/cloud/mc/piot/check/getdata?AuthToken=' . rawurlencode($auth['token']), ['codes' => [$code]]);
        $data = $res['Data'] ?? [];
        if (($res['Status'] ?? '') !== 'Success' || ($data['conclusion'] ?? null) !== true || !empty($data['descriptions'])) {
            throw new RuntimeException(self::DENIED);
        }
        $details = $data['details'] ?? null;
        if (!is_array($details)) {
            throw new RuntimeException(self::DENIED);
        }
        $offline = array_key_exists('results', $details);
        if ($offline && (isset($details['codes']) || isset($details['code']))) {
            throw new RuntimeException(self::DENIED);
        }
        $report = $offline ? TbankPiotResult::single($details['results']) : $details;
        $item = TbankPiotResult::item($report, $code, $offline);
        if ($offline ? ($item['isBlocked'] ?? null) !== false
            : (($item['found'] ?? null) !== true || ($item['valid'] ?? null) !== true || ($item['verified'] ?? null) !== true)) {
            throw new RuntimeException(self::DENIED);
        }
        return self::reportProof($report, $offline, TbankPiotResult::restrictions($item));
    }
}

class TbankKomtetMarking extends TbankMarkingAdapter
{
    const URL = 'https://kassa.komtet.ru/api/shop/v2/ts-piot/codes/check';

    public function verify($code, array $previous, array &$auth, $unitPrice = null)
    {
        $shop = $this->p['login'];
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $shop) || !is_int($unitPrice) || $unitPrice < 1) {
            throw new RuntimeException('Для проверки КОМТЕТ нужны ID магазина и цена позиции в чеке.');
        }
        $body = json_encode(['codes' => [['code' => base64_encode($code), 'price' => $unitPrice / 100]]]);
        $signature = hash_hmac('md5', 'POST' . self::URL . $body, $this->p['password']);
        $res = $this->http->request(self::URL, $body, ['Authorization: ' . $shop, 'X-HMAC-Signature: ' . $signature]);
        if (($res['isCanBeSold'] ?? null) !== true || !empty($res['errorDescription'])) {
            throw new RuntimeException(self::DENIED);
        }
        $report = TbankPiotResult::single($res['codesResponse'] ?? null);
        $offline = $report['isCheckedOffline'] ?? null;
        $item = TbankPiotResult::item($report, $code, $offline);
        if (($item['isCanBeSold'] ?? null) !== true) {
            throw new RuntimeException(self::DENIED);
        }
        return self::reportProof($report, $offline, ['checked_price' => $unitPrice] + TbankPiotResult::restrictions($item, true));
    }
}

class TbankBusinessMarking extends TbankTokenMarking
{
    public function verify($code, array $previous, array &$auth, $unitPrice = null)
    {
        $integration = $this->p['integration'] ?? '';
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $integration)) {
            throw new RuntimeException('Укажите идентификатор интеграции из кабинета Бизнес.Ру.');
        }
        $base = 'https://check.business.ru/' . $integration . '/v5';
        $body = ['mark_code' => ['gs1m' => [base64_encode($code)]]];
        $cashbox = $this->p['group'] ?? '';
        if ($cashbox !== '') {
            if (!ctype_digit($cashbox) || (int)$cashbox < 1 || (string)(int)$cashbox !== $cashbox) {
                throw new RuntimeException('Проверьте числовой ID кассы Бизнес.Ру.');
            }
            $body['cashbox_id'] = (int)$cashbox;
        }
        $headers = $this->tokenHeaders($base . '/getToken', $auth);
        $res = $this->http->request($base . '/null/crpt/codes/check', $body, $headers);
        $report = TbankPiotResult::single($res['codesResponse']['codesResponse'] ?? null);
        $offline = $report['isCheckedOffline'] ?? null;
        $item = TbankPiotResult::item($report, $code, $offline);
        if (($item['isBlocked'] ?? null) !== false || !empty($res['error']) || !empty($report['errorDescription'])) {
            throw new RuntimeException(self::DENIED);
        }
        $limits = TbankPiotResult::restrictions($item);
        // Business.Ru returns observations rather than a verdict. A partial response cannot authorize sale.
        if (!$offline) {
            foreach (['found', 'valid', 'verified', 'utilised', 'realizable'] as $field) {
                if (!array_key_exists($field, $item)) {
                    throw new RuntimeException('Бизнес.Ру вернул неполные сведения о маркировке. Обратитесь к разработчику для проверки интеграции.');
                }
                if ($item[$field] !== true) {
                    throw new RuntimeException(self::DENIED);
                }
            }
            $groups = $item['groupIds'] ?? [];
            if (!is_array($groups) || !$groups) {
                throw new RuntimeException('Бизнес.Ру не вернул товарную группу для проверки условий продажи.');
            }
            // Group-specific restrictions from section 4 of the CRPT retail verification rules.
            $perishable = [8, 10, 13, 15, 17, 19, 20, 21, 22, 23, 26, 32, 33, 35, 37, 43, 45];
            if (array_intersect($perishable, $groups) && empty($item['expireDate'])) {
                throw new RuntimeException('Бизнес.Ру не вернул срок годности. Сверьте сведения о товаре по кассе.');
            }
            if (in_array(3, $groups, true) && empty($item['smp'])) {
                throw new RuntimeException('Бизнес.Ру не вернул минимальную цену табачной продукции.');
            }
        }
        return self::reportProof($report, $offline, $limits);
    }
}
