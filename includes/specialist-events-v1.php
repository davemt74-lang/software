<?php
declare(strict_types=1);

require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/agent-role-journal-v3.php';
require_once __DIR__.'/agent-owner-decisions-v6.php';
require_once __DIR__.'/specialist-chat-history-v1.php';

function vp3_specialist_events_install_v1(PDO $db): void
{
    vp3_role_install_v3($db);
    require_once __DIR__.'/agent-ob1-commitments-v4.php';
    vp3_ob1_install_v4($db);
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $key=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $index=$mysql?', INDEX pending_events(state,next_epoch,id), INDEX private_history(owner_id,agent_id,chat_id,id)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_specialist_events_v1 (
        id $key,owner_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,chat_id BIGINT NOT NULL,policy_revision VARCHAR(64) NOT NULL,
        specialist VARCHAR(48) NOT NULL,kind VARCHAR(32) NOT NULL,source_key VARCHAR(190) NOT NULL,dedupe CHAR(64) NOT NULL UNIQUE,
        state VARCHAR(24) NOT NULL,created_epoch BIGINT NOT NULL,next_epoch BIGINT NOT NULL DEFAULT 0,
        checked_epoch BIGINT NOT NULL DEFAULT 0,message_id BIGINT NOT NULL DEFAULT 0,attempts INTEGER NOT NULL DEFAULT 0 $index)");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_finding_deferrals_v1 (
        owner_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,chat_id BIGINT NOT NULL,policy_revision CHAR(32) NOT NULL,
        source_hash CHAR(64) NOT NULL,revision CHAR(64) NOT NULL,until_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_id,agent_id,chat_id,policy_revision,source_hash))");
}

function vp3_specialist_event_binding_v1(PDO $db,int $owner,?int $agent=null,?int $chat=null): ?array
{
    if(!schema_metadata_table_exists($db,'agent_memory_items'))return null;
    $q=$db->prepare("SELECT user_agent_id,metadata_json FROM agent_memory_items WHERE user_id=? AND memory_type='initiative_policy'
        AND subject='owner-opt-in' AND is_active=1 ORDER BY last_seen_at DESC,id DESC");
    $q->execute([$owner]);
    foreach($q as $row){
        $policy=json_decode($row['metadata_json'],true);
        if(($agent===null||(int)$row['user_agent_id']===$agent)&&($chat===null||($policy['conversation_id']??0)===$chat)
            &&($policy['enabled']??false)===true&&($policy['conversation_id']??0)>0
            &&preg_match('/^[a-f0-9]{32}$/D',$policy['revision']??''))return ['agent'=>(int)$row['user_agent_id'],'chat'=>$policy['conversation_id'],'revision'=>$policy['revision']];
    }
    return null;
}

/** Written in the producing transaction. References carry no task, email or voicemail text. */
function vp3_specialist_event_record_v1(PDO $db,int $owner,string $family,string $kind,string $source,string $identity,
    ?array $binding=null,int $message=0,int $due=0): void
{
    if(!schema_metadata_table_exists($db,'vp3_specialist_events_v1'))return;
    $binding??=vp3_specialist_event_binding_v1($db,$owner);
    if(!$binding)return;
    $binding=['agent'=>(int)$binding['agent'],'chat'=>(int)$binding['chat'],'revision'=>$binding['revision']];
    if($kind==='budget'||$kind==='assignment'){
        $pending=$db->prepare("SELECT id FROM vp3_specialist_events_v1 WHERE owner_id=? AND agent_id=? AND chat_id=? AND policy_revision=?
            AND kind=? AND source_key=? AND state='pending' LIMIT 1");
        $pending->execute([$owner,$binding['agent'],$binding['chat'],$binding['revision'],$kind,$source]);
        if($pending->fetchColumn())return;
    }
    $key=hash('sha256',json_encode([$owner,$family,$kind,$identity,$binding],JSON_THROW_ON_ERROR));
    $q=$db->prepare('INSERT INTO vp3_specialist_events_v1(owner_id,agent_id,chat_id,policy_revision,specialist,kind,source_key,dedupe,state,created_epoch,message_id,next_epoch)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
    try{$q->execute([$owner,$binding['agent'],$binding['chat'],$binding['revision'],$family,$kind,$source,$key,$message?'posted':'pending',time(),$message,$due]);}
    catch(PDOException $error){
        if((string)$error->getCode()!=='23000')throw $error;
        $q=$db->prepare('SELECT id FROM vp3_specialist_events_v1 WHERE dedupe=?');$q->execute([$key]);
        if(!$q->fetchColumn())throw $error;
    }
    if($message>0&&vp3_role_ready_v3($db)){
        $q=$db->prepare('SELECT * FROM vp3_specialist_events_v1 WHERE dedupe=?');
        $q->execute([$key]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if($row&&$row['message_id']>0)vp3_role_event_v3($db,$row,(int)$row['message_id']);
    }
}

/** Revision changes may retire actions without revoking the owner's delivered wording.
 * Only the display reader can opt into the earlier revision on the same active destination. */
function vp3_specialist_event_scope_v1(PDO $db,array $row,bool $display=false,?bool &$retired=null): array
{
    $owner=(int)$row['owner_id'];$agent=(int)$row['agent_id'];$cid=(int)$row['chat_id'];
    $scope=vp3_private_owner_chat_scope_v1($db,['id'=>$owner],$agent,$cid,$db->inTransaction(),true);
    require_once __DIR__.'/agent-initiative-v1.php';
    $policy=vp3_initiative_policy_v1($scope['user'],$agent);
    $retired=($policy['revision']??null)!==$row['policy_revision'];
    if(($policy['enabled']??null)!==true||($policy['conversation_id']??null)!==$cid||($retired&&!$display))
        throw new RuntimeException('Initiative destination changed.',403);
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    if($row['kind']==='ob1_adjustment'&&$row['specialist']==='ob1'){
        require_once __DIR__.'/agent-ob1-commitments-v4.php';
    }else vp3_specialist_runtime_assert_v1($db,$scope['user'],$row['specialist']);
    return $scope;
}

/** Check live task membership, assignment, account access and completion before revealing details. */
function vp3_specialist_event_task_v1(PDO $db,array $row,bool $past=false): ?array
{
    require_once __DIR__.'/production-desk-v1.php';
    require_once __DIR__.'/production-desk-tasks-v1.php';
    [$production,$task]=array_pad(explode('/',$row['source_key'],2),2,'');
    $s=vp3_desk_scope_v1($db,(int)$row['owner_id'],$production,$db->inTransaction());
    $node=vp3_desk_row_v1($db,$s,'nodes',$task);
    if($s['production']['state']!=='active'||$node['kind']!=='production_task'||!vp3_desk_node_visible_v1($db,$s,$node))return null;
    $view=vp3_desk_task_view_v1($db,$s,$node);
    if(empty($view['available'])||($view['task']['assignee_id']??0)!==(int)$row['owner_id']||(!$past&&!empty($view['task']['completed'])))return null;
    return ['title'=>$view['title'],'url'=>url('/production-desk.php?'.http_build_query(['production'=>$production,'task'=>$task]))];
}

function vp3_specialist_event_chat_v1(PDO $db,array $row,string $text,array $display=[]): int
{
    $metadata=['source'=>'specialist_event_v1','specialist_event_id'=>(int)$row['id'],'skip_brain_archive'=>true];
    if($display){
        $sealed=vp3_specialist_save_copy_v1($row,$display,$issue);
        if($sealed!==null)$metadata['specialist_copy_v1']=$sealed;
        else $metadata['specialist_copy_issue_v1']=$issue;
    }
    if($row['kind']==='opportunity')$metadata['priority_opportunity']=true;
    if($row['kind']==='ob1_adjustment')$metadata['priority_adjustment']=true;
    if(($row['kind']==='review_finding'||vp3_owner_interruption_v6($row))&&vp3_owner_ready_v6($db)){
        $key=vp3_owner_event_id_v6($row);
        if(vp3_owner_lookup_v6($db,vp3_owner_event_scope_v6($row),$key)){
            if($row['kind']==='review_finding'){
                $metadata['finding_question_v2']=true;
                if(preg_match('/^[a-f0-9]{64}$/D',(string)($row['finding_choice_v2']??'')))
                    $metadata['finding_choice_v2']=$row['finding_choice_v2'];
            }
            $metadata['owner_decision_id']=$key;
            $metadata['owner_report_id']=$row['source_key'];
        }
    }
    $context=json_encode($metadata,JSON_THROW_ON_ERROR);
    $now=gmdate('Y-m-d H:i:s');
    $db->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)")
        ->execute([$row['chat_id'],$text,$context,$now]);
    $id=(int)$db->lastInsertId();
    require_once __DIR__.'/agent-work-protocol-v1.php';
    vp3_agent_protocol_post_v1($db,(int)$row['owner_id'],(int)$row['agent_id'],(int)$row['chat_id'],$id,$metadata);
    if(isset($metadata['owner_decision_id']))vp3_owner_message_v6($db,vp3_owner_event_scope_v6($row),$key,$id);
    if($row['kind']==='review_finding'){
        // Ordinary verified findings are confined to the linked private Chat.
        $db->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now,$row['chat_id'],$row['owner_id']]);
        return $id;
    }
    require_once __DIR__.'/cloud-alert-wake-v1.php';
    vp3_cloud_alert_wake_v1($db);
    require_once __DIR__.'/owner-alert-events-v3.php';
    vp3_owner_alert_event_v3($db,(int)$row['owner_id'],'agent_post',(string)$id);
    $db->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now,$row['chat_id'],$row['owner_id']]);
    return $id;
}

/** The locked private conversation serializes recovery across concurrent workers. */
function vp3_specialist_event_recovery_v1(PDO $db,array $row): int
{
    $q=$db->prepare("SELECT m.id FROM vp3_specialist_events_v1 e JOIN chat_messages m ON m.id=e.message_id AND m.conversation_id=e.chat_id
        WHERE e.state='recovered' AND e.owner_id=? AND e.agent_id=? AND e.chat_id=? AND e.policy_revision=? AND e.checked_epoch>=?
        ORDER BY e.id DESC LIMIT 1");
    $q->execute([$row['owner_id'],$row['agent_id'],$row['chat_id'],$row['policy_revision'],time()-300]);
    return (int)$q->fetchColumn()?:vp3_specialist_event_chat_v1($db,$row,'Specialist catch-up is available.');
}

function vp3_specialist_event_deliver_v1(PDO $db,array $row,array $scope): array
{
    $recovery=time()-(int)$row['created_epoch']>=900;
    switch($row['kind']){
        case 'report_decision':
            $choice=vp3_attention_text_v8($db,$row,$scope['user'],time(),$display,true);
            return $choice===null?['superseded',0]:['posted',vp3_specialist_event_chat_v1($db,$row,$choice,$display)];
        case 'ob1_adjustment':
            return vp3_ob1_deliver_v4($db,$row,$scope);
        case 'opportunity':
            require_once __DIR__.'/agent-opportunity-board.php';
            $card=vp3_opportunity_event_card($db,$row,$scope['user']);
            if(!$card)return ['superseded',0];
            return ['posted',vp3_specialist_event_chat_v1($db,$row,'A high-priority specialist opportunity is ready in Top of Mind.',[
                'text'=>vp3_specialist_opportunity_text_v1($card),'sources'=>$card['work']['sources'],
                'canonical'=>$card['work']['canonical_sources'],'capabilities'=>$card['work']['capability_sources'],
            ])];
        case 'test':
            $label=vp3_specialist_catalog_v1()[$row['specialist']]['label'];
            return ['posted',vp3_specialist_event_chat_v1($db,$row,$label.' test · The background worker received this test and delivered it to your Chat.')];
        case 'finding_due':
            if(!vp3_specialist_event_deferred_v1($db,$row,$scope))return ['superseded',0];
            return ['posted',vp3_specialist_event_chat_v1($db,$row,'A deferred finding reached its review time.')];
        case 'assignment':
            if(!($task=vp3_specialist_event_task_v1($db,$row)))return ['superseded',0];
            // Hydrate confidential task details on authorized history reads only.
            return $recovery?['recovered',vp3_specialist_event_recovery_v1($db,$row)]:['posted',vp3_specialist_event_chat_v1($db,$row,'Production assigned you a task.',['title'=>$task['title']])];
        case 'budget':
            require_once __DIR__.'/ad-budget-alerts.php';
            $ids=[];
            ad_budget_announce($db,$scope['user'],(int)$row['agent_id'],(int)$row['chat_id'],time(),$ids,$row['source_key'],
                $recovery?static fn()=>vp3_specialist_event_recovery_v1($db,$row):null);
            return $ids?[$recovery?'recovered':'posted',$ids[0]]:['superseded',0];
    }
    return ['superseded',0];
}

// The minute worker never runs full maintenance. Deliver eligible decisions
// after the short lock is released, including when general dispatch is busy.
// Reuse the existing event lock, recipient, receipt and live permission checks.
function vp3_specialist_minute_v8(PDO $db,int $limit,array &$counts):void
{
    if($db->inTransaction())throw new LogicException('Decision delivery requires a committed sweep.');
    try{
        $results=vp3_specialist_events_drain_v1($db,min(3,$limit),true);
        foreach($results as $status=>$number)
            $counts['specialist_events'][$status]=($counts['specialist_events'][$status]??0)+$number;
        $counts['failed']+=($results['retry']>0?1:0);
    }catch(Throwable $failure){
        if($db->inTransaction())throw $failure;
        $counts['failed']++;
        if(function_exists('agent_runtime_v125_trace'))agent_runtime_v125_trace('worker.decisions.failed',['error_class'=>get_class($failure)]);
    }
}

/** Rank a bounded shortlist from the existing outbox. Fetch deadlines by
 * primary key in bulk. These hints only set the visit order. The worker
 * still locks each event and rechecks the live source, scope and holds. */
function vp3_specialist_event_order_v9(PDO $db,bool $decisionsOnly,int $now):array
{
    $filter=$decisionsOnly?" AND kind IN ('report_decision','opportunity','ob1_adjustment','review_finding')":'';
    $age=$now-120;
    $rows=$db->query("SELECT id,owner_id,agent_id,chat_id,policy_revision,specialist,kind,source_key,created_epoch,
        checked_epoch,next_epoch FROM vp3_specialist_events_v1 WHERE state='pending' AND next_epoch<=$now $filter
        ORDER BY CASE WHEN kind IN ('report_decision','ob1_adjustment') THEN 0
            WHEN kind='review_finding' AND created_epoch>$age THEN 2 ELSE 1 END,
            CASE WHEN checked_epoch>0 THEN next_epoch ELSE created_epoch END,id LIMIT 48")->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)<2)return array_column($rows,'id');
    $reports=$adjustments=$deadlines=[];
    foreach($rows as $row){
        if($row['kind']==='report_decision')$reports[vp3_owner_event_id_v6($row)]=$row['id'];
        if($row['kind']==='ob1_adjustment')$adjustments[$row['source_key']]=$row['id'];
    }
    foreach([[$reports,'vp3_report_attention_v8','decision_id','deadline_epoch'],
             [$adjustments,'vp3_ob1_decisions_v4','decision_key','expiry_epoch']] as [$keys,$table,$id,$deadline]){
        if(!$keys||!schema_metadata_table_exists($db,$table))continue;
        $slots=implode(',',array_fill(0,count($keys),'?'));
        $q=$db->prepare("SELECT $id,$deadline FROM $table WHERE $id IN ($slots) AND $deadline>?");
        $q->execute([...array_keys($keys),$now]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $due)$deadlines[$keys[$due[$id]]]=(int)$due[$deadline];
    }
    $order=$visits=[];
    foreach($rows as $row){
        $id=$row['id'];
        $deadline=$deadlines[$id]??PHP_INT_MAX;
        $rank=$deadline<PHP_INT_MAX?0:($row['kind']==='review_finding'&&$row['created_epoch']>$age?2:1);
        $owner=$row['owner_id'];
        $visits[$rank][$owner]=($visits[$rank][$owner]??0)+1;
        $order[$id]=[$rank,$deadline,$visits[$rank][$owner],$row['checked_epoch']?$row['next_epoch']:$row['created_epoch'],$id];
    }
    asort($order);
    return array_keys($order);
}

function vp3_specialist_events_drain_v1(PDO $db,int $limit,bool $decisionsOnly=false): array
{
    $stats=['posted'=>0,'recovered'=>0,'superseded'=>0,'retry'=>0];
    if(!schema_metadata_table_exists($db,'vp3_specialist_events_v1'))return $stats;
    $limit=max(1,min(30,$limit));
    // Holds and retired items do not consume posting slots. Bound the extra
    // checks even when every owner is busy or in quiet hours.
    $ids=vp3_specialist_event_order_v9($db,$decisionsOnly,time());
    foreach(array_slice($ids,0,min(30,max(8,$limit*3))) as $id){
        if($stats['posted']+$stats['recovered']>=$limit)break;
        $db->beginTransaction();
        try{
            $q=$db->prepare("SELECT * FROM vp3_specialist_events_v1 WHERE id=? AND state='pending' AND next_epoch<=?".vp3_private_owner_chat_lock_v1($db,true));
            $q->execute([$id,time()]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$row){$db->commit();continue;}
            try{
                if($row['kind']==='ob1_adjustment'){
                    require_once __DIR__.'/agent-ob1-commitments-v4.php';
                    if(!vp3_ob1_target_v4($db,$row)){
                        $decision=vp3_ob1_decision_v4($db,[(int)$row['owner_id'],(int)$row['agent_id'],(int)$row['chat_id'],$row['policy_revision']],$row['source_key']);
                        if(($decision['disposition']??'')==='pending'&&$decision['expiry_epoch']>time())
                            throw new RuntimeException('Original Main Feed unavailable.',503);
                        throw new RuntimeException('Suggestion expired.',410);
                    }
                }
                $basis='source_changed';
                $scope=vp3_specialist_event_scope_v1($db,$row);
                $prior=vp3_role_event_v3($db,$row,(int)$row['message_id']);
                if($row['kind']==='review_finding'){
                    if($prior){$basis='posted';$mid=$prior;}
                    else [$basis,$mid]=vp3_engagement_delivery_v1($db,$row,$scope['user'],time());
                    if($mid){
                        $state='posted';
                        vp3_role_event_v3($db,$row,$mid);
                    }elseif(in_array($basis,['source_changed','destination_changed','unchanged','expired',
                        'declined','dismissed','accepted','corrected','performed','unhelpful'],true)){
                        // A settled owner choice closes this question only.
                        // No approval or work receipt is implied.
                        $state='superseded';
                    }else{
                        $next=time()+(in_array($basis,['quiet','question_spacing','composing','deferred','awaiting_evidence'],true)?60:900);
                        $db->prepare("UPDATE vp3_report_attention_v8 SET disposition='held',basis=?,reviewed_epoch=? WHERE decision_id=?")
                            ->execute([$basis,time(),vp3_owner_event_id_v6($row)]);
                        $db->prepare("UPDATE vp3_specialist_events_v1 SET next_epoch=?,checked_epoch=? WHERE id=?")
                            ->execute([$next,time(),$id]);
                        $db->commit();
                        continue;
                    }
                }elseif($prior){$state='recovered';$mid=$prior;}
                else{
                    if(vp3_owner_interruption_v6($row)&&vp3_owner_ready_v6($db)){
                        if($row['kind']==='opportunity'&&!vp3_owner_opportunity_allowed_v6($db,$row,$scope['user']))
                            throw new RuntimeException('Opportunity authority changed.',410);
                        $bound=vp3_owner_event_scope_v6($row);
                        $key=vp3_owner_event_id_v6($row);
                        $hold=vp3_owner_gate_v6($db,$bound,$key,time(),$scope['user']);
                        if(!$hold&&vp3_attention_busy_v8($db,$scope['user'],(int)$row['chat_id']))$hold='composing';
                        if($row['kind']==='report_decision'){
                            if(!vp3_attention_ready_v8($db))throw new RuntimeException('Report review unavailable.',410);
                            $deadline=$db->prepare('SELECT deadline_epoch FROM vp3_report_attention_v8 WHERE decision_id=?');
                            $deadline->execute([$key]);
                            if((int)$deadline->fetchColumn()<=time())throw new RuntimeException('Decision expired.',410);
                            if($hold)$db->prepare('UPDATE vp3_report_attention_v8 SET basis=? WHERE decision_id=?')->execute([$hold,$key]);
                        }
                        if($hold==='expired'||($row['kind']==='opportunity'&&(int)$row['created_epoch']+604800<=time()))
                            throw new RuntimeException('Review expired.',410);
                        if($hold!==''){
                            // Keep this occurrence reversible until it expires. Owner choices
                            // are not failed sends and never increment the attempt counter.
                            $db->prepare("UPDATE vp3_specialist_events_v1 SET next_epoch=?,checked_epoch=? WHERE id=?")
                                ->execute([time()+(in_array($hold,['quiet','deferred','composing'],true)?60:900),time(),$id]);
                            $db->commit();
                            continue;
                        }
                        require_once __DIR__.'/agent-ob1-commitments-v4.php';
                        if(!vp3_ob1_target_v4($db,$row)){
                            throw new RuntimeException('Waiting for the original Main Feed.',503);
                        }
                    }
                    [$state,$mid]=vp3_specialist_event_deliver_v1($db,$row,$scope);
                    if($mid>0)vp3_role_event_v3($db,$row,$mid);
                }
            }
            catch(Vp3FindingPendingV9 $waiting){
                // A deadline search may move across several pages. Persist
                // its position without counting a failed delivery attempt.
                $db->prepare("UPDATE vp3_report_attention_v8 SET basis='awaiting_evidence',reviewed_epoch=? WHERE decision_id=?")
                    ->execute([time(),vp3_owner_event_id_v6($row)]);
                $db->prepare("UPDATE vp3_specialist_events_v1 SET next_epoch=?,checked_epoch=? WHERE id=?")
                    ->execute([time()+30,time(),$id]);
                $db->commit();
                continue;
            }
            catch(RuntimeException $error){
                if(!in_array($error->getCode(),[403,404,410],true))throw $error;
                $state='superseded';$mid=0;
            }
            $closeTimer=$row['kind']==='review_finding'?'next_epoch=0,':'';
            $db->prepare("UPDATE vp3_specialist_events_v1 SET state=?,message_id=?,checked_epoch=?,{$closeTimer}attempts=attempts+1 WHERE id=?")
                ->execute([$state,$mid,time(),$id]);
            if($row['kind']==='review_finding'&&vp3_attention_ready_v8($db)){
                $db->prepare('UPDATE vp3_report_attention_v8 SET disposition=?,basis=?,reviewed_epoch=?,due_epoch=0 WHERE decision_id=?')
                    ->execute([$state,$mid?'review_finding':$basis,time(),vp3_owner_event_id_v6($row)]);
            }
            if($row['kind']==='report_decision'&&vp3_attention_ready_v8($db)){
                $db->prepare('UPDATE vp3_report_attention_v8 SET disposition=?,basis=?,reviewed_epoch=?,due_epoch=0 WHERE decision_id=?')
                    ->execute([$state,$mid?'capture_deadline':'source_changed',time(),vp3_owner_event_id_v6($row)]);
            }
            $db->commit();++$stats[$state];
        }catch(Throwable $error){
            if($db->inTransaction())$db->rollBack();
            $db->prepare("UPDATE vp3_specialist_events_v1 SET attempts=attempts+1,next_epoch=?,checked_epoch=? WHERE id=? AND state='pending'")
                ->execute([time()+60,time(),$id]);
            ++$stats['retry'];
        }
    }
    return $stats;
}

function vp3_specialist_event_history_v1(PDO $db,array $user,int $agent,int $chat,array $post,array $context,?array &$image=null,bool $display=false,?bool &$past=null,?array &$opportunities=null,?Vp3ChatCardTimings $timings=null): string
{
    $image=null;$past=false;
    $hidden='Specialist update is no longer available.';
    $q=$db->prepare('SELECT * FROM vp3_specialist_events_v1 WHERE id=? AND message_id=? AND owner_id=? AND agent_id=? AND chat_id=?');
    $q->execute([$context['specialist_event_id']??0,$post['id'],$user['id'],$agent,$chat]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!in_array($row['state'],['posted','recovered'],true)){$past=true;return $hidden;}
    try{
        $timings?->start('specialist_access');
        $scope=vp3_specialist_event_scope_v1($db,$row,$display,$retired);
        $timings?->start('specialist_event');
        if($display)$user=$scope['user'];
        if($row['kind']==='review_finding'){
            if($retired){$past=true;return $hidden;}
            $text=vp3_engagement_history_v1($db,$row,$scope['user'],$post,$display);
            if($text===null){$past=true;return $hidden;}
            return $text;
        }
        if($retired){
            $past=true;
            if($row['state']==='recovered')return 'Past update · Specialist catch-up was available in this Chat.';
            if($row['kind']==='finding_due')return 'Past update · A deferred finding reached its review time.';
        }
        if($row['state']==='recovered')return 'Specialist catch-up · Review activity that was still current when delivery resumed. '
            .url('/specialist-engagements.php?'.http_build_query(['agent_id'=>$agent,'conversation_id'=>$chat]));
        if($row['kind']==='opportunity'){
            require_once __DIR__.'/agent-opportunity-board.php';
            // One board read per display batch. Every event is still scoped
            // and matched individually. Keep all non-display consumers live.
            if($retired&&array_key_exists('specialist_copy_v1',$context)){
                $card=null;
            }elseif($display){
                if($opportunities===null){
                    $published=[];
                    $timings?->start('specialist_board');
                    $board=vp3_opportunity_board($db,$user,$agent,$chat,$published);
                    $timings?->start('specialist_event');
                    $opportunities=[$board['alerts']?$board['items']:[],$published];
                }
                $card=$retired?null:vp3_opportunity_match_event_v1($row,$opportunities[0]);
            }else $card=vp3_opportunity_event_card($db,$row,$user);
            // Project actions from the live card, including for announcements
            // saved before the image button existed. Never infer them from prose.
            if($card && $row['state']==='posted' && $row['specialist']==='brainstorm'
                && ($context['priority_opportunity']??false)===true && $card['can_prepare']
                && $card['work']['tool']==='image.prepare'){
                require_once __DIR__.'/agent-initiative-image-v1.php';
                $objective=trim($card['objective']);
                if(vp3_initiative_image_prompt_valid_v1($objective)){
                    $image=['objective'=>$objective,'revision'=>hash('sha256',json_encode([
                        $row['dedupe'],(int)$post['id'],$card['id'],$card['revision'],$objective,$card['rationale']
                    ],JSON_THROW_ON_ERROR))];
                }
            }
            if($card)return vp3_specialist_opportunity_text_v1($card)."\nTop of Mind → Opportunities";
            if(!$display)return $hidden;
            $past=true;
            $timings?->start('specialist_archive');
            if(!vp3_owner_opportunity_allowed_v6($db,$row,$user))return $hidden;
            $copy=vp3_specialist_read_copy_v1($row,$context);
            $old=vp3_opportunity_match_event_v1($row,$opportunities[1]??[]);
            if($old&&!array_key_exists('specialist_copy_v1',$context))return "Past update · Brainstorm\n".vp3_specialist_opportunity_text_v1($old);
            if($copy){
                try{
                    $text=vp3_initiative_in_scope_v1($user,$agent,static fn()=>vp3_specialist_saved_idea_v1($db,$row,$user,$copy));
                }catch(Vp3InitiativeSourcesChangedV1|Vp3InitiativeSourceProofUnavailableV1){
                    // Keep the receipt but withhold details if we cannot prove access.
                    $text=null;
                }
                if($text!==null)return "Past update · Brainstorm\n".$text;
            }
            return 'Past update · Brainstorm posted a high-priority opportunity in this Chat. Its original details could not be verified.';
        }
        if($row['kind']==='report_decision'){
            $text=$retired?null:vp3_attention_text_v8($db,$row,$user,time());
            if($text!==null)return $text;
            if(!$display)return $hidden;
            $past=true;
            $old=vp3_attention_archived_text_v8($db,$row,$user,$context);
            return $old!==null?"Past update · Earlier production deadline\n".$old:'Past update · A production deadline was flagged for review.';
        }
        if($row['kind']==='ob1_adjustment'){
            if(!$display)return vp3_ob1_history_v4($db,$row,$user);
            $current=$retired?null:vp3_ob1_advice_current_v4($db,$row,$user,false);
            if($current!==null)return $current;
            $past=true;
            $old=array_key_exists('specialist_copy_v1',$context)?vp3_ob1_saved_advice_v4($db,$row,$user,$context)
                :vp3_ob1_archived_advice_v4($db,$row,$user);
            return $old!==null?"Past update · This suggestion is no longer current.\n".$old:'Past update · OB1 flagged a scheduling conflict.';
        }
        if($row['kind']==='test')return $post['message'];
        if($row['kind']==='finding_due')return 'A deferred finding reached its review time. '.url('/agent-finding-report.php?'.http_build_query([
            'agent_id'=>$agent,'conversation_id'=>$chat,'specialist'=>$row['specialist']])).'#finding-'.explode('/',$row['source_key'])[0];
        if(!$retired&&$row['kind']==='assignment'&&($task=vp3_specialist_event_task_v1($db,$row))){
            $copy=$display?vp3_specialist_read_copy_v1($row,$context):null;
            return 'Production assigned you “'.($copy['title']??$task['title']).'”. '.$task['url'];
        }
        if($display&&$row['kind']==='assignment'){
            $past=true;
            $task=vp3_specialist_event_task_v1($db,$row,true);
            if(!$task)return 'Past update · Production sent a task assignment.';
            $copy=vp3_specialist_read_copy_v1($row,$context);
            return 'Past update · Production assigned you “'.($copy['title']??$task['title']).'”.';
        }
    }catch(RuntimeException $error){
        $past=true;
        if($error instanceof PDOException||!in_array($error->getCode(),$display?[403,404,409,410,503]:[403,404],true))throw $error;
    }
    $past=true;
    return $hidden;
}

function vp3_finding_holds_v1(PDO $db,array $user,array $binding): array
{
    if(!schema_metadata_table_exists($db,'vp3_finding_deferrals_v1'))return [];
    $q=$db->prepare('SELECT source_hash,revision,until_epoch FROM vp3_finding_deferrals_v1
        WHERE owner_id=? AND agent_id=? AND chat_id=? AND policy_revision=? AND (until_epoch=0 OR until_epoch>?)');
    $q->execute([$user['id'],(int)($binding['agent_id']??0),$binding['conversation_id'],$binding['revision'],time()]);
    return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'source_hash');
}

function vp3_specialist_event_deferred_v1(PDO $db,array $row,array $scope): bool
{
    require_once __DIR__.'/agent-finding-report-v1.php';
    [$token,$due]=array_pad(explode('/',$row['source_key'],2),2,'');
    $report=vp3_finding_report_v1($db,$scope['user'],(int)$row['agent_id'],(int)$row['chat_id'],$row['specialist']);
    $finding=array_column($report['rows'],null,'token')[$token]??null;
    if(!$finding||in_array($finding['state'],['resolved','completed','closed'],true))return false;
    $q=$db->prepare('SELECT until_epoch FROM vp3_finding_deferrals_v1 WHERE owner_id=? AND agent_id=? AND chat_id=? AND policy_revision=? AND source_hash=? AND revision=?');
    $q->execute([$row['owner_id'],$row['agent_id'],$row['chat_id'],$row['policy_revision'],$finding['source_hash'],$finding['revision']]);
    return (int)$q->fetchColumn()===(int)$due&&(int)$due>0;
}
