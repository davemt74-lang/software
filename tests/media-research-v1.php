<?php
declare(strict_types=1);

// The native MySQL wrapper supplies the same host fixture with real prepares.
if(!isset($GLOBALS['mediaResearchNativeDatabase']))require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once __DIR__.'/fixtures/media-research-v1.php';
require_once dirname(__DIR__).'/includes/agent-media-research-v1.php';

$researchChecks=0;
function research_check(bool $ok,string $label): void
{
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    ++$GLOBALS['researchChecks'];echo 'PASS '.$label.PHP_EOL;
}
function research_denied(callable $call,array $codes,string $label): void
{
    try{$call();}catch(RuntimeException $error){research_check(in_array((int)$error->getCode(),$codes,true),$label.' ('.$error->getCode().')');return;}
    throw new RuntimeException('FAIL '.$label.' accepted the request');
}
function research_request_key(): string
{
    $hex=bin2hex(random_bytes(16));return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-a'.substr($hex,17,3).'-'.substr($hex,20);
}
function research_tables(PDO $pdo): array
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN)
        :$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
}
function research_digest(PDO $pdo): string
{
    $data=[];foreach(research_tables($pdo) as $table){
        if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$table))throw new LogicException('Unsafe fixture table.');
        $rows=$pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
        $encoded=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$rows);sort($encoded,SORT_STRING);$data[$table]=$encoded;
    }
    ksort($data,SORT_STRING);return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}
class ResearchProbeStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        if(($observer=$GLOBALS['researchReadObserver']??null) instanceof Closure)$observer($this->queryString,$params??[]);
        return parent::execute($params);
    }
}

$scope=media_research_fixture_context_v1($pdo,1,17,170);$user=$scope['user'];
$beforeSchema=research_tables($pdo);vp3_media_research_schema_v1($pdo);$schemaTables=array_values(array_diff(research_tables($pdo),$beforeSchema));
research_check(vp3_media_research_ready_v1($pdo),'explicit schema installation makes the service ready');
$schema=research_digest($pdo);vp3_media_research_schema_v1($pdo);research_check(research_digest($pdo)===$schema,'schema installation is idempotent');
$interest=media_research_fixture_interest_v1($pdo,$scope,'wood fired oven temperature');
$private=media_research_fixture_run_v1($pdo,$scope,$interest,'private');
$pending=media_research_fixture_run_v1($pdo,$scope,$interest,'pending','pending');
$delivered=media_research_fixture_run_v1($pdo,$scope,$interest,'delivered','delivered');
$empty=media_research_fixture_run_v1($pdo,$scope,$interest,'empty','private',true);
$old=media_research_fixture_run_v1($pdo,$scope,$interest,'older-captured-result','private',false,3*86400);
$additional=[];for($index=0;$index<6;$index++)$additional[]=media_research_fixture_run_v1($pdo,$scope,$interest,'archive-'.$index);
$read=static fn(array $ref):array=>vp3_media_research_read_v1($pdo,$user,17,170,$ref);
$beforeReads=research_digest($pdo);$counts=media_research_fixture_counts_v1($pdo);
foreach(['private'=>$private,'pending'=>$pending,'delivered'=>$delivered] as $delivery=>$run){
    $entry=$read($run['reference']);
    research_check($entry['reference']===$run['reference']&&$entry['delivery']===$delivery,'exact '.$delivery.' result opens from its canonical receipt');
    research_check($entry['kind']==='topic'&&$entry['title']===$interest['title']&&$entry['status']==='read_complete','verified subject and successful state are projected');
    research_check(count($entry['sources'])===2&&$entry['body']!==''&&preg_match('/\A[a-f0-9]{64}\z/D',$entry['result_hash'])===1,'result includes bounded usable sources, body and identity');
    $output=$run['result']['initiative_tool_result']['output'];
    research_check(($entry['brief']['version']??null)===1&&($output['public_subject']??null)===$interest['title']
        &&($output['research_focus']??null)===$entry['focus'],'the canonical worker preserves the structured brief, public subject and exact focus through the archive reader');
    research_check(($entry['origin']['conversation_id']??0)===170&&($entry['capabilities']['save']??false)===true,'result retains origin and supports an explicit bookmark');
    research_check(!isset($entry['goal'],$entry['source_revision'],$entry['evidence_hash'],$entry['result_json']),'private workflow internals are not exposed');
}
research_check($read($empty['reference'])['status']==='no_matches'&&$read($empty['reference'])['sources']===[],'a completed empty search remains an explicit no-matches result');
research_check($read($old['reference'])['checked_at']!==$read($private['reference'])['checked_at'],'an older accessible result preserves its capture time');
research_check(vp3_media_research_read_v1($pdo,$user,17,171,$private['reference'])['origin']['conversation_id']===170,'another current private Chat of the same Agent can open the exact origin');
$page=vp3_media_research_list_v1($pdo,$user,17,170,'recent',null,2);
research_check($page['protocol']==='vp3_media_research_v1'&&count($page['items'])===2&&is_string($page['next_cursor']),'bounded recent list exposes a continuation');
$next=vp3_media_research_list_v1($pdo,$user,17,170,'recent',$page['next_cursor'],2);
research_check(!array_intersect(array_column($page['items'],'result_hash'),array_column($next['items'],'result_hash')),'pagination does not repeat results');
$seen=[];$cursor=null;$pages=0;
do{
    $part=vp3_media_research_list_v1($pdo,$user,17,170,'recent',$cursor,3);
    foreach($part['items'] as $item){research_check(!isset($seen[$item['result_hash']]),'each paged result has a distinct canonical identity');$seen[$item['result_hash']]=true;}
    $cursor=$part['next_cursor'];if(++$pages>12)throw new RuntimeException('Research pagination failed to advance.');
}while($cursor!==null);
research_check(count($seen)===11,'Recent discovers more than the former eight-result window, including the older capture');
$search=vp3_media_research_list_v1($pdo,$user,17,170,'recent',null,20,'wood fired');
research_check(count($search['items'])===11,'plain-text search finds saved canonical subjects');
research_check(vp3_media_research_list_v1($pdo,$user,17,170,'recent',null,20,'no such public subject')['items']===[],'an absent subject yields an honest empty search');
research_denied(static fn()=>vp3_media_research_list_v1($pdo,$user,17,171,'recent',$page['next_cursor'],2),[409,422],'a cursor cannot cross the current Chat scope');
research_denied(static fn()=>vp3_media_research_list_v1($pdo,$user,17,170,'saved',$page['next_cursor'],2),[409,422],'a cursor cannot cross library views');
research_denied(static fn()=>vp3_media_research_list_v1($pdo,$user,17,170,'recent',$page['next_cursor'],2,'changed query'),[409,422],'a cursor cannot cross search terms');
research_check(research_digest($pdo)===$beforeReads&&media_research_fixture_counts_v1($pdo)===$counts,'read/list/open make no writes, provider calls, new workflows, or reminders');

$oldStatementClass=$pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ResearchProbeStatement::class]);
$firstSeen=false;$raceTriggered=false;$firstRun=$additional[5]['run_id'];$laterRun=$additional[4]['run_id'];
$GLOBALS['researchReadObserver']=static function(string $sql,array $args)use($pdo,$firstRun,$laterRun,&$firstSeen,&$raceTriggered):void{
    if(!str_contains($sql,'SELECT r.id AS run_id')||!str_contains($sql,'WHERE r.id=?'))return;
    if((int)($args[0]??0)===$firstRun)$firstSeen=true;
    if((int)($args[0]??0)!==$laterRun||$raceTriggered)return;
    if(!$firstSeen)throw new LogicException('The later-entry race did not follow an earlier result.');
    $raceTriggered=true;$GLOBALS['researchReadObserver']=null;
    $pdo->exec('UPDATE chat_conversations SET user_agent_id=18 WHERE id=170');
};
try{
    $race=vp3_media_research_list_v1($pdo,$user,17,171,'recent',null,20);
    research_check($raceTriggered&&$race['items']===[],'later-entry origin revocation removes every earlier private result from the final page');
}catch(RuntimeException $error){
    research_check($raceTriggered&&in_array((int)$error->getCode(),[403,409],true),'later-entry origin revocation rejects the complete private page');
}finally{
    $GLOBALS['researchReadObserver']=null;$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,$oldStatementClass);
    $pdo->exec('UPDATE chat_conversations SET user_agent_id=17 WHERE id=170');
}

research_denied(static fn()=>vp3_media_research_read_v1($pdo,['id'=>2,'is_active'=>1],19,190,$private['reference']),[403,404,410],'foreign owner cannot open a result');
research_denied(static fn()=>vp3_media_research_read_v1($pdo,$user,18,180,$private['reference']),[403,404,410],'sibling Agent cannot open a result');
research_denied(static fn()=>vp3_media_research_read_v1($pdo,$user,17,180,$private['reference']),[403],'request Chat must currently belong to the chosen Agent');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant_id'=>2];
research_denied(static fn()=>$read($private['reference']),[403],'participant scope cannot read private research');
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);

$entry=$read($private['reference']);$key=research_request_key();
$saved=vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],0,$key,true);
$savedEntry=$saved['research'];$savedId=$savedEntry['saved']['id'];
research_check($saved['replayed']===false&&$savedEntry['saved']['saved']===true&&$savedEntry['saved']['revision']===1,'explicit save creates one revisioned bookmark');
research_check(preg_match('/\A[a-f0-9]{32}\z/D',$savedId)===1,'saved reference is an opaque identifier');
$afterSave=research_digest($pdo);
$retry=vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],0,$key,true);
research_check($retry['replayed']===true&&research_digest($pdo)===$afterSave,'lost acknowledgement replay changes no database state');
research_denied(static fn()=>vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],0,$key,false),[409],'changed content cannot reuse a request identity');
research_denied(static fn()=>vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],0,research_request_key(),false),[409],'a stale tab cannot overwrite the saved revision');
research_denied(static fn()=>vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],str_repeat('f',64),1,research_request_key(),false),[409],'a changed result identity cannot mutate the bookmark');
$savedRef=['kind'=>'saved','id'=>$savedId];
research_check(vp3_media_research_read_v1($pdo,$user,17,171,$savedRef)['origin']['conversation_id']===170,'saved result opens in a sibling private Chat without moving its origin');
$savedList=vp3_media_research_list_v1($pdo,$user,17,171,'saved',null,20);
research_check(count($savedList['items'])===1,'Saved lists only explicit current bookmarks');
$unsaved=vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],1,research_request_key(),false);
research_check($unsaved['research']['saved']['saved']===false&&$unsaved['research']['saved']['revision']===2,'remove from Saved retains a monotonic tombstone');
$retry=vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],0,$key,true);
research_check($retry['replayed']===true&&$retry['research']['saved']['saved']===false&&$retry['research']['saved']['revision']===2,'old save retry returns current state without resurrecting a removed bookmark');
research_check(vp3_media_research_list_v1($pdo,$user,17,170,'saved',null,20)['items']===[],'removed bookmark leaves Saved');

$saved=vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],2,research_request_key(),true);
$serialized='';foreach($schemaTables as $table)$serialized.=json_encode($pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);
foreach(['Public research guide','https://research.example/','I opened public sources'] as $metadata)
    research_check(!str_contains($serialized,$metadata),'bookmark storage does not duplicate research metadata: '.$metadata);
$countsAfterSave=media_research_fixture_counts_v1($pdo);
research_check($countsAfterSave===$counts,'save and unsave do not schedule research, send Chat, or create reminders');

$interestRows=$pdo->query("SELECT m.id,m.created_at,r.expires_at FROM chat_messages m JOIN agent_connection_youtube_results_v1 r ON r.message_id=m.id WHERE m.message='Research interest fixture'")->fetchAll(PDO::FETCH_ASSOC);
$ageMessage=$pdo->prepare('UPDATE chat_messages SET created_at=? WHERE id=?');$ageResult=$pdo->prepare('UPDATE agent_connection_youtube_results_v1 SET expires_at=? WHERE message_id=?');
foreach($interestRows as $row){$ageMessage->execute([gmdate('Y-m-d H:i:s',time()-9*86400),$row['id']]);$ageResult->execute([time()-1,$row['id']]);}
research_check($read($savedRef)['saved']['saved']===true,'explicit Saved research remains readable after ordinary source interest/cache aging');
research_denied(static fn()=>$read($pending['reference']),[403,404,409],'an unsaved result cannot bypass aged-out source eligibility');
$agedRemoval=vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],3,research_request_key(),false);
research_check($agedRemoval['research']['saved']['saved']===false&&$agedRemoval['research']['saved']['revision']===4,'an aged saved result can still be explicitly removed');
$agedRetry=vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],0,$key,true);
research_check($agedRetry['replayed']===true&&$agedRetry['research']['saved']['saved']===false,'old save retry after source aging cannot resurrect the removed bookmark');
foreach($interestRows as $row){$ageMessage->execute([$row['created_at'],$row['id']]);$ageResult->execute([$row['expires_at'],$row['id']]);}
vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],4,research_request_key(),true);

$receipt=$pdo->prepare('SELECT result_json FROM agent_workflow_receipts WHERE run_id=? AND action_id=?');$receipt->execute([$private['run_id'],$private['action_id']]);$receiptJson=$receipt->fetchColumn();
$tamper=$pdo->prepare('UPDATE agent_workflow_receipts SET result_json=? WHERE run_id=? AND action_id=?');$tamper->execute(['{}',$private['run_id'],$private['action_id']]);
research_denied(static fn()=>$read($savedRef),[403,404,409,410],'saved reference cannot bypass a changed canonical receipt');
$tamper->execute([$receiptJson,$private['run_id'],$private['action_id']]);
$pdo->exec('UPDATE chat_conversations SET user_agent_id=18 WHERE id=170');
research_denied(static fn()=>vp3_media_research_read_v1($pdo,$user,17,171,$savedRef),[403,404,410],'origin Chat authority is rechecked after save');
$pdo->exec('UPDATE chat_conversations SET user_agent_id=17 WHERE id=170');
vp3_youtube_research_save_v1($pdo,1,'topic',false);
research_denied(static fn()=>$read($savedRef),[403,404,410],'saved metadata cannot survive source research revocation');
research_denied(static fn()=>vp3_media_research_save_v1($pdo,$user,17,170,$entry['reference'],$entry['result_hash'],0,$key,true),[403,404,410],'request replay does not bypass current source authority');
vp3_youtube_research_save_v1($pdo,1,'topic',true);
research_check($read($savedRef)['saved']['saved']===true,'re-enabling the existing research preference follows its current consent semantics');
$pdo->exec('UPDATE agent_connection_youtube_consent_v1 SET accepted_at=accepted_at+1 WHERE owner_user_id=1');
research_denied(static fn()=>$read($savedRef),[403,404,410],'a different full YouTube consent epoch cannot revive an older grant-bound save');

$nativeInterest=media_research_fixture_native_interest_v1($pdo,$scope);
$nativeRun=media_research_fixture_run_v1($pdo,$scope,$nativeInterest,'native-archive');
$nativeEntry=$read($nativeRun['reference']);
research_check($nativeEntry['kind']==='artist'&&$nativeEntry['title']==='Dawn Ensemble'&&($nativeEntry['brief']['version']??null)===1,
    'a native listening source opens the exact public artist research with its stored brief');
research_check(!str_contains(json_encode($nativeEntry,JSON_THROW_ON_ERROR),'Private demo metadata')
    &&!str_contains(json_encode($nativeEntry,JSON_THROW_ON_ERROR),'archive_identity'),'private native track metadata and internal workspace capture are absent from the archive projection');
$nativeKey=research_request_key();
$nativeSaved=vp3_media_research_save_v1($pdo,$user,17,170,$nativeRun['reference'],$nativeEntry['result_hash'],0,$nativeKey,true);
$nativeRef=['kind'=>'saved','id'=>$nativeSaved['research']['saved']['id']];
$nativeProof=$pdo->prepare('SELECT provenance_json FROM media_research_saved_v1 WHERE id=?');$nativeProof->execute([$nativeRef['id']]);
$nativeProvenance=json_decode($nativeProof->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
research_check($nativeProvenance['family']==='native'&&$nativeProvenance['workspace_id']===330&&$nativeProvenance['artist_user_id']===303,
    'native bookmark provenance binds the qualifying catalog workspace even when the public artist owns another workspace');
$pdo->prepare('UPDATE track_play_sessions SET started_at=?,last_event_at=?')->execute([
    gmdate('Y-m-d H:i:s',time()-9*86400),gmdate('Y-m-d H:i:s',time()-9*86400+65)]);
$nativeCoverage=[];
research_check(vp3_initiative_research_evidence_v1($pdo,$scope,new DateTimeImmutable('now'),[$nativeInterest['ref']],$nativeCoverage)===[],
    'ordinary native listening eligibility expires after its bounded interest window');
$beforeNativeRead=research_digest($pdo);$nativeCounts=media_research_fixture_counts_v1($pdo);
research_check($read($nativeRef)['body']===$nativeEntry['body'],'an explicitly saved native report remains readable after its original listening episodes age out');
research_check(research_digest($pdo)===$beforeNativeRead&&media_research_fixture_counts_v1($pdo)===$nativeCounts,
    'opening aged native research performs no provider call, write, workflow or reminder');
$pdo->exec("INSERT INTO user_agent_data_rules VALUES(17,'knowledge','playback-history','deny')");
research_denied(static fn()=>$read($nativeRef),[403],'current playback-history data policy still controls aged native research');
$pdo->exec("DELETE FROM user_agent_data_rules WHERE agent_id=17 AND resource_type='knowledge' AND resource_id='playback-history'");
$pdo->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=303');
research_denied(static fn()=>$read($nativeRef),[403],'unpublishing the exact native artist profile revokes saved research');
$pdo->exec('UPDATE user_profiles SET is_public=1 WHERE user_id=303');
research_check($read($nativeRef)['saved']['saved']===true,'the unchanged native grant remains readable after a reversible profile restriction is removed');
vp3_native_music_research_save_v1($pdo,1,false);
research_denied(static fn()=>$read($nativeRef),[403],'revoking the native listening grant blocks the saved report');
vp3_native_music_research_save_v1($pdo,1,true);
research_denied(static fn()=>$read($nativeRef),[403],'a newly issued native listening grant cannot revive older saved provenance');
research_denied(static fn()=>vp3_media_research_save_v1($pdo,$user,17,170,$nativeRun['reference'],$nativeEntry['result_hash'],0,$nativeKey,true),[403],
    'native save retry rechecks the original grant rather than replaying an obsolete success');

echo 'MEDIA_RESEARCH_V1=PASS ('.$researchChecks.' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
