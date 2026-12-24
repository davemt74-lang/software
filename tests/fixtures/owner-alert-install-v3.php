<?php
declare(strict_types=1);

// Producer tests use a content-free subscriber. The native sender, encrypted
// transport boundary and real grants run in the separate phone worker tests.
function install_alert_target_v3(PDO $db,int $owner):void
{
    $db->exec("CREATE TABLE vp3_main_push_v1(installation CHAR(32) PRIMARY KEY,owner_user_id INTEGER,last_result VARCHAR(32))");
    $db->exec("CREATE TABLE vp3_main_pending_v2(installation CHAR(32),kind VARCHAR(50),source_ref VARCHAR(64),created_epoch BIGINT,
        PRIMARY KEY(installation,kind,source_ref))");
    $db->prepare("INSERT INTO vp3_main_push_v1 VALUES(?,?,'subscribed')")->execute([str_repeat('a',32),$owner]);
}
