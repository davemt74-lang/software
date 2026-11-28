<?php
declare(strict_types=1);

if(!defined('MUSIC_SONG_TEST_FIXTURE_ONLY'))define('MUSIC_SONG_TEST_FIXTURE_ONLY',true);
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-intake-test-'.bin2hex(random_bytes(6)));
require_once __DIR__.'/music-song-metadata-v1.php';
require_once dirname(__DIR__).'/includes/music-intake-v1.php';
// The authorized intake fixture has account access, without a global
// tracks.manage grant. Dedicated authority tests install canonical SQL grants.
if(!isset($GLOBALS['musicSongTestPermissionResolver']))$GLOBALS['musicSongTestPermissionResolver']=
    static fn(string $permission,?array $user):bool=>$user!==null&&in_array($permission,['account.access','chat.access'],true);

class MusicIntakeTestStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        if(($observer=$GLOBALS['musicIntakeTestObserver']??null) instanceof Closure)$observer('before',$this->queryString,$params??[]);
        $result=parent::execute($params);
        if(($observer=$GLOBALS['musicIntakeTestObserver']??null) instanceof Closure)$observer('after',$this->queryString,$params??[]);
        return $result;
    }
}

function music_intake_test_check(bool $condition,string $label): void
{if(!$condition)throw new RuntimeException('FAIL '.$label);$GLOBALS['musicIntakeTestChecks']=($GLOBALS['musicIntakeTestChecks']??0)+1;echo 'PASS '.$label.PHP_EOL;}

function music_intake_test_reject(callable $call,int $status,string $label): Throwable
{
    try{$call();}catch(Throwable $error){music_intake_test_check((int)$error->getCode()===$status,$label.' (expected '.$status.', got '.$error->getCode().': '.$error->getMessage().')');return $error;}
    throw new RuntimeException('FAIL '.$label.' was accepted');
}

function music_intake_test_snapshot(PDO $pdo,bool $intake=true): array
{
    $sql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE=\'BASE TABLE\' ORDER BY TABLE_NAME':"SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";$out=[];
    foreach($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $table){if(!$intake&&$table==='music_intake_sessions_v1')continue;if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$table))throw new RuntimeException('Invalid fixture table.');$rows=$pdo->query('SELECT * FROM `'.$table.'`')->fetchAll();usort($rows,static fn(array $a,array $b):int=>strcmp(music_intake_encode_v1($a),music_intake_encode_v1($b)));$out[$table]=$rows;}return $out;
}

function music_intake_test_wav(int $dataBytes=131080): string
{return pack('a4Va4a4VvvVVvva4V','RIFF',36+$dataBytes,'WAVE','fmt ',16,1,1,8000,16000,2,16,'data',$dataBytes).str_repeat("\0",$dataBytes);}

function music_intake_test_descriptor(string $key,string $bytes,string $name,?int $chunk=null): array
{
    $chunk??=music_intake_limits_v1()['chunk_bytes'];$hashes=[];for($offset=0;$offset<strlen($bytes);$offset+=$chunk)$hashes[]=hash('sha256',substr($bytes,$offset,$chunk));
    return ($key==='project'?[]:['key'=>$key])+['name'=>$name,'size'=>strlen($bytes),'fingerprint'=>music_intake_fingerprint_v1(strlen($bytes),$chunk,$hashes),'chunk_bytes'=>$chunk];
}

function music_intake_test_request(string $audio,?string $art=null,?string $project=null,?string $batch=null): array
{
    $assets=[music_intake_test_descriptor('master',$audio,'Original master.wav')];if($art!==null)$assets[]=music_intake_test_descriptor('artwork',$art,'Original artwork.png');
    return ['batch_id'=>$batch??music_song_metadata_v1_uuid(),'item_id'=>music_song_metadata_v1_uuid(),'title'=>'Intake '.bin2hex(random_bytes(3)),
        'album_id'=>1,'duration_seconds'=>120,'assets'=>$assets,'project'=>$project===null?null:music_intake_test_descriptor('project',$project,'Original REAPER.zip')];
}

function music_intake_test_action(PDO $pdo,array $user,string $action,array $input=[]): array
{return music_intake_action_v1($pdo,$user,1,$action,$input);}

/** Exercise the internal stream append; HTTP provenance is tested separately. */
function music_intake_test_chunk(PDO $pdo,array $user,string $session,string $key,int $index,string $bytes): array
{
    $scope=music_intake_scope_v1($pdo,$user,1);$row=music_intake_row_v1($pdo,$scope,$session);$lock=music_intake_lock_v1($row);$stream=tmpfile();fwrite($stream,$bytes);rewind($stream);
    try{return music_intake_receive_v1($pdo,$scope,$row,$lock,$key,$index,$stream);}finally{fclose($stream);flock($lock,LOCK_UN);fclose($lock);}
}

function music_intake_test_upload(PDO $pdo,array $user,string $session,string $key,string $bytes,int $chunk=65536): void
{for($index=0,$offset=0;$offset<strlen($bytes);++$index,$offset+=$chunk)music_intake_test_chunk($pdo,$user,$session,$key,$index,substr($bytes,$offset,$chunk));}

function music_intake_test_row(PDO $pdo,array $user,string $id): array
{return music_intake_row_v1($pdo,music_intake_scope_v1($pdo,$user,1),$id);}

function music_intake_test_remove(string $path): void
{
    if(is_link($path)||is_file($path)){unlink($path);return;}if(!is_dir($path))return;
    foreach(scandir($path) as $entry)if($entry!=='.'&&$entry!=='..')music_intake_test_remove($path.'/'.$entry);rmdir($path);
}

function music_intake_test_run(): array
{
    $pdo=db();$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicIntakeTestStatement::class,[]]);$GLOBALS['musicIntakeTestChecks']=0;$GLOBALS['musicSongTestUserId']=11;
    $GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>''],'uploads'=>['music_intake_chunk_bytes'=>65536]];
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')music_song_test_seed();
    $directory=STONEFELLOW_ROOT.'/uploads/artist-music/1';if(!is_dir($directory))mkdir($directory,0700,true);file_put_contents($directory.'/legacy.wav',music_intake_test_wav(2));
    music_song_metadata_v1_install($pdo);$user=current_user();$before=music_intake_test_snapshot($pdo);
    music_intake_test_check(!music_intake_ready_v1($pdo),'intake schema requires an explicit installer');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'probe'),503,'read before upgrade fails without inventing upload readiness');
    music_intake_test_check(music_intake_test_snapshot($pdo)===$before,'missing-schema read makes no tables or catalog changes');
    music_intake_schema_v1($pdo);$installed=music_intake_test_snapshot($pdo);music_intake_schema_v1($pdo);
    music_intake_test_check(music_intake_ready_v1($pdo)&&music_intake_test_snapshot($pdo)===$installed,'explicit intake schema installation is repeatable');
    $probe=music_intake_test_action($pdo,$user,'probe');$limits=$probe['limits'];
    music_intake_test_check($probe['owner_user_id']===11&&$probe['workspace']['id']===1&&$limits['chunk_bytes']===65536&&$limits['max_batch_items']===30&&$limits['lease_seconds']===604800,'probe binds current owner/workspace and immutable bounded upload limits');
    $audio=music_intake_test_wav();$small=music_intake_test_wav(16);$art=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aDw0AAAAASUVORK5CYII=',true);$project="PK\x03\x04fixture association only";
    $request=music_intake_test_request($audio,$art,$project);$otherRequest=music_intake_test_request($small,null,null,$request['batch_id']);$core=music_intake_test_snapshot($pdo,false);
    $first=music_intake_test_action($pdo,$user,'start',$request);$second=music_intake_test_action($pdo,$user,'start',$otherRequest);$id=$first['session']['session_id'];$otherId=$second['session']['session_id'];
    music_intake_test_check($id!==$otherId&&$first['session']['status']==='uploading'&&!$first['session']['can_commit']&&$first['session']['receipt']===null,'each intended row has a distinct server session before any catalog identity exists');
    music_intake_test_check(music_intake_test_snapshot($pdo,false)===$core,'starting several explicit songs creates no public assets or catalog rows');
    $repeat=music_intake_test_action($pdo,$user,'start',$request);
    music_intake_test_check($repeat['replayed']&&$repeat['session']['session_id']===$id&&$repeat['session']['expires_at']===$first['session']['expires_at'],'same start UUID and manifest recover one original lease and session');
    $changed=$request;$changed['title']='Different intended song';music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',$changed),409,'same item UUID cannot change title or file association');
    $invalid=$request;$invalid['item_id']=music_song_metadata_v1_uuid();$invalid['album_id']=2;music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',$invalid),422,'start rejects another workspace album');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',['assets'=>'not an array']),422,'malformed manifests reject at the input boundary');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'read',['session_id'=>$id,'path'=>'/etc/passwd']),422,'no request accepts a local staging path');
    $invalid=$request;$invalid['item_id']=music_song_metadata_v1_uuid();$invalid['assets'][0]['name']='../master.wav';music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',$invalid),422,'manifest file names cannot supply directories');
    $fake=tempnam(sys_get_temp_dir(),'intake-http-');file_put_contents($fake,substr($audio,0,65536));
    try{
        music_intake_test_reject(fn()=>music_intake_action_v1($pdo,$user,1,'chunk',['session_id'=>$id,'asset_key'=>'master','chunk_index'=>0],['chunk'=>['error'=>UPLOAD_ERR_OK,'tmp_name'=>$fake,'size'=>65536,'name'=>'chunk']]),422,'public chunk action rejects a non-HTTP local file');
        music_intake_test_reject(fn()=>artist_music_v185_store_audio(['error'=>UPLOAD_ERR_OK,'tmp_name'=>$fake,'name'=>'master.wav'],1),422,'existing audio upload guard remains intact');
        music_intake_test_reject(fn()=>artist_media_v182_store_photo(['error'=>UPLOAD_ERR_OK,'tmp_name'=>$fake,'size'=>65536],1),422,'existing photo upload guard remains intact');
    }finally{unlink($fake);}
    music_intake_test_check(!(new ReflectionClass(MusicIntakeVerifiedAssetsV1::class))->isInstantiable(),'trusted staged assets have a private constructor');
    $one=music_intake_test_chunk($pdo,$user,$id,'master',0,substr($audio,0,65536));$row=music_intake_test_row($pdo,$user,$id);$stage=music_intake_directory_v1($row,false).'/master.part';
    music_intake_test_check(!$one['replayed']&&music_intake_state_v1($row)['master']['received_bytes']===65536&&filesize($stage)===65536,'first chunk acknowledges only its durably saved bytes');
    file_put_contents($stage,'unacknowledged crash tail',FILE_APPEND);$read=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);clearstatcache(true,$stage);
    music_intake_test_check(filesize($stage)===65536&&$read['session']['assets'][0]['received_bytes']===65536,'reopen truncates unacknowledged bytes to the durable server offset');
    $snapshot=music_intake_test_snapshot($pdo);$retry=music_intake_test_chunk($pdo,$user,$id,'master',0,substr($audio,0,65536));
    music_intake_test_check($retry['replayed']&&music_intake_test_snapshot($pdo)===$snapshot&&filesize($stage)===65536,'lost chunk acknowledgement verifies the same digest without appending twice');
    music_intake_test_reject(fn()=>music_intake_test_chunk($pdo,$user,$id,'master',0,str_repeat('x',65536)),409,'a repeated acknowledged chunk cannot change content');
    music_intake_test_reject(fn()=>music_intake_test_chunk($pdo,$user,$id,'master',2,substr($audio,131072)),409,'future chunks cannot skip the confirmed offset');
    music_intake_test_reject(fn()=>music_intake_test_chunk($pdo,$user,$otherId,'artwork',0,$art),422,'an unassociated file role cannot be attached to another song');
    $pause=music_intake_test_action($pdo,$user,'pause',['session_id'=>$id]);$pausedSnapshot=music_intake_test_snapshot($pdo);$reopen=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);
    music_intake_test_check($pause['session']['status']==='paused'&&$reopen['session']['status']==='paused'&&music_intake_test_snapshot($pdo)===$pausedSnapshot,'reload reads paused progress without automatically resuming');
    music_intake_test_reject(fn()=>music_intake_test_chunk($pdo,$user,$id,'master',1,substr($audio,65536,65536)),409,'paused upload rejects new bytes');
    music_intake_test_action($pdo,$user,'resume',['session_id'=>$id]);music_intake_test_chunk($pdo,$user,$id,'master',1,substr($audio,65536,65536));
    $badTail=str_repeat('z',strlen($audio)-131072);music_intake_test_reject(fn()=>music_intake_test_chunk($pdo,$user,$id,'master',2,$badTail),409,'complete upload must match the immutable whole-file chunk fingerprint');
    $afterBad=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);
    music_intake_test_check($afterBad['session']['assets'][0]['received_bytes']===131072&&!$afterBad['session']['assets'][0]['complete'],'fingerprint failure acknowledges no part of the final rejected chunk');
    music_intake_test_chunk($pdo,$user,$id,'master',2,substr($audio,131072));$masterReady=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);
    music_intake_test_check($masterReady['session']['assets'][0]['complete']&&!$masterReady['session']['can_commit'],'verified master waits for its explicitly associated artwork');
    music_intake_test_upload($pdo,$user,$id,'artwork',$art);$ready=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);
    music_intake_test_check($ready['session']['status']==='ready'&&$ready['session']['can_commit']&&music_intake_encode_v1($ready['session']['project'])===music_intake_encode_v1($request['project']),'ready status means every actual file was verified and the original REAPER association survives');
    $readyText=music_intake_encode_v1($ready);music_intake_test_check(!str_contains($readyText,STONEFELLOW_ROOT)&&!str_contains($readyText,'/private/')&&!str_contains($readyText,'sha256'),'progress projection exposes no local paths or internal content state');
    $row=music_intake_test_row($pdo,$user,$id);$lock=music_intake_lock_v1($row);
    try{music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'read',['session_id'=>$id]),423,'another open session lock cannot be stolen by a competing tab');}
    finally{flock($lock,LOCK_UN);fclose($lock);}

    $before=music_intake_test_snapshot($pdo);$failed=false;
    $GLOBALS['musicIntakeTestObserver']=static function(string $phase,string $sql)use(&$failed):void{if($phase==='before'&&str_starts_with($sql,'INSERT INTO music_metadata_revisions_v1')){$failed=true;throw new RuntimeException('fixture canonical metadata failure',599);}};
    try{music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]),599,'canonical metadata failure interrupts the staged commit');}
    finally{unset($GLOBALS['musicIntakeTestObserver']);}
    music_intake_test_check($failed&&!$pdo->inTransaction()&&music_intake_test_snapshot($pdo)===$before,'failed catalog commit rolls back identities, metadata and both request receipts');
    $row=music_intake_test_row($pdo,$user,$id);$state=music_intake_state_v1($row);
    music_intake_test_check(is_file($stage)&&hash_file('sha256',$stage)===hash('sha256',$audio)&&!is_file(STONEFELLOW_ROOT.music_intake_copied_path_v1($row,'master',$state['master']))&&!is_file(STONEFELLOW_ROOT.music_intake_copied_path_v1($row,'artwork',$state['artwork'])),'failed save preserves resumable originals and removes only unreferenced copied assets');
    $commit=music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]);$receipt=$commit['session']['receipt'];$saved=artist_music_v185_track($pdo,1,$receipt['catalog_track_id']);$recording=music_song_metadata_v1_get($pdo,1,$receipt['catalog_track_id'],$user);
    music_intake_test_check($commit['session']['status']==='committed'&&$receipt['recording_id']===$recording['recording_id']&&$receipt['asset_id']===$recording['asset_id']&&$receipt['production_track_id']===(int)$saved['source_track_id'],'canonical commit retains original catalog, recording, asset and production identities');
    music_intake_test_check((int)$saved['is_published']===0&&$saved['visibility']==='members'&&(int)$saved['album_id']===1&&$receipt['cover_photo_id']>0,'intake saves the exact master/artwork/album association as an unpublished draft');
    $masterPath=artist_music_v185_resolve_audio($pdo,$saved);$photoPath=artist_media_v182_resolve_photo_file($pdo,1,$receipt['cover_photo_id']);
    music_intake_test_check($masterPath&&$photoPath&&hash_file('sha256',$masterPath)===hash('sha256',$audio)&&hash_file('sha256',$photoPath)===hash('sha256',$art)&&!is_file($stage),'final canonical files match the originals before staging cleanup');
    music_intake_test_check($receipt['availability']['project_import']&&str_contains($receipt['project_import_url'],'track='.$receipt['catalog_track_id'])&&str_contains($receipt['editor_url'],'edit='.$receipt['catalog_track_id']),'completion offers exact authorized editor, Studio and project-import destinations');
    $completed=music_intake_test_snapshot($pdo);$repeat=music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]);
    music_intake_test_check($repeat['replayed']&&$repeat['session']['receipt']===$receipt&&music_intake_test_snapshot($pdo)===$completed,'lost completion acknowledgement returns the original receipt and has no second effect');
    music_intake_test_action($pdo,$user,'cancel',['session_id'=>$id]);music_intake_test_action($pdo,$user,'pause',['session_id'=>$id]);
    music_intake_test_check(music_intake_test_snapshot($pdo)===$completed&&is_file($masterPath)&&is_file($photoPath),'pause and cancel never remove a committed song or its listening/artwork files');
    music_intake_test_upload($pdo,$user,$otherId,'master',$small);$other=music_intake_test_action($pdo,$user,'commit',['session_id'=>$otherId]);
    music_intake_test_check($other['session']['receipt']['catalog_track_id']!==$receipt['catalog_track_id']&&$other['session']['receipt']['recording_id']!==$receipt['recording_id']&&$other['session']['receipt']['production_track_id']!==$receipt['production_track_id'],'several intended songs become distinct canonical and Player identities');
    music_catalog_write($pdo,1,$user,'track','save',music_song_test_input($receipt['catalog_track_id'],['title'=>'Later canonical editor title']));
    $later=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);music_intake_test_check($later['session']['receipt']===$receipt&&music_intake_encode_v1($later['session']['project'])===music_intake_encode_v1($request['project']),'later canonical edits do not rewrite the original item receipt or project association');
    $pdo->prepare('UPDATE music_intake_sessions_v1 SET expires_at=? WHERE session_id=?')->execute([time()-1,$id]);
    music_intake_test_check(music_intake_test_action($pdo,$user,'commit',['session_id'=>$id])['session']['receipt']===$receipt,'completed receipt survives staging expiry without creating another song');

    $cancelRequest=music_intake_test_request($audio);$cancel=music_intake_test_action($pdo,$user,'start',$cancelRequest);$cancelId=$cancel['session']['session_id'];music_intake_test_chunk($pdo,$user,$cancelId,'master',0,substr($audio,0,65536));
    $cancelPath=music_intake_directory_v1(music_intake_test_row($pdo,$user,$cancelId),false).'/master.part';$cancelled=music_intake_test_action($pdo,$user,'cancel',['session_id'=>$cancelId]);
    music_intake_test_check($cancelled['session']['status']==='cancelled'&&!is_file($cancelPath),'cancel discards only uncommitted staging');
    $cancelRetry=music_intake_test_action($pdo,$user,'start',$cancelRequest);music_intake_test_check($cancelRetry['session']['session_id']===$cancelId&&$cancelRetry['session']['status']==='cancelled','cancelled item UUID remains a tombstone after cleanup');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'commit',['session_id'=>$cancelId]),410,'cancelled UUID cannot create a later duplicate song');
    $expiry=music_intake_test_action($pdo,$user,'start',music_intake_test_request($audio));$expiryId=$expiry['session']['session_id'];music_intake_test_chunk($pdo,$user,$expiryId,'master',0,substr($audio,0,65536));
    $expiryPath=music_intake_directory_v1(music_intake_test_row($pdo,$user,$expiryId),false).'/master.part';$pdo->prepare('UPDATE music_intake_sessions_v1 SET expires_at=? WHERE session_id=?')->execute([time()-1,$expiryId]);
    $expired=music_intake_test_action($pdo,$user,'read',['session_id'=>$expiryId]);music_intake_test_check($expired['session']['status']==='expired'&&!is_file($expiryPath)&&!$expired['session']['can_commit'],'absolute lease expiry discards staged bytes but preserves the identity tombstone');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'resume',['session_id'=>$expiryId]),410,'expired reads never renew the upload lease');
    $lost=music_intake_test_action($pdo,$user,'start',music_intake_test_request($audio));$lostId=$lost['session']['session_id'];music_intake_test_chunk($pdo,$user,$lostId,'master',0,substr($audio,0,65536));
    $lostRow=music_intake_test_row($pdo,$user,$lostId);$corrupt=music_intake_state_v1($lostRow);$corrupt['master']['received_chunks']=2;
    $pdo->prepare('UPDATE music_intake_sessions_v1 SET assets_json=? WHERE session_id=?')->execute([music_intake_encode_v1($corrupt),$lostId]);
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'read',['session_id'=>$lostId]),409,'inconsistent durable offsets and chunk evidence fail closed');
    $pdo->prepare('UPDATE music_intake_sessions_v1 SET assets_json=? WHERE session_id=?')->execute([$lostRow['assets_json'],$lostId]);
    $lostPath=music_intake_directory_v1($lostRow,false).'/master.part';unlink($lostPath);
    $lostList=music_intake_test_action($pdo,$user,'list',['batch_id'=>$lost['session']['batch_id']]);
    music_intake_test_check($lostList['items'][0]['restart_required']&&$lostList['items'][0]['status']==='paused'&&!$lostList['items'][0]['can_commit'],'list recovery does not advertise missing acknowledged staging as usable');
    $missing=music_intake_test_action($pdo,$user,'read',['session_id'=>$lostId]);
    music_intake_test_check($missing['session']['status']==='paused'&&$missing['session']['restart_required']&&$missing['session']['assets'][0]['received_bytes']===65536,'lost acknowledged storage is explicit and never fabricated from file length');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'resume',['session_id'=>$lostId]),409,'missing acknowledged bytes require a new explicit item');music_intake_test_action($pdo,$user,'cancel',['session_id'=>$lostId]);

    $invalidAudio='This is not audio content';$badRequest=music_intake_test_request($invalidAudio);$bad=music_intake_test_action($pdo,$user,'start',$badRequest);$badId=$bad['session']['session_id'];
    music_intake_test_reject(fn()=>music_intake_test_chunk($pdo,$user,$badId,'master',0,$invalidAudio),422,'complete fingerprint does not bypass existing audio content validation');
    music_intake_test_check(!music_intake_test_action($pdo,$user,'read',['session_id'=>$badId])['session']['can_commit'],'unsupported content never reports ready');music_intake_test_action($pdo,$user,'cancel',['session_id'=>$badId]);
    $GLOBALS['config']['uploads']['music_intake_chunk_bytes']=131072;$hostRequest=music_intake_test_request($audio);$host=music_intake_test_action($pdo,$user,'start',$hostRequest);$hostId=$host['session']['session_id'];$GLOBALS['config']['uploads']['music_intake_chunk_bytes']=65536;
    $hostRetry=music_intake_test_action($pdo,$user,'start',$hostRequest);
    music_intake_test_check($hostRetry['replayed']&&$hostRetry['session']['session_id']===$hostId&&$hostRetry['session']['restart_required']&&$hostRetry['session']['assets'][0]['chunk_bytes']===131072,'reduced hosting limits preserve the original manifest and expose a useful restart requirement');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'resume',['session_id'=>$hostId]),409,'resume never silently reinterprets original chunk boundaries');music_intake_test_action($pdo,$user,'cancel',['session_id'=>$hostId]);

    $quotaBatch=music_song_metadata_v1_uuid();$quotaIds=[];
    for($index=0;$index<30;++$index)$quotaIds[]=music_intake_test_action($pdo,$user,'start',music_intake_test_request($small,null,null,$quotaBatch))['session']['session_id'];
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',music_intake_test_request($small,null,null,$quotaBatch)),429,'one batch accepts at most thirty explicit immutable item identities');
    $page1=music_intake_test_action($pdo,$user,'list',['batch_id'=>$quotaBatch]);$page2=music_intake_test_action($pdo,$user,'list',['batch_id'=>$quotaBatch,'after'=>$page1['pagination']['next_after']]);
    music_intake_test_check(count($page1['items'])===25&&count($page2['items'])===5&&array_column(array_merge($page1['items'],$page2['items']),'session_id')===$quotaIds&&!$page2['pagination']['has_more'],'bounded stable sequence paging rediscovers every batch item once');
    $otherBatch=music_song_metadata_v1_uuid();for($index=0;$index<30;++$index)$quotaIds[]=music_intake_test_action($pdo,$user,'start',music_intake_test_request($small,null,null,$otherBatch))['session']['session_id'];
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',music_intake_test_request($small)),429,'active server staging is bounded to sixty sessions');
    foreach($quotaIds as $quotaId)music_intake_test_action($pdo,$user,'cancel',['session_id'=>$quotaId]);
    $GLOBALS['config']['uploads']['max_artist_audio_bytes']=1024*1024*1024;$large=music_intake_test_request($small);$large['assets'][0]['size']=1024*1024*1024;
    $largeA=music_intake_test_action($pdo,$user,'start',$large);$large['item_id']=music_song_metadata_v1_uuid();$largeB=music_intake_test_action($pdo,$user,'start',$large);
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',music_intake_test_request($small)),429,'declared active staging bytes cannot exceed two GiB even before chunks arrive');
    foreach([$largeA,$largeB] as $largeItem)music_intake_test_action($pdo,$user,'cancel',['session_id'=>$largeItem['session']['session_id']]);unset($GLOBALS['config']['uploads']['max_artist_audio_bytes']);

    foreach([13,14] as $denied){$GLOBALS['musicSongTestUserId']=$denied;$outsider=current_user();music_intake_test_reject(fn()=>music_intake_test_action($pdo,$outsider,'read',['session_id'=>$id]),403,'current workspace authority rejects user '.$denied);}
    $GLOBALS['musicSongTestUserId']=12;$manager=current_user();$managerStart=music_intake_test_action($pdo,$manager,'start',music_intake_test_request($small));$managerId=$managerStart['session']['session_id'];music_intake_test_upload($pdo,$manager,$managerId,'master',$small);$before=music_intake_test_snapshot($pdo);$revoked=false;
    $GLOBALS['musicIntakeTestObserver']=static function(string $phase,string $sql)use($pdo,&$revoked):void{if(!$revoked&&$phase==='before'&&$pdo->inTransaction()&&str_starts_with($sql,'SELECT * FROM users WHERE id=? AND is_active=1')){$revoked=true;$pdo->exec('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12');}};
    try{music_intake_test_reject(fn()=>music_intake_test_action($pdo,$manager,'commit',['session_id'=>$managerId]),403,'canonical intake commit refreshes authority under the workspace write lock');}
    finally{unset($GLOBALS['musicIntakeTestObserver']);}
    music_intake_test_check($revoked&&music_intake_test_snapshot($pdo)===$before,'inside-lock authority loss rolls back every identity and keeps resumable originals');
    music_intake_test_action($pdo,$manager,'cancel',['session_id'=>$managerId]);$GLOBALS['musicSongTestUserId']=11;
    $pdo->exec('UPDATE users SET enabled=0 WHERE id=11');$before=music_intake_test_snapshot($pdo);music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]),403,'completed receipt replay rechecks current plugin/workspace authority');music_intake_test_check(music_intake_test_snapshot($pdo)===$before,'rejected completed replay has no second effect');$pdo->exec('UPDATE users SET enabled=1 WHERE id=11');
    $pdo->prepare('DELETE FROM artist_catalog_tracks_v181 WHERE id=? AND workspace_id=1')->execute([$receipt['catalog_track_id']]);$deleted=music_intake_test_snapshot($pdo);$gone=music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]);
    music_intake_test_check($gone['session']['status']==='committed'&&$gone['session']['receipt']['catalog_track_id']===$receipt['catalog_track_id']&&!$gone['session']['receipt']['availability']['catalog']&&$gone['session']['receipt']['editor_url']===null&&music_intake_test_snapshot($pdo)===$deleted,'completed replay cannot recreate a deleted song and retains honest original identity');
    echo 'MUSIC_INTAKE_V1=PASS '.$GLOBALS['musicIntakeTestChecks'].' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).' actual canonical saves, file evidence, offsets, rollback and original receipts'.PHP_EOL;
    return ['user'=>$user,'small_audio'=>$small,'audio'=>$audio,'checks'=>$GLOBALS['musicIntakeTestChecks']];
}

if(!defined('MUSIC_INTAKE_TEST_LIBRARY_ONLY')){
    set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});
    try{music_intake_test_run();}finally{unset($GLOBALS['musicIntakeTestObserver']);if(db()->inTransaction())db()->rollBack();music_intake_test_remove(STONEFELLOW_ROOT);}
}
