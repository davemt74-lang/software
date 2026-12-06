<?php
declare(strict_types=1);

require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once __DIR__.'/fixtures/music-performance-v1.php';
require_once dirname(__DIR__).'/includes/music-performance-runtime-v1.php';
if(!function_exists('music_workspace_enabled_v320')){function music_workspace_enabled_v320(?array $user=null): bool{return !empty($user['is_active']);}}
if(!function_exists('user_has_role')){function user_has_role(string $role,?array $user=null): bool{return ($user['role']??'member')===$role;}}
$GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>'']];
$checks=0;
function performance_guard_check(bool $condition,string $label): void
{if(!$condition)throw new RuntimeException('FAIL '.$label);++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;}
function performance_guard_denied(callable $call,array $codes,string $label): void
{try{$call();}catch(RuntimeException|InvalidArgumentException $error){performance_guard_check(in_array((int)$error->getCode(),$codes,true),$label);return;}throw new RuntimeException('FAIL '.$label.' accepted');}
function performance_guard_turn(PDO $pdo,string $query,int $cid=170): int
{$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,1,'user',?,'{}')")->execute([$cid,$query]);return (int)$pdo->lastInsertId();}
function performance_guard_persist(PDO $pdo): Closure
{return static function(array $tool,array $marker)use($pdo):int{
    $context=['skip_brain_archive'=>true,'music_performance_v1'=>$marker,'tool_receipt'=>$tool['tool_receipt'],'chat_user_message_id'=>$tool['music_performance_user_message_id']];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
        ->execute([$marker['conversation_id'],'A private report is available.',vp3_music_performance_encode_v1($context)]);return (int)$pdo->lastInsertId();
};}
class PerformanceGuardStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        $ok=parent::execute($params);
        if(($after=$GLOBALS['performanceGuardAfterStatement']??null) instanceof Closure)$after($this->queryString);
        return $ok;
    }
}
$seed=music_performance_fixture_v1($pdo);$user=$seed['user'];$now=$seed['now_ms'];
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PerformanceGuardStatement::class,[]]);
$principal=vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($pdo,$user,17));
$request=['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'30d','timezone'=>'UTC','channel'=>'all','traffic'=>'audience']];
$context=['kind'=>'api','request_id'=>music_song_metadata_v1_uuid(),'requested_conversation_id'=>170,'now_ms'=>$now];
$fresh=static fn()=>vp3_music_performance_report_v1($pdo,$user,17,170,$request,array_replace($context,['request_id'=>music_song_metadata_v1_uuid()]));
$result=$fresh();$report=$result['performance'];$proof=$result['music_performance_review_v1'];
$read=static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$report['reference'],$report['result_hash']);
$scope=vp3_music_performance_scope_v1($pdo,$user,17,170);$row=vp3_music_performance_row_v1($pdo,$scope,$report['reference']);$stored=vp3_music_performance_json_v1($row['result_json']);
performance_guard_check(($stored['private_source_v1']['version']??0)===1&&$stored['private_source_v1']['workspace_owner_user_id']===1,'immutable hash includes original source owner and version');
performance_guard_check(count($stored['private_source_v1']['recordings'])===2&&count($stored['private_source_v1']['sites'])===1,'captured source set covers ranked recordings and displayed site');
performance_guard_check(!str_contains(json_encode($report,JSON_THROW_ON_ERROR),'private_source_v1'),'private source provenance is excluded from public report');
performance_guard_denied(static fn()=>vp3_music_performance_review_v1($pdo,$user,17,171,$report['reference'],$report['result_hash'],$proof['token'],$proof['generation']),[409],'display proof cannot acknowledge a different authorized Chat');

$count=(int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn();
$pdo->exec("INSERT INTO user_data_policies(owner_user_id,resource_type,resource_id,audience_scope,owner_agents_allowed,profile_agent_allowed,stonefellow_shared) VALUES(1,'music_performance','330','private',0,0,0)");
performance_guard_denied($read,[403],'workspace-specific owner data policy denies retained report');
performance_guard_denied($fresh,[403],'denied data policy prevents a new aggregate report');
performance_guard_check((int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn()===$count,'denied policy inserts no snapshot');
$pdo->exec("DELETE FROM user_data_policies WHERE resource_type='music_performance'");
$pdo->exec("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(17,'music_performance','330','deny')");
performance_guard_denied($read,[403],'exact named-Agent rule denies the workspace');
$pdo->exec("DELETE FROM user_agent_data_rules WHERE resource_type='music_performance'");
performance_guard_check($read()['summary']===$report['summary'],'restored current authority retains the original metrics');

$pdo->prepare('UPDATE music_recordings_v1 SET workspace_id=331 WHERE recording_id=?')->execute([$seed['recording_id']]);
performance_guard_denied($read,[404],'moved recording cannot disclose old retained labels or figures');
$pdo->prepare('UPDATE music_recordings_v1 SET workspace_id=330 WHERE recording_id=?')->execute([$seed['recording_id']]);
$pdo->prepare('UPDATE artist_catalog_tracks_v181 SET source_track_id=999 WHERE id=331')->execute();
performance_guard_denied($read,[404],'changed Player mapping invalidates retained recording provenance');
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET source_track_id=331 WHERE id=331');
$pdo->exec('UPDATE tracks SET workspace_id=331 WHERE id=331');
performance_guard_denied($read,[404],'moved Player source cannot retain an original workspace report');
$pdo->exec('UPDATE tracks SET workspace_id=330 WHERE id=331');
$backing=$pdo->query('SELECT * FROM tracks WHERE id=331')->fetch(PDO::FETCH_ASSOC);$pdo->exec('DELETE FROM tracks WHERE id=331');
performance_guard_denied($read,[404],'deleted Player source cannot retain an original workspace report');
$pdo->prepare('INSERT INTO tracks ('.implode(',',array_keys($backing)).') VALUES ('.implode(',',array_fill(0,count($backing),'?')).')')->execute(array_values($backing));
$pdo->exec("INSERT INTO artist_catalog_albums_v181(id,workspace_id,title) VALUES(337,330,'Album A'),(338,330,'Album B'); UPDATE artist_catalog_tracks_v181 SET album_id=337 WHERE id=331");
$albumRequest=$request;$albumRequest['selectors']['album_id']=337;
$albumReport=vp3_music_performance_report_v1($pdo,$user,17,170,$albumRequest,array_replace($context,['request_id'=>music_song_metadata_v1_uuid()]))['performance'];
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET album_id=338 WHERE id=331');
performance_guard_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$albumReport['reference'],$albumReport['result_hash']),[404],'recording album reassignment invalidates retained album-filtered evidence');
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET album_id=NULL WHERE id=331; DELETE FROM artist_catalog_albums_v181 WHERE id IN(337,338)');
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET source_track_id=NULL WHERE id=331; UPDATE music_recordings_v1 SET source_track_id=NULL WHERE catalog_track_id=331');
$catalogOnly=$fresh()['performance'];
performance_guard_check(vp3_music_performance_read_v1($pdo,$user,17,170,$catalogOnly['reference'],$catalogOnly['result_hash'])['summary']===$catalogOnly['summary'],'catalog-only recordings with unassigned Player source remain supported');
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET source_track_id=0 WHERE id=331');
performance_guard_check(vp3_music_performance_read_v1($pdo,$user,17,170,$catalogOnly['reference'],$catalogOnly['result_hash'])['summary']===$catalogOnly['summary'],'unassigned null and zero Player source use the same canonical meaning');
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET source_track_id=331 WHERE id=331; UPDATE music_recordings_v1 SET source_track_id=331 WHERE catalog_track_id=331');
$pdo->prepare('UPDATE music_provider_sites_v1 SET origin=? WHERE site_id=?')->execute(['https://changed.example.test',$seed['site_id']]);
performance_guard_denied($read,[404],'changed site origin cannot relabel old page evidence');
$pdo->prepare('UPDATE music_provider_sites_v1 SET origin=? WHERE site_id=?')->execute(['https://artist.example.test',$seed['site_id']]);
$lateReads=0;$GLOBALS['performanceGuardAfterStatement']=static function(string $sql)use($pdo,&$lateReads):void{
    if($sql!=='SELECT origin FROM music_provider_sites_v1 WHERE workspace_id=? AND site_id=?'||++$lateReads!==2)return;
    $GLOBALS['performanceGuardAfterStatement']=null;
    $pdo->exec("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(17,'music_performance','330','deny')");
};
performance_guard_denied($read,[403],'last dependency read cannot retain an earlier named-Agent grant');
$GLOBALS['performanceGuardAfterStatement']=null;
$pdo->exec("DELETE FROM user_agent_data_rules WHERE resource_type='music_performance'");
$pdo->exec("UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330; INSERT INTO artist_team_members(artist_user_id,member_user_id,team_role) VALUES(2,1,'manager')");
performance_guard_denied($read,[403],'new manager access does not transfer old workspace-owner evidence');
$pdo->exec('DELETE FROM artist_team_members WHERE artist_user_id=2 AND member_user_id=1; UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');

// Older immutable snapshots lack evidence that cannot be safely reconstructed.
$legacy=$stored;unset($legacy['private_source_v1']);$legacyHash=vp3_music_performance_hash_v1($legacy);
$pdo->prepare('UPDATE music_performance_snapshots_v1 SET result_json=?,result_hash=? WHERE id=?')->execute([vp3_music_performance_encode_v1($legacy),$legacyHash,$row['id']]);
performance_guard_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$report['reference'],$legacyHash),[409],'older snapshots require explicit Refresh without invented provenance');
$pdo->prepare('UPDATE music_performance_snapshots_v1 SET result_json=?,result_hash=? WHERE id=?')->execute([$row['result_json'],$row['result_hash'],$row['id']]);

$pdo->exec("INSERT INTO artist_catalog_albums_v181(id,workspace_id,title) VALUES(339,330,'Selected release with no plays')");
$emptyRequest=['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'custom','start_date'=>'2020-01-01','end_date'=>'2020-01-01','timezone'=>'UTC',
    'channel'=>'provider','traffic'=>'audience','recording_id'=>$seed['recording_id'],'album_id'=>339,'site_id'=>$seed['site_id']]];
$empty=vp3_music_performance_report_v1($pdo,$user,17,170,$emptyRequest,array_replace($context,['request_id'=>music_song_metadata_v1_uuid()]))['performance'];
performance_guard_check($empty['summary']['starts']===0&&$empty['selection_labels']['recording']!==null&&$empty['selection_labels']['album']==='Selected release with no plays'&&$empty['selection_labels']['site']==='Artist site','zero-activity selection retains exact canonical labels');
$pdo->exec('DELETE FROM artist_catalog_albums_v181 WHERE id=339');
performance_guard_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$empty['reference'],$empty['result_hash']),[404],'zero-activity selected album remains a current source dependency');

$query='Show music performance for workspace 330';$mid=performance_guard_turn($pdo,$query);$key=music_song_metadata_v1_uuid();
$plan=['operation'=>'music_performance_read','ids'=>['music.performance.read'],'workspace_id'=>330,'view'=>'dated','period'=>'30d','timezone'=>'UTC'];
$chatContext=['conversation_id'=>170,'requested_conversation_id'=>0,'user_message_id'=>$mid,'request_id'=>$key,'query'=>$query,'now_ms'=>$now];
$tool=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,$chatContext);
$bound=vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,170,$tool,performance_guard_persist($pdo));
$release=vp3_music_performance_runtime_release_v1($pdo,$user,$principal,$bound);
performance_guard_check($release['tool_result']['music_performance_review_v1']===$tool['music_performance_review_v1'],'final release preserves the original unexpired proof');
$q=$pdo->prepare('SELECT * FROM chat_messages WHERE id=?');$q->execute([$bound['assistant_message_id']]);$message=$q->fetch(PDO::FETCH_ASSOC);
$history=vp3_music_performance_chat_history_v1($pdo,$user,17,170,[$message]);
$masked=vp3_music_performance_model_history_v1($history);
performance_guard_check(!str_contains(json_encode($masked,JSON_THROW_ON_ERROR),'Performance Studio')&&!str_contains(json_encode($masked,JSON_THROW_ON_ERROR),'qualified listens'),'ordinary model history contains no report labels or figures');
$clarification=vp3_music_performance_chat_clarify_v1('Choose a workspace.',[['id'=>330,'owner_user_id'=>1,'name'=>'Private workspace choice']]);
[$clarifiedBody,$clarifiedContext]=vp3_music_performance_chat_storage_v1($clarification,$clarification['answer'],['tool_receipt'=>$clarification['tool_receipt'],'agent_context'=>['private'=>'Private workspace choice']]);
performance_guard_check(str_contains($clarification['answer'],'Private workspace choice')&&!str_contains(json_encode([$clarifiedBody,$clarifiedContext],JSON_THROW_ON_ERROR),'Private workspace choice'),'live clarification choices are useful but stored only as a generic private turn');
$legacyClarification=['role'=>'assistant','message'=>$clarification['answer'],'context_json'=>json_encode(['tool_receipt'=>$clarification['tool_receipt']],JSON_THROW_ON_ERROR)];
performance_guard_check(!str_contains(json_encode(vp3_music_performance_model_history_v1([$legacyClarification]),JSON_THROW_ON_ERROR),'Private workspace choice'),'ordinary model history masks earlier no-marker performance clarification receipts');
$clarifiedHistory=vp3_music_performance_chat_history_v1($pdo,$user,17,170,[$legacyClarification]);
performance_guard_check(!str_contains(json_encode($clarifiedHistory,JSON_THROW_ON_ERROR),'Private workspace choice'),'history does not replay old no-marker workspace choices');
$clarifiedCache=vp3_music_performance_runtime_cache_v1($clarification,['message'=>'Show music performance'],170);
performance_guard_check(!str_contains(json_encode($clarifiedCache,JSON_THROW_ON_ERROR),'Private workspace choice')&&$clarifiedCache['music_performance_requested_conversation_id']===170,'voice clarification cache retains exact request binding without private choices');
$pdo->exec("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(17,'music_performance','330','deny')");
performance_guard_denied(static fn()=>vp3_music_performance_runtime_release_v1($pdo,$user,$principal,$bound),[403],'late outer authority loss blocks previously prepared response');
$guarded=vp3_music_performance_history_guard_v1($pdo,$user,17,170,$history);
performance_guard_check(!str_contains(json_encode($guarded,JSON_THROW_ON_ERROR),'Performance Studio')&&!isset(json_decode($guarded[0]['context_json'],true)['music_performance_v1']),'completed history guard clears an earlier valid projection after later revocation');
performance_guard_check(vp3_music_performance_latest_guard_v1($pdo,$user,17,170,$report)===null,'final Last report guard clears revoked projected evidence');
$pdo->exec("DELETE FROM user_agent_data_rules WHERE resource_type='music_performance'");
$rawVoice=['idempotency_key'=>'stable-performance-voice'];
$voiceZero=vp3_music_performance_runtime_request_id_v1($user,$principal,$rawVoice,0);
performance_guard_check($voiceZero===vp3_music_performance_runtime_request_id_v1($user,$principal,$rawVoice,170),'raw voice identity is independent of original requested Chat');
$voiceContext=array_replace($chatContext,['request_id'=>$voiceZero]);$voice=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,$voiceContext);
performance_guard_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,17,$voiceZero,170,$query),[409],'same raw voice key cannot replace its frozen original zero Chat');

// Canonical scheduling preference, not host timezone or client context.
foreach(['agent_scheduling_schedules'=>'id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,timezone VARCHAR(64),is_default INTEGER,is_active INTEGER',
    'agent_scheduling_event_types'=>'id INTEGER,minimum_notice_minutes INTEGER','agent_scheduling_availability'=>'id INTEGER',
    'agent_scheduling_overrides'=>'id INTEGER','agent_scheduling_bookings'=>'id INTEGER,start_at_utc DATETIME,public_token VARCHAR(64),buffer_before_minutes INTEGER,buffer_after_minutes INTEGER'] as $table=>$columns)
    $pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.$columns.')');
$pdo->exec("INSERT INTO agent_scheduling_schedules(id,owner_user_id,agent_id,timezone,is_default,is_active) VALUES(991,1,17,'Pacific/Kiritimati',1,1)");
$relative=$plan;unset($relative['timezone']);$relative['period']='7d';
$zoneContext=array_replace($chatContext,['request_id'=>music_song_metadata_v1_uuid(),'timezone'=>'Etc/GMT+12','now_ms'=>(new DateTimeImmutable('2026-06-01T18:00:00Z'))->getTimestamp()*1000]);
$zoned=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$relative,$zoneContext)['music_performance_v1'];
performance_guard_check($zoned['selectors']['timezone']==='Pacific/Kiritimati'&&$zoned['selectors']['end_date']==='2026-06-02','relative dates resolve once using canonical user timezone');
performance_guard_denied(static fn()=>vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$relative+['timezone'=>'Not/A_Zone'],array_replace($zoneContext,['request_id'=>music_song_metadata_v1_uuid()])),[0],'explicit invalid timezone never falls back');
echo 'MUSIC_PERFORMANCE_PRIVATE_GUARDS_V1=PASS '.$checks.' checks'.PHP_EOL;
