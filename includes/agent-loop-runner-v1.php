<?php
declare(strict_types=1);
require_once __DIR__.'/request-performance.php';

/** A private keyset cursor, never a grant of access or evidence of a completed review. */
function vp3_agent_loop_candidates_v1(PDO $pdo,int $cursor,int $limit):array
{
    $metadata="CASE WHEN JSON_VALID(p.metadata_json) THEN p.metadata_json ELSE '{}' END";
    $enabled=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"JSON_TYPE($metadata,'$.enabled')='true'"
        :"JSON_UNQUOTE(JSON_EXTRACT($metadata,'$.enabled'))='true'";
    $sql="SELECT p.id,p.user_id,COALESCE(p.user_agent_id,0) AS agent_id
        FROM agent_memory_items p JOIN users u ON u.id=p.user_id AND u.is_active=1
        WHERE p.memory_type='initiative_policy' AND p.subject='owner-opt-in' AND p.is_active=1 AND $enabled";
    $rows=[];
    foreach($cursor>0?['>','<=']:['>'] as $comparison){
        $remaining=$limit-count($rows);
        if($remaining<1)break;
        $query=$pdo->prepare($sql." AND p.id $comparison ? ORDER BY p.id LIMIT ".$remaining);
        $query->execute([$cursor]);
        array_push($rows,...$query->fetchAll(PDO::FETCH_ASSOC));
        $query->closeCursor();
    }
    return $rows;
}

/** Persist before entering an owner. A stuck source must not repeatedly consume the first slot. */
function vp3_agent_loop_save_cursor_v1(string $path,array $state):void
{
    $data=json_encode($state,JSON_THROW_ON_ERROR);
    $temp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
    try{
        if(@file_put_contents($temp,$data)!==strlen($data)||!@chmod($temp,0600)||!@rename($temp,$path))
            throw new RuntimeException('Cannot checkpoint the Agent loop.');
    }finally{if(is_file($temp))@unlink($temp);}
}

function vp3_agent_loop_visit_v1(PDO $pdo,int $uid,int $agent,string $origin):bool
{
    if(PHP_SAPI!=='cli'||!in_array($origin,['timer','cron'],true))return false;
    $user=agent_cognitive_loop_v310_user($uid);
    if(!$user||(int)$user['id']!==$uid)return false;
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$origin):bool{
        $policy=vp3_initiative_policy_v1($user,$agent);
        if(($policy['enabled']??false)!==true||vp3_initiative_binding_agent_v1($policy)!==$agent)return false;
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        $outcome=vp3_agent_loop_pass_v1($pdo,$live,$policy,time(),$origin);
        return match($outcome['state']??null){
            'complete'=>true,
            'recent','superseded','authority_changed'=>false,
            default=>throw new RuntimeException('Unverified Agent loop checkpoint.'),
        };
    });
}

/**
 * Only CLI workers may start a pass. No planner, delivery, browser poll or provider call.
 * Cron is recovery only, after releasing the main lease. The timer has its own watchdog.
 */
function vp3_agent_loop_run_v1(PDO $pdo,string $origin,string $directory,int $ownerLimit=8):array
{
    if(PHP_SAPI!=='cli'||!in_array($origin,['timer','cron'],true)||$ownerLimit<1||$pdo->inTransaction())
        return ['state'=>'skipped'];
    $lease=$directory.'/agent-loop-v1.lock';
    $path=$directory.'/agent-loop-v1.json';
    if(is_link($directory)||is_link($lease)||is_link($path)
        ||(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))
        ||!($lock=@fopen($lease,'c+e')))throw new RuntimeException('Cannot open the Agent loop lease.');
    try{
        if(!flock($lock,LOCK_EX|LOCK_NB))return ['state'=>'busy'];
        @chmod($lease,0600);
        $now=time();
        $last=is_file($path)?json_decode((string)@file_get_contents($path,false,null,0,1024),true):[];
        $age=$now-(int)($last['started']??0);
        // Leave room for timer launch jitter. A healthy clock owns the next pass.
        if($age>=0&&$age<($origin==='cron'?18:9))return ['state'=>'recent'];
        $cursor=max(0,(int)($last['cursor']??0));
        $state=['origin'=>$origin,'started'=>$now,'cursor'=>$cursor,'state'=>'running','attempted'=>0,'completed'=>0,'skipped'=>0,'failed'=>0];
        vp3_agent_loop_save_cursor_v1($path,$state);
        $deadline=hrtime(true)+($origin==='timer'?2000000000:900000000);
        try{
            if(!agent_brain_schema_ready()||!agent_job_engine_schema_ready_v1900($pdo)){
                $state['state']='schema_unavailable';
            }else{
                $seen=[];
                // Keep the same elapsed budget. Fast scopes may use remaining time.
                $candidates=vp3_agent_loop_candidates_v1($pdo,$cursor,min(8,$ownerLimit));
                $state['candidates']=count($candidates);
                $state['yielded']=false;
                foreach($candidates as $row){
                    if($state['attempted']>0&&hrtime(true)>=$deadline){$state['yielded']=true;break;}
                    $uid=(int)$row['user_id'];
                    $agent=(int)$row['agent_id'];
                    $state['cursor']=(int)$row['id'];
                    $state['attempted']++;
                    vp3_agent_loop_save_cursor_v1($path,$state);
                    if(isset($seen[$uid.':'.$agent])){$state['skipped']++;continue;}
                    $seen[$uid.':'.$agent]=true;
                    try{
                        // Use the same short MySQL lock wait as an interactive refresh.
                        $ran=request_performance_poll_transaction_v1($pdo,
                            static fn()=>vp3_agent_loop_visit_v1($pdo,$uid,$agent,$origin));
                        if($pdo->inTransaction())throw new RuntimeException('Incomplete Agent loop transaction.');
                        $state[$ran?'completed':'skipped']++;
                    }catch(Throwable $error){
                        if($pdo->inTransaction())$pdo->rollBack();
                        if($error->getCode()===403){$state['skipped']++;continue;}
                        $state['failed']++;
                        $state['issue']=$error instanceof PDOException?'database':'owner_pass';
                        error_log('Agent loop owner pass failed ('.$state['issue'].').');
                    }
                }
                $state['state']=$state['failed']?'partial':'complete';
            }
        }catch(Throwable $error){
            $state['state']='failed';
            $state['issue']=$error instanceof PDOException?'database':'selector';
            throw $error;
        }finally{
            $state['finished']=time();
            vp3_agent_loop_save_cursor_v1($path,$state);
        }
        return $state;
    }finally{
        fclose($lock);
    }
}
