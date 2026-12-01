import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicChatFixture} from './music-chat-fixture-v1.mjs';

const repository=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const php=value=>`json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'),true,512,JSON_THROW_ON_ERROR)`;
export const musicDiscoveryProtocol='vp3_music_discovery_v1';
export const musicDiscoveryRoute='/api/music-discovery-v1.php';

/** The established actual Chat host plus canonical discovery seed, public
 * profile controller and existing research reader. No discovery response,
 * music authority, Player proof or canonical metadata writer is substituted. */
export async function startMusicDiscoveryFixture({research=true}={}){
  const previousPhp=process.env.PHP_BINARY;
  if(process.env.VP3_PHP_BINARY)process.env.PHP_BINARY=process.env.VP3_PHP_BINARY;
  let chat,copy;
  // Build every derived PHP dispatcher and asset before the host starts serving
  // requests. Database seeds below still use the established canonical writers.
  try{chat=await startMusicChatFixture({prepare:({root})=>{
    copy=file=>{const target=path.join(root,file);fs.mkdirSync(path.dirname(target),{recursive:true});fs.copyFileSync(path.join(repository,file),target);};
    for(const file of ['api/music-discovery-v1.php','api/music-session-v1.php','api/media-research-v1.php','api/media-research-reminder-v1.php',
      'tests/fixtures/music-discovery-v1.php','tests/fixtures/music-history-v1.php','tests/fixtures/music-history-audio-v1.json','profile.php','track.php',
      'artist-track-audio.php','artist-album-cover.php','artist-track-cover.php','chat-media-research-v1.js','chat-media-research-v1.css','stonefellow-ui.css']){
      if(fs.existsSync(path.join(repository,file)))copy(file);
    }
    for(const file of fs.readdirSync(repository))if(/^(?:profile|agent-orb|voice-lease|member-|chat-notifications-drawer|vp3-authenticated-runtime-bridge|chat-header-ui|chat-canvas-media).*\.(?:css|js)$/.test(file))copy(file);
    const hostFile=path.join(root,'tests/fixtures/music-chat-v1.php');
    const hostSource=fs.readFileSync(hostFile,'utf8');
    assert.equal(hostSource.split('return parent::prepare($query,$options);').length,2,'The actual host SQL compatibility seam is required');
    fs.writeFileSync(hostFile,hostSource.replace('return parent::prepare($query,$options);',`
        // Execute the unchanged optional Profile visit writer on SQLite using
        // its actual unique key; music queries retain the established adapter.
        if(str_contains($query,'INSERT INTO profile_visit_sessions')&&str_contains($query,'ON DUPLICATE KEY UPDATE')){
            $query=str_replace('ON DUPLICATE KEY UPDATE','ON CONFLICT(owner_user_id,session_key) DO UPDATE SET',$query);
            $query=preg_replace('/VALUES\\((\\w+)\\)/','excluded.$1',$query);
        }
        return parent::prepare($query,$options);`));
    const permissions=fs.readFileSync(path.join(repository,'includes/permissions.php'),'utf8');
    const visibility=permissions.match(/^function visibility_options\(\): array\s*\{[\s\S]*?^\}/m)?.[0];
    const validVisibility=permissions.match(/^function valid_visibility\(string \$visibility\): bool\s*\{[\s\S]*?^\}/m)?.[0];
    assert.ok(visibility&&validVisibility,'Canonical visibility vocabulary is required');
    const roleHelpers=['user_roles','valid_role','permission_current_read_suffix_v1','user_account_types_for_user_id','user_roles_for_user','user_has_role'].map(name=>{
      const source=permissions.match(new RegExp('^function '+name+'\\([^]*?^\\}','m'))?.[0];
      assert.ok(source,'Canonical artwork permission helper is required: '+name);return source;
    }).join('\n');
    fs.appendFileSync(path.join(root,'includes/bootstrap.php'),`
${visibility}
${validVisibility}
${roleHelpers}
require_once __DIR__.'/music-discovery-v1.php';
require_once __DIR__.'/music-session-v1.php';
require_once __DIR__.'/artist-music-v185.php';
require_once __DIR__.'/profile-agent.php';
require_once __DIR__.'/profile-agent-runtime.php';
require_once __DIR__.'/agent-commerce-v800.php';
require_once __DIR__.'/agent-catch-up-v1.php';
if(!empty($_SERVER['HTTP_X_TEST_PARTICIPANT']))$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant_id'=>22];
`);
    // Isolated member chrome, matching the established native music fixtures.
    // The public profile controller, identity/visibility lookup and music markup
    // are untouched; unrelated signed-in voice/navigation services are omitted.
    fs.writeFileSync(path.join(root,'includes/member-header.php'),`<header class="chat-topbar member-header" data-member-header><div class="chat-topbar-title member-header-title"><strong><?= e($memberHeaderTitle??'Profile') ?></strong><span><?= e($memberHeaderSubtitle??'') ?></span></div></header><link rel="stylesheet" href="/chat-header-ui.css" data-member-header-ui><link rel="stylesheet" href="/member-page-scroll.css" data-member-page-scroll>`);
    for(const username of ['dawn-ensemble','other-dawn']){
      const directory=path.join(root,username);fs.mkdirSync(directory,{recursive:true});
      fs.writeFileSync(path.join(directory,'index.php'),`<?php $_GET['username']='${username}';require dirname(__DIR__).'/profile.php';`);
    }

    // Preserve the established real Chat renderer and Player bridge; add only
    // the production discovery/research module configuration at the host seam.
    fs.writeFileSync(path.join(root,'chat.php'),`<?php
require __DIR__.'/includes/bootstrap.php';
ob_start();music_chat_http_page_v1();$html=(string)ob_get_clean();
$scope=['endpoint'=>'/api/music-discovery-v1.php','csrf'=>csrf_token(),'userId'=>(int)(current_user()['id']??0),'agentId'=>(int)($_GET['agent_id']??7)];
$session=['endpoint'=>'/api/music-session-v1.php','csrf'=>csrf_token(),'userId'=>$scope['userId'],'agentId'=>$scope['agentId'],'conversationId'=>(int)($_GET['conversation_id']??42)];
$binding=vp3_catch_up_page_binding_v1(current_user());
$research=['endpoint'=>'/api/media-research-v1.php','reminderEndpoint'=>'/api/media-research-reminder-v1.php','csrfToken'=>csrf_token(),'ownerKey'=>(string)$scope['userId'],'agentId'=>$scope['agentId'],'workingAttentionBinding'=>$binding,'timezone'=>'UTC'];
$extra='<link rel="stylesheet" href="/assets/css/music-discovery-v1.css"><link rel="stylesheet" href="/assets/css/music-session-v1.css"><link rel="stylesheet" href="/chat-media-research-v1.css"><script>window.VP3_MUSIC_DISCOVERY_V1_CONFIG='.json_encode($scope,JSON_HEX_TAG|JSON_HEX_AMP).';window.VP3_MUSIC_SESSION_V1_CONFIG='.json_encode($session,JSON_HEX_TAG|JSON_HEX_AMP).';window.VP3_MEDIA_RESEARCH_V1='.json_encode($research,JSON_HEX_TAG|JSON_HEX_AMP).';window.STONEFELLOW_CHAT.workingAttentionBinding='.json_encode($binding).';</script><script src="/assets/js/music-discovery-v1.js"></script><script src="/assets/js/music-session-v1.js"></script><script src="/chat-media-research-v1.js"></script>';
$player='<section class="chat-canvas-view chat-player-canvas" data-chat-view="player" hidden><header class="chat-player-page-head"><div><span>Stonefellow</span><h1>Player</h1><p>Your signed-in music home.</p></div></header></section>';
$html=str_replace('<div id="chatWelcome" hidden></div>','<div id="chatWelcome" hidden></div>'.$player,$html);
$html=str_replace('<header class="fixture-top">','<header class="fixture-top"><button type="button" class="vp3-music-history-launch" data-chat-view-target="chat">Chat</button><button type="button" class="vp3-music-history-launch" data-chat-view-target="player">Player</button> ',$html);
echo str_replace('<script src="/chat.js"></script>',$extra.'<script src="/chat.js"></script>',$html);
`);
  }});}
  finally{if(previousPhp===undefined)delete process.env.PHP_BINARY;else process.env.PHP_BINARY=previousPhp;}
  try{
    const seed=JSON.parse(chat.run("require STONEFELLOW_ROOT.'/tests/fixtures/music-discovery-v1.php';echo json_encode(music_discovery_fixture_v1(db()),JSON_THROW_ON_ERROR);"));
    const researchSeed=research?JSON.parse(chat.run(`require STONEFELLOW_ROOT.'/tests/fixtures/music-discovery-v1.php';echo json_encode(music_discovery_research_fixture_v1(db(),${php(seed)}),JSON_THROW_ON_ERROR);`)):null;
    chat.run(`require STONEFELLOW_ROOT.'/tests/fixtures/music-history-v1.php';music_history_fixture_schema_v1(db());vp3_music_session_schema_v1(db());db()->exec("INSERT OR IGNORE INTO user_agent_data_rules VALUES(7,'knowledge','playback-history','allow')");`);
    const session=JSON.parse(chat.run(`$s=vp3_music_session_checkpoint_v1(db(),current_user(),7,42,[${php(seed.selections.native)}],0,null,0,music_song_metadata_v1_uuid());echo json_encode($s,JSON_THROW_ON_ERROR);`));
    seed.selections.session={kind:'session',session_id:session.session.session.id,revision:session.session.session.revision,index:0};
    seed.session=session;

    // The native public profile's unrelated host tables use its own production
    // column declarations, translated to SQLite at fixture installation time.
    // Current profile/artist lookup and music projections remain real functions.
    const profileSource=fs.readFileSync(path.join(repository,'includes/profile-agent.php'),'utf8');
    for(const match of profileSource.matchAll(/CREATE TABLE IF NOT EXISTS (\w+) \(([\s\S]*?)\) ENGINE=/g)){
      const table=match[1],columns=[];
      for(const original of match[2].split('\n')){
        let line=original.trim().replace(/,$/,'');if(!/^[a-z][a-z0-9_]*\s/i.test(line)||/^(?:UNIQUE|INDEX|KEY|CONSTRAINT|FOREIGN|PRIMARY)\b/i.test(line))continue;
        line=line.replace(/\s+UNSIGNED\b/gi,'').replace(/\s+ON UPDATE CURRENT_TIMESTAMP/gi,'').replace(/\b(?:LONGTEXT|MEDIUMTEXT)\b/gi,'TEXT');
        if(/\bAUTO_INCREMENT\b/.test(line))line=line.replace(/\b(?:BIGINT|INT)\b/i,'INTEGER').replace(/\s+AUTO_INCREMENT\b/,'').replace(/PRIMARY KEY/,'PRIMARY KEY AUTOINCREMENT');
        columns.push(line);
      }
      chat.run(`db()->exec(${php('CREATE TABLE IF NOT EXISTS '+table+' ('+columns.join(',')+')')});`);
      const existing=new Set(chat.readDb('PRAGMA table_info('+table+')').map(row=>row.name));
      for(const column of columns){const name=column.split(/\s/)[0];if(!existing.has(name))chat.run(`db()->exec(${php('ALTER TABLE '+table+' ADD COLUMN '+column.replace(/\s+PRIMARY KEY(?: AUTOINCREMENT)?/,'').replace(/DEFAULT CURRENT_TIMESTAMP/,"DEFAULT '2026-01-01 00:00:00'"))});`);}
      for(const index of match[2].matchAll(/UNIQUE KEY (\w+) \(([^)]+)\)/g))chat.run(`db()->exec(${php('CREATE UNIQUE INDEX IF NOT EXISTS '+index[1]+' ON '+table+' ('+index[2]+')')});`);
    }
    chat.run("db()->exec(\"ALTER TABLE users ADD COLUMN avatar_path VARCHAR(500) DEFAULT ''\");db()->exec(\"ALTER TABLE users ADD COLUMN email VARCHAR(190) DEFAULT ''\");");
    const request=async(action,fields={},options={})=>{
      const response=await chat.postJson(musicDiscoveryRoute,{protocol:musicDiscoveryProtocol,action,agent_id:7,conversation_id:42,selection:seed.selections.native,...fields},options);
      return {status:response.status,data:await chat.json(response),headers:response.headers};
    };
    const checked=async(promise,status=200)=>{const r=await promise;assert.equal(r.status,status,JSON.stringify(r.data)+'\n'+chat.logs);assert.equal(r.data.ok,status===200);return r.data;};
    const execute=(sql,args=[])=>chat.run(`$q=db()->prepare(${php(sql)});$q->execute(${php(args)});`);
    const snapshot=()=>Object.fromEntries(chat.readDb("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name").map(({name})=>[name,chat.readDb('SELECT * FROM '+name).map(row=>JSON.stringify(row)).sort()]));
    const addCurrentResearch=()=>{
      assert.ok(researchSeed,'Historical canonical research is required');
      return JSON.parse(chat.run(`require STONEFELLOW_ROOT.'/tests/fixtures/music-discovery-v1.php';require_once STONEFELLOW_ROOT.'/includes/agent-media-research-v1.php';require_once STONEFELLOW_ROOT.'/includes/agent-initiative-native-music-v1.php';echo json_encode(music_discovery_research_current_fixture_v1(db(),${php(researchSeed)}),JSON_THROW_ON_ERROR);`));
    };
    // Canonical already-prepared cache fixture, attached to the exact immutable
    // worker result and completion receipt. The tested follow-up never prepares
    // this cache, searches a provider or delivers a Chat message.
    const prepareResearchVideos=(reference,{expiresAt=Math.floor(Date.now()/1000)+3600}={})=>{
      assert.equal(reference.kind,'initiative');assert.ok(Number.isSafeInteger(reference.run_id)&&reference.run_id>0);
      const video=(video_id,title,made_for_kids=false)=>({video_id,title,channel_title:'Dawn Ensemble official',made_for_kids,
        url:'https://www.youtube.com/watch?v='+video_id,thumbnail_url:'https://i.ytimg.com/vi/'+video_id+'/default.jpg'});
      const playlist={query:'Dawn Ensemble',suggestion_kind:'playlist',initiative_suggestion:true,music_suggestion:true,
        suggestion_reason:'Verified videos for this exact research.',expires_at:expiresAt,videos:[
          video('vp300000001','Dawn Ensemble — official performance'),video('vp300000002','Dawn Ensemble — live session'),
          video('vp300000003','Child-directed result',true),video('vp300000004','Unknown eligibility',null),
          video('invalid','Invalid video identity'),video('vp300000001','Duplicate original video'),
        ]};
      const value=JSON.parse(chat.run(`
require_once STONEFELLOW_ROOT.'/includes/agent-media-research-v1.php';
require_once STONEFELLOW_ROOT.'/includes/agent-initiative-youtube-playlist-v1.php';
$reference=${php(reference)};$playlist=${php(playlist)};$pdo=db();
vp3_initiative_youtube_playlist_install_v1($pdo);
$q=$pdo->prepare('SELECT result_json FROM agent_workflow_actions WHERE run_id=? AND owner_user_id=11');$q->execute([$reference['run_id']]);
$result=json_decode((string)$q->fetchColumn(),true,64,JSON_THROW_ON_ERROR);
$result['initiative_tool_result']['output']['playlist_run_id']=$reference['run_id'];
$work=vp3_initiative_research_tool_result_v1($result['initiative_tool_result']);
if($work===null)throw new RuntimeException('Prepared research fixture must pass the canonical work validator.');
$result['initiative_tool_result']=$work;$json=json_encode($result,JSON_THROW_ON_ERROR);
$pdo->prepare('UPDATE agent_workflow_actions SET result_json=? WHERE run_id=? AND owner_user_id=11')->execute([$json,$reference['run_id']]);
$pdo->prepare('UPDATE agent_workflow_receipts SET result_json=? WHERE run_id=? AND owner_user_id=11')->execute([$json,$reference['run_id']]);
vp3_initiative_youtube_playlist_remove_v1($pdo,11,$reference['run_id']);
vp3_initiative_youtube_playlist_store_v1($pdo,11,$reference['run_id'],$playlist);
echo json_encode(vp3_media_research_read_v1($pdo,current_user(),7,42,$reference),JSON_THROW_ON_ERROR);
`));
      return {research:value,playlist};
    };
    return {...chat,chat,seed,researchSeed,request,checked,execute,snapshot,copy,addCurrentResearch,prepareResearchVideos,get logs(){return chat.logs;}};
  }catch(error){chat.close();throw error;}
}
