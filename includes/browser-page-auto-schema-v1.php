<?php
declare(strict_types=1);
const BROWSER_PAGE_AUTO_READING_V1='vp3.browser-page-auto-reading.v1';
function browser_page_auto_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install automatic reading outside a transaction.');
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $index=$sqlite?'':',INDEX idx_browser_auto_device(owner_user_id,device_id)';
    $pdo->exec("CREATE TABLE IF NOT EXISTS browser_page_auto_grants_v1 (
        id CHAR(32) PRIMARY KEY,owner_user_id BIGINT NOT NULL,device_id VARCHAR(64) NOT NULL,
        agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,site VARCHAR(255) NOT NULL,
        generation CHAR(32) NOT NULL,request_key CHAR(32) NOT NULL,request_hash CHAR(64) NOT NULL,enabled INT NOT NULL DEFAULT 0,daily_limit INT NOT NULL,
        interval_seconds INT NOT NULL,day_key CHAR(10) NOT NULL,used_reads INT NOT NULL DEFAULT 0,
        last_dispatch_epoch BIGINT NOT NULL DEFAULT 0,created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL$index)$tail");
    if($sqlite)$pdo->exec('CREATE INDEX IF NOT EXISTS idx_browser_auto_device ON browser_page_auto_grants_v1(owner_user_id,device_id)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS browser_page_auto_reads_v1 (
        capture_id CHAR(32) PRIMARY KEY,grant_id CHAR(32) NOT NULL,generation CHAR(32) NOT NULL,
        fingerprint CHAR(64) NOT NULL,expires_epoch BIGINT NOT NULL,created_epoch BIGINT NOT NULL,
        UNIQUE(grant_id,fingerprint))$tail");
}
function browser_page_auto_binding_v1(PDO $pdo,string $id): ?array
{
    if(!table_exists('browser_page_auto_reads_v1'))return null;
    $q=$pdo->prepare('SELECT * FROM browser_page_auto_reads_v1 WHERE capture_id=?');$q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
