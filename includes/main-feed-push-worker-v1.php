<?php
declare(strict_types=1);
require_once __DIR__.'/main-feed-push-v1.php';

/** Re-read the canonical post. Never use user-supplied URLs, HTML, senders or body text on a lock screen. */
function vp3_main_push_caption_v1(PDO $pdo,array $user,array $feed,array $post,int $now):?string
{
    $context=json_decode((string)$post['context_json'],true,24);
    if(!is_array($context))return null;
    if(($context['source']??'')==='paired_phone_agent'){
        if($post['role']!=='user'||(int)$post['user_id']!==(int)$user['id'])return null;
        // The owner reply has the same source marker. Only an actual inbound turn qualifies.
        $inbound=vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_paired_phone_turns_v1 t
            JOIN vp3_phone_devices_v1 d ON d.id=t.device_id AND d.owner_user_id=t.owner_user_id
            WHERE t.owner_user_id=? AND t.agent_id=? AND t.conversation_id=? AND t.user_message_id=?
            AND d.device_status='approved' AND d.expires_at>?",[$user['id'],$feed['agent_id'],$feed['conversation_id'],$post['id'],$now])->fetchColumn();
        return $inbound?'Your paired phone sent a message.':null;
    }
    if($post['role']!=='assistant'||$post['user_id']!==null)return null;
    if(($context['source']??'')==='agent_connection_gmail_inbox_update'){
        require_once __DIR__.'/phone-agent-workspace-sources-v1.php';
        $mail=vp3_phone_agent_source_resolve_v1($pdo,$user,$feed['agent_id'],'gmail_arrival',(string)$post['id'],$now);
        if(!$mail||$mail['conversation_id']!==$feed['conversation_id'])return null;
        if($mail['priority']==='important')return 'A priority email arrived in Gmail.';
        if(($mail['arrival_count']??0)>1)return $mail['arrival_count'].' new Gmail messages.';
        return 'New email in Gmail.';
    }
    if(isset($context['phone_v1']['kind']))return match($context['phone_v1']['kind']){
        'voicemail'=>'New voicemail in Main Feed.',
        'call'=>isset($context['phone_v1']['operator_signal'])?'Incoming call.':'A call update is ready.',
        'scheduled_outcome'=>'A scheduled call has finished.',
        default=>null,
    };
    return match($context['source']??''){
        'phone_feed_reference'=>'A call update is ready.',
        'agent_initiative'=>'A new agent result is ready in Main Feed.',
        default=>null,
    };
}

function vp3_main_push_identity_v1(PDO $pdo,array $row):array
{
    $owner=(int)$row['owner_user_id'];
    $user=vp3_phone_agent_workspace_user_v1($pdo,$owner);
    $feed=vp3_saved_main_feed_v1($pdo,$owner);
    vp3_phone_push_need_v1($feed&&$feed['agent_id']===(int)$row['agent_id']
        &&$feed['conversation_id']===(int)$row['conversation_id']
        &&hash_equals($row['owner_hash'],hash('sha256',$owner.':'.$user['password_hash'])),403);
    $agent=vp3_phone_agent_workspace_agent_v1($pdo,$owner,$feed['agent_id']);
    return [$user,$feed,vp3_phone_push_caption_v1($agent['name'],40)?:'Your agent'];
}

/** A stable, per-install cursor skips pre-enrollment history. The CAS before transport
 * prevents two schedulers from sending the same alert. No I/O under database locks. */
function vp3_main_push_send_v1(PDO $pdo,array $row,int $now,?callable $exchange=null):string
{
    [$user,$feed,$title]=vp3_main_push_identity_v1($pdo,$row);
    $test=(bool)$row['test_pending'];
    $cursor=(int)$row['cursor_id'];
    $id=$row['installation'];
    $event=bin2hex(random_bytes(16));
    $body=null;$message=0;$posted=(int)$row['test_at'];
    if($test){
        if((int)$row['test_at']>$now-600)$body='Your Main Feed test notification arrived.';
    }else{
        $posts=vp3_phone_sql_v1($pdo,"SELECT id,role,user_id,context_json,created_at FROM chat_messages
            WHERE conversation_id=? AND id>? ORDER BY id LIMIT 40",
            [$feed['conversation_id'],$cursor])->fetchAll(PDO::FETCH_ASSOC);
        foreach($posts as $post){
            $cursor=(int)$post['id'];
            if($post['created_at']<gmdate('Y-m-d H:i:s',$now-3600))continue;
            $body=vp3_main_push_caption_v1($pdo,$user,$feed,$post,$now);
            if($body!==null){$message=$cursor;$posted=(int)strtotime($post['created_at'].' UTC');break;}
        }
    }
    if($body===null){
        vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET cursor_id=?,next_at=?,test_pending=0 WHERE installation=?
            AND cursor_id=? AND test_at=? AND next_at=?',[$cursor,0,$id,$row['cursor_id'],$row['test_at'],$row['next_at']]);
        return 'idle';
    }
    $key=vp3_phone_push_master_v1();
    $push=vp3_phone_push_config_v1($pdo);
    $cfg=vp3_phone_push_delivery_config_v1($pdo);
    if(!$cfg||!$cfg['enabled']||!vp3_phone_push_config_valid_v1($push,$key)||$row['key_id']!==hash('sha256',$push['public_key']))return 'disabled';
    $saved=json_decode(ai_decrypt_secret_with_key($row['subscription_cipher'],$key),true,8,JSON_THROW_ON_ERROR);
    $sub=vp3_phone_push_parse_v1($saved['subscription']??null,$now);
    vp3_phone_push_need_v1($saved['owner']===(int)$row['owner_user_id']&&$saved['installation']===$id
        &&hash_equals($row['endpoint_hash'],hash('sha256',$sub['endpoint'])),403);
    $vapid=json_decode(ai_decrypt_secret_with_key($push['private_cipher'],$key),true,8,JSON_THROW_ON_ERROR);
    $vapid['subject']=$cfg['subject'];
    $origin='https://'.parse_url($sub['endpoint'],PHP_URL_HOST);
    $authorization=vp3_phone_push_vapid_cache_get_v1($pdo,$vapid+['config_revision'=>(int)$cfg['revision']],$origin,$now,
        'vp3_phone_push_transport_vapid_header_v1');
    $vapid['authorization']=$authorization['authorization'];
    $proof=vp3_phone_push_b64_v1(random_bytes(32));
    $payload=json_encode(['v'=>1,'installation'=>$id,'event'=>$event,'proof'=>$proof,'title'=>$title,'body'=>$body,
        'agent'=>$feed['agent_id'],'conversation'=>$feed['conversation_id'],'message'=>$message],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $timed=isset($row['post_epoch'],$row['attempt_epoch'],$row['accepted_epoch']);
    $claimed=vp3_phone_transaction_v1($pdo,static function()use($pdo,$row,$id,$cursor,$event,$proof,$now,$cfg,$body,$message,$posted,$timed):array{
        [$user,$feed]=vp3_main_push_identity_v1($pdo,$row);
        if($message){
            $post=vp3_phone_sql_v1($pdo,"SELECT id,role,user_id,context_json FROM chat_messages WHERE conversation_id=? AND id=?",[$feed['conversation_id'],$message])->fetch(PDO::FETCH_ASSOC);
            if(!$post||vp3_main_push_caption_v1($pdo,$user,$feed,$post,$now)!==$body)return [];
        }
        $push=vp3_phone_push_config_v1($pdo,true);
        $live=vp3_phone_push_delivery_config_v1($pdo,true);
        if(!$live||!$live['enabled']||!$push||hash('sha256',$push['public_key'])!==$row['key_id']
            ||(int)$live['revision']!==(int)$cfg['revision'])return [];
        // Consume before HTTP. A process lost during dispatch cannot replay an ambiguous send.
        $timing=$timed?'post_epoch=?,attempt_epoch=?,accepted_epoch=0,':'';
        $q=vp3_phone_sql_v1($pdo,"UPDATE vp3_main_push_v1 SET {$timing}cursor_id=?,last_event=?,proof_hash=?,observed_at=0,
            last_result='uncertain',test_pending=0,next_at=?,updated_at=? WHERE installation=? AND cursor_id=?
            AND next_at=? AND test_at=? AND test_pending=? AND subscription_cipher=?",
            [...($timed?[max(0,$posted),$now]:[]),$cursor,$event,hash('sha256',$proof),$now+60,$now,$id,$row['cursor_id'],$row['next_at'],$row['test_at'],$row['test_pending'],$row['subscription_cipher']]);
        return $q->rowCount()===1?['claimed'=>true]:[];
    });
    if(!$claimed)return 'changed';
    $options=['topic'=>$event,'ttl'=>600,'urgency'=>'high'];
    $result=vp3_phone_push_transport_attempt_v1($sub,$vapid,$payload,$options,$exchange??'vp3_phone_push_transport_exchange_v1');
    $attempts=(int)$row['attempts']+1;
    $state=$result['state'];
    if($state==='retry'&&$attempts>=5)$state='failed';
    $retry=$state==='retry';
    $delay=$retry?max(30*(2**($attempts-1)),(int)$result['retry_after']):0;
    $finished=max(time(),$now);
    if($timed&&$state==='accepted'){
        vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET accepted_epoch=? WHERE installation=? AND last_event=?',
            [$finished,$id,$event]);
    }
    vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET last_result=?,attempts=?,cursor_id=?,test_pending=?,next_at=?
        WHERE installation=? AND last_event=? AND observed_at=0 AND test_at=?',
        [$state,$retry?$attempts:0,$retry?$row['cursor_id']:$cursor,(int)($retry&&$test),$finished+$delay,$id,$event,$row['test_at']]);
    return $state;
}

/** At most one owner provider attempt per worker tick. No mailbox scan or new Chat. */
function vp3_main_push_tick_v1(PDO $pdo,int $now,?callable $exchange=null):string
{
    if(PHP_SAPI!=='cli'||vp3_phone_transaction_active_v1($pdo)||!vp3_main_push_ready_v1($pdo))return 'idle';
    $rows=vp3_phone_sql_v1($pdo,"SELECT s.* FROM vp3_main_push_v1 s WHERE next_at<=? AND last_result<>'expired' AND
        (test_pending=1 OR EXISTS(SELECT 1 FROM chat_messages m WHERE m.conversation_id=s.conversation_id AND m.id>s.cursor_id)) ORDER BY next_at,updated_at,installation LIMIT 10",[$now])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $row){
        try{
            $state=vp3_main_push_send_v1($pdo,$row,$now,$exchange);
            if($state!=='idle')return $state;
        }catch(Throwable $error){
            if($error instanceof RuntimeException&&!($error instanceof PDOException)&&in_array($error->getCode(),[403,422],true)){
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_main_push_v1 WHERE installation=? AND subscription_cipher=?',[$row['installation'],$row['subscription_cipher']]);
            }else{
                vp3_phone_sql_v1($pdo,"UPDATE vp3_main_push_v1 SET next_at=?,last_result='unavailable' WHERE installation=? AND next_at=?",
                    [$now+60,$row['installation'],$row['next_at']]);
                error_log('VP3 Main Feed push temporarily unavailable ('.get_class($error).').');
            }
            return 'unavailable';
        }
    }
    return 'idle';
}
