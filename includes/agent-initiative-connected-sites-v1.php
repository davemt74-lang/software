<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/agent-initiative-specialist-registry-v1.php';

/** Queue connection reads on the existing Initiative worker. Discovery stays local. */
function vp3_initiative_connected_sites_schedule_v1(PDO $pdo,array $user,array $binding): void
{
    if($pdo->inTransaction())return;
    try{
        if(!table_exists('vp3_gelato_connections_v1')&&!table_exists('vp3_stoneward_connections_v1'))return;
        require_once __DIR__.'/connected-sites-reports-v1.php';
        require_once __DIR__.'/agent-media-stoneward-v1.php';
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        $due=array_merge(vp3_connected_sites_due_v1($pdo,$user,$now),vp3_stoneward_media_due_v1($pdo,$user,$now));
        if(!$due)return;
        usort($due,static fn(array $a,array $b):int=>[$a['checked_at'],$a['connection_id'],$a['location_id']]
            <=> [$b['checked_at'],$b['connection_id'],$b['location_id']]);
        $pdo->beginTransaction();
        vp3_initiative_owner_lock_v1($pdo,$user);
        $live=vp3_initiative_access_v1($pdo,$user,$binding);
        $query=$pdo->prepare("SELECT goal FROM agent_workflow_runs
            WHERE owner_user_id=? AND source_kind='agent_initiative' AND source_key=?
            AND status IN ('approved','executing') ORDER BY id DESC LIMIT 8");
        // Spend the four slots on new assignments. Due lists already bound
        // discovery, but their first entries can share a key or still be busy.
        $seen=[];$queued=0;
        foreach($due as $target){
            $key=vp3_initiative_connected_sites_key_v1($target);
            if(isset($seen[$key]))continue;
            $seen[$key]=true;
            $query->execute([(int)$live['id'],$key]);
            $pending=$query->fetchAll(PDO::FETCH_COLUMN);
            if(array_filter($pending,static fn(string $goal):bool=>(json_decode($goal,true)['binding']??null)===$binding))continue;
            $slot=intdiv($now->getTimestamp(),VP3_CONNECTED_SITES_CHECK_INTERVAL_V1);
            $hash=hash('sha256',json_encode([$key,$target['checked_at'],$slot,$binding],JSON_THROW_ON_ERROR));
            if(vp3_initiative_enqueue_v1($pdo,$live,'initiative.prepare',[
                'binding'=>$binding,'sources'=>[],'tool'=>'connected-sites.scan',
                'connected_site_target'=>$target,'report'=>false,
            ],$hash)&&++$queued===4)break;
        }
        $pdo->commit();
    }catch(Throwable $error){
        if($pdo->inTransaction())$pdo->rollBack();
        if(function_exists('agent_runtime_v125_trace')){
            agent_runtime_v125_trace('initiative.connected_sites_schedule_failed',
                ['user_id'=>(int)$user['id'],'error_class'=>get_class($error)]);
        }
    }
}

function vp3_initiative_connected_sites_key_v1(array $target): string
{
    $provider=match(true){
        ($target['provider']??null)==='stoneward'=>['stoneward'],
        ($target['dataset']??null)==='sales'=>['foodmonster_sales'],
        default=>[],
    };
    return 'connected-sites-scan:'.hash('sha256',json_encode([
        ...$provider,$target['connection_id'],$target['location_id'],$target['grant_revision'],
    ],JSON_THROW_ON_ERROR));
}

function vp3_initiative_connected_sites_execute_v1(PDO $pdo,array $user,array $claim,array $run,array $goal,
    ?callable $transport=null,?string &$phase=null): array
{
    $phase='site_access';
    $target=$goal['connected_site_target']??null;
    $stoneward=($target['provider']??null)==='stoneward';
    $sales=($target['dataset']??null)==='sales';
    if($run['action_capability_key']!=='initiative.prepare'||$goal['sources']!==[]
        ||($goal['report']??null)!==false||!is_array($target)||($sales&&$stoneward)
        ||count($target)!==($stoneward||$sales?5:4)
        ||!is_string($target['connection_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$target['connection_id'])
        ||!is_int($target['location_id']??null)||($stoneward?$target['location_id']!==0:$target['location_id']<1)
        ||!is_int($target['checked_at']??null)||$target['checked_at']<0
        ||!is_string($target['grant_revision']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$target['grant_revision'])
        ||$run['source_key']!==vp3_initiative_connected_sites_key_v1($target)){
        throw new RuntimeException('Connected Sites assignment changed.',403);
    }
    // This check runs before the read, inside the write and before recording the result.
    // Restore the surrounding phase only if all checks succeed.
    $authorize=static function()use($pdo,$user,$claim,$goal,&$phase):array{
        $resume=$phase;
        $phase='site_access';
        $live=vp3_initiative_access_v1($pdo,$user,$goal['binding']);
        vp3_role_assert_v3($pdo,$live,$goal,'initiative.prepare');
        vp3_specialist_runtime_assert_v1($pdo,$live,vp3_initiative_goal_specialist_v1($goal),true,$goal['_specialist_management']??null,true);
        $phase='site_lease';
        if(!agent_worker_cloud_active_row_v1910($pdo,$live,$claim,$pdo->inTransaction())){
            throw new RuntimeException('Connected Sites assignment lease changed.',409);
        }
        $phase=$resume;
        return $live;
    };
    $live=$authorize();
    $progress=match(true){
        $stoneward=>'Checking recent Stonefellow listening.',
        $sales=>'Checking FoodMonster daily sales.',
        default=>'Checking the connected POS location.',
    };
    $phase='site_lease';
    if(!agent_job_heartbeat_v1900($pdo,$live,(int)$claim['run_id'],(int)$claim['action']['id'],
        (string)$claim['lease_token'],0,$progress,120)){
        throw new RuntimeException('Connected Sites assignment lease changed.',409);
    }
    $phase='sources';
    if($stoneward){
        require_once __DIR__.'/agent-media-stoneward-v1.php';
        $scan=vp3_stoneward_media_scan_v1($pdo,$live,new DateTimeImmutable('now',new DateTimeZone('UTC')),$target,$transport,$authorize,$phase);
    }else{
        require_once __DIR__.'/connected-sites-reports-v1.php';
        $scan=vp3_connected_sites_scan_v1($pdo,$live,transport:$transport,target:$target,commitAuthority:$authorize,phase:$phase);
    }
    $live=$authorize();
    $phase='site_receipt';
    $coverage=match($scan['state']??null){
        'ready','on_demand'=>'ready','partial','missing'=>'limited','authorization_required'=>'access_changed',
        'superseded','no_due_source'=>'already_checked','upgrade_required'=>'upgrade_required',default=>'unavailable',
    };
    // A completed scan must not be rerun because the receipt insert hit a lock.
    // Reuse its precise result and idempotency key, with fresh scope and lease checks.
    $receipt=vp3_site_scan_receipt_v1($pdo,$authorize,static function(array $authorized,int $retries)use($pdo,$claim,$coverage):array{
        $summary='Connected site scan checked.';
        if($retries)$summary.=' Completion recovered after '.$retries.' local lock '.($retries===1?'retry.':'retries.');
        return agent_worker_cloud_result_v1910($pdo,$authorized,$claim,true,$summary,
            ['effect_state'=>'connected_site_scan_checked','source_coverage'=>$coverage]);
    },$live,$claim);
    return ['ok'=>true,'reason'=>'completed','receipt'=>$receipt];
}

/** Retry only the local completion. A successful INSERT may already be durable
 * if loading the public run after commit failed. Check its exact receipt first. */
function vp3_site_scan_receipt_v1(PDO $pdo,callable $authorize,callable $record,array $live,?array $claim=null):array
{
    $started=hrtime(true);
    for($retries=0;;++$retries){
        try{
            if($retries){
                if($claim!==null){
                    $uid=(int)$live['id'];$run=(int)$claim['run_id'];$action=(int)$claim['action']['id'];
                    $attempt=max(1,(int)($claim['action']['attempt_count']??1));
                    $key=agent_job_receipt_key_v1900($uid,$run,$action,"v1910-cloud-$run-$action-$attempt");
                    $q=$pdo->prepare("SELECT id FROM agent_workflow_receipts WHERE owner_user_id=? AND run_id=?
                        AND action_id=? AND receipt_key=? AND attempt_no=? AND executor='cloud' AND status='completed' LIMIT 1");
                    $q->execute([$uid,$run,$action,$key,$attempt]);
                    if($id=$q->fetchColumn()){
                        return ['duplicate'=>true,'receipt_id'=>(int)$id,'run'=>null,'build'=>VP3_AGENT_JOB_ENGINE_V1900];
                    }
                }
                $live=$authorize();
            }
            return $record($live,$retries);
        }catch(PDOException $error){
            if($pdo->inTransaction()||!vp3_initiative_lock_failure_v1($error)||$retries>=3
                ||hrtime(true)-$started>2000000000)throw $error;
            // Two workers immediately retrying in lockstep can deadlock again.
            usleep(random_int(15000,35000)*(1<<$retries));
        }
    }
}
