<?php
declare(strict_types=1);

// Supplemental rehearsal on a disposable owner. Never advance a trial clock or
// substitute a ready observation for an earlier partial one.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';

$refresh=static function()use($pdo,$one,$binding):void{
    $tick=vp3_github_watch_tick_v1($pdo,null,'trial_github_transport_v7');
    scope_check($tick['updated']===1&&$tick['errors']===0&&trial_exact_observation_v7($pdo,$one,$binding),
        'The offline watch confirms the same pull request');
};
$refresh();
profile_analytics_period_fixture_row_v1($pdo,'profile_events',$pendingEvent7);
trial_catalog_v7($pdo);
trial_github_list_v7($pdo,$one);
$scope=vp3_role_scope_v3($one,$binding);
$roles=array_keys(vp3_specialist_catalog_v1());
sort($roles);

require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
$full=in_array('--fresh-each',$argv,true);
$stream=in_array('--stream',$argv,true);
$mixed=in_array('--mixed',$argv,true);
if($mixed){
    $disabled=['production','education','github','video','annotation','hardware','development'];
    foreach([...$disabled,'advertising'] as $id){
        $settings=vp3_specialist_management_state_v1($pdo,$one);
        vp3_specialist_management_update_v1($pdo,$one,$id,$settings['revision'],
            $id==='advertising'?['activity_mode'=>'on_request']:['enabled'=>false]);
    }
    $roles=array_values(array_diff($roles,$disabled,['advertising']));
}
$matched=match($argv[1]??''){'--matched=45'=>45,'--matched=8'=>8,default=>0};
$open=$matched||$stream||in_array('--open',$argv,true);
if($open)$pdo->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
    ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
require_once dirname(__DIR__).'/includes/ddd-productivity-v1.php';
$pdo->exec("CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
    run_id INTEGER,specialist_key TEXT,service_key TEXT,service_job_key TEXT,source TEXT,service_status TEXT,usage_known INTEGER,
    total_tokens INTEGER,cost_currency TEXT,estimated_cost_micros INTEGER,created_at TEXT)");
$pass=static fn()=>vp3_agent_loop_pass_v1($pdo,$one,$binding,time(),'timer');
$view=static fn()=>vp3_agent_loop_diagnostics_v1($pdo,$one,17,$binding['conversation_id'],time());
scope_check($view()['status']==='pending','Opening diagnostics does not start a pass');
$before=scope_messages();
$check=static function(array $d,bool $visible)use($roles){
    scope_check(count($d['roles'])===count($roles)+1&&$d['status']==='running'&&$d['origin']==='timer'
        &&$d['presence']===($visible?'recent':'away'),'All roles observed within the correct Chat context');
    foreach($roles as $id)scope_check($d['roles'][$id]['inspections']>0&&$d['roles'][$id]['cycles']>0,
        $id.' has a native observation and a rule evaluation');
    scope_check($d['roles']['ob1']['received']>0&&count($d['exchanges'])>0,'OB1 received changed findings');
    scope_check(!preg_match('/authority|entry_key|credential|metadata_json|[0-9a-f]{32}/i',json_encode($d)),'No private checkpoint material in DDD');
};
if($matched)require __DIR__.'/fixtures/ddd-clock-v30.php';
if($stream){
    foreach([true,false] as $visible){
        if(!$visible){
            if(trim((string)fgets(STDIN))!=='closed')throw new RuntimeException('Browser shutdown signal required.');
            $pdo->exec('DELETE FROM agent_activity_state');
            $prior=$d;
        }
        // Optional release gate waits on the real worker clock, including idle readers.
        $modeStart=time();
        for($turn=0;$turn<($full&&!$visible?47:7);$turn++){
            if(!$visible||$turn)sleep(10);
            if($visible)$pdo->exec('UPDATE agent_activity_state SET last_heartbeat_at=NOW()');
            $result=$pass();
            scope_check($result['state']==='complete'&&$result['roles']===count($roles)+1,'Independent server turn committed');
            if($full&&!$visible&&$turn>=6){
                $current=$view();
                $remaining=array_filter($roles,static fn($id)=>$current['roles'][$id]['inspections']<=$prior['roles'][$id]['inspections']);
                if(!$remaining)break;
                if($turn%6===0)fwrite(STDERR,'Waiting for fresh closed inspections · '.implode(',',$remaining).PHP_EOL);
            }
        }
        $d=$view();
        $check($d,$visible);
        if($full){
            foreach($roles as $id){
                $r=$d['roles'][$id];
                scope_check($r['last_inspection']>=$modeStart&&$r['inspections']>($visible?0:$prior['roles'][$id]['inspections']),
                    $id.' fresh native inspection in '.($visible?'open':'closed').' window');
            }
            scope_check(($d['roles']['ob1']['review_at']??0)>=$modeStart,'OB1 evaluated in this window');
            fwrite(STDERR,'PASS '.($visible?'open':'closed').' · 28 fresh specialist inspections + OB1 · '.(time()-$modeStart).'s'.PHP_EOL);
        }
        if(!$visible){
            foreach($d['roles'] as $id=>$r)scope_check($r['away_cycles']>0&&$r['cycles']>$prior['roles'][$id]['cycles'],
                $id.' progressed without a Chat heartbeat');
            scope_check(array_sum(array_column($d['roles'],'inspections'))>array_sum(array_column($prior['roles'],'inspections')),
                'Native service continued while Chromium was closed');
        }
        $d['productivity']=vp3_prod_report_v1($pdo,$one,17,$binding['conversation_id'],24,time());
        $team=$d['productivity']['team'];
        scope_check(!$d['productivity']['coverage']['partial']&&count($d['productivity']['roles'])===29&&$team['checks']===array_sum(array_column($d['roles'],'cycles'))
            &&$team['inspections']===array_sum(array_column($d['roles'],'inspections')),
            'Productivity matches the saved open or browser-away counters');
        echo 'LOOP='.json_encode($d,JSON_THROW_ON_ERROR).PHP_EOL;
        fflush(STDOUT);
    }
    exit;
}

// Exercise cold startup and the actual native readers without an external provider.
for($i=0;$i<5;$i++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
$result=$pass();
$d=$view();
$check($d,$open);
if($mixed){
    $reviews=$d['management']??[];
    scope_check(count($roles)===20&&count(array_filter($d['roles'],static fn($r)=>isset($r['review_at'])))===21
        &&($reviews['at']??0)===$d['at']&&empty($reviews['behind']),'20 scheduled specialists and OB1 have scoped worker review times');
    foreach($d['exchanges'] as $x)if(!isset($d['roles'][$x['from']],$d['roles'][$x['to']]))throw new RuntimeException('Inactive endpoint');
    scope_check(!array_intersect(array_keys($d['roles']),[...$disabled,'advertising']),'No disabled or on-request roles were activated');
    exit;
}
scope_check($pass()['state']==='recent'&&$view()===$d,'Duplicate invocation cannot replay a pass');
scope_check($before===scope_messages()&&!scope_runs(1,17,'initiative.plan'),
    'A local pass does not enqueue a model or send a message');
[$live,,$grants,$epochs]=vp3_loop_scope_v1($pdo,$one,$binding);
$prior=vp3_loop_load_v1($pdo,$scope,$epochs);
$rows=vp3_loop_observations_v1($pdo,$scope,$grants,$epochs);
$next=vp3_loop_reduce_v1($prior,$scope,$epochs,$rows,[],[], $d['presence'],time()+10,'timer');
scope_check(count($next['exchanges'])===count($prior['exchanges'])&&array_sum(array_column($next['roles'],'received'))>
    array_sum(array_column($prior['roles'],'received')),'Unchanged evidence delivers existing requests without generating another wave');
scope_check(!array_filter($next['exchanges'],fn($x)=>$x['to']!=='ob1'&&$x['completed']),
    'A clock tick cannot acknowledge native work');
$pdo->exec('PRAGMA query_only=ON');
scope_check($view()===$d&&vp3_agent_loop_diagnostics_v1($pdo,$one,17,170,time()+2000)['status']==='late',
    'Read-only DDD distinguishes a stalled worker');
$pdo->exec('PRAGMA query_only=OFF');
scope_check(vp3_agent_loop_diagnostics_v1($pdo,$one,17,171,time())['status']==='unavailable',
    'A different conversation cannot see the checkpoint');

vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$run=(int)end($plans)['id'];
$seen=[];
$verified=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
    static function(string $prompt)use(&$seen){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $seen=array_keys(array_filter($packet['specialists']??[],fn($row)=>!empty($row['inspection_history'])));
        return '{"jobs":[]}';
    },allowDelivery:false);
$journal=vp3_loop_journal_v1($pdo,$scope,$epochs,time());
scope_check(count($seen)===28&&!empty($verified['ok'])&&count(array_filter($journal,fn($row)=>$row['reviewed']>0))===29,
    'All 28 native inspection histories reached one OB1 assessment, with scoped receipts');
$pdo->exec("UPDATE agent_workflow_runs SET created_at=COALESCE(NULLIF(created_at,''),CURRENT_TIMESTAMP),updated_at=CURRENT_TIMESTAMP");
require_once dirname(__DIR__).'/includes/ddd-productivity-sources-v1.php';
$issues=[];
$events=vp3_prod_sources_v1($pdo,$live,$scope,$grants,$epochs,time()-3600,time(),$issues);
require_once dirname(__DIR__).'/includes/ddd-productivity-metrics-v1.php';
$summary=vp3_prod_metrics_v1($events,vp3_prod_roles_v1(),time()-3600,time(),['eligible'=>array_keys($epochs),'partial'=>false,'issues'=>[],'since'=>time()-3600,'last'=>time()]);
scope_check(!$issues&&$summary['ob1']['reviewed']===28&&$summary['team']['outputs']===0,'OB1 reviewed the team without inventing a deliverable');
scope_check($before===scope_messages(),'Delivery remains independent');


$now=time();
$pair=['gmail','tasks'];
if(!isset(VP3_LOOP_LINKS_V1[$pair[0]][$pair[1]]))$pair[1]=array_key_first(VP3_LOOP_LINKS_V1['gmail']);
[$a,$b]=$pair;
$inputs=array_fill_keys($pair,['evidence_count'=>1,'report_count'=>0]);
$catalog=array_fill_keys($pair,['review_access'=>['review'=>'eligible']]);
$auth=array_intersect_key($epochs,array_flip([...$pair,'ob1']));
$proof=static fn($v)=>hash('sha256',$v);
$sample=static fn($v,$t,$start)=>['coverage'=>'ready','attempt_epoch'=>$start,'checked_epoch'=>$t,
    'next_review_epoch'=>$t+300,'found'=>1,'evidence'=>$proof($v)];
$turn=static fn($state,$data,$at,$journal=[])=>vp3_loop_reduce_v1($state,$scope,$auth,$data,[],$journal,'away',$at,'timer');
$pending=static fn($s)=>array_values(array_filter($s['exchanges'],fn($e)=>$e['from']===$a&&$e['to']===$b&&!$e['completed']));
$base=[$a=>$sample('A',$now,$now-1),$b=>$sample('other',$now,$now-1)];
$start=$turn([],$base,$now);
$second=$turn($start,$base,$now+10);
scope_check(count($pending($second))===1&&$pending($second)[0]['outcome']==='received',
    'An earlier attempt that finished in the request second cannot count as a new peer check');
$changed=$base;
$changed[$a]=$sample('B',$now+20,$now+19);
$third=$turn($second,$changed,$now+20);
$changed[$a]=$sample('A',$now+30,$now+29);
$fourth=$turn($third,$changed,$now+30);
scope_check(count($pending($fourth))===1&&$pending($fourth)[0]['at']===$now+30,
    'A genuine A to B to A change supersedes the previous request');
$changed[$b]=$sample('other',$now+40,$now+39);
$final=$turn($fourth,$changed,$now+40);
scope_check(!$pending($final)&&$final['exchanges'][$pending($fourth)[0]['id']]['outcome']==='unchanged',
    'A later valid peer read closes the request without another change');
$partial=$base;
$partial[$a]['coverage']='unavailable';
$report=[$a=>['latest'=>99,'waiting'=>1]];
$blocked=$turn([],$partial,$now,$report);
$partial[$a]['coverage']='limited';
$recovered=$turn($blocked,$partial,$now+10,$report);
scope_check(!$pending($blocked)&&count($pending($recovered))===1&&$pending($recovered)[0]['kind']==='report',
    'A temporarily missing source cannot consume a verified report before recovery');
$partial[$a]['coverage']='ready';
$partial[$a]['found']=0;
$partial[$a]['evidence']=$proof('empty');
$cleared=$turn($start,$partial,$now+10);
scope_check(!$pending($cleared),'A cleared source withdraws work based on an obsolete finding');
$pdo->beginTransaction();
agent_brain_v122_upsert_system_memory($one,'initiative_sweep',VP3_LOOP_SUBJECT_V1,'Temporary comparison test.',$final);
$hints=static fn($inputs,$when)=>vp3_loop_comparisons_v1($pdo,$scope,$auth,$catalog,$inputs,$when);
scope_check(count($hints($inputs,$now+41))===1&&!$hints([$a=>$inputs[$a]],$now+41)&&!$hints($inputs,$now+700),
    'Optional OB1 comparisons require current independent evidence on both sides and expire');
$cron=$final;
$cron['origin']='cron';
agent_brain_v122_upsert_system_memory($one,'initiative_sweep',VP3_LOOP_SUBJECT_V1,'Cron comparison test.',$cron);
scope_check(count($hints($inputs,$now+940))===1&&!$hints([$a=>$inputs[$a]],$now+940)&&!$hints($inputs,$now+1020),
    'The default cron comparison survives one 15-minute pass, requires both current inputs and still expires');
$pdo->rollBack();
// Three independent requests compete for two slots. A receipt for the
// first two must never consume the third, even if a later model ran.
$fixture=$prior;
$fixture['exchanges']=[];
$fixture['roles']['ob1']['last_ob1']=$now;
$seen=[];
foreach(VP3_LOOP_LINKS_V1 as $from=>$partners){
    foreach($partners as $to=>$_){
        if(isset($seen[$from])||isset($seen[$to]))continue;
        $seen[$from]=$seen[$to]=true;
        $id=substr($proof($from.$to),0,12);
        $fixture['exchanges'][$id]=compact('id','from','to')+['kind'=>'request','outcome'=>'changed','completed'=>$now-2];
        if(count($seen)===6)break 2;
    }
}
$pdo->beginTransaction();
agent_brain_v122_upsert_system_memory($one,'initiative_sweep',VP3_LOOP_SUBJECT_V1,'Three independent pairs.',$fixture);
$ask=static function()use($pdo,$scope,$epochs,$seen,$now){
    vp3_loop_comparisons_v1($pdo,$scope,$epochs,array_fill_keys(array_keys($seen),['review_access'=>['review'=>'eligible']]),
        array_fill_keys(array_keys($seen),['evidence_count'=>1]),$now,$offered);
    return $offered;
};
$batch=$ask();
vp3_loop_record_offers_v1($pdo,$scope,$epochs,$batch,500,$now);
$remaining=$ask();
scope_check(count($batch)===2&&count($remaining)===1&&!array_intersect_key($batch,$remaining),
    'A verified OB1 turn leaves the unoffered pair ready for the next assessment');
vp3_loop_record_offers_v1($pdo,$scope,$epochs,$remaining,501,$now);
scope_check(!$ask(),'A comparison offer cannot be consumed again');
$pdo->rollBack();
$state=vp3_specialist_management_state_v1($pdo,$one);
vp3_specialist_management_update_v1($pdo,$one,$a,$state['revision'],['enabled'=>false]);
$restricted=$view();
scope_check(!isset($restricted['roles'][$a])&&!array_filter($restricted['exchanges'],fn($e)=>in_array($a,[$e['from'],$e['to']],true)),
    'Live revocation removes both ends of the affected links from DDD');
