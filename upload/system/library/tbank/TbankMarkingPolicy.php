<?php

require_once __DIR__ . '/TbankMarkingCredentials.php';
require_once __DIR__ . '/TbankMarkingProviders.php';

class TbankMarkingPolicy
{
    public static function local($db, $store, $key, $openSecret = true)
    {
        $row = $db->query("SELECT value FROM `" . DB_PREFIX . "setting` WHERE store_id=" . (int)$store
            . " AND `key`='" . $db->escape($key) . "' LIMIT 1")->row;
        return self::decode($row['value'] ?? '', $store, $openSecret);
    }

    public static function decode($json, $store, $openSecret = true)
    {
        if ($json === '') {
            return [];
        }
        $profile = json_decode($json, true);
        if (!is_array($profile)) {
            throw new RuntimeException('Настройки маркировки повреждены. Проверьте настройки выбранной витрины.');
        }
        foreach (['marked', 'plain', 'categories'] as $field) {
            if (isset($profile[$field])) {
                if (!is_array($profile[$field])) {
                    throw new RuntimeException('Настройки маркировки повреждены. Проверьте списки товаров и категорий.');
                }
                $profile[$field] = self::ids($profile[$field]);
            }
        }
        foreach (['mode', 'provider', 'column', 'yes', 'no', 'login', 'cipher', 'group', 'integration'] as $field) {
            if (isset($profile[$field]) && !is_string($profile[$field])) {
                throw new RuntimeException('Настройки маркировки повреждены. Проверьте источник признака и реквизиты кассы.');
            }
        }
        if ($openSecret && ($profile['mode'] ?? 'scan') !== 'registration' && !empty($profile['cipher'])) {
            $profile['password'] = TbankMarkingCredentials::open($profile['cipher'], $store);
        }
        return $profile;
    }

    /** Identifiers must be discovered in OpenCart's own schema and have a marking-related name. */
    private static function markingColumn($name)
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

    private static function ids($raw)
    {
        if (!is_array($raw) && !is_string($raw)) {
            throw new RuntimeException('Проверьте список ID товаров и категорий.');
        }
        $values = is_array($raw) ? $raw : preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        $ids = [];
        foreach ($values as $v) {
            if (!is_scalar($v) || !ctype_digit((string)$v) || (int)$v < 1 || (int)$v > 2147483647) {
                throw new RuntimeException('В списке товаров допускаются только положительные ID через пробел или запятую.');
            }
            $ids[(int)$v] = (int)$v;
        }
        return array_values($ids);
    }

    // A site operator records a connection only after testing SendClosingReceipt in both directions.
    // These are installation settings, outside the OpenCart form and its request parameters.
    public static function registration($store, $terminal, $environment)
    {
        if (!defined('TBANK_VERIFIED_MARKING_REGISTRATIONS') || !is_string(TBANK_VERIFIED_MARKING_REGISTRATIONS) || $terminal === ''
            || !in_array($environment, ['', 'production_tinkoff'], true)) {
            return [];
        }
        $records = json_decode(TBANK_VERIFIED_MARKING_REGISTRATIONS, true);
        $record = $records[(int)$store][$terminal] ?? [];
        if (!is_array($record) || !is_string($record['provider'] ?? null)
            || !array_key_exists($record['provider'], TbankMarkingProviders::NAMES)
            || !is_string($record['allowed_test'] ?? null) || trim($record['allowed_test']) === ''
            || !is_string($record['denied_test'] ?? null) || trim($record['denied_test']) === ''
            || $record['allowed_test'] === $record['denied_test']
            || !is_string($record['denied_code'] ?? null) || !preg_match('/^[1-9][0-9]{0,9}$/D', $record['denied_code'])
            || !is_string($record['denied_message'] ?? null) || trim($record['denied_message']) === '') {
            return [];
        }
        $record['binding'] = hash('sha256', serialize([(int)$store, $terminal, $record['provider'],
            $record['allowed_test'], $record['denied_test'], $record['denied_code'], $record['denied_message']]));
        return $record;
    }

    public static function mode(array $profile, array $registration)
    {
        $mode = $profile['mode'] ?? 'scan';
        if ($mode === 'registration' && (!$registration || ($registration['binding'] ?? '') !== ($profile['registration_binding'] ?? null))) {
            throw new RuntimeException('Для этой витрины и терминала проверка при регистрации чека не подтверждена. Откройте настройки маркировки и выберите проверку при сканировании.');
        }
        if (!in_array($mode, ['scan', 'registration'], true)) {
            throw new RuntimeException('Выберите способ проверки DataMatrix в настройках маркировки.');
        }
        return $mode;
    }

    public static function readiness(array $profile, array $registration, $ffd, $itemized, $paymentMethod, $closingMode): array
    {
        $issues = [];
        if ($ffd !== '1.2' || !$itemized || !TbankReceiptBuilder::isPrepaymentMethod((string)$paymentMethod) || $closingMode === 'disabled') {
            $issues[] = 'Для маркировки нужны ФФД 1.2, позиции чека, предоплата и включённый закрывающий чек.';
        }
        try {
            if (self::mode($profile, $registration) === 'scan') {
                $provider = $profile['provider'] ?? '';
                if (!array_key_exists($provider, TbankMarkingProviders::ADAPTERS)) {
                    $issues[] = 'Выберите кассу с доступной предварительной проверкой DataMatrix.';
                } elseif (empty($profile['login']) || empty($profile['password'])
                    || ($provider === 'atol' && empty($profile['group']))
                    || ($provider === 'business' && empty($profile['integration']))) {
                    $issues[] = 'Заполните обязательные реквизиты кассы.';
                }
            }
        } catch (\RuntimeException $error) {
            $issues[] = $error->getMessage();
        }
        return $issues;
    }

    public static function form(array $in, array $old, array $registration = [])
    {
        $p = ['mode' => $in['mode'] ?? ($old['mode'] ?? 'scan')];
        if ($p['mode'] === 'registration') {
            $p['registration_binding'] = $in['registration_binding'] ?? ($old['registration_binding'] ?? null);
            // Hidden scan credentials belong to their original provider.
            foreach (['provider','login','group','integration','inn'] as $key) {
                $in[$key] = $old[$key] ?? '';
            }
            unset($in['password']);
        }
        self::mode($p, $registration);
        foreach (['provider','login','group','integration','inn','yes','no'] as $k) {
            if (isset($in[$k]) && !is_string($in[$k])) {
                throw new RuntimeException('Проверьте поля настройки маркировки.');
            }
            $p[$k] = trim(html_entity_decode($in[$k] ?? '', ENT_QUOTES, 'UTF-8'));
        }
        if ($p['provider'] !== '' && !array_key_exists($p['provider'], TbankMarkingProviders::NAMES)) {
            throw new RuntimeException('Выберите кассу из списка.');
        }
        if ($p['provider'] === 'business') {
            if ($p['integration'] !== '' && !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $p['integration'])) {
                throw new RuntimeException('Идентификатор интеграции Бизнес.Ру может содержать латинские буквы, цифры, дефис и подчёркивание.');
            }
            if ($p['group'] !== '' && (!ctype_digit($p['group']) || (int)$p['group'] < 1 || (string)(int)$p['group'] !== $p['group'])) {
                throw new RuntimeException('Проверьте числовой ID кассы Бизнес.Ру.');
            }
        }
        if (isset($in['attribute']) && !is_scalar($in['attribute'])) {
            throw new RuntimeException('Выберите источник маркировки из списка.');
        }
        $source = (string)($in['attribute'] ?? 0);
        $p['column'] = self::markingColumn($source) ? $source : '';
        if ($p['column'] === '' && !ctype_digit($source)) {
            throw new RuntimeException('Выберите существующий признак маркировки из каталога.');
        }
        $p['attribute'] = $p['column'] === '' ? (int)$source : 0;
        $p['language'] = max(1, (int)($in['language'] ?? 1));
        $p['categories'] = self::ids($in['categories'] ?? []);
        $p['marked'] = self::ids($in['marked'] ?? '');
        $p['plain'] = self::ids($in['plain'] ?? '');
        $p['gtin_required'] = !empty($in['gtin_required']);
        $p['default_plain'] = !empty($in['default_plain']);
        if (array_intersect($p['marked'], $p['plain'])) {
            throw new RuntimeException('Один товар отмечен одновременно с маркировкой и без неё. Уберите его из одного списка.');
        }
        if (($p['attribute'] || $p['column']) && ($p['yes'] === '' || $p['no'] === '' || self::norm($p['yes']) === self::norm($p['no']))) {
            throw new RuntimeException('Укажите два разных значения атрибута для товаров с маркировкой и без неё.');
        }
        if (isset($in['password']) && !is_string($in['password'])) {
            throw new RuntimeException('Проверьте пароль кассы.');
        }
        $pw = html_entity_decode($in['password'] ?? '', ENT_QUOTES, 'UTF-8');
        $same = $p['provider'] === ($old['provider'] ?? '') && $p['login'] === ($old['login'] ?? '')
            && $p['integration'] === ($old['integration'] ?? '') && $p['inn'] === ($old['inn'] ?? '') && $p['group'] === ($old['group'] ?? '');
        $p['password'] = $pw !== '' ? $pw : ($same ? ($old['password'] ?? '') : '');
        if ($same && $pw === '' && isset($old['cipher'])) {
            $p['cipher'] = $old['cipher'];
        }
        if ($p['provider'] === 'cloud' && $p['inn'] !== '' && !preg_match('/^(?:\d{10}|\d{12})$/D', $p['inn'])) {
            throw new RuntimeException('Проверьте ИНН владельца кассы. Нужно 10 или 12 цифр.');
        }
        return $p;
    }

    public static function validateCatalog($db, $store, array $p)
    {
        if (!empty($p['column']) && !in_array($p['column'], self::catalogFlags($db), true)) {
            throw new RuntimeException('Поле маркировки отсутствует в каталоге этой установки OpenCart.');
        }
        if (!empty($p['attribute']) && !$db->query("SELECT attribute_id FROM `" . DB_PREFIX . "attribute` WHERE attribute_id=" . (int)$p['attribute'])->num_rows) {
            throw new RuntimeException('Выбранный атрибут удалён. Укажите актуальный источник маркировки.');
        }
        $productIds = array_merge($p['marked'] ?? [], $p['plain'] ?? []);
        foreach (array_chunk($productIds, 500) as $ids) {
            $found = $db->query("SELECT product_id FROM `" . DB_PREFIX . "product_to_store` WHERE store_id=" . (int)$store
                . " AND product_id IN (" . implode(',', $ids) . ")")->rows;
            $missing = array_diff($ids, array_column($found, 'product_id'));
            if ($missing) {
                throw new RuntimeException('На выбранной витрине не найдены товары с ID ' . implode(', ', array_slice($missing, 0, 10)) . '. Исправьте список.');
            }
        }
    }

    public static function encode(array $profile, $store)
    {
        if (!empty($profile['password']) && empty($profile['cipher'])) {
            $profile['cipher'] = TbankMarkingCredentials::seal($profile['password'], $store);
        }
        unset($profile['password']);
        $json = json_encode($profile, JSON_UNESCAPED_UNICODE);
        if ($json !== false && strlen($json) > 65535) {
            throw new RuntimeException('Список отдельных товаров слишком велик. Для массовой настройки выберите категорию или используйте атрибут каталога.');
        }
        if ($json === false) {
            throw new RuntimeException('Не удалось сохранить настройки маркировки. Проверьте кодировку полей.');
        }
        return $json;
    }

    private static function norm($text)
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
            if (($flag === 'required' || $count > 0) && ($count !== (int)ceil($q) || ($q != floor($q)
                && ($q >= 1 || empty($codes[$id]['denominator']) || empty($codes[$id]['numerator'])
                    || abs($codes[$id]['numerator'] / $codes[$id]['denominator'] - $q) > 0.00001)))) {
                throw new RuntimeException('«' . $item['name'] . '» — требуется кодов: ' . (int)ceil($q) . ', отсканировано: ' . $count . '. Проверьте количество и дробную часть.');
            }
        }
    }
}
