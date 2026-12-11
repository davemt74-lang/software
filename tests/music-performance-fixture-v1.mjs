import assert from 'node:assert/strict';
import {appendFileSync,copyFileSync,existsSync,mkdirSync,readFileSync,writeFileSync} from 'node:fs';
import {dirname,join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicHistoryRuntimeFixture} from './music-history-runtime-fixture-v1.mjs';
import {musicAnalyticsFixture} from './music-analytics-fixture-v1.mjs';

export const performanceProtocol='vp3_music_performance_v1';
export const performanceRoute='/api/music-performance-v1.php';

/** Real private Chat, typed/NDJSON controllers, database and aggregate services.
 * Only inherited authentication/host infrastructure and the model classifier's
 * external output are controlled. No performance service or response is mocked. */
export async function startMusicPerformanceFixture(){
  const f=await startMusicHistoryRuntimeFixture();
  try{
    const repo=fileURLToPath(new URL('../',import.meta.url));
    const files=['api/music-performance-v1.php','api/music-analytics-v1.php','api/music-listening-totals-v1.php','api/agent-top-of-mind-v1.php',
      'tests/fixtures/music-performance-v1.php','music-workspace.php','chat.js','chat.css','team-chat-v109.css',
      'chat-music-performance-v1.js','chat-music-performance-v1.css','assets/js/music-analytics-v1.js',
      'assets/js/music-listening-totals-v1.js','assets/css/music-analytics-v1.css','assets/css/music-listening-totals-v1.css',
      'member-shell-v77.js','chat-header-ui.css','member-page-scroll.css','agent-ui-v034.css',
      'agent-top-of-mind-v1.js','agent-top-of-mind-v1.css','chat-notifications-drawer-v240.js','chat-notifications-drawer-v240.css'];
    for(const file of files){const target=join(f.root,file);mkdirSync(dirname(target),{recursive:true});copyFileSync(join(repo,file),target);}
    appendFileSync(join(f.root,'includes/bootstrap.php'),`\n
function verify_csrf():bool{return is_string($_POST['csrf_token']??null)&&hash_equals('fixture',$_POST['csrf_token']);}
function user_has_role(string $role,?array $user=null):bool{return in_array($role,user_account_types_for_user_id((int)(($user??current_user())['id']??0)),true);}
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function require_login():void{if(!current_user()){http_response_code(401);exit('Please sign in.');}}
// The inherited host fixture has no plugin commerce tables. This adapter only
// represents the installed Music plugin; actual workspace ownership/team rights
// and active-account checks remain the production resource and analytics code.
function vp3_plugin_effective_enabled_v360(PDO $pdo,array $user,string $key):bool{return $key==='music_workspace'&&!isset($_SERVER['HTTP_X_FIXTURE_PLUGIN_DISABLED']);}
require_once __DIR__.'/artist-workspaces-v104.php';
require_once __DIR__.'/artist-workspace-v181.php';
require_once __DIR__.'/music-workspace-plugin-v320.php';
require_once __DIR__.'/music-workspace-resources-v330.php';
require_once __DIR__.'/music-song-metadata-v1.php';
require_once __DIR__.'/music-performance-runtime-v1.php';
require_once __DIR__.'/agent-surface-context-v131.php';
$config=['site'=>['base_path'=>'','base_url'=>'https://vp3.example.test'],'uploads'=>[]];
`);
    const modelPath=join(f.root,'tests/fixtures/initiative-chat-loop-http.php'),originalModel=readFileSync(modelPath,'utf8');
    const boundary='$input=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);';
    assert.equal(originalModel.split(boundary).length,2,'The controlled classifier boundary remains unique.');
    writeFileSync(modelPath,originalModel.replace('DateTimeImmutable $now,int $days,bool $includeHomeServer=true',
      '?DateTimeImmutable $now=null,int $days=7,bool $includeHomeServer=true')
      .replace("if($includeHomeServer)throw new LogicException('Background preparation cannot discover another calendar.');",'// Calendar transport is unavailable in this isolated Music fixture.')
      .replace(boundary,`
    if($protocol==='vp3.capability-plan.v1'){
      $at=strpos($prompt,"\\n");$classified=json_decode(substr($prompt,$at+1),true,32,JSON_THROW_ON_ERROR);
      $q=db()->prepare('SELECT plan_json FROM fixture_music_performance_plans WHERE query=?');$q->execute([$classified['request']??'']);
      $plan=$q->fetchColumn();return ['ok'=>true,'answer'=>$plan?:'{"operation":"continue","ids":[]}'];
    }
    ${boundary}`));
    writeFileSync(join(f.root,'api/_fixture-music-performance.php'),`<?php
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/tests/fixtures/music-performance-v1.php';
header('Content-Type: application/json');
$input=json_decode((string)file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($input['csrf_token']??null)!=='fixture'){http_response_code(403);echo '{"ok":false}';exit;}
if(($input['action']??null)==='install'){
  if(!table_exists('fixture_music_performance_seed')){
    if(!column_exists('chat_conversations','artist_workspace_id'))db()->exec('ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id INTEGER NULL');
    $seed=music_performance_fixture_v1(db(),1,7,14);
    vp3_music_performance_schema_v1(db());
    db()->exec('CREATE TABLE fixture_music_performance_seed(payload TEXT);CREATE TABLE fixture_music_performance_plans(query TEXT PRIMARY KEY,plan_json TEXT)');
    db()->prepare('INSERT INTO fixture_music_performance_seed VALUES(?)')->execute([json_encode($seed,JSON_THROW_ON_ERROR)]);
  }
  echo json_encode(['ok'=>true,'seed'=>json_decode(db()->query('SELECT payload FROM fixture_music_performance_seed')->fetchColumn(),true),
    'binding'=>vp3_catch_up_page_binding_v1(current_user())],JSON_THROW_ON_ERROR);exit;
}

if(($input['action']??null)==='query'){
  $q=db()->prepare($input['sql']);$q->execute($input['args']??[]);echo json_encode(['ok'=>true,'rows'=>$q->fetchAll(PDO::FETCH_ASSOC)],JSON_THROW_ON_ERROR);exit;
}
if(($input['action']??null)==='latest'){
  echo json_encode(['ok'=>true,'latest'=>vp3_music_performance_latest_reviewed_v1(db(),current_user(),7,(int)($input['conversation_id']??14))],JSON_THROW_ON_ERROR);exit;
}
if(($input['action']??null)==='unbound'){
  $cid=(int)($input['conversation_id']??14);$query=(string)$input['query'];
  db()->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,1,'user',?,?)")
    ->execute([$cid,$query,json_encode(['skip_brain_archive'=>true])]);$mid=(int)db()->lastInsertId();
  $principal=vp3_agent_chat_principal_v380(current_user(),vp3_agent_chat_resolve_agent_v380(db(),current_user(),7));
  $tool=vp3_music_performance_chat_execute_v1(db(),current_user(),$principal,$input['plan'],[
    'conversation_id'=>$cid,'user_message_id'=>$mid,'request_id'=>$input['request_id'],
    'requested_conversation_id'=>(int)($input['requested_conversation_id']??$cid),'query'=>$query]);
  echo json_encode(['ok'=>true,'tool'=>$tool,'user_message_id'=>$mid],JSON_THROW_ON_ERROR);exit;
}
throw new RuntimeException('Unknown music-performance fixture action.');
`);
    // The unrelated notification feed is empty. Last report still comes only
    // from the actual agent-top-of-mind controller and saved canonical evidence.
    writeFileSync(join(f.root,'api/_fixture-notifications.php'),`<?php
require dirname(__DIR__).'/includes/bootstrap.php';header('Content-Type: application/json');
echo json_encode(['ok'=>true,'complete'=>true,'agent_namespace'=>'agent:7','notifications'=>['items'=>[],'unread'=>0],
 'brain'=>['enabled'=>false],'activity_stream'=>['complete'=>true,'agent_namespace'=>'agent:7','items'=>[]]]);
`);
    writeFileSync(join(f.root,'_fixture-performance-page.php'),`<?php
require __DIR__.'/includes/bootstrap.php';
$cid=(int)($_GET['conversation_id']??14);
if(isset($_GET['first_chat'])){
    $cid=isset($_COOKIE['fixture_reopen_first'])?(int)db()->query('SELECT MIN(id) FROM chat_conversations WHERE user_id=1 AND user_agent_id=7 AND COALESCE(artist_workspace_id,0)=0')->fetchColumn():0;
    setcookie('fixture_reopen_first','1');
}
$agent=(int)($_GET['agent_id']??7);$owner=(int)current_user()['id'];
$binding=vp3_catch_up_page_binding_v1(current_user());
$chat=['userId'=>$owner,'agentId'=>$agent,'endpoint'=>'/api/chat-v236.php?agent='.$agent,'csrf'=>csrf_token(),
 'initialConversationId'=>$cid,'initialView'=>'chat','workingAttentionBinding'=>$binding];
$performance=['endpoint'=>'/api/music-performance-v1.php','userId'=>$owner,'agentId'=>$agent,'csrf'=>csrf_token(),'workingAttentionBinding'=>$binding];
header('Content-Type: text/html; charset=UTF-8');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Artist performance acceptance</title><link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/team-chat-v109.css"><link rel="stylesheet" href="/chat-music-performance-v1.css">
<style>body{margin:0;background:#f4f6f9;font-family:Arial,sans-serif}.chat-app{min-height:100vh;grid-template-columns:minmax(0,1fr)}.chat-main{min-width:0}.chat-topbar{padding:12px 16px;background:#fff;border-bottom:1px solid #d9e1e8}#chatForm{display:flex;gap:8px;padding:12px}#chatInput{flex:1;min-width:0;min-height:48px}#sendChatButton{min-height:48px}[hidden]{display:none!important}</style>
</head><body><nav hidden aria-label="Chat history"><button id="newChatButton">New Chat</button><div id="chatHistory"></div></nav>
<div class="chat-app"><main class="chat-main"><header class="chat-topbar"><span>Media &amp; Entertainment</span><span>Artist performance</span></header>
<section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" rows="1" aria-label="Message"></textarea><button id="sendChatButton" type="submit" aria-label="Send message">↑</button></form></div>
</main></div><script>window.STONEFELLOW_CHAT=<?=json_encode($chat,JSON_HEX_TAG|JSON_HEX_AMP)?>;window.VP3_MUSIC_PERFORMANCE_V1_CONFIG=<?=json_encode($performance,JSON_HEX_TAG|JSON_HEX_AMP)?>;</script>
<script src="/chat-music-performance-v1.js"></script><script src="/chat.js"></script></body></html>`);
    const router=join(f.root,'router.php'),originalRouter=readFileSync(router,'utf8');
    const boundaryRouter="if($path==='/health')";
    assert.equal(originalRouter.split(boundaryRouter).length,2,'Inherited router remains uniquely identified.');
    const assets=files.filter(name=>/\.(?:js|css)$/.test(name)).map(name=>'/'+name);
    writeFileSync(router,originalRouter.replace(boundaryRouter,`if(in_array($path,json_decode('${JSON.stringify(assets)}',true),true)){
 header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':'text/javascript'));readfile(__DIR__.$path);return;
}
if($path==='/chat.php'){require __DIR__.'/_fixture-performance-page.php';return;}
if($path==='/music-workspace.php'){require __DIR__.'/music-workspace.php';return;}
${boundaryRouter}`));
    const helper=(action,extra={})=>f.json('/api/_fixture-music-performance.php',{action,csrf_token:'fixture',...extra});
    const installed=await helper('install');assert.equal(installed.response.status,200,installed.raw);assert.equal(installed.data.ok,true);
    const rows=async(sql,args=[])=>(await helper('query',{sql,args})).data.rows;
    const plan=(query,value)=>rows('INSERT OR REPLACE INTO fixture_music_performance_plans(query,plan_json) VALUES(?,?)',[query,JSON.stringify(value)]);
    return {...f,seed:installed.data.seed,binding:installed.data.binding,helper,rows,plan,
      performance:(action,extra={},headers={})=>f.json(performanceRoute,{protocol:performanceProtocol,csrf_token:'fixture',agent_id:7,conversation_id:14,action,...extra},headers),
      latest:async(cid=14)=>(await helper('latest',{conversation_id:cid})).data.latest,
      get logs(){return f.logs;},get cookie(){return f.cookie;}};
  }catch(error){f.close();throw error;}
}

/** Exact saved destinations against the existing production-native workspace
 * fixture. Listening evidence is created by its real native/provider services. */
export async function startMusicPerformanceDestinationFixture(){
  const f=await musicAnalyticsFixture();
  try{
    appendFileSync(join(f.root,'includes/bootstrap.php'),`\n
require_once __DIR__.'/user-agent-system-v236.php';
require_once __DIR__.'/agent-chat-boundary-v380.php';
require_once __DIR__.'/music-performance-v1.php';
if(!function_exists('user_account_types_for_user_id')){function user_account_types_for_user_id(...$args):array{return ['member'];}}
$musicPerformanceNativePermission=$GLOBALS['musicSongTestPermissionResolver'];
$GLOBALS['musicSongTestPermissionResolver']=static function(string $permission,?array $user)use($musicPerformanceNativePermission):bool{
  return in_array($permission,['account.access','chat.access'],true)?$user!==null:$musicPerformanceNativePermission($permission,$user);
};
`);
    f.run(`db()->exec("CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,display_name TEXT);
      INSERT INTO user_agents VALUES(77,11,1,'Performance Agent');
      CREATE TABLE user_data_policies(owner_user_id INTEGER,resource_type TEXT,resource_id TEXT,audience_scope TEXT,
        owner_agents_allowed INTEGER,profile_agent_allowed INTEGER,stonefellow_shared INTEGER,
        UNIQUE(owner_user_id,resource_type,resource_id));
      CREATE TABLE user_agent_data_rules(agent_id INTEGER,resource_type TEXT,resource_id TEXT,access_mode TEXT,
        PRIMARY KEY(agent_id,resource_type,resource_id));
      CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
      INSERT INTO chat_conversations VALUES(77,11,77);
      CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,user_id INTEGER,role TEXT,message TEXT,context_json TEXT)");
      vp3_music_performance_schema_v1(db());`);
    const report=(view,selectors)=>JSON.parse(f.run(`$input=json_decode($argv[2],true,32,JSON_THROW_ON_ERROR);
      echo json_encode(vp3_music_performance_report_v1(db(),current_user(),77,77,$input,
        ['kind'=>'api','request_id'=>music_song_metadata_v1_uuid(),'requested_conversation_id'=>77]),JSON_THROW_ON_ERROR);`,JSON.stringify({view,selectors})));
    return {...f,report,get logs(){return f.logs;}};
  }catch(error){f.close();throw error;}
}
