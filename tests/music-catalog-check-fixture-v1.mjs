import assert from 'node:assert/strict';
import {appendFileSync,copyFileSync,existsSync,mkdirSync,readFileSync,writeFileSync} from 'node:fs';
import {dirname,join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicPerformanceFixture} from './music-performance-fixture-v1.mjs';

/** Actual private Chat and NDJSON host. The metadata fixture's owner11 auth
 * adapter is never imported here: this host remains owner1/Agent7/Chat14. */
export async function startMusicCatalogCheckFixture(){
  const f=await startMusicPerformanceFixture();
  try{
    const repository=fileURLToPath(new URL('../',import.meta.url));
    const copy=file=>{mkdirSync(dirname(join(f.root,file)),{recursive:true});copyFileSync(join(repository,file),join(f.root,file));};
    for(const file of ['api/music-catalog-check-v1.php','api/music-catalog-review-v1.php','api/music-song-metadata-v1.php',
      'tests/fixtures/music-catalog-review-v1.php','music-catalog-review.php'])copy(file);
    const assets=['chat-music-catalog-check-v1.js','chat-music-catalog-check-v1.css','chat-voice.js',
      'assets/js/music-catalog-review-v1.js','assets/css/music-catalog-review-v1.css'];
    for(const file of assets)if(existsSync(join(repository,file)))copy(file);
    const modelPath=join(f.root,'tests/fixtures/initiative-chat-loop-http.php');
    let source=readFileSync(modelPath,'utf8');
    // The inherited background-only calendar adapter required four arguments.
    // Generic foreground Chat uses the production helper's optional arguments;
    // keep an empty unrelated calendar context without claiming provider reads.
    const calendar='function calendar_schedule_awareness_snapshot_v1330(PDO $pdo,array $user,DateTimeImmutable $now,int $days,bool $includeHomeServer=true):array';
    assert.ok(source.includes(calendar),'The inherited calendar host seam must be explicit.');
    source=source.replace(calendar,'function calendar_schedule_awareness_snapshot_v1330(PDO $pdo,array $user,?DateTimeImmutable $now=null,int $days=7,bool $includeHomeServer=true):array')
      .replace("if($includeHomeServer)throw new LogicException('Background preparation cannot discover another calendar.');","if($includeHomeServer&&func_num_args()>2)throw new LogicException('Background preparation cannot discover another calendar.');");
    const boundary="return ['ok'=>true,'answer'=>json_encode($plan,JSON_THROW_ON_ERROR)];";
    assert.equal(source.split(boundary).length,2,'The inherited performance model adapter has one canonical plan response.');
    writeFileSync(modelPath,source.replace(boundary,String.raw`
      if(preg_match('/catalog (?:metadata|review)|metadata (?:review|check)|catalog check/i',$query)){
        $plan=['operation'=>'music_catalog_review','ids'=>['music.catalog.review'],'filters'=>[]];
        if(preg_match('/workspace\s+(\d+)/i',$query,$match))$plan['workspace_id']=(int)$match[1];
      }
      if(table_exists('fixture_catalog_check_plans')){
        $override=db()->prepare('SELECT plan_json FROM fixture_catalog_check_plans WHERE query=?');$override->execute([$query]);
        $rawPlan=$override->fetchColumn();if(is_string($rawPlan))$plan=json_decode($rawPlan,true,32,JSON_THROW_ON_ERROR);
      }
      `+boundary));
    const permissions=readFileSync(join(repository,'includes/permissions.php'),'utf8');
    for(const name of ['visibility_options','valid_visibility']){
      const helper=permissions.match(new RegExp('^function '+name+'\\([^\\n]*\\)(?:: [^\\n]+)?\\s*\\{[\\s\\S]*?^\\}','m'))?.[0];
      assert.ok(helper,'The canonical '+name+' helper must be available.');
      appendFileSync(join(f.root,'includes/bootstrap.php'),'\nif(!function_exists(\''+name+'\')){'+helper+'}\n');
    }
    appendFileSync(join(f.root,'includes/bootstrap.php'),String.raw`
require_once __DIR__.'/artist-media-v182.php';
require_once __DIR__.'/artist-music-v185.php';
require_once __DIR__.'/agent-surface-context-v131.php';
require_once __DIR__.'/music-catalog-review-v1.php';
require_once __DIR__.'/music-catalog-review-chat-v1.php';
require_once __DIR__.'/../tests/fixtures/music-catalog-review-v1.php';
class MusicCatalogCheckHttpStatement extends MusicPerformanceHttpStatement{
 protected function __construct(){}
 public function execute(?array $params=null):bool{
  $stack=array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function');
  if(in_array('vp3_music_catalog_review_list_v1',$stack,true)&&empty($GLOBALS['catalogCheckFixtureScanned'])){
   $GLOBALS['catalogCheckFixtureScanned']=true;
   file_put_contents(STONEFELLOW_ROOT.'/fixture-catalog-scans.jsonl',json_encode(['path'=>$_SERVER['REQUEST_URI']??'cli'])."\n",FILE_APPEND|LOCK_EX);
  }
  $ok=parent::execute($params);
  if(str_starts_with($this->queryString,'UPDATE music_catalog_review_results_v1 SET assistant_message_id='))
   $GLOBALS['catalogCheckFixtureBound']=true;
  $mode=$GLOBALS['catalogCheckFixtureRace']??'';
  $laterCollector=str_starts_with($mode,'tom_')&&in_array('vp3_music_performance_latest_reviewed_v1',$stack,true)
   &&in_array('vp3_top_of_mind_v1',$stack,true);
  $laterHistoryRow=str_starts_with($mode,'history_')&&in_array('vp3_agent_chat_catalog_check_history_v1',$stack,true)
   &&str_contains($this->queryString,'FROM artist_workspaces_v181 WHERE id=')&&(int)($params[0]??0)===331;
  $finalOwnerCheck=in_array('vp3_agent_chat_followthrough_owner_v2160',$stack,true)
   &&!in_array('vp3_music_catalog_check_chat_bind_reply_v1',$stack,true);
  $afterBind=$mode==='release'&&!empty($GLOBALS['catalogCheckFixtureBound'])&&$finalOwnerCheck
   &&in_array('vp3_agent_chat_catalog_check_finish_v1',$stack,true);
  $afterReplay=$mode==='replay'&&$finalOwnerCheck&&in_array('vp3_agent_chat_catalog_check_replay_v1',$stack,true)
   &&!in_array('vp3_music_catalog_check_chat_replay_v1',$stack,true);
  if(empty($GLOBALS['catalogCheckFixtureRaceFired'])&&($laterCollector||$laterHistoryRow||$afterBind||$afterReplay)){
   $GLOBALS['catalogCheckFixtureRaceFired']=true;
   // This is a real second SQLite connection, never a substituted SELECT result.
   $writer=new PDO((string)getenv('VP3_IMAGE_TEST_DSN'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>2]);
   if(str_ends_with($mode,'_source')){
    $seed=json_decode($writer->query('SELECT payload FROM fixture_catalog_check_seed')->fetchColumn(),true);
    $writer->prepare('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=?')->execute(['Changed during final catalog projection',$seed['shared_catalog_ids'][0]]);
   }else $writer->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
   $writer->exec('UPDATE fixture_catalog_check_race SET fired=fired+1 WHERE id=1');
  }
  return $ok;
 }
}
db()->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogCheckHttpStatement::class]);
$GLOBALS['catalogCheckFixtureRace']=table_exists('fixture_catalog_check_race')
 ?(string)db()->query('SELECT mode FROM fixture_catalog_check_race WHERE id=1')->fetchColumn():'';
`);
    writeFileSync(join(f.root,'api/_fixture-catalog-check.php'),String.raw`<?php
require dirname(__DIR__).'/includes/bootstrap.php';
header('Content-Type: application/json');
$input=json_decode((string)file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($input['csrf_token']??null)!=='fixture'){http_response_code(403);echo '{"ok":false}';exit;}
$action=$input['action']??null;
if($action==='install'){
 if(!table_exists('fixture_catalog_check_seed')){
  // The history host uses fixed-ID catalog rows. Rebuild only that disposable
  // legacy table with the real writable fixture schema, preserving every row.
  $existing=db()->query('SELECT * FROM artist_catalog_tracks_v181')->fetchAll(PDO::FETCH_ASSOC);
  $definition=music_performance_fixture_tables_v1(db())['artist_catalog_tracks_v181'];
  db()->exec('PRAGMA foreign_keys=OFF');db()->beginTransaction();
  try{
   db()->exec('CREATE TABLE fixture_writable_catalog ('.$definition.')');
   foreach($existing as $row)music_performance_fixture_insert_v1(db(),'fixture_writable_catalog',$row);
   db()->exec('DROP TABLE artist_catalog_tracks_v181');db()->exec('ALTER TABLE fixture_writable_catalog RENAME TO artist_catalog_tracks_v181');db()->commit();
  }catch(Throwable $error){if(db()->inTransaction())db()->rollBack();throw $error;}finally{db()->exec('PRAGMA foreign_keys=ON');}
  // The listening host intentionally starts with a smaller catalog. Augment
  // only missing legacy columns required by the actual canonical writer.
  foreach([
   'artist_catalog_tracks_v181'=>['track_number'=>'INTEGER DEFAULT 0','cover_photo_id'=>'INTEGER','cover_path'=>"TEXT DEFAULT ''"],
   'tracks'=>['lyrics'=>"TEXT NOT NULL DEFAULT ''",'updated_at'=>'TEXT','album'=>"TEXT DEFAULT ''",'duration'=>"TEXT DEFAULT ''",'description'=>"TEXT DEFAULT ''",'credits'=>"TEXT DEFAULT ''",'genre'=>"TEXT DEFAULT ''",'mood'=>"TEXT DEFAULT ''",'energy'=>"TEXT DEFAULT ''",'tempo_bpm'=>'REAL','keywords'=>"TEXT DEFAULT ''",'cover_path'=>"TEXT DEFAULT ''",'sort_order'=>'INTEGER DEFAULT 0'],
  ] as $table=>$columns)foreach($columns as $column=>$type)if(!column_exists($table,$column))db()->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$type);
  vp3_music_catalog_review_schema_v1(db());vp3_music_catalog_check_schema_v1(db());
  $seed=music_catalog_review_fixture_v1(db(),1,330);
  db()->exec('CREATE TABLE fixture_catalog_check_seed(payload TEXT)');
  db()->exec('CREATE TABLE fixture_catalog_check_plans(query TEXT PRIMARY KEY,plan_json TEXT NOT NULL)');
  db()->prepare('INSERT INTO fixture_catalog_check_seed VALUES(?)')->execute([json_encode($seed,JSON_THROW_ON_ERROR)]);
  db()->exec("CREATE TABLE fixture_catalog_check_race(id INTEGER PRIMARY KEY,mode TEXT,fired INTEGER);INSERT INTO fixture_catalog_check_race VALUES(1,'',0)");
 }
 echo json_encode(['ok'=>true,'seed'=>json_decode(db()->query('SELECT payload FROM fixture_catalog_check_seed')->fetchColumn(),true)],JSON_THROW_ON_ERROR);exit;
}
if($action==='counts'){
 $tables=['music_catalog_review_results_v1','chat_messages','chat_conversations','fixture_model_calls','agent_workflow_runs'];
 $counts=[];foreach($tables as $table)$counts[$table]=(int)db()->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
 echo json_encode(['ok'=>true,'counts'=>$counts],JSON_THROW_ON_ERROR);exit;
}
if($action==='model_plan'){
 if(!is_string($input['query']??null)||!is_array($input['plan']??null))throw new RuntimeException('Use an exact fixture query and model plan.');
 db()->prepare('INSERT INTO fixture_catalog_check_plans(query,plan_json) VALUES(?,?) ON CONFLICT(query) DO UPDATE SET plan_json=excluded.plan_json')
  ->execute([$input['query'],json_encode($input['plan'],JSON_THROW_ON_ERROR)]);
 echo '{"ok":true}';exit;
}
if($action==='canonical'){
 $out=[];foreach(['music_recordings_v1','music_assets_v1','music_works_v1','music_parties_v1','music_metadata_revisions_v1','music_work_revisions_v1','artist_catalog_tracks_v181','tracks','music_catalog_requests_v1'] as $table){
  if(table_exists($table))$out[$table]=db()->query('SELECT * FROM '.$table.' ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
 }
 echo json_encode(['ok'=>true,'tables'=>$out],JSON_THROW_ON_ERROR);exit;
}
if($action==='edit_input'){
 $id=(int)$input['catalog_track_id'];$catalog=artist_music_v185_track(db(),330,$id);$recording=music_song_metadata_v1_get(db(),330,$id,current_user());
 $fields=array_intersect_key($catalog,array_flip(['title','description','genre','album_id','cover_photo_id','duration_seconds','track_number','visibility','is_published']));
 $fields['id']=$id;$fields['revision']=music_catalog_revision($catalog);$fields['metadata_revision']=$recording['revision'];
 echo json_encode(['ok'=>true,'input'=>$fields],JSON_THROW_ON_ERROR);exit;
}
if($action==='assistant_fault'){
 db()->exec('DROP TRIGGER IF EXISTS fixture_catalog_check_assistant_failure');
 if(!empty($input['enabled']))db()->exec("CREATE TRIGGER fixture_catalog_check_assistant_failure BEFORE INSERT ON chat_messages WHEN NEW.role='assistant' BEGIN SELECT RAISE(FAIL,'Controlled catalog-check assistant interruption'); END");
 echo '{"ok":true}';exit;
}
if($action==='bind_fault'){
 db()->exec('DROP TRIGGER IF EXISTS fixture_catalog_check_bind_failure');
 if(!empty($input['enabled']))db()->exec("CREATE TRIGGER fixture_catalog_check_bind_failure BEFORE UPDATE OF assistant_message_id ON music_catalog_review_results_v1 WHEN NEW.assistant_message_id IS NOT NULL BEGIN SELECT RAISE(FAIL,'Controlled catalog-check post-assistant bind interruption'); END");
 echo '{"ok":true}';exit;
}
if($action==='snapshot'){
 $key=$input['request_id']??null;
 if(isset($input['voice_key'])){
  require_once dirname(__DIR__).'/includes/agent-music-catalog-check-runtime-v1.php';
  $key=vp3_agent_chat_catalog_check_request_id_v1(current_user(),['agent_id'=>7],['idempotency_key'=>$input['voice_key']]);
 }
 $q=db()->prepare('SELECT * FROM music_catalog_review_results_v1 WHERE request_key=?');$q->execute([$key]);
 echo json_encode(['ok'=>true,'row'=>$q->fetch(PDO::FETCH_ASSOC)],JSON_THROW_ON_ERROR);exit;
}
if($action==='authority_race'){
 $mode=$input['mode']??'';
 if(!in_array($mode,['','tom_authority','tom_source','history_authority','history_source','release','replay'],true))throw new RuntimeException('Unknown catalog-check fixture race.');
 db()->prepare('UPDATE fixture_catalog_check_race SET mode=?,fired=0 WHERE id=1')->execute([$mode]);echo '{"ok":true}';exit;
}
throw new RuntimeException('Unknown catalog-check fixture action.');
`);
    // Reuse the actual Chat/Top of Mind layout host, changing only the feature
    // configuration. The production controllers and native destination stay real.
    const page=readFileSync(join(f.root,'_fixture-performance-page.php'),'utf8')
      .replaceAll('Artist performance','Catalog check').replaceAll('artist performance','catalog check')
      .replaceAll('chat-music-performance-v1','chat-music-catalog-check-v1')
      .replaceAll('VP3_MUSIC_PERFORMANCE_V1','VP3_MUSIC_CATALOG_CHECK_V1')
      .replaceAll('/api/music-performance-v1.php','/api/music-catalog-check-v1.php')
      .replace('<textarea id="chatInput"','<button type="button" id="chatVoiceButtonLegacyDormant">Voice</button><span id="chatVoiceStatus" hidden></span><textarea id="chatInput"')
      .replace('<script src="/chat.js"></script>',`<script>
window.STONEFELLOW_CHAT_VOICE_BOOT={button:document.getElementById('chatVoiceButtonLegacyDormant'),legacyDormant:true};
window.StonefellowAgentContext={refresh:async()=>({surface:'chat',user_agent_id:7}),snapshot:()=>({surface:'chat',user_agent_id:7}),setConversationId(){}};
</script><script src="/chat.js"></script><script src="/chat-voice.js"></script>`);
    writeFileSync(join(f.root,'_fixture-catalog-check-page.php'),page);
    const routerPath=join(f.root,'router.php'),router=readFileSync(routerPath,'utf8');
    assert.ok(router.includes("require __DIR__.'/_fixture-performance-page.php'"),'The inherited real Chat host route must exist.');
    writeFileSync(routerPath,router.replace("require __DIR__.'/_fixture-performance-page.php'","require __DIR__.'/_fixture-catalog-check-page.php'")
      .replace("if($path==='/health')",`if(in_array($path,json_decode('${JSON.stringify(assets.map(name=>'/'+name))}',true))){header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':'text/javascript'));readfile(__DIR__.$path);return;}
if($path==='/music-catalog-review.php'){require __DIR__.$path;return;}
if($path==='/health')`));
    const helper=(action,extra={})=>f.json('/api/_fixture-catalog-check.php',{csrf_token:'fixture',action,...extra});
    const installed=await helper('install');assert.equal(installed.response.status,200,installed.raw);assert.equal(installed.data.ok,true,installed.raw);
    return {...f,catalogSeed:installed.data.seed,catalogHelper:helper,
      catalogPlan:(query,plan)=>helper('model_plan',{query,plan}),
      check:(action,extra={},headers={})=>f.json('/api/music-catalog-check-v1.php',{
        protocol:'vp3_music_catalog_check_v1',csrf_token:'fixture',agent_id:7,conversation_id:14,action,...extra},headers),
      catalogCounts:async()=>(await helper('counts')).data.counts,
      canonicalCatalog:async()=>(await helper('canonical')).data.tables,
      scanCalls:()=>{const file=join(f.root,'fixture-catalog-scans.jsonl');return existsSync(file)?readFileSync(file,'utf8').trim().split('\n').filter(Boolean).map(line=>JSON.parse(line)):[];},
      get logs(){return f.logs;}};
  }catch(error){f.close();throw error;}
}
