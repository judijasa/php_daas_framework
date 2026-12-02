<?php

namespace Utils\DatabaseOps;

use PDO;
use PDOException;
use RuntimeException;

class BatchInsert
{
    public static function insert(PDO $conn, string $table, array $columns, array $rows, int $batch_size): int
    {
        if (empty($rows)) return 0;

        $col_list    = implode(', ', $columns);
        $placeholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        $inserted = 0;
        foreach (array_chunk($rows, $batch_size) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), $placeholder));
            $sql          = "INSERT INTO {$table} ({$col_list}) VALUES {$placeholders} ON DUPLICATE KEY UPDATE {$columns[0]} = {$columns[0]}";
            try {
                $stmt = $conn->prepare($sql);
                $stmt->execute(array_merge(...$chunk));
                // A duplicate row's no-op ON DUPLICATE KEY UPDATE reports 0
                // affected rows, so the sum is the rows actually inserted.
                $inserted += $stmt->rowCount();
            } catch (PDOException $e) {
                throw new RuntimeException(
                    "BatchInsert into table '{$table}' (columns: {$col_list}) failed: {$e->getMessage()}",
                    0,
                    $e
                );
            }
        }

        return $inserted;
    }
}
