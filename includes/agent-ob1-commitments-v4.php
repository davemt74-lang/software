<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-journal-v3.php';

/** Only canonical references, revisions and dispositions are retained. No mail, phone details,
 * calendar text or model output. The existing event outbox owns delivery and recovery.
 */
function vp3_ob1_install_v4(PDO $db):void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ob1_decisions_v4 (
        decision_key CHAR(64) PRIMARY KEY,owner_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,
        chat_id BIGINT NOT NULL,policy_revision CHAR(32) NOT NULL,occurrence_key CHAR(64) NOT NULL,
        sources_json TEXT NOT NULL,authority CHAR(64) NOT NULL,disposition VARCHAR(24) NOT NULL,
        reason VARCHAR(32) NOT NULL,created_epoch BIGINT NOT NULL,checked_epoch BIGINT NOT NULL,
        expiry_epoch BIGINT NOT NULL,due_epoch BIGINT NOT NULL,late_minutes INT NOT NULL,callback_state VARCHAR(24) NOT NULL,event_timezone VARCHAR(80) NOT NULL)");
    schema_metadata_ensure_index($db,'vp3_ob1_decisions_v4','ob1_due_v4',
        ['owner_id','agent_id','chat_id','policy_revision','due_epoch']);
    schema_metadata_ensure_index($db,'vp3_ob1_decisions_v4','ob1_expiry_v4',['expiry_epoch']);
}

/** A saved, unambiguous duration is required for each leg. Unstructured comments, ranges,
 * negations, duplicate labels and times inferred from a venue name do not establish a budget.
 */
function vp3_ob1_preparation_v4(string $description):?array
{
    $minutes=[];
    foreach(preg_split('/[\r\n;,]+/u',$description) as $line){
        $line=trim($line);
        if(!preg_match('/^(travel|setup|set up)\b/i',$line))continue;
        if(!preg_match('/^(travel|setup|set up)\s*[:=]?\s*([1-9][0-9]{0,2})\s*(?:min(?:ute)?s?)\.?$/iD',$line,$m))return null;
        $key=strtolower($m[1])==='travel'?'travel':'setup';
        if(isset($minutes[$key])||(int)$m[2]>720)return null;
        $minutes[$key]=(int)$m[2];
    }
    return count($minutes)===2?$minutes:null;
}

/** Absolute instants preserve the exact occurrence across offset and daylight-saving changes.
 * Even leaving right now is a lower bound. Never assume another calendar hold can move.
 */
function vp3_ob1_window_v4(array $event,int $now):?array
{
    if(!empty($event['all_day'])||!empty($event['limited'])||($event['status']??'')!=='ready'
        ||!preg_match('/^planning:calendar:event:[1-9][0-9]*(?:@([0-9]{8}T[0-9]{6}Z))?$/D',$event['ref']??'',$match)
        ||!isset($event['start_at'],$event['end_at'],$event['timezone']))return null;
    try{
        $zone=new DateTimeZone($event['timezone']);
        $start=new DateTimeImmutable($event['start_at']);
        $end=new DateTimeImmutable($event['end_at']);
    }catch(Exception){return null;}
    $at=$start->getTimestamp();
    if($at<=$now||$end->getTimestamp()<=$at||($match[1]??gmdate('Ymd\THis\Z',$at))!==gmdate('Ymd\THis\Z',$at))return null;
    $minutes=$event['preparation_minutes']??[];
    foreach(['travel','setup'] as $key)if(!is_int($minutes[$key]??null)||$minutes[$key]<1||$minutes[$key]>720)return null;
    $depart=$at-60*($minutes['travel']+$minutes['setup']);
    return ['start'=>$at,'end'=>$end->getTimestamp(),'zone'=>$zone->getName(),'depart'=>$depart,'late'=>max(0,(int)ceil(($now-$depart)/60)),
        'local'=>$start->setTimezone($zone)->format('D M j, g:i A T')];
}

/** Match a single unfinished owner task and one specific calendar occurrence using the
 * existing private Gmail relationship check. A possible link is advice, never authorization.
 */
function vp3_ob1_adjustments_v4(array $items,array $routes,int $now):array
{
    $result=[];$ambiguous=[];
    foreach($items as $mailRef=>$mail){
        if(($mail['specialist']??null)!=='gmail'||($mail['status']??null)!=='open'||!empty($mail['limited'])
            ||!empty($mail['history_only'])||empty($mail['source_action']['generation'])
            ||!preg_match('/\b(?:venue|location|address)\b/i',$mail['title'].' '.$mail['summary'])
            ||!preg_match('/\b(?:moved|relocated|changed|change|new)\b/i',$mail['title'].' '.$mail['summary'])
            ||preg_match('/\b(?:cancelled|canceled|unchanged|correction|disregard|reverted|not|no longer)\b/i',$mail['title'].' '.$mail['summary']))continue;
        $related=vp3_coordination_gmail_related_v1($mail,$items);
        $tasks=[];$events=[];
        foreach($related as $ref=>$terms){
            $item=$items[$ref];
            if(!$terms||!empty($item['limited'])||!empty($item['history_only'])||($item['status']??'')!=='ready')continue;
            if($item['specialist']==='tasks'&&!empty($item['owner_setup'])&&str_starts_with($ref,'office:task:'))$tasks[$ref]=$terms;
            if($item['specialist']==='planning'&&($window=vp3_ob1_window_v4($item,$now)))$events[$ref]=[$terms,$window];
        }
        if(count($tasks)!==1||count($events)!==1)continue;
        $task=array_key_first($tasks);$event=array_key_first($events);
        [$names,$window]=$events[$event];
        if(count(array_intersect($tasks[$task],$names))<2)continue;
        $versions=[];$origins=[];$chat=true;
        foreach([$task,$event,$mailRef] as $ref){
            $item=$items[$ref];$route=$routes[$ref]??[];
            if(!vp3_coordination_source_ref_valid_v1($ref)||($item['ref']??null)!==$ref
                ||vp3_coordination_source_owner_v4($ref)!==$item['specialist']
                ||!preg_match('/^[0-9a-f]{64}$/D',$item['revision']??''))continue 2;
            $original=$item['canonical_ref']??$item['material']['key']??$ref;
            if(isset($origins[$original])||in_array($item['revision'],$versions,true))continue 2;
            $origins[$original]=true;$versions[$ref]=$item['revision'];
            if(($route['specialist']??null)!==$item['specialist']||!vp3_coordination_chat_route_v1($route)
                ||!empty($item['legacy_delivered']))$chat=false;
        }
        if(isset($result[$event]))$ambiguous[$event]=true;
        $result[$event]=['window'=>$window,'sources'=>$versions,'can_alert'=>$chat,'event'=>$event];
    }
    return array_diff_key($result,$ambiguous);
}

/** Check the live assignment and the carrier fence. No recipient number, voice transcript
 * or call objective leaves Operator. This function cannot change an assignment or dial.
 */
function vp3_ob1_callback_v4(PDO $db,array $user,array $policy,array $window):array
{
    $none=['state'=>'none','proof'=>null];
    if(!schema_metadata_table_exists($db,'phone_operator_scheduled_assignments_v1'))return $none;
    require_once __DIR__.'/agent-operator-occurrences-v1.php';
    if(!vp3_operator_schedule_assignment_ready_v1($db)||!vp3_phone_contact_schedule_ready_v1($db))return $none;
    [$owner,$agent,$chat]=vp3_role_scope_v3($user,$policy);
    $q=$db->prepare("SELECT a.event_id,a.event_revision,a.revision,a.contact_id,a.agent_id,a.next_due_epoch,
        o.start_epoch,o.end_epoch,o.state AS occurrence_state,c.state AS carrier_state
        FROM phone_operator_scheduled_assignments_v1 a
        LEFT JOIN phone_operator_occurrences_v1 o ON o.owner_user_id=a.owner_user_id AND o.event_id=a.event_id
            AND o.assignment_revision=a.revision AND o.chat_agent_id=a.chat_agent_id AND o.conversation_id=a.conversation_id
            AND o.contact_id=a.contact_id AND o.start_epoch<? AND o.end_epoch>?
        LEFT JOIN phone_operator_carrier_attempts_v1 c ON c.owner_user_id=o.owner_user_id AND c.event_id=o.event_id AND c.start_epoch=o.start_epoch
        WHERE a.owner_user_id=? AND a.enabled=1 AND a.chat_agent_id=? AND a.conversation_id=?
            AND (o.start_epoch IS NOT NULL OR (a.next_due_epoch>=? AND a.next_due_epoch<?))
        ORDER BY a.event_id,o.start_epoch LIMIT 2");
    $q->execute([$window['end'],$window['depart'],$owner,$agent,$chat,$window['depart'],$window['end']]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==1)return $none;
    require_once __DIR__.'/section12-data.php';
    $row=$rows[0];$id=(int)$row['event_id'];
    $event=user_calendar_event_v1300($db,$owner,$id);
    if(!$event||$event['status']!=='active'||!hash_equals($row['event_revision'],section12_revision($event)))return $none;
    try{$scope=vp3_phone_workspace_scope_v1($db,$user,['conversation_id'=>$chat,'agent_id'=>$agent]);}
    catch(VP3PhoneWorkspaceException){return $none;}
    if(!vp3_phone_contact_schedule_bound_v1($event,$scope,(int)$row['contact_id']))return $none;
    $due=(int)($row['start_epoch']??$row['next_due_epoch']);
    $interval=user_calendar_occurrences_v1340($event,gmdate('Y-m-d H:i:s',$due),gmdate('Y-m-d H:i:s',$due+1));
    if(!$interval||user_calendar_validate_utc_v1300($interval[0]['start_at_utc'])->getTimestamp()!==$due)return $none;
    $state=$row['carrier_state']??$row['occurrence_state']??'scheduled';
    $outcome=match($state){
        'submitting','uncertain'=>'unconfirmed',
        'prepared','scheduled'=>'choose_time',
        default=>'none',
    };
    if($outcome==='none')return $none;
    return ['state'=>$outcome,'proof'=>vp3_role_hash_v3([$id,$due,$row['event_revision'],$row['revision'],$state])];
}
/** The departure may fall entirely between worker visits. Review the
 * confirmed schedule one configured pass ahead. Missing configuration
 * uses the same 15-minute estimate as worker diagnostics. */
function vp3_ob1_departure_lead_v9():int
{
    if(!defined('STONEFELLOW_ROOT'))return 900;
    require_once __DIR__.'/agent-worker-interval-v1.php';
    return vp3_worker_interval_read_v1(STONEFELLOW_ROOT.'/private/runtime-v125/workers')['seconds']??900;
}

/** Build a fresh read-only judgment. Shared words are a possible connection, never an
 * assertion that the email changed an event. Required specialist notices stay independent.
 */
function vp3_ob1_judge_v4(PDO $db,array $user,array $binding,array $candidate,array $access,int $now):?array
{
    require_once __DIR__.'/agent-role-continuity-v3.php';
    $scope=vp3_role_scope_v3($user,$binding);
    $epochs=['ob1'=>vp3_role_epoch_v3($user,'ob1')];
    foreach(['tasks','planning','gmail'] as $id){
        if(empty($access[$id]['allowed'])||($access[$id]['activity_mode']??'')!=='proactive')return null;
        $epochs[$id]=vp3_role_epoch_v3($user,$id,$access[$id]);
    }
    $window=$candidate['window'];
    $call=['state'=>'none','proof'=>null];
    if(!empty($access['operator']['allowed'])&&$access['operator']['activity_mode']==='proactive'){
        $call=vp3_ob1_callback_v4($db,$user,$binding,$window);
        if($call['proof']!==null)$epochs['operator']=vp3_role_epoch_v3($user,'operator',$access['operator']);
    }
    $authority=vp3_role_hash_v3([$epochs,$call['proof']]);
    $id=vp3_role_hash_v3([$scope,$candidate['sources'],$authority]);
    $window['review_at']=$window['depart']-vp3_ob1_departure_lead_v9();
    $urgent=$now>=$window['review_at'];
    $reason=!$urgent?'time_remaining':(!$candidate['can_alert']?'private_rules':'setup_at_risk');
    return ['key'=>$id,'scope'=>$scope,'occurrence'=>vp3_role_hash_v3([$scope,$candidate['event'],$window['start']]),
        'authority'=>$authority,'role_revision'=>vp3_role_hash_v3($epochs),
        'sources'=>$candidate['sources'],'callback'=>$call['state'],'window'=>$window,'reason'=>$reason,
        'urgent'=>$urgent&&$candidate['can_alert']];
}

function vp3_ob1_decision_v4(PDO $db,array $scope,string $key):?array
{
    $q=$db->prepare('SELECT * FROM vp3_ob1_decisions_v4 WHERE '.VP3_ROLE_WHERE_V3.' AND decision_key=?');
    $q->execute([...$scope,$key]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_ob1_withdraw_v4(PDO $db,array $row,string $reason,int $now):void
{
    $db->prepare("UPDATE vp3_ob1_decisions_v4 SET disposition='withdrawn',reason=?,checked_epoch=?
        WHERE decision_key=? AND disposition<>'withdrawn'")->execute([$reason,$now,$row['decision_key']]);
}

/** Only called in the worker's owner-locked transaction. A single decision and its intent
 * survive a crash together. Repeated scans can escalate a held conclusion as time passes.
 */
function vp3_ob1_save_v4(PDO $db,array $decision,bool $allowDelivery,int $now):bool
{
    if(!$db->inTransaction())throw new LogicException('An OB1 decision needs the owner transaction.');
    $scope=$decision['scope'];$key=$decision['key'];$window=$decision['window'];
    $old=vp3_ob1_decision_v4($db,$scope,$key);
    if($old&&$old['disposition']==='withdrawn')return false;
    // A muted intent has already used the unique outbox key. Retire it just as the
    // delivery check would, so restoring alerts cannot replay or strand the same intent.
    if(($old['disposition']??null)==='pending'&&!$decision['urgent']){
        vp3_ob1_withdraw_v4($db,$old,$decision['reason'],$now);
        return false;
    }
    $post=$decision['urgent']&&$allowDelivery;
    $state=$post?'pending':'held';
    $reason=$decision['reason'];
    $id=$decision['occurrence'];
    $due=$reason==='time_remaining'?max($now+1,min($window['review_at'],$now+300)):$now+300;
    $q=$db->prepare("SELECT decision_key,disposition FROM vp3_ob1_decisions_v4 WHERE ".VP3_ROLE_WHERE_V3."
        AND occurrence_key=? AND decision_key<>? AND disposition<>'withdrawn'");
    $q->execute([...$scope,$id,$key]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $prior)vp3_ob1_withdraw_v4($db,$prior,'evidence_changed',$now);
    if($old){
        if($old['disposition']==='posted'||($old['disposition']==='pending'&&$decision['urgent']))$state=$old['disposition'];
        $db->prepare('UPDATE vp3_ob1_decisions_v4 SET checked_epoch=?,due_epoch=?,disposition=?,reason=?,late_minutes=? WHERE decision_key=?')
            ->execute([$now,$due,$state,$reason,$window['late'],$key]);
    }else{
        $db->prepare('INSERT INTO vp3_ob1_decisions_v4(decision_key,owner_id,agent_id,chat_id,policy_revision,
            occurrence_key,sources_json,authority,disposition,reason,created_epoch,checked_epoch,expiry_epoch,due_epoch,late_minutes,callback_state,event_timezone)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$key,...$scope,$id,json_encode($decision['sources'],JSON_THROW_ON_ERROR),
                $decision['authority'],$state,$reason,$now,$now,$window['start'],$due,$window['late'],$decision['callback'],$window['zone']]);
    }
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    vp3_owner_adjustment_v6($db,$decision,$now);
    if($state==='pending'){
        require_once __DIR__.'/specialist-events-v1.php';
        vp3_specialist_event_record_v1($db,$scope[0],'ob1','ob1_adjustment',$key,$key,
            ['agent'=>$scope[1],'chat'=>$scope[2],'revision'=>$scope[3]]);
    }
    return $state==='pending'||$state==='posted';
}

/** The initial selection and the fresh read use the same private settings and explicit holds. */
function vp3_ob1_candidates_v4(PDO $db,array $user,array $binding,array $items,int $now):array
{
    $groups=[];
    foreach($items as $ref=>$item){
        $role=$item['specialist']??null;
        if(in_array($role,['gmail','planning','tasks'],true))$groups[$role][$ref]=$item;
    }
    if(count($groups)!==3)return [];
    require_once __DIR__.'/agent-coordination-work-v1.php';
    require_once __DIR__.'/specialist-events-v1.php';
    $holds=vp3_finding_holds_v1($db,$user,$binding);
    $settings=vp3_coordination_rules_v1($db,$user,vp3_initiative_binding_agent_v1($binding));
    $eligible=[];$routes=[];
    foreach($groups as $rows)foreach($rows as $ref=>$item){
        if(($holds[hash('sha256',$ref)]['revision']??null)===$item['revision'])continue;
        $eligible[$ref]=$item;
        $routes[$ref]=vp3_coordination_item_route_v1($settings,$item);
    }
    $candidates=vp3_ob1_adjustments_v4($eligible,$routes,$now);
    if(!$candidates)return [];
    require_once __DIR__.'/agent-opportunity-board.php';
    $alerts=vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($binding),
        static fn()=>vp3_opportunity_controls($user,$binding,'settings')['alerts']??true);
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $access=vp3_specialist_cycle_access_v1($db,$user);$out=[];
    foreach($candidates as $candidate){
        if($alerts!==true)$candidate['can_alert']=false;
        $result=vp3_ob1_judge_v4($db,$user,$binding,$candidate,$access,$now);
        if($result)$out[$result['key']]=$result;
    }
    return $out;
}

/** Read exactly the cited records through native readers. A damaged source is not a
 * withdrawal. Failure is retried without dialing, sending mail or reopening a task.
 */
function vp3_ob1_recheck_v4(PDO $db,array $user,array $binding,array $row,int $now):?array
{
    if($row['disposition']==='withdrawn'||(int)$row['expiry_epoch']<=$now)return null;
    require_once __DIR__.'/agent-coordination-sources-v1.php';
    try{$saved=json_decode($row['sources_json'],true,8,JSON_THROW_ON_ERROR);}
    catch(JsonException){return null;}
    if(!is_array($saved)||count($saved)!==3||vp3_role_hash_v3([vp3_role_scope_v3($user,$binding),$saved,$row['authority']])!==$row['decision_key'])return null;
    $refs=array_keys($saved);
    foreach($refs as $ref)if(!is_string($ref)||!vp3_coordination_source_ref_valid_v1($ref))return null;
    $snapshot=vp3_coordination_sources_v1($db,$user,$binding,$refs,new DateTimeImmutable('@'.$now));
    foreach($refs as $ref){
        $coverage=$snapshot['coverage'][vp3_coordination_source_owner_v4($ref)]??'unavailable';
        if($coverage==='unavailable'||($coverage==='limited'&&!isset($snapshot['items'][$ref])))
            throw new RuntimeException('OB1 evidence could not be verified.',503);
        if(($snapshot['items'][$ref]['revision']??null)!==$saved[$ref])return null;
    }
    return vp3_ob1_candidates_v4($db,$user,$binding,$snapshot['items'],$now)[$row['decision_key']]??null;
}

function vp3_ob1_review_commitments_v4(PDO $db,array $user,array $binding,array $items,bool $deliver,int $now):array
{
    if(!schema_metadata_column_exists($db,'vp3_ob1_decisions_v4','due_epoch')||!vp3_role_ready_v3($db))return [];
    $scope=vp3_role_scope_v3($user,$binding);
    // Keep the audit window bounded. No task, delivery receipt or carrier evidence expires here.
    $expired=$db->prepare('SELECT decision_key FROM vp3_ob1_decisions_v4 WHERE expiry_epoch<? ORDER BY expiry_epoch LIMIT 32');
    $expired->execute([$now-7*86400]);
    $keys=$expired->fetchAll(PDO::FETCH_COLUMN);
    if($keys)$db->prepare('DELETE FROM vp3_ob1_decisions_v4 WHERE decision_key IN ('.implode(',',array_fill(0,count($keys),'?')).')')->execute($keys);
    $decisions=vp3_ob1_candidates_v4($db,$user,$binding,$items,$now);
    $q=$db->prepare("SELECT * FROM vp3_ob1_decisions_v4 WHERE ".VP3_ROLE_WHERE_V3."
        AND disposition<>'withdrawn' ORDER BY due_epoch,decision_key LIMIT 3");
    $q->execute($scope);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if(isset($decisions[$row['decision_key']]))continue;
        try{$fresh=vp3_ob1_recheck_v4($db,$user,$binding,$row,$now);}
        catch(RuntimeException $error){
            if($error->getCode()!==503)throw $error;
            $db->prepare('UPDATE vp3_ob1_decisions_v4 SET checked_epoch=?,due_epoch=?,reason=? WHERE decision_key=?')
                ->execute([$now,$now+60,'verification_pending',$row['decision_key']]);
            continue;
        }
        if(!$fresh)vp3_ob1_withdraw_v4($db,$row,'evidence_changed',$now);
        else $decisions[$fresh['key']]=$fresh;
    }
    $handled=[];
    foreach($decisions as $decision){
        if(vp3_ob1_save_v4($db,$decision,$deliver,$now))$handled+=$decision['sources'];
    }
    return $handled;
}
/** Never create a conversation. Even the active initiative must point at the protected feed. */
function vp3_ob1_target_v4(PDO $db,array $event):bool
{
    require_once __DIR__.'/main-feed-v1.php';
    $main=vp3_main_feed_v1($db,(int)$event['owner_id'],false);
    return $main!==null&&$main['agent_id']===(int)$event['agent_id']&&$main['conversation_id']===(int)$event['chat_id'];
}

function vp3_ob1_advice_v4(int $minutes,string $callback,string $when=''):string
{
    $text='Check whether the venue update applies to your '.($when!==''?$when.' ':'').'appointment. ';
    $text.=$minutes===0?'It is almost time to leave to allow for travel and setup. Can you confirm the location before you go?'
        :'Allowing for travel and the open setup task, you could finish '.$minutes.' minute'.($minutes===1?'':'s')
            .' late. Could someone start setup while you travel?';
    if($callback==='choose_time')$text.=' A scheduled callback overlaps this window. Choose a new call time if needed.';
    if($callback==='unconfirmed')$text.=' A callback in this window has no confirmed outcome. Check its status before calling again.';
    return $text.' Sources · Tasks & Lists, Planning & Scheduling, Gmail'.($callback==='none'?'':', Operator').'.';
}

function vp3_ob1_deliver_v4(PDO $db,array $event,array $scope):array
{
    $owner=$scope['user'];
    $binding=vp3_initiative_policy_v1($owner,(int)$event['agent_id']);
    $row=vp3_ob1_decision_v4($db,vp3_role_scope_v3($owner,$binding),$event['source_key']);
    $now=time();
    if(!$row||$row['disposition']!=='pending')return ['superseded',0];
    if(!vp3_ob1_target_v4($db,$event))throw new RuntimeException('Waiting for the original private Main Feed.',503);
    $fresh=vp3_ob1_recheck_v4($db,$owner,$binding,$row,$now);
    if(!$fresh||!$fresh['urgent']){
        vp3_ob1_withdraw_v4($db,$row,'evidence_changed',$now);
        return ['superseded',0];
    }
    // The outbox and the decision change together, under the private conversation lock.
    $q=$db->prepare("UPDATE vp3_ob1_decisions_v4 SET disposition='posted',checked_epoch=?,late_minutes=?
        WHERE decision_key=? AND disposition='pending'");
    $q->execute([$now,$fresh['window']['late'],$row['decision_key']]);
    if($q->rowCount()!==1)return ['superseded',0];
    // Keep the display facts as delivered. An ongoing review can revise the
    // delay estimate, and the short-lived decision record is later purged.
    $display=['kind'=>'ob1_schedule_v1','start'=>$fresh['window']['start'],'zone'=>$fresh['window']['zone'],
        'minutes'=>$fresh['window']['late'],'callback'=>$fresh['callback'],'role_revision'=>$fresh['role_revision']];
    return ['posted',vp3_specialist_event_chat_v1($db,$event,'A time-sensitive schedule adjustment is available.',$display)];
}

/** Read-only presentation. Never perform a mailbox scan or a calendar sweep on Chat load. */
function vp3_ob1_history_v4(PDO $db,array $event,array $user):string
{
    return vp3_ob1_advice_current_v4($db,$event,$user,false)??'The earlier schedule suggestion is no longer current.';
}

function vp3_ob1_advice_current_v4(PDO $db,array $event,array $user,bool $compact):?string
{
    $scope=[(int)$user['id'],(int)$event['agent_id'],(int)$event['chat_id'],$event['policy_revision']];
    $row=vp3_ob1_decision_v4($db,$scope,$event['source_key']);
    if(!$row||$row['disposition']!=='posted'||$row['reason']!=='setup_at_risk'||(int)$row['expiry_epoch']<=time()
        ||!vp3_ob1_target_v4($db,$event))return null;
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $access=vp3_specialist_cycle_access_v1($db,$user);
    $roles=['tasks','planning','gmail'];
    if($row['callback_state']!=='none')$roles[]='operator';
    foreach($roles as $id)if(empty($access[$id]['allowed']))return null;
    $when=(new DateTimeImmutable('@'.$row['expiry_epoch']))->setTimezone(new DateTimeZone($row['event_timezone']))->format('D M j, g:i A T');
    if($compact){
        $action=match($row['callback_state']){
            'choose_time'=>'A callback overlaps. Can you reschedule it?',
            'unconfirmed'=>'Check the callback status before calling again.',
            default=>'Can someone start setup while you travel?',
        };
        if((int)$row['late_minutes']===0)return 'Check the venue change for '.$when.'. Allow time for travel and setup. '.$action;
        return 'Check the venue change for '.$when.'. Setup could finish '.(int)$row['late_minutes'].' min late. '.$action;
    }
    return vp3_ob1_advice_v4((int)$row['late_minutes'],$row['callback_state'],$when);
}

/**
 * Display-only fallback after the exact posted event and private Chat have
 * been checked. A withdrawn recommendation must never become live advice.
 * Reconstruct only the bounded schedule template, never the source text.
 */
function vp3_ob1_archived_advice_v4(PDO $db,array $event,array $user):?string
{
    if(($event['state']??null)!=='posted'||($event['kind']??null)!=='ob1_adjustment'
        ||($event['specialist']??null)!=='ob1'||(int)$event['message_id']<1
        ||(int)$event['owner_id']!==(int)$user['id']||!vp3_ob1_target_v4($db,$event))return null;
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    require_once __DIR__.'/agent-role-continuity-v3.php';
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $scope=vp3_owner_event_scope_v6($event);
    $row=vp3_ob1_decision_v4($db,$scope,$event['source_key']);
    if(!$row||!in_array($row['disposition'],['posted','withdrawn'],true)
        ||!in_array($row['reason'],['setup_at_risk','evidence_changed'],true)
        ||!in_array($row['callback_state'],['none','choose_time','unconfirmed'],true)
        ||(int)$row['late_minutes']<0||(int)$row['late_minutes']>1440||(int)$row['expiry_epoch']<1)return null;
    $sources=json_decode($row['sources_json'],true,8);
    if(!is_array($sources)||count($sources)!==3
        ||vp3_role_hash_v3([$scope,$sources,$row['authority']])!==$event['source_key'])return null;
    if(vp3_owner_ready_v6($db)){
        $receipt=vp3_owner_lookup_v6($db,$scope,vp3_owner_event_id_v6($event));
        if(!$receipt||(int)$receipt['message_id']!==(int)$event['message_id']
            ||$receipt['report_id']!==$event['source_key']||$receipt['authority']!==$row['authority'])return null;
    }
    $epochs=vp3_ob1_history_roles_v4($db,$user,$row['callback_state']);
    if(!$epochs||($row['callback_state']==='none'&&vp3_role_hash_v3([$epochs,null])!==$row['authority']))return null;
    try{$when=(new DateTimeImmutable('@'.$row['expiry_epoch']))->setTimezone(new DateTimeZone($row['event_timezone']))->format('D M j, g:i A T');}
    catch(Exception){return null;}
    return vp3_ob1_advice_v4((int)$row['late_minutes'],$row['callback_state'],$when);
}

/** Recheck each contributor, including Operator only for a callback. */
function vp3_ob1_history_roles_v4(PDO $db,array $user,string $callback):?array
{
    require_once __DIR__.'/agent-role-continuity-v3.php';
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $access=vp3_specialist_cycle_access_v1($db,$user);
    $epochs=['ob1'=>vp3_role_epoch_v3($user,'ob1')];
    $ids=['tasks','planning','gmail'];
    if($callback!=='none')$ids[]='operator';
    foreach($ids as $id){
        if(empty($access[$id]['allowed'])||($access[$id]['activity_mode']??null)!=='proactive')return null;
        $epochs[$id]=vp3_role_epoch_v3($user,$id,$access[$id]);
    }
    return $epochs;
}

/** Chat display only. The caller checks the posted message and private policy
 * before opening the copy. Never store or return raw email, event or call data. */
function vp3_ob1_saved_advice_v4(PDO $db,array $event,array $user,array $context):?string
{
    if(($event['state']??null)!=='posted'||($event['kind']??null)!=='ob1_adjustment'
        ||($event['specialist']??null)!=='ob1'||(int)$event['message_id']<1
        ||(int)$event['owner_id']!==(int)$user['id']||($context['source']??null)!=='specialist_event_v1'
        ||($context['specialist_event_id']??null)!==(int)$event['id']||!vp3_ob1_target_v4($db,$event))return null;
    $copy=vp3_specialist_read_copy_v1($event,$context);
    if(($copy['kind']??null)!=='ob1_schedule_v1'||!is_int($copy['minutes']??null)||$copy['minutes']<0||$copy['minutes']>1440
        ||!is_int($copy['start']??null)||$copy['start']<1||!is_string($copy['zone']??null)
        ||!in_array($copy['callback']??null,['none','choose_time','unconfirmed'],true))return null;
    $epochs=vp3_ob1_history_roles_v4($db,$user,$copy['callback']);
    if(!$epochs||($copy['role_revision']??null)!==vp3_role_hash_v3($epochs))return null;
    try{$when=(new DateTimeImmutable('@'.$copy['start']))->setTimezone(new DateTimeZone($copy['zone']))->format('D M j, g:i A T');}
    catch(Exception){return null;}
    return vp3_ob1_advice_v4($copy['minutes'],$copy['callback'],$when);
}
