<?php
declare(strict_types=1);

/**
 * Phase 7 private worker. One process, one continuously held test DB, no HTTP bootstrap.
 * The supervisor owns timing. This script never writes a completion time or advances a
 * review cursor. Only the product's readers, scheduler and journal do that.
 */
if(PHP_SAPI!=='cli'||($argv[1]??null)!=='--stdio')exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';

function check7(bool $ok,string $why):void {
    if(!$ok)throw new RuntimeException($why);
}
function spend7(string $prompt):void {
    $GLOBALS['trialInput7']=($GLOBALS['trialInput7']??0)+strlen($prompt);
    static $spent=0;
    // Provider fixtures can return only private, non-executing JSON. Keep a separate
    // count even when a request fails before its journal entry is acknowledged.
    if(++$spent>6000)throw new RuntimeException('Test owner budget exhausted');
    $GLOBALS['trialCalls7']=$spent;
}

function answer7(string $answer):string {
    $GLOBALS['trialOutput7']=($GLOBALS['trialOutput7']??0)+strlen($answer);
    return $answer;
}

function emit7(array $value):void {
    echo json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
    fflush(STDOUT);
}
function reading7(int $id,string $role,string $status,array $receipt,array $old,array $row,int $i,int $start):array {
    return ['role'=>$role,'owner'=>$id,'status'=>$status,'count'=>$row['found'],
        'attempt'=>$row['attempt_epoch'],'due'=>vp3_review_eligible_at_v2($old),
        'detail'=>vp3_review_detail_v7($row['coverage_detail']??[]),
        'observed'=>(int)$receipt['observed_epoch'],'next'=>vp3_review_eligible_at_v2($row),
        'checked'=>$row['checked_epoch'],'receipt'=>(int)$receipt['id'],'source'=>$receipt['evidence'],
        'changed'=>($old['evidence']??null)!==$receipt['evidence'],'batch'=>$i,'batch_ms'=>round((hrtime(true)-$start)/1e6,2)];
}

// A new deadline can come due while OB1 is running, even after the explicit read
// pass. Read the actual journal entries made by the scheduler as a second writer.
function scheduled7(PDO $db,array $owner,array $policy,array $before,int $lastId,int $start):array {
    $scope=vp3_role_scope_v3($owner,$policy);
    $state=vp3_review_load_v2($db,$scope[0],$scope[1]);
    $out=[];
    foreach(vp3_role_rows_v3($db,$scope,'inspection',time()) as $receipt){
        if($receipt['id']<=$lastId)continue;
        $role=$receipt['role_id'];$row=$state['specialists'][$role];
        $status=$receipt['status'];$old=$before['specialists'][$role];
        check7(($receipt['mind_epoch']>0)===($status!=='unavailable')&&$status===$row['coverage']&&$receipt['item_count']===$row['found'],
            'Scheduled inspection proof mismatch');
        check7($status==='ready'?(int)$receipt['observed_epoch']===$row['checked_epoch']:
            $row['checked_epoch']===$old['checked_epoch'],'Invalid scheduled credit');
        $out[]=reading7(1,$role,$status,$receipt,$old,$row,5,$start)+['via'=>'scheduler'];
    }
    return $out;
}

function inspect7(PDO $db,array $owner,array $policy):array {
    $id=(int)$owner['id'];$agent=vp3_initiative_binding_agent_v1($policy);
    return vp3_initiative_in_scope_v1($owner,$agent,static function()use($db,$owner,$policy,$id,$agent){
        $inspections=[];
        $state=vp3_review_load_v2($db,$id,$agent);
        if($state['invalid']??[])throw new RuntimeException('Invalid primary review storage');
        for($i=0;$i<5&&$state['next_review_epoch']<=time();++$i){
            $start=hrtime(true);
            $claims=vp3_review_reserve_v2($db,$owner,$policy);
            if(!$claims)break;
            $prior=$state['specialists'];
            $accepted=vp3_review_discover_v2($db,$owner,$policy,$claims,[]);
            $state=vp3_review_load_v2($db,$id,$agent);
            $receipts=array_column(vp3_role_rows_v3($db,vp3_role_scope_v3($owner,$policy),'inspection',time()),null,'role_id');
            foreach($claims as $role=>$claim){
                $row=$state['specialists'][$role];$old=$prior[$role];$receipt=$receipts[$role]??[];
                $status=$accepted[$role]??'rejected';
                check7(isset($accepted[$role])&&$receipt&&$receipt['status']===$status&&($receipt['mind_epoch']>0)===($status!=='unavailable'),
                    'No matching Top of Mind receipt for '.$role);
                check7($status==='ready'?(int)$receipt['observed_epoch']===$row['checked_epoch']:
                    $row['checked_epoch']===$old['checked_epoch'],'Invalid coverage credit for '.$role);
                check7($receipt['authority']===$claim['epoch']&&$receipt['item_count']===$row['found'],'Role proof mismatch');
                $inspections[]=reading7($id,$role,$status,$receipt,$old,$row,$i,$start);
            }
        }
        return $inspections;
    });
}

// The primary test has a single database writer. Reconstruct the oldest authorized
// receipts independently while the provider is running, before any acknowledgment.
// No journal identifiers are sent to the model.
function offered7(PDO $db,array $owner,array $roles):array {
    $history=array_filter($roles,static fn($spec)=>isset($spec['inspection_history']));
    if(!$history)return [];
    $scope=vp3_role_scope_v3($owner,vp3_initiative_policy_v1($owner,17));
    $access=vp3_specialist_cycle_access_v1($db,$owner);
    $q=$db->prepare("SELECT id,role_id,authority,status,observed_epoch,item_count,superseded_by
        FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND kind='inspection' AND mind_epoch>0 AND ob1_epoch=0 AND expiry_epoch>?
        AND status IN ('ready','limited','unconfigured','queue_only') ORDER BY id");
    $q->execute([...$scope,time()]);
    $offered=[];$visible=[];$epochs=[];
    foreach($q as $row){
        $id=$row['role_id'];
        if(!isset($history[$id])||empty($access[$id]['allowed'])||$access[$id]['activity_mode']!=='proactive')continue;
        $epochs[$id]??=vp3_role_epoch_v3($owner,$id,$access[$id]);
        if($row['authority']!==$epochs[$id]||count($offered[$id]??[])>=VP3_INSPECTION_BATCH_V7)continue;
        $offered[$id][]=(int)$row['id'];
        $visible[$id][]=['at'=>(int)$row['observed_epoch'],'coverage'=>$row['status'],
            'count'=>(int)$row['item_count'],'historical'=>$row['superseded_by']!==null];
    }
    foreach($history as $id=>$spec)check7(($visible[$id]??null)===$spec['inspection_history'],
        'The planner received a different observation from the oldest eligible receipt');
    return $offered;
}

function execute7(PDO $db,array $owner,array $claim):array {
    global $definitions;
    $start=hrtime(true);$model=[];
    $result=vp3_initiative_execute_v1($db,$owner,$claim,
        static function(string $prompt,string $protocol)use(&$model,$definitions,$db,$owner):string {
            check7(!$db->inTransaction()&&$protocol==='vp3.initiative-plan.v1','Unexpected model call');
            check7(!str_contains($prompt,'OTHER_OWNER_CALENDAR_FIXTURE')&&!str_contains($prompt,'Other owner task'),
                'Cross-owner data in the model context');
            spend7($prompt);
            $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
            $roles=$packet['specialists']??[];
            check7(!array_diff_key($definitions,$roles)&&isset($roles['ob1']),'Planner roster incomplete');
            $history=[];
            foreach($roles as $role=>$spec)if(isset($spec['inspection_history'])){
                check7($role!=='ob1'&&!empty($spec['idle_review_due'])&&array_is_list($spec['inspection_history']),
                    'Unscoped history');
                foreach($spec['inspection_history'] as $summary)
                    check7(array_keys($summary)===['at','coverage','count','historical'],'Unsafe inspection metadata');
                $history[$role]=count($spec['inspection_history']);
            }
            $model=['history'=>$history,'offered'=>offered7($db,$owner,$roles),'participants'=>count($roles),
                'bytes'=>strlen($prompt),'evidence'=>count($packet['evidence']??[]),
                'idle'=>array_keys(array_filter($roles,static fn($r)=>!empty($r['idle_review_due']))),
                'reports'=>count($packet['specialist_reports']??[]),'simulated'=>true,'spend'=>0];
            // This provider is deliberately read-only. Team decisions run in matched native
            // fixtures. An empty model answer is never proof of an independent discovery.
            return answer7('{"jobs":[]}');
        },allowDelivery:false);
    $run=(int)$claim['run_id'];
    // App discovery also uses initiative.plan. Require the actual owner, lane, action and
    // matching completed receipt for both paths. Only OB1 may read specialist inspections.
    $q=$db->prepare("SELECT r.id,r.goal,r.status,a.status AS action_status,a.error_class,a.completed_at,
        a.result_json,p.result_json AS receipt_json
        FROM agent_workflow_runs r JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
        JOIN agent_workflow_receipts p ON p.action_id=a.id AND p.run_id=r.id AND p.owner_user_id=r.owner_user_id
        WHERE r.id=? AND r.owner_user_id=? AND r.agent_id=17 AND r.source_kind='agent_initiative'
        AND r.capability_key='initiative.plan' AND a.capability_key=r.capability_key AND a.id=?
        AND r.execution_target='cloud' AND a.execution_target='cloud' AND p.executor='cloud'
        AND p.id=? AND p.status='completed' AND p.attempt_no=a.attempt_count");
    $q->execute([$run,$owner['id'],$claim['action']['id'],$result['receipt']['receipt_id']??0]);
    $saved=$q->fetch(PDO::FETCH_ASSOC);
    $goal=json_decode($saved['goal']??'{}',true,16,JSON_THROW_ON_ERROR);
    $lane=$goal['opportunity_lane']??'ob1';
    $policy=vp3_initiative_policy_v1($owner,17);
    $scope=vp3_role_scope_v3($owner,$policy);
    $native=$saved&&$saved['status']==='completed'&&($goal['binding']??null)===$policy
        &&vp3_initiative_runtime_assessment_v1($saved)!==null;
    $q=$db->prepare("SELECT id,role_id,kind,status,ob1_epoch FROM vp3_role_journal_v3
        WHERE ".VP3_ROLE_WHERE_V3." AND run_id=? AND kind IN ('inspection','assessment') ORDER BY id");
    $q->execute([...$scope,$run]);$acks=[];$proof=0;
    foreach($q as $row){
        if($row['kind']==='inspection'&&$row['ob1_epoch']>0)$acks[$row['role_id']][]=(int)$row['id'];
        elseif($row['kind']==='assessment'&&$row['role_id']==='ob1'&&$row['status']==='verified'&&!$proof)$proof=(int)$row['id'];
        else throw new LogicException('Unconfirmed journal entry');
    }
    $native=$native&&($model['offered']??null)===$acks;
    if($lane==='app_suggestions'){
        $data=json_decode($saved['result_json'],true,64,JSON_THROW_ON_ERROR);
        $native=$native&&!$acks&&!$proof&&!empty($goal['canvas_candidate_sources'])
            &&($data['specialist_receipt']['specialist_key']??'')==='app-suggestions';
    }else{
        $native=$native&&$lane==='ob1'&&$proof>0;
    }
    return ['id'=>$run,'lane'=>$lane,'native'=>$native,'ok'=>!empty($result['ok']),'reason'=>$result['reason']??'unverified',
        'assessment'=>$proof,'read'=>$acks,'provider'=>$model,'ms'=>round((hrtime(true)-$start)/1e6,2)];
}

// A lost snapshot stays a failed attempt. Only expose a link for a native
// pre-inference refresh or its verified, private completion. No source text.
function refresh7(PDO $db,array $owner,array $goal,array $claim,array $result,int $calls):array {
    $creative=$goal['tool']==='brainstorm.explore';
    $role=$creative?'brainstorm':'curiosity';
    $lane=$creative?'brainstorm':'curiosity_analysis';
    $ref=$role.'-context:1:17';
    $revision=$goal['sources'][$ref]??null;
    $policy=vp3_initiative_policy_v1($owner,17);
    $parent=$goal['replaces_run_id']??0;
    $depth=$goal[$role.'_rebuild']??0;
    $ok=$result['ok']===true;
    $receipt=$result['receipt']['receipt_id']??0;
    check7((int)$owner['id']===1&&($goal['binding']??null)===$policy&&($goal['primary']??null)===$ref
        &&($goal['opportunity_lane']??null)===$lane&&($goal['report']??null)===false
        &&is_string($revision)&&preg_match('/^[a-f0-9]{64}$/D',$revision)
        &&$goal['sources']===[$ref=>$revision]&&($goal['canonical_sources']??null)===$goal['sources']
        &&is_int($depth)&&is_int($parent)&&$parent>=0&&($parent>0)===($depth>0)
        &&$receipt>0&&($result['receipt']['duplicate']??null)===false,'Invalid analysis scope');
    $q=$db->prepare("SELECT r.goal,a.error_class,a.result_json FROM agent_workflow_runs r
        JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
        JOIN agent_workflow_receipts p ON p.run_id=r.id AND p.action_id=a.id AND p.owner_user_id=r.owner_user_id
        WHERE r.id=? AND a.id=? AND p.id=? AND r.owner_user_id=1 AND r.agent_id=17
        AND r.source_kind='agent_initiative' AND r.capability_key='initiative.prepare' AND a.capability_key=r.capability_key
        AND r.execution_target='cloud' AND a.execution_target='cloud' AND p.executor='cloud'
        AND r.status=? AND r.status=a.status AND a.status=p.status AND a.completed_at IS NOT NULL
        AND a.attempt_count=1 AND p.attempt_no=1 AND p.error_class=a.error_class AND p.result_json=a.result_json");
    $q->execute([$claim['run_id'],$claim['action']['id'],$receipt,$ok?'completed':'failed']);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    check7($row&&json_decode($row['goal'],true,32,JSON_THROW_ON_ERROR)===$goal,'Unmatched analysis receipt');
    $proof=json_decode($row['result_json'],true,64,JSON_THROW_ON_ERROR);
    if(!$ok){
        check7($calls===0&&$row['error_class']==='initiative_unconfirmed'&&($result['receipt']['source_refresh']??null)==='queued'
            &&($proof['failure_cause']??null)==='source_changed'&&($proof['changed_source']??null)===$lane
            &&($proof['failure_phase']??null)==='sources'&&($proof['change_kind']??null)==='revised'
            &&($proof['change_checkpoint']??null)==='collecting'
            &&($proof['source_revision']??null)===substr(hash('sha256',json_encode($goal['sources'],JSON_THROW_ON_ERROR)),0,12),
            'Unconfirmed analysis refresh');
    }else{
        $output=$proof['initiative_tool_result']['output']??[];
        check7($calls===1&&$row['error_class']===''&&$parent>0&&(string)($proof['replaces_run_id']??'')===(string)$parent
            &&($proof['initiative_delivery']??null)==='private'&&($proof['specialist_receipt']['specialist_key']??null)===$role
            &&($output['context_ref']??null)===$ref&&($output['context_revision']??null)===$revision
            &&($output['type']??null)===($creative?'initiative_brainstorm_report':'initiative_curiosity_analysis'),
            'Unconfirmed replacement analysis');
    }
    return ['parent'=>$parent,'depth'=>$depth,'receipt'=>(int)$receipt,'revision'=>$revision,
        'scope'=>hash('sha256',json_encode([$policy,$ref],JSON_THROW_ON_ERROR))];
}

function prepare7(PDO $db,array $owner):array {
    $records=[];
    $jobs=$db->query("SELECT id,goal FROM agent_workflow_runs WHERE owner_user_id=1 AND agent_id=17
        AND capability_key='initiative.prepare' AND source_kind='agent_initiative' AND status='approved' ORDER BY id LIMIT 4");
    foreach($jobs->fetchAll() as $job){
        $goal=json_decode($job['goal'],true,32,JSON_THROW_ON_ERROR);
        $tool=$goal['tool']??'';
        if(!in_array($tool,['coordination.review','tasks.read','calendar.read','curiosity.analyze','image.prepare','brainstorm.explore',
            'connected-sites.scan','work.prepare_private'],true))continue;
        $calls=0;
        $claim=scope_claim($owner,(int)$job['id']);
        $result=vp3_initiative_execute_v1($db,$owner,$claim,
            static function(string $prompt,string $protocol)use(&$calls,$db,$tool):string{
                check7(!$db->inTransaction()&&!str_contains($prompt,'Other owner task'),'Private preparation boundary');
                spend7($prompt);
                ++$calls;
                $input=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
                if($tool==='brainstorm.explore'&&$protocol==='vp3.initiative-plan.v1')return answer7('{"jobs":[],"opportunities":[]}');
                $answer=match($input['response_kind']??null){
                    'proactive_image_concept'=>['purpose'=>'','draft'=>''],
                    'private_preparation'=>['draft'=>'Review the current evidence before drawing a conclusion.','questions'=>[]],
                    'coordination_review'=>['title'=>'Review the saved observation','summary'=>'There is a private finding to check.',
                        'next_step'=>'Compare the original before taking action.','question'=>'','state'=>'reviewed','refs'=>[$input['primary']]],
                    'office_entry_review'=>['office_disposition'=>'review','draft'=>'The record is still open.',
                        'next_step'=>'Check the existing record before changing it.','owner_attention'=>false],
                    default=>throw new LogicException('Unexpected provider request'),
                };
                return answer7(json_encode($answer,JSON_THROW_ON_ERROR));
            },allowDelivery:false,connectedSitesTransport:'trial_site_transport_v7');
        $verified=$tool==='connected-sites.scan'?trial_site_receipt_v7($db,$claim,$goal,$result):!empty($result['ok']);
        $record=['run'=>(int)$job['id'],'tool'=>$tool,'calls'=>$calls,'ok'=>$verified,
            'reason'=>$result['reason']??'unknown'];
        if(in_array($tool,['curiosity.analyze','brainstorm.explore'],true)&&(!$verified||isset($goal['replaces_run_id'])))
            $record['refresh']=refresh7($db,$owner,$goal,$claim,$result,$calls);
        $records[]=$record;
    }
    return $records;
}

function snapshot7(PDO $db,array $scope):array {
    $q=$db->prepare("SELECT COUNT(*) FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3);
    $q->execute($scope);
    return [(int)$q->fetchColumn(),(int)$db->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn(),
        (int)$db->query('SELECT COUNT(*) FROM agent_workflow_runs')->fetchColumn()];
}

$roster=[];$permissions=vp3_specialist_cycle_access_v1($pdo,$one);
foreach($definitions as $id=>$spec){
    check7(!empty($permissions[$id]['allowed'])&&$permissions[$id]['activity_mode']==='proactive','Roster not active');
    $outline=vp3_specialist_operating_outline_v1($id);
    $roster[$id]=['objective'=>$outline['objective'],'mode'=>'proactive',
        'soul'=>vp3_role_profile_v3($one,$id)['revision'],'steps'=>count($outline['sequence'])];
}
check7(count($roster)===28&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite','Not the isolated fixture');
$otherAccess=vp3_specialist_cycle_access_v1($pdo,$two);
$eligible=array_keys(array_filter($otherAccess,static fn($s)=>!empty($s['allowed'])));
check7($eligible&&count($eligible)<28,'No ordinary owner contrast');
$schema=$pdo->query("SELECT name,sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name")->fetchAll();
$baseline=snapshot7($pdo,$scope);
emit7(['ready'=>$roster,'secondary'=>$eligible,'php'=>PHP_VERSION,'schema'=>hash('sha256',json_encode($schema)),
    'tz'=>date_default_timezone_get(),'table_count'=>count($schema),'baseline'=>$baseline]);
$active=null;$began=null;$initial=[];$last=-1;
while(($line=fgets(STDIN))!==false){
    $cmd=trim($line);
    if($cmd==='close')exit(0);
    if($cmd==='reopen'){
        check7($began!==null&&hrtime(true)-$began>=86400e9,'Cannot reopen the primary early');
        $before=snapshot7($pdo,$scope);
        $views=[];
        foreach([false,true,false,true] as $debug){
            $snap=vp3_owner_snapshot_v6($pdo,$one,$binding,$debug);
            $views[]=['state'=>$snap['state'],'roles'=>count($snap['roles']??[]),'items'=>count($snap['items']??[])];
        }
        $after=snapshot7($pdo,$scope);
        emit7(['before'=>$before,'after'=>$after,'views'=>$views]);
        continue;
    }
    check7($cmd==='turn','Unknown worker command');
    $start=hrtime(true);$began??=$start;$elapsed=($start-$began)/1e9;
    $out=['at'=>time(),'elapsed'=>round($elapsed,3),'executive'=>[],'arrivals'=>[]];
    if($last<0){
        // Real leased work occupies OB1 before the first specialist reads.
        vp3_initiative_schedule_v1($pdo,$one,17,false);
        $plans=scope_runs(1,17,'initiative.plan');
        $active=scope_claim($one,(int)end($plans)['id']);
        // A claimed action has a short initial lease. The occupied worker must
        // send a real heartbeat just as the native Initiative executor does.
        $out['executive_heartbeat']=agent_job_heartbeat_v1900($pdo,$one,$active['run_id'],
            $active['action']['id'],$active['lease_token'],0,'Awaiting controlled provider response',240);
        check7($out['executive_heartbeat'],'Executive lease unavailable');
        check7(vp3_ob1_assessment_pending_v1($pdo,$one,$binding,true),'No executive claim');
    }
    // Leave the opening reads and their first retries undisturbed. Only add
    // inputs. The ordinary scheduler determines when a source is checked again.
    $out['inputs']=[];
    if($last<7245&&$elapsed>=7245){
        profile_analytics_period_fixture_row_v1($pdo,'profile_events',$pendingEvent7);
        $out['inputs'][]='profile_event';
    }
    if($elapsed>=45&&trial_watch_v7($pdo,$one,$watched))$out['inputs'][]='watch_observation';
    if($last<7305&&$elapsed>=7305){
        trial_catalog_v7($pdo);
        $out['inputs'][]='marketing_catalog';
    }
    // Keep the first watch-only window distinct from actual repository discovery.
    // Re-observe a controlled pull list on its own clock, before proof expires.
    if($elapsed>=7365&&floor(($elapsed-7365)/120)>floor(($last-7365)/120)){
        check7(trial_github_background_v7($pdo,$one,$watched),'Background inventory unavailable');
        $out['inputs'][]='github_inventory';
    }
    if($out['inputs']){
        $liveRoster=vp3_specialist_cycle_access_v1($pdo,$one);
        check7(count(array_filter($liveRoster,static fn($r)=>$r['allowed']&&$r['activity_mode']==='proactive'))===28,
            'Source import changed the active roster');
        check7($pdo->query("SELECT name,sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name")->fetchAll()===$schema,
            'Source import changed the schema');
    }
    if($last<7200&&$elapsed>=7200){
        // Silent arrival. No browser heartbeat, visibility change or owner prompt.
        coordination_fixture_gmail_observe($pdo,$one);
        $pdo->beginTransaction();
        for($n=0;$n<240;++$n)$taskInsert->execute([10000+$n,2,19,'Other owner task '.$n,'heavy-'.$n,
            json_encode(['task_status'=>'open','due_at'=>gmdate('Y-m-d H:i:s',time()-30)])]);
        $pdo->commit();
        $out['arrivals']=['mail'=>1,'secondary_backlog'=>240];
    }
    if($last<21600&&$elapsed>=21600){
        $pdo->exec("UPDATE initiative_scope_calendar SET title='Review the rehearsal time' WHERE owner_id=1");
        $out['arrivals']=['calendar_change'=>1];
    }
    if($last<50400&&$elapsed>=50400){
        $pdo->exec("UPDATE artist_transcript_segments_v172 SET transcript_text='Updated deadline Friday. Room A.' WHERE id=940202");
        $out['arrivals']=['correction'=>1];
    }
    if($last<54000&&$elapsed>=54000){
        $pdo->exec('UPDATE agent_connections_v1 SET read_enabled=0 WHERE id=88 AND owner_user_id=1');
        $out['arrivals']=['mail_access_withdrawn'=>1];
    }
    $out['primary']=inspect7($pdo,$one,$binding);
    $out['secondary']=inspect7($pdo,$two,$secondary);
    if($last<0){
        $initial=array_column($out['primary'],'receipt','role');
        check7(count($initial)===28&&vp3_ob1_assessment_pending_v1($pdo,$one,$binding,true),'Busy review incomplete');
        $out['busy']=true;
    }else{
        if($active){
            $out['executive'][]=execute7($pdo,$one,$active);
            $active=null;
        }
        $beforeSchedule=vp3_review_load_v2($pdo,1,17);
        $lastId=(int)$pdo->query('SELECT MAX(id) FROM vp3_role_journal_v3')->fetchColumn();
        $startedSchedule=hrtime(true);
        $out['schedule']=vp3_initiative_schedule_v1($pdo,$one,17);
        $extra=scheduled7($pdo,$one,$binding,$beforeSchedule,$lastId,$startedSchedule);
        $out['schedule']['observed']=count($extra);
        array_push($out['primary'],...$extra);
        foreach(scope_runs(1,17,'initiative.plan') as $plan){
            if($plan['status']!=='approved')continue;
            $claim=scope_claim($one,(int)$plan['id']);
            $out['executive'][]=execute7($pdo,$one,$claim);
        }
        if($initial){
            $acked=[];
            foreach($out['executive'] as $result){
                if(!$result['ok']||!$result['native']||$result['lane']!=='ob1')continue;
                foreach($result['read'] as $role=>$ids)foreach($ids as $id)$acked[$id]=$role;
            }
            $out['opening_ack']=count(array_intersect_assoc(array_flip($initial),$acked));
            $current=array_column(vp3_role_rows_v3($pdo,$scope,'inspection',time()),'id','role_id');
            $out['opening_current_ack']=count(array_intersect_assoc(array_flip($current),$acked));
            $initial=[];
        }
    }
    // Include inspections made by the scheduler as well as the initial pass.
    foreach($out['primary'] as $r){
        if($r['role']!=='github'||($r['status']!=='ready'&&($r['detail']['watch']??null)!=='observed_current'))continue;
        $out['exact_watch']=trial_exact_observation_v7($pdo,$one,$binding);
        check7($out['exact_watch'],'Watch lacks independent confirmation of the exact reference');
        if($r['status']==='ready'){
            $scope7=vp3_initiative_tools_scope_v1($pdo,$one,$binding);
            $current7=vp3_coordination_github_sources_v1($pdo,$scope7,null,new DateTimeImmutable());
            $out['inventory_confirmed']=$current7['coverage']==='ready'&&count($current7['items'])===1;
            check7($out['inventory_confirmed'],'Catalog evidence missing');
        }
    }
    // Preserve each change of dashboard sample. Only a direct read can clear a receipt.
    $out['replacements']=[];
    if($out['primary']){
        $check=$pdo->prepare("SELECT prev.id,prev.ob1_epoch,prev.role_id,prev.evidence=cur.evidence AS same
            FROM vp3_role_journal_v3 cur JOIN vp3_role_journal_v3 prev ON prev.superseded_by=cur.entry_key
            WHERE cur.id=? AND prev.kind='inspection' AND cur.owner_id=prev.owner_id AND cur.agent_id=prev.agent_id
            AND cur.chat_id=prev.chat_id AND cur.role_id=prev.role_id AND cur.policy_revision=prev.policy_revision");
        foreach($out['primary'] as $reading){
            $check->execute([$reading['receipt']]);
            foreach($check->fetchAll() as $prev)if(!$prev['ob1_epoch'])
                $out['replacements'][]=['old'=>(int)$prev['id'],'new'=>$reading['receipt'],'role'=>$prev['role_id'],
                    'same_revision'=>(bool)$prev['same']];
        }
    }
    $out['private']=$active?[]:prepare7($pdo,$one);
    $dbStart=hrtime(true);
    $out['totals']=snapshot7($pdo,$scope);
    $out['db_probe_ms']=round((hrtime(true)-$dbStart)/1e6,3);
    $out['db_bytes']=(int)$pdo->query("PRAGMA page_count")->fetchColumn()*(int)$pdo->query("PRAGMA page_size")->fetchColumn();
    $out['prompt_bytes']=$GLOBALS['trialInput7']??0;
    $out['answer_bytes']=$GLOBALS['trialOutput7']??0;
    $out['fixture_calls']=$GLOBALS['trialCalls7']??0;
    $out['reconcile']=[];
    $current=$pdo->query("SELECT id,capability_key,status FROM agent_workflow_runs WHERE owner_user_id=1 AND agent_id=17 ORDER BY id")->fetchAll();
    foreach($current as $record){
        $run=(int)$record['id'];
        if(($previous7[$run]??null)!==$record['status'])$out['reconcile'][]=$record;
        $previous7[$run]=$record['status'];
    }
    $out['workflow_count']=count($current);
    $out['queue']=$pdo->query("SELECT id,capability_key,status,next_attempt_at FROM agent_workflow_runs
        WHERE owner_user_id=1 AND agent_id=17 AND status NOT IN ('completed','cancelled','failed') ORDER BY id")->fetchAll();
    $out['chat_open']=(bool)$pdo->query("SELECT 1 FROM agent_activity_state WHERE user_id=1")->fetchColumn();
    $last=$elapsed;
    $cpu=getrusage();
    $out['cpu_seconds']=$cpu['ru_utime.tv_sec']+$cpu['ru_stime.tv_sec']
        +($cpu['ru_utime.tv_usec']+$cpu['ru_stime.tv_usec'])/1000000;
    $out['worker_ms']=round((hrtime(true)-$start)/1e6,2);
    $out['peak_bytes']=memory_get_peak_usage(true);
    emit7($out);
}
exit(1);
