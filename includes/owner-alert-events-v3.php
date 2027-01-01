<?php
declare(strict_types=1);
require_once __DIR__.'/main-feed-push-sources-v2.php';
require_once __DIR__.'/alert-targets-v4.php';

/** The producer calls this only on the first successful write. Store opaque IDs
 * in the same transaction. A missing optional delivery table cannot abort Chat. */
function vp3_owner_alert_event_v3(PDO $db,int $owner,string $kind,string $ref,?int $created=null):void
{
    if($owner<1||$ref===''||strlen($ref)>64)return;
    try{
        $now=$created??time();
        if(!vp3_main_queue_v2($db,$owner,$kind,$ref,$now))return;
        try{vp3_alert_capture_v4($db,$owner,$kind,$ref,$now);}
        catch(Throwable $error){error_log('VP3 notification reference unavailable ('.get_class($error).').');}
        if(PHP_SAPI!=='cli'&&in_array($kind,['agent_post','image_ready'],true)){
            vp3_owner_alert_hints_v3($db,$owner,$kind,$ref);
            vp3_cloud_alert_wake_v1($db);
        }
        if(in_array($kind,['listening','youtube_play','playlist_play','opportunity'],true))
            vp3_owner_activity_phone_v3($db,$owner,$kind,$ref,$now);
    }catch(Throwable $e){
        error_log('VP3 owner alert enqueue failed ('.get_class($e).', '.(int)$e->getCode().').');
    }
}

function vp3_owner_detail_v3(string $caption,?string $detail,bool $preview):string
{
    $safe=$preview?vp3_phone_push_caption_v1((string)$detail,110):'';
    return vp3_phone_push_caption_v1($caption.($safe!==''?' · '.$safe:''),160);
}

/** A different private Chat of the same agent may produce a result. Never
 * follow an arbitrary Chat id from a notification or jump to another agent. */
function vp3_owner_post_v3(PDO $db,int $owner,int $agent,int $mid):?array
{
    $q=$db->prepare("SELECT m.id,m.role,m.user_id,m.context_json,m.created_at,m.conversation_id
        FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE m.id=? AND c.user_id=? AND COALESCE(c.user_agent_id,0)=? AND m.role='assistant'
        AND (m.user_id IS NULL OR m.user_id=?)");
    foreach([$mid,$owner,$agent,$owner] as $i=>$n)$q->bindValue($i+1,$n,PDO::PARAM_INT);
    $q->execute();
    $post=$q->fetch(PDO::FETCH_ASSOC);
    if(!$post||!vp3_cloud_alert_post_r7($post)||!vp3_phone_agent_private_chat_v1($db,$owner,$agent,(int)$post['conversation_id']))return null;
    return $post;
}

/** Re-read the consented, still available results. A suggestion, media control,
 * stale search, or raw Chat text is never evidence of a play. */
function vp3_owner_media_caption_v3(PDO $db,array $user,array $feed,int $mid,bool $preview):?string
{
    $owner=(int)$user['id'];$agent=(int)$feed['agent_id'];$cid=(int)$feed['conversation_id'];
    if(schema_metadata_table_exists($db,'music_chat_results_v1')){
        $id=vp3_phone_sql_v1($db,'SELECT result_id FROM music_chat_results_v1
            WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND assistant_message_id=? AND expires_at>?',
            [$owner,$agent,$cid,$mid,time()])->fetchColumn();
        if($id){
            require_once __DIR__.'/music-chat-library-v1.php';
            $view=vp3_music_chat_result_read_v1($db,$user,$agent,$cid,$id);
            if(!vp3_cloud_alert_fields_r7($view))return null;
            $items=array_values(array_filter($view['items']??[],static fn($item)=>!empty($item['available'])));
            $count=count($items);
            if(!$count||($view['source_message_id']??0)!==$mid)return null;
            $label=($view['source']??'')==='youtube'?'YouTube':'Music';
            return vp3_owner_detail_v3($label.' · '.$count.' song'.($count===1?'':'s').' ready to play.',
                $items[0]['title']??null,$preview);
        }
    }
    if(!schema_metadata_table_exists($db,'agent_connection_youtube_results_v1'))return null;
    require_once __DIR__.'/agent-connection-youtube-chat-v1.php';
    $result=agent_connection_youtube_results_read_v1($db,$owner,$agent,$cid,[$mid])[$mid]??null;
    $count=count($result['videos']??[]);
    if(!$count||!vp3_cloud_alert_fields_r7($result))return null;
    $label=($result['suggestion_kind']??'')==='playlist'?'YouTube playlist':'YouTube search';
    return vp3_owner_detail_v3($label.' · '.$count.' video'.($count===1?'':'s').' ready.',
        $result['query']??$result['videos'][0]['title']??null,$preview);
}

/** A producer reference is only a hint. Revalidate the owner and data again
 * inside the send claim, including preview permission and current source. */
function vp3_owner_native_alert_v3(PDO $db,array $row,string $kind,string $ref,int $now):?array
{
    $owner=(int)$row['owner_user_id'];$agent=(int)$row['agent_id'];$preview=!empty($row['allow_preview']);
    $user=vp3_phone_agent_workspace_user_v1($db,$owner);
    if($kind==='agent_post'){
        if(!ctype_digit($ref)||!($m=vp3_owner_post_v3($db,$owner,$agent,(int)$ref)))return null;
        $chat=(int)$m['conversation_id'];
        $feed=['agent_id'=>$agent,'conversation_id'=>$chat];
        $body=vp3_main_push_caption_v1($db,$user,$feed,$m,$now,$preview);
        if($body===null&&$m['user_id']===null){
            $context=json_decode((string)$m['context_json'],true);
            // A suppressed, stale or superseded initiative must remain suppressed.
            if(!in_array($context['source']??'',['agent_initiative','specialist_event_v1'],true))
                $body=vp3_owner_media_caption_v3($db,$user,$feed,(int)$ref,$preview);
        }
        return $body!==null?['body'=>$body,'conversation'=>$chat,'message'=>(int)$ref]:null;
    }
    if($kind==='image_ready'){
        if(!preg_match('/^[a-f0-9-]{36}$/D',$ref))return null;
        require_once __DIR__.'/phone-agent-workspace-sources-v1.php';
        $item=vp3_phone_agent_source_resolve_v1($db,$user,$agent,'image',$ref,$now);
        if(!$item||!vp3_cloud_alert_fields_r7($item)||$item['state']!=='ready')return null;
        return ['body'=>vp3_owner_detail_v3($item['summary'],$item['title'],$preview),'conversation'=>$item['conversation_id']];
    }
    return vp3_owner_listening_alert_v3($db,$user,$agent,$kind,$ref,$preview);
}

function vp3_owner_listening_alert_v3(PDO $db,array $user,int $agent,string $kind,string $ref,bool $preview):?array
{
    $owner=(int)$user['id'];
    if($kind==='opportunity'&&ctype_digit($ref)){
        if(!vp3_cloud_alert_reference_r7($db,$owner,$kind,$ref))return null;
        $title=vp3_phone_sql_v1($db,"SELECT p.title FROM agent_proactive_events p WHERE p.id=? AND p.user_id=?
            AND p.event_type='shown' AND p.source_kind='objective_proposal' AND NOT EXISTS (
                SELECT 1 FROM agent_proactive_events later WHERE later.user_id=p.user_id AND later.suggestion_hash=p.suggestion_hash
                AND later.id>p.id AND later.event_type IN ('acted','dismissed'))",[$ref,$owner])->fetchColumn();
        return $title?['body'=>vp3_owner_detail_v3('A new project suggestion is ready for review.',$title,$preview)]:null;
    }
    if($kind==='listening'&&ctype_digit($ref)){
        $play=vp3_phone_sql_v1($db,"SELECT h.requested_track_id FROM track_play_sessions s
            JOIN music_listening_sessions_v1 h ON h.session_id=s.id
            WHERE s.user_id=? AND s.id=? AND h.accepted_played_ms>0 AND s.source_context IN ('agent_chat','agent_player','player')",[$owner,$ref])->fetchColumn();
        if(!$play)return null;
        $track=null;
        if($preview&&function_exists('get_track_by_id')&&!function_exists('music_media_track'))
            require_once __DIR__.'/music-media.php';
        if($preview&&function_exists('music_media_track')&&function_exists('can_view_track')){
            $track=music_media_track((int)$play,$user);
            if(!$track||!vp3_cloud_alert_fields_r7($track)||!can_view_track($track,$user))return null;
        }
        return ['body'=>vp3_owner_detail_v3('A music track started playing.',$track['title']??null,$preview)];
    }
    if(!in_array($kind,['youtube_play','playlist_play'],true)||!preg_match('/^[a-f0-9-]{36}$/D',$ref))return null;
    require_once __DIR__.'/agent-connection-youtube-playback-v1.php';
    if(!agent_connection_youtube_enabled_v1()||!agent_connection_youtube_consent_v1($db,$owner))return null;
    $target=[];
    if($kind==='youtube_play'){
        $play=vp3_phone_sql_v1($db,'SELECT message_id,video_id FROM vp3_youtube_playback_v1 WHERE owner_user_id=? AND play_id=?',
            [$owner,$ref])->fetch(PDO::FETCH_ASSOC);
        if(!$play||!($post=vp3_owner_post_v3($db,$owner,$agent,(int)$play['message_id'])))return null;
        $cid=(int)$post['conversation_id'];$mid=(int)$post['id'];
        require_once __DIR__.'/agent-connection-youtube-chat-v1.php';
        $videos=agent_connection_youtube_results_read_v1($db,$owner,$agent,$cid,[$mid])[$mid]['videos']??[];
        $target=['conversation'=>$cid,'message'=>$mid];
    }else{
        $play=vp3_phone_sql_v1($db,'SELECT playlist_id,video_id FROM vp3_youtube_playlist_plays_v1 WHERE owner_user_id=? AND play_id=?',
            [$owner,$ref])->fetch(PDO::FETCH_ASSOC);
        if(!$play)return null;
        $list=vp3_youtube_playlist_row_v1($db,$owner,$play['playlist_id']);
        if(!$list||(int)$list['cached_until']<=time()||!vp3_owner_post_v3($db,$owner,$agent,(int)$list['source_message_id']))return null;
        $videos=json_decode($list['videos_json'],true)?:[];
    }
    if(!is_array($videos)||!vp3_cloud_alert_fields_r7($videos))return null;
    foreach($videos as $video)if(($video['video_id']??null)===$play['video_id']&&($video['made_for_kids']??null)===false){
        return ['body'=>vp3_owner_detail_v3($kind==='youtube_play'?'YouTube playback started.':'A YouTube playlist track started.',
            $video['title']??null,$preview)]+$target;
    }
    return null;
}

/** These owner events have no new Inbox card. Bind the existing owner notice
 * to the receiving phone's private grant. Other paired phones get nothing. */
function vp3_owner_activity_phone_v3(PDO $db,int $owner,string $kind,string $ref,int $now,?string $onlyDevice=null,?string $onlyGrant=null):void
{
    if(!schema_metadata_table_exists($db,'vp3_phone_agent_enrollments_v1')||
        !schema_metadata_table_exists($db,'vp3_phone_owner_notices_v1')||
        !schema_metadata_table_exists($db,'agent_main_feeds_v1'))return;
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    $feed=vp3_saved_main_feed_v1($db,$owner);
    if(!$feed)return;
    $agent=$feed['agent_id'];
    $grants=vp3_phone_sql_v1($db,"SELECT e.device_id,e.grant_id FROM vp3_phone_agent_enrollments_v1 e
        JOIN vp3_phone_devices_v1 d ON d.id=e.device_id AND d.owner_user_id=e.owner_user_id AND e.credential_hash=d.token_hash
        JOIN vp3_phone_push_subscriptions_v1 s ON s.device_id=d.id AND s.owner_user_id=d.owner_user_id AND s.credential_hash=d.token_hash
        WHERE e.owner_user_id=? AND e.selected_agent_id=? AND e.enabled=1 AND e.notifications_enabled=1
        AND d.device_status='approved' AND d.expires_at>? AND s.state='registered'
        AND e.notifications_since_epoch>0 AND e.notifications_since_epoch<=? ORDER BY e.device_id",
        [$owner,$agent,$now,$now])->fetchAll(PDO::FETCH_ASSOC);
    foreach($grants as $grant){
        if($onlyDevice!==null&&($onlyDevice!==$grant['device_id']||$onlyGrant!==$grant['grant_id']))continue;
        try{
            vp3_phone_transaction_v1($db,static function()use($db,$grant,$kind,$ref,$owner,$now,$agent):array{
                $d=vp3_phone_row_v1($db,$owner,$grant['device_id']);
                $source=$agent.':'.$ref;
                $notice=['owner_user_id'=>$owner,'device_id'=>$d['id'],'credential_hash'=>$d['token_hash'],
                    'source_ref'=>$source,'kind'=>$kind,'created_epoch'=>$now];
                $data=vp3_owner_activity_current_v3($db,$notice,$now,false);
                if(!$data)return [];
                $key=hash('sha256',$source);
                if(vp3_phone_sql_v1($db,'SELECT 1 FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND device_id=? AND kind=? AND source_key=?',
                    [$owner,$d['id'],$kind,$key])->fetchColumn())return [];
                $id=bin2hex(random_bytes(16));
                $url=isset($data['message'])?'chat.php?agent='.($agent?:'system').'&conversation_id='.$data['conversation'].'&message_id='.$data['message']
                    :($kind==='opportunity'?'chat.php':'chat.php?view=player');
                vp3_phone_sql_v1($db,'INSERT INTO vp3_phone_owner_notices_v1
                    (notice_ref,owner_user_id,device_id,credential_hash,kind,source_key,source_ref,target_url,created_epoch)
                    VALUES(?,?,?,?,?,?,?,?,?)',[$id,$owner,$d['id'],$d['token_hash'],$kind,$key,$source,$url,$now]);
                vp3_phone_push_event_enqueue_v1($db,$d,['type'=>'owner_notice','id'=>$id,'revision'=>1,
                    'grant_id'=>$grant['grant_id'],'expires_epoch'=>$now+3600],$now);
                return [];
            });
        }catch(Throwable $e){error_log('VP3 phone activity deferred ('.get_class($e).', '.(int)$e->getCode().').');}
    }
}

function vp3_owner_activity_current_v3(PDO $db,array $notice,int $now,bool $preview):?array
{
    require_once __DIR__.'/phone-alert-routing-v1.php';
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    $owner=(int)$notice['owner_user_id'];
    [$agent,$ref]=array_pad(explode(':',$notice['source_ref'],2),2,'');
    $d=vp3_phone_row_v1($db,$owner,$notice['device_id']);
    $e=vp3_phone_agent_workspace_enrollment_v1($db,$owner,$d['id']);
    if(!$e||!$e['enabled']||!$e['notifications_enabled']||!$e['notifications_since_epoch']
        ||(int)$e['notifications_since_epoch']>(int)$notice['created_epoch']||$d['device_status']!=='approved'
        ||(int)$d['expires_at']<=$now||$d['token_hash']!==$notice['credential_hash']||$e['credential_hash']!==$d['token_hash']
        ||!ctype_digit($agent)||(int)$agent!==(int)$e['selected_agent_id']
        ||(vp3_saved_main_feed_v1($db,$owner)['agent_id']??-1)!==(int)$agent
        ||(vp3_phone_alert_routes_v1($db,$d)['activity']??'now')!=='now')return null;
    $user=vp3_phone_agent_workspace_user_v1($db,$owner);
    if(!hash_equals(hash('sha256',$owner.':'.($user['password_hash']??'')),$e['owner_fingerprint']))return null;
    return vp3_owner_listening_alert_v3($db,$user,(int)$agent,$notice['kind'],$ref,$preview);
}

/** Optional fast path for an approved owner phone, including when no separate
 * browser exists. Only resolve after releasing HTTP. The normal scheduled
 * sweep reuses exactly the same item, grant, revision and duplicate checks. */
function vp3_owner_alert_hints_v3(PDO $db,int $owner=0,string $kind='',string $ref=''):void
{
    static $byConnection;
    $byConnection??=new WeakMap();
    if($owner>0){
        $hints=$byConnection[$db]??[];
        if(count($hints)<20)$hints[$owner.':'.$kind.':'.$ref]=[$owner,$kind,$ref];
        $byConnection[$db]=$hints;
        return;
    }
    if(empty($byConnection[$db])||$db->inTransaction())return;
    $hints=$byConnection[$db];unset($byConnection[$db]);
    if(!schema_metadata_table_exists($db,'vp3_phone_agent_enrollments_v1'))return;
    require_once __DIR__.'/phone-agent-workspace-worker-v1.php';
    if(vp3_phone_transaction_active_v1($db))return;
    $groups=[];
    foreach($hints as [$owner,$kind,$ref]){
        if($kind==='image_ready'){
            $q=$db->prepare('SELECT agent_id FROM agent_image_generations_v1 WHERE owner_user_id=? AND generation_id=?');
            $source='image';
        }else{
            $q=$db->prepare("SELECT COALESCE(c.user_agent_id,0) FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
                WHERE c.user_id=? AND m.id=? AND m.role='assistant'");
            $source='agent_result';
        }
        $q->execute([$owner,$ref]);
        $agent=$q->fetchColumn();
        if($agent!==false)$groups[$owner][(int)$agent][$source][]=$ref;
    }
    foreach($groups as $owner=>$agents)foreach($agents as $agent=>$sources)foreach($sources as $kind=>$refs)
        vp3_phone_activity_alerts_v3($db,$owner,$agent,$kind,$refs,time());
}
