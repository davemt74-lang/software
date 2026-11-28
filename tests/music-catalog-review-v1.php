<?php
declare(strict_types=1);

if(!defined('MUSIC_SONG_TEST_FIXTURE_ONLY'))define('MUSIC_SONG_TEST_FIXTURE_ONLY',true);
if(isset($GLOBALS['musicCatalogReviewTestPdo']))$GLOBALS['musicSongTestConnection']=$GLOBALS['musicCatalogReviewTestPdo'];
require_once __DIR__.'/music-song-metadata-v1.php';
require_once dirname(__DIR__).'/includes/music-catalog-review-v1.php';
require_once __DIR__.'/fixtures/music-catalog-review-v1.php';

class MusicCatalogReviewTestStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        $observer=$GLOBALS['catalogReviewTestObserver']??null;if($observer)$observer('before',$this->queryString,$params??[]);
        $result=parent::execute($params);if($observer)$observer('after',$this->queryString,$params??[]);return $result;
    }
}
function music_catalog_review_test_check(bool $condition,string $message): void
{if(!$condition)throw new RuntimeException($message);$GLOBALS['catalogReviewTestChecks']=($GLOBALS['catalogReviewTestChecks']??0)+1;}
function music_catalog_review_test_reject(callable $operation,int $status,?string $code=null): Throwable
{
    try{$operation();}catch(Throwable $error){music_catalog_review_test_check($error->getCode()===$status,'Expected '.$status.'; got '.$error->getMessage());if($code!==null)music_catalog_review_test_check($error instanceof MusicCatalogReviewV1Exception&&$error->publicCode===$code,'Expected error '.$code);return $error;}throw new RuntimeException('Expected denial '.$status);
}
function music_catalog_review_test_snapshot(PDO $pdo): array
{
    $out=[];foreach(['artist_catalog_tracks_v181','artist_catalog_albums_v181','tracks','music_recordings_v1','music_works_v1','music_parties_v1','music_assets_v1','music_work_revisions_v1','music_metadata_revisions_v1','music_catalog_requests_v1'] as $table){$rows=$pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);usort($rows,static fn(array $a,array $b):int=>strcmp(vp3_music_catalog_review_json_v1($a),vp3_music_catalog_review_json_v1($b)));$out[$table]=$rows;}return $out;
}
function music_catalog_review_test_request(array $ids,string $source,array $replacement,array $fields=['writers']): array
{return [['recording_ids'=>$ids],['operation'=>'replace_party','from_party_id'=>$source,'fields'=>$fields,'replacement'=>$replacement]];}
function music_catalog_review_test_suite_v1(?PDO $connection=null): array
{
    if($connection!==null)$GLOBALS['musicSongTestConnection']=$GLOBALS['musicCatalogReviewTestPdo']=$connection;
    $pdo=db();$GLOBALS['catalogReviewTestChecks']=0;$GLOBALS['musicSongTestUserId']=11;
    $GLOBALS['musicSongTestPermissionResolver']=static fn(string $permission,?array $user):bool=>$user!==null&&in_array($permission,['account.access','chat.access'],true);
    $_SESSION['vp3_media_playback_secret_v1']=bin2hex(random_bytes(32));
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogReviewTestStatement::class]);
    if(!music_song_metadata_v1_columns($pdo,'users'))music_song_test_seed();
    $directory=STONEFELLOW_ROOT.'/uploads/artist-music/1';if(!is_dir($directory))mkdir($directory,0700,true);file_put_contents($directory.'/legacy.wav','RIFF'.str_repeat('audio',128));
    music_song_metadata_v1_install($pdo);$user=current_user();
    music_catalog_review_test_check(!vp3_music_catalog_review_ready_v1($pdo),'Uninstalled review schema is unavailable.');
    music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_list_v1($pdo,$user,1),503,'upgrade_required');
    vp3_music_catalog_review_schema_v1($pdo);vp3_music_catalog_review_schema_v1($pdo);$seed=music_catalog_review_fixture_v1($pdo);
    $ids=$seed['shared_recording_ids'];$catalogs=$seed['shared_catalog_ids'];$source=$seed['source_credit']['party_id'];$target=$seed['target_party']['party_id'];
    $preview=static function(array $selection,array $change)use($pdo,$user):array{return vp3_music_catalog_review_preview_v1($pdo,$user,1,$selection,$change)['preview'];};
    $apply=static function(array $p,?string $key=null)use($pdo,$user):array{return vp3_music_catalog_review_apply_v1($pdo,$user,1,$key??music_song_metadata_v1_uuid(),$p['id'],$p['hash'],$p['selected_recording_ids']);};
    $request=music_catalog_review_test_request($ids,$source,['kind'=>'existing','party_id'=>$target]);
    $before=music_catalog_review_test_snapshot($pdo);$page=vp3_music_catalog_review_list_v1($pdo,$user,1,['state'=>'all']);
    music_catalog_review_test_check($before===music_catalog_review_test_snapshot($pdo),'List is pure over canonical catalog.');
    music_catalog_review_test_check($page['protocol']===VP3_MUSIC_CATALOG_REVIEW_PROTOCOL_V1&&$page['coverage']['candidate_limit']===1000,'Canonical bounded envelope.');
    $text=json_encode($page,JSON_THROW_ON_ERROR);foreach($seed['private_sentinels'] as $secret)music_catalog_review_test_check(!str_contains($text,$secret),'Public review omits private metadata and paths.');
    $byId=array_column($page['items'],null,'catalog_track_id');
    music_catalog_review_test_check(!$byId[$seed['mapping_catalog_id']]['selectable'],'Broken mappings cannot be selected.');
    music_catalog_review_test_check($byId[$seed['archived_catalog_id']]['archived'],'Archive remains visible explicitly.');
    music_catalog_review_test_check($byId[$seed['unassigned_catalog_id']]['identifiers']['isrc']['status']==='unassigned','Unassigned identifiers are supported.');
    music_catalog_review_test_check(!in_array('isrc_unknown',array_column($byId[$seed['unassigned_catalog_id']]['findings'],'code'),true),'Unassigned is not an unknown finding.');
    music_catalog_review_test_check(in_array('possible_duplicate_isrc',array_column($byId[$catalogs[0]]['findings'],'code'),true),'Same provided ISRC on distinct recordings is disclosed.');
    $query=vp3_music_catalog_review_list_v1($pdo,$user,1,['query'=>'  Needs   metadata  ']);music_catalog_review_test_check($query['filters']['query']==='Needs metadata'&&count($query['items'])===1,'Phrase whitespace is canonical.');
    foreach(['%','CATALOG-PRIVATE-AGREEMENT-KEEP','catalog-private@example.test'] as $needle)music_catalog_review_test_check(vp3_music_catalog_review_list_v1($pdo,$user,1,['state'=>'all','query'=>$needle])['items']===[],'Search is literal and excludes private metadata.');
    $lookup=vp3_music_catalog_review_lookup_v1($pdo,$user,1,'party','Corrected',null,[$source]);music_catalog_review_test_check($lookup['selected'][0]['party_id']===$source&&count($lookup['items'])>=1,'Exact selected lookup is independent of current query.');
    foreach([['state'=>'unknown'],['review'=>'earnings'],['query'=>str_repeat('a',121)],['limit'=>10],['album_id'=>'1']] as $filters)music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_list_v1($pdo,$user,1,$filters),422,'invalid_request');
    foreach([12=>true,13=>false,14=>false] as $actor=>$allowed){$GLOBALS['musicSongTestUserId']=$actor;$candidate=current_user();if($allowed)music_catalog_review_test_check(vp3_music_catalog_review_list_v1($pdo,$candidate,1)['owner_user_id']===$actor,'Current manager may read.');else music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_list_v1($pdo,$candidate,1),403,'permission_denied');}$GLOBALS['musicSongTestUserId']=11;
    $refs=[['catalog_track_id'=>$catalogs[0],'revision_fingerprint'=>$byId[$catalogs[0]]['revision_fingerprint']]];
    $GLOBALS['catalogReviewTestObserver']=static function(string $phase,string $sql)use($pdo):void{if($phase==='before'&&(str_contains($sql,'JSON_EXTRACT')||str_contains($sql,'LIMIT 1001')))throw new RuntimeException('Bounded refs performed a full scan.');};
    try{$bounded=vp3_music_catalog_review_read_refs_v1($pdo,$user,1,$refs);}finally{unset($GLOBALS['catalogReviewTestObserver']);}
    music_catalog_review_test_check($bounded['items'][0]['status']==='unchanged'&&!$bounded['coverage']['full_catalog_scan'],'History rereads only exact row-local references.');
    music_catalog_review_test_check($bounded['items'][0]['item']['checks']['duplicates']==='not_rechecked'&&!in_array('possible_duplicate_isrc',array_column($bounded['items'][0]['item']['findings'],'code'),true),'Bounded refs never imply rechecked duplicate evidence.');
    $blocked=$preview(...music_catalog_review_test_request([$ids[0]],$source,['kind'=>'existing','party_id'=>$target]));
    music_catalog_review_test_check($blocked['state']==='incomplete'&&count($blocked['additional_recording_ids'])===2&&!$blocked['can_apply'],'Shared work closure requires explicit full selection.');
    music_catalog_review_test_reject(fn()=>$apply($blocked),409,'selection_incomplete');
    $p=$preview(...$request);music_catalog_review_test_check($p['can_apply']&&count($p['works'])===1&&count($p['occurrences'])===1,'Ready preview discloses canonical work occurrence once.');
    music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$before,'Preview creates no canonical identity, asset or revision.');
    music_catalog_review_test_check($p['expires_at']-$p['created_at']===900,'Preview TTL is fifteen minutes.');
    $read=vp3_music_catalog_review_read_preview_v1($pdo,$user,1,$p['id'],$p['hash']);music_catalog_review_test_check(vp3_music_catalog_review_hash_v1($read['preview'])===vp3_music_catalog_review_hash_v1($p)&&$read['receipt']===null,'Exact preview reread retains baseline and expiry.');
    music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_apply_v1($pdo,$user,1,music_song_metadata_v1_uuid(),$p['id'],$p['hash'],[$ids[0]]),409,'request_conflict');
    $key=music_song_metadata_v1_uuid();$result=$apply($p,$key);$after=music_catalog_review_test_snapshot($pdo);
    music_catalog_review_test_check(!$result['replayed']&&count($result['receipt']['recordings'])===3&&count($result['receipt']['works'])===1,'One work and every affected recording change once.');
    foreach(['tracks','artist_catalog_tracks_v181','artist_catalog_albums_v181','music_assets_v1','music_parties_v1'] as $table)music_catalog_review_test_check($before[$table]===$after[$table],'Credit apply preserves '.$table.'.');
    foreach($catalogs as $catalogId){$metadata=music_song_metadata_v1_get($pdo,1,$catalogId,$user);music_catalog_review_test_check($metadata['metadata']['writers'][0]['party_id']===$target&&$metadata['metadata']['writers'][0]['role']==='Composer','Exact identity replaced, role retained.');music_catalog_review_test_check($metadata['metadata']['rights_notes']==='CATALOG-PRIVATE-AGREEMENT-KEEP','Unrelated private metadata retained.');}
    $retry=$apply($p,$key);music_catalog_review_test_check($retry['replayed']&&vp3_music_catalog_review_hash_v1($retry['receipt'])===vp3_music_catalog_review_hash_v1($result['receipt'])&&!$retry['current']['changed_since_apply'],'Same key returns original completion.');
    music_catalog_review_test_check($after===music_catalog_review_test_snapshot($pdo),'Replay creates no side effect.');music_catalog_review_test_reject(fn()=>$apply($p),409,'preview_applied');
    $old=$preview(...music_catalog_review_test_request($ids,$target,['kind'=>'existing','party_id'=>$source]));
    music_catalog_write($pdo,1,$user,'track','save',music_song_test_input($catalogs[0],['title'=>'Concurrent title']));
    $stale=vp3_music_catalog_review_read_preview_v1($pdo,$user,1,$old['id'],$old['hash']);music_catalog_review_test_check($stale['preview']['state']==='stale'&&!$stale['preview']['can_apply']&&count($stale['preview']['conflicts'])>0,'Concurrent catalog edit invalidates complete preview.');
    music_catalog_review_test_reject(fn()=>$apply($old),409,'preview_stale');$history=$apply($p,$key);music_catalog_review_test_check(vp3_music_catalog_review_hash_v1($history['receipt'])===vp3_music_catalog_review_hash_v1($result['receipt'])&&$history['current']['changed_since_apply'],'Historical receipt is distinct from current later revisions.');
    music_catalog_review_test_check(vp3_music_catalog_review_read_refs_v1($pdo,$user,1,$refs)['items'][0]['status']==='stale','Bounded saved references preserve original fingerprint.');
    $pdo->prepare('UPDATE music_catalog_review_previews_v1 SET expires_at=1 WHERE id=?')->execute([$p['id']]);music_catalog_review_test_check($apply($p,$key)['replayed'],'Completed request precedes obsolete preview expiry.');
    $new=$preview(...music_catalog_review_test_request([$ids[0]],$seed['performer_source']['party_id'],['kind'=>'new','name'=>'A new performer','ipi'=>'','pro'=>''],['performers']));
    music_catalog_review_test_check($new['occurrences'][0]['after']['kind']==='new'&&!isset($new['occurrences'][0]['after']['party_id']),'No pretend party ID during preview.');
    $partyCount=(int)$pdo->query('SELECT COUNT(*) FROM music_parties_v1')->fetchColumn();$newKey=music_song_metadata_v1_uuid();$newResult=$apply($new,$newKey);$apply($new,$newKey);
    music_catalog_review_test_check((int)$pdo->query('SELECT COUNT(*) FROM music_parties_v1')->fetchColumn()===$partyCount+1,'New immutable party is allocated once across retry.');
    music_catalog_write($pdo,1,$user,'track','delete',music_song_test_input($catalogs[2]));$archive=music_song_metadata_v1_row($pdo,1,$catalogs[2]);
    $archivePreview=$preview(...music_catalog_review_test_request($ids,$target,['kind'=>'existing','party_id'=>$source]));music_catalog_review_test_check($archivePreview['can_apply']&&count(array_filter($archivePreview['records'],static fn(array $r):bool=>$r['archived']))===1,'Archived shared sibling is disclosed and explicitly selected.');$apply($archivePreview);
    $now=music_song_metadata_v1_row($pdo,1,$catalogs[2]);music_catalog_review_test_check($archive['archived_at']===$now['archived_at']&&$archive['current_asset_id']===$now['current_asset_id']&&(int)$now['revision']===(int)$archive['revision']+1,'Credit-only change preserves archived state and assets.');
    // Real final revision-write failure proves complete transaction rollback.
    $failure=$preview(...music_catalog_review_test_request($ids,$source,['kind'=>'new','name'=>'Never partly saved','ipi'=>'','pro'=>'']));$frozen=music_catalog_review_test_snapshot($pdo);$last=$failure['affected_recording_ids'][count($failure['affected_recording_ids'])-1];
    $GLOBALS['catalogReviewTestObserver']=static function(string $phase,string $sql,array $params)use($last):void{if($phase==='before'&&str_starts_with($sql,'INSERT INTO music_metadata_revisions_v1')&&($params[0]??null)===$last)throw new RuntimeException('Controlled final revision failure.',503);};
    try{music_catalog_review_test_reject(fn()=>$apply($failure),503);}finally{unset($GLOBALS['catalogReviewTestObserver']);}
    music_catalog_review_test_check($frozen===music_catalog_review_test_snapshot($pdo),'Late failure rolls back party, work, every recording and typed receipt.');$retryKey=music_song_metadata_v1_uuid();music_catalog_review_test_check(!$apply($failure,$retryKey)['replayed'],'Same unapplied preview remains retryable after rollback.');
    // Duplicate same identity+role must block; no automatic collapse.
    $meta=music_song_metadata_v1_get($pdo,1,$seed['replacement_catalog_id'],$user)['metadata'];$meta['performers'][]=$seed['performer_source'];
    music_catalog_write($pdo,1,$user,'track','save',music_song_test_input($seed['replacement_catalog_id'],['music_metadata'=>$meta]));$rid=music_song_metadata_v1_row($pdo,1,$seed['replacement_catalog_id'])['recording_id'];
    $dup=$preview(...music_catalog_review_test_request([$rid],$seed['performer_source']['party_id'],['kind'=>'existing','party_id'=>$seed['performer_target']['party_id']],['performers']));
    music_catalog_review_test_check(!$dup['can_apply']&&in_array('duplicate_credit',$dup['blocking_reasons'],true),'Duplicate identity/role blocks without reordering or collapsing.');music_catalog_review_test_reject(fn()=>$apply($dup),409,'duplicate_credit');
    foreach(['workspace=1&workspace=2','workspace[]=1','workspace=1&unknown=x','workspace=1&preview_id='.str_repeat('a',32)] as $query)music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_destination_parse_v1($query),422,'invalid_request');
    $link=vp3_music_catalog_review_destination_href_v1(1,['state'=>'all','work_id'=>$seed['work_id']],['id'=>$p['id'],'hash'=>$p['hash']]);$destination=vp3_music_catalog_review_destination_parse_v1(parse_url($link,PHP_URL_QUERY));music_catalog_review_test_check($destination['workspace_id']===1&&$destination['preview']['hash']===$p['hash'],'Native destination restores only exact paired preview reference.');
    // Cursor tampering must fail even when the public scope and filter binding is known.
    $scope=vp3_music_catalog_review_scope_v1($pdo,$user,1);$filters=vp3_music_catalog_review_filters_v1([]);$cursor=vp3_music_catalog_review_cursor_v1($scope,$filters,10);music_catalog_review_test_check(vp3_music_catalog_review_cursor_v1($scope,$filters,null,$cursor)===10,'Signed cursor round-trip.');
    $parts=explode('.',$cursor);$parts[1]=rtrim(strtr(base64_encode(vp3_music_catalog_review_json_v1(['after'=>999,'binding'=>vp3_music_catalog_review_hash_v1([11,1,[],$filters]),'issued_at'=>time()])),'+/','-_'),'=');music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_cursor_v1($scope,$filters,null,implode('.',$parts)),422,'invalid_cursor');
    music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_cursor_v1($scope,vp3_music_catalog_review_filters_v1(['review'=>'audio']),null,$cursor),422,'invalid_cursor');
    // Later-entry mutation invalidates earlier content in the completed response.
    $fresh=vp3_music_catalog_review_list_v1($pdo,$user,1,['state'=>'all']);$refs=array_map(static fn(array $row):array=>['catalog_track_id'=>$row['catalog_track_id'],'revision_fingerprint'=>$row['revision_fingerprint']],array_slice($fresh['items'],0,2));
    $changed=false;$GLOBALS['catalogReviewTestObserver']=static function(string $phase,string $sql,array $params)use($pdo,$refs,&$changed):void{if(!$changed&&$phase==='after'&&$sql==='SELECT * FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND id=?'&&($params[1]??null)===$refs[1]['catalog_track_id']){$changed=true;$pdo->prepare('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=?')->execute(['Changed during completed page',$refs[0]['catalog_track_id']]);}};
    try{music_catalog_review_test_reject(fn()=>vp3_music_catalog_review_read_refs_v1($pdo,$user,1,$refs),409,'request_conflict');}finally{unset($GLOBALS['catalogReviewTestObserver']);}
    // One replacement across all four credit fields preserves occurrences and
    // changes each work/recording once, including an explicitly selected no-op.
    $sourceParty=$seed['source_credit'];$meta=music_song_metadata_v1_defaults(['title'=>'All four credit fields']);
    $meta['writers']=[$sourceParty];$meta['publishers']=[array_replace($sourceParty,['role'=>'Publisher'])];$meta['performers']=[array_replace($sourceParty,['role'=>'Lead']),array_replace($sourceParty,['role'=>'Backing'])];$meta['label']=['party_id'=>$source,'name'=>$sourceParty['name']];
    $make=static function(string $title,array $metadata)use($pdo,$user):int{return music_catalog_write($pdo,1,$user,'track','save',['title'=>$title,'visibility'=>'members','is_published'=>0,'request_key'=>music_song_metadata_v1_uuid(),'metadata_revision'=>0,'music_metadata'=>$metadata]);};
    $one=$make('All fields one',$meta);$oneEnvelope=music_song_metadata_v1_get($pdo,1,$one,$user);$two=$make('All fields two',$oneEnvelope['metadata']);$oneId=$oneEnvelope['recording_id'];$twoId=music_song_metadata_v1_row($pdo,1,$two)['recording_id'];$unchangedRid=music_song_metadata_v1_row($pdo,1,$seed['unassigned_catalog_id'])['recording_id'];$unchangedRow=music_song_metadata_v1_row($pdo,1,$seed['unassigned_catalog_id']);
    $multi=$preview(...music_catalog_review_test_request([$oneId,$twoId,$unchangedRid],$source,['kind'=>'new','name'=>'One immutable corrected party','ipi'=>'00111111111','pro'=>'BMI'],['writers','publishers','performers','label']));
    music_catalog_review_test_check($multi['can_apply']&&count($multi['records'])===3&&count($multi['affected_recording_ids'])===2&&count($multi['works'])===1&&count($multi['occurrences'])===8,'Full multi-field occurrences and unrelated selected row remain explicit.');
    $multiApply=$apply($multi);music_catalog_review_test_check(count($multiApply['receipt']['works'])===1&&count($multiApply['receipt']['recordings'])===2,'Each changed owner increments only once for all four fields.');
    foreach([$one,$two] as $cid){$got=music_song_metadata_v1_get($pdo,1,$cid,$user);$m=$got['metadata'];$party=$multiApply['receipt']['replacement_party_id'];music_catalog_review_test_check($got['revision']===2&&$got['work_revision']===2&&$m['writers'][0]['party_id']===$party&&$m['publishers'][0]['party_id']===$party&&$m['label']['party_id']===$party&&array_column($m['performers'],'party_id')===[$party,$party]&&array_column($m['performers'],'role')===['Lead','Backing'],'Exact ordered roles and one allocated party cross all reviewed fields.');}
    music_catalog_review_test_check(music_song_metadata_v1_row($pdo,1,$seed['unassigned_catalog_id'])===$unchangedRow,'Selected no-op recording is not bumped.');
    music_catalog_review_test_reject(fn()=>$preview(...music_catalog_review_test_request([$oneId],$multiApply['receipt']['replacement_party_id'],['kind'=>'new','name'=>'Label only','ipi'=>'007','pro'=>'BMI'],['label'])),422,'invalid_request');
    $label=$preview(...music_catalog_review_test_request([$oneId],$multiApply['receipt']['replacement_party_id'],['kind'=>'new','name'=>'Explicit label','ipi'=>'','pro'=>''],['label']));$apply($label);music_catalog_review_test_check(music_song_metadata_v1_get($pdo,1,$one,$user)['metadata']['writers'][0]['party_id']===$multiApply['receipt']['replacement_party_id'],'Label-only replacement preserves shared composition credits.');
    // New shared membership after preview must conflict; never silently expand.
    $membership=$preview(...music_catalog_review_test_request([$oneId,$twoId],$multiApply['receipt']['replacement_party_id'],['kind'=>'existing','party_id'=>$source],['writers']));
    $third=$make('New shared sibling',music_song_metadata_v1_get($pdo,1,$two,$user)['metadata']);$memberFrozen=music_catalog_review_test_snapshot($pdo);
    $membershipRead=vp3_music_catalog_review_read_preview_v1($pdo,$user,1,$membership['id'],$membership['hash']);music_catalog_review_test_check($membershipRead['preview']['state']==='stale'&&in_array('work_membership',array_column($membershipRead['preview']['conflicts'],'code'),true),'Added sibling marks the exact preview stale.');music_catalog_review_test_reject(fn()=>$apply($membership),409,'preview_stale');music_catalog_review_test_check($memberFrozen===music_catalog_review_test_snapshot($pdo),'Membership conflict changes no recording.');
    // Full shared impact has a hard bound, and growth cannot truncate a retained proposal.
    $hugeMeta=music_song_metadata_v1_defaults(['title'=>'Complete bounded impact']);$hugeMeta['writers']=[$sourceParty];$hugeFirst=$make('Impact first',$hugeMeta);$hugeEnvelope=music_song_metadata_v1_get($pdo,1,$hugeFirst,$user);
    $oldSmall=$preview(...music_catalog_review_test_request([$hugeEnvelope['recording_id']],$source,['kind'=>'existing','party_id'=>$target]));
    for($i=0;$i<100;$i++)$make('Impact sibling '.str_pad((string)$i,3,'0',STR_PAD_LEFT),$hugeEnvelope['metadata']);
    music_catalog_review_test_reject(fn()=>$preview(...music_catalog_review_test_request([$hugeEnvelope['recording_id']],$source,['kind'=>'existing','party_id'=>$target])),422,'impact_too_large');
    $overflow=vp3_music_catalog_review_read_preview_v1($pdo,$user,1,$oldSmall['id'],$oldSmall['hash']);music_catalog_review_test_check($overflow['preview']['state']==='stale'&&!$overflow['preview']['can_apply'],'Growth past 100 keeps old preview explicitly stale.');music_catalog_review_test_reject(fn()=>$apply($oldSmall),409,'preview_stale');
    $wideMeta=$hugeEnvelope['metadata'];$wideMeta['performers']=[];for($i=0;$i<50;$i++)$wideMeta['performers'][]=array_replace($sourceParty,['role'=>str_pad('Role '.$i,100,'r')]);$wideIds=[];
    for($i=0;$i<30;$i++){$cid=$make('Large complete preview '.$i,$wideMeta);$wideIds[]=music_song_metadata_v1_row($pdo,1,$cid)['recording_id'];}
    $beforeLarge=music_catalog_review_test_snapshot($pdo);$previewCount=(int)$pdo->query('SELECT COUNT(*) FROM music_catalog_review_previews_v1')->fetchColumn();
    music_catalog_review_test_reject(fn()=>$preview(...music_catalog_review_test_request($wideIds,$source,['kind'=>'new','name'=>str_repeat('N',190),'ipi'=>str_repeat('1',32),'pro'=>str_repeat('P',120)],['performers'])),422,'preview_too_large');
    music_catalog_review_test_check($beforeLarge===music_catalog_review_test_snapshot($pdo)&&(int)$pdo->query('SELECT COUNT(*) FROM music_catalog_review_previews_v1')->fetchColumn()===$previewCount,'Oversized complete preview rejects without canonical or proposal fragments.');
    // Retained pure-party validation must not allocate or rename canonical parties.
    $partiesBefore=(int)$pdo->query('SELECT COUNT(*) FROM music_parties_v1')->fetchColumn();$candidate=music_song_metadata_v1_party_candidate($pdo,1,['name'=>'Unmaterialized','ipi'=>'','pro'=>'','role'=>'Writer']);music_catalog_review_test_check($candidate['party_id']===''&&(int)$pdo->query('SELECT COUNT(*) FROM music_parties_v1')->fetchColumn()===$partiesBefore,'Pure party candidate cannot allocate.');
    music_catalog_review_test_reject(fn()=>music_song_metadata_v1_party_candidate($pdo,1,['party_id'=>$source,'name'=>'Renamed immutable party']),409);
    // Migration from an actual legacy NOT NULL receipt table preserves every row,
    // created_at and the exact composite uniqueness constraint.
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $migration=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $migration->exec("CREATE TABLE music_catalog_requests_v1(workspace_id BIGINT NOT NULL,user_id BIGINT NOT NULL,request_key VARCHAR(64) NOT NULL,payload_hash CHAR(64) NOT NULL,catalog_track_id BIGINT NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(workspace_id,user_id,request_key))");
        $migration->prepare('INSERT INTO music_catalog_requests_v1 VALUES(?,?,?,?,?,?)')->execute([1,11,'retained-ordinary-save',str_repeat('a',64),10,'2026-01-01 01:02:03']);music_catalog_receipt_schema_v1($migration);music_catalog_receipt_schema_v1($migration);
        $row=$migration->query('SELECT * FROM music_catalog_requests_v1')->fetch();music_catalog_review_test_check($row['catalog_track_id']===10&&$row['created_at']==='2026-01-01 01:02:03'&&$row['request_kind']==='catalog'&&$row['result_json']===null,'Legacy receipt survives additive migration exactly.');
        $migration->beginTransaction();music_catalog_receipt_write_v1($migration,1,11,'batch-kind',str_repeat('b',64),'credit_review',null,['receipt'=>'test']);$migration->commit();music_catalog_review_test_check($migration->query("SELECT catalog_track_id FROM music_catalog_requests_v1 WHERE request_key='batch-kind'")->fetchColumn()===null,'Typed receipt stores NULL, never a fake catalog ID.');
        $error=null;try{$migration->prepare('INSERT INTO music_catalog_requests_v1(workspace_id,user_id,request_key,payload_hash,catalog_track_id) VALUES(1,11,?, ?,10)')->execute(['retained-ordinary-save',str_repeat('a',64)]);}catch(PDOException $e){$error=$e;}music_catalog_review_test_check($error!==null,'Receipt composite primary key survives migration.');
    }
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=11');music_catalog_review_test_reject(fn()=>$apply($p,$key),403,'permission_denied');$pdo->exec('UPDATE users SET is_active=1 WHERE id=11');
    return ['checks'=>$GLOBALS['catalogReviewTestChecks'],'seed'=>$seed,'pdo'=>$pdo];
}
if(!defined('MUSIC_CATALOG_REVIEW_TEST_LIBRARY_ONLY')){
    $result=music_catalog_review_test_suite_v1($GLOBALS['musicCatalogReviewTestPdo']??null);
    echo 'MUSIC_CATALOG_REVIEW_V1=PASS '.$result['checks'].' checks; canonical reads, complete preview, atomic credits, current authority, bounded history and signed cursors; zero skips'.PHP_EOL;
}
