<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__.'/Gtin.php';
require_once __DIR__.'/MarkQuantity.php';
require_once __DIR__.'/Ports.php';

/** Install only when the register handles the required industry attributes at registration. */
interface MarkedRegister
{
    public function productGtin($productId,$catalogCode);
    public function handlesIndustryDetails($group);
}

interface PrecheckedRegister extends MarkedRegister, MarkPermission
{
    public function verifyReturn(array $item,$code);
}

final class MarkedUnits
{
    public static function fingerprint($code)
    {
        return hash('sha256',Gtin::markIdentity($code));
    }

    /** Once submitted, an uncertain response is resolved by document ID. Never replay raw codes. */
    public static function redacted(array $items)
    {
        foreach ($items as $line=>$item) {
            foreach (($item['codes'] ?? []) as $code) {
                $items[$line]['units'][self::fingerprint($code)] = hash('sha256',$code);
            }
            unset($items[$line]['codes']);
        }
        return $items;
    }

    public static function scan($raw,$gtin)
    {
        if (!is_string($raw) || strlen($raw)>256) throw new \DomainException('Проверьте длину Data Matrix');
        $code = Gtin::scannerData($raw);
        if (!is_string($gtin) || Gtin::normalize($gtin)!==$gtin || Gtin::fromMark($code)!==$gtin
            || !preg_match('/^01[0-9]{14}21[!-~]{1,20}\x1d[!-~]+(?:\x1d[!-~]+)*$/D',$code)) {
            throw new \DomainException('Проверьте GTIN и полный код с разделителем GS');
        }
        return $code;
    }

    /** Keep order line indexes stable across discount splits, partial deliveries and returns. */
    public static function bind(array $items,array $scans,array $deliveries,$kind)
    {
        $known = [];
        foreach ($deliveries as $delivery) {
            foreach ($delivery['items'] as $id=>$item) {
                foreach (($item['units'] ?? []) as $serial=>$proof) $known[$serial] = [$id,$proof];
            }
        }
        $used = [];
        foreach ($items as $id=>$item) {
            if ($item['type']!=='marked' || $kind==='returnAdvance') continue;
            $raw = $scans[$id] ?? '';
            if (!is_string($raw)) throw new \DomainException('Проверьте формат кодов');
            $codes = preg_split('/\r\n|\n|\r/',rtrim($raw,"\r\n"));
            unset($scans[$id]);
            if (!MarkQuantity::matches($item['quantity'],['codes'=>$codes])) throw new \DomainException('Нужен один код на каждую единицу');
            foreach ($codes as $input) {
                $code = self::scan($input,$item['gtin'] ?? null);
                $identity = self::fingerprint($code);
                if (isset($used[$identity])) throw new \DomainException('Код отсканирован дважды');
                if ($kind==='return') {
                    if (($known[$identity] ?? null)!==[$id,hash('sha256',$code)]) throw new \DomainException('Нет такого кода в выданных товарах');
                } elseif ($kind!=='close' || isset($known[$identity])) throw new \DomainException('Код уже использован');
                $used[$identity] = true;
                $items[$id]['codes'][] = $code;
            }
        }
        foreach ($scans as $raw) if ($raw!=='') throw new \DomainException('Лишние коды маркировки');
        return $items;
    }

    public static function lines(array $items,$kind)
    {
        $lines = [];
        $seen = [];
        foreach ($items as $item) {
            if ($item['type']!=='marked') {
                if (isset($item['codes'])) throw new \DomainException('Лишние коды');
                $lines[] = $item;
                continue;
            }
            if (isset($item['code']) || empty($item['gtin']) || Gtin::normalize($item['gtin'])!==$item['gtin']) {
                throw new \DomainException('Проверьте карточку товара');
            }
            if (in_array($kind,['advance','returnAdvance'],true) && !isset($item['codes'])) {
                $lines[] = $item;
                continue;
            }
            if (!in_array($kind,['close','return'],true) || !MarkQuantity::matches($item['quantity'],$item)) {
                throw new \DomainException('Проверьте количество марок');
            }
            $codes = $item['codes'];
            unset($item['codes']);
            foreach ($codes as $code) {
                $identity = Gtin::markIdentity(self::scan($code,$item['gtin']));
                if (isset($seen[$identity])) throw new \DomainException('Код уже использован');
                $seen[$identity] = true;
                $lines[] = array_replace($item,['quantity'=>1,'code'=>$code]);
            }
        }
        return $lines;
    }
}
