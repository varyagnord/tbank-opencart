<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__.'/Commerce.php';

/** Validate shop data before credentials or codes leave the server. Money remains in minor units. */
final class FiscalPlan
{
    public static function prepare(array $sale,$kind,$group,$permission)
    {
        if (($sale['group'] ?? null)!==$group || !in_array($kind,['sale','advance','close','return','returnAdvance'],true)
            || !filter_var($sale['email'],FILTER_VALIDATE_EMAIL) || !filter_var($sale['site'],FILTER_VALIDATE_URL)
            || strpos($sale['site'],'https://')!==0 || parse_url($sale['site'],PHP_URL_USER)!==null
            || !in_array($sale['tax'],['osn','usn_income','usn_income_outcome','esn','patent'],true)
            || !is_int($sale['timezone']) || $sale['timezone']<1 || $sale['timezone']>11) {
            throw new \DomainException('Проверьте реквизиты кассы и чека');
        }
        $items = MarkedUnits::lines($sale['items'],$kind);
        $advance = in_array($kind,['advance','returnAdvance'],true);
        $return = in_array($kind,['return','returnAdvance'],true);
        $types = ['goods'=>1,'service'=>4,'work'=>3,'marked'=>32];
        $amounts = [];
        foreach ($items as $index=>$item) {
            if (!isset($types[$item['type']]) || !in_array($item['vat'],['none','vat0','vat5','vat7','vat10','vat22'],true)
                || !is_string($item['name']) || !preg_match('/^[^\x00-\x1f]{1,128}$/uD',$item['name'])
                || isset($item['code']) && $item['type']!=='marked') throw new \DomainException('Проверьте состав чека');
            if ($item['type']==='marked' && (!($permission instanceof PrecheckedRegister)
                || !$permission->handlesIndustryDetails($group))) throw new \DomainException('Подключите проверку маркировки');
            $items[$index]['object'] = isset($item['code']) ? 33 : $types[$item['type']];
            $amounts[] = array_intersect_key($item,['name'=>true,'price'=>true,'quantity'=>true]);
        }
        if (ReceiptPlan::total($amounts)!==$sale['amount']) throw new \DomainException('Состав чека изменился');
        foreach ($items as $index=>$item) {
            if (!isset($item['code'])) continue;
            $code = $item['code'];
            if ($return) {
                if ($permission->verifyReturn($item,$code)!==true) throw new \DomainException('Проверьте код возврата');
            } else {
                if (!($permission instanceof IndustryProof) || $permission->verifySale($item,$code)!==true) {
                    throw new \DomainException('Касса не подтвердила продажу');
                }
                $items[$index]['sector'] = $permission->sectorFor($item,$code);
            }
        }
        return ['items'=>$items,'advance'=>$advance,'refund'=>$return,'offset'=>$kind==='close','total'=>$sale['amount']];
    }
}

interface IndustryProof extends PrecheckedRegister
{
    public function sectorFor(array $item,$code);
}

interface RegisterSession { public function authenticate(); }

interface TrackedReceipt extends ReceiptComposer, FiscalSubmitter, FiscalLookup
{
    public function label();
}

final class ReceiptPending extends \DomainException {}

/** Persist the intent first. Only the creator may attempt submission. */
final class FiscalWorkflow
{
    const REVIEW_AFTER = 1800;

    public static function process(CommerceServices $services,array &$row,$kind,array $sale,$slot,callable $persist,callable $check,$manual='')
    {
        $composer=$services->port('receiptComposer');
        if ($row['group']!==$composer->group()) throw new \DomainException('Подключите исходную кассу');
        $old=$row['docs'][$slot] ?? [];
        if (($old['state'] ?? '')==='registered') return;
        $key=$row['ref'].$slot;
        if (!$old) {
            $check();
            $station=$services->supports('marking') ? $services->port('marking') : null;
            $body=$composer->compose($sale,$kind,$station);
            if ($composer instanceof RegisterSession) $composer->authenticate();
            $row['settled']=false;
            $row['docs'][$slot]=['state'=>'pending','started'=>time()];
            if ($composer instanceof TrackedReceipt) $row['docs'][$slot]['tracked']=true;
            $persist($row,'receipt_queued');
            $proof=$services->port('fiscalSubmit')->submit($key,$body);
        } elseif ($composer instanceof TrackedReceipt) {
            $reference=$old['reference'] ?? $manual;
            if ($reference==='') throw new \DomainException('Уточните идентификатор чека в кассе. Не повторяйте продажу.');
            $proof=$services->port('fiscalStatus')->lookup($key,$reference,$kind,$sale['amount']);
            if (empty($old['reference']) && $proof['state']!=='registered') throw new \DomainException('Регистрация документа пока не подтверждена');
        } else {
            $proof=$services->port('fiscalStatus')->status($key);
        }
        if (!in_array($proof['state'] ?? '',['pending','registered','failed'],true)) throw new \DomainException('Неизвестный ответ кассы');
        $proof['started']=$row['docs'][$slot]['started'] ?? time();
        if ($proof['state']==='pending' && !empty($proof['reference'])) unset($row['failure']);
        if ($proof['state']==='failed' || ($proof['state']==='pending' && time()-$proof['started']>=self::REVIEW_AFTER)) {
            $row['receiptReview']=$slot;
            $row['docs'][$slot]=$proof;
            $persist($row,'receipt_review');
            throw new \DomainException($proof['state']==='failed' ? 'Касса отклонила чек. Сверьте причину у оператора.'
                : 'Касса не подтвердила чек за 30 минут. Проверьте документ у оператора и обновите статус.');
        }
        if (($row['receiptReview'] ?? null)===$slot) unset($row['receiptReview']);
        $row['docs'][$slot]=$proof;
        $persist($row,'receipt_'.$proof['state']);
        if ($proof['state']!=='registered') throw new ReceiptPending('Ожидаем подтверждение кассы');
    }
}
