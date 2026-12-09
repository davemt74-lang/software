<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||$argc!==2)exit(1);
$site=$argv[1];
$config=require $site.'/config.php';
$config['connections']['gmail']=['client_id'=>'contact-fixture','client_secret'=>'contact-fixture-test-key','redirect_uri'=>'https://example.test/connection-oauth.php'];
file_put_contents($site.'/config.php',"<?php return ".var_export($config,true).';');
require $site.'/includes/bootstrap.php';
require_once $site.'/includes/contact-email-followup.php';
require_once $site.'/includes/agent-connection-gmail-inbox-initial-v1.php';
$db=db();
$db->exec("CREATE TABLE IF NOT EXISTS agent_connections_v1(id INTEGER PRIMARY KEY,owner_user_id INTEGER,provider TEXT,status TEXT,read_enabled INTEGER,
 send_enabled INTEGER,followups_enabled INTEGER,auto_send_enabled INTEGER,external_account_id TEXT,account_email TEXT,authorization_key TEXT,
 client_fingerprint TEXT,access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at INTEGER,created_at TEXT,updated_at TEXT);
 CREATE TABLE IF NOT EXISTS agent_connection_sends_v1(id INTEGER PRIMARY KEY,owner_user_id INTEGER,connection_id INTEGER,authorization_key TEXT,
 operation_key TEXT,provider_message_id TEXT,status TEXT,sent_at INTEGER)");
agent_connection_email_draft_schema_v1($db);agent_connection_email_followup_install_v1($db);
agent_connection_gmail_inbox_install_v1($db);agent_connection_gmail_inbox_initial_install_v1($db);
agent_connection_gmail_inbox_receipts_install_v1($db);agent_connection_gmail_inbox_batches_install_v1($db);
$grant=str_repeat('a',64);
$db->prepare("INSERT INTO agent_connections_v1(id,owner_user_id,provider,status,read_enabled,send_enabled,followups_enabled,external_account_id,account_email,authorization_key,client_fingerprint)
 VALUES (7,1,'gmail','connected',1,1,1,'test','owner@example.test',?,?)")->execute([$grant,agent_connections_client_fingerprint_v1()]);
$db->prepare("INSERT INTO agent_connection_gmail_inbox_v1(owner_user_id,connection_id,authorization_key,enabled,rules_json,revision,history_id)
 VALUES(1,7,?,1,?,?, '10')")->execute([$grant,json_encode(['senders'=>['prior@example.test'],'domains'=>['important.example'],'subjects'=>['existing rule']]),str_repeat('c',32)]);
