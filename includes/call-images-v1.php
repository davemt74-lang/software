<?php
declare(strict_types=1);
require_once __DIR__.'/conversation-images-schema-v1.php';
require_once __DIR__.'/agent-image-generation-v1.php';
require_once __DIR__.'/call-image-review-v1.php';
require_once __DIR__.'/call-visuals-v1.php';

function vp3_call_image_sql_v1(PDO $pdo,string $sql,array $args=[]): PDOStatement
{
    $q=$pdo->prepare($sql);$q->execute($args);return $q;
}
function vp3_call_image_grant_v1(PDO $pdo,int $id): ?array
{
    if(!vp3_conversation_images_ready_v1($pdo))return null;
    return vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_grants_v1 WHERE call_id=?',[$id])->fetch(PDO::FETCH_ASSOC)?:null;
}
/** A matching phone number identifies a contact, never permission to its handset. */
function vp3_call_image_recipient_v1(PDO $pdo,array $user,array $call,int $agent,int $now): ?array
{
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    require_once __DIR__.'/phone-caller-contacts-v1.php';
    if(!vp3_phone_agent_workspace_ready_v1($pdo)||!vp3_phone_caller_contacts_table_v1($pdo,'crm_contacts'))return null;
    $peer=(string)$call['peer_e164'];$digits=substr($peer,1);$keys=[$digits,'00'.$digits];
    if(strlen($digits)===11&&$digits[0]==='1')$keys[]=substr($digits,1);
    $marks=implode(',',array_fill(0,count($keys),'?'));$channels=vp3_phone_caller_contacts_table_v1($pdo,'crm_contact_phones');
    $join=$channels?' LEFT JOIN crm_contact_phones p ON p.contact_id=c.id':'';
    $where=vp3_phone_caller_contacts_sql_digits_v1('c.phone')." IN ($marks)";$args=[(int)$user['id'],...$keys];
    if($channels){$where.=' OR '.vp3_phone_caller_contacts_sql_digits_v1('p.phone_normalized')." IN ($marks)";$args=[...$args,...$keys];}
    $rows=vp3_call_image_sql_v1($pdo,"SELECT DISTINCT c.id,c.connected_phone_id FROM crm_contacts c$join WHERE c.owner_user_id=? AND c.status<>'archived' AND ($where) LIMIT 2",$args)->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==1||!is_string($rows[0]['connected_phone_id'])||!preg_match('/^[a-f0-9]{32}$/D',$rows[0]['connected_phone_id']))return null;
    $id=$rows[0]['connected_phone_id'];$owner=(int)$user['id'];
    $d=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$owner,$id])->fetch(PDO::FETCH_ASSOC);
    $e=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$id);
    if(!$d||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now||!$e||!(int)$e['enabled']
        ||(int)$e['selected_agent_id']!==$agent||!hash_equals($e['credential_hash'],$d['token_hash'])
        ||!hash_equals($e['owner_fingerprint'],hash('sha256',$owner.':'.($user['password_hash']??'')))
        ||!vp3_phone_agent_device_marker_v1($pdo,$e))return null;
    vp3_phone_agent_workspace_chat_v1($pdo,$owner,$agent,(int)$e['conversation_id']);
    return ['device'=>$d,'enrollment'=>$e];
}
function vp3_call_image_settings_v1(PDO $pdo,array $scope,string $public,string $token,string $participation,int $now,?array $save=null): array
{
    if(!vp3_conversation_images_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for images during calls.',503);
    return vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$scope,$public,$token,$participation,$now,$save):array{
        $fresh=vp3_operator_live_lock_owner_v1($pdo,$scope);$call=vp3_operator_live_call_v1($pdo,$fresh,$public,$now,true);
        $session=vp3_operator_live_row_v1($pdo,(int)$call['id'],true);$assist=vp3_operator_live_assist_row_v1($pdo,(int)$call['id'],true);
        if(!vp3_operator_live_session_matches_v1($session,$call,$fresh,$token,$now)||!$assist||$assist['capture_mode']!=='both'||!(int)$assist['suggestions_enabled'])
            throw new RuntimeException('The live Agent call permission changed.',409);
        // Caption processing may continue while the owner changes metadata-only image settings.

        $part=vp3_operator_participation_check_v1($pdo,(int)$call['id'],$participation,$now);
        $old=vp3_call_image_grant_v1($pdo,(int)$call['id']);$recipient=vp3_call_image_recipient_v1($pdo,$fresh['user'],$call,$fresh['agent_id'],$now);
        if($save!==null){
            if(!is_bool($save['enabled']??null)||!is_bool($save['send_to_phone']??null)||!is_int($save['expected_revision']??null)
                ||$save['expected_revision']!==(int)($old['revision']??0)||($save['send_to_phone']&&(!$save['enabled']||!$recipient)))throw new RuntimeException('Reload the current call image settings and approved phone.',409);
            $values=[$fresh['owner_user_id'],$fresh['agent_id'],$fresh['conversation_id'],bin2hex(random_bytes(32)),(int)$save['enabled'],(int)($old['revision']??0)+1,
                hash('sha256',$fresh['owner_user_id'].':'.($fresh['user']['password_hash']??'')),hash('sha256',$token),hash('sha256',$participation),(int)$part['control_revision'],
                $save['send_to_phone']?$recipient['device']['id']:null,$save['send_to_phone']?json_encode($recipient['enrollment'],JSON_THROW_ON_ERROR):null,$now];
            if($old)vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_grants_v1 SET owner_user_id=?,agent_id=?,conversation_id=?,grant_id=?,enabled=?,revision=?,owner_fingerprint=?,session_hash=?,participation_hash=?,control_revision=?,device_id=?,enrollment_json=?,created_epoch=? WHERE call_id=?',[...$values,(int)$call['id']]);
            else vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_image_grants_v1(owner_user_id,agent_id,conversation_id,grant_id,enabled,revision,owner_fingerprint,session_hash,participation_hash,control_revision,device_id,enrollment_json,created_epoch,call_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[...$values,(int)$call['id']]);
            if(vp3_call_image_review_ready_v1($pdo)){
                $refs=$save['reference_enabled']??false;if(!is_bool($refs)||($refs&&(!$save['enabled']||!$save['send_to_phone'])))throw new InvalidArgumentException('Enable image sharing before caller reference photos.',422);
                vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_grants_v1 SET reference_enabled=? WHERE call_id=?',[(int)$refs,(int)$call['id']]);
            }
            if(vp3_call_visuals_ready_v1($pdo)){
                foreach(['visual_suggestions','apps_enabled','app_phone_enabled'] as $field){$value=$save[$field]??false;if(!is_bool($value)||($value&&(!$save['enabled']||($field==='app_phone_enabled'&&(!$save['send_to_phone']||empty($save['apps_enabled']))))))throw new InvalidArgumentException('Choose the current call visual permissions.',422);
                    vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_grants_v1 SET '.$field.'=? WHERE call_id=?',[(int)$value,(int)$call['id']]);}
            }
            $old=vp3_call_image_grant_v1($pdo,(int)$call['id']);
        }
        return ['call_id'=>$public,'revision'=>(int)($old['revision']??0),'enabled'=>$old!==null&&(bool)$old['enabled']
            &&hash_equals($old['participation_hash'],hash('sha256',$participation))&&(int)$old['control_revision']===(int)$part['control_revision'],
            'send_to_phone'=>$old!==null&&$old['device_id']!==null,'phone_available'=>$recipient!==null,
            'visuals_available'=>vp3_call_visuals_ready_v1($pdo),'visual_suggestions'=>(bool)($old['visual_suggestions']??false),'apps_enabled'=>(bool)($old['apps_enabled']??false),'app_phone_enabled'=>(bool)($old['app_phone_enabled']??false),'reference_enabled'=>(bool)($old['reference_enabled']??false),'collaboration_available'=>vp3_call_image_review_ready_v1($pdo)];
    });
}
/** Re-evaluate native authority at admission, provider dispatch, and publication. No browser session is invented. */
function vp3_call_image_authority_v1(PDO $pdo,array $user,array $grant,int $now): array
{
    require_once __DIR__.'/phone-workspace-v1.php';
    require_once __DIR__.'/agent-operator-live-v1.php';
    $scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>(int)$grant['agent_id'],'conversation_id'=>(int)$grant['conversation_id']]);
    $raw=vp3_call_image_sql_v1($pdo,'SELECT public_id FROM phone_browser_calls_v1 WHERE id=? AND owner_user_id=?',[(int)$grant['call_id'],(int)$user['id']])->fetchColumn();
    $call=vp3_operator_live_call_v1($pdo,$scope,(string)$raw,$now,true);$id=(int)$call['id'];
    $g=vp3_call_image_grant_v1($pdo,$id);$s=vp3_operator_live_row_v1($pdo,$id,true);$p=vp3_operator_participation_row_v1($pdo,$id,true);$a=vp3_operator_live_assist_row_v1($pdo,$id,true);
    if(!$g||!(int)$g['enabled']||!hash_equals($g['grant_id'],$grant['grant_id'])||!$s||$s['state']!=='active'||(int)$s['expires_epoch']<=$now
        ||(int)$s['consent_epoch']>$now||!hash_equals($s['token_hash'],$g['session_hash'])||(int)$s['owner_user_id']!==(int)$user['id']
        ||(int)$s['conversation_id']!==$scope['conversation_id']||(int)$s['chat_agent_id']!==$scope['agent_id']
        ||(int)$s['agent_id']!==(int)$call['agent_id']||(int)$s['number_id']!==(int)$call['phone_number_id']||(int)$s['policy_revision']!==$call['live_policy_revision']
        ||!$p||$p['state']!=='active'||(int)$p['expires_epoch']<=$now||!hash_equals($p['token_hash'],$g['participation_hash'])
        ||(int)$p['control_revision']!==(int)$g['control_revision']||!$a||$a['capture_mode']!=='both'||!(int)$a['suggestions_enabled']
        ||!hash_equals($g['owner_fingerprint'],hash('sha256',$user['id'].':'.($scope['user']['password_hash']??''))))throw new RuntimeException('call_image_permission_changed',409);
    return [$scope,$call,$s,$p,$a];
}
function vp3_call_image_plan_v1(string $text): ?array
{
    require_once __DIR__.'/chat-image-composer-v1.php';
    $text=trim($text);if(mb_strlen($text)>1200||!vp3_chat_image_reference_intent_allowed_v1($text))return null;
    if(!preg_match('/\A(?:hey[, ]+)?(?:agent|assistant|vp3)[,.:]?\s+(?:(?:please\s+)|(?:(?:can|could|would)\s+you\s+)(?:please\s+)?)?(?:create|generate|draw|make|render)\s+(?:me\s+)?(?:(?:an?|one)\s+)?(?:image|picture|illustration)\s+(?:of|showing|for)\s+(.{3,})\z/isu',$text,$m))return null;
    return vp3_image_text_plan_v1(['prompt'=>$m[1],'count'=>1]);
}
function vp3_call_image_decide_v1(PDO $pdo,array $scope,string $public,string $token,string $participation,mixed $receipts,int $now): ?array
{
    if(!vp3_conversation_images_ready_v1($pdo))return null;
    $admit=vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$scope,$public,$token,$participation,$receipts,$now):?array{
        [$fresh,$call,$session,$assist]=vp3_operator_voice_authority_v1($pdo,$scope,$public,$token,$now,$participation);
        $part=vp3_operator_participation_check_v1($pdo,(int)$call['id'],$participation,$now);
        $source=vp3_operator_live_suggestion_evidence_v1($assist,$session,$public,$receipts,false);$seq=$source['last_seq'];$plan=null;
        foreach($source['turns'] as $turn)if($turn['seq']===$seq){
            $plan=vp3_call_image_plan_v1($turn['caption']);
            if($plan===null&&vp3_call_visuals_ready_v1($pdo))$plan=vp3_call_visual_plan_v1($turn['caption']);
            if($plan===null&&vp3_call_image_review_ready_v1($pdo))$plan=vp3_call_image_revision_plan_v1($turn['caption']);
            break;
        }
        if($plan===null)return null;
        $g=vp3_call_image_grant_v1($pdo,(int)$call['id']);
        if(!$g||!(int)$g['enabled'])return ['off'=>true,'seq'=>$seq];
        vp3_call_image_authority_v1($pdo,$fresh['user'],$g,$now);
        if($seq<=(int)$part['resume_seq']||(int)$assist['last_suggestion_epoch']>$now-8||vp3_operator_voice_busy_v1($pdo,(int)$call['id'],$now))throw new RuntimeException('Wait for the current conversation turn to finish.',409);
        if(($plan['operation']??null)==='call_app'){
            if(!(int)$g['apps_enabled'])throw new RuntimeException('Enable private app drafts for this call first.',403);
            $used=vp3_call_image_sql_v1($pdo,'SELECT 1 FROM vp3_call_app_requests_v1 WHERE call_id=?',[$call['id']])->fetchColumn();
            $balance=vp3_operator_participation_balance_v1($pdo,$part,$now);
            if(!$used&&($balance['decisions_used']>=$balance['max_decisions']||!$balance['hour_decisions_remaining']))throw new RuntimeException('The call app decision allowance is used.',429);
            return ['user'=>$fresh['user'],'grant'=>$g,'plan'=>$plan,'seq'=>$seq,'app'=>true];
        }
        if(in_array($plan['operation']??null,['accept_visual','decline_visual'],true)){
            $proposal=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_visual_proposals_v1 WHERE call_id=?',[$call['id']])->fetch(PDO::FETCH_ASSOC);
            if(!$proposal||!(int)$g['visual_suggestions']||!hash_equals($proposal['grant_id'],$g['grant_id'])||(int)$proposal['expires_epoch']<=$now||$seq<=(int)$proposal['source_seq']||$proposal['state']!=='pending')throw new RuntimeException('That visual proposal is no longer pending. Ask for a new image explicitly.',409);
            if($plan['operation']==='decline_visual'){
                vp3_call_image_sql_v1($pdo,"UPDATE vp3_call_visual_proposals_v1 SET state='declined' WHERE call_id=? AND state='pending'",[$call['id']]);
                vp3_call_image_sql_v1($pdo,'UPDATE phone_operator_live_assist_v1 SET last_suggestion_seq=?,last_suggestion_epoch=? WHERE call_id=?',[$seq,$now,(int)$call['id']]);
                $text='I skipped that suggested image. No image request was created.';
                return ['selection'=>['call_id'=>$public,'based_on_seq'=>$seq,'state'=>'speak','text'=>$text,'proof'=>vp3_operator_participation_proof_v1($assist,$public,$seq,$text,$part['token_hash'])]];
            }
            $plan=vp3_image_text_plan_v1(['prompt'=>$proposal['prompt'],'title'=>$proposal['title'],'count'=>1])+['visual_proposal_id'=>$proposal['proposal_id']];
        }
        if(($plan['operation']??null)==='followup'){
            require_once __DIR__.'/call-image-followups-v1.php';
            $review=vp3_call_image_review_row_v1($pdo,$g);$selected=$review['selected_generation_id'];
            if(!is_string($selected)||$review['reference_json']!==null)throw new RuntimeException('Choose a completed image version before requesting a follow-up.',409);
            vp3_call_image_followup_propose_v1($pdo,$fresh['user'],$g,$selected,$plan['kind'],$plan['text'],hash('sha256','voice-image-followup:'.$g['grant_id'].':'.$seq));
            vp3_call_image_sql_v1($pdo,'UPDATE phone_operator_live_assist_v1 SET last_suggestion_seq=?,last_suggestion_epoch=? WHERE call_id=?',[$seq,$now,(int)$call['id']]);
            $text='I posted that image follow-up for review in the original Chat. Choose its destination or reminder time there to save it.';
            return ['selection'=>['call_id'=>$public,'based_on_seq'=>$seq,'state'=>'speak','text'=>$text,
                'proof'=>vp3_operator_participation_proof_v1($assist,$public,$seq,$text,$part['token_hash']),'image_update'=>true]];
        }
        if(($plan['operation']??null)==='select'){
            $versions=vp3_call_image_versions_v1($pdo,$fresh['user'],$g);$index=match($plan['choice']){'first'=>0,'second'=>1,'latest'=>count($versions)-1};
            if(!isset($versions[$index]))throw new RuntimeException('That completed image version is unavailable.',409);
            $review=vp3_call_image_review_row_v1($pdo,$g);$selected=$versions[$index];
            if($review['selected_generation_id']!==$selected['id']||$review['reference_json']!==null)vp3_call_image_review_write_v1($pdo,$g,$review,$selected['id'],null,$now);
            vp3_call_image_sql_v1($pdo,'UPDATE phone_operator_live_assist_v1 SET last_suggestion_seq=?,last_suggestion_epoch=? WHERE call_id=?',[$seq,$now,(int)$call['id']]);
            $text=$selected['label'].' is selected for your next image revision.';
            return ['selection'=>['call_id'=>$public,'based_on_seq'=>$seq,'state'=>'speak','text'=>$text,
                'proof'=>vp3_operator_participation_proof_v1($assist,$public,$seq,$text,$part['token_hash']),'image_update'=>true]];
        }
        $old=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE call_id=? AND grant_id=? AND source_seq=?',[(int)$call['id'],$g['grant_id'],$seq])->fetch(PDO::FETCH_ASSOC);
        if(!$old&&(int)vp3_call_image_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_call_image_requests_v1 WHERE call_id=?',[(int)$call['id']])->fetchColumn()>=2)throw new RuntimeException('This call has used its two image requests.',429);
        $balance=vp3_operator_participation_balance_v1($pdo,$part,$now);
        if(!$old&&($balance['decisions_used']>=$balance['max_decisions']||!$balance['hour_decisions_remaining']))throw new RuntimeException('The call image decision allowance is used.',429);
        return ['user'=>$fresh['user'],'grant'=>$g,'plan'=>$plan,'seq'=>$seq];
    });
    if($admit===null)return null;
    if(isset($admit['selection']))return $admit['selection'];
    if(!empty($admit['off']))return ['call_id'=>$public,'based_on_seq'=>$admit['seq'],'state'=>'wait','image_update'=>false];
    $g=$admit['grant'];$plan=$admit['plan'];$seq=$admit['seq'];$user=$admit['user'];
    if(!empty($admit['app'])){
        $job=vp3_call_app_queue_v1($pdo,$user,$g,$plan['prompt'],$seq);
        vp3_call_image_sql_v1($pdo,'UPDATE phone_operator_live_assist_v1 SET last_suggestion_seq=?,last_suggestion_epoch=? WHERE call_id=? AND last_suggestion_seq<?',[$seq,$now,(int)$g['call_id'],$seq]);
        return ['call_id'=>$public,'based_on_seq'=>$seq,'state'=>'wait','image_update'=>true,'app_queued'=>true];
    }
    $key=hash('sha256','call-image:'.$g['call_id'].':'.$g['grant_id'].':'.$seq);
    if(vp3_call_image_review_ready_v1($pdo))$job=vp3_call_image_queue_review_v1($pdo,$user,$g,$plan,$key,$seq);
    else{
$native=vp3_image_workbench_key_v1((int)$user['id'],$key);
    $id=substr($native,0,8).'-'.substr($native,8,4).'-'.substr($native,12,4).'-'.substr($native,16,4).'-'.substr($native,20,12);
    $principal=['kind'=>(int)$g['agent_id']>0?'user_agent':'system','owner_user_id'=>(int)$user['id'],'agent_id'=>(int)$g['agent_id']];
    $job=vp3_image_queue_work_v1($pdo,$user,$principal,['conversation_id'=>(int)$g['conversation_id']],$key,
        static function(string $model)use($pdo,$user,$g,$plan,$key,$id,$seq):array{
            vp3_call_image_authority_v1($pdo,$user,$g,time());
            $old=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE request_key=?',[$key])->fetch(PDO::FETCH_ASSOC);
            if(!$old){
                $count=(int)vp3_call_image_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_call_image_requests_v1 WHERE call_id=?',[(int)$g['call_id']])->fetchColumn();
                if($count>=2)throw new RuntimeException('This call has used its two image requests.',429);
                vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_image_requests_v1(request_key,call_id,owner_user_id,agent_id,conversation_id,grant_id,source_seq,generation_id,prompt_hash,notice_seq,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                    [$key,(int)$g['call_id'],(int)$user['id'],(int)$g['agent_id'],(int)$g['conversation_id'],$g['grant_id'],$seq,$id,hash('sha256',$plan['prompt']),-($count+1),time()]);
            }elseif(!hash_equals($old['prompt_hash'],hash('sha256',$plan['prompt'])))throw new RuntimeException('This caption already has a different image request.',409);
            return [...$plan,'model'=>$model,'mode'=>'call_image','call_image'=>['request_key'=>$key,'grant_id'=>$g['grant_id']]];
        });
    }
    vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$g,$job,$seq,$now):array{
        $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=?',[$job['id']])->fetch(PDO::FETCH_ASSOC);
        if($r&&$r['posted_message_id']===null){
            $mid=vp3_call_image_post_v1($pdo,$r,'I’m creating the requested image. Its progress and result will appear here.');
            vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_requests_v1 SET posted_message_id=? WHERE request_key=?',[$mid,$r['request_key']]);
        }
        vp3_call_image_sql_v1($pdo,'UPDATE phone_operator_live_assist_v1 SET last_suggestion_seq=?,last_suggestion_epoch=?,suggestion_attempts=suggestion_attempts+1 WHERE call_id=? AND last_suggestion_seq<?',[$seq,$now,(int)$g['call_id'],$seq]);return [];
    });
    return ['call_id'=>$public,'based_on_seq'=>$seq,'state'=>'wait','image_update'=>true];
}
function vp3_call_image_post_v1(PDO $pdo,array $request,string $text): int
{
    vp3_image_lock_conversation_v1($pdo,(int)$request['owner_user_id'],(int)$request['conversation_id'],(int)$request['agent_id']);
    vp3_call_image_sql_v1($pdo,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)",
        [(int)$request['conversation_id'],$text,json_encode(['call_image_generation_id'=>$request['generation_id'],'canvas_media'=>['asset_ids'=>[],'generation_ids'=>[$request['generation_id']]]],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
    return (int)$pdo->lastInsertId();
}
function vp3_call_image_job_source_v1(PDO $pdo,array $user,array $row,array $config): array
{
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=? AND owner_user_id=?',[$row['generation_id'],(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
    $g=$r?vp3_call_image_grant_v1($pdo,(int)$r['call_id']):null;
    if(!$r||!$g||(int)$row['conversation_id']!==(int)$r['conversation_id']||(int)$row['agent_id']!==(int)$r['agent_id']
        ||($config['call_image']['request_key']??null)!==$r['request_key']||($config['call_image']['grant_id']??null)!==$r['grant_id']
        ||!hash_equals($r['prompt_hash'],hash('sha256',$config['prompt'])))throw new RuntimeException('call_image_permission_changed',409);
    vp3_call_image_authority_v1($pdo,$user,$g,time());
    if(!empty($config['call_image']['phone_review'])&&!vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,time()))throw new RuntimeException('call_image_permission_changed',409);
    return $r;
}
function vp3_call_image_recipient_current_v1(PDO $pdo,array $user,array $r,array $g,int $now): ?array
{
    if($g['device_id']===null||$g['enrollment_json']===null)return null;
    $call=vp3_call_image_sql_v1($pdo,'SELECT * FROM phone_browser_calls_v1 WHERE id=?',[(int)$r['call_id']])->fetch(PDO::FETCH_ASSOC);
    $current=$call?vp3_call_image_recipient_v1($pdo,$user,$call,(int)$r['agent_id'],$now):null;
    $expected=json_decode($g['enrollment_json'],true,16,JSON_THROW_ON_ERROR);
    if(!$current||$current['device']['id']!==$g['device_id'])return null;
    foreach(['grant_id','credential_hash','owner_fingerprint','revision','selected_agent_id','conversation_id'] as $field)if((string)$current['enrollment'][$field]!== (string)($expected[$field]??''))return null;
    return $current;
}
/** Resolve the durable outcome once; announcement failures cannot regenerate a paid image. */
function vp3_call_image_reconcile_v1(PDO $pdo,array $user,array $generation): void
{
    if(!vp3_conversation_images_ready_v1($pdo))return;
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=? AND owner_user_id=?',[$generation['generation_id'],(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$r||$r['delivery_state']!=='pending')return;
    $view=vp3_image_view_v1($pdo,$user,$generation);
    if(!in_array($view['status'],['completed','failed','file_unavailable','cancelled'],true))return;
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$user,$generation,$r,$view):array{
        vp3_image_lock_owner_v1($pdo,(int)$user['id']);
        $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE request_key=?',[$r['request_key']])->fetch(PDO::FETCH_ASSOC);
        if(!$r||$r['delivery_state']!=='pending')return [];
        $state='none';$item=null;$notice='The image could not be completed. I haven’t sent an image to your phone.';
        if($view['status']==='completed'){
            $notice='Your image is ready in Canvas. Phone sharing was off for this request.';
            $g=vp3_call_image_grant_v1($pdo,(int)$r['call_id']);
            if($g&&$g['device_id']!==null){
                $state='blocked';$notice='Your image is ready in Canvas, but I couldn’t send it to your phone because its permission changed.';
                try{
                    if(!hash_equals($g['grant_id'],$r['grant_id']))throw new RuntimeException('Call image permission changed.');
                    vp3_call_image_authority_v1($pdo,$user,$g,time());
                    $recipient=vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,time());
                    if($recipient){
                        $source=vp3_phone_agent_workspace_source_v1($pdo,$user,(int)$r['agent_id'],'image',$r['generation_id'],time());
                        if(!$source)throw new RuntimeException('Image unavailable.');
                        $stored=vp3_phone_agent_workspace_store_v1($pdo,(int)$user['id'],(int)$r['agent_id'],$source,time());
                        $e=$recipient['enrollment'];
                        $exists=vp3_call_image_sql_v1($pdo,'SELECT 1 FROM vp3_phone_agent_receipts_v1 WHERE owner_user_id=? AND device_id=? AND grant_id=? AND item_ref=?',[(int)$user['id'],$e['device_id'],$e['grant_id'],$stored['item_ref']])->fetchColumn();
                        if(!$exists)vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_phone_agent_receipts_v1(owner_user_id,device_id,grant_id,item_ref,source_revision,revision,updated_epoch) VALUES(?,?,?,?,?,1,?)',[(int)$user['id'],$e['device_id'],$e['grant_id'],$stored['item_ref'],$stored['source_revision'],time()]);
                        $item=$stored['item_ref'];$state='inbox';$notice='Your image is ready in Canvas. I sent it to your phone’s Inbox.';
                    }
                }catch(PDOException $e){throw $e;}catch(RuntimeException|DomainException){}
            }
        }
        if($view['status']==='completed'&&vp3_call_image_review_ready_v1($pdo)){
            $currentGrant=vp3_call_image_grant_v1($pdo,(int)$r['call_id']);
            if($currentGrant&&hash_equals($currentGrant['grant_id'],$r['grant_id'])){
                $review=vp3_call_image_review_row_v1($pdo,$currentGrant);
                if((int)$review['revision']===(int)$r['review_revision'])vp3_call_image_review_write_v1($pdo,$currentGrant,$review,$r['generation_id'],null,time());
            }
        }
        vp3_call_image_post_v1($pdo,$r,$notice);
        vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_requests_v1 SET delivery_state=?,item_ref=?,notice=? WHERE request_key=? AND delivery_state=\'pending\'',[$state,$item,$notice,$r['request_key']]);
        if($state==='inbox'&&!empty($recipient['enrollment']['notifications_enabled'])){
            try{
                require_once __DIR__.'/phone-push-events-v1.php';
                vp3_phone_push_event_enqueue_v1($pdo,$recipient['device'],['type'=>'agent_item','id'=>$item,
                    'revision'=>(int)$stored['revision'],'expires_epoch'=>min(time()+3600,(int)$recipient['device']['expires_at'])],time());
            }catch(Throwable){/* The durable Inbox delivery does not depend on optional push. */}
        }

        return [];
    });
}
/** Native Inbox/open/push paths all enforce the exact original phone grant. */
function vp3_call_image_phone_allowed_v1(PDO $pdo,array $user,string $kind,string $source,array $device,array $enrollment,int $now): bool
{
    if($kind==='agent_result'){
        $json=vp3_call_image_sql_v1($pdo,'SELECT context_json FROM chat_messages WHERE id=?',[$source])->fetchColumn();
        $context=is_string($json)?json_decode($json,true):null;$source=$context['call_image_generation_id']??'';
        if(is_string($source)&&$source!=='')return false; // The phone gets its canonical delivered card.
        $run=(int)($context['coding_canvas_run_id']??$context['call_app_run_id']??0);
        if($run>0){$goal=vp3_call_image_sql_v1($pdo,"SELECT goal FROM agent_workflow_runs WHERE id=? AND owner_user_id=? AND source_kind='coding_canvas'",[$run,(int)$user['id']])->fetchColumn();if(is_string($goal)&&isset(json_decode($goal,true,16,JSON_THROW_ON_ERROR)['call_origin']))return false;}
        return true;
    }elseif($kind==='canvas')return vp3_call_app_phone_allowed_v1($pdo,$user,$source,$device,$enrollment,$now);
    elseif($kind!=='image')return true;
    $r=vp3_conversation_images_ready_v1($pdo)?vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=? AND owner_user_id=?',[$source,(int)$user['id']])->fetch(PDO::FETCH_ASSOC):false;
    if(!$r){
        // Older ordinary images remain available before upgrade. Call images always need their exact delivery metadata.
        $json=vp3_call_image_sql_v1($pdo,'SELECT config_json FROM agent_image_generations_v1 WHERE generation_id=? AND owner_user_id=?',[$source,(int)$user['id']])->fetchColumn();
        $config=is_string($json)?json_decode($json,true,16):null;
        return is_array($config)&&($config['mode']??null)!=='call_image';
    }
    $g=vp3_call_image_grant_v1($pdo,(int)$r['call_id']);
    if(!$g||$r['delivery_state']!=='inbox'||!hash_equals($r['grant_id'],$g['grant_id']))return false;
    $recipient=vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,$now);
    return $recipient!==null&&$recipient['device']['id']===$device['id']&&hash_equals($recipient['enrollment']['grant_id'],$enrollment['grant_id']);
}
function vp3_call_image_notice_check_v1(PDO $pdo,array $user,int $call,int $seq,string $text,int $now,bool $claim=false): void
{
    if($seq===-100){vp3_call_app_notice_check_v1($pdo,$user,$call,$text,$now,$claim);return;}
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE call_id=? AND owner_user_id=? AND notice_seq=?',[$call,(int)$user['id'],$seq])->fetch(PDO::FETCH_ASSOC);
    $g=$r?vp3_call_image_grant_v1($pdo,$call):null;
    if(!$r||!$g||$r['notice']!==$text||(int)$r['notice_claimed']!==0||!hash_equals($r['grant_id'],$g['grant_id']))throw new RuntimeException('The image notice is no longer current.',409);
    vp3_call_image_authority_v1($pdo,$user,$g,$now);
    if($r['delivery_state']==='inbox'&&!vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,$now))throw new RuntimeException('The phone image permission changed.',409);
    if($claim)vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_requests_v1 SET notice_claimed=1 WHERE request_key=? AND notice_claimed=0',[$r['request_key']]);
}
function vp3_call_image_notice_v1(PDO $pdo,array $scope,string $public,string $token,string $participation,int $now): array
{
    if(!vp3_conversation_images_ready_v1($pdo))return ['call_id'=>$public,'state'=>'wait'];
    [$fresh,$call,, $assist]=vp3_operator_voice_authority_v1($pdo,$scope,$public,$token,$now,$participation);
    $part=vp3_operator_participation_check_v1($pdo,(int)$call['id'],$participation,$now);
    $rows=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE call_id=? AND owner_user_id=? ORDER BY notice_seq DESC',[(int)$call['id'],$scope['owner_user_id']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $r){
        $generation=vp3_image_row_v1($pdo,$fresh['user'],$r['generation_id']);vp3_call_image_reconcile_v1($pdo,$fresh['user'],$generation);
        $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE request_key=?',[$r['request_key']])->fetch(PDO::FETCH_ASSOC);
        if(!$r['notice']||(int)$r['notice_claimed']!==0||vp3_operator_voice_row_v1($pdo,(int)$call['id'],(int)$r['notice_seq']))continue;
        vp3_call_image_notice_check_v1($pdo,$fresh['user'],(int)$call['id'],(int)$r['notice_seq'],$r['notice'],$now);
        return ['call_id'=>$public,'state'=>'speak','based_on_seq'=>(int)$r['notice_seq'],'text'=>$r['notice'],
            'proof'=>vp3_operator_participation_proof_v1($assist,$public,(int)$r['notice_seq'],$r['notice'],$part['token_hash'])];
    }
    if(vp3_call_visuals_ready_v1($pdo)){
        $app=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE call_id=? AND owner_user_id=?',[$call['id'],(int)$fresh['user']['id']])->fetch(PDO::FETCH_ASSOC);
        if($app){
            vp3_call_app_reconcile_v1($pdo,$fresh['user'],$app);$app=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_app_requests_v1 WHERE request_id=?',[$app['request_id']])->fetch(PDO::FETCH_ASSOC);
            if($app['notice']&&!(int)$app['notice_claimed']&&!vp3_operator_voice_row_v1($pdo,(int)$call['id'],-100)){
                vp3_call_app_notice_check_v1($pdo,$fresh['user'],(int)$call['id'],$app['notice'],$now);
                return ['call_id'=>$public,'state'=>'speak','based_on_seq'=>-100,'text'=>$app['notice'],'proof'=>vp3_operator_participation_proof_v1($assist,$public,-100,$app['notice'],$part['token_hash'])];
            }
        }
    }
    return ['call_id'=>$public,'state'=>'wait'];
}
