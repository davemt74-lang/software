<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||$argc!==2)exit(1);
require $argv[1].'/includes/bootstrap.php';
require_once $argv[1].'/includes/companion-tools-schema.php';
$db=db();
$db->exec("CREATE TABLE crm_contacts(id INTEGER PRIMARY KEY,public_id TEXT UNIQUE,owner_user_id INT,name TEXT,company TEXT,email TEXT,email_normalized TEXT,phone TEXT,source TEXT,status TEXT,lifecycle_stage TEXT,marketing_status TEXT,created_at TEXT,updated_at TEXT,UNIQUE(owner_user_id,email_normalized));
CREATE TABLE crm_contact_emails(id INTEGER PRIMARY KEY,contact_id INT,email TEXT,email_normalized TEXT,label TEXT,is_primary INT,updated_at TEXT);
CREATE TABLE crm_contact_phones(id INTEGER PRIMARY KEY,contact_id INT,phone TEXT,phone_normalized TEXT,label TEXT,is_primary INT,updated_at TEXT)");
vp3_companion_tools_schema($db);vp3_companion_tools_schema($db);

$db->exec("INSERT INTO tracks(id,title,album,duration,audio_path,cover_path,sort_order,is_published,visibility,created_at) VALUES (1,'Track 1','Record','2:00','test.wav','cover.png',1,1,'public','2026-01-02'),(2,'Track 2','Record','2:00','test.wav','cover.png',2,1,'public','2026-01-01')");
