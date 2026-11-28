<?php
declare(strict_types=1);

const VP3_SPECIALIST_MANAGEMENT_V1 = 'vp3.specialist-management.v1';
const VP3_SPECIALIST_MANAGEMENT_INSTALL_KEY_V1 = 'vp3_specialist_management_installed_v1';

/** Detect an absent table without turning a connection/permission failure into legacy access. */
function vp3_specialist_management_missing_table_v1(PDO $pdo, PDOException $error): bool
{
    return $error->getCode() === '42S02'
        || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            && str_contains($error->getMessage(), 'no such table:'));
}

function vp3_specialist_management_schema_ready_v1(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT owner_user_id,revision,origin,preferences_json,legacy_access_json,created_epoch,updated_epoch FROM agent_specialist_management_v1 WHERE 1=0');
        $pdo->query('SELECT scope_key,revision,rules_json,updated_epoch,updated_by FROM agent_specialist_management_admin_v1 WHERE 1=0');
        $pdo->query('SELECT meta_key,meta_value FROM agent_specialist_management_meta_v1 WHERE 1=0');
        $pdo->query('SELECT owner_user_id,source_kind,source_key,specialist_id,stamp_json,receipt_json,created_epoch FROM agent_specialist_management_jobs_v1 WHERE 1=0');
        return true;
    } catch (PDOException $error) {
        if (vp3_specialist_management_missing_table_v1($pdo, $error)) return false;
        throw new RuntimeException('Specialist settings storage is unavailable.', 503, $error);
    }
}

/**
 * Upgrade/install only. Reads and worker dispatch must never create tables or
 * manufacture a new-user default for an existing account. The watermark is
 * immutable; rerunning an upgrade does not reclassify later accounts.
 */
function vp3_specialist_management_ensure_schema_v1(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Install specialist storage outside a transaction.');
    // A completed installation cannot reconstruct lost choices or the original
    // rollout boundary. Do not turn Database Upgrade into an authorization reset.
    $installed = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $installed->execute([VP3_SPECIALIST_MANAGEMENT_INSTALL_KEY_V1]);
    $marker = $installed->fetchColumn();
    $knownInstallation = $marker !== false;
    if (!$knownInstallation) {
        $knownInstallation = $pdo->query("SELECT 1 FROM settings WHERE setting_key LIKE 'vp3_specialist_saved_v1_%' LIMIT 1")->fetchColumn() !== false;
        foreach (['agent_specialist_management_v1','agent_specialist_management_admin_v1','agent_specialist_management_meta_v1','agent_specialist_management_jobs_v1'] as $table) {
            try { $knownInstallation = $pdo->query('SELECT 1 FROM '.$table.' LIMIT 1')->fetchColumn() !== false || $knownInstallation; }
            catch (PDOException $error) { if (!vp3_specialist_management_missing_table_v1($pdo, $error)) throw $error; }
        }
    }
    if ($knownInstallation) {
        try {
            if (($marker !== false && $marker !== VP3_SPECIALIST_MANAGEMENT_V1) || !vp3_specialist_management_schema_ready_v1($pdo)
                || vp3_specialist_management_rollout_v1($pdo) === null) {
                throw new UnexpectedValueException('Installed specialist storage is incomplete.');
            }
        } catch (Throwable $error) {
            throw new RuntimeException('Restore specialist settings and rollout metadata from a consistent database backup before Database Upgrade.', 503, $error);
        }
    }
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $owner = $sqlite ? 'INTEGER' : 'INT UNSIGNED';
    $text = $sqlite ? 'TEXT' : 'LONGTEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_specialist_management_v1 (
        owner_user_id $owner NOT NULL PRIMARY KEY,
        revision CHAR(64) NOT NULL,
        origin VARCHAR(16) NOT NULL,
        preferences_json $text NOT NULL,
        legacy_access_json $text NOT NULL,
        created_epoch BIGINT NOT NULL,
        updated_epoch BIGINT NOT NULL,
        CONSTRAINT fk_specialist_management_owner_v1 FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_specialist_management_admin_v1 (
        scope_key VARCHAR(48) NOT NULL PRIMARY KEY,
        revision CHAR(64) NOT NULL,
        rules_json $text NOT NULL,
        updated_epoch BIGINT NOT NULL,
        updated_by $owner NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_specialist_management_meta_v1 (
        meta_key VARCHAR(48) NOT NULL PRIMARY KEY,
        meta_value $text NOT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_specialist_management_jobs_v1 (
        owner_user_id $owner NOT NULL,
        source_kind VARCHAR(40) NOT NULL,
        source_key VARCHAR(128) NOT NULL,
        specialist_id VARCHAR(40) NOT NULL,
        stamp_json $text NOT NULL,
        receipt_json $text NOT NULL,
        created_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,source_kind,source_key),
        CONSTRAINT fk_specialist_jobs_owner_v1 FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )$engine");
    $insert = $sqlite ? 'ON CONFLICT(meta_key) DO NOTHING'
        : 'ON DUPLICATE KEY UPDATE meta_key=VALUES(meta_key)';
    $watermark = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM users')->fetchColumn();
    $pdo->prepare("INSERT INTO agent_specialist_management_meta_v1(meta_key,meta_value) VALUES('rollout',?) $insert")
        ->execute([json_encode(['contract'=>VP3_SPECIALIST_MANAGEMENT_V1, 'legacy_max_user_id'=>$watermark,
            'installed_epoch'=>time()], JSON_THROW_ON_ERROR)]);
    // A second marker in the existing settings table prevents missing/dropped
    // management tables from restoring pre-migration legacy permission.
    $upsert = $sqlite ? 'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value'
        : 'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)';
    $pdo->prepare("INSERT INTO settings(setting_key,setting_value) VALUES(?,?) $upsert")
        ->execute([VP3_SPECIALIST_MANAGEMENT_INSTALL_KEY_V1, VP3_SPECIALIST_MANAGEMENT_V1]);
}

/** Read-only rollout state. A partial installation fails closed. */
function vp3_specialist_management_rollout_v1(PDO $pdo): ?array
{
    $installed = false;
    try {
        $q = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
        $q->execute([VP3_SPECIALIST_MANAGEMENT_INSTALL_KEY_V1]);
        $marker = $q->fetchColumn();
        $installed = $marker !== false;
        if ($installed && $marker !== VP3_SPECIALIST_MANAGEMENT_V1) {
            throw new RuntimeException('Saved specialist installation metadata is unavailable.', 503);
        }
    } catch (PDOException $error) {
        if (!vp3_specialist_management_missing_table_v1($pdo, $error)) {
            throw new RuntimeException('Specialist settings storage is unavailable.', 503, $error);
        }
    }
    $present = 0;
    foreach (['agent_specialist_management_v1', 'agent_specialist_management_admin_v1', 'agent_specialist_management_meta_v1', 'agent_specialist_management_jobs_v1'] as $table) {
        try { $pdo->query('SELECT * FROM '.$table.' WHERE 1=0'); $present++; }
        catch (PDOException $error) {
            if (!vp3_specialist_management_missing_table_v1($pdo, $error)) {
                throw new RuntimeException('Specialist settings storage is unavailable.', 503, $error);
            }
        }
    }
    if ($present === 0 && !$installed) return null;
    if ($present !== 4) throw new RuntimeException('Complete Database Upgrade before changing specialists.', 503);
    $q = $pdo->query("SELECT meta_value FROM agent_specialist_management_meta_v1 WHERE meta_key='rollout'");
    $raw = $q->fetchColumn();
    try {
        $row = is_string($raw) ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
        if (!is_array($row) || ($row['contract'] ?? null) !== VP3_SPECIALIST_MANAGEMENT_V1
            || !is_int($row['legacy_max_user_id'] ?? null) || $row['legacy_max_user_id'] < 0
            || !is_int($row['installed_epoch'] ?? null) || $row['installed_epoch'] < 1) {
            throw new UnexpectedValueException('Invalid rollout marker.');
        }
        return $row;
    } catch (JsonException | UnexpectedValueException $error) {
        throw new RuntimeException('Complete Database Upgrade before changing specialists.', 503, $error);
    }
}
