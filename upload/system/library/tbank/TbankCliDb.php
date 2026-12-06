<?php

/** Presents the standalone cron connection through the OpenCart database interface. */
final class TbankCliDb
{
    private $connection;

    public function __construct(mysqli $connection)
    {
        $this->connection = $connection;
    }

    public function query(string $sql)
    {
        $result = $this->connection->query($sql);
        if ($result === false) {
            throw new \RuntimeException('Операция с базой данных модуля не выполнена.');
        }
        if ($result === true) {
            return true;
        }

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $result->free();

        return (object)['row' => $rows[0] ?? [], 'rows' => $rows, 'num_rows' => count($rows)];
    }

    public function escape(string $value): string
    {
        return $this->connection->real_escape_string($value);
    }

    public function countAffected(): int
    {
        return $this->connection->affected_rows;
    }
}
