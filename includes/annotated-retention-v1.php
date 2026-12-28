<?php
declare(strict_types=1);

function vp3_annotated_retention_policy_v1(): array
{
    return [
        'usage_hours'=>48, 'ephemeral_days'=>7, 'recent_search_days'=>180,
        'recent_search_opt_in'=>true, 'batch_max'=>200,
    ];
}

/** The original tables have no dependent data. Skip installations that added
 * inbound references or delete triggers rather than invoking their side effects. */
function vp3_annotated_retention_isolated_v1(PDO $pdo, string $table, bool $sqlite): bool
{
    $sql = $sqlite
        ? "SELECT 1 FROM sqlite_master t JOIN pragma_foreign_key_list(t.name) f
             WHERE t.type='table' AND f.`table`=? COLLATE NOCASE
           UNION ALL SELECT 1 FROM sqlite_master WHERE type='trigger' AND tbl_name=? COLLATE NOCASE LIMIT 1"
        : "SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
             WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=?
           UNION ALL SELECT 1 FROM information_schema.TRIGGERS
             WHERE EVENT_OBJECT_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=? AND EVENT_MANIPULATION='DELETE' LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$table, $table]);
    return $stmt->fetchColumn() === false;
}

/** A single bounded pass. No session bootstrap, schema changes or persistent
 * activity log. The administrator must name one account to include recent searches. */
function vp3_annotated_retention_v1(PDO $pdo, bool $apply=false, int $batch=50, ?int $recentUser=null): array
{
    if (PHP_SAPI !== 'cli' || $pdo->inTransaction()) {
        throw new LogicException('Run retention from a standalone CLI process.');
    }
    $policy = vp3_annotated_retention_policy_v1();
    if ($batch < 1 || $batch > $policy['batch_max'] || ($recentUser !== null && $recentUser < 1)) {
        throw new InvalidArgumentException('Invalid retention options.');
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (!in_array($driver, ['mysql','sqlite'], true)) throw new RuntimeException('Unsupported database.');
    $sqlite = $driver === 'sqlite';
    $days = $policy['ephemeral_days'];
    $history = $policy['recent_search_days'];
    // Legacy session/request dates use the database session clock. Search
    // history uses UTC and usage windows are stored as Unix seconds.
    [$now, $expiry, $recent] = $pdo->query($sqlite
        ? "SELECT strftime('%s','now'), datetime('now','-{$days} days'), datetime('now','-{$history} days')"
        : "SELECT UNIX_TIMESTAMP(), DATE_SUB(NOW(),INTERVAL {$days} DAY), DATE_SUB(UTC_TIMESTAMP(),INTERVAL {$history} DAY)"
    )->fetch(PDO::FETCH_NUM);
    $targets = [
        'usage'=>['annotated_limits_v1', 'idx_annotated_limits_expiry_v1', ['subject_key','rate_scope'],
            'window_start', 'window_start>0 AND window_start<?', [(int)$now - $policy['usage_hours']*3600]],
        'sessions'=>['extension_sessions_v2000', 'idx_extension_session_expiry', ['id'], 'expires_at',
            "expires_at>'1970-01-01' AND expires_at<? AND (last_used_at IS NULL OR last_used_at<?)", [$expiry,$expiry]],
        'connections'=>['extension_connection_requests_v2000', 'idx_extension_connection_expiry', ['id'], 'request_status,expires_at',
            "request_status IN ('pending','expired','denied') AND expires_at>'1970-01-01' AND expires_at<?
             AND device_id IS NULL AND approved_at IS NULL AND credential_delivered_at IS NULL", [$expiry]],
    ];
    if ($recentUser !== null) {
        $targets['recent_searches'] = ['search_recent_queries_v2090', 'idx_search_recent_user', ['id'], 'last_used_at',
            "user_id=? AND last_used_at>'1970-01-01' AND last_used_at<?", [$recentUser,$recent]];
    }
    $summary = ['ok'=>true,'mode'=>$apply ? 'apply' : 'dry-run','batch_per_category'=>$batch, 'categories'=>[]];
    foreach ($targets as $category => [$table,$index,$keys,$order,$where,$args]) {
        $entry = ['status'=>'ok','selected'=>0,'deleted'=>0,'more'=>false];
        try {
            if ($apply) $pdo->beginTransaction();
            // Use only known indexes. Their absence makes this category unavailable.
            $hint = $sqlite ? "INDEXED BY {$index}" : "FORCE INDEX ({$index})";
            $fields = implode(',', $keys);
            $limit = $batch + 1;
            $stmt = $pdo->prepare("SELECT {$fields} FROM {$table} {$hint} WHERE {$where} ORDER BY {$order} LIMIT {$limit}");
            $stmt->execute($args);
            $rows = $stmt->fetchAll(PDO::FETCH_NUM);
            if (!vp3_annotated_retention_isolated_v1($pdo, $table, $sqlite)) {
                $summary['ok'] = false;
                $entry['status'] = 'skipped_dependencies';
            } else {
                if (count($rows) > $batch) {
                    array_pop($rows);
                    $entry['more'] = true;
                }
                $entry['selected'] = count($rows);
                if ($apply && $rows) {
                    // Recheck expiry, ownership and linkage in the DELETE, so a
                    // refresh or approval between the two statements wins.
                    $tuple = '('.implode('=? AND ', $keys).'=?)';
                    $filter = implode(' OR ', array_fill(0,count($rows),$tuple));
                    $delete = $pdo->prepare("DELETE FROM {$table} WHERE ({$filter}) AND {$where}");
                    $bind = array_merge(...$rows);
                    $delete->execute([...$bind, ...$args]);
                    $entry['deleted'] = $delete->rowCount();
                    if ($entry['deleted'] > $entry['selected']) throw new RuntimeException('Unexpected keys.');
                }
            }
            if ($apply) $pdo->commit();
        } catch (Throwable) {
            if ($apply && $pdo->inTransaction()) $pdo->rollBack();
            $summary['ok'] = false;
            $entry = ['status'=>'unavailable','selected'=>null,'deleted'=>0,'more'=>null];
        }
        $summary['categories'][$category] = $entry;
    }
    if ($recentUser === null) $summary['categories']['recent_searches'] = ['status'=>'opt_in_required','deleted'=>0];
    return $summary;
}
