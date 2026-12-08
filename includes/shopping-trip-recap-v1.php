<?php
declare(strict_types=1);

/** One stop follows one checkout on a credential-bound list share. Callers serialize on the owner account. */
function vp3_shopping_recap_schema_v1(PDO $pdo,string $tail):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_shopping_recaps_v1(
        message_id BIGINT UNSIGNED PRIMARY KEY,conversation_id BIGINT UNSIGNED NOT NULL,
        owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,list_id BIGINT UNSIGNED NOT NULL,
        share_ref CHAR(32) NOT NULL,after_stop CHAR(32) NOT NULL,stop_ref CHAR(32) NOT NULL UNIQUE,
        shopper VARCHAR(80) NOT NULL,list_name VARCHAR(180) NOT NULL,snapshot_json LONGTEXT NOT NULL,
        UNIQUE(share_ref,after_stop),FOREIGN KEY(message_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
        FOREIGN KEY(list_id) REFERENCES agent_task_lists_v1(id) ON DELETE CASCADE)$tail");
}

function vp3_shopping_last_stop_v1(PDO $pdo,string $ref):?array
{
    return vp3_task_row_v3($pdo,'SELECT message_id,stop_ref FROM agent_shopping_recaps_v1 WHERE share_ref=? ORDER BY message_id DESC LIMIT 1',[$ref]);
}

function vp3_shopping_checkout_v1(PDO $pdo,array $g,array $u,array $p,array $list):array
{
    $review=vp3_task_phone_public_list_v3($pdo,$g,$u,$p,$list);
    while($review['next_cursor']!==null){
        $page=vp3_task_phone_public_list_v3($pdo,$g,$u,$p,$list,$review['next_cursor']);
        array_push($review['items'],...$page['items']);$review['next_cursor']=$page['next_cursor'];
    }
    if($g['can_check']&&table_exists('agent_shopping_recaps_v1'))
        $review['after_stop']=vp3_shopping_last_stop_v1($pdo,$g['share_ref'])['stop_ref']??'';
    return $review;
}

function vp3_shopping_finish_v1(PDO $pdo,array $d,array $g,array $u,array $p,array $list,array $input,DateTimeImmutable $now):array
{
    if(!$g['can_check'])throw new RuntimeException('Check-off permission is required.',403);
    if(($input['share_revision']??null)!==(int)$g['revision'])throw new RuntimeException('List permissions changed.',409);
    if(!table_exists('agent_shopping_recaps_v1'))throw new RuntimeException('Run Database Upgrade for shopping recaps.',503);
    $after=$input['after_stop']??null;
    if($after!=='')vp3_task_ref_v3($after);
    $reply=['message'=>'Stop finished on this phone. Recap sent to private Agent Chat.'];
    if(vp3_task_row_v3($pdo,'SELECT message_id FROM agent_shopping_recaps_v1 WHERE share_ref=? AND after_stop=?',[$g['share_ref'],$after]))return $reply;
    $review=vp3_shopping_checkout_v1($pdo,$g,$u,$p,$list);
    if($after!==$review['after_stop'])throw new RuntimeException('Reopen checkout for this stop.',409);
    $prior=$after===''?null:vp3_task_row_v3($pdo,'SELECT snapshot_json FROM agent_shopping_recaps_v1 WHERE share_ref=? AND stop_ref=?',[$g['share_ref'],$after]);
    $previousClosed=$prior?json_decode($prior['snapshot_json'],true,512,JSON_THROW_ON_ERROR)['closed']:[];
    $rows=[];$closed=[];
    foreach($review['items'] as $item){
        $id=$item['id'];$ft=$item['followthrough']??[];$kind=match($item['status']){'completed'=>'picked','cancelled'=>'skipped',default=>'needed'};
        $version=$item['revision'].':'.($ft['assignment_revision']??0);
        if($kind!=='needed'){
            $closed[$id]=$version;
            if(($previousClosed[$id]??null)===$version)continue;
        }
        $sub=$ft['picked_up']??'';$original=$sub!==''?($ft['replacement']['original']??$item['title']):$item['title'];
        $other=in_array($ft['assignment']??'', ['another_phone','unavailable'],true);
        $rows[$id]=['id'=>$id,'title'=>$original,'picked'=>$sub,'state'=>$kind==='needed'&&$other?'other':$kind,
            'shopper'=>$other?($ft['claimed_by']??'Another shopper'):'','decision'=>'',
            'task_revision'=>$item['revision'],'assignment_revision'=>$ft['assignment_revision']??0];
    }
    $settings=vp3_task_ft_settings_v4($pdo,(int)$u['id'],(int)$g['agent_scope_id'],$list['id']);
    $cid=vp3_replacement_chat_v1($pdo,$u,(int)$g['agent_scope_id'],(int)$settings['conversation_id']);
    $context=json_encode(['skip_brain_archive'=>true,'task_context'=>['shopping_trip_recap'=>true]],JSON_THROW_ON_ERROR);
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
        ->execute([$cid,'Tasks & Lists · Shopping trip recap',$context]);
    $mid=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO agent_shopping_recaps_v1(message_id,conversation_id,owner_user_id,agent_scope_id,list_id,share_ref,after_stop,stop_ref,shopper,list_name,snapshot_json) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$mid,$cid,$u['id'],$g['agent_scope_id'],$list['id'],$g['share_ref'],$after,bin2hex(random_bytes(16)),$d['device_name'],$list['title'],json_encode(['rows'=>$rows,'closed'=>$closed],JSON_THROW_ON_ERROR)]);
    $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now->format('Y-m-d H:i:s'),$cid,$u['id']]);
    return $reply;
}

function vp3_shopping_store_snapshot_v1(PDO $pdo,int $mid,array $snapshot):void
{
    $pdo->prepare('UPDATE agent_shopping_recaps_v1 SET snapshot_json=? WHERE message_id=?')->execute([json_encode($snapshot,JSON_THROW_ON_ERROR),$mid]);
}

/** Apply an acknowledged pickup to its checkout occurrence, even if another stop has started. */
function vp3_shopping_late_pickup_v1(PDO $pdo,array $g,array $task,array $input,?string $sub):void
{
    if(!array_key_exists('after_stop',$input)||!table_exists('agent_shopping_recaps_v1'))return;
    if($input['after_stop']!=='')vp3_task_ref_v3($input['after_stop']);
    $r=vp3_task_row_v3($pdo,'SELECT message_id,snapshot_json FROM agent_shopping_recaps_v1 WHERE share_ref=? AND after_stop=?',[$g['share_ref'],$input['after_stop']]);
    if(!$r)return;
    $s=json_decode($r['snapshot_json'],true,512,JSON_THROW_ON_ERROR);$id=$task['id'];$row=$s['rows'][$id]??null;
    if(!$row||$row['state']!=='needed'||$row['task_revision']!==$input['task_revision']||$row['assignment_revision']!==$input['assignment_revision'])return;
    if($sub!==null){
        $proposal=vp3_replacement_page_v1($pdo,(int)$g['list_id'],[$id])[$id]??null;
        if(($input['choice']??'')==='pickup_decision'&&$proposal)$s['rows'][$id]['title']=$proposal['original_title'];
    }
    $assignment=vp3_task_ft_assignment_v4($pdo,$g,$id);
    $s['rows'][$id]['picked']=$sub??'';$s['rows'][$id]['state']='picked';$s['rows'][$id]['decision']='';
    $s['closed'][$id]=$task['revision'].':'.$assignment['revision'];
    vp3_shopping_store_snapshot_v1($pdo,(int)$r['message_id'],$s);
    // A newer checkout may also have seen this item pending. Credit the original stop once.
    $later=$pdo->prepare('SELECT message_id,snapshot_json FROM agent_shopping_recaps_v1 WHERE share_ref=? AND message_id>? ORDER BY message_id');
    $later->execute([$g['share_ref'],$r['message_id']]);
    foreach($later->fetchAll(PDO::FETCH_ASSOC) as $stop){
        $copy=json_decode($stop['snapshot_json'],true,512,JSON_THROW_ON_ERROR);$pending=$copy['rows'][$id]??null;
        if(!$pending||$pending['task_revision']!==$input['task_revision']||$pending['assignment_revision']!==$input['assignment_revision'])continue;
        $copy['rows'][$id]['state']='earlier';$copy['rows'][$id]['decision']='';$copy['closed'][$id]=$s['closed'][$id];
        vp3_shopping_store_snapshot_v1($pdo,(int)$stop['message_id'],$copy);
    }
}

/** Reuse the saved recap titles, including historical substitutions, under the owner's existing lock. */
function vp3_shopping_again_v1(PDO $pdo,array $u,array $p,int $cid,array $recap,array $input,DateTimeImmutable $now):array
{
    $snapshot=json_decode($recap['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
    $options=[];
    foreach($snapshot['rows'] as $row){
        $options[$row['id']]=['id'=>$row['id'],'original'=>$row['title'],'substitute'=>$row['picked']];
    }
    $revision=hash('sha256',json_encode($options,JSON_THROW_ON_ERROR));
    if($input['action']==='shopping_again_preview'){
        $base=mb_substr($recap['list_name'],0,92).' – next trip';
        $name=$base;
        for($n=2;vp3_task_list_find_v1($pdo,$u,$p,$name);$n++)$name=$base.' '.$n;
        return ['ok'=>true,'name'=>$name,'revision'=>$revision,'items'=>array_values($options)];
    }
    $name=vp3_task_list_text_v1($input['name']??'',120);
    $items=$input['items']??null;
    if($name===''||!is_array($items)||!array_is_list($items)||!$items)throw new InvalidArgumentException('Name the list and select at least one item.');
    $request='shop-again:'.hash('sha256',vp3_task_ft_request_key_v4($input['request_id']??null));
    $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    $fingerprint=hash('sha256',json_encode([$cid,(int)$recap['message_id'],$name,$input['revision']??null,$items],JSON_THROW_ON_ERROR));
    $prior=vp3_task_row_v3($pdo,'SELECT payload_hash,result_json FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[$owner,$agent,$request]);
    if($prior){
        if(!hash_equals($prior['payload_hash'],$fingerprint))throw new RuntimeException('This request has already created a different list.',409);
        $saved=json_decode($prior['result_json'],true,512,JSON_THROW_ON_ERROR);
        vp3_task_controls_record_v1($pdo,$u,$p,'list',$saved['list_id']);
        return $saved;
    }
    if(($input['revision']??null)!==$revision)throw new RuntimeException('The recap changed. Reopen Shop again to review the updated items.',409);
    if(vp3_task_list_find_v1($pdo,$u,$p,$name))throw new RuntimeException('A list with that name already exists. Choose a new name.',409);
    $titles=[];$keys=[];
    foreach($items as $item){
        if(!is_array($item)||!array_is_list($item)||count($item)!==2)throw new InvalidArgumentException('Invalid item selection.');
        [$id,$choice]=$item;
        if(!is_int($id)||!isset($options[$id])||isset($titles[$id])||!in_array($choice,['original','substitute'],true))throw new InvalidArgumentException('Choose an item and a title from this recap.');
        $title=$options[$id][$choice];
        if($title==='')throw new InvalidArgumentException('This item has no recorded substitute.');
        $key=vp3_task_list_key_v1($title);
        if(isset($keys[$key]))throw new InvalidArgumentException('Two selected items have the same title. Select one or choose its other title.');
        $titles[$id]=$title;$keys[$key]=true;
    }
    $list=vp3_task_list_create_v1($pdo,$u,$p,$name);
    foreach($titles as $id=>$title){
        vp3_task_list_save_task_v1($pdo,$u,$p,$title,$list,$request.':'.$id,$cid);
    }
    $result=['ok'=>true,'list_id'=>(int)$list['id'],'name'=>$list['name'],'count'=>count($titles)];
    $pdo->prepare('INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,?,?,?,?,?)')
        ->execute([$owner,$agent,$request,$fingerprint,json_encode($result,JSON_THROW_ON_ERROR),reminder_utc_v1($now)]);
    return $result;
}

function vp3_shopping_recap_owner_v1(PDO $pdo,array $u,array $p,int $cid,array $input,DateTimeImmutable $now):array
{
    require_once __DIR__.'/private-owner-chat-v1.php';
    require_once __DIR__.'/phone-tracking-v1.php';
    $mid=vp3_task_controls_id_v1($input['message_id']??0);
    return vp3_phone_transaction_v1($pdo,function()use($pdo,$u,$p,$cid,$mid,$input,$now){
        $agent=vp3_task_list_agent_v1($p);
        vp3_phone_account_v1($pdo,(int)$u['id'],true);
        vp3_private_owner_chat_scope_v1($pdo,$u,$agent,$cid,currentRead:true,excludeArtistWorkspace:true);
        $r=vp3_task_row_v3($pdo,"SELECT r.* FROM agent_shopping_recaps_v1 r JOIN chat_messages m ON m.id=r.message_id AND m.conversation_id=r.conversation_id AND m.role='assistant' WHERE r.message_id=? AND r.conversation_id=? AND r.owner_user_id=? AND r.agent_scope_id=?",[$mid,$cid,$u['id'],$agent]);
        if(!$r)throw new RuntimeException('Recap unavailable.',404);
        $list=vp3_task_controls_record_v1($pdo,$u,$p,'list',(int)$r['list_id']);
        if(in_array($input['action'],['shopping_again_create','shopping_again_preview'],true))return vp3_shopping_again_v1($pdo,$u,$p,$cid,$r,$input,$now);
        if($list['archived_at']!==null&&$input['action']==='shopping_recap_decide')throw new RuntimeException('The list has been archived.',409);
        $s=json_decode($r['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
        $latest=$list['archived_at']===null&&vp3_shopping_last_stop_v1($pdo,$r['share_ref'])['stop_ref']===$r['stop_ref'];
        $write=$input['action']==='shopping_recap_decide';$target=$write?vp3_task_controls_id_v1($input['task_id']??0):0;
        $choice=$input['choice']??'';
        if($write&&(!isset($s['rows'][$target])||!in_array($choice,['keep','skip'],true)))throw new InvalidArgumentException('Choose a recap item and action.');
        $rows=[];
        foreach($s['rows'] as $row){
            $id=$row['id'];$can=false;
            if($latest&&in_array($row['state'],['needed','other'],true)){
                try{$task=vp3_task_ft_member_v4($pdo,$u,$p,$list,$id);}catch(RuntimeException $e){if($e->getCode()!==404)throw $e;$task=null;}
                $a=vp3_task_ft_assignment_v4($pdo,$r,$id);
                if(!$task)$row['state']='removed';
                elseif(in_array($task['status'],['completed','cancelled'],true))$row['state']=$task['status']==='completed'?'picked':'skipped';
                elseif($a['assignee_ref']!==null&&$a['assignee_ref']!==$r['share_ref']){
                    $bound=vp3_task_ft_bound_v4($pdo,$a['assignee_ref'],(int)$u['id'],$agent,$list['id'],$now->getTimestamp());
                    $row['shopper']=$bound[1]['device_name']??'Another shopper';$row['state']='other';
                }else{$row['state']='needed';$row['title']=$task['title'];$can=$row['decision']==='';}
                if($task){$row['task_revision']=$task['revision'];$row['assignment_revision']=(int)$a['revision'];}
            }
            if($target===$id&&$s['rows'][$id]['decision']!==$choice){
                if(!$can||($input['task_revision']??null)!==$row['task_revision']||($input['assignment_revision']??null)!==$row['assignment_revision'])throw new RuntimeException('Item or claim changed. Review the recap again.',409);
                if($choice==='skip'){
                    vp3_task_controls_execute_v1($pdo,$u,$p,$cid,['action'=>'status','kind'=>'task','id'=>$id,'status'=>'cancelled','revision'=>$row['task_revision'],'request_id'=>'stop:'.$mid.':skip:'.$id],$now);
                    vp3_task_ft_set_assignment_v4($pdo,$r,$id,null,'unassigned');
                    $pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE list_id=? AND task_id=? AND state<>'cancelled'")->execute([$list['id'],$id]);
                    $row['state']='skipped';
                    $fresh=vp3_task_ft_member_v4($pdo,$u,$p,$list,$id);
                    $s['closed'][$id]=$fresh['revision'].':'.vp3_task_ft_assignment_v4($pdo,$r,$id)['revision'];
                }
                $row['decision']=$choice;$can=false;$s['rows'][$id]=$row;
                vp3_shopping_store_snapshot_v1($pdo,$mid,$s);
            }
            $rows[]=$row+['can_decide'=>$can];
        }
        return ['ok'=>true,'list'=>$r['list_name'],'shopper'=>$r['shopper'],'rows'=>$rows];
    });
}
