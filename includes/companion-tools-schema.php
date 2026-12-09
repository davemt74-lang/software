<?php
declare(strict_types=1);

function vp3_companion_tools_schema(PDO $db): void
{
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $tail=$mysql?' ENGINE=InnoDB':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_companion_players(
        owner_id INT UNSIGNED PRIMARY KEY, host_key CHAR(36) NOT NULL, seen BIGINT NOT NULL,
        media_key CHAR(36) NOT NULL, snapshot TEXT NOT NULL, seq BIGINT NOT NULL,
        pending TEXT NOT NULL, sent BIGINT NOT NULL, FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
    $id=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_contact_cards(
        id $id,
        owner_id INT UNSIGNED NOT NULL, request_id CHAR(36) NOT NULL, contact_id BIGINT UNSIGNED NOT NULL,
        fingerprint CHAR(64) NOT NULL, image MEDIUMBLOB NOT NULL, created_epoch BIGINT NOT NULL,
        UNIQUE(owner_id,request_id), FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(contact_id) REFERENCES crm_contacts(id) ON DELETE CASCADE)$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_contact_card_backs(
        scan_id BIGINT UNSIGNED PRIMARY KEY, image MEDIUMBLOB NOT NULL,
        FOREIGN KEY(scan_id) REFERENCES vp3_contact_cards(id) ON DELETE CASCADE)$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_companion_queue_views(
        owner_id INT UNSIGNED PRIMARY KEY, revision CHAR(36) NOT NULL, titles MEDIUMTEXT NOT NULL,
        FOREIGN KEY(owner_id) REFERENCES vp3_companion_players(owner_id) ON DELETE CASCADE)$tail");
}
