<?php
/** OpenCart overlays store-specific settings on store 0. Credentials also need a matching terminal. */
final class TbankStoreSettings
{
    private $db;
    private $config;
    private $module;
    private $raw = [];
    private $effective = [];

    public function __construct($db, $config, string $module)
    {
        $this->db = $db;
        $this->config = $config;
        $this->module = $module;
    }

    private function read(string $group, int $storeId): array
    {
        if (!isset($this->raw[$group][$storeId])) {
            $values = [];
            $query = $this->db->query(
                "SELECT `key`, `value`, `serialized` FROM `" . DB_PREFIX . "setting` " .
                "WHERE `store_id` = '" . $storeId . "' AND `code` = '" . $this->db->escape($group) . "'"
            );
            foreach ($query->rows as $row) {
                // All supported OpenCart generations store array settings as JSON.
                $values[$row['key']] = $row['serialized'] ? json_decode($row['value'], true) : $row['value'];
            }
            $this->raw[$group][$storeId] = $values;
        }
        return $this->raw[$group][$storeId];
    }

    public static function mergePayment(string $module, array $base, array $local): array
    {
        $terminal = $module . '_terminal_key';
        $secret = $module . '_secret_key';
        $values = array_replace($base, $local);
        $localTerminal = trim((string)($local[$terminal] ?? ''));
        $baseTerminal = trim((string)($base[$terminal] ?? ''));
        if (array_key_exists($secret, $local) && $localTerminal === '') {
            // An orphaned secret cannot be attributed to the inherited terminal.
            $values[$terminal] = $localTerminal;
            $values[$secret] = '';
        } elseif (array_key_exists($terminal, $local) && $localTerminal !== $baseTerminal && !array_key_exists($secret, $local)) {
            $values[$secret] = '';
        }
        return $values;
    }

    public function value(string $group, int $storeId, string $key, $default = null)
    {
        // Store 0 on its own host already has the core's runtime defaults in Config.
        if ($storeId === 0 && (int)$this->config->get('config_store_id') === 0) {
            return $this->config->has($key) ? $this->config->get($key) : $default;
        }
        if (!isset($this->effective[$group][$storeId])) {
            $base = $this->read($group, 0);
            $local = $storeId > 0 ? $this->read($group, $storeId) : [];
            $this->effective[$group][$storeId] = $group === $this->module
                ? self::mergePayment($group, $base, $local)
                : array_replace($base, $local);
        }
        return $this->effective[$group][$storeId][$key] ?? $default;
    }

    const HISTORY_GROUP = 'payment_tbank_history';

    private static function terminalKey(string $terminal): string
    {
        return self::HISTORY_GROUP . '_' . substr(hash('sha256', $terminal), 0, 40);
    }

    /** Active credentials can be used without giving callers access to another store's settings. */
    public function gatewayOptions(int $storeId, ?string $paymentTerminal = null): array
    {
        $active = trim((string)$this->value($this->module, $storeId, $this->module . '_terminal_key', ''));
        if ($paymentTerminal !== null && ($paymentTerminal === '' || !hash_equals($active, $paymentTerminal))) {
            $local = $this->read(self::HISTORY_GROUP, $storeId);
            $options = self::archivedOptions($local, $storeId, $paymentTerminal);
            if (!$options && $storeId > 0) {
                // A former default terminal may have been used by this child before either store changed its settings.
                $options = self::archivedOptions($this->read(self::HISTORY_GROUP, 0), 0, $paymentTerminal);
            }
            return $options;
        }

        $options = ['terminal_key' => $active];
        foreach (['secret_key', 'environment', 'custom_api_url', 'ssl_mode', 'custom_pem_path'] as $name) {
            $options[$name] = trim((string)$this->value($this->module, $storeId, $this->module . '_' . $name, ''));
        }
        return $active && $options['secret_key'] !== '' ? $options : [];
    }

    public static function archivedOptions(array $settings, int $storeId, string $terminal): array
    {
        $key = self::terminalKey($terminal);
        $encoded = $settings[$key] ?? '';
        if (!is_string($encoded) || $encoded === '' || $terminal === '') {
            return [];
        }
        require_once __DIR__ . '/TbankMarkingCredentials.php';
        $plain = TbankMarkingCredentials::open($encoded, $storeId, self::HISTORY_GROUP);
        $options = json_decode($plain, true);
        return is_array($options) && ($options['terminal_key'] ?? '') === $terminal && !empty($options['secret_key']) ? $options : [];
    }

    public function retainTerminal(int $storeId, array $options): void
    {
        $terminal = $options['terminal_key'] ?? '';
        if ($terminal === '' || empty($options['secret_key'])) {
            return;
        }

        $previous = self::archivedOptions($this->read(self::HISTORY_GROUP, $storeId), $storeId, $terminal);
        if ($previous && !hash_equals($previous['secret_key'], $options['secret_key'])) {
            $this->retainLegacyLinkKey($storeId, $previous['secret_key']);
        }
        $this->writeHistory($storeId, self::terminalKey($terminal), $options);
    }

    public function retainLegacyLinkKey(int $storeId, string $secret): void
    {
        if ($secret !== '') {
            $key = self::HISTORY_GROUP . '_link_' . substr(hash('sha256', $secret), 0, 40);
            $this->writeHistory($storeId, $key, ['secret_key' => $secret]);
        }
    }

    private function writeHistory(int $storeId, string $key, array $options): void
    {
        require_once __DIR__ . '/TbankMarkingCredentials.php';
        $json = json_encode($options);
        if ($json === false) {
            throw new \RuntimeException('Проверьте кодировку реквизитов прежнего терминала.');
        }
        $encoded = TbankMarkingCredentials::seal($json, $storeId, self::HISTORY_GROUP);
        $group = self::HISTORY_GROUP;
        $where = " WHERE store_id=" . $storeId . " AND code='" . $group . "' AND `key`='" . $key . "'";
        $lock = substr(hash('sha256', DB_PREFIX . ':' . $storeId . ':' . $key), 0, 48);
        $acquired = $this->db->query("SELECT GET_LOCK('" . $lock . "', 5) AS acquired")->row;
        if (empty($acquired['acquired'])) {
            throw new \RuntimeException('Обновление архива терминалов уже выполняется. Повторите сохранение.');
        }
        try {
            $table = "`" . DB_PREFIX . "setting`";
            $value = $this->db->escape($encoded);
            if ($this->db->query("SELECT setting_id FROM " . $table . $where . " LIMIT 1")->row) {
                $this->db->query("UPDATE " . $table . " SET `value`='" . $value . "', serialized=0" . $where);
            } else {
                $this->db->query("INSERT INTO " . $table . " SET store_id=" . $storeId . ", code='" . $group
                    . "', `key`='" . $key . "', `value`='" . $value . "', serialized=0");
            }
            unset($this->raw[$group][$storeId]);
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . $lock . "')");
        }
    }

    /** Older links were signed with the terminal password. Keep them valid across key rotations. */
    public function legacyLinkKeys(int $storeId): array
    {
        $keys = [(string)$this->value($this->module, $storeId, $this->module . '_secret_key', '')];
        require_once __DIR__ . '/TbankMarkingCredentials.php';
        foreach (array_unique([$storeId, 0]) as $scope) {
            foreach ($this->read(self::HISTORY_GROUP, $scope) as $encrypted) {
                try {
                    $stored = json_decode(TbankMarkingCredentials::open($encrypted, $scope, self::HISTORY_GROUP), true);
                    if (!empty($stored['secret_key'])) {
                        $keys[] = (string)$stored['secret_key'];
                    }
                } catch (\RuntimeException $error) {
                    // A missing archive key must not prevent servicing links signed with available credentials.
                }
            }
        }
        return array_unique($keys);
    }

    /** A zero rate signals a missing or invalid currency configuration. */
    public static function bankRate($currency, string $source): float
    {
        if (in_array($source, ['RUB', 'RUR'], true)) {
            return 1.0;
        }
        if (!$currency || !$currency->has($source)) {
            return 0.0;
        }
        $target = $currency->has('RUB') ? 'RUB' : ($currency->has('RUR') ? 'RUR' : '');
        if ($target === '' || (float)$currency->getValue($source) <= 0 || (float)$currency->getValue($target) <= 0) {
            return 0.0;
        }
        $rate = (float)$currency->convert(1.0, $source, $target);
        return is_finite($rate) && $rate > 0 ? $rate : 0.0;
    }

    /** Local gate for starting a new payment; callbacks and servicing past orders stay independent. */
    public function allowsNewPayment(int $storeId, string $host): bool
    {
        $key = $this->module . '_activation_receipt';
        $receipt = $this->value($this->module, $storeId, $key);
        // A store configured before 3.13 keeps taking payments until its next settings save.
        if ($receipt === null) {
            return true;
        }
        if ($storeId > 0) {
            $local = $this->read($this->module, $storeId);
            if (!array_key_exists($key, $local) && !empty($local[$this->module . '_status'])
                && !empty($local[$this->module . '_cron_token'])) {
                return true;
            }
        }
        require_once __DIR__ . '/TbankActivation.php';
        $terminal = $this->value($this->module, $storeId, $this->module . '_terminal_key', '');
        $env = $this->value($this->module, $storeId, $this->module . '_environment', '');
        $custom = $this->value($this->module, $storeId, $this->module . '_custom_api_url', '');
        return TbankActivation::isTest($terminal, $env, $custom)
            || TbankActivation::validReceipt($receipt, TbankActivation::domain($host));
    }

    public function inheritsCredentials(int $storeId): bool
    {
        $local = $this->read($this->module, $storeId);
        return !array_key_exists($this->module . '_secret_key', $local);
    }

    public function secretForTerminal(int $storeId, string $terminal, string $submitted): string
    {
        if ($submitted !== '') {
            return $submitted;
        }
        $savedTerminal = trim((string)$this->value($this->module, $storeId, $this->module . '_terminal_key', ''));
        if ($terminal === '' || $terminal !== $savedTerminal) {
            return '';
        }
        return (string)$this->value($this->module, $storeId, $this->module . '_secret_key', '');
    }
}
