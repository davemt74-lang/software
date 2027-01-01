<?php
declare(strict_types=1);
require_once __DIR__.'/homeserver-https-relay-v1300.php';
require_once __DIR__.'/homeserver-executor-r7.php';

/** Bind live registry evidence to this exact session. Never promote a UI cache or mint credentials. */
function homeserver_worker_r7_session(int $uid,array $session): string
{
    if((int)($session['user_id']??0)!==$uid||!homeserver_https_v1300_transient_session($session,homeserver_https_v1300_session($uid)))
        throw new RuntimeException('Saved HomeServer connection changed.',403);
    return homeserver_worker_grant_r7($session);
}

function homeserver_worker_r7_registry(int $uid,array $session): array
{
    $grant=homeserver_worker_r7_session($uid,$session);
    // Do not let an executor probe initialize a missing installation key.
    try{
        $connection=homeserver_vp3_connection($uid,true);
        if(($connection['device_id']??null)!==$session['device_id']||($connection['status']??null)!=='paired'
            ||!empty($connection['relay_token_enc'])
            ||strlen(homeserver_vp3_decrypt($connection['homeserver_token_enc']??'',true))<20)
            return homeserver_capability_v033_empty('homeserver_credentials_unavailable');
    }catch(Throwable){
        return homeserver_capability_v033_empty('homeserver_credentials_unavailable');
    }
    $raw=homeserver_https_v1300_remote_operation($uid,'capability.registry');
    if(empty($raw['registry_version'])||($raw['app']['key']??'')!=='vp3'
       ||!in_array('agent.chat',$raw['app']['permissions']??[],true))
        return homeserver_capability_v033_empty('worker_permission_unavailable');
    homeserver_worker_r7_session($uid,$session);
    $registry=homeserver_capability_v033_normalize($raw);
    $registry['worker_grant_r7']=$grant;
    $registry['device_id']=$session['device_id'];
    return $registry;
}

function homeserver_worker_r7_id(int $uid,array $claim): string
{
    return hash('sha256','vp3.worker.r7|'.$uid.'|'.(int)$claim['run_id'].'|'.(int)$claim['action']['id']);
}

/** A delayed or malformed response cannot authorize a second dispatch. */
function homeserver_worker_r7_public(array $result): array
{
    $state=$result['state']??null;
    if(!in_array($state,['accepted','running','awaiting_approval','completed','unresolved','unavailable','cancelled','expired'],true))
        throw new RuntimeException('Unverified worker state.',409);
    $safe=['state'=>$state,'executor'=>'homeserver'];
    foreach(['operation_id','source_revision','grant_revision'] as $key){
        $value=$result[$key]??null;
        if(!is_string($value)||!preg_match('/\A[0-9a-f]{64}\z/D',$value))throw new RuntimeException('Invalid worker identity.',409);
        $safe[$key]=$value;
    }
    if(($result['executor']??null)!=='homeserver')throw new RuntimeException('Wrong executor.',409);
    if($state==='accepted'&&isset($result['pause_reason'])){
        $safe['pause_reason']=$result['pause_reason']==='recovery_active'?'recovery_active':'resource_limit';
    }
    if($state==='completed')$safe+=homeserver_executor_r7_receipt($result,['provider'=>'ollama','model'=>null]);
    return $safe;
}

function homeserver_worker_r7_action_revision(array $action): string
{
    return hash('sha256',json_encode([(string)($action['capability_key']??''),
        (string)($action['label']??''),(string)($action['summary']??'')],JSON_THROW_ON_ERROR));
}

/** Validate the original live claim at the actual poll, including a delayed poll after cancellation.
 *  A fingerprint (never the lease secret) stays in Cloud. Neither is sent to the machine. */
function homeserver_worker_r7_claim_live(PDO $pdo,array $session,array $envelope,?array &$live=null): bool
{
    $live=null;
    $uid=(int)$session['user_id'];
    $id=$envelope['_claim_r7']??null;
    if(!is_array($id)||!is_int($id['run_id']??null)||!is_int($id['action_id']??null)
        ||!is_string($id['lease']??null)||!$pdo->inTransaction())return false;
    $s=$pdo->prepare("SELECT r.lease_token,r.lease_owner,r.capability_key AS run_capability,a.capability_key,a.label,a.summary,a.attempt_count
        FROM agent_workflow_runs r INNER JOIN agent_workflow_actions a
        ON a.id=r.current_action_id AND a.run_id=r.id AND a.owner_user_id=r.owner_user_id
        WHERE r.owner_user_id=? AND r.id=? AND a.id=?
        AND r.status='executing' AND a.status='executing' AND r.lease_expires_at>UTC_TIMESTAMP()
        AND a.execution_target='homeserver' AND r.execution_target='homeserver' AND r.cancelled_at IS NULL
        AND ((r.requires_approval=0 AND a.requires_approval=0) OR r.approval_status='approved') FOR UPDATE");
    $s->execute([$uid,$id['run_id'],$id['action_id']]);
    $row=$s->fetch(PDO::FETCH_ASSOC);
    if(!$row)return false;
    $expected=homeserver_worker_r7_id($uid,['run_id'=>$id['run_id'],'action'=>['id'=>$id['action_id']]]);
    $valid=hash_equals($expected,(string)($envelope['operation_id']??''))
        &&hash_equals(hash('sha256',(string)$row['lease_token']),$id['lease'])
        &&homeserver_worker_r7_action_revision($row)===($id['action_revision']??null)
        &&$row['lease_owner']==='homeserver:u'.$uid.':'.substr(hash('sha256',$session['device_id']),0,20)
        &&$row['capability_key']===($envelope['capability']??null)
        &&$row['run_capability']===$row['capability_key']
        &&(int)$row['attempt_count']===($envelope['attempt']??null);
    if(!$valid)return false;
    try{
        $choice=homeserver_executor_r7_job($pdo,$uid,$id['run_id'],true)??['provider'=>'ollama','model'=>null];
    }catch(Throwable){return false;}
    if(($id['execution_revision']??null)!==hash('sha256',json_encode($choice,JSON_THROW_ON_ERROR)))return false;
    unset($row['lease_token'],$row['lease_owner']);
    $live=$row+['execution_r7'=>$choice];
    return true;
}

/** Bound Cloud coordination to the current job lease. Windows owns the local result. */
function homeserver_worker_r7_exchange(PDO $pdo,array $user,array $worker,array $claim,array $session,
    string $instruction,?object $specialist,?array $requested=null): array
{
    $uid=(int)$user['id'];
    $request=homeserver_executor_r7_request($requested??['provider'=>'ollama','model'=>null]);
    $operation=homeserver_worker_r7_id($uid,$claim);
    $capability=(string)$claim['authorization']['capability_key'];
    $source=homeserver_worker_source_r7($capability,$request,$instruction);
    $grant=homeserver_worker_r7_session($uid,$session);
    if(!hash_equals((string)($worker['worker_grant_r7']??''),$grant))
        throw new RuntimeException('Worker authority changed.',403);
    $attempt=(int)$claim['action']['attempt_count'];
    $expiry=time()+105;
    $base=['operation_id'=>$operation,'source_revision'=>$source,'grant_revision'=>$grant,'capability'=>$capability];
    // A recovered lease can ask for the original result. It never resubmits a possibly effective task.
    $submit=$attempt===1;
    $last='unresolved';
    $end=hrtime(true)+85_000_000_000;
    do {
        $specialist?->assertCurrent();
        $auth=agent_worker_runtime_authorize_claim_v1910($pdo,$user,$worker,$claim);
        if(empty($auth['authorized'])||$auth['capability_key']!==$capability)throw new RuntimeException('Claim changed.',403);
        homeserver_worker_r7_session($uid,$session);
        $op=$submit?'worker.submit':'worker.status';
        $body=$base+['attempt'=>$attempt,'expires_at'=>$expiry];
        if($submit)$body+=['instruction'=>$instruction,'execution_r7'=>$request];
        $body['_claim_r7']=['run_id'=>(int)$claim['run_id'],'action_id'=>(int)$claim['action']['id'],
            'action_revision'=>homeserver_worker_r7_action_revision($claim['action']),
            'execution_revision'=>hash('sha256',json_encode($request,JSON_THROW_ON_ERROR)),
            'lease'=>hash('sha256',$claim['lease_token'])];
        $body['proof']=homeserver_worker_proof_r7($op,$body,$session);
        $submit=false;
        try{
            $id=homeserver_https_v1300_queue($uid,$op,$body);
            $response=homeserver_https_v1300_wait($id,12000);
        }catch(Throwable $error){
            if($error->getCode()===403||$error->getCode()===409)throw $error;
            // No new dispatch after timeout. Look up exactly this logical operation once.
            if($op==='worker.submit')continue;
            break;
        }
        $answer=homeserver_worker_r7_public($response);
        foreach(['operation_id','source_revision','grant_revision'] as $key){
            if(!hash_equals($base[$key],$answer[$key]))throw new RuntimeException('Mismatched worker result.',409);
        }
        $specialist?->assertCurrent();
        homeserver_worker_r7_session($uid,$session);
        $auth=agent_worker_runtime_authorize_claim_v1910($pdo,$user,$worker,$claim);
        if(empty($auth['authorized'])||$auth['capability_key']!==$capability)throw new RuntimeException('Claim changed.',403);
        $last=$answer['state'];
        if($last==='completed')homeserver_executor_r7_receipt($answer,$request);
        if(!in_array($last,['accepted','running'],true))return $answer;
        $progress=match($answer['pause_reason']??''){
            'recovery_active'=>'Waiting for HomeServer recovery',
            'resource_limit'=>'Waiting for HomeServer capacity',
            default=>$last==='accepted'?'HomeServer accepted the action':'HomeServer is processing the action',
        };
        if(!agent_worker_runtime_heartbeat_v1910($pdo,$user,$claim,$last==='accepted'?25:55,$progress,
            VP3_AGENT_WORKER_HOMESERVER_LEASE_SECONDS_V1910))throw new RuntimeException('Worker lease lost.',409);
        usleep(350000);
    }while(hrtime(true)<$end&&time()<$expiry);
    return $base+['state'=>$last,'executor'=>'homeserver'];
}
