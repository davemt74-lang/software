<?php
declare(strict_types=1);

function vp3_replacement_current_v1(array $r,array $task,array $a,?array $grant): bool
{
    return $grant && $grant['can_check'] && $grant['share_ref']===$r['share_ref']
        && (int)$grant['revision']===(int)$r['share_revision']
        && $a['assignee_ref']===$r['share_ref'] && $a['response']==='accepted'
        && (int)$a['revision']===(int)$r['assignment_revision']
        && $task['revision']===$r['task_revision'] && !in_array($task['status'],['cancelled','completed'],true);
}

function vp3_replacement_chat_v1(PDO $pdo,array $u,int $agent,int $preferred): int
{
    require_once __DIR__.'/private-owner-chat-v1.php';
    $sql='SELECT * FROM chat_conversations WHERE user_id=? AND '.($agent?'user_agent_id=?':'user_agent_id IS NULL');
    $args=[$u['id']];if($agent)$args[]=$agent;$args[]=$preferred;
    $q=$pdo->prepare($sql.' ORDER BY CASE WHEN id=? THEN 0 ELSE 1 END,updated_at DESC,id DESC');$q->execute($args);
    $cid=0;
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        if(empty($row['team_workspace_id'])&&empty($row['artist_workspace_id'])&&empty($row['is_shared'])){$cid=(int)$row['id'];break;}
    }
    $q->closeCursor();
    if(!$cid){
        require_once __DIR__.'/agent-chat-boundary-v380.php';
        $cid=(int)vp3_agent_chat_create_conversation_v380($pdo,$u,vp3_private_owner_agent_v1($pdo,$u,$agent,true),'Shared list requests')['id'];
    }
    vp3_private_owner_chat_scope_v1($pdo,$u,$agent,$cid,currentRead:true,excludeArtistWorkspace:true);
    return $cid;
}

/** The caller owns the account lock and has verified the phone credential and item revision. */
function vp3_replacement_ask_v1(PDO $pdo,array $u,array $g,array $list,array $task,array $a,mixed $text,DateTimeImmutable $now,mixed $photo=null): string
{
    if(!table_exists('agent_task_replacements_v1'))throw new RuntimeException('Run Database Upgrade for replacement requests.',503);
    if($a['assignee_ref']!==$g['share_ref']||$a['response']!=='accepted')throw new RuntimeException('Claim this item first.',403);
    if(in_array($task['status'],['cancelled','completed'],true))throw new RuntimeException('This item is closed.',409);
    if(!is_string($text)||mb_strlen(trim($text))>180)throw new InvalidArgumentException('Enter up to 180 characters.');
    $title=vp3_task_list_text_v1($text,180);
    if($title===''||vp3_task_list_key_v1($title)===vp3_task_list_key_v1($task['title']))throw new InvalidArgumentException('Enter a different replacement item.');
    $last=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_replacements_v1 WHERE list_id=? AND task_id=? ORDER BY message_id DESC LIMIT 1',[$list['id'],$task['id']]);
    if($last&&$last['decision']==='pending'){
        if(vp3_replacement_current_v1($last,$task,$a,$g))throw new RuntimeException('A replacement is awaiting a decision.',409);
        $pdo->prepare("UPDATE agent_task_replacements_v1 SET decision='expired' WHERE message_id=?")->execute([$last['message_id']]);
    }
    $owner=(int)$u['id'];$agent=(int)$g['agent_scope_id'];
    $s=vp3_task_ft_settings_v4($pdo,$owner,$agent,$list['id']);$cid=vp3_replacement_chat_v1($pdo,$u,$agent,(int)$s['conversation_id']);
    $context=['skip_brain_archive'=>true,'task_context'=>['replacement_request'=>true]];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")->execute([$cid,'Tasks & Lists · A shopper is asking about a replacement.',json_encode($context,JSON_THROW_ON_ERROR)]);
    $mid=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO agent_task_replacements_v1(message_id,conversation_id,owner_user_id,agent_scope_id,list_id,task_id,share_ref,share_revision,assignment_revision,task_revision,original_title,suggestion) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$mid,$cid,$owner,$agent,$list['id'],$task['id'],$g['share_ref'],$g['revision'],$a['revision'],$task['revision'],$task['title'],$title]);
    if($photo!==null){
        if(!table_exists('agent_task_replacement_photos_v1'))throw new RuntimeException('Run Database Upgrade to attach photos.',503);
        if(!is_string($photo)||strlen($photo)>262144)throw new RuntimeException('Photo too large.',413);
        require_once __DIR__.'/phone-information-exchange-v1.php';
        require_once __DIR__.'/phone-information-files-v1.php';
        $file=vp3_phone_file_parse_v1($photo,true);
        if($file['mime']!=='image/jpeg')throw new RuntimeException('Choose a JPEG replacement preview.',422);
        $pdo->prepare('INSERT INTO agent_task_replacement_photos_v1(message_id,jpeg) VALUES(?,?)')->execute([$mid,$file['bytes']]);
    }
    $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now->format('Y-m-d H:i:s'),$cid,$owner]);
    return 'Replacement request sent to Agent Chat.';
}

function vp3_replacement_page_v1(PDO $pdo,int $list,array $ids): array
{
    if(!$ids||!table_exists('agent_task_replacements_v1'))return [];
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $hasPhoto=table_exists('agent_task_replacement_photos_v1')?'EXISTS(SELECT 1 FROM agent_task_replacement_photos_v1 f WHERE f.message_id=r.message_id)':'0';
    $q=$pdo->prepare("SELECT r.*,$hasPhoto AS has_photo FROM agent_task_replacements_v1 r JOIN (SELECT MAX(message_id) AS mid FROM agent_task_replacements_v1 WHERE list_id=? AND task_id IN ($marks) GROUP BY task_id) latest ON latest.mid=r.message_id");
    $q->execute([$list,...$ids]);return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'task_id');
}

/** A one-time approval belongs to this occurrence and its original live claimant. */
function vp3_replacement_pickup_message_v1(?array $proposal,array $g,array $a,array $task): ?int
{
    if (!$proposal || !in_array($proposal['decision'],['use','remember'],true)
        || !$g['can_check'] || $proposal['share_ref']!==$g['share_ref']
        || (int)$proposal['share_revision']!==(int)$g['revision']
        || $a['assignee_ref']!==$g['share_ref'] || $a['response']!=='accepted'
        || (int)$a['revision']!==(int)$proposal['assignment_revision']
        || in_array($task['status'],['completed','cancelled'],true) || $task['title']!==$proposal['suggestion']) return null;
    return (int)$proposal['message_id'];
}

function vp3_replacement_pref_v1(PDO $pdo,int $list,string $original): ?array
{
    if(!table_exists('agent_task_replacement_prefs_v1'))return null;
    return vp3_task_row_v3($pdo,'SELECT original_title,replacement,version FROM agent_task_replacement_prefs_v1 WHERE list_id=? AND item_key=?',[$list,vp3_task_list_key_v1($original)]);
}

/** Only the original name and the chosen substitute carry forward to later shopping trips. */
function vp3_replacement_pref_write_v1(PDO $pdo,int $list,string $original,string $name): void
{
    $key=vp3_task_list_key_v1($original);
    $pdo->prepare('DELETE FROM agent_task_replacement_prefs_v1 WHERE list_id=? AND item_key=?')->execute([$list,$key]);
    if($name!=='')$pdo->prepare('INSERT INTO agent_task_replacement_prefs_v1(list_id,item_key,original_title,replacement,version) VALUES(?,?,?,?,?)')
        ->execute([$list,$key,$original,$name,bin2hex(random_bytes(16))]);
}

function vp3_replacement_pref_edit_v1(PDO $pdo,array $u,array $p,array $input): array
{
    require_once __DIR__.'/phone-tracking-v1.php';
    return vp3_phone_transaction_v1($pdo,function()use($pdo,$u,$p,$input){
        vp3_phone_account_v1($pdo,(int)$u['id'],true);
        $list=vp3_task_controls_record_v1($pdo,$u,$p,'list',vp3_task_controls_id_v1($input['list_id']??null));
        if($list['archived_at']!==null)throw new RuntimeException('Restore this list first.',409);
        $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,vp3_task_controls_id_v1($input['id']??null));
        $original=$task['title'];
        $pref=vp3_replacement_pref_v1($pdo,$list['id'],$original);
        if(!$pref){
            // Approval renames this occurrence. Its card still identifies the original grocery.
            $request=vp3_replacement_page_v1($pdo,$list['id'],[$task['id']])[$task['id']]??null;
            if($request&&$request['decision']==='remember'&&$request['suggestion']===$original){
                $original=$request['original_title'];
                $pref=vp3_replacement_pref_v1($pdo,$list['id'],$original);
            }
        }
        if($input['action']==='replacement_pref_save'){
            $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
            $key='replacement-pref:'.hash('sha256',vp3_task_ft_request_key_v4($input['request_id']??null));
            $signature=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
            $prior=vp3_task_row_v3($pdo,'SELECT payload_hash FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[$owner,$agent,$key]);
            if($prior){
                if(!hash_equals($prior['payload_hash'],$signature))throw new RuntimeException('Replacement edit changed. Reopen the item.',409);
                return ['ok'=>true,'record'=>$task,'message'=>'This replacement change was already saved.','replayed'=>true];
            }
            if(!$pref||$pref['version']!==($input['expected_revision']??null))
                throw new RuntimeException('The item or replacement changed. Reopen its replacement settings.',409);
            $name=vp3_task_list_text_v1($input['title']??null,180);
            if(vp3_task_list_key_v1($name)===vp3_task_list_key_v1($original))throw new InvalidArgumentException('Choose a different replacement.');
            vp3_replacement_pref_write_v1($pdo,$list['id'],$original,$name);
            vp3_task_ft_receipt_v4($pdo,$owner,$agent,$key,$signature,reminder_now_v1());
            return ['ok'=>true,'record'=>$task,'message'=>$name===''?'Replacement forgotten.':'Replacement updated.'];
        }
        return ['ok'=>true,'preference'=>$pref,'record'=>$task];
    });
}

function vp3_replacement_list_options_v1(PDO $pdo,int $list,array $ids): array
{
    if(!$ids||!table_exists('agent_task_replacement_prefs_v1')||!table_exists('agent_task_replacement_pickups_v1'))return [];
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $q=$pdo->prepare("SELECT i.task_id,p.replacement,p.version,r.replacement AS picked_up,r.assignment_revision
        FROM agent_task_list_items_v1 i LEFT JOIN agent_task_replacement_prefs_v1 p ON p.list_id=i.list_id AND p.item_key=i.item_key
        LEFT JOIN agent_task_replacement_pickups_v1 r ON r.list_id=i.list_id AND r.task_id=i.task_id
        WHERE i.list_id=? AND i.task_id IN ($marks)");
    $q->execute([$list,...$ids]);
    return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'task_id');
}

function vp3_replacement_photo_v1(PDO $pdo,int $mid): ?string
{
    if(!table_exists('agent_task_replacement_photos_v1'))return null;
    $q=$pdo->prepare('SELECT jpeg FROM agent_task_replacement_photos_v1 WHERE message_id=?');
    $q->execute([$mid]);$jpeg=$q->fetchColumn();
    return $jpeg===false?null:'data:image/jpeg;base64,'.base64_encode($jpeg);
}

function vp3_replacement_actionable_v1(PDO $pdo,array $row,array $task,DateTimeImmutable $now): bool
{
    $grant=vp3_task_ft_bound_v4($pdo,$row['share_ref'],(int)$row['owner_user_id'],
        (int)$row['agent_scope_id'],(int)$row['list_id'],$now->getTimestamp());
    $assignment=vp3_task_ft_assignment_v4($pdo,$row,$task['id']);
    return vp3_replacement_current_v1($row,$task,$assignment,$grant[0]??null);
}

/** Only return links to decisions the owner could still make in the original private Chat. */
function vp3_replacement_pending_v1(PDO $pdo,array $u,array $p,int $cid,DateTimeImmutable $now): array
{
    require_once __DIR__.'/private-owner-chat-v1.php';
    $agent=vp3_task_list_agent_v1($p);
    $private=[];
    if($cid){
        vp3_private_owner_chat_scope_v1($pdo,$u,$agent,$cid,excludeArtistWorkspace:true);
        $private[$cid]=true;
    }else{
        vp3_private_owner_agent_v1($pdo,$u,$agent);
    }
    $result=['ok'=>true,'count'=>0,'first'=>null];
    if(!table_exists('agent_task_replacements_v1'))return $result;
    $query=$pdo->prepare("SELECT r.* FROM agent_task_replacements_v1 r
        JOIN chat_messages m ON m.id=r.message_id AND m.conversation_id=r.conversation_id AND m.role='assistant'
        JOIN agent_task_list_assignments_v4 a ON a.owner_user_id=r.owner_user_id AND a.agent_scope_id=r.agent_scope_id
            AND a.list_id=r.list_id AND a.task_id=r.task_id AND a.revision=r.assignment_revision
            AND a.assignee_ref=r.share_ref AND a.response='accepted'
        WHERE r.owner_user_id=? AND r.agent_scope_id=? AND r.decision='pending' ORDER BY r.message_id");
    $query->execute([(int)$u['id'],$agent]);
    $lists=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
        $source=(int)$row['conversation_id'];
        $listId=(int)$row['list_id'];
        try{
            if(!isset($private[$source])){
                $private[$source]=false;
                vp3_private_owner_chat_scope_v1($pdo,$u,$agent,$source,excludeArtistWorkspace:true);
                $private[$source]=true;
            }
            if(!$private[$source])continue;
            $list=$lists[$listId]??=vp3_task_controls_record_v1($pdo,$u,$p,'list',$listId);
            if($list['archived_at']!==null)continue;
            $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$row['task_id']);
            if(!vp3_replacement_actionable_v1($pdo,$row,$task,$now))continue;
        }catch(RuntimeException $e){
            if(!in_array($e->getCode(),[403,404],true))throw $e;
            continue;
        }
        $result['count']++;
        $result['first']??=['conversation_id'=>$source,'message_id'=>(int)$row['message_id']];
    }
    return $result;
}

function vp3_replacement_owner_v1(PDO $pdo,array $u,array $p,int $cid,array $input,DateTimeImmutable $now): array
{
    require_once __DIR__.'/private-owner-chat-v1.php';
    require_once __DIR__.'/phone-tracking-v1.php';
    $mid=vp3_task_controls_id_v1($input['message_id']??null);
    return vp3_phone_transaction_v1($pdo,function()use($pdo,$u,$p,$cid,$input,$mid,$now):array{
        $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
        vp3_phone_account_v1($pdo,$owner,true);
        vp3_private_owner_chat_scope_v1($pdo,$u,$agent,$cid,currentRead:true,excludeArtistWorkspace:true);
        $r=vp3_task_row_v3($pdo,"SELECT r.* FROM agent_task_replacements_v1 r JOIN chat_messages m ON m.id=r.message_id AND m.conversation_id=r.conversation_id AND m.role='assistant' WHERE r.message_id=? AND r.conversation_id=? AND r.owner_user_id=? AND r.agent_scope_id=?",[$mid,$cid,$owner,$agent]);
        if(!$r)throw new RuntimeException('Replacement request unavailable.',404);
        $list=vp3_task_controls_record_v1($pdo,$u,$p,'list',(int)$r['list_id']);
        if($list['archived_at']!==null)throw new RuntimeException('The list is archived.',409);
        $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$r['task_id']);
        $state=$r['decision'];
        if($state==='pending'&&!vp3_replacement_actionable_v1($pdo,$r,$task,$now))$state='expired';
        if($input['action']==='replacement_decide'){
            $choice=$input['choice']??null;
            if(!in_array($choice,['use','remember','look','skip'],true))throw new InvalidArgumentException('Choose a replacement decision.');
            if($state!=='pending'&&$state!==$choice)throw new RuntimeException('The request changed. Refresh the decision.',409);
            if($state==='pending'){
                if(in_array($choice,['use','remember'],true)){
                    if($choice==='remember'){
                        if(!table_exists('agent_task_replacement_prefs_v1'))throw new RuntimeException('Run Database Upgrade to remember replacements.',503);
                        vp3_replacement_pref_write_v1($pdo,$list['id'],$r['original_title'],$r['suggestion']);
                    }
                    if(vp3_task_row_v3($pdo,'SELECT 1 FROM agent_task_list_items_v1 a JOIN agent_task_list_items_v1 b ON a.list_id=b.list_id WHERE a.task_id=? AND b.item_key=? AND b.task_id<>a.task_id',[$task['id'],vp3_task_list_key_v1($r['suggestion'])]))
                        throw new RuntimeException('The replacement is already on a list containing this item.',409);
                    $change=['action'=>'save','title'=>$r['suggestion'],'notes'=>$task['notes']===$task['title']?'':$task['notes'],'due_at'=>$task['due_at'],'priority_rating'=>$task['priority_rating']];
                }elseif($choice==='skip')$change=['action'=>'status','status'=>'cancelled'];
                if(isset($change))vp3_task_controls_execute_v1($pdo,$u,$p,$cid,$change+['kind'=>'task','id'=>$task['id'],'revision'=>$task['revision'],'request_id'=>'replacement:'.$mid.':'.$choice],$now);
                if($choice==='skip'){
                    vp3_task_ft_set_assignment_v4($pdo,$r,$task['id'],null,'unassigned');
                    $pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE list_id=? AND task_id=? AND state<>'cancelled'")->execute([$list['id'],$task['id']]);
                }
                $pdo->prepare('UPDATE agent_task_replacements_v1 SET decision=? WHERE message_id=?')->execute([$choice,$mid]);$state=$choice;
                if(in_array($choice,['use','remember'],true))vp3_shopping_approval_v1($pdo,$u,$p,$r,$choice);
            }
        }
        return ['ok'=>true,'decision'=>$state,'can_remember'=>table_exists('agent_task_replacement_prefs_v1'),'original'=>$r['original_title'],'suggestion'=>$r['suggestion'],'list'=>$list['title'],'photo'=>vp3_replacement_photo_v1($pdo,$mid)];
    });
}
