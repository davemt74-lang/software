<?php
declare(strict_types=1);

/** Real v79 HTTP controller against native MySQL, including concurrent requests. */
$stemNativeDsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($stemNativeDsn===''){echo "MUSIC_STEM_RECOVERY_MYSQL_V1=SKIP MUSIC_TEST_MYSQL_DSN is not configured; no native controller behavior was verified.\n";exit(0);}
if(getenv('MUSIC_STEM_RECOVERY_RESET_TEST_DB')!=='1')throw new RuntimeException('Set MUSIC_STEM_RECOVERY_RESET_TEST_DB=1 to reset exactly vp3_music_test.');
if(!str_starts_with($stemNativeDsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native MySQL PDO is required.');
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});
$pdo=new PDO($stemNativeDsn,getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
]);
if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('Use exactly the isolated vp3_music_test database.');
$pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=15');$GLOBALS['musicSongTestConnection']=$pdo;
define('MUSIC_INTAKE_TEST_LIBRARY_ONLY',true);define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-stem-native-'.bin2hex(random_bytes(8)));
require __DIR__.'/music-intake-v1.php';require_once dirname(__DIR__).'/includes/music-stem-recovery-v1.php';
$GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>'']];$GLOBALS['musicSongTestUserId']=11;

function stem_native_check(bool $ok,string $label): void
{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['stemNativeChecks']=($GLOBALS['stemNativeChecks']??0)+1;echo 'PASS '.$label.PHP_EOL;}

function stem_native_wait(callable $predicate,string $label,int $seconds=12): void
{
    $deadline=microtime(true)+$seconds;do{if($predicate())return;usleep(20000);}while(microtime(true)<$deadline);throw new RuntimeException('Timed out waiting for '.$label.'.');
}

function stem_native_reset(PDO $pdo): void
{
    if(getenv('MUSIC_STEM_RECOVERY_RESET_TEST_DB')!=='1'||$pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('Isolated reset is not authorized.');
    if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row){if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$row['TABLE_NAME']))throw new RuntimeException('Invalid test table.');$pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');}}
    finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}

function stem_native_host(PDO $pdo): void
{
    $tables=[
        'users'=>'id INT UNSIGNED PRIMARY KEY,role VARCHAR(32),is_active TINYINT,enabled TINYINT,display_name VARCHAR(190)',
        'artist_workspaces_v181'=>'id BIGINT UNSIGNED PRIMARY KEY,artist_user_id INT UNSIGNED,workspace_name VARCHAR(190)',
        'artist_team_members'=>'artist_user_id INT UNSIGNED,member_user_id INT UNSIGNED,team_role VARCHAR(32),PRIMARY KEY(artist_user_id,member_user_id)',
        'albums'=>"id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT UNSIGNED,title VARCHAR(190),release_date DATE,description TEXT,cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',sort_order INT DEFAULT 0,is_published TINYINT DEFAULT 0",
        'artist_catalog_albums_v181'=>"id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT UNSIGNED,source_album_id BIGINT UNSIGNED,title VARCHAR(190),release_date DATE,description TEXT,cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT UNSIGNED,sort_order INT DEFAULT 0,visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_photos_v181'=>"id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT UNSIGNED,image_path VARCHAR(500),title VARCHAR(190),caption TEXT,alt_text VARCHAR(190),visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'tracks'=>"id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT UNSIGNED,owner_user_id INT UNSIGNED,producer_user_id INT UNSIGNED,album_id BIGINT UNSIGNED,title VARCHAR(190),album VARCHAR(190) DEFAULT '',duration VARCHAR(32) DEFAULT '',lyrics TEXT NOT NULL,description TEXT,credits TEXT,genre VARCHAR(120) DEFAULT '',mood VARCHAR(255) DEFAULT '',energy VARCHAR(20) DEFAULT '',tempo_bpm DECIMAL(8,2),keywords VARCHAR(500) DEFAULT '',audio_path VARCHAR(500) DEFAULT '',cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_tracks_v181'=>"id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT UNSIGNED,source_track_id BIGINT UNSIGNED,title VARCHAR(190),album VARCHAR(190) DEFAULT '',album_id BIGINT UNSIGNED,description TEXT,genre VARCHAR(120) DEFAULT '',duration_seconds INT,track_number INT DEFAULT 0,audio_path VARCHAR(500) DEFAULT '',cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT UNSIGNED,visibility VARCHAR(32) DEFAULT 'public',is_published TINYINT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'track_projects'=>"id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT UNSIGNED,track_id BIGINT UNSIGNED UNIQUE,project_name VARCHAR(190),source_zip_name VARCHAR(255),rpp_file_name VARCHAR(255),rpp_file_path VARCHAR(500) DEFAULT '',tempo_bpm DECIMAL(10,4),time_signature VARCHAR(32),project_sample_rate INT,media_sample_rate INT,project_start_seconds DECIMAL(16,4),master_plugin_chain_json LONGTEXT,imported_by_user_id INT UNSIGNED,imported_at DATETIME,FOREIGN KEY(track_id) REFERENCES tracks(id)",
        'track_stems'=>"id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,workspace_id BIGINT UNSIGNED,track_id BIGINT UNSIGNED,project_id BIGINT UNSIGNED,stem_name VARCHAR(190),stem_role VARCHAR(80),file_name VARCHAR(255),file_path VARCHAR(500) DEFAULT '',source_track_name VARCHAR(190),channels INT,sample_rate INT,bit_depth INT,rpp_track_guid VARCHAR(80),rpp_volume DECIMAL(12,6),rpp_pan DECIMAL(12,6),rpp_fx_summary TEXT,plugin_chain_json LONGTEXT,duration_seconds DECIMAL(16,4),start_offset_seconds DECIMAL(16,4),sort_order INT DEFAULT 0,instrument VARCHAR(190),is_active TINYINT DEFAULT 1,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(track_id) REFERENCES tracks(id),FOREIGN KEY(project_id) REFERENCES track_projects(id)",
        'track_favorites'=>'user_id INT UNSIGNED,track_id BIGINT UNSIGNED,PRIMARY KEY(user_id,track_id),FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(track_id) REFERENCES tracks(id)',
        'track_play_sessions'=>'id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED,track_id BIGINT UNSIGNED,listened_seconds DECIMAL(10,2),FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(track_id) REFERENCES tracks(id)',
    ];
    foreach($tables as $name=>$definition)$pdo->exec('CREATE TABLE `'.$name.'` ('.$definition.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("INSERT INTO users VALUES(11,'customer',1,1,'Owner'),(12,'customer',1,0,'Manager'),(13,'customer',1,0,'Producer'),(14,'customer',1,1,'Foreign owner')");
    $pdo->exec("INSERT INTO artist_workspaces_v181 VALUES(1,11,'First Studio'),(2,14,'Foreign Studio')");$pdo->exec("INSERT INTO artist_team_members VALUES(11,12,'manager'),(11,13,'producer')");
    $pdo->exec("INSERT INTO artist_catalog_albums_v181(id,workspace_id,title,description) VALUES(1,1,'First album',''),(2,2,'Foreign album','')");
    $pdo->exec("INSERT INTO tracks(id,workspace_id,owner_user_id,producer_user_id,title,lyrics,description,audio_path,visibility,is_published) VALUES(42,1,11,13,'Original recording','PRIVATE ORIGINAL LYRICS','Original description','/uploads/artist-music/1/legacy.wav','members',0),(84,2,14,NULL,'Foreign song','','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $pdo->exec("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,source_track_id,title,description,audio_path,visibility,is_published) VALUES(10,1,42,'Original recording','Original description','/uploads/artist-music/1/legacy.wav','members',0),(20,2,84,'Foreign song','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $pdo->exec('INSERT INTO track_favorites VALUES(11,42)');$pdo->exec('INSERT INTO track_play_sessions VALUES(7,11,42,45)');
    music_song_metadata_v1_install($pdo);music_stem_recovery_schema_v1($pdo);
}

function stem_native_fixture_files(): void
{
    $source=dirname(__DIR__);$files=['api/stem-direct-v79.php','includes/functions.php','includes/music-catalog.php','includes/artist-music-v185.php','includes/artist-media-v182.php',
        'includes/music-workspace-resources-v330.php','includes/music-song-metadata-v1.php','tests/music-song-metadata-v1.php','includes/music-intake-v1.php',
        'includes/music-stem-recovery-v1.php','includes/music-import-upload-limits-v1.php','includes/music-project-import.php','includes/stems.php',
        'includes/stem-import-media.php','includes/stem-mp3-metadata-v1.php','stem-media-v34.php'];
    foreach($files as $file){$target=STONEFELLOW_ROOT.'/'.$file;if(!is_dir(dirname($target)))mkdir(dirname($target),0700,true);copy($source.'/'.$file,$target);}
    mkdir(STONEFELLOW_ROOT.'/observations',0700,true);mkdir(STONEFELLOW_ROOT.'/private',0700,true);mkdir(STONEFELLOW_ROOT.'/sessions',0700,true);
    file_put_contents(STONEFELLOW_ROOT.'/includes/bootstrap.php',<<<'PHP'
<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',dirname(__DIR__));define('MUSIC_SONG_TEST_FIXTURE_ONLY',true);
session_save_path(STONEFELLOW_ROOT.'/sessions');session_start();$_SESSION['csrf_token']='native-stem-fixture-csrf';
class StemNativeHTTPStatement extends PDOStatement {
    protected function __construct() {}
    public function execute(?array $params=null): bool {
        $mode=(string)($_SERVER['HTTP_X_NATIVE_MODE']??'');$name=(string)($_SERVER['HTTP_X_NATIVE_NAME']??'request');
        if(!preg_match('/\A[a-z-]+\z/D',$name))throw new RuntimeException('Invalid fixture observer identity.');
        if(in_array($this->queryString,['SELECT id FROM artist_workspaces_v181 WHERE id=? FOR UPDATE','SELECT * FROM artist_workspaces_v181 WHERE id=? FOR UPDATE'],true))file_put_contents(STONEFELLOW_ROOT.'/observations/'.$name.'.at-lock','1');
        if($mode==='hold-state'&&str_starts_with($this->queryString,'UPDATE music_stem_recovery_v1 SET state_json='))stem_native_http_hold($name);
        if($mode==='fail-final'&&str_contains($this->queryString,"SET status='complete'"))throw new RuntimeException('fixture final receipt failure',599);
        return parent::execute($params);
    }
}
class StemNativeHTTPPDO extends PDO {
    public function commit(): bool {
        $result=parent::commit();if(($_SERVER['HTTP_X_NATIVE_MODE']??'')==='hold-after-commit')stem_native_http_hold((string)($_SERVER['HTTP_X_NATIVE_NAME']??'request'));return $result;
    }
}
function stem_native_http_hold(string $name): void {
    file_put_contents(STONEFELLOW_ROOT.'/observations/'.$name.'.held','1');$deadline=microtime(true)+12;
    while(!is_file(STONEFELLOW_ROOT.'/observations/'.$name.'.release')){if(microtime(true)>$deadline)throw new RuntimeException('Fixture observer timed out.',599);usleep(20000);}
}
$GLOBALS['musicSongTestConnection']=new StemNativeHTTPPDO(getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STATEMENT_CLASS=>[StemNativeHTTPStatement::class,[]]
]);
if($GLOBALS['musicSongTestConnection']->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('Wrong fixture database.');
$GLOBALS['musicSongTestConnection']->exec("SET SESSION time_zone='+00:00'");$GLOBALS['musicSongTestConnection']->exec('SET SESSION innodb_lock_wait_timeout=15');
$name=(string)($_SERVER['HTTP_X_NATIVE_NAME']??'request');if(preg_match('/\A[a-z-]+\z/D',$name))file_put_contents(STONEFELLOW_ROOT.'/observations/'.$name.'.connection',(string)$GLOBALS['musicSongTestConnection']->query('SELECT CONNECTION_ID()')->fetchColumn());
$config=['base_path'=>'','site'=>['base_url'=>'https://vp3.example.test','base_path'=>''],'uploads'=>['stem_chunk_bytes'=>1048576]];
require STONEFELLOW_ROOT.'/tests/music-song-metadata-v1.php';
$GLOBALS['musicSongTestPermissionResolver']=static fn(string $permission,?array $user):bool=>$user!==null&&in_array($permission,['account.access','chat.access'],true);
require_once __DIR__.'/stems.php';require_once __DIR__.'/music-import-upload-limits-v1.php';require_once __DIR__.'/music-stem-recovery-v1.php';
function require_login(): void {if(!current_user()){http_response_code(401);header('Content-Type: application/json');echo json_encode(['ok'=>false,'error'=>'Sign in.']);exit;}}
PHP);
}

function stem_native_server(int &$port,string $name): mixed
{
    $socket=stream_socket_server('tcp://127.0.0.1:0',$error,$message);if(!$socket)throw new RuntimeException('Could not reserve fixture port: '.$message);$address=stream_socket_get_name($socket,false);$port=(int)substr(strrchr($address,':'),1);fclose($socket);
    $process=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',STONEFELLOW_ROOT],[0=>['file','/dev/null','r'],1=>['file',STONEFELLOW_ROOT.'/'.$name.'.log','a'],2=>['file',STONEFELLOW_ROOT.'/'.$name.'.log','a']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Could not start actual PHP controller server.');
    stem_native_wait(static function()use($port):bool{$connection=@stream_socket_client('tcp://127.0.0.1:'.$port,$errno,$error,0.1);if(!$connection)return false;fclose($connection);return true;},'actual PHP server');return $process;
}

function stem_native_send(int $port,array $target,string $action,array $fields=[],?string $chunk=null,array $options=[]): mixed
{
    $values=['csrf_token'=>'native-stem-fixture-csrf','recovery_protocol'=>'vp3_stem_recovery_v1','workspace_id'=>$target['workspace_id'],'track_id'=>$target['track_id'],'upload_id'=>$target['upload_id'],'action'=>$action]+$fields;
    if(!in_array($action,['probe','status','list'],true))$values['operation_key']=$options['key']??$action;
    $boundary='native-stem-'.bin2hex(random_bytes(12));$body='';foreach($values as $key=>$value)$body.='--'.$boundary."\r\nContent-Disposition: form-data; name=\"".$key."\"\r\n\r\n".(string)$value."\r\n";
    if($chunk!==null)$body.='--'.$boundary."\r\nContent-Disposition: form-data; name=\"chunk\"; filename=\"chunk.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n".$chunk."\r\n";
    $body.='--'.$boundary."--\r\n";$stream=stream_socket_client('tcp://127.0.0.1:'.$port,$errno,$error,5);if(!$stream)throw new RuntimeException('Could not send actual HTTP request: '.$error);stream_set_timeout($stream,15);
    $headers='POST /api/stem-direct-v79.php HTTP/1.1' ."\r\nHost: 127.0.0.1:".$port."\r\nConnection: close\r\nContent-Type: multipart/form-data; boundary=".$boundary."\r\nContent-Length: ".strlen($body)."\r\nCookie: PHPSESSID=nativestemfixture\r\nX-User: ".($options['user']??11)."\r\nX-Native-Name: ".($options['name']??'request')."\r\nX-Native-Mode: ".($options['mode']??'')."\r\n\r\n";
    $request=$headers.$body;$sent=0;while($sent<strlen($request)){$n=fwrite($stream,substr($request,$sent));if(!$n)throw new RuntimeException('Actual HTTP request was interrupted while sending.');$sent+=$n;}return $stream;
}

function stem_native_receive(mixed $stream,int $expected=200): array
{
    $raw=stream_get_contents($stream);$meta=stream_get_meta_data($stream);fclose($stream);if($meta['timed_out'])throw new RuntimeException('Actual controller HTTP response timed out.');
    $parts=explode("\r\n\r\n",$raw,2);preg_match('/\AHTTP\/1\.[01] ([0-9]{3})/',(string)($parts[0]??''),$status);$code=(int)($status[1]??0);
    try{$json=json_decode($parts[1]??'',true,40,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Controller returned non-JSON HTTP '.$code.': '.substr($raw,0,2000));}
    if($code!==$expected||($json['ok']??false)!==($expected===200))throw new RuntimeException('Actual v79 HTTP expected '.$expected.', got '.$code.': '.json_encode($json,JSON_UNESCAPED_SLASHES));
    clearstatcache();return $json;
}

function stem_native_request(int $port,array $target,string $action,array $fields=[],?string $chunk=null,array $options=[],int $expected=200): array
{return stem_native_receive(stem_native_send($port,$target,$action,$fields,$chunk,$options),$expected);}

function stem_native_descriptor(string $name,string $bytes): array
{return music_intake_test_descriptor('project',$bytes,$name,65536);}

function stem_native_begin(int $port,array $target,array $manifest,bool $replace=false,int $user=11,int $expected=200): array
{
    $probe=stem_native_request($port,$target,'probe',[],null,['user'=>$user]);
    return stem_native_request($port,$target,'init',['zip_json'=>json_encode($manifest['zip'],JSON_THROW_ON_ERROR),'files_json'=>json_encode($manifest['files'],JSON_THROW_ON_ERROR),
        'has_rpp'=>1,'require_rpp'=>1,'rpp_size'=>$manifest['rpp']['size'],'rpp_name'=>$manifest['rpp']['name'],'rpp_fingerprint'=>$manifest['rpp']['fingerprint'],'rpp_chunk_bytes'=>65536,
        'target_revision'=>$probe['target_revision'],'replace_existing'=>$replace?1:0],null,['user'=>$user],$expected);
}

function stem_native_upload_review(int $port,array $target,array $manifest,string $audio,string $rpp): void
{
    for($index=0,$offset=0;$offset<strlen($audio);++$index,$offset+=65536)stem_native_request($port,$target,'file_chunk',['file_index'=>0,'chunk_index'=>$index,'total_chunks'=>(int)ceil(strlen($audio)/65536),'chunk_bytes'=>65536],substr($audio,$offset,65536),['key'=>'file-0-'.$index]);
    stem_native_request($port,$target,'rpp_chunk',['chunk_index'=>0,'total_chunks'=>1,'chunk_bytes'=>65536],$rpp,['key'=>'rpp-0']);
    $meta=['project_name'=>'Native reviewed project','tempo_bpm'=>123,'time_signature'=>'4/4','project_sample_rate'=>8000,'file_map'=>['piano.wav'=>['track_name'=>'Piano','track_guid'=>'{00000000-0000-0000-0000-000000000001}','position'=>0,'length'=>12.5,'role'=>'instrument','instrument'=>'Piano','volume'=>0.8,'pan'=>0]]];
    stem_native_request($port,$target,'meta',['rpp_meta_json'=>json_encode($meta,JSON_THROW_ON_ERROR)]);$review=stem_native_request($port,$target,'review_prepare');stem_native_request($port,$target,'review',['review_json'=>json_encode($review['review'],JSON_THROW_ON_ERROR)]);
    foreach(['save_open','save_rpp','save_db'] as $action)stem_native_request($port,$target,$action);
}

function stem_native_rows(PDO $pdo,string $table,int $trackId): array
{if(!in_array($table,['track_stems','track_projects'],true))throw new RuntimeException('Invalid test table.');$q=$pdo->prepare('SELECT * FROM '.$table.' WHERE track_id=? ORDER BY id');$q->execute([$trackId]);return $q->fetchAll();}

function stem_native_saved(PDO $pdo,string $id): array
{$q=$pdo->prepare('SELECT * FROM music_stem_recovery_v1 WHERE id=?');$q->execute([$id]);return $q->fetch();}

function stem_native_content(PDO $pdo): array
{
    $all=music_intake_test_snapshot($pdo);return array_intersect_key($all,array_flip(['users','artist_workspaces_v181','artist_catalog_tracks_v181','tracks','music_recordings_v1','music_works_v1','music_assets_v1','music_metadata_revisions_v1','music_work_revisions_v1','track_favorites','track_play_sessions']));
}

function stem_native_contended(PDO $pdo,string $name): void
{
    stem_native_wait(static fn():bool=>is_file(STONEFELLOW_ROOT.'/observations/'.$name.'.at-lock'),$name.' at the canonical workspace lock');$id=(int)file_get_contents(STONEFELLOW_ROOT.'/observations/'.$name.'.connection');
    stem_native_wait(static function()use($pdo,$id):bool{$q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id=? AND trx_state='LOCK WAIT'");$q->execute([$id]);return (int)$q->fetchColumn()===1;},$name.' real native row-lock contention');
}

$servers=[];$pending=[];$GLOBALS['stemNativeChecks']=0;
try{
    mkdir(STONEFELLOW_ROOT,0700,true);stem_native_fixture_files();$audio=music_intake_test_wav(200000);$rpp="<REAPER_PROJECT 0.1 7.0\nTEMPO 123 4 4\nSAMPLERATE 8000\n<TRACK {00000000-0000-0000-0000-000000000001}\nNAME \"Piano\"\n<ITEM\nPOSITION 0\nLENGTH 12.5\n<SOURCE WAVE\nFILE \"Piano.wav\"\n>\n>\n>\n>\n";
    mkdir(STONEFELLOW_ROOT.'/uploads/artist-music/1',0700,true);file_put_contents(STONEFELLOW_ROOT.'/uploads/artist-music/1/legacy.wav',music_intake_test_wav(16));
    stem_native_reset($pdo);stem_native_host($pdo);$user=current_user();$portA=0;$portB=0;$servers['a']=stem_native_server($portA,'server-a');$servers['b']=stem_native_server($portB,'server-b');
    $target=['workspace_id'=>1,'track_id'=>42,'catalog_id'=>10,'upload_id'=>bin2hex(random_bytes(16))];$manifest=['zip'=>stem_native_descriptor('Native.zip','native package identity'),'files'=>[stem_native_descriptor('Piano.wav',$audio)],'rpp'=>stem_native_descriptor('Native.rpp',$rpp)];
    $initial=stem_native_begin($portA,$target,$manifest);stem_native_check($initial['recovery']['status']==='uploading','actual native HTTP initializes a current-bound immutable recovery session');
    $content=stem_native_content($pdo);stem_native_upload_review($portA,$target,$manifest,$audio,$rpp);$projects=stem_native_rows($pdo,'track_projects',42);
    stem_native_check(count($projects)===1&&(int)$projects[0]['workspace_id']===1,'actual v79 save_db creates one explicitly scoped project');
    $pending['writer']=stem_native_send($portA,$target,'row_add',['file_index'=>0],null,['name'=>'row-writer','mode'=>'hold-state']);stem_native_wait(static fn():bool=>is_file(STONEFELLOW_ROOT.'/observations/row-writer.held'),'real inactive stem insert before state acknowledgement');
    $pending['retry']=stem_native_send($portB,$target,'row_add',['file_index'=>0],null,['name'=>'row-retry']);stem_native_contended($pdo,'row-retry');
    stem_native_check(stem_native_rows($pdo,'track_stems',42)===[],'native competing reader cannot observe an uncommitted staged row');
    file_put_contents(STONEFELLOW_ROOT.'/observations/row-writer.release','1');$a=stem_native_receive($pending['writer']);$b=stem_native_receive($pending['retry']);unset($pending['writer'],$pending['retry']);$stems=stem_native_rows($pdo,'track_stems',42);
    stem_native_check(count($stems)===1&&(int)$stems[0]['workspace_id']===1&&(int)$stems[0]['is_active']===0&&($b['replayed']??false),'concurrent actual row_add requests serialize to one scoped inactive row and one receipt');
    stem_native_check($a['recovery']['pending_index']===0&&$b['recovery']['pending_index']===0&&$a['recovery']['session_id']===$b['recovery']['session_id'],'both responses retain the exact original pending stem operation');
    stem_native_request($portA,$target,'file_place',['file_index'=>0]);$staged=stem_native_rows($pdo,'track_stems',42);$state=stem_native_saved($pdo,$target['upload_id']);
    stem_native_request($portA,$target,'save_finish',[],null,['mode'=>'fail-final'],503);
    stem_native_check(stem_native_rows($pdo,'track_stems',42)===$staged&&stem_native_saved($pdo,$target['upload_id'])===$state,'actual native receipt failure rolls back final media activation and retains exact recovery state');
    stem_native_check(stem_native_content($pdo)===$content,'failed optional project save preserves all canonical song, asset, publication and personal data');
    $pending['finish']=stem_native_send($portA,$target,'save_finish',[],null,['name'=>'finish-writer','mode'=>'hold-after-commit']);stem_native_wait(static fn():bool=>is_file(STONEFELLOW_ROOT.'/observations/finish-writer.held'),'native activation and receipt committed before response and cleanup');
    $durable=stem_native_saved($pdo,$target['upload_id']);$original=json_decode($durable['result_json'],true,40,JSON_THROW_ON_ERROR);$stageDirectory=STONEFELLOW_ROOT.'/private/direct-stem-recovery-v1/u11/'.$target['upload_id'];
    stem_native_check($durable['status']==='complete'&&is_dir($stageDirectory)&&empty($durable['cleaned_at']),'completion and cleanup-pending state are durable before a lost HTTP acknowledgement');
    proc_terminate($servers['a'],9);proc_close($servers['a']);unset($servers['a']);fclose($pending['finish']);unset($pending['finish']);
    $beforeReplay=stem_native_content($pdo);$replay=stem_native_request($portB,$target,'save_finish');$done=stem_native_saved($pdo,$target['upload_id']);
    stem_native_check(($replay['replayed']??false)&&$replay['recovery']['receipt']['project_id']===$original['project_id']&&$replay['recovery']['receipt']['completed_at']===$original['completed_at'],'abrupt postcommit response loss recovers the exact existing project receipt through the real controller');
    stem_native_check($done['cleaned_at']!==null&&!is_dir($stageDirectory),'terminal mutation replay retries durable pending cleanup after process death');
    stem_native_check(count(stem_native_rows($pdo,'track_projects',42))===1&&count(stem_native_rows($pdo,'track_stems',42))===1&&(int)stem_native_rows($pdo,'track_stems',42)[0]['is_active']===1&&stem_native_content($pdo)===$beforeReplay,'lost completion acknowledgement duplicates no project, stem or canonical song effect');
    $active=stem_native_rows($pdo,'track_stems',42)[0];stem_native_check(hash_file('sha256',STONEFELLOW_ROOT.$active['file_path'])===hash('sha256',$audio),'activated native stem bytes match the original fingerprinted audio');
    $servers['a']=stem_native_server($portA,'server-a-restarted');

    // A deliberate replacement must preserve a historical canonical asset that
    // happens to reference an earlier imported stem path.
    $recording=music_song_metadata_v1_row($pdo,1,10);music_catalog_transaction($pdo,1,static function()use($pdo,$recording,$active):void{music_song_metadata_v1_asset($pdo,1,$recording['recording_id'],['audio_path'=>$active['file_path'],'workspace_id'=>1,'source_track_id'=>42]);});
    $replacement=$target;$replacement['upload_id']=bin2hex(random_bytes(16));$preserved=stem_native_content($pdo);stem_native_begin($portA,$replacement,$manifest,true);stem_native_upload_review($portA,$replacement,$manifest,$audio,$rpp);
    stem_native_request($portA,$replacement,'row_add',['file_index'=>0]);stem_native_request($portA,$replacement,'file_place',['file_index'=>0]);$newBefore=stem_native_rows($pdo,'track_stems',42);
    stem_native_check(count($newBefore)===2&&count(array_filter($newBefore,static fn(array $row):bool=>(int)$row['is_active']===0))===1,'replacement keeps prior active media while new media is staged');
    stem_native_request($portA,$replacement,'save_finish');
    stem_native_check(is_file(STONEFELLOW_ROOT.$active['file_path'])&&stem_native_content($pdo)===$preserved,'replacement cleanup retains immutable historical listening assets and every canonical song field');
    $newActive=stem_native_rows($pdo,'track_stems',42);stem_native_check(count($newActive)===1&&(int)$newActive[0]['id']!==(int)$active['id']&&(int)$newActive[0]['is_active']===1,'successful replacement activates exactly its one new stem');

    // Cancellation cleanup is also a durable intent, not only a callback that
    // disappears when an HTTP worker exits after its database commit.
    $cancel=$target;$cancel['upload_id']=bin2hex(random_bytes(16));stem_native_begin($portA,$cancel,$manifest,true);stem_native_upload_review($portA,$cancel,$manifest,$audio,$rpp);stem_native_request($portA,$cancel,'row_add',['file_index'=>0]);stem_native_request($portA,$cancel,'file_place',['file_index'=>0]);
    $activeBeforeCancel=array_values(array_filter(stem_native_rows($pdo,'track_stems',42),static fn(array $row):bool=>(int)$row['is_active']===1));$pending['cancel']=stem_native_send($portA,$cancel,'abort',[],null,['name'=>'cancel-writer','mode'=>'hold-after-commit']);stem_native_wait(static fn():bool=>is_file(STONEFELLOW_ROOT.'/observations/cancel-writer.held'),'native cancellation before deferred file cleanup');
    proc_terminate($servers['a'],9);proc_close($servers['a']);unset($servers['a']);fclose($pending['cancel']);unset($pending['cancel']);$cancelStage=STONEFELLOW_ROOT.'/private/direct-stem-recovery-v1/u11/'.$cancel['upload_id'];
    stem_native_check(stem_native_saved($pdo,$cancel['upload_id'])['status']==='cancelled'&&is_dir($cancelStage),'cancelled identity and pending cleanup survive abrupt worker death');
    stem_native_request($portB,$cancel,'abort');$cancelled=stem_native_saved($pdo,$cancel['upload_id']);
    stem_native_check($cancelled['cleaned_at']!==null&&!is_dir($cancelStage)&&stem_native_rows($pdo,'track_stems',42)===$activeBeforeCancel,'cancel replay removes only its inactive staged resources and preserves the current project');
    $servers['a']=stem_native_server($portA,'server-a-authority');

    $managed=$target;$managed['upload_id']=bin2hex(random_bytes(16));stem_native_begin($portA,$managed,$manifest,true,12);
    $pdo->beginTransaction();$pdo->query('SELECT id FROM artist_workspaces_v181 WHERE id=1 FOR UPDATE')->fetchColumn();$pending['authority']=stem_native_send($portA,$managed,'pause',[],null,['name'=>'manager-writer','user'=>12]);stem_native_contended($pdo,'manager-writer');
    $pdo->exec('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12');$beforeDenied=music_intake_test_snapshot($pdo);$pdo->commit();stem_native_receive($pending['authority'],403);unset($pending['authority']);
    stem_native_check(music_intake_test_snapshot($pdo)===$beforeDenied,'real controller rechecks membership after native lock contention and creates no unauthorized transition');

    // A real cleanup-marker failure must keep a terminal upload's reservation.
    // Declared large files need no allocated fixture bytes: they are cancelled
    // before any upload, exercising the same reservation as a paused upload.
    $failCleanup="CREATE TRIGGER stem_fixture_pending_cleanup BEFORE UPDATE ON music_stem_recovery_v1 FOR EACH ROW BEGIN IF NEW.cleaned_at IS NOT NULL AND OLD.cleaned_at IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture pending cleanup'; END IF; END";
    $pdo->exec($failCleanup);$large=$manifest;$large['files'][0]['size']=256*1024*1024;
    for($index=0;$index<7;++$index){$held=$target;$held['upload_id']=bin2hex(random_bytes(16));stem_native_begin($portA,$held,$large,true);stem_native_request($portA,$held,'abort');}
    $countPending=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM music_stem_recovery_v1 WHERE owner_user_id=11 AND cleaned_at IS NULL')->fetchColumn();
    stem_native_check($countPending()===7,'terminal cleanup failures retain all seven real declared-byte reservations');
    $blocked=$target;$blocked['upload_id']=bin2hex(random_bytes(16));$beforeQuota=music_intake_test_snapshot($pdo);$denied=stem_native_begin($portA,$blocked,$large,true,11,429);
    stem_native_check(str_contains($denied['error'],'quota')&&music_intake_test_snapshot($pdo)===$beforeQuota,'actual native init cannot bypass the byte quota using terminal cleanup-pending sessions');
    $pdo->exec('DROP TRIGGER stem_fixture_pending_cleanup');stem_native_request($portA,$target,'probe');
    stem_native_check($countPending()===4,'one probe releases at most three reservations after durable cleanup succeeds');
    stem_native_request($portA,$target,'probe');stem_native_request($portA,$target,'probe');

    $pdo->exec($failCleanup);
    for($index=0;$index<20;++$index){$held=$target;$held['upload_id']=bin2hex(random_bytes(16));stem_native_begin($portA,$held,$manifest,true);stem_native_request($portA,$held,'abort');}
    $blocked['upload_id']=bin2hex(random_bytes(16));$beforeQuota=music_intake_test_snapshot($pdo);$denied=stem_native_begin($portA,$blocked,$manifest,true,11,429);
    stem_native_check($countPending()===20&&str_contains($denied['error'],'Pending upload cleanup')&&music_intake_test_snapshot($pdo)===$beforeQuota,'actual native init cannot bypass the session quota with cancelled cleanup-pending identities');
    $pdo->exec('DROP TRIGGER stem_fixture_pending_cleanup');$admitted=stem_native_begin($portA,$blocked,$manifest,true);
    stem_native_check($admitted['recovery']['status']==='uploading'&&$countPending()<20,'successful bounded cleanup admits a fresh immutable session without reusing cancelled identities');
    stem_native_request($portA,$blocked,'abort');for($index=0;$index<5&&$countPending()>0;++$index)stem_native_request($portA,$target,'probe');
    echo 'MUSIC_STEM_RECOVERY_MYSQL_V1=PASS '.$GLOBALS['stemNativeChecks'].' actual v79 HTTP checks; native concurrent transition, final atomicity, SIGKILL receipt/cleanup recovery, scoped identities and authority'.PHP_EOL;
}catch(Throwable $error){
    foreach(glob(STONEFELLOW_ROOT.'/server-*.log')?:[] as $log)fwrite(STDERR,basename($log)."\n".substr((string)file_get_contents($log),-5000)."\n");
    throw $error;
}finally{
    foreach($pending as $stream)if(is_resource($stream))fclose($stream);foreach($servers as $server){$status=proc_get_status($server);if($status['running'])proc_terminate($server,9);proc_close($server);}
    if($pdo->inTransaction())$pdo->rollBack();stem_native_reset($pdo);music_intake_test_remove(STONEFELLOW_ROOT);
}
