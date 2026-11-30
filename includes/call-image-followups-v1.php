<?php
declare(strict_types=1);
require_once __DIR__.'/call-images-v1.php';

require_once __DIR__.'/call-image-followups-schema-v1.php';
require_once __DIR__.'/canvas-image-chat-v1.php';

/** Historical image review uses the exact original private Chat, not a live-call grant. */
function vp3_call_image_followup_source_v1(PDO $pdo,array $user,int $agent,int $chat,string $generation): array
{
    $principal=['kind'=>$agent>0?'user_agent':'system','owner_user_id'=>(int)$user['id'],'agent_id'=>$agent];
    $user=vp3_image_scope_v1($pdo,$user,$principal,['conversation_id'=>$chat]);
    $row=vp3_image_row_v1($pdo,$user,$generation);
    if((int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat)throw new RuntimeException('Open the original call Chat.',404);
    $request=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=? AND owner_user_id=?',[$generation,(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$request)throw new RuntimeException('This call image is unavailable.',404);
    $call=vp3_call_image_sql_v1($pdo,'SELECT * FROM phone_browser_calls_v1 WHERE id=? AND owner_user_id=?',[$request['call_id'],(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$call||(int)$call['conversation_id']!==$chat||(int)$call['chat_agent_id']!==$agent)throw new RuntimeException('The call image association changed.',409);
    $view=vp3_image_view_v1($pdo,$user,$row);
    if($view['status']!=='completed'||empty($view['asset']['available']))throw new RuntimeException('Choose a completed, available call image.',409);
    require_once __DIR__.'/agent-image-reference-v1.php';$asset=vp3_image_reference_source_v1($pdo,$user,(int)$view['asset']['id'],$pdo->inTransaction());unset($asset['bytes']);
    return compact('user','row','request','call','view','asset')+['hash'=>hash('sha256',json_encode([$generation,$chat,$agent,$asset['revision'],$request['request_key']],JSON_THROW_ON_ERROR))];
}

function vp3_call_image_followup_propose_v1(PDO $pdo,array $user,array $grant,string $generation,string $kind,string $text,string $key): array
{
    if(!vp3_call_image_followups_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for call image follow-ups.',503);
    if(!in_array($kind,['knowledge','reminder'],true)||mb_strlen($text)>1200)throw new InvalidArgumentException('Choose a supported call image follow-up.',422);
    $source=vp3_call_image_followup_source_v1($pdo,$user,(int)$grant['agent_id'],(int)$grant['conversation_id'],$generation);
    $old=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_followups_v1 WHERE request_key=?',[$key])->fetch(PDO::FETCH_ASSOC);
    if($old){if($old['generation_id']!==$generation||$old['kind']!==$kind||$old['request_text']!==$text)throw new RuntimeException('This follow-up request changed.',409);return $old;}
    if((int)vp3_call_image_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_call_image_followups_v1 WHERE call_id=?',[$grant['call_id']])->fetchColumn()>=5)throw new RuntimeException('This call has used its five follow-up proposals.',429);
    $id=vp3_canvas_image_chat_uuid_v1($key);
    vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_image_followups_v1(id,request_key,call_id,owner_user_id,agent_id,conversation_id,generation_id,source_hash,kind,request_text,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
        [$id,$key,$grant['call_id'],(int)$user['id'],$grant['agent_id'],$grant['conversation_id'],$generation,$source['hash'],$kind,$text,time()]);
    vp3_call_image_post_v1($pdo,$source['request'],'Call image '.($kind==='knowledge'?'Knowledge':'reminder').' request: '.$text.' Review the image follow-up in this Chat before saving.');
    return vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_followups_v1 WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
}

function vp3_call_image_summary_v1(PDO $pdo,array $user,int $agent,int $chat,string $public): array
{
    $principal=['kind'=>$agent>0?'user_agent':'system','owner_user_id'=>(int)$user['id'],'agent_id'=>$agent];
    $call=vp3_call_image_sql_v1($pdo,'SELECT * FROM phone_browser_calls_v1 WHERE public_id=? AND owner_user_id=?',[$public,(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$call||(int)$call['conversation_id']!==$chat||(int)$call['chat_agent_id']!==$agent)throw new RuntimeException('Open the original private call Chat.',404);
    $user=vp3_image_scope_v1($pdo,$user,$principal,['conversation_id'=>$chat]);
    $rows=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE call_id=? AND owner_user_id=? ORDER BY created_epoch,notice_seq DESC LIMIT 2',[$call['id'],(int)$user['id']])->fetchAll(PDO::FETCH_ASSOC);
    $review=vp3_call_image_sql_v1($pdo,'SELECT selected_generation_id FROM vp3_call_image_reviews_v1 WHERE call_id=?',[$call['id']])->fetch(PDO::FETCH_ASSOC);$images=[];
    foreach($rows as $index=>$r){
        try{
            $row=vp3_image_row_v1($pdo,$user,$r['generation_id']);
            if((int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat)continue;
            $view=vp3_image_view_v1($pdo,$user,$row);
            $images[]=['id'=>$row['generation_id'],'label'=>'Version '.($index+1),'title'=>$view['title'],'status'=>$view['status'],'selected'=>($review['selected_generation_id']??null)===$row['generation_id'],
                'parent_id'=>$r['parent_generation_id'],'delivery'=>$r['delivery_state'],'displayed_at'=>$r['opened_epoch']===null?null:gmdate('c',(int)$r['opened_epoch']),'asset'=>$view['asset']];
        }catch(PDOException $e){throw $e;}catch(RuntimeException){continue;}
    }
    $followups=[];
    if(vp3_call_image_followups_ready_v1($pdo))foreach(vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_followups_v1 WHERE call_id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? ORDER BY created_epoch,id LIMIT 5',[$call['id'],(int)$user['id'],$agent,$chat])->fetchAll(PDO::FETCH_ASSOC) as $r){
        $followups[]=['id'=>$r['id'],'generation_id'=>$r['generation_id'],'kind'=>$r['kind'],'request'=>$r['request_text'],'state'=>$r['state'],'source_hash'=>$r['source_hash'],'result'=>$r['result_json']===null?null:json_decode($r['result_json'],true,16,JSON_THROW_ON_ERROR)];
    }
    vp3_image_scope_v1($pdo,$user,$principal,['conversation_id'=>$chat]);
    return ['call_id'=>$public,'conversation_id'=>$chat,'agent_id'=>$agent,'state'=>$call['state'],'images'=>$images,'followups'=>$followups,'execution_enabled'=>false];
}

/** Explicit owner review invokes existing Knowledge/reminder writers with a durable action receipt. */
function vp3_call_image_followup_apply_v1(PDO $pdo,array $user,int $agent,int $chat,array $input): array
{
    if(defined('VP3_PHONE_AGENT_NATIVE_V1'))throw new RuntimeException('Use the owner Chat to save call image follow-ups.',403);
    if(!in_array($input['action']??null,['save','cancel'],true)||($input['confirmed']??null)!==true||!is_string($input['proposal_id']??null)||!is_string($input['source_hash']??null))throw new InvalidArgumentException('Review this exact image follow-up before saving.',422);
    return vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$user,$agent,$chat,$input):array{
        vp3_image_lock_owner_v1($pdo,(int)$user['id']);
        $p=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_followups_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?',[$input['proposal_id'],(int)$user['id'],$agent,$chat])->fetch(PDO::FETCH_ASSOC);
        if(!$p)throw new RuntimeException('This image follow-up is unavailable.',404);
        $source=vp3_call_image_followup_source_v1($pdo,$user,$agent,$chat,$p['generation_id']);
        if(!hash_equals($p['source_hash'],$source['hash'])||!hash_equals($p['source_hash'],$input['source_hash']))throw new RuntimeException('The source image changed. Prepare the follow-up again.',409);
        $hash=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
        if($p['state']!=='pending'){
            if($p['input_hash']!==$hash)throw new RuntimeException('This image follow-up already has another decision.',409);
            return json_decode((string)$p['result_json'],true,16,JSON_THROW_ON_ERROR);
        }
        if(($input['action']??'')==='cancel')$result=['state'=>'cancelled'];
        elseif($p['kind']==='knowledge'){
            require_once __DIR__.'/knowledge.php';
            $title=$input['title']??null;$folder=$input['folder_id']??0;$project=$input['project_id']??'';
            if(!is_string($title)||trim($title)===''||mb_strlen($title)>190||!is_int($folder)||$folder<0||!is_string($project))throw new InvalidArgumentException('Choose a Knowledge title and destination.',422);
            if(!personal_capability_has_v242('personal_knowledge.manage',$user))throw new RuntimeException('Knowledge editing is unavailable.',403);
            if($folder>0&&!personal_knowledge_folder($pdo,$user,$folder,true))throw new RuntimeException('The selected Knowledge folder is unavailable.',403);
            if($project!==''){
                require_once __DIR__.'/research-projects-v2060.php';require_once __DIR__.'/project-knowledge-r6.php';try{$destination=capture_r5_project($pdo,$user,$project,'researcher');}catch(RuntimeException $e){throw new RuntimeException('The selected project is unavailable or read-only.',403,$e);}
            }
            $text='Call image: '.($source['view']['title']?:$title)."\nImage: ".media_studio_asset_url((int)$source['asset']['asset_id'])."\nOriginal Chat: ".url('/chat.php?conversation_id='.$chat.'&agent='.($agent?:'system'))."\nCall: ".$source['call']['public_id']."\nGeneration: ".$p['generation_id']."\nSHA-256: ".$source['asset']['sha256']."\n\nRequest: ".$p['request_text'];
            $id=personal_knowledge_store($user,'call-image-followup:'.$p['id'],trim($title),$text,'Saved call image and its original private source.',$folder);
            if($project!=='')vp3_research_event_v2060($pdo,(int)$destination['id'],(int)$user['id'],'knowledge.created','knowledge',(string)$id,['call_image_followup'=>$p['id'],'personal'=>true]);
            $result=['state'=>'completed','kind'=>'knowledge','id'=>$id,'url'=>url('/knowledge.php?edit='.$id),'project_id'=>$project,'folder_id'=>$folder];
        }else{
            require_once __DIR__.'/agent-reminders-v1.php';
            if(!has_permission('chat.access',$user)||!reminder_ready_v1($pdo))throw new RuntimeException('Reminders are unavailable. Run Database Upgrade.',503);
            $schedule=$input['schedule']??null;if(!is_array($schedule)||array_is_list($schedule))throw new InvalidArgumentException('Choose the reminder date, time and timezone.',422);
            if(($schedule['recurrence']??'none')!=='none'||($schedule['delivery']??'chat')!=='chat')throw new InvalidArgumentException('Use one reminder in the original private Chat.',422);
            $result=reminder_execute_locked_v1($pdo,(int)$user['id'],'call-image:'.$agent.':'.$chat,'image_'.$p['id'],json_encode($input,JSON_THROW_ON_ERROR),['operation'=>'create','schedule'=>$schedule],[],$chat,reminder_now_v1(),(string)($schedule['timezone']??''));
            $id=$result['tool_receipt']['record_id']??null;if(!is_int($id)||$id<1||($result['tool_receipt']['status']??null)!=='completed')throw new RuntimeException('The reminder result could not be confirmed.',409);
            $result=['state'=>'completed','kind'=>'reminder','id'=>$id,'url'=>url('/chat.php?conversation_id='.$chat.'&agent='.($agent?:'system'))];
        }
        $again=vp3_call_image_followup_source_v1($pdo,$user,$agent,$chat,$p['generation_id']);if(!hash_equals($source['hash'],$again['hash']))throw new RuntimeException('The source image changed before saving.',409);
        if(($result['kind']??null)==='knowledge'){
            if(!personal_capability_has_v242('personal_knowledge.manage',$again['user'])||($folder>0&&!personal_knowledge_folder($pdo,$again['user'],$folder,true)))throw new RuntimeException('Knowledge destination access changed.',403);
            if($project!=='')capture_r5_project($pdo,$again['user'],$project,'researcher');
        }
        vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_followups_v1 SET state=?,input_hash=?,result_json=?,knowledge_id=?,project_id=?,decided_epoch=? WHERE id=?',[$result['state'],$hash,json_encode($result,JSON_THROW_ON_ERROR),($result['kind']??null)==='knowledge'?$result['id']:null,$result['project_id']??null,time(),$p['id']]);
        return $result;
    });
}

function vp3_call_image_followup_request_v1(PDO $pdo,array $user,int $agent,int $chat,array $input): array
{
    if(defined('VP3_PHONE_AGENT_NATIVE_V1')||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))throw new RuntimeException('Use the original private owner Chat.',403);
    $action=$input['action'];
    $allowed=['action','agent_id','conversation_id','csrf_token','generation_id'];
    if($action==='call_followup_prepare')$allowed=[...$allowed,'kind','request_id'];
    elseif(in_array($action,['call_followup_save','call_followup_cancel'],true))$allowed=[...$allowed,'proposal_id','source_hash','confirmed','title','folder_id','project_id','schedule'];
    elseif($action!=='call_summary'&&$action!=='call_followup_options')throw new InvalidArgumentException('Choose a supported call image action.',422);
    if(array_diff(array_keys($input),$allowed)||!is_string($input['generation_id']??null))throw new InvalidArgumentException('Use this exact call image.',422);
    $source=vp3_call_image_followup_source_v1($pdo,$user,$agent,$chat,$input['generation_id']);
    if($action==='call_followup_options'){
        require_once __DIR__.'/knowledge.php';$projects=[];
        if(personal_capability_has_v242('personal_knowledge.manage',$source['user'])){
            require_once __DIR__.'/research-projects-v2060.php';require_once __DIR__.'/project-knowledge-r6.php';
            if(vp3_research_schema_ready_v2060($pdo))foreach(array_slice(vp3_research_projects_for_user_v2060($pdo,(int)$user['id'],false),0,50) as $p)
                if(vp3_research_role_at_least_v2060($p['role'],'researcher'))$projects[]=['id'=>$p['id'],'title'=>$p['title']];
            $folders=array_map(static fn(array $f):array=>['id'=>(int)$f['id'],'title'=>$f['folder_name']],personal_knowledge_folders($pdo,$source['user']));
        }
        return ['options'=>['knowledge_enabled'=>personal_capability_has_v242('personal_knowledge.manage',$source['user']),'folders'=>$folders??[],'projects'=>$projects]];
    }
    if($action==='call_followup_prepare'){
        if(!is_string($input['request_id']??null)||!in_array($input['kind']??null,['knowledge','reminder'],true))throw new InvalidArgumentException('Choose Knowledge or a reminder.',422);
        vp3_coding_canvas_id_v1($input['request_id']);
        vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$user,$source,$input):array{
            vp3_image_lock_owner_v1($pdo,(int)$user['id']);
            vp3_call_image_followup_propose_v1($pdo,$user,$source['request'],$input['generation_id'],$input['kind'],'Owner requested '.($input['kind']==='knowledge'?'saving this call image to Knowledge.':'a reminder to review this call image.'),
                hash('sha256','owner-image-followup:'.$user['id'].':'.$input['request_id']));return [];
        });
    }elseif(in_array($action,['call_followup_save','call_followup_cancel'],true)){
        $decision=['action'=>$action==='call_followup_cancel'?'cancel':'save'];
        foreach(['proposal_id','source_hash','confirmed','title','folder_id','project_id','schedule'] as $key)if(array_key_exists($key,$input))$decision[$key]=$input[$key];
        $proposal=vp3_call_image_sql_v1($pdo,'SELECT generation_id FROM vp3_call_image_followups_v1 WHERE id=? AND owner_user_id=?',[$input['proposal_id']??'',(int)$user['id']])->fetchColumn();
        if($proposal!==$input['generation_id'])throw new RuntimeException('This follow-up belongs to another call image.',404);
        vp3_call_image_followup_apply_v1($pdo,$user,$agent,$chat,$decision);
    }
    return ['summary'=>vp3_call_image_summary_v1($pdo,$user,$agent,$chat,$source['call']['public_id'])];
}
