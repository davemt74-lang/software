<?php
declare(strict_types=1);

// Independent routes in a disposable owner account. The scheduler creates
// ordinary workflow rows but no model, external message or provider is used.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
function get_tracks(...$args):array{return [];}
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-initiative-opportunity-schedule-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-schedule-v1.php';
$initial=$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410'];
$lanes=static fn()=>vp3_initiative_opportunity_checkpoint_v1($one,$binding);
vp3_initiative_schedule_opportunities_v1($pdo,$one,$binding);
$first=$lanes();
scope_check(array_keys($first)===VP3_INITIATIVE_OPPORTUNITY_LANES_V1
    &&!in_array('checking',array_column($first,'state'),true),'One visit resolves all six independent checks');
$jobs=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_runs WHERE source_kind='agent_initiative'")->fetchColumn();
$before=$jobs();
vp3_initiative_schedule_opportunities_v1($pdo,$one,$binding);
scope_check($lanes()===$first&&$jobs()===$before,'A second visit cannot claim current reservations');
$past=$first;
$past['research']['checked_at']=time()-121;
$past['brainstorm']['checked_at']=time()-130;
$past['research']['state']='checking';
vp3_initiative_opportunity_save_v1($one,$binding,$past);
vp3_initiative_schedule_opportunities_v1($pdo,$one,$binding);
$next=$lanes();
$changed=array_keys(array_filter($next,static fn($check,$lane)=>$check!==$past[$lane],ARRAY_FILTER_USE_BOTH));
scope_check($changed===['research','brainstorm']&&$next['research']['state']!=='checking',
    'Only due sources recover after a stalled reservation alongside another due source');
scope_check(!vp3_initiative_opportunity_checkpoint_v1($one,['revision'=>str_repeat('f',32)]+$binding),
    'A new policy has independent eligibility');
vp3_initiative_schedule_office_entries_v1($pdo,$one,$binding);
$rules=vp3_coordination_rules_v1($pdo,$one,17);
vp3_coordination_rule_settings_v1($pdo,$one,17,170,$rules['revision'],['annotation'=>['saved_finding'=>'report']]);
coordination_fixture_gmail_observe($pdo,$one);
putenv('VP3_INITIATIVE_MAX_JOBS=3');
$scan=static function(bool $worker)use($pdo,$one,$binding){
    $observations=$worker?[]:null;
    $ok=vp3_initiative_schedule_coordination_v1($pdo,$one,$binding,true,$outcome,$failure,allowDelivery:false,observations:$observations);
    if(!$ok)throw new RuntimeException(json_encode($failure,JSON_THROW_ON_ERROR));
    return $outcome;
};
scope_check($scan(false)==='queued_chat_handoff'&&$scan(false)==='not_due'&&vp3_coordination_scan_due_v1($one,$binding,true),
    'A Chat scan checks its own cadence without consuming the worker review');
$queued=static function()use($pdo){
    $q=$pdo->query("SELECT json_extract(goal,'$.coordination_route.specialist') AS role,
        json_extract(goal,'$.primary') AS source,json_extract(goal,'$.coordination_priority') AS priority
        FROM agent_workflow_runs WHERE owner_user_id=1 AND agent_id=17 AND source_key LIKE 'coordination:%' ORDER BY id");
    return $q->fetchAll(PDO::FETCH_ASSOC);
};
$batch=$queued();
scope_check(count($batch)===3&&count(array_unique(array_column($batch,'role')))===3
    &&count(array_unique(array_column($batch,'priority')))===2,
    'The same three slots serve three different specialists with mixed priorities');
$summary=vp3_discovery_timing_v9($one,$binding);
scope_check(isset($summary['gmail']['chat_at'])&&!isset($summary['gmail']['worker_at'])
    &&$summary['gmail']['queued']===1&&count($summary['tasks']['office'])===3,
    'Discovery reports separate Chat, worker, route and office clocks');
scope_check($scan(true)!=='not_due'&&$scan(true)==='not_due'&&!vp3_coordination_scan_due_v1($one,$binding),
    'The worker can immediately run once without resetting Chat eligibility');
$both=$queued();
scope_check(count($both)<=6&&count(array_unique(array_column($both,'source')))===count($both),
    'Concurrent routes respect the configured batch limit and deduplicate the exact subject');
$status=vp3_discovery_timing_v9($one,$binding);
scope_check($status['gmail']['worker_due_at']===$status['gmail']['worker_at']+30
    &&$status['gmail']['chat_at']===$summary['gmail']['chat_at']
    &&$status['research']['due_at']===$next['research']['checked_at']+120
    &&!str_contains(json_encode($status,JSON_THROW_ON_ERROR),'vendor'),
    'The read-only diagnostic contains independent eligibility and no evidence text');
scope_check(!vp3_discovery_timing_v9($one,['revision'=>str_repeat('f',32)]+$binding)
    &&$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']===$initial,'Different bindings cannot reuse the clocks and prior scope is restored');
$now=time();$items=$routes=$candidates=[];
foreach(['tasks','tasks','planning','gmail','canvas','connected-sites','transcripts','marketing','profile','annotation'] as $i=>$id){
    $ref='record'.$i;
    $items[$ref]=['specialist'=>$id];
    $routes[$ref]=['specialist'=>$id,'trigger'=>'saved_finding','action'=>'report'];
    $candidates[]=['primary'=>$ref,'priority'=>$i<2?'high':'normal'];
}
$items['record2']['start_at']=gmdate(DATE_ATOM,$now+60);
$items['record3']['due_at']=gmdate(DATE_ATOM,$now+120);
$items['record8']['due_at']=gmdate(DATE_ATOM,$now+30);
$items['record0']['due_at']=gmdate('Y-m-d H:i:s',$now+1800-7*3600);
$items['record5']['due_at']='tomorrow';
$items['record7']['due_at']=gmdate('Y-m-d',$now);
$rank=vp3_coordination_rank_v9($candidates,$items,$routes,['annotation'=>$now-65],$now,new DateTimeZone('America/Phoenix'));
scope_check(array_slice(array_column($rank,'primary'),0,4)===['record2','record3','record9','record0']
    &&array_slice(array_column($rank,'deadline'),0,4)===[$now+60,$now+120,0,$now+1800]
    &&end($rank)['primary']==='record1','Imminent deadlines, a waiting report and nine distinct roles precede the second task');
scope_check(vp3_coordination_deadline_v9(['due_at'=>'tomorrow'],$now)===null
    &&vp3_coordination_deadline_v9(['due_at'=>'2026-12-27'],$now)===null
    &&vp3_coordination_deadline_v9(['due_at'=>gmdate(DATE_ATOM,$now+45),'limited'=>true],$now)===null,
    'A vague date, date-only reminder and limited observation cannot acquire precise urgency');
scope_check(!$scopeInference&&!$pdo->inTransaction(),'All admissions complete without provider calls or leaked locks');
echo "INDEPENDENT_DISCOVERY_V9=PASS\n";
