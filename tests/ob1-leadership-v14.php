<?php
declare(strict_types=1);

// Reuse the isolated catalog, SQL receipt, policy, decision and peer fixtures.
// No hosted provider, external source, recording or downstream action.
require __DIR__.'/agent-peer-integrity-v13.php';
require_once dirname(__DIR__).'/includes/agent-ob1-leadership-v14.php';
$clocks=[$now+540,$now+900];
$controls=[];
$progress=[];
foreach($examples as $role=>[$goodInput,$negative]){
    $ref=$refs[$role];
    $facts=[$ref=>['deadline_epoch'=>$clocks[0]]+$sources[$ref]];
    $test=$packet;
    $test['evidence']=array_values($facts);
    $test['budget']=['max_jobs'=>1];
    $test['assignment_menu']=[['primary'=>[$ref],'tools'=>['work.prepare_private'=>[false]]]];
    $priorResult=null;$priorAdvice=null;
    foreach(['authorized','withheld','replay'] as $control){
        $sample=$test;
        $allowed=$control!=='withheld';
        if(!$allowed)$sample['specialists'][$role]['review_access']['review']='unavailable';
        $suggestion=vp3_ob1_next_steps_v10($sample,$facts,$now,$restrictions,false,$progress);
        $picked=$suggestion['consider_by_source_role'][$role]??null;
        $sample['review_contract']['next_steps']=$suggestion;
        $initial=$sample;
        $request=vp3_review_prompt_v8($sample);
        $sent=vp3_leadership_transmission_v14($initial,$sample);
        $decision=decide8($sample,[$role=>$proposals[$role]],$now);
        $job=['primary'=>$ref,'refs'=>[$ref],'tool'=>'work.prepare_private','focus'=>'Review the schedule','report'=>false];
        $workKey=vp3_strategy_work_key_v13($binding,$job,[$ref=>$facts[$ref]['revision']]);
        $receipt=vp3_leadership_receipt_v14($scope,$allowed?$facts:[],['transport'=>$sent],
            $picked?[$job]:[],[],$decision,[],[],$now,$clocks[1]);
        $restored=vp3_leadership_safe_v14(json_decode(json_encode($receipt,JSON_THROW_ON_ERROR),true));
        $summary=vp3_leadership_summary_v14($restored);
        $primary=$restored['cases'][0]??null;
        $ok=$restored===$receipt&&$summary['assigned']===0&&
            ($allowed?($picked===$ref&&$primary['fact']&&$primary['sent']&&$primary['proposedAction']
                &&$summary['risks']===1&&$primary['decision']==='defer'):($picked===null&&!$decision&&!$restored['cases']));
        if($control==='replay'){
            $repeat=['focus'=>'Check schedule']+$job;
            $ok=$ok&&$priorResult===$restored&&$workKey===vp3_strategy_work_key_v13($binding,$repeat,
                [$ref=>$facts[$ref]['revision'],'incidental'=>str_repeat('b',64)]);
        }
        if($control==='authorized')$priorResult=$restored;
        scope_check($ok,"P2 $mode $role $control authorized shortlist, timing and objective");
        $controls[2][$role][$control]=$ok;
        $proof=vp3_review_receipts_v8(array_intersect_key($inputs,[$role=>true]),$decision,[],$epochs,$rules['revision']);
        $verified=vp3_review_safe_v8(json_decode(json_encode($proof,JSON_THROW_ON_ERROR),true));
        $row=$verified[$role]??[];
        $ok=$allowed?(isset($row['inspection'])&&$row['inspection']['gap']==='none'&&$row['source_bound']
            &&$row['inspection']['fact']===$packet['review_contract']['criteria'][$role]['fact']
            &&$row['comparison']['outcome']==='solo'&&!$row['peer_input']):!isset($row['inspection']);
        if($control==='withheld'){
            $bad=$test;
            $bad['evidence'][0]=$negative+$facts[$ref];
            $adverse=decide8($bad,[$role=>$proposals[$role]],$now);
            $ok=$ok&&in_array($adverse[$role]['next']??'',['verify','hold'],true);
        }
        if($control==='authorized')$priorAdvice=$verified;
        if($control==='replay')$ok=$ok&&$verified===$priorAdvice;
        scope_check($ok,"P3 $mode $role $control independent evidence, adverse facts and stable receipt");
        $controls[3][$role][$control]=$ok;
    }
}
foreach($controls as $phase=>$outcomes){
    scope_check(count($outcomes)===29&&array_sum(array_map('count',$outcomes))===87,"Phase $phase complete");
    echo 'LEADERSHIP_CONTROLS='.json_encode(['phase'=>$phase,'mode'=>$mode,'results'=>$outcomes],JSON_THROW_ON_ERROR)."\n";
}
// Exercise two imminent Planning obligations, one omission, one unrelated
// hold and both new and previous versions through the actual serializer.
$ref=$refs['planning'];$ref2=$ref.':2';$paidRef='invoice:test';
$testing=[$ref=>['deadline_epoch'=>$now+540]+$sources[$ref],
    $ref2=>['ref'=>$ref2,'revision'=>hash('sha256',$ref2),'deadline_epoch'=>$now+560]+$sources[$ref],
    $paidRef=>['ref'=>$paidRef,'specialist'=>'connected-sites','status'=>'open','site_kind'=>'vinyl_blocked','revision'=>hash('sha256',$paidRef)]];
$trial=$packet;$trial['evidence']=array_values($testing);
$trial['specialists']['planning']['current_sources']=[$ref,$ref2];
$trial['assignment_menu']=[['primary'=>[$ref,$ref2],'tools'=>['work.prepare_private'=>[false]]]];
$trial['budget']=['max_jobs'=>2];
$steps=vp3_ob1_next_steps_v10($trial,$testing,$now,$veto,false,[]);
scope_check(($steps['consider_by_source_role']['planning']??null)===$ref&&($steps['additional_obligations']??[])===[$ref2],
    'Two imminent independent occurrences can share one specialist');
$trial['review_contract']['next_steps']=$steps+['simulate_large_guidance'=>str_repeat('x',201000)];
$pre=$trial;
vp3_review_prompt_v8($trial);
$packetReceipt=vp3_leadership_transmission_v14($pre,$trial);
$job=['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],'focus'=>'Review schedule','report'=>false];
$assigned=[vp3_leadership_objective_v14($job)=>'queued'];
$data=vp3_leadership_receipt_v14($scope,$testing,['transport'=>$packetReceipt],[$job],[],[],
    [['source'=>$paidRef,'next'=>'hold']],$assigned,$now,$now+900);
$summary=vp3_leadership_summary_v14($data);
scope_check($summary['cases']===3&&$summary['held']===1&&$summary['deferred']===1&&$summary['assigned']===1
    &&$summary['omitted']===2&&$summary['risks']===2,'One accepted, one unsent, one held, no lost deadline');
scope_check(vp3_leadership_risk_v14($now+540,$now,0)==='unknown'
    &&vp3_leadership_risk_v14($now+540,$now,$now+539)==='before_deadline'
    &&vp3_leadership_risk_v14($now+540,$now,$now+540)==='at_risk'
    &&vp3_leadership_risk_v14($now+540,$now+540,0)==='elapsed'
    &&vp3_leadership_deadline_v14(['review_window'=>['start_at_utc'=>'2030-02-25']]+$sources[$ref])===0,
    'Unknown schedule, before, exact deadline, elapsed and date only remain distinct');
$legacy=vp3_strategy_receipt_v13(1,['binding'=>$binding],[],[],1,false,false,$now,0);
$mixed=['ob1_strategy_v13'=>$legacy,'ob1_leadership_v14'=>$data];
$json=json_encode($mixed,JSON_THROW_ON_ERROR);
scope_check(agent_workflow_public_json_v1400($json,true)===$mixed&&!agent_workflow_public_json_v1400($json)
    &&!str_contains(json_encode($data),$paidRef)&&!str_contains(json_encode($data),$ref)
    &&vp3_leadership_safe_v14(['format'=>15]+$data)===null
    &&vp3_leadership_summary_v14(['format'=>15]+$data)===['unverified'=>true],
    'Mixed-version decisions survive exact private round trip and public rejection');
$scopeCase=['binding'=>$binding,'sources'=>array_column($testing,'revision','ref')];
scope_check(vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$scopeCase,hash('sha256','lead14'),$newPlan14),
    'Enqueue a private assessment');
$claim=scope_claim($one,$newPlan14);
$record=agent_worker_cloud_result_v1910($pdo,$one,$claim,true,'Controlled leadership assessment',
    ['effect_state'=>'idle','jobs'=>0]+$mixed);
$stored=$pdo->query("SELECT result_json FROM agent_workflow_receipts WHERE id=".(int)$record['receipt_id'])->fetchColumn();
scope_check((json_decode($stored,true)['ob1_leadership_v14']??null)===$data,'Exact v14 receipt survived Cloud storage');
// Urgent dissent wins before two existing routine requests.
$incoming=$packet;$incoming["evidence"]=$venue["evidence"];
$incoming['budget']=['max_jobs'=>1];
$incoming['review_contract']['optional_comparisons']['pairs']=[
    ['from'=>'production','to'=>'video'],['from'=>'marketing','to'=>'commerce']];
$step=vp3_ob1_next_steps_v10($incoming,array_column($incoming['evidence'],null,'ref'),$now,$stops,false,[]);
scope_check(($step['compare'][0]['check']??null)==='venue_conflict','Existing offers cannot absorb an urgent conflict');
$exact=['advisor'=>'research','handoff'=>true,'left'=>'order:A','right'=>'ticket:A'];
$replied=['marketing'=>['source'=>'order:B','peer'=>'research','requested_advisor'=>'research'],'research'=>['source'=>'ticket:B']];
$offers=['marketing'=>$exact];
scope_check(vp3_review_offers_trace_v13($offers,$offers,$replied)['marketing']['consume']===null,
    'An independent answer about B cannot close the waiting A handoff');
$replied['marketing']['source']='order:A';$replied['research']['source']='ticket:A';
scope_check(vp3_review_offers_trace_v13($offers,$offers,$replied)['marketing']['consume']==='research',
    'Only the actual two-source request can close its handoff');
$before=[];$after=['order-A'=>['source'=>'order:A','primary'=>'v2']];
$dirty=vp3_leadership_changed_v14($before,$after);
scope_check(!vp3_review_job_allowed_v8(['primary'=>'order:A'],$dirty)&&vp3_review_job_allowed_v8(['primary'=>'order:B'],$dirty)
    &&$dirty===vp3_leadership_changed_v14($after,$before),'First proof and expiry both block the affected decision only');
$comparisonInputs=[];
foreach([['production','operator'],['commerce','canvas'],['planning','location']] as $i=>[$a,$b]){
    foreach([$a,$b] as $role){
        $key=$refs[$role];$fact=$handoffs[[3,4,0][$i]][$role===$a?2:3]+$sources[$key];
        $comparisonInputs[$role][]=[$key,$fact,vp3_peer_origins_v8($key,$fact)];
    }
}
foreach([300,900,1067] as $interval){
    $seen=[];$progress=[];
    foreach([0,1] as $round){
        $offers=vp3_ob1_peer_options_v10($comparisonInputs,[],$blocked,$now+$interval*$round,$progress);
        $trace=['progress'=>$progress];$answers=[];
        foreach($offers as $pair){
            $to=$pair['reviewer'];$from=$pair['peer'];
            $trace['stamps'][$to]=vp3_leadership_pair_v14($to,$from,$comparisonInputs[$to][0][1],$comparisonInputs[$from][0][1]);
            $trace['offers'][$to]=['peer_transmitted'=>true,'peer_replied'=>true];
            $answers[$to]=['peer'=>$from];$seen[$to]=true;
        }
        $progress=vp3_leadership_advance_v14($trace,$answers,123+$round);
    }
    scope_check(count($seen)===3,"All three comparisons had a turn across two visits spaced $interval seconds apart");
}
$research=$sources[$refs['research']];
foreach([null,false,true] as $verified){
    $example=$research;
    if($verified===null)unset($example['original_verified']);
    else $example['original_verified']=$verified;
    $part=vp3_review_depth_v8('research',['source'=>$refs['research'],'basis'=>'new_fact','next'=>'review','alternative'=>'none'],$example,$now);
    scope_check($part['inspection']['gap']===match($verified){null=>'incomplete',false=>'stop',true=>'none'},'Absent and negative proof differ from verification');
}
require_once dirname(__DIR__).'/includes/agent-loop-rules-v1.php';
$routes=0;
foreach(VP3_LOOP_LINKS_V1 as $advisor=>$recipients)foreach($recipients as $reviewer=>$direction){
    $check=$pairPacket($reviewer,$advisor);
    $ask=[$reviewer=>$proposals[$reviewer],$advisor=>$proposals[$advisor]];
    $ask[$reviewer][6]=$advisor;
    $allowed=decide8($check,$ask,$now);
    $check['specialists'][$advisor]['review_access']['review']='revoked';
    $denied=decide8($check,$ask,$now);
    scope_check(isset($allowed[$reviewer],$allowed[$advisor])&&!isset($denied[$advisor])&&!isset($denied[$reviewer]['peer']),
        "Allowed and withheld endpoint on $advisor to $reviewer");
    ++$routes;
}
scope_check($routes===56,'All standard routes covered separately from validator directions');
echo "LEADERSHIP_V14=PASS mode=$mode roles=29 phase2=87 phase3=87\n";
