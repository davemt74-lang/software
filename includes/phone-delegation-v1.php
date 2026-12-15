<?php
declare(strict_types=1);

// A plan is an owner-approved instruction, never a copy of a response. Only
// active plans keep a payload. Finished entries serve as short retry receipts.
function vp3_delegate_install_v1(PDO $pdo):void
{
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_plans_v1(
        owner_user_id INT UNSIGNED NOT NULL,plan_id CHAR(32) NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,
        fingerprint CHAR(64) NOT NULL,source_task BIGINT NOT NULL,last_task BIGINT NOT NULL,
        state VARCHAR(20) NOT NULL,body MEDIUMTEXT NULL,fire_at BIGINT NOT NULL,cycle INT NOT NULL,
        version INT NOT NULL,updated_epoch BIGINT NOT NULL,PRIMARY KEY(owner_user_id,plan_id))".$suffix);
    schema_metadata_ensure_index($pdo,'vp3_phone_plans_v1','idx_phone_plan_tick',['state','fire_at','owner_user_id']);
    schema_metadata_ensure_index($pdo,'vp3_phone_information_v1','idx_phone_work_watch',['work_watch','owner_user_id']);
    $pdo->exec("UPDATE vp3_phone_information_v1 SET work_watch=CASE WHEN work_id>0 AND work_next>0 AND work_due>updated_epoch+86400
        THEN updated_epoch+86400 ELSE 0 END WHERE work_watch=-1 AND work_id>0");
}

// A new grant must never reactivate the old schedule, even before the next tick.
function vp3_delegate_fence_v1(PDO $pdo,array $before,int $now):void
{
    $uid=(int)$before['owner_user_id'];
    $rows=vp3_phone_sql_v1($pdo,"SELECT plan_id,body FROM vp3_phone_plans_v1 WHERE owner_user_id=? AND state='scheduled'",
        [$uid])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $row){
        $plan=json_decode($row['body'],true);
        foreach($plan['recipients']??[] as $binding){
            if($binding['device_id']!==$before['device_id']||$binding['profile_id']!==$before['profile_id'])continue;
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_plans_v1 SET state='attention',body=NULL,fire_at=0,version=version+1,
                updated_epoch=? WHERE owner_user_id=? AND plan_id=? AND state='scheduled'",[$now,$uid,$row['plan_id']]);
            break;
        }
    }
}

// Count only work that is still visible under this Main Feed and grant.
// Unclaimed offers and submissions awaiting the owner are not active workload.
function vp3_delegate_load_v1(PDO $pdo,array $ctx,int $now):array
{
    $q=vp3_phone_sql_v1($pdo,"SELECT i.device_id,i.work_stage,i.work_due,i.work_id,i.owner_user_id,i.work_agent
        FROM vp3_phone_work_routes_v1 r JOIN vp3_phone_information_v1 i
        ON i.owner_user_id=r.owner_user_id AND i.work_id=r.task_id AND i.work_round=r.round_id
        AND i.work_agent=r.agent_id AND i.work_chat=r.conversation_id
        JOIN vp3_phone_communication_profiles_v1 p ON p.owner_user_id=i.owner_user_id AND p.device_id=i.device_id
        AND p.profile_id=i.profile_id AND p.revision=i.profile_revision AND p.owner_requests=1 AND p.holder_requests=1
        WHERE r.owner_user_id=? AND r.agent_id=? AND r.conversation_id=? AND i.state IN ('pending','accepted')
        AND i.expires_epoch>? AND i.created_epoch>?",[...$ctx,$now,$now-VP3_PHONE_INFO_RETENTION_V1]);
    $loads=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        if(!vp3_work_task_open_v1($pdo,$r))continue;
        $key=$r['device_id'];
        $loads[$key]??=['open'=>0,'overdue'=>0,'blocked'=>0,'offers'=>0];
        if($r['work_stage']==='offered'){$loads[$key]['offers']++;continue;}
        $loads[$key]['open']++;
        if($r['work_stage']==='blocked')$loads[$key]['blocked']++;
        if((int)$r['work_due']<=$now)$loads[$key]['overdue']++;
    }
    return $loads;
}

// Always calculate from the original local date. Jan 31 -> Feb 28 -> Mar 31.
// Normalize a missing spring-forward hour only for that occurrence.
function vp3_delegate_at_v1(array $plan,int $cycle):int
{
    $base=(new DateTimeImmutable('@'.$plan['start']))->setTimezone(new DateTimeZone($plan['timezone']));
    if($cycle===0)return $base->getTimestamp();
    if($plan['repeat']==='monthly'){
        $first=$base->modify('first day of this month')->modify('+'.$cycle.' months');
        return $first->setDate((int)$first->format('Y'),(int)$first->format('m'),
            min((int)$base->format('j'),(int)$first->format('t')))->getTimestamp();
    }
    return $base->modify('+'.($cycle*($plan['repeat']==='weekly'?7:1)).' days')->getTimestamp();
}

function vp3_delegate_plans_v1(PDO $pdo,array $ctx):array
{
    $rows=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_plans_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
        AND state IN ('scheduled','attention') ORDER BY fire_at,plan_id",[...$ctx]);
    $out=[];
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $plan=json_decode($row['body']??'[]',true,16,JSON_THROW_ON_ERROR);
        $out[]=['id'=>$row['plan_id'],'version'=>(int)$row['version'],'state'=>$row['state'],
            'title'=>$plan['title']??('Schedule '.substr($row['plan_id'],0,8).' needs review'),'repeat'=>$plan['repeat']??'once',
            'at'=>(int)$row['fire_at'],'remaining'=>max(0,($plan['count']??0)-(int)$row['cycle']),
            'timezone'=>$plan['timezone']??'UTC','last_task'=>(int)$row['last_task'],'source'=>(int)$row['source_task'],
            'recipients'=>array_column($plan['recipients']??[],'device_id')];
    }
    return $out;
}

function vp3_delegate_source_v1(PDO $pdo,array $ctx,int $task,string $revision):array
{
    [$user,$principal]=vp3_dispatch_actor_v1($pdo,$ctx);
    $record=vp3_task_controls_record_v1($pdo,$user,$principal,'task',$task);
    vp3_phone_information_need_v1($record['archived_at']===null&&!in_array($record['status'],['completed','cancelled'],true)
        &&hash_equals($record['revision'],$revision),409);
    vp3_phone_information_need_v1(!vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_phone_work_routes_v1
        WHERE owner_user_id=? AND task_id=?",[$ctx[0],$task])->fetchColumn(),409);
    return $record;
}

function vp3_delegate_command_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    [$uid,$aid,$cid]=$ctx;
    $id=vp3_phone_information_id_v1($input['plan_id']??null);
    $old=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_plans_v1 WHERE owner_user_id=? AND plan_id=?'.vp3_phone_lock_v1($pdo),[$uid,$id])->fetch(PDO::FETCH_ASSOC);
    if($old)vp3_phone_information_need_v1((int)$old['agent_id']===$aid&&(int)$old['conversation_id']===$cid,403);
    if($input['operation']==='stop_plan'){
        vp3_phone_information_need_v1($old&&in_array($old['state'],['scheduled','attention'],true)
            &&(int)$old['version']===($input['plan_version']??null),409);
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_plans_v1 SET state='stopped',body=NULL,fire_at=0,version=version+1,
            updated_epoch=? WHERE owner_user_id=? AND plan_id=?",[$now,$uid,$id]);
        return ['stopped'=>true];
    }

    $hash=hash('sha256',json_encode(array_intersect_key($input,array_flip(['title','message','recipients','timezone',
        'due','next','start','repeat','count','source','source_revision'])),JSON_THROW_ON_ERROR));
    if($old){
        vp3_phone_information_need_v1(hash_equals($old['fingerprint'],$hash),409);
        return ['task'=>(int)$old['last_task'],'state'=>$old['state'],'replayed'=>true];
    }
    $start=$input['start']??0;$repeat=$input['repeat']??'once';$count=$input['count']??1;
    $zone=$input['timezone']??'UTC';$task=$input['source']??0;$revision=$input['source_revision']??'';
    vp3_phone_information_need_v1(is_int($start)&&($start===0||($start>$now&&$start<=$now+366*86400))
        &&in_array($repeat,['once','daily','weekly','monthly'],true)&&is_int($count)
        &&($repeat==='once'?$count===1:($count>=2&&$count<=52))
        &&is_string($zone)&&in_array($zone,DateTimeZone::listIdentifiers(),true)
        &&is_int($task)&&$task>=0&&is_string($revision)&&strlen($revision)<=64);
    $first=$start?:$now;
    $times=vp3_work_schedule_v1($input,$first,$first);
    $recipients=[];
    foreach(vp3_dispatch_recipients_v1($pdo,$uid,$input,$now) as [$d,$profile]){
        $recipients[]=['device_id'=>$d['id'],'generation'=>(int)$d['generation'],'profile_id'=>$profile['profile_id'],
            'profile_revision'=>(int)$profile['revision']];
    }
    if($task){
        $title=vp3_delegate_source_v1($pdo,$ctx,$task,$revision)['title'];
        vp3_phone_information_need_v1(!vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_phone_plans_v1 WHERE owner_user_id=?
            AND source_task=? AND state='scheduled' AND cycle=0",[$uid,$task])->fetchColumn(),409);
    }else $title=vp3_phone_information_text_v1($input['title']??null);
    vp3_phone_information_need_v1(mb_strlen($title)<=180&&!preg_match('/\R/u',$title));
    if($start||$count>1)vp3_phone_information_need_v1((int)vp3_phone_sql_v1($pdo,
        "SELECT COUNT(*) FROM vp3_phone_plans_v1 WHERE owner_user_id=? AND state='scheduled'",[$uid])->fetchColumn()<64,429);
    $plan=['start'=>$first,'timezone'=>$zone,'repeat'=>$repeat,'count'=>$count,'title'=>$title,
        'message'=>vp3_phone_information_text_v1($input['message']??null),'recipients'=>$recipients,
        'duration'=>$times['work_due']-$first,'check'=>($input['next']??0)?$input['next']-$first:0,'revision'=>$revision];
    $result=$start?['task'=>0]:vp3_delegate_send_v1($pdo,$ctx,$plan,$task,$first,$now);
    $cycle=$start?0:1;$pending=$cycle<$count;
    $state=$pending?'scheduled':'sent';
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_plans_v1(owner_user_id,agent_id,conversation_id,plan_id,fingerprint,
        source_task,last_task,state,body,fire_at,cycle,version,updated_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,1,?)',
        [...$ctx,$id,$hash,$task,$result['task'],$state,$pending?json_encode($plan,JSON_THROW_ON_ERROR):null,
         $pending?vp3_delegate_at_v1($plan,$cycle):0,$cycle,$now]);
    return $result+['state'=>$state];
}

function vp3_delegate_send_v1(PDO $pdo,array $ctx,array $plan,int $source,int $at,int $now):array
{
    $next=$plan['check']?$at+$plan['check']:0;
    $result=vp3_dispatch_send_v1($pdo,$ctx,$plan+['due'=>$at+$plan['duration'],'next'=>$next>$now?$next:0],$now,null,$source);
    // An owner receipt stays in Main Feed. Its contents are authorized on read.
    $device=vp3_phone_row_v1($pdo,$ctx[0],$plan['recipients'][0]['device_id']);
    $row=vp3_work_row_v1($pdo,[$ctx[0],$device['id'],$result['new_id']]);
    vp3_work_publish_v1($pdo,$device,$row,$now,false);
    return $result;
}


// Workers use the same owner lock as a manual send or stop. Re-read the
// schedule after acquiring it, so overlapping cron invocations cannot race.
function vp3_delegate_due_v1(PDO $pdo,array $candidate,int $now):array
{
    $uid=(int)$candidate['owner_user_id'];$id=$candidate['plan_id'];
    $ctx=vp3_dispatch_context_v1($pdo,$uid,['agent_id'=>(int)$candidate['agent_id'],'conversation_id'=>(int)$candidate['conversation_id']]);
    $row=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_plans_v1 WHERE owner_user_id=? AND plan_id=?
        AND state='scheduled' AND version=? AND fire_at<=?".vp3_phone_lock_v1($pdo),[$uid,$id,$candidate['version'],$now])->fetch(PDO::FETCH_ASSOC);
    if(!$row)return [];
    $p=json_decode($row['body'],true,16,JSON_THROW_ON_ERROR);
    $cycle=(int)$row['cycle'];$last=(int)$row['last_task'];$at=(int)$row['fire_at'];
    $source=$cycle===0?(int)$row['source_task']:0;
    vp3_dispatch_recipients_v1($pdo,$uid,$p,$now);
    if($source)vp3_delegate_source_v1($pdo,$ctx,$source,$p['revision']);
    $open=false;
    if($last){
        [$user,$principal]=vp3_dispatch_actor_v1($pdo,$ctx);
        $previous=vp3_task_controls_record_v1($pdo,$user,$principal,'task',$last);
        vp3_phone_information_need_v1($previous['archived_at']===null&&$previous['status']!=='cancelled',409);
        $open=$previous['status']!=='completed';
    }
    // During downtime coalesce elapsed slots, never send a backlog or an
    // assignment after its deadline. Do not overlap a pending owner review.
    while($cycle+1<$p['count']&&vp3_delegate_at_v1($p,$cycle+1)<=$now)$at=vp3_delegate_at_v1($p,++$cycle);
    $sent=!$open&&$at+$p['duration']>$now;
    if($sent)$last=vp3_delegate_send_v1($pdo,$ctx,$p,$source,$at,$now)['task'];
    $more=++$cycle<$p['count'];
    $state=$more?'scheduled':($sent?'sent':'attention');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_plans_v1 SET last_task=?,state=?,cycle=?,fire_at=?,body=?,version=version+1,
        updated_epoch=? WHERE owner_user_id=? AND plan_id=?',[$last,$state,$cycle,$more?vp3_delegate_at_v1($p,$cycle):0,
        $more?$row['body']:null,$now,$uid,$id]);
    if(!$sent)vp3_delegate_notice_v1($pdo,$row,$open?'open':'missed');
    return ['sent'=>$sent];
}

function vp3_delegate_notice_v1(PDO $pdo,array $row,string $reason):void
{
    $uid=(int)$row['owner_user_id'];$aid=(int)$row['agent_id'];$cid=(int)$row['conversation_id'];
    $feed=vp3_main_feed_v1($pdo,$uid);
    if(!$feed||$feed['conversation_id']!==$cid||$feed['agent_id']!==$aid)return;
    vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,true,true);
    vp3_phone_chat_store_v1($pdo,$uid,$aid,$cid,'','Private schedule update.','phone_plan',null,$reason);
}

function vp3_delegate_tick_v1(PDO $pdo,int $now):array
{
    $result=['sent'=>0,'alerts'=>0];
    if(!schema_metadata_table_exists($pdo,'vp3_phone_plans_v1'))return $result;
    $candidates=vp3_phone_sql_v1($pdo,"SELECT owner_user_id,agent_id,conversation_id,plan_id,version FROM vp3_phone_plans_v1
        WHERE state='scheduled' AND fire_at<=? ORDER BY fire_at,owner_user_id,plan_id LIMIT 25",[$now]);
    foreach($candidates->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{
            $out=vp3_phone_transaction_v1($pdo,fn()=>vp3_delegate_due_v1($pdo,$row,$now));
            if(!empty($out['sent']))$result['sent']++;
        }catch(Throwable $error){
            // A permanent denial must survive a later re-pair. Database and
            // transient failures roll back everything and can be retried.
            if($error instanceof PDOException||!in_array($error->getCode(),[403,404,409,422,429],true)){
                error_log('Phone schedule deferred · '.get_class($error));continue;
            }
            $changed=vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_plans_v1 SET state='attention',body=NULL,fire_at=0,version=version+1,
                updated_epoch=? WHERE owner_user_id=? AND plan_id=? AND version=? AND state='scheduled'",
                [$now,$row['owner_user_id'],$row['plan_id'],$row['version']])->rowCount();
            if($changed){
                try{vp3_phone_transaction_v1($pdo,static function()use($pdo,$row){
                    vp3_delegate_notice_v1($pdo,$row,'stopped');return [];
                });}catch(Throwable){error_log('Phone schedule notice unavailable.');}
            }
        }
    }
    vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_plans_v1 WHERE state<>'scheduled' AND updated_epoch<?",[$now-VP3_PHONE_INFO_RETENTION_V1]);
    $watch=vp3_phone_sql_v1($pdo,"SELECT owner_user_id,device_id,exchange_id FROM vp3_phone_information_v1
        WHERE work_watch>0 AND work_watch<=? ORDER BY work_watch LIMIT 50",[$now]);
    foreach($watch->fetchAll(PDO::FETCH_ASSOC) as $candidate){
        try{
            $out=vp3_phone_transaction_v1($pdo,static function()use($pdo,$candidate,$now){
                $uid=(int)$candidate['owner_user_id'];
                vp3_phone_account_v1($pdo,$uid,true);
                $r=vp3_work_row_v1($pdo,array_values($candidate));
                if($r['work_watch']<=0||$r['work_watch']>$now)return [];
                $alert=false;
                if(vp3_work_live_v1($r,$now)&&$r['work_due']>$now&&!$r['work_question']
                    &&$r['work_stage']!=='blocked'&&vp3_dispatch_current_v1($pdo,$r)){
                    $route=vp3_dispatch_route_v1($pdo,[$uid,(int)$r['work_agent'],(int)$r['work_chat']],(int)$r['work_id']);
                    $card=vp3_dispatch_card_v1($pdo,$route,$now);
                    $alert=$card['status']==='stalled'&&$card['phones'][0]['exchange_id']===$r['exchange_id'];
                    if($card['last']+86400>$now&&$card['last']+86400<$r['work_due']){
                        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET work_watch=? WHERE owner_user_id=? AND device_id=? AND exchange_id=?',
                            [$card['last']+86400,...vp3_phone_file_scope_v1($r)]);
                        return [];
                    }
                }
                if(!$alert){
                    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET work_watch=0 WHERE owner_user_id=? AND device_id=? AND exchange_id=?',vp3_phone_file_scope_v1($r));
                    return [];
                }
                $updated=vp3_work_write_v1($pdo,$r,[],'stalled',$now);
                vp3_work_publish_v1($pdo,vp3_phone_row_v1($pdo,$uid,$r['device_id']),$updated,$now);
                return ['alert'=>true];
            });
            if($out)$result['alerts']++;
        }catch(Throwable $error){
            if(!($error instanceof PDOException)&&in_array($error->getCode(),[403,404],true))
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET work_watch=0 WHERE owner_user_id=? AND device_id=? AND exchange_id=? AND work_watch<=?',
                    [...array_values($candidate),$now]);
            else error_log('Phone progress check deferred · '.get_class($error));
        }
    }
    return $result;
}
