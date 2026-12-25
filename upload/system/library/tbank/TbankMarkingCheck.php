<?php
require_once __DIR__ . '/TbankMarkingProviders.php';
require_once __DIR__ . '/Core/Gtin.php';

class TbankMarkingCheck
{
    const TTL = 300;

    private $profile;
    private $http;

    public function __construct(array $profile, $http = null)
    {
        $this->profile = $profile;
        $this->http = $http ?? new TbankMarkingHttp();
    }

    public static function validCode($code)
    {
        return is_string($code) && preg_match('/^[\x1D\x20-\x7E]{6,200}$/D', $code);
    }

    public function key($payment, $line, $code)
    {
        return hash('sha256', serialize([$this->profile, (string)$payment, (int)$line, $code]));
    }

    public function verify($code, array $previous, array &$auth, $unitPrice = null)
    {
        if (!self::validCode($code)) {
            throw new RuntimeException('Отсканируйте полный DataMatrix в английской раскладке. Разделитель GS нужно сохранить.');
        }
        $adapter = TbankMarkingProviders::create($this->profile, $this->http);
        if (empty($this->profile['login']) || empty($this->profile['password'])) {
            throw new RuntimeException('Укажите доступы кассы в настройках маркировки этой витрины.');
        }
        return $adapter->verify($code, $previous, $auth, $unitPrice);
    }

    public function attach(array &$receipt, array $marking, array $checks, $payment, $mode = 'scan')
    {
        // A delegated receipt still has to contain exactly the codes scanned for the selected items.
        $atRegistration = $mode === 'registration';
        $verified = [];
        $identities = [];
        foreach ($marking as $line => $entry) {
            foreach ($entry['codes'] as $code) {
                $key = $this->key($payment, $line, $code);
                $saved = $checks[$key] ?? [];
                if (!self::validCode($code) || isset($verified[$code]) || (!$atRegistration && (empty($saved['sector']) || $saved['expires'] <= time()))) {
                    throw new RuntimeException('Для каждого кода нужна действующая проверка кассы. Проверьте коды ещё раз.');
                }
                $identity = \OpenCarter\Acquiring\Core\Gtin::markIdentity($code);
                if (isset($identities[$identity])) throw new RuntimeException('Код отсканирован дважды.');
                $identities[$identity] = true;
                $verified[$code] = $saved;
            }
        }
        foreach ($receipt['Items'] as &$item) {
            if (isset($item['MarkCode'])) {
                $code = $item['MarkCode']['Value'];
                if (!isset($verified[$code])) {
                    throw new RuntimeException('Код в чеке отличается от проверенного. Откройте заказ снова.');
                }
                $item['PaymentObject'] = in_array($item['PaymentObject'] ?? '', ['excise','excisable_goods_with_marking_code','excisable_goods_without_marking_code'], true)
                    ? 'excisable_goods_with_marking_code' : 'goods_with_marking_code';
                if ($atRegistration) {
                    if (!empty($item['SectoralItemProps'])) {
                        throw new RuntimeException('В маркированной строке уже есть отраслевые реквизиты. Сверьте исходный чек перед проверкой кассой при регистрации.');
                    }
                    unset($verified[$code]);
                    continue;
                }
                $proof = $verified[$code];
                // A discount split can move the last kopek to a different unit. Ask the same cashbox
                // for a decision on the price actually going to the bank before attaching its proof.
                if (isset($proof['checked_price']) && $proof['checked_price'] !== $item['Price']) {
                    $auth = [];
                    $proof = $this->verify($code, [], $auth, $item['Price']);
                }
                if ((isset($proof['valid_until']) && $proof['valid_until'] <= time())
                    || (isset($proof['exact_price']) && $item['Price'] !== $proof['exact_price'])
                    || $item['Price'] < ($proof['minimum_price'] ?? 0)) {
                    throw new RuntimeException('Проверьте срок годности и цену маркированной единицы с учётом скидок.');
                }
                $item['SectoralItemProps'] = [$proof['sector']];
                unset($verified[$code]);
            }
        }
        if ($verified) {
            throw new RuntimeException('В чеке отсутствует проверенная маркированная единица. Проверьте состав чека.');
        }
    }
}
