<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__.'/Ports.php';
require_once __DIR__.'/MarkedUnits.php';

final class Money
{
    public static function minor($value)
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', (string)$value, $m)) {
            throw new \DomainException('Некорректная сумма');
        }
        return (int)$m[1]*100 + (int)str_pad($m[2] ?? '', 2, '0');
    }
}

final class ReceiptPlan
{
    public static function payments($amount, $offset)
    {
        if (!is_int($amount) || $amount < 1) throw new \DomainException('Сумма чека');
        return ['cashless'=>$offset ? 0 : $amount, 'prepayment'=>$offset ? $amount : 0];
    }

    /** Source quantities are immutable. References are stable line IDs, never product names. */
    public static function select(array $items, array $used, array $requested)
    {
        $result = [];
        foreach ($requested as $id=>$qty) {
            if (!isset($items[$id]) || !is_int($qty) || $qty < 1 || $qty + ($used[$id] ?? 0) > $items[$id]['quantity']) {
                throw new \DomainException('Проверьте остаток позиции');
            }
            $result[$id] = array_replace($items[$id], ['quantity'=>$qty]);
        }
        if (!$result) throw new \DomainException('Нет позиций');
        return $result;
    }

    public static function total(array $items, ?MarkPermission $permission = null, $returning = false)
    {
        $amount = 0;
        $seen = [];
        foreach ($items as $item) {
            if (!is_int($item['price']) || $item['price']<=0 || !is_int($item['quantity']) || $item['quantity']<1
                || trim($item['name'])==='') throw new \DomainException('Проверьте позиции');
            if (!empty($item['marked']) || isset($item['code'])) {
                $code = $item['code'] ?? '';
                if (!$permission || !is_string($code) || $code==='' || isset($seen[$code]) || $item['quantity']!==1
                    || ($returning ? !($permission instanceof PrecheckedRegister) || $permission->verifyReturn($item,$code)!==true
                        : $permission->verifySale($item,$code)!==true)) throw new \DomainException('Нет разрешения на продажу');
                $seen[$code] = true;
            }
            $amount += $item['price']*$item['quantity'];
        }
        self::payments($amount, false);
        return $amount;
    }
}

final class Reconciliation
{
    /** No state-changing dependencies. A repeated row is a discrepancy even when the amount agrees. */
    public static function compare(array $expected, array $reported)
    {
        $seen = [];
        $out = [];
        foreach ($reported as $row) {
            $id = $row['id'];
            if (!is_string($id) || $id==='' || !is_int($row['amount'])) throw new \DomainException('Строка реестра');
            $out[$id] = isset($seen[$id]) ? 'duplicate' : (!isset($expected[$id]) ? 'foreign' :
                ($expected[$id] === $row['amount'] ? 'matched' : 'mismatch'));
            $seen[$id] = true;
        }
        foreach ($expected as $id=>$amount) if (!isset($seen[$id])) $out[$id] = 'missing';
        return $out;
    }
}

final class BillingCycle
{
    /** The caller must persist a unique claim before dispatch. Never repeat an uncertain charge. */
    public static function run(SubscriptionProvider $bank, array $plan, $cycle, callable $claim)
    {
        if ($plan['mode']!=='merchant' || empty($plan['consent']) || !empty($plan['revoked'])
            || $plan['active']!==true || !is_int($cycle) || $cycle<1 || $cycle!==$plan['next']
            || !is_int($plan['amount']) || $plan['amount']<=0 || $plan['due']>time()
            || !$claim($plan['id'], $cycle)) throw new \DomainException('Списание недоступно');
        return $bank->chargeCycle($plan['id'], $plan['amount']);
    }
}

/** One policy for command dispatch and presentation. Values are remaining unit counts. */
final class Fulfilment
{
    public static function remaining(array $row)
    {
        $left = [];
        foreach ($row['items'] as $i=>$item) {
            $quantity = $item['quantity']-($row['delivered'][$i] ?? 0);
            if (($row['refund']['kind'] ?? '')==='returnAdvance') $quantity -= $row['refund']['items'][$i]['quantity'] ?? 0;
            if ($quantity<0) throw new \DomainException('Некорректный остаток товара');
            $left[$i] = $quantity;
        }
        return $left;
    }

    public static function actions(Provider $provider,array $row,array $grants)
    {
        $disabled = ['close'=>false,'capture'=>false,'refund'=>false];
        if (!empty($row['busy']) || empty($row['fingerprint']) || !empty($row['failure'])) return $disabled;
        foreach (($row['docs'] ?? []) as $doc) if ($doc['state']!=='registered') return $disabled;
        $canAdjust = ($row['verifiedMode'] ?? '')===$row['mode'];
        $phase = $row['phase'];
        return [
            'close'=>!empty($grants['close']) && $row['route']==='advance' &&
                $provider->services()->supports('fiscalSubmit') && isset($row['docs']['advance'])
                && in_array($phase,['paid','part_refunded'],true) && array_sum(self::remaining($row))>0,
            'capture'=>!empty($grants['capture']) && $canAdjust && !empty($row['hold'])
                && $provider->decision('capture',$phase)==='allowed',
            'refund'=>!empty($grants['refund']) && $canAdjust && empty($row['returned']) &&
                $provider->decision('refund',$phase)==='allowed'
        ];
    }

    public static function refundKind(array $row,array $selection,$scope)
    {
        if ($row['route']!=='advance') return 'return';
        $kinds = [];
        foreach ($selection as $i=>$qty) {
            $delivered = $row['delivered'][$i] ?? 0;
            $waiting = $row['items'][$i]['quantity']-$delivered;
            if ($scope==='delivered' || (!$waiting && $scope==='auto')) {
                if ($qty>$delivered) throw new \DomainException('Превышено количество переданных товаров');
                $kinds['return'] = true;
            } elseif ($scope==='waiting' || (!$delivered && $scope==='auto')) {
                if ($qty>$waiting) throw new \DomainException('Превышено количество непереданных товаров');
                $kinds['returnAdvance'] = true;
            } else throw new \DomainException('Уточните, возвращаете товар или предоплату');
        }
        if (count($kinds)!==1) throw new \DomainException('Разные способы расчёта в возврате');
        return key($kinds);
    }
}
