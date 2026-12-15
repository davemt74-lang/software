<?php
declare(strict_types=1);
require_once __DIR__.'/phone-delegation-v1.php';
require_once __DIR__.'/phone-projects-v1.php';

// A durable pointer to the owner's task survives a declined or expired phone
// request. It contains no recipients, instructions, history or permissions.
// The active round changes on every handoff, including a return to the same phone.
function vp3_dispatch_install_v1(PDO $pdo):void
{
    $options=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_work_routes_v1(
        owner_user_id INT UNSIGNED NOT NULL, task_id BIGINT NOT NULL, agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL, round_id CHAR(32) NOT NULL, changed_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,task_id))".$options);
    schema_metadata_ensure_index($pdo,'vp3_phone_information_v1','idx_phone_work_route_v1',['owner_user_id','work_id','work_round']);
    // Phase 9 had a single assignment chain. Do not recreate a superseded round.
    $pdo->exec("INSERT INTO vp3_phone_work_routes_v1(owner_user_id,task_id,agent_id,conversation_id,round_id,changed_epoch)
        SELECT i.owner_user_id,i.work_id,MAX(i.work_agent),MAX(i.work_chat),'',MAX(i.updated_epoch)
        FROM vp3_phone_information_v1 i LEFT JOIN vp3_phone_work_routes_v1 t
        ON t.owner_user_id=i.owner_user_id AND t.task_id=i.work_id
        WHERE t.task_id IS NULL AND i.work_id>0 AND i.work_chat>0 AND i.work_round=''
        GROUP BY i.owner_user_id,i.work_id");
    // Remember the originating completed response even if the phone later
    // deletes the declined assignment. Leave pre-existing duplicate tasks alone.
    $legacy=vp3_phone_sql_v1($pdo,"SELECT owner_user_id,device_id,thread_root,MAX(work_id) AS task_id
        FROM vp3_phone_information_v1 WHERE work_round='' AND work_id>0 AND thread_root IS NOT NULL
        GROUP BY owner_user_id,device_id,thread_root",[])->fetchAll(PDO::FETCH_ASSOC);
    foreach($legacy as $root)vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET work_link=?
        WHERE owner_user_id=? AND device_id=? AND exchange_id=? AND work_link=0',
        [$root['task_id'],$root['owner_user_id'],$root['device_id'],$root['thread_root']]);
}

function vp3_dispatch_context_v1(PDO $pdo,int $uid,array $input):array
{
    vp3_phone_account_v1($pdo,$uid,true);
    $feed=vp3_main_feed_v1($pdo,$uid);
    vp3_phone_information_need_v1($feed&&$feed['agent_id']===($input['agent_id']??null)
        &&$feed['conversation_id']===($input['conversation_id']??null),403);
    $ctx=[$uid,$feed['agent_id'],$feed['conversation_id']];
    [$user,$principal]=vp3_dispatch_actor_v1($pdo,$ctx);
    vp3_task_controls_scope_v1($pdo,$user,$principal,$feed['conversation_id']);
    return $ctx;
}

function vp3_dispatch_actor_v1(PDO $pdo,array $ctx):array
{
    [$uid,$agent,$chat]=$ctx;
    $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$agent,$chat,true,true);
    require_once __DIR__.'/agent-task-controls-v1.php';
    if(!function_exists('knowledge_retrieval_v162_owner_session'))require_once __DIR__.'/knowledge-retrieval-v162.php';
    $principal=function_exists('user_agent_principal_v236')?user_agent_principal_v236($scope['user'],$scope['agent']):
        ['kind'=>$agent?'user_agent':'system','owner_user_id'=>$agent?$uid:0,'agent_id'=>$agent,'viewer_user_id'=>$uid];
    return [$scope['user'],$principal];
}

function vp3_dispatch_visible_v1(PDO $pdo,int $uid,array $input):bool
{
    if(!schema_metadata_table_exists($pdo,'agent_task_controls_v1'))return false;
    try{vp3_dispatch_context_v1($pdo,$uid,$input);return true;}
    catch(RuntimeException $e){
        if($e instanceof PDOException||!in_array($e->getCode(),[403,404,503],true))throw $e;
        return false;
    }
}

function vp3_dispatch_bind_v1(PDO $pdo,array $row,string $round,int $now,bool $first):void
{
    $args=[$round,$now,$row['owner_user_id'],$row['work_id'],$row['work_agent'],$row['work_chat']];
    $sql=$first?'INSERT INTO vp3_phone_work_routes_v1(round_id,changed_epoch,owner_user_id,task_id,agent_id,conversation_id) VALUES(?,?,?,?,?,?)':
        'UPDATE vp3_phone_work_routes_v1 SET round_id=?,changed_epoch=? WHERE owner_user_id=? AND task_id=? AND agent_id=? AND conversation_id=? AND round_id=?';
    if(!$first)$args[]=$row['work_round'];
    vp3_phone_information_need_v1(vp3_phone_sql_v1($pdo,$sql,$args)->rowCount()===1,409);
}

// Accepts only current owner/agent/task membership. Native closure and archive
// win over an old browser tab or an offer opened from a previous notification.
function vp3_dispatch_current_v1(PDO $pdo,array $row):bool
{
    if(empty($row['work_id'])||!isset($row['work_round']))return true;
    return vp3_work_task_open_v1($pdo,$row)&&(bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_work_routes_v1
        WHERE owner_user_id=? AND task_id=? AND agent_id=? AND conversation_id=? AND round_id=?',
        [$row['owner_user_id'],$row['work_id'],$row['work_agent'],$row['work_chat'],$row['work_round']])->fetchColumn();
}

function vp3_dispatch_rows_v1(PDO $pdo,array $route,int $now,bool $history=false):array
{
    return vp3_phone_sql_v1($pdo,"SELECT i.*,d.device_name FROM vp3_phone_information_v1 i
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=i.owner_user_id AND d.id=i.device_id AND d.device_status='approved' AND d.expires_at>?
        JOIN vp3_phone_communication_profiles_v1 p ON p.owner_user_id=i.owner_user_id AND p.device_id=i.device_id AND p.profile_id=i.profile_id
            AND p.revision=i.profile_revision AND p.owner_requests=1 AND p.holder_requests=1
        WHERE i.owner_user_id=? AND i.work_id=? AND i.work_agent=? AND i.work_chat=? ".($history?"AND i.work_round<>?":"AND i.work_round=?")." AND i.created_epoch>?
        ORDER BY i.device_id,i.thread_step DESC,i.exchange_id",[$now,$route['owner_user_id'],$route['work_id'],$route['work_agent'],
            $route['work_chat'],$route['work_round'],$now-VP3_PHONE_INFO_RETENTION_V1])->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_dispatch_route_v1(PDO $pdo,array $context,int $id):array
{
    $route=vp3_phone_sql_v1($pdo,"SELECT t.owner_user_id,t.agent_id AS work_agent,t.conversation_id AS work_chat,
        t.round_id AS work_round,t.task_id AS work_id,t.changed_epoch,m.subject,m.metadata_json
        FROM vp3_phone_work_routes_v1 t JOIN agent_memory_items m ON m.user_id=t.owner_user_id AND m.id=t.task_id
        WHERE t.owner_user_id=? AND t.agent_id=? AND t.conversation_id=? AND t.task_id=? AND m.memory_type IN ('task','commitment')
        AND m.is_active=1 AND COALESCE(m.user_agent_id,0)=t.agent_id",[...$context,$id])->fetch(PDO::FETCH_ASSOC);
    vp3_phone_information_need_v1((bool)$route,404);
    return $route;
}

function vp3_dispatch_live_v1(array $row,int $now):bool
{
    return vp3_work_live_v1($row,$now)||($row['state']==='completed'&&$row['work_stage']==='review');
}

// Rank by the two most recent explicit choices on different approved tasks.
// No inference from photos, location, message contents or speed of response.
function vp3_dispatch_people_v1(PDO $pdo,array $ctx,int $now):array
{
    [$uid,$agent,$cid]=$ctx;
    $phones=vp3_phone_sql_v1($pdo,"SELECT d.id,d.device_name,d.generation,p.profile_id,p.revision
        FROM vp3_phone_devices_v1 d JOIN vp3_phone_communication_profiles_v1 p ON p.owner_user_id=d.owner_user_id AND p.device_id=d.id
        WHERE d.owner_user_id=? AND d.device_status='approved' AND d.expires_at>? AND p.owner_requests=1 AND p.holder_requests=1 AND p.revision>0
        ORDER BY d.device_name,d.id",[$uid,$now])->fetchAll(PDO::FETCH_ASSOC);
    $loads=vp3_delegate_load_v1($pdo,$ctx,$now);
    $out=[];
    foreach($phones as $phone){
        $ratings=vp3_phone_sql_v1($pdo,"SELECT work_id,work_rating FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=?
            AND profile_id=? AND profile_revision=? AND work_agent=? AND work_chat=? AND work_stage='approved'
            AND work_rating IS NOT NULL AND created_epoch>? ORDER BY created_epoch DESC,work_id DESC LIMIT 20",
            [$uid,$phone['id'],$phone['profile_id'],$phone['revision'],$agent,$cid,$now-VP3_PHONE_INFO_RETENTION_V1])->fetchAll(PDO::FETCH_ASSOC);
        $votes=[];
        foreach($ratings as $r){
            $choice=json_decode($r['work_rating'],true)['recommend']??null;
            if($choice!==null)$votes[$r['work_id']]??=$choice;
            if(count($votes)===2)break;
        }
        $votes=array_values($votes);
        $preference=$votes===['yes','yes']?'preferred':($votes===['no','no']?'avoid':'');
        $load=$loads[$phone['id']]??['open'=>0,'blocked'=>0,'overdue'=>0,'offers'=>0];
        $cost=$load['open']+3*$load['blocked']+3*$load['overdue']+($preference==='avoid'?4:($preference==='preferred'?-1:0));
        $out[]=['load'=>$load,'cost'=>$cost,'name'=>$phone['device_name'],'preference'=>$preference,'binding'=>[
            'device_id'=>$phone['id'],'generation'=>(int)$phone['generation'],'profile_id'=>$phone['profile_id'],'profile_revision'=>(int)$phone['revision']]];
    }
    usort($out,static fn($a,$b)=>[$a['cost'],$a['load']['offers']]<=>[$b['cost'],$b['load']['offers']]);
    foreach($out as $i=>$entry){
        $out[$i]['suggested']=$i===0&&$entry['preference']!=='avoid'&&
            ($entry['preference']==='preferred'||(isset($out[1])&&$out[1]['cost']>$entry['cost']));
        unset($out[$i]['cost']);
    }
    return $out;
}

function vp3_dispatch_card_v1(PDO $pdo,array $route,int $now):array
{
    $rows=vp3_dispatch_rows_v1($pdo,$route,$now);
    $live=[];$current=[];$reason='No current phone assignment';$stamp=[$route];
    foreach($rows as $r){
        $stamp[]=[$r['device_id'],$r['exchange_id'],$r['version'],$r['work_revision'],$r['state'],vp3_work_live_v1($r,$now)];
        if($r['work_stage']==='changes')continue;
        if(!vp3_dispatch_live_v1($r,$now)){
            if($r['state']==='declined')$reason='Assignment declined';
            elseif($r['state']==='canceled')$reason='Assignment canceled';
            elseif((int)$r['expires_epoch']<=$now)$reason='Assignment expired';
            continue;
        }
        $live[]=$r;
    }
    $r=$live[0]??null;
    $question=false;
    foreach($live as $item){
        if($item['work_question'])$question=true;
        $current[]=['phone'=>$item['device_name'],'device_id'=>$item['device_id'],'exchange_id'=>$item['exchange_id'],
            'version'=>(int)$item['version'],'question'=>(bool)$item['work_question']];
    }
    $last=(int)$route['changed_epoch'];$ping=0;
    if($r)foreach(vp3_work_log_v1($r) as $event){
        if(in_array($event['type'],['started','in_progress','blocked','claimed','ask','answer','snooze','reschedule','extended','photo','file'],true))$last=max($last,(int)$event['at']);
        if($event['type']==='check')$ping=(int)$event['at'];
    }
    $last=max($last,(int)($r['accepted_epoch']??0));
    $due=(int)($r['work_due']??0);
    $shared=$r&&$r['work_stage']==='offered';
    [$state,$advice]=match(true){
        !$r=>['recovery',$reason.'. Choose a phone to continue this task.'],
        $r['work_stage']==='review'=>['review','Review the evidence, then approve or request changes.'],
        $question=>['question','Answer the open question before asking for progress.'],
        $r['work_stage']==='blocked'=>['blocked','Ask what would unblock the work, change the deadline or hand it off.'],
        $due<=$now=>['overdue','Confirm what remains and agree on a new deadline.'],
        $last+86400<=$now=>['stalled',$shared?'No one has claimed this offer. Choose a different phone.':'No recent progress. Ask for an update before reassigning.'],
        $shared=>['offered','Waiting for one phone to claim the task.'],
        $r['state']==='pending'=>['waiting','Waiting for the phone to accept.'],
        default=>['active',vp3_work_advice_v1($r,$now)]
    };
    $history=[];
    foreach(vp3_dispatch_rows_v1($pdo,$route,$now,true) as $prior){
        $history[]=['phone'=>$prior['device_name'],'at'=>(int)$prior['updated_epoch'],
            'state'=>vp3_work_live_v1($prior,$now)?'withdrawn':(in_array($prior['state'],['pending','accepted'],true)?'expired':$prior['work_stage'])];
    }
    usort($history,static fn($a,$b)=>$b['at']<=>$a['at']);
    return ['task'=>(int)$route['work_id'],'title'=>$route['subject'],'status'=>$state,'advice'=>$advice,'due'=>$due,
        'extension'=>$r?vp3_work_extension_v1($r,$now):null,'stage'=>$r['work_stage']??'','phones'=>$current,'history'=>array_slice($history,0,20),'shared'=>$shared,'last'=>$last,
        'can_check'=>$r&&!$shared&&!$question&&$state!=='review'&&$ping+1800<=$now,
        'stamp'=>hash('sha256',json_encode($stamp,JSON_THROW_ON_ERROR))];
}

function vp3_dispatch_board_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    $before=$input['before']??PHP_INT_MAX;
    vp3_phone_information_need_v1(is_int($before)&&$before>0);
    $ids=vp3_phone_sql_v1($pdo,'SELECT task_id FROM vp3_phone_work_routes_v1
        WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND task_id<? ORDER BY task_id DESC LIMIT 51',
        [...$ctx,$before])->fetchAll(PDO::FETCH_COLUMN);
    $out=[];
    foreach(array_slice($ids,0,50) as $id){
        try{$route=vp3_dispatch_route_v1($pdo,$ctx,(int)$id);}
        catch(RuntimeException $e){if($e->getCode()===404)continue;throw $e;}
        if(vp3_work_task_open_v1($pdo,$route))$out[]=vp3_dispatch_card_v1($pdo,$route,$now);
    }
    return ['tasks'=>$out,'routines'=>vp3_routine_list_v1($pdo,$ctx),'projects'=>vp3_project_board_v1($pdo,$ctx,$now,isset($input['project_focus'])?vp3_phone_information_id_v1($input['project_focus']):null),'plans'=>vp3_delegate_plans_v1($pdo,$ctx),'people'=>vp3_dispatch_people_v1($pdo,$ctx,$now),'before'=>count($ids)>50?(int)$ids[49]:null];
}

// All contenders, including other devices, hold the same account row lock.
// A closed offer loses its drafts, unfinished evidence, pending timers and links.
function vp3_dispatch_withdraw_v1(PDO $pdo,array $row,int $now):void
{
    if(!in_array($row['state'],['pending','accepted'],true))return;
    $scope=vp3_phone_file_scope_v1($row);
    vp3_work_transition_v1($pdo,$row,'canceled',$now);
    vp3_reply_clear_v1($pdo,$scope);
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_information_v1 SET state='canceled',work_stage='withdrawn',message='',response='',
        version=version+1,remind_epoch=NULL,updated_epoch=?,announced=1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?",[$now,...$scope]);
}

function vp3_dispatch_claim_v1(PDO $pdo,array $d,array $r,int $now):void
{
    vp3_phone_information_need_v1(vp3_dispatch_current_v1($pdo,$r),409);
    foreach(vp3_dispatch_rows_v1($pdo,$r,$now) as $other){
        if($other['exchange_id']===$r['exchange_id']&&$other['device_id']===$r['device_id'])continue;
        vp3_phone_information_need_v1($other['work_stage']!=='assigned'&&$other['state']!=='accepted',409);
        vp3_dispatch_withdraw_v1($pdo,$other,$now);
    }
    $winner=vp3_work_write_v1($pdo,$r,['work_stage'=>'assigned'],'claimed',$now);
    vp3_work_publish_v1($pdo,$d,$winner,$now);
}

// No content from the previous holder is used to prepare a new offer. Only
// fresh owner-authored instructions and the schedule cross the device boundary.
function vp3_dispatch_recipients_v1(PDO $pdo,int $uid,array $input,int $now):array
{
    $selected=$input['recipients']??null;
    vp3_phone_information_need_v1(is_array($selected)&&array_is_list($selected)&&count($selected)>=1&&count($selected)<=8);
    $phones=[];
    foreach($selected as $binding){
        vp3_phone_information_need_v1(is_array($binding));
        $id=vp3_phone_information_id_v1($binding['device_id']??null);
        vp3_phone_information_need_v1(!isset($phones[$id]));
        $d=vp3_phone_row_v1($pdo,$uid,$id);
        $profile=vp3_phone_information_scope_v1($pdo,$d,$binding,$now,false);
        $phones[$id]=[$d,$profile];
    }
    return $phones;
}

function vp3_dispatch_send_v1(PDO $pdo,array $ctx,array $input,int $now,?array $route=null,int $existing=0):array
{
    [$uid,$aid,$cid]=$ctx;
    $phones=vp3_dispatch_recipients_v1($pdo,$uid,$input,$now);
    $shared=count($phones)>1;$round=bin2hex(random_bytes(16));
    $set=vp3_work_schedule_v1($input,$now,$now)+['work_agent'=>$aid,'work_chat'=>$cid,
        'work_round'=>$round,'work_stage'=>$shared?'offered':'assigned'];
    $message=vp3_phone_information_text_v1($input['message']??null);
    if($route){
        // Retire even a disconnected phone's stale exchange. It must not
        // revive after a credential refresh. No old data is sent to a recipient.
        $prior=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_information_v1 WHERE owner_user_id=? AND work_id=?
            AND work_agent=? AND work_chat=? AND work_round=?",[$uid,$route['work_id'],$aid,$cid,$route['work_round']])->fetchAll(PDO::FETCH_ASSOC);
        foreach($prior as $old)vp3_dispatch_withdraw_v1($pdo,$old,$now);
    }
    $ids=[];
    foreach($phones as $device=>[$d,$profile]){
        $id=bin2hex(random_bytes(16));
        vp3_phone_information_action_v1($pdo,$d,'information_create',[
            'device_id'=>$device,'generation'=>(int)$d['generation'],'profile_id'=>$profile['profile_id'],'profile_revision'=>(int)$profile['revision'],
            'exchange_id'=>$id,'kind'=>'task','message'=>$message],$now,false);
        $r=vp3_work_row_v1($pdo,[$uid,$device,$id]);
        if(!$ids){
            $target=$set+['device_name'=>$shared?'an open group':$d['device_name']]+$r;
            if($route||$existing)$target['work_id']=$route['work_id']??$existing;
            $set['work_id']=vp3_work_task_v1($pdo,$target,$input,($route||$existing)?'reschedule':'save');
            vp3_dispatch_bind_v1($pdo,$route??($set+$r),$round,$now,!$route);
        }
        $row=vp3_work_write_v1($pdo,$r,$set,$set['work_stage'],$now);
        $ids[]=$id;
    }
    return ['task'=>(int)$set['work_id'],'new_id'=>$ids[0],'sent'=>count($ids)];
}

function vp3_dispatch_action_v1(PDO $pdo,int $uid,array $input):array
{
    $now=time();$ctx=vp3_dispatch_context_v1($pdo,$uid,$input);
    vp3_phone_information_need_v1(vp3_request_thread_runtime_ready_v1($pdo),503);
    if(str_starts_with($input['operation'],'project_'))return vp3_project_decide_v1($pdo,$ctx,$input,$now);
    if($input['operation']==='workboard')return vp3_dispatch_board_v1($pdo,$ctx,$input,$now);
    if(in_array($input['operation'],['delegate','stop_plan'],true))return vp3_delegate_command_v1($pdo,$ctx,$input,$now);
    $id=$input['task']??null;
    vp3_phone_information_need_v1(is_int($id)&&$id>0);
    $route=vp3_dispatch_route_v1($pdo,$ctx,$id);
    vp3_phone_information_need_v1(vp3_work_task_open_v1($pdo,$route),409);
    $card=vp3_dispatch_card_v1($pdo,$route,$now);
    vp3_phone_information_need_v1($card['stamp']===($input['stamp']??null),409);
    if($input['operation']==='handoff'){
        vp3_phone_information_need_v1($card['status']!=='review',409);
        return vp3_dispatch_send_v1($pdo,$ctx,$input,$now,$route);
    }
    vp3_phone_information_need_v1($input['operation']==='check_progress'&&$card['can_check'],409);
    $selected=$card['phones'][0];
    $d=vp3_phone_row_v1($pdo,$uid,$selected['device_id']);
    $r=vp3_work_row_v1($pdo,[$uid,$d['id'],$selected['exchange_id']]);
    $note=vp3_phone_information_text_v1($input['note']??null);
    $after=vp3_work_write_v1($pdo,$r,[],'check',$now,$note);
    vp3_work_notify_v1($pdo,$d,$after,$now);
    return ['task'=>$id,'sent'=>1];
}
