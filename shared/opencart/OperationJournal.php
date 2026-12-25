<?php
namespace OpenCarter\Acquiring\Core;

/** Commit an intent before network I/O. Only its revision owner can complete it. */
final class OperationJournal
{
    private $db;
    private $table;
    public function __construct($db,$code)
    {
        if (!preg_match('/^[a-z0-9_]+$/D',$code)) throw new \LogicException('Product');
        $this->db = $db;
        $this->table = DB_PREFIX.$code.'_operations';
    }
    public function install()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS ".$this->table." (
            order_id INT UNSIGNED PRIMARY KEY, rev INT UNSIGNED NOT NULL, payload MEDIUMTEXT NOT NULL,
            external_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
            changed_at DATETIME NOT NULL, due_at DATETIME NULL, INDEX (due_at), INDEX (changed_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!$this->db->query("SHOW COLUMNS FROM ".$this->table." LIKE 'due_at'")->num_rows) {
            $this->db->query("ALTER TABLE ".$this->table." ADD due_at DATETIME NULL, ADD INDEX (due_at)");
            $this->db->query("UPDATE ".$this->table." SET due_at=UTC_TIMESTAMP()");
        }
    }
    public function get($order)
    {
        $row = $this->db->query("SELECT payload FROM ".$this->table." WHERE order_id=".(int)$order)->row;
        if (!$row) return [];
        $data = json_decode($row['payload'],true);
        if (!isset($data['rev'])) throw new \DomainException('Проверьте журнал');
        return $data;
    }
    public function save(array &$data)
    {
        $id = (int)$data['order'];
        $rev = $data['rev'] ?? 0;
        $next = $data;
        $next['rev'] = $rev+1;
        $json = json_encode($next);
        if (!$json || $id<=0) throw new \DomainException('Проверьте данные заказа');
        $external = empty($data['id']) ? 'NULL' : "'".$this->db->escape($data['id'])."'";
        $due = "DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND)";
        if (!empty($data['settled'])) $due = "NULL";
        $fields = "payload='".$this->db->escape($json)."', rev=".($rev+1).", external_id=".$external.", changed_at=UTC_TIMESTAMP(), due_at=".$due;
        $this->db->query($rev ? "UPDATE ".$this->table." SET ".$fields." WHERE order_id=".$id." AND rev=".(int)$rev :
            "INSERT IGNORE INTO ".$this->table." SET order_id=".$id.", ".$fields);
        if ($this->db->countAffected()!==1) throw new \DomainException('Операция уже обрабатывается. Обновите данные.');
        $data = $next;
    }
    public function claimDue()
    {
        $row = $this->db->query("SELECT order_id,rev FROM ".$this->table." WHERE due_at<=UTC_TIMESTAMP() ORDER BY due_at,order_id LIMIT 1")->row;
        if (!$row) return 0;
        $this->db->query("UPDATE ".$this->table." SET due_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 MINUTE)
            WHERE order_id=".(int)$row['order_id']." AND rev=".(int)$row['rev']." AND due_at<=UTC_TIMESTAMP()");
        return $this->db->countAffected()===1 ? (int)$row['order_id'] : 0;
    }
    public function recent($limit=10)
    {
        return $this->db->query("SELECT order_id FROM ".$this->table." ORDER BY changed_at DESC LIMIT ".(int)$limit)->rows;
    }
}
