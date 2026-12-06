<?php
declare(strict_types=1);
session_start();
require_once __DIR__.'/functions.php';
require_once __DIR__.'/agent-commerce-v800-part2.php';
require_once __DIR__.'/advertising-campaigns-v1.php';
function db(): PDO{
    static $db=null;
    if(!$db){
        $db=new PDO('sqlite:'.getenv('ADVERTISING_WEB_DB'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,is_active INTEGER);INSERT OR IGNORE INTO users VALUES(1,1);
        CREATE TABLE IF NOT EXISTS agent_commerce_products_v800(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,title TEXT,description TEXT);
        INSERT OR IGNORE INTO agent_commerce_products_v800 VALUES(23,1,1,'Studio Espresso Cup','Ceramic espresso cup with saucer');");
        vp3_ad_install($db);
    }
    return $db;
}
function table_exists($table):bool{$q=db()->prepare('SELECT 1 FROM sqlite_master WHERE type=? AND name=?');$q->execute(['table',$table]);return (bool)$q->fetchColumn();}
function current_user():array{return ['id'=>1,'is_active'=>1];}
function require_permission($permission):void{if($permission!=='chat.access')throw new LogicException('unexpected permission');}
function vp3_agent_runtime_plan_v420(...$args):array{return ['route'=>'vp3_cloud','cloud'=>['ready'=>true],'blocked'=>false];}
function ai_v100_with_service_context(array $context,callable $run):mixed{return $run();}
function ai_generate_chat_response($question,$history,$context,$user,$scope,$control,$images):array{
    if(count($images)!==1||hash('sha256',base64_decode(explode(',',$images[0],2)[1]))!==getenv('ADVERTISING_PHOTO_SHA'))throw new RuntimeException('photo mismatch');
    return ['ok'=>true,'answer'=>'{"description":"An espresso cup on a saucer.","keywords":["cup","espresso","saucer"]}'];
}
