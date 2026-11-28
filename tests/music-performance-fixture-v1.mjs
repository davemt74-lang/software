import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {appendFileSync,copyFileSync,existsSync,mkdirSync,readFileSync,writeFileSync} from 'node:fs';
import {dirname,join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicHistoryRuntimeFixture} from './music-history-runtime-fixture-v1.mjs';

/** Real typed/NDJSON Chat, performance/report/Top of Mind HTTP and database.
 * Only inherited host authentication, model transport and shared page chrome
 * are adapters. Analytics, immutable reports, binding and review stay real. */
export async function startMusicPerformanceFixture(){
  const f=await startMusicHistoryRuntimeFixture();
  try{
    const repository=fileURLToPath(new URL('../',import.meta.url));
    const copy=file=>{mkdirSync(dirname(join(f.root,file)),{recursive:true});copyFileSync(join(repository,file),join(f.root,file));};
    for(const file of ['api/music-performance-v1.php','api/music-analytics-v1.php','api/music-listening-totals-v1.php',
      'api/agent-top-of-mind-v1.php','music-workspace.php','tests/fixtures/music-performance-v1.php'])copy(file);
    const assets=['chat.js','chat.css','team-chat-v109.css','chat-music-performance-v1.js','chat-music-performance-v1.css',
      'agent-top-of-mind-v1.js','agent-top-of-mind-v1.css','chat-notifications-drawer-v240.css','chat-specialist-rail-v1.js','chat-specialist-rail-v1.css',
      'assets/js/music-analytics-v1.js','assets/css/music-analytics-v1.css',
      'assets/js/music-listening-totals-v1.js','assets/css/music-listening-totals-v1.css',
      'member-shell-v77.js','chat-header-ui.css','stonefellow-ui.css','member-page-scroll.css','agent-ui-v034.css'];
    for(const file of assets)if(existsSync(join(repository,file)))copy(file);
    const modelPath=join(f.root,'tests/fixtures/initiative-chat-loop-http.php');
    const modelSource=readFileSync(modelPath,'utf8'),modelBoundary='$input=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);';
    assert.equal(modelSource.split(modelBoundary).length,2,'The inherited model transport has one decode boundary.');
    writeFileSync(modelPath,modelSource.replace(modelBoundary,String.raw`
    if($protocol==='vp3.capability-plan.v1'){
      $payload=json_decode(substr($prompt,strpos($prompt,"\n")+1),true,512,JSON_THROW_ON_ERROR);
      $query=(string)($payload['request']??'');
      $plan=['operation'=>'continue','ids'=>[]];
      if(preg_match('/listening performance|listening totals|music performing/i',$query)){
        $plan=['operation'=>'music_performance_read','ids'=>['music.performance.read'],
          'view'=>preg_match('/all[- ]time|retained/i',$query)?'totals':'dated'];
        if(preg_match('/workspace\s+(\d+)/i',$query,$match))$plan['workspace_id']=(int)$match[1];
        if($plan['view']==='dated')$plan['period']='30d';
        if(preg_match('/connected site\s+([a-f0-9-]{36})/i',$query,$match)){$plan['channel']='provider';$plan['site_id']=strtolower($match[1]);}
      }
      return ['ok'=>true,'answer'=>json_encode($plan,JSON_THROW_ON_ERROR)];
    }
    `+modelBoundary));
    // Native analytics/totals routes use the shared CSRF helper. Load its exact
    // pure implementation without importing the host's unrelated functions.
    const csrfHelper=readFileSync(join(repository,'includes/functions.php'),'utf8').match(/^function verify_csrf\(\): bool\s*\{[\s\S]*?^\}/m)?.[0];
    assert.ok(csrfHelper,'The production CSRF verifier must be available.');
    appendFileSync(join(f.root,'includes/bootstrap.php'),'\nif(!function_exists(\'verify_csrf\')){'+csrfHelper+'}\n');
    appendFileSync(join(f.root,'includes/bootstrap.php'),String.raw`
require_once __DIR__.'/artist-workspaces-v104.php';
require_once __DIR__.'/artist-workspace-v181.php';
require_once __DIR__.'/music-workspace-resources-v330.php';
require_once __DIR__.'/music-workspace-resources-v331.php';
require_once __DIR__.'/music-performance-v1.php';
require_once __DIR__.'/music-performance-chat-v1.php';
require_once __DIR__.'/../tests/fixtures/music-performance-v1.php';
if(!function_exists('user_has_role')){function user_has_role(string $role,?array $user=null):bool{
 $q=db()->prepare('SELECT role FROM users WHERE id=?');$q->execute([(int)(($user??current_user())['id']??0)]);return $q->fetchColumn()===$role;
}}
if(!function_exists('music_workspace_enabled_v320')){function music_workspace_enabled_v320(?array $user=null):bool{
 $q=db()->prepare('SELECT enabled FROM users WHERE id=? AND is_active=1');$q->execute([(int)(($user??current_user())['id']??0)]);return (bool)$q->fetchColumn();
}}
if(!function_exists('require_login')){function require_login():void{if(!current_user()){http_response_code(401);exit('Sign in required.');}}}
if(!function_exists('require_permission')){function require_permission(string $permission):void{
 require_login();if(!has_permission($permission,current_user())){http_response_code(403);exit('Access denied.');}
}}
if(!function_exists('role_label')){function role_label(string $role):string{return ucfirst($role);}}
if(!function_exists('e')){function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}}
$config=['site'=>['base_path'=>'','base_url'=>'https://vp3.example.test'],'uploads'=>[]];
class MusicPerformanceHttpStatement extends PDOStatement{
 protected function __construct(){}
 public function execute(?array $params=null):bool{
  $stack=array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function');
  foreach(['music_analytics_v1_report','music_listening_totals_v1_report'] as $function){
   if(in_array($function,$stack,true)&&empty($GLOBALS['musicPerformanceFixtureAggregates'][$function])){
    $GLOBALS['musicPerformanceFixtureAggregates'][$function]=true;
    file_put_contents(STONEFELLOW_ROOT.'/fixture-performance-aggregates.jsonl',json_encode(['function'=>$function,'path'=>$_SERVER['REQUEST_URI']??'cli'])."\n",FILE_APPEND|LOCK_EX);
   }
  }
  $ok=parent::execute($params);
  if(str_starts_with($this->queryString,'UPDATE music_performance_results_v1 SET assistant_message_id='))
   $GLOBALS['musicPerformanceFixtureBound']=true;
  $mode=$GLOBALS['musicPerformanceFixtureRace']??'';
  $laterCollector=$mode==='tom'&&in_array('vp3_top_of_mind_chat_context_v1',$stack,true)&&in_array('vp3_top_of_mind_gmail_v1',$stack,true);
  $laterHistoryRow=$mode==='history'&&in_array('vp3_agent_chat_performance_history_v1',$stack,true)
   &&str_contains($this->queryString,'FROM artist_workspaces_v181 WHERE id=')&&(int)($params[0]??0)===331;
  $finalOwnerCheck=in_array('vp3_agent_chat_followthrough_owner_v2160',$stack,true)
   &&!in_array('vp3_music_performance_chat_bind_reply_v1',$stack,true);
  $afterBind=$mode==='release'&&!empty($GLOBALS['musicPerformanceFixtureBound'])&&$finalOwnerCheck
   &&in_array('vp3_agent_chat_performance_finish_v1',$stack,true);
  $afterReplay=$mode==='replay'&&$finalOwnerCheck&&in_array('vp3_agent_chat_performance_replay_v1',$stack,true)
   &&!in_array('vp3_music_performance_chat_replay_v1',$stack,true);
  if(empty($GLOBALS['musicPerformanceFixtureRaceFired'])&&($laterCollector||$laterHistoryRow||$afterBind||$afterReplay)){
   $GLOBALS['musicPerformanceFixtureRaceFired']=true;
   $writer=new PDO((string)getenv('VP3_IMAGE_TEST_DSN'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>2]);
   $writer->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
   $writer->exec('UPDATE fixture_performance_race SET fired=fired+1 WHERE id=1');
  }
  return $ok;
 }
}
db()->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicPerformanceHttpStatement::class]);
$GLOBALS['musicPerformanceFixtureRace']=table_exists('fixture_performance_race')
 ?(string)db()->query('SELECT mode FROM fixture_performance_race WHERE id=1')->fetchColumn():'';
`);
    writeFileSync(join(f.root,'api/_fixture-music-performance.php'),String.raw`<?php
require dirname(__DIR__).'/includes/bootstrap.php';
header('Content-Type: application/json');
$input=json_decode((string)file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($input['csrf_token']??null)!=='fixture'){http_response_code(403);echo '{"ok":false}';exit;}
$action=$input['action']??null;
if($action==='install'){
 if(!table_exists('fixture_performance_seed')){
  // An actual independent authority writer must be able to commit while an
  // earlier SELECT cursor is open. This is SQLite concurrency evidence only.
  if(strtolower((string)db()->query('PRAGMA journal_mode=WAL')->fetchColumn())!=='wal')throw new RuntimeException('Fixture WAL mode is required for independent authority writers.');
  $seed=music_performance_fixture_seed_v1(db(),1,7,14);
  vp3_music_performance_schema_v1(db());
  foreach(['profile_slug','bio','profile_image_path','cover_image_path','website_url','instagram_url','tiktok_url','youtube_url','spotify_url','apple_music_url'] as $column)
   if(!column_exists('artist_workspaces_v181',$column))db()->exec('ALTER TABLE artist_workspaces_v181 ADD COLUMN '.$column." TEXT DEFAULT ''");
  foreach(['track_projects','track_stems','shows','release_plans','release_items','track_credits','artist_catalog_merch_v181','artist_catalog_shows_v181','artist_posts_v181','artist_release_plans_v181','artist_workspace_saved_shows_v181','artist_workspace_saved_photos_v181'] as $table)
   db()->exec('CREATE TABLE IF NOT EXISTS '.$table.' (id INTEGER PRIMARY KEY,workspace_id INTEGER)');
  if(!column_exists('playlists','artist_workspace_id'))db()->exec('ALTER TABLE playlists ADD COLUMN artist_workspace_id INTEGER');
  if(!column_exists('chat_conversations','artist_workspace_id'))db()->exec('ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id INTEGER');
  db()->prepare('UPDATE chat_conversations SET artist_workspace_id=? WHERE id IN (14,15)')->execute([$seed['workspace_id']]);
  db()->exec('UPDATE agent_memory_items SET is_active=0 WHERE user_id=1');
  db()->exec('CREATE TABLE fixture_performance_seed(payload TEXT)');
  db()->prepare('INSERT INTO fixture_performance_seed VALUES(?)')->execute([json_encode($seed,JSON_THROW_ON_ERROR)]);
  db()->exec("CREATE TABLE fixture_performance_race(id INTEGER PRIMARY KEY,mode TEXT,fired INTEGER);INSERT INTO fixture_performance_race VALUES(1,'',0)");
 }
 echo json_encode(['ok'=>true,'seed'=>json_decode(db()->query('SELECT payload FROM fixture_performance_seed')->fetchColumn(),true),
  'binding'=>vp3_catch_up_page_binding_v1(current_user())],JSON_THROW_ON_ERROR);exit;
}
if($action==='query'){
 $q=db()->prepare($input['sql']);$q->execute($input['args']??[]);echo json_encode(['ok'=>true,'rows'=>$q->fetchAll(PDO::FETCH_ASSOC)],JSON_THROW_ON_ERROR);exit;
}
if($action==='counts'){
 $tables=db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'music_performance_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
 $tables=array_merge($tables,['chat_messages','chat_conversations','fixture_model_calls','agent_workflow_runs']);$counts=[];
 foreach($tables as $table){if(!preg_match('/^[a-z0-9_]+$/D',$table))throw new LogicException('Invalid fixture table.');$counts[$table]=(int)db()->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}
 echo json_encode(['ok'=>true,'counts'=>$counts],JSON_THROW_ON_ERROR);exit;
}
if($action==='canonical'){
 $selectors=$input['selectors'];$user=current_user();
 $report=($input['view']??null)==='totals'
  ?music_listening_totals_v1_report(db(),$user,['protocol'=>'vp3_music_listening_totals_v1','action'=>'report','scope'=>'workspace','group'=>'tracks','limit'=>20,'offset'=>0]+$selectors)
  :music_analytics_v1_report(db(),$user,['protocol'=>'vp3_music_analytics_v1','action'=>'report','limit'=>20,'offset'=>0]+$selectors);
 echo json_encode(['ok'=>true,'report'=>$report],JSON_THROW_ON_ERROR);exit;
}
if($action==='more'){
 $pdo=db();$template=[];foreach(['tracks','artist_catalog_tracks_v181'] as $table)$template[$table]=$pdo->query('SELECT * FROM '.$table.' WHERE id=3301')->fetch(PDO::FETCH_ASSOC);
 $legacy=$pdo->query('SELECT * FROM track_play_sessions WHERE id=33001')->fetch(PDO::FETCH_ASSOC);
 $native=$pdo->query('SELECT * FROM music_listening_sessions_v1 WHERE session_id=33001')->fetch(PDO::FETCH_ASSOC);
 $count=min(30,max(1,(int)($input['count']??22)));
 $pdo->beginTransaction();try{
 for($i=0;$i<$count;$i++){
  $id=3401+$i;$session=34001+$i;$title='Additional measured recording '.($i+1);$hash=hash('sha256','performance-extra-'.$id);
  music_performance_fixture_insert_v1($pdo,'tracks',array_replace($template['tracks'],['id'=>$id,'title'=>$title]));
  music_performance_fixture_insert_v1($pdo,'artist_catalog_tracks_v181',array_replace($template['artist_catalog_tracks_v181'],['id'=>$id,'source_track_id'=>$id,'title'=>$title]));
  $catalog=music_song_metadata_v1_catalog($pdo,330,$id);music_song_metadata_v1_import_legacy($pdo,$catalog);$recording=music_song_metadata_v1_row($pdo,330,$id);
  music_performance_fixture_insert_v1($pdo,'track_play_sessions',array_replace($legacy,['id'=>$session,'track_id'=>$id,'session_token'=>$hash,'listener_hash'=>$hash]));
  music_performance_fixture_insert_v1($pdo,'music_listening_sessions_v1',array_replace($native,['session_id'=>$session,'requested_track_id'=>$id,
   'catalog_track_id'=>$id,'recording_id'=>$recording['recording_id'],'asset_id'=>null,'listener_key'=>$hash,'play_id'=>music_song_metadata_v1_uuid(),
   'request_hash'=>$hash,'accepted_played_ms'=>5000+$i*100,'position_ms'=>5000+$i*100]));
 }
 $pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
 echo json_encode(['ok'=>true,'added'=>$count],JSON_THROW_ON_ERROR);exit;
}
if($action==='assistant_fault'){
 db()->exec('DROP TRIGGER IF EXISTS fixture_performance_assistant_failure');
 if(!empty($input['enabled']))db()->exec("CREATE TRIGGER fixture_performance_assistant_failure BEFORE INSERT ON chat_messages WHEN NEW.role='assistant' BEGIN SELECT RAISE(FAIL,'Controlled assistant persistence interruption'); END");
 echo '{"ok":true}';exit;
}
if($action==='bind_fault'){
 db()->exec('DROP TRIGGER IF EXISTS fixture_performance_bind_failure');
 if(!empty($input['enabled']))db()->exec("CREATE TRIGGER fixture_performance_bind_failure BEFORE UPDATE OF assistant_message_id ON music_performance_results_v1 WHEN NEW.assistant_message_id IS NOT NULL BEGIN SELECT RAISE(FAIL,'Controlled post-assistant bind interruption'); END");
 echo '{"ok":true}';exit;
}
if($action==='snapshot'){
 $q=db()->prepare('SELECT * FROM music_performance_results_v1 WHERE request_key=?');$q->execute([$input['request_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
 echo json_encode(['ok'=>true,'row'=>$row,'proof'=>$row?vp3_music_performance_proof_v1($row):null],JSON_THROW_ON_ERROR);exit;
}
if($action==='authority_race'){
 $mode=$input['mode']??'';if(!in_array($mode,['','tom','history','release','replay'],true))throw new RuntimeException('Unknown fixture authority seam.');
 db()->prepare('UPDATE fixture_performance_race SET mode=?,fired=0 WHERE id=1')->execute([$mode]);echo '{"ok":true}';exit;
}
throw new RuntimeException('Unknown performance fixture action.');
`);
    writeFileSync(join(f.root,'includes/workspace-sidebar-v82.php'),String.raw`<link rel="stylesheet" href="/agent-ui-v034.css">
<aside id="chatSidebar" class="chat-sidebar workspace-main-sidebar" data-shell-active="music_workspace"><div class="chat-sidebar-top"><a class="chat-brand" href="/music-workspace.php?workspace=330">VP3</a><button class="chat-icon-button mobile-only" id="closeChatSidebar" type="button" aria-label="Close menu">×</button></div><nav class="chat-sidebar-nav" aria-label="VP3 workspace navigation"><a class="chat-sidebar-nav-link active" href="/music-workspace.php?workspace=330" aria-current="page">Music Workspace</a></nav></aside>`);
    writeFileSync(join(f.root,'includes/member-header.php'),String.raw`<header class="chat-topbar member-header" data-member-header><button class="chat-icon-button mobile-only" id="openChatSidebar" type="button" aria-label="Open VP3 navigation" aria-controls="chatSidebar">☰</button><div class="chat-topbar-title member-header-title"><strong><?= e($memberHeaderTitle??'Music Workspace') ?></strong><span><?= e($memberHeaderSubtitle??'') ?></span></div></header><link rel="stylesheet" href="/chat-header-ui.css"><link rel="stylesheet" href="/member-page-scroll.css"><script src="/member-shell-v77.js" defer></script>`);
    writeFileSync(join(f.root,'_fixture-performance-page.php'),String.raw`<?php
require __DIR__.'/includes/bootstrap.php';
$cid=(int)($_GET['conversation_id']??14);$agent=(int)($_GET['agent']??7);$owner=(int)current_user()['id'];
$binding=vp3_catch_up_page_binding_v1(current_user());
$chat=['userId'=>$owner,'agentId'=>$agent,'endpoint'=>'/api/chat-v236.php?agent='.$agent,'csrf'=>csrf_token(),
 'initialConversationId'=>$cid,'initialView'=>'chat','workingAttentionBinding'=>$binding];
$performance=['endpoint'=>'/api/music-performance-v1.php','ownerKey'=>(string)$owner,'agentId'=>$agent,
 'csrfToken'=>csrf_token(),'workingAttentionBinding'=>$binding];
$mind=['userId'=>$owner,'agentId'=>$agent,'workingAttentionBinding'=>$binding,
 'topOfMindEndpoint'=>'/api/agent-top-of-mind-v1.php','csrf'=>csrf_token()];
header('Content-Type: text/html; charset=UTF-8');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Artist performance acceptance</title>
<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/team-chat-v109.css"><link rel="stylesheet" href="/chat-music-performance-v1.css"><link rel="stylesheet" href="/chat-notifications-drawer-v240.css"><link rel="stylesheet" href="/agent-top-of-mind-v1.css">
<style>body{margin:0;background:#f4f6f9;font-family:Arial,sans-serif}.chat-app{min-height:100vh;grid-template-columns:minmax(0,1fr)}.chat-main{min-width:0}.chat-topbar{padding:12px 16px;background:#fff;border-bottom:1px solid #d9e1e8}#chatForm{display:flex;gap:8px;padding:12px}#chatInput{flex:1;min-width:0;min-height:48px}#sendChatButton{min-height:48px}[hidden]{display:none!important}</style>
</head><body><nav hidden aria-label="Chat history"><button id="newChatButton">New Chat</button><div id="chatHistory"></div></nav>
<div class="chat-app"><main class="chat-main"><header class="chat-topbar"><span>Artist performance</span><div class="chat-topbar-actions"><button type="button" id="fixtureOpenMind">Top of Mind</button></div></header>
<section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" rows="1" aria-label="Message"></textarea><button id="sendChatButton" type="submit" aria-label="Send message">↑</button></form></div>
</main></div><aside id="chatNotificationDrawer" class="chat-notification-drawer" hidden><header class="chat-notification-drawer-head"><div><strong>Activity Center</strong></div><button id="fixtureCloseMind" type="button" aria-label="Close Top of Mind">×</button></header><nav class="chat-notification-tabs" aria-label="Activity view"><button type="button" class="active">Top of Mind</button></nav><div class="chat-notification-drawer-body"><div class="agent-top-of-mind" data-agent-top-of-mind></div></div></aside>
<script>window.STONEFELLOW_CHAT=<?=json_encode($chat,JSON_HEX_TAG|JSON_HEX_AMP)?>;window.VP3_MUSIC_PERFORMANCE_V1=<?=json_encode($performance,JSON_HEX_TAG|JSON_HEX_AMP)?>;window.STONEFELLOW_NOTIFICATION_DRAWER=<?=json_encode($mind,JSON_HEX_TAG|JSON_HEX_AMP)?>;</script>
<script src="/chat-music-performance-v1.js"></script><script src="/chat.js"></script><script src="/agent-top-of-mind-v1.js"></script>
<script>document.getElementById('fixtureOpenMind').addEventListener('click',()=>{const drawer=document.getElementById('chatNotificationDrawer');drawer.hidden=false;drawer.classList.add('open');document.body.classList.add('chat-notification-drawer-open');window.dispatchEvent(new CustomEvent('vp3:activity-center-view',{detail:{topOfMindHost:drawer.querySelector('[data-agent-top-of-mind]'),open:true,tab:'brain'}}));});document.getElementById('fixtureCloseMind').addEventListener('click',()=>{const drawer=document.getElementById('chatNotificationDrawer');drawer.hidden=true;drawer.classList.remove('open');document.body.classList.remove('chat-notification-drawer-open');window.dispatchEvent(new CustomEvent('vp3:activity-center-view',{detail:{open:false,tab:'brain'}}));});</script>
</body></html>`);
    const router=join(f.root,'router.php'),source=readFileSync(router,'utf8'),boundary="if($path==='/health')";
    assert.equal(source.split(boundary).length,2,'The inherited router has one health dispatch boundary.');
    writeFileSync(router,source.replace(boundary,`if(in_array($path,json_decode('${JSON.stringify(assets.map(name=>'/'+name))}',true))){header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':'text/javascript'));readfile(__DIR__.$path);return;}
if($path==='/chat.php'){require __DIR__.'/_fixture-performance-page.php';return;}
if($path==='/music-workspace.php'){require __DIR__.$path;return;}
${boundary}`));
    const helper=(action,extra={})=>f.json('/api/_fixture-music-performance.php',{action,csrf_token:'fixture',...extra});
    const installed=await helper('install');assert.equal(installed.response.status,200,installed.raw);assert.equal(installed.data.ok,true);
    const aggregateCalls=()=>existsSync(join(f.root,'fixture-performance-aggregates.jsonl'))
      ?readFileSync(join(f.root,'fixture-performance-aggregates.jsonl'),'utf8').trim().split('\n').filter(Boolean).map(line=>JSON.parse(line)):[];
    return {...f,seed:installed.data.seed,workingAttentionBinding:installed.data.binding,helper,aggregateCalls,
      performance:(action,extra={},headers={})=>f.json('/api/music-performance-v1.php',
        {protocol:'vp3_music_performance_v1',action,agent_id:7,conversation_id:14,csrf_token:'fixture',...extra},headers),
      chat:(message,extra={},headers={})=>f.chat(message,{music_performance_request_id:randomUUID(),...extra},headers),
      rows:async(sql,args=[])=>(await helper('query',{sql,args})).data.rows,
      counts:async()=>(await helper('counts')).data.counts,
      get logs(){return f.logs;},get cookie(){return f.cookie;}};
  }catch(error){
    const details=f.logs.split('\n').filter(line=>!/ Accepted$| Closing$/.test(line)).slice(-35).join('\n');
    f.close();throw new Error(String(error)+'\n'+details,{cause:error});
  }
}
