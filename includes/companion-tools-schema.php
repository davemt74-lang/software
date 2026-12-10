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
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_card_events(
        id $id, owner_id INT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, name_key CHAR(64) NOT NULL, last_started BIGINT NOT NULL, active_slot TINYINT NULL,
        UNIQUE(owner_id,name_key), UNIQUE(owner_id,active_slot), FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_event_card_scans(
        scan_id BIGINT UNSIGNED PRIMARY KEY,event_id BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY(scan_id) REFERENCES vp3_contact_cards(id) ON DELETE CASCADE,
        FOREIGN KEY(event_id) REFERENCES vp3_card_events(id) ON DELETE CASCADE)$tail");
    if(!$mysql)$db->exec('CREATE INDEX IF NOT EXISTS event_scan_history ON vp3_event_card_scans(event_id,scan_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_card_scan_emails(
        scan_id BIGINT UNSIGNED PRIMARY KEY,email VARCHAR(190) NOT NULL,
        FOREIGN KEY(scan_id) REFERENCES vp3_contact_cards(id) ON DELETE CASCADE)$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_contact_followup_drafts(
        owner_id INT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NOT NULL, scan_key BIGINT UNSIGNED NOT NULL,
        draft_id CHAR(32) NOT NULL UNIQUE, conversation_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(16) NOT NULL,
        PRIMARY KEY(owner_id,contact_id,scan_key), FOREIGN KEY(contact_id) REFERENCES crm_contacts(id) ON DELETE CASCADE,
        FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
    $index=$mysql?'INDEX meeting_contact_history(owner_id,contact_id,id),':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_contact_meeting_notes(
        id $id, owner_id INT UNSIGNED NOT NULL, contact_id BIGINT UNSIGNED NOT NULL,
        scan_id BIGINT UNSIGNED NULL, request_id CHAR(36) NOT NULL, note TEXT NOT NULL, search_text TEXT NOT NULL, created_epoch BIGINT NOT NULL,
        UNIQUE(owner_id,request_id), $index FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(contact_id) REFERENCES crm_contacts(id) ON DELETE CASCADE,
        FOREIGN KEY(scan_id) REFERENCES vp3_contact_cards(id) ON DELETE SET NULL)$tail");
    if(!$mysql)$db->exec('CREATE INDEX IF NOT EXISTS meeting_contact_history ON vp3_contact_meeting_notes(owner_id,contact_id,id)');
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_companion_queue_views(
        owner_id INT UNSIGNED PRIMARY KEY, revision CHAR(36) NOT NULL, titles MEDIUMTEXT NOT NULL,
        FOREIGN KEY(owner_id) REFERENCES vp3_companion_players(owner_id) ON DELETE CASCADE)$tail");
}
