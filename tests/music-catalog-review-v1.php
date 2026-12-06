<?php
declare(strict_types=1);

/** Real canonical metadata and review services; only the legacy host is a fixture. */
if (!defined('MUSIC_SONG_TEST_FIXTURE_ONLY')) define('MUSIC_SONG_TEST_FIXTURE_ONLY', true);
if (!defined('STONEFELLOW_ROOT')) define('STONEFELLOW_ROOT', sys_get_temp_dir().'/vp3-catalog-review-'.bin2hex(random_bytes(6)));
require_once __DIR__.'/music-song-metadata-v1.php';
require_once dirname(__DIR__).'/includes/music-catalog-review-v1.php';
require_once __DIR__.'/fixtures/music-catalog-review-v1.php';
$GLOBALS['musicSongTestPermissionResolver']??=static fn(string $permission,?array $user):bool=>$user!==null&&in_array($permission,['account.access','chat.access'],true);

class MusicCatalogReviewTestStatement extends PDOStatement
{
    protected function __construct() {}
    public function execute(?array $params=null): bool
    {
        if (($observer=$GLOBALS['catalogReviewTestObserver']??null) instanceof Closure) $observer('before',$this->queryString,$params??[]);
        $result=parent::execute($params);
        if (($observer=$GLOBALS['catalogReviewTestObserver']??null) instanceof Closure) $observer('after',$this->queryString,$params??[]);
        return $result;
    }
}

function music_catalog_review_test_check(bool $condition,string $label): void
{
    if (!$condition) throw new RuntimeException('FAIL '.$label);
    $GLOBALS['catalogReviewTestChecks']=($GLOBALS['catalogReviewTestChecks']??0)+1;
    echo 'PASS '.$label.PHP_EOL;
}

function music_catalog_review_test_reject(callable $operation,int $status,string $label): Throwable
{
    try {$operation();} catch (Throwable $error) {
        music_catalog_review_test_check((int)$error->getCode()===$status,$label.' (expected '.$status.', got '.$error->getCode().': '.$error->getMessage().')');
        return $error;
    }
    throw new RuntimeException('FAIL '.$label.' was accepted');
}

/** Portable full-row evidence, including private values that must remain exact. */
function music_catalog_review_test_snapshot(PDO $pdo,bool $includePlans=true): array
{
    $sql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE=\'BASE TABLE\' ORDER BY TABLE_NAME'
        : "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
    $snapshot=[];
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (!$includePlans&&$table==='music_catalog_review_plans_v1') continue;
        if (!preg_match('/\A[a-zA-Z0-9_]+\z/D',$table)) throw new RuntimeException('Unsafe fixture table name.');
        $rows=$pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
        usort($rows,static fn(array $a,array $b):int=>strcmp(music_catalog_review_encode_v1($a),music_catalog_review_encode_v1($b)));
        $snapshot[$table]=$rows;
    }
    return $snapshot;
}

function music_catalog_review_test_request(array $ids,string $group,array $source,array $target,?string $uuid=null): array
{
    return ['request_id'=>$uuid??music_song_metadata_v1_uuid(),'catalog_track_ids'=>$ids,'change'=>[
        'kind'=>'replace_party','group'=>$group,'source'=>['party_id'=>$source['party_id'],'role'=>$source['role']],
        'target'=>isset($target['kind'])?$target:['kind'=>'existing','party_id'=>$target['party_id']],
    ]];
}

function music_catalog_review_test_commit(PDO $pdo,array $user,array $preview): array
{return music_catalog_review_commit_v1($pdo,$user,1,$preview['plan']['id'],$preview['plan']['plan_hash']);}

function music_catalog_review_test_read(PDO $pdo,array $user,array $preview): array
{return music_catalog_review_read_v1($pdo,$user,1,['preview_id'=>$preview['plan']['id'],'plan_hash'=>$preview['plan']['plan_hash']]);}

function music_catalog_review_test_song(PDO $pdo,array $user,string $title,array $metadata): int
{
    return music_catalog_write($pdo,1,$user,'track','save',[
        'title'=>$title,'visibility'=>'members','is_published'=>0,'request_key'=>'catalog-review-test-'.music_song_metadata_v1_uuid(),
        'metadata_revision'=>0,'music_metadata'=>$metadata,
    ]);
}

function music_catalog_review_test_codes(array $item): array
{return array_column($item['findings'],'code');}

function music_catalog_review_test_run(): array
{
    $pdo=db();$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogReviewTestStatement::class,[]]);
    $GLOBALS['catalogReviewTestChecks']=0;$GLOBALS['musicSongTestUserId']=11;
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') music_song_test_seed();
    $audioDirectory=STONEFELLOW_ROOT.'/uploads/artist-music/1';
    if (!is_dir($audioDirectory)) mkdir($audioDirectory,0700,true);
    file_put_contents($audioDirectory.'/legacy.wav',pack('a4Va4a4VvvVVvva4V','RIFF',38,'WAVE','fmt ',16,1,1,8000,16000,2,16,'data',2)."\0\0");
    $user=current_user();
    music_song_metadata_v1_install($pdo);
    $before=music_catalog_review_test_snapshot($pdo);
    music_catalog_review_test_check(!music_catalog_review_ready_v1($pdo),'review schema is installed explicitly');
    music_catalog_review_test_reject(fn()=>music_catalog_review_list_v1($pdo,$user,1),503,'read before upgrade reports the missing schema');
    music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$before,'blocked read performs no request-time DDL or data writes');
    music_catalog_review_schema_v1($pdo);$afterInstall=music_catalog_review_test_snapshot($pdo);music_catalog_review_schema_v1($pdo);
    music_catalog_review_test_check(music_catalog_review_ready_v1($pdo)&&music_catalog_review_test_snapshot($pdo)===$afterInstall,'review installer is repeatable without changing canonical data');
    $seed=music_catalog_review_fixture_v1($pdo);$ids=$seed['shared_catalog_ids'];$source=$seed['source_credit'];$target=$seed['target_party'];

    $before=music_catalog_review_test_snapshot($pdo);$list=music_catalog_review_list_v1($pdo,$user,1,['state'=>'all']);
    $selection=music_catalog_review_read_v1($pdo,$user,1,['catalog_track_ids'=>array_merge($ids,[$seed['foreign_catalog_id']])]);
    $parties=music_catalog_review_parties_v1($pdo,$user,1,['query'=>'Original']);
    music_catalog_review_test_check($list['owner_user_id']===11&&$list['workspace']['id']===1&&$list['protocol']==='vp3_music_catalog_review_v1','every projection carries exact owner, workspace and protocol');
    music_catalog_review_test_check($selection['selection']['unavailable_catalog_track_ids']===[$seed['foreign_catalog_id']]&&count($selection['selection']['items'])===3,'selection re-read echoes unavailable IDs without foreign metadata');
    $options=array_values(array_filter($selection['selection']['source_options'],static fn(array $row):bool=>$row['group']==='writers'));
    music_catalog_review_test_check(count($options)===1&&$options[0]['party_id']===$source['party_id']&&$options[0]['catalog_track_ids']===$ids,'selection source choices retain exact party, role and all selected songs');
    music_catalog_review_test_check(count($parties['items'])>=3&&music_catalog_review_test_snapshot($pdo)===$before,'list, selection and party search are read-only');
    $projected=music_catalog_review_encode_v1([$list,$selection,$parties]);
    foreach ($seed['private_sentinels'] as $sentinel) music_catalog_review_test_check(!str_contains($projected,$sentinel),'projection excludes private fixture value '.substr(hash('sha256',$sentinel),0,8));
    $byId=[];foreach ($list['items'] as $item) $byId[$item['catalog_track_id']]=$item;
    music_catalog_review_test_check(in_array('isrc_unknown',music_catalog_review_test_codes($byId[$seed['incomplete_catalog_id']]),true)&&in_array('iswc_unassigned',music_catalog_review_test_codes($byId[$seed['unassigned_catalog_id']]),true),'unknown and explicitly unassigned identifiers remain distinct');
    music_catalog_review_test_check(in_array('audio_missing',music_catalog_review_test_codes($byId[$ids[0]]),true)&&in_array('audio_unavailable',music_catalog_review_test_codes($byId[$seed['unreadable_catalog_id']]),true),'missing audio and an unavailable assigned file remain distinct');
    music_catalog_review_test_check($byId[$seed['mapping_catalog_id']]['state']==='unavailable'&&$byId[$seed['archived_catalog_id']]['state']==='archived','mapping defects and archived songs have honest current states');
    $identifiers=array_values(array_filter($byId[$seed['incomplete_catalog_id']]['findings'],static fn(array $finding):bool=>$finding['field']==='isrc'));
    music_catalog_review_test_check(str_contains($identifiers[0]['url'],'review_field=isrc')&&str_contains($identifiers[0]['url'],'edit='.$seed['incomplete_catalog_id']),'finding destinations identify the exact song and fixed editor field');
    music_catalog_review_test_reject(fn()=>music_catalog_review_list_v1($pdo,$user,1,['after'=>'1']),422,'list rejects a fabricated string cursor');
    music_catalog_review_test_reject(fn()=>music_catalog_review_read_v1($pdo,$user,1,['catalog_track_ids'=>[$ids[0],$ids[0]]]),422,'selection rejects duplicate IDs');
    music_catalog_review_test_reject(fn()=>music_catalog_review_read_v1($pdo,$user,1,['catalog_track_ids'=>range(1,51)]),422,'selection is bounded to fifty explicit songs');
    $GLOBALS['musicSongTestUserId']=12;$manager=current_user();music_catalog_review_test_check(music_catalog_review_list_v1($pdo,$manager,1)['owner_user_id']===12,'current workspace managers can review without global track authority');
    foreach ([13,14] as $forbidden) {$GLOBALS['musicSongTestUserId']=$forbidden;$other=current_user();music_catalog_review_test_reject(fn()=>music_catalog_review_list_v1($pdo,$other,1),403,'current authority rejects user '.$forbidden);}
    $GLOBALS['musicSongTestUserId']=11;

    $partialRequest=music_catalog_review_test_request(array_slice($ids,0,2),'writers',$source,$target);$coreBefore=music_catalog_review_test_snapshot($pdo,false);
    $partial=music_catalog_review_preview_v1($pdo,$user,1,$partialRequest);
    music_catalog_review_test_check(!$partial['plan']['can_commit']&&$partial['plan']['shared_works'][0]['missing_catalog_track_ids']===[$ids[2]],'shared review exposes the exact unselected linked recording');
    music_catalog_review_test_check(count($partial['plan']['shared_works'][0]['affected'])===3&&music_catalog_review_test_snapshot($pdo,false)===$coreBefore,'blocked preview shows every linked recording without changing credits or parties');
    music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$user,$partial),409,'partial shared-work changes cannot commit');
    $retry=music_catalog_review_preview_v1($pdo,$user,1,$partialRequest);
    music_catalog_review_test_check($retry['replayed']&&$retry['plan']['id']===$partial['plan']['id']&&$retry['plan']['plan_hash']===$partial['plan']['plan_hash'],'lost preview acknowledgement reuses one immutable plan');
    $changedRequest=$partialRequest;$changedRequest['catalog_track_ids']=$ids;
    music_catalog_review_test_reject(fn()=>music_catalog_review_preview_v1($pdo,$user,1,$changedRequest),409,'the same preview UUID cannot silently change the selection');

    $stableRequest=music_catalog_review_test_request($ids,'writers',$source,$target);$stable=music_catalog_review_preview_v1($pdo,$user,1,$stableRequest);
    foreach (['source_credit','target_party'] as $key) {
        $party=$seed[$key];$pdo->prepare('UPDATE music_parties_v1 SET pro=? WHERE party_id=?')->execute(['Changed outside the reviewed plan',$party['party_id']]);
        $driftBefore=music_catalog_review_test_snapshot($pdo);
        music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$user,$stable),409,'current immutable '.$key.' facts fence the commit');
        music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$driftBefore&&music_catalog_review_test_read($pdo,$user,$stable)['plan']['status']==='stale','contributor-fact drift leaves the entire batch untouched');
        $pdo->prepare('UPDATE music_parties_v1 SET pro=? WHERE party_id=?')->execute([$party['pro'],$party['party_id']]);
    }
    music_catalog_write($pdo,1,$user,'track','save',music_song_test_input($ids[1],['description'=>'A current single-song edit must survive']));
    $before=music_catalog_review_test_snapshot($pdo);
    music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$user,$stable),409,'canonical single-song revision change invalidates the whole reviewed batch');
    music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$before,'stale batch preserves the intervening single-song edit and all other rows');

    $newTarget=['kind'=>'new','name'=>'Reviewed New Composer','ipi'=>'00111111111','pro'=>'PRS'];
    $request=music_catalog_review_test_request(array_merge($ids,[$seed['replacement_catalog_id']]),'writers',$source,$newTarget);
    $review=music_catalog_review_preview_v1($pdo,$user,1,$request);
    music_catalog_review_test_check($review['plan']['can_commit']&&$review['plan']['changed']===$ids&&$review['plan']['unchanged']===[$seed['replacement_catalog_id']],'full shared review separates changed and explicitly selected unchanged songs');
    $stored=(string)$pdo->query('SELECT plan_json FROM music_catalog_review_plans_v1 WHERE id='.$pdo->quote($review['plan']['id']))->fetchColumn();
    foreach ($seed['private_sentinels'] as $sentinel) music_catalog_review_test_check(!str_contains($stored,$sentinel),'durable review excludes unrelated private value '.substr(hash('sha256',$sentinel),0,8));
    $before=music_catalog_review_test_snapshot($pdo);$writes=0;
    $GLOBALS['catalogReviewTestObserver']=static function(string $phase,string $sql)use(&$writes):void{
        if (!preg_match('/\AUPDATE music_recordings_v1 SET /',$sql)) return;
        if ($phase==='before'&&$writes===1) throw new RuntimeException('fixture failure after first recording mutation',599);
        if ($phase==='after') ++$writes;
    };
    try {music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$user,$review),599,'failure after the first canonical metadata change escapes the transaction');}
    finally {unset($GLOBALS['catalogReviewTestObserver']);}
    music_catalog_review_test_check($writes===1&&!$pdo->inTransaction()&&music_catalog_review_test_snapshot($pdo)===$before,'partial shared write rolls back the work, recording, revisions, new party and receipt atomically');

    $before=music_catalog_review_test_snapshot($pdo);$prior=[];
    foreach ($ids as $id) $prior[$id]=music_song_metadata_v1_get($pdo,1,$id,$user);
    $commit=music_catalog_review_test_commit($pdo,$user,$review);$after=music_catalog_review_test_snapshot($pdo);$receipt=$commit['receipt'];
    music_catalog_review_test_check(!$commit['replayed']&&$receipt['changed']===$ids&&count($receipt['results'])===3,'one successful commit returns the exact reviewed recording set');
    foreach (['artist_catalog_tracks_v181','tracks','artist_catalog_albums_v181','albums','artist_catalog_photos_v181','music_assets_v1','track_favorites','track_play_sessions'] as $table) {
        music_catalog_review_test_check($before[$table]===$after[$table],'shared metadata review preserves all '.$table.' values');
    }
    music_catalog_review_test_check(count($after['music_parties_v1'])===count($before['music_parties_v1'])+1&&count($after['music_work_revisions_v1'])===count($before['music_work_revisions_v1'])+1,'one new party and one shared work revision are created for the entire batch');
    music_catalog_review_test_check(count($after['music_metadata_revisions_v1'])===count($before['music_metadata_revisions_v1'])+3,'every affected recording receives exactly one metadata snapshot');
    foreach ($ids as $id) {
        $now=music_song_metadata_v1_get($pdo,1,$id,$user);$old=$prior[$id];$a=$old['metadata'];$b=$now['metadata'];unset($a['writers'],$a['work_revision'],$b['writers'],$b['work_revision']);
        music_catalog_review_test_check($now['recording_id']===$old['recording_id']&&$now['work_id']===$old['work_id']&&$now['asset_id']===$old['asset_id']&&$now['revision']===$old['revision']+1&&$now['work_revision']===$old['work_revision']+1,'shared update preserves identity and advances each required revision for song '.$id);
        music_catalog_review_test_check(music_catalog_review_encode_v1($a)===music_catalog_review_encode_v1($b)&&$now['metadata']['writers'][0]['party_id']===$receipt['target']['party_id']&&$now['metadata']['writers'][0]['role']===$source['role'],'shared update changes only the reviewed writer facts and preserves the role for song '.$id);
    }
    $currentSource=music_catalog_review_party_v1($pdo,1,$source['party_id']);
    music_catalog_review_test_check($currentSource['name']===$source['name']&&$currentSource['ipi']===$source['ipi']&&$currentSource['pro']===$source['pro'],'replacing a contributor never renames the original saved party');
    $completed=music_catalog_review_test_snapshot($pdo);$replay=music_catalog_review_test_commit($pdo,$user,$review);
    music_catalog_review_test_check($replay['replayed']&&music_catalog_review_encode_v1($replay['receipt'])===music_catalog_review_encode_v1($receipt)&&music_catalog_review_test_snapshot($pdo)===$completed,'lost commit acknowledgement returns the original receipt with exactly one effect');
    $read=music_catalog_review_test_read($pdo,$user,$review);
    music_catalog_review_test_check($read['plan']['status']==='committed'&&!$read['plan']['can_commit']&&music_catalog_review_encode_v1($read['receipt'])===music_catalog_review_encode_v1($receipt),'saved reference recovers the completed result without resubmitting the change');

    // Performer changes use the canonical metadata writer, without a catalog save
    // that might otherwise touch publication, provider selections or a Player row.
    $performer=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$ids[0]],'performers',$seed['performer_source'],$seed['performer_target']));
    $before=music_catalog_review_test_snapshot($pdo);$oneBefore=music_song_metadata_v1_get($pdo,1,$ids[0],$user);music_catalog_review_test_commit($pdo,$user,$performer);$after=music_catalog_review_test_snapshot($pdo);
    $oneAfter=music_song_metadata_v1_get($pdo,1,$ids[0],$user);
    foreach (['artist_catalog_tracks_v181','tracks','music_assets_v1','music_works_v1','music_work_revisions_v1','music_parties_v1'] as $table) music_catalog_review_test_check($before[$table]===$after[$table],'performer-only change preserves all '.$table.' values');
    $a=$oneBefore['metadata'];$b=$oneAfter['metadata'];unset($a['performers'],$b['performers']);
    music_catalog_review_test_check(music_catalog_review_encode_v1($a)===music_catalog_review_encode_v1($b)&&$oneAfter['revision']===$oneBefore['revision']+1,'performer-only save preserves every unreviewed metadata field');
    music_catalog_review_test_check(count($after['music_metadata_revisions_v1'])===count($before['music_metadata_revisions_v1'])+1,'performer review snapshots only its selected recording');
    $noChange=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$ids[0]],'performers',$seed['performer_source'],$seed['performer_target']));
    music_catalog_review_test_check(!$noChange['plan']['can_commit']&&in_array('no_changes',array_column($noChange['plan']['blockers'],'code'),true),'an absent exact source role cannot create a no-op mutation');

    $dualMetadata=music_song_metadata_v1_get($pdo,1,$seed['replacement_catalog_id'],$user)['metadata'];
    $dualMetadata['work_id']='';$dualMetadata['work_revision']=0;$dualMetadata['work_title']='Two distinct credited composers';$dualMetadata['writers']=[$source,$target];
    $dual=music_catalog_review_test_song($pdo,$user,'Existing replacement is already credited',$dualMetadata);
    $duplicate=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$dual],'writers',$source,$target));
    $before=music_catalog_review_test_snapshot($pdo);
    music_catalog_review_test_check(!$duplicate['plan']['can_commit']&&in_array('duplicate_credit',array_column($duplicate['plan']['blockers'],'code'),true),'an already credited replacement exposes a duplicate party and role blocker');
    music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$user,$duplicate),409,'review cannot collapse two distinct reviewed contributors silently');
    music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$before,'duplicate-credit rejection changes no facts or revision history');
    $wrongRole=$source;$wrongRole['role']='Lyricist';
    $roleReview=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$dual],'writers',$wrongRole,$seed['publisher_target']));
    music_catalog_review_test_check(!$roleReview['plan']['can_commit']&&$roleReview['plan']['changed']===[],'matching a party in another role never replaces its existing contribution');
    $sameFacts=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$dual],'writers',$source,['kind'=>'new','name'=>$source['name'],'ipi'=>$source['ipi'],'pro'=>$source['pro']]));
    music_catalog_review_test_check(!$sameFacts['plan']['can_commit']&&in_array('no_changes',array_column($sameFacts['plan']['blockers'],'code'),true),'identical immutable facts cannot create a redundant new contributor');
    $unknownMetadata=music_song_metadata_v1_defaults(['title'=>'Contributor facts are unknown']);
    $unknownMetadata['writers']=[['party_id'=>'','name'=>'Writer with unknown membership','ipi'=>'','pro'=>'','role'=>'Composer']];
    $unknown=music_catalog_review_test_song($pdo,$user,'Contributor facts are unknown',$unknownMetadata);
    $unknownRow=music_catalog_review_read_v1($pdo,$user,1,['catalog_track_ids'=>[$unknown]])['selection']['items'][0];
    $unknownFindings=array_column($unknownRow['findings'],null,'code');
    music_catalog_review_test_check($unknownFindings['writers_ipi_unknown']['field']==='writers_ipi'&&str_contains($unknownFindings['writers_ipi_unknown']['url'],'review_field=writers_ipi')&&$unknownFindings['writers_pro_unknown']['field']==='writers_pro','missing contributor IPI and PRO actions identify the exact group and input field');

    // A canonical save would create a missing asset for this catalog reference.
    // The reviewed path must roll that unrelated repair back, not silently do it.
    $assetCatalog=artist_music_v185_track($pdo,1,$ids[1]);
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET audio_path=? WHERE id=?')->execute(['/uploads/artist-music/1/legacy.wav',$ids[1]]);
    $pdo->prepare('UPDATE tracks SET audio_path=? WHERE id=?')->execute(['/uploads/artist-music/1/legacy.wav',$assetCatalog['source_track_id']]);
    $assetReview=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$ids[1]],'performers',$seed['performer_source'],['kind'=>'new','name'=>'Must roll back asset party','ipi'=>'','pro'=>'']));
    $before=music_catalog_review_test_snapshot($pdo);$error=music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$user,$assetReview),409,'a performer-only save rejects an unrelated asset repair');
    music_catalog_review_test_check(str_contains($error->getMessage(),'individual metadata or asset review')&&music_catalog_review_test_snapshot($pdo)===$before,'asset-repair rejection rolls back the newly created asset, party and metadata snapshot');
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET audio_path=? WHERE id=?')->execute([$assetCatalog['audio_path'],$ids[1]]);
    $pdo->prepare('UPDATE tracks SET audio_path=? WHERE id=?')->execute([$assetCatalog['audio_path'],$assetCatalog['source_track_id']]);

    // Shared compositions must keep the full linked set stable until commit.
    $publisher=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request($ids,'publishers',$seed['publisher_source'],$seed['publisher_target']));
    $linkedMetadata=music_song_metadata_v1_get($pdo,1,$ids[0],$user)['metadata'];
    $linked=music_catalog_review_test_song($pdo,$user,'Newly linked after the reviewed preview',$linkedMetadata);
    $before=music_catalog_review_test_snapshot($pdo);
    music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$user,$publisher),409,'a newly linked recording invalidates the full shared-work review');
    music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$before,'linked-set conflict applies no partial publisher changes');
    music_catalog_write($pdo,1,$user,'track','delete',music_song_test_input($linked));
    $archivedLinked=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request($ids,'publishers',$seed['publisher_source'],$seed['publisher_target']));
    music_catalog_review_test_check(!$archivedLinked['plan']['can_commit']&&in_array('archived_linked_recording',array_column($archivedLinked['plan']['blockers'],'code'),true)&&in_array($linked,$archivedLinked['plan']['shared_works'][0]['missing_catalog_track_ids'],true),'archived linked recordings are explicit blockers and are never edited indirectly');

    // Exercise actual canonical data at both bounds. Large compositions cannot
    // fit an atomic fifty-song change and never yield a truncated ready plan.
    $largeMetadata=music_song_metadata_v1_get($pdo,1,$seed['replacement_catalog_id'],$user)['metadata'];
    $largeMetadata['work_id']='';$largeMetadata['work_revision']=0;$largeMetadata['work_title']='Large composition review bound';
    $largeId=music_catalog_review_test_song($pdo,$user,'Large shared composition 1',$largeMetadata);
    $largeMetadata=music_song_metadata_v1_get($pdo,1,$largeId,$user)['metadata'];$largeSource=$largeMetadata['writers'][0];
    for ($index=2;$index<=51;++$index) music_catalog_review_test_song($pdo,$user,'Large shared composition '.$index,$largeMetadata);
    $large=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$largeId],'writers',$largeSource,$source));
    music_catalog_review_test_check(!$large['plan']['can_commit']&&count($large['plan']['shared_works'][0]['affected'])===51&&count($large['plan']['shared_works'][0]['missing_catalog_track_ids'])===50&&in_array('shared_work_too_large',array_column($large['plan']['blockers'],'code'),true),'fifty-one linked recordings are fully shown and blocked rather than truncated');
    for ($index=52;$index<=401;++$index) music_catalog_review_test_song($pdo,$user,'Large shared composition '.$index,$largeMetadata);
    $before=music_catalog_review_test_snapshot($pdo);
    music_catalog_review_test_reject(fn()=>music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request([$largeId],'writers',$largeSource,$source)),422,'more than four hundred linked recordings reject the oversized review');
    music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$before,'oversized preview creates neither a partial plan nor canonical changes');

    // Recheck authorization inside the same locked transaction. The native
    // entry point separately races a real second connection against this fence.
    $GLOBALS['musicSongTestUserId']=12;$manager=current_user();
    $managerReview=music_catalog_review_preview_v1($pdo,$manager,1,music_catalog_review_test_request([$seed['replacement_catalog_id']],'performers',$seed['performer_target'],$seed['performer_source']));
    $before=music_catalog_review_test_snapshot($pdo);$revoked=false;
    $GLOBALS['catalogReviewTestObserver']=static function(string $phase,string $sql)use($pdo,&$revoked):void{
        if ($phase==='before'&&!$revoked&&$pdo->inTransaction()&&str_starts_with($sql,'SELECT * FROM users WHERE id=? AND is_active=1')) {
            $revoked=true;$pdo->exec("DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12");
        }
    };
    try {music_catalog_review_test_reject(fn()=>music_catalog_review_test_commit($pdo,$manager,$managerReview),403,'membership lost after initial authority check is rejected inside the write lock');}
    finally {unset($GLOBALS['catalogReviewTestObserver']);$GLOBALS['musicSongTestUserId']=11;}
    music_catalog_review_test_check($revoked&&music_catalog_review_test_snapshot($pdo)===$before,'inside-lock authority failure rolls back all effects and keeps the pending plan');
    $pdo->beginTransaction();
    try {music_catalog_review_test_reject(fn()=>music_catalog_review_commit_v1($pdo,$user,1,$review['plan']['id'],$review['plan']['plan_hash']),409,'commit cannot acknowledge success inside an uncommitted caller transaction');}
    finally {$pdo->rollBack();}

    echo 'MUSIC_CATALOG_REVIEW_V1=PASS '.$GLOBALS['catalogReviewTestChecks'].' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).' real canonical writer, bounded review, exact preservation and atomic rollback'.PHP_EOL;
    return ['seed'=>$seed,'large_catalog_id'=>$largeId,'checks'=>$GLOBALS['catalogReviewTestChecks']];
}

if (!defined('MUSIC_CATALOG_REVIEW_TEST_LIBRARY_ONLY')) {
    set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{
        if (error_reporting()&$severity) throw new ErrorException($message,0,$severity,$file,$line);return false;
    });
    try {music_catalog_review_test_run();}
    finally {
        unset($GLOBALS['catalogReviewTestObserver']);if (db()->inTransaction()) db()->rollBack();
        $file=STONEFELLOW_ROOT.'/uploads/artist-music/1/legacy.wav';if (is_file($file)) unlink($file);
        foreach ([dirname($file),dirname($file,2),dirname($file,3),STONEFELLOW_ROOT] as $directory) @rmdir($directory);
    }
}
