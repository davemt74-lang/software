<?php
declare(strict_types=1);

/** Real MySQL row-lock race: two last-unit buyers and a stale inventory editor. */
require_once dirname(__DIR__).'/includes/hardware-store-v1.php';
function setting(string $key,mixed $default=null):mixed{return $default;}
function has_permission(string $key,?array $user=null,bool $currentRead=false):bool{return in_array($key,['account.access','chat.access'],true)||($key==='admin.access'&&($user['role']??'')==='admin');}
function subscription_is_internal_admin(?array $user=null):bool{return ($user['role']??'')==='admin';}
function vp3_participant_scope_v1():?array{return null;}
// No provider transport is present. Both child processes must exercise the physical reservation path.
function vp3_hardware_store_payment_ready_v1():bool{return true;}
function vp3_hardware_store_payment_config_v1():array{return ['live'=>true];}
function race_connect(string $dsn):PDO
{
    $pdo=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASS')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=10');return $pdo;
}
function race_user(int $id):array{return ['id'=>$id,'is_active'=>1,'role'=>$id===1?'admin':'user'];}
function race_call(PDO $pdo,int $id,string $action,array $input=[]):array{return vp3_hardware_store_request_v1($pdo,race_user($id),['owner_id'=>$id,'action'=>$action]+$input);}

if(($argv[1]??'')==='worker'){
    // The child starts a fresh interpreter and connection; no PDO socket crosses a fork.
    $pdo=race_connect($argv[2]);$mode=$argv[3];$input=json_decode(base64_decode($argv[4],true),true,32,JSON_THROW_ON_ERROR);
    echo "STARTED\n";flush();$started=microtime(true);
    try{
        if($mode==='buyer')vp3_hardware_store_prepare_order_v1($pdo,race_user(3),$input);
        else race_call($pdo,1,'product_save',$input);
        echo json_encode(['status'=>'unexpected_success','elapsed'=>microtime(true)-$started],JSON_THROW_ON_ERROR).PHP_EOL;
    }catch(Throwable $error){echo json_encode(['status'=>'rejected','code'=>$error->getCode(),'class'=>get_class($error),
        'message'=>$error->getMessage(),'sqlstate'=>$error instanceof PDOException?($error->errorInfo[0]??null):null,
        'driver_code'=>$error instanceof PDOException?($error->errorInfo[1]??null):null,'elapsed'=>microtime(true)-$started],JSON_THROW_ON_ERROR).PHP_EOL;}
    exit;
}

$base=getenv('VP3_TEST_MYSQL_DSN');if(!$base){echo "HARDWARE_STORE_CONCURRENCY_V1=SKIP requires VP3_TEST_MYSQL_DSN\n";exit;}
$database='hardware_race_'.bin2hex(random_bytes(6));$adminConnection=race_connect($base);
$adminConnection->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_ci');
$dsn=preg_match('/dbname=[^;]+/',$base)?preg_replace('/dbname=[^;]+/','dbname='.$database,$base):rtrim($base,';').';dbname='.$database;
$pdo=race_connect($dsn);$workers=[];
try{
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL,role VARCHAR(20) NOT NULL) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO users VALUES(1,1,'admin'),(2,1,'user'),(3,1,'user')");
    vp3_hardware_store_install_v1($pdo);
    race_call($pdo,1,'settings_save',['expected_revision'=>1,'settings'=>['checkout_enabled'=>true,'currency'=>'usd','allowed_countries'=>['US'],'shipping_cents'=>0,'tax_mode'=>'no_tax','terms'=>'Disposable concurrency fixture only.']]);
    $product=['id'=>'cd000000-0000-4000-8000-000000000001','sku'=>'RACE-LAST-UNIT','kind'=>'manufactured','kit_id'=>'','title'=>'Last unit fixture','description'=>'Disposable test product.','status'=>'published','availability'=>'in_stock','price_cents'=>12000,'stock_on_hand'=>1,'bom'=>[],'lead_time'=>'','ready'=>true,'hardware_revision'=>'A','image_url'=>''];
    race_call($pdo,1,'product_save',['expected_revision'=>0,'product'=>$product]);
    $shipping=['name'=>'Race Buyer','line1'=>'1 Test Way','line2'=>'','city'=>'Phoenix','region'=>'AZ','postal_code'=>'85001','country'=>'US'];$inputs=[];
    foreach([2,3] as $owner){
        race_call($pdo,$owner,'cart_set',['expected_revision'=>0,'items'=>[['product_id'=>$product['id'],'quantity'=>1]]]);
        $email='buyer'.$owner.'@example.test';$review=race_call($pdo,$owner,'cart_review',['shipping'=>$shipping,'email'=>$email])['review'];
        if($review['checkout_kind']!=='purchase')throw new RuntimeException('The last-unit race requires a physical reservation.');
        $inputs[$owner]=['request_id'=>vp3_hardware_store_uuid_v1(),'cart_revision'=>1,'review_hash'=>$review['hash'],'shipping'=>$shipping,'email'=>$email,'terms_accepted'=>true];
    }
    // Hold the winning reservation open while both other connections reach their writes.
    $pdo->beginTransaction();$winner=vp3_hardware_store_prepare_order_v1($pdo,race_user(2),$inputs[2]);
    foreach(['buyer'=>$inputs[3],'admin'=>['expected_revision'=>1,'product'=>array_replace($product,['stock_on_hand'=>8])]] as $mode=>$input){
        $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'worker',$dsn,$mode,base64_encode(json_encode($input,JSON_THROW_ON_ERROR))],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Could not start concurrent database worker.');
        fclose($pipes[0]);stream_set_timeout($pipes[1],10);stream_set_timeout($pipes[2],10);
        if(trim((string)fgets($pipes[1]))!=='STARTED')throw new RuntimeException('Concurrent worker did not initialize.');
        $workers[$mode]=[$process,$pipes];
    }
    // Keep the locks briefly so this is an actual overlap, not two serial writes.
    usleep(250000);
    foreach($workers as [$process])if(!proc_get_status($process)['running'])throw new RuntimeException('Worker unexpectedly completed before the reservation committed.');
    $pdo->commit();$results=[];
    foreach($workers as $mode=>[$process,$pipes]){
        $output=trim((string)stream_get_contents($pipes[1]));$errors=(string)stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
        if($exit!==0||$errors!=='')throw new RuntimeException('Concurrent worker failed.');
        $result=json_decode($output,true,16,JSON_THROW_ON_ERROR);$results[$mode]=$result;
        if(($result['status']??'')!=='rejected'||($result['code']??0)!==409||($result['elapsed']??0)<0.15)throw new RuntimeException('The '.$mode.' write did not wait and reject its stale state: '.json_encode($result,JSON_THROW_ON_ERROR));
    }
    $workers=[];$row=vp3_hardware_store_product_row_v1($pdo,$product['id']);
    if((int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_store_orders_v1')->fetchColumn()!==1||(int)$row['stock_reserved']!==1||(int)$row['stock_on_hand']!==1||(int)$row['revision']!==2)throw new RuntimeException('A concurrent checkout oversold inventory or a stale editor overwrote it.');
    vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$winner):void{vp3_hardware_store_consume_stock_v1($pdo,$winner);vp3_hardware_store_consume_stock_v1($pdo,$winner);});
    $row=vp3_hardware_store_product_row_v1($pdo,$product['id']);if((int)$row['stock_on_hand']!==0||(int)$row['stock_reserved']!==0)throw new RuntimeException('The one winning reservation was not consumed exactly once.');
    echo 'HARDWARE_STORE_CONCURRENCY_V1=PASS buyers=2 orders=1 stale_admin_rejected=1 stock_remaining=0'.PHP_EOL;
}finally{
    if($pdo->inTransaction())$pdo->rollBack();
    foreach($workers as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process))proc_close($process);}
    $pdo=null;$adminConnection->exec('DROP DATABASE IF EXISTS '.$database);
}
