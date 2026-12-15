<?php
declare(strict_types=1);

require_once __DIR__.'/phone-work-v1.php';

// Keep the original request and each answer in the normal information ledger.
// No second copy of text, files or consent. Old rows are single-turn threads.
const VP3_REQUEST_THREAD_COLUMNS = [
    'thread_root'=>'CHAR(32) NULL','thread_parent'=>'CHAR(32) NULL',
    'thread_step'=>'INT NOT NULL DEFAULT 0','response_review'=>'SMALLINT NOT NULL DEFAULT 0'
];
const VP3_REQUEST_REVIEW_WAKE = 1000000000;

function vp3_request_thread_install_v1(PDO $pdo):void
{
    foreach(VP3_REQUEST_THREAD_COLUMNS+VP3_WORK_COLUMNS_V1 as $column=>$definition){
        if(schema_metadata_column_exists($pdo,'vp3_phone_information_v1',$column))continue;
        try{$pdo->exec("ALTER TABLE vp3_phone_information_v1 ADD COLUMN $column $definition");}
        catch(PDOException $e){if(!schema_metadata_column_exists($pdo,'vp3_phone_information_v1',$column))throw $e;}
    }
    vp3_dispatch_install_v1($pdo);
    vp3_delegate_install_v1($pdo);
    vp3_project_install_v1($pdo);
    schema_metadata_ensure_index($pdo,'vp3_phone_information_v1','idx_phone_work_next_v1',['work_next','owner_user_id']);
}

// Database Upgrade checks all features. Existing assignments and push delivery
// can still operate during the interval before learning storage is installed.
function vp3_request_thread_ready_v1(PDO $pdo):bool
{
    return vp3_request_thread_runtime_ready_v1($pdo)&&vp3_lesson_available_v1($pdo)&&vp3_routine_ready_v1($pdo)&&vp3_recovery_ready_v1($pdo);
}

function vp3_request_thread_runtime_ready_v1(PDO $pdo):bool
{
    foreach(VP3_REQUEST_THREAD_COLUMNS+VP3_WORK_COLUMNS_V1 as $column=>$_)
        if(!schema_metadata_column_exists($pdo,'vp3_phone_information_v1',$column))return false;
    return schema_metadata_table_exists($pdo,'vp3_phone_work_routes_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_plans_v1')&&vp3_project_ready_v1($pdo);
}

function vp3_request_thread_rows_v1(PDO $pdo,array $source,int $now):array
{
    $root=$source['thread_root']??$source['exchange_id'];
    return vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=?
        AND profile_id=? AND profile_revision=? AND created_epoch>? AND (exchange_id=? OR thread_root=?)
        ORDER BY thread_step,created_epoch,exchange_id',
        [$source['owner_user_id'],$source['device_id'],$source['profile_id'],$source['profile_revision'],
         $now-VP3_PHONE_INFO_RETENTION_V1,$root,$root])->fetchAll(PDO::FETCH_ASSOC);
}

// Local suggestions use only the request and the holder's own words. No model
// receives an attachment or caption when a conversation is opened.
function vp3_request_prompts_v1(array $row):array
{
    $answer=mb_substr(trim($row['response']),0,100);
    $context=$answer!==''?'“'.$answer.'”':'“'.mb_substr($row['message'],0,100).'”';
    $repair=preg_match('/\b(leak(?:s|ing)?|broken|repair|damaged|cracked)\b/iu',$row['message'].' '.$answer);
    $clarify=match(true){
        (bool)$repair=>'Where exactly is the problem, and has anything changed since your last update?',
        $row['kind']==='availability'=>'Which time and time zone work best for you?',
        $row['kind']==='file_request'=>'Which section of the file should I review first?',
        $row['kind']==='task'=>'What remains to be done, and when can you finish it?',
        default=>'Can you tell me more about '.$context.'?'
    };
    return ['question'=>$clarify,
        'photo_request'=>$repair?'Please send a closer photo of the affected connection, with the surrounding area in view.':
            'Please send a clearer close-up showing the main detail of '.$context.'.',
        'file_request'=>'Please send the latest document related to '.$context.'.',
        'task'=>($repair?'Please arrange a repair and confirm the appointment for ':'Please follow up and report back on ').$context.'.',
        'personal_task'=>($repair?'Arrange a repair for ':'Follow up on ').$context];
}

function vp3_request_thread_action_v1(PDO $pdo,array $d,array $p,array $source,array $input,int $now):array
{
    vp3_phone_information_need_v1(vp3_request_thread_runtime_ready_v1($pdo),503);
    $uid=(int)$d['owner_user_id'];$id=$source['exchange_id'];$op=$input['operation'];
    $base=['device_id'=>$d['id'],'exchange_id'=>$id];
    vp3_phone_information_need_v1(empty($source['call_companion'])&&vp3_phone_information_test_origin_v1($pdo,$uid,$id)===null
        &&(!empty($source['work_marker'])||vp3_reply_destination_v1($pdo,$uid,(int)$input['agent_id'],(int)$input['conversation_id'],$source)),403);
    $root=$source['thread_root']??$id;
    $rows=vp3_request_thread_rows_v1($pdo,$source,$now);
    $byId=array_column($rows,null,'exchange_id');
    vp3_phone_information_need_v1(isset($byId[$id]),409);
    $link=0;$work=null;$latest=null;$waiting=false;$resolved=false;
    foreach($rows as $r){
        if($r['state']==='completed')$latest=$r;
        if($r['work_link']||$r['work_id'])$link=(int)($r['work_link']?:$r['work_id']);
        if($r['work_id']&&(vp3_work_live_v1($r,$now)||in_array($r['work_stage'],['review','approved'],true)))$work=$r;
        if(in_array(vp3_phone_information_state_v1($r,$p,$now),['pending','accepted'],true))$waiting=true;
        if((int)$r['response_review']===2)$resolved=true;
    }
    $last=end($rows);
    if(!$latest&&!empty($source['work_marker']))$latest=$source;
    vp3_phone_information_need_v1($latest!==null,409);
    $stamp=hash('sha256',json_encode(array_map(static fn($r)=>[$r['exchange_id'],(int)$r['version'],(int)$r['response_review'],(int)$r['work_revision']],$rows)));
    $feed=vp3_main_feed_v1($pdo,$uid);
    $main=$feed&&$feed['agent_id']===(int)$input['agent_id']&&$feed['conversation_id']===(int)$input['conversation_id'];
    $canDispatch=$main&&vp3_dispatch_visible_v1($pdo,$uid,$input);
    $route=null;$card=null;$recover=false;
    if($link&&$canDispatch){
        $ctx=[$uid,$feed['agent_id'],$feed['conversation_id']];
        try{$route=vp3_dispatch_route_v1($pdo,$ctx,$link);}
        catch(RuntimeException $e){if($e->getCode()!==404)throw $e;}
        if($route&&vp3_work_task_open_v1($pdo,$route)){
            $card=vp3_dispatch_card_v1($pdo,$route,$now);
            $recover=$card['status']==='recovery';
            $stamp=hash('sha256',$stamp.$card['stamp']);
        }
    }
    if($op==='thread'){
        $items=[];
        foreach($rows as $r){
            $item=vp3_phone_information_view_v1($r,$p,$now);
            $item['work']=vp3_work_view_v1($r,$p,$now);
            if($item['work']&&($check=vp3_project_review_v1($pdo,$r,$p,$now)))$item['work']['project']=$check;
            if($r['work_stage']==='approved')$item['rating']=json_decode($r['work_rating']??'null',true);
            if(vp3_phone_file_request_kind_v1($r['kind'])&&$r['state']==='completed'){
                $meta=vp3_phone_file_metadata_v1($pdo,vp3_phone_file_scope_v1($r));
                $item['attachment']=vp3_phone_file_view_v1($r,$p,$now,$meta);
            }
            $items[]=$item;
        }
        return $base+['phone'=>vp3_phone_chat_label_v1(['name'=>$source['device_name']]),'items'=>$items,'root'=>$root,'stamp'=>$stamp,'resolved'=>$resolved,'waiting'=>$waiting,
            'linked_task'=>$link,'recover'=>$recover,'coordination'=>$card,'main_feed'=>$main,
            'people'=>$canDispatch&&(!$link||$recover)&&!$waiting&&!$resolved?vp3_dispatch_people_v1($pdo,[$uid,$feed['agent_id'],$feed['conversation_id']],$now):[],
            'learning'=>vp3_work_learning_v1($pdo,$source,(int)$input['conversation_id'],$now),
            'work_marker'=>!empty($source['work_marker']),'active_task'=>$work['exchange_id']??null,'latest'=>$latest['exchange_id'],'prompts'=>vp3_request_prompts_v1($latest)];
    }
    if($op==='thread_file'){
        $r=$byId[vp3_phone_information_id_v1($input['target']??null)]??null;
        vp3_phone_information_need_v1($r&&$r['state']==='completed'&&vp3_phone_file_request_kind_v1($r['kind']),403);
        return $base+['target'=>$r['exchange_id'],'file'=>vp3_phone_file_download_v1($pdo,$r,$p,$now),'photo'=>$r['kind']==='photo_request'];
    }
    // Any change since preview, including an intervening reply from another
    // device, requires a fresh review. A repeat of the old one-click action
    // still returns the same child after a lost HTTP response.
    if($op==='again'){
        $new=vp3_reply_another_id_v1($source);
        if(isset($byId[$new])&&$byId[$new]['thread_parent']===$id)return $base+['new_id'=>$new];
        vp3_phone_information_need_v1($latest['exchange_id']===$id,409);
    }else vp3_phone_information_need_v1(($input['stamp']??null)===$stamp,409);
    if($op==='rate'&&$work){
        vp3_phone_information_need_v1($canDispatch,403);
        vp3_work_rate_v1($pdo,$work,$input,$now);
        return $base;
    }
    vp3_phone_information_need_v1(!$resolved,409);
    if($op==='work'){
        $target=$byId[vp3_phone_information_id_v1($input['target']??null)]??null;
        vp3_phone_information_need_v1($target&&(!$target['work_id']||$target['exchange_id']===($work['exchange_id']??null)),409);
        vp3_work_change_v1($pdo,$d,$p,$target,['version'=>(int)$target['version']]+$input,$now,false,(bool)$main);
        return $base;
    }
    if($op==='offer'||($op==='assign'&&$link)){
        vp3_phone_information_need_v1(!$waiting&&!$work&&(!$link||$recover)&&$main,409);
        $ctx=vp3_dispatch_context_v1($pdo,$uid,$input);
        if($op==='assign')$input['recipients']=[['device_id'=>$d['id'],'generation'=>(int)$d['generation'],
            'profile_id'=>$p['profile_id'],'profile_revision'=>(int)$p['revision']]];
        $sent=vp3_dispatch_send_v1($pdo,$ctx,$input,$now,$route);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET work_link=? WHERE owner_user_id=? AND device_id=? AND exchange_id=?',
            [$sent['task'],...vp3_phone_file_scope_v1($latest)]);
        return $base+$sent;
    }
    if($link&&!$work)vp3_phone_information_need_v1($op==='receive',409);
    if($work)vp3_phone_information_need_v1($op==='receive'||($op==='changes'&&$work['work_stage']==='review'),409);
    else vp3_phone_information_need_v1($op!=='changes',409);
    $scope=vp3_phone_file_scope_v1($latest);
    if(in_array($op,['receive','resolve'],true)){
        $status=$op==='resolve'?2:1;
        vp3_phone_information_need_v1(($status===1||!$waiting)&&(int)$latest['response_review']<$status,409);
        // Keep the submission version stable for Phase 7 verification and file access.
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET response_review=? WHERE owner_user_id=? AND device_id=? AND exchange_id=?',[$status,...$scope]);
        vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'agent_request','id'=>$latest['exchange_id'],
            'revision'=>(int)$p['revision'],'wake_revision'=>VP3_REQUEST_REVIEW_WAKE+$status,
            'expires_epoch'=>min($now+VP3_PHONE_INFO_TTL_V1,(int)$latest['created_epoch']+VP3_PHONE_INFO_RETENTION_V1)],$now);
        return $base+['review'=>$status];
    }
    vp3_phone_information_need_v1(!$waiting&&in_array($op,['again','follow','assign','changes'],true),409);
    $kind=$op==='again'?$source['kind']:($input['kind']??null);
    if(in_array($op,['assign','changes'],true))$kind='task';
    vp3_phone_information_need_v1(in_array($kind,['question','task','availability','photo_request','file_request'],true));
    $message=$op==='again'?$source['message']:vp3_phone_information_text_v1($input['message']??null);
    $new??=bin2hex(random_bytes(16));
    // Creation owns limits, deletion receipts, current permissions and the single push.
    vp3_phone_information_action_v1($pdo,$d,'information_create',[
        'device_id'=>$d['id'],'generation'=>(int)$d['generation'],'profile_id'=>$p['profile_id'],
        'profile_revision'=>(int)$p['revision'],'exchange_id'=>$new,'message'=>$message,'kind'=>$kind
    ],$now,false);
    $write=vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET thread_root=?,thread_parent=?,thread_step=?
        WHERE owner_user_id=? AND device_id=? AND exchange_id=? AND thread_step=0 AND state=\'pending\'',
        [$root,$latest['exchange_id'],1+(int)$last['thread_step'],$uid,$d['id'],$new]);
    vp3_phone_information_need_v1($write->rowCount()===1,409);
    if(in_array($op,['assign','changes'],true))vp3_work_assign_v1($pdo,$d,$p,$new,$input,$now,$work);
    if($op==='assign'){
        $assigned=vp3_work_row_v1($pdo,[$uid,$d['id'],$new]);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET work_link=? WHERE owner_user_id=? AND device_id=? AND exchange_id=?',
            [$assigned['work_id'],...vp3_phone_file_scope_v1($latest)]);
    }
    return $base+['new_id'=>$new];
}
