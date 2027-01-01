<?php
declare(strict_types=1);

// The submitter and the relay must sign exactly the same native R7 fields.
function homeserver_worker_grant_r7(array $session): string
{
    return hash_hmac('sha256','worker-r7|'.$session['user_id'].'|'.$session['device_id'],$session['session_token_hash']);
}

function homeserver_worker_proof_r7(string $op,array $body,array $session): string
{
    return hash_hmac('sha256',implode('|',[$op,$body['operation_id'],$body['source_revision'],
        $body['grant_revision'],$body['attempt'],$body['expires_at']]),$session['session_token_hash']);
}

function homeserver_worker_source_r7(string $capability,array $choice,string $instruction): string
{
    return hash('sha256',implode("\n",[$capability,$choice['model']??'',$instruction]));
}

// Keep the existing workflow as the only durable source of the instruction.
// Even a process dying just after INSERT leaves no second copy in the relay.
function homeserver_worker_relay_ticket_r7(string $op,array $body,array $session): array
{
    $ticket=[];
    foreach(['operation_id','source_revision','grant_revision','proof'] as $key){
        if(!is_string($body[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$body[$key]))
            throw new RuntimeException('Invalid worker request.',409);
        $ticket[$key]=$body[$key];
    }
    $claim=$body['_claim_r7']??null;
    if(!is_array($claim)||!is_int($claim['run_id']??null)||!is_int($claim['action_id']??null)
        ||!is_int($body['attempt']??null)||$body['attempt']<1||!is_int($body['expires_at']??null)
        ||$body['expires_at']<=time()||$body['expires_at']>time()+VP3_HOMESERVER_HTTPS_REQUEST_TTL_SECONDS
        ||!is_string($body['capability']??null)||!preg_match('/^[a-z0-9._-]{1,120}$/D',$body['capability'])
        ||($op==='worker.submit'&&$body['attempt']!==1)){
        throw new RuntimeException('Invalid worker claim.',409);
    }
    $ticket['_claim_r7']=['run_id'=>$claim['run_id'],'action_id'=>$claim['action_id']];
    foreach(['lease','action_revision','execution_revision'] as $key){
        if(!is_string($claim[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$claim[$key]))
            throw new RuntimeException('Invalid worker revision.',409);
        $ticket['_claim_r7'][$key]=$claim[$key];
    }
    $proof=homeserver_worker_proof_r7($op,$body,$session);
    $grant=homeserver_worker_grant_r7($session);
    if(!hash_equals($proof,$body['proof'])||!hash_equals($grant,$body['grant_revision']))
        throw new RuntimeException('Worker authorization changed.',403);
    return $ticket+array_intersect_key($body,array_flip(['attempt','expires_at','capability']));
}

// Called with the account, session and request locked. Re-read the action and
// approval rather than trusting instructions supplied in an old queue row.
function homeserver_worker_relay_pickup_r7(PDO $pdo,array $session,string $op,array $payload): ?array
{
    require_once __DIR__.'/agent-worker-runtime-v1910.php';
    require_once __DIR__.'/agent-specialist-native-v1.php';
    try{
        $ticket=homeserver_worker_relay_ticket_r7($op,$payload,$session);
        $action=null;
        if(!homeserver_worker_r7_claim_live($pdo,$session,$ticket,$action)
            ||!agent_worker_runtime_homeserver_transport_v1910($ticket['capability']))return null;
        $wire=$ticket;
        unset($wire['_claim_r7']);
        if($op==='worker.submit'){
            $message=agent_worker_runtime_homeserver_instruction_v1910(['action'=>$action]);
            $role=vp3_specialist_native_capability_v1($action['run_capability']);
            if($role!==null){
                $specialist=vp3_specialist_native_job_v1($pdo,['id'=>(int)$session['user_id']],$role,true,
                    'distributed',(string)$ticket['_claim_r7']['run_id']);
                $message.=$specialist->instructions();
                $specialist->assertCurrent();
            }
            $choice=homeserver_executor_r7_request($action['execution_r7']);
            $source=homeserver_worker_source_r7($ticket['capability'],$choice,$message);
            if(!hash_equals($ticket['source_revision'],$source))return null;
            $wire+=['instruction'=>$message,'execution_r7'=>$choice];
        }
        return $wire;
    }catch(PDOException $error){throw $error;}
    catch(RuntimeException|InvalidArgumentException $error){return null;}
}

// A response is usable only for the original delivered request and live lease.
// Project a bounded receipt before writing to Cloud, even for native failures.
function homeserver_worker_relay_receive_r7(PDO $pdo,array $session,string $requestId,array $result,bool $enabled): bool
{
    $q=$pdo->prepare("SELECT operation,status,payload_json,expires_at FROM homeserver_https_requests
        WHERE public_id=? AND user_id=? AND device_id=? AND operation IN ('worker.submit','worker.status') FOR UPDATE");
    $q->execute([$requestId,$session['user_id'],$session['device_id']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return false;
    if($row['status']!=='delivered')return true;
    require_once __DIR__.'/homeserver-worker-r7.php';
    $body=json_decode((string)$row['payload_json'],true);
    $safe=[];
    $ok=false;
    try{
        if(!$enabled||!is_array($body)||!homeserver_decision_r7_connected($pdo,$session)
            ||($result['ok']??null)!==true||!is_int($result['status']??null)
            ||$result['status']<200||$result['status']>=300||!is_array($result['payload']??null)){
            throw new RuntimeException('Worker response unavailable.');
        }
        $ticket=homeserver_worker_relay_ticket_r7($row['operation'],$body,$session);
        $action=null;
        if(!homeserver_worker_r7_claim_live($pdo,$session,$ticket,$action))
            throw new RuntimeException('Worker claim changed.');
        $receipt=homeserver_worker_r7_public($result['payload']);
        foreach(['operation_id','source_revision','grant_revision'] as $key){
            if(!hash_equals($ticket[$key],$receipt[$key]))throw new RuntimeException('Worker receipt mismatch.');
        }
        if($receipt['state']==='completed')homeserver_executor_r7_receipt($receipt,$action['execution_r7']);
        $safe=$receipt;
        $ok=true;
    }catch(PDOException $error){throw $error;}
    catch(RuntimeException|InvalidArgumentException $error){/* no native error text in the queue */}
    $pdo->prepare("UPDATE homeserver_https_requests SET status=?,response_status=?,response_json=?,payload_json='{}',
        completed_at=UTC_TIMESTAMP() WHERE public_id=? AND status='delivered' AND expires_at>UTC_TIMESTAMP()")
        ->execute([$ok?'completed':'failed',$ok?200:409,json_encode($safe,JSON_THROW_ON_ERROR),$requestId]);
    return true;
}
