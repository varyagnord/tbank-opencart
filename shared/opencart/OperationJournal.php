<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__.'/OrderOwner.php';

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
    private $unitsReady = false;

    public function requireUnitIndex()
    {
        if (!$this->unitsReady) {
            $name = $this->db->escape($this->table.'_units');
            if (!$this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='".$name."'")->num_rows) {
                throw new \DomainException('Сохраните настройки кассы перед приёмом оплаты за маркированные товары');
            }
            $this->unitsReady = true;
        }
    }

    public function installUnits()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS ".$this->table."_units (
            unit_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            order_id INT UNSIGNED NOT NULL, INDEX (order_id)
        ) ENGINE=InnoDB");
    }

    public function install()
    {
        OrderOwner::install($this->db);
        $this->installUnits();
        $this->db->query("CREATE TABLE IF NOT EXISTS ".$this->table."_movements (
            external_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            kind VARCHAR(16) NOT NULL, owner VARCHAR(80) NOT NULL, order_id INT UNSIGNED NOT NULL,
            amount BIGINT NOT NULL, bank_day DATE NULL, recorded DATETIME NOT NULL,
            PRIMARY KEY(external_id,kind), INDEX(owner,bank_day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS ".$this->table."_events (
            event_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL,
            rev INT UNSIGNED NOT NULL, happened DATETIME NOT NULL, event VARCHAR(32) NOT NULL,
            details TEXT NOT NULL, UNIQUE KEY (order_id,rev), INDEX (happened)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS ".$this->table."_inbox (
            event_key CHAR(64) PRIMARY KEY, order_id INT UNSIGNED NOT NULL, received DATETIME NOT NULL
        ) ENGINE=InnoDB");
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
    public function expected($owner,$day)
    {
        $items = $this->db->query("SELECT external_id,amount FROM ".$this->table."_movements WHERE kind='payment'
            AND owner='".$this->db->escape($owner)."' AND bank_day='".$this->db->escape($day)."'")->rows;
        $out = [];
        foreach ($items as $item) $out[$item['external_id']] = (int)$item['amount'];
        return $out;
    }

    private function recordMovement(array $data)
    {
        if (empty($data['id']) || !in_array($data['phase'] ?? '',['paid','refunding','refunded','part_refunded'],true)) return;
        $date = 'NULL';
        if (!empty($data['paidAt']) && preg_match('/^(\d{4}-\d{2}-\d{2})T/',$data['paidAt'],$m)
            && date('Y-m-d',strtotime($m[1]))===$m[1]) $date = "'".$m[1]."'";
        $movements = ['payment'=>$data['amount']];
        if ($data['returned']>0) $movements['refund'] = $data['returned'];
        foreach ($movements as $kind=>$amount) {
            $day = $kind==='payment' ? $date : 'NULL';
            $this->db->query("INSERT INTO ".$this->table."_movements SET external_id='".$this->db->escape($data['id'])."',
                kind='".$kind."',owner='".$this->db->escape($data['owner'])."',order_id=".(int)$data['order'].",
                amount=".(int)$amount.",bank_day=".$day.",recorded=UTC_TIMESTAMP()
                ON DUPLICATE KEY UPDATE bank_day=COALESCE(bank_day,VALUES(bank_day))");
        }
    }

    public function wake(array $row,$event)
    {
        $key = hash('sha256',$event);
        $id = (int)$row['order'];
        $this->db->query('START TRANSACTION');
        try {
            $this->db->query("INSERT IGNORE INTO ".$this->table."_inbox SET event_key='".$key."',order_id=".$id.",received=UTC_TIMESTAMP()");
            if ($this->db->countAffected()===1) {
                $this->db->query("UPDATE ".$this->table." SET due_at=UTC_TIMESTAMP() WHERE order_id=".$id
                    ." AND rev=".(int)$row['rev']." AND due_at>UTC_TIMESTAMP()");
            }
            $this->db->query('COMMIT');
        } catch (\Exception $error) {
            $this->db->query('ROLLBACK');
            throw $error;
        }
    }

    public function timeline($order)
    {
        return $this->db->query("SELECT rev,event,happened,details FROM ".$this->table."_events WHERE order_id=".(int)$order." ORDER BY rev DESC LIMIT 50")->rows;
    }

    public function save(array &$data,$event='snapshot')
    {
        $id = (int)$data['order'];
        $rev = $data['rev'] ?? 0;
        $next = $data;
        if ($event==='receipt_queued') {
            foreach (($next['deliveries'] ?? []) as $slot=>$delivery) {
                $next['deliveries'][$slot]['items'] = MarkedUnits::redacted($delivery['items']);
            }
            if (isset($next['docs']['return'],$next['refund']['items'])) {
                $next['refund']['items'] = MarkedUnits::redacted($next['refund']['items']);
            }
        }
        $next['rev'] = $rev+1;
        $json = json_encode($next);
        if (!$json || $id<=0) throw new \DomainException('Проверьте данные заказа');
        $external = empty($data['id']) ? 'NULL' : "'".$this->db->escape($data['id'])."'";
        $due = "DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND)";
        if (!empty($data['failure'])) {
            $delay = min(3600,60*(1 << min(6,$data['failure'])));
            $due = "DATE_ADD(UTC_TIMESTAMP(),INTERVAL ".$delay." SECOND)";
            if ($data['failure']>=10) $due = 'NULL';
        }
        if (!empty($data['settled']) || isset($data['receiptReview'])) $due = "NULL";
        $fields = "payload='".$this->db->escape($json)."', rev=".($rev+1).", external_id=".$external.", changed_at=UTC_TIMESTAMP(), due_at=".$due;
        // Record only references, amounts and lifecycle evidence. No customer data or credentials.
        $audit = array_intersect_key($next,array_flip(['id','ref','phase','busy','amount','returned','state','applied','next','settled','delivered','revoked','failure']));
        foreach (($next['docs'] ?? []) as $slot=>$proof) $audit['docs'][$slot] = $proof['state'];
        $this->db->query('START TRANSACTION');
        try {
            $this->db->query($rev ? "UPDATE ".$this->table." SET ".$fields." WHERE order_id=".$id." AND rev=".(int)$rev :
                "INSERT IGNORE INTO ".$this->table." SET order_id=".$id.", ".$fields);
            if ($this->db->countAffected()!==1) throw new \DomainException('Операция уже обрабатывается. Обновите данные.');
            if ($event==='receipt_queued') {
                foreach (($data['deliveries'] ?? []) as $slot=>$delivery) {
                    if (($data['docs'][$slot]['state'] ?? '')!=='pending') continue;
                    foreach ($delivery['items'] as $item) {
                        foreach (($item['codes'] ?? []) as $code) {
                            $hash = MarkedUnits::fingerprint($code);
                            $this->db->query("INSERT IGNORE INTO ".$this->table."_units SET unit_hash='".$hash."', order_id=".$id);
                            if ($this->db->countAffected()!==1) throw new \DomainException('Этот код уже использован для выдачи');
                        }
                    }
                }
            }
            $this->recordMovement($data);
            $this->db->query("INSERT INTO ".$this->table."_events SET order_id=".$id.",rev=".($rev+1)
                .",happened=UTC_TIMESTAMP(),event='".$this->db->escape($event)."',details='".$this->db->escape(json_encode($audit))."'");
            $this->db->query('COMMIT');
        } catch (\Exception $error) {
            $this->db->query('ROLLBACK');
            throw $error;
        }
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
    public function postpone($id,$rev)
    {
        $data = $this->get($id);
        if (!$data || $data['rev']!==$rev || !empty($data['settled']) || isset($data['receiptReview'])) return;
        $data['failure'] = (int)($data['failure'] ?? 0)+1;
        $this->save($data,'review');
    }

    public function hasOpenProfile($owner)
    {
        $last = 0;
        do {
            $rows = $this->db->query("SELECT order_id,payload FROM ".$this->table." WHERE order_id>".$last." ORDER BY order_id LIMIT 100")->rows;
            foreach ($rows as $item) {
                $last = (int)$item['order_id'];
                $data = json_decode($item['payload'],true);
                if (!isset($data['owner'])) return true;
                if ($data['owner']===$owner && (!in_array($data['phase'] ?? '',['refunded','expired'],true)
                    || !empty($data['busy']) || !empty($data['failure']) || empty($data['settled']))) return true;
            }
        } while (count($rows)===100);
        return false;
    }

    public function recentInStore($store)
    {
        $items = [];
        $rows = $this->db->query("SELECT p.payload FROM ".$this->table." p INNER JOIN ".DB_PREFIX."order o ON o.order_id=p.order_id
            WHERE o.store_id=".(int)$store." ORDER BY p.changed_at DESC,p.order_id DESC LIMIT 20")->rows;
        foreach ($rows as $item) {
            $row = json_decode($item['payload'],true);
            if (isset($row['store'],$row['order'],$row['amount']) && (int)$row['store']===$store) $items[] = $row;
        }
        return $items;
    }

    public function storeEvents($store)
    {
        return $this->db->query("SELECT e.order_id,e.happened,e.event FROM ".$this->table."_events e
            INNER JOIN ".DB_PREFIX."order o ON o.order_id=e.order_id WHERE o.store_id=".(int)$store."
            ORDER BY e.event_id DESC LIMIT 50")->rows;
    }

    public function recent($limit=10)
    {
        return $this->db->query("SELECT order_id FROM ".$this->table." ORDER BY changed_at DESC LIMIT ".(int)$limit)->rows;
    }
}
