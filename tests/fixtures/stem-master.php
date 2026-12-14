<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/phone-agent-workspace-v1.php';
require_once dirname(__DIR__,2).'/includes/stem-mastering.php';
function db(): PDO {
    static $p;
    if(!$p){
        $p=new PDO(defined('MIX_DATABASE')?MIX_DATABASE:'sqlite::memory:',getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        if($p->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$p->exec('PRAGMA foreign_keys=ON');
    }
    return $p;
}
function can_manage_track_production(array $track,array $user): bool{return true;}
function has_permission(string $permission,array $user): bool{return (bool)$user['is_active'];}
function current_user(): ?array{return isset($_SERVER['HTTP_X_VP3_PHONE'])?null:['id'=>11];}
function csrf_token(): string{return 'studio-form';}
function master_seed(): string
{
    $p=db();
    $p->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY, is_active INTEGER, password_hash VARCHAR(80));
        INSERT INTO users VALUES(11,1,'mock'),(12,1,'mock'),(13,1,'mock');
        CREATE TABLE artist_workspaces_v181(id INTEGER PRIMARY KEY,artist_user_id INTEGER);
        INSERT INTO artist_workspaces_v181 VALUES(10,11),(20,12);
        CREATE TABLE tracks(id INTEGER PRIMARY KEY,workspace_id INTEGER,owner_user_id INTEGER,audio_path TEXT,updated_at TEXT);
        INSERT INTO tracks VALUES(1,10,11,'song.wav','a'),(2,20,12,'second.wav','b');
        CREATE TABLE track_projects(id INTEGER PRIMARY KEY,track_id INTEGER,workspace_id INTEGER);
        INSERT INTO track_projects VALUES(101,1,10);
        CREATE TABLE track_stems(id INTEGER PRIMARY KEY,track_id INTEGER,workspace_id INTEGER,project_id INTEGER,
            file_path TEXT,updated_at TEXT,rpp_fx_summary TEXT,is_active INTEGER);
        INSERT INTO track_stems VALUES(1,1,10,101,'part.mp3','now','',1);
        CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
        INSERT INTO chat_conversations VALUES(4,11,NULL);
        CREATE TABLE vp3_phone_devices_v1(id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED,device_name VARCHAR(48),
            token_hash CHAR(64),generation INTEGER,device_status VARCHAR(12),expires_at BIGINT,UNIQUE(owner_user_id,id))".
        ($p->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':''));
    stem_soundbase_install($p);stem_soundbase_install($p);
    vp3_phone_agent_workspace_install_v1($p);
    foreach(['a','b'] as $c){
        $id=str_repeat($c,32);$key=hash('sha256',str_repeat($c,43));$fp=hash('sha256','11:mock');
        $p->exec("INSERT INTO vp3_phone_devices_v1 VALUES('$id',11,'Studio $c','$key',1,'approved',".(time()+90000).");
            INSERT INTO vp3_phone_agent_enrollments_v1(owner_user_id,device_id,grant_id,credential_hash,owner_fingerprint,enabled,selected_agent_id,
              conversation_id,created_epoch,updated_epoch) VALUES (11,'$id','$id','$key','$fp',1,0,4,1,1);
            INSERT INTO vp3_phone_agent_device_grants_v1 VALUES(11,'$id','$id',1)");
    }
    return stem_inspection_context($p,['id'=>11],1)['revision'];
}
