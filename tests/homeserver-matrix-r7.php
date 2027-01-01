<?php
declare(strict_types=1);
// Disposable loopback DB only. The harness supplies synthetic credentials over a pipe.
if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args','1');
function demand(bool $ok,string $check): void {
    if (!$ok) throw new LogicException($check);
}
function db(): PDO {return $GLOBALS['pdo'];}
function url(string $path): string {return '/fixture'.$path;}
function receive(): array {
    return json_decode((string)fgets(STDIN),true,64,JSON_THROW_ON_ERROR);
}
function send_response(array $reply): void {
    fwrite(STDOUT,json_encode($reply,JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
}
$dsn=getenv('VP3_CONNECTION_MYSQL_DSN')?:'';
demand((bool)preg_match('/\Amysql:host=127\.0\.0\.1;port=[0-9]{1,5};(?:dbname=[a-zA-Z0-9_]+;)?charset=utf8mb4(?:;dbname=[a-zA-Z0-9_]+)?\z/', $dsn),'local MySQL fixture required');
$pdo=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER'),getenv('VP3_CONNECTION_MYSQL_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$version=(string)$pdo->query('SELECT VERSION()')->fetchColumn();
$comment=(string)$pdo->query('SELECT @@version_comment')->fetchColumn();
$engine=match(true){
    stripos($version,'MariaDB')!==false=>'mariadb',
    stripos($comment,'MySQL')!==false=>'mysql',
    default=>throw new LogicException('Unrecognized MySQL-compatible server')
};
demand(preg_match('/^[0-9]+[.][0-9]+[.][0-9]+/',$version,$parts)===1,'database version');
$connection=receive();
demand($engine===$connection['engine'],'unexpected database engine');
$name=$connection['database'];
demand((bool)preg_match('/\Ahs6_[a-f0-9]{24}\z/',$name),'isolated schema');
demand(in_array(basename(getcwd()),['c0','c1'],true)
    && str_starts_with(basename(dirname(getcwd())),'r7-combination-'),'isolated checkout');
$current=basename(getcwd())==='c1';
demand($connection['init']===!$current,'wrong source slot');
define('STONEFELLOW_ROOT',dirname(getcwd()));
foreach(['homeserver-vp3','homeserver-https-relay-v1300','homeserver-model-inventory-v1',
          'ddd-connections-v1','phone-push-events-v1'] as $module)require_once "includes/$module.php";
$sessionToken=$connection['session'];
$bearer=$connection['app'];
$device=$connection['device'];
if($connection['init']){
    $pdo->exec("CREATE DATABASE $name");
    register_shutdown_function(static fn()=>$GLOBALS['pdo']->exec("DROP DATABASE $name"));
    $pdo->exec("USE $name");
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INT NOT NULL) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO users VALUES(1,1)');
    homeserver_https_v1300_ensure_schema($pdo);
    $pdo->prepare("INSERT INTO homeserver_connections(user_id,device_id,status,homeserver_token_enc)
        VALUES(1,?,'paired',?)")->execute([$device,homeserver_vp3_encrypt($bearer)]);
    $pdo->prepare("INSERT INTO homeserver_https_sessions(user_id,device_id,status,session_token_hash,last_seen_at)
        VALUES(1,?,'active',?,UTC_TIMESTAMP())")->execute([$device,hash('sha256',$sessionToken)]);
}else{
    $pdo->exec("USE $name");
    require_once 'includes/homeserver-model-rollback-r7.php';
    demand(!HomeServerModelRollbackR7::ready($pdo),'absent guard must block rollback');
}
send_response(['engine'=>$engine,'version'=>$parts[0]]);
while (($line=fgets(STDIN))!==false) {
    $op=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    $session=homeserver_https_v1300_authenticate($sessionToken,$device);
    if($op['command']==='guard'){
        demand($current&&!HomeServerModelRollbackR7::ready($pdo),'guard should initially be absent');
        $count=HomeServerModelRollbackR7::install($pdo);
        demand(HomeServerModelRollbackR7::ready($pdo)&&HomeServerModelRollbackR7::install($pdo)===0,'verified, repeatable migration');
        send_response(['wrapped'=>$count]);
    }elseif($op['command']==='poll'){
        $reply=homeserver_https_v1300_poll($session,$op['body']);
        foreach($reply['requests'] as $r)demand($r['bearer_token']===$bearer,'saved bearer');
        send_response($reply);
    }elseif($op['command']==='choices'){
        $raw=$op['inventory'];
        $view=vp3_homeserver_model_inventory_v1($raw);
        $choices=vp3_chat_local_choices_v1($session,$view,$raw['chat_selection_v1']??null);
        if ($choices) $saved=array_column($choices,'proof','model');
        send_response(['offered'=>array_column($choices??[],'model')]);
    }elseif($op['command']==='proof'){
        send_response(['proof'=>$saved['second:b']]);
    }elseif($op['command']==='cross_proof'){
        try{
            homeserver_https_v1300_queue(1,'agent.chat',['chat_model_v1'=>'second:b','_inventory_proof'=>$op['proof']]);
            throw new LogicException('accepted stale proof');
        }catch(RuntimeException $error){
            demand($error->getCode()===409,'choice refresh required');
        }
        send_response(['rejected'=>true]);
    }elseif($op['command']==='queue'){
        $payload=$op['payload'];
        if(isset($payload['chat_model_v1'])){
            $payload['_inventory_proof']=$saved[$payload['chat_model_v1']]??throw new LogicException('No prior model choice');
        }
        $id=homeserver_https_v1300_queue(1,$op['operation'],$payload,$op['transient']??false);
        send_response(['id'=>$id]);
    }elseif($op['command']==='refusal'){
        $q=$pdo->prepare('SELECT status,response_status,transient_context,payload_json FROM homeserver_https_requests
            WHERE public_id=? AND user_id=1 AND device_id=?');
        $q->execute([$op['id'],$device]);
        $row=$q->fetch();
        demand($row&&$row['status']==='failed'&&(int)$row['response_status']===$op['status'],'explicit refusal');
        demand((bool)$row['transient_context']===$op['transient'],'inference scope');
        if($op['transient']){
            demand($row['payload_json']==='{}','transient input scrubbed');
            try{
                homeserver_https_v1300_wait_transient($op['id'],1,$session,2000);
                throw new LogicException('unexpected transient response');
            }catch(RuntimeException $error){
                demand($error->getCode()===$op['status'],'transient failure');
            }
            $q->execute([$op['id'],$device]);
            demand(!$q->fetch(),'transient receipt scrubbed');
        }
        send_response(['refused'=>true]);
    }elseif($op['command']==='result'){
        $id=$op['id'];
        $q=$pdo->prepare("SELECT status FROM homeserver_https_requests WHERE public_id=?");
        $q->execute([$id]);
        $status=$q->fetchColumn();
        if($status==='expired'){
            send_response(['status'=>$status]);
            continue;
        }
        $result=homeserver_https_v1300_wait($id,2000);
        if(isset($result['items'])){
            demand(array_column($result['items'],'content','memory_key')['r7']==='confirmed','saved record');
        }else{
            demand(($result['reply']??null)==='synthetic-private-result','chat reply');
            if($op['exact']&&$current){
                require_once 'includes/homeserver-executor-r7.php';
                $proof=homeserver_executor_r7_receipt($result,['provider'=>'ollama','model'=>'second:b']);
                demand($proof['usage']['total_tokens']===10,'usage');
            }
        }
        send_response(['status'=>$status]);
    }elseif($op['command']==='status'){
        $ddd=vp3_ddd_home_v1($pdo,1);
        $other=vp3_ddd_home_v1($pdo,2);
        demand($ddd['connected']&&!$other['connected'],'owner-only status');
        if($current){
            demand($ddd['saved']&&!$other['saved'],'owner-only saved status');
            demand($ddd['gnm']==='','no stale package claim');
        }
        demand($ddd['brain']===$op['inventory']&&$ddd['inventory']===$op['inventory'],'optional inventory');
        $rows=$pdo->query("SELECT user_id,device_id,status,homeserver_token_enc FROM homeserver_connections")->fetchAll();
        demand(count($rows)===1&&(int)$rows[0]['user_id']===1&&$rows[0]['device_id']===$device
            &&$rows[0]['status']==='paired'&&homeserver_vp3_decrypt($rows[0]['homeserver_token_enc'],true)===$bearer,
            'retained connection');
        $caption=['title'=>vp3_phone_push_caption_v1('Test',40),'body'=>vp3_phone_push_caption_v1('Ready',160)];
        if($current){
            demand(vp3_cloud_wire_caption_r7(['activity_preview'=>$caption,'chat_storage'=>'home'])===null,'private caption');
            $caption=vp3_cloud_wire_caption_r7(['activity_preview'=>$caption]);
        }
        send_response(['state'=>$ddd['state'],'caption'=>$caption]);
    }else throw new LogicException('Unknown fixture action');
}
