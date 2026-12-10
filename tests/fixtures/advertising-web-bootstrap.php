<?php
declare(strict_types=1);
session_start();
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',dirname(__DIR__));
require_once __DIR__.'/functions.php';
$config=['site'=>['base_url'=>getenv('ADVERTISING_ORIGIN')?:'https://vp3.example'],'commerce'=>['encryption_key'=>'dedicated-test-only-commerce-key']];
require_once __DIR__.'/agent-commerce-v800-part1.php';
require_once __DIR__.'/agent-commerce-v800-part2.php';
require_once __DIR__.'/advertising-campaigns-v1.php';
class AdWebTestPDO extends PDO {
    public function prepare(string $query,array $options=[]):PDOStatement|false{return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);}
}
function db(): PDO{
    static $db=null;
    if(!$db){
        $db=new AdWebTestPDO('sqlite:'.getenv('ADVERTISING_WEB_DB'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,is_active INTEGER,display_name TEXT);INSERT OR IGNORE INTO users VALUES(1,1,'Studio Cafe'),(2,1,'Cafe Band'),(3,1,'Shopper'),(9,1,'Admin');
        CREATE TABLE IF NOT EXISTS artist_workspaces_v181(id INTEGER PRIMARY KEY,artist_user_id INTEGER,workspace_name TEXT);
        CREATE TABLE IF NOT EXISTS artist_catalog_tracks_v181(id INTEGER PRIMARY KEY,workspace_id INTEGER,title TEXT,audio_path TEXT,visibility TEXT,is_published INTEGER);
        INSERT OR IGNORE INTO artist_workspaces_v181 VALUES(42,2,'Cafe Band');
        INSERT OR IGNORE INTO artist_catalog_tracks_v181 VALUES(71,42,'Cafe Session','morning.mp3','public',1);
        CREATE TABLE IF NOT EXISTS agent_commerce_products_v800(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,title TEXT,description TEXT);
        INSERT OR IGNORE INTO agent_commerce_products_v800 VALUES(23,1,1,'Studio Espresso Cup','Ceramic espresso cup with saucer');");
        $db->exec("CREATE TABLE IF NOT EXISTS chat_conversations(id INTEGER PRIMARY KEY,user_id INT,user_agent_id INT,updated_at TEXT);
            INSERT OR IGNORE INTO chat_conversations VALUES(11,1,NULL,'');
            CREATE TABLE IF NOT EXISTS chat_messages(id INTEGER PRIMARY KEY,conversation_id INT,user_id INT,role TEXT,message TEXT,context_json TEXT,created_at TEXT);
            CREATE TABLE IF NOT EXISTS user_media_assets(id INTEGER PRIMARY KEY,user_id INT,media_type TEXT,title TEXT,mime_type TEXT,file_path TEXT,file_size INT,duration_seconds INT,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT);");
        vp3_ad_install($db);
        $db->exec('INSERT OR IGNORE INTO vp3_ad_wallets(brand,balance) VALUES(1,10000)');
    }
    return $db;
}
function table_exists($table):bool{$q=db()->prepare('SELECT 1 FROM sqlite_master WHERE type=? AND name=?');$q->execute(['table',$table]);return (bool)$q->fetchColumn();}
function current_user():array{return ['id'=>(int)($_SERVER['HTTP_X_FIXTURE_OWNER']??1),'is_active'=>1];}
require_once __DIR__.'/media-studio-v86.php';
function has_permission($perm,$user):bool{return $perm!=='artist_listening.access'&&!empty($user['is_active']);}
function require_permission($permission):void{if($permission==='users.manage'&&current_user()['id']!==9){http_response_code(403);exit;}}
function require_login():void{}
function subscription_is_internal_admin($user):bool{return $user['id']===9;}
function vp3_agent_runtime_plan_v420(...$args):array{return ['route'=>'vp3_cloud','cloud'=>['ready'=>true],'blocked'=>false];}
function ai_v100_with_service_context(array $context,callable $run):mixed{return $run();}
function ai_generate_chat_response($question,$history,$context,$user,$scope,$control,$images):array{
    if(count($images)!==1||hash('sha256',base64_decode(explode(',',$images[0],2)[1]))!==getenv('ADVERTISING_PHOTO_SHA'))throw new RuntimeException('photo mismatch');
    return ['ok'=>true,'answer'=>'{"description":"An espresso cup on a saucer.","keywords":["cup","espresso","saucer"]}'];
}

require_once __DIR__.'/member-navigation.php';
function user_has_role(string $role,?array $user=null):bool{return $role==='admin'&&($user??current_user())['id']===9;}
function personal_capability_has_v242(string $key,array $user):bool{return false;}
function user_role_labels(?array $user=null):array{return ['Member'];}
function notification_recent(?array $user=null,int $limit=6):array{return [];}
function notification_unread_count(?array $user=null):int{return 0;}
$GLOBALS['VP3_AGENT_ORB_RENDERED']=true;
