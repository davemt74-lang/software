<?php
declare(strict_types=1);
$root=dirname(__DIR__,2);
require_once $root.'/includes/hardware-builds-v1.php';
require_once $root.'/includes/hardware-builds-chat-v1.php';
function setting(string $key,mixed $default=null):mixed{return $key==='vp3_hardware_builds_enabled_v1'&&($_COOKIE['hardware_disabled']??'')==='1'?'0':$default;}
function has_permission(string $key,array $user):bool{return in_array($key,['account.access','chat.access'],true);}
function vp3_participant_scope_v1():?array{return null;}
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function url(string $path):string{return $path;}
function csrf_token():string{return 'fixture-token-'.(int)($_COOKIE['hardware_owner']??1);}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$pdo=new PDO('sqlite:'.getenv('VP3_HARDWARE_TEST_DB'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');
if(!vp3_hardware_builds_ready_v1($pdo)){
    $pdo->exec('CREATE TABLE IF NOT EXISTS users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL)');$pdo->exec('INSERT OR IGNORE INTO users VALUES(1,1),(2,1)');vp3_hardware_builds_install_v1($pdo);
}
if($path==='/api/hardware-builds-v1.php'){
    header('Content-Type: application/json');header('Cache-Control: no-store');
    try{
        $owner=(int)($_COOKIE['hardware_owner']??1);$user=$owner?['id'=>$owner,'is_active'=>1]:null;
        $bound=!isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])||$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']==='fixture-binding-'.$owner;
        $result=vp3_hardware_http_request_v1($pdo,$user,$_SERVER['REQUEST_METHOD'],(string)file_get_contents('php://input'),'fixture-token-'.$owner,$bound);
        echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
    }catch(Throwable $error){$status=$error instanceof InvalidArgumentException||$error instanceof JsonException?422:($error->getCode()?:503);http_response_code($status);echo json_encode(['ok'=>false,'error'=>$error->getMessage()]);}
    return;
}
if($path!=='/fixture/hardware')return false;
$owner=isset($_GET['owner'])?(int)$_GET['owner']:(int)($_COOKIE['hardware_owner']??1);setcookie('hardware_owner',(string)$owner,['path'=>'/']);$_COOKIE['hardware_owner']=(string)$owner;
$disabled=($_GET['disabled']??'')==='1';setcookie('hardware_disabled',$disabled?'1':'0',['path'=>'/']);$_COOKIE['hardware_disabled']=$disabled?'1':'0';
$user=['id'=>$owner,'is_active'=>1];
?><!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Hardware Builds journey</title>
<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/agent-orb.css"><style>body{margin:0}#fixtureOrb{position:fixed;right:16px;bottom:14px;z-index:50;background:#155e53;color:white;padding:8px;border-radius:50%;width:46px;height:46px;display:grid;place-items:center;font-size:10px}.chat-sidebar a{display:block;margin:12px}.chat-app{grid-template-columns:180px minmax(0,1fr)}@media(max-width:820px){.chat-app{grid-template-columns:minmax(0,1fr)}.chat-sidebar{display:none}}</style>
</head><body><div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New Chat</button><div id="chatHistory"></div><a href="/chat.php?hardware_builds=1" data-hardware-builds-open>Hardware Builds</a></aside>
<main class="chat-main"><header class="chat-topbar"><a href="/chat.php?hardware_builds=1" data-hardware-builds-open>Hardware Builds</a></header>
<section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" aria-label="Chat message"></textarea><button id="sendChatButton" type="submit">Send</button></form></div></main></div>

<script>window.STONEFELLOW_CHAT={userId:<?= $owner ?>,agentId:0,endpoint:'/fixture/chat-api',csrf:'chat-fixture',initialView:'chat',initialConversationId:42,workingAttentionBinding:'fixture-binding-<?= $owner ?>'};</script>
<?= vp3_hardware_chat_runtime_v1($user,0,'fixture-binding-'.$owner) ?>
<script>window.VP3_ORB_CONFIG={ownerKey:'<?= $owner ?>',agentId:0,chatUrl:'/chat.php',chatEndpoint:'/fixture/chat-api',csrf:'chat-fixture'};
window.STONEFELLOW_NOTIFICATION_CENTER={open(){},refresh(){}};window.StonefellowPremiumVoiceV122={};</script>
<script src="/chat.js"></script><script src="/agent-eyes-core.js"></script><script src="/agent-orb-adapter.js"></script><script src="/agent-orb.js"></script>
</body></html>
