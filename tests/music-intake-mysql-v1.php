<?php
declare(strict_types=1);

/** Destructive native fixture, restricted to one explicitly authorized database. */
$intakeDsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($intakeDsn===''){echo "MUSIC_INTAKE_MYSQL_V1=SKIP MUSIC_TEST_MYSQL_DSN is not configured; no native behavior was verified.\n";exit(0);}
if(getenv('MUSIC_INTAKE_RESET_TEST_DB')!=='1')throw new RuntimeException('Set MUSIC_INTAKE_RESET_TEST_DB=1 to authorize resetting exactly vp3_music_test.');
if(!str_starts_with($intakeDsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native MySQL PDO is required.');
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});

class MusicIntakeNativePDO extends PDO
{
    public function commit(): bool
    {
        $result=parent::commit();
        if(($after=$GLOBALS['musicIntakeNativeAfterCommit']??null) instanceof Closure)$after();
        return $result;
    }
}

function music_intake_native_connection(): PDO
{
    $pdo=new MusicIntakeNativePDO(getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('The native intake fixture requires exactly vp3_music_test.');
    $pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=15');return $pdo;
}

function music_intake_native_reset(PDO $pdo): void
{
    if(getenv('MUSIC_INTAKE_RESET_TEST_DB')!=='1'||$pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('Isolated database reset is not authorized.');
    if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row){
        if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$row['TABLE_NAME']))throw new RuntimeException('Invalid fixture table name.');$pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}

/** Legacy host adapters only; metadata/intake tables use production installers. */
function music_intake_native_host(PDO $pdo): void
{
    $tables=[
        'users'=>'id BIGINT PRIMARY KEY,role VARCHAR(32),is_active TINYINT,enabled TINYINT,display_name VARCHAR(190)',
        'artist_workspaces_v181'=>'id BIGINT PRIMARY KEY,artist_user_id BIGINT,workspace_name VARCHAR(190)',
        'artist_team_members'=>'artist_user_id BIGINT,member_user_id BIGINT,team_role VARCHAR(32),PRIMARY KEY(artist_user_id,member_user_id)',
        'albums'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,title VARCHAR(190),release_date DATE,description TEXT,cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',sort_order INT DEFAULT 0,is_published TINYINT DEFAULT 0",
        'artist_catalog_albums_v181'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,source_album_id BIGINT,title VARCHAR(190),release_date DATE,description TEXT,cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,sort_order INT DEFAULT 0,visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_photos_v181'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,image_path VARCHAR(500),title VARCHAR(190),caption TEXT,alt_text VARCHAR(190),visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'tracks'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,owner_user_id BIGINT,producer_user_id BIGINT,album_id BIGINT,title VARCHAR(190),album VARCHAR(190) DEFAULT '',duration VARCHAR(32) DEFAULT '',lyrics TEXT NOT NULL,description TEXT,credits TEXT,genre VARCHAR(120) DEFAULT '',mood VARCHAR(255) DEFAULT '',energy VARCHAR(20) DEFAULT '',tempo_bpm DECIMAL(8,2),keywords VARCHAR(500) DEFAULT '',audio_path VARCHAR(500) DEFAULT '',cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_tracks_v181'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,source_track_id BIGINT,title VARCHAR(190),album VARCHAR(190) DEFAULT '',album_id BIGINT,description TEXT,genre VARCHAR(120) DEFAULT '',duration_seconds INT,track_number INT DEFAULT 0,audio_path VARCHAR(500) DEFAULT '',cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'track_favorites'=>'user_id BIGINT,track_id BIGINT,PRIMARY KEY(user_id,track_id),FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(track_id) REFERENCES tracks(id)',
        'track_play_sessions'=>'id BIGINT PRIMARY KEY,user_id BIGINT,track_id BIGINT,listened_seconds DECIMAL(10,2),FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(track_id) REFERENCES tracks(id)',
    ];
    foreach($tables as $name=>$definition)$pdo->exec('CREATE TABLE `'.$name.'` ('.$definition.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("INSERT INTO users VALUES(11,'customer',1,1,'Artist One'),(12,'customer',1,0,'Manager'),(13,'customer',1,0,'Producer'),(14,'customer',1,1,'Artist Two'),(15,'admin',1,1,'Administrator')");
    $pdo->exec("INSERT INTO artist_workspaces_v181 VALUES(1,11,'First Studio'),(2,14,'Second Studio')");$pdo->exec("INSERT INTO artist_team_members VALUES(11,12,'manager'),(11,13,'producer')");
    $pdo->exec("INSERT INTO artist_catalog_albums_v181(id,workspace_id,title,description) VALUES(1,1,'First album',''),(2,2,'Foreign album','')");
    $pdo->exec("INSERT INTO artist_catalog_photos_v181(id,workspace_id,image_path) VALUES(1,1,'/uploads/artist-media/1/photos/cover.png'),(2,2,'/uploads/artist-media/2/photos/cover.png')");
    $pdo->exec("INSERT INTO tracks(id,workspace_id,owner_user_id,title,lyrics,description,audio_path,visibility,is_published) VALUES(42,1,11,'Legacy recording','Keep original lyrics','','/uploads/artist-music/1/legacy.wav','public',1),(84,2,14,'Foreign secret','','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $pdo->exec("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,source_track_id,title,description,audio_path,visibility,is_published) VALUES(10,1,42,'Legacy recording','','/uploads/artist-music/1/legacy.wav','public',1),(20,2,84,'Foreign secret','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $pdo->exec('INSERT INTO track_favorites VALUES(11,42)');$pdo->exec('INSERT INTO track_play_sessions VALUES(7,11,42,45)');
}

function music_intake_native_wait(callable $condition,string $label,int $seconds=12): void
{
    $deadline=microtime(true)+$seconds;do{if($condition())return;usleep(20000);}while(microtime(true)<$deadline);throw new RuntimeException('Timed out waiting for '.$label.'.');
}

function music_intake_native_write(string $path,array $data): void
{$temporary=$path.'.'.getmypid().'.tmp';file_put_contents($temporary,json_encode($data,JSON_THROW_ON_ERROR));rename($temporary,$path);}

function music_intake_native_spawn(string $mode,string $name,string $directory): mixed
{
    $process=proc_open([PHP_BINARY,__FILE__,'worker',$mode,$name,$directory],[0=>['file','/dev/null','r'],1=>['file',$directory.'/'.$name.'.log','w'],2=>['file',$directory.'/'.$name.'.err','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Could not start independent intake worker.');return $process;
}

function music_intake_native_result(string $directory,string $name,bool $success=true): array
{
    music_intake_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.json'),$name.' result');$result=json_decode(file_get_contents($directory.'/'.$name.'.json'),true,24,JSON_THROW_ON_ERROR);
    if($success&&!$result['ok'])throw new RuntimeException($name.' failed: '.$result['error']);return $result;
}

function music_intake_native_kill(mixed $process): void
{
    $status=proc_get_status($process);if(!$status['running'])throw new RuntimeException('Expected a live process at the interruption boundary.');
    if(!proc_terminate($process,9))throw new RuntimeException('Could not inject abrupt process interruption.');proc_close($process);
}

function music_intake_native_worker(string $mode,string $name,string $directory): never
{
    try{
        $pdo=db();$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicIntakeTestStatement::class,[]]);$manifest=json_decode(file_get_contents($directory.'/manifest.json'),true,24,JSON_THROW_ON_ERROR);
        $GLOBALS['musicSongTestUserId']=$manifest['user_id'];$user=current_user();$GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>''],'uploads'=>['music_intake_chunk_bytes'=>65536]];
        file_put_contents($directory.'/'.$name.'.connection',(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
        $hold=static function(string $marker)use($directory):void{file_put_contents($directory.'/'.$marker,'1');music_intake_native_wait(static fn():bool=>is_file($directory.'/release'),'interrupted worker release');};
        $GLOBALS['musicIntakeTestObserver']=static function(string $phase,string $sql)use($mode,$name,$directory,$hold):void{
            if($phase!=='before')return;
            if($sql==='SELECT id FROM artist_workspaces_v181 WHERE id=? FOR UPDATE')file_put_contents($directory.'/'.$name.'.at-lock','1');
            if($mode==='chunk-hold'&&str_starts_with($sql,'UPDATE music_intake_sessions_v1 SET assets_json='))$hold('chunk-written');
            if($mode==='commit-hold'&&str_starts_with($sql,"UPDATE music_intake_sessions_v1 SET status='committed'"))$hold('canonical-pending');
        };
        if($mode==='after-commit')$GLOBALS['musicIntakeNativeAfterCommit']=static function()use($hold):void{$hold('canonical-durable');};
        if(in_array($mode,['chunk','chunk-hold'],true))$value=music_intake_test_chunk($pdo,$user,$manifest['session_id'],'master',0,file_get_contents($directory.'/chunk.bin'));
        else $value=music_intake_test_action($pdo,$user,'commit',['session_id'=>$manifest['session_id']]);
        music_intake_native_write($directory.'/'.$name.'.json',['ok'=>true,'result'=>$value]);exit(0);
    }catch(Throwable $error){music_intake_native_write($directory.'/'.$name.'.json',['ok'=>false,'code'=>$error->getCode(),'error'=>$error->getMessage()]);exit(0);}
}

if(defined('MUSIC_INTAKE_NATIVE_LIBRARY_ONLY'))return;

$pdo=music_intake_native_connection();$GLOBALS['musicSongTestConnection']=$pdo;define('MUSIC_INTAKE_TEST_LIBRARY_ONLY',true);
if(($argv[1]??'')==='worker'){
    if(!in_array($argv[2]??'',['chunk','chunk-hold','commit','commit-hold','after-commit'],true)||!preg_match('/\A[a-z-]+\z/D',$argv[3]??'')||!is_dir($argv[4]??''))throw new RuntimeException('Invalid native worker.');
    $manifest=json_decode(file_get_contents($argv[4].'/manifest.json'),true,24,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$manifest['root']);require __DIR__.'/music-intake-v1.php';music_intake_native_worker($argv[2],$argv[3],$argv[4]);
}
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-intake-native-'.bin2hex(random_bytes(6)));require __DIR__.'/music-intake-v1.php';
$processes=[];$directory=null;
try{
    music_intake_native_reset($pdo);music_intake_native_host($pdo);$suite=music_intake_test_run();$user=$suite['user'];$audio=$suite['audio'];$small=$suite['small_audio'];$portable=$GLOBALS['musicIntakeTestChecks'];
    require_once dirname(__DIR__).'/includes/music-folder-v1.php';
    music_folder_schema_v1($pdo);
    music_folder_schema_v1($pdo);
    $code=music_folder_manage_v1($pdo,$user,1,'connect')['code'];
    $token=music_folder_scan_v1($pdo,'pair',$code,[],[])['token'];
    music_intake_test_check(music_folder_scan_v1($pdo,'probe',$token,[],[])['chunk_bytes']>0,'folder link and scope round trip on native MySQL');
    music_folder_manage_v1($pdo,$user,1,'disconnect');
    music_intake_test_reject(fn()=>music_folder_scan_v1($pdo,'probe',$token,[],[]),401,'native MySQL disconnect revokes a scanner key');
    $directory=sys_get_temp_dir().'/music-intake-native-race-'.bin2hex(random_bytes(8));mkdir($directory,0700);file_put_contents($directory.'/chunk.bin',substr($audio,0,65536));
    $request=music_intake_test_request($audio);$start=music_intake_test_action($pdo,$user,'start',$request);$id=$start['session']['session_id'];$manifest=['root'=>STONEFELLOW_ROOT,'session_id'=>$id,'user_id'=>11];music_intake_native_write($directory.'/manifest.json',$manifest);
    $processes['writer']=music_intake_native_spawn('chunk-hold','chunk-writer',$directory);music_intake_native_wait(static fn():bool=>is_file($directory.'/chunk-written'),'fsynced bytes before durable acknowledgement');
    $processes['rival']=music_intake_native_spawn('chunk','chunk-rival',$directory);$rival=music_intake_native_result($directory,'chunk-rival',false);proc_close($processes['rival']);unset($processes['rival']);
    music_intake_test_check(!$rival['ok']&&$rival['code']===423,'independent chunk request cannot bypass the live filesystem session lock');
    music_intake_native_kill($processes['writer']);unset($processes['writer']);$row=music_intake_test_row($pdo,$user,$id);$stage=music_intake_directory_v1($row,false).'/master.part';clearstatcache(true,$stage);
    music_intake_test_check(filesize($stage)===65536&&music_intake_state_v1($row)['master']['received_bytes']===0,'abrupt process interruption leaves bytes unacknowledged in native durable state');
    $recovered=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);clearstatcache(true,$stage);
    music_intake_test_check(filesize($stage)===0&&$recovered['session']['assets'][0]['received_chunks']===0,'recovery truncates the interrupted tail instead of guessing progress from file length');
    music_intake_test_upload($pdo,$user,$id,'master',$audio);$ready=music_intake_test_action($pdo,$user,'read',['session_id'=>$id]);
    music_intake_test_check($ready['session']['can_commit']&&$ready['session']['assets'][0]['received_bytes']===strlen($audio)&&hash_file('sha256',$stage)===hash('sha256',$audio),'explicit retry resumes exact content without duplicated bytes');

    $before=music_intake_test_snapshot($pdo);$processes['writer']=music_intake_native_spawn('commit-hold','canonical-writer',$directory);music_intake_native_wait(static fn():bool=>is_file($directory.'/canonical-pending'),'canonical rows before their atomic receipt commit');
    music_intake_test_check(music_intake_test_snapshot($pdo)===$before,'another connection sees neither partial catalog rows nor a premature completion receipt');
    music_intake_native_kill($processes['writer']);unset($processes['writer']);
    music_intake_native_wait(static fn():bool=>music_intake_test_snapshot($pdo)===$before,'native interrupted transaction rollback');
    $row=music_intake_test_row($pdo,$user,$id);$state=music_intake_state_v1($row);$copied=STONEFELLOW_ROOT.music_intake_copied_path_v1($row,'master',$state['master']);
    music_intake_test_check(is_file($stage)&&is_file($copied)&&$row['status']==='ready','process interruption preserves original staging and one deterministic unreferenced copy');
    $processes['writer']=music_intake_native_spawn('after-commit','durable-writer',$directory);music_intake_native_wait(static fn():bool=>is_file($directory.'/canonical-durable'),'canonical and intake receipts committed before the response');
    $original=music_intake_decode_v1(music_intake_test_row($pdo,$user,$id)['receipt_json']);$committed=music_intake_test_snapshot($pdo,false);
    $processes['rival']=music_intake_native_spawn('commit','commit-rival',$directory);$rival=music_intake_native_result($directory,'commit-rival',false);proc_close($processes['rival']);unset($processes['rival']);
    music_intake_test_check(!$rival['ok']&&$rival['code']===423,'competing completion cannot steal a still-live response lock');
    music_intake_native_kill($processes['writer']);unset($processes['writer']);$repeat=music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]);
    $ids=array_intersect_key($repeat['session']['receipt'],$original);
    music_intake_test_check($repeat['replayed']&&music_intake_encode_v1($ids)===music_intake_encode_v1($original)&&music_intake_test_snapshot($pdo,false)===$committed,'lost completion response recovers exact original identities without another canonical effect');
    music_intake_test_check(count($committed['artist_catalog_tracks_v181'])===count($before['artist_catalog_tracks_v181'])+1&&count($committed['music_recordings_v1'])===count($before['music_recordings_v1'])+1&&count($committed['music_assets_v1'])===count($before['music_assets_v1'])+1&&count($committed['music_catalog_requests_v1'])===count($before['music_catalog_requests_v1'])+1,'crash/retry path creates exactly one catalog, recording, audio asset and canonical request receipt');
    music_intake_test_check(!is_file($stage)&&is_file($copied)&&hash_file('sha256',$copied)===hash('sha256',$audio),'durable completion cleanup preserves the exact now-referenced final master');

    // Expired cleanup must skip an active writer's lock, even when its lease
    // expires while bytes have been written but not acknowledged.
    $expiring=music_intake_test_action($pdo,$user,'start',music_intake_test_request($audio));$expiringId=$expiring['session']['session_id'];$lease=time()+2;$pdo->prepare('UPDATE music_intake_sessions_v1 SET expires_at=? WHERE session_id=?')->execute([$lease,$expiringId]);
    $manifest['session_id']=$expiringId;music_intake_native_write($directory.'/manifest.json',$manifest);unlink($directory.'/chunk-written');
    $processes['writer']=music_intake_native_spawn('chunk-hold','expiry-writer',$directory);music_intake_native_wait(static fn():bool=>is_file($directory.'/chunk-written'),'expiring session after write');music_intake_native_wait(static fn():bool=>time()>=$lease,'absolute staging lease');
    $livePath=music_intake_directory_v1(music_intake_test_row($pdo,$user,$expiringId),false).'/master.part';$cleaned=music_intake_cleanup_v1($pdo,$user,1);
    music_intake_test_check($cleaned===0&&is_file($livePath),'bounded expiry cleanup cannot delete files held by an independent live writer');
    music_intake_native_kill($processes['writer']);unset($processes['writer']);$expired=music_intake_test_action($pdo,$user,'read',['session_id'=>$expiringId]);
    music_intake_test_check($expired['session']['status']==='expired'&&!is_file($livePath),'cleanup acquires the released lock and retains an expired tombstone after interruption');

    // Manager passes initial scope, then waits behind a separate workspace lock
    // while that connection commits membership revocation.
    $GLOBALS['musicSongTestUserId']=12;$manager=current_user();$managed=music_intake_test_action($pdo,$manager,'start',music_intake_test_request($small));$managerId=$managed['session']['session_id'];music_intake_test_upload($pdo,$manager,$managerId,'master',$small);$GLOBALS['musicSongTestUserId']=11;
    $manifest['session_id']=$managerId;$manifest['user_id']=12;music_intake_native_write($directory.'/manifest.json',$manifest);$pdo->beginTransaction();$pdo->query('SELECT id FROM artist_workspaces_v181 WHERE id=1 FOR UPDATE')->fetchColumn();
    $processes['manager']=music_intake_native_spawn('commit','manager-writer',$directory);music_intake_native_wait(static fn():bool=>is_file($directory.'/manager-writer.at-lock'),'manager at workspace lock');$connection=(int)file_get_contents($directory.'/manager-writer.connection');
    music_intake_native_wait(static function()use($pdo,$connection):bool{$q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id=? AND trx_state='LOCK WAIT'");$q->execute([$connection]);return (int)$q->fetchColumn()===1;},'real native workspace lock contention');
    $pdo->exec('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12');$expected=music_intake_test_snapshot($pdo);$pdo->commit();$denied=music_intake_native_result($directory,'manager-writer',false);proc_close($processes['manager']);unset($processes['manager']);
    music_intake_test_check(!$denied['ok']&&$denied['code']===403,'current membership revoked while waiting blocks the canonical staged save');
    music_intake_test_check(music_intake_test_snapshot($pdo)===$expected,'native authority race creates no catalog identity, asset or receipt');
    echo 'MUSIC_INTAKE_MYSQL_V1=PASS '.$suite['checks'].' portable service checks and '.($GLOBALS['musicIntakeTestChecks']-$portable).' native process/lock checks; real DDL, abrupt interruption, exact original receipts and authority'.PHP_EOL;
}finally{
    unset($GLOBALS['musicIntakeTestObserver'],$GLOBALS['musicIntakeNativeAfterCommit']);foreach($processes as $process){$status=proc_get_status($process);if($status['running'])proc_terminate($process,9);proc_close($process);}
    if($pdo->inTransaction())$pdo->rollBack();music_intake_native_reset($pdo);if($directory!==null)music_intake_test_remove($directory);music_intake_test_remove(STONEFELLOW_ROOT);
}
