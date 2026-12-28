<?php
declare(strict_types=1);

/** Display categories only. A marker can never grant access to the source or initiate delivery. */
function vp3_profile_alert_kind_v1(array $marker):?string
{
    $speech=$marker['profile_speech']??[];
    if(($speech['contract']??null)==='vp3.profile-speech.v1'){
        return match($speech['kind']??null){
            'arrival'=>'profile_visit','visitor_message'=>'profile_message',default=>null,
        };
    }
    if(($marker['profile_handoff']['contract']??null)==='vp3.profile-handoff.v1')return 'profile_message';
    if(($marker['profile_call']['contract']??null)==='vp3.profile-call.v1'
        ||($marker['phone_v1']['profile_incoming']??false)===true)return 'profile_call';
    return null;
}

const VP3_PROFILE_ALERT_BLOCKS_V1=['feed_missing','feed_changed','enqueue_failed','queue_unavailable'];

/** Save only a closed reason code when no queue record can explain the missing handoff.
 * Compare the original marker inside the private card transaction. Never alter a newer post. */
function vp3_profile_alert_note_v1(PDO $db,int $owner,int $chat,int $message,string $code):void
{
    if(!in_array($code,VP3_PROFILE_ALERT_BLOCKS_V1,true)||!$db->inTransaction())return;
    try{
        $q=$db->prepare("SELECT m.context_json FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
            WHERE m.id=? AND m.conversation_id=? AND c.user_id=? AND m.user_id IS NULL AND m.role='assistant'");
        $q->execute([$message,$chat,$owner]);
        $old=$q->fetchColumn();
        if(!is_string($old)||strlen($old)>65536)return;
        $marker=json_decode($old,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($marker)||!vp3_profile_alert_kind_v1($marker)||isset($marker['profile_alert_v1']))return;
        $marker['profile_alert_v1']=$code;
        $db->prepare("UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=? AND context_json=?
            AND user_id IS NULL AND role='assistant'")->execute([json_encode($marker,JSON_THROW_ON_ERROR),$message,$chat,$old]);
    }catch(Throwable){error_log('Profile queue diagnostic unavailable.');}
}
