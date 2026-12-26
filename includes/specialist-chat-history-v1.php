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

function vp3_specialist_save_copy_v1(array $event,array $display):?string
{
    if(!function_exists('ai_encrypt_secret')||!function_exists('ai_decrypt_secret'))return null;
    try{
        $json=json_encode([vp3_specialist_copy_identity_v1($event),$display],
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if(strlen($json)>16000)return null;
        $sealed=ai_encrypt_secret($json);
        return $sealed!==''?base64_encode($sealed):null;
    }catch(Throwable){
        // Never block the original post or persist an unprotected fallback.
        return null;
    }
}

function vp3_specialist_read_copy_v1(array $event,array $context):?array
{
    $encoded=$context['specialist_copy_v1']??null;
    if(!is_string($encoded)||strlen($encoded)>40000||!function_exists('ai_decrypt_secret'))return null;
    try{
        $bytes=base64_decode($encoded,true);
        if(!$bytes)return null;
        $copy=json_decode(ai_decrypt_secret($bytes),true,12,JSON_THROW_ON_ERROR);
        if(($copy[0]??null)!==vp3_specialist_copy_identity_v1($event)||!is_array($copy[1]??null))return null;
        return $copy[1];
    }catch(Throwable){return null;}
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
