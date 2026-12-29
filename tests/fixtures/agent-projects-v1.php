<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($principal,$scope10))exit;
require_once dirname(__DIR__,2).'/includes/agent-project-board-v1.php';
$counts=$scores=[];
$request11=static function($input=[],int $aid=0,int $cid=8)use($pdo,$owner,$scope10){
    $pdo->beginTransaction();
    try{
        $view=vp3_plan_board_v1($pdo,$owner,$aid,$cid,$scope10,$input);
        $pdo->commit();return $view;
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
};
$act11=static fn($decision,$v,$data=[],$idx=0)=>$request11($data+compact('decision')+['revision'=>$v['revision']]
    +(in_array($decision,['preview','draft','propose'],true)?[]:['confirmed'=>true])
    +(in_array($decision,['preview','approve','forget'],true)?[]:array_intersect_key($v['projects'][$idx],['id'=>1,'token'=>1])));
if(in_array('--plan-browser',$argv,true)){
    echo "READY\n";
    while(($line=fgets(STDIN))!==false){
        try{
            $input=json_decode($line,true,16,JSON_THROW_ON_ERROR);
            echo json_encode(['ok'=>true,'result'=>$request11($input)],JSON_THROW_ON_ERROR)."\n";
        }catch(Throwable $e){echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'status'=>$e->getCode()])."\n";}
    }
    return;
}
$spec=['goal'=>'Launch my private store 9773','due'=>time()+604800,'budget'=>500,'mode'=>'sequence','extra'=>['Check private item 5271']];
$plan='Intelligent project planning';
$assign='Adaptive specialist assignment';
$risk='Predictive problem detection';
$replan='Dynamic replanning';
$learn='Project-level recursive learning';
$feed='Main Feed project intelligence';
$chats=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();
$before=$chats();
$items=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM agent_task_list_items_v1')->fetchColumn();
$n=$items();
$initial=$request11();
$preview=$act11('preview',$initial,compact('spec'))['preview'];
$approve=['spec'=>$spec,'token'=>$preview['token']];
$steps11=$preview['steps'];
$check($plan,$preview['spec']['kind']==='launch'&&count($steps11)===8&&$steps11[6]['label']===$spec['extra'][0],'Turn a launch goal and a custom milestone into a concrete plan');
$check($plan,$items()===$n&&$request11()===$initial,'Preview without creating tasks or saving a goal');
$check($plan,$steps11[4]['needs']===[1,2,3]&&$steps11[7]['needs']===range(1,6),'Join independent prerequisites before final verification');
$check($plan,$steps11[7]['due']===$spec['due']&&$steps11[0]['due']===($spec['due']-3600*array_sum(array_column(array_slice($steps11,1),'hours'))),'Schedule backwards from the final deadline');
$parallel11=$act11('preview',$initial,['spec'=>['mode'=>'parallel']+$spec])['preview'];
$check($plan,$parallel11['finish']<$preview['finish']&&$parallel11['steps'][2]['wait']===[0],'Allow independent work in parallel while keeping dependencies');
$reject($plan,422,fn()=>$act11('preview',$initial,['spec'=>['due'=>time()-1]+$spec]),'Reject a past deadline');
$reject($plan,403,fn()=>$request11(['decision'=>'approve','revision'=>0]+$approve),'Require explicit owner confirmation');
$reject($plan,409,fn()=>$act11('approve',$initial,['spec'=>['budget'=>900]+$spec]+$approve),'Reject a changed budget after preview');
$start=$act11('approve',$initial,$approve);
$p=$start['projects'][0];$task0=$p['steps'][0]['task'];
$check($plan,$p['next']===[0]&&count(array_unique(array_column($p['steps'],'task')))===8&&$items()===$n+8,'Create a native list with distinct tasks under one approval');
$reject($plan,409,fn()=>$act11('approve',$initial,$approve),'Reject replayed approval without duplicate tasks');

$roles11=vp3_plan_roles_v1($pdo,$owner,0,8,$scope10);
$node=vp3_plan_graph_v1('launch',[])[0];
$rank=static fn($roles,$load=[],$history=[])=>vp3_plan_rank_v1($node,$roles,$load,$history,0);
$check($assign,$p['steps'][0]['role']==='research'&&!in_array('commerce',array_column($steps11[1]['options'],'kind'),true),'Use eligible specialists and omit unavailable ones');
$check($assign,$rank(['research'=>['busy'=>true]]+$roles11)['role']==='brainstorm','Skip a specialist running a conflicting test');
$check($assign,$rank($roles11,['research'=>3])['role']==='brainstorm','Balance other unfinished work across specialists');
$contribution=['roles'=>['planning'],'used'=>[true],'clean'=>[true]];
$wins=array_fill(0,5,$contribution);
$ranked=$rank($roles11,[],$wins);
$check($assign,$ranked['role']==='planning'&&str_contains($ranked['why'],'5/5'),'Explain a performance-based assignment with its sample size');
$check($assign,$rank($roles11,[],array_fill(0,5,['used'=>[false]]+$contribution))['role']==='research','Do not credit a specialist without owner-confirmed use');
$override=array_fill(0,8,'');$override[0]='planning';
$custom=$act11('preview',$start,['spec'=>['roles'=>$override]+$spec])['preview'];
$check($assign,$custom['steps'][0]['role']==='planning'&&$custom['token']!==$preview['token'],'Recompute the preview after an eligible owner override');
$override[0]='operator';
$reject($assign,409,fn()=>$act11('preview',$start,['spec'=>['roles'=>$override]+$spec]),'Reject an ineligible role override');
$reject($assign,409,fn()=>$act11('draft',$start,['step'=>1]),'Keep dependent assignments locked');
$messageCount=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
$old=$messageCount();$draft=$act11('draft',$start,['step'=>0])['draft'];
$check($assign,str_starts_with($draft,'Research: Routine project.')&&str_contains($draft,$spec['goal'])&&$messageCount()===$old,'Prepare a specialist draft without sending a message');
$independent=array_fill(0,2,['role'=>'research','needs'=>[],'done'=>0,'hours'=>1]);
$parallel=vp3_plan_schedule_v1($independent,'parallel',10,10000);
$check($assign,$parallel['finish']===3610&&$parallel['deps'][1]===[],'Shared specialist load does not introduce a dependency');
$serial=vp3_plan_schedule_v1($independent,'sequence',10,10000);
$check($assign,$serial['finish']===7210&&$serial['deps'][1]===[0],'Explicit sequence still serializes independent steps');

$short=$act11('preview',$start,['spec'=>['due'=>time()+3600]+$spec])['preview'];
$check($risk,$short['risk']&&!$preview['risk'],'Predict a missed deadline while there is still time to act');
$end=$pdo->prepare('UPDATE agent_memory_items SET subject=? WHERE id=?');
$title11=$pdo->query('SELECT subject FROM agent_memory_items WHERE id='.$task0)->fetchColumn();
$end->execute(['Changed title',$task0]);
$missing=$request11();
$check($risk,$missing['projects'][0]['status']==='suspended'&&$missing['projects'][0]['steps'][0]['state']==='missing','Suspend a plan after its linked task changes');
$reject($risk,409,fn()=>$act11('accept',$start,['step'=>0,'cost'=>0,'revised'=>false]),'Reject a stale task receipt');
$end->execute([$title11,$task0]);
$pauseRole=static function(bool $value)use($pdo,$roles11){
    $pdo->beginTransaction();
    $r=vp3_personal_setting_read_v1($pdo,1,0,'research','response_learning',true);
    $b=vp3_response_initial_v1($roles11['research']['stamp']);$b['paused']=$value;
    vp3_personal_setting_store_v1($pdo,1,0,'research','response_learning',$r['revision'],$b);
    $pdo->commit();
};
$pauseRole(true);
$stale=$request11();
$check($risk,$stale['projects'][0]['status']==='reassign'&&$stale['projects'][0]['steps'][0]['state']==='access','Detect specialist access changes before the next handoff');
$reject($risk,409,fn()=>$act11('draft',$stale,['step'=>0]),'Block work for the paused specialist');
$pauseRole(false);
$blocked=$act11('block',$request11(),['step'=>0,'reason'=>'information']);
$check($risk,$blocked['projects'][0]['status']==='blocked'&&str_contains($blocked['projects'][0]['risks'][0],'Missing details'),'Explain missing inputs and withhold the next step');
$unblocked=$act11('resolve',$blocked,['step'=>0]);
$reject($risk,422,fn()=>$act11('accept',$unblocked,['step'=>0,'cost'=>-1,'revised'=>false]),'Reject invalid recorded spending');
$first=$act11('accept',$unblocked,['step'=>0,'cost'=>900,'revised'=>false,'used'=>true]);
$check($risk,$first['projects'][0]['spent']===900&&str_contains($first['projects'][0]['risks'][0],'exceeds'),'Warn when owner-recorded costs exceed the cap');
$task1=$first['projects'][0]['steps'][1]['task'];
ppd_check((bool)agent_task_v123_update($owner,$task1,'cancelled'),'Cancel the native task outside the planner');
$cancelled=$request11();
$check($risk,$cancelled['projects'][0]['steps'][1]['state']==='cancelled','Notice a cancellation made in Tasks & Lists');
$replacement=$act11('replace',$cancelled,['step'=>1]);
$check($risk,$replacement['projects'][0]['steps'][1]['task']!==$task1&&$replacement['projects'][0]['steps'][1]['state']==='ready','Create a distinct replacement only on request');

$delayed=$act11('block',$replacement,['step'=>1,'reason'=>'delay']);
$due=$spec['due']+86400;
$proposal=$act11('propose',$delayed,compact('due'))['proposal'];
$apply=['due'=>$due,'proposal'=>$proposal['token']];
$check($replan,$proposal['mode']==='parallel'&&$proposal['plan'][1]['name']!==$p['steps'][1]['name'],'Offer a new assignment and parallel recovery after a delay');
$check($replan,$request11()['revision']===$delayed['revision']&&$request11()['projects'][0]['due']===$spec['due'],'Leave the original plan in place during review');
$reject($replan,409,fn()=>$act11('apply',$delayed,['due'=>$due+100]+$apply),'Reject changes that differ from the reviewed proposal');
$changed=$act11('apply',$delayed,$apply);
$after11=$changed['projects'][0];
$check($replan,$after11['due']===$due&&$after11['steps'][1]['name']===$proposal['plan'][1]['name'],'Apply the approved date and replacement together');
$check($replan,$after11['steps'][0]===$first['projects'][0]['steps'][0]&&$after11['accepted']===1,'Preserve accepted work and cost through replanning');
$check($replan,$after11['steps'][1]['state']==='blocked'&&$after11['steps'][7]['state']==='waiting','Preserve unresolved blockers and final prerequisites');
$back11=$act11('undo',$changed);$restored=$back11['projects'][0];
$check($replan,$restored['mode']==='sequence'&&$restored['due']===$spec['due']&&$restored['steps']===$delayed['projects'][0]['steps'],'Restore the prior workflow, roles and deadlines');
$reject($replan,409,fn()=>$act11('undo',$back11),'Prevent replaying an undo');
$paused=$act11('pause',$back11);
$reject($replan,409,fn()=>$act11('resolve',$paused,['step'=>1]),'Freeze progress while paused');
$reports11=static fn()=>vp3_plan_summaries_v1($pdo,$owner,0,8,$scope10);
$check($feed,!$reports11(),'Keep paused projects out of reports');
$live11=$act11('resume',$paused);
$resolved=$act11('resolve',$live11,['step'=>1]);
$check($replan,$resolved['projects'][0]['next']===[1],'Resume at the first unfinished prerequisite');

$pref11=vp3_improve_state_v1($pdo,1,0,$scope10);
$check($feed,!$pref11['body']['reports']&&!vp3_improve_pending_v1($pdo,$owner,$policy),'Default to private review without Main Feed posts');
$line11=$reports11()[0]['summary'];
$check($feed,str_contains($line11,'Product launch')&&str_contains($line11,'1/8 steps accepted'),'Report progress using verified accepted steps');
$check($feed,str_contains($line11,'budget')&&str_contains($line11,'step 2 with Tasks & Lists'),'Name the material risk and next handoff');
$check($feed,!preg_match('/9773|5271|900|500|private store|private item/i',$line11),'Omit raw goals, custom text and amounts');
$reject($feed,403,fn()=>$request11([],7),'Deny another agent access to the board');
$reject($feed,403,fn()=>$request11([],0,9),'Deny a different conversation');
$toggle11=static function(bool $flag)use($pdo,$owner,$scope10){
    $r=vp3_improve_state_v1($pdo,1,0,$scope10);$pdo->beginTransaction();
    $b=vp3_improve_board_v1($pdo,$owner,0,8,$scope10,['decision'=>'reports','enabled'=>$flag,'confirmed'=>true,'revision'=>$r['revision']]);
    $pdo->commit();return $b['reports'];
};
$check($feed,$toggle11(true)&&!vp3_improve_state_v1($pdo,1,0,str_repeat('b',64))['body']['reports'],'Bind report opt-in to this owner and private feed');
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
    ppd_check(vp3_improve_pending_v1($pdo,$owner,$policy),'Post through the real Main Feed worker');
    $messages=$pdo->query("SELECT message,context_json,conversation_id FROM chat_messages WHERE context_json LIKE '%improvement_review_v1%'")->fetchAll(PDO::FETCH_ASSOC);
    ppd_check(count($messages)===1&&(int)$messages[0]['conversation_id']===8&&str_contains($messages[0]['message'],$line11)
        &&str_contains($messages[0]['message'],'Project planner')&&json_decode($messages[0]['context_json'],true)['skip_brain_archive'],'Route to the private planner without feeding the report back into learning');
    ppd_check(!vp3_improve_pending_v1($pdo,$owner,$policy),'Suppress duplicate posts for the day');
}
$check($feed,!$toggle11(false)&&!vp3_improve_pending_v1($pdo,$owner,$policy)&&$chats()===$before,'Stop reports on opt-out without creating any chats');

$final11=$resolved;
for($i=1;$i<8;$i++){
    $final11=$act11('accept',$final11,['step'=>$i,'cost'=>10,'revised'=>$i===3,'used'=>$i===2]);
}
$result=$final11['history'][0];
$check($feed,str_contains($reports11()[0]['summary'],'Completed on time')&&str_contains($reports11()[0]['summary'],'interventions'),'Summarize a completed project and owner interventions');
$check($learn,!$final11['projects']&&$result['closed']&&$result['seconds']>=0&&$result['cost']===970&&$result['over'],'Record elapsed time and total cost only after all results are accepted');
$check($learn,$result['firstPass']===5&&$result['changes']===6,'Separate on-time first passes from changes and manual interventions');
$read11=static fn()=>vp3_plan_read_v1($pdo,1,0,$scope10)['body'];
$history11=$read11()['history'][0];$group=$history11['group'];
$check($learn,!str_contains(json_encode($history11),'9773')&&!str_contains(json_encode($history11),'5271')&&count(array_filter($history11['used']))===2,'Keep bounded evidence and confirmed contributions without private project text');
$second=$act11('preview',$final11,compact('spec'))['preview'];
$check($learn,$second['costRisk']&&$second['comparison']['sequence']['meanCost']===970,'Use comparable recorded costs to flag budget risk at preview');
$again=$act11('approve',$final11,['spec'=>$spec,'token'=>$second['token']]);
$stop=$act11('abandon',$again);
$third=$act11('preview',$stop,compact('spec'))['preview'];
$stats=$third['comparison']['sequence'];
$check($learn,$stats['starts']===2&&$stats['abandoned']===1&&$stats['finished']===1&&$stats['wins']===0,'Count abandoned starts and avoid treating incomplete costs as savings');
$check($learn,$third['steps'][0]['hours']===5&&$stats['veto']&&$third['suggested']==='parallel','Add time for repeated setbacks and stop reusing a struggling workflow');
$other=$act11('preview',$stop,['spec'=>['context'=>'unfamiliar']+$spec])['preview'];
$check($learn,$other['comparison']['sequence']['starts']===0&&!$other['costRisk']&&$other['steps'][0]['hours']===3,'Separate unfamiliar work from routine history');
$good=['clean'=>array_fill(0,8,true),'cost'=>500,'seconds'=>90,'changes'=>0,'over'=>false]+$history11;
$poor=['mode'=>'parallel','clean'=>array_fill(0,8,false),'cost'=>600,'seconds'=>100,'changes'=>1]+$good;
$cohort=static fn($x,$y)=>vp3_plan_history_v1([$x,$x,$x,$y,$x,$y,$y],$group);
$check($learn,$cohort($good,$poor)['suggested']==='sequence'&&vp3_plan_history_v1([$poor,$poor,$good,$good],$group)['suggested']==='sequence'
    &&vp3_plan_history_v1([$poor,$poor,$history11,$history11],$group)['requireChoice'],'Compare like projects and demand a manual choice after both workflows regress');
ppd_check(vp3_plan_history_v1([$good,$good,$good,$poor,['clean'=>$good['clean']]+$poor,$poor],$group)['suggested']==='sequence'
    &&vp3_plan_history_v1([['cost'=>700]+$good,['cost'=>700]+$good,['cost'=>700]+$good,$poor,['clean'=>$good['clean']]+$poor,$poor],$group)['suggested']==='parallel',
    'Avoid adopting a better finish rate at a higher recorded cost');
ppd_check((bool)agent_task_v123_update($owner,$task0,'open'),'Reopen the original completed task');
$reopened=$request11();$uncertain=$act11('preview',$reopened,['spec'=>['mode'=>'auto']+$spec])['preview'];
$check($learn,$reopened['missing']===1&&!$uncertain['ready']&&$uncertain['requireChoice'],'Withhold automatic selection after losing completion evidence');
$number=$items();$empty11=$act11('forget',$reopened);
$check($learn,!$empty11['history']&&!$empty11['missing']&&!$read11()['history']&&$items()===$number,'Forget project evidence without deleting native tasks');
// Parallel preparation and explicit serial execution are distinct assertions.
$expected11=array_fill_keys([$plan,$assign,$risk,$replan,$feed,$learn],10);
$expected11[$assign]=11;
ppd_check($counts==$expected11,'All 61 project checks across six features');
// Reopen and re-complete a real task. A changed prerequisite must not
// revive its dependent approvals. Explicit reconfirmation preserves cost.
$refresh11=$act11('preview',$empty11,compact('spec'))['preview'];
$running11=$act11('approve',$empty11,['spec'=>$spec,'token'=>$refresh11['token']]);
foreach([0,1] as $i)$running11=$act11('accept',$running11,['step'=>$i,'cost'=>15,'used'=>true,'revised'=>false]);
$reopenId11=$running11['projects'][0]['steps'][0]['task'];
ppd_check((bool)agent_task_v123_update($owner,$reopenId11,'open')&&$request11()['projects'][0]['next']===[],'Reopening a prerequisite stops serial work');
ppd_check((bool)agent_task_v123_update($owner,$reopenId11,'completed'),'Native task can be completed again');
$needs11=$request11();
ppd_check($needs11['projects'][0]['steps'][0]['can_reconfirm']&&$needs11['projects'][0]['next']===[],'Do not revive either old approval');
$renew11=$act11('reconfirm',$needs11,['step'=>0,'used'=>true]);
ppd_check($renew11['projects'][0]['steps'][1]['can_reconfirm']&&!$renew11['projects'][0]['next'],'Confirming the parent keeps old children on hold');
$renew11=$act11('reconfirm',$renew11,['step'=>1,'used'=>false]);
ppd_check($renew11['projects'][0]['next']===[2]&&$renew11['projects'][0]['spent']===30,'Resume once without double counting the accepted cost');
if(in_array('--samples',$argv,true))echo 'PLAN_SAMPLE='.json_encode(compact('result','stats','line11'),JSON_THROW_ON_ERROR)."\n";
echo 'PLAN_CRITERIA='.json_encode($scores,JSON_THROW_ON_ERROR)."\n";
echo 'PASS Autonomous project planning '.array_sum($counts).' criteria on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
