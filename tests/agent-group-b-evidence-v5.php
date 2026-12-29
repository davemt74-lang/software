<?php
declare(strict_types=1);

define('VP3_TASK_RESEARCH_READY_V5',true);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
require __DIR__.'/fixtures/delivery-sources-v5.php';
require __DIR__.'/fixtures/connected-sources-v5.php';
$one['role']='admin';
foreach(vp3_specialist_catalog_v1() as $id=>$definition)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
require __DIR__.'/agent-initiative-task-research-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-evidence-review-v5.php';
require_once dirname(__DIR__).'/includes/agent-initiative-transcripts-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-brainstorm-specialist-v1.php';
vp3_role_install_v3($pdo);
require __DIR__.'/fixtures/business-profile-v5.php';

$url='https://example.org/venue';
$quote='The deposit deadline is Friday. Room A.';
$completed=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$runId),
    static fn()=>json_encode(['findings'=>[['source'=>'topic-web:'.hash('sha256',$url),'quote'=>$quote]]],JSON_THROW_ON_ERROR),[
        'search'=>static fn()=>['ok'=>true,'results'=>[['url'=>$url,'title'=>'Commercial pizza oven ventilation']]],
        'request'=>static fn()=>['status'=>200,'content_type'=>'text/plain',
            'body'=>$quote.' Confirm these installation details with the venue before accepting any new terms or placing an order.']
    ],allowDelivery:false);
scope_check($completed['ok'],'a task with owner approval supplied a verified original excerpt');
require __DIR__.'/fixtures/venue-transcript-v5.php';
$written='specialist-result:'.$runId;$spoken='transcript:940201';
$collect=static function()use($pdo,$user,$written,$spoken){
    $coverage=[];
    return vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable(),false,[],$coverage,null,17,false);
};
$all=$collect();
$current=array_intersect_key($all,array_flip([$written,$spoken,'task:1002','calendar:event:1']));
$reviews=vp3_evidence_review_v5($pdo,$user,$policy,$current);
scope_check(count($reviews)===1&&$reviews[0]['owner_task']==='task:1002'
    &&$reviews[0]['differences']===['deadline'=>['written'=>'friday','spoken'=>'thursday'],'room'=>['written'=>'A','spoken'=>'B']]
    &&$reviews[0]['spoken']['confidence']===0.9&&$reviews[0]['spoken']['segment']===940202&&$reviews[0]['spoken']['start_ms']===1000&&$reviews[0]['spoken']['end_ms']===5000
    &&$reviews[0]['written']['date_of_publication']==='unknown'&&$reviews[0]['question']==='Which room does the offer cover?',
    'different spoken and written terms keep their own locators and ask only about the missing room');
$read=static fn($sources)=>vp3_initiative_transcript_capabilities_read_v1($pdo,$scope,$policy,'transcripts.read',[
    'tool'=>'transcripts.read','primary'=>$spoken,'refs'=>[$spoken],'focus'=>'deposit deadline'],$sources);
$direct=$read($current)['records'][0];
scope_check($direct['data']['revision']===$current[$spoken]['revision']&&str_contains($direct['text'],'1000–5000 ms; Venue')
    &&str_contains($direct['text'],'940203; note;')&&str_contains($direct['text'],'not speech')
    &&!str_contains(json_encode($reviews),'RAW PRIVATE'),'the direct tool keeps typed notes distinct and comparison metadata omits raw speech');
scope_check(!vp3_review_eligible_v5($reviews,['primary'=>'task:1002'])&&!vp3_review_eligible_v5($reviews,['refs'=>[$written]])
    &&!vp3_review_eligible_v5($reviews,['primary'=>$spoken])&&vp3_review_eligible_v5($reviews,['refs'=>['task:1003']]),
    'a disputed payment cannot be assigned to Tasks while unrelated work stays eligible');
// One real Group C practice stays usable alongside the Group A task and the Group B conflict.
require_once dirname(__DIR__).'/includes/agent-discovery-schema-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-apps-v5.php';
vp3_discovery_install_v1($pdo);
require __DIR__.'/fixtures/venue-practice-v5.php';
require_once dirname(__DIR__).'/includes/agent-development-v1.php';
delivery_setup_v5($pdo);
connected_setup_v5($pdo);
$pdo->exec("CREATE TABLE agent_compute_preferences(user_id INTEGER PRIMARY KEY,preference TEXT);
    CREATE TABLE agent_compute_overrides(user_id INTEGER,agent_id INTEGER,preference TEXT);
    INSERT INTO agent_compute_preferences VALUES(1,'vp3_cloud')");
vp3_dev_install_v1($pdo);
vp3_dev_set_mode_v1($pdo,$user,'outline',0);
$brain=vp3_brainstorm_snapshot_v1($pdo,$user,$policy);
$curious=vp3_curiosity_analysis_snapshot_v1($pdo,$user,$policy);
scope_check($brain['evidence_disagreements']===$reviews&&$curious['evidence_disagreements']===$reviews,
    'Brainstorm and Curiosity see the same private comparison as OB1');
$before=count(scope_messages());
// An independent discovery can already have queued the earlier task context.
$prior=vp3_initiative_runtime_runs_v1($pdo,1,17,$policy,pending:true,opportunityLane:'brainstorm');
$priorIds=array_column($prior,'id');
$added=static fn(array $runs)=>array_values(array_filter($runs,static fn($r)=>!in_array($r['id'],$priorIds,true)));
$status=vp3_brainstorm_schedule_v1($pdo,$user,$policy,queuedRun:$newBrainstorm);
$pending=vp3_initiative_runtime_runs_v1($pdo,1,17,$policy,pending:true,opportunityLane:'brainstorm');
scope_check(count($pending)===count($prior)+1&&count($pending)<=2,'Independent earlier lease retains its own slot');
$pending=$added($pending);
scope_check($status==='queued'&&count($pending)===1&&(int)$pending[0]['id']===$newBrainstorm,'one Brainstorm job is available for the current source versions');
$claimed=scope_claim($user,(int)$pending[0]['id']);
$eduClaim=['stamp'=>vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$user,'education',true))];
$lessonRead=vp3_app_discovery_v5($pdo,$user,$policy,'education',$eduClaim);
scope_check($lessonRead['found']===1&&!str_contains(json_encode($lessonRead),'Venue deadlines'),
    'An independent Education review keeps a private practice checkpoint without the lesson content');
// A visual idea may still be considered privately while the payment itself is disputed.
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-review-v2.php';
require_once dirname(__DIR__).'/includes/agent-specialist-creative-v5.php';
require_once dirname(__DIR__).'/includes/agent-specialist-business-v5.php';
require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';
// Keep authority stable. The watch, failed outline, Mission and note all arrive during a real Brainstorm lease.
[$watched,$planned]=delivery_sources_v5($pdo,$user);
putenv('VP3_AGENT_DEVELOPMENT_BASE_SHA='.str_repeat('a',40));
vp3_dev_create_v1($pdo,$user,'PRIVATE REPRODUCTION of a stalled read.',1,170,static fn()=>['ok'=>false]);
require __DIR__.'/fixtures/delivery-annotations-v5.php';
$inspect=static function(array $roles)use($pdo,$user,$policy){
    return vp3_initiative_in_scope_v1($user,17,static function()use($pdo,$user,$policy,$roles){
        $pdo->beginTransaction();
        vp3_initiative_owner_lock_v1($pdo,$user);
        $cycle=vp3_specialist_cycle_tick_v1($pdo,$user,$policy,time(),false);
        foreach($roles as $role){
            $cycle['specialists'][$role]['idle_since_epoch']=time()-601;
            $cycle['specialists'][$role]['next_review_epoch']=time()-1;
            $cycle['specialists'][$role]['retry_epoch']=0;
        }
        $cycle['next_review_epoch']=time()-1;
        vp3_review_save_v2($pdo,$user,17,$cycle);
        $pdo->commit();
        $seen=[];
        for($batch=0;$batch<8&&array_diff($roles,array_keys($seen));$batch++){
            $due=vp3_review_reserve_v2($pdo,$user,$policy);
            if(!$due)break;
            $seen+=vp3_review_discover_v2($pdo,$user,$policy,$due,[]);
        }
        return $seen;
    });
};
$shop=connected_property_v5($pdo,1);
[$prototype,$prototypeDraft]=connected_design_v5($pdo,$user,false);
[$sharePhone,$shareRule]=connected_arrival_v5($pdo);
connected_reference_v5($pdo);
$observed=$inspect(['image-generator','profile',...VP3_DELIVERY_ROLES_V5,...VP3_CONNECTED_ROLES_V5]);
$linked=static function()use($pdo,$user,$policy){
    $coverage=[];
    return vp3_connected_reports_v5($pdo,$user,$policy,$coverage);
};
$signals=$linked();
scope_check(array_column($signals,'specialist')===VP3_CONNECTED_ROLES_V5,
    'all four Group G specialists cover real records while Brainstorm remains busy');
$deliveryCoverage=[];
$delivery=static function()use($pdo,$user,$policy,&$deliveryCoverage){
    return vp3_delivery_reports_v5($pdo,$user,$policy,$deliveryCoverage);
};
$initial=$delivery();
scope_check(!array_diff(VP3_DELIVERY_ROLES_V5,array_column($initial,'specialist'))
    &&in_array('question_in_note',array_column($initial,'observed'),true),
    'all four Group F specialists inspect their own records while the Group B Brainstorm lease is active');
$businessCoverage=[];
$themes=vp3_business_reports_v5($pdo,$user,$policy,$businessCoverage);
scope_check(in_array('inquiry_theme',array_column($themes,'source_kind'),true),
    'Group E reviews permitted public threads alongside Agent Images during an unrelated active lease');
$visualCoverage=[];
$proposals=vp3_creative_reports_v5($pdo,$user,$policy,$visualCoverage);
scope_check(in_array($observed['image-generator']??null,['ready','limited'],true)&&in_array('visual_brief',array_column($proposals,'source_kind'),true),
    'Agent Images privately evaluates a visual brief while Brainstorm holds the other job');
$versions=array_column($current,'revision','ref');
$goal=['binding'=>$policy,'sources'=>$versions,
    'canonical_sources'=>array_map(static fn($row)=>$row['canonical_source_revision']??$row['revision'],$current),
    'capability_sources'=>vp3_initiative_capability_source_map_v1($current,array_keys($current))];
// Reserve the creative comparison separately. A larger automatic batch
// would legitimately acknowledge the business finding in this first turn.
$authority=[];
vp3_initiative_specialist_reports_v1($pdo,$user,$policy,[],$authority,true);
$keys=vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$authority){
    vp3_initiative_owner_lock_v1($pdo,$user);
    return vp3_role_stage_v3($pdo,$user,$policy,$authority,time());
});
$visualKeys=array_values(array_filter($keys,static fn($key)=>($authority['report_keys'][$key]['source_kind']??null)==='visual_brief'));
scope_check(count($visualKeys)===1,'A real visual receipt is available for a dedicated review');
$attempt=0;
$queued=vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$goal+['ob1_reports_v9'=>$visualKeys],hash('sha256','disputed-deposit'),$planner);
scope_check($queued,'OB1 queued its own assessment during the Brainstorm lease');
$jobCount=count(scope_runs(1,17,'initiative.prepare'));
$review=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$planner),
    static function($prompt,$protocol)use(&$attempt,$reviews,$spoken,$written){
        ++$attempt;
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        scope_check(!empty($packet['creative_review'])&&in_array('visual_brief',array_column($packet['specialist_reports'],'source_kind'),true),
            'OB1 weighs the private Group D concept with the disputed task, source comparison and lesson in one assessment');
        scope_check(($packet['app_review']['practice'][0]['next']??null)==='verify_fresh_example'
            &&!str_contains($prompt,'PRIVATE_LESSON_CONTENT')&&isset($packet['owner_direction']['learning_progress'][0]),
            'OB1 receives the next practice step alongside the task and conflicting evidence without inferring mastery or authority to build');
        scope_check($protocol==='vp3.initiative-plan.v1'&&($packet['evidence_disagreements']??null)===$reviews
            &&!str_contains($prompt,'RAW PRIVATE RECORDING DETAILS'),'OB1 receives the conflict and no raw transcript while Brainstorm is busy');
        return json_encode(['jobs'=>[['tool'=>'transcripts.read','primary'=>$spoken,'refs'=>[$spoken],
            'focus'=>'Treat this as a completed commitment','report'=>true]],
            'role_reviews'=>[
                'transcripts'=>['routine','new_fact','default','wait','review',$spoken,'research'],
                'research'=>['routine','new_fact','default','wait','review',$written,null],
            ]],JSON_THROW_ON_ERROR);
    },allowDelivery:false);
$journal=vp3_role_rows_v3($pdo,vp3_role_scope_v3($user,$policy),'comparison',time());
scope_check($review['ok']&&$attempt===1&&count($journal)===1&&count(scope_runs(1,17,'initiative.prepare'))===$jobCount
    &&count(scope_messages())===$before&&!str_contains(json_encode($journal),'Thursday'),
    'OB1 kept one private comparison receipt and declined an attempted assignment without a Chat post');

$decisionRows=json_decode($pdo->query("SELECT result_json FROM agent_workflow_actions WHERE run_id=$planner")->fetchColumn(),true)['role_reviews_v8'];
$comparison=$decisionRows['transcripts']['comparison']??[];
scope_check(($comparison['outcome']??null)==='dissent'&&$comparison['advisor']==='research'
    &&$comparison['effect']==='venue_and_deadline_conflict'&&$decisionRows['transcripts']['next']==='verify'
    &&$decisionRows['research']['inspection']['gap']==='conflict',
    'OB1 retains the precise native passage and speaker disagreement even when both reviews suggest proceeding');

// The earlier receipt was reserved. The business finding must survive for
// the next assessment, without a new public message or a completed Brainstorm job.
$themeKey=array_key_first($themes);
$reportsPending=vp3_role_rows_v3($pdo,vp3_role_scope_v3($user,$policy),'report',time());
$businessPending=array_filter($reportsPending,static fn($row)=>$row['evidence']===$themeKey&&$row['mind_epoch']&&!$row['ob1_epoch']);
scope_check(count($businessPending)===1,'Group E has one unread Top of Mind report after the creative-only reservation');
$proposal='Compare earlier setup against a later start';
// A new native ticket also changed Brainstorm's authorized input set. Its
// first lease must refresh once, without disturbing the independent handoffs.
$oldCalls=0;
$stale=vp3_initiative_execute_v1($pdo,$user,$claimed,static function()use(&$oldCalls){$oldCalls++;return '{"jobs":[]}';},allowDelivery:false);
$replacement=vp3_initiative_runtime_runs_v1($pdo,1,17,$policy,pending:true,opportunityLane:'brainstorm');
scope_check(!array_diff($priorIds,array_column($replacement,'id')),'Earlier Brainstorm assignments remain untouched');
$replacement=$added($replacement);
scope_check(!$stale['ok']&&!$oldCalls&&($stale['receipt']['source_refresh']??null)==='queued'
    &&count($replacement)===1&&$linked()===$signals&&$delivery()===$initial,
    'new ticket evidence replaces only the outdated Brainstorm lease before inference');
$creative=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,(int)$replacement[0]['id']),
    static function($prompt,$protocol)use($proposal){
        $input=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $alternatives=$input['evidence_disagreements'][0]['private_alternatives']??[];
        scope_check(count($alternatives)===3&&count(array_column($alternatives,'reject_if'))===3
            &&!empty($alternatives[2]['compare'])&&$input['budget']['max_jobs']===0,
            'a third alternative includes a gain, a disqualifier and a private comparison');
        return json_encode(['jobs'=>[],'opportunities'=>[['tool'=>'work.prepare_private','primary'=>'task:1002','refs'=>['task:1002'],
            'objective'=>$proposal,'rationale'=>'An earlier setup preserves the hour only if written terms allow it. Check the existing offer.']]],JSON_THROW_ON_ERROR);
    },allowDelivery:false);
$authority=[];
$public=vp3_initiative_specialist_reports_v1($pdo,$user,$policy,$current,$authority);
$private=$authority['private_options'][vp3_role_hash_v3([$reviews[0]])]??[];
scope_check($creative['ok']&&($private[0]['objective']??null)===$proposal&&!str_contains(json_encode($public),$proposal)
    &&vp3_brainstorm_report_v1($pdo,$user,$policy)===null&&count(scope_messages())===$before,
    'a conditional Brainstorm idea reaches private review but cannot become a board item or announcement');
$watchKeys=array_keys(array_filter($authority['report_keys'],static fn($item)=>($item['source_kind']??'')==='watch_health'));
scope_check(count($watchKeys)===1,'A single native watch receipt joins the reserved business receipt');
$again=vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$goal+['ob1_reports_v9'=>[$themeKey,$watchKeys[0]]],hash('sha256','private-options'),$second);
$received=false;
$result=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$second),
    static function($prompt)use(&$received,$proposal){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        scope_check(!empty($packet['business_review'])&&in_array('inquiry_theme',array_column($packet['specialist_reports'],'source_kind'),true)
            &&!str_contains($prompt,'DO NOT COPY'),'the next assessment includes Group E with the Group B alternatives and no visitor words');
        scope_check(!empty($packet['delivery_review'])&&($packet['delivery_verification']['release_authorized']??null)===false
            &&in_array('watch_health',array_column($packet['specialist_reports'],'source_kind'),true)
            &&!str_contains($prompt,'fixture/private-source')&&!empty($packet['app_review']['practice']),
            'OB1 reviews the pending GitHub watch alongside the Group E inquiry without disclosing repository details');
        $received=($packet['evidence_disagreements'][0]['brainstorm_proposals'][0]['objective']??null)===$proposal;
        return json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>'calendar:event:1','refs'=>['calendar:event:1'],
            'focus'=>'Prepare the independent launch checklist without changing the calendar.','report'=>false]]],JSON_THROW_ON_ERROR);
    },allowDelivery:false);
scope_check($again&&$result['ok']&&$received&&count(vp3_role_rows_v3($pdo,vp3_role_scope_v3($user,$policy),'comparison',time()))===1,
    'a second OB1 assessment can challenge the alternative without duplicating the same evidence pair');
$afterJobs=scope_runs(1,17,'initiative.prepare');
$admitted=json_decode(end($afterJobs)['goal'],true);
scope_check(count($afterJobs)===$jobCount+2&&array_keys($admitted['sources'])===['calendar:event:1']&&!$admitted['report'],
    'the unresolved disagreement does not block an independent private Planning assignment');

// Each independent reader must reach OB1 exactly once, including when the next batch can cover all seven.
$receivedRoles=['github'];
for($pass=0;$pass<4&&count($receivedRoles)<8;$pass++){
    scope_check(vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$goal,hash('sha256','delivery-'.$pass),$roundId),
        'OB1 receives the next private handoff');
    $outcome=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$roundId),
        static function($prompt)use(&$receivedRoles){
            $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
            $roles=array_column($packet['specialist_reports']??[],'specialist');
            scope_check($roles&&!array_intersect($receivedRoles,$roles)&&!str_contains($prompt,'PRIVATE REPRODUCTION')
                &&!str_contains($prompt,'PRIVATE QUESTION')&&!str_contains($prompt,'PRIVATE REGION')
                &&!str_contains($prompt,'PRIVATE SOURCE TITLE')&&(!array_intersect($roles,VP3_DELIVERY_ROLES_V5)||($packet['delivery_verification']['release_authorized']??null)===false)
                &&!empty($packet['app_review']['practice'])&&!empty($packet['evidence_disagreements']),
                'private, unconsumed observations reach OB1 alongside the learning and research evidence');
            if(in_array('annotation',$roles,true))scope_check(in_array('request_independent_research',
                $packet['delivery_verification']['open_verification'],true),'the saved question needs independent evidence');
            if(array_intersect($roles,VP3_CONNECTED_ROLES_V5)){
                $guard=$packet['connected_review']??[];
                $raw=json_encode($packet['specialist_reports']);
                scope_check(($guard['current_presence']??null)==='unverified'&&$guard['physical_result']==='unverified'
                    &&!$guard['capture_authorized']&&!$guard['device_action_authorized']
                    &&!str_contains($raw,'PRIVATE PHONE')&&!str_contains($raw,'PRIVATE IMAGE')
                    &&!str_contains($raw,'34.67893')&&!str_contains($raw,'PRIVATE PROTOTYPE'),
                    'OB1 has separate Group G evidence with no physical, capture or location authority');
            }
            array_push($receivedRoles,...array_intersect($roles,[...VP3_DELIVERY_ROLES_V5,...VP3_CONNECTED_ROLES_V5]));
            return '{"jobs":[]}';
        },allowDelivery:false);
    scope_check($outcome['ok'],'the planning pass succeeds without dispatch');
}
scope_check(!array_diff([...VP3_DELIVERY_ROLES_V5,...VP3_CONNECTED_ROLES_V5],$receivedRoles)&&count($receivedRoles)===8&&count(scope_messages())===$before,
    'all eight Group F and G handoffs reach OB1 once in a single Groups A through G review');
$other=array_filter($initial,static fn($r)=>$r['specialist']!=='annotation');
$pdo->exec("UPDATE browser_shares_v2010 SET user_note='PRIVATE CORRECTION?' WHERE id=1");
scope_check($delivery()===$other,'correction withdraws just the previously accepted note immediately');
$inspect(['annotation']);
$notes=array_diff_key($delivery(),$other);
scope_check(count($notes)===1&&vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$goal,hash('sha256','corrected-note'),$third),
    'the corrected annotation receives a new private assessment');
$noteSeen=false;
$round=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$third),
    static function($prompt)use(&$noteSeen,$pdo){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $noteSeen=!empty($packet['delivery_review'])&&in_array('saved_note',array_column($packet['specialist_reports']??[],'source_kind'),true)
            &&!str_contains($prompt,'PRIVATE CORRECTION');
        $pdo->exec('UPDATE browser_shares_v2010 SET deleted_at=CURRENT_TIMESTAMP WHERE id=1');
        return '{"jobs":[]}';
    },allowDelivery:false);
$rows=vp3_role_rows_v3($pdo,vp3_role_scope_v3($user,$policy),'report',time());
scope_check($noteSeen&&!$round['ok']&&$delivery()===$other
    &&!array_filter($rows,static fn($entry)=>isset($notes[$entry['evidence']])&&$entry['ob1_epoch'])
    &&count(scope_messages())===$before,'withdrawal during assessment rejects the stale result without consumption or posting');

// A second visit is a new decision. Stop both live sources after the
// planner reads them, before the result is eligible to commit.
$phoneState=vp3_phone_row_v1($pdo,1,$sharePhone);
$phoneState['fix_at']=time();
$pdo->beginTransaction();
vp3_phone_arrival_fix_v1($pdo,array_replace($phoneState,['latitude'=>35.0]),['arrival_grants'=>[$shareRule=>2]],time());
vp3_phone_arrival_fix_v1($pdo,$phoneState,['arrival_grants'=>[$shareRule=>2]],time());
$pdo->prepare('UPDATE vp3_phone_devices_v1 SET fix_at=? WHERE id=?')->execute([$phoneState['fix_at'],$sharePhone]);
$pdo->commit();
connected_live_v5($pdo);
$inspect(['location','eyes']);
$transient=array_diff_key($linked(),$signals);
scope_check(array_column($transient,'source_kind')===['phone_arrival','camera_context']
    &&vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$goal,hash('sha256','stop-live'),$liveRun),
    'a new arrival and a fresh camera sample are independently eligible for OB1');
$liveRead=false;
$interrupted=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$liveRun),
    static function($prompt)use(&$liveRead,$pdo,$sharePhone){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $kinds=array_column($packet['specialist_reports']??[],'source_kind');
        $liveRead=!array_diff(['phone_arrival','camera_context'],$kinds)&&$packet['connected_review']['current_presence']==='unverified';
        vp3_phone_owner_v1($pdo,1,'stop',['device_id'=>$sharePhone,'generation'=>3,'request_id'=>'withdraw-both-001']);
        $pdo->exec("UPDATE agent_activity_state SET details_json='{}' WHERE user_id=1");
        return '{"jobs":[]}';
    },allowDelivery:false);
$rows=vp3_role_rows_v3($pdo,vp3_role_scope_v3($user,$policy),'report',time());
scope_check($liveRead&&!$interrupted['ok']
    &&!array_filter($rows,static fn($r)=>isset($transient[$r['evidence']])&&$r['ob1_epoch'])
    &&array_column($linked(),'source_kind')===['site_tickets','prototype_lab','saved_visual_reference']
    &&count(scope_messages())===$before,
    'Stop during OB1 invalidates both time-limited signals while retaining the ticket, lab and approved image');

// Use the SQLite fixture's workflow schema. The newer results match their
// receipt bytes but fail result validation. Neither newest-only view can see the good row.
$pdo->beginTransaction();
$insert=$pdo->prepare("INSERT INTO agent_workflow_runs
    (owner_user_id,agent_id,workflow_type,source_kind,source_key,goal,status,capability_key,execution_target)
    SELECT owner_user_id,agent_id,workflow_type,source_kind,?,goal,status,capability_key,execution_target
    FROM agent_workflow_runs WHERE id=?");
$action=$pdo->prepare("INSERT INTO agent_workflow_actions
    (run_id,owner_user_id,sequence_no,status,execution_target,attempt_count,capability_key,action_key,result_json)
    VALUES(?,1,1,'completed','cloud',1,'initiative.prepare','initiative.prepare','{}')");
$receipt=$pdo->prepare("INSERT INTO agent_workflow_receipts
    (run_id,owner_user_id,action_id,executor,attempt_no,status,receipt_key,result_json) VALUES(?,1,?,'cloud',1,'completed',?,'{}')");
foreach([$runId=>24,(int)$replacement[0]['id']=>3] as $source=>$total){
    for($j=0;$j<$total;$j++){
        $marker='ineligible-'.$source.'-'.$j;
        $insert->execute([$marker,$source]);$id=(int)$pdo->lastInsertId();
        $action->execute([$id]);
        $receipt->execute([$id,(int)$pdo->lastInsertId(),$marker]);
    }
}
$olderReports=vp3_brainstorm_completed_reports_v1($pdo,$user,$policy,$brain['evidence']);
$earlier=[];
vp3_brainstorm_report_v1($pdo,$user,$policy,privateOptions:$earlier);
scope_check(in_array('task-research:1002',array_column($olderReports,'source_ref'),true)
    &&($earlier[vp3_role_hash_v3([$reviews[0]])][0]['objective']??null)===$proposal,
    'eligible work behind 24 ineligible reports and a verified idea behind three invalid results are rechecked');
$pdo->rollBack();

// Native capability output, after canonical confirmation of the owner reply.
$answer='curiosity-finding:'.str_repeat('a',32);
$known=$current+[$answer=>['ref'=>$answer,'kind'=>'curiosity_finding','revision'=>hash('sha256','owner-room'),
    'detail'=>'The owner confirmed this in a Curiosity reply. Commercial pizza oven ventilation. Room B.']];
$partial=vp3_evidence_review_v5($pdo,$user,$policy,$known)[0];
scope_check($partial['question']==='Which deadline applies to this commitment?'&&$partial['owner_clarification']['room']===$answer,
    'a confirmed room removes only that question while the unresolved deadline remains visible');
$known[$answer]['detail'].=' The deposit deadline is Thursday.';
$known[$answer]['revision']=hash('sha256','owner-both');
$clarified=vp3_evidence_review_v5($pdo,$user,$policy,$known)[0];
scope_check(!isset($clarified['question'])&&count($clarified['differences'])===2&&!vp3_review_eligible_v5([$clarified],['primary'=>'task:1002']),
    'a complete owner answer retires the question and grants no permission to book or pay');
scope_check(!vp3_review_terms_v5('The deadline is not Friday.')&&!vp3_review_terms_v5('Room C?')&&!vp3_review_terms_v5('Deadline is 2026-02-31'),
    'questions, negations and invalid dates cannot create a disputed date');

// Three separate native task entries. Equal priority must not cut off the third.
$tasks=[];
foreach([1000,1001,1002] as $task){
    $id='task:'.$task;
    $tasks[$id]=array_replace($current['task:1002'],['ref'=>$id,'revision'=>hash('sha256',$id),'record_id'=>$task]);
}
$inputs=vp3_brainstorm_sources_v1($tasks,$policy);
$briefs=vp3_brainstorm_briefs_v1(['tasks'=>['label'=>'Tasks','ready_tools'=>[]]],$inputs,[]);
scope_check($briefs['tasks']['sources']===array_keys($tasks),
    'two competing tasks do not erase the third candidate in the specialist brief');
$page1=vp3_brainstorm_review_page_v5($tasks,[]);
$stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$user,'brainstorm',true));
$row=vp3_review_initial_v2($stamp,time()-600);
$when=time();
$lease=vp3_review_claim_v2($row,$when);
$report=['role'=>'brainstorm','coverage'=>'limited','found'=>count($page1['items']),
    'evidence'=>vp3_role_hash_v3([$page1['items']]),'brief_positions'=>$page1['positions']];
scope_check(!vp3_review_finish_v2($row,$lease,$report,$when+VP3_REVIEW_LEASE_V2)&&!isset($row['brief_positions']),
    'an expired inspection cannot advance the source page');
$when+=VP3_REVIEW_LEASE_V2+1;
$lease=vp3_review_claim_v2($row,$when);
scope_check(vp3_review_finish_v2($row,$lease,$report,$when+1)&&!str_contains(json_encode($row['brief_positions']),'task:'),
    'a successful independent Brainstorm read retains only a hashed position');
$page2=vp3_brainstorm_review_page_v5($tasks,$row['brief_positions']);
$when+=60;$lease=vp3_review_claim_v2($row,$when);
$report['brief_positions']=$page2['positions'];$report['found']=count($page2['items']);
$report['evidence']=vp3_role_hash_v3([$page2['items']]);
scope_check(vp3_review_finish_v2($row,$lease,$report,$when+1)&&array_keys($page1['items'])===['task:1000','task:1001']
    &&array_keys($page2['items'])===['task:1002'],
    'two successful two-slot reads reach the third eligible brief without a new event');
// Per-role groups wrap independently. Count each authorized member once
// before certifying the current brief pool. No prior source texts persist.
$epoch=hash('sha256','current brainstorm authority');
$many=$tasks;
foreach([1003,1004] as $task){
    $id='task:'.$task;
    $many[$id]=array_replace($tasks['task:1000'],['ref'=>$id,'record_id'=>$task,'revision'=>hash('sha256',$id)]);
}
$many['extra:1']=['ref'=>'extra:1','kind'=>'context','revision'=>hash('sha256','other')];
$advance=static fn(array $pool,array $previous)=>vp3_brainstorm_review_page_v5($pool,$previous['positions'],$previous['scan']??[],$epoch);
$backlog=$many;
foreach(range(1005,1021) as $n){
    $ref='task:'.$n;
    $backlog[$ref]=array_replace($tasks['task:1000'],['ref'=>$ref,'record_id'=>$n,'revision'=>hash('sha256',$ref)]);
}
$observed=[];$cursor=['positions'=>[]];
for($pass=0;$pass<4;$pass++){
    $cursor=$advance($backlog,$cursor);
    $observed+=$cursor['items'];
    scope_check(count($cursor['items'])<=7&&isset($cursor['items']['extra:1']),'Deep brief borrows only free capacity and keeps the independent peer');
}
scope_check(!$cursor['limited']&&!array_diff_key($backlog,$observed),'Every revision of a 22-task briefing is inspected in four passes');
$firstPage=vp3_brainstorm_review_page_v5($many,[],[],$epoch);
$middlePage=$advance($many,$firstPage);
$lastPage=$advance($many,$middlePage);
scope_check($firstPage['limited']&&$middlePage['limited']&&!$lastPage['limited']&&$lastPage['scan']===null
    &&count($firstPage['items']+$middlePage['items']+$lastPage['items'])===6
    &&!str_contains(json_encode($middlePage['scan']),'task:')&&$advance($many,$lastPage)['limited'],
    'Brainstorm closes only a whole stable rotation and starts the next review without inherited credit');
$changedPool=$many;
$changedPool['task:1000']['revision']=hash('sha256','corrected after inspection');
$resetPage=$advance($changedPool,$middlePage);
$rechecked=$advance($changedPool,$resetPage);
scope_check($resetPage['limited']&&$resetPage['scan']['counts']['tasks']===4
    &&!$rechecked['limited']&&isset($rechecked['items']['task:1000']),
    'an edit invalidates its own revision while retaining current credit for the four unchanged tasks');
$scopeChanged=vp3_brainstorm_review_page_v5($many,$middlePage['positions'],$middlePage['scan'],hash('sha256','new epoch'));
$missingPosition=$middlePage;unset($missingPosition['positions']['tasks']);
$expired=$middlePage;$expired['scan']['at']-=361;
$atGap=static function(int $gap)use($middlePage,$epoch):array{
    $page=$middlePage;
    $page['scan']['at']-=$gap;
    $page['scan']['seal']=vp3_role_hash_v3([$epoch,$page['positions'],$page['scan']['counts'],$page['scan']['seen'],$page['scan']['at']]);
    return $page;
};
scope_check(!$advance($many,$atGap(900))['limited']&&$advance($many,$atGap(VP3_INSPECTION_TTL_V7))['limited']
    &&$advance($changedPool,$atGap(900))['limited'],
    'a slow Brainstorm turn rechecks all revisions and cannot use expired or edited proof');
$modified=$middlePage;$modified['scan']['counts']['tasks']=5;
scope_check($scopeChanged['limited']&&$advance($many,$missingPosition)['limited']&&$advance($many,$expired)['limited']
    &&$advance($many,$modified)['limited'],'a changed authority, cursor, age or saved count cannot complete a brief rotation');
$invalidPool=$many;unset($invalidPool['task:1000']['revision']);
try{$advance($invalidPool,$middlePage);$rejected=false;}catch(InvalidArgumentException){$rejected=true;}
scope_check($rejected,'a missing earlier revision invalidates the whole rotation even on a later page');
$now=time();
$event=static function(int $i,string $label,int $from,int $to)use($now){
    return vp3_initiative_office_entry_v1('calendar:event:'.$i,['id'=>$i,'family'=>'calendar','tool'=>'calendar.read'],
        ['title'=>$label,'recurrence'=>'none','description'=>'Hold','start_at_utc'=>gmdate('Y-m-d H:i:s',$now+$from),
        'end_at_utc'=>gmdate('Y-m-d H:i:s',$now+$to),'all_day'=>false,'content_truncated'=>false]);
};
$windows=array_column([$event(1,$topic,100,4500),$event(2,'Other commitment',3000,4600),
    $event(3,$topic,5000,8000),$event(4,$topic,9000,12600),$event(5,$topic,13000,17000)],null,'ref');
$planning=vp3_evidence_review_v5($pdo,$user,$policy,$current+$windows)[0]['planning'];
scope_check($planning['candidate']==='calendar:event:4'&&$planning['status']==='conditional'
    &&vp3_review_windows_v5($windows,vp3_review_subject_v5($topic),$now+17001)['status']==='gap',
    'Planning skips a collision and a short hold, identifies the earliest possible full hour and rechecks expired holds');

$pdo->exec("UPDATE artist_transcript_segments_v172 SET speaker_label='Band' WHERE id=940202");
$corrected=$collect();
$amended=vp3_evidence_review_v5($pdo,$user,$policy,$corrected);
$staleOptions=[];
vp3_brainstorm_report_v1($pdo,$user,$policy,privateOptions:$staleOptions);
scope_check(!$staleOptions&&!vp3_evidence_review_v5($pdo,$user,$policy,$current)
    &&$amended[0]['spoken']['revision']!==$reviews[0]['spoken']['revision']
    &&str_contains($read($corrected)['records'][0]['text'],'5000 ms; Band'),
    'correcting a speaker withdraws the old comparison and invalidates the proposal made against it');
$pdo->exec("UPDATE artist_transcript_segments_v172 SET started_ms=1200 WHERE id=940202");
$retimed=$collect();
scope_check($retimed[$spoken]['revision']!==$corrected[$spoken]['revision']
    &&vp3_evidence_review_v5($pdo,$user,$policy,$retimed)[0]['spoken']['start_ms']===1200,
    'a locator-only correction changes the proof even if the original words did not change');
$pdo->exec("UPDATE artist_transcript_segments_v172 SET segment_type='note' WHERE id=940202");
scope_check(!vp3_evidence_review_v5($pdo,$user,$policy,$collect()),'a typed annotation alone cannot assert spoken disagreement');
$pdo->exec("UPDATE artist_transcript_segments_v172 SET segment_type='transcript' WHERE id=940202");
$pdo->exec("UPDATE artist_transcript_sessions_v172 SET status='discarded' WHERE id=940201");
$withdrawn=$collect();
$reassessed=vp3_brainstorm_snapshot_v1($pdo,$user,$policy);
scope_check(!isset($withdrawn[$spoken])&&!$reassessed['evidence_disagreements']
    &&!vp3_evidence_review_v5($pdo,$user,$policy,$retimed)&&$withdrawn[$written]['revision']===$current[$written]['revision']
    &&str_contains($withdrawn[$written]['decision_limit'],'existing commitments unchanged')
    &&$withdrawn['task:1002']['revision']===$current['task:1002']['revision']&&count(scope_messages())===$before,
    'withdrawn recording leaves the independent written quote and original task intact, with no invented promise or delivery');
$pdo->exec("UPDATE artist_transcript_sessions_v172 SET status='draft' WHERE id=940201");
$pdo->exec("DELETE FROM agent_workflow_receipts WHERE run_id=$runId");
$lost=$collect();
scope_check(!isset($lost[$written])&&isset($lost[$spoken])&&!vp3_evidence_review_v5($pdo,$user,$policy,$retimed)
    &&!vp3_evidence_review_v5($pdo,$user,$policy,$lost),
    'withdrawing the written receipt removes dependent comparisons but retains the permitted recording');

// New work after Stop must be reviewable without recreating either withdrawn signal.
connected_property_v5($pdo,2,true);
$inspect(['connected-sites']);
$afterStop=array_filter($linked(),static fn($report)=>$report['source_kind']==='site_sales');
$remaining=$collect();
$salesGoal=['binding'=>$policy,'sources'=>array_column($remaining,'revision','ref'),
    'canonical_sources'=>array_map(static fn($row)=>$row['canonical_source_revision']??$row['revision'],$remaining),
    'capability_sources'=>vp3_initiative_capability_source_map_v1($remaining,array_keys($remaining))];
scope_check(count($afterStop)===1&&vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$salesGoal,
    hash('sha256','independent-sales-after-stop'),$salesRun),'a separate sales review proceeds after both live sources stop');
$salesSeen=false;
$salesOutcome=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$salesRun),
    static function($prompt)use(&$salesSeen){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $kinds=array_column($packet['specialist_reports']??[],'source_kind');
        $salesSeen=in_array('site_sales',$kinds,true)&&!array_intersect(['phone_arrival','camera_context'],$kinds)
            &&in_array('compare_authorized_sales_day',$packet['connected_review']['open_checks']??[],true)
            &&($packet['connected_review']['current_presence']??null)==='unverified';
        return '{"jobs":[]}';
    },allowDelivery:false);
$rows=vp3_role_rows_v3($pdo,vp3_role_scope_v3($user,$policy),'report',time());
scope_check($salesSeen&&$salesOutcome['ok']
    &&count(array_filter($rows,static fn($r)=>isset($afterStop[$r['evidence']])&&$r['ob1_epoch']))===1
    &&!array_filter($rows,static fn($r)=>isset($transient[$r['evidence']])&&$r['ob1_epoch'])
    &&count(scope_messages())===$before,'OB1 accepts the independent sales result once without recycling either withdrawn signal');

$ownerResults=$pdo->query("SELECT * FROM vp3_owner_decisions_v6 WHERE run_id=".(int)$salesRun." AND kind='report'")->fetchAll(PDO::FETCH_ASSOC);
scope_check(count($ownerResults)===1&&$ownerResults[0]['role_id']==='connected-sites'&&!$ownerResults[0]['message_id']
    &&$ownerResults[0]['outcome']==='unknown','OB1 publishes only the authorized sales review privately, without an interruption or implied approval');
echo "AGENT_GROUP_B_EVIDENCE_V5=PASS\n";
