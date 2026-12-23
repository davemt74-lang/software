<?php
declare(strict_types=1);

require_once __DIR__.'/agent-chat-boundary-v380.php';
require_once __DIR__.'/phone-workspace-v1.php';
require_once __DIR__.'/request-performance.php';

function vp3_agent_phone_shell_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT owner_user_id,agent_id,conversation_id FROM phone_browser_contexts_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

/** Explicit upgrade only; a page read never creates storage or a conversation. */
function vp3_agent_phone_shell_install_v1(PDO $pdo): void
{
    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Upgrade Phone outside a transaction.');
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_browser_contexts_v1(owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,PRIMARY KEY(owner_user_id,agent_id))'.$suffix);
}

/** Durable owner + Agent context, independent of the currently rendered page. */
function vp3_agent_phone_shell_context_v1(PDO $pdo,array $user,int $aid,bool $create=false): array
{
    $scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid]);
    if(!vp3_agent_phone_shell_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable calls across pages.',503);
    // Only a binding change needs the owner lock. Resolve a saved context
    // against the current private Chat, even when a stale mapping still exists.
    $read=static function(array $scope)use($pdo,$aid):array{
        $uid=$scope['owner_user_id'];
        $q=$pdo->prepare('SELECT conversation_id FROM phone_browser_contexts_v1 WHERE owner_user_id=? AND agent_id=?');
        $q->execute([$uid,$aid]);
        $cid=(int)$q->fetchColumn();
        $agent=$aid>0?vp3_agent_chat_resolve_agent_v380($pdo,$scope['user'],$aid):null;
        if($cid>0){
            $chat=vp3_agent_chat_conversation_v380($pdo,$cid,$uid,$agent);
            if(!$chat||!empty($chat['artist_workspace_id'])||!empty($chat['team_workspace_id'])||!empty($chat['is_shared']))$cid=0;
        }
        return ['owner_user_id'=>$uid,'agent_id'=>$aid,'conversation_id'=>$cid];
    };
    $existing=$read($scope);
    if(!$create||$existing['conversation_id']>0)return $existing;
    $candidate=static function()use($pdo,$scope,$aid):int{
        $chat=vp3_first_chat_v1($pdo,$scope['owner_user_id'],$aid);
        if(!$chat)vp3_phone_workspace_error_v1('phone_chat_required',409,'Open a private Chat with this Agent first.');
        return (int)$chat['id'];
    };
    $candidate(); // No write or lock when this agent has no private Chat.
    $bind=static function()use($pdo,$scope,$user,$aid,$read,$candidate):array{
        $start=hrtime(true);
        try{
            if(!request_performance_poll_owner_v1($pdo,$scope['owner_user_id'],true))vp3_phone_workspace_error_v1('phone_scope_changed');
        }finally{if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('db.phone_owner',$start);}
        $context=$read(vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid]));
        if($context['conversation_id']>0)return $context;
        $cid=$candidate();
        $pdo->prepare('DELETE FROM phone_browser_contexts_v1 WHERE owner_user_id=? AND agent_id=?')->execute([$scope['owner_user_id'],$aid]);
        $pdo->prepare('INSERT INTO phone_browser_contexts_v1(owner_user_id,agent_id,conversation_id) VALUES(?,?,?)')->execute([$scope['owner_user_id'],$aid,$cid]);
        $context['conversation_id']=$cid;
        return $context;
    };
    return request_performance_poll_transaction_v1($pdo,static fn()=>vp3_phone_transaction_v1($pdo,$bind));
}

/** Rehydrate a paired message from its current native source, never the generic
 * notification body. Revoked devices do not expose old message previews. */
function vp3_agent_phone_shell_message_v1(PDO $pdo,int $uid,int $aid,int $cid,int $mid): ?array
{
    $rows=vp3_paired_phone_owner_rows_v1($pdo,$uid,$aid,$cid,'t.user_message_id=?',[$mid],1);
    $row=$rows[0]??null;
    if(!$row)return vp3_phone_information_chat_message_v1($pdo,$uid,$aid,$cid,$mid);
    if($row['device_status']!=='approved'||(int)$row['expires_at']<=time())return null;
    $context=vp3_paired_phone_prompt_context_v1($row);
    $name=trim((string)($row['device_name']??''));
    if($name==='')$name='Connected phone #'.substr($row['device_id'],0,8);
    return ['sender_name'=>mb_substr($name,0,120),'device_id'=>$row['device_id'],
        'message'=>(string)$row['message'],'speech'=>'Message from '.$name.': '.$row['message'],
        'reply'=>$context['actions'][0]??null];
}

/** Consume native phone receipts and save their Chat cards + generic owner notice
 * together. Unread notices survive a lost HTTP response or a page navigation. */
function vp3_agent_phone_shell_activity_v1(PDO $pdo,array $user): array
{
    $live=vp3_phone_workspace_live_user_v1($pdo,$user);$uid=(int)$live['id'];
    if(!vp3_phone_chat_page_v1($live)||vp3_participant_scope_v1()!==null||vp3_participant_chat_actor_v1($pdo,$live,[])!==null)throw new RuntimeException('Open your private account to review phone activity.',403);
    if(!vp3_paired_phone_ready_v1($pdo)||!vp3_phone_chat_schema_ready_v1($pdo)||!table_exists('notifications'))return [];
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$live,$uid):array{
        vp3_phone_account_v1($pdo,$uid,true);
        $threads=vp3_phone_sql_v1($pdo,"SELECT DISTINCT t.agent_id,t.conversation_id FROM vp3_paired_phone_threads_v1 t
            JOIN vp3_phone_devices_v1 d ON d.owner_user_id=t.owner_user_id AND d.id=t.device_id
            WHERE t.owner_user_id=? AND d.device_status='approved' AND d.expires_at>?
            AND (t.agent_id=0 OR EXISTS(SELECT 1 FROM user_agents a WHERE a.id=t.agent_id AND a.owner_user_id=t.owner_user_id AND a.is_active=1))
            ORDER BY t.conversation_id LIMIT 100",[$uid,time()])->fetchAll(PDO::FETCH_ASSOC);
        $feed=vp3_main_feed_v1($pdo,$uid);
        if($feed && !in_array($feed['conversation_id'],array_map('intval',array_column($threads,'conversation_id')),true))$threads[]=$feed;
        // Explicit TEST MODE requests follow their originating Chat, even when
        // the companion's ordinary paired thread is a different conversation.
        try{$tests=$pdo->prepare('SELECT config_json FROM vp3_phone_test_runs_v1 WHERE owner_user_id=? AND created_epoch>? ORDER BY created_epoch DESC LIMIT 100');$tests->execute([$uid,time()-VP3_PHONE_INFO_RETENTION_V1]);
            $seenThreads=[];foreach($threads as $t)$seenThreads[$t['agent_id'].':'.$t['conversation_id']]=true;
            foreach($tests->fetchAll(PDO::FETCH_COLUMN) as $json){$c=json_decode($json,true);$aid=$c['agent_id']??null;$cid=$c['conversation_id']??null;
                if(($c['request']??false)===true&&is_int($aid)&&$aid>=0&&is_int($cid)&&$cid>0&&!isset($seenThreads[$aid.':'.$cid])){$threads[]=['agent_id'=>$aid,'conversation_id'=>$cid];$seenThreads[$aid.':'.$cid]=true;}}
        }catch(PDOException $error){if($error->getCode()!=='42S02'&&!str_contains($error->getMessage(),'no such table: vp3_phone_test_runs_v1'))throw $error;}
        foreach($threads as $thread){
            $aid=(int)$thread['agent_id'];$cid=(int)$thread['conversation_id'];
            $principal=['kind'=>$aid>0?'user_agent':'system','owner_user_id'=>$uid,'agent_id'=>$aid];$input=['conversation_id'=>$cid,'agent_context'=>['user_agent_id'=>$aid]];
            try{vp3_phone_chat_authorize_v1($pdo,$live,$principal,$input,$cid);}
            catch(RuntimeException $error){if($error instanceof PDOException||$error->getCode()!==403)throw $error;continue;}
            $chatUpdates=vp3_paired_phone_pending_v1($pdo,$uid,$aid,$cid)?vp3_paired_phone_owner_updates_v1($pdo,$uid,$aid,$cid):[];
            $requestUpdates=vp3_phone_information_announcements_v1($pdo,$uid,$aid,$cid,true);
            foreach([['updates'=>$chatUpdates,'speech'=>'A connected phone sent a chat message.'],['updates'=>$requestUpdates,'speech'=>'A connected phone responded to an information request.']] as $group)foreach($group['updates'] as $update){
                $mid=(int)$update['message_id'];
                if(vp3_phone_sql_v1($pdo,"SELECT id FROM notifications WHERE user_id=? AND type='connected_phone_activity' AND source_type='phone_chat' AND source_id=?",[$uid,$mid])->fetchColumn())continue;
                $url=url('/chat.php?agent='.($aid?:'system').'&conversation_id='.$cid.'&message_id='.$mid);
                notification_create_locked($uid,'connected_phone_activity','Connected phone activity',$group['speech'],$url,'phone_chat',$mid);
                if(!vp3_phone_sql_v1($pdo,"SELECT id FROM notifications WHERE user_id=? AND type='connected_phone_activity' AND source_type='phone_chat' AND source_id=?",[$uid,$mid])->fetchColumn())throw new RuntimeException('Phone activity could not be saved.',503);
            }
        }
        $rows=vp3_phone_sql_v1($pdo,"SELECT n.id,n.body,n.source_id,m.conversation_id,COALESCE(c.user_agent_id,0) AS agent_id
            FROM notifications n JOIN chat_messages m ON m.id=n.source_id AND m.user_id=n.user_id
            JOIN chat_conversations c ON c.id=m.conversation_id AND c.user_id=n.user_id
            WHERE n.user_id=? AND n.type='connected_phone_activity' AND n.source_type='phone_chat' AND n.is_read=0
            AND (c.user_agent_id IS NULL OR EXISTS(SELECT 1 FROM user_agents a WHERE a.id=c.user_agent_id AND a.owner_user_id=c.user_id AND a.is_active=1))
            ORDER BY n.id DESC LIMIT 20",[$uid])->fetchAll(PDO::FETCH_ASSOC);
        $out=[];foreach(array_reverse($rows) as $row){
            $aid=(int)$row['agent_id'];$cid=(int)$row['conversation_id'];
            try{vp3_phone_chat_authorize_v1($pdo,$live,['kind'=>$aid>0?'user_agent':'system','owner_user_id'=>$uid,'agent_id'=>$aid],['agent_context'=>['user_agent_id'=>$aid]],$cid);}
            catch(RuntimeException $error){if($error instanceof PDOException||$error->getCode()!==403)throw $error;continue;}
            $mid=(int)$row['source_id'];
            $preview=vp3_agent_phone_shell_message_v1($pdo,$uid,$aid,$cid,$mid);
            // A paired-phone marker must never fall back to stale generic text
            // once its exact approved device is no longer readable.
            if(!$preview&&vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_paired_phone_turns_v1 WHERE owner_user_id=? AND user_message_id=?',[$uid,$mid])->fetchColumn())continue;
            if(!$preview&&vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_phone_chat_turns_v1 WHERE owner_user_id=? AND assistant_message_id=? AND map_link='information' AND LENGTH(query_hash)=32",[$uid,$mid])->fetchColumn())continue;
            $out[]=array_replace(['id'=>(int)$row['id'],'message_id'=>$mid,'agent_id'=>$aid,'conversation_id'=>$cid,
                'speech'=>(string)$row['body'],'url'=>url('/notifications.php?open='.(int)$row['id'])],$preview??[]);
        }return $out;
    });
}
