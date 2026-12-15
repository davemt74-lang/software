<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($pdo,$accepted,$registered))exit;
require_once dirname(__DIR__,2).'/includes/agent-discovery-improvements-v1.php';

// Start with the same real three completed projects as the original private
// learning suite, and switch the owner from a legacy plan to a comparison.
$learn('reconsider',$learn('undo',$accepted,$target),$target);
$pdo->exec('CREATE TABLE agent_personal_settings_v1(owner_user_id INT,agent_id INT,specialist VARCHAR(64),setting_name VARCHAR(64),revision INT,body_json TEXT,PRIMARY KEY(owner_user_id,agent_id,specialist,setting_name))');
$board9=static function($input=[])use($pdo){
    $pdo->beginTransaction();
    try{
        $result=vp3_improve_board_v1($pdo,['id'=>1],0,8,str_repeat('e',64),$input);
        $pdo->commit();return $result;
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
};
$act9=static fn($board,$decision,$extra=[])=>$board9($extra+compact('decision')+['revision'=>$board['revision'],'confirmed'=>true]
    +array_intersect_key($board['items'][0],['id'=>1,'token'=>1]));
$decision9=static fn($board)=>$board['items'][0]['decision'];
$context9=static fn($board,$key='routine')=>$decision9($board)['contexts'][$key];
$reports9=static fn($board)=>$board['items'][0]['summary'];
$draft9=static fn($board,$context='routine')=>$act9($board,'draft',compact('context'))['draft'];
$assignment9=static function($draft)use($baseline,$c,$d){
    $data=$baseline();$data['lesson']=$draft['active']['receipt'];
    $data['steps'][0]['recipient']=$c;$data['steps'][1]['recipient']=$d;
    if(isset($draft['steps'][0]['message']))$data['steps'][0]['message'].=' '.$draft['steps'][0]['message'];
    return $data;
};
$counts=$scores=[];
$g='Personal success criteria';
$initial9=$board9();$first=$decision9($initial9);
$check($g,$first['goal']==='accuracy'&&!$first['manual'],'Suggest accuracy after repeated corrections');
$check($g,str_contains($first['why'],'3 projects'),'Explain the evidence behind the suggestion');
$questions=['status'=>'completed','interruptions'=>2];
$check($g,vp3_decision_goal_v1([$questions,$questions],null)['goal']==='interruptions','Recognize repeated questions and blockers');
$check($g,vp3_decision_goal_v1([['status'=>'overdue'],['status'=>'completed','late'=>1]],null)['goal']==='speed','Recognize both overdue and late work');
$check($g,vp3_decision_goal_v1([$questions],null)['goal']==='quality','Avoid inferring a preference from one exchange');
$personal9=$act9($initial9,'goal',['goal'=>'speed']);
$check($g,$decision9($board9())['goal']==='speed'&&$decision9($personal9)['manual'],'Persist an explicit owner priority across reads');
$reject($g,422,fn()=>$act9($personal9,'goal',['goal'=>'unlimited']),'Reject an unknown goal');
$reject($g,409,fn()=>$act9($initial9,'goal',['goal'=>'accuracy']),'Protect a newer preference from another tab');
$check($g,empty(vp3_lesson_read_v1($pdo,[2,0,8])['goals'])&&empty(vp3_lesson_read_v1($pdo,[1,7,8])['goals']),'Isolate owner and agent preferences');
$auto9=$act9($personal9,'goal',['goal'=>'auto']);
$check($g,$decision9($auto9)===$first,'Restore suggestions from current history');

$g='Complete outcome tracking';
$totals9=static fn()=>$decision9($board9())['totals'];
$check($g,$totals9()['completed']===3&&array_sum($totals9())===3,'Count completed projects once across correction rounds');
$open=$baseline();$open['steps'][0]['recipient']=$c;$op('project_start',$open);
$check($g,$totals9()['pending']===1&&array_sum($totals9())===4,'Count an open project without calling it a failure');
$exchange=$ref($open,1)['exchange_id'];
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET work_due=? WHERE exchange_id=?',[time()-1,$exchange]);
$check($g,$totals9()['overdue']===1&&!$totals9()['pending'],'Move a missed deadline out of the pending bucket');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET expires_epoch=? WHERE exchange_id=?',[time()-1,$exchange]);
$check($g,$totals9()['unsuccessful']===1&&!$totals9()['overdue'],'Recognize expired assignments separately');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET expires_epoch=?,work_due=? WHERE exchange_id=?',[time()+7000,time()+6000,$exchange]);
$phone($c,'decline',$fields($open,1));
$check($g,$totals9()['rejected']===1,'Use the real phone decline result');
$op('project_stop',$decision($open,1));
$check($g,$totals9()['abandoned']===1&&!$totals9()['rejected'],'A stopped project supersedes its previous outcome');
$check($g,array_sum($totals9())===4&&$learn()['count']===3,'Keep started and replayable cohorts distinct');
$check($g,!vp3_lesson_history_v1($pdo,[1,0,9],vp3_lesson_initial_v1(),time(),$outside)&&!$outside,'Exclude other conversations from every outcome');
vp3_lesson_history_v1($pdo,$ctx,vp3_lesson_initial_v1(),time()+VP3_PHONE_INFO_RETENTION_V1+1,$expired);
$check($g,!$expired,'Expire both successful and abandoned outcomes');
$check($g,str_contains($reports9($board9()),'3/4 starts')&&str_contains($reports9($board9()),'1 abandoned'),'Show the full denominator with the proposal');

$g='Controlled A/B testing';
$ready9=$board9();$before=$tasks();
$reject($g,403,fn()=>$act9($ready9,'compare',['option'=>0,'confirmed'=>false]),'Require explicit owner confirmation');
$reject($g,409,fn()=>$act9($ready9,'compare',['option'=>99]),'Reject a non-existent strategy');
$test9=$act9($ready9,'compare',['option'=>0]);$draft=$draft9($test9);
$check($g,$tasks()===$before&&!isset($draft['steps'][0]['recipient']),'Approval and preview send nothing and copy no recipient');
$check($g,$draft9($test9)===$draft,'Opening a draft twice does not consume a slot');
$reject($g,409,fn()=>$act9($test9,'goal',['goal'=>'speed']),'Lock the goal for the duration of a test');
$reject($g,409,fn()=>$act9($test9,'keep'),'Block adoption via the older unpaired endpoint');
$forged=$assignment9($draft);$forged['lesson']['arm']=$forged['lesson']['arm']==='A'?'B':'A';
$reject($g,409,fn()=>$op('project_start',$forged),'Reject a changed assignment arm');
$secondContext=$assignment9($draft);$secondContext['lesson']['context']='unfamiliar';
$reject($g,409,fn()=>$op('project_start',$secondContext),'Reject a changed context on an approved receipt');
$armDrafts=[];$order=[];
for($i=0;$i<12;$i++){
    $current=$board9();$draft=$draft9($current);$arm=$draft['active']['receipt']['arm'];
    $order[]=$arm;$armDrafts[$arm]=$draft;
    $assignment=$assignment9($draft);
    // Reproduce the false positive on a real, committed comparison enrollment.
    if($i===6)$assignment['project_id']='abc1927def'.str_repeat('5',22);
    if($i<2){
        $bad=$assignment;
        $bad['steps'][0]['message']=$arm==='B'?'No change':$ready9['items'][0]['options'][0]['instruction'];
        ppd_reject(409,fn()=>$op('project_start',$bad),'Keep A and B instructions distinct');
    }
    $op('project_start',$assignment);
    if(!$i){
        $check($g,$op('project_start',$assignment)['replayed']&&$tasks()===$before+1,'Replay an identical start without a second enrollment');
        ppd_reject(409,fn()=>$op('project_start',$assignment9($draft)),'Do not reuse the slot for a different project');
        $pending9=$board9();
    }
    $finish($assignment,$arm==='A');
    // Model historical trials on earlier days without bypassing the daily
    // delivery limits or changing the original three proof records.
    foreach($rows($assignment) as $step9)vp3_phone_sql_v1($pdo,
        'UPDATE vp3_phone_information_v1 SET created_epoch=created_epoch-? WHERE work_id=?',[86401+(11-$i)*3600,$step9['task_id']]);
    if($i===3)$small9=$board9();
    if($i===9)$five9=$board9();
}
$check($g,count(array_filter(array_chunk($order,2),static fn($pair)=>count(array_unique($pair))===2))===6,'Balance every randomized pair on twelve real project starts');

$g='Confidence scoring';
$rich9=$board9();$metric=$context9($rich9);
$check($g,$context9($pending9)['pending']===1&&!$context9($pending9)['canAdopt'],'Hold open comparisons below adoption');
$check($g,$context9($small9)['confidence']==='Low','Label two pairs as limited evidence');
$check($g,$context9($five9)['confidence']==='Moderate'&&!$context9($five9)['canAdopt'],'Withhold approval at five perfect pairs');
$check($g,$metric['pairs']===6&&$metric['wins']===6&&$metric['confidence']==='High'&&$metric['canAdopt'],'Require six settled consistent pairs for high confidence');
$check($g,$metric['interval']===[60,100]&&vp3_decision_interval_v1(0,0)===[0,100],'Widen the Wilson range when observations are absent');
$state9=vp3_lesson_read_v1($pdo,$ctx);$saved9=$state9['active'][$key7];
vp3_lesson_history_v1($pdo,$ctx,$state9,time(),$observed9);
$simulate=static fn($items)=>vp3_decision_comparison_v1($saved9,'routine',$items,24);
$lost9=$observed9;$tied9=$observed9;$bad9=$observed9;$noisy9=$observed9;$incomplete9=$observed9;
$n=0;
foreach($saved9['test']['runs']['routine'] as [$ref9,$arm]){
    $tied9[$ref9]['accuracy']=0;
    if($arm==='A')continue;
    if($n===0){
        unset($lost9[$ref9]);$bad9[$ref9]=['status'=>'abandoned'];$incomplete9[$ref9]=['status'=>'rejected'];
    }
    if($n++%2===0)$noisy9[$ref9]['accuracy']=2;
}
$check($g,$simulate($tied9)['ties']===6&&!$simulate($tied9)['canAdopt'],'Do not turn ties into improvements');
$check($g,$simulate($noisy9)['losses']===3&&!$simulate($noisy9)['canAdopt'],'Penalize inconsistent results');
$check($g,$simulate($lost9)['missing']===1&&!$simulate($lost9)['arm'],'Suspend trials after missing evidence');
$check($g,$simulate($bad9)['b']['started']===6&&$simulate($bad9)['b']['totals']['abandoned']===1&&!$simulate($bad9)['canAdopt'],'Retain abandoned starts in the candidate denominator');
$check($g,$simulate($incomplete9)['pending']===1&&!$simulate($incomplete9)['canAdopt'],'Reject survivor-only adoption with unresolved declines');

// Seven small wins in eight pairs have a strong lower bound, but the
// average must also improve. A single large loss blocks adoption.
$outlier=$saved9;$extra=$observed9;
foreach([0,16] as $i){
    foreach(['A','B'] as $arm){
        $key='outlier-'.$arm.'-'.$i;$outlier['test']['runs']['routine'][]=[$key,$arm];
        $extra[$key]=['accuracy'=>$arm==='A'?1:$i,'quality'=>1]+vp3_decision_completed_v1(reset($source));
    }
}
$outlierReport=vp3_decision_comparison_v1($outlier,'routine',$extra,24);
ppd_check($outlierReport['wins']===7&&$outlierReport['interval'][0]>50&&!$outlierReport['canAdopt'],'Protect the average from a costly regression');
$g='Context-aware strategy selection';
$check($g,$context9($rich9,'unfamiliar')['pairs']===0,'Keep unfamiliar work out of routine evidence');
$reject($g,409,fn()=>$act9($rich9,'adopt',['context'=>'unfamiliar']),'Deny adoption without evidence in the requested context');
$reject($g,409,fn()=>$act9($rich9,'draft'),'Require a context before assigning an arm');
$reject($g,409,fn()=>$act9($rich9,'draft',['context'=>'unknown']),'Deny unknown context values');
$adopted9=$act9($rich9,'adopt',['context'=>'routine']);
$check($g,$context9($adopted9)['kept']&&!$context9($adopted9,'unfamiliar')['kept'],'Apply explicit approval only to the selected context');
if(in_array('--strategies',$argv,true)){require __DIR__.'/agent-strategies-v1.php';return;}
$selected=$draft9($adopted9);
$check($g,$selected['active']['kind']==='collect'&&$selected['active']['receipt']['arm']==='B','Select the approved candidate for matching new work');
$undoDraft=$assignment9($selected);$undoDraft['steps'][0]['hold']=true;
$reject($g,409,fn()=>$op('project_start',$undoDraft),'Do not apply a strategy across changed approval gates');
foreach([1,2] as $attempt){
    $data=$assignment9($draft9($board9()));$op('project_start',$data);$finish($data);
    $after9=$board9();
    if($attempt===1)$check($g,$context9($after9)['kept']&&$context9($after9)['monitor']['started']===1,'Monitor approved use separately from test results');
}
$check($g,$context9($after9)['reverted']&&!$context9($after9)['arm']&&!$context9($after9)['kept'],'Restore the original after two consecutive setbacks');
$check($g,$draft9($after9,'unfamiliar')['active']['receipt']['context']==='unfamiliar','Allow an independent context to continue');

$g='Main Feed intelligence reports';
$summary9=$reports9($rich9);
ppd_check(learning_fixture_private_v1($summary9,$privateDevices)&&learning_fixture_private_v1($state9,$privateDevices),
    'Check comparison reports and stored proofs for embedded answers and device identifiers');
$check($g,!$rich9['reports']&&$rich9['feed'],'Leave Main Feed reporting off until the owner opts in');
$check($g,str_contains($summary9,'Completed A 6/6, B 6/6'),'Compare completion rates with both denominators');
$check($g,str_contains($summary9,'1 → 0 corrections'),'Quantify observed correction savings');
$check($g,str_contains($summary9,'interruptions')&&str_contains($summary9,'min.')&&str_contains($summary9,'Clean finishes'),'Disclose time, interruption and quality tradeoffs');
$check($g,str_contains($summary9,'High confidence')&&str_contains($summary9,'6 of 6 settled pairs'),'Explain confidence with observed counts');
$check($g,str_contains($summary9,'approve B or continue testing'),'Give an actionable next step');
$check($g,str_contains($reports9($after9),'Original restored')&&str_contains($reports9($after9),'0/2 clean'),'Report automatic rollback and its supporting results');
$check($g,!preg_match('/Inspection|Private|Mike|Dara|\b(?:1927|47287)\b|'.preg_quote($id,'/').'/',json_encode([$summary9,$state9])),'Keep private messages, recipients and labels out of reports and settings');
$check($g,!preg_match('/"_native"|"approval"|"nonce"|"proof"|"project_id"/',json_encode($rich9)),'Strip transition data from public board rows');
$quiet9=$act9($after9,'stop');
$check($g,!$quiet9['items']&&!$learn()['groups'][0]['active'],'Undo the comparison and retire the recommendation');
ppd_reject(409,fn()=>$op('project_start',$assignment9($selected)),'Old adopted drafts expire when revoked');
ppd_check(count($counts)===6&&array_unique(array_values($counts))===[10],'Exactly ten criteria per feature');
if(in_array('--samples',$argv,true))echo 'DECISION_SAMPLES='.json_encode(compact('initial9','personal9','ready9','test9','armDrafts','rich9','adopted9','after9','quiet9'),JSON_THROW_ON_ERROR)."\n";
echo 'DECISION_CRITERIA='.json_encode($scores,JSON_THROW_ON_ERROR)."\n";
echo 'PASS Adaptive decisions '.array_sum($counts).' criteria on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
