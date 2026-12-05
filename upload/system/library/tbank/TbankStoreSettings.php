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
