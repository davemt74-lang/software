<?php
declare(strict_types=1);
// Render the actual catalog template. Storage/authority stay covered by native Canvas suites.
$root=dirname(__DIR__,2);$owner=(int)($argv[1]??1);$error=($argv[2]??'')==='unavailable'?'Canvases are unavailable right now.':'';
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function url(string $path):string{return $path;}
function system_agent_name():string{return 'VP3';}
function vp3_hardware_builds_enabled_v1():bool{return true;}
function vp3_agent_chat_conversation_v380(...$args):array{return ['id'=>42];}
function canvas_views_fixture_sidebar():void{echo '<aside class="chat-sidebar workspace-main-sidebar" id="fixtureSidebar"><strong>VP3</strong><a href="/chat.php">Agent Chat</a><a href="/canvases.php">Canvases</a><div id="chatHistory"></div></aside>';}
function canvas_views_fixture_header():void{echo '<header class="chat-topbar" id="fixtureHeader"><strong>INBOX · SENT · CLAIMED</strong><span class="chat-topbar-actions">Existing member header</span></header>';}
$user=$live=['id'=>$owner];$agentId=0;$agentKey='system';$agent=['display_name'=>'VP3'];$agents=[];$canBuild=true;$originAccess=[];
$rows=[
 ['id'=>'10000000-0000-4000-8000-000000000001','title'=>'Workshop checklist','active_revision'=>1,'draft_revision'=>2,'hidden'=>false],
 ['id'=>'20000000-0000-4000-8000-000000000002','title'=>'Research notes','active_revision'=>null,'draft_revision'=>1,'hidden'=>false],
 ['id'=>'30000000-0000-4000-8000-000000000003','title'=>'Hidden app','active_revision'=>1,'draft_revision'=>null,'hidden'=>true],
 ['id'=>'40000000-0000-4000-8000-000000000004','title'=>'Safe <img src=x onerror=alert(1)>','active_revision'=>1,'draft_revision'=>null,'hidden'=>false],
];
$canvases=$owner===2?[['id'=>'50000000-0000-4000-8000-000000000005','title'=>'Other owner app','active_revision'=>1,'draft_revision'=>null,'hidden'=>false]]:$rows;
foreach($canvases as &$canvas)$canvas+=['agent_id'=>0,'conversation_id'=>42,'folder_id'=>1,'updated_at'=>'2026-11-30 18:00:00'];unset($canvas);
$pdo=new PDO('sqlite::memory:');
$chatUrl=static fn(array $params=[]):string=>url('/chat.php?'.http_build_query(['agent'=>'system']+$params,'','&',PHP_QUERY_RFC3986));
$artwork=static fn(mixed $value):string=>'';
$catalogVersion=substr(hash_file('sha256',$root.'/coding-canvas-catalog-v1.js'),0,12);
$source=file_get_contents($root.'/canvases.php');$source=substr($source,strpos($source,"?>\n<!doctype html>"));
$source=str_replace(["require __DIR__.'/includes/workspace-sidebar-v82.php';","require __DIR__.'/includes/member-header.php';"],['canvas_views_fixture_sidebar();','canvas_views_fixture_header();'],$source);
$source=str_replace('__DIR__',var_export($root,true),$source);
eval($source);
?>
<script>window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};window.VP3_ORB_CONFIG={ownerKey:<?= json_encode((string)$owner) ?>,agentId:0,chatUrl:'/chat.php',csrf:'fixture',workingAttentionBinding:'fixture-owner'};</script>
<link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-orb-particles.css"><link rel="stylesheet" href="/agent-composer-v1.css">
<script src="/agent-eyes-core.js" defer></script><script src="/agent-orb-adapter.js" defer></script><script src="/agent-orb.js" defer></script><script src="/agent-orb-particles.js" defer></script>
