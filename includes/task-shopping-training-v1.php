<?php
declare(strict_types=1);

/** List identity, rather than its editable name, binds the two people to the same lesson. */
function vp3_shopping_run_v1(PDO $pdo,int $list): ?array
{
    if(!table_exists('specialist_training_shopping_v1'))return null;
    return vp3_task_row_v3($pdo,'SELECT * FROM specialist_training_shopping_v1 WHERE list_id=?',[$list]);
}

function vp3_shopping_progress_v1(array $run): array
{
    $steps=[
        ['Claim the practice item',$run['claim_event']],
        ['Approve and remember a replacement',$run['approval_message']],
        ['Pick up the remembered replacement',$run['pickup_event']]
    ];
    $done=count(array_filter($steps,static fn($step)=>$step[1]!==null));
    $next=[
        'On the companion, open this shared list and tap I’ll get this on the practice item.',
        'On the claimed item, open Can’t find it and suggest another brand. A photo is optional. In private Agent Chat, the owner chooses Use and then Remember for this list.',
        'On the companion, claim the next occurrence of the original item and tap Got the replacement.',
        'Practice complete. Both people can return to their results.'
    ];
    return ['target'=>$done===3?null:(int)($done===2?$run['next_task_id']:$run['first_task_id']),'completed'=>$done,'steps'=>array_map(static fn($step)=>['label'=>$step[0],'done'=>$step[1]!==null],$steps),'next'=>$next[$done]];
}

/** The accepted claim or verified pickup and its checkpoint commit under the same account lock. */
function vp3_shopping_phone_event_v1(PDO $pdo,array $event,bool $pickup): void
{
    if(!table_exists('specialist_training_shopping_v1'))return;
    $args=[$event['event_ref'],$event['list_id'],$event['task_id']];
    if($pickup){
        $q=$pdo->prepare('UPDATE specialist_training_shopping_v1 SET pickup_event=? WHERE list_id=? AND next_task_id=? AND approval_message IS NOT NULL AND pickup_event IS NULL');
        $q->execute($args);
        if ($q->rowCount() && table_exists('specialist_training_reminders_v1')) {
            require_once __DIR__.'/specialist-training-calendar-v1.php';
            $run=vp3_shopping_run_v1($pdo,(int)$event['list_id']);
            vp3_training_clear_reminder_v1($pdo,(int)$run['owner_user_id'],'shared-shopping',(string)$event['list_id']);
        }
    }elseif($event['kind']==='accepted'){
        $pdo->prepare('UPDATE specialist_training_shopping_v1 SET claim_event=? WHERE list_id=? AND first_task_id=? AND claim_event IS NULL')->execute($args);
    }
}

function vp3_shopping_approval_v1(PDO $pdo,array $u,array $p,array $r,string $choice): void
{
    $run=vp3_shopping_run_v1($pdo,(int)$r['list_id']);
    if(!$run||!$run['claim_event']||$run['pickup_event']!==null)return;
    // If the preference was forgotten during a break, a fresh request on the second item can restore it.
    $target=$run['approval_message']===null?$run['first_task_id']:$run['next_task_id'];
    if((int)$target!==(int)$r['task_id'])return;
    // A one-time approval uses the product on this trip. Offer a fresh original to try remembering later.
    $next=vp3_task_list_save_task_v1($pdo,$u,$p,$r['original_title'],['id'=>$r['list_id']],'shopping-next:'.$r['message_id'],(int)$r['conversation_id']);
    if($choice==='remember'){
        $pdo->prepare('UPDATE specialist_training_shopping_v1 SET approval_message=COALESCE(approval_message,?),next_task_id=? WHERE list_id=?')
            ->execute([$r['message_id'],$next,$r['list_id']]);
    }else{
        $column=$run['approval_message']===null?'first_task_id':'next_task_id';
        $pdo->prepare("UPDATE specialist_training_shopping_v1 SET $column=? WHERE list_id=?")->execute([$next,$r['list_id']]);
    }
}

function vp3_shopping_owner_v1(PDO $pdo,array $u,array $p,int $cid,array $input): array
{
    require_once __DIR__.'/phone-tracking-v1.php';
    require_once __DIR__.'/private-owner-chat-v1.php';
    if(!table_exists('specialist_training_shopping_v1')||!table_exists('agent_task_replacement_pickups_v1')||!vp3_task_ft_ready_v4())
        throw new RuntimeException('Run Database Upgrade to enable shopping practice.',503);
    $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    if($cid){
        $scope=vp3_private_owner_chat_scope_v1($pdo,$u,$agent,$cid);
        if(!empty($scope['conversation']['artist_workspace_id']))throw new RuntimeException('Open your private Tasks & Lists workspace.',403);
    }
    $id=vp3_task_controls_id_v1($input['list_id']??0,true);
    return vp3_phone_transaction_v1($pdo,function()use($pdo,$u,$p,$input,$cid,$owner,$agent,$id){
        vp3_phone_account_v1($pdo,$owner,true);
        $lookup='SELECT * FROM specialist_training_shopping_v1 WHERE owner_user_id=? AND agent_scope_id=?';
        $latest=vp3_task_row_v3($pdo,$lookup.' ORDER BY list_id DESC LIMIT 1',[$owner,$agent]);
        $run=$id?vp3_task_row_v3($pdo,$lookup.' AND list_id=?',[$owner,$agent,$id]):$latest;
        if($id&&!$run)throw new RuntimeException('Practice trip unavailable.',404);
        if($input['action']==='shopping_practice_start'&&(!$latest||($id&&(int)$latest['list_id']===$id))){
            $title='Practice shopping trip';
            if(vp3_task_list_find_v1($pdo,$u,$p,$title))$title.=' · '.substr(bin2hex(random_bytes(6)),0,8);
            $list=vp3_task_list_create_v1($pdo,$u,$p,$title);
            $task=vp3_task_list_save_task_v1($pdo,$u,$p,'Oat milk',$list,'shopping-first:'.$list['id'],$cid);
            $pdo->prepare('INSERT INTO specialist_training_shopping_v1(list_id,owner_user_id,agent_scope_id,first_task_id) VALUES(?,?,?,?)')
                ->execute([$list['id'],$owner,$agent,$task]);
            $run=vp3_shopping_run_v1($pdo,(int)$list['id']);
        }elseif($input['action']==='shopping_practice_start')$run=$latest;
        if(!$run)return ['ok'=>true,'practice'=>null];
        $list=vp3_task_controls_record_v1($pdo,$u,$p,'list',(int)$run['list_id']);
        $practice=vp3_shopping_progress_v1($run);
        $link=null;
        if(!$list['archived_at']&&$practice['target']){
            $target=$practice['target'];
            $request=vp3_replacement_page_v1($pdo,$list['id'],[$target])[$target]??null;
            if($request&&$request['decision']==='pending'){
                try{
                    $scope=vp3_private_owner_chat_scope_v1($pdo,$u,$agent,(int)$request['conversation_id']);
                    $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,$target);
                    $assignment=vp3_task_ft_assignment_v4($pdo,$request,$target);
                    $grant=vp3_task_ft_bound_v4($pdo,$request['share_ref'],$owner,$agent,$list['id'],time());
                    if(empty($scope['conversation']['artist_workspace_id'])&&vp3_replacement_current_v1($request,$task,$assignment,$grant[0]??null))$link=['conversation_id'=>(int)$request['conversation_id'],'message_id'=>(int)$request['message_id']];
                }catch(RuntimeException $ex){
                    if(!in_array($ex->getCode(),[403,404],true))throw $ex;
                }
            }
        }
        $cursor=vp3_task_controls_id_v1($input['cursor']??0,true);
        $q=$pdo->prepare('SELECT s.*,l.name FROM specialist_training_shopping_v1 s JOIN agent_task_lists_v1 l ON l.id=s.list_id
            WHERE s.owner_user_id=? AND s.agent_scope_id=? AND s.list_id<>?'.($cursor?' AND s.list_id<?':'').' ORDER BY s.list_id DESC LIMIT 21');
        $q->execute([$owner,$agent,$list['id'],...($cursor?[$cursor]:[])]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $history=[];
        foreach(array_slice($rows,0,20) as $old){
            $history[]=['id'=>(int)$old['list_id'],'title'=>$old['name'],'completed'=>vp3_shopping_progress_v1($old)['completed']];
        }
        return ['ok'=>true,'practice'=>$practice,'record'=>$list,'request'=>$link,'history'=>$history,'next_cursor'=>isset($rows[20])?(int)$rows[19]['list_id']:null,'latest'=>$input['action']==='shopping_practice_start'?$list['id']:(int)$latest['list_id']];
    });
}
