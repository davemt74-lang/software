<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/hardware-owned-v1.php';
function setting(string $key,mixed $default=null):mixed{return $default;}
function has_permission(string $key,array $user,bool $fresh=false):bool{return in_array($key,['account.access','chat.access'],true);}
function vp3_participant_scope_v1():?array{return null;}
function hoc_connect(string $dsn):PDO{$pdo=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASS')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$pdo->exec('SET SESSION innodb_lock_wait_timeout=10');return $pdo;}
function hoc_user():array{return ['id'=>1,'is_active'=>1];}
function hoc_spawn(string $dsn,string $mode,array $input):array
{
    $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'worker',$dsn,$mode,base64_encode(json_encode($input,JSON_THROW_ON_ERROR))],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot start concurrent hardware request.');fclose($pipes[0]);
    if(trim((string)fgets($pipes[1]))!=='STARTED')throw new RuntimeException('Concurrent hardware worker did not start.');return [$process,$pipes];
}
function hoc_result(array $worker):array
{
    [$process,$pipes]=$worker;$out=(string)stream_get_contents($pipes[1]);$errors=(string)stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    if($exit!==0||$errors!=='')throw new RuntimeException('Concurrent hardware worker failed: '.$errors);return json_decode($out,true,16,JSON_THROW_ON_ERROR);
}
if(($argv[1]??'')==='worker'){
    $pdo=hoc_connect($argv[2]);$mode=$argv[3];$input=json_decode(base64_decode($argv[4],true),true,20,JSON_THROW_ON_ERROR);echo "STARTED\n";flush();$started=microtime(true);
    try{
        $result=$mode==='register'?['created'=>vp3_hardware_owned_register_order_v1($pdo,$input['order_id'])]:vp3_hardware_owned_request_v1($pdo,hoc_user(),['owner_id'=>1,'action'=>'save']+$input);
        echo json_encode(['ok'=>true,'created'=>$result['created']??null,'revision'=>$result['item']['revision']??null,'elapsed'=>microtime(true)-$started],JSON_THROW_ON_ERROR).PHP_EOL;
    }catch(Throwable $error){echo json_encode(['ok'=>false,'code'=>$error->getCode(),'class'=>get_class($error),'message'=>$error->getMessage(),'elapsed'=>microtime(true)-$started],JSON_THROW_ON_ERROR).PHP_EOL;}
    exit;
}
$base=getenv('VP3_TEST_MYSQL_DSN');if(!$base){echo "HARDWARE_OWNED_CONCURRENCY_V1=SKIP requires VP3_TEST_MYSQL_DSN\n";exit;}
$database='hardware_owned_race_'.bin2hex(random_bytes(6));$admin=hoc_connect($base);$admin->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_ci');
$dsn=preg_match('/dbname=[^;]+/',$base)?preg_replace('/dbname=[^;]+/','dbname='.$database,$base):rtrim($base,';').';dbname='.$database;$pdo=hoc_connect($dsn);$workers=[];
try{
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL) ENGINE=InnoDB');$pdo->exec('INSERT INTO users VALUES(1,1)');
    vp3_hardware_builds_install_v1($pdo);vp3_hardware_store_install_v1($pdo);vp3_hardware_owned_install_v1($pdo);
    $order='dd000000-0000-4000-8000-000000000001';$lineId=vp3_hardware_store_order_line_id_v2($order,0);
    $line=['order_line_id'=>$lineId,'product_id'=>'dd000000-0000-4000-8000-000000000002','product_revision'=>1,'title'=>'Concurrent kit','sku'=>'RACE-KIT','kind'=>'kit','quantity'=>2,'kit_contents'=>[],'build'=>null];
    $snapshot=vp3_hardware_store_json_v1(['items'=>[$line]]);$now=time();
    $pdo->prepare("INSERT INTO vp3_hardware_store_orders_v1(id,owner_user_id,kind,revision,request_id,request_sha256,payment_status,fulfillment_status,currency,subtotal_cents,shipping_cents,tax_cents,total_cents,snapshot_json,shipping_json,email,stripe_payment_id,hold_expires_at,paid_at,created_at,updated_at) VALUES(?,1,'purchase',1,?,?,'paid','processing','usd',100,0,0,100,?,'{}','fixture@example.test','pi_fixture_race',0,?,?,?)")
        ->execute([$order,'dd000000-0000-4000-8000-000000000003',hash('sha256',$snapshot),$snapshot,$now,$now,$now]);
    vp3_hardware_store_event_v1($pdo,$order,0,'payment_verified');
    // The winning webhook holds the order and all inserts open. Two refreshes
    // start before it commits; both must wait and find the durable marker.
    $pdo->beginTransaction();$created=vp3_hardware_owned_register_order_v1($pdo,$order);
    if($created!==2)throw new RuntimeException('Initial registration did not create both units.');
    $workers[] = hoc_spawn($dsn,'register',['order_id'=>$order]);$workers[]=hoc_spawn($dsn,'register',['order_id'=>$order]);
    usleep(250000);$pdo->commit();
    foreach($workers as $worker){$result=hoc_result($worker);if(!$result['ok']||$result['created']!==0||$result['elapsed']<0.15)throw new RuntimeException('Concurrent registration did not wait and deduplicate: '.json_encode($result));}$workers=[];
    if((int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_owned_units_v1')->fetchColumn()!==2||(int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_owned_orders_v1')->fetchColumn()!==1||(int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_owned_events_v1')->fetchColumn()!==2)throw new RuntimeException('Concurrent registration duplicated purchase hardware or history.');

    $unit=vp3_hardware_owned_instance_id_v1($order,$lineId,1);$draft=['name'=>'Office unit','location'=>'Office','receipt_status'=>'received','installation_status'=>'installed','notes'=>'First owner report.','substitutions'=>''];
    // A saved response is still in flight while the exact retry and a stale
    // different edit contend on the same account/record locks.
    $pdo->beginTransaction();$saved=vp3_hardware_owned_request_v1($pdo,hoc_user(),['owner_id'=>1,'action'=>'save','id'=>$unit,'expected_revision'=>1,'draft'=>$draft]);
    $workers['retry']=hoc_spawn($dsn,'save',['id'=>$unit,'expected_revision'=>1,'draft'=>$draft]);
    $workers['stale']=hoc_spawn($dsn,'save',['id'=>$unit,'expected_revision'=>1,'draft'=>array_replace($draft,['location'=>'Wrong stale location'])]);
    usleep(250000);$pdo->commit();$retry=hoc_result($workers['retry']);$stale=hoc_result($workers['stale']);$workers=[];
    if(!$retry['ok']||$retry['revision']!==2||$retry['elapsed']<0.15||$stale['ok']||$stale['code']!==409||$stale['elapsed']<0.15)throw new RuntimeException('Concurrent installation writes were not correctly serialized.');
    $current=vp3_hardware_owned_row_v1($pdo,1,$unit);
    if((int)$current['revision']!==2||$current['location']!=='Office'||(int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_owned_events_v1')->fetchColumn()!==3)throw new RuntimeException('Concurrent setup replay duplicated history or changed the winning edit.');
    echo "HARDWARE_OWNED_CONCURRENCY_V1=PASS registration_contenders=3 units=2 setup_retry=deduplicated stale_save=rejected\n";
}finally{
    if($pdo->inTransaction())$pdo->rollBack();
    foreach($workers as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process))proc_close($process);}
    $pdo=null;$admin->exec('DROP DATABASE IF EXISTS '.$database);
}
