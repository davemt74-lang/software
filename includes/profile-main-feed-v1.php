<?php
declare(strict_types=1);

require_once __DIR__.'/main-feed-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/profile-agent-handoff-pa3.php';
require_once __DIR__.'/profile-main-feed-alert-v1.php';

/** Never use the visitor's current account, a selected tab, or a paired phone as a destination. */
function vp3_profile_main_feed_scope_v1(PDO $pdo,int $owner): ?array
{
    if($owner<1||!schema_metadata_table_exists($pdo,'agent_main_feeds_v1'))return null;
    $feed=vp3_main_feed_v1($pdo,$owner,false);
    if(!$feed)return null;
    try{
        $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$owner],$feed['agent_id'],$feed['conversation_id'],false,true);
        vp3_profile_handoff_owner_pa3($pdo,$scope['user'],$feed['conversation_id'],$feed['agent_id']);
    }catch(Vp3PrivateOwnerChatExceptionV1|VP3ProfileHandoffException $e){return null;}
    return $feed;
}

/**
 * Save the same opaque marker a visible tab would have created. The source
 * transaction already owns the turn, call or arrival lock. This is not a
 * pickup, a speech claim, an open tab or an acknowledgement of delivery.
 */
function vp3_profile_main_feed_post_v1(PDO $pdo,string $kind,array $row,?array $speechItem=null): void
{
    $owner=(int)$row['owner_user_id'];
    $nested=$pdo->inTransaction();
    try{
        $feed=vp3_profile_main_feed_scope_v1($pdo,$owner);
        if(!$feed)return;
        $chat=$feed['conversation_id'];$agent=$feed['agent_id'];
        if($kind==='agent_message'){
            // An Agent-only chat has no doorbell. A conversation already
            // displayed in this feed continues in its existing handoff UI.
            $q=$pdo->prepare('SELECT d.delivery_id FROM profile_agent_handoff_deliveries_pa3 d
                JOIN profile_agent_handoff_turns_pa3 t ON t.id=d.turn_id AND t.owner_user_id=d.owner_user_id
                WHERE d.owner_user_id=? AND t.conversation_id=? AND d.chat_conversation_id=? AND d.chat_agent_id=? LIMIT 1');
            $q->execute([$owner,(int)$row['conversation_id'],$chat,$agent]);
            if($q->fetchColumn())$kind='handoff';
            elseif($speechItem){$kind='speech';$row=$speechItem;}
            else return;
        }
        $id=(int)$row['id'];
        vp3_profile_handoff_atomic_pa3($pdo,function()use($pdo,$kind,$row,$owner,$id,$chat,$agent){
            if($kind==='speech'){
                if((int)$row['chat_message_id']>0)return;
                $marker=['profile_speech'=>['contract'=>VP3_PROFILE_SPEECH_PA4A,'item_id'=>$id,'revision'=>(int)$row['revision'],
                    'kind'=>$row['kind'],'public_conversation_id'=>(int)$row['public_conversation_id']]];
                $title=$row['kind']==='arrival'?'Profile visitor announcement.':'Profile visitor message.';
            }elseif($kind==='handoff'){
                $marker=['profile_handoff'=>['contract'=>VP3_PROFILE_HANDOFF_PA3,'turn_id'=>$id,
                    'revision'=>(int)$row['version'],'conversation_id'=>(int)$row['conversation_id']]];
                $title='Profile visitor conversation.';
            }elseif($kind==='call'){
                $marker=['profile_call'=>['contract'=>VP3_PROFILE_CALL_PA3C,'call_id'=>$id,
                    'revision'=>(int)$row['revision'],'conversation_id'=>(int)$row['conversation_id']]];
                $title='Profile visitor call.';
            }else return;

            $date=vp3_profile_handoff_date_pa3();
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)")
                ->execute([$chat,$title,json_encode(['sources'=>[]]+$marker,JSON_THROW_ON_ERROR),$date]);
            $message=(int)$pdo->lastInsertId();
            if($kind==='speech'){
                $bind=$pdo->prepare('UPDATE profile_speech_items_pa4a SET chat_conversation_id=?,chat_agent_id=?,chat_message_id=?,updated_at_ms=?
                    WHERE id=? AND owner_user_id=? AND chat_message_id=0');
                $bind->execute([$chat,$agent,$message,vp3_profile_speech_now_pa4a(),$id,$owner]);
                if($bind->rowCount()!==1)throw new RuntimeException('Arrival card already bound.');
            }elseif($kind==='handoff'){
                // A real tab obtains its own delivery against this same Chat message before it can acknowledge.
                $pdo->prepare('INSERT INTO profile_agent_handoff_deliveries_pa3(delivery_id,turn_id,owner_user_id,tab_id,chat_conversation_id,chat_agent_id,chat_message_id,turn_version,conversation_epoch,created_at_ms) VALUES(?,?,?,?,?,?,?,?,?,?)')
                    ->execute([bin2hex(random_bytes(16)),$id,$owner,'',$chat,$agent,$message,(int)$row['version'],(int)$row['conversation_epoch'],vp3_profile_handoff_now_pa3()]);
            }else{
                $pdo->prepare('INSERT INTO profile_call_deliveries_pa3c(delivery_id,owner_user_id,call_id,chat_conversation_id,chat_agent_id,chat_message_id,created_at_ms) VALUES(?,?,?,?,?,?,?)')
                    ->execute([bin2hex(random_bytes(16)),$owner,$id,$chat,$agent,$message,vp3_profile_call_now_pa3c()]);
            }
            $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$date,$chat,$owner]);
            vp3_profile_main_feed_alert_v1($pdo,$owner,$agent,$chat,$message);
        });
    }catch(Throwable $e){
        // A missing optional projection must not fail an accepted public visitor action.
        if($nested&&!$pdo->inTransaction())throw $e;
        error_log('VP3 Profile Main Feed '.$kind.' projection failed ('.get_class($e).', '.(int)$e->getCode().').');
    }
}

/** Recheck one bound marker at notification time, without claiming a turn or fetching Chat history. */
function vp3_profile_main_feed_source_v1(PDO $pdo,int $owner,int $agent,int $chat,int $message): ?array
{
    $feed=vp3_profile_main_feed_scope_v1($pdo,$owner);
    if(!$feed||$feed['agent_id']!==$agent||$feed['conversation_id']!==$chat||$message<1)return null;
    // Profile availability controls live pickup and speech. The Main Feed
    // grant controls alerts, including while the owner is away or in DND.
    $q=$pdo->prepare("SELECT context_json,message FROM chat_messages WHERE id=? AND conversation_id=? AND user_id IS NULL AND role='assistant'");
    $q->execute([$message,$chat]);
    $post=$q->fetch(PDO::FETCH_ASSOC);
    if(!$post||strlen((string)$post['context_json'])>65536)return null;
    $marker=json_decode((string)$post['context_json'],true);
    if(!is_array($marker)||count(array_intersect(['profile_speech','profile_call','profile_handoff'],array_keys($marker)))!==1)return null;
    require_once __DIR__.'/profile-calls-pa3c.php';
    require_once __DIR__.'/profile-visitor-speech-pa4a.php';
    try{
        $speech=$marker['profile_speech']??null;
        if(($speech['contract']??null)===VP3_PROFILE_SPEECH_PA4A){
            if(!is_int($speech['item_id']??null)||$post['message']!==(($speech['kind']??null)==='arrival'?'Profile visitor announcement.':'Profile visitor message.'))return null;
            $q=$pdo->prepare('SELECT * FROM profile_speech_items_pa4a WHERE id=? AND owner_user_id=? AND chat_conversation_id=? AND chat_agent_id=? AND chat_message_id=?');
            $q->execute([$speech['item_id']??0,$owner,$chat,$agent,$message]);
            $item=$q->fetch(PDO::FETCH_ASSOC);
            if(!$item||($speech['kind']??null)!==$item['kind']||($speech['public_conversation_id']??null)!==(int)$item['public_conversation_id'])return null;
            $source=vp3_profile_speech_source_pa4a($pdo,$item,false,false);
            if($item['kind']==='arrival'){
                // Notifications need only the current disclosure and first/returning status.
                require_once __DIR__.'/profile-arrival-context-v1.php';
                $context=vp3_profile_arrival_context_v1($pdo,$item,$source,false,false);
                return ['kind'=>'arrival','item'=>$item,'source'=>['label'=>$source['label'],'text'=>$context['text'],
                    'arrival_context'=>['visit_kind'=>$context['visit_kind']]]];
            }
            return ['kind'=>'message','turn'=>$source['turn'],'card'=>['visitor_label'=>$source['label'],'visitor_message'=>$source['text']]];
        }
        $call=$marker['profile_call']??null;
        if(($call['contract']??null)===VP3_PROFILE_CALL_PA3C){
            if(!is_int($call['call_id']??null)||$post['message']!=='Profile visitor call.')return null;
            $q=$pdo->prepare('SELECT c.* FROM profile_call_deliveries_pa3c d JOIN profile_calls_pa3c c ON c.id=d.call_id AND c.owner_user_id=d.owner_user_id
                WHERE c.id=? AND d.owner_user_id=? AND d.chat_conversation_id=? AND d.chat_agent_id=? AND d.chat_message_id=?');
            $q->execute([$call['call_id']??0,$owner,$chat,$agent,$message]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||$row['offered_by']!=='visitor'||($call['conversation_id']??null)!==(int)$row['conversation_id'])return null;
            vp3_profile_call_integrity_pa3c($row);
            vp3_profile_call_context_pa3c($pdo,$owner,(int)$row['conversation_id'],false,$row);
            return ['kind'=>'call','call'=>$row,'card'=>['visitor_label'=>vp3_profile_handoff_visitor_label_pa3($pdo,$row,'A visitor'),'mode'=>$row['mode']]];
        }
        $handoff=$marker['profile_handoff']??null;
        if(($handoff['contract']??null)!==VP3_PROFILE_HANDOFF_PA3||!is_int($handoff['turn_id']??null)||$post['message']!=='Profile visitor conversation.')return null;
        $q=$pdo->prepare("SELECT t.*,m.message,m.sender_user_id FROM profile_agent_handoff_deliveries_pa3 d
            JOIN profile_agent_handoff_turns_pa3 t ON t.id=d.turn_id AND t.owner_user_id=d.owner_user_id
            JOIN profile_agent_messages m ON m.id=t.visitor_message_id AND m.conversation_id=t.conversation_id AND m.sender_type='visitor'
            WHERE t.id=? AND d.owner_user_id=? AND d.chat_conversation_id=? AND d.chat_agent_id=? AND d.chat_message_id=? LIMIT 1");
        $q->execute([$handoff['turn_id']??0,$owner,$chat,$agent,$message]);
        $turn=$q->fetch(PDO::FETCH_ASSOC);
        if(!$turn||$turn['transport']!=='native'||($handoff['conversation_id']??null)!==(int)$turn['conversation_id']
            ||(int)$turn['sender_user_id']!==(int)$turn['visitor_user_id'])return null;
        $context=vp3_profile_call_context_pa3c($pdo,$owner,(int)$turn['conversation_id']);
        foreach(['visitor_user_id','profile_session_id','profile_agent_id'] as $field)
            if((int)$context['conversation'][$field]!== (int)$turn[$field])return null;
        $snapshot=json_decode((string)$turn['accepted_json'],true);
        if(($snapshot['contract']??null)!=='vp3.profile-accepted-turn.pa3'
            ||($snapshot['message_sha256']??null)!==hash('sha256',(string)$turn['message'])
            ||($snapshot['visitor_auth_revision']??null)!==$context['snapshot']['visitor_auth_revision']
            ||($snapshot['session_fingerprint']??null)!==$context['snapshot']['session_fingerprint'])return null;
        if(!hash_equals((string)$turn['credential_hash'],$context['binding']['credential_hash'])){
            $returned=array_replace($context['binding'],['credential_hash'=>$turn['credential_hash']]);
            if(!vp3_profile_visitor_replies_grant_valid_v1($pdo,$context['conversation'],$returned,$snapshot['visitor_return']??null))return null;
        }
        return ['kind'=>'message','turn'=>$turn,'card'=>['visitor_label'=>vp3_profile_handoff_visitor_label_pa3($pdo,$turn,'A visitor'),'visitor_message'=>$turn['message']]];
    }catch(VP3ProfileSpeechException|VP3ProfileCallException|VP3ProfileHandoffException $e){return null;}
}
