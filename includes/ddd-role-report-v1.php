<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-runtime-v1.php';
require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
require_once __DIR__.'/agent-role-continuity-v3.php';
require_once __DIR__.'/agent-specialist-diagnostics-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';

/** Do not use the owner of the surrounding page as a substitute for current authority. */
function vp3_ddd_role_scope_v1(PDO $db,array $user,int $agent,int $cid,string $role):array
{
    $context=vp3_initiative_runtime_context_v1($db,$user,$agent,$cid);
    $policy=$context['policy'];
    if(empty($policy['enabled'])||($policy['conversation_id']??null)!==$cid)throw new RuntimeException('Scope unavailable',403);
    $live=vp3_initiative_access_v1($db,$context['user'],$policy);
    vp3_private_owner_chat_scope_v1($db,$live,$agent,$cid,false,true);
    $grants=vp3_specialist_cycle_access_v1($db,$live,false);
    $allowed=$role==='ob1'||!empty($grants[$role]['allowed']);
    $epoch=$allowed?vp3_role_epoch_v3($live,$role,$grants[$role]??null):null;
    $scope=vp3_role_scope_v3($live,$policy);
    $stamp=substr(hash('sha256',json_encode([$scope,$role,$epoch],JSON_THROW_ON_ERROR)),0,24);
    return [$live,$scope,$grants,$epoch,$stamp];
}

/** Read a page of fixed diagnostic facts. Never return goals, raw events,
 * prompts, user messages, private reports, traces or provider responses. */
function vp3_ddd_role_report_v1(PDO $db,array $user,int $agent,int $cid,string $role,array $cursor):array
{
    if($role!=='ob1'&&!isset(vp3_specialist_catalog_v1()[$role]))throw new InvalidArgumentException('Invalid role',422);
    [$live,$scope,$grants,$epoch,$stamp]=vp3_ddd_role_scope_v1($db,$user,$agent,$cid,$role);
    $now=time();
    $result=['role'=>$role,'agent_id'=>$agent,'conversation_id'=>$cid,'scope'=>$stamp,'observed'=>$now,
        'rows'=>[],'records'=>[],'issues'=>[],'next'=>null];
    if($epoch===null)return ['state'=>'restricted']+$result;
    $page=['role'=>$role];
    foreach(['runs','steps','journal'] as $key){
        $v=$cursor[$key]??'0';
        if(!is_string($v)||!preg_match('/\A(?:-1|0|[1-9][0-9]{0,14})\z/D',$v))
            throw new InvalidArgumentException('Invalid page',422);
        $page[$key]=(int)$v;
    }
    if(array_filter([$page['runs'],$page['steps'],$page['journal']])&&($cursor['stamp']??null)!==$stamp)
        throw new RuntimeException('Scope changed',409);
    $faults=[];
    try{
        $rows=vp3_specialist_recent_tasks_v1($db,$live,$agent,$cid,[],$now,$faults,$grants,true,$page);
        $result['rows']=$rows[$role]??[];
        if($faults)$result['issues'][]='history_partial';
    }catch(Throwable){$result['issues'][]='history_unavailable';}
    if($page['journal']!==-1)try{
        $records=$db->prepare("SELECT id,kind,status,item_count,observed_epoch,expiry_epoch,ob1_epoch,run_id,message_id,
            CASE WHEN superseded_by IS NULL THEN 0 ELSE 1 END AS superseded FROM vp3_role_journal_v3
            WHERE owner_id=? AND agent_id=? AND chat_id=? AND policy_revision=? AND role_id=? AND authority=?
            AND expiry_epoch>?".($page['journal']?' AND id<'.$page['journal']:'').' ORDER BY id DESC LIMIT 26');
        $records->execute([...$scope,$role,$epoch,$now]);
        while($row=$records->fetch(PDO::FETCH_ASSOC)){
            if(count($result['records'])===25){$page['next_journal']=$result['records'][24]['id'];break;}
            if(!preg_match('/^[a-z_]{1,16}$/D',$row['kind'])||!preg_match('/^[a-z_]{1,24}$/D',$row['status']))continue;
            $record=['kind'=>$row['kind'],'status'=>$row['status']];
            foreach(['id','item_count','observed_epoch','expiry_epoch','ob1_epoch','run_id','message_id','superseded'] as $k)$record[$k]=(int)$row[$k];
            $result['records'][]=$record;
        }
    }catch(Throwable){$result['issues'][]='journal_unavailable';}
    // Attribute usage only to the scoped workflow IDs returned on this page.
    $runs=array_filter(array_column($result['rows'],'run_id'));
    if($runs&&vp3_specialist_task_usage_ready_v1($db))try{
        $marks=implode(',',array_fill(0,count($runs),'?'));
        $usage=$db->prepare("SELECT run_id,COUNT(*) AS calls,SUM(usage_known) AS measured,
            SUM(CASE WHEN usage_known=1 THEN total_tokens END) AS tokens,
            SUM(CASE WHEN usage_known=1 THEN estimated_cost_micros END) AS cost,
            MAX(latency_ms) AS max_ms FROM ai_execution_ledger
            WHERE user_id=? AND COALESCE(agent_id,0)=? AND conversation_id=? AND run_id IN ($marks)
            AND specialist_key=? AND service_status<>'legacy' GROUP BY run_id");
        $usage->execute([$live['id'],$agent,$cid,...array_values($runs),$role]);
        $byRun=array_column($usage->fetchAll(PDO::FETCH_ASSOC),null,'run_id');
        foreach($result['rows'] as &$task)if($record=$byRun[$task['run_id']]??null){
            foreach(['calls','measured','tokens','cost','max_ms'] as $k)if(isset($record[$k]))$task[$k]=(int)$record[$k];
        }
        unset($task);
    }catch(Throwable){$result['issues'][]='usage_unavailable';}
    if(isset($page['next_runs'])||isset($page['next_steps'])||isset($page['next_journal']))
        $result['next']=['runs'=>$page['next_runs']??-1,'steps'=>$page['next_steps']??-1,'journal'=>$page['next_journal']??-1,'stamp'=>$stamp];
    if($role==='profile'&&!$page['runs']&&!$page['steps']&&!$page['journal']){
        require_once __DIR__.'/ddd-profile-delivery-v1.php';
        $result['profile']=vp3_ddd_profile_delivery_v1($db,(int)$live['id'],$agent,$cid,$now);
    }
    if(vp3_ddd_role_scope_v1($db,$user,$agent,$cid,$role)[4]!==$stamp)throw new RuntimeException('Scope changed',409);
    return ['state'=>$result['issues']?'partial':'ready']+$result;
}
