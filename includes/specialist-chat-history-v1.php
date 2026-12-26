<?php
declare(strict_types=1);

/** Keep the owner's delivered wording independent of the rotating board.
 * The envelope is only read by the private Chat display. No source bodies,
 * prompts for execution, access tokens, buttons or action metadata are copied.
 */
function vp3_specialist_copy_identity_v1(array $event):array
{
    return ['specialist-post-v1',vp3_owner_event_scope_v6($event),(int)$event['id'],
        $event['kind'],$event['specialist'],$event['dedupe'],$event['source_key']];
}

function vp3_specialist_save_copy_v1(array $event,array $display,?string &$issue=null):?string
{
    $issue=null;
    try{
        if(!function_exists('ai_encrypt_secret')||!function_exists('ai_decrypt_secret')){
            $issue='encryption_unavailable';
            return null;
        }
        $json=json_encode([vp3_specialist_copy_identity_v1($event),$display],
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        // Bound the ciphertext, including both layers of base64 encoding.
        if(strlen($json)>32000){$issue='copy_too_large';return null;}
        $sealed=ai_encrypt_secret($json);
        if($sealed===''){$issue='encryption_failed';return null;}
        $encoded=base64_encode($sealed);
        if(strlen($encoded)>60000){$issue='copy_too_large';return null;}
        return $encoded;
    }catch(Throwable $error){
        // Preserve the original post, never a plaintext fallback or the exception text.
        $issue=$error instanceof JsonException?'invalid_copy':'encryption_failed';
        return null;
    }finally{
        if($issue!==null&&class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::issue('partial');
    }
}

function vp3_specialist_read_copy_v1(array $event,array $context,?string &$issue=null):?array
{
    $issue=null;
    try{
        $encoded=$context['specialist_copy_v1']??null;
        if(!is_string($encoded)){
            $code=$context['specialist_copy_issue_v1']??null;
            $issue=in_array($code,['encryption_unavailable','encryption_failed','copy_too_large','invalid_copy'],true)
                ?$code:'legacy_copy_missing';
            return null;
        }
        if(!function_exists('ai_decrypt_secret')){$issue='decryption_unavailable';return null;}
        if(strlen($encoded)>60000||!($bytes=base64_decode($encoded,true))){$issue='invalid_copy';return null;}
        $copy=json_decode(ai_decrypt_secret($bytes),true,12,JSON_THROW_ON_ERROR);
        if(($copy[0]??null)!==vp3_specialist_copy_identity_v1($event)||!is_array($copy[1]??null)){
            $issue='copy_mismatch';
            return null;
        }
        return $copy[1];
    }catch(Throwable){$issue='decryption_failed';return null;}
    finally{
        if($issue!==null&&$issue!=='legacy_copy_missing'&&class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::issue('partial');
    }
}

function vp3_specialist_opportunity_text_v1(array $card):string
{
    return 'High priority · '.$card['lead']."\n".$card['objective']."\n".$card['rationale'];
}

/** An expired opportunity cannot grant access to its original sources. A
 * completed or renamed personal task is still readable through its own ACL.
 * Other sources require the original verifier, even for historical display. */
function vp3_specialist_saved_idea_v1(PDO $db,array $event,array $user,array $copy):?string
{
    if(!is_string($copy['text']??null)||!is_array($copy['sources']??null)||!$copy['sources'])return null;
    $agent=(int)$event['agent_id'];
    $binding=vp3_initiative_policy_v1($user,$agent);
    $live=vp3_initiative_access_v1($db,$user,$binding);
    $refs=$copy['sources'];
    foreach(array_keys($refs) as $ref){
        if(!preg_match('/^task:([1-9][0-9]*)$/D',$ref,$m))continue;
        require_once __DIR__.'/agent-task-lists-v1.php';
        $principal??=vp3_initiative_principal_v1($db,$live,$agent);
        vp3_task_list_existing_task_v1($db,$live,$principal,(int)$m[1]);
        unset($refs[$ref]);
    }
    if($refs)vp3_initiative_current_sources_v1($db,$live,$refs,!empty($binding['screen_enabled']),
        array_intersect_key($copy['canonical']??[],$refs),$agent,array_intersect_key($copy['capabilities']??[],$refs));
    return $copy['text'];
}

/** DDD verifies only the saved receipt, policy and protected copy. A valid
 * envelope is not evidence of current source access, delivery or rendering. */
function vp3_specialist_post_diagnostic_v1(PDO $pdo,array $user,int $agent,int $chat,array $row):?array
{
    require_once __DIR__.'/specialist-events-v1.php';
    $context=json_decode((string)($row['context_json']??''),true,32);
    $id=$context['specialist_event_id']??null;
    if(($context['source']??null)!=='specialist_event_v1'||!is_int($id)||$id<1||(int)($row['id']??0)<1)return null;
    try{
        $q=$pdo->prepare('SELECT * FROM vp3_specialist_events_v1 WHERE id=? AND message_id=? AND owner_id=? AND agent_id=? AND chat_id=?');
        $q->execute([$id,$row['id'],$user['id'],$agent,$chat]);
        $event=$q->fetch(PDO::FETCH_ASSOC);
        if(!$event)return null;
        vp3_specialist_event_scope_v1($pdo,$event,true,$retired);
        $withdrawn=!in_array($event['state'],['posted','recovered'],true);
        $status='not_required';
        if($withdrawn)$status='withheld';
        elseif($event['state']==='posted'&&in_array($event['kind'],['opportunity','assignment','ob1_adjustment','report_decision'],true)){
            $status=vp3_specialist_read_copy_v1($event,$context,$issue)!==null?'sealed':$issue;
        }
        return ['event_id'=>$id,'specialist'=>$event['specialist'],'display'=>$withdrawn?'withdrawn':($retired?'retired':'current_policy'),'copy'=>$status];
    }catch(Throwable){return null;}
}
