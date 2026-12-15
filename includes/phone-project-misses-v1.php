<?php
declare(strict_types=1);

function vp3_recovery_install_v1(PDO $pdo,string $tail):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_misses_v1(
        owner_user_id INT UNSIGNED NOT NULL,routine_id CHAR(32) NOT NULL,miss_id CHAR(32) NOT NULL,
        missed_at BIGINT NOT NULL,reason VARCHAR(16) NOT NULL,shape TEXT NOT NULL,
        retry_at BIGINT NOT NULL,body TEXT NULL,revision INT NOT NULL,project_id CHAR(32) NULL,
        PRIMARY KEY(owner_user_id,miss_id))".$tail);
    schema_metadata_ensure_index($pdo,'vp3_phone_misses_v1','idx_phone_retry_due',['retry_at','owner_user_id']);
    schema_metadata_ensure_index($pdo,'vp3_phone_misses_v1','idx_phone_retry_plan',['owner_user_id','routine_id','missed_at']);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_separations_v1(
        owner_user_id INT UNSIGNED NOT NULL, parent_id CHAR(32) NOT NULL,ordinal INT NOT NULL,
        child_id CHAR(32) NOT NULL, PRIMARY KEY(owner_user_id,parent_id,ordinal))".$tail);
    schema_metadata_ensure_index($pdo,'vp3_phone_separations_v1','idx_phone_follow_up',['owner_user_id','child_id']);
}

function vp3_recovery_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_misses_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_separations_v1');
}

// No names, replies, instructions or grants are stored for a missed occurrence.
// The owner must supply a fresh plan when the original instructions expired.
function vp3_recovery_record_v1(PDO $pdo,array $row,array $data,int $at,string $why):void
{
    if(!vp3_recovery_ready_v1($pdo))return;
    $uid=$row['owner_user_id'];$rid=$row['routine_id'];
    $id=substr(hash('sha256',"$uid|$rid|$at"),0,32);
    if(vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_misses_v1 WHERE owner_user_id=? AND miss_id=?',[$uid,$id])->fetchColumn())return;
    $shape=array_map(static fn($s)=>array_intersect_key($s,array_flip(['after','when','need','hours','hold'])),$data['steps']);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_misses_v1(owner_user_id,routine_id,miss_id,missed_at,reason,shape,retry_at,revision)
        VALUES(?,?,?,?,?,?,0,1)',[$uid,$rid,$id,$at,$why,json_encode($shape,JSON_THROW_ON_ERROR)]);
}

function vp3_recovery_list_v1(PDO $pdo,array $ctx):array
{
    if(!vp3_recovery_ready_v1($pdo))return [];
    $q=vp3_phone_sql_v1($pdo,"SELECT m.routine_id,m.miss_id,m.revision,m.missed_at,m.reason,m.retry_at,m.shape
        FROM vp3_phone_misses_v1 m JOIN vp3_phone_routines_v1 r ON r.owner_user_id=m.owner_user_id AND r.routine_id=m.routine_id
        WHERE m.owner_user_id=? AND r.agent_id=? AND r.conversation_id=? AND m.project_id IS NULL
        AND r.state IN ('scheduled','finished','paused') ORDER BY m.retry_at DESC,m.missed_at DESC LIMIT 128",$ctx);
    $result=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $m)$result[$m['routine_id']][]=[
        'id'=>$m['miss_id'],'revision'=>(int)$m['revision'],'at'=>(int)$m['missed_at'],'reason'=>$m['reason'],
        'retry'=>(int)$m['retry_at'],'steps'=>json_decode($m['shape'],true,12,JSON_THROW_ON_ERROR)];
    return $result;
}

function vp3_recovery_cancel_v1(PDO $pdo,int $uid,string $routine):void
{
    if(vp3_recovery_ready_v1($pdo))vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_misses_v1
        SET body=NULL,retry_at=0,revision=revision+1 WHERE owner_user_id=? AND routine_id=? AND retry_at>0",[$uid,$routine]);
}

function vp3_recovery_fence_v1(PDO $pdo,int $uid,string $device):void
{
    if(!vp3_recovery_ready_v1($pdo))return;
    $rows=vp3_phone_sql_v1($pdo,'SELECT routine_id,body FROM vp3_phone_misses_v1 WHERE owner_user_id=? AND retry_at>0',[$uid]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        foreach(json_decode($row['body'],true,16,JSON_THROW_ON_ERROR)['steps'] as $s)
            if($s['recipient']['device_id']===$device){vp3_recovery_cancel_v1($pdo,$uid,$row['routine_id']);break;}
    }
}

function vp3_recovery_schedule_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    vp3_phone_information_need_v1(vp3_recovery_ready_v1($pdo),503);
    $uid=$ctx[0];$rid=vp3_phone_information_id_v1($input['routine_id']??null);
    $row=vp3_routine_get_v1($pdo,$ctx,$rid);
    $id=vp3_phone_information_id_v1($input['miss_id']??null);
    $slot=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_misses_v1 WHERE owner_user_id=? AND routine_id=? AND miss_id=?'
        .vp3_phone_lock_v1($pdo),[$uid,$rid,$id])->fetch(PDO::FETCH_ASSOC);
    vp3_phone_information_need_v1($row&&$slot&&!$slot['project_id']&&in_array($row['state'],['scheduled','finished'],true)
        &&(int)$row['revision']===($input['revision']??null)&&(int)$slot['revision']===($input['miss_revision']??null),409);
    $at=0;$body=null;
    if($input['operation']==='project_retry_cancel'){
        vp3_phone_information_need_v1((int)$slot['retry_at']>0,409);
    }else{
        $at=$input['start']??null;
        vp3_phone_information_need_v1(is_int($at)&&$at>$now&&$at<=$now+366*86400&&($input['repeat']??null)==='once'&&($input['count']??null)===1);
        vp3_phone_information_need_v1(!vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_misses_v1 WHERE owner_user_id=? AND routine_id=? AND retry_at>0',
            [$uid,$rid])->fetchColumn(),409);
        if($row['body']){
            $plan=json_decode($row['body'],true,16,JSON_THROW_ON_ERROR);
            for($i=(int)$row['cycle'];$i<$plan['count'];$i++)
                vp3_phone_information_need_v1($at!==vp3_delegate_at_v1($plan,$i),409);
        }
        $title=vp3_project_label_v1($input['title']??null,160);
        $timezone=$input['timezone']??null;
        vp3_phone_information_need_v1(is_string($timezone)&&in_array($timezone,DateTimeZone::listIdentifiers(),true));
        $steps=vp3_project_steps_input_v1($pdo,$uid,$input['steps']??null,$now);
        $shape=json_decode($slot['shape'],true,12,JSON_THROW_ON_ERROR);
        vp3_phone_information_need_v1(count($shape)===count($steps));
        foreach($shape as $i=>$s){
            $actual=$steps[$i];
            vp3_phone_information_need_v1($actual['need']===$s['need']&&$actual['after']===$s['after']
                &&$actual['when']===$s['when']&&(!$s['hold']||$actual['hold']));
        }
        $body=json_encode(compact('title','steps','timezone'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_misses_v1 SET body=?,retry_at=?,revision=revision+1 WHERE owner_user_id=? AND miss_id=?',[$body,$at,$uid,$id]);
    return ['routine_id'=>$rid,'retry'=>$at];
}

function vp3_recovery_open_v1(PDO $pdo,array $ctx,?string $last):bool
{
    $previous=$last?vp3_project_get_v1($pdo,$ctx,$last):null;
    if(!$previous)return false;
    if(in_array($previous['state'],['active','paused'],true))return true;
    if($previous['state']==='stopped'){
        foreach(vp3_project_steps_v1($pdo,$ctx[0],$last) as $s){
            if($s['state']!=='assigned')continue;
            try{if(vp3_work_task_open_v1($pdo,vp3_dispatch_route_v1($pdo,$ctx,(int)$s['task_id'])))return true;}
            catch(RuntimeException $e){if($e instanceof PDOException||$e->getCode()!==404)throw $e;}
        }
    }
    return false;
}

// Serialize on the same owner as the ordinary scheduler. Both share last_project.
// A new date wins a collision. A failed retry needs a fresh owner decision.
function vp3_recovery_retry_v1(PDO $pdo,array $candidate,int $now):int
{
    $uid=(int)$candidate['owner_user_id'];$rid=$candidate['routine_id'];$id=$candidate['miss_id'];
    $ctx=vp3_dispatch_context_v1($pdo,$uid,['agent_id'=>(int)$candidate['agent_id'],'conversation_id'=>(int)$candidate['conversation_id']]);
    $row=vp3_routine_get_v1($pdo,$ctx,$rid);
    $slot=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_misses_v1 WHERE owner_user_id=? AND routine_id=? AND miss_id=? AND revision=? AND retry_at>0 AND retry_at<=? AND project_id IS NULL'
        .vp3_phone_lock_v1($pdo),[$uid,$rid,$id,$candidate['revision'],$now])->fetch(PDO::FETCH_ASSOC);
    if(!$row||!$slot)return 0;
    $data=json_decode($slot['body'],true,16,JSON_THROW_ON_ERROR);
    $window=min(24,...array_column(array_filter($data['steps'],static fn($s)=>$s['after']===0),'hours'))*3600;
    $project=null;
    if($slot['retry_at']+$window<=$now||!in_array($row['state'],['scheduled','finished'],true))$why='The start window passed.';
    elseif(($row['fire_at']&&$row['fire_at']<=$now)||vp3_recovery_open_v1($pdo,$ctx,$row['last_project']))$why='Another run is due or still open.';
    else{
        $pdo->exec('SAVEPOINT retry_dispatch');
        try{
            $project=substr(hash('sha256',"retry|$uid|$rid|$id"),0,32);
            $made=vp3_project_create_v1($pdo,$ctx,['project_id'=>$project]+$data,$now,$rid);
            vp3_phone_information_need_v1(empty($made['replayed']),409);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_routines_v1 SET last_project=?,revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND routine_id=?',[$project,$now,$uid,$rid]);
        }catch(RuntimeException $e){
            if($e instanceof PDOException||!in_array($e->getCode(),[403,404,409,422,429],true))throw $e;
            $pdo->exec('ROLLBACK TO SAVEPOINT retry_dispatch');
            $project=null;$why='Check phone permissions or task limits.';
        }
        $pdo->exec('RELEASE SAVEPOINT retry_dispatch');
    }
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_misses_v1 SET body=NULL,retry_at=0,revision=revision+1,project_id=? WHERE owner_user_id=? AND miss_id=?',[$project,$uid,$id]);
    if(!$project){
        require_once __DIR__.'/phone-tracking-chat-v1.php';
        vp3_phone_chat_store_v1($pdo,$uid,$ctx[1],$ctx[2],'','The replacement run did not start. '.$why.' Choose another time.','routine',null,$rid);
    }
    return $project?1:0;
}

function vp3_recovery_tick_v1(PDO $pdo,int $now):int
{
    if(!vp3_recovery_ready_v1($pdo))return 0;
    $rows=vp3_phone_sql_v1($pdo,'SELECT m.owner_user_id,m.miss_id,m.routine_id,m.revision,r.agent_id,r.conversation_id
        FROM vp3_phone_misses_v1 m JOIN vp3_phone_routines_v1 r ON r.owner_user_id=m.owner_user_id AND r.routine_id=m.routine_id
        WHERE m.retry_at>0 AND m.retry_at<=? ORDER BY m.retry_at,m.owner_user_id,m.miss_id LIMIT 12',[$now]);
    $count=0;
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $candidate){
        try{$count+=vp3_phone_transaction_v1($pdo,fn()=>[vp3_recovery_retry_v1($pdo,$candidate,$now)])[0];}
        catch(Throwable $e){
            if($e instanceof RuntimeException&&!($e instanceof PDOException)&&in_array($e->getCode(),[403,404],true)){
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_misses_v1 SET retry_at=0,body=NULL,revision=revision+1 WHERE owner_user_id=? AND miss_id=? AND revision=?',
                    [$candidate['owner_user_id'],$candidate['miss_id'],$candidate['revision']]);
            }else error_log('Phone replacement run deferred · '.get_class($e));
        }
    }
    return $count;
}
