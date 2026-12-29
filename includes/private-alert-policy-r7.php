<?php
declare(strict_types=1);

/**
 * HomeServer incident deliveries travel only on the trusted channel. The v1
 * push queues are for ordinary Cloud events. Reject protected provenance at
 * its source, before looking for alternate captions or constructing URLs.
 * Existing private Phone conversations and private_phone_tracking are separate
 * Cloud features and keep their original source and recipient checks.
 */
function vp3_home_alert_kind_r7(string $value): bool
{
    $value=str_replace('-','_',trim($value));
    if(str_starts_with($value,'agent_activity_'))$value=substr($value,strlen('agent_activity_'));
    return preg_match('/^(?:private_home|home_private|protected_home|private_r7|home_r7|homeserver_private|homeserver_incident|protected_record|reaction_cue|protected_media|vp3_purchase|purchase_archive)(?:[._:\/]|$)/Di',$value)===1;
}

/** Guard existing rows on presentation and open as well as new writes. */
function vp3_cloud_alert_notice_r7(array $notice): bool
{
    if(vp3_home_alert_kind_r7((string)($notice['type']??''))
        ||vp3_home_alert_kind_r7((string)($notice['source_type']??'')))return false;
    $url=rawurldecode((string)($notice['target_url']??''));
    return !preg_match('/(?:^|[?&#;])(?:chat_storage|storage_destination|home_storage|private_home)=(?!cloud(?:[&#;]|$))/i',$url)
        && !preg_match('#(?:^|/)(?:private-r7|chat-home-r7|private-home|home-private)(?:[/.?]|$)#i',$url);
}

function vp3_cloud_alert_rows_r7(array $rows): array
{
    return array_values(array_filter($rows,'vp3_cloud_alert_notice_r7'));
}

function vp3_cloud_alert_fields_r7(array $values,int $depth=0): bool
{
    if($depth>=24)return false;
    foreach($values as $key=>$value){
        if(is_string($key)){
            if(in_array($key,['chat_storage','storage_destination','home_storage','private_home'],true)){
                if($value!=='cloud')return false;
                continue;
            }
            if(vp3_home_alert_kind_r7($key))return false;
            if(in_array($key,['source','source_type','kind','type','origin','scope','delivery_scope'],true)
                &&is_string($value)&&vp3_home_alert_kind_r7($value))return false;
        }
        if(is_array($value)&&!vp3_cloud_alert_fields_r7($value,$depth+1))return false;
    }
    return true;
}

function vp3_cloud_alert_post_r7(array $post): bool
{
    $raw=$post['context_json']??null;
    if($raw===null||$raw==='')return true;
    if(!is_string($raw))return false;
    $context=json_decode($raw,true,24);
    return is_array($context)&&vp3_cloud_alert_fields_r7($context);
}

/** A source ID alone does not authorize queuing the post or any derived notice. */
function vp3_cloud_alert_reference_r7(PDO $db,int $owner,string $kind,string $ref): bool
{
    if(vp3_home_alert_kind_r7($kind)||vp3_home_alert_kind_r7($ref))return false;
    if($kind!=='agent_post')return true;
    if(!ctype_digit($ref)||$owner<1)return false;
    $query=$db->prepare('SELECT m.context_json FROM chat_messages m
        JOIN chat_conversations c ON c.id=m.conversation_id WHERE m.id=? AND c.user_id=?');
    $query->execute([$ref,$owner]);
    $post=$query->fetch(PDO::FETCH_ASSOC);
    return $post&&vp3_cloud_alert_post_r7($post);
}

/** No fallback for private, unavailable, invalid or withdrawn live sources.
 * Freeze only the exact v1 projection. Older workers may show it offline. */
function vp3_cloud_wire_caption_r7(array $preview): ?array
{
    $caption=$preview['activity_preview']??null;
    if(!is_array($caption)||array_diff(array_keys($preview),['activity_preview','already_seen',
        'sender_name','trip_delay_minutes','trip_eta_arrival_epoch'])
        ||!empty($preview['already_seen'])||!vp3_cloud_alert_fields_r7($preview)
        ||array_diff(array_keys($caption),['title','body']))return null;
    foreach(['title'=>40,'body'=>160] as $key=>$limit){
        if(!is_string($caption[$key]??null)||trim($caption[$key])===''||mb_strlen($caption[$key])>$limit)return null;
    }
    return ['title'=>$caption['title'],'body'=>$caption['body']];
}
