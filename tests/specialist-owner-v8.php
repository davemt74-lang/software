<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-owner-experience-v6.php';
vp3_owner_install_v6($pdo);
$now=time();
$scope=vp3_role_scope_v3($one,$binding);
$access=vp3_specialist_cycle_access_v1($pdo,$one);
$record=static function(string $id,string $label,array $sources,string $primary)use($pdo,$scope,$one,$access,$now):string{
    $authority=vp3_role_epoch_v3($one,$id,$access[$id]);
    return vp3_owner_record_v6($pdo,$scope,$id,'work',hash('sha256',$label),$label,$authority,'private_review',
        'high',$now,$now+3600,sources:$sources,primary:$primary);
};
$fact=hash('sha256','verified Friday passage');
$main=$record('research','passage',['doc:A'=>$fact],'doc:A');
$linked=$record('planning','linked window',['calendar:7'=>hash('sha256','slot'),'doc:A'=>$fact],'calendar:7');
$other=$record('planning','independent window',['doc:B'=>$fact],'doc:B');
$revised=$record('planning','Saturday',['doc:A'=>hash('sha256','Saturday')],'doc:A');
// Model work prepared while both destinations were offline, using a second role and the same concrete fact.
$pendingSources=['doc:A'=>$fact,'doc:C'=>hash('sha256','independent topic')];
$pendingReport=vp3_role_hash_v3(['work',889,$pendingSources]);
$pending=vp3_owner_record_v6($pdo,$scope,'planning','work',$pendingReport,'pending',
    vp3_role_epoch_v3($one,'planning',$access['planning']),'private_review','normal',$now,$now+3600,889,
    sources:$pendingSources,primary:'doc:C');
vp3_owner_message_v6($pdo,$scope,$pending,902);
$prepared=['user'=>$one,'goal'=>['binding'=>$binding,'sources'=>$pendingSources,'tool'=>'coordination.review'],
    'context'=>['initiative_run_id'=>889,'owner_decision_id'=>$pending,'owner_report_id'=>$pendingReport]];
$canAlert=static fn()=>vp3_owner_alert_current_v8($pdo,$prepared,'planning',902,$now);
scope_check($canAlert()&&!vp3_owner_alert_current_v8($pdo,$prepared,'planning',901,$now),
    'Before a correction an alert can use only the original message');
$write=static fn($key,$action,$version)=>vp3_initiative_in_scope_v1($one,17,
    static fn()=>vp3_owner_change_v6($pdo,$one,['agent_id'=>17,'conversation_id'=>170,'revision'=>$binding['revision'],
        'decision_id'=>$key,'version'=>$version,'action'=>$action]));
$read=static fn()=>array_column(vp3_owner_snapshot_v6($pdo,$one,$binding)['items'],null,'id');
$before=$read();
scope_check($before[$main]['stage']==='proposed'&&$before[$main]['outcome']==='unknown'&&$before[$main]['correctable']
    &&$before===$read(),'Reading the review cannot infer usefulness or mark an item seen');
$version=$write($main,'seen',1);
scope_check($read()[$main]['stage']==='seen','Seen requires an owner action');
$version=$write($main,'accept',$version);
scope_check($read()[$main]['stage']==='accepted'&&$read()[$main]['outcome']==='unknown','Acceptance is separate from execution and usefulness');
$version=$write($main,'performed',$version);
scope_check($read()[$main]['stage']==='performed'&&$read()[$main]['outcome']==='unknown','Completion does not teach satisfaction');
$version=$write($main,'useful',$version);
scope_check($read()[$main]['outcome']==='useful','A positive outcome is explicit');
$version=$write($main,'restore',$version);
$version=$write($main,'correct',$version);
scope_check(!$canAlert(),'A dependent pending browser or phone alert is fenced even for non-optional work');
$held=$read();
scope_check($held[$main]['route']==='corrected'&&$held[$linked]['route']==='corrected'
    &&$held[$other]['route']!=='corrected'&&$held[$revised]['route']!=='corrected','Only the exact source and version propagate across roles');
scope_check(vp3_owner_gate_v6($pdo,$scope,$linked,$now,$one)==='corrected'
    &&vp3_owner_gate_v6($pdo,$scope,$other,$now,$one)==='','Dependent delivery pauses without stopping a sibling');
$reopened=new PDO('sqlite:'.$scopeFile);
$readAgain=static fn()=>vp3_owner_corrections_v8($reopened,$scope,$one,[$linked,$other,$revised],time(),$access);
scope_check($readAgain()===[$linked=>true]&&!vp3_owner_corrections_v8($reopened,[2,19,190,$scope[3]],$two,[$linked],$now,$access),
    'The hold survives reopening and another owner never inherits it');
$revoked=$access;$revoked['research']['allowed']=false;
scope_check(!vp3_owner_corrections_v8($pdo,$scope,$one,[$linked],$now,$revoked),'Revoked evidence can no longer control dependent work');
try{$write($main,'restore',$version-1);$stale=false;}catch(RuntimeException $e){$stale=$e->getCode()===409;}
scope_check($stale&&$readAgain()===[$linked=>true],'A stale second tab cannot undo a newer correction');
$version=$write($main,'restore',$version);
scope_check(!$readAgain()&&$read()[$main]['stage']==='proposed'&&vp3_owner_gate_v6($pdo,$scope,$linked,$now,$one)==='',
    'A counterexample reverses the hold without creating another assignment');
scope_check($canAlert(),'Undo restores eligibility for an otherwise current dependent result');
$version=$write($main,'snooze',$version);
scope_check(vp3_owner_gate_v6($pdo,$scope,$main,$now,$one)==='deferred'&&vp3_owner_gate_v6($pdo,$scope,$linked,$now,$one)==='',
    'Later applies to the selected decision only');
$write($main,'forget',$version);
scope_check(!(int)$pdo->query("SELECT COUNT(*) FROM vp3_owner_feedback_v6 WHERE decision_id='$main'")->fetchColumn()
    &&!scope_messages(),'Forget clears the feedback history and no control creates a Chat post');
echo "SPECIALIST_OWNER_V8=PASS\n";
