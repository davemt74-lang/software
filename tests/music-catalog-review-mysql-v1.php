<?php
declare(strict_types=1);

/** Native MySQL acceptance. This destructively resets exactly vp3_music_test. */
$catalogReviewMysqlDsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if ($catalogReviewMysqlDsn==='') {echo "MUSIC_CATALOG_REVIEW_MYSQL_V1=SKIP MUSIC_TEST_MYSQL_DSN is not configured; no native database behavior was verified.\n";exit(0);}
if (getenv('MUSIC_CATALOG_REVIEW_RESET_TEST_DB')!=='1') throw new RuntimeException('Set MUSIC_CATALOG_REVIEW_RESET_TEST_DB=1 to authorize resetting the isolated vp3_music_test database.');
if (!str_starts_with($catalogReviewMysqlDsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true)) throw new RuntimeException('Native MySQL PDO is required.');
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{
    if (error_reporting()&$severity) throw new ErrorException($message,0,$severity,$file,$line);return false;
});

function music_catalog_review_native_connection(): PDO
{
    $pdo=new PDO(getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test') throw new RuntimeException('Use exactly the isolated vp3_music_test database.');
    $pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=12');return $pdo;
}

function music_catalog_review_native_reset(PDO $pdo): void
{
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test'||getenv('MUSIC_CATALOG_REVIEW_RESET_TEST_DB')!=='1') throw new RuntimeException('Isolated test reset is not authorized.');
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {foreach ($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row) {
        if (!preg_match('/\A[a-zA-Z0-9_]+\z/D',$row['TABLE_NAME'])) throw new RuntimeException('Invalid fixture table name.');
        $pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');
    }} finally {$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}

function music_catalog_review_native_host(PDO $pdo): void
{
    // Only the legacy application shell is seeded here. The production metadata
    // and reviewed-plan installers create their actual native tables below.
    $tables=[
        'users'=>'id BIGINT PRIMARY KEY,role VARCHAR(32),is_active TINYINT,enabled TINYINT,display_name VARCHAR(190)',
        'artist_workspaces_v181'=>'id BIGINT PRIMARY KEY,artist_user_id BIGINT,workspace_name VARCHAR(190)',
        'artist_team_members'=>'artist_user_id BIGINT,member_user_id BIGINT,team_role VARCHAR(32),PRIMARY KEY(artist_user_id,member_user_id)',
        'albums'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,title VARCHAR(190),release_date DATE,description TEXT,
            cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',sort_order INT DEFAULT 0,is_published TINYINT DEFAULT 0",
        'artist_catalog_albums_v181'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,source_album_id BIGINT,title VARCHAR(190),release_date DATE,
            description TEXT,cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,sort_order INT DEFAULT 0,visibility VARCHAR(32) DEFAULT 'public',
            is_published TINYINT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_photos_v181'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,image_path VARCHAR(500),title VARCHAR(190),caption TEXT,
            alt_text VARCHAR(190),visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'tracks'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,owner_user_id BIGINT,producer_user_id BIGINT,album_id BIGINT,title VARCHAR(190),
            album VARCHAR(190) DEFAULT '',duration VARCHAR(32) DEFAULT '',lyrics TEXT NOT NULL,description TEXT,credits TEXT,genre VARCHAR(120) DEFAULT '',
            mood VARCHAR(255) DEFAULT '',energy VARCHAR(20) DEFAULT '',tempo_bpm DECIMAL(8,2),keywords VARCHAR(500) DEFAULT '',audio_path VARCHAR(500) DEFAULT '',
            cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_tracks_v181'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT,source_track_id BIGINT,title VARCHAR(190),album VARCHAR(190) DEFAULT '',
            album_id BIGINT,description TEXT,genre VARCHAR(120) DEFAULT '',duration_seconds INT,track_number INT DEFAULT 0,audio_path VARCHAR(500) DEFAULT '',
            cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'track_favorites'=>'user_id BIGINT,track_id BIGINT,PRIMARY KEY(user_id,track_id),FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(track_id) REFERENCES tracks(id)',
        'track_play_sessions'=>'id BIGINT PRIMARY KEY,user_id BIGINT,track_id BIGINT,listened_seconds DECIMAL(10,2),FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(track_id) REFERENCES tracks(id)',
    ];
    foreach ($tables as $table=>$definition) $pdo->exec('CREATE TABLE `'.$table.'` ('.$definition.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("INSERT INTO users VALUES(11,'customer',1,1,'Artist One'),(12,'customer',1,0,'Manager'),(13,'customer',1,0,'Producer'),(14,'customer',1,1,'Artist Two'),(15,'admin',1,1,'Administrator')");
    $pdo->exec("INSERT INTO artist_workspaces_v181 VALUES(1,11,'First Studio'),(2,14,'Second Studio')");
    $pdo->exec("INSERT INTO artist_team_members VALUES(11,12,'manager'),(11,13,'producer')");
    $pdo->exec("INSERT INTO artist_catalog_albums_v181(id,workspace_id,title,description) VALUES(1,1,'First album',''),(2,2,'Foreign album','')");
    $pdo->exec("INSERT INTO artist_catalog_photos_v181(id,workspace_id,image_path) VALUES(1,1,'/uploads/artist-media/1/photos/cover.png'),(2,2,'/uploads/artist-media/2/photos/cover.png')");
    $pdo->exec("INSERT INTO tracks(id,workspace_id,owner_user_id,title,lyrics,description,audio_path,visibility,is_published) VALUES(42,1,11,'Legacy recording','Keep original lyrics','','/uploads/artist-music/1/legacy.wav','public',1),(84,2,14,'Foreign secret','','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $pdo->exec("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,source_track_id,title,description,audio_path,visibility,is_published) VALUES(10,1,42,'Legacy recording','','/uploads/artist-music/1/legacy.wav','public',1),(20,2,84,'Foreign secret','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $pdo->exec('INSERT INTO track_favorites VALUES(11,42)');$pdo->exec('INSERT INTO track_play_sessions VALUES(7,11,42,45)');
}

function music_catalog_review_native_wait(callable $condition,string $label,int $seconds=10): void
{
    $deadline=microtime(true)+$seconds;
    do {if ($condition()) return;usleep(20000);} while (microtime(true)<$deadline);
    throw new RuntimeException('Timed out waiting for '.$label.'.');
}

function music_catalog_review_native_write(string $file,array $value): void
{
    $temporary=$file.'.'.getmypid().'.tmp';file_put_contents($temporary,json_encode($value,JSON_THROW_ON_ERROR));rename($temporary,$file);
}

function music_catalog_review_native_worker(string $mode,string $name,string $directory): never
{
    $resultFile=$directory.'/'.$name.'.json';
    try {
        $manifest=json_decode(file_get_contents($directory.'/manifest.json'),true,32,JSON_THROW_ON_ERROR);
        $pdo=$GLOBALS['musicSongTestConnection'];$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogReviewTestStatement::class,[]]);
        $GLOBALS['musicSongTestUserId']=$mode==='membership'?12:11;$user=current_user();
        file_put_contents($directory.'/'.$name.'.connection',(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
        $GLOBALS['catalogReviewTestObserver']=static function(string $phase,string $sql)use($mode,$name,$directory):void{
            if ($phase!=='before') return;
            if ($sql==='SELECT id FROM artist_workspaces_v181 WHERE id=? FOR UPDATE') file_put_contents($directory.'/'.$name.'.at-lock','1');
            if ($mode==='hold'&&str_starts_with($sql,'UPDATE music_catalog_review_plans_v1 SET committed_at=')) {
                file_put_contents($directory.'/write-pending','1');
                music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/write-release'),'review commit release');
            }
        };
        $result=music_catalog_review_commit_v1($pdo,$user,1,$manifest['preview_id'],$manifest['plan_hash']);
        music_catalog_review_native_write($resultFile,['ok'=>true,'result'=>$result]);exit(0);
    } catch (Throwable $error) {
        music_catalog_review_native_write($resultFile,['ok'=>false,'error'=>$error->getMessage(),'code'=>$error->getCode()]);exit($mode==='membership'&&$error->getCode()===403?0:1);
    }
}

function music_catalog_review_native_spawn(string $mode,string $name,string $directory): mixed
{
    $process=proc_open([PHP_BINARY,__FILE__,'worker',$mode,$name,$directory],
        [0=>['file','/dev/null','r'],1=>['file',$directory.'/'.$name.'.log','w'],2=>['file',$directory.'/'.$name.'.err','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start an independent native worker.');return $process;
}

function music_catalog_review_native_result(string $directory,string $name,bool $success=true): array
{
    music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.json'),$name.' result');
    $result=json_decode(file_get_contents($directory.'/'.$name.'.json'),true,32,JSON_THROW_ON_ERROR);
    if ($success&&!$result['ok']) throw new RuntimeException($name.' failed: '.$result['error']);return $result;
}

function music_catalog_review_native_contended(PDO $pdo,string $directory,string $name): void
{
    music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.at-lock'),$name.' reaching the canonical workspace lock');
    $connection=(int)file_get_contents($directory.'/'.$name.'.connection');
    music_catalog_review_native_wait(static function()use($pdo,$connection):bool{
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id=? AND trx_state='LOCK WAIT'");$q->execute([$connection]);return (int)$q->fetchColumn()===1;
    },$name.' native lock contention');
}

// Each subprocess opens its own native PDO connection. Never fork a live socket.
$pdo=music_catalog_review_native_connection();$GLOBALS['musicSongTestConnection']=$pdo;
define('MUSIC_CATALOG_REVIEW_TEST_LIBRARY_ONLY',true);
if (($argv[1]??'')==='worker') {
    if (!in_array($argv[2]??'',['hold','retry','membership'],true)||!preg_match('/\A[a-z-]+\z/D',$argv[3]??'')||!is_dir($argv[4]??'')) throw new RuntimeException('Invalid native review worker.');
    $manifest=json_decode(file_get_contents($argv[4].'/manifest.json'),true,32,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$manifest['root']);
    require __DIR__.'/music-catalog-review-v1.php';music_catalog_review_native_worker($argv[2],$argv[3],$argv[4]);
}
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-catalog-review-mysql-'.bin2hex(random_bytes(6)));
require __DIR__.'/music-catalog-review-v1.php';
$processes=[];$directory=null;
try {
    music_catalog_review_native_reset($pdo);music_catalog_review_native_host($pdo);
    $suite=music_catalog_review_test_run();$seed=$suite['seed'];$user=current_user();$beforeRaceChecks=$GLOBALS['catalogReviewTestChecks'];
    $metadata=music_song_metadata_v1_get($pdo,1,$seed['replacement_catalog_id'],$user)['metadata'];
    $metadata['work_id']='';$metadata['work_revision']=0;$metadata['work_title']='Concurrent reviewed composition';
    $first=music_catalog_review_test_song($pdo,$user,'Native concurrent review - one',$metadata);
    $metadata=music_song_metadata_v1_get($pdo,1,$first,$user)['metadata'];$source=$metadata['writers'][0];
    $ids=[$first,music_catalog_review_test_song($pdo,$user,'Native concurrent review - two',$metadata),music_catalog_review_test_song($pdo,$user,'Native concurrent review - three',$metadata)];
    $review=music_catalog_review_preview_v1($pdo,$user,1,music_catalog_review_test_request($ids,'writers',$source,['kind'=>'new','name'=>'Native once-only composer','ipi'=>'00777777777','pro'=>'SOCAN']));
    $before=music_catalog_review_test_snapshot($pdo);$directory=sys_get_temp_dir().'/music-catalog-review-native-'.bin2hex(random_bytes(8));mkdir($directory,0700);
    $manifest=['preview_id'=>$review['plan']['id'],'plan_hash'=>$review['plan']['plan_hash'],'root'=>STONEFELLOW_ROOT];music_catalog_review_native_write($directory.'/manifest.json',$manifest);
    $processes[]=music_catalog_review_native_spawn('hold','writer',$directory);
    music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/write-pending'),'first writer after canonical updates, before acknowledgement');
    $processes[]=music_catalog_review_native_spawn('retry','retry',$directory);music_catalog_review_native_contended($pdo,$directory,'retry');
    music_catalog_review_test_check(!is_file($directory.'/retry.json'),'second native commit really waits for the first transaction');
    file_put_contents($directory.'/write-release','1');$firstResult=music_catalog_review_native_result($directory,'writer');$retryResult=music_catalog_review_native_result($directory,'retry');
    $a=$firstResult['result'];$b=$retryResult['result'];$after=music_catalog_review_test_snapshot($pdo);
    music_catalog_review_test_check(!$a['replayed']&&$b['replayed']&&music_catalog_review_encode_v1($a['receipt'])===music_catalog_review_encode_v1($b['receipt']),'two independent commit connections receive the same immutable receipt');
    music_catalog_review_test_check(count($after['music_parties_v1'])===count($before['music_parties_v1'])+1&&count($after['music_work_revisions_v1'])===count($before['music_work_revisions_v1'])+1&&count($after['music_metadata_revisions_v1'])===count($before['music_metadata_revisions_v1'])+3,'competing commits create exactly one party, one work revision and one snapshot per recording');
    music_catalog_review_test_check($before['artist_catalog_tracks_v181']===$after['artist_catalog_tracks_v181']&&$before['tracks']===$after['tracks']&&$before['music_assets_v1']===$after['music_assets_v1'],'concurrent reviewed changes preserve publication, catalog, Player and asset data');
    foreach ($processes as $process) if (proc_close($process)!==0) throw new RuntimeException('A native commit worker failed.');$processes=[];

    // A manager passes the initial check, waits for a genuinely different
    // connection, and loses membership before acquiring the workspace lock.
    $GLOBALS['musicSongTestUserId']=12;$manager=current_user();
    $managerReview=music_catalog_review_preview_v1($pdo,$manager,1,music_catalog_review_test_request([$seed['replacement_catalog_id']],'performers',$seed['performer_target'],$seed['performer_source']));
    $GLOBALS['musicSongTestUserId']=11;$manifest=['preview_id'=>$managerReview['plan']['id'],'plan_hash'=>$managerReview['plan']['plan_hash'],'root'=>STONEFELLOW_ROOT];
    music_catalog_review_native_write($directory.'/manifest.json',$manifest);
    $pdo->beginTransaction();$pdo->query('SELECT id FROM artist_workspaces_v181 WHERE id=1 FOR UPDATE')->fetchColumn();
    $processes[]=music_catalog_review_native_spawn('membership','manager',$directory);music_catalog_review_native_contended($pdo,$directory,'manager');
    music_catalog_review_test_check(!is_file($directory.'/manager.json'),'manager commit waits after its initial current-authority read');
    $pdo->exec('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12');$expected=music_catalog_review_test_snapshot($pdo);$pdo->commit();
    $denied=music_catalog_review_native_result($directory,'manager',false);
    music_catalog_review_test_check(!$denied['ok']&&$denied['code']===403,'membership revoked by a competing committed transaction blocks the reviewed mutation');
    music_catalog_review_test_check(music_catalog_review_test_snapshot($pdo)===$expected,'native authority race changes no metadata, party or pending receipt');
    foreach ($processes as $process) if (proc_close($process)!==0) throw new RuntimeException('A native authority worker failed.');$processes=[];
    echo 'MUSIC_CATALOG_REVIEW_MYSQL_V1=PASS '.$suite['checks'].' portable service checks and '.($GLOBALS['catalogReviewTestChecks']-$beforeRaceChecks).' native concurrency checks; production DDL, native prepares, rollback, independent commit retry and membership races'.PHP_EOL;
} finally {
    foreach ($processes as $process) {$status=proc_get_status($process);if ($status['running']) proc_terminate($process);proc_close($process);}
    unset($GLOBALS['catalogReviewTestObserver']);if ($pdo->inTransaction()) $pdo->rollBack();music_catalog_review_native_reset($pdo);
    if ($directory!==null) {foreach (glob($directory.'/*')?:[] as $file) unlink($file);rmdir($directory);}
    $file=STONEFELLOW_ROOT.'/uploads/artist-music/1/legacy.wav';if (is_file($file)) unlink($file);
    foreach ([dirname($file),dirname($file,2),dirname($file,3),STONEFELLOW_ROOT] as $folder) @rmdir($folder);
}
