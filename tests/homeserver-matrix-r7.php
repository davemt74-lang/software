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
demand((bool)preg_match('/^mysql:host=127\.0\.0\.1;/', $dsn),'local MySQL fixture required');
$pdo=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER'),getenv('VP3_CONNECTION_MYSQL_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$connection=receive();
$name=$connection['database'];
demand((bool)preg_match('/\Ahs6_[a-f0-9]{24}\z/',$name),'isolated schema');
demand(in_array(basename(getcwd()),['c0','c1'],true)
    && str_starts_with(basename(dirname(getcwd())),'r7-combination-'),'isolated checkout');
define('STONEFELLOW_ROOT',dirname(getcwd()));
foreach(['homeserver-vp3','homeserver-https-relay-v1300','homeserver-model-inventory-v1',
          'ddd-connections-v1','private-alert-policy-r7'] as $module)require_once "includes/$module.php";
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
    demand(HomeServerModelRollbackR7::install($pdo)===0&&HomeServerModelRollbackR7::ready($pdo),'installed queue guard');
}
$session=homeserver_https_v1300_authenticate($sessionToken,$device);
send_response(['ready'=>true]);
while (($line=fgets(STDIN))!==false) {
    $op=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    if($op['command']==='poll'){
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
            if($op['exact']&&is_file('includes/homeserver-executor-r7.php')){
                require_once 'includes/homeserver-executor-r7.php';
                $proof=homeserver_executor_r7_receipt($result,['provider'=>'ollama','model'=>'second:b']);
                demand($proof['usage']['total_tokens']===10,'usage');
            }
        }
        send_response(['status'=>$status]);
    }elseif($op['command']==='status'){
        $ddd=vp3_ddd_home_v1($pdo,1);
        demand($ddd['saved']&&$ddd['connected']&&!vp3_ddd_home_v1($pdo,2)['saved'],'saved owner');
        demand($ddd['brain']===$op['inventory']&&$ddd['inventory']===$op['inventory'],'optional inventory');
        demand(($ddd['gnm']??'')==='','no stale model claim');
        demand((int)$pdo->query("SELECT COUNT(*) FROM homeserver_connections WHERE status='paired'")->fetchColumn()===1,'one saved connection');
        demand(vp3_cloud_wire_caption_r7(['activity_preview'=>['title'=>'Test','body'=>'private'],'chat_storage'=>'home'])===null,'private caption');
        $caption=vp3_cloud_wire_caption_r7(['activity_preview'=>['title'=>'Test','body'=>'Ready']]);
        send_response(['state'=>$ddd['state'],'caption'=>$caption,'saved'=>$ddd['saved']]);
    }else throw new LogicException('Unknown fixture action');
}
