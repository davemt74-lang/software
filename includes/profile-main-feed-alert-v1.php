<?php
declare(strict_types=1);
require_once __DIR__.'/main-feed-v1.php';
require_once __DIR__.'/main-feed-push-sources-v2.php';
require_once __DIR__.'/profile-alert-trace-v1.php';

/** Called once on the first private card write, inside the producer transaction.
 * Main Feed handles both the owner's PWA and browser. Do not publish visitor
 * content into an independently enrolled companion Inbox or a second channel. */
function vp3_profile_main_feed_alert_v1(PDO $db,int $owner,int $agent,int $chat,int $message):void
{
    if($owner<1||$message<1||$chat<1||$agent<0)return;
    try{
        $feed=schema_metadata_table_exists($db,'agent_main_feeds_v1')?vp3_saved_main_feed_v1($db,$owner):null;
        if(!$feed)$reason='feed_missing';
        elseif($feed['agent_id']!==$agent||$feed['conversation_id']!==$chat)$reason='feed_changed';
        elseif(!schema_metadata_table_exists($db,'vp3_main_pending_v2')||!schema_metadata_table_exists($db,'vp3_main_push_v1'))$reason='queue_unavailable';
        else{
            vp3_main_queue_v2($db,$owner,'agent_post',(string)$message,time());
            return;
        }
    }catch(Throwable $error){
        error_log('VP3 Profile Main Feed enqueue failed ('.get_class($error).', '.(int)$error->getCode().').');
        $reason='enqueue_failed';
    }
    vp3_profile_alert_note_v1($db,$owner,$chat,$message,$reason);
}

/** An owner may have received the call through the browser or through the
 * fallback phone line. Match the actual incoming call, never an outbound dial. */
function vp3_profile_incoming_line_v1(PDO $db,int $owner,array $call):?array
{
    $sid=(string)($call['provider_call_sid']??'');
    if($sid===''||!schema_metadata_table_exists($db,'profile_browser_phone_calls_v1'))return null;
    require_once __DIR__.'/profile-browser-phone-schema-v1.php';
    $line=vp3_profile_browser_phone_find_sid_v1($db,$sid);
    return $line&&(int)$line['owner_user_id']===$owner&&(int)$line['phone_number_id']===(int)$call['phone_number_id']
        &&(int)$line['phone_agent_id']===(int)$call['agent_id']?$line:null;
}

function vp3_profile_line_caption_v1(PDO $db,int $owner,array $feed,int $message,string $callId):?string
{
    if(!schema_metadata_table_exists($db,'agent_main_feeds_v1'))return null;
    $main=vp3_saved_main_feed_v1($db,$owner);
    if(!$main||$main['agent_id']!==$feed['agent_id']||$main['conversation_id']!==$feed['conversation_id'])return null;
    $q=$db->prepare('SELECT 1 FROM phone_browser_deliveries_v1 WHERE owner_user_id=? AND event_key=? AND chat_message_id=? AND conversation_id=? AND chat_agent_id=?');
    $q->execute([$owner,'call:'.$callId,$message,$main['conversation_id'],$main['agent_id']]);
    if(!$q->fetchColumn())return null;
    if(preg_match('/^legacy-([1-9][0-9]*)$/D',$callId,$m)){
        $q=$db->prepare("SELECT * FROM phone_voice_calls_v130 WHERE provider='twilio' AND id=? AND owner_user_id=?");
        $q->execute([$m[1],$owner]);
    }elseif(preg_match('/^[a-f0-9]{32}$/D',$callId)){
        $q=$db->prepare("SELECT * FROM phone_browser_calls_v1 WHERE public_id=? AND owner_user_id=? AND direction='inbound'");
        $q->execute([$callId,$owner]);
    }else return null;
    $call=$q->fetch(PDO::FETCH_ASSOC);
    if(!$call||!($line=vp3_profile_incoming_line_v1($db,$owner,$call)))return null;
    if(!empty($line['owner_answered_ms']))return null;
    if(in_array($line['state'],['failed','canceled'],true))return null;
    if(!empty($line['ended_ms']))return 'A visitor called through your profile.';
    return match($line['route_kind']){
        'voicemail'=>'A profile caller reached voicemail.',
        'agent'=>'Your agent received a profile call.',
        default=>'Incoming phone call from your profile.',
    };
}

/** Push is independent of speech eligibility, tab presence and playback.
 * A delivered message only identifies the source. Verify it again at send. */
function vp3_profile_main_feed_caption_v1(PDO $db,int $owner,array $feed,int $message,bool $preview):?string
{
    require_once __DIR__.'/profile-main-feed-v1.php';
    require_once __DIR__.'/agent-notification-text-v1.php';
    $source=vp3_profile_main_feed_source_v1($db,$owner,(int)$feed['agent_id'],(int)$feed['conversation_id'],$message);
    if(!$source)return null;
    if($source['kind']==='arrival'){
        $item=$source['item'];$facts=$source['source'];
        if(!$preview)return 'A visitor opened your profile.';
        $name=vp3_alert_plain_v1($facts['label']??'',40)?:'A visitor';
        $context=$facts['arrival_context']??[];
        $chat=$item['arrival_context']==='chat';
        $line=$name.($chat?' started a profile chat.':(($context['visit_kind']??'')==='returning'?' returned to your profile.':' visited your profile.'));
        if(($context['visit_kind']??'')==='first_recorded')$line.=' First recorded visit from this browser.';
        // Prior conversation excerpts and relationship evidence stay in Chat.
        return vp3_phone_push_caption_v1($line,160);
    }
    $card=$source['card'];
    $name=$preview?(vp3_alert_plain_v1($card['visitor_label']??'',40)?:'Visitor'):'Visitor';
    if($source['kind']==='message'){
        $requested=$source['turn']['state']==='owner_requested';
        if(!$preview)return $requested?'A profile visitor asked to talk to you.':'New message from a profile visitor.';
        $label=$requested?'Profile · '.$name.' asked for you':'Profile chat · '.$name;
        return vp3_alert_lines_v1($label,[$card['visitor_message']??'']);
    }
    if($source['kind']==='call'){
        $call=$source['call'];
        if($call['offered_by']!=='visitor')return null;
        $mode=$call['mode']==='video'?'video':'audio';
        $state=$card['state']??$call['state'];
        if($state==='offered'&&(int)$call['offer_expires_at_ms']<=vp3_profile_call_now_pa3c())$state='expired';
        return match($state){
            'offered'=>'Incoming profile '.$mode.' call'.($preview?' from '.$name:'').'.',
            'expired'=>'Missed profile '.$mode.' call'.($preview?' from '.$name:'').'.',
            default=>null,
        };
    }
    return null;
}
