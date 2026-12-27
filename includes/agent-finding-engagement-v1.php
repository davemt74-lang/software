<?php
declare(strict_types=1);

/**
 * These are observations from specific native readers. Generated questions,
 * urgency labels, time since the last message and mere activity never qualify.
 * Roles with a coordination rule keep using that rule and its existing route.
 */
function vp3_engagement_prompt_v1(array $item,int $now):?string
{
    $role=$item['specialist']??'';
    $kind=$item['source_kind']??'';
    $fact=$item['observed']??'';
    $subject=$item['case_ref']??$item['case_key']??$item['shot_key']??null;
    if(($item['state']??null)!=='ready'||!empty($item['partial'])||!empty($item['limited'])
        ||!empty($item['revoked'])||($item['authorized']??true)!==true||($item['verified']??true)!==true
        ||($item['expires_epoch']??PHP_INT_MAX)<=$now||!is_string($subject)||!preg_match('/^[a-f0-9]{64}$/D',$subject)
        ||!is_string($item['source_revision']??null)||!preg_match('/^[a-f0-9]{64}$/D',$item['source_revision']))return null;
    // An amount in refund metadata and a payment-review flag are useful
    // private observations. Only matched payment receipts can justify Chat.
    // Give a late fulfillment one hour for routine processing to catch up.
    if($role==='commerce'&&($item['business_review']??false)===true&&($item['customer_decision']??false)===true){
        return match(true){
            $kind==='refund_request'&&($item['verified_payment']??false)===true
                &&($item['request_state']??'')==='pending'&&($item['request_epoch']??0)>0
                &&$item['request_epoch']<=$now=>'A buyer’s refund request is pending. Can you check the request against the payment in your seller refund list?',
            $kind==='overdue_fulfillment'&&($item['due_epoch']??0)>0&&$item['due_epoch']<=$now-3600=>
                'A paid order has passed its fulfillment deadline. Can you confirm the delivery plan before updating the buyer?',
            default=>null,
        };
    }
    if($role==='mission'&&$kind==='cloud_mission'&&($item['delivery_review']??false)===true){
        $total=$item['total_steps']??null;
        $done=$item['verified_steps']??null;
        if(!is_int($total)||!is_int($done)||$done<0||$total<1||$total>8||$done>$total)return null;
        if($fact==='awaiting_review'&&empty($item['proposal_route']))return 'A Mission is waiting for review. Do the proposed assignments match your objective, or should the scope change?';
        if($fact==='step_failed'&&$done<$total&&($item['next_step']??null)===$done+1)
            return 'A Mission stopped after '.$done.' of '.$total.' verified steps. Can you check the failed step before deciding whether to retry?';
    }
    if($role==='development'&&$kind==='private_revision'&&($item['delivery_review']??false)===true
        &&($item['permission']??'')==='administrator_review_only'){
        if($fact==='stage_needs_revalidation')return 'A staged build needs another check. Can you compare its base revision and preview before approval?';
        if($fact==='repeated_failure'&&($item['failed_attempts_in_last_five']??0)>1)
            return 'Multiple build attempts failed. Can you reproduce the failing case in isolation before retrying the full build?';
    }
    if($role==='hardware'&&$kind==='prototype_lab'&&($item['connected_review']??false)===true){
        if($fact==='simulation_fault'&&(!empty($item['blocked'])||!empty($item['failures'])||!empty($item['offline'])))
            return 'The saved hardware simulation hit a fault. Can you replay the failure and recovery before testing a physical unit?';
        if($fact==='component_conflict'&&!empty($item['component_issues']))
            return 'The prototype has a component conflict. Can you check the parts against the design before running the simulation?';
    }
    if(in_array($role,['production','video'],true)&&$kind==='production_capture'&&($item['private_review']??false)===true){
        if(($item['capture_state']??'')==='type_mismatch')
            return 'A submitted take has the wrong media type. Should the team request a replacement or change the shot requirement?';
        $cuts=$item['affected_cuts']??[];
        if(is_array($cuts)&&$cuts&&count(array_column($cuts,'status'))===count($cuts)
            &&!array_diff(array_column($cuts,'status'),['take_changed','range_changed']))
            return 'A draft cut uses a changed take or clip range. Can you review the affected passages before export?';
    }
    return null;
}

/** Only count a scoped private Chat message with its original decision receipt.
 * Do not query native services or project private text while reading DDD. */
function vp3_engagement_summary_v1(PDO $db,array $scope,int $now):array
{
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    require_once __DIR__.'/agent-specialist-catalog-v1.php';
    $summary=['reviewed'=>0,'posted'=>0,'held'=>0,'private'=>0,'reasons'=>[],'last_post_epoch'=>0,'rows'=>[]];
    if(!vp3_owner_ready_v6($db)||!vp3_attention_ready_v8($db))return $summary;
    $messages=schema_metadata_column_exists($db,'chat_messages','context_json');
    $context=$messages?'m.context_json':'NULL';
    $join=$messages?"LEFT JOIN chat_messages m ON m.id=d.message_id AND m.conversation_id=d.chat_id
        AND m.role='assistant' AND m.user_id IS NULL":'';
    $q=$db->prepare("SELECT a.disposition,a.basis,a.reviewed_epoch,d.message_id,d.role_id,d.run_id,
        d.decision_id,d.report_id,d.owner_priority,d.importance,$context AS receipt
        FROM vp3_owner_decisions_v6 d JOIN vp3_report_attention_v8 a ON a.decision_id=d.decision_id $join
        WHERE d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=?
        AND d.kind='report' AND d.expiry_epoch>? ORDER BY d.changed_epoch DESC,d.decision_id DESC LIMIT 256");
    $q->execute([...$scope,$now]);
    foreach($q as $row){
        if(!isset(vp3_specialist_catalog_v1()[$row['role_id']]))continue;
        ++$summary['reviewed'];
        $status=in_array($row['disposition'],['posted','held','private','pending','withdrawn','superseded'],true)
            ?$row['disposition']:'private';
        $reason=match($row['basis']){
            'prior_decline','declined','deferred','accepted','dismissed','unhelpful','performed','corrected','owner_priority'=>'owner_choice',
            'composing','quiet','question_spacing','source_changed','awaiting_evidence','delivery_unavailable','unchanged',
            'capture_deadline','review_finding','expired','destination_changed','elapsed','unverified'=>$row['basis'],
            'monitor'=>'monitoring',
            'revoked'=>'source_changed',
            default=>match(true){
                in_array($row['owner_priority'],['low','informational'],true)=>'owner_choice',
                $row['importance']==='low'=>'low_priority',
                default=>'private_review',
            },
        };
        if($status==='posted'){
            $receipt=json_decode((string)$row['receipt'],true,32);
            if((int)$row['message_id']>0&&($receipt['source']??null)==='specialist_event_v1'
                &&($receipt['owner_decision_id']??null)===$row['decision_id']
                &&($receipt['owner_report_id']??null)===$row['report_id']){
                $reason='posted';
                $summary['last_post_epoch']=max($summary['last_post_epoch'],(int)$row['reviewed_epoch']);
            }else{
                $status='held';
                $reason='delivery_unavailable';
            }
        }
        ++$summary[match($status){'posted'=>'posted','pending','held'=>'held',default=>'private'}];
        if(count($summary['rows'])<40){
            $summary['rows'][]=['role'=>$row['role_id'],'reason'=>$reason,'run_id'=>(int)$row['run_id'],
                'at'=>(int)$row['reviewed_epoch'],'status'=>$status];
        }
        $summary['reasons'][$reason]=($summary['reasons'][$reason]??0)+1;
    }
    return $summary;
}

/** A decision is only an index. Require the same scoped, accepted journal entry. */
function vp3_engagement_receipt_v1(PDO $db,array $scope,array $row,int $now):?string
{
    if($row['kind']!=='report'||$row['expiry_epoch']<=$now||$row['run_id']<1)return null;
    $q=$db->prepare("SELECT evidence FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND role_id=? AND authority=? AND kind='report' AND entry_key=? AND run_id=? AND status='verified'
        AND ob1_epoch>0 AND superseded_by IS NULL AND expiry_epoch>?");
    $q->execute([...$scope,$row['role_id'],$row['authority'],$row['report_id'],$row['run_id'],$now]);
    return $q->fetchColumn()?:null;
}

/** Called inside the locked event and private Chat transaction. A normal finding
 * can be offered in Chat without changing its importance or alert eligibility. */
function vp3_engagement_hold_v1(PDO $db,array $scope,array $row,array $user,int $now):string
{
    $hold=vp3_owner_hold_v6($row,$now);
    if($hold&&$hold!=='private')return $hold;
    if(in_array($row['owner_priority'],['low','informational'],true))return 'owner_priority';
    if(vp3_owner_quiet_v6($db,$scope,$now)['active'])return 'quiet';
    if($preference=vp3_owner_preference_v6($db,$scope,$row,$now))return $preference;
    if(vp3_owner_corrections_v8($db,$scope,$user,[$row['decision_id']],$now))return 'corrected';
    if(vp3_attention_busy_v8($db,$user,$scope[2],true))return 'composing';
    // A normal conversational answer, digest or status line is never a
    // reason to postpone a finding. Keep a short burst guard for actual
    // proactive questions, then space only repeats of this subject.
    $q=$db->prepare("SELECT d.decision_id,d.report_id,m.context_json FROM vp3_owner_decisions_v6 d
        JOIN chat_messages m ON m.id=d.message_id AND m.conversation_id=d.chat_id
        WHERE d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=?
        AND d.kind='report' AND d.message_id>0 AND m.role='assistant' AND m.user_id IS NULL
        AND (m.created_at>=? OR (d.topic=? AND d.authority=? AND m.created_at>=?))
        ORDER BY m.id DESC LIMIT 16");
    $q->execute([...$scope,gmdate('Y-m-d H:i:s',$now-15),$row['topic'],$row['authority'],gmdate('Y-m-d H:i:s',$now-300)]);
    foreach($q as $prior)if(vp3_engagement_post_receipt_v2($prior))return 'question_spacing';
    return '';
}

function vp3_engagement_post_receipt_v2(array $prior):?array
{
    $ctx=json_decode((string)$prior['context_json'],true,32);
    return ($ctx['source']??null)==='specialist_event_v1'&&($ctx['owner_decision_id']??null)===$prior['decision_id']
        &&($ctx['owner_report_id']??null)===$prior['report_id']?$ctx:null;
}

/** Only called for a reverified question. Ignore cosmetic revisions and copy
 * edits. A different failed step, decision type or changed cut is new work. */
function vp3_engagement_choice_v2(array $item):string
{
    $facts=array_intersect_key($item,array_flip(['source_kind','observed','verified_steps','total_steps',
        'next_step','capture_state','affected_cuts','due_epoch','request_epoch']));
    return vp3_role_hash_v3($facts);
}

function vp3_engagement_duplicate_v2(PDO $db,array $scope,array $row,int $now,string $choice,string $text):bool
{
    $q=$db->prepare("SELECT d.decision_id,d.report_id,m.message,m.context_json FROM vp3_owner_decisions_v6 d
        JOIN chat_messages m ON m.id=d.message_id AND m.conversation_id=d.chat_id
        WHERE d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=? AND d.role_id=?
        AND d.authority=? AND d.topic=? AND d.kind='report' AND d.message_id>0 AND d.expiry_epoch>?
        AND m.role='assistant' AND m.user_id IS NULL ORDER BY m.id DESC LIMIT 16");
    $q->execute([...$scope,$row['role_id'],$row['authority'],$row['topic'],$now]);
    foreach($q as $prior){
        $receipt=vp3_engagement_post_receipt_v2($prior);
        if(!$receipt)continue;
        // Pre-upgrade receipts carry only the verified question copy.
        return isset($receipt['finding_choice_v2'])?$choice===$receipt['finding_choice_v2']:$prior['message']===$text;
    }
    return false;
}

/** Read only the relevant native adapter. The previous inspection cannot
 * authorize new content if the source or its permission has since changed. */
function vp3_engagement_current_v1(PDO $db,array $user,array $policy,string $role,string $digest,int $now,?string &$choice=null):?string
{
    require_once __DIR__.'/agent-specialist-review-v2.php';
    $coverage=[];
    switch($role){
        case 'commerce':
            require_once __DIR__.'/agent-specialist-business-v5.php';
            $reader='vp3_business_page_v5';break;
        case 'mission':case 'development':
            require_once __DIR__.'/agent-specialist-delivery-v5.php';
            $reader='vp3_delivery_page_v5';break;
        case 'hardware':
            require_once __DIR__.'/agent-specialist-connected-v5.php';
            $reader='vp3_connected_page_v5';break;
        case 'production':case 'video':
            require_once __DIR__.'/agent-specialist-creative-v5.php';
            $reader='vp3_creative_page_v5';break;
        default:return null;
    }
    $creative=$reader==='vp3_creative_page_v5';
    $roles=$creative?['production','video']:[$role];
    $reports=vp3_evidence_reports_v5($db,$user,$policy,$coverage,$roles,$reader);
    if($creative)$reports=vp3_creative_decisions_v5($reports);
    $item=$reports[$digest]??null;
    if(!$item&&in_array('unavailable',$coverage,true))throw new RuntimeException('Waiting for source proof.',503);
    if(!$item||($item['specialist']??null)!==$role||vp3_role_hash_v3($item)!==$digest)return null;
    $text=vp3_engagement_prompt_v1($item,$now);
    if($text!==null)$choice=vp3_engagement_choice_v2($item);
    return $text!==null?vp3_specialist_catalog_v1()[$role]['label'].' · '.$text:null;
}

function vp3_engagement_delivery_v1(PDO $db,array $event,array $user,int $now):array
{
    require_once __DIR__.'/agent-role-continuity-v3.php';
    require_once __DIR__.'/agent-ob1-commitments-v4.php';
    $scope=vp3_owner_event_scope_v6($event);
    $key=vp3_owner_event_id_v6($event);
    if((int)$user['id']!==$scope[0]||!vp3_owner_ready_v6($db)||!vp3_attention_ready_v8($db)
        ||!vp3_ob1_target_v4($db,$event))return ['destination_changed',0];
    $row=vp3_owner_lookup_v6($db,$scope,$key);
    $q=$db->prepare("SELECT 1 FROM vp3_report_attention_v8 WHERE decision_id=? AND disposition IN ('pending','held')
        AND eligible_epoch>0 AND eligible_epoch<=? AND deadline_epoch=0");
    $q->execute([$key,$now]);
    if(!$row||!$q->fetchColumn()||$row['message_id']||$row['role_id']!==$event['specialist']
        ||$row['report_id']!==$event['source_key'])return ['source_changed',0];
    $digest=vp3_engagement_receipt_v1($db,$scope,$row,$now);
    if(!$digest)return ['source_changed',0];
    $access=vp3_specialist_runtime_access_v1($db,$user,$row['role_id'],true);
    if(empty($access['allowed'])||vp3_role_epoch_v3($user,$row['role_id'],$access)!==$row['authority'])return ['source_changed',0];
    $policy=vp3_initiative_policy_v1($user,$scope[1]);
    if(empty($policy['enabled'])||vp3_role_scope_v3($user,$policy)!==$scope)return ['destination_changed',0];
    if($hold=vp3_engagement_hold_v1($db,$scope,$row,$user,$now))return [$hold,0];
    try{$text=vp3_engagement_current_v1($db,$user,$policy,$row['role_id'],$digest,$now,$choice);}
    catch(RuntimeException $error){
        if($error instanceof PDOException||$error->getCode()!==503)throw $error;
        return ['awaiting_evidence',0];
    }
    if($text===null)return ['source_changed',0];
    if(vp3_engagement_duplicate_v2($db,$scope,$row,$now,$choice,$text))return ['unchanged',0];
    $event['finding_choice_v2']=$choice;
    return ['posted',vp3_specialist_event_chat_v1($db,$event,$text)];
}

/** History is a past Chat receipt, never proof of a current condition. Do
 * not rerun specialist scans on the critical path of opening Chat. */
function vp3_engagement_history_v1(PDO $db,array $event,array $user,array $post,bool $display):?string
{
    require_once __DIR__.'/agent-role-continuity-v3.php';
    $scope=vp3_owner_event_scope_v6($event);
    $row=vp3_owner_lookup_v6($db,$scope,vp3_owner_event_id_v6($event));
    if(!$row||$row['role_id']!==$event['specialist']||$row['report_id']!==$event['source_key']
        ||(int)$row['message_id']!==(int)$post['id']||$row['kind']!=='report')return null;
    $access=vp3_specialist_runtime_access_v1($db,$user,$row['role_id'],true);
    if(empty($access['allowed'])||vp3_role_epoch_v3($user,$row['role_id'],$access)!==$row['authority'])return null;
    if($display)return $post['message'];
    // The owner's reply needs context. Model history can see only the exact
    // question still supported by a live decision, never the private report.
    $now=time();
    $digest=vp3_engagement_receipt_v1($db,$scope,$row,$now);
    if(!$digest||!in_array(vp3_owner_hold_v6($row,$now),['','private'],true)
        ||vp3_owner_corrections_v8($db,$scope,$user,[$row['decision_id']],$now))return null;
    $policy=vp3_initiative_policy_v1($user,$scope[1]);
    try{$text=vp3_engagement_current_v1($db,$user,$policy,$row['role_id'],$digest,$now);}
    catch(RuntimeException $error){
        if($error instanceof PDOException||$error->getCode()!==503)throw $error;
        return null;
    }
    return $text===($post['message']??null)?$text:null;
}

/** A route describes eligibility, never delivery. Missing rules fail closed. */
function vp3_engagement_routes_v2(array $rights):array
{
    $routes=[];
    foreach($rights as $role=>$access){
        $routes[$role]=match(true){
            $role==='ob1'=>'coordinate',
            ($access['review']??null)!=='eligible'=>'inactive',
            !empty($access['routes'])=>match(true){
                (bool)array_intersect(['ask','report'],$access['routes'])=>'owner_rules',
                in_array('prepare',$access['routes'],true)=>'prepare_privately',
                default=>'watch_only'
            },
            in_array($role,['production','video','hardware','commerce','mission','development'],true)=>'verified_finding',
            in_array($role,['research','brainstorm','app-suggestions','image-generator','coding'],true)=>'specialist_workflow',
            in_array($role,['advertising','education','eyes','location'],true)=>'native_controls',
            default=>'rules_unavailable'
        };
    }
    return $routes;
}
