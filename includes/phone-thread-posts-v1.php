<?php
declare(strict_types=1);

/** Timeline entries that aren't an incoming chat turn or its one original response.
 * Chat stores an opaque marker. Only the owner and the exact paired phone can expand it.
 */
function vp3_phone_thread_schema_v1(PDO $pdo,string $options): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_chat_posts_v1 (
        message_id BIGINT UNSIGNED PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL,
        device_id CHAR(32) NOT NULL, credential_hash CHAR(64) NOT NULL,
        agent_id INT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
        kind VARCHAR(16) NOT NULL, request_id CHAR(36) NOT NULL, parent_message_id BIGINT UNSIGNED NULL,
        list_id BIGINT UNSIGNED NULL, task_id BIGINT UNSIGNED NULL, share_ref CHAR(32) NULL,
        body TEXT NOT NULL, announced SMALLINT NOT NULL DEFAULT 0,
        UNIQUE (device_id,request_id),
        FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
        FOREIGN KEY (owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    schema_metadata_ensure_index($pdo,'vp3_phone_chat_posts_v1','idx_phone_posts_pending_v1',
        ['owner_user_id','agent_id','conversation_id','announced','message_id']);
    schema_metadata_ensure_index($pdo,'vp3_phone_chat_posts_v1','idx_phone_posts_device_v1',
        ['device_id','kind','message_id']);
}

function vp3_phone_posts_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_chat_posts_v1');
}

/** Called only for a newly inserted list member, in the same transaction as its author record. */
function vp3_phone_list_added_v1(PDO $pdo,array $phone,array $grant,array $list,int $task,string $title): void
{
    if(!vp3_phone_posts_ready_v1($pdo))return;
    require_once __DIR__.'/main-feed-v1.php';
    $owner=(int)$phone['owner_user_id'];
    $feed=vp3_main_feed_v1($pdo,$owner);
    // Never create a sidebar conversation or copy list details to a different Agent.
    if(!$feed||$feed['agent_id']!==(int)$grant['agent_scope_id'])return;
    $id=vp3_paired_phone_marker_v1($pdo,$owner,$feed['conversation_id'],'user');
    $request=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex(random_bytes(16)),4));
    $body='added “'.$title.'” to “'.$list['title'].'”.';
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_chat_posts_v1
        (message_id,owner_user_id,device_id,credential_hash,agent_id,conversation_id,kind,request_id,list_id,task_id,share_ref,body)
        VALUES(?,?,?,?,?,?,'list_add',?,?,?,?,?)",[$id,$owner,$phone['id'],$phone['token_hash'],$feed['agent_id'],
        $feed['conversation_id'],$request,$list['id'],$task,$grant['share_ref'],$body]);
}

/** A list post and replies to it expire with the share, membership or phone credential.
 * Check again for history, submission and notification delivery, including queued notifications.
 */
function vp3_phone_post_available_v1(PDO $pdo,array $row): bool
{
    if($row['list_id']===null)return $row['kind']==='outbound';
    return (bool)vp3_phone_sql_v1($pdo,"SELECT 1 FROM agent_task_phone_shares_v3 s
        JOIN agent_task_lists_v1 l ON l.id=s.list_id AND l.owner_user_id=s.owner_user_id AND l.agent_scope_id=s.agent_scope_id
        JOIN agent_task_phone_item_authors_v1 a ON a.list_id=s.list_id AND a.device_id=s.device_id AND a.credential_hash=s.credential_hash
        JOIN agent_task_list_items_v1 i ON i.list_id=a.list_id AND i.task_id=a.task_id
        WHERE s.owner_user_id=? AND s.agent_scope_id=? AND s.device_id=? AND s.credential_hash=? AND s.share_ref=?
        AND s.enabled=1 AND s.list_id=? AND a.task_id=? AND NOT EXISTS (
            SELECT 1 FROM agent_task_controls_v1 c WHERE c.owner_user_id=s.owner_user_id AND c.agent_scope_id=s.agent_scope_id
            AND c.archived_at IS NOT NULL AND ((c.kind='list' AND c.record_id=s.list_id) OR (c.kind='task' AND c.record_id=a.task_id)))",
        [$row['owner_user_id'],$row['agent_id'],$row['device_id'],$row['credential_hash'],$row['share_ref'],$row['list_id'],$row['task_id']])->fetchColumn();
}

/** Shared by the holder transcript, push resolver and follow-up endpoint.
 * $filter is fixed SQL internal to these callers. No phone metadata is returned to the client.
 */
function vp3_phone_posts_v1(PDO $pdo,string $filter,array $args,string $suffix=''): array
{
    if(!vp3_phone_posts_ready_v1($pdo))return [];
    $rows=vp3_phone_sql_v1($pdo,"SELECT p.*,d.device_name,d.device_status,d.expires_at,u.display_name AS owner_name
        FROM vp3_phone_chat_posts_v1 p
        JOIN vp3_phone_devices_v1 d ON d.id=p.device_id AND d.owner_user_id=p.owner_user_id AND d.token_hash=p.credential_hash
        JOIN users u ON u.id=p.owner_user_id
        JOIN chat_conversations c ON c.id=p.conversation_id AND c.user_id=p.owner_user_id AND COALESCE(c.user_agent_id,0)=p.agent_id
        JOIN chat_messages m ON m.id=p.message_id AND m.user_id=p.owner_user_id AND m.conversation_id=p.conversation_id
        WHERE m.role='user' AND m.context_json=? AND ($filter) $suffix",['{"source":"paired_phone_agent"}',...$args])->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows,static fn(array $r):bool=>vp3_phone_post_available_v1($pdo,$r)));
}

function vp3_phone_outbound_v1(PDO $pdo,array $device,int $id): ?array
{
    return vp3_phone_posts_v1($pdo,"p.kind='outbound' AND p.owner_user_id=? AND p.device_id=? AND p.message_id=?",
        [(int)$device['owner_user_id'],$device['id'],$id])[0]??null;
}

function vp3_phone_merge_turns_v1(PDO $pdo,array $rows,string $device,int $owner,?array $recovery,?string $focus): array
{
    if($owner<1||!vp3_phone_posts_ready_v1($pdo))return $rows;
    $where="p.owner_user_id=? AND p.device_id=? AND p.kind='outbound' AND d.device_status='approved' AND d.expires_at>?";
    $args=[$owner,$device,time()];
    if($recovery!==null){
        $where.=' AND p.agent_id=? AND p.conversation_id=?';
        array_push($args,$recovery['agent_id'],$recovery['conversation_id']);
    }
    $posts=vp3_phone_posts_v1($pdo,$where,$args,'ORDER BY p.message_id DESC LIMIT 30');
    if($focus!==null&&!in_array($focus,array_column($posts,'request_id'),true)){
        $posts=array_merge($posts,vp3_phone_posts_v1($pdo,$where.' AND p.request_id=?',[...$args,$focus]));
    }
    $scopes=[];
    foreach($posts as $post){
        $cid=(int)$post['conversation_id'];
        $scopes[$cid]??=vp3_phone_camera_scope_v1($pdo,$owner,(int)$post['agent_id'],$cid);
        if(!$scopes[$cid])continue;
        $rows[]=['request_id'=>$post['request_id'],'message'=>'','state'=>'replied','reply'=>$post['body'],
            'reply_author'=>'owner','owner_only'=>true,'sort_id'=>(int)$post['message_id']];
    }
    usort($rows,static fn(array $a,array $b):int=>$b['sort_id']<=>$a['sort_id']);
    return array_values(array_filter($rows,static fn(array $r,int $i):bool=>$i<30||$r['request_id']===$focus,ARRAY_FILTER_USE_BOTH));
}

function vp3_phone_followup_context_v1(array $row,int $mid): array
{
    $name=vp3_phone_chat_label_v1(['name'=>$row['device_name']]);
    $list=($row['kind']??'')==='list_add';
    $ctx=['source'=>'paired_phone_agent',($list?'phone_sender':'phone_recipient')=>$name];
    if(!$list)$ctx['phone_owner_reply']=true;
    if($row['device_status']==='approved'&&(int)$row['expires_at']>time()){
        $action=['type'=>'phone_owner_reply','label'=>'Reply','followup'=>true,'device_id'=>$row['device_id'],
            'device_name'=>$name,'request_id'=>$row['request_id'],'message_id'=>$mid,
            'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['conversation_id']];
        if($list)$action['list_id']=(int)$row['list_id'];
        $ctx['actions']=[$action];
    }
    return $ctx;
}

function vp3_phone_post_text_v1(array $row): string
{
    if($row['kind']==='list_add')return "ITEM ADDED TO LIST\n".vp3_phone_chat_label_v1(['name'=>$row['device_name']]).' '.$row['body'];
    return vp3_paired_phone_reply_text_v1($row+['owner_reply'=>$row['body']],true);
}

/** Owner-only send. The server resolves the recipient and list from a real prior marker.
 * Replays of an unconfirmed request cannot send twice or change the recipient or text.
 */
function vp3_phone_followup_v1(PDO $pdo,array $user,array $principal,array $input): array
{
    if(array_diff(array_keys($input),['agent_id','conversation_id','device_id','parent_message_id','request_id','message'])
        ||!is_int($input['parent_message_id']??null)||$input['parent_message_id']<1
        ||!is_int($input['agent_id']??null)||$input['agent_id']<0
        ||!is_int($input['conversation_id']??null)||$input['conversation_id']<1)throw new RuntimeException('Invalid phone reply.',422);
    $uid=(int)$user['id'];$aid=$input['agent_id'];$cid=$input['conversation_id'];$parent=$input['parent_message_id'];
    if($uid<1||($principal['agent_id']??null)!==$aid)throw new RuntimeException('Phone Chat unavailable.',403);
    $device=vp3_phone_camera_id_v1($input['device_id']??null);
    $rid=vp3_paired_phone_request_id_v1($input['request_id']??null);
    $message=vp3_paired_phone_message_v1($input['message']??null);
    if(!vp3_phone_posts_ready_v1($pdo))throw new RuntimeException('Upgrade required.',503);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$user,$principal,$input,$uid,$aid,$cid,$parent,$device,$rid,$message):array{
        vp3_phone_account_v1($pdo,$uid,true);
        vp3_phone_chat_authorize_v1($pdo,$user,$principal,$input,$cid);
        $phone=vp3_phone_row_v1($pdo,$uid,$device);
        if($phone['device_status']!=='approved'||(int)$phone['expires_at']<=time())throw new RuntimeException('Phone unavailable.',403);
        $scope=[$uid,$aid,$cid,$device,$parent];
        $post=vp3_phone_posts_v1($pdo,'p.owner_user_id=? AND p.agent_id=? AND p.conversation_id=? AND p.device_id=? AND p.message_id=?',$scope)[0]??null;
        if(!$post&&!vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_paired_phone_owner_replies_v1 o
            JOIN vp3_paired_phone_turns_v1 t ON t.user_message_id=o.phone_message_id
            JOIN vp3_paired_phone_threads_v1 b ON b.owner_user_id=t.owner_user_id AND b.device_id=t.device_id '.vp3_paired_phone_origin_sql_v1($pdo).'
            JOIN chat_messages m ON m.id=o.owner_message_id AND m.user_id=t.owner_user_id AND m.conversation_id=t.conversation_id
            WHERE t.owner_user_id=? AND t.agent_id=? AND t.conversation_id=? AND t.device_id=? AND o.owner_message_id=?',$scope)->fetchColumn())
            throw new RuntimeException('Phone message unavailable.',404);
        $route=vp3_paired_phone_route_v1($pdo,$phone,true);
        if($route['recovery']!==null&&$route['recovery']!==['agent_id'=>$aid,'conversation_id'=>$cid])throw new RuntimeException('Phone unavailable.',403);
        $old=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_chat_posts_v1 WHERE device_id=? AND request_id=?',[$device,$rid])->fetch(PDO::FETCH_ASSOC);
        if($old){
            if((int)$old['parent_message_id']!==$parent||$old['body']!==$message||!hash_equals($old['credential_hash'],$phone['token_hash']))
                throw new RuntimeException('Phone reply changed.',409);
            return ['reply_message_id'=>(int)$old['message_id']];
        }
        if(vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_paired_phone_turns_v1 WHERE device_id=? AND request_id=?',[$device,$rid])->fetchColumn())
            throw new RuntimeException('Phone message changed.',409);
        $mid=vp3_paired_phone_marker_v1($pdo,$uid,$cid,'user');
        vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_chat_posts_v1
            (message_id,owner_user_id,device_id,credential_hash,agent_id,conversation_id,kind,request_id,parent_message_id,list_id,task_id,share_ref,body)
            VALUES(?,?,?,?,?,?,'outbound',?,?,?,?,?,?)",[$mid,$uid,$device,$phone['token_hash'],$aid,$cid,$rid,$parent,
            $post['list_id']??null,$post['task_id']??null,$post['share_ref']??null,$message]);
        $now=time();
        vp3_phone_push_event_enqueue_v1($pdo,$phone,['type'=>'private_chat','id'=>(string)$mid,'revision'=>1,'expires_epoch'=>$now+86400],$now);
        return ['reply_message_id'=>$mid];
    });
}
