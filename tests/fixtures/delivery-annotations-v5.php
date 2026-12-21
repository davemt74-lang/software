<?php
declare(strict_types=1);

$pdo->exec("CREATE TABLE browser_shares_v2010(id INTEGER PRIMARY KEY,sender_user_id INTEGER,source_title TEXT,source_url TEXT,
    selected_text TEXT,user_note TEXT,deleted_at DATETIME NULL);
    CREATE TABLE browser_capture_deliveries_r4(id INTEGER PRIMARY KEY,owner_user_id INTEGER,browser_share_id INTEGER,
    conversation_id INTEGER,chat_message_id INTEGER,created_at DATETIME);
    INSERT INTO browser_shares_v2010 VALUES(1,1,'PRIVATE SOURCE TITLE','https://example.org/offer','PRIVATE REGION','PRIVATE QUESTION?',NULL);
    INSERT INTO browser_capture_deliveries_r4 VALUES(1,1,1,170,101,CURRENT_TIMESTAMP)");
