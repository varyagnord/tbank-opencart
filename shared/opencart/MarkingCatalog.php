<?php
namespace OpenCarter\Acquiring\Core;
use RuntimeException;
require_once dirname(__DIR__).(is_dir(dirname(__DIR__).'/Core') ? '/Core/' : '/core/').'MarkQuantity.php';

/** Catalog rules and order snapshots independent of the payment terminal. */
class MarkingCatalog
{
    protected static function markingColumn($name)
    {
        return is_string($name) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', $name)
            && preg_match('/marking|marked|chestny|chz|honest_sign|datamatrix|data_matrix|markirov/i', $name);
    }

    public static function catalogFlags($db)
    {
        $columns = $db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "product`")->rows;
        $flags = [];
        foreach ($columns as $c) {
            if (self::markingColumn($c['Field'])) {
                $flags[] = $c['Field'];
            }
        }
        return $flags;
    }

    protected static function norm($text)
    {
        return function_exists('mb_strtolower') ? mb_strtolower(trim($text), 'UTF-8') : strtolower(trim($text));
    }

    /** Preserve known paid lines after catalog changes and apply any newly required marking. */
    public static function forPaidOrder($db, array $products, array $profile, array $saved): array
    {
        try {
            $rules = self::classify($db, $products, $profile);
        } catch (\RuntimeException $error) {
            foreach ($products as $product) {
                if (!in_array($saved[$product['order_product_id']] ?? '', ['required', 'plain'], true)) {
                    throw $error;
                }
            }
            $rules = $saved;
        }
        foreach ($saved as $line => $rule) {
            if ($rule === 'required' || ($rule === 'plain' && ($rules[$line] ?? 'unknown') === 'unknown')) {
                $rules[$line] = $rule;
            }
        }
        return $rules;
    }

    /** Resolve current catalog rules for the given order products in batches. */
    public static function classify($db, array $products, array $p, array &$sources = [])
    {
        $ids = array_filter(array_map('intval', array_column($products, 'product_id')));
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_unique($ids));
        $attributes = $categories = [];
        $column = $p['column'] ?? '';
        if ($column !== '' && !in_array($column, self::catalogFlags($db), true)) {
            throw new RuntimeException('Выбранное поле маркировки удалено из каталога. Обновите источник в настройках.');
        }
        $field = $column !== '' ? ", `" . $column . "` AS mark_flag" : '';
        $existing = [];
        foreach ($db->query("SELECT product_id" . $field . " FROM `" . DB_PREFIX . "product` WHERE product_id IN ($in)")->rows as $product) {
            $existing[$product['product_id']] = true;
            if ($column !== '') {
                $attributes[$product['product_id']] = self::norm((string)$product['mark_flag']);
            }
        }
        if (!empty($p['attribute'])) {
            $source = $db->query("SELECT attribute_id FROM `" . DB_PREFIX . "attribute` WHERE attribute_id=" . (int)$p['attribute'])->row;
            if (!$source) {
                throw new RuntimeException('Выбранный атрибут удалён. Укажите актуальный источник маркировки.');
            }
            $rows = $db->query("SELECT product_id,text FROM `" . DB_PREFIX . "product_attribute` WHERE product_id IN ($in)"
                . " AND attribute_id=" . (int)$p['attribute'] . " AND language_id=" . (int)$p['language'])->rows;
            foreach ($rows as $r) {
                $attributes[$r['product_id']] = self::norm($r['text']);
            }
        }
        if (!empty($p['categories'])) {
            $groups = implode(',', array_map('intval', $p['categories']));
            $rows = $db->query("SELECT DISTINCT pc.product_id FROM `" . DB_PREFIX . "product_to_category` pc JOIN `"
                . DB_PREFIX . "category_path` cp ON cp.category_id=pc.category_id WHERE pc.product_id IN ($in) AND cp.path_id IN ($groups)")->rows;
            $categories = array_flip(array_column($rows, 'product_id'));
        }
        $marked = array_flip($p['marked'] ?? []);
        $plain = array_flip($p['plain'] ?? []);
        $map = [];
        foreach ($products as $row) {
            $id = (int)$row['product_id'];
            if (!isset($existing[$id])) {
                $map[(int)$row['order_product_id']] = 'unknown';
                continue;
            }
            $flag = !empty($p['default_plain']) ? 'plain' : 'unknown';
            $source = $flag === 'plain' ? 'default' : '';
            if (isset($attributes[$id]) && $attributes[$id] !== '') {
                $source = $column !== '' ? 'erp' : 'attribute';
                $flag = $attributes[$id] === self::norm($p['yes']) ? 'required'
                    : ($attributes[$id] === self::norm($p['no']) ? 'plain' : 'unknown');
            } elseif (isset($categories[$id])) {
                $flag = 'required';
                $source = 'category';
            }
            $line = (int)$row['order_product_id'];
            if (isset($marked[$id]) || isset($plain[$id])) {
                $flag = isset($marked[$id]) ? 'required' : 'plain';
                $source = 'manual';
            }
            $map[$line] = $flag;
            $sources[$line] = $source;
        }
        return $map;
    }

    public static function assertBasket(array $original, array $available, array $selected, array $rules)
    {
        $originalIds = array_column($original, null, 'order_product_id');
        $selectedById = array_column($selected, null, 'order_product_id');
        foreach ($rules as $id => $flag) {
            if ($flag === 'required' && !isset($originalIds[$id])) {
                throw new RuntimeException('В составе оплаты отсутствует маркируемая позиция заказа. Сверьте исходный чек и состав отгрузки.');
            }
        }
        foreach ($available as $row) {
            $id = $row['order_product_id'];
            if (empty($row['is_voucher']) && ($rules[$id] ?? 'unknown') !== 'plain'
                && (float)($selectedById[$id]['quantity'] ?? 0) !== (float)$row['quantity']) {
                throw new RuntimeException('Проверьте полное количество переданных единиц позиции «' . $row['name'] . '».');
            }
        }
    }

    public static function assertItems(array $items, array $rules, array $codes)
    {
        foreach ($items as $item) {
            if (!empty($item['is_voucher'])) {
                continue;
            }
            $id = $item['order_product_id'];
            $flag = $rules[$id] ?? 'unknown';
            if ($flag === 'unknown') {
                throw new RuntimeException('«' . $item['name'] . '» — укажите признак маркировки товара в настройках или каталоге и откройте заказ снова.');
            }
            $q = (float)$item['quantity'];
            $count = count($codes[$id]['codes'] ?? []);
            if (($flag === 'required' || $count > 0) && !MarkQuantity::matches($q, $codes[$id] ?? [])) {
                throw new RuntimeException('«' . $item['name'] . '» — требуется кодов: ' . (int)ceil($q) . ', отсканировано: ' . $count . '. Проверьте количество и дробную часть.');
            }
        }
    }
}
