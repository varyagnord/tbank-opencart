<?php
namespace OpenCarter\Acquiring\Core;

/** Shared across independently packaged adapters. Never release a live or unknown payment by age. */
final class OrderOwner
{
    public static function install($db)
    {
        $db->query("CREATE TABLE IF NOT EXISTS ".DB_PREFIX."acquiring_owner (
            order_id INT UNSIGNED PRIMARY KEY, store_id INT UNSIGNED NOT NULL,
            provider VARCHAR(32) CHARACTER SET ascii NOT NULL, created_at DATETIME NOT NULL
        ) ENGINE=InnoDB");
    }

    public static function acquire($db,$store,$order,$provider)
    {
        if ((int)$order<=0 || !preg_match('/^[a-z0-9_]{1,32}$/D',$provider)) throw new \LogicException('Owner');
        $table = DB_PREFIX.'acquiring_owner';
        $db->query("INSERT INTO ".$table." SET order_id=".(int)$order.", store_id=".(int)$store.",
            provider='".$provider."',created_at=UTC_TIMESTAMP() ON DUPLICATE KEY UPDATE order_id=order_id");
        $row = $db->query("SELECT store_id,provider FROM ".$table." WHERE order_id=".(int)$order)->row;
        return $row && $row['provider']===$provider && (int)$row['store_id']===(int)$store;
    }
}
