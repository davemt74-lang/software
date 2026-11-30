<?php
declare(strict_types=1);
require_once __DIR__.'/call-visuals-schema-v1.php';

function vp3_call_visual_plan_v1(string $caption): ?array
{
    if(mb_strlen($caption)>1200||preg_match('~https?://|[\x00-\x1f]~iu',$caption))return null;
    if(!preg_match('/\A(?:hey[, ]+)?(?:agent|assistant|vp3)[,.:]?\s+(?:please\s+)?(.+)\z/isu',trim($caption),$m))return null;
    if(preg_match('/\A(?:create|make|generate)\s+that suggested image[.!]?\z/iu',$m[1]))return ['operation'=>'accept_visual'];
    if(preg_match('/\A(?:skip|cancel|decline)\s+that suggested image[.!]?\z/iu',$m[1]))return ['operation'=>'decline_visual'];
    if(preg_match('/\A(?:build|create|make)\s+(?:me\s+)?(?:an?|one)\s+(?:app|canvas app|interactive tool)\s+(?:for|to|that)\s+(.{3,})\z/isu',$m[1],$p))return ['operation'=>'call_app','prompt'=>$p[1]];
    return null;
}

/** Optional proposals share the already bounded conversation decision; they do not execute an image. */
function vp3_call_visual_context_v1(PDO $pdo,array $user,int $call,int $now): ?array
{
    if(!vp3_call_visuals_ready_v1($pdo))return null;
    $g=vp3_call_image_grant_v1($pdo,$call);
    if(!$g||!(int)$g['visual_suggestions'])return null;
    try{vp3_call_image_authority_v1($pdo,$user,$g,$now);}catch(PDOException $e){throw $e;}catch(RuntimeException){return null;}
    if(vp3_call_image_sql_v1($pdo,'SELECT 1 FROM vp3_call_visual_proposals_v1 WHERE call_id=?',[$call])->fetchColumn())return null;
    if((int)vp3_call_image_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_call_image_requests_v1 WHERE call_id=?',[$call])->fetchColumn()>=2)return null;
    return ['grant_id'=>$g['grant_id'],'instruction'=>'One relevant optional image proposal may be offered. No image is created until the exact addressed acceptance.'];
}
function vp3_call_visual_propose_v1(PDO $pdo,array $user,int $call,int $seq,array $decision,array $context,int $now): string
{
    $g=vp3_call_image_grant_v1($pdo,$call);
    if(!$g||!hash_equals($g['grant_id'],$context['grant_id'])||!(int)$g['visual_suggestions']||!vp3_call_visual_context_v1($pdo,$user,$call,$now))throw new RuntimeException('The visual suggestion permission changed.',409);
    $prompt=$decision['prompt']??null;$title=$decision['title']??null;
    if(!is_string($prompt)||mb_strlen(trim($prompt))<3||mb_strlen($prompt)>1200||!is_string($title)||mb_strlen(trim($title))<3||mb_strlen($title)>60
        ||preg_match('~https?://|[\x00-\x1f]~iu',$prompt.$title))throw new InvalidArgumentException('Use one short visual suggestion.',422);
    $id=agent_event_uuid_v1920();
    vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_visual_proposals_v1(call_id,proposal_id,owner_user_id,grant_id,source_seq,prompt,title,expires_epoch,created_epoch) VALUES(?,?,?,?,?,?,?,?,?)',[$call,$id,(int)$user['id'],$g['grant_id'],$seq,trim($prompt),trim($title),$now+120,$now]);
    $text='I can illustrate '.trim($title).'. Say “Agent, create that suggested image” to continue.';
    vp3_operator_voice_script_v1($text,true);
    vp3_image_lock_conversation_v1($pdo,(int)$user['id'],(int)$g['conversation_id'],(int)$g['agent_id']);
    vp3_call_image_sql_v1($pdo,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)",[$g['conversation_id'],'Optional call image idea: '.trim($title)."\n".trim($prompt)."\nNo image request has started. During this call, say: Agent, create that suggested image.",json_encode(['call_visual_proposal'=>$id],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
    return $text;
}

/** A call-created app uses the existing private Coding queue, model, budget and sandbox. */
function vp3_call_app_origin_current_v1(PDO $pdo,array $user,array $origin,int $run=0,?string $canvas=null,?string $prompt=null): array
{
    if(!vp3_call_visuals_ready_v1($pdo)||array_diff(array_keys($origin),['call_id','grant_id','source_seq','request_id','prompt_hash','agent_id','conversation_id'])
        ||!is_int($origin['call_id']??null)||!is_int($origin['source_seq']??null)||!is_string($origin['request_id']??null))throw new RuntimeException('The saved call app source changed.',409);
    $g=vp3_call_image_grant_v1($pdo,$origin['call_id']);
    if(!$g||!(int)$g['apps_enabled']||!hash_equals($g['grant_id'],(string)($origin['grant_id']??''))||(int)$g['owner_user_id']!==(int)$user['id']
        ||(int)$g['agent_id']!==($origin['agent_id']??null)||(int)$g['conversation_id']!==($origin['conversation_id']??null))throw new RuntimeException('The call app permission changed.',409);
    [$scope]=vp3_call_image_authority_v1($pdo,$user,$g,time());
    if($run>0){
        $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE request_id=? AND owner_user_id=?',[$origin['request_id'],(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
        if(!$r||(int)$r['run_id']!==$run||(int)$r['call_id']!==$origin['call_id']||$r['grant_id']!==$origin['grant_id']||(int)$r['source_seq']!==$origin['source_seq']||$r['prompt_hash']!==($origin['prompt_hash']??null)
            ||($canvas!==null&&$canvas!==$r['canvas_id'])||($prompt!==null&&hash('sha256',$prompt)!==$r['prompt_hash']))throw new RuntimeException('The queued call app source changed.',409);
    }
    return $scope['user'];
}
function vp3_call_app_queue_v1(PDO $pdo,array $user,array $g,string $prompt,int $seq): array
{
    require_once __DIR__.'/coding-canvas-jobs-v1.php';require_once __DIR__.'/canvas-image-chat-v1.php';
    if(!(int)$g['apps_enabled'])throw new RuntimeException('Enable private app drafts for this call first.',403);
    $key=hash('sha256','call-app:'.$g['call_id'].':'.$g['grant_id'].':'.$seq);$request=vp3_canvas_image_chat_uuid_v1($key);
    $origin=['call_id'=>(int)$g['call_id'],'grant_id'=>$g['grant_id'],'source_seq'=>$seq,'request_id'=>$request,'prompt_hash'=>hash('sha256',$prompt),'agent_id'=>(int)$g['agent_id'],'conversation_id'=>(int)$g['conversation_id']];
    return vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$user,$g,$prompt,$seq,$request,$origin):array{
        vp3_image_lock_owner_v1($pdo,(int)$user['id']);vp3_call_app_origin_current_v1($pdo,$user,$origin);
        $old=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE call_id=?',[$g['call_id']])->fetch(PDO::FETCH_ASSOC);
        if($old&&($old['request_id']!==$request||$old['prompt_hash']!==$origin['prompt_hash']))throw new RuntimeException('This call has used its one app draft request.',429);
        $job=vp3_coding_canvas_queue_v1($pdo,$user,(int)$g['agent_id'],(int)$g['conversation_id'],$request,$prompt,callOrigin:$origin);
        if(!$old){
            vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_app_requests_v1(request_id,call_id,owner_user_id,agent_id,conversation_id,grant_id,source_seq,prompt_hash,run_id,canvas_id,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$request,$g['call_id'],(int)$user['id'],$g['agent_id'],$g['conversation_id'],$g['grant_id'],$seq,$origin['prompt_hash'],$job['run_id'],$job['canvas_id'],time()]);
            vp3_image_lock_conversation_v1($pdo,(int)$user['id'],(int)$g['conversation_id'],(int)$g['agent_id']);
            vp3_call_image_sql_v1($pdo,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)",[$g['conversation_id'],'The requested call app is queued in the Coding Agent. Its private draft will appear here. It has not been tested or published.',json_encode(['call_app_run_id'=>$job['run_id']],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
        }
        if(!$old)vp3_call_image_sql_v1($pdo,'UPDATE phone_operator_live_assist_v1 SET last_suggestion_seq=?,last_suggestion_epoch=?,suggestion_attempts=suggestion_attempts+1 WHERE call_id=? AND last_suggestion_seq<?',[$seq,time(),(int)$g['call_id'],$seq]);
        return $job;
    });
}

function vp3_call_app_reconcile_v1(PDO $pdo,array $user,array $request): void
{
    require_once __DIR__.'/coding-canvas-jobs-v1.php';
    $job=vp3_coding_canvas_job_view_v1($pdo,vp3_coding_canvas_job_row_v1($pdo,$user,(int)$request['run_id']));
    if(in_array($job['state'],['queued','running','paused'],true))return;
    vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$user,$request,$job):array{
        vp3_image_lock_owner_v1($pdo,(int)$user['id']);
        $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE request_id=?',[$request['request_id']])->fetch(PDO::FETCH_ASSOC);
        if($r['delivery_state']!=='pending')return [];
        $g=vp3_call_image_grant_v1($pdo,(int)$r['call_id']);vp3_call_image_authority_v1($pdo,$user,$g,time());
        if(!hash_equals($r['grant_id'],$g['grant_id'])||!(int)$g['apps_enabled'])throw new RuntimeException('The app call grant changed.',409);
        $state='none';$item=null;$revision=null;$notice=$job['state']==='ready'?'The private app draft is ready in the original Chat. It is untested and has not been published.':'The call app draft could not be completed. Review its Coding Agent status in the original Chat.';
        $recipient=!(int)$g['app_phone_enabled']?null:vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,time());
        if($job['state']==='ready'&&(int)$g['app_phone_enabled']){
            $state='blocked';
            if($recipient){
                $source=vp3_phone_agent_workspace_source_v1($pdo,$user,(int)$r['agent_id'],'canvas',$r['canvas_id'],time());
                if($source&&$source['target']['revision']===$job['revision']){
                    $row=vp3_phone_agent_workspace_store_v1($pdo,(int)$user['id'],(int)$r['agent_id'],$source,time());$item=$row['item_ref'];$revision=$job['revision'];$state='inbox';
                    $notice='I sent the private app draft preview to the approved phone Inbox. It is untested and has not been published.';
                }
            }
            if($state==='blocked')$notice='The app draft is ready in the original Chat, but its phone preview could not be delivered.';
        }
        vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_app_requests_v1 SET delivery_state=?,delivered_revision=?,item_ref=?,notice=? WHERE request_id=?',[$state,$revision,$item,$notice,$r['request_id']]);
        if($item!==null){try{vp3_phone_push_event_enqueue_v1($pdo,$recipient['device'],['type'=>'agent_item','id'=>$item,'revision'=>(int)$row['revision'],'expires_epoch'=>time()+3600],time());}catch(Throwable){}}
        return [];
    });
}
function vp3_call_app_phone_allowed_v1(PDO $pdo,array $user,string $canvas,array $device,array $enrollment,int $now): bool
{
    if(!vp3_call_visuals_ready_v1($pdo)){
        // Legacy native Canvas readers predate the Coding queue and cannot contain call-created apps.
        if(!schema_metadata_table_exists($pdo,'vp3_coding_canvas_versions_v1')||!schema_metadata_table_exists($pdo,'agent_workflow_runs'))return true;
        // A missing upgrade table cannot turn call-created code into ordinary phone content.
        $q=vp3_call_image_sql_v1($pdo,'SELECT r.goal FROM vp3_coding_canvas_versions_v1 v JOIN agent_workflow_runs r ON r.id=v.run_id WHERE v.canvas_id=? AND r.owner_user_id=? LIMIT 100',[$canvas,(int)$user['id']]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $json)if(isset(json_decode($json,true,16,JSON_THROW_ON_ERROR)['call_origin']))return false;
        return true;
    }
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE canvas_id=? AND owner_user_id=?',[$canvas,(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$r)return true;
    if(table_exists('vp3_phone_canvas_deliveries_v1')){
        $explicit=vp3_call_image_sql_v1($pdo,"SELECT 1 FROM vp3_phone_canvas_deliveries_v1 d JOIN vp3_phone_agent_items_v1 i ON i.item_ref=d.item_ref AND i.owner_user_id=d.owner_user_id WHERE d.owner_user_id=? AND d.device_id=? AND d.grant_id=? AND i.source_kind='canvas' AND i.source_id=? LIMIT 1",[(int)$user['id'],$device['id'],$enrollment['grant_id'],$canvas])->fetchColumn();
        if($explicit)return true; // A later explicit owner send retains its separate native Canvas permission.
    }
    $g=vp3_call_image_grant_v1($pdo,(int)$r['call_id']);
    if(!$g||$r['delivery_state']!=='inbox'||!(int)$g['apps_enabled']||!(int)$g['app_phone_enabled']||!hash_equals($r['grant_id'],$g['grant_id']))return false;
    $recipient=vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,$now);
    if(!$recipient||$recipient['device']['id']!==$device['id']||!hash_equals($recipient['enrollment']['grant_id'],$enrollment['grant_id']))return false;
    $source=vp3_phone_agent_workspace_source_v1($pdo,$user,(int)$r['agent_id'],'canvas',$canvas,$now);
    return $source!==null&&$source['target']['revision']===(int)$r['delivered_revision'];
}
function vp3_call_app_notice_check_v1(PDO $pdo,array $user,int $call,string $text,int $now,bool $claim=false): void
{
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE call_id=? AND owner_user_id=?',[$call,(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
    $g=$r?vp3_call_image_grant_v1($pdo,$call):null;
    if(!$r||!$g||!(int)$g['apps_enabled']||$r['notice']!==$text||(int)$r['notice_claimed']||!hash_equals($r['grant_id'],$g['grant_id']))throw new RuntimeException('The call app notice changed.',409);
    vp3_call_image_authority_v1($pdo,$user,$g,$now);
    if($r['delivery_state']==='inbox'&&!vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,$now))throw new RuntimeException('The app preview phone permission changed.',409);
    if($claim)vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_app_requests_v1 SET notice_claimed=1 WHERE request_id=? AND notice_claimed=0',[$r['request_id']]);
}
