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

$db->exec("INSERT INTO tracks(id,title,album,duration,audio_path,cover_path,sort_order,is_published,visibility,created_at) VALUES (1,'Track 1','Record','2:00','test.wav','cover.png',1,1,'public','2026-01-02'),(2,'Track 2','Record','2:00','test.wav','cover.png',2,1,'public','2026-01-01'),(3,'Desert Sunset','Phoenix','2:00','test.wav','cover.png',3,1,'public','2025-01-01'),(4,'Desert Rain','Phoenix','2:00','test.wav','cover.png',4,1,'members','2024-01-01'),(5,'Desert Draft','Phoenix','2:00','test.wav','cover.png',5,0,'public','2023-01-01')");

// Contacts also lists profile visitors. Provide its empty profile schema in the SQLite site.
$db->exec("CREATE TABLE IF NOT EXISTS user_profiles(user_id INT PRIMARY KEY,username TEXT,is_public INT);
CREATE TABLE IF NOT EXISTS profile_visit_sessions(id INTEGER PRIMARY KEY,owner_user_id INT,view_count INT,last_seen_at TEXT);
CREATE TABLE IF NOT EXISTS profile_events(id INTEGER PRIMARY KEY,owner_user_id INT,profile_session_id INT,event_type TEXT);
CREATE TABLE IF NOT EXISTS profile_agent_conversations(id INTEGER PRIMARY KEY,owner_user_id INT,profile_session_id INT,last_message_at TEXT);
CREATE TABLE IF NOT EXISTS profile_agent_messages(id INTEGER PRIMARY KEY,conversation_id INT,sender_type TEXT);
CREATE TABLE IF NOT EXISTS agent_attention_items(id INTEGER PRIMARY KEY);
CREATE TABLE IF NOT EXISTS homeserver_federated_records(user_id INT,authority_source TEXT,dataset TEXT,authority_key TEXT,canonical_id TEXT,observed_source TEXT,record_hash TEXT,source_updated_at TEXT,tombstoned INT,last_seen_at TEXT,UNIQUE(user_id,authority_source,dataset,authority_key,observed_source))");
file_put_contents($argv[1].'/includes/bootstrap.php',"\nif (basename(\$_SERVER['SCRIPT_NAME']??'')==='contacts.php') db()->sqliteCreateFunction('GREATEST', 'max', -1);\n",FILE_APPEND);
