import assert from 'node:assert/strict';
import {appendFileSync,copyFileSync,existsSync,readFileSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicHistoryRuntimeFixture} from './music-history-runtime-fixture-v1.mjs';

/** Actual PHP endpoints, typed/NDJSON controllers and canonical worker receipts. */
export async function startMediaResearchFixture(){
  const f=await startMusicHistoryRuntimeFixture();
  try{
    const repo=fileURLToPath(new URL('../',import.meta.url));
    appendFileSync(join(f.root,'includes/bootstrap.php'),
      "\nfunction user_has_role(string $role,?array $user=null):bool{return in_array($role,user_account_types_for_user_id((int)(($user??current_user())['id']??0)),true);}\n"
      +"require_once __DIR__.'/artist-workspaces-v104.php';\nrequire_once __DIR__.'/artist-workspace-v181.php';\n");
    const replaceFunction=(file,name,replacement)=>{
      const target=join(f.root,file),original=readFileSync(target,'utf8');
      const pattern=new RegExp('function '+name+'\\([^]*?(?=\\nfunction )');
      const updated=original.replace(pattern,replacement+'\n');
      assert.notEqual(updated,original,'Controlled external boundary exists: '+name);writeFileSync(target,updated);
    };
    // Replace only outbound provider transports in the disposable copy. The
    // collector, evidence validation, Chat writer and replay remain production.
    replaceFunction('includes/agent-tools-v84.php','booking_agent_web_search_response',`function booking_agent_web_search_response(string $query,int $limit=8,int $timeout=9): array {
 db()->prepare('INSERT INTO fixture_research_provider_calls(kind,subject) VALUES(?,?)')->execute(['search',$query]);
 $url='https://research.example/direct/'.hash('sha256',$query);
 return ['ok'=>true,'results'=>[['url'=>$url,'title'=>'Official public research details'],['url'=>$url.'/more','title'=>'Related current listing']]];
}`);
    replaceFunction('includes/cloud-mission-web-v1.php','cloud_mission_web_request_v1',`function cloud_mission_web_request_v1(string $url,array $domains,callable $charge,?callable $resolver=null,int $timeout=8): array {
 $charge();db()->prepare('INSERT INTO fixture_research_provider_calls(kind,subject) VALUES(?,?)')->execute(['page',$url]);
 return ['status'=>200,'content_type'=>'text/plain','body'=>'The official guide explains how to review current details before choosing the next step. Updated public source information remains available on the original page.'];
}`);
    // Controlled plaintext transport is available without an HTML DOM driver.
    replaceFunction('includes/cloud-mission-web-v1.php','cloud_mission_web_ready_v1','function cloud_mission_web_ready_v1(): bool {return true;}');
    const modelPath=join(f.root,'tests/fixtures/initiative-chat-loop-http.php');
    const modelSource=readFileSync(modelPath,'utf8');
    const modelBoundary="$input=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);";
    assert.equal(modelSource.split(modelBoundary).length,2,'Fixture model boundary remains unique.');
    writeFileSync(modelPath,modelSource.replace(modelBoundary,modelBoundary+`
    if(in_array($protocol,['vp3.topic-research.v1','vp3.artist-research.v1'],true))return ['ok'=>true,'answer'=>json_encode(['findings'=>[
      ['source'=>$input['sources'][0]['source'],'quote'=>'The official guide explains how to review current details before choosing the next step.']
    ]],JSON_THROW_ON_ERROR)];`));
    for(const file of ['api/media-research-v1.php','api/media-research-reminder-v1.php','api/agent-reminders-v1.php',
      'api/initiative-research-status-v1.php','tests/fixtures/media-research-v1.php'])
      if(existsSync(join(repo,file)))copyFileSync(join(repo,file),join(f.root,file));
    const assets=['chat.js','chat.css','team-chat-v109.css','chat-media-research-v1.js','chat-media-research-v1.css',
      'chat-specialist-rail-v1.js','chat-specialist-rail-v1.css','chat-research-specialist-v1.js','chat-research-specialist-v1.css'];
    for(const file of assets)if(existsSync(join(repo,file)))copyFileSync(join(repo,file),join(f.root,file));
    writeFileSync(join(f.root,'api/_fixture-media-research.php'),`<?php
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/tests/fixtures/media-research-v1.php';
require_once dirname(__DIR__).'/includes/agent-media-research-v1.php';
header('Content-Type: application/json');
$input=json_decode((string)file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($input['csrf_token']??null)!=='fixture'){http_response_code(403);echo '{"ok":false}';exit;}
if(($input['action']??null)==='install'){
 vp3_media_research_schema_v1(db());reminder_schema_v1(db());
 require_once dirname(__DIR__).'/includes/cloud-missions-v1.php';cloud_mission_schema_v1(db());
 if(!column_exists('chat_conversations','artist_workspace_id'))db()->exec('ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id INTEGER');
 db()->exec('CREATE TABLE IF NOT EXISTS fixture_research_provider_calls(kind TEXT,subject TEXT)');
 if(!table_exists('fixture_media_research_seed')){
  $scope=media_research_fixture_context_v1(db(),1,7,14);
  $interest=media_research_fixture_interest_v1(db(),$scope,'wood fired oven temperature');
  $seed=[];
  foreach(['private','pending','delivered'] as $delivery)$seed[$delivery]=media_research_fixture_run_v1(db(),$scope,$interest,'http-'.$delivery,$delivery);
  $seed['empty']=media_research_fixture_run_v1(db(),$scope,$interest,'http-empty','private',true);
  $seed['old']=media_research_fixture_run_v1(db(),$scope,$interest,'http-old','private',false,3*86400);
  db()->exec('CREATE TABLE fixture_media_research_seed(payload TEXT)');
  db()->prepare('INSERT INTO fixture_media_research_seed VALUES(?)')->execute([json_encode($seed,JSON_THROW_ON_ERROR)]);
 }
 echo json_encode(['ok'=>true,'seed'=>json_decode(db()->query('SELECT payload FROM fixture_media_research_seed')->fetchColumn(),true),
  'binding'=>vp3_catch_up_page_binding_v1(current_user())],JSON_THROW_ON_ERROR);exit;
}
if(($input['action']??null)==='query'){
 $q=db()->prepare($input['sql']);$q->execute($input['args']??[]);echo json_encode(['ok'=>true,'rows'=>$q->fetchAll(PDO::FETCH_ASSOC)],JSON_THROW_ON_ERROR);exit;
}
if(($input['action']??null)==='more'){
 $scope=media_research_fixture_context_v1(db(),1,7,14);
 $interest=media_research_fixture_interest_v1(db(),$scope,(string)($input['title']??'public garden planning'));
 $out=[];for($i=0;$i<min(25,max(1,(int)($input['count']??1)));$i++)$out[]=media_research_fixture_run_v1(db(),$scope,$interest,'extra-'.$i.'-'.bin2hex(random_bytes(4)));
 echo json_encode(['ok'=>true,'runs'=>$out],JSON_THROW_ON_ERROR);exit;
}
if(($input['action']??null)==='counts'){
 echo json_encode(['ok'=>true,'counts'=>media_research_fixture_counts_v1(db())],JSON_THROW_ON_ERROR);exit;
}
if(($input['action']??null)==='tick'){
 $delivered=reminder_tick_v1(db(),1,new DateTimeImmutable((string)$input['now']));
 echo json_encode(['ok'=>true,'delivered'=>$delivered],JSON_THROW_ON_ERROR);exit;
}
throw new RuntimeException('Unknown research fixture action.');
`);
    writeFileSync(join(f.root,'_fixture-research-page.php'),`<?php
require __DIR__.'/includes/bootstrap.php';
$cid=(int)($_GET['conversation_id']??14);$agent=(int)($_GET['agent_id']??7);$owner=(int)current_user()['id'];
$binding=vp3_catch_up_page_binding_v1(current_user());
$chat=['userId'=>$owner,'agentId'=>$agent,'endpoint'=>'/api/chat-v236.php?agent='.$agent,'csrf'=>csrf_token(),
 'initialConversationId'=>$cid,'initialView'=>'chat','workingAttentionBinding'=>$binding];
$research=['endpoint'=>'/api/media-research-v1.php','reminderEndpoint'=>'/api/media-research-reminder-v1.php',
 'ownerKey'=>(string)$owner,'agentId'=>$agent,'csrfToken'=>csrf_token(),'workingAttentionBinding'=>$binding,'timezone'=>'UTC'];
header('Content-Type: text/html; charset=UTF-8');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Media research acceptance</title><link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/team-chat-v109.css"><link rel="stylesheet" href="/chat-media-research-v1.css">
<link rel="stylesheet" href="/chat-specialist-rail-v1.css"><link rel="stylesheet" href="/chat-research-specialist-v1.css">
<style>body{margin:0;background:#f4f6f9;font-family:Arial,sans-serif}.chat-app{min-height:100vh;grid-template-columns:minmax(0,1fr)}.chat-main{min-width:0}.chat-topbar{padding:12px 16px;background:#fff;border-bottom:1px solid #d9e1e8}#chatForm{display:flex;gap:8px;padding:12px}#chatInput{flex:1;min-width:0;min-height:48px}#sendChatButton{min-height:48px}[hidden]{display:none!important}</style>
</head><body><nav hidden aria-label="Chat history"><button id="newChatButton">New Chat</button><div id="chatHistory"></div></nav>
<div class="chat-app"><main class="chat-main"><header class="chat-topbar"><span>Media &amp; Entertainment</span><div class="chat-topbar-actions"><button type="button" data-media-research-open>Research library</button></div></header>
<section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" rows="1" aria-label="Message"></textarea><button id="sendChatButton" type="submit" aria-label="Send message">↑</button></form></div>
</main></div><aside class="sf-online-rail-v109" id="sfOnlineRailV109"><div id="sfChatSettingsRailSlotV132"></div></aside>
<script>window.STONEFELLOW_CHAT=<?=json_encode($chat,JSON_HEX_TAG|JSON_HEX_AMP)?>;window.VP3_MEDIA_RESEARCH_V1=<?=json_encode($research,JSON_HEX_TAG|JSON_HEX_AMP)?>;
window.VP3_CHAT_RESEARCH_SPECIALIST_V1={endpoint:'/api/initiative-research-status-v1.php',ownerKey:String(window.STONEFELLOW_CHAT.userId),agentId:window.STONEFELLOW_CHAT.agentId};</script>
<script src="/chat-specialist-rail-v1.js"></script><script src="/chat-research-specialist-v1.js"></script><script src="/chat-media-research-v1.js"></script><script src="/chat.js"></script>
</body></html>`);
    const router=join(f.root,'router.php');
    const original=readFileSync(router,'utf8');
    const boundary="if($path==='/health')";
    assert.equal(original.split(boundary).length,2,'Inherited router health boundary remains unique.');
    const files=JSON.stringify(assets.map(name=>'/'+name));
    writeFileSync(router,original.replace(boundary,`if(in_array($path,json_decode('${files}',true),true)){
 header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':'text/javascript'));readfile(__DIR__.$path);return;
}
if($path==='/chat.php'){require __DIR__.'/_fixture-research-page.php';return;}
${boundary}`));
    const helper=(action,extra={})=>f.json('/api/_fixture-media-research.php',{action,csrf_token:'fixture',...extra});
    const installed=await helper('install');
    assert.equal(installed.response.status,200,installed.raw);assert.equal(installed.data.ok,true);
    return {...f,seed:installed.data.seed,workingAttentionBinding:installed.data.binding,helper,
      research:(action,extra={},headers={})=>f.json('/api/media-research-v1.php',
        {action,csrf_token:'fixture',agent_id:7,conversation_id:14,...extra},headers),
      reminder:(extra={},headers={})=>f.json('/api/media-research-reminder-v1.php',
        {csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:14,...extra},headers),
      rows:async(sql,args=[])=>(await helper('query',{sql,args})).data.rows,
      counts:async()=>(await helper('counts')).data.counts,
      get logs(){return f.logs;},get cookie(){return f.cookie;}};
  }catch(error){f.close();throw error;}
}
