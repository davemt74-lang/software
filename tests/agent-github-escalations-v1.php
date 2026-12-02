<?php
declare(strict_types=1);
require __DIR__.'/fixtures/agent-github-escalations-v1.php';
$fixture=ge_fixture_setup();extract($fixture);$checks=0;
function ge_check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;}
function ge_reject(callable $fn,int $status,string $why):void{try{$fn();}catch(DomainException $e){ge_check((int)$e->getCode()===$status,$why.' ('.$e->getCode().')');return;}throw new RuntimeException($why.' was accepted');}
function ge_latest(PDO $pdo,string $category):array{$rows=array_values(array_filter(ge_fixture_incidents($pdo),static fn($r)=>$r['category']===$category));return end($rows)?:[];}
function ge_save(array $changes=[],?int $clock=null):array
{
    $f=$GLOBALS['fixture'];$w=vp3_github_watch_row_v1($f['pdo'],3,$f['watch']['id']);$p=vp3_github_escalation_policy_row_v1($f['pdo'],3,$w['id']);
    $s=vp3_github_state_v1($f['pdo'],$f['owner']);$input=ge_fixture_input($w,$s,$p['revision']??'');return vp3_github_escalation_policy_save_v1($f['pdo'],$f['owner'],array_replace($input,$changes),$clock??$GLOBALS['now']);
}

ge_check(!vp3_github_escalation_state_v1($pdo,$owner,$now)['available'],'Missing escalation upgrade is explicit without disabling ordinary watches');
ge_reject(fn()=>vp3_github_escalation_policy_save_v1($pdo,$owner,ge_fixture_input($watch,$state),$now),503,'Policy cannot create its own tables');
vp3_github_escalations_install_v1($pdo);vp3_github_escalations_install_v1($pdo);
ge_check(vp3_github_escalations_ready_v1($pdo),'Escalation upgrade is idempotent');
$initial=vp3_github_escalation_state_v1($pdo,$owner,$now);
ge_check(count($initial['policies'])===1&&$initial['policies'][0]['revision']===''&&!$initial['policies'][0]['enabled'],'A watch starts with an unconsented default policy');
$disabled=vp3_github_escalation_policy_save_v1($pdo,$owner,['watch_id'=>$watch['id'],'watch_revision'=>$watch['revision'],'expected_revision'=>'','enabled'=>false,'importance'=>'critical','min_priority'=>95],$now);
ge_check(!$disabled['policy']['enabled']&&$disabled['policy']['importance']==='critical'&&$disabled['policy']['conversation_id']===0,'Calling-off preferences can be edited without inventing a route or consent');
$input=ge_fixture_input($watch,$state,$disabled['policy']['revision']);$bad=$input;$bad['binding_revision']=str_repeat('0',64);
ge_reject(fn()=>vp3_github_escalation_policy_save_v1($pdo,$owner,$bad,$now),409,'A stale owner-phone review cannot grant call authority');
$bad=$input;$bad['github_revision']=str_repeat('0',32);ge_reject(fn()=>vp3_github_escalation_policy_save_v1($pdo,$owner,$bad,$now),409,'A stale GitHub policy cannot grant call authority');
$bad=$input;$bad['min_priority']=101;ge_reject(fn()=>vp3_github_escalation_policy_save_v1($pdo,$owner,$bad,$now),422,'Priority is bounded');
$bad=$input;$bad['triggers']['failure']='yes';ge_reject(fn()=>vp3_github_escalation_policy_save_v1($pdo,$owner,$bad,$now),422,'Trigger values must be actual booleans');
ge_reject(fn()=>vp3_github_escalation_policy_save_v1($pdo,['id'=>1],$input,$now),404,'A different owner cannot attach a policy to this watch');
$_SERVER['HTTP_X_TEST_PARTICIPANT']='1';ge_reject(fn()=>vp3_github_escalation_state_v1($pdo,$owner,$now),403,'Connected participant does not get owner escalation state');unset($_SERVER['HTTP_X_TEST_PARTICIPANT']);

// An in-flight read predating explicit enrollment must not fulfill its requested completion.
$claim=vp3_github_watch_claim_v1($pdo,['id'=>$watch['id'],'owner_user_id'=>3],$now);
$ctx=vp3_github_repo_access_v1($pdo,$owner,1357596172,false,'ge_fixture_http');$record=vp3_github_fetch_pr_v1($ctx,1008);
$reads=count($GLOBALS['pr_fixture_reads']);$saved=vp3_github_escalation_policy_save_v1($pdo,$owner,$input,$now+1);$policy=$saved['policy'];
ge_check(count($GLOBALS['pr_fixture_reads'])===$reads,'Reviewing and saving owner call consent performs no provider traffic');
ge_check($policy['enabled']&&$policy['selected_agent_id']===0&&$policy['conversation_id']===31,'Explicit Main Agent uses the reviewed private conversation and route');
ge_check(vp3_github_watch_complete_v1($pdo,$claim,$ctx,$record,$now+1),'An older read may still publish its ordinary verified observation');
ge_check(ge_fixture_incidents($pdo)===[],'An older in-flight observation cannot fulfill later completion enrollment');
ge_check(vp3_github_events_v1($pdo,$owner)===[],'Ordinary first observation remains a quiet milestone baseline');
$fresh=ge_fixture_refresh($fixture,$now+2);$passed=ge_latest($pdo,'checks_passed');
ge_check($fresh['status']==='verified'&&$passed['state']==='open','A new already-passed observation creates explicit completion work');
ge_check(vp3_github_events_v1($pdo,$owner)===[],'Explicit completion does not depend on a normal milestone feed event');
ge_check(vp3_github_escalation_source_v1($pdo,3,$passed['id'],$now+2,false,$fresh['observation'])['eligible'],'A fresh matching observation is eligible for explicit completion below attention threshold');
$repeat=ge_fixture_refresh($fixture,$now+3);$same=ge_latest($pdo,'checks_passed');
ge_check(count(ge_fixture_incidents($pdo))===1&&$same['id']===$passed['id']&&$same['revision']===$passed['revision'],'Unchanged polling keeps one completion identity and stable owner revision');
$p=vp3_github_escalation_policy_row_v1($pdo,3,$watch['id']);$beforeGeneration=vp3_github_watch_row_v1($pdo,3,$watch['id'])['wake_generation'];
$noop=ge_save([],$now+3);ge_check($noop['policy']['revision']===$p['revision']&&vp3_github_watch_row_v1($pdo,3,$watch['id'])['wake_generation']===$beforeGeneration,'Identical policy save does not rearm the request');
$wrong=$repeat['observation'];$wrong['head_sha']=str_repeat('f',40);
ge_check(!vp3_github_escalation_source_v1($pdo,3,$passed['id'],$now+3,false,$wrong)['eligible'],'Fresh proof must match the exact persisted head');
vp3_github_watch_wake_v1($pdo,5,1357596172,1008,$now+4);
ge_check(vp3_github_escalation_source_v1($pdo,3,$passed['id'],$now+4,false,$repeat['observation'])['reason']==='source_required','A newer wake invalidates the old proof generation');
$new=ge_fixture_refresh($fixture,$now+4);ge_check($new['status']==='verified'&&$new['observation']['watch_generation']>$repeat['observation']['watch_generation'],'A fresh request reports the generation it actually claimed');
ge_check(vp3_github_escalation_source_v1($pdo,3,$passed['id'],$now+305)['reason']==='source_required','A historical observation cannot remain current call evidence');

$beforeReopen=vp3_github_incident_row_v1($pdo,3,$passed['id']);
vp3_github_incident_control_v1($pdo,$owner,$passed['id'],$beforeReopen['revision'],'snooze',$now+600,$now+4);
$GLOBALS['ge_source_state']='running';ge_fixture_refresh($fixture,$now+4);
$GLOBALS['ge_source_state']='passed';ge_fixture_refresh($fixture,$now+4);$reopened=ge_latest($pdo,'checks_passed');
ge_check(count(ge_fixture_incidents($pdo))===1&&$reopened['id']===$passed['id']&&$reopened['work_key']===$beforeReopen['work_key']
    &&$reopened['state']==='open'&&(int)$reopened['snooze_until']===$now+600,'Completion can reopen the same never-prepared incident after regression while preserving owner snooze');

$GLOBALS['ge_source_state']='failure';$fresh=ge_fixture_refresh($fixture,$now+5);$failure=ge_latest($pdo,'failure');
ge_check($fresh['status']==='verified'&&$failure['state']==='open'&&(int)$failure['priority']===85,'Failed checks plus high importance produce explained priority 85');
ge_check(!vp3_github_escalation_source_v1($pdo,3,$passed['id'],$now+5)['eligible'],'An old checks-passed incident cannot authorize a call after failure');
$reason=json_decode($failure['priority_reasons_json'],true);ge_check($reason===[['code'=>'failure','points'=>70],['code'=>'importance_high','points'=>15]],'Priority stores deterministic component reasons');
ge_save(['min_priority'=>95],$now+6);ge_fixture_refresh($fixture,$now+6);
ge_check(vp3_github_escalation_source_v1($pdo,3,$failure['id'],$now+6)['reason']==='below_threshold','Attention calls respect the owner threshold');
ge_save([],$now+7);ge_fixture_refresh($fixture,$now+7);
$failure=ge_latest($pdo,'failure');$ack=vp3_github_incident_control_v1($pdo,$owner,$failure['id'],$failure['revision'],'acknowledge',null,$now+7);
ge_reject(fn()=>vp3_github_incident_control_v1($pdo,$owner,$failure['id'],$failure['revision'],'resume',null,$now+7),409,'A stale control cannot undo an acknowledgement');
ge_fixture_refresh($fixture,$now+8);ge_check(vp3_github_escalation_source_v1($pdo,3,$failure['id'],$now+8)['reason']==='acknowledged','Unchanged failure polling preserves acknowledgement');
$snooze=vp3_github_incident_control_v1($pdo,$owner,$failure['id'],$ack['revision'],'snooze',$now+600,$now+8);
ge_check($snooze['acknowledged_epoch']===0&&$snooze['snooze_until']===$now+600,'Snooze replaces acknowledgement with an exact bounded wake time');
ge_reject(fn()=>vp3_github_incident_control_v1($pdo,$owner,$failure['id'],$snooze['revision'],'snooze',$now+604801,$now),422,'Snooze cannot exceed seven days');
ge_reject(fn()=>vp3_github_incident_control_v1($pdo,['id'=>1],$failure['id'],$snooze['revision'],'resume',null,$now+8),404,'Incident controls are owner-scoped');
$resumed=vp3_github_incident_control_v1($pdo,$owner,$failure['id'],$snooze['revision'],'resume',null,$now+9);
ge_check(vp3_github_escalation_source_v1($pdo,3,$failure['id'],$now+9)['eligible'],'Explicit resume clears acknowledgement and snooze');
$GLOBALS['ge_readiness']='calling_window';$view=vp3_github_escalation_state_v1($pdo,$owner,$now+9);$pending=array_values(array_filter($view['incidents'],static fn($r)=>$r['id']===$failure['id']))[0];
ge_check($pending['call']===null&&$pending['call_readiness']['reason']==='calling_window','Pending incidents explain local calling-hour delay without a fabricated call request');
ge_check((int)$pdo->query('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1')->fetchColumn()===0,'Readiness projection is read-only and never prepares calls');unset($GLOBALS['ge_readiness']);

$GLOBALS['ge_source_state']='running';ge_fixture_refresh($fixture,$now+10);
ge_check(vp3_github_incident_row_v1($pdo,3,$failure['id'])['state']==='resolved','Verified recovery closes the prior attention episode');
$GLOBALS['ge_source_state']='failure';ge_fixture_refresh($fixture,$now+11);$regression=ge_latest($pdo,'failure');
ge_check($regression['id']!==$failure['id']&&(int)$regression['episode']===2,'Later same-head regression opens one new episode');
$count=count(ge_fixture_incidents($pdo));ge_fixture_refresh($fixture,$now+12);ge_check(count(ge_fixture_incidents($pdo))===$count,'Continuing regression is not another episode');
$GLOBALS['ge_head']=str_repeat('e',40);ge_fixture_refresh($fixture,$now+13);$newHead=ge_latest($pdo,'failure');
ge_check(vp3_github_incident_row_v1($pdo,3,$regression['id'])['state']==='superseded'&&$newHead['head_sha']===str_repeat('e',40),'A verified new head supersedes old-head attention');
$GLOBALS['ge_source_state']='conflict';ge_fixture_refresh($fixture,$now+14);$conflict=ge_latest($pdo,'conflict');
ge_check((int)$conflict['priority']===90&&vp3_github_incident_row_v1($pdo,3,$newHead['id'])['state']==='resolved','Category transition has its own explained current incident');

// A wake delivered during source HTTP remains a newer generation than this proof.
$didWake=false;$GLOBALS['ge_http_hook']=static function()use(&$didWake,$pdo,$now):void{if(!$didWake){$didWake=true;vp3_github_watch_wake_v1($pdo,5,1357596172,1008,$now+15);}};
$woken=ge_fixture_refresh($fixture,$now+15);unset($GLOBALS['ge_http_hook']);
$current=vp3_github_watch_row_v1($pdo,3,$watch['id']);
ge_check($woken['status']==='verified'&&$woken['observation']['watch_generation']<(int)$current['wake_generation'],'Returned proof never relabels an in-flight read as the later wake generation');
ge_check(!vp3_github_escalation_source_v1($pdo,3,$conflict['id'],$now+15,false,$woken['observation'])['eligible'],'A wake during HTTP requires another source check before calling');
ge_fixture_refresh($fixture,$now+16);

// Shared provider limits and budget cannot be bypassed by force-fresh owner-call reads.
$_SERVER['HTTP_X_TEST_SCENARIO']='rate';$limited=ge_fixture_refresh($fixture,$now+17);unset($_SERVER['HTTP_X_TEST_SCENARIO']);$reads=count($GLOBALS['pr_fixture_reads']);
ge_check($limited['status']==='deferred'&&$limited['reason']==='source_backoff','Provider rate limits defer source verification');
vp3_github_watch_wake_v1($pdo,5,1357596172,null,$now+18);$again=ge_fixture_refresh($fixture,$now+18);
ge_check($again['reason']==='source_backoff'&&count($GLOBALS['pr_fixture_reads'])===$reads,'Fresh call requests and signed wakes preserve provider backoff without HTTP');
$after=$limited['retry_until']+1;ge_fixture_refresh($fixture,$after);
$w=vp3_github_watch_row_v1($pdo,3,$watch['id']);$before=$w;$reads=count($GLOBALS['pr_fixture_reads']);
$budget=vp3_github_watch_refresh_v1($pdo,3,$w['id'],$w['revision'],$w['grant_stamp'],'ge_fixture_http',$after+1,microtime(true)-1);
ge_check($budget['reason']==='source_budget'&&count($GLOBALS['pr_fixture_reads'])===$reads&&vp3_github_watch_row_v1($pdo,3,$watch['id'])===$before,'An exhausted shared deadline performs no provider read or watch mutation');
$GLOBALS['ge_timeouts']=[];ge_check(ge_fixture_refresh($fixture,$after+2)['status']==='verified','A bounded preflight can verify current evidence again');
ge_check(max($GLOBALS['ge_timeouts'])<=4500,'Each source HTTP request retains the native per-request timeout bound');
$GLOBALS['ge_timeouts']=[];$bounded=vp3_github_watch_refresh_v1($pdo,3,$w['id'],$w['revision'],$w['grant_stamp'],'ge_fixture_http',$after+3,microtime(true)+0.8);
ge_check($bounded['status']==='verified'&&max($GLOBALS['ge_timeouts'])<=800,'Shared remaining deadline clamps every provider request timeout');
$reads=count($GLOBALS['pr_fixture_reads']);$pdo->prepare('UPDATE agent_connections_v1 SET access_expires_at=? WHERE owner_user_id=3')->execute([time()+5]);
$budget=vp3_github_watch_refresh_v1($pdo,3,$w['id'],$w['revision'],$w['grant_stamp'],'ge_fixture_http',$after+4,microtime(true)+0.8);
ge_check($budget['reason']==='source_budget'&&count($GLOBALS['pr_fixture_reads'])===$reads,'OAuth rotation does not start when its bounded transport cannot fit remaining time');
$pdo->prepare('UPDATE agent_connections_v1 SET access_expires_at=? WHERE owner_user_id=3')->execute([time()+3600]);
$after+=40;ge_fixture_refresh($fixture,$after);
$other=vp3_github_watch_create_v1($pdo,$owner,1357596172,1011,'ge_fixture_http',$after);$leased=vp3_github_watch_claim_v1($pdo,['id'=>$other['id'],'owner_user_id'=>3],$after);
$reads=count($GLOBALS['pr_fixture_reads']);$busy=ge_fixture_refresh($fixture,$after+1);
ge_check($busy['reason']==='source_busy'&&count($GLOBALS['pr_fixture_reads'])===$reads,'Native preflight shares the ordinary worker credential lease');
$pdo->prepare('UPDATE agent_github_watches_v1 SET lease_token=\'\',lease_until=0 WHERE id=?')->execute([$other['id']]);

// Incident failure must roll back publication, including state transitions of existing episodes.
$priorWatch=vp3_github_watch_row_v1($pdo,3,$watch['id']);$priorIncidents=ge_fixture_incidents($pdo);$priorEvents=vp3_github_events_v1($pdo,$owner);
$pdo->exec($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
    ?"CREATE TRIGGER ge_abort_incident BEFORE INSERT ON agent_github_incidents_v1 BEGIN SELECT RAISE(ABORT,'fixture incident failure'); END"
    :"CREATE TRIGGER ge_abort_incident BEFORE INSERT ON agent_github_incidents_v1 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture incident failure'");
$GLOBALS['ge_source_state']='changes_requested';
try{$failed=ge_fixture_refresh($fixture,$after+2);}finally{$pdo->exec('DROP TRIGGER ge_abort_incident');}
$failedWatch=vp3_github_watch_row_v1($pdo,3,$watch['id']);
ge_check($failed['status']==='deferred'&&ge_fixture_incidents($pdo)===$priorIncidents,'Failed incident publication rolls back all incident creation and prior episode changes');
ge_check($failedWatch['record_enc']===$priorWatch['record_enc']&&$failedWatch['last_success_epoch']===$priorWatch['last_success_epoch']&&vp3_github_events_v1($pdo,$owner)===$priorEvents,'Observation and milestone publication roll back with the incident transaction');
$after+=40;$GLOBALS['ge_source_state']='conflict';ge_fixture_refresh($fixture,$after);
$priorCount=count(ge_fixture_incidents($pdo));$pausedDuring=false;
$GLOBALS['ge_http_hook']=static function()use(&$pausedDuring,$pdo,$owner,&$watch,$after):void{
    if($pausedDuring)return;$pausedDuring=true;$current=vp3_github_watch_row_v1($pdo,3,$watch['id']);
    $watch=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$current['revision'],'pause',$after+1);
};
$GLOBALS['ge_source_state']='changes_requested';$superseded=ge_fixture_refresh($fixture,$after+1);unset($GLOBALS['ge_http_hook']);
ge_check($superseded['status']==='superseded'&&count(ge_fixture_incidents($pdo))===$priorCount,'Pause during source HTTP fences both observation and incident publication');
$watch=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$watch['revision'],'resume',$after+2,$state['revision']);$after+=3;

$GLOBALS['ge_source_state']='merged';ge_fixture_refresh($fixture,$after+2);$merged=ge_latest($pdo,'merged');
ge_check($merged&&vp3_github_escalation_source_v1($pdo,3,$merged['id'],$after+2)['eligible'],'Explicit merge completion qualifies independently of attention score');
$GLOBALS['ge_phone_revision']=2;$public=vp3_github_escalation_state_v1($pdo,$owner,$after+2);$p=array_values(array_filter($public['policies'],static fn($r)=>$r['watch_id']===$watch['id']))[0];
ge_check($p['needs_review']&&$p['reason']==='binding_changed','Owner-phone change requires renewed policy review');unset($GLOBALS['ge_phone_revision']);
$rawPolicy=vp3_github_escalation_policy_row_v1($pdo,3,$watch['id']);$rawWatch=vp3_github_watch_row_v1($pdo,3,$watch['id']);
$request=ge_fixture_request($pdo,$merged,$rawPolicy,$rawWatch,$after+2);
$GLOBALS['ge_source_state']='failure';ge_fixture_refresh($fixture,$after+2);
$GLOBALS['ge_source_state']='merged';ge_fixture_refresh($fixture,$after+2);
ge_check(vp3_github_incident_row_v1($pdo,3,$merged['id'])['state']==='resolved'
    &&(int)$pdo->query('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1')->fetchColumn()===1,'A completion with any native request is never reopened or automatically rearmed');
$off=vp3_github_escalation_policy_save_v1($pdo,$owner,['watch_id'=>$watch['id'],'watch_revision'=>$watch['revision'],'expected_revision'=>$rawPolicy['revision'],'enabled'=>false],$after+3);
ge_check(!$off['policy']['enabled']&&!vp3_github_escalation_source_v1($pdo,3,$merged['id'],$after+3)['eligible'],'Disabling withdraws source call authority without changing native receipts');
ge_save([],$after+4);ge_fixture_refresh($fixture,$after+4);
ge_check(count(array_filter(ge_fixture_incidents($pdo),static fn($r)=>$r['category']==='merged'))===1,'Re-enabling the same consumed completion does not create a second incident');
$beforeRequest=$pdo->query('SELECT * FROM phone_agent_github_call_requests_v1')->fetch(PDO::FETCH_ASSOC);
$stop=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$watch['revision'],'stop',$after+5);vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$stop['revision'],'remove',$after+6);
ge_check(vp3_github_escalation_policy_row_v1($pdo,3,$watch['id'])===null,'Watch removal withdraws its policy');
ge_check(vp3_github_incident_row_v1($pdo,3,$merged['id'])['state']!=='open','Watch removal leaves source incident eligibility closed');
ge_check($pdo->query('SELECT * FROM phone_agent_github_call_requests_v1')->fetch(PDO::FETCH_ASSOC)===$beforeRequest,'Watch removal preserves exact uncertain native request and deferred receipt history');
ge_check(!vp3_github_escalation_source_v1($pdo,3,$merged['id'],$after+6)['eligible'],'Retained receipt history cannot resurrect a removed source');
$view=vp3_github_escalation_state_v1($pdo,$owner,$after+6);$receipt=array_values(array_filter($view['incidents'],static fn($r)=>$r['id']===$merged['id']))[0];
ge_check($receipt['head_sha']===''&&$receipt['call']['state']==='uncertain','Read state retains truthful call facts while redacting removed GitHub evidence');
ge_check(!str_contains(json_encode($view),'ghu_')&&!str_contains(json_encode($view),$rawPolicy['destination_hash']),'Public policy/incident state exposes no credential or phone binding secret');
echo 'AGENT_GITHUB_ESCALATIONS_V1=PASS ('.$checks.' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
