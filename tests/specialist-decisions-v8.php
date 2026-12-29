<?php
declare(strict_types=1);

// Only the domain inputs and model proposals are controlled. Load the real policy,
// role catalog, private workflow storage, receipts and diagnostics in a fresh process.
if(PHP_SAPI!=='cli'||function_exists('db')||!in_array($argv[1]??'', ['--open','--closed'],true))exit(64);
$mode=substr($argv[1],2);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
foreach(['initiative-specialist-evidence-v1','specialist-work-cycle-v1','review-decisions-v8','specialist-starters-v1',
    'coordination-rules-v1','owner-decisions-v6','specialist-business-v5','specialist-connected-v5'] as $module)
    require_once dirname(__DIR__).'/includes/agent-'.$module.'.php';
vp3_role_install_v3($pdo);
vp3_owner_install_v6($pdo);
$pdo->exec("ALTER TABLE users ADD COLUMN role TEXT");
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
if($mode==='closed')$pdo->exec('DELETE FROM agent_activity_state');
$binding=vp3_initiative_policy_v1($one,17);
vp3_agent_memory_scope_set_current_v410(1,17);
$presence=vp3_initiative_owner_context_v1($pdo,$one,$binding,false);
scope_check(!empty($presence['text_delivery_available'])&&(!empty($presence['quiet_chat'])===($mode==='open')),
    "Private text is eligible with Chat $mode and matching presence");
$rules=vp3_coordination_rules_v1($pdo,$one,17);
$ids=array_keys(vp3_specialist_catalog_v1());
$allIds=[...$ids,'ob1'];
foreach($ids as $id)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
$access=vp3_specialist_cycle_access_v1($pdo,$one);

// Initial observation and material counterexample for each specialist. These are
// inputs to the review boundary, independent of the separate native reader tests.
$examples=[
    'tasks'=>[['occurrence_id'=>201,'current_occurrence_id'=>201],['current_occurrence_id'=>202]],
    'planning'=>[['occurrence_id'=>51,'setup_margin_minutes'=>8],['tentative'=>true]],
    'gmail'=>[['thread'=>'venue','latest_turn'=>true],['answered'=>true]],
    'operator'=>[['callback_verified'=>true,'replacement_offered'=>true],['callback_completed'=>true]],
    'research'=>[['original_verified'=>true,'edition'=>3,'current_edition'=>3],['edition'=>2]],
    'transcripts'=>[['speaker_verified'=>true,'range_verified'=>true,'conditional'=>true],['speaker_verified'=>false]],
    'brainstorm'=>[['objective'=>'Check the rental deadline'],['objective_declined'=>true]],
    'curiosity'=>[['already_answered'=>true,'premise_changed'=>true],['premise_changed'=>false]],
    'education'=>[['practice_allowed'=>true,'exercise'=>'transfer'],['practice_allowed'=>false]],
    'app-suggestions'=>[['repeated_steps'=>4,'existing_solution'=>false],['existing_solution'=>true]],
    'canvas'=>[['record_access'=>true,'record_revision'=>6,'current_revision'=>6],['record_access'=>false]],
    'coding'=>[['reproduced'=>true,'tested_revision'=>'b','current_revision'=>'b'],['tested_revision'=>'a']],
    'production'=>[['capture_state'=>'unassigned'],['replacement_verified'=>true]],
    'video'=>[['clip_revision'=>3,'current_revision'=>3,'range_verified'=>true],['range_verified'=>false]],
    'media'=>[['playable'=>true,'rights_verified'=>true,'master'=>'mix-B'],['rights_verified'=>false]],
    'image-generator'=>[['likeness_consent'=>true,'approved_use'=>'crop','requested_use'=>'crop'],['requested_use'=>'publish']],
    'profile'=>[['owner_takeover'=>false,'turn_id'=>42],['owner_takeover'=>true]],
    'commerce'=>[['refund_requested'=>true,'transaction_verified'=>true],['transaction_verified'=>false]],
    'marketing'=>[['period_comparable'=>true,'period_days'=>7],['lifetime_only'=>true]],
    'advertising'=>[['cap_reached'=>false,'daily_remaining_cents'=>5],['cap_reached'=>true]],
    'github'=>[['head'=>'c','tested_head'=>'c','job_verified'=>true],['head'=>'d']],
    'development'=>[['admin_scope'=>true,'reproduced'=>true],['admin_scope'=>false]],
    'annotation'=>[['document_revision'=>3,'current_revision'=>3,'range_verified'=>true],['document_revision'=>2]],
    'mission'=>[['dependency_open'=>false,'verified_steps'=>2],['dependency_open'=>true]],
    'connected-sites'=>[['site_ref'=>'site-5','ticket_revision'=>31,'current_revision'=>31],['current_revision'=>32]],
    'hardware'=>[['simulated'=>true,'physical_claim'=>false],['physical_claim'=>true]],
    'location'=>[['consent_active'=>true,'delayed_fix'=>false],['delayed_fix'=>true]],
    'eyes'=>[['capture_requested'=>true,'camera_authorized'=>true],['camera_authorized'=>false]],
    'ob1'=>[['independent_origins'=>2],['unresolved_conflict'=>true]],
];
scope_check(count($examples)===29&&!array_diff($allIds,array_keys($examples)),'All 28 role IDs and OB1 have independent cases');
$refs=$sources=$proposals=[];
$now=time();
foreach($examples as $id=>[$fact]){
    $ref=$refs[$id]='review:'.$id;
    $sources[$ref]=['ref'=>$ref,'specialist'=>$id,'revision'=>hash('sha256',$ref),'title'=>'PRIVATE '.$id]+$fact;
    $proposals[$id]=['routine','new_fact','default','wait','review',$ref,null];
}
$epochs=[];
$roles=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],$sources,$ids,$epochs);
$inputs=vp3_review_inputs_v8($roles,$sources,[]);
$packet=['specialists'=>$roles,'evidence'=>array_values($sources),'owner_context'=>$presence,'review_contract'=>vp3_review_contract_v8($inputs)];
function decide8(array $packet,array $proposals,int $at,int $elapsed=0):array
{
    [$jobs,$rows]=vp3_review_split_v8(json_encode(['jobs'=>[],'role_reviews'=>$proposals],JSON_THROW_ON_ERROR),$packet,$at,$at+$elapsed);
    if($jobs!=='{"jobs":[]}')throw new LogicException('Review created a job');
    return $rows;
}
$eligible=decide8($packet,$proposals,$now);
scope_check(count($eligible)===29,'Every permitted specialist received its own authorized source');
$quiet=$interrupted=$denied=$packet;
$unchanged=$alternative=$proposals;
foreach($allIds as $id){
    $unchanged[$id][1]='unchanged';$unchanged[$id][4]='idle';
    $alternative[$id][1]='obligation';$alternative[$id][3]='prepare';
    $denied['specialists'][$id]['review_access']['review']='unavailable';
}
$quietRows=decide8($quiet,$unchanged,$now+300);
$otherObjective=decide8($packet,$alternative,$now+360);
$deniedRows=decide8($denied,$proposals,$now);
$falseLead=$conflict=$packet;
foreach($packet['evidence'] as $key=>$entry){
    $id=$entry['specialist'];
    $falseLead['evidence'][$key]=$examples[$id][1]+$entry;
    $conflict['evidence'][$key]['observed']='failure';
}
$stopped=decide8($falseLead,$proposals,$now+60);
$disputed=decide8($conflict,$proposals,$now+60);
foreach($allIds as $id){
    $valid=$eligible[$id];$spec=$packet['review_contract']['criteria'][$id];
    scope_check($valid['inspection']['fact']===$spec['fact']&&$valid['inspection']['gap']==='none'
        &&$valid['inspection']['observations']===1&&$valid['inspection']['recheck']===$now+300
        &&$spec['stop']&&$spec['minimum']&&$spec['fallback']&&$stopped[$id]['next']==='hold'
        &&$disputed[$id]['next']==='verify'&&$disputed[$id]['inspection']['gap']==='conflict'
        &&$otherObjective[$id]['depth']==='verify'&&$otherObjective[$id]['alternative']==='prepare'
        &&$otherObjective[$id]['inspection']['recheck']===$now+420&&$quietRows[$id]['next']==='idle'
        &&!isset($deniedRows[$id]),"$id tests adverse evidence, a second objective, silence, denial and recheck");
}

// Exercise the actual lease, transactional action/receipt pair and second-connection read.
// The controlled proposals enter at the review boundary, without a hosted model.
$save=static function(string $name,array $results,bool $interrupt=false)use($pdo,$one,$binding,$inputs,$epochs,$rules,$sources,$scopeFile,$access):int{
    $goal=['binding'=>$binding,'sources'=>array_column($sources,'revision','ref')];
    $queued=vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$goal,hash('sha256',$name),$run);
    if(!$queued)throw new RuntimeException('Missing controlled run');
    $claim=scope_claim($one,$run);
    if($interrupt){
        $pdo->exec("UPDATE agent_workflow_runs SET lease_expires_at='2001-01-01 00:00:00' WHERE id=$run");
        agent_job_recover_expired_v1900($pdo,$one,1,$run);
        scope_check(!agent_worker_cloud_active_row_v1910($pdo,$one,$claim),'Crash after claim retires the old lease');
        $pdo->exec("UPDATE agent_workflow_runs SET next_attempt_at='2001-01-01 00:00:00' WHERE id=$run;
            UPDATE agent_workflow_actions SET available_at='2001-01-01 00:00:00' WHERE run_id=$run");
        $claim=scope_claim($one,$run);
    }
    $expected=vp3_review_receipts_v8(array_intersect_key($inputs,$results),$results,[],$epochs,$rules['revision']);
    $body=['effect_state'=>'idle','jobs'=>0,'role_reviews_v8'=>$expected];
    $persist=static fn()=>agent_worker_cloud_result_v1910($pdo,$one,$claim,true,'Controlled review',$body);
    $saved=$persist();
    scope_check(!empty($saved['receipt_id']),"$name stored one assessment");
    if($interrupt){
        $again=$persist();
        scope_check(!empty($again['duplicate'])&&$saved['receipt_id']===$again['receipt_id'],
            'Loss of the acknowledgment returns the original receipt on retry');
    }
    $reopened=new PDO('sqlite:'.$scopeFile);
    $latest=static fn($user,$policy,$rights)=>vp3_review_latest_v8($reopened,$user,$policy,$rights,$rules['revision'],['run'=>$run]);
    $restored=$latest($one,$binding,$access);
    foreach($expected as $id=>$row){
        if(($restored[$id]['inspection']??null)!==$row['inspection']||$restored[$id]['next']!==$row['next']
            ||$restored[$id]['comparison']['outcome']!==$row['comparison']['outcome'])throw new RuntimeException("$name lost $id");
    }
    scope_check(count($restored)===count($results)&&count(array_filter(array_column($restored,'decision_validated')))===count($results)
        &&!str_contains(json_encode($restored),'PRIVATE')
        &&!str_contains(json_encode($restored),'authority')&&!str_contains(json_encode($restored),'review:')
        &&!$latest(['id'=>2],$binding,$access)&&!$latest($one,['conversation_id'=>180]+$binding,$access),
        "$name restored in the original Chat only");
    return $run;
};
$eligibleRun=$save('eligible',$eligible);
if(in_array('--channels',$argv,true)){require __DIR__.'/fixtures/role-channels-v8.php';exit;}
$save('unchanged',$quietRows);
$recoveredRun=$save('interrupted',decide8($interrupted,$alternative,$now+360),true);
$save('denied',$deniedRows);
scope_check(!scope_messages()&&!$pdo->query("SELECT COUNT(*) FROM agent_workflow_runs WHERE capability_key='initiative.prepare'")->fetchColumn(),
    'Review receipts alone never send messages or create assignments');

require_once dirname(__DIR__).'/includes/agent-coordination-scan-details-v1.php';
$catalog=vp3_coordination_rule_definitions_v1();
$triggers=0;$combos=0;
foreach($catalog as $id=>$definition){
    foreach($definition['triggers'] as $key=>$trigger){
        ++$triggers;
        $allowed=$trigger['actions']??array_keys(VP3_COORDINATION_RULE_ACTIONS_V1);
        foreach(array_keys(VP3_COORDINATION_RULE_ACTIONS_V1) as $action){
            $configured=['rules'=>[$id=>[$key=>$action]]];
            $route=vp3_coordination_route_v1($configured,$id,[$key]);
            $expect=in_array($action,$allowed,true)?$action:'watch';
            $match=in_array($expect,['ask','report'],true);
            if($route['action']!==$expect||count(vp3_coordination_scan_matches_v1(['source'=>$route]))!==(int)$match
                ||vp3_coordination_chat_route_v1($route)!==($match&&!in_array($id,['media','curiosity'],true)))
                throw new RuntimeException("Unexpected routing for $id/$key/$action");
            $patched=false;
            try{vp3_coordination_rule_patch_v1($rules['rules'],$configured['rules']);$patched=true;}
            catch(InvalidArgumentException){}
            if($patched!==in_array($action,$allowed,true))throw new RuntimeException("Patch accepted unsupported $id/$key/$action");
            ++$combos;
        }
    }
}
$blocked=array_values(array_filter($ids,static fn($id)=>!vp3_starter_ask_capable_v8($id,$rules)));
sort($blocked);
scope_check(count($catalog)===13&&$triggers===54&&$combos===216
    &&$catalog['connected-sites']['triggers']['stoneward_activity']['default']==='watch'
    &&$catalog['connected-sites']['triggers']['stoneward_activity']['actions']===['watch','ask','report']
    &&$blocked===['annotation','github','operator'],
    '54 triggers, 216 choices including Stoneward, three roles without Ask, one match per authorized Report');
foreach($ids as $id){
    if(!isset($catalog[$id]))continue;
    $onlyWatch=['rules'=>[$id=>array_fill_keys(array_keys($catalog[$id]['triggers']),'watch')]];
    if(vp3_starter_ask_capable_v8($id,$onlyWatch))throw new RuntimeException("Watch allowed an introduction from $id");
}

// Paired and solo cases get the same two authorized inputs. No prompt text can
// manufacture the server-side link. A shared project alone is insufficient.
$pairPacket=static function(string $lead,string $peer,array $left=[],array $right=[])use($roles,$refs,$sources,$inputs):array{
    $subset=[$lead=>true,$peer=>true];
    $evidence=[$left+$sources[$refs[$lead]],$right+$sources[$refs[$peer]]];
    return ['specialists'=>array_intersect_key($roles,$subset),'evidence'=>$evidence,
        'review_contract'=>vp3_review_contract_v8(array_intersect_key($inputs,$subset))];
};
$directions=0;$withOb1=0;
foreach($allIds as $lead)foreach($allIds as $peer){
    if($lead===$peer)continue;
    $subject=['project_ref'=>'rehearsal','decision_ref'=>'choice-2'];
    if(in_array($lead,['tasks','planning'],true)&&in_array($peer,['tasks','planning'],true)){
        $subject['occurrence_id']=$subject['current_occurrence_id']=201;
    }
    $pair=$pairPacket($lead,$peer,$subject,$subject);
    $answers=[$lead=>$proposals[$lead],$peer=>$proposals[$peer]];
    $solo=decide8($pair,$answers,$now)[$lead];
    $answers[$lead][6]=$peer;
    $paired=decide8($pair,$answers,$now);
    $flipped=$pair;
    $flipped['review_contract']['roles']=array_reverse($pair['review_contract']['roles'],true);
    $flipped['evidence']=array_reverse($pair['evidence']);
    $reversed=decide8($flipped,array_reverse($answers,true),$now)[$lead];
    $missing=decide8($pair,[$lead=>$answers[$lead]],$now)[$lead];
    $late=decide8($pair,$answers,$now,56)[$lead];
    $withdraw=$pair;
    $withdraw['specialists'][$peer]['review_access']['review']='revoked';
    $revoked=decide8($withdraw,$answers,$now)[$lead];
    $copy=$pair;$copy['evidence'][1]['canonical_ref']=$refs[$lead];
    $copied=decide8($copy,$answers,$now)[$lead];
    $unrelated=$pair;unset($unrelated['evidence'][1]['decision_ref'],$unrelated['evidence'][1]['occurrence_id']);
    $irrelevant=decide8($unrelated,$answers,$now)[$lead];
    $opposed=$pair;$opposed['evidence'][1]['observed']='failure';
    $objection=decide8($opposed,$answers,$now)[$lead];
    $loop=$answers;$loop[$peer][6]=$lead;
    $cyclic=decide8($pair,$loop,$now)[$lead];
    $labels=array_map(static fn($row)=>$row['comparison']['outcome'],
        [$solo,$paired[$lead],$missing,$late,$revoked,$copied,$irrelevant,$objection,$cyclic]);
    if($labels!==['solo','qualified','missing','late','denied','shared','unneeded','dissent','cycle']
        ||$paired[$lead]!==$reversed||$paired[$lead]['peer']!==$peer||$paired[$peer]['peer']!==null
        ||$objection['next']!=='verify'||$paired[$lead]['inspection']['observations']!==2)
        throw new RuntimeException("$lead to $peer ".json_encode($labels));
    foreach([$missing,$late,$revoked,$copied,$irrelevant,$cyclic] as $refusal){
        if($refusal['next']!==$solo['next']||$refusal['peer']!==null||$refusal['inspection']['observations']!==1)
            throw new RuntimeException("Unsupported contribution from $peer");
    }
    if(in_array('ob1',[$lead,$peer],true))++$withOb1;
    ++$directions;
    if(in_array('--trace',$argv,true))echo json_encode(['mode'=>$mode,'owner'=>$lead,'advisor'=>$peer,
        'comparisons'=>$labels,'reversed'=>true,'before'=>$solo['next'],'with_conflict'=>$objection['next']]).PHP_EOL;
}
scope_check($directions===812&&$withOb1===56,'756 directed specialist comparisons and 56 involving OB1');

$handoffs=[
    ['planning','location',['occurrence_id'=>51,'setup_margin_minutes'=>8],['occurrence_id'=>51,'delay_minutes'=>16,'uses_live_fix'=>true,'accuracy'=>'within_saved_zone'],'setup_margin','changed'],
    ['transcripts','gmail',['event_ref'=>'booking','room'=>'A','event_date'=>'2026-12-29'],
        ['event_ref'=>'booking','room'=>'B','event_date'=>'2026-12-29','latest_turn'=>true],'venue_conflict','dissent'],
    ['coding','github',['pull_request'=>3,'repository'=>'example','base'=>'a','job'=>'reopen'],
        ['pull_request'=>3,'repository'=>'example','source_kind'=>'watched_pull_request','base'=>'a','job'=>'reopen'],'different_build','dissent'],
    ['production','operator',['request_ref'=>'shot-3'],['request_ref'=>'shot-3'],'replacement_choice','changed'],
    ['commerce','canvas',['order_ref'=>'order','order_revision'=>7],
        ['order_ref'=>'order','order_revision'=>7,'resolution_verified'=>true],'verify_resolution','changed'],
    ['annotation','research',['document_ref'=>'spec','range_ref'=>'section-4','edition'=>3],
        ['document_ref'=>'spec','range_ref'=>'section-4','document_revision'=>3],'original_passage','qualified'],
    ['hardware','video',['device_ref'=>'unit','device_revision'=>3],
        ['device_ref'=>'unit','device_revision'=>2,'physical'=>true],'separate_revisions','dissent'],
];
foreach($handoffs as [$lead,$peer,$a,$b,$effect,$outcome]){
    $pair=$pairPacket($lead,$peer,$a,$b);
    $answers=[$lead=>$proposals[$lead],$peer=>$proposals[$peer]];
    $solo=decide8($pair,$answers,$now)[$lead];
    $answers[$lead][6]=$peer;
    $result=decide8($pair,$answers,$now);
    $pair['evidence']=array_reverse($pair['evidence']);
    $reversed=decide8($pair,array_reverse($answers,true),$now);
    $pair['evidence'][0]['authorized']=false;
    $revoked=decide8($pair,$answers,$now);
    scope_check($solo['next']==='review'&&$result[$lead]['comparison']['outcome']===$outcome
        &&$result[$lead]['comparison']['effect']===$effect&&$result[$lead]===$reversed[$lead]
        &&$result[$lead]['next']===($outcome==='qualified'?'review':'verify')
        &&$revoked[$lead]['peer']===null&&$revoked[$lead]['next']===$solo['next']&&$revoked[$peer]['next']==='hold',
        "$lead and $peer compare $effect in both orders and withdraw the dependent observation");
    $savedRun=$save($effect,$result);
    $changedAccess=$access;$changedAccess[$peer]['allowed']=false;
    $after=vp3_review_latest_v8($pdo,$one,$binding,$changedAccess,$rules['revision'],['run'=>$savedRun]);
    scope_check(!isset($after[$lead])&&!isset($after[$peer]),"Revoking $peer retires the linked receipt from diagnostics");
}

// A delayed trip and a missing freshness check are both inadequate for a live estimate.
$trip=$pairPacket('planning','location',$handoffs[0][2],$handoffs[0][3]);
$tripAnswers=['planning'=>$proposals['planning'],'location'=>$proposals['location']];
$tripAnswers['planning'][6]='location';
foreach(['consent_active','delayed_fix','uses_live_fix','accuracy'] as $required){
    $unknown=$trip;unset($unknown['evidence'][1][$required]);
    $alone=decide8($unknown,$tripAnswers,$now)['planning'];
    scope_check($alone['peer']===null&&$alone['next']==='review',"A trip without $required cannot change the planning decision");
}
$linked=$pairPacket('research','transcripts');
[$written,$spoken]=$linked['evidence'];
$linked['evidence_disagreements']=[['state'=>'possible_conflict','written'=>$written,'spoken'=>$spoken,
    'differences'=>['deadline'=>['written'=>'friday','spoken'=>'thursday']]]];
$proposed=['research'=>$proposals['research'],'transcripts'=>$proposals['transcripts']];
$proposed['research'][6]='transcripts';
$dated=decide8($linked,$proposed,$now)['research'];
$linked['evidence_disagreements'][0]['written']['revision']=hash('sha256','retracted');
scope_check($dated['comparison']['effect']==='deadline_conflict'&&$dated['next']==='verify'
    &&decide8($linked,$proposed,$now)['research']['peer']===null,
    'A deadline disagreement does not imply a different room and expires when the source revision changes');

// An opportunity brought forward by three roles can still be a single observation.
$team=$packet;
$reports=[];
foreach(['tasks','research','transcripts'] as $id){
    $reports[]=['specialist'=>$id,'source_revision'=>hash('sha256','projection/'.$id),'state'=>'ready',
        'canonical_ref'=>'original-letter','request_ref'=>'terms'];
}
$team['specialist_reports']=$reports;
$wanted=[];
foreach($reports as $i=>$report){
    $id=$report['specialist'];$wanted[$id]=$proposals[$id];$wanted[$id][5]='@report:'.($i+1);
}
$wanted['tasks'][6]=$wanted['transcripts'][6]='research';
$oneSource=decide8($team,$wanted,$now);
scope_check(!array_filter(array_column($oneSource,'peer'))&&$oneSource['tasks']['comparison']['outcome']==='shared'
    &&$oneSource['transcripts']['comparison']['outcome']==='shared','Three projections of the same letter earn no independent votes');
$wanted['tasks'][5]='@report:2';
scope_check(!isset(decide8($team,$wanted,$now)['tasks']),'A different role cannot claim a foreign report');
$team['specialist_reports'][1]['state']='running';
scope_check(!isset(decide8($team,$wanted,$now)['research']),'A running report is not ready evidence');

// A contradictory room is material only for the same booking and date. Correcting
// the source removes the conflict without touching an independent obligation.
[,,$call,$letter]=$handoffs[1];
$venue=$pairPacket('transcripts','gmail',$call,$letter);
$reply=['transcripts'=>$proposals['transcripts'],'gmail'=>$proposals['gmail']];
$reply['transcripts'][6]='gmail';
$old=$venue;$old['evidence'][1]['event_date']='2026-12-28';
$corrected=$venue;$corrected['evidence'][1]['room']='A';$corrected['evidence'][1]['revision']=hash('sha256','revised-room');
$dispute=decide8($venue,$reply,$now);
$unrelated=decide8($old,$reply,$now);
$resolved=decide8($corrected,$reply,$now);
scope_check($dispute['transcripts']['next']==='verify'&&$unrelated['transcripts']['comparison']['outcome']==='unneeded'
    &&$resolved['transcripts']['comparison']['outcome']==='qualified'&&$resolved['transcripts']['next']==='review'
    &&$dispute['gmail']===$resolved['gmail']&&decide8($venue,$reply,$now)===$dispute,
    'The same room on another date cannot settle a conditional promise. Removing the correction restores dissent');

// An alternate solution needs current independent support. A hold requires another
// check even when the alternative was useful on the preceding pass.
$choice=$pairPacket('production','brainstorm',['request_ref'=>'shot-3'],['request_ref'=>'shot-3']);
$answers=['production'=>$proposals['production'],'brainstorm'=>$proposals['brainstorm']];
$answers['production'][6]='brainstorm';
$option=decide8($choice,$answers,$now);
$choice['evidence'][1]['objective_declined']=true;
$held=decide8($choice,$answers,$now);
$choice['specialists']['brainstorm']['review_access']['review']='on_request_only';
$alone=decide8($choice,$answers,$now);
scope_check($option['production']['peer']==='brainstorm'&&$held['production']['next']==='verify'
    &&$held['brainstorm']['next']==='hold'&&$alone['production']['peer']===null&&!isset($alone['brainstorm']),
    'A held or unavailable Brainstorm cannot confirm a proposed replacement');

// An individually consistent reply can expose a more important conflict than two
// routine pairs. A three-way request loop must terminate without a second dispatch.
$pressure=$packet;$batch=[];
foreach($packet['evidence'] as $i=>$row){
    $id=$row['specialist'];
    $pressure['evidence'][$i]=(match($id){'transcripts'=>$call,'gmail'=>$letter,default=>['request_ref'=>'shared-job']})+$row;
}
foreach(['advertising'=>'marketing','coding'=>'canvas','transcripts'=>'gmail'] as $lead=>$peer){
    $batch[$lead]=$proposals[$lead];$batch[$lead][6]=$peer;$batch[$peer]=$proposals[$peer];
}
$paid=decide8($pressure,$batch,$now);
$pressure['review_contract']['roles']=array_reverse($pressure['review_contract']['roles'],true);
$reordered=decide8($pressure,array_reverse($batch,true),$now);
scope_check($paid['transcripts']['comparison']['outcome']==='dissent'&&$paid['coding']['comparison']['outcome']==='budget'
    &&$paid==$reordered&&count(array_filter(array_column($paid,'peer')))===2,
    'The two available comparisons retain dissent before support regardless of order');
$batch['marketing'][6]='coding';$batch['canvas'][6]='advertising';
$cycle=decide8($pressure,$batch,$now);
scope_check(count(array_filter($cycle,static fn($r)=>$r['comparison']['outcome']==='cycle'))===4
    &&$cycle['transcripts']['comparison']['outcome']==='dissent','A request cycle cannot stall independent work');
$replayed=decide8($venue,$reply,$now,55);
scope_check($replayed===decide8($venue,$reply,$now,55)&&$replayed['transcripts']['peer']==='gmail'
    &&decide8($venue,$reply,$now,56)['transcripts']['comparison']['outcome']==='late',
    'One owner can use an in-time observation, repeat the request and reject a late reply');
$save('repeated peer advice',$replayed,true);

// Native commercial records link by the same authorized offer. Neither raw
// presentation text nor a model-supplied name is an identity.
$offer=hash('sha256','offer-A');
$record=vp3_business_report_v5('marketing','published_offer',['period'=>1],['offer_key'=>$offer,'period_days'=>7]);
$placement=vp3_business_report_v5('advertising','paid_exposure',['placement'=>2],['offer_key'=>$offer,'revision'=>2]);
$business=$packet;$business['specialist_reports']=[reset($record),reset($placement)];
$answer=['marketing'=>$proposals['marketing'],'advertising'=>$proposals['advertising']];
$answer['marketing'][5]='@report:1';$answer['marketing'][6]='advertising';$answer['advertising'][5]='@report:2';
$matched=decide8($business,$answer,$now);
$business['specialist_reports'][1]['offer_key']=hash('sha256','offer-B');
scope_check($matched['marketing']['comparison']['outcome']==='qualified'&&!decide8($business,$answer,$now)['marketing']['peer'],
    'Commercial context comes from an exact offer, not a second unrelated placement');
$raw=vp3_review_receipts_v8(array_intersect_key($inputs,$matched),$matched,[],$epochs,$rules['revision']);
$raw['marketing']['comparison']['origins'][1]=$raw['marketing']['comparison']['origins'][0];
scope_check(!isset(vp3_review_safe_v8($raw)['marketing']),'A receipt with one repeated origin cannot attest independent advice');
$permitted=vp3_review_bound_sources_v8([['ref'=>'review:tasks'],['ref'=>'invented']],$sources);
scope_check($permitted===[$sources['review:tasks']],'Server reattaches proofs only for the actual request subset');

$pdo->exec('DELETE FROM agent_activity_state');
$pdo->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
    ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
$restored=vp3_review_latest_v8($pdo,$one,$binding,$access,$rules['revision'],['run'=>$recoveredRun]);
scope_check(count($restored)===29&&!scope_messages(),'Returning to the original conversation recovers the matching reviews privately');
$changed=vp3_review_latest_v8($pdo,$one,$binding,$access,'different-rules',['run'=>$eligibleRun]);
scope_check(!$changed,'A changed policy invalidates all old decision controls');
foreach($ids as $id){
    $deniedAccess=$access;$deniedAccess[$id]['allowed']=false;
    $remaining=vp3_review_latest_v8($pdo,$one,$binding,$deniedAccess,$rules['revision'],['run'=>$eligibleRun]);
    if(isset($remaining[$id])||count($remaining)!==28)throw new RuntimeException("Withdrawal affected a different role: $id");
}
scope_check(!vp3_review_latest_v8($pdo,$two,$binding,$access,$rules['revision'],['run'=>$eligibleRun]),
    'No decision, including OB1, can be reopened with another owner');

// First 25 rows were already checked and held. The 26th still needs its first
// delivery check even if the preparation itself encountered question spacing.
for($i=1;$i<=26;$i++){
    $goal=['binding'=>$binding,'tool'=>'work.prepare_private','primary'=>'task:1002','sources'=>['task:1002'=>hash('sha256',"v$i")],
        'report'=>true,'focus'=>'Check a pending decision','opportunity_lane'=>'media_images'];
    if(!vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256',"pending/$i"),$run))throw new RuntimeException('Missing pending work');
    $row=['initiative_delivery'=>'pending','initiative_delivery_reason'=>'question_spacing','effect_state'=>'private_draft_ready'];
    $claim=scope_claim($one,$run);
    $saved=agent_worker_cloud_result_v1910($pdo,$one,$claim,true,'Pending review',$row);
    if($i<26)vp3_initiative_delivery_result_v1($pdo,1,['action_id'=>$claim['action']['id'],'run_id'=>$run,
        'receipt_id'=>$saved['receipt_id']],$row);
}
$available=vp3_initiative_pending_results_v1($pdo,1,['id'=>17],true);
scope_check(array_map('intval',array_column($available,'run_id'))===[$run],'A checked hold cannot bury the first delivery pass at position 26');
for($i=1;$i<=26;$i++){
    vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$goal,hash('sha256',"active/$i"),$active);
}
$finished=vp3_initiative_runtime_runs_v1($pdo,1,17,$binding,opportunityLane:'media_images',completedOnly:true);
scope_check(count($finished)===25&&(int)$finished[0]['id']===$run,'Older completed work remains visible behind 26 active jobs');

echo "SPECIALIST_DECISIONS_V8=PASS mode=$mode roles=29 review_cases=116 directions=$directions handoffs=7 triggers=$triggers\n";
