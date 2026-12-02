<?php
declare(strict_types=1);

// Independent native concurrency qualification. Real owner locks, watch leases,
// request revisions and carrier reservations; the provider transports stay fake.
$child=($argv[1]??'')==='child';$input=null;
if($child){
    $path=$argv[2]??'';
    if(!str_starts_with($path,sys_get_temp_dir().'/vp3-github-owner-call-')||!str_ends_with($path,'/private/race.json'))
        throw new RuntimeException('Isolated native race input required.');
    $input=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    define('STONEFELLOW_ROOT',$input['root']);
}
require __DIR__.'/fixtures/agent-github-owner-call-v1.php';

if($child){
    if(!preg_match('/\Amysql:.*;dbname=vp3_github_calls_[a-f0-9]{10}\z/D',(string)$input['dsn']))
        throw new RuntimeException('Disposable native database required.');
    $pdo=new GocPDO($input['dsn'],$input['user'],$input['password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $GLOBALS['gocPdo']=$pdo;$GLOBALS['gocHttpReads']=[];$GLOBALS['gocCarrierCalls']=0;$GLOBALS['gocRecordingCalls']=0;
    $GLOBALS['gocDenied']=[];$GLOBALS['gocParticipant']=null;$GLOBALS['gocSourceState']='failure';
    $GLOBALS['gocHead']=str_repeat('a',40);$GLOBALS['gocProviderStatus']=200;
    goc_session(null);goc_load_adapter();
    $f=['pdo'=>$pdo,'now'=>(int)$input['now'],'request'=>goc_request($input['request'])];$mode=$argv[3]??'';
    $connection=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $original=$f['request']['revision'];
    if(in_array($mode,['hold_verified','crash_reserved'],true)){
        $pdo->afterCommit=static function(GocPDO $pdo)use($f,$mode,$connection,$original):void{
            $r=goc_request($f['request']['id']);
            if($mode==='crash_reserved'){
                $q=$pdo->prepare("SELECT state FROM phone_operator_carrier_attempts_v1 WHERE owner_user_id=1 AND event_id=? AND start_epoch=?");
                $q->execute([(int)$r['event_id'],(int)$r['start_epoch']]);$state=$q->fetchColumn();$q->closeCursor();
                if($state!=='submitting')return;
                echo json_encode(['phase'=>'reserved','connection'=>$connection,'request_state'=>$r['state']])."\n";flush();
                // The real reservation has committed; no carrier code has run.
                exit(0);
            }
            if($r['state']!=='prepared'||hash_equals($r['revision'],$original))return;
            $pdo->afterCommit=null;
            // Hold the exact owner primary record after the first verified proof.
            // The contender must enter the same production owner fence before it
            // can refresh a second proof or consume this request.
            $pdo->beginTransaction();$pdo->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
            echo json_encode(['phase'=>'verified_locked','connection'=>$connection])."\n";flush();
            if(trim((string)fgets(STDIN))!=='release')throw new RuntimeException('Missing native release signal.');
            $pdo->commit();
        };
    }else{echo json_encode(['phase'=>'ready','connection'=>$connection])."\n";flush();}
    $result=goc_dispatch($f,static function(array $plan)use($input):array{
        if(file_put_contents($input['root'].'/private/carrier.log',"entered\n",FILE_APPEND|LOCK_EX)===false)
            throw new RuntimeException('Cannot record fixture carrier entry.');
        return goc_accept($plan);
    });
    echo json_encode(['phase'=>'finished','result'=>$result,'carrier_calls'=>$GLOBALS['gocCarrierCalls']],JSON_THROW_ON_ERROR)."\n";
    exit;
}

function gocr_ineligible(callable $read):bool
{
    try{return ($read()['reason']??'')!=='eligible';}
    catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1020)throw $error;return true;}
}
function gocr_child(string $path,string $mode):array
{
    $process=proc_open([PHP_BINARY,__FILE__,'child',$path,$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot start native GitHub call contender.');
    stream_set_timeout($pipes[1],15);stream_set_blocking($pipes[2],false);return [$process,$pipes];
}
function gocr_message(array $process):array
{
    $line=fgets($process[1][1]);$message=is_string($line)?json_decode($line,true):null;
    if(!is_array($message))throw new RuntimeException('Missing native contender handshake: '.stream_get_contents($process[1][2]));
    return $message;
}
function gocr_cleanup(array $children):void
{
    foreach($children as [$process,$pipes]){
        $status=proc_get_status($process);if($status['running'])proc_terminate($process);
        foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
        proc_close($process);
    }
}
function gocr_input(array $f):string
{
    $n=$GLOBALS['gocNative'];$path=STONEFELLOW_ROOT.'/private/race.json';
    file_put_contents($path,json_encode(['root'=>STONEFELLOW_ROOT,'dsn'=>$n['dsn'],'user'=>$n['user'],'password'=>$n['password'],
        'request'=>$f['request']['id'],'now'=>$f['now']],JSON_THROW_ON_ERROR));chmod($path,0600);
    file_put_contents(STONEFELLOW_ROOT.'/private/carrier.log','');return $path;
}
function gocr_owner_wait(PDO $pdo,int $requester,int $blocker):bool
{
    $maria=str_contains((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB');
    $database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $q=$pdo->prepare($maria?"SELECT 1 FROM information_schema.innodb_lock_waits w
        JOIN information_schema.innodb_trx requester ON requester.trx_id=w.requesting_trx_id
        JOIN information_schema.innodb_trx blocker ON blocker.trx_id=w.blocking_trx_id
        JOIN information_schema.innodb_locks requested ON requested.lock_id=w.requested_lock_id
        WHERE requester.trx_mysql_thread_id=? AND blocker.trx_mysql_thread_id=?
          AND requester.trx_state='LOCK WAIT' AND requested.lock_table=?
          AND requested.lock_index='PRIMARY' AND requested.lock_type='RECORD' AND requested.lock_data='1' LIMIT 1"
        :"SELECT 1 FROM performance_schema.data_lock_waits w
        JOIN performance_schema.threads requester ON requester.THREAD_ID=w.REQUESTING_THREAD_ID
        JOIN performance_schema.threads blocker ON blocker.THREAD_ID=w.BLOCKING_THREAD_ID
        JOIN performance_schema.data_locks requested ON requested.ENGINE=w.ENGINE AND requested.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
        WHERE requester.PROCESSLIST_ID=? AND blocker.PROCESSLIST_ID=? AND requested.OBJECT_SCHEMA=?
          AND requested.OBJECT_NAME='users' AND requested.INDEX_NAME='PRIMARY' AND requested.LOCK_TYPE='RECORD'
          AND requested.LOCK_STATUS='WAITING' AND requested.LOCK_DATA='1' LIMIT 1");
    $end=hrtime(true)+5_000_000_000;
    do{
        $q->execute([$requester,$blocker,$maria?'`'.$database.'`.`users`':$database]);$waiting=$q->fetchColumn()!==false;$q->closeCursor();
        if($waiting)return true;
        // MariaDB's information_schema snapshots require >100ms without another
        // read; MySQL 8's performance_schema edge is live. This is observability,
        // never evidence based only on a sleeping or still-running child.
        usleep($maria?150000:10000);
    }while(hrtime(true)<$end);
    return false;
}

$f=goc_scenario();$pdo=$f['pdo'];
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'){
    echo "AGENT_GITHUB_OWNER_CALL_RACE_V1=SKIP (native MySQL/MariaDB required)\n";exit;
}

// Current locking reads must override a caller's earlier repeatable-read view.
$peer=new PDO($GLOBALS['gocNative']['dsn'],$GLOBALS['gocNative']['user'],$GLOBALS['gocNative']['password'],[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
// An unchanged snapshot remains eligible: rejecting every older transaction is
// not evidence that the individual authority and occupancy reads are current.
$occurrence=goc_occurrence($f['request']);
$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
try{
    $pdo->query('SELECT * FROM users WHERE id=1')->fetch();
    goc_check((vp3_operator_owner_github_plan_v1($pdo,$occurrence,$f['now'])['reason']??'')==='eligible',
        'An unchanged native request stays eligible inside an established repeatable-read snapshot');
}finally{if($pdo->inTransaction())$pdo->rollBack();}
$mutations=[
    'owner disabled'=>"UPDATE users SET is_active=0 WHERE id=1",
    'owner password changed'=>"UPDATE users SET password_hash='peer-changed' WHERE id=1",
    'owner phone changed'=>"UPDATE phone_operator_owner_preferences_v1 SET phone_revision=phone_revision+1 WHERE owner_user_id=1",
    'Agent became Profile'=>"UPDATE user_agents SET is_profile_agent=1 WHERE id=7",
    'exact Chat owner changed'=>"UPDATE chat_conversations SET user_id=3 WHERE id=11",
    'grant revoked'=>"UPDATE agent_connections_v1 SET read_enabled=0 WHERE owner_user_id=1",
    'policy disabled'=>"UPDATE agent_github_escalation_policies_v1 SET enabled=0 WHERE owner_user_id=1",
    'watch paused'=>"UPDATE agent_github_watches_v1 SET status='paused' WHERE owner_user_id=1",
    'Calendar purpose changed'=>"UPDATE user_calendar_events SET description='Peer changed the purpose' WHERE owner_user_id=1",
    'recipient opted out'=>"INSERT INTO phone_operator_recipient_optouts_v1(owner_user_id,destination_hash,withdrawn_epoch) VALUES(1,'".hash('sha256','+16025550100')."',1)",
    'phone voice entitlement revoked'=>"UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='phone.voice'",
    'phone number entitlement revoked'=>"UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='phone.numbers'",
    'new Calendar conflict'=>static function(PDO $peer,array $f):void{
        $q=$peer->prepare('SELECT * FROM user_calendar_events WHERE id=?');$q->execute([(int)$f['request']['event_id']]);$event=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        unset($event['id']);$event['title']='Peer Calendar conflict';$event['source_reference']='peer:'.bin2hex(random_bytes(16));
        $peer->prepare('INSERT INTO user_calendar_events('.implode(',',array_keys($event)).') VALUES('.implode(',',array_fill(0,count($event),'?')).')')
            ->execute(array_values($event));
    },
    'new active phone reservation'=>static function(PDO $peer,array $f):void{
        $peer->prepare("INSERT INTO phone_browser_calls_v1(public_id,owner_user_id,agent_id,phone_number_id,phone_e164,peer_e164,direction,state,intent_expires_epoch,created_epoch,updated_epoch) VALUES(?,1,7,1,'+16025550101','+16025550100','outbound','prepared',?,?,?)")
            ->execute([bin2hex(random_bytes(16)),$f['now']+60,$f['now'],$f['now']]);
    },
    'new completed call inside the minimum gap'=>static function(PDO $peer,array $f):void{
        $peer->prepare("INSERT INTO phone_browser_calls_v1(public_id,owner_user_id,agent_id,phone_number_id,phone_e164,peer_e164,direction,state,provider_call_sid,created_epoch,updated_epoch) VALUES(?,1,7,1,'+16025550101','+16025550100','outbound','completed',?,?,?)")
            ->execute([bin2hex(random_bytes(16)),'CA'.bin2hex(random_bytes(16)),$f['now']-1,$f['now']-1]);
    },
];
foreach($mutations as $label=>$mutation){
    $f=goc_scenario();$occurrence=goc_occurrence($f['request']);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
    try{
        $pdo->query('SELECT * FROM users WHERE id=1')->fetch();
        goc_check(($pdo->query('SELECT is_active FROM users WHERE id=1')->fetchColumn())==1,'Fixture establishes its old snapshot for '.$label);
        if(is_string($mutation))$peer->exec($mutation);else $mutation($peer,$f);
        goc_check(gocr_ineligible(static fn():array=>vp3_operator_owner_github_plan_v1($pdo,$occurrence,$f['now'])),
            'Current native admission rejects '.$label.' hidden by an earlier snapshot');
    }finally{if($pdo->inTransaction())$pdo->rollBack();}
}

// The recording commit fence also uses current exact Chat ownership even if a
// caller established a snapshot before the destination changed in another PDO.
$f=goc_scenario();$recorded=goc_recorded($f);$job=$recorded['job'];
$allowed=vp3_phone_recording_authorize_v1($pdo,$job,true);
goc_check((int)$allowed['call']['id']===(int)$recorded['call']['id'],'Native recording authority is valid before the peer Chat transfer');
$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();$denied=false;
try{
    $pdo->query('SELECT user_id FROM chat_conversations WHERE id=11')->fetchColumn();
    $peer->exec('UPDATE chat_conversations SET user_id=3 WHERE id=11');
    try{vp3_phone_recording_lock_authority_v1($pdo,$job,true);}
    catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1020)throw $error;$denied=true;}
    catch(RuntimeException $error){if(!in_array($error->getCode(),[403,409],true))throw $error;$denied=true;}
    goc_check($denied,'Current recording commit authority rejects a peer Chat transfer hidden by an older snapshot');
}finally{if($pdo->inTransaction())$pdo->rollBack();}

// The paid recording fence must preserve a valid unchanged request, then read
// current line and processing permission after a peer revokes either one.
$f=goc_scenario();$recorded=goc_recorded($f);$job=$recorded['job'];
$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
try{
    $pdo->query('SELECT * FROM users WHERE id=1')->fetch();
    $allowed=vp3_phone_recording_lock_authority_v1($pdo,$job,true);
    goc_check((int)$allowed['call']['id']===(int)$recorded['call']['id'],
        'An unchanged paid recording remains authorized inside an established repeatable-read snapshot');
}finally{if($pdo->inTransaction())$pdo->rollBack();}
foreach([
    'line voice permission revoked'=>'UPDATE phone_cloud_numbers_v100 SET voice_enabled=0 WHERE id=1',
    'recording processing policy revoked'=>'UPDATE phone_recording_policies_v1 SET enabled=0,revision=revision+1 WHERE owner_user_id=1 AND agent_id=7',
] as $label=>$sql){
    $f=goc_scenario();$recorded=goc_recorded($f);$job=$recorded['job'];
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();$denied=false;
    try{
        $pdo->query('SELECT * FROM users WHERE id=1')->fetch();$peer->exec($sql);
        try{vp3_phone_recording_lock_authority_v1($pdo,$job,true);}
        catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1020)throw $error;$denied=true;}
        catch(RuntimeException $error){if(!in_array($error->getCode(),[403,409],true))throw $error;$denied=true;}
        goc_check($denied,'Current paid recording authority rejects '.$label.' hidden by an earlier snapshot');
    }finally{if($pdo->inTransaction())$pdo->rollBack();}
}

// Two separate PHP workers reach the actual owner fence. A live SQL wait edge
// proves serialization; final transport and reservation counts prove no redial.
$f=goc_scenario();$path=gocr_input($f);$children=[];
try{
    $children[]=gocr_child($path,'hold_verified');$holder=gocr_message($children[0]);
    goc_check(($holder['phase']??'')==='verified_locked'&&(int)($holder['connection']??0)>0,'First native worker holds the owner fence after fresh verification');
    $children[]=gocr_child($path,'run');$contender=gocr_message($children[1]);
    goc_check(($contender['phase']??'')==='ready'&&(int)($contender['connection']??0)>0,'Second native worker reaches the dispatch boundary');
    goc_check(gocr_owner_wait($pdo,(int)$contender['connection'],(int)$holder['connection']),'The second dispatch is blocked on this holder\'s exact users primary record');
    fwrite($children[0][1][0],"release\n");fflush($children[0][1][0]);
    $one=gocr_message($children[0]);$two=gocr_message($children[1]);
    goc_check(($one['phase']??'')==='finished'&&($two['phase']??'')==='finished','Both real native dispatch workers finish after release');
    goc_check((int)($one['carrier_calls']??0)+(int)($two['carrier_calls']??0)===1
        &&substr_count((string)file_get_contents(STONEFELLOW_ROOT.'/private/carrier.log'),"entered\n")===1,
        'Concurrent fresh proofs enter the carrier exactly once');
    goc_check((int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1 WHERE state='submitted'")->fetchColumn()===1
        &&(int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn()===1
        &&goc_request($f['request']['id'])['state']==='submitted','The winning immutable native attempt and canonical call are unique');
}finally{gocr_cleanup($children);}

// A worker death after a committed reservation is distinguishable from a proved
// pre-transport veto. Recovery cannot assume the external operation did not run.
$f=goc_scenario();$path=gocr_input($f);$children=[];
try{
    $children[]=gocr_child($path,'crash_reserved');$reserved=gocr_message($children[0]);
    goc_check(($reserved['phase']??'')==='reserved'&&($reserved['request_state']??'')==='submitting',
        'The child exits only after the real carrier reservation and request state commit');
    $reads=count($GLOBALS['gocHttpReads']);$before=$GLOBALS['gocCarrierCalls'];
    $first=goc_dispatch($f);vp3_operator_expire_prepared_v1($pdo,$f['now']+601);$later=goc_dispatch($f,null,$f['now']+601);
    goc_check(in_array($first,['submitting','uncertain'],true)&&in_array($later,['submitting','uncertain'],true)
        &&count($GLOBALS['gocHttpReads'])===$reads&&$GLOBALS['gocCarrierCalls']===$before,
        'Crash recovery never repeats provider work or carrier entry for a consumed reservation');
    goc_check((int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===1
        &&(int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn()===0
        &&file_get_contents(STONEFELLOW_ROOT.'/private/carrier.log')==='',
        'A reservation without a returned carrier receipt remains historical uncertainty and has no invented call');
}finally{gocr_cleanup($children);}

echo 'AGENT_GITHUB_OWNER_CALL_RACE_V1=PASS ('.$GLOBALS['gocChecks']." cases; mysql)\n";
