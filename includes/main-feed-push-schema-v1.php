<?php
declare(strict_types=1);

/** One cursor per explicitly subscribed browser. Message content stays in Chat. */
function vp3_main_push_install_v1(PDO $pdo):void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_main_push_v1 (
        installation CHAR(32) PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL,
        session_hash CHAR(64) NOT NULL, owner_hash CHAR(64) NOT NULL,
        endpoint_hash CHAR(64) NOT NULL UNIQUE, key_id CHAR(64) NOT NULL,
        subscription_cipher TEXT NOT NULL, agent_id BIGINT UNSIGNED NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL, cursor_id BIGINT UNSIGNED NOT NULL,
        test_at BIGINT NOT NULL DEFAULT 0, test_pending SMALLINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL, next_at BIGINT NOT NULL DEFAULT 0,
        attempts SMALLINT NOT NULL DEFAULT 0, last_event CHAR(32) NULL, proof_hash CHAR(64) NULL,
        last_result VARCHAR(32) NOT NULL DEFAULT 'subscribed', observed_at BIGINT NOT NULL DEFAULT 0,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE"
        .($mysql?", INDEX main_push_due(next_at,installation), INDEX main_push_session(session_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin":')'));
}
