<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-journal-v3.php';
require_once __DIR__.'/agent-report-attention-v8.php';
require_once __DIR__.'/agent-owner-channels-v8.php';
require_once __DIR__.'/agent-owner-evidence-v8.php';

/** A projection of decisions, never another job queue. The original report,
 * outbox, Chat and delivery receipts remain authoritative. No free text. */
function vp3_owner_install_v6(PDO $db):void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_owner_decisions_v6 (
        decision_id CHAR(64) PRIMARY KEY,owner_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,chat_id BIGINT NOT NULL,
        policy_revision CHAR(32) NOT NULL,role_id VARCHAR(48) NOT NULL,kind VARCHAR(20) NOT NULL,
        report_id CHAR(64) NOT NULL,topic CHAR(64) NOT NULL,authority CHAR(64) NOT NULL,
        reason VARCHAR(40) NOT NULL,importance VARCHAR(16) NOT NULL,owner_priority VARCHAR(16) NOT NULL DEFAULT '',
        response VARCHAR(16) NOT NULL DEFAULT 'suggested',outcome VARCHAR(16) NOT NULL DEFAULT 'unknown',
        version_no BIGINT NOT NULL DEFAULT 1,snooze_until BIGINT NOT NULL DEFAULT 0,
        run_id BIGINT NOT NULL DEFAULT 0,message_id BIGINT NOT NULL DEFAULT 0,
        created_epoch BIGINT NOT NULL,changed_epoch BIGINT NOT NULL,expiry_epoch BIGINT NOT NULL)");
    foreach(['recent'=>['changed_epoch','decision_id'],'topic'=>['topic','changed_epoch'],'post'=>['message_id']] as $name=>$columns)
        schema_metadata_ensure_index($db,'vp3_owner_decisions_v6','owner_'.$name.'_v6',
            ['owner_id','agent_id','chat_id','policy_revision',...$columns]);
    schema_metadata_ensure_index($db,'vp3_owner_decisions_v6','owner_expiry_v6',['expiry_epoch','decision_id']);
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_owner_feedback_v6 (
        decision_id CHAR(64) NOT NULL,version_no BIGINT NOT NULL,action_name VARCHAR(20) NOT NULL,
        observed_epoch BIGINT NOT NULL,until_epoch BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(decision_id,version_no))");
    vp3_owner_evidence_install_v8($db);
    vp3_attention_install_v8($db);
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_owner_quiet_v6 (
        owner_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,chat_id BIGINT NOT NULL,policy_revision CHAR(32) NOT NULL,
        start_minute INT NOT NULL,end_minute INT NOT NULL,zone_name VARCHAR(64) NOT NULL,version_no BIGINT NOT NULL,
        PRIMARY KEY(owner_id,agent_id,chat_id,policy_revision))");
}

function vp3_owner_ready_v6(PDO $db):bool
{
    return schema_metadata_table_exists($db,'vp3_owner_decisions_v6')&&schema_metadata_column_exists($db,'vp3_owner_decisions_v6','expiry_epoch')
        &&schema_metadata_table_exists($db,'vp3_owner_feedback_v6')&&schema_metadata_table_exists($db,'vp3_owner_quiet_v6');
}

function vp3_owner_importance_v6(string $value):string
{
    return match($value){
        'normal','medium'=>'medium','critical','high','low','informational'=>$value,default=>'informational'
    };
}

function vp3_owner_key_v6(array $scope,string $role,string $kind,string $report):string
{
    return vp3_role_hash_v3(['owner-v6',$scope,$role,$kind,$report]);
}

/** Use the exact verified handoff or native occurrence. Replaying a receipt
 * must never renew its age, replace an owner choice or grant another post. */
function vp3_owner_record_v6(PDO $db,array $scope,string $role,string $kind,string $report,string $topic,
    string $authority,string $reason,string $priority,int $now,int $expires,int $run=0,bool $sharedCapture=false,array $sources=[],?string $primary=null):string
{
    $key=vp3_owner_key_v6($scope,$role,$kind,$report);
    if(!vp3_owner_ready_v6($db))return $key;
    if(!preg_match('/^[a-z0-9-]{1,48}$/D',$role)||!preg_match('/^[a-z_]{1,40}$/D',$reason)
        ||!preg_match('/^[a-f0-9]{64}$/D',$report)||!preg_match('/^[a-f0-9]{64}$/D',$authority))
        throw new InvalidArgumentException('Invalid owner decision.');
    $suffix=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ON DUPLICATE KEY UPDATE decision_id=decision_id'
        :' ON CONFLICT(decision_id) DO NOTHING';
    $db->prepare('INSERT INTO vp3_owner_decisions_v6
        (decision_id,owner_id,agent_id,chat_id,policy_revision,role_id,kind,report_id,topic,authority,
        reason,importance,created_epoch,changed_epoch,expiry_epoch,run_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'.$suffix)
        ->execute([$key,...$scope,$role,$kind,$report,vp3_role_hash_v3([$scope,$sharedCapture?'capture':$role,$kind,$topic]),$authority,
            $reason,$priority==='normal'?'normal':vp3_owner_importance_v6($priority),$now,$now,$expires,$run]);
    vp3_owner_link_evidence_v8($db,$scope,$key,$sources,$primary);
    return $key;
}

function vp3_owner_lookup_v6(PDO $db,array $scope,string $key):?array
{
    $q=$db->prepare('SELECT * FROM vp3_owner_decisions_v6 WHERE '.VP3_ROLE_WHERE_V3.' AND decision_id=?');
    $q->execute([...$scope,$key]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_owner_message_v6(PDO $db,array $scope,string $key,int $message):void
{
    if($message<1||!vp3_owner_ready_v6($db))return;
    $q=$db->prepare('UPDATE vp3_owner_decisions_v6 SET message_id=?,changed_epoch=? WHERE '.VP3_ROLE_WHERE_V3.'
        AND decision_id=? AND message_id=0');
    $q->execute([$message,time(),...$scope,$key]);
    if(!$q->rowCount()&&(int)(vp3_owner_lookup_v6($db,$scope,$key)['message_id']??0)!==$message)
        throw new RuntimeException('Decision already linked to a different message.',409);
}

/** Report review is private by default. A report cannot authorize an alert.
 * The reason vocabulary is closed even if a provider sent extra fields. */
function vp3_owner_reviewed_v6(PDO $db,array $user,array $policy,array $selected,array $native,int $run,int $now):void
{
    if(!$selected||!vp3_owner_ready_v6($db))return;
    $scope=vp3_role_scope_v3($user,$policy);
    $verify=$db->prepare("SELECT role_id,authority,expiry_epoch FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND kind='report' AND status='verified' AND entry_key=? AND evidence=? AND ob1_epoch>0 AND run_id=?
        AND superseded_by IS NULL AND expiry_epoch>?");
    foreach($selected as $digest=>$entry){
        $item=$native[$digest]??null;
        if(!$item)continue;
        $verify->execute([...$scope,$entry,$digest,$run,$now]);
        $row=$verify->fetch(PDO::FETCH_ASSOC);
        if(!$row||$row['role_id']!==vp3_role_report_id_v3($item))continue;
        $observation=$item['observed']??'';
        $reason=match(true){
            !empty($item['customer_decision'])=>'buyer_followup',
            !empty($item['latest_completed_scan']['important'])=>'inbox_priority',
            in_array($observation,['open_ticket_exception','simulation_fault','component_conflict','closed_day_sales_only',
                'recent_authorized_zone_entry','saved_option_only','provisional_camera_signal','authorized_reference_only'],true)=>$observation,
            !empty($item['delivery_review'])=>'review_proof',
            !empty($item['private_review'])=>'creative_review',
            default=>'private_review'
        };
        $priority=match($reason){
            'buyer_followup','open_ticket_exception','component_conflict','simulation_fault','review_proof','creative_review'=>'normal',
            'saved_option_only'=>'low',default=>'informational'
        };
        $topic=$item['shot_key']??$item['case_ref']??$item['case_key']??$item['source_ref']??$entry;
        $key=vp3_owner_record_v6($db,$scope,$row['role_id'],'report',$entry,is_string($topic)?$topic:$entry,
            $row['authority'],$reason,$priority,$now,(int)$row['expiry_epoch'],$run,vp3_attention_facts_v8($item)[0]);
        $ref=$item['source_ref']??$item['shot_key']??$item['case_ref']??$item['case_key']??null;
        if(is_string($ref))vp3_owner_link_evidence_v8($db,$scope,$key,[$ref=>$item['source_revision']??null],$ref);
        vp3_attention_decide_v8($db,$scope,$item,$key,$now);
    }
}

function vp3_owner_quiet_v6(PDO $db,array $scope,int $at):array
{
    $q=$db->prepare('SELECT start_minute,end_minute,zone_name,version_no FROM vp3_owner_quiet_v6 WHERE '.VP3_ROLE_WHERE_V3);
    $q->execute($scope);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return ['active'=>false,'version'=>0,'start'=>'','end'=>'','timezone'=>''];
    $from=(int)$row['start_minute'];$to=(int)$row['end_minute'];
    $time=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone($row['zone_name']));
    $minute=(int)$time->format('G')*60+(int)$time->format('i');
    $active=$from<$to?$minute>=$from&&$minute<$to:($from>$to&&($minute>=$from||$minute<$to));
    $clock=static fn(int $m)=>sprintf('%02d:%02d',intdiv($m,60),$m%60);
    return ['active'=>$active,'version'=>(int)$row['version_no'],'start'=>$from===$to?'':$clock($from),
        'end'=>$from===$to?'':$clock($to),'timezone'=>$row['zone_name']];
}

function vp3_owner_hold_v6(array $row,int $now):string
{
    if((int)$row['expiry_epoch']<=$now)return 'expired';
    if(in_array($row['response'],['declined','dismissed','accepted','corrected','performed'],true))return $row['response'];
    if($row['outcome']==='unhelpful')return 'unhelpful';
    if((int)$row['snooze_until']>$now)return 'deferred';
    if(!in_array(vp3_owner_importance_v6($row['owner_priority']?:$row['importance']),['high','critical'],true))return 'private';
    return '';
}

/** Negative feedback applies only to the same consented subject. A newer
 * revision gets its own decision. The owner can explicitly restore it. */
function vp3_owner_preference_v6(PDO $db,array $scope,array $row,int $now):string
{
    // Seen advances the optimistic lock, but never changes a preference. A
    // forgotten history has no version 2 receipt and remains an explicit reset.
    if((int)$row['version_no']>1){
        $q=$db->prepare("SELECT COUNT(*) FROM vp3_owner_feedback_v6
            WHERE decision_id=? AND action_name='seen' AND version_no BETWEEN 2 AND ?");
        $q->execute([$row['decision_id'],$row['version_no']]);
        if((int)$q->fetchColumn()!==(int)$row['version_no']-1)return '';
    }
    // Ignore seen-only siblings too. Reading an older decision must not
    // reorder it ahead of a more recent substantive choice.
    $q=$db->prepare("SELECT d.response,d.outcome FROM vp3_owner_decisions_v6 d WHERE ".VP3_ROLE_WHERE_V3."
        AND topic=? AND decision_id<>? AND version_no>1 AND expiry_epoch>? AND authority=? AND role_id=?
        AND d.version_no-1>(SELECT COUNT(*) FROM vp3_owner_feedback_v6 f
            WHERE f.decision_id=d.decision_id AND f.action_name='seen' AND f.version_no BETWEEN 2 AND d.version_no)
        ORDER BY COALESCE((SELECT MAX(f.observed_epoch) FROM vp3_owner_feedback_v6 f
            WHERE f.decision_id=d.decision_id AND f.action_name<>'seen'),d.changed_epoch) DESC,d.decision_id DESC LIMIT 1");
    $q->execute([...$scope,$row['topic'],$row['decision_id'],$now,$row['authority'],$row['role_id']]);
    $prior=$q->fetch(PDO::FETCH_ASSOC);
    return $prior&&($prior['response']==='declined'||$prior['outcome']==='unhelpful')?'prior_decline':'';
}

function vp3_owner_gate_v6(PDO $db,array $scope,string $key,int $now,?array $user=null):string
{
    if(!vp3_owner_ready_v6($db))return '';
    $row=vp3_owner_lookup_v6($db,$scope,$key);
    if(!$row)return vp3_owner_quiet_v6($db,$scope,$now)['active']?'quiet':''; // Pre-upgrade entry.
    if($hold=vp3_owner_hold_v6($row,$now))return $hold;
    if($user&&vp3_owner_corrections_v8($db,$scope,$user,[$key],$now))return 'corrected';
    if(vp3_owner_quiet_v6($db,$scope,$now)['active'])return 'quiet';
    return in_array($row['kind'],['opportunity','report'],true)?vp3_owner_preference_v6($db,$scope,$row,$now):'';
}

function vp3_owner_event_scope_v6(array $event):array
{
    return [(int)$event['owner_id'],(int)$event['agent_id'],(int)$event['chat_id'],$event['policy_revision']];
}

function vp3_owner_event_id_v6(array $event):string
{
    return vp3_owner_key_v6(vp3_owner_event_scope_v6($event),$event['specialist'],
        in_array($event['kind'],['report_decision','review_finding'],true)?'report':$event['kind'],$event['source_key']);
}

/** A provider or specialist cannot promote an arbitrary payload into an
 * interruption. Each route requires its own independent proof. Required reminders, phone notices and requested replies stay native. */
function vp3_owner_interruption_v6(array $event):bool
{
    return $event['kind']==='report_decision'||($event['kind']==='ob1_adjustment'&&$event['specialist']==='ob1')
        ||($event['kind']==='opportunity'&&$event['specialist']==='brainstorm');
}

function vp3_owner_opportunity_allowed_v6(PDO $db,array $event,array $user):bool
{
    require_once __DIR__.'/agent-role-continuity-v3.php';
    $access=vp3_specialist_runtime_access_v1($db,$user,'brainstorm',true);
    if(empty($access['allowed']))return false;
    if(!vp3_owner_ready_v6($db))return true;
    $row=vp3_owner_lookup_v6($db,vp3_owner_event_scope_v6($event),vp3_owner_event_id_v6($event));
    return !$row||hash_equals($row['authority'],vp3_role_epoch_v3($user,'brainstorm',$access));
}

function vp3_owner_alert_current_v6(PDO $db,array $event,array $user,int $now):bool
{
    require_once __DIR__.'/agent-ob1-commitments-v4.php';
    if(!vp3_owner_interruption_v6($event)||!vp3_ob1_target_v4($db,$event))return false;
    $scope=vp3_owner_event_scope_v6($event);
    if($scope[0]!== (int)$user['id']||vp3_owner_gate_v6($db,$scope,vp3_owner_event_id_v6($event),$now,$user)!=='')return false;
    if($event['kind']==='report_decision')return vp3_attention_text_v8($db,$event,$user,$now)!==null;
    if($event['kind']==='opportunity'){
        require_once __DIR__.'/agent-opportunity-board.php';
        if(!vp3_owner_opportunity_allowed_v6($db,$event,$user))return false;
        return vp3_opportunity_event_card($db,$event,$user)!==null;
    }
    $decision=vp3_ob1_decision_v4($db,$scope,$event['source_key']);
    if(!$decision||$decision['disposition']!=='posted')return false;
    $binding=vp3_initiative_policy_v1($user,$scope[1]);
    $fresh=vp3_ob1_recheck_v4($db,$user,$binding,$decision,$now);
    return !empty($fresh['urgent']);
}

function vp3_owner_adjustment_v6(PDO $db,array $decision,int $now):void
{
    if(!vp3_owner_ready_v6($db))return;
    $scope=$decision['scope'];
    $key=vp3_owner_record_v6($db,$scope,'ob1','ob1_adjustment',$decision['key'],$decision['occurrence'],
        $decision['authority'],$decision['reason'],$decision['urgent']?'high':'normal',$now,$decision['window']['start']);
    $links=$decision['sources']??[];
    $calendar=array_values(array_filter(array_keys($links),static fn($ref)=>str_starts_with($ref,'planning:calendar:')));
    vp3_owner_link_evidence_v8($db,$scope,$key,$links,count($calendar)===1?$calendar[0]:null);
    // The departure window can close without a new source revision.
    $priority=$decision['urgent']?'high':'normal';
    $db->prepare('UPDATE vp3_owner_decisions_v6 SET importance=?,reason=?,changed_epoch=?,version_no=version_no+1
        WHERE decision_id=? AND (importance<>? OR reason<>?)')
        ->execute([$priority,$decision['reason'],$now,$key,$priority,$decision['reason']]);
}

// Purpose codes come from the authorized tool selection, never provider text.
function vp3_owner_purpose_v6(array $goal):string
{
    return match($goal['tool']??''){
        'canvas.prepare'=>'canvas_review','image.prepare'=>'image_review',
        'playlist.prepare','youtube.playback_offer'=>'playlist_review',
        'chat.check_in'=>'check_in','gmail.prepare_reply'=>'draft_review',
        default=>'prepared_work'
    };
}

function vp3_owner_optional_v6(array $goal):bool
{
    return !isset($goal['followup'])&&!isset($goal['followthrough'])&&(
        in_array($goal['tool']??'',['chat.check_in','playlist.prepare','youtube.playback_offer'],true)
        ||($goal['tool']??'')==='image.prepare'&&str_starts_with($goal['primary']??'','visual-idea:')
        ||in_array($goal['coordination_route']['specialist']??'',['casual','curiosity'],true));
}

function vp3_owner_work_hold_v6(PDO $db,array $user,array $goal,int $run,int $now):bool
{
    if(!isset($goal['binding'])||!vp3_owner_ready_v6($db))return false;
    $optional=vp3_owner_optional_v6($goal);
    $scope=vp3_role_scope_v3($user,$goal['binding']);
    if($optional&&vp3_owner_quiet_v6($db,$scope,$now)['active'])return true;
    $role=vp3_initiative_goal_specialist_v1($goal)??'ob1';
    $report=vp3_role_hash_v3(['work',$run,$goal['sources']??[]]);
    $row=vp3_owner_lookup_v6($db,$scope,vp3_owner_key_v6($scope,$role,'work',$report));
    if(!$row)return false;
    // Quiet hours and low priority only defer optional work. Corrections apply to
    // every dependent announcement, including work already prepared for a push.
    return ($optional&&($row['owner_priority']==='low'||!in_array(vp3_owner_hold_v6($row,$now),['','private'],true)))
        ||vp3_owner_corrections_v8($db,$scope,$user,[$row['decision_id']],$now)!==[];
}

/** Bind late notifications to the original owner decision. Keep history readable. */
function vp3_owner_alert_current_v8(PDO $db,array $loaded,string $role,int $mid,int $now):bool
{
    $context=$loaded['context'];$user=$loaded['user'];$goal=$loaded['goal'];
    $run=(int)$context['initiative_run_id'];
    if(!array_key_exists('owner_decision_id',$context))return !vp3_owner_work_hold_v6($db,$user,$goal,$run,$now);
    if(!vp3_owner_ready_v6($db)||!is_string($context['owner_decision_id']))return false;
    $scope=vp3_role_scope_v3($user,$goal['binding']);
    $decision=vp3_owner_lookup_v6($db,$scope,$context['owner_decision_id']);
    return $decision&&$decision['role_id']===$role&&$decision['kind']==='work'
        &&(int)$decision['run_id']===$run&&(int)$decision['message_id']===$mid
        &&$decision['report_id']===($context['owner_report_id']??null)
        &&(!vp3_owner_optional_v6($goal)||($decision['owner_priority']!=='low'&&!vp3_owner_quiet_v6($db,$scope,$now)['active']))
        &&in_array(vp3_owner_hold_v6($decision,$now),['','private'],true)
        &&!vp3_owner_corrections_v8($db,$scope,$user,[$decision['decision_id']],$now);
}

function vp3_owner_opportunity_ref_v6(array $card):string
{
    return vp3_role_hash_v3([$card['id'],$card['revision']]);
}

// Native inbound phone posts already have an alert. Project only the exact
// approved turn so OB1 never has to synthesize a second interruption.
function vp3_owner_paired_v6(PDO $db,array $scope,int $now):array
{
    if(!schema_metadata_table_exists($db,'vp3_paired_phone_turns_v1')||
        !schema_metadata_table_exists($db,'vp3_phone_devices_v1'))return [];
    $q=$db->prepare("SELECT t.user_message_id FROM vp3_paired_phone_turns_v1 t
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=t.owner_user_id AND d.id=t.device_id
        WHERE t.owner_user_id=? AND t.agent_id=? AND t.conversation_id=? AND t.user_message_id>0
            AND d.device_status='approved' AND d.expires_at>?
        ORDER BY t.user_message_id DESC LIMIT 8");
    $q->execute([$scope[0],$scope[1],$scope[2],$now]);
    return array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
}

/** No screen text, credentials, message bodies or recipient identifiers leave the store. */
function vp3_owner_channels_v6(PDO $db,array $scope,array $messages,array $paired=[],?array $companion=null):array
{
    $ids=array_values(array_unique(array_filter(array_map('intval',$messages),static fn($n)=>$n>0)));
    if(!$ids||!schema_metadata_table_exists($db,'chat_messages'))return [];
    $params=implode(',',array_fill(0,count($ids),'?'));$out=[];
    $bound=schema_metadata_column_exists($db,'chat_conversations','user_agent_id');
    $guard=$bound?' AND COALESCE(c.user_agent_id,0)=CAST(? AS SIGNED)':'';
    $q=$db->prepare("SELECT m.id,m.role,m.user_id,m.context_json FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE c.user_id=? AND m.conversation_id=? $guard AND m.id IN ($params)");
    $q->execute([$scope[0],$scope[2],...($bound?[$scope[1]]:[]),...$ids]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $post=json_decode((string)$row['context_json'],true,32);
        $voice=$post['initiative_voice']??null;
        $mid=(int)$row['id'];
        if($row['role']==='user'){
            if(!in_array($mid,$paired,true)||(int)$row['user_id']!==$scope[0]||($post['source']??'')!=='paired_phone_agent')continue;
            $voice=null;
        }elseif($row['role']!=='assistant'||$row['user_id']!==null)continue;
        $out[$mid]=['chat'=>'posted','voice'=>is_array($voice)&&($voice['message_id']??null)===$mid
            &&in_array($voice['status']??null,['claimed','suppressed','spoken'],true)?$voice['status']:'unconfirmed',
            'main_push'=>[],'phone_push'=>[]];
        if(is_array($voice)&&($voice['message_id']??null)===$mid)$out[$mid]=vp3_voice_outcome_v8($voice,time())+$out[$mid];
        if(($post['source']??null)==='agent_initiative'){
            $out[$mid]['voice']='unconfirmed';
            unset($out[$mid]['voice_reason']);
            $out[$mid]['work']='unconfirmed';
            $exact[$mid]=[$post['owner_decision_id']??null,$post['initiative_run_id']??null];
        }
    }
    if(!$out)return [];
    if(!empty($exact)&&vp3_owner_ready_v6($db)&&schema_metadata_table_exists($db,'agent_workflow_receipts')&&schema_metadata_table_exists($db,'agent_workflow_actions')){
        $q=$db->prepare("SELECT d.message_id,d.decision_id,d.run_id,a.result_json,r.result_json AS receipt_json FROM vp3_owner_decisions_v6 d
            JOIN agent_workflow_runs w ON w.id=d.run_id AND w.owner_user_id=d.owner_id AND COALESCE(w.agent_id,0)=d.agent_id
            AND w.status='completed' AND w.source_kind='agent_initiative' AND w.capability_key='initiative.prepare'
            JOIN agent_workflow_actions a ON a.run_id=d.run_id AND a.owner_user_id=d.owner_id AND a.status='completed'
            JOIN agent_workflow_receipts r ON r.run_id=a.run_id AND r.owner_user_id=a.owner_user_id
            AND r.action_id=a.id AND r.status='completed' AND r.attempt_no=a.attempt_count AND r.executor='cloud'
            AND a.action_key='initiative.prepare' AND a.execution_target='cloud' AND a.sequence_no=1
            WHERE d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=? AND d.kind='work'
            AND d.message_id IN ($params)");
        $q->execute([...$scope,...$ids]);
        foreach($q as $r){
            $mid=(int)$r['message_id'];
            if(($exact[$mid]??null)!==[$r['decision_id'],(int)$r['run_id']]||$r['receipt_json']!==$r['result_json'])continue;
            $result=json_decode((string)$r['result_json'],true,64);
            if(($result['initiative_delivery']??'')==='private'){
                require_once __DIR__.'/agent-review-obligations-v8.php';
                $read=$db->prepare("SELECT message FROM chat_messages WHERE conversation_id=? AND id=? AND role='assistant'");
                $read->execute([$scope[2],$mid]);
                if(!vp3_review_summary_proof_v8($db,$scope,(int)$r['run_id'],$mid,(string)$read->fetchColumn(),$result))continue;
            }elseif(!in_array($result['initiative_message_id']??null,[$mid,(string)$mid],true)||($result['initiative_delivery']??null)!=='delivered')continue;
            $out[$mid]['work']='verified';
            $voice=$result['initiative_voice']??null;
            if(isset($out[$mid])&&($voice['message_id']??null)===$mid
                &&is_array($voice))$out[$mid]=vp3_voice_outcome_v8($voice,time())+$out[$mid];
        }
    }
    $mainReason='not_configured';
    $destination=$scope[2];
    if(schema_metadata_table_exists($db,'vp3_main_push_v1')){
        // The scoped messages above may belong to another private Chat of the
        // same agent. The browser registration always belongs to Main Feed.
        if($bound&&schema_metadata_table_exists($db,'agent_main_feeds_v1')){
            require_once __DIR__.'/main-feed-v1.php';
            $feed=vp3_saved_main_feed_v1($db,(int)$scope[0]);
            if($feed&&$feed['agent_id']===(int)$scope[1])$destination=$feed['conversation_id'];
        }
        $q=$db->prepare('SELECT 1 FROM vp3_main_push_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? LIMIT 1');
        $q->execute([$scope[0],$scope[1],$destination]);
        $mainReason=$q->fetchColumn()?'unavailable':'no_subscription';
    }
    if($mainReason==='unavailable'&&schema_metadata_table_exists($db,'vp3_main_receipts_v2')
        &&schema_metadata_column_exists($db,'vp3_main_receipts_v2','message_id')){
        $mainReason='no_matching_attempt';
        // Retain the most recent attempt separately per installation, even
        // when another recipient has already acknowledged the same message.
        $q=$db->prepare("SELECT r.message_id,r.installation,r.outcome,r.accepted_epoch,r.observed_epoch,r.opened_epoch
            FROM vp3_main_receipts_v2 r JOIN vp3_main_push_v1 s ON s.installation=r.installation
            WHERE s.owner_user_id=? AND s.agent_id=? AND s.conversation_id=? AND r.message_id IN ($params)
            ORDER BY r.attempt_epoch DESC,r.event_ref DESC");
        $q->execute([$scope[0],$scope[1],$destination,...$ids]);$seen=[];
        foreach($q as $r){
            $mid=(int)$r['message_id'];
            if(!isset($out[$mid])||isset($seen[$mid][$r['installation']]))continue;
            $seen[$mid][$r['installation']]=true;
            $out[$mid]['main_push'][]=vp3_owner_push_state_v6($r['outcome'],$r['accepted_epoch'],$r['observed_epoch'],$r['opened_epoch']);
        }
    }
    $companion??=vp3_owner_companion_v8($db,$scope,time());
    foreach($companion['events'] as $attempt){
        $mid=$attempt['message'];
        if(!isset($out[$mid])||($attempt['kind']==='owner_notice')!==in_array($mid,$paired,true))continue;
        $out[$mid]['phone_push'][]=$attempt['state'];
    }
    try{$bells=vp3_owner_bells_v8($db,$scope,$out);}
    catch(PDOException){$bells=array_fill_keys(array_keys($out),'unavailable');}
    foreach($out as $mid=>&$state){
        $state['bell']=$bells[$mid]??'unconfirmed';
        $state['bell_reason']=isset($bells[$mid])?($bells[$mid]==='unavailable'?'unavailable':'linked'):'no_linked_bell';
        $state['main_reason']=$state['main_push']?'recorded':$mainReason;
        if($state['voice']==='unconfirmed')$state['voice_reason']=($state['work']??'')==='unconfirmed'
            ?'work_unverified':'no_verified_claim';
        $state['phone_reason']=$state['phone_push']?'recorded':($companion['events']?'no_matching_attempt':$companion['reason']);
    }
    unset($state);
    return $out;
}

function vp3_owner_push_state_v6(string $state,int|string $accepted,int|string $observed,int|string $opened):string
{
    if((int)$opened>0)return 'opened';
    if($state==='not_displayed')return 'not_displayed';
    if((int)$observed>0)return 'observed';
    if((int)$accepted>0)return 'accepted';
    return in_array($state,['failed','retry','pending','queued','claimed','cancelled','expired','disabled','invalid','sending','uncertain'],true)
        ?$state:'unconfirmed';
}

function vp3_owner_prune_v6(PDO $db,int $now):void
{
    if(!vp3_owner_ready_v6($db))return;
    $q=$db->prepare('SELECT decision_id FROM vp3_owner_decisions_v6 WHERE expiry_epoch<? ORDER BY expiry_epoch,decision_id LIMIT 16');
    $q->execute([$now-604800]);
    $ids=$q->fetchAll(PDO::FETCH_COLUMN);
    if(!$ids)return;
    $slots=implode(',',array_fill(0,count($ids),'?'));
    if(vp3_attention_ready_v8($db))$db->prepare("DELETE FROM vp3_report_attention_v8 WHERE decision_id IN ($slots)")->execute($ids);
    if(vp3_owner_evidence_ready_v8($db))$db->prepare("DELETE FROM vp3_owner_evidence_v8 WHERE decision_id IN ($slots)")->execute($ids);
    foreach(['vp3_owner_feedback_v6','vp3_owner_decisions_v6'] as $table)
        $db->prepare("DELETE FROM $table WHERE decision_id IN ($slots)")->execute($ids);
}
