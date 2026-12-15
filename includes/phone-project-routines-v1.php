<?php
declare(strict_types=1);
require_once __DIR__.'/phone-project-recovery-v1.php';

// Templates and schedules keep an explicit set of owner instructions. Replies,
// uploads, estimates and sharing grants are never copied into another run.
const VP3_ROUTINE_OPS_V1=['project_retry','project_retry_cancel','project_separate','project_backup','project_template','project_schedule','project_suspend','project_continue','project_remove',
    'project_pause','project_resume','project_edit','project_copy','project_history','project_design'];

function vp3_routine_install_v1(PDO $pdo):void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_routines_v1(
        owner_user_id INT UNSIGNED NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,
        routine_id CHAR(32) NOT NULL,kind VARCHAR(16) NOT NULL,title VARCHAR(160) NOT NULL,
        state VARCHAR(16) NOT NULL,revision INT NOT NULL,signature CHAR(64) NOT NULL,body TEXT NULL,
        fire_at BIGINT NOT NULL,cycle INT NOT NULL,missed INT NOT NULL,last_project CHAR(32) NULL,
        updated_epoch BIGINT NOT NULL,PRIMARY KEY(owner_user_id,routine_id))".$tail);
    schema_metadata_ensure_index($pdo,'vp3_phone_routines_v1','idx_phone_routine_due',['state','fire_at','owner_user_id']);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_project_runs_v1(
        owner_user_id INT UNSIGNED NOT NULL,project_id CHAR(32) NOT NULL,routine_id CHAR(32) NULL,
        started_epoch BIGINT NOT NULL,finished_epoch BIGINT NOT NULL,check_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,project_id))".$tail);
    schema_metadata_ensure_index($pdo,'vp3_phone_project_runs_v1','idx_phone_run_check',['check_epoch','owner_user_id']);
    schema_metadata_ensure_index($pdo,'vp3_phone_project_runs_v1','idx_phone_run_owner',['owner_user_id','started_epoch','project_id']);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_project_signals_v1(
        owner_user_id INT UNSIGNED NOT NULL,project_id CHAR(32) NOT NULL,ordinal INT NOT NULL,
        signal_id CHAR(32) NOT NULL,reason VARCHAR(16) NOT NULL,created_epoch BIGINT NOT NULL,
        cleared_epoch BIGINT NOT NULL,PRIMARY KEY(owner_user_id,signal_id))".$tail);
    schema_metadata_ensure_index($pdo,'vp3_phone_project_signals_v1','idx_phone_signal_open',['owner_user_id','project_id','cleared_epoch']);
    vp3_recovery_install_v1($pdo,$tail);
    // Legacy project start times are unknown. Never turn the last update into a duration.
    $ignore=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
    $pdo->exec($ignore." INTO vp3_phone_project_runs_v1(owner_user_id,project_id,started_epoch,finished_epoch,check_epoch)
        SELECT owner_user_id,project_id,0,CASE WHEN state IN ('complete','stopped') THEN updated_epoch ELSE 0 END,
        CASE WHEN state='active' THEN 1 ELSE 0 END FROM vp3_phone_projects_v1");
}

function vp3_routine_ready_v1(PDO $pdo):bool
{
    foreach(['vp3_phone_routines_v1','vp3_phone_project_runs_v1','vp3_phone_project_signals_v1'] as $name)
        if(!schema_metadata_table_exists($pdo,$name))return false;
    return true;
}

function vp3_routine_get_v1(PDO $pdo,array $ctx,string $id):?array
{
    return vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_routines_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND routine_id=?',
        [...$ctx,$id])->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_routine_map_v1(array $row):array
{
    $p=json_decode($row['body']??'null',true);
    return ['id'=>$row['routine_id'],'revision'=>(int)$row['revision'],'title'=>$row['title'],'kind'=>$row['kind'],
        'state'=>$row['state'],'next'=>(int)$row['fire_at'],'count'=>$p['count']??(int)$row['cycle'],'cycle'=>(int)$row['cycle'],
        'missed'=>(int)$row['missed'],'repeat'=>$p['repeat']??null,'zone'=>$p['timezone']??null,'last'=>$row['last_project']];
}

function vp3_routine_list_v1(PDO $pdo,array $ctx):array
{
    if(!vp3_routine_ready_v1($pdo))return [];
    $rows=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_routines_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
        AND state<>'removed' ORDER BY CASE WHEN state='finished' THEN 1 ELSE 0 END,updated_epoch DESC,routine_id LIMIT 48",$ctx);
    $misses=vp3_recovery_list_v1($pdo,$ctx);
    return array_map(static fn($row)=>vp3_routine_map_v1($row)+['misses'=>$misses[$row['routine_id']]??[]],$rows->fetchAll(PDO::FETCH_ASSOC));
}

// Normalize explicitly allowed fields so arbitrary client metadata cannot be
// replayed as authority to release a step. The same validation runs at dispatch.
function vp3_project_steps_input_v1(PDO $pdo,int $uid,mixed $list,int $now):array
{
    vp3_phone_information_need_v1(is_array($list)&&array_is_list($list)&&count($list)>=2&&count($list)<=8);
    $steps=[];
    foreach($list as $i=>$item){
        vp3_phone_information_need_v1(is_array($item));
        $label=vp3_project_label_v1($item['label']??null,90);
        $after=$item['after']??null;$need=$item['need']??null;$when=$item['when']??'always';
        $hours=$item['hours']??null;$hold=$item['hold']??null;
        vp3_phone_information_need_v1(is_int($after)&&$after>=($i?-1:0)&&$after<=$i
            &&in_array($need,['answer','photo','file','confirm','estimate'],true)
            &&is_int($hours)&&$hours>=1&&$hours<=672&&is_bool($hold)
            &&($when==='always'||($after>0&&$steps[$after-1]['need']==='confirm'&&in_array($when,['yes','no'],true))));
        if(in_array($need,['photo','file'],true))vp3_phone_information_need_v1(vp3_phone_file_available_v1($pdo),503);
        $recipient=vp3_project_binding_v1($pdo,$uid,$item['recipient']??null,$now);
        $message=vp3_phone_information_text_v1($item['message']??null);
        $steps[]=compact('label','after','need','when','hours','hold','recipient','message');
    }
    return $steps;
}

function vp3_routine_fence_v1(PDO $pdo,array $before,int $now):void
{
    $uid=(int)$before['owner_user_id'];
    vp3_recovery_fence_v1($pdo,$uid,$before['device_id']);
    $rows=vp3_phone_sql_v1($pdo,"SELECT routine_id,body FROM vp3_phone_routines_v1 WHERE owner_user_id=? AND body IS NOT NULL",[$uid]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $data=json_decode($row['body'],true,16,JSON_THROW_ON_ERROR);
        foreach($data['steps'] as $step){
            if($step['recipient']['device_id']!==$before['device_id'])continue;
            vp3_recovery_cancel_v1($pdo,$uid,$row['routine_id']);
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_routines_v1 SET body=NULL,state='attention',fire_at=0,
                revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND routine_id=?",[$now,$uid,$row['routine_id']]);
            break;
        }
    }
}

function vp3_routine_command_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    vp3_phone_information_need_v1(vp3_routine_ready_v1($pdo),503);
    vp3_phone_information_need_v1(!array_key_exists('lesson',$input));
    $op=$input['operation'];$uid=$ctx[0];
    if(in_array($op,['project_retry','project_retry_cancel'],true))return vp3_recovery_schedule_v1($pdo,$ctx,$input,$now);
    if(in_array($op,['project_separate','project_backup'],true))return vp3_recovery_decide_v1($pdo,$ctx,$input,$now);
    if($op==='project_history')return vp3_routine_history_v1($pdo,$ctx,$input,$now);
    if($op==='project_copy')return vp3_routine_copy_v1($pdo,$ctx,vp3_phone_information_id_v1($input['project_id']??null),$now);
    if(in_array($op,['project_pause','project_resume','project_edit'],true))return vp3_routine_change_v1($pdo,$ctx,$input,$now);
    $id=vp3_phone_information_id_v1($input['routine_id']??null);
    $row=vp3_routine_get_v1($pdo,$ctx,$id);
    $version=$input['revision']??null;
    vp3_phone_information_need_v1(is_int($version)&&$version>=0);
    $same=$row&&$row['state']!=='removed'&&$version===(int)$row['revision'];
    if($op==='project_design'){
        vp3_phone_information_need_v1($same&&$row['body'],409);
        $data=json_decode($row['body'],true,16,JSON_THROW_ON_ERROR);
        vp3_project_steps_input_v1($pdo,$uid,$data['steps'],$now);
        return ['design'=>$data];
    }
    if(in_array($op,['project_suspend','project_continue','project_remove'],true)){
        vp3_phone_information_need_v1($same,409);
        $state='removed';$at=0;$body=null;
        if($op!=='project_remove'){
            $pause=$op==='project_suspend';
            vp3_phone_information_need_v1($row['state']===($pause?'scheduled':'paused'),409);
            $body=$row['body'];$data=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            $at=(int)$row['fire_at'];$state=$pause?'paused':'scheduled';
            // Resuming a past slot must not send work unannounced. Ask the
            // owner for a new start time and a reviewed schedule instead.
            if(!$pause){
                vp3_phone_information_need_v1($at>$now,409);
                vp3_project_steps_input_v1($pdo,$uid,$data['steps'],$now);
            }
        }
        vp3_recovery_cancel_v1($pdo,$uid,$id);
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_routines_v1 SET state=?,body=?,fire_at=?,revision=revision+1,updated_epoch=?
            WHERE owner_user_id=? AND routine_id=?",[$state,$body,$at,$now,$uid,$id]);
        return ['routine_id'=>$id,'state'=>$state];
    }
    $scheduled=$op==='project_schedule';
    vp3_phone_information_need_v1($scheduled||$op==='project_template');
    $kind=$scheduled?'schedule':'template';$state=$scheduled?'scheduled':'saved';
    $title=vp3_project_label_v1($input['title']??null,160);
    $timezone=$input['timezone']??'UTC';
    vp3_phone_information_need_v1(is_string($timezone)&&in_array($timezone,DateTimeZone::listIdentifiers(),true));
    $steps=vp3_project_steps_input_v1($pdo,$uid,$input['steps']??null,$now);
    $data=compact('title','timezone','steps');$start=0;
    if($scheduled){
        $start=$input['start']??null;$repeat=$input['repeat']??null;$count=$input['count']??null;
        vp3_phone_information_need_v1(is_int($start)&&$start>$now&&$start<=$now+366*86400
            &&in_array($repeat,['once','daily','weekly','monthly'],true)&&is_int($count)
            &&($repeat==='once'?$count===1:($count>=2&&$count<=52)));
        $data+=compact('start','repeat','count');
    }
    $body=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $signature=hash('sha256',$kind.'|'.$version.'|'.$body);
    if($row){
        if($row['state']===$state&&hash_equals($row['signature'],$signature))return ['routine_id'=>$id,'replayed'=>true];
        vp3_phone_information_need_v1($same&&$row['kind']===$kind&&$row['body'],409);
        vp3_recovery_cancel_v1($pdo,$uid,$id);
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_routines_v1 SET title=?,signature=?,body=?,fire_at=?,cycle=0,missed=0,state=?,
            revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND routine_id=?",[$title,$signature,$body,$start,$state,$now,$uid,$id]);
    }else{
        vp3_phone_information_need_v1($version===0&&!vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_routines_v1 WHERE owner_user_id=? AND routine_id=?',[$uid,$id])->fetchColumn(),409);
        vp3_phone_information_need_v1((int)vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_phone_routines_v1 WHERE owner_user_id=?
            AND state NOT IN ('removed','finished')",[$uid])->fetchColumn()<32,429);
        vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_routines_v1(owner_user_id,agent_id,conversation_id,routine_id,kind,title,state,revision,signature,body,fire_at,cycle,missed,updated_epoch)
            VALUES(?,?,?,?,?,?,?,1,?,?,?,0,0,?)",[...$ctx,$id,$kind,$title,$state,$signature,$body,$start,$now]);
    }
    return ['routine_id'=>$id,'state'=>$state];
}

function vp3_routine_change_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    $id=vp3_phone_information_id_v1($input['project_id']??null);$op=$input['operation'];
    $row=vp3_project_get_v1($pdo,$ctx,$id);
    vp3_phone_information_need_v1($row&&in_array($row['state'],['active','paused'],true)
        &&($input['revision']??null)===(int)$row['revision'],409);
    $uid=$ctx[0];$state=$row['state'];
    if($op==='project_edit'){
        $n=$input['step']??null;$hours=$input['hours']??null;
        vp3_phone_information_need_v1(is_int($n)&&is_int($hours)&&$hours>=1&&$hours<=672);
        $s=vp3_project_steps_v1($pdo,$uid,$id)[$n]??null;
        vp3_phone_information_need_v1($s&&$s['state']==='waiting'&&!$s['task_id'],409);
        $message=vp3_phone_information_text_v1($input['message']??null);
        $recipient=vp3_project_binding_v1($pdo,$uid,$input['recipient']??null,$now);
        // An existing release hold is never removed by a reassignment.
        $hold=(int)($s['hold']||($input['hold']??false)===true);
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET recipient=?,payload=?,hold=?,hours_due=?
            WHERE owner_user_id=? AND project_id=? AND ordinal=?",[$recipient['device_id'],
            json_encode(compact('message','recipient'),JSON_THROW_ON_ERROR),$hold,$hours,$uid,$id,$n]);
    }else{
        $pause=$op==='project_pause';
        vp3_phone_information_need_v1($state===($pause?'active':'paused'),409);
        $state=$pause?'paused':'active';
    }
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_projects_v1 SET state=?,revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND project_id=?',
        [$state,$now,$uid,$id]);
    if($op==='project_resume')return vp3_project_advance_v1($pdo,$ctx,$id,$now);
    vp3_project_monitor_v1($pdo,$ctx,$id,$now,false);
    vp3_project_post_v1($pdo,$ctx,$id);
    return ['project_id'=>$id,'state'=>$state];
}

function vp3_routine_copy_v1(PDO $pdo,array $ctx,string $id,int $now):array
{
    $project=vp3_project_get_v1($pdo,$ctx,$id);
    vp3_phone_information_need_v1((bool)$project,404);
    $steps=[];
    foreach(vp3_project_steps_v1($pdo,$ctx[0],$id) as $s){
        $recipient=null;$message='';
        if($s['payload']){
            $body=json_decode($s['payload'],true,8,JSON_THROW_ON_ERROR);
            $recipient=vp3_project_binding_v1($pdo,$ctx[0],$body['recipient'],$now);
            $message=$body['message'];
        }elseif($s['task_id']){
            try{
                $route=vp3_dispatch_route_v1($pdo,$ctx,(int)$s['task_id']);
                foreach(array_reverse(vp3_dispatch_rows_v1($pdo,$route,$now)) as $r){
                    if($r['kind']!=='task'||$r['work_stage']==='withdrawn'||!$r['message'])continue;
                    $device=vp3_phone_row_v1($pdo,$ctx[0],$r['device_id']);
                    $recipient=vp3_project_binding_v1($pdo,$ctx[0],['device_id'=>$r['device_id'],'generation'=>(int)$device['generation'],
                        'profile_id'=>$r['profile_id'],'profile_revision'=>(int)$r['profile_revision']],$now);
                    $message=$r['message'];break;
                }
            }catch(RuntimeException $e){if($e instanceof PDOException||$e->getCode()!==404)throw $e;}
        }
        $steps[]=['recipient'=>$recipient,'message'=>$message,'label'=>$s['label'],'hours'=>(int)$s['hours_due'],
            'need'=>$s['requirement'],'after'=>(int)$s['prerequisite'],'when'=>$s['trigger_on'],'hold'=>(bool)$s['hold']];
    }
    return ['design'=>['title'=>$project['title'],'steps'=>$steps,'timezone'=>$project['zone']]];
}

function vp3_routine_due_v1(PDO $pdo,array $candidate,int $now):bool
{
    $uid=(int)$candidate['owner_user_id'];$id=$candidate['routine_id'];
    $ctx=vp3_dispatch_context_v1($pdo,$uid,['agent_id'=>(int)$candidate['agent_id'],'conversation_id'=>(int)$candidate['conversation_id']]);
    $row=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_routines_v1 WHERE owner_user_id=? AND routine_id=?
        AND revision=? AND state='scheduled' AND fire_at<=?".vp3_phone_lock_v1($pdo),[$uid,$id,$candidate['revision'],$now])->fetch(PDO::FETCH_ASSOC);
    if(!$row)return false;
    $data=json_decode($row['body'],true,16,JSON_THROW_ON_ERROR);
    $cycle=(int)$row['cycle'];$due=(int)$row['fire_at'];$last=$row['last_project'];
    $missed=0;
    while($cycle+1<$data['count']&&vp3_delegate_at_v1($data,$cycle+1)<=$now){
        vp3_recovery_record_v1($pdo,$row,$data,$due,'backlog');
        $due=vp3_delegate_at_v1($data,++$cycle);$missed++;
    }
    $open=vp3_recovery_open_v1($pdo,$ctx,$last);
    $window=min(24,...array_column(array_filter($data['steps'],static fn($s)=>$s['after']===0),'hours'))*3600;
    $sent=!$open&&$due+$window>$now;
    if($sent){
        $last=substr(hash('sha256',$uid.'|'.$id.'|'.$due),0,32);
        $made=vp3_project_create_v1($pdo,$ctx,['project_id'=>$last]+$data,$now,$id);
        vp3_phone_information_need_v1(empty($made['replayed']),409);
    }else{
        vp3_recovery_record_v1($pdo,$row,$data,$due,$open?'overlap':'expired');
        $missed++;
    }
    $more=++$cycle<$data['count'];
    $next=$more?vp3_delegate_at_v1($data,$cycle):0;
    $state=$more?'scheduled':'finished';
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_routines_v1 SET last_project=?,state=?,cycle=?,missed=missed+?,fire_at=?,
        body=?,revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND routine_id=?",
        [$last,$state,$cycle,$missed,$next,$more?$row['body']:null,$now,$uid,$id]);
    if($missed){
        require_once __DIR__.'/phone-tracking-chat-v1.php';
        $text=$missed.($missed===1?' scheduled run was skipped.':' scheduled runs were skipped.').
            ($open?' The earlier project still has open work.':' The start window had passed.');
        vp3_phone_chat_store_v1($pdo,...[...$ctx,'',$text,'routine',null,$id]);
    }
    return $sent;
}

function vp3_routine_tick_v1(PDO $pdo,int $now):array
{
    $result=['started'=>0,'alerts'=>0,'checked'=>0];
    if(!vp3_routine_ready_v1($pdo))return $result;
    $rows=vp3_phone_sql_v1($pdo,"SELECT owner_user_id,agent_id,conversation_id,routine_id,revision FROM vp3_phone_routines_v1
        WHERE state='scheduled' AND fire_at<=? ORDER BY fire_at,owner_user_id,routine_id LIMIT 12",[$now]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{
            if(vp3_phone_transaction_v1($pdo,fn()=>[vp3_routine_due_v1($pdo,$row,$now)])[0])$result['started']++;
        }catch(Throwable $e){
            if($e instanceof PDOException||!in_array($e->getCode(),[403,404,409,422,429],true)){
                error_log('Phone project schedule deferred · '.get_class($e));continue;
            }
            // The failed dispatch rolled back in full. A concurrent stop or edit wins.
            $changed=vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_routines_v1 SET state='attention',fire_at=0,body=NULL,revision=revision+1,updated_epoch=?
                WHERE owner_user_id=? AND routine_id=? AND revision=? AND state='scheduled'",[$now,$row['owner_user_id'],$row['routine_id'],$row['revision']])->rowCount();
            if($changed){
                vp3_recovery_cancel_v1($pdo,(int)$row['owner_user_id'],$row['routine_id']);
                try{
                    vp3_phone_transaction_v1($pdo,static function()use($pdo,$row){
                        require_once __DIR__.'/phone-tracking-chat-v1.php';
                        $uid=(int)$row['owner_user_id'];$aid=(int)$row['agent_id'];$cid=(int)$row['conversation_id'];
                        $feed=vp3_main_feed_v1($pdo,$uid);
                        if(!$feed||$feed['conversation_id']!==$cid||$feed['agent_id']!==$aid)return [];
                        vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,true,true);
                        return vp3_phone_chat_store_v1($pdo,$uid,$aid,$cid,'','Project schedule stopped. Check phone permissions or assignment limits.',
                            'routine',null,$row['routine_id']);
                    });
                }catch(Throwable){error_log('Phone project schedule notice unavailable.');}
            }
        }
    }
    $result['started']+=vp3_recovery_tick_v1($pdo,$now);
    $due=vp3_phone_sql_v1($pdo,"SELECT p.owner_user_id,p.agent_id,p.conversation_id,p.project_id FROM vp3_phone_project_runs_v1 m
        JOIN vp3_phone_projects_v1 p ON p.owner_user_id=m.owner_user_id AND p.project_id=m.project_id
        WHERE m.check_epoch>0 AND m.check_epoch<=? AND p.state='active' ORDER BY m.check_epoch,m.owner_user_id,m.project_id LIMIT 20",[$now]);
    foreach($due->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{
            $result['alerts']+=vp3_phone_transaction_v1($pdo,static function()use($pdo,$row,$now){
                $ctx=vp3_dispatch_context_v1($pdo,(int)$row['owner_user_id'],['agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['conversation_id']]);
                return [vp3_project_monitor_v1($pdo,$ctx,$row['project_id'],$now,true)];
            })[0];
            $result['checked']++;
        }catch(Throwable $e){
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_project_runs_v1 SET check_epoch=? WHERE owner_user_id=? AND project_id=?
                AND check_epoch>0 AND check_epoch<=?",[$now+300,$row['owner_user_id'],$row['project_id'],$now]);
            error_log('Phone project review deferred · '.get_class($e));
        }
    }
    return $result;
}

// One alert per continuous condition. The log stores only reason codes,
// timestamps and opaque IDs. Evidence and estimates stay on the original task.
const VP3_PROJECT_SIGNALS_V1=[
    'risk'=>'Deadline at risk','extension'=>'More time requested',
    'ready'=>'Approval needed','attention'=>'Choose a new recipient','closed'=>'Task closed outside review',
    'blocked'=>'Work blocked','question'=>'Question waiting','stalled'=>'No recent progress',
    'overdue'=>'Past due','missing'=>'Evidence missing','recovery'=>'Reassignment needed'
];

function vp3_project_url_v1(array $ctx,string $id,int $n):string
{
    return 'chat.php?agent='.($ctx[1]?:'system').'&conversation_id='.$ctx[2].'&phone_project='.$id.'&phone_step='.$n;
}

function vp3_project_issues_v1(array $project):array
{
    $issues=[];
    if($project['state']!=='active')return [];
    foreach($project['steps'] as $s){
        $reason=$s['status'];$n=$s['number'];
        if(!empty($s['extension']))$issues[$n]['extension']=$s;
        if(!empty($s['risk']))$issues[$n]['risk']=$s;
        if(isset(VP3_PROJECT_SIGNALS_V1[$reason]))$issues[$n][$reason]=$s;
        if($s['missing'])$issues[$n]['missing']=$s;
    }
    return $issues;
}

function vp3_project_monitor_v1(PDO $pdo,array $ctx,string $id,int $now,bool $publish):int
{
    if(!vp3_routine_ready_v1($pdo))return 0;
    $uid=$ctx[0];$project=vp3_project_board_v1($pdo,$ctx,$now,$id,true)[0]??null;
    if(!$project)return 0;
    $open=vp3_project_issues_v1($project);
    $existing=vp3_phone_sql_v1($pdo,'SELECT signal_id,ordinal,reason FROM vp3_phone_project_signals_v1
        WHERE owner_user_id=? AND project_id=? AND cleared_epoch=0',[$uid,$id])->fetchAll(PDO::FETCH_ASSOC);
    foreach($existing as $old){
        $n=$old['ordinal'];$reason=$old['reason'];
        if(isset($open[$n][$reason]))unset($open[$n][$reason]);
        else vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_project_signals_v1 SET cleared_epoch=? WHERE owner_user_id=? AND signal_id=?',
            [$now,$uid,$old['signal_id']]);
    }
    $notes=[];
    foreach($open as $n=>$issues)foreach($issues as $reason=>$s){
        $signal=bin2hex(random_bytes(16));
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_project_signals_v1(owner_user_id,project_id,ordinal,signal_id,reason,created_epoch,cleared_epoch)
            VALUES(?,?,?,?,?,?,0)',[$uid,$id,$n,$signal,$reason,$now]);
        $notes[]='Step '.$n.' · '.VP3_PROJECT_SIGNALS_V1[$reason];
        // Work exchanges already announce changes, questions and submissions.
        $device=match($reason){'ready'=>$s['recipient'],'risk','missing'=>$s['phone']['device_id']??null,default=>null};
        if($device)vp3_phone_owner_activity_notice_v1($pdo,$uid,$device,'response','project:'.$signal,vp3_project_url_v1($ctx,$id,$n),$now);
    }
    $next=$project['state']==='active'?$now+60:0;
    $finished=in_array($project['state'],['complete','stopped'],true)?$now:0;
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_project_runs_v1 SET check_epoch=?,finished_epoch=? WHERE owner_user_id=? AND project_id=?',
        [$next,$finished,$uid,$id]);
    if($publish&&$notes){
        require_once __DIR__.'/phone-tracking-chat-v1.php';
        vp3_phone_chat_store_v1($pdo,$uid,$ctx[1],$ctx[2],'','Project review · '.implode("\n",$notes),'project',null,$id);
    }
    return count($notes);
}

function vp3_project_quote_v1(string $reply):?int
{
    if(!preg_match('/\A\$?(\d{1,7}|\d{1,3}(?:,\d{3}){1,2})(?:\.(\d{1,2}))?(?:\s|$)/D',trim($reply),$m))return null;
    return (int)str_replace(',','',$m[1])*100+(int)str_pad($m[2]??'',2,'0');
}

function vp3_project_signal_source_v1(PDO $pdo,int $uid,string $device,string $signal,int $now):?array
{
    if(!vp3_routine_ready_v1($pdo))return null;
    require_once __DIR__.'/main-feed-v1.php';
    $feed=vp3_main_feed_v1($pdo,$uid);
    if(!$feed)return null;
    $ctx=[$uid,$feed['agent_id'],$feed['conversation_id']];
    $row=vp3_phone_sql_v1($pdo,'SELECT project_id,ordinal,reason FROM vp3_phone_project_signals_v1
        WHERE owner_user_id=? AND signal_id=? AND cleared_epoch=0',[$uid,$signal])->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    $id=$row['project_id'];$n=(int)$row['ordinal'];$reason=$row['reason'];
    $project=vp3_project_board_v1($pdo,$ctx,$now,$id,true)[0]??null;
    if(!$project)return null;
    $step=vp3_project_issues_v1($project)[$n][$reason]??null;
    if(!$step||($step['recipient']??$step['phone']['device_id']??null)!==$device)return null;
    if($reason==='ready'){
        $raw=vp3_project_steps_v1($pdo,$uid,$id)[$n];
        $binding=json_decode($raw['payload'],true,8,JSON_THROW_ON_ERROR)['recipient'];
        try{vp3_project_binding_v1($pdo,$uid,$binding,$now);}
        catch(RuntimeException $e){if($e instanceof PDOException)throw $e;return null;}
    }
    $summary=$project['approved'].' of '.count($project['steps']).' approved · '.$project['title'].' · '.$step['label'];
    $prior=$project['steps'][$step['after']-1]??null;
    if($prior&&$prior['need']==='estimate'&&$prior['status']==='approved'&&($cost=vp3_project_quote_v1($prior['reply']))!==null)
        $summary=$prior['phone']['phone'].' quoted $'.number_format($cost/100,2).' · '.$summary;
    return ['action'=>VP3_PROJECT_SIGNALS_V1[$reason].' · Step '.$n,'summary'=>$summary];
}

// Resolve decision links again when rendering an existing Morning Briefing.
function vp3_routine_brief_v1(PDO $pdo,array $ctx,int $now):array
{
    if(!vp3_routine_ready_v1($pdo))return [];
    $rows=vp3_phone_sql_v1($pdo,"SELECT s.signal_id,s.ordinal,s.reason,s.project_id FROM vp3_phone_project_signals_v1 s
        JOIN vp3_phone_projects_v1 p ON p.owner_user_id=s.owner_user_id AND p.project_id=s.project_id
        WHERE p.owner_user_id=? AND p.agent_id=? AND p.conversation_id=? AND p.state='active' AND s.cleared_epoch=0
        AND s.reason IN ('risk','extension','ready','attention','missing','closed','recovery','stalled','overdue')
        ORDER BY CASE WHEN s.reason='ready' THEN 0 ELSE 1 END,s.created_epoch,s.ordinal LIMIT 12",$ctx);
    $out=[];$boards=[];
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $id=$row['project_id'];$n=(int)$row['ordinal'];$reason=$row['reason'];
        $p=$boards[$id]??=vp3_project_board_v1($pdo,$ctx,$now,$id,true)[0]??null;
        if(!$p||!isset(vp3_project_issues_v1($p)[$n][$reason]))continue;
        $out[$row['signal_id']]=['title'=>$p['title'].' · Step '.$n,'url'=>url(vp3_project_url_v1($ctx,$id,$n)),
            'advice'=>VP3_PROJECT_SIGNALS_V1[$reason].' · '.$p['steps'][$n-1]['label']];
    }
    return $out;
}

function vp3_routine_history_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    $filter=isset($input['routine_id'])?vp3_phone_information_id_v1($input['routine_id']):null;
    $q=vp3_phone_sql_v1($pdo,"SELECT m.*,p.state,p.title FROM vp3_phone_project_runs_v1 m
        JOIN vp3_phone_projects_v1 p ON p.owner_user_id=m.owner_user_id AND p.project_id=m.project_id
        WHERE p.owner_user_id=? AND p.agent_id=? AND p.conversation_id=? ".($filter?'AND m.routine_id=?':'')."
        ORDER BY m.started_epoch DESC,p.updated_epoch DESC,p.project_id LIMIT 50",$filter?[...$ctx,$filter]:$ctx);
    $runs=[];$freq=[];$uid=$ctx[0];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $id=$row['project_id'];$start=(int)$row['started_epoch'];$end=(int)$row['finished_epoch'];
        $problems=vp3_phone_sql_v1($pdo,"SELECT DISTINCT reason FROM vp3_phone_project_signals_v1
            WHERE owner_user_id=? AND project_id=? AND reason NOT IN ('ready','question') ORDER BY reason",[$uid,$id])->fetchAll(PDO::FETCH_COLUMN);
        $issues=[];
        foreach($problems as $reason){
            $label=VP3_PROJECT_SIGNALS_V1[$reason];$issues[]=$label;$freq[$label]=($freq[$label]??0)+1;
        }
        $cents=null;$approved=$skipped=0;$unavailable=0;
        $steps=vp3_project_steps_v1($pdo,$uid,$id);
        foreach($steps as $s){
            if($s['state']==='skipped')$skipped++;
            if($s['state']!=='approved')continue;
            $approved++;
            if($s['requirement']!=='estimate')continue;
            // Read only the approved answer in the current round and grant.
            $value=null;
            try{
                $route=vp3_dispatch_route_v1($pdo,$ctx,(int)$s['task_id']);
                foreach(vp3_dispatch_rows_v1($pdo,$route,$now) as $r){
                    if($r['state']==='completed'&&$r['work_stage']==='approved'){$value=vp3_project_quote_v1($r['response']);break;}
                }
            }catch(RuntimeException $e){if($e instanceof PDOException||$e->getCode()!==404)throw $e;}
            if($value===null)$unavailable++;else $cents=($cents??0)+$value;
        }
        $runs[]=['id'=>$id,'title'=>$row['title'],'state'=>$row['state'],'routine'=>$row['routine_id'],'start'=>$start,
            'end'=>$end,'seconds'=>$start?max(0,($end?:$now)-$start):null,'approved'=>$approved,'skipped'=>$skipped,
            'total'=>count($steps),'quoted_cents'=>$cents,'unavailable'=>$unavailable,'issues'=>$issues];
    }
    arsort($freq);
    return ['runs'=>$runs,'patterns'=>array_filter($freq,static fn($n)=>$n>1)];
}
