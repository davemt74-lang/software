<?php
declare(strict_types=1);

/** Each row names a fact to establish, a stopping condition and a fallback.
 * These constrain an assessment. Only native readers may authorize a delivery.
 */
const VP3_REVIEW_DOMAINS_V8=[
    'tasks'=>['occurrence','Current list item and exact recurrence','Stop on completion or replacement','Check the next occurrence only'],
    'planning'=>['window','Confirmed occurrence, zone, duration and travel margin','Hold overlapping or tentative changes','Keep the confirmed slot'],
    'gmail'=>['thread','Latest permitted thread turn and unanswered request','Stop on reply or superseding mail','Retain a private draft'],
    'operator'=>['callback','Latest call receipt and outstanding callback','Stop after response or revocation','Review the call record privately'],
    'research'=>['passage','Dated original passage for this claim','Hold conflicting editions or snippets','Qualify the older claim'],
    'transcripts'=>['utterance','Authorized speaker, time range and condition','Hold ambiguous speakers or adjacent notes','Retain the conditional wording'],
    'brainstorm'=>['objective','Target, proposed change and concrete consequence','Stop on the same declined objective','Compare a different solution'],
    'curiosity'=>['premise','Unanswered question with a changed premise','Stop on an existing answer or identical open question','Explore another premise'],
    'education'=>['transfer','Authorized attempt applying the skill to a new example','Hold automatic practice without permission','Offer review on request'],
    'app-suggestions'=>['workflow','Repeated friction and current app inventory','Stop when a shortcut already solves it','Teach or repair the existing route'],
    'canvas'=>['app_record','Exact permitted record, version and blocker','Hold when permission or record changed','Inspect the saved draft'],
    'coding'=>['reproduction','Scoped failing case on the exact saved revision','Hold untested or unrelated changes','Keep a local reproduction'],
    'production'=>['missing_shot','Required unfilled shot and its capture window','Stop on a verified replacement or closed window','Preserve the schedule and identify the missing shot'],
    'video'=>['clip','Exact clip, usable range and tested export','Hold unverified formats or wrong versions','Review a private cut'],
    'media'=>['master','Right recording, access and playback availability','Hold similar titles or revoked rights','Keep the existing playback choice'],
    'image-generator'=>['likeness','Subject, intended use and approved transformation','Stop at the boundary of crop or render permission','Keep a private concept'],
    'profile'=>['turn','Current conversation, latest turn and takeover','Stop on owner takeover or cancellation','Leave the turn to the owner'],
    'commerce'=>['order','Latest order state and independent transaction receipt','Hold a request without a completed transaction','Keep the exception open'],
    'marketing'=>['period','Comparable recent period and attributable outcome','Hold stale totals or changed exposure','Report the comparison limits'],
    'advertising'=>['placement','Active placement, cap and confirmed remaining balance','Stop on pause, cap or unclear billing','Keep the placement paused'],
    'github'=>['check','Watched request, head, base and exact job','Hold a different head or unverified check','Keep the watch private'],
    'development'=>['admin_case','Authorized administrative scope and reproducible fault','Hold missing reproduction or cross-account data','Preserve the private observation'],
    'annotation'=>['anchor','Current authorized document, version and exact range','Hold a shifted anchor or unverified claim','Retain the annotation as a lead'],
    'mission'=>['dependency','Current milestone and proof its dependency closed','Hold an open dependency despite completed analysis','Advance a separate milestone'],
    'connected-sites'=>['ticket','Current authorized site, ticket state and urgency','Stop when superseded or resolved','Review the specific ticket separately from totals'],
    'fitness'=>['workout','Owner-approved workout or nutrition summary for the matching dates','Stop when consent or access ends','Flag estimated activity, partial nutrients and missing dates'],
    'hardware'=>['device','Physical device, revision and measured result','Keep simulated and physical tests separate','Retain the simulation only'],
    'location'=>['arrival','Permitted arrival, accuracy and observation after consent','Stop on revocation, delayed or imprecise fixes','Keep travel time uncertain'],
    'eyes'=>['capture','Requested observation and still active camera grant','Stop on expiry or absent consent','Await a fresh request'],
    'ob1'=>['decision','Current independent contributions for one owner decision','Hold unresolved conflicts or stale proof','Keep unrelated work moving'],
];

function vp3_review_domain_rules_v8(array $inputs):array
{
    $rules=[];
    foreach(array_intersect_key(VP3_REVIEW_DOMAINS_V8,$inputs) as $id=>$row){
        $rules[$id]=array_combine(['fact','minimum','stop','fallback'],$row);
    }
    return $rules;
}

/** Denial and missing proof never become affirmative evidence. Count existing
 * observations inspected, not dollars or invented provider token estimates. */
function vp3_review_depth_v8(string $id,array $review,?array $source,int $now):array
{
    $basis=$review['basis'];
    $gap=match($basis){
        'conflict'=>'conflict','missing'=>'missing','no_evidence'=>'unconfirmed',default=>'none',
    };
    if($source===null&&$gap==='none')$gap='unbound';
    if($source!==null){
        $state=$source['status']??$source['state']??'';
        $observed=$source['observed']??'';
        $kind=$source['source_kind']??'';
        // Use the names emitted by the native readers, even if a proposed review
        // says the observation is routine. A report marked ready can describe a failure.
        if(in_array($state,['revoked','denied','unavailable','cancelled','superseded','expired'],true)
            ||($source['revoked']??false)===true||($source['authorized']??true)===false
            ||(is_int($source['expires_epoch']??null)&&$source['expires_epoch']<=$now))$gap='withdrawn';
        elseif(vp3_review_domain_stop_v8($id,$source))$gap='stop';
        elseif(in_array($source['comparison']??'',['different_revision_unresolved','same_revision_unresolved'],true)
            ||in_array($observed,['failure','component_conflict','simulation_fault','stage_needs_revalidation','step_failed'],true)
            ||($source['failed_checks']??0)>0||($source['capture_state']??'')==='type_mismatch'
            ||!empty($source['affected_cuts'])||!empty($source['disputed']))$gap='conflict';
        elseif($gap!=='conflict'&&(vp3_review_proof_missing_v14($id,$source)||!empty($source['limited'])||!empty($source['partial'])
            ||($source['verified']??true)===false||!empty($source['requires_verification'])
            ||($source['pending_checks']??0)>0||($source['independently_verified']??true)===false
            ||in_array($kind,['refund_reconciliation','camera_context','saved_visual_reference','saved_trip','listening_pattern'],true)
            ||in_array($observed,['missing_region','reading_failed','evidence_gap','awaiting_final_receipt',
                'untested_revision','simulation_only','measured_server_delay','saved_option_only','lease_needs_recovery'],true)
            ||($source['capture_state']??'')==='source_unverified'
            ||(!empty($source['connected_review'])&&isset($source['coverage'])&&$source['coverage']!=='ready')
            ||!vp3_peer_origins_v8($review['source'],$source)))$gap='incomplete';
    }
    $capture=($source['source_kind']??null)==='production_capture'&&($source['private_review']??null)===true
        &&in_array($source['capture_state']??null,['draft','unassigned'],true);
    $due=$capture?(int)($source['due_epoch']??0):0;
    if($due>0&&$due<=$now&&$gap!=='withdrawn')$gap='stop';
    $careful=$due>0||($source['customer_decision']??false)===true||($source['priority']??null)==='high'
        ||in_array($basis,['deadline','obligation','conflict','missing'],true)
        ||in_array($gap,['withdrawn','incomplete','stop','conflict'],true);
    if($careful)$review['depth']='verify';
    if($source!==null&&in_array($gap,['withdrawn','stop'],true))$review['next']='hold';
    elseif($source!==null&&$review['next']!=='hold'&&in_array($gap,['incomplete','conflict','missing','unconfirmed'],true))$review['next']='verify';
    if($review['alternative']==='none'&&$careful)$review['alternative']='wait';
    $review['inspection']=['fact'=>$id==='fitness'&&($source['source_kind']??'')==='nutrition_summary'?'nutrition':VP3_REVIEW_DOMAINS_V8[$id][0],'gap'=>$gap,'observations'=>(int)($source!==null),
        'reviewed'=>$now,'recheck'=>min($due>$now?$due:PHP_INT_MAX,
            is_int($source['expires_epoch']??null)&&$source['expires_epoch']>$now?$source['expires_epoch']:PHP_INT_MAX,
            $now+($careful?60:300))];
    return $review;
}

/** Negative facts narrow an exact recommendation. Missing optional fields do
 * not attest that a domain check passed. Native admission checks still run. */
function vp3_review_domain_stop_v8(string $role,array $s):bool
{
    $different=static fn(string $a,string $b):bool=>isset($s[$a],$s[$b])&&$s[$a]!==$s[$b];
    $yes=static fn(string $field):bool=>($s[$field]??false)===true;
    $no=static fn(string $field):bool=>($s[$field]??true)===false;
    return match($role){
        'tasks'=>in_array($s['status']??'',['done','completed'],true)||$yes('completed')||$different('occurrence_id','current_occurrence_id'),
        'planning'=>$yes('tentative')||$different('occurrence_id','current_occurrence_id'),
        'gmail'=>$yes('answered')||$yes('superseded'),
        'operator'=>$yes('callback_completed')||$yes('cancelled'),
        'research'=>$no('original_verified')||$different('edition','current_edition'),
        'transcripts'=>$no('speaker_verified')||$no('range_verified'),
        'brainstorm'=>$yes('objective_declined'),
        'curiosity'=>$yes('already_answered')&&!$yes('premise_changed'),
        'education'=>$no('practice_allowed'),
        'app-suggestions'=>$yes('existing_solution'),
        'canvas'=>$no('record_access')||$different('record_revision','current_revision'),
        'coding'=>$no('reproduced')||$different('tested_revision','current_revision'),
        'production'=>$yes('replacement_verified')||$yes('window_closed'),
        'video'=>$no('range_verified')||$different('clip_revision','current_revision'),
        'media'=>$no('playable')||$no('rights_verified'),
        'image-generator'=>$no('likeness_consent')||$different('approved_use','requested_use'),
        'profile'=>$yes('owner_takeover')||$yes('owner_replied'),
        'commerce'=>$yes('resolved')||$yes('refund_requested')&&$no('transaction_verified'),
        'marketing'=>$no('period_comparable')||$yes('lifetime_only'),
        'advertising'=>$yes('paused')||$yes('cap_reached'),
        'github'=>$different('head','tested_head')||$different('base_sha','tested_base')||$no('job_verified'),
        'development'=>$no('admin_scope')||$no('reproduced'),
        'annotation'=>$no('range_verified')||$different('document_revision','current_revision'),
        'mission'=>$yes('dependency_open'),
        'connected-sites'=>$yes('resolved')||$different('ticket_revision','current_revision'),
        'fitness'=>$yes('revoked')||$yes('paused')||match($s['source_kind']??''){
            'workout_summary'=>!$yes('energy_is_estimate'),
            'nutrition_summary'=>!$yes('nutrition_authorized')||!$yes('coverage_checked')
                ||!is_int($s['revision']??null)||$s['revision']<1||$s['revision']!==($s['current_revision']??null),
            default=>true,
        },
        'hardware'=>$yes('simulated')&&$yes('physical_claim'),
        'location'=>$no('consent_active')||$yes('delayed_fix'),
        'eyes'=>$no('camera_authorized')||$no('capture_requested'),
        'ob1'=>$yes('unresolved_conflict'),
        default=>true,
    };
}

/** Require the corroborating measurement only for its corresponding claim.
 * Ordinary discovery can still look for an original, transaction or test. */
function vp3_review_proof_missing_v14(string $role,array $source):bool
{
    $s=$source;
    $missing=static fn(string $key):bool=>($s[$key]??null)!==true;
    return match($role){
        'research'=>(isset($s['edition'])||isset($s['current_edition'])||!empty($s['original_claim']))
            &&($missing('original_verified')||isset($s['edition'])!==isset($s['current_edition'])),
        'commerce'=>(!empty($s['refund_requested'])||!empty($s['settlement_claim']))&&$missing('transaction_verified'),
        'transcripts'=>isset($s['speaker_verified'])!==isset($s['range_verified']),
        'image-generator'=>isset($s['requested_use'])&&(!isset($s['approved_use'])||$missing('likeness_consent')),
        'video'=>isset($s['clip_revision'])&&(!isset($s['current_revision'])||$missing('range_verified')),
        'hardware'=>!empty($s['physical_claim'])&&empty($s['measurement']),
        'development'=>isset($s['reproduced'])&&$missing('admin_scope'),
        'github'=>isset($s['tested_head'])&&(!isset($s['head'])||$missing('job_verified')),
        'annotation'=>isset($s['document_revision'])&&!isset($s['range_ref'])&&(!isset($s['current_revision'])||$missing('range_verified')),
        default=>false,
    };
}
