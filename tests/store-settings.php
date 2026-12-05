<?php
/** Run with PHP CLI: php tests/store-settings.php. No database or gateway required. */
require_once __DIR__ . '/../upload/system/library/tbank/TbankStoreSettings.php';
define('DB_PREFIX', 'qa_');

function expectSame($actual, $expected, $case) {
    if ($actual !== $expected) {
        throw new RuntimeException($case . ': unexpected result');
    }
}

class StoreFixtureDb {
    public $rows;
    public $reads = 0;
    public function escape($s) { return addslashes($s); }
    public function query($sql) {
        if (!preg_match("/WHERE `store_id` = '(\d+)' AND `code` = '([a-z_]+)'/", $sql, $m)) {
            throw new RuntimeException('Unexpected settings query');
        }
        ++$this->reads;
        $rows = [];
        foreach (($this->rows[(int)$m[1]][$m[2]] ?? []) as $key => $value) {
            $rows[] = ['key' => $key, 'value' => is_array($value) ? json_encode($value) : $value, 'serialized' => is_array($value)];
        }
        return (object)['rows' => $rows];
    }
}

class StoreFixtureConfig {
    private $values;
    public function __construct($active, $merged) { $this->values = ['config_store_id' => $active] + $merged; }
    public function has($key) { return array_key_exists($key, $this->values); }
    public function get($key) { return $this->values[$key] ?? null; }
}

foreach (['payment_tbank', 'tbank'] as $group) {
    $tid = $group . '_terminal_key';
    $pwd = $group . '_secret_key';
    $status = $group . '_status';
    $db = new StoreFixtureDb();
    $db->rows = [
        0 => [$group => [$tid => 'default', $pwd => 'default-password', $status => '1'], 'config' => ['config_complete_status' => [5, 6]]],
        1 => [$group => [$tid => 'own', $pwd => 'own-password'], 'config' => ['config_complete_status' => [7]]],
        2 => [$group => [$status => '0']],
        3 => [$group => [$tid => 'different']],
        4 => [$group => [$pwd => 'orphaned']],
        5 => [$group => [$tid => 'default']],
    ];
    $receipt = $group . '_activation_receipt';
    $db->rows[0][$group][$receipt] = 'parent-only';
    $db->rows[6][$group] = [$status => '1', $group . '_cron_token' => 'previously-configured'];
    $db->rows[7][$group] = $db->rows[6][$group] + [$receipt => ''];
    foreach ([0, 1, 2, 3, 4, 5] as $active) {
        $native = array_replace($db->rows[0][$group], $db->rows[$active][$group] ?? []);
        $settings = new TbankStoreSettings($db, new StoreFixtureConfig($active, $native + ['config_complete_status' => $active === 1 ? [7] : [5, 6]]), $group);
        expectSame($settings->value($group, 0, $pwd), 'default-password', 'Default terminal access on another hostname');
        expectSame($settings->value($group, 1, $pwd), 'own-password', 'Independent terminal on another hostname');
        expectSame($settings->value($group, 2, $pwd), 'default-password', 'Inherited terminal on another hostname');
        expectSame($settings->value($group, 2, $status), '0', 'Disabled store');
        expectSame($settings->value($group, 1, $status), '1', 'Inherited status');
        expectSame($settings->value($group, 3, $pwd), '', 'Different terminal without password');
        expectSame($settings->value($group, 4, $pwd), '', 'Password without terminal identity');
        expectSame($settings->value($group, 5, $pwd), 'default-password', 'Explicit matching terminal');
        expectSame($settings->value('config', 2, 'config_complete_status'), [5, 6], 'Inherited core array');
        expectSame($settings->value('config', 1, 'config_complete_status'), [7], 'Store-specific core array');
        expectSame($settings->secretForTerminal(1, 'other', ''), '', 'Editing terminal without new password');
        expectSame($settings->secretForTerminal(1, 'own', ''), 'own-password', 'Edit without changing terminal');
        expectSame($settings->secretForTerminal(1, 'other', 'new'), 'new', 'New submitted pair');
        expectSame($settings->inheritsCredentials(2), true, 'Keep a store linked to inherited password rotations');
        expectSame($settings->inheritsCredentials(1), false, 'Preserve an explicit local password');
        expectSame($settings->allowsNewPayment(6, 'existing.example'), true, 'Keep a pre-activation store running after a parent save');
        expectSame($settings->allowsNewPayment(7, 'new.example'), false, 'An explicit empty grant belongs to the new activation flow');
        expectSame($settings->allowsNewPayment(8, 'new.example'), false, 'A new store cannot inherit the parent domain grant');
        $before = $db->reads;
        $settings->value($group, 2, $pwd);
        expectSame($db->reads, $before, 'Per-request cache');
    }
}
echo "Store setting inheritance and terminal/password isolation passed.\n";
