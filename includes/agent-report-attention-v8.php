<?php
declare(strict_types=1);

require_once __DIR__.'/agent-finding-engagement-v1.php';

/** One disposition per accepted, scoped owner decision. The journal holds the
 * evidence revision, grant, planning run and receipt. No private prose here. */
function vp3_attention_install_v8(PDO $db):void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_report_attention_v8 (
        decision_id CHAR(64) PRIMARY KEY, disposition VARCHAR(24) NOT NULL,
        basis VARCHAR(40) NOT NULL, reviewed_epoch BIGINT NOT NULL,
        eligible_epoch BIGINT NOT NULL, due_epoch BIGINT NOT NULL,
        deadline_epoch BIGINT NOT NULL, earlier_message BIGINT NOT NULL DEFAULT 0)");
    schema_metadata_ensure_index($db,'vp3_report_attention_v8','attention_due_v8',['due_epoch','decision_id']);
}

function vp3_attention_ready_v8(PDO $db):bool
{
    return schema_metadata_table_exists($db,'vp3_report_attention_v8')
        &&schema_metadata_column_exists($db,'vp3_report_attention_v8','due_epoch');
}

/** Only pass facts from a current server reader. Never score provider text,
 * urgency flags from generated plans or the number of quiet minutes. */
function vp3_attention_priority_v8(string $role,bool $permitted,bool $verified,bool $material,
    bool $changed,int $deadline,int $now,string $preference=''):string
{
    require_once __DIR__.'/agent-specialist-catalog-v1.php';
    if(!$permitted||($role!=='ob1'&&!isset(vp3_specialist_catalog_v1()[$role])))return 'revoked';
    if(!$verified)return 'unverified';
    if(!$material)return 'routine';
    if($deadline>0&&$deadline<=$now)return 'elapsed';
    if(!$changed)return 'unchanged';
    if($preference!==''&&!in_array($preference,['high','critical'],true))return 'owner_priority';
    if(!$deadline||$deadline>$now+3600)return 'monitor';
    return $deadline<=$now+600?'critical':'high';
}

/**
 * Use the native coordination reader's current facts and route. The caller
 * has already checked the assignment and feedback. A model-supplied label
 * never suffices for an exception to normal question spacing.
 */
function vp3_attention_coordination_v8(PDO $db,?array $user,array $goal,array $output,array $evidence,int $now):bool
{
    $primary=$goal['primary']??'';
    $fact=$evidence[$primary]??[];
    $route=$goal['coordination_route']??[];
    if(!$user||($goal['coordination_priority']??null)!=='high'
        ||!in_array($route['action']??null,['ask','report'],true)
        ||!in_array($fact['priority']??null,['high','critical'],true)
        ||empty($fact['revision'])||($output['evidence_revisions'][$primary]??null)!==$fact['revision']
        ||($goal['sources'][$primary]??null)!==$fact['revision'])return false;
    $role=$fact['specialist']??$route['specialist']??'ob1';
    if(!is_string($role)||($route['specialist']??$role)!==$role)return false;
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    require_once __DIR__.'/agent-decision-priority-v1.php';
    if($role!=='ob1'&&(!isset(vp3_specialist_catalog_v1()[$role])
        ||empty(vp3_specialist_runtime_access_v1($db,$user,$role,true)['allowed'])))return false;
    $decision=vp3_decision_evidence_v1(['goal'=>$goal,'evidence'=>$evidence,
        'result'=>['initiative_tool_result'=>['output'=>$output]]],$output['question']);
    $deadline=$decision['due']??0;
    // A present verified conflict can be urgent without a future due date.
    if(!$deadline)return $decision['conflict']||$fact['priority']==='critical';
    $rank=vp3_attention_priority_v8($role,true,true,true,true,$deadline,$now);
    return in_array($rank,['critical','high'],true);
}

/** Native adapters opt into a specific consequence. A deadline or a title
 * on its own does not turn a private report into an invitation to publish. */
function vp3_attention_facts_v8(array $item):array
{
    $capture=in_array($item['specialist']??null,['production','video'],true)
        &&($item['source_kind']??null)==='production_capture'
        &&($item['private_review']??null)===true&&($item['state']??null)==='ready'
        &&in_array($item['capture_state']??null,['draft','unassigned'],true)
        &&is_string($item['shot_key']??null)&&preg_match('/^[a-f0-9]{64}$/D',$item['shot_key']);
    return [$capture,$capture?max(0,(int)($item['due_epoch']??0)):0];
}

/** Use one of OB1's two slots for the nearest new verified deadline.
 * Keep the other slot in durable arrival order. A second specialist seeing
 * the same capture must not put a previously posted choice back in front. */
function vp3_attention_first_v8(PDO $db,array $scope,array $keys,array $native,int $now):?string
{
    $candidates=[];
    foreach($keys as $key){
        $item=$native[$key];
        [$choice,$deadline]=vp3_attention_facts_v8($item);
        if(!$choice||$deadline<=$now||$deadline>$now+3600||empty($item['source_revision']))continue;
        $topic=vp3_role_hash_v3([$scope,'capture','report',$item['shot_key']]);
        $candidates[$key]=[$topic,$deadline];
    }
    if(!$candidates||!vp3_attention_ready_v8($db))return null;
    $topics=array_values(array_unique(array_column($candidates,0)));
    $slots=implode(',',array_fill(0,count($topics),'?'));
    $posted=$db->prepare("SELECT d.topic,a.deadline_epoch FROM vp3_owner_decisions_v6 d
        JOIN vp3_report_attention_v8 a ON a.decision_id=d.decision_id
        WHERE d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=?
        AND d.message_id>0 AND d.expiry_epoch>? AND d.topic IN ($slots)
        ORDER BY d.changed_epoch DESC,d.message_id DESC");
    $posted->execute([...$scope,$now,...$topics]);
    $seen=[];
    foreach($posted as $row)$seen[$row['topic']]??=(int)$row['deadline_epoch'];
    $first=null;
    foreach($candidates as $key=>[$topic,$deadline]){
        if(($seen[$topic]??0)===$deadline)continue;
        if($first===null||$deadline<$candidates[$first][1])$first=$key;
    }
    return $first;
}

function vp3_attention_busy_v8(PDO $db,array $user,int $conversation,bool $askingQuestion=false,?array &$observation=null):bool
{
    $observation=null;
    if(!schema_metadata_table_exists($db,'agent_activity_state'))return false;
    $presence=vp3_initiative_presence_v1($db,$user,$conversation,true,$observation);
    // A background tab can keep reporting a saved textarea for hours. It
    // cannot be actively typing. Keep drafts intact, and keep protecting a
    // foreground draft or an unfinished request / voice turn in either tab.
    // Apply this only to new questions. Existing alert paths are unchanged.
    if($askingQuestion&&$presence==='not_visible'&&($observation['chat_focused']??true)===false
        &&in_array($observation['busy_reason']??null,['draft','typed_draft','restored_draft'],true))return false;
    // Let the current spoken reply finish before asking a new question.
    // Existing reports and alert deliveries keep their own timing.
    if($askingQuestion&&($observation['busy_reason']??null)==='voice_playback')return true;
    return in_array($observation['busy_reason']??null,
        ['draft','typed_draft','restored_draft','voice_preview','voice_turn','chat_request'],true);
}

function vp3_attention_previous_v8(PDO $db,array $scope,array $row,int $now):?array
{
    $prior=$db->prepare("SELECT d.message_id,a.deadline_epoch FROM vp3_owner_decisions_v6 d
        JOIN vp3_report_attention_v8 a ON a.decision_id=d.decision_id
        WHERE d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=?
        AND d.topic=? AND d.decision_id<>? AND d.message_id>0 AND d.expiry_epoch>?
        ORDER BY d.changed_epoch DESC,d.message_id DESC LIMIT 1");
    $prior->execute([...$scope,$row['topic'],$row['decision_id'],$now]);
    return $prior->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_attention_decide_v8(PDO $db,array $scope,array $item,string $key,int $now):void
{
    if(!vp3_attention_ready_v8($db))return;
    $row=vp3_owner_lookup_v6($db,$scope,$key);
    if(!$row||$row['kind']!=='report'||$row['message_id']||$row['expiry_epoch']<=$now)return;
    $query=$db->prepare('SELECT * FROM vp3_report_attention_v8 WHERE decision_id=?');
    $query->execute([$key]);
    $previous=$query->fetch(PDO::FETCH_ASSOC);
    if($previous&&!$previous['due_epoch'])return;
    [$choice,$deadline]=vp3_attention_facts_v8($item);
    $finding=!$choice&&vp3_engagement_prompt_v1($item,$now)!==null;
    if($previous&&$previous['due_epoch']>$now&&(!$finding||$previous['disposition']!=='private'))return;
    $earlier=$choice?vp3_attention_previous_v8($db,$scope,$row,$now):null;
    $priority=vp3_attention_priority_v8($row['role_id'],true,!empty($item['source_revision']),$choice,
        !$earlier||(int)$earlier['deadline_epoch']!==$deadline,$deadline,$now,$row['owner_priority']);
    $disposition='private';
    $basis=$choice?$priority:$row['reason'];
    $due=$now+21600;
    $eligible=0;
    if($choice&&$deadline>$now+3600)$due=min($due,$deadline-3600);
    if(in_array($priority,['high','critical'],true)){
        $eligible=max((int)$row['created_epoch'],$deadline-3600);
        $disposition='pending';
        $basis='capture_deadline';
        $due=0;
        $db->prepare('UPDATE vp3_owner_decisions_v6 SET importance=? WHERE decision_id=? AND message_id=0')
            ->execute([$priority,$key]);
        require_once __DIR__.'/specialist-events-v1.php';
        if(schema_metadata_table_exists($db,'vp3_specialist_events_v1')){
            vp3_specialist_event_record_v1($db,$scope[0],$row['role_id'],'report_decision',$row['report_id'],
                $row['report_id'],['agent'=>$scope[1],'chat'=>$scope[2],'revision'=>$scope[3]]);
        }else{
            $disposition='held';$basis='delivery_unavailable';$due=$now+60;
        }
    }
    if($finding
        &&vp3_engagement_receipt_v1($db,$scope,$row,$now)===vp3_role_hash_v3($item)){
        require_once __DIR__.'/specialist-events-v1.php';
        if(schema_metadata_table_exists($db,'vp3_specialist_events_v1')){
            $disposition='pending';$basis='review_finding';$eligible=$now;$due=0;
            vp3_specialist_event_record_v1($db,$scope[0],$row['role_id'],'review_finding',$row['report_id'],
                $row['report_id'],['agent'=>$scope[1],'chat'=>$scope[2],'revision'=>$scope[3]]);
        }else{
            $disposition='held';$basis='delivery_unavailable';$due=$now+60;
        }
    }
    if($disposition==='pending'){
        require_once __DIR__.'/agent-finding-proof-v9.php';
        vp3_finding_pin_v9($db,$scope,$row,$item,$now);
    }
    if($due>=(int)$row['expiry_epoch'])$due=(int)$row['expiry_epoch'];
    if($previous&&defined('STONEFELLOW_ROOT')&&is_file(__DIR__.'/ddd-windows-v10.php')){
        require_once __DIR__.'/ddd-windows-v10.php';
        vp3_ddd_prior_hold_v14($scope,$key,$previous);
    }
    $args=[$disposition,$basis,$now,$eligible,$due,$deadline,(int)($earlier['message_id']??0),$key];
    if($previous)$db->prepare('UPDATE vp3_report_attention_v8 SET disposition=?,basis=?,reviewed_epoch=?,
        eligible_epoch=?,due_epoch=?,deadline_epoch=?,earlier_message=? WHERE decision_id=?')->execute($args);
    else $db->prepare('INSERT INTO vp3_report_attention_v8
        (disposition,basis,reviewed_epoch,eligible_epoch,due_epoch,deadline_epoch,earlier_message,decision_id)
        VALUES(?,?,?,?,?,?,?,?)')->execute($args);
}

/** A timed review does not require another planning slot. Limited coverage
 * cannot be used as proof of disappearance or permission to send. */
function vp3_attention_revisit_v8(PDO $db,array $scope,array $live,array $native,int $now):void
{
    if(!vp3_attention_ready_v8($db))return;
    // Reconsider previously private decisions on their next verified read,
    // without waiting out a six-hour timer or rescanning retired evidence.
    $eligible=[];
    foreach($live as $digest=>$entry){
        $item=$native[$digest]??null;
        if($item&&!vp3_attention_facts_v8($item)[0]&&vp3_engagement_prompt_v1($item,$now)!==null)$eligible[]=$entry;
        if(count($eligible)>=96)break;
    }
    $slots=implode(',',array_fill(0,count($eligible),'?'));
    $early=$eligible?" OR (a.disposition='private' AND j.ob1_epoch>0 AND d.report_id IN ($slots))":'';
    $q=$db->prepare("SELECT d.decision_id,d.report_id,j.evidence,j.status,j.superseded_by,a.reviewed_epoch,a.disposition
        FROM vp3_owner_decisions_v6 d JOIN vp3_report_attention_v8 a ON d.decision_id=a.decision_id
        JOIN vp3_role_journal_v3 j ON j.entry_key=d.report_id AND j.authority=d.authority
        WHERE d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=?
        AND d.kind='report' AND d.message_id=0 AND a.due_epoch>0 AND (a.due_epoch<=? $early) AND d.expiry_epoch>?
        ORDER BY a.due_epoch,d.decision_id LIMIT 8");
    $q->execute([...$scope,$now,...$eligible,$now]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $digest=$row['evidence'];
        if(($live[$digest]??null)===$row['report_id']&&$row['status']==='verified'&&!$row['superseded_by']){
            vp3_attention_decide_v8($db,$scope,$native[$digest],$row['decision_id'],$now);
            continue;
        }
        if(defined('STONEFELLOW_ROOT')&&is_file(__DIR__.'/ddd-windows-v10.php')){
            require_once __DIR__.'/ddd-windows-v10.php';
            vp3_ddd_prior_hold_v14($scope,$row['decision_id'],$row);
        }
        $withdraw=$row['status']==='withdrawn'||!empty($row['superseded_by']);
        $db->prepare('UPDATE vp3_report_attention_v8 SET disposition=?,basis=?,reviewed_epoch=?,due_epoch=? WHERE decision_id=?')
            ->execute([$withdraw?'withdrawn':'held',$withdraw?'source_changed':'awaiting_evidence',$now,
                $withdraw?0:$now+60,$row['decision_id']]);
    }
}

/** Reopen the native inspection at the exact grant, agent, conversation,
 * report revision and deadline. Never use the subject or the brief in Chat. */
function vp3_attention_text_v8(PDO $db,array $event,array $user,int $now,?array &$display=null,bool $delivering=false):?string
{
    $display=null;
    if(!vp3_attention_ready_v8($db)||!in_array($event['specialist'],['production','video'],true))return null;
    require_once __DIR__.'/agent-specialist-creative-v5.php';
    require_once __DIR__.'/agent-role-continuity-v3.php';
    $scope=vp3_owner_event_scope_v6($event);
    $key=vp3_owner_event_id_v6($event);
    $row=vp3_owner_lookup_v6($db,$scope,$key);
    if(!$row||$row['expiry_epoch']<=$now||$row['role_id']!==$event['specialist']
        ||(int)$row['message_id']!==(int)$event['message_id']||$scope[0]!== (int)$user['id'])return null;
    $q=$db->prepare("SELECT j.evidence,a.deadline_epoch FROM vp3_role_journal_v3 j
        JOIN vp3_report_attention_v8 a ON a.decision_id=?
        WHERE j.entry_key=? AND j.kind='report' AND j.status='verified' AND j.authority=? AND j.ob1_epoch>0
        AND j.superseded_by IS NULL AND j.expiry_epoch>? AND a.disposition IN ('pending','posted')");
    $q->execute([$key,$row['report_id'],$row['authority'],$now]);
    $receipt=$q->fetch(PDO::FETCH_ASSOC);
    if(!$receipt||$receipt['deadline_epoch']<=$now)return null;
    $prior=vp3_attention_previous_v8($db,$scope,$row,$now);
    if($prior&&(!$row['message_id']||(int)$prior['message_id']>(int)$row['message_id'])
        &&(int)$prior['deadline_epoch']===(int)$receipt['deadline_epoch'])return null;
    $policy=vp3_initiative_policy_v1($user,$scope[1]);
    if(empty($policy['enabled'])||vp3_role_scope_v3($user,$policy)!==$scope)return null;
    $access=vp3_specialist_runtime_access_v1($db,$user,$row['role_id'],true);
    if(empty($access['allowed'])||vp3_role_epoch_v3($user,$row['role_id'],$access)!==$row['authority'])return null;
    if($delivering&&!$row['message_id']){
        require_once __DIR__.'/agent-finding-proof-v9.php';
        $item=vp3_finding_source_v9($db,$user,$policy,$row,$receipt['evidence'],$now,true);
        if(!$item)return null;
    }else{
        // Preserve the existing read-only alert, voice and history checks.
        $coverage=[];
        $reports=vp3_creative_decisions_v5(vp3_creative_reports_v5($db,$user,$policy,$coverage));
        $item=$reports[$receipt['evidence']]??null;
        if(!$item){
            if(in_array('unavailable',$coverage,true))throw new RuntimeException('Waiting for current capture proof.',503);
            return null;
        }
    }
    [$choice,$deadline]=vp3_attention_facts_v8($item);
    if(!$choice||$deadline!==(int)$receipt['deadline_epoch']||$deadline>$now+3600)return null;
    $display=['deadline'=>$deadline,'authority'=>$row['authority']];
    return vp3_attention_capture_text_v8($deadline);
}

function vp3_attention_capture_text_v8(int $deadline):string
{
    return 'A production shot is still unassigned and is due '.gmdate('M j, H:i \U\T\C',$deadline)
        .'. Would you like to review who can take it?';
}

/** Rebuild a posted deadline for owner history only. No subject, action or live task lookup. */
function vp3_attention_archived_text_v8(PDO $db,array $event,array $user,array $context=[]):?string
{
    if(($event['state']??null)!=='posted'||($event['kind']??null)!=='report_decision'
        ||!in_array($event['specialist']??null,['production','video'],true)||(int)$event['message_id']<1
        ||(int)$event['owner_id']!==(int)$user['id']||!vp3_attention_ready_v8($db))return null;
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    require_once __DIR__.'/agent-role-continuity-v3.php';
    // A new post can outlive the short-lived review and journal. The
    // private display caller has already bound this event to its message.
    if(array_key_exists('specialist_copy_v1',$context)){
        $copy=vp3_specialist_read_copy_v1($event,$context);
        $access=vp3_specialist_runtime_access_v1($db,$user,$event['specialist'],true);
        if(!is_int($copy['deadline']??null)||$copy['deadline']<1||empty($access['allowed'])
            ||vp3_role_epoch_v3($user,$event['specialist'],$access)!==($copy['authority']??null))return null;
        return vp3_attention_capture_text_v8($copy['deadline']);
    }
    $scope=vp3_owner_event_scope_v6($event);
    $key=vp3_owner_event_id_v6($event);
    $row=vp3_owner_lookup_v6($db,$scope,$key);
    if(!$row||$row['role_id']!==$event['specialist']||$row['kind']!=='report'
        ||$row['report_id']!==$event['source_key']||(int)$row['message_id']!==(int)$event['message_id'])return null;
    $access=vp3_specialist_runtime_access_v1($db,$user,$row['role_id'],true);
    if(empty($access['allowed'])||vp3_role_epoch_v3($user,$row['role_id'],$access)!==$row['authority'])return null;
    $q=$db->prepare("SELECT a.deadline_epoch,m.message FROM vp3_report_attention_v8 a
        JOIN chat_messages m ON m.id=? AND m.conversation_id=? AND m.role='assistant' AND m.user_id IS NULL
        WHERE a.decision_id=? AND a.disposition='posted' AND a.basis='capture_deadline'");
    $q->execute([$event['message_id'],$scope[2],$key]);
    $receipt=$q->fetch(PDO::FETCH_ASSOC);
    if(!$receipt||(int)$receipt['deadline_epoch']<1)return null;
    $text=vp3_attention_capture_text_v8((int)$receipt['deadline_epoch']);
    return $text===$receipt['message']?$text:null;
}
