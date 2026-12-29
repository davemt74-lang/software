<?php
declare(strict_types=1);
require_once __DIR__.'/main-feed-push-v1.php';
require_once __DIR__.'/owner-alert-events-v3.php';
require_once __DIR__.'/agent-notification-text-v1.php';

/** Read private text only from the verified inbound turn with explicit device opt-in. */
function vp3_main_push_caption_v1(PDO $pdo,array $user,array $feed,array $post,int $now,bool $preview=false):?string
{
    $context=json_decode((string)$post['context_json'],true,24);
    if(!is_array($context)||!vp3_cloud_alert_fields_r7($context))return null;
    if(($context['source']??'')==='paired_phone_agent'){
        if($post['role']!=='user'||(int)$post['user_id']!==(int)$user['id'])return null;
        // The owner reply has the same source marker. Only an actual inbound turn qualifies.
        $columns=$preview?'t.message,d.device_name':'1 AS active';
        $inbound=vp3_phone_sql_v1($pdo,"SELECT $columns FROM vp3_paired_phone_turns_v1 t
            JOIN vp3_phone_devices_v1 d ON d.id=t.device_id AND d.owner_user_id=t.owner_user_id
            WHERE t.owner_user_id=? AND t.agent_id=? AND t.conversation_id=? AND t.user_message_id=?
            AND d.device_status='approved' AND d.expires_at>?",[$user['id'],$feed['agent_id'],$feed['conversation_id'],$post['id'],$now])->fetch(PDO::FETCH_ASSOC);
        if(!$inbound)return null;
        if($preview){
            $name=vp3_phone_push_caption_v1($inbound['device_name'],40)?:'Your connected phone';
            $line=preg_split('/\R/u',trim($inbound['message']),2)[0]??'';
            $summary=vp3_phone_push_caption_v1($line,112);
            if($summary!=='')return $name.' · '.$summary;
        }
        return 'Your paired phone sent a message.';
    }
    if($post['role']!=='assistant')return null;
    if(($context['source']??'')==='private_phone_tracking'){
        if((int)$post['user_id']!==(int)$user['id']||!schema_metadata_table_exists($pdo,'vp3_phone_video_scenes_v1'))return null;
        $scene=vp3_phone_sql_v1($pdo,"SELECT j.state,d.device_name FROM vp3_phone_video_scenes_v1 j
            JOIN vp3_phone_devices_v1 d ON d.id=j.device_id AND d.owner_user_id=j.owner_id
            JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=j.message_id AND t.map_link='phonescene'
                AND t.owner_user_id=j.owner_id AND t.map_device_id=j.source_id
            WHERE j.owner_id=? AND j.agent_id=? AND j.conversation_id=? AND j.message_id=? AND j.kind='live'
                AND d.device_status='approved' AND d.expires_at>? AND j.state IN ('done','failed')",
            [$user['id'],$feed['agent_id'],$feed['conversation_id'],$post['id'],$now])->fetch(PDO::FETCH_ASSOC);
        if(!$scene)return null;
        return vp3_owner_detail_v3($scene['state']==='done'?'Agent Eyes analyzed a live camera snapshot.':'Agent Eyes could not analyze the live snapshot.',
            $scene['device_name'],$preview);
    }
    if($post['user_id']!==null)return null;
    if(isset($context['profile_speech'])||isset($context['profile_handoff'])||isset($context['profile_call'])){
        require_once __DIR__.'/profile-main-feed-alert-v1.php';
        return vp3_profile_main_feed_caption_v1($pdo,(int)$user['id'],$feed,(int)$post['id'],$preview);
    }
    if(($context['phone_v1']['profile_incoming']??false)===true){
        require_once __DIR__.'/profile-main-feed-alert-v1.php';
        return vp3_profile_line_caption_v1($pdo,(int)$user['id'],$feed,(int)$post['id'],(string)($context['phone_v1']['call_id']??''));
    }
    if(($context['source']??'')==='agent_connection_gmail_inbox_update'){
        require_once __DIR__.'/phone-agent-workspace-sources-v1.php';
        $mail=vp3_phone_agent_source_resolve_v1($pdo,$user,$feed['agent_id'],'gmail_arrival',(string)$post['id'],$now,$preview);
        if(!$mail||$mail['conversation_id']!==$feed['conversation_id']||empty($mail['notification_eligible']))return null;
        if($preview&&!empty($mail['alert_preview']))return $mail['alert_preview'];
        if(!empty($mail['arrival_ref']))return $mail['arrival_count'].' new email'.($mail['arrival_count']===1?'':'s').' in Gmail.';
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
    $caption=vp3_main_specialist_caption_v2($pdo,$user,$feed,$post,$context,$now,$preview);
    if(!$caption)return null;
    $source=$context['source']??'';
    if($source==='agent_initiative'&&!empty($context['youtube_search_results_v1'])){
        return vp3_owner_media_caption_v3($pdo,$user,$feed,(int)$post['id'],$preview)??$caption;
    }
    if($preview&&in_array($source,['agent_curiosity_activity','agent_initiative_morning_brief','personal_trial_v1','specialist_review_v1',
        'improvement_review_v1','agent_coding_canvas','music_folder_review_v1'],true)){
        $text=vp3_phone_sql_v1($pdo,"SELECT message FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL",
            [$post['id'],$feed['conversation_id']])->fetchColumn();
        $line=vp3_alert_plain_v1($text);
        if($line!==''&&in_array($source,['personal_trial_v1','specialist_review_v1'],true)){
            $label=vp3_specialist_catalog_v1()[$context['specialist']]['label'];
            return vp3_alert_lines_v1($label,[$line]);
        }
        return vp3_alert_lines_v1($caption,[$line]);
    }
    return $caption;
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
    try{[$user,$feed,$title]=vp3_main_push_identity_v1($pdo,$row);}
    catch(RuntimeException $e){
        if($e instanceof PDOException||!in_array($e->getCode(),[403,422],true))throw $e;
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_main_push_v1 WHERE installation=? AND subscription_cipher=?',[$row['installation'],$row['subscription_cipher']]);
        return 'unavailable';
    }
    $test=(bool)$row['test_pending'];
    $cursor=(int)$row['cursor_id'];
    $id=$row['installation'];
    $event=bin2hex(random_bytes(16));
    $body=null;$message=0;$posted=(int)$row['test_at'];
    $preview=!empty($row['allow_preview']);
    $native=$test?null:vp3_main_next_native_v2($pdo,$row,$now);
    $route=[];$destination=$feed['conversation_id'];$category=$test?'test':'chat';
    if($native){
        [$pending,$route]=$native;
        $posted=(int)$pending['created_epoch'];$category=$pending['kind'];
        $body=$route['body'];$message=$route['message']??0;$destination=$route['conversation']??$destination;
        unset($route['body'],$route['message'],$route['conversation']);
    }elseif($test){
        if((int)$row['test_at']>$now-VP3_MAIN_TEST_TTL_V1)$body='Your Main Feed test notification arrived.';
    }else{
        $posts=vp3_phone_sql_v1($pdo,"SELECT id,role,user_id,context_json,created_at FROM chat_messages
            WHERE conversation_id=? AND id>? ORDER BY id LIMIT 40",
            [$feed['conversation_id'],$cursor])->fetchAll(PDO::FETCH_ASSOC);
        // New producers also queue a durable per-message reference. It can be
        // delivered before this legacy cursor (or commit out of ID order).
        $delivered=[];
        if($posts&&schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','message_id')){
            $ids=array_map('intval',array_column($posts,'id'));
            $q=vp3_phone_sql_v1($pdo,"SELECT message_id FROM vp3_main_receipts_v2 WHERE installation=?
                AND category='agent_post' AND outcome<>'retry' AND message_id IN (".implode(',',$ids).")",[$id]);
            $delivered=array_flip($q->fetchAll(PDO::FETCH_COLUMN));
        }
        foreach($posts as $post){
            $cursor=(int)$post['id'];
            if(isset($delivered[$cursor])||$post['created_at']<gmdate('Y-m-d H:i:s',$now-3600))continue;
            try{$body=vp3_main_push_caption_v1($pdo,$user,$feed,$post,$now,$preview);}
            catch(RuntimeException $error){
                if($error instanceof PDOException||!in_array($error->getCode(),[401,403,404,409,410,422],true))throw $error;
                continue;
            }
            if($body!==null){$message=$cursor;$posted=(int)strtotime($post['created_at'].' UTC');break;}
        }
    }
    if($body===null){
        $cleared=vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET cursor_id=?,next_at=?,test_pending=0 WHERE installation=?
            AND cursor_id=? AND test_at=? AND next_at=? AND test_pending=?',
            [$cursor,0,$id,$row['cursor_id'],$row['test_at'],$row['next_at'],$row['test_pending']]);
        // Retain the missed test after a subsequent Send test. This is a
        // terminal diagnostic only. It cannot enqueue a send or prove display.
        if($test&&$cleared->rowCount()===1&&$posted>0){
            try{
                if(schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')
                    &&!vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_main_receipts_v2 WHERE installation=?
                        AND category='test' AND post_epoch=? LIMIT 1",[$id,$posted])->fetchColumn()){
                    vp3_alert_target_v4($pdo,(int)$row['owner_user_id'],'main',$id,'','test',(string)$posted,
                        $posted,'expired_before_pickup',$now);
                }
            }catch(Throwable $error){error_log('VP3 missed test history unavailable ('.get_class($error).').');}
        }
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
    // An independent, one-use receipt for tapping this event. A browser
    // acceptance on its own never satisfies this receipt.
    $tap=null;
    if(schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')
        && schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','open_hash')
        && schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','opened_epoch')){
        $tap=vp3_phone_push_b64_v1(random_bytes(32));
        $route[$test?'tap':'open']=$tap;
    }
    $payload=json_encode(['v'=>1,'installation'=>$id,'event'=>$event,'proof'=>$proof,'title'=>$title,'body'=>$body,
        'agent'=>$feed['agent_id'],'conversation'=>$destination,'message'=>$message]+$route,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $timed=isset($row['post_epoch'],$row['attempt_epoch'],$row['accepted_epoch']);
    $claimed=vp3_phone_transaction_v1($pdo,static function()use($pdo,$row,$id,$cursor,$event,$proof,$now,$cfg,$body,$message,$posted,$timed,$preview,$native,$category,$tap,$title):array{
        [$user,$feed,$currentTitle]=vp3_main_push_identity_v1($pdo,$row);
        // A rename during preparation should retry with a fresh title, leaving the same cursor and recipient.
        if($title!==$currentTitle)return [];
        $liveRow=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_main_push_v1 WHERE installation=?'.vp3_phone_lock_v1($pdo),[$id])->fetch(PDO::FETCH_ASSOC);
        if(!$liveRow||$liveRow['last_event']!==$row['last_event']||!empty($liveRow['allow_preview'])!==$preview)return [];
        if($native){
            $p=$native[0];
            if(!vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_main_pending_v2 WHERE installation=? AND kind=? AND source_ref=?',
                [$id,$p['kind'],$p['source_ref']])->fetchColumn()||vp3_main_native_v2($pdo,$liveRow,$p,$now)!==$native[1])return [];
        }
        if($message&&!$native){
            $post=vp3_phone_sql_v1($pdo,"SELECT id,role,user_id,context_json FROM chat_messages WHERE conversation_id=? AND id=?",[$feed['conversation_id'],$message])->fetch(PDO::FETCH_ASSOC);
            if(!$post||vp3_main_push_caption_v1($pdo,$user,$feed,$post,$now,$preview)!==$body)return [];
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
        if($q->rowCount()!==1)return [];
        if($native)vp3_main_pending_remove_v2($pdo,$native[0]);
        if(schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')){
            vp3_phone_sql_v1($pdo,'INSERT INTO vp3_main_receipts_v2
                (event_ref,installation,proof_hash,category,post_epoch,attempt_epoch) VALUES(?,?,?,?,?,?)',
                [$event,$id,hash('sha256',$proof),$category,$posted,$now]);
            // Retain the exact bell or reminder event after consuming the pending row.
            if($native&&schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','source_ref'))
                vp3_phone_sql_v1($pdo,'UPDATE vp3_main_receipts_v2 SET source_ref=? WHERE event_ref=?',[$native[0]['source_ref'],$event]);
            if($message&&schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','message_id'))
                vp3_phone_sql_v1($pdo,'UPDATE vp3_main_receipts_v2 SET message_id=? WHERE event_ref=?',[$message,$event]);
            if($tap!==null)vp3_phone_sql_v1($pdo,'UPDATE vp3_main_receipts_v2 SET open_hash=? WHERE event_ref=?',
                [hash('sha256',$tap),$event]);
        }
        return ['claimed'=>true];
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
    $code=preg_match('/^[a-z0-9_]{1,64}$/D',(string)($result['code']??''))?$result['code']:'transport_unknown';
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$state,$id,$event,$finished,$delay,$timed,$retry,$row,$cursor,$test,$attempts,$native,$code):array{
        // A very fast receipt may have already confirmed display. Always release the
        // reservation for this event. Never overwrite that receipt or retry it.
        $live=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_main_push_v1 WHERE installation=? AND last_event=?'.vp3_phone_lock_v1($pdo),[$id,$event])->fetch(PDO::FETCH_ASSOC);
        if(!$live)return [];
        $accepted=$state==='accepted'?$finished:0;
        if(schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')){
            vp3_phone_sql_v1($pdo,'UPDATE vp3_main_receipts_v2 SET accepted_epoch=?,
                outcome=CASE WHEN observed_epoch=0 AND outcome<>\'opened\' THEN ? ELSE outcome END WHERE event_ref=?',[$accepted,$state,$event]);
        }
        if(schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','delivery_code'))
            vp3_phone_sql_v1($pdo,'UPDATE vp3_main_receipts_v2 SET delivery_code=? WHERE event_ref=? AND delivery_code IS NULL',[$code,$event]);
        if($timed&&$accepted)vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET accepted_epoch=? WHERE installation=? AND last_event=?',[$accepted,$id,$event]);
        if($live['proof_hash']===null){
            vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET next_at=0,attempts=0 WHERE installation=? AND last_event=?',[$id,$event]);
            return [];
        }
        $testPending=(int)($live['test_pending']||($retry&&$test));
        vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET last_result=?,attempts=?,cursor_id=?,test_pending=?,next_at=?
            WHERE installation=? AND last_event=?',
            [$state,$retry?$attempts:0,$retry?$row['cursor_id']:$cursor,$testPending,$finished+$delay,$id,$event]);
        if($native&&$retry&&vp3_main_native_v2($pdo,$live,$native[0],$finished)===$native[1]){
            $p=$native[0];
            vp3_phone_sql_v1($pdo,'INSERT INTO vp3_main_pending_v2 (installation,kind,source_ref,created_epoch) VALUES(?,?,?,?)',
                [$id,$p['kind'],$p['source_ref'],$p['created_epoch']]);
        }
        return [];
    });
    return $state;
}

/** At most one owner provider attempt per worker tick. No mailbox scan or new Chat. */
function vp3_main_push_tick_v1(PDO $pdo,int $now,?callable $exchange=null):string
{
    if(PHP_SAPI!=='cli'||vp3_phone_transaction_active_v1($pdo)||!vp3_main_push_ready_v1($pdo))return 'idle';
    $key=vp3_main_due_key_v2($pdo);
    $rows=vp3_phone_sql_v1($pdo,'SELECT s.* FROM vp3_main_push_v1 s WHERE '.vp3_main_due_sql_v2($pdo)
        .' ORDER BY next_at,updated_at,installation LIMIT 10',[$now,$key])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $row){
        try{
            $state=vp3_main_push_send_v1($pdo,$row,$now,$exchange);
            if($state!=='idle')return $state;
            // A cursor page with no eligible post is still progress. Finish
            // bounded pages without waiting an entire cron interval per 40 replies.
            for($page=1;$page<5;$page++){
                $next=vp3_phone_sql_v1($pdo,'SELECT s.* FROM vp3_main_push_v1 s WHERE s.installation=? AND '.vp3_main_due_sql_v2($pdo),
                    [$row['installation'],$now,$key])->fetch(PDO::FETCH_ASSOC);
                if(!$next)break;
                $state=vp3_main_push_send_v1($pdo,$next,$now,$exchange);
                if($state!=='idle')return $state;
            }
        }catch(Throwable $error){
            vp3_phone_sql_v1($pdo,"UPDATE vp3_main_push_v1 SET next_at=?,last_result='unavailable' WHERE installation=? AND next_at=?",
                [$now+60,$row['installation'],$row['next_at']]);
            error_log('VP3 Main Feed push temporarily unavailable ('.get_class($error).', '.basename($error->getFile()).' line '.$error->getLine().').');
            $failed=true;
        }
    }
    return !empty($failed)?'unavailable':'idle';
}
