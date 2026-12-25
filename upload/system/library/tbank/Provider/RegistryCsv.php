<?php
namespace OpenCarter\Tbank\Provider;
use OpenCarter\Acquiring\Core;
require_once dirname(__DIR__).'/Core/Commerce.php';

final class RegistryCsv implements Core\SettlementReader
{
    /** Explicit interchange format. Never guess column positions or amount units. */
    public function settlements($source)
    {
        if (!is_resource($source) || fgetcsv($source,4096,';','"','\\')!==['PaymentId','AmountRUB','Type']) {
            throw new \DomainException('Ожидаются PaymentId, AmountRUB, Type');
        }
        $rows = [];
        while (($row = fgetcsv($source,4096,';','"','\\'))!==false) {
            if (count($row)!==3 || !preg_match('/^[0-9]{1,32}$/D',$row[0]) ||
                !in_array($row[2],['payment','refund'],true) || count($rows)>=50000) {
                throw new \DomainException('Проверьте строку '.(count($rows)+2));
            }
            $rows[] = ['id'=>$row[0].'/'.$row[2],'amount'=>Core\Money::minor(str_replace(',','.',$row[1]))];
        }
        return $rows;
    }
}
