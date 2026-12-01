<?php
declare(strict_types=1);

/** Immutable, encrypted owner-reviewed source sets. Reading never installs tables. */
function vp3_chat_sources_install_v1(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Install Chat source sets outside a transaction.');
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_source_sets_v1 (
        id CHAR(32) NOT NULL PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL,
        agent_id BIGINT NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
        revision CHAR(64) NOT NULL, sources_enc MEDIUMTEXT NOT NULL,
        created_epoch BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
    $name='idx_chat_source_sets_scope';
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->exec("CREATE INDEX IF NOT EXISTS $name ON chat_source_sets_v1(owner_user_id,agent_id,conversation_id,created_epoch,id)");
    elseif(!$pdo->query("SHOW INDEX FROM chat_source_sets_v1 WHERE Key_name='$name'")->fetch())$pdo->exec("CREATE INDEX $name ON chat_source_sets_v1(owner_user_id,agent_id,conversation_id,created_epoch,id)");
}

function vp3_chat_sources_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT id,owner_user_id,agent_id,conversation_id,revision,sources_enc,created_epoch FROM chat_source_sets_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
