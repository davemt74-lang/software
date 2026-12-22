<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/agent-commerce-v800.php';
require_once dirname(__DIR__).'/includes/profile-commerce-refund-requests-v1100.php';

$dsn=getenv('VP3_TEST_MYSQL_DSN')?:'';
if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('A disposable native MySQL server is required.');
$db=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASS')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$name='vp3_refund_'.bin2hex(random_bytes(6));
$db->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try{
    $db->exec("USE $name");
    $db->exec('CREATE TABLE agent_commerce_orders_v800(id BIGINT PRIMARY KEY,owner_user_id BIGINT,metadata_json LONGTEXT,created_at DATETIME)');
    $db->exec('CREATE TABLE agent_commerce_order_items_v800(id BIGINT PRIMARY KEY,order_id BIGINT)');
    $db->exec("INSERT INTO agent_commerce_orders_v800 VALUES(7,1,'broken metadata',CURRENT_TIMESTAMP)");
    $insert=$db->prepare('INSERT INTO agent_commerce_orders_v800 VALUES(?,?,?,?)');
    $request=static fn(int $id,string $status,string $time)=>json_encode(['source'=>'profile_commerce_v900','customer_refund_request'=>[
        'request_id'=>str_pad((string)$id,32,'0',STR_PAD_LEFT),'requested_at'=>$time,'status'=>$status]],JSON_THROW_ON_ERROR);
    foreach([[1,1,'pending',3],[2,1,'declined',4],[3,2,'pending',5],[4,1,'seller_refund_submitted',1],[5,1,'pending',2]] as [$id,$owner,$status,$day]){
        $insert->execute([$id,$owner,$request($id,$status,'2026-12-0'.$day.'T00:00:00+00:00'),"2024-01-0$id 00:00:00"]);
    }
    $db->exec('INSERT INTO agent_commerce_order_items_v800 VALUES(11,1)');
    $read=profile_commerce_refund_requests_for_owner_v1100($db,1,2);
    if(array_map('intval',array_column($read,'id'))!==[2,1]||(int)$read[1]['items'][0]['id']!==11)throw new RuntimeException('Seller list order changed');
    $first=profile_commerce_request_page_v1100($db,1,2,0,true);
    $last=profile_commerce_request_page_v1100($db,1,2,2,true);
    if(array_map('intval',array_column([...$first,...$last],'id'))!==[1,5,4])throw new RuntimeException('Open request coverage changed');
    echo "GROUP_E_REFUND_MYSQL_V5=PASS\n";
}finally{$db->exec("DROP DATABASE $name");}
