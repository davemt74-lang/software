<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/production-desk-v1.php';
/** Native tests supply only account/permission/environment seams. HTTP tests use real bootstrap. */
function db(): PDO {return $GLOBALS['pdo'];}
function has_permission(string $p,array $u): bool {return (int)($u['is_active']??0)===1;}
function personal_capability_has_v242(string $p,?array $u=null,bool $live=false): bool {return !in_array((int)($u['id']??0),$GLOBALS['desk_knowledge_denied']??[],true);}
function can_view_track(array $r,?array $u=null): bool {return ($r['visibility']??'')==='public'||(int)$r['owner_user_id']===(int)($u['id']??0);}
function get_track_by_id(int $id): ?array {return vp3_desk_q_v1(db(),'SELECT * FROM tracks WHERE id=? AND is_published=1',[$id])->fetch(PDO::FETCH_ASSOC)?:null;}
function get_tracks(): array {return db()->query('SELECT * FROM tracks WHERE is_published=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);}
function url(string $path): string {return '/vp3'.$path;}
function table_exists(string $t): bool {return schema_metadata_table_exists(db(),$t);}
function column_exists(string $t,string $c): bool {return schema_metadata_column_exists(db(),$t,$c);}
function setting(string $key,mixed $default=''): mixed {$s=vp3_desk_q_v1(db(),'SELECT setting_value FROM settings WHERE setting_key=?',[$key])->fetchColumn();return $s===false?$default:$s;}

function desk_fixture_v1(PDO $p): void
{
    $mysql=$p->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $auto=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY';
    $p->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,email VARCHAR(190),display_name VARCHAR(120),is_active INT,password_hash VARCHAR(255))'.$tail);
    $p->exec("INSERT INTO users VALUES(1,'owner@example.test','Producer',1,'password'),(2,'member@example.test','Camera operator',1,'password'),(3,'viewer@example.test','Viewer',1,'password'),(4,'outside@example.test','Outsider',1,'password')");
    $p->exec('CREATE TABLE settings(setting_key VARCHAR(120) PRIMARY KEY,setting_value TEXT)'.$tail);
    $p->exec("CREATE TABLE artist_transcript_folders_v177(id $auto,created_by_user_id INT UNSIGNED,folder_name VARCHAR(80),sort_order INT DEFAULT 0,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(created_by_user_id,folder_name))".$tail);
    $p->exec("CREATE TABLE knowledge_items(id $auto,created_by_user_id INT UNSIGNED,folder_id BIGINT UNSIGNED NULL,knowledge_scope VARCHAR(20),title VARCHAR(190),description TEXT,content_text TEXT,file_type VARCHAR(40))".$tail);
    $p->exec("CREATE TABLE user_media_assets(id $auto,user_id INT UNSIGNED,media_type VARCHAR(20),title VARCHAR(190),mime_type VARCHAR(120),file_path VARCHAR(500),file_size BIGINT,duration_seconds DOUBLE,source VARCHAR(60),metadata_json TEXT,created_at DATETIME,updated_at DATETIME)".$tail);
    $p->exec("CREATE TABLE tracks(id $auto,owner_user_id INT UNSIGNED,title VARCHAR(190),visibility VARCHAR(30),album VARCHAR(190),duration VARCHAR(20),is_published INT DEFAULT 1)".$tail);
    $p->exec("CREATE TABLE playlists(id $auto,owner_user_id INT UNSIGNED,title VARCHAR(190))".$tail);
    $p->exec('CREATE TABLE playlist_tracks(playlist_id BIGINT,track_id BIGINT,sort_order INT,added_at DATETIME)'.$tail);
    $p->exec("CREATE TABLE vp3_coding_canvases_v1(id CHAR(36) PRIMARY KEY,owner_user_id INT UNSIGNED,title VARCHAR(190),folder_id BIGINT UNSIGNED,chat_hidden INT)".$tail);
    $p->exec("CREATE TABLE agent_memory_items(id $auto,user_id INT UNSIGNED,memory_type VARCHAR(40),subject VARCHAR(190),memory_text TEXT,is_active INT)".$tail);
    $p->exec("CREATE TABLE agent_task_lists_v1(id $auto,owner_user_id INT UNSIGNED,name VARCHAR(120))".$tail);
    $p->exec('CREATE TABLE agent_task_list_items_v1(list_id BIGINT,task_id BIGINT)'.$tail);
    $p->exec("CREATE TABLE crm_contacts(id $auto,owner_user_id INT UNSIGNED,name VARCHAR(120),phone VARCHAR(80),status VARCHAR(30))".$tail);
    $p->exec("CREATE TABLE user_calendar_events(id $auto,owner_user_id INT UNSIGNED,title VARCHAR(190),source VARCHAR(32),source_reference VARCHAR(190),start_at_utc DATETIME,timezone VARCHAR(80),status VARCHAR(24),recurrence VARCHAR(16))".$tail);
    $p->exec("CREATE TABLE agent_connections_v1(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED,provider VARCHAR(32),status VARCHAR(24),read_enabled INT,send_enabled INT,followups_enabled INT,authorization_key CHAR(64),client_fingerprint CHAR(64),account_email VARCHAR(254),access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at BIGINT)".$tail);
    vp3_production_schema_v1($p,$tail);vp3_production_schema_v1($p,$tail);
    vp3_desk_q_v1($p,'INSERT INTO vp3_productions_v1(id,owner_user_id,title,brief,project_id,state,revision,created_epoch,updated_epoch) VALUES(?,?,?,?,NULL,?,1,?,?)',[str_repeat('a',32),1,'Production <b>literal</b>','Shared production brief','active',time(),time()]);
    vp3_desk_q_v1($p,'INSERT INTO vp3_productions_v1(id,owner_user_id,title,brief,project_id,state,revision,created_epoch,updated_epoch) VALUES(?,?,?,?,NULL,?,1,?,?)',[str_repeat('b',32),4,'Other production','Private','active',time(),time()]);
    $p->exec("INSERT INTO knowledge_items(created_by_user_id,folder_id,knowledge_scope,title,description,content_text,file_type) VALUES(1,NULL,'personal','Research','Description','Private research text','personal_note'),(2,NULL,'personal','Camera notes','','Member research','personal_note')");
    $p->exec("INSERT INTO tracks(owner_user_id,title,visibility,album,duration) VALUES(1,'Public track','public','Album','2:10'),(1,'Private track','artist','Private album','1:20')");
    $p->exec("INSERT INTO playlists(owner_user_id,title) VALUES(1,'Scene playlist')");
    $p->exec("INSERT INTO playlist_tracks VALUES(1,1,0,CURRENT_TIMESTAMP),(1,2,1,CURRENT_TIMESTAMP)");
    $p->exec("INSERT INTO vp3_coding_canvases_v1 VALUES('11111111-1111-1111-1111-111111111111',1,'Storyboard canvas',1,0)");
    $p->exec("INSERT INTO agent_memory_items(user_id,memory_type,subject,memory_text,is_active) VALUES(1,'task','Prepare lights','Bring two lamps',1)");
    $p->exec("INSERT INTO agent_task_lists_v1(owner_user_id,name) VALUES(1,'Shoot checklist')");
    $p->exec('INSERT INTO agent_task_list_items_v1 VALUES(1,1)');
    $p->exec("INSERT INTO crm_contacts(owner_user_id,name,phone,status) VALUES(1,'Location contact','+15555550100','active')");
    $p->exec("INSERT INTO user_calendar_events(owner_user_id,title,source,source_reference,start_at_utc,timezone,status,recurrence) VALUES(1,'Pre-production call','user','operator-call-v1:1:1:abc','2026-12-04 06:30:00','America/Phoenix','active','none')");
    $dir=media_studio_ensure_user_root(1);$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=');file_put_contents($dir.'/photo.png',$png);
    $path=ltrim(substr($dir,strlen(STONEFELLOW_ROOT)),'/').'/photo.png';
    vp3_desk_q_v1($p,'INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at) VALUES(?,?,?,?,?,?,0,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)',[1,'photo','Location photo','image/png',$path,strlen($png),'upload','{}']);
    $encrypted=ai_encrypt_secret('fixture-access-token');
    vp3_desk_q_v1($p,"INSERT INTO agent_connections_v1 VALUES(1,1,'gmail','connected',1,0,0,?,?,?,?,'',?)",[str_repeat('c',64),agent_connections_client_fingerprint_v1(),'owner@example.test',$encrypted,time()+3600]);
}
