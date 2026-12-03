<?php
declare(strict_types=1);

// Native InnoDB concurrency: real pairing, upload publication and editor saves.
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';
function has_permission(string $permission,array $user): bool {return !empty($user['is_active']);}
function url(string $path): string {return '/vp3'.$path;}
function project_mysql_connect(string $dsn): PDO {
    $p=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $p->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $p->exec('SET SESSION innodb_lock_wait_timeout=10');return $p;
}
function project_mysql_check(bool $pass,string $label): void {if(!$pass)throw new LogicException($label);echo 'PASS '.$label.PHP_EOL;}
if(($argv[1]??'')==='--worker'){
    $input=json_decode((string)fgets(STDIN),true,512,JSON_THROW_ON_ERROR);
    define('STONEFELLOW_ROOT',$input['root']);$pdo=project_mysql_connect($input['dsn']);
    echo "READY\n";fflush(STDOUT);if(trim((string)fgets(STDIN))!=='GO')exit(2);
    try {
        if($input['kind']==='upload')$result=vp3_phone_media_chunk_v1($pdo,$input['token'],$input['fields'],base64_decode($input['bytes'],true));
        else $result=vp3_video_project_write_v1($pdo,1,$input['id'],$input['title'],$input['settings'],$input['timeline'],$input['revision']);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR).PHP_EOL;
    }catch(Throwable $error){echo json_encode(['ok'=>false,'code'=>$error->getCode(),'error'=>$error->getMessage()],JSON_THROW_ON_ERROR).PHP_EOL;}
    exit(0);
}
$serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($serverDsn===''){echo "PHONE_PROJECT_ROUTING_MYSQL_V1=SKIP (VP3_TEST_MYSQL_DSN is not set)\n";exit(0);}
if(!str_starts_with($serverDsn,'mysql:'))throw new RuntimeException('This suite requires a MySQL DSN.');
$server=project_mysql_connect($serverDsn);$database='vp3_phone_project_fixture_'.bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS `'.$database.'`'));
$dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',$serverDsn),';').';dbname='.$database;
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/'.$database);
register_shutdown_function(static function(){
    if(!is_dir(STONEFELLOW_ROOT))return;
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){
        if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());
    }rmdir(STONEFELLOW_ROOT);
});
$pdo=project_mysql_connect($dsn);$engine=' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,display_name VARCHAR(80),is_active INT)'.$engine);
$pdo->exec("INSERT INTO users VALUES(1,'Owner',1),(2,'Other owner',1)");
$pdo->exec('CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED,user_agent_id INT UNSIGNED NULL,updated_at DATETIME NULL)'.$engine);
$pdo->exec('INSERT INTO chat_conversations VALUES(8,1,NULL,NULL)');
$pdo->exec('CREATE TABLE chat_messages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,conversation_id BIGINT UNSIGNED,role VARCHAR(20),message LONGTEXT,context_json LONGTEXT)'.$engine);
$pdo->exec('CREATE TABLE user_media_assets(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,media_type VARCHAR(20),title VARCHAR(190),mime_type VARCHAR(80),file_path VARCHAR(255),file_size BIGINT,duration_seconds DOUBLE,source VARCHAR(50),metadata_json LONGTEXT,created_at DATETIME,updated_at DATETIME)'.$engine);
$pdo->exec('CREATE TABLE video_editor_projects(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,title VARCHAR(190),settings_json LONGTEXT,timeline_json LONGTEXT,created_at DATETIME,updated_at DATETIME)'.$engine);
vp3_phone_schema_v1($pdo);vp3_phone_chat_schema_v1($pdo);
$invite=vp3_phone_owner_v1($pdo,1,'invite',['request_id'=>bin2hex(random_bytes(16))]);
$phone=vp3_phone_device_v1($pdo,'','claim',['invite'=>$invite['invite'],'name'=>'Concurrent phone']);
vp3_phone_owner_v1($pdo,1,'approve',['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation'],'request_id'=>bin2hex(random_bytes(16)),'allow_location'=>false]);
vp3_paired_phone_bind_v1($pdo,$phone['device']['id'],1,0,8);
$phone['device']=vp3_phone_device_v1($pdo,$phone['token'],'status',[])['device'];
$binding=['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation']];
vp3_phone_editor_owner_v1($pdo,1,$binding+['expected_revision'=>0,'enabled'=>true]);
$settings=['width'=>1920,'height'=>1080,'fps'=>30];$initial=vp3_video_project_write_v1($pdo,1,0,'Concurrent field',$settings,[],'');$id=$initial['project_id'];
vp3_phone_project_owner_v1($pdo,1,$binding+['expected_revision'=>0,'project_id'=>$id,'auto_add'=>true]);
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=');
$operation=static fn():array=>['kind'=>'upload','token'=>$phone['token'],'bytes'=>base64_encode($png),'fields'=>$binding+
    ['submission_id'=>bin2hex(random_bytes(16)),'editor_revision'=>1,'route_revision'=>1,'index'=>0,'total_bytes'=>strlen($png),'mime_type'=>'image/png','title'=>'Concurrent photo','duration_seconds'=>0]];
$race=static function(array $operations)use($dsn):array{
    $workers=[];
    try{
        foreach($operations as $operation){
            $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($process))throw new RuntimeException('Cannot start a concurrent project writer.');
            $workers[]=[$process,$pipes];stream_set_timeout($pipes[1],20);
            fwrite($pipes[0],json_encode(['dsn'=>$dsn,'root'=>STONEFELLOW_ROOT]+$operation,JSON_THROW_ON_ERROR)."\n");fflush($pipes[0]);
            if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('Concurrent project writer did not reach its start barrier.');
        }
        foreach($workers as [$process,$pipes]){fwrite($pipes[0],"GO\n");fflush($pipes[0]);fclose($pipes[0]);}
        $answers=[];
        foreach($workers as [$process,$pipes]){
            $answer=(string)fgets($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            if(proc_close($process)!==0||$error!=='')throw new RuntimeException('Concurrent project writer failed: '.$error);
            $answers[]=json_decode($answer,true,512,JSON_THROW_ON_ERROR);
        }return $answers;
    }catch(Throwable $error){
        foreach($workers as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);}throw $error;
    }
};
$one=$operation();$two=$operation();$result=$race([$one,$two]);
project_mysql_check(count(array_filter($result,static fn($r)=>$r['ok']))===2,'two native MySQL phone publishers finish without a lost update');
$read=static fn()=>vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$id));
$saved=$read();project_mysql_check(count($saved['timeline'])===2&&array_column($saved['timeline'],'start')===[0,5],
    'InnoDB serializes two independent appends at distinct timeline positions');
$result=$race([$one,$one]);
project_mysql_check($result[0]['ok']&&$result[1]['ok']&&count($read()['timeline'])===2
    &&(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===2,
    'concurrent lost-response retries cannot duplicate media, receipts or timeline clips');
$three=$operation();$result=$race([$three,['kind'=>'save','id'=>$id,'title'=>'Owner edit','settings'=>$settings,'timeline'=>$saved['timeline'],'revision'=>$saved['revision']]]);
project_mysql_check($result[0]['ok']&&($result[1]['ok']||$result[1]['code']===409)&&count($read()['timeline'])===3,
    'a concurrent browser save either precedes an append or receives a revision conflict; neither loses media');
$current=$read();$other=$race([
    ['kind'=>'save','id'=>$id,'title'=>'Tab one','settings'=>$settings,'timeline'=>$current['timeline'],'revision'=>$current['revision']],
    ['kind'=>'save','id'=>$id,'title'=>'Tab two','settings'=>$settings,'timeline'=>$current['timeline'],'revision'=>$current['revision']],
]);
project_mysql_check(count(array_filter($other,static fn($r)=>$r['ok']))===1&&count(array_filter($other,static fn($r)=>!$r['ok']&&$r['code']===409))===1,
    'two owner tabs using one source revision produce exactly one save and one conflict');
project_mysql_check((int)$pdo->query('SELECT COUNT(DISTINCT asset_id) FROM vp3_phone_media_submissions_v1 WHERE receipt_id IS NOT NULL')->fetchColumn()===3,
    'each committed append retains its own private library asset and high-priority receipt');
$resume=$one['fields'];unset($resume['index']);
$progress=vp3_phone_media_status_v1($pdo,$phone['token'],$resume);
project_mysql_check($progress['submitted']&&$progress['next_index']===1&&$progress['chunk_hashes']===[hash('sha256',$png)]&&$progress['routing']['state']==='timeline_added','native MySQL reconciles an accepted upload with exact byte proof and original project receipt');
try{vp3_phone_media_status_v1($pdo,$phone['token'],array_replace($resume,['title'=>'Changed metadata']));throw new LogicException('Changed descriptor accepted.');}catch(RuntimeException $error){project_mysql_check($error->getCode()===409,'native recovery rejects a changed file descriptor');}
echo "PHONE_PROJECT_ROUTING_MYSQL_V1=PASS\n";
