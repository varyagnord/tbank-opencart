<?php
require_once __DIR__ . '/Core/Checkout.php';
require_once __DIR__.'/Application/OrderOwner.php';

/** Durable state shared by checkout, the order event and both reconciliation workers. */
final class TbankOperations implements \OpenCarter\Acquiring\Core\AttemptRepository, \OpenCarter\Acquiring\Core\ClosingQueue
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public static function install($db): void
    {
        \OpenCarter\Acquiring\Core\OrderOwner::install($db);
        $db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tbank_init` (
            `order_id` INT NOT NULL, `store_id` INT NOT NULL, `reference` VARCHAR(50) NOT NULL,
            `snapshot` MEDIUMTEXT NOT NULL, `created_at` BIGINT NOT NULL, `check_after` BIGINT NOT NULL,
            PRIMARY KEY (`order_id`), UNIQUE KEY (`reference`), KEY (`store_id`, `check_after`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tbank_closing_job` (
            `order_id` INT NOT NULL, `store_id` INT NOT NULL, `delivery_status` INT NOT NULL,
            `delivery_date` DATE NOT NULL, `next_attempt` BIGINT NOT NULL, `attempts` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`order_id`), KEY (`store_id`, `next_attempt`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "tbank_link_key` (
            `store_id` INT NOT NULL, `secret` CHAR(64) NOT NULL, PRIMARY KEY (`store_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function pendingInit(int $orderId): ?array
    {
        $result = $this->db->query("SELECT * FROM `" . DB_PREFIX . "tbank_init` WHERE order_id=" . $orderId);
        return $result->row ?: null;
    }

    public function reserveInit(int $orderId, int $storeId, array $transaction): bool
    {
        if (!$this->db->query("SHOW TABLES LIKE '".DB_PREFIX."acquiring_owner'")->num_rows) {
            \OpenCarter\Acquiring\Core\OrderOwner::install($this->db);
        }
        if (!\OpenCarter\Acquiring\Core\OrderOwner::acquire($this->db,$storeId,$orderId,'tbank')) return false;
        $reference = $this->db->escape($transaction['tbank_order_id']);
        $snapshot = json_encode($transaction, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($snapshot === false) {
            throw new \RuntimeException('Не удалось сохранить данные попытки оплаты.');
        }
        $this->db->query("INSERT INTO `" . DB_PREFIX . "tbank_init` SET order_id=" . $orderId . ", store_id=" . $storeId
            . ", reference='" . $reference . "', snapshot='" . $this->db->escape($snapshot) . "', created_at=" . time()
            . ", check_after=" . (time() + 30) . " ON DUPLICATE KEY UPDATE order_id=order_id");
        return $this->db->countAffected() === 1;
    }

    public function postponeInit(array $intent): void
    {
        $this->db->query("UPDATE `" . DB_PREFIX . "tbank_init` SET check_after=" . (time() + 120)
            . " WHERE " . $this->initIdentity($intent));
    }

    public function finishInit(array $intent): void
    {
        $this->db->query("DELETE FROM `" . DB_PREFIX . "tbank_init` WHERE " . $this->initIdentity($intent));
    }

    private function initIdentity(array $intent): string
    {
        return "order_id=" . (int)$intent['order_id'] . " AND reference='" . $this->db->escape($intent['reference']) . "'";
    }

    public function dueInits(int $storeId, int $limit = 5): array
    {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "tbank_init` WHERE store_id=" . $storeId
            . " AND check_after <= " . time() . " ORDER BY check_after, order_id LIMIT " . max(1, $limit))->rows;
    }

    public function queueClosing(int $orderId, int $storeId, int $statusId): void
    {
        $this->db->query("INSERT INTO `" . DB_PREFIX . "tbank_closing_job` SET order_id=" . $orderId . ", store_id=" . $storeId
            . ", delivery_status=" . $statusId . ", delivery_date='" . date('Y-m-d') . "', next_attempt=" . time()
            . " ON DUPLICATE KEY UPDATE delivery_status=IF(next_attempt<0, VALUES(delivery_status), delivery_status),"
            . " delivery_date=IF(next_attempt<0, VALUES(delivery_date), delivery_date),"
            . " attempts=IF(next_attempt<0, attempts+1, attempts), next_attempt=IF(next_attempt<0, VALUES(next_attempt), next_attempt)");
    }

    public function closingJob(int $orderId): ?array
    {
        $row = $this->db->query("SELECT * FROM `" . DB_PREFIX . "tbank_closing_job` WHERE order_id=" . $orderId)->row;
        return $row ?: null;
    }

    public function dueClosings(int $storeId, int $limit = 5): array
    {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "tbank_closing_job` WHERE store_id=" . $storeId
            . " AND next_attempt > 0 AND next_attempt <= " . time() . " ORDER BY next_attempt, order_id LIMIT " . max(1, $limit))->rows;
    }

    public function finishClosing(array $job): void
    {
        $this->db->query("UPDATE `" . DB_PREFIX . "tbank_closing_job` SET next_attempt=0 WHERE " . $this->closingIdentity($job));
    }

    public function revokeDelivery(array $job): void
    {
        $this->db->query("UPDATE `" . DB_PREFIX . "tbank_closing_job` SET next_attempt=-1 WHERE " . $this->closingIdentity($job));
    }

    public function postponeClosing(array $job): void
    {
        $delay = TbankApi::computeReconcileBackoffSeconds((int)$job['attempts']);
        $this->db->query("UPDATE `" . DB_PREFIX . "tbank_closing_job` SET attempts=attempts+1, next_attempt=" . (time() + $delay)
            . " WHERE " . $this->closingIdentity($job));
    }

    private function closingIdentity(array $job): string
    {
        return "order_id=" . (int)$job['order_id'] . " AND next_attempt=" . (int)$job['next_attempt']
            . " AND attempts=" . (int)$job['attempts'];
    }

    public function linkKey(int $storeId): string
    {
        $table = "`" . DB_PREFIX . "tbank_link_key`";
        $selection = "SELECT secret FROM " . $table . " WHERE store_id=" . $storeId;
        $row = $this->db->query($selection)->row;
        if (!$row) {
            $candidate = bin2hex(random_bytes(32));
            $this->db->query("INSERT INTO " . $table . " SET store_id=" . $storeId . ",secret='" . $candidate . "'"
                . " ON DUPLICATE KEY UPDATE store_id=store_id");
            $row = $this->db->query($selection)->row;
        }
        $key = $row['secret'] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new \RuntimeException('Не удалось получить ключ ссылок на оплату.');
        }
        return $key;
    }
}
