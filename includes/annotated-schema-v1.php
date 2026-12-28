<?php
declare(strict_types=1);

/** A partial migration without the composite key cannot enforce one row per scope. */
function vp3_annotated_key_ready_v1(PDO $pdo, string $table, array $expected): bool
{
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'SELECT name FROM pragma_table_info(?) WHERE pk>0 ORDER BY pk'
        : "SELECT COLUMN_NAME FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX";
    $stmt = $pdo->prepare($sql);
    return $stmt && $stmt->execute([$table]) && $stmt->fetchAll(PDO::FETCH_COLUMN) === $expected;
}
