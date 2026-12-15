<?php
declare(strict_types=1);
require_once __DIR__.'/phone-project-routines-v1.php';
require_once __DIR__.'/phone-project-learning-v1.php';

// Phone projects store the owner's plan and links to canonical Tasks & Lists
// records. Replies, uploads and their permissions stay in their original thread.
function vp3_project_install_v1(PDO $pdo):void
{
    vp3_lesson_install_v1($pdo);
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_projects_v1(
        owner_user_id INT UNSIGNED NOT NULL, project_id CHAR(32) NOT NULL, agent_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL, title VARCHAR(160) NOT NULL, zone VARCHAR(64) NOT NULL,
        fingerprint CHAR(64) NOT NULL, state VARCHAR(16) NOT NULL, revision INT NOT NULL,
        updated_epoch BIGINT NOT NULL, PRIMARY KEY(owner_user_id,project_id))".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_steps_v1(
        owner_user_id INT UNSIGNED NOT NULL, project_id CHAR(32) NOT NULL, ordinal INT NOT NULL,
        label VARCHAR(90) NOT NULL, prerequisite INT NOT NULL, trigger_on VARCHAR(12) NOT NULL,
        requirement VARCHAR(16) NOT NULL, hold INTEGER NOT NULL, hours_due INT NOT NULL,
        recipient CHAR(32) NULL, payload TEXT NULL, state VARCHAR(16) NOT NULL,
        task_id BIGINT NULL, outcome VARCHAR(4) NULL,
        PRIMARY KEY(owner_user_id,project_id,ordinal), UNIQUE(owner_user_id,task_id))".$suffix);
    schema_metadata_ensure_index($pdo,'vp3_phone_projects_v1','idx_phone_projects_scope',
        ['owner_user_id','agent_id','conversation_id','state','updated_epoch']);
    vp3_routine_install_v1($pdo);
}

function vp3_project_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_projects_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_steps_v1');
}

function vp3_project_step_v1(PDO $pdo,array $r):?array
{
    if(empty($r['work_id'])||!vp3_project_ready_v1($pdo))return null;
    return vp3_phone_sql_v1($pdo,"SELECT s.*,p.agent_id,p.conversation_id,p.revision,p.state AS project_state
        FROM vp3_phone_steps_v1 s JOIN vp3_phone_projects_v1 p ON p.owner_user_id=s.owner_user_id AND p.project_id=s.project_id
        WHERE s.owner_user_id=? AND s.task_id=? AND p.agent_id=? AND p.conversation_id=?",
        [$r['owner_user_id'],$r['work_id'],$r['work_agent'],$r['work_chat']])->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_project_steps_v1(PDO $pdo,int $uid,string $id):array
{
    $rows=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_steps_v1 WHERE owner_user_id=? AND project_id=? ORDER BY ordinal',[$uid,$id]);
    return array_column($rows->fetchAll(PDO::FETCH_ASSOC),null,'ordinal');
}

function vp3_project_binding_v1(PDO $pdo,int $uid,mixed $binding,int $now):array
{
    [$device,$p]=array_values(vp3_dispatch_recipients_v1($pdo,$uid,['recipients'=>[$binding]],$now))[0];
    return ['device_id'=>$device['id'],'generation'=>(int)$device['generation'],'profile_id'=>$p['profile_id'],'profile_revision'=>(int)$p['revision']];
}

// Check the submitted artifact in its original authorization scope both when
// submitting and when approving. A caption or a photo from a prior attempt
// cannot substitute for a current, explicitly shared file.
function vp3_project_check_v1(PDO $pdo,array $r,array $p,int $now,string $need,bool $verifyBytes=false):array
{
    $answer=trim((string)$r['response']);
    $submitted=$r['state']==='completed';
    $good=$answer!=='';$outcome=null;$attached=false;
    $hint=match($need){
        'photo'=>'Share a photo and send a completion note.',
        'file'=>'Share a file and send a completion note.',
        'confirm'=>'Start your reply with Yes or No. Add any details after it.',
        'estimate'=>'Start with the total in USD, for example $125.50 – parts and labor.',
        default=>'Send a written answer for review.'
    };
    if(in_array($need,['photo','file'],true)){
        foreach(vp3_request_thread_rows_v1($pdo,$r,$now) as $child){
            if($child['work_evidence']!==$r['exchange_id']||$child['kind']!==$need.'_request'||$child['state']!=='completed')continue;
            $meta=vp3_phone_file_metadata_v1($pdo,vp3_phone_file_scope_v1($child));
            if(!vp3_phone_file_view_v1($child,$p,$now,$meta))continue;
            if($verifyBytes)vp3_phone_file_download_v1($pdo,$child,$p,$now);
            $attached=true;break;
        }
        $good=$good&&$attached;
        if($attached)$hint=ucfirst($need).' shared. Send your completion note.';
        elseif($submitted)$hint='The required '.$need.' is unavailable. Request a new submission.';
    }
    if($need==='confirm'){
        $good=preg_match('/\A(yes|no)(?=[.!,:]?(?:\s|$))/iu',$answer,$m)===1;
        if($good)$outcome=strtolower($m[1]);
    }
    if($need==='estimate')$good=preg_match('/\A\$?(?:\d{1,7}|\d{1,3}(?:,\d{3}){1,2})(?:\.\d{1,2})?(?:\s|$)/D',$answer)===1;
    if($submitted&&$good)$hint=$r['work_stage']==='approved'?'Approved.':'Required evidence received. Approve if the work matches your instructions or request changes.';
    return ['need'=>$need,'attached'=>$attached,'valid'=>$good,'hint'=>$hint,'outcome'=>$outcome];
}

function vp3_project_review_v1(PDO $pdo,array $r,array $p,int $now):?array
{
    $step=vp3_project_step_v1($pdo,$r);
    if(!$step)return null;
    return ['number'=>(int)$step['ordinal']]+vp3_project_check_v1($pdo,$r,$p,$now,$step['requirement']);
}

function vp3_project_label_v1(mixed $input,int $max):string
{
    $s=vp3_phone_information_text_v1($input);
    vp3_phone_information_need_v1(mb_strlen($s)<=$max&&!preg_match('/\R/u',$s));
    return $s;
}

function vp3_project_get_v1(PDO $pdo,array $ctx,string $id):?array
{
    return vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_projects_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND project_id=?'
        .vp3_phone_lock_v1($pdo),[...$ctx,$id])->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_project_create_v1(PDO $pdo,array $ctx,array $input,int $now,?string $routine=null):array
{
    $id=vp3_phone_information_id_v1($input['project_id']??null);
    $list=$input['steps']??null;
    $title=vp3_project_label_v1($input['title']??null,160);
    $zone=$input['timezone']??'UTC';
    vp3_phone_information_need_v1(is_array($list)&&array_is_list($list)&&count($list)>=2&&count($list)<=8
        &&is_string($zone)&&in_array($zone,DateTimeZone::listIdentifiers(),true));
    $fingerprint=[$list,$title,$zone];
    if(array_key_exists('lesson',$input))$fingerprint[]=$input['lesson'];
    $hash=hash('sha256',json_encode($fingerprint,JSON_THROW_ON_ERROR));
    $old=vp3_project_get_v1($pdo,$ctx,$id);
    if($old){
        vp3_phone_information_need_v1(hash_equals($old['fingerprint'],$hash),409);
        return ['project_id'=>$id,'replayed'=>true];
    }
    $uid=$ctx[0];
    vp3_phone_information_need_v1(!(bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_projects_v1 WHERE owner_user_id=? AND project_id=?',[$uid,$id])->fetchColumn(),409);
    vp3_phone_information_need_v1((int)vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_phone_projects_v1 WHERE owner_user_id=? AND state IN ('active','paused')",[$uid])->fetchColumn()<12,429);
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_projects_v1(owner_user_id,agent_id,conversation_id,project_id,title,zone,fingerprint,state,revision,updated_epoch)
        VALUES(?,?,?,?,?,?,?,'active',0,?)",[...$ctx,$id,$title,$zone,$hash,$now]);
    if(vp3_routine_ready_v1($pdo))vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_project_runs_v1(owner_user_id,project_id,routine_id,started_epoch,finished_epoch,check_epoch)
        VALUES(?,?,?,?,0,?)',[$uid,$id,$routine,$now,$now]);
    foreach(vp3_project_steps_input_v1($pdo,$uid,$list,$now) as $i=>$item){
        ['label'=>$name,'after'=>$after,'when'=>$when,'need'=>$need,'hold'=>$hold,'hours'=>$hours,'recipient'=>$recipient,'message'=>$message]=$item;
        vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_steps_v1(owner_user_id,project_id,ordinal,label,prerequisite,trigger_on,requirement,hold,hours_due,recipient,payload,state)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,'waiting')",[$uid,$id,$i+1,$name,$after,$when,$need,(int)$hold,$hours,$recipient['device_id'],
                json_encode(compact('recipient','message'),JSON_THROW_ON_ERROR)]);
    }
    if(array_key_exists('lesson',$input))vp3_lesson_register_v1($pdo,$ctx,$input,$now);
    return vp3_project_advance_v1($pdo,$ctx,$id,$now,true);
}


// All project mutations run inside the existing owner transaction. Each task
// and its single dispatch round are committed with the step that created it.
function vp3_project_send_v1(PDO $pdo,array $ctx,array $project,array $step,int $now):int
{
    $body=json_decode($step['payload'],true,8,JSON_THROW_ON_ERROR);
    $sent=vp3_dispatch_send_v1($pdo,$ctx,[
        'title'=>$step['label'],'message'=>$body['message'],'recipients'=>[$body['recipient']],
        'due'=>$now+3600*(int)$step['hours_due'],'timezone'=>$project['zone']
    ],$now);
    return $sent['task'];
}

function vp3_project_next_v1(array $step,array $steps):string
{
    $after=(int)$step['prerequisite'];
    if($after===-1){
        foreach($steps as $n=>$prior){
            if($n>=$step['ordinal'])break;
            if(!in_array($prior['state'],['approved','skipped'],true))return 'waiting';
        }
    }elseif($after>0){
        $prior=$steps[$after];
        if($prior['state']==='skipped')return 'skipped';
        if($prior['state']!=='approved')return 'waiting';
        if($step['trigger_on']!=='always'&&$prior['outcome']!==$step['trigger_on'])return 'skipped';
    }
    if(!$step['payload'])return 'attention';
    return $step['hold']?'ready':'send';
}

function vp3_project_advance_v1(PDO $pdo,array $ctx,string $id,int $now,bool $initial=false):array
{
    $uid=$ctx[0];$project=vp3_project_get_v1($pdo,$ctx,$id);
    vp3_phone_information_need_v1($project&&$project['state']==='active',409);
    $steps=vp3_project_steps_v1($pdo,$uid,$id);
    $sent=0;$closed=true;
    foreach($steps as $n=>$step){
        $state=$step['state'];
        if($state==='waiting'){
            $state=vp3_project_next_v1($step,$steps);
            $task=null;
            if($state==='send'){
                // A future phone may have disconnected or exhausted its budget.
                // Keep the approved predecessor and do not partially dispatch.
                $pdo->exec('SAVEPOINT project_send');
                try{
                    $task=vp3_project_send_v1($pdo,$ctx,$project,$step,$now);
                    $state='assigned';$sent++;
                }catch(RuntimeException $e){
                    if($initial||$e instanceof PDOException||!in_array($e->getCode(),[403,404,409,422,429],true))throw $e;
                    $pdo->exec('ROLLBACK TO SAVEPOINT project_send');
                    $state='attention';
                }
                $pdo->exec('RELEASE SAVEPOINT project_send');
            }
            if($state!=='waiting'){
                $keep=$state==='ready';
                vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET state=?,task_id=?,payload=?,recipient=?
                    WHERE owner_user_id=? AND project_id=? AND ordinal=?",[$state,$task,$keep?$step['payload']:null,$keep?$step['recipient']:null,$uid,$id,$n]);
                $steps[$n]['state']=$state;
            }
        }
        if(!in_array($state,['approved','skipped','moved'],true))$closed=false;
    }
    $state=$closed?'complete':'active';
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_projects_v1 SET revision=revision+1,state=?,updated_epoch=? WHERE owner_user_id=? AND project_id=?',[$state,$now,$uid,$id]);
    vp3_project_monitor_v1($pdo,$ctx,$id,$now,false);
    if($closed)vp3_lesson_complete_v1($pdo,$ctx,$id,$now);
    vp3_project_post_v1($pdo,$ctx,$id);
    return ['project_id'=>$id,'state'=>$state,'sent'=>$sent];
}

function vp3_project_post_v1(PDO $pdo,array $ctx,string $id):void
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    $project=vp3_project_get_v1($pdo,$ctx,$id);
    $steps=vp3_project_steps_v1($pdo,$ctx[0],$id);
    $counts=array_count_values(array_column($steps,'state'));
    $label=match($project['state']){
        'complete'=>'Project complete','paused'=>'Project paused','stopped'=>'Future steps stopped',
        default=>(int)$project['revision']===1?'Project started':'Project update'
    };
    $summary=$label.' · '.($counts['approved']??0).' of '.count($steps).' approved';
    foreach(['moved'=>'moved to follow-up','assigned'=>'in progress','ready'=>'awaiting your decision','attention'=>'need a recipient','skipped'=>'skipped'] as $state=>$text)
        if(!empty($counts[$state]))$summary.=' · '.$counts[$state].' '.$text;
    vp3_phone_chat_store_v1($pdo,$ctx[0],$ctx[1],$ctx[2],'',$summary,'project',null,$id);
}

function vp3_project_decide_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    if(in_array($input['operation'],VP3_ROUTINE_OPS_V1,true))return vp3_routine_command_v1($pdo,$ctx,$input,$now);
    if($input['operation']==='project_learn')return vp3_lesson_decide_v1($pdo,$ctx,$input,$now);
    if($input['operation']==='project_start')return vp3_project_create_v1($pdo,$ctx,$input,$now);
    $id=vp3_phone_information_id_v1($input['project_id']??null);
    $project=vp3_project_get_v1($pdo,$ctx,$id);
    vp3_phone_information_need_v1($project&&($project['state']==='active'||($project['state']==='paused'&&$input['operation']==='project_stop'))&&($input['revision']??null)===(int)$project['revision'],409);
    $uid=$ctx[0];
    if($input['operation']==='project_stop'){
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET state='skipped',payload=NULL,recipient=NULL
            WHERE owner_user_id=? AND project_id=? AND task_id IS NULL AND state<>'moved'",[$uid,$id]);
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_projects_v1 SET state='stopped',revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND project_id=?",[$now,$uid,$id]);
        vp3_project_monitor_v1($pdo,$ctx,$id,$now,false);
        vp3_project_post_v1($pdo,$ctx,$id);
        return ['project_id'=>$id,'state'=>'stopped'];
    }
    $n=$input['step']??null;
    vp3_phone_information_need_v1(is_int($n));
    $step=vp3_project_steps_v1($pdo,$uid,$id)[$n]??null;
    vp3_phone_information_need_v1($step&&in_array($step['state'],['attention','ready'],true),409);
    if($input['operation']==='project_skip'){
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET state='skipped',payload=NULL,recipient=NULL
            WHERE owner_user_id=? AND project_id=? AND ordinal=?",[$uid,$id,$n]);
    }else{
        vp3_phone_information_need_v1($input['operation']==='project_release');
        $binding=vp3_project_binding_v1($pdo,$uid,$input['recipient']??null,$now);
        $message=vp3_phone_information_text_v1($input['message']??null);
        $step['payload']=json_encode(['recipient'=>$binding,'message'=>$message],JSON_THROW_ON_ERROR);
        $task=vp3_project_send_v1($pdo,$ctx,$project,$step,$now);
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET state='assigned',task_id=?,payload=NULL,recipient=NULL
            WHERE owner_user_id=? AND project_id=? AND ordinal=?",[$task,$uid,$id,$n]);
    }
    return vp3_project_advance_v1($pdo,$ctx,$id,$now);
}

// Only an explicit, successful owner review can release dependents. A status
// change in Tasks & Lists, phone reply, or automatic analysis cannot do it.
function vp3_project_approved_v1(PDO $pdo,array $step,?string $outcome,int $now):void
{
    $id=$step['project_id'];$ctx=[(int)$step['owner_user_id'],(int)$step['agent_id'],(int)$step['conversation_id']];
    $q=vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET state='approved',outcome=?
        WHERE owner_user_id=? AND project_id=? AND ordinal=? AND state='assigned'",[$outcome,$ctx[0],$id,$step['ordinal']]);
    vp3_phone_information_need_v1($q->rowCount()===1,409);
    if($step['project_state']==='active')vp3_project_advance_v1($pdo,$ctx,$id,$now);
    elseif($step['project_state']==='paused'){
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_projects_v1 SET revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND project_id=?',[$now,$ctx[0],$id]);
        vp3_project_post_v1($pdo,$ctx,$id);
    }
}

// Invalidate unsent instructions as soon as their original grant changes.
// A later re-pair always needs a new recipient choice and fresh instructions.
function vp3_project_fence_v1(PDO $pdo,array $before,int $now):void
{
    if(!vp3_project_ready_v1($pdo))return;
    if(vp3_routine_ready_v1($pdo))vp3_routine_fence_v1($pdo,$before,$now);
    $uid=(int)$before['owner_user_id'];$device=$before['device_id'];
    $ids=vp3_phone_sql_v1($pdo,'SELECT DISTINCT project_id FROM vp3_phone_steps_v1 WHERE owner_user_id=? AND recipient=?',[$uid,$device])->fetchAll(PDO::FETCH_COLUMN);
    foreach($ids as $id){
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET payload=NULL,recipient=NULL,state=CASE WHEN state='ready' THEN 'attention' ELSE state END
            WHERE owner_user_id=? AND project_id=? AND recipient=?",[$uid,$id,$device]);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_projects_v1 SET revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND project_id=?',[$now,$uid,$id]);
    }
}


function vp3_project_board_v1(PDO $pdo,array $ctx,int $now,?string $focus=null,bool $single=false):array
{
    $projects=$single?array_filter([vp3_project_get_v1($pdo,$ctx,$focus)]):vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_projects_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
        ORDER BY CASE WHEN project_id=? THEN 0 WHEN state IN ('active','paused') THEN 1 ELSE 2 END,updated_epoch DESC,project_id LIMIT 20",[...$ctx,$focus])->fetchAll(PDO::FETCH_ASSOC);
    $result=[];$people=null;$recovery=vp3_recovery_ready_v1($pdo);
    foreach($projects as $project){
        $id=$project['project_id'];$parent=null;$links=[];
        foreach(vp3_recovery_links_v1($pdo,$ctx[0],$id) as $link){
            if($link['child_id']===$id)$parent=$link['parent_id'];
            else $links[$link['ordinal']]=$link['child_id'];
        }
        $next=$recovery?(int)vp3_phone_sql_v1($pdo,"SELECT fire_at FROM vp3_phone_routines_v1 WHERE owner_user_id=?
            AND last_project=? AND state='scheduled'",[$ctx[0],$id])->fetchColumn():0;
        $steps=[];$approved=$skipped=$attention=0;
        $raw=vp3_project_steps_v1($pdo,$ctx[0],$id);
        foreach($raw as $n=>$s){
            $card=null;$extra=[];
            $state=$s['state'];$task=(int)$s['task_id'];$phone=null;$advice='';$reply='';$due=0;$missing=false;
            $body=$s['payload']?json_decode($s['payload'],true,8,JSON_THROW_ON_ERROR):null;
            if($state==='approved')$approved++;
            if($state==='skipped')$skipped++;
            if($task&&(in_array($project['state'],['active','paused'],true)||$state==='approved')){
                try{
                    $route=vp3_dispatch_route_v1($pdo,$ctx,$task);
                    if($state==='assigned'){
                        if(!vp3_work_task_open_v1($pdo,$route))throw new RuntimeException('Closed task',404);
                        $card=vp3_dispatch_card_v1($pdo,$route,$now);
                        $due=$card['due'];$state=$card['status'];$advice=$card['advice'];$phone=$card['phones'][0]??null;
                    }
                    if($due&&in_array($s['requirement'],['photo','file'],true)&&($state==='review'||$due-$now<=min(3600,$s['hours_due']*900))){
                        $missing=true;
                        foreach(vp3_dispatch_rows_v1($pdo,$route,$now) as $r){
                            if(!vp3_dispatch_live_v1($r,$now))continue;
                            $proof=vp3_project_check_v1($pdo,$r,['revision'=>(int)$r['profile_revision']],$now,$s['requirement']);
                            if($proof['attached']){$missing=false;break;}
                        }
                    }
                    // Retrieve the answer only from the current grant and round.
                    if(in_array($state,['review','approved'],true)){
                        foreach(vp3_dispatch_rows_v1($pdo,$route,$now) as $r){
                            if($r['state']==='completed'&&$r['work_stage']===$state){
                                $reply=$r['response'];
                                $phone=['phone'=>$r['device_name'],'device_id'=>$r['device_id'],'exchange_id'=>$r['exchange_id'],'version'=>(int)$r['version']];
                                break;
                            }
                        }
                    }
                }catch(RuntimeException $e){
                    if($e instanceof PDOException||$e->getCode()!==404)throw $e;
                    if($state==='assigned'){$state='closed';$advice='Task closed outside review. Reopen it in Tasks & Lists or stop this project.';}
                }
            }
            if($card&&$project['state']==='active'&&$state!=='closed'){
                $risk=vp3_recovery_risk_v1($card,$now,$next,(int)$s['hours_due'],$missing);
                $extra=['risk'=>$risk,'extension'=>$card['extension'],'stamp'=>$card['stamp']];
                if($recovery&&$state!=='review'){
                    $branch=vp3_recovery_branch_v1($raw,$n);
                    $extra['branch']=count($branch)<count($raw)?array_keys($branch):[];
                    $people??=vp3_dispatch_people_v1($pdo,$ctx,$now);
                    $eligible=vp3_recovery_backups_v1($pdo,$ctx,$route,$people);
                    $extra['backups']=array_column(array_column($eligible,'binding'),'device_id');
                }
            }
            if(isset($links[$n]))$extra['followup']=$links[$n];
            if($missing||!empty($extra['risk'])||!empty($extra['extension'])||in_array($state,['attention','ready','closed','blocked','question','stalled','overdue','review','recovery'],true))$attention++;
            $steps[]=$extra+['number'=>$n,'label'=>$s['label'],'after'=>(int)$s['prerequisite'],'when'=>$s['trigger_on'],
                'need'=>$s['requirement'],'hours'=>(int)$s['hours_due'],'hold'=>(bool)$s['hold'],'status'=>$state,
                'task'=>$task,'phone'=>$phone,'advice'=>$advice,'reply'=>$reply,'recipient'=>$s['recipient'],
                'due'=>$due,'missing'=>$missing,'message'=>!$task&&in_array($state,['ready','waiting'],true)?($body['message']??''):''];
        }
        $result[]=['parent'=>$parent,'next'=>$next,'id'=>$project['project_id'],'title'=>$project['title'],'state'=>$project['state'],'revision'=>(int)$project['revision'],
            'approved'=>$approved,'skipped'=>$skipped,'attention'=>$attention,'steps'=>$steps];
    }
    return $result;
}

function vp3_project_card_v1(PDO $pdo,array $record):array
{
    $none=['message'=>'This private phone project is unavailable.','actions'=>[]];
    $uid=(int)$record['owner_user_id'];$feed=vp3_main_feed_v1($pdo,$uid);
    if(!$feed||$feed['agent_id']!==(int)$record['agent_id']||$feed['conversation_id']!==(int)$record['conversation_id']
        ||!vp3_project_ready_v1($pdo))return $none;
    $id=$record['query_hash'];
    $project=vp3_phone_sql_v1($pdo,'SELECT title,state FROM vp3_phone_projects_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND project_id=?',
        [$uid,$feed['agent_id'],$feed['conversation_id'],$id])->fetch(PDO::FETCH_ASSOC);
    if(!$project)return $none;
    $url='chat.php?agent='.($feed['agent_id']?:'system').'&conversation_id='.$feed['conversation_id'].'&phone_project='.$id;
    $message=$project['title']."\n".$record['answer'];
    $actions=[['type'=>'open_url','label'=>'Open project','url'=>url($url)]];
    // A feed entry is a view, never an authorization. Resolve the live problem
    // and offer an exact step preview. Reading a card cannot send work.
    if(str_starts_with($record['answer'],'Project review')){
        if($project['state']!=='active')return ['message'=>$project['title']."\nThis project is ".$project['state'].'.','actions'=>$actions];
        // An old card must never switch to a different step or a new issue.
        $posted=explode("\n",substr($record['answer'],strlen('Project review · ')));
        $ctx=[$uid,$feed['agent_id'],$feed['conversation_id']];
        $current=vp3_project_board_v1($pdo,$ctx,time(),$id,true)[0]??null;
        $message=$project['title']."\nNo intervention needed now.";
        foreach($current?vp3_project_issues_v1($current):[] as $n=>$issues){
            $issues=array_filter($issues,static fn($code)=>in_array('Step '.$n.' · '.VP3_PROJECT_SIGNALS_V1[$code],$posted,true),ARRAY_FILTER_USE_KEY);
            if(!$issues)continue;
            $s=reset($issues);$target=vp3_project_url_v1($ctx,$id,$n);
            $code=array_key_first($issues);
            $reason=$code==='risk'?$s['risk']:VP3_PROJECT_SIGNALS_V1[$code];
            $message=$project['title'].' · Step '.$n.' · '.$s['label']."\n".$reason."\n".vp3_recovery_advice_v1($s);
            $actions=[['type'=>'open_url','label'=>'Review step','url'=>url($target)]];
            if(!empty($s['branch']))$actions[]=['type'=>'open_url','label'=>'Separate follow-up','url'=>url($target.'&phone_review=separate')];
            if(!empty($s['backups']))$actions[]=['type'=>'open_url','label'=>'Review backup','url'=>url($target.'&phone_review=backup')];
            break;
        }
    }
    return compact('message','actions');
}
