<?php
declare(strict_types=1);

function agent_task_v123_statuses(): array
{
    return ['open','in_progress','waiting','completed','cancelled'];
}

function agent_task_v123_update(array $user,int $memoryId,string $status,string $reason='explicit_user'): ?array
{
    $uid=(int)($user['id']??0);$pdo=db();$status=mb_strtolower(trim($status));
    if(!$pdo||$uid<1||$memoryId<1||!in_array($status,agent_task_v123_statuses(),true)||!table_exists('agent_memory_items'))return null;
    $scope='';$args=[$memoryId,$uid];
    if(function_exists('vp3_agent_memory_scope_sql_v410')){[$where,$bound]=vp3_agent_memory_scope_sql_v410(vp3_agent_memory_scope_current_v410($user));$scope=' AND '.$where;$args=[...$args,...$bound];}
    $sql="SELECT * FROM agent_memory_items WHERE id=? AND user_id=? AND is_active=1 AND memory_type IN ('commitment','task')".$scope.' LIMIT 1';
    try{$s=$pdo->prepare($sql);$s->execute($args);$row=$s->fetch()?:null;}catch(Throwable $e){return null;}
    if(!$row)return null;
    if(function_exists('vp3_task_controls_active_v1')&&!vp3_task_controls_active_v1($pdo,$uid,(int)($row['user_agent_id']??0),'task',$memoryId))return null;
    $meta=agent_memory_v123_metadata($row);$from=(string)($meta['task_status']??'open');
    $history=is_array($meta['status_history']??null)?$meta['status_history']:[];
    if($from!==$status)$history[]=['from'=>$from,'to'=>$status,'at'=>date('c'),'reason'=>mb_substr($reason,0,80)];
    $meta['status_history']=array_slice($history,-20);$meta['task_status']=$status;$meta['task_kind']=$meta['task_kind']??(string)$row['memory_type'];$meta['task_key']=$meta['task_key']??sha1(agent_brain_normalize((string)$row['subject'].'|'.(string)$row['memory_text']));$meta['updated_by']=$reason;$meta['status_updated_at']=date('c');
    if(in_array($status,['completed','cancelled'],true))$meta['closed_at']=date('c');else unset($meta['closed_at']);
    $confidence=max((float)$row['confidence'],$reason==='explicit_user'?0.92:0.72);agent_memory_v123_write_row($memoryId,$meta,$confidence,null);
    try{$verify=$pdo->prepare($sql);$verify->execute($args);$saved=$verify->fetch();if(!$saved||(agent_memory_v123_metadata($saved)['task_status']??'open')!==$status)return null;}catch(Throwable $e){return null;}
    if($from==='completed'&&$status!=='completed'&&table_exists('agent_task_replacement_pickups_v1')){
        $pdo->prepare('DELETE FROM agent_task_replacement_pickups_v1 WHERE task_id=? AND list_id IN (SELECT list_id FROM agent_task_list_items_v1 WHERE task_id=?)')
            ->execute([$memoryId,$memoryId]);
    }
    if(in_array($status,['completed','cancelled'],true)&&function_exists('vp3_task_controls_pause_v1'))vp3_task_controls_pause_v1($pdo,$uid,(int)($row['user_agent_id']??0),'task',$memoryId,'closed');
    $row['metadata_json']=json_encode($meta,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$row['confidence']=$confidence;
    return ['memory_id'=>$memoryId,'task_key'=>$meta['task_key'],'status'=>$status,'previous_status'=>$from,'title'=>(string)$row['subject'],'text'=>(string)$row['memory_text'],'confidence'=>agent_memory_v123_effective_confidence($row),'status_history'=>$meta['status_history']];
}
