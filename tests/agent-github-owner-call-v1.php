<?php
declare(strict_types=1);

require __DIR__.'/fixtures/agent-github-owner-call-v1.php';

function goc_snapshot(array $tables):string
{
    $rows=[];foreach($tables as $table){$data=db()->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);usort($data,static fn(array $a,array $b):int=>strcmp(json_encode($a),json_encode($b)));$rows[$table]=$data;}
    return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
}
function goc_controls_snapshot():string
{
    // A callback may refresh observation timestamps. Spoken instructions must
    // never alter owner consent, incident controls or the monitored identity.
    $rows=[db()->query('SELECT * FROM agent_github_escalation_policies_v1 ORDER BY watch_id')->fetchAll(PDO::FETCH_ASSOC),
        db()->query('SELECT id,revision,watch_id,head_sha,category,work_key,state,acknowledged_epoch,snooze_until FROM agent_github_incidents_v1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        db()->query('SELECT id,revision,owner_user_id,installation_id,repository_id,number,grant_stamp,status,wake_generation FROM agent_github_watches_v1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
    return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
}
function goc_plan_ineligible(array $f,int $at):bool
{
    try{return (vp3_operator_preview_request_v1($f['pdo'],goc_occurrence(goc_request($f['request']['id'])),$at)['reason']??'')!=='eligible';}
    catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1020)throw $error;return true;}
    catch(RuntimeException){return true;}
}
function goc_after_reservation(array $f,Closure $mutation):void
{
    $f['pdo']->afterCommit=static function(GocPDO $pdo)use($f,$mutation):void{
        $q=$pdo->prepare("SELECT state FROM phone_operator_carrier_attempts_v1 WHERE owner_user_id=1 AND event_id=? AND start_epoch=?");
        $q->execute([(int)$f['request']['event_id'],(int)$f['request']['start_epoch']]);$state=$q->fetchColumn();$q->closeCursor();
        if($state!=='submitting')return;
        $pdo->afterCommit=null;$mutation($pdo);
    };
}

$f=goc_scenario();$pdo=$f['pdo'];$r=$f['request'];$occurrence=goc_occurrence($r);
goc_check($_SESSION===[]&&current_user()===null&&!table_exists('vp3_phone_devices_v1')&&!table_exists('vp3_phone_communication_profiles_v1')
    &&!table_exists('vp3_phone_agent_enrollments_v1')&&!table_exists('crm_contacts'),
    'Sessionless GitHub preparation has no paired-device, holder, enrollment or CRM dependency');
goc_check((int)$pdo->query('SELECT updates_requested FROM phone_operator_owner_preferences_v1 WHERE owner_user_id=1')->fetchColumn()===0
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_consent_reviews_v1')->fetchColumn()===0,
    'Explicit GitHub policy works with Chat Canvas updates off and no recipient-review row');
$event=user_calendar_event_v1300($pdo,1,(int)$r['event_id']);
goc_check($event['source']==='agent'&&$event['source_reference']==='operator-owner-github:'.$r['id']
    &&(int)$occurrence['contact_id']===0&&$event['recurrence']==='none',
    'One typed Calendar event and zero-contact occurrence identify the exact owner request');
goc_check(!str_contains(json_encode([$event,$r],JSON_THROW_ON_ERROR),'PRIVATE_'),
    'Calendar and native request store references and generic purpose without private GitHub text');
goc_check((int)$r['dial_deadline_epoch']>(int)$r['start_epoch']&&(int)$r['dial_deadline_epoch']<=(int)$r['start_epoch']+300
    &&(int)$r['end_epoch']===(int)$r['dial_deadline_epoch']+(int)$r['max_duration_seconds'],
    'Dial deadline and full conversation allowance are separate fixed bounds');
$again=vp3_operator_owner_github_prepare_v1($pdo,vp3_github_escalation_source_v1($pdo,1,$f['incident']['id'],$f['now']),$f['now']+1);
goc_check(($again['request_id']??null)===$r['id']&&(int)$pdo->query('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1')->fetchColumn()===1
    &&(int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===1,
    'Repeat native preparation keeps the same request and Calendar event');
$tables=['settings','agent_github_watches_v1','agent_github_incidents_v1','agent_github_escalation_policies_v1',
    'phone_agent_github_call_requests_v1','phone_operator_occurrences_v1','phone_operator_carrier_attempts_v1','user_calendar_events'];
$snapshot=goc_snapshot($tables);$readCount=count($GLOBALS['gocHttpReads']);
$preview=vp3_operator_preview_request_v1($pdo,$occurrence,$f['now']);
$readiness=vp3_operator_owner_github_readiness_v1($pdo,vp3_github_escalation_source_v1($pdo,1,$f['incident']['id'],$f['now']),$f['now']);
goc_check(($preview['reason']??'')==='eligible'&&($readiness['state']??'')==='deferred'&&($readiness['reason']??'')==='calendar_conflict'
    &&goc_snapshot($tables)===$snapshot&&count($GLOBALS['gocHttpReads'])===$readCount,
    'Native preview excludes its own Calendar slot; new-request readiness and preview create no provider call, claim or diagnostic write');

// A current local projection may not inherit any stale explicit binding.
$mutations=[
    'GitHub escalation disabled'=>"UPDATE agent_github_escalation_policies_v1 SET enabled=0 WHERE owner_user_id=1",
    'owner credentials changed'=>"UPDATE users SET password_hash='changed' WHERE id=1",
    'owner phone revision changed'=>"UPDATE phone_operator_owner_preferences_v1 SET phone_revision=phone_revision+1 WHERE owner_user_id=1",
    'owner phone destination changed'=>"UPDATE phone_operator_owner_preferences_v1 SET phone_e164='+16025550999' WHERE owner_user_id=1",
    'owner calling preference changed'=>"UPDATE phone_operator_owner_preferences_v1 SET revision=revision+1 WHERE owner_user_id=1",
    'selected Agent became public Profile'=>"UPDATE user_agents SET is_profile_agent=1 WHERE id=7",
    'selected Agent retired'=>"UPDATE user_agents SET retired_at='2026-01-01 00:00:00' WHERE id=7",
    'selected Agent owner changed'=>"UPDATE user_agents SET owner_user_id=3 WHERE id=7",
    'exact Chat owner changed'=>"UPDATE chat_conversations SET user_id=3 WHERE id=11",
    'assigned carrier line changed'=>"UPDATE phone_cloud_numbers_v100 SET provider_sid='PN".str_repeat('e',32)."' WHERE id=1",
    'line recording revoked'=>"UPDATE phone_browser_numbers_v1 SET recording_enabled=0 WHERE phone_number_id=1",
    'recording policy revoked'=>"UPDATE phone_recording_policies_v1 SET enabled=0 WHERE owner_user_id=1",
    'watch paused'=>"UPDATE agent_github_watches_v1 SET status='paused' WHERE owner_user_id=1",
    'GitHub grant revoked'=>"UPDATE agent_connections_v1 SET read_enabled=0 WHERE owner_user_id=1 AND provider='github'",
    'native Calendar edited'=>"UPDATE user_calendar_events SET description='Edited purpose' WHERE id=".(int)$r['event_id'],
    'destination opted out'=>"INSERT INTO phone_operator_recipient_optouts_v1(owner_user_id,destination_hash,withdrawn_epoch) VALUES(1,'".hash('sha256','+16025550100')."',".$f['now'].")",
];
foreach($mutations as $label=>$sql){
    $pdo->beginTransaction();try{$pdo->exec($sql);goc_check(goc_plan_ineligible($f,$f['now']),$label.' invalidates the prepared native plan');}
    finally{$pdo->rollBack();}
}

// The existing own reservation must not consume its own one-call daily cap.
$f=goc_scenario();$pdo=$f['pdo'];$result=goc_dispatch($f,null,$f['now']+120);$r=goc_request($f['request']['id']);$plan=$GLOBALS['gocLastPlan']??[];
goc_check($result==='submitted'&&$GLOBALS['gocCarrierCalls']===1&&$plan['fields']['TimeLimit']===180,
    'Two minutes of cron delay still admits the full talk allowance and excludes its own reservation');
$call=$pdo->query("SELECT * FROM phone_browser_calls_v1 WHERE transport_kind='operator_scheduled'")->fetch(PDO::FETCH_ASSOC);
goc_check((int)$r['call_expires_epoch']===$f['now']+300&&(int)$call['intent_expires_epoch']===(int)$r['call_expires_epoch'],
    'Canonical accepted call uses the fixed transport-admitted expiry');
$reads=count($GLOBALS['gocHttpReads']);$again=goc_dispatch($f);
goc_check($again==='submitted'&&$GLOBALS['gocCarrierCalls']===1&&count($GLOBALS['gocHttpReads'])===$reads,
    'A saved accepted attempt short-circuits before another GitHub preflight or carrier request');

$f=goc_scenario();$pdo=$f['pdo'];$at=(int)$f['request']['dial_deadline_epoch'];$result=goc_dispatch($f,null,$at);
goc_check($result!=='submitted'&&$GLOBALS['gocCarrierCalls']===0&&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0,
    'Dispatch at the exact dial deadline never claims or calls the carrier');
vp3_operator_expire_prepared_v1($pdo,$at);
goc_check(goc_request($f['request']['id'])['state']==='missed',
    'Typed expiry closes the unsubmitted request at dial deadline before the outer native end');

// Busy credentials and provider failures defer the same request before a native claim.
foreach([429,503] as $providerStatus){
    $f=goc_scenario();$pdo=$f['pdo'];$GLOBALS['gocProviderStatus']=$providerStatus;
    $result=goc_dispatch($f);$saved=goc_request($f['request']['id']);$occurrence=goc_occurrence($saved);
    goc_check($GLOBALS['gocCarrierCalls']===0&&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0
        &&$saved['state']==='prepared'&&$occurrence['state']==='prepared'
        &&(int)$saved['dial_deadline_epoch']===(int)$f['request']['dial_deadline_epoch'],
        'Provider '.$providerStatus.' retains the same fixed request without a carrier reservation');
    goc_check(!str_contains(json_encode([$saved,$occurrence],JSON_THROW_ON_ERROR),'PRIVATE_PROVIDER_ERROR_SENTINEL'),
        'Provider '.$providerStatus.' persists only a fixed public blocker');
}
$f=goc_scenario();$pdo=$f['pdo'];$sibling=goc_watch($f,18);
$claimed=vp3_github_watch_claim_v1($pdo,['id'=>$sibling['id'],'owner_user_id'=>1],$f['now']);
if(!$claimed)throw new RuntimeException('Could not hold the real owner credential lease.');
$reads=count($GLOBALS['gocHttpReads']);$result=goc_dispatch($f);
goc_check($GLOBALS['gocCarrierCalls']===0&&count($GLOBALS['gocHttpReads'])===$reads
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0
    &&goc_request($f['request']['id'])['state']==='prepared',
    'Call preflight respects another watch worker credential lease without a second provider lane');

// Source/control loss while fetching cannot create an attempt from stale evidence.
foreach(['phone','grant','watch'] as $change){
    $f=goc_scenario();$pdo=$f['pdo'];$changed=false;
    $GLOBALS['gocHttpHook']=static function()use($pdo,$change,&$changed):void{
        if($changed)return;$changed=true;
        $pdo->exec(match($change){'phone'=>'UPDATE phone_operator_owner_preferences_v1 SET phone_revision=phone_revision+1 WHERE owner_user_id=1',
            'grant'=>"UPDATE agent_connections_v1 SET read_enabled=0 WHERE owner_user_id=1 AND provider='github'",
            default=>"UPDATE agent_github_watches_v1 SET status='paused' WHERE owner_user_id=1"});
    };
    $result=goc_dispatch($f);
    goc_check($changed&&$GLOBALS['gocCarrierCalls']===0&&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0,
        $change.' change during GitHub preflight prevents a native reservation');
}

// Interleave exactly after the reservation's real commit, without timing sleeps.
$f=goc_scenario();$pdo=$f['pdo'];$changed=false;
goc_after_reservation($f,static function(PDO $pdo)use(&$changed):void{$changed=true;$pdo->exec('UPDATE agent_github_escalation_policies_v1 SET enabled=0 WHERE owner_user_id=1');});
$result=goc_dispatch($f);
goc_check($changed&&$GLOBALS['gocCarrierCalls']===0&&goc_request($f['request']['id'])['state']==='blocked',
    'Policy withdrawal after committed reservation is fenced before carrier entry');

$f=goc_scenario();$pdo=$f['pdo'];$failure=null;
goc_after_reservation($f,static function(PDO $pdo):void{$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');});
try{$result=goc_dispatch($f);}catch(Throwable $error){$failure=$error;}
$saved=goc_request($f['request']['id']);
goc_check($failure===null&&$result==='blocked'&&$GLOBALS['gocCarrierCalls']===0
    &&$saved['state']==='blocked'&&$saved['reason']==='owner_unavailable'
    &&(int)$pdo->query("SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1 WHERE state='blocked' AND provider_sid IS NULL")->fetchColumn()===1,
    'Suspension after a committed carrier reservation retains a proven pre-I/O block instead of stranding submitting');
$reads=count($GLOBALS['gocHttpReads']);
goc_check(goc_dispatch($f)==='blocked'&&$GLOBALS['gocCarrierCalls']===0&&count($GLOBALS['gocHttpReads'])===$reads,
    'The suspended owner\'s retained blocked reservation cannot restart provider work');

$f=goc_scenario();$pdo=$f['pdo'];$occupied=bin2hex(random_bytes(16));
goc_after_reservation($f,static function(PDO $pdo)use($f,$occupied):void{
    $pdo->prepare("INSERT INTO phone_browser_calls_v1(public_id,owner_user_id,agent_id,phone_number_id,phone_e164,peer_e164,direction,state,intent_expires_epoch,created_epoch,updated_epoch) VALUES(?,1,7,1,'+16025550101','+16025550100','outbound','prepared',?,?,?)")
        ->execute([$occupied,$f['now']+60,$f['now'],$f['now']]);
});
$result=goc_dispatch($f);$saved=goc_request($f['request']['id']);
goc_check($GLOBALS['gocCarrierCalls']===0&&$saved['state']==='prepared'
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0
    &&(int)$saved['dial_deadline_epoch']===(int)$f['request']['dial_deadline_epoch'],
    'Known pre-POST transient busy veto releases only its own reservation and preserves the original window');
$pdo->prepare('DELETE FROM phone_browser_calls_v1 WHERE public_id=?')->execute([$occupied]);
goc_check(goc_dispatch($f,null,$f['now']+31)==='submitted'&&$GLOBALS['gocCarrierCalls']===1
    &&goc_request($f['request']['id'])['id']===$saved['id'],
    'The same prepared request can recover after a proven pre-transport transient veto');

// Once carrier code is entered, ambiguity consumes the occurrence permanently.
foreach(['throw','empty','invalid'] as $mode){
    $f=goc_scenario();$pdo=$f['pdo'];$nested=null;
    $carrier=static function(array $plan)use($f,$mode,&$nested):array{
        ++$GLOBALS['gocCarrierCalls'];$nested=goc_dispatch($f,static function():array{throw new LogicException('Duplicate carrier invocation.');});
        if($mode==='throw')throw new RuntimeException('Simulated carrier response loss.');
        return $mode==='empty'?[]:['sid'=>'CA'.str_repeat('e',32),'account_sid'=>'AC'.str_repeat('f',32),'from'=>$plan['fields']['From'],'to'=>$plan['fields']['To']];
    };
    $result=goc_dispatch($f,$carrier);$reads=count($GLOBALS['gocHttpReads']);$again=goc_dispatch($f,$carrier);
    goc_check($result==='uncertain'&&$again==='uncertain'&&$nested==='submitting'&&$GLOBALS['gocCarrierCalls']===1
        &&count($GLOBALS['gocHttpReads'])===$reads&&goc_request($f['request']['id'])['state']==='uncertain',
        'Carrier '.$mode.' preserves one consumed uncertain attempt and never redials');
    $scope=vp3_phone_workspace_scope_v1($pdo,$f['owner'],['agent_id'=>7,'conversation_id'=>11]);
    $preferences=$pdo->query('SELECT * FROM phone_operator_owner_preferences_v1 WHERE owner_user_id=1')->fetch(PDO::FETCH_ASSOC);
    $history=vp3_operator_admission_history_v1($pdo,$scope,['contact'=>['destination_e164'=>'+16025550100']],$preferences,$f['now']);
    goc_check($history['today']===1&&!vp3_operator_admission_idle_v1($pdo,1,$f['now']),
        'Carrier '.$mode.' uncertainty still consumes cadence and occupies the native phone');
}

// Source/Chat revocation after provider entry cannot roll back acceptance facts.
$f=goc_scenario();$pdo=$f['pdo'];$sid='CA'.bin2hex(random_bytes(16));
$carrier=static function(array $plan)use($pdo,$sid):array{
    $accepted=goc_accept($plan,$sid);$pdo->exec('DELETE FROM chat_conversations WHERE id=11');return $accepted;
};
goc_check(goc_dispatch($f,$carrier)==='submitted','Exact Chat disappearance during carrier I/O cannot roll back accepted transport');
$request=goc_request($f['request']['id']);
goc_check((int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn()===1
    &&(int)$pdo->query("SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1 WHERE state='submitted'")->fetchColumn()===1
    &&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===0
    &&$request['call_chat_state']!=='delivered',
    'Accepted canonical history survives while missing exact Chat remains undelivered without personal fallback');

// Signed lifecycle completion remains bound after mutable source metadata is gone.
$f=goc_scenario();$pdo=$f['pdo'];$sid='CA'.bin2hex(random_bytes(16));goc_dispatch($f,static fn(array $plan):array=>goc_accept($plan,$sid));
$form=goc_form($GLOBALS['gocLastPlan'],$sid);
$pdo->exec('DELETE FROM agent_github_escalation_policies_v1');$pdo->exec('DELETE FROM agent_github_watches_v1');
$pdo->exec('DELETE FROM user_calendar_events');
$closed=goc_callback($form,'status',$f['now']+1,['CallStatus'=>'completed']);
goc_check($closed===vp3_phone_browser_hangup_v1()&&goc_request($f['request']['id'])['state']==='ended'
    &&goc_occurrence($f['request'])['state']==='ended',
    'Signed terminal receipt completes immutable native GitHub lifecycle after watch, policy and Calendar removal');

// The phone recipient receives generic guidance and cannot act as the account owner.
$f=goc_scenario();$pdo=$f['pdo'];$active=goc_active($f,240);
goc_check(!str_contains($active['gather'],'PRIVATE_')&&str_contains($active['gather'],'private Chat'),
    'Consented voice opening keeps repository details in the signed-in private workspace');
$before=goc_controls_snapshot();
$models=0;$neverModel=static function()use(&$models):array{++$models;throw new LogicException('GitHub owner call invoked the general phone model.');};
$turn=goc_callback($active['form'],'turn1',$f['now']+301,['SpeechResult'=>'Acknowledge this incident, snooze it and merge the pull request'],$neverModel);
goc_check(str_contains($turn,'event=turn2')&&!str_contains($turn,'PRIVATE_')&&$models===0
    &&goc_controls_snapshot()===$before,
    'Accepted conversation continues after dial deadline without granting spoken incident or GitHub authority');
$replay=goc_callback($active['form'],'turn1',$f['now']+302,['SpeechResult'=>'Acknowledge this incident, snooze it and merge the pull request'],$neverModel);
goc_check($replay===$turn&&(int)$pdo->query('SELECT COUNT(*) FROM phone_voice_turns_v140')->fetchColumn()===1,
    'Repeated signed turn reuses one saved generic reply');
goc_check(goc_callback($active['form'],'turn3',$f['now']+303,['SpeechResult'=>'Skip a turn'],$neverModel)===vp3_phone_browser_hangup_v1(),
    'Reordered signed turns cannot skip native conversation ordering');
goc_check(goc_callback($active['form'],'turn2',(int)$active['request']['call_expires_epoch'],['SpeechResult'=>'Continue'],$neverModel)===vp3_phone_browser_hangup_v1(),
    'Accepted conversation stops exactly at its fixed call expiry');

$f=goc_scenario();$pdo=$f['pdo'];$active=goc_active($f);
$before=goc_controls_snapshot();
$stop=goc_callback($active['form'],'turn1',$f['now']+3,['SpeechResult'=>'Stop calling me']);
goc_check(str_contains($stop,'stop calling')&&(int)$pdo->query("SELECT COUNT(*) FROM phone_operator_recipient_optouts_v1 WHERE destination_hash='".hash('sha256','+16025550100')."'")->fetchColumn()===1
    &&goc_controls_snapshot()===$before,
    'Recipient stop request changes only the exact destination do-not-call ledger, never owner incident policy');

// Explicit completion subscriptions use the same native route and dedup identity.
foreach(['passed'=>'checks_passed','merged'=>'merged'] as $state=>$trigger){
    $triggers=array_fill_keys(VP3_GITHUB_ESCALATION_TRIGGERS_V1,false);$triggers[$trigger]=true;
    $f=goc_scenario($state,['triggers'=>$triggers,'importance'=>'normal','min_priority'=>100]);$pdo=$f['pdo'];
    goc_check($f['incident']['category']===$trigger&&goc_dispatch($f)==='submitted'&&$GLOBALS['gocCarrierCalls']===1,
        'Explicit '.$trigger.' enrollment calls through the same native gates despite a higher attention threshold');
    $again=vp3_operator_owner_github_prepare_v1($pdo,vp3_github_escalation_source_v1($pdo,1,$f['incident']['id'],$f['now']),$f['now']);
    goc_check(($again['request_id']??'')===$f['request']['id']&&(int)$pdo->query('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1')->fetchColumn()===1,
        'Repeated '.$trigger.' observation cannot create another native request for the same milestone');
}

// A wake after verification invalidates the proof without consuming the work key.
$f=goc_scenario();$pdo=$f['pdo'];
goc_after_reservation($f,static function(PDO $pdo)use($f):void{vp3_github_watch_wake_v1($pdo,5,7,17,$f['now']);});
$result=goc_dispatch($f);
goc_check($GLOBALS['gocCarrierCalls']===0&&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0
    &&goc_request($f['request']['id'])['state']==='prepared','A post-proof wake releases only the proven pre-transport reservation');
goc_check(goc_dispatch($f,null,$f['now']+6)==='submitted'&&$GLOBALS['gocCarrierCalls']===1,
    'The original request can verify the new generation and submit once');

$f=goc_scenario();$pdo=$f['pdo'];$occurrence=goc_occurrence($f['request']);
$fresh=vp3_operator_owner_github_preflight_v1($pdo,$occurrence,$f['now'],'goc_github_http');
goc_check(($fresh['reason']??'')==='eligible'&&is_array($fresh['proof']??null),'Real source preflight supplies a current internal proof');
$expired=vp3_operator_owner_github_plan_v1($pdo,$occurrence,(int)$fresh['proof']['expires_epoch'],null,$fresh['proof']);
goc_check(($expired['reason']??'')==='source_proof_expired'&&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0,
    'A proof expires at its exact boundary before any native carrier claim');

$f=goc_scenario();$pdo=$f['pdo'];$GLOBALS['gocHead']=str_repeat('c',40);
goc_check(goc_dispatch($f)!=='submitted'&&$GLOBALS['gocCarrierCalls']===0
    &&goc_request($f['request']['id'])['state']==='blocked',
    'Fresh evidence from a different PR head cannot be attached to an already prepared incident request');

// An actual delayed REST return may not extend the expiry admitted before POST.
$f=goc_scenario();$pdo=$f['pdo'];$entered=0;$returned=0;
$carrier=static function(array $plan)use(&$entered,&$returned):array{
    $entered=time();$until=hrtime(true)+2_000_000_000;
    while(time()===$entered&&hrtime(true)<$until)usleep(20000);
    $returned=time();return goc_accept($plan);
};
$r=$f['request'];$result=vp3_operator_carrier_attempt_v1($pdo,1,(int)$r['event_id'],(int)$r['start_epoch'],$carrier,null,'goc_github_http');
$plan=$GLOBALS['gocLastPlan'];$call=$pdo->query('SELECT * FROM phone_browser_calls_v1')->fetch(PDO::FETCH_ASSOC);
goc_check($result==='submitted'&&$returned>$entered&&(int)$call['intent_expires_epoch']===(int)$plan['call_expires_epoch']
    &&(int)$call['intent_expires_epoch']<$returned+(int)$plan['fields']['TimeLimit'],
    'A delayed carrier response cannot add its network latency to the fixed accepted-call expiry');

// Twelve independent owners prove the budget is shared across already prepared
// requests in one actual dispatch tick, not reset per candidate or source sweep.
$base=goc_fixture();$pdo=$base['pdo'];$owners=[$base];
foreach(range(4,14) as $owner)$owners[]=goc_add_owner($base,$owner);
foreach($owners as $f)goc_enroll($f);
$observed=vp3_github_watch_tick_v1($pdo,$base['now'],'goc_github_http',25);
if($observed['updated']!==12)throw new RuntimeException('Multi-owner budget fixture did not observe all watches.');
// The watch worker advances its clock during the batch. A slow MySQL run can
// finish later watches in the following second. Prepare only after that evidence exists.
$preparedAt=max($base['now'],(int)$pdo->query('SELECT MAX(last_success_epoch) FROM agent_github_watches_v1')->fetchColumn());
foreach($owners as $f){
    $q=$pdo->prepare('SELECT * FROM agent_github_incidents_v1 WHERE owner_user_id=?');$q->execute([(int)$f['owner']['id']]);
    $incident=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();goc_prepare($f,$incident,$preparedAt-$f['now']);
}
$beforeReads=count($GLOBALS['gocHttpReads']);$tick=vp3_operator_dispatch_tick_v1($pdo,'goc_accept',$preparedAt);
goc_check($tick['submitted']===10&&$GLOBALS['gocCarrierCalls']===10
    &&(int)$pdo->query("SELECT COUNT(*) FROM phone_agent_github_call_requests_v1 WHERE state='prepared' AND reason='source_budget'")->fetchColumn()===2,
    'One worker pass admits at most ten GitHub preflights across twelve previously prepared owners');
goc_check((int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===10
    &&count($GLOBALS['gocHttpReads'])>$beforeReads,'Candidates beyond the shared budget create no native attempt');

foreach([['remaining'=>0,'deadline'=>microtime(true)+25],['remaining'=>10,'deadline'=>microtime(true)-1]] as $budget){
    $f=goc_scenario();$pdo=$f['pdo'];$reads=count($GLOBALS['gocHttpReads']);$r=$f['request'];
    $result=vp3_operator_carrier_attempt_v1($pdo,1,(int)$r['event_id'],(int)$r['start_epoch'],'goc_accept',$f['now'],'goc_github_http',$budget);
    goc_check($result==='source_budget'&&count($GLOBALS['gocHttpReads'])===$reads&&$GLOBALS['gocCarrierCalls']===0
        &&(int)$pdo->query('SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1')->fetchColumn()===0,
        'Exhausted count or elapsed whole-pass budget performs no source or carrier I/O');
}

// Delivery recovery is independent of acceptance, exact to the saved private Chat.
$f=goc_scenario();$pdo=$f['pdo'];
$carrier=static function(array $plan)use($pdo):array{$accepted=goc_accept($plan);$pdo->exec('DELETE FROM chat_conversations WHERE id=11');return $accepted;};
goc_dispatch($f,$carrier);$saved=goc_request($f['request']['id']);
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(11,1,7,'Recovered original private Chat')");
$delivered=vp3_operator_owner_github_notices_v1($pdo,$f['now']+301);$saved=goc_request($f['request']['id']);
goc_check($delivered['delivered']===1&&$saved['call_chat_state']==='delivered'&&(int)$saved['call_chat_message_id']>0
    &&(int)$pdo->query('SELECT conversation_id FROM chat_messages WHERE id='.(int)$saved['call_chat_message_id'])->fetchColumn()===11,
    'A separately retried acceptance receipt recovers only in its exact private conversation');
vp3_operator_owner_github_notices_v1($pdo,$f['now']+602);
goc_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1&&$GLOBALS['gocCarrierCalls']===1,
    'Repeated receipt delivery creates one message and never repeats a call');

// Recording starts only after a second source fence after the committed claim.
$f=goc_scenario();$pdo=$f['pdo'];$sid='CA'.bin2hex(random_bytes(16));goc_dispatch($f,static fn(array $plan):array=>goc_accept($plan,$sid));
$form=goc_form($GLOBALS['gocLastPlan'],$sid);goc_callback($form,'answer',$f['now']+1);$changed=false;
$pdo->afterCommit=static function(GocPDO $pdo)use(&$changed):void{
    $state=$pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn();
    if($state!=='starting')return;$pdo->afterCommit=null;$changed=true;$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");
};
$answer=goc_callback($form,'confirm',$f['now']+2,['Digits'=>'1'],null,goc_recording($form));
goc_check($changed&&$answer===vp3_phone_browser_hangup_v1()&&$GLOBALS['gocRecordingCalls']===0,
    'Source revocation after the real recording claim prevents recording provider entry');

$f=goc_scenario();$pdo=$f['pdo'];$sid='CA'.bin2hex(random_bytes(16));goc_dispatch($f,static fn(array $plan):array=>goc_accept($plan,$sid));
$form=goc_form($GLOBALS['gocLastPlan'],$sid);goc_callback($form,'answer',$f['now']+1);$recording=goc_recording($form);
$answer=goc_callback($form,'confirm',$f['now']+2,['Digits'=>'1'],null,static function(string $method,string $path,array $fields)use($pdo,$recording):array{
    $receipt=$recording($method,$path,$fields);$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");return $receipt;
});
goc_check($answer===vp3_phone_browser_hangup_v1()&&$GLOBALS['gocRecordingCalls']===1
    &&$pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn()==='started',
    'Revocation during recording I/O preserves its returned receipt and withholds subsequent speech');
$recordingSid=$GLOBALS['gocLastRecording'];$pdo->exec('DELETE FROM agent_github_escalation_policies_v1');$pdo->exec('DELETE FROM agent_github_watches_v1');$pdo->exec('DELETE FROM user_calendar_events');
$closed=goc_callback($form,'recording',$f['now']+10,['RecordingSid'=>$recordingSid,'RecordingStatus'=>'completed','RecordingDuration'=>'8',
    'RecordingSource'=>'StartCallRecordingAPI','RecordingChannels'=>'2','RecordingTrack'=>'both']);
goc_check($closed===vp3_phone_browser_hangup_v1()&&$pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn()==='received'
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_recording_jobs_v1')->fetchColumn()===1,
    'Signed recording completion survives removal of the mutable GitHub and Calendar source');

// A post-call report cannot fall back to Main Chat, even after source removal.
$call=$pdo->query('SELECT * FROM phone_browser_calls_v1')->fetch(PDO::FETCH_ASSOC);$job=$pdo->query('SELECT * FROM phone_recording_jobs_v1')->fetch(PDO::FETCH_ASSOC);
$before=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();$pdo->exec('DELETE FROM chat_conversations WHERE id=11');
goc_reject(static fn()=>vp3_phone_recording_deliver_v1($pdo,$job,$call,['summary'=>'PRIVATE_REPORT_SENTINEL'],false),
    'A saved GitHub recording report rejects a missing original private Chat');
goc_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$before
    &&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages WHERE conversation_id=13')->fetchColumn()===0,
    'Post-call recording delivery never creates a personal Chat fallback');

// Terminal history is deliverable without a new phone entitlement or source grant.
$f=goc_scenario();$pdo=$f['pdo'];$sid='CA'.bin2hex(random_bytes(16));
goc_dispatch($f,static fn(array $plan):array=>goc_accept($plan,$sid));$form=goc_form($GLOBALS['gocLastPlan'],$sid);
goc_callback($form,'status',$f['now']+5,['CallStatus'=>'completed']);
$pdo->exec("UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='phone.voice'");
$pdo->exec('DELETE FROM agent_github_escalation_policies_v1');$pdo->exec('DELETE FROM agent_github_watches_v1');$pdo->exec('DELETE FROM user_calendar_events');
$receipt=vp3_operator_outcome_chat_tick_v1($pdo,$f['now']+6);$message=$pdo->query('SELECT conversation_id,message FROM chat_messages ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
goc_check($receipt['delivered']===1&&$receipt['errors']===0&&(int)$message['conversation_id']===11
    &&str_contains($message['message'],'GitHub update phone call'),
    'Retained terminal GitHub outcome uses its private Chat after phone entitlement and source loss');

// Immutable history outranks a CRM number match and survives mutable source loss.
$f=goc_scenario();$pdo=$f['pdo'];$active=goc_active($f);
goc_callback($active['form'],'status',$f['now']+5,['CallStatus'=>'completed']);
$pdo->exec('DELETE FROM agent_github_escalation_policies_v1');$pdo->exec('DELETE FROM agent_github_watches_v1');$pdo->exec('DELETE FROM user_calendar_events');
goc_ddl($pdo,"CREATE TABLE crm_contacts(id INTEGER PRIMARY KEY,owner_user_id INTEGER,name VARCHAR(120),phone VARCHAR(30),status VARCHAR(20))");
$pdo->exec("INSERT INTO crm_contacts VALUES(41,1,'Unrelated CRM label','+16025550100','active')");
$known=vp3_phone_caller_contacts_lookup_v1($pdo,1,['+16025550100']);
$history=vp3_operator_history_v1($pdo,$f['owner'],7,11);$call=$history['calls'][0]??[];
goc_check(($known['+16025550100']['id']??0)===41&&($call['purpose']??'')==='github_update'
    &&($call['contact_id']??-1)===0&&($call['contact_name']??'')==='You',
    'Native GitHub history remains an owner update after source deletion despite an exact CRM phone match');
$raw=$pdo->query('SELECT * FROM phone_browser_calls_v1')->fetch(PDO::FETCH_ASSOC);$impostor=$raw;$impostor['provider_call_sid']='CA'.str_repeat('f',32);
goc_check(!vp3_phone_workspace_github_call_v1($pdo,$impostor),'An unrelated call with the same destination cannot acquire GitHub owner classification');

// Current account permissions control new actions; a returned carrier receipt is
// still a fact even if the owner is suspended while that POST is in flight.
$f=goc_scenario();$pdo=$f['pdo'];$failure=null;
try{$result=goc_dispatch($f,static function(array $plan)use($pdo):array{$accepted=goc_accept($plan);$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');return $accepted;});}
catch(Throwable $error){$failure=$error;}
goc_check($failure===null&&$result==='submitted'&&goc_request($f['request']['id'])['state']==='submitted'
    &&(int)$pdo->query("SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1 WHERE state='submitted' AND provider_sid IS NOT NULL")->fetchColumn()===1
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn()===1,
    'Owner suspension during carrier I/O cannot discard a returned accepted receipt');
$plan=$GLOBALS['gocLastPlan'];$sid=(string)$pdo->query('SELECT provider_sid FROM phone_operator_carrier_attempts_v1')->fetchColumn();$reads=count($GLOBALS['gocHttpReads']);
$answer=goc_callback(goc_form($plan,$sid),'status',$f['now']+5,['CallStatus'=>'completed']);
goc_check($answer===vp3_phone_browser_hangup_v1()&&goc_request($f['request']['id'])['state']==='ended'
    &&count($GLOBALS['gocHttpReads'])===$reads,'Signed terminal receipts finish a suspended owner\'s call without new GitHub reads');

// An unavailable Chat affects announcements, never a valid signed recording fact.
$f=goc_scenario();$pdo=$f['pdo'];$active=goc_active($f);$recordingSid=$GLOBALS['gocLastRecording'];
$pdo->exec('DELETE FROM chat_conversations WHERE id=11');$failure=null;
try{$answer=goc_callback($active['form'],'recording',$f['now']+10,['RecordingSid'=>$recordingSid,'RecordingStatus'=>'completed','RecordingDuration'=>'8',
    'RecordingSource'=>'StartCallRecordingAPI','RecordingChannels'=>'2','RecordingTrack'=>'both']);}
catch(Throwable $error){$failure=$error;}
goc_check($failure===null&&$answer===vp3_phone_browser_hangup_v1()
    &&$pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn()==='received'
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_recording_jobs_v1')->fetchColumn()===1,
    'A missing exact Chat cannot roll back a signed recording receipt or its retained job');

// Main Chat can choose an assigned line, but consent retains its reviewed Agent.
$f=goc_fixture();$pdo=$f['pdo'];$f['selection']=['selected_agent_id'=>0,'conversation_id'=>13,'number_id'=>1];
$enrolled=goc_enroll($f);$incident=goc_observe($f)[0];
$pdo->exec('UPDATE phone_cloud_numbers_v100 SET agent_id=8 WHERE id=1');
$pdo->exec('UPDATE phone_browser_numbers_v1 SET agent_id=8 WHERE phone_number_id=1');
vp3_phone_recording_save_policy_v1($pdo,$f['owner'],8,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
$state=vp3_github_escalation_state_v1($pdo,$f['owner'],$f['now']);
$prepared=vp3_operator_owner_github_prepare_v1($pdo,vp3_github_escalation_source_v1($pdo,1,$incident['id'],$f['now']),$f['now']);
goc_check($state['policies'][0]['needs_review']&&$prepared['state']==='blocked'
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1')->fetchColumn()===0,
    'Main Agent consent cannot silently follow a reviewed outbound line into another Agent assignment');
$input=$enrolled['input'];$input['expected_revision']=$enrolled['saved']['policy']['revision'];
goc_reject(static fn()=>vp3_github_escalation_policy_save_v1($pdo,$f['owner'],$input,$f['now']),
    'The previous line-binding review cannot approve the changed Agent assignment',409);
$binding=vp3_operator_owner_github_binding_v1($pdo,$f['owner'],$f['selection'],$f['now']);$input['binding_revision']=$binding['binding_revision'];
vp3_github_escalation_policy_save_v1($pdo,$f['owner'],$input,$f['now']);
$incident=goc_observe($f)[0];$f['request']=goc_prepare($f,$incident);
goc_check(goc_dispatch($f)==='submitted'&&$GLOBALS['gocLastPlan']['agent_id']===8&&$GLOBALS['gocLastPlan']['chat_agent_id']===0,
    'A fresh explicit policy review can bind the new assigned Agent while preserving exact Main Chat');

// One suspended owner must not abort the shared worker's expiry pass.
$f=goc_scenario();$pdo=$f['pdo'];$other=goc_add_owner($f,4);goc_enroll($other);$incidents=goc_observe($other);$otherRequest=goc_prepare($other,$incidents[0]);
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');$failure=null;
try{$expired=vp3_operator_expire_prepared_v1($pdo,$f['now']+301);}catch(Throwable $error){$failure=$error;}
goc_check($failure===null&&goc_request($otherRequest['id'],4)['state']==='missed'
    &&goc_request($f['request']['id'])['state']==='missed'&&$GLOBALS['gocCarrierCalls']===0,
    'Expired prepared cleanup closes suspended and active owners independently without aborting the worker');

$f=goc_scenario();$pdo=$f['pdo'];$sid='CA'.bin2hex(random_bytes(16));goc_dispatch($f,static fn(array $plan):array=>goc_accept($plan,$sid));
$form=goc_form($GLOBALS['gocLastPlan'],$sid);goc_callback($form,'answer',$f['now']+1);$changed=false;
$pdo->afterCommit=static function(GocPDO $pdo)use(&$changed):void{
    if($pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn()!=='starting')return;
    $pdo->afterCommit=null;$changed=true;$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
};
$failure=null;try{$answer=goc_callback($form,'confirm',$f['now']+2,['Digits'=>'1'],null,goc_recording($form));}catch(Throwable $error){$failure=$error;}
goc_check($failure===null&&$changed&&$answer===vp3_phone_browser_hangup_v1()&&$GLOBALS['gocRecordingCalls']===0
    &&$pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn()==='blocked',
    'Suspension after a recording claim persists the proven pre-I/O veto and returns a safe hangup');

$f=goc_scenario();$pdo=$f['pdo'];$active=goc_active($f);$recordingSid=$GLOBALS['gocLastRecording'];
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
$receiptTables=['phone_operator_carrier_attempts_v1','phone_operator_occurrences_v1','phone_agent_github_call_requests_v1',
    'phone_browser_calls_v1','phone_recording_jobs_v1'];$before=goc_snapshot($receiptTables);
foreach(['-1','8x','100000'] as $duration){
    try{goc_callback($active['form'],'recording',$f['now']+10,['RecordingSid'=>$recordingSid,'RecordingStatus'=>'completed','RecordingDuration'=>$duration,
        'RecordingSource'=>'StartCallRecordingAPI','RecordingChannels'=>'2','RecordingTrack'=>'both']);}
    catch(RuntimeException $error){if($error instanceof PDOException)throw $error;}
    goc_check(goc_snapshot($receiptTables)===$before,'Invalid signed duration '.$duration.' cannot alter suspended-owner recording facts');
}
$answer=goc_callback($active['form'],'recording',$f['now']+10,['RecordingSid'=>$recordingSid,'RecordingStatus'=>'completed','RecordingDuration'=>'8',
    'RecordingSource'=>'StartCallRecordingAPI','RecordingChannels'=>'2','RecordingTrack'=>'both']);
goc_check($answer===vp3_phone_browser_hangup_v1()&&$pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn()==='received'
    &&(int)$pdo->query('SELECT duration_seconds FROM phone_browser_calls_v1')->fetchColumn()===8
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_recording_jobs_v1')->fetchColumn()===0,
    'Valid suspended-owner recording completion retains exact facts without starting new processing');

// Strict routing must fence paid work before download or inference, not merely
// reject the report after those provider operations have already happened.
$recordingChanges=[
    'exact Chat removed'=>"DELETE FROM chat_conversations WHERE id=11",
    'exact Chat transferred'=>"UPDATE chat_conversations SET user_id=3 WHERE id=11",
    'Main Chat line Agent became Profile'=>"UPDATE user_agents SET is_profile_agent=1 WHERE id=7",
    'Main Chat line Agent retired'=>"UPDATE user_agents SET retired_at='2026-01-01 00:00:00' WHERE id=7",
];
foreach($recordingChanges as $label=>$sql){
    if(str_starts_with($label,'Main Chat')){
        $f=goc_fixture();$f['selection']=['selected_agent_id'=>0,'conversation_id'=>13,'number_id'=>1];
        goc_enroll($f);$incident=goc_observe($f)[0];$f['request']=goc_prepare($f,$incident);
    }else $f=goc_scenario();
    $pdo=$f['pdo'];$recorded=goc_recorded($f);$job=$recorded['job'];
    $allowed=vp3_phone_recording_authorize_v1($pdo,$job,true);
    goc_check((int)$allowed['call']['id']===(int)$recorded['call']['id'],'Real paid recording authority is ready before '.$label);
    $pdo->exec($sql);$providers=['fetch'=>0,'speech'=>0,'analyze'=>0];$adapters=[];
    foreach(array_keys($providers) as $edge)$adapters[$edge]=static function()use(&$providers,$edge):never{++$providers[$edge];throw new RuntimeException('Unexpected paid fixture edge: '.$edge);};
    $result=vp3_phone_recording_worker_once_v1($pdo,$adapters);$saved=vp3_phone_recording_row_v1($pdo,(int)$job['id']);
    goc_check(!$result['ok']&&$result['reason']==='authorization_changed'&&$providers===['fetch'=>0,'speech'=>0,'analyze'=>0]
        &&(int)$saved['speech_dispatched']===0&&(int)$saved['analysis_dispatched']===0&&(int)$saved['session_id']===0&&(int)$saved['report_message_id']===0,
        $label.' blocks the actual recording worker before fetch, speech or analysis');
}
$f=goc_scenario();$pdo=$f['pdo'];$recorded=goc_recorded($f);
$pdo->exec('DELETE FROM agent_github_escalation_policies_v1');$pdo->exec('DELETE FROM agent_github_watches_v1');$pdo->exec('DELETE FROM user_calendar_events');
$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");
$allowed=vp3_phone_recording_authorize_v1($pdo,$recorded['job'],true);
goc_check((int)$allowed['call']['id']===(int)$recorded['call']['id'],
    'Retained private recording remains processing-authorized after source removal when its exact Chat, Agent and recording consent remain valid');

// Reordered/replayed source vetoes cannot erase previously recorded consent.
$f=goc_scenario();$pdo=$f['pdo'];$active=goc_active($f);$recordingSid=$GLOBALS['gocLastRecording'];
$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");
$one=goc_callback($active['form'],'turn1',$f['now']+3,['SpeechResult'=>'Continue']);
$two=goc_callback($active['form'],'confirm',$f['now']+4,['Digits'=>'1']);
goc_check($one===vp3_phone_browser_hangup_v1()&&$two===vp3_phone_browser_hangup_v1()
    &&goc_occurrence($f['request'])['reason']==='conversation_reply_withheld',
    'Repeated source-revoked callbacks preserve the existing consented conversation veto');
$answer=goc_callback($active['form'],'recording',$f['now']+10,['RecordingSid'=>$recordingSid,'RecordingStatus'=>'completed','RecordingDuration'=>'8',
    'RecordingSource'=>'StartCallRecordingAPI','RecordingChannels'=>'2','RecordingTrack'=>'both']);
goc_check($answer===vp3_phone_browser_hangup_v1()&&$pdo->query('SELECT recording_state FROM phone_operator_carrier_attempts_v1')->fetchColumn()==='received'
    &&(int)$pdo->query('SELECT duration_seconds FROM phone_browser_calls_v1')->fetchColumn()===8
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_recording_jobs_v1')->fetchColumn()===1,
    'Valid signed recording completion survives repeated source-revoked speech and confirmation callbacks');

echo 'AGENT_GITHUB_OWNER_CALL_V1=PASS ('.($GLOBALS['gocChecks']??0).' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
