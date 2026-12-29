<?php
declare(strict_types=1);

// No connection to the installed goal store. Exercise the same joins,
// coverage arithmetic, ranking and forecast settlement as production.
$goals=new PDO('sqlite::memory:');
$goals->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$goals->sqliteCreateFunction('DATEDIFF',static fn($a,$b)=>(int)((strtotime($a)-strtotime($b))/86400),2);
$goals->exec("CREATE TABLE agent_goals(id INTEGER,owner_user_id INTEGER,goal TEXT,status TEXT,priority INTEGER,
    execution_mode TEXT,target_date TEXT,success_criteria TEXT);
    CREATE TABLE agent_goal_objectives(id INTEGER,owner_user_id INTEGER,goal_id INTEGER,objective_run_id INTEGER,
    contribution_weight INTEGER,created_at TEXT);
    CREATE TABLE agent_workflow_runs(id INTEGER,owner_user_id INTEGER,source_kind TEXT,title TEXT,goal TEXT,status TEXT,
    work_priority INTEGER,source_hash TEXT,updated_at TEXT,objective_verification_status TEXT,objective_verified_at TEXT);
    CREATE TABLE agent_goal_review_snapshots(id INTEGER,owner_user_id INTEGER,goal_id INTEGER,state_hash TEXT,
    captured_at TEXT,forecast_date TEXT,outcome_status TEXT,resolved_at TEXT,actual_achieved_at TEXT,forecast_error_days INTEGER);
    CREATE TABLE agent_goal_events(owner_user_id INTEGER,goal_id INTEGER,event_type TEXT,event_json TEXT)");
$create=$goals->prepare("INSERT INTO agent_goals VALUES(?,1,'Controlled objective','active',?,'manual',?,'All verified')");
for($i=1;$i<=25;$i++)$create->execute([$i,$i===1?100:10,$i===1?gmdate('Y-m-d',$clock-86400):null]);
$link=$goals->prepare("INSERT INTO agent_goal_objectives VALUES(?,1,1,?,100,'2026-01-01')");
$runGoal=$goals->prepare("INSERT INTO agent_workflow_runs VALUES(?,1,'objective_plan','Goal','Controlled','completed',
    10,?,'2026-01-08','achieved','2026-01-08 10:00:00')");
for($i=1;$i<=32;$i++){
    $link->execute([$i,$i]);
    $runGoal->execute([$i,sha1((string)$i)]);
}
$members=static fn()=>agent_goal_objectives_v1710($goals,1,1);
$progress=static fn()=>agent_goal_progress_v1710($members());
scope_check($progress()['progress_percent']===100&&$progress()['counts']['total']===32,'2.10 Exactly 32 verified links prove a complete 32-link goal');
$link->execute([33,33]);
$goal=agent_goal_row_v1710($goals,1,1);
scope_check($progress()['derived_status']==='partial'&&$progress()['progress_percent']<100
    &&agent_goal_definition_v13($goal,$members())===null&&agent_goal_review_actual_achievement_v1714($goals,1,1)===null,
    '2.10 Missing evidence on the 33rd linked run prevents completion');
$runGoal->execute([33,sha1('33')]);
$goals->exec("UPDATE agent_workflow_runs SET objective_verification_status='pending',objective_verified_at=NULL WHERE id=33");
$ranking=agent_goal_rank_v13($goals,1);
scope_check(count($ranking)===25&&$ranking[0]['goal']['id']===1&&$ranking[0]['counts']['total']===33
    &&$ranking[0]['goal']['progress_percent']<100&&$progress()['counts']['active']===1,
    '2.10 The oldest urgent goal survives ranking of all 25 and the 33rd blocker remains active');
$definition=agent_goal_definition_v13($goal,$members());
$revision=agent_goal_definition_revision_v13($definition);
$old=$definition;$old['criteria']='Old success rule';
$swapped=$definition;$swapped['links'][0][1]=202;
$weighted=$definition;$weighted['links'][0][2]=90;
$changedSource=$definition;$changedSource['links'][0][3]=sha1('different');
$changedDue=$definition;$changedDue['target']='2025-01-01';
$snapshot=$goals->prepare("INSERT INTO agent_goal_review_snapshots VALUES(?,1,1,?,'2026-01-01','2026-01-07','open',NULL,NULL,NULL)");
$event=$goals->prepare("INSERT INTO agent_goal_events VALUES(1,1,?,?)");
foreach([$old,$swapped,$weighted,$changedSource,$changedDue,null,$definition] as $i=>$version){
    $hash=hash('sha256','snapshot-'.$i);
    $snapshot->execute([$i+1,$hash]);
    if($version)$event->execute(['forecast_'.($i+1),json_encode(['snapshot'=>$hash,'definition'=>$version])]);
}
scope_check(agent_goal_review_match_v13($goals,1,1,null,'2026-01-08 10:00:00',false)===0
    &&agent_goal_review_match_v13($goals,1,1,$revision,null,false)===0
    &&$goals->query("SELECT outcome_status FROM agent_goal_review_snapshots ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)
        ===[...array_fill(0,5,'superseded'),'unverified','open'],
    '2.10 Original criteria, target, objective IDs, weights and source versions survive independently');
$goals->exec("UPDATE agent_workflow_runs SET objective_verification_status='achieved',objective_verified_at='2026-01-09 08:00:00' WHERE id=33");
$actual=agent_goal_review_actual_achievement_v1714($goals,1,1);
scope_check($actual==='2026-01-09 08:00:00'&&$progress()['progress_percent']===100
    &&agent_goal_review_match_v13($goals,1,1,$revision,$actual,false)===1
    &&agent_goal_review_match_v13($goals,1,1,$revision,$actual,false)===0
    &&(int)$goals->query("SELECT forecast_error_days FROM agent_goal_review_snapshots WHERE id=7")->fetchColumn()===2,
    '2.10 The matching forecast matures once against the latest verified achievement');
