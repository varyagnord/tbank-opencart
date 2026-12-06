<?php

require_once __DIR__ . '/TbankGtin.php';

/** Read familiar OpenCart barcode fields without assuming an ERP's private schema. */
final class TbankCatalogGtins
{
    public static function forOrder($db, array $products, array $snapshot = []): array
    {
        $result = [];
        $remaining = [];
        foreach ($products as $row) {
            $line = (int)$row['order_product_id'];
            $frozen = $snapshot[$line] ?? '';
            if (is_string($frozen) && $frozen !== '' && TbankGtin::normalize($frozen) === $frozen) {
                $result[$line] = ['gtin' => $frozen];
            } else {
                $remaining[$line] = (int)$row['product_id'];
            }
        }
        if (!$remaining) {
            return $result;
        }
        $columns = $db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "product`")->rows;
        $fields = array_values(array_intersect(['gtin', 'ean', 'upc', 'jan'], array_column($columns, 'Field')));
        if (!$fields) {
            return $result;
        }
        $ids = implode(',', array_unique($remaining));
        $rows = $db->query("SELECT product_id, `" . implode('`, `', $fields) . "` FROM `" . DB_PREFIX
            . "product` WHERE product_id IN (" . $ids . ")")->rows;
        $byProduct = array_column($rows, null, 'product_id');
        foreach ($remaining as $line => $productId) {
            $result[$line] = self::resolve($byProduct[$productId] ?? [], $fields);
        }
        return $result;
    }

    private static function resolve(array $row, array $fields): array
    {
        $known = [];
        foreach ($fields as $field) {
            $value = trim((string)($row[$field] ?? ''));
            if ($value === '') {
                continue;
            }
            $normalized = TbankGtin::normalize($value);
            if ($normalized === null) {
                return ['problem' => 'Проверьте длину и контрольную цифру штрихкода в карточке товара.'];
            }
            $known[$normalized] = $normalized;
        }
        if (count($known) > 1) {
            return ['problem' => 'В карточке товара заданы разные GTIN. Оставьте код нужной упаковки или приведите поля к одному товару.'];
        }
        return $known ? ['gtin' => reset($known)] : [];
    }

    public static function identity(array $gtins, int $lineId, bool $required): array
    {
        $entry = $gtins[$lineId] ?? [];
        return $entry || !$required ? $entry : [
            'problem' => 'Заполните GTIN, EAN, UPC или JAN в карточке товара и откройте заказ снова.',
        ];
    }
}
