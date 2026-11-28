<?php
declare(strict_types=1);

/** Actual native MySQL: portable acceptance plus forced independent writers. */
$catalogReviewMysqlDsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($catalogReviewMysqlDsn==='')throw new RuntimeException('MUSIC_TEST_MYSQL_DSN is required; no native MySQL evidence was produced.');
if(!str_starts_with($catalogReviewMysqlDsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native PDO MySQL is required.');
define('MUSIC_CATALOG_REVIEW_TEST_LIBRARY_ONLY',true);

class MusicCatalogReviewMysqlStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        $observer=$GLOBALS['catalogReviewTestObserver']??null;
        if($observer)$observer('before',$this->queryString,$params??[]);
        $ok=parent::execute($params);
        if($observer)$observer('after',$this->queryString,$params??[]);
        return $ok;
    }
}
function music_catalog_review_native_connection(): PDO
{
    $pdo=new PDO(getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    if(!preg_match('/^vp3_music_test[a-zA-Z0-9_]*$/D',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()))throw new RuntimeException('Use an isolated vp3_music_test database.');
    $pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=12');
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogReviewMysqlStatement::class]);return $pdo;
}
function music_catalog_review_native_reset(PDO $pdo): void
{
    if(!preg_match('/^vp3_music_test[a-zA-Z0-9_]*$/D',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()))throw new RuntimeException('Isolated test database required.');
    if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row){
        if(!preg_match('/^[a-zA-Z0-9_]+$/D',$row['TABLE_NAME']))throw new RuntimeException('Unexpected fixture table.');
        $pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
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


function music_catalog_review_native_check(bool $value,string $label): void
{if(!$value)throw new RuntimeException($label);$GLOBALS['catalogNativeChecks']=($GLOBALS['catalogNativeChecks']??0)+1;}
function music_catalog_review_native_snapshot(PDO $pdo): array
{
    $out=[];foreach($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN) as $table){
        if(!preg_match('/^[a-zA-Z0-9_]+$/D',$table))throw new RuntimeException('Unexpected table name.');
        $rows=$pdo->query('SELECT * FROM `'.$table.'`')->fetchAll();
        usort($rows,static fn($a,$b)=>strcmp(json_encode($a,JSON_THROW_ON_ERROR),json_encode($b,JSON_THROW_ON_ERROR)));$out[$table]=$rows;
    }return $out;
}
function music_catalog_review_native_wait(callable $condition,string $label): void
{
    $deadline=microtime(true)+12;do{if($condition())return;usleep(20000);}while(microtime(true)<$deadline);
    throw new RuntimeException('Timed out waiting for '.$label.'.');
}
function music_catalog_review_native_write(string $file,array $value): void
{
    $temporary=$file.'.'.getmypid().'.tmp';file_put_contents($temporary,json_encode($value,JSON_THROW_ON_ERROR));rename($temporary,$file);
}
function music_catalog_review_native_worker(string $mode,string $name,string $directory): never
{
    try{
        $manifest=json_decode(file_get_contents($directory.'/manifest.json'),true,64,JSON_THROW_ON_ERROR);
        $pdo=$GLOBALS['musicCatalogReviewTestPdo'];$GLOBALS['musicSongTestUserId']=$manifest['actor'];$user=current_user();
        // A fresh process has not run the parent acceptance suite's account
        // adapter. Keep that explicit; workspace/manager checks remain real.
        $GLOBALS['musicSongTestPermissionResolver']=static fn(string $permission,?array $current):bool=>$current!==null&&in_array($permission,['account.access','chat.access'],true);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogReviewMysqlStatement::class]);
        $connection=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();file_put_contents($directory.'/'.$name.'.connection',(string)$connection);
        $GLOBALS['catalogReviewTestObserver']=static function(string $phase,string $sql,array $args)use($mode,$name,$directory):void{
            if($phase!=='before')return;
            if($sql==='SELECT id FROM artist_workspaces_v181 WHERE id=? FOR UPDATE')file_put_contents($directory.'/'.$name.'.at-lock','1');
            if($mode==='hold'&&str_starts_with($sql,'UPDATE music_catalog_review_previews_v1 SET applied_request_key=')){
                file_put_contents($directory.'/write-pending','1');
                music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/write-release'),'held canonical apply release');
            }
        };
        $result=vp3_music_catalog_review_apply_v1($pdo,$user,1,$manifest['request_id'],$manifest['preview_id'],$manifest['preview_hash'],$manifest['selected_recording_ids']);
        music_catalog_review_native_write($directory.'/'.$name.'.json',['ok'=>true,'connection_id'=>$connection,'result'=>$result]);exit(0);
    }catch(Throwable $error){
        music_catalog_review_native_write($directory.'/'.$name.'.json',['ok'=>false,'error'=>$error->getMessage(),'code'=>(int)$error->getCode()]);exit(0);
    }
}
function music_catalog_review_native_spawn(string $mode,string $name,string $directory): mixed
{
    $process=proc_open([getenv('VP3_PHP_BINARY')?:PHP_BINARY,__FILE__,'worker',$mode,$name,$directory],
        [0=>['file','/dev/null','r'],1=>['file',$directory.'/'.$name.'.stdout','w'],2=>['file',$directory.'/'.$name.'.stderr','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Could not start an independent MySQL worker.');return $process;
}
function music_catalog_review_native_result(string $directory,string $name,bool $success=true): array
{
    music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.json'),$name.' result');
    $value=json_decode(file_get_contents($directory.'/'.$name.'.json'),true,64,JSON_THROW_ON_ERROR);
    music_catalog_review_native_check(($value['ok']??false)===$success,$name.' returned the expected outcome: '.json_encode($value));return $value;
}
function music_catalog_review_native_contended(PDO $pdo,string $directory,string $name): void
{
    music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.at-lock'),$name.' entering the actual workspace row lock');
    $connection=(int)file_get_contents($directory.'/'.$name.'.connection');
    // The parent deliberately holds a catalog transaction in the linkage/edit
    // cases. Observe engine lock state on a fresh, independent connection.
    $observer=music_catalog_review_native_connection();
    music_catalog_review_native_wait(static function()use($observer,$connection,$directory,$name):bool{
        if(is_file($directory.'/'.$name.'.json'))throw new RuntimeException($name.' finished before observed InnoDB contention: '.file_get_contents($directory.'/'.$name.'.json'));
        $q=$observer->prepare("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id=? AND trx_state='LOCK WAIT'");$q->execute([$connection]);$waiting=(int)$q->fetchColumn()===1;
        if(!$waiting){
            // MariaDB can retain a prior INNODB_TRX cache while a transaction
            // stays open. The engine status is an independent live lock source;
            // require this exact worker's transaction, not elapsed time or a
            // merely unfinished process, to contain an actual LOCK WAIT.
            $status=$observer->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_ASSOC);
            foreach(preg_split('/(?=---TRANSACTION )/',(string)($status['Status']??''))?:[] as $transaction){
                if(str_contains($transaction,'LOCK WAIT')&&preg_match('/(?:MySQL|MariaDB) thread id\s+'.$connection.',/',$transaction)){
                    echo 'NATIVE_LOCK_PROOF '.$name.' actual InnoDB engine LOCK WAIT on connection '.$connection.PHP_EOL;return true;
                }
            }
        }
        return $waiting;
    },$name.' actual InnoDB lock contention');
}
function music_catalog_review_native_manifest(string $directory,array $preview,int $actor=11,?string $request=null): array
{
    $value=['root'=>STONEFELLOW_ROOT,'actor'=>$actor,'request_id'=>$request??music_song_metadata_v1_uuid(),
        'preview_id'=>$preview['id'],'preview_hash'=>$preview['hash'],'selected_recording_ids'=>$preview['selected_recording_ids']];
    music_catalog_review_native_write($directory.'/manifest.json',$value);return $value;
}
function music_catalog_review_native_preview(PDO $pdo,array $seed,array $ids,?array $replacement=null): array
{
    $first=$pdo->prepare('SELECT catalog_track_id FROM music_recordings_v1 WHERE recording_id=?');$first->execute([$ids[0]]);
    $metadata=music_song_metadata_v1_get($pdo,1,(int)$first->fetchColumn(),current_user());
    return vp3_music_catalog_review_preview_v1($pdo,current_user(),1,['recording_ids'=>$ids],[
        'operation'=>'replace_party','from_party_id'=>$metadata['metadata']['writers'][0]['party_id'],'fields'=>['writers'],
        'replacement'=>$replacement??['kind'=>'new','name'=>'Native reviewed composer '.bin2hex(random_bytes(4)),'ipi'=>'','pro'=>''],
    ])['preview'];
}

$pdo=music_catalog_review_native_connection();$GLOBALS['musicCatalogReviewTestPdo']=$GLOBALS['musicSongTestConnection']=$pdo;
if(($argv[1]??'')==='worker'){
    if(!in_array($argv[2]??'',['hold','retry','blocked'],true)||!preg_match('/^[a-z-]+$/D',$argv[3]??'')||!is_dir($argv[4]??''))throw new RuntimeException('Invalid native worker.');
    $manifest=json_decode(file_get_contents($argv[4].'/manifest.json'),true,64,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$manifest['root']);
    require __DIR__.'/music-catalog-review-v1.php';music_catalog_review_native_worker($argv[2],$argv[3],$argv[4]);
}
if((int)$pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('Use an empty disposable MySQL database.');
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-catalog-review-mysql-'.bin2hex(random_bytes(8)));
require __DIR__.'/music-catalog-review-v1.php';
$processes=[];$directory=null;
try{
    music_catalog_review_native_host($pdo);$suite=music_catalog_review_test_suite_v1($pdo);
    echo 'MUSIC_CATALOG_REVIEW_MYSQL_PORTABLE=PASS '.$suite['checks'].' checks on actual native MySQL PDO'.PHP_EOL;
    music_catalog_review_native_check($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'&&!$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),'Portable acceptance actually used native MySQL and native prepares.');
    music_catalog_review_native_reset($pdo);music_catalog_review_native_host($pdo);
    $GLOBALS['musicSongTestUserId']=11;$pdo->exec('UPDATE users SET enabled=1 WHERE id=12');
    music_song_metadata_v1_install($pdo);
    // Exercise a real pre-review native receipt table, including its legacy
    // NOT NULL catalog identity and composite key, before enabling typed batches.
    $pdo->exec('DROP TABLE music_catalog_requests_v1');
    $pdo->exec("CREATE TABLE music_catalog_requests_v1 (workspace_id BIGINT NOT NULL,user_id BIGINT NOT NULL,request_key VARCHAR(64) NOT NULL,payload_hash CHAR(64) NOT NULL,catalog_track_id BIGINT NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(workspace_id,user_id,request_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->prepare('INSERT INTO music_catalog_requests_v1 VALUES(?,?,?,?,?,?)')->execute([1,11,'retained-ordinary-save',str_repeat('a',64),10,'2026-01-01 01:02:03']);
    vp3_music_catalog_review_schema_v1($pdo);vp3_music_catalog_review_schema_v1($pdo);
    $legacy=$pdo->query("SELECT * FROM music_catalog_requests_v1 WHERE request_key='retained-ordinary-save'")->fetch();
    music_catalog_review_native_check((int)$legacy['catalog_track_id']===10&&$legacy['created_at']==='2026-01-01 01:02:03'&&$legacy['request_kind']==='catalog'&&$legacy['result_json']===null,'Native additive receipt migration preserves the exact original catalog identity, timestamp and kind.');
    $duplicate=false;try{$pdo->prepare('INSERT INTO music_catalog_requests_v1(workspace_id,user_id,request_key,payload_hash,catalog_track_id) VALUES(1,11,?,?,10)')->execute(['retained-ordinary-save',str_repeat('a',64)]);}catch(PDOException $error){$duplicate=$error->getCode()==='23000';}
    music_catalog_review_native_check($duplicate,'Native receipt migration retains the original composite uniqueness constraint.');
    $pdo->beginTransaction();music_catalog_receipt_write_v1($pdo,1,11,'native-typed-migration',str_repeat('b',64),'credit_review',null,['receipt'=>'migration evidence']);$pdo->commit();
    music_catalog_review_native_check($pdo->query("SELECT catalog_track_id FROM music_catalog_requests_v1 WHERE request_key='native-typed-migration'")->fetchColumn()===null,'Native typed receipts store SQL NULL without inventing a catalog identity.');
    $seed=music_catalog_review_fixture_v1($pdo);$ids=$seed['shared_recording_ids'];
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogReviewMysqlStatement::class]);
    $directory=sys_get_temp_dir().'/music-catalog-review-native-'.bin2hex(random_bytes(8));mkdir($directory,0700);
    $preview=music_catalog_review_native_preview($pdo,$seed,$ids);$manifest=music_catalog_review_native_manifest($directory,$preview);
    $before=music_catalog_review_native_snapshot($pdo);
    $processes[]=music_catalog_review_native_spawn('hold','writer',$directory);
    music_catalog_review_native_wait(static fn():bool=>is_file($directory.'/write-pending'),'first writer after revisions and before commit');
    $processes[]=music_catalog_review_native_spawn('retry','retry',$directory);music_catalog_review_native_contended($pdo,$directory,'retry');
    music_catalog_review_native_check(!is_file($directory.'/retry.json'),'A second native writer genuinely waits on the first transaction.');
    file_put_contents($directory.'/write-release','1');$a=music_catalog_review_native_result($directory,'writer');$b=music_catalog_review_native_result($directory,'retry');
    music_catalog_review_native_check($a['connection_id']!==$b['connection_id'],'Concurrent attempts use distinct native connections.');
    music_catalog_review_native_check(!$a['result']['replayed']&&$b['result']['replayed']&&$a['result']['receipt']===$b['result']['receipt'],'Concurrent identical apply returns one exact immutable completion.');
    $after=music_catalog_review_native_snapshot($pdo);
    music_catalog_review_native_check(count($after['music_parties_v1'])===count($before['music_parties_v1'])+1&&count($after['music_work_revisions_v1'])===count($before['music_work_revisions_v1'])+1&&count($after['music_metadata_revisions_v1'])===count($before['music_metadata_revisions_v1'])+3,'Competing commits create one party, one work revision and one revision per recording.');
    foreach(['tracks','artist_catalog_tracks_v181','music_assets_v1'] as $table)music_catalog_review_native_check($after[$table]===$before[$table],'Canonical apply preserves '.$table.'.');
    foreach($processes as $process)if(proc_close($process)!==0)throw new RuntimeException('Native worker failed.');$processes=[];

    $GLOBALS['musicSongTestUserId']=12;$manager=current_user();
    $managerPreview=music_catalog_review_native_preview($pdo,$seed,$ids);$GLOBALS['musicSongTestUserId']=11;
    music_catalog_review_native_manifest($directory,$managerPreview,12);
    $pdo->beginTransaction();$pdo->query('SELECT id FROM artist_workspaces_v181 WHERE id=1 FOR UPDATE')->fetchColumn();
    $processes[]=music_catalog_review_native_spawn('blocked','manager',$directory);music_catalog_review_native_contended($pdo,$directory,'manager');
    $pdo->exec('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12');$pdo->commit();$expected=music_catalog_review_native_snapshot($pdo);
    $denied=music_catalog_review_native_result($directory,'manager',false);music_catalog_review_native_check($denied['code']===403,'A manager revoked before lock acquisition cannot apply a prior preview.');
    music_catalog_review_native_check(music_catalog_review_native_snapshot($pdo)===$expected,'Revoked manager race writes no metadata or receipt.');
    foreach($processes as $process)if(proc_close($process)!==0)throw new RuntimeException('Native manager worker failed.');$processes=[];

    foreach(['linkage','edit'] as $race){
        $q=$pdo->prepare('SELECT recording_id FROM music_recordings_v1 WHERE workspace_id=1 AND work_id=? ORDER BY recording_id');$q->execute([$seed['work_id']]);$all=$q->fetchAll(PDO::FETCH_COLUMN);
        $preview=music_catalog_review_native_preview($pdo,$seed,$all);music_catalog_review_native_manifest($directory,$preview);
        $pdo->beginTransaction();$pdo->query('SELECT id FROM artist_workspaces_v181 WHERE id=1 FOR UPDATE')->fetchColumn();
        $processes[]=music_catalog_review_native_spawn('blocked',$race,$directory);music_catalog_review_native_contended($pdo,$directory,$race);
        $record=music_song_metadata_v1_get($pdo,1,$seed['shared_catalog_ids'][0],current_user());
        if($race==='linkage')music_catalog_write($pdo,1,current_user(),'track','save',['title'=>'Native concurrent linked sibling','visibility'=>'members','is_published'=>0,'metadata_revision'=>0,'music_metadata'=>$record['metadata'],'request_key'=>music_song_metadata_v1_uuid()]);
        else{
            $catalog=artist_music_v185_track($pdo,1,$seed['shared_catalog_ids'][0]);
            music_catalog_write($pdo,1,current_user(),'track','save',['id'=>$catalog['id'],'title'=>'Native concurrent canonical edit','visibility'=>$catalog['visibility'],'is_published'=>$catalog['is_published'],'revision'=>music_catalog_revision($catalog),'metadata_revision'=>$record['revision']]);
        }
        $pdo->commit();$expected=music_catalog_review_native_snapshot($pdo);
        $conflict=music_catalog_review_native_result($directory,$race,false);music_catalog_review_native_check($conflict['code']===409,$race.' committed while Apply waited causes a whole-preview conflict.');
        music_catalog_review_native_check(music_catalog_review_native_snapshot($pdo)===$expected,$race.' conflict makes no partial batch mutation.');
        foreach($processes as $process)if(proc_close($process)!==0)throw new RuntimeException('Native conflict worker failed.');$processes=[];
    }

    $q=$pdo->prepare('SELECT recording_id FROM music_recordings_v1 WHERE workspace_id=1 AND work_id=? ORDER BY recording_id');$q->execute([$seed['work_id']]);$all=$q->fetchAll(PDO::FETCH_COLUMN);
    $preview=music_catalog_review_native_preview($pdo,$seed,$all);$key=music_song_metadata_v1_uuid();$before=music_catalog_review_native_snapshot($pdo);
    $pdo->exec("CREATE TRIGGER fixture_catalog_native_late BEFORE INSERT ON music_metadata_revisions_v1 FOR EACH ROW BEGIN IF NEW.recording_id='".end($all)."' THEN SET @catalog_fixture_prior_revisions=(SELECT COUNT(*) FROM music_metadata_revisions_v1); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Controlled last recording revision interruption'; END IF; END");
    $failed=false;try{vp3_music_catalog_review_apply_v1($pdo,current_user(),1,$key,$preview['id'],$preview['hash'],$preview['selected_recording_ids']);}catch(Throwable){$failed=true;}
    music_catalog_review_native_check($failed,'Real native trigger interrupts the last recording revision.');
    music_catalog_review_native_check((int)$pdo->query('SELECT @catalog_fixture_prior_revisions')->fetchColumn()>count($before['music_metadata_revisions_v1']),'The native failure occurs after earlier revisions were actually written.');
    $pdo->exec('DROP TRIGGER fixture_catalog_native_late');
    music_catalog_review_native_check(music_catalog_review_native_snapshot($pdo)===$before,'Native failure rolls back the new party, shared work, every recording and typed receipt.');
    $recovered=vp3_music_catalog_review_apply_v1($pdo,current_user(),1,$key,$preview['id'],$preview['hash'],$preview['selected_recording_ids']);
    $once=music_catalog_review_native_snapshot($pdo);$retry=vp3_music_catalog_review_apply_v1($pdo,current_user(),1,$key,$preview['id'],$preview['hash'],$preview['selected_recording_ids']);
    music_catalog_review_native_check(!$recovered['replayed']&&$retry['replayed']&&$retry['receipt']===$recovered['receipt'],'An interrupted native apply can retry once, followed by exact receipt replay.');
    music_catalog_review_native_check(music_catalog_review_native_snapshot($pdo)===$once,'Recovered exact replay creates no extra native revisions.');
    echo 'MUSIC_CATALOG_REVIEW_MYSQL_V1=PASS '.$suite['checks'].' portable service checks; '.$GLOBALS['catalogNativeChecks'].' native driver/independent lock/authority/linkage/edit/rollback checks; zero skips'.PHP_EOL;
}finally{
    foreach($processes as $process){$status=proc_get_status($process);if($status['running'])proc_terminate($process);proc_close($process);}
    unset($GLOBALS['catalogReviewTestObserver']);if($pdo->inTransaction())$pdo->rollBack();music_catalog_review_native_reset($pdo);
    if($directory!==null){foreach(glob($directory.'/*')?:[] as $file)unlink($file);rmdir($directory);}
}
