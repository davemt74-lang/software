<?php
declare(strict_types=1);

/** Delivery identities only: never retain private webhook payloads. */
function vp3_github_webhooks_install_v1(PDO $pdo):void
{
    if($pdo->inTransaction())throw new LogicException('Install GitHub webhook storage outside a transaction.');
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_github_webhook_deliveries_v1(
        app_fingerprint CHAR(64) NOT NULL, delivery_id CHAR(36) NOT NULL,
        body_hash CHAR(64) NOT NULL, event_type VARCHAR(32) NOT NULL,
        received_epoch BIGINT NOT NULL, affected_watches INTEGER NOT NULL,
        PRIMARY KEY(app_fingerprint,delivery_id)
    )".$tail);
    $index='idx_github_webhook_received_v1';
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->exec("CREATE INDEX IF NOT EXISTS $index ON agent_github_webhook_deliveries_v1(received_epoch)");
    elseif(!$pdo->query("SHOW INDEX FROM agent_github_webhook_deliveries_v1 WHERE Key_name='$index'")->fetch())$pdo->exec("CREATE INDEX $index ON agent_github_webhook_deliveries_v1(received_epoch)");
}

function vp3_github_webhooks_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT app_fingerprint,delivery_id,body_hash,event_type,received_epoch,affected_watches FROM agent_github_webhook_deliveries_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
