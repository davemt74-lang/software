<?php
declare(strict_types=1);
require __DIR__.'/ob1-pairs-v2.php';
require_once dirname(__DIR__).'/includes/agent-initiative-result-evidence-v1.php';
require_once dirname(__DIR__).'/includes/agent-ob1-next-steps-v10.php';
$context=['project_ref'=>'test','decision_ref'=>'campaign'];
$brief=$pairPacket('marketing','research',$context,$context);
$brief['review_contract']['next_steps']['compare']=[['reviewer'=>'marketing','peer'=>'research',
    'source'=>$refs['marketing'],'peer_source'=>$refs['research'],'check'=>'related']];
$ask=['marketing'=>$proposals['marketing'],'research'=>$proposals['research']];
$ask['marketing'][6]='research';
$good=decide8($brief,$ask,$now,55);
$late=decide8($brief,$ask,$now,56);
$proposed=vp3_review_offers_v13($brief);
$transmitted=$brief;
$wire=vp3_review_prompt_v8($transmitted);
$delivery=vp3_review_offers_trace_v13($proposed,vp3_review_offers_v13($transmitted),$good);
scope_check($delivery['marketing']['peer_replied']&&$late['marketing']['peer']===null
    &&$late['marketing']['comparison']['outcome']==='late','55-second admission and 56-second cutoff');
$oversized=$brief;
$oversized['review_contract']['next_steps']['extra']=str_repeat('x',200001);
$wire=vp3_review_prompt_v8($oversized);
$unsent=vp3_review_offers_trace_v13($proposed,vp3_review_offers_v13($oversized),$good);
scope_check(!isset($oversized['review_contract']['next_steps'])&&!$unsent['marketing']['peer_transmitted']
    &&!$unsent['marketing']['peer_replied']&&$unsent['marketing']['consume']===null,
    'Shortening an oversized prompt cannot register omitted advice as sent');
$historical=$brief;
unset($historical['review_contract']['next_steps']);
$historical['review_contract']['optional_comparisons']['pairs']=[['from'=>'research','to'=>'marketing']];
$pending=vp3_review_offers_v13($historical);
$historical['review_contract']['instructions']=str_repeat('x',200001);
vp3_review_prompt_v8($historical);
scope_check(vp3_review_offers_trace_v13($pending,vp3_review_offers_v13($historical),$good)['marketing']['consume']===null
    &&vp3_review_offers_trace_v13($pending,$pending,$late)['marketing']['consume']===null
    &&vp3_review_offers_trace_v13($pending,$pending,$good)['marketing']['consume']==='research',
    'Only a transmitted and accepted handoff can advance the offer cursor');
$absent=$ask;
$absent['marketing'][5]=null;
scope_check(!isset(decide8($brief,$absent,$now)['marketing']),'A new claim cannot be based on zero observations');
$malformed=$ask;
$malformed['marketing'][6]='unknown';
$unsafe=$brief;
$unsafe['evidence'][0]['period_comparable']=false;
$answer=json_encode(['jobs'=>[],'role_reviews'=>$malformed],JSON_THROW_ON_ERROR);
[, $validatedRows]=vp3_review_split_v8($answer,$unsafe,$now,$now,$statuses,$holds);
$traces=vp3_review_trace_v2($unsafe['review_contract']['roles'],$validatedRows,$holds,
    ['contract_mode'=>'full','status'=>$statuses],[],[]);
$saved=vp3_review_safe_v8(vp3_review_receipts_v8($unsafe['review_contract']['roles'],$validatedRows,[],$epochs,$rules['revision'],$traces));
scope_check(!isset($validatedRows['marketing'])&&$statuses['marketing']==='invalid_peer'
    &&($holds['marketing']['next']??null)==='hold'&&$saved['marketing']['preserved_holds']===1
    &&!vp3_review_job_allowed_v8(['primary'=>$refs['marketing']],$holds)
    &&vp3_review_job_allowed_v8(['primary'=>'unrelated'],$holds),
    'A malformed advisor earns no decision but the server preserves the exact primary restriction');
[, $validatedRows]=vp3_review_split_v8($answer,$brief,$now,$now,$statuses,$holds);
scope_check(!$holds,'No hold is inferred solely from invalid advice');
$alias=$reply;
$alias['transcripts'][6]='email';
scope_check(decide8($venue,$alias,$now)['transcripts']['peer']==='gmail','Email and Gmail are the same advisor');
$admitted=['marketing'=>[[$refs['marketing'],701],['campaign-b',702]],'ob1'=>[['solo',703]]];
$small=array_intersect_key($inputs,$admitted+['research'=>true]);
vp3_review_bind_sources_v13($good,$brief,$scope);
$actions=vp3_review_trace_v2($small,$good,[],['contract_mode'=>'full','offers'=>$delivery],[],$admitted);
$receipts=vp3_review_safe_v8(vp3_review_receipts_v8($small,$good,$admitted,$epochs,$rules['revision'],$actions));
scope_check($receipts['marketing']['advised_child']===701&&count($receipts['marketing']['assignment_runs'])===2,
    'One comparison follows only the authorized Marketing child');
$plan=['plan'=>true,'state'=>'assessed','role'=>'ob1','start'=>$now-2,'at'=>$now-1,'linked_only'=>false,
    'context'=>[],'result'=>['role_reviews_v8'=>$receipts,'ob1_assignment_run_ids'=>[701,702,703]]];
$runs=[700=>$plan];
foreach([701=>$good['marketing']['review_source'],702=>str_repeat('b',24),703=>str_repeat('c',24)] as $id=>$source){
    $runs[$id]=['plan'=>false,'goal'=>[],'parent'=>700,'role'=>$id===703?'ob1':'marketing',
        'state'=>'completed','start'=>$now-1,'at'=>$now,'attempts'=>1,'linked_only'=>false,
        'native'=>'agent_initiative','context'=>['source'=>$source],'result'=>['initiative_delivery'=>'private']];
}
$scan=static function(array $runs)use($pdo,$one,$scope,$epochs):array{
    $issues=[];$results=[];
    $events=vp3_prod_work_events_v1($pdo,$one,$scope,$runs,$epochs,$issues);
    foreach($events as $e)if($e['kind']==='outcome')$results[$e['run']]=array_values(array_diff($e['contributors']??[],['ob1']));
    return $results;
};
scope_check($scan($runs)===[701=>['research'],702=>[],703=>[]],'Two Marketing tasks, one advised outcome and a solo OB1 draft');
$runs[701]['context']['source']=str_repeat('d',24);
scope_check($scan($runs)===[701=>[],702=>[],703=>[]],'Changed child version cannot inherit prior advice');
$repeat=$admitted;
$repeat['marketing'][1][0]=$refs['marketing'];
$ambiguous=vp3_review_trace_v2($small,$good,[],['contract_mode'=>'full'],[],$repeat);
scope_check(!isset($ambiguous['marketing']['advised_child']),'Two intents on one primary need two independent proofs');
$copies=$packet;
$asks=[];
foreach(['production','marketing','brainstorm'] as $role){
    $asks[$role]=$proposals[$role];
    $asks[$role][6]=$role==='brainstorm'?null:'brainstorm';
}
foreach($copies['evidence'] as &$item)$item['request_ref']='one-decision';
unset($item);
$credited=decide8($copies,$asks,$now);
scope_check(count(array_filter(array_column($credited,'peer')))===1&&
    in_array('shared',array_column(array_column($credited,'comparison'),'outcome'),true),
    'A repeated origin cannot earn two contributions in a single assessment');
$observations=[];
foreach([['production','operator'],['commerce','canvas'],['planning','location']] as $i=>[$a,$b]){
    foreach([$a,$b] as $role){
        $ref=$refs[$role];$item=$handoffs[[3,4,0][$i]][$role===$a?2:3]+$sources[$ref];
        $observations[$role][]=[$ref,$item,vp3_peer_origins_v8($ref,$item)];
    }
}
$first=vp3_ob1_peer_options_v10($observations,[],$blocked,3000);
$second=vp3_ob1_peer_options_v10($observations,[],$blocked,3300);
$seen=array_unique(array_column([...$first,...$second],'reviewer'));
scope_check(count($first)===2&&count($second)===2&&count($seen)===3,'The third equal-priority check returns in the following interval');
$excluded=array_values(array_diff($seen,array_column($first,'reviewer')))[0];
unset($observations[$excluded]);
$second=vp3_ob1_peer_options_v10($observations,[],$blocked,3300);
scope_check(!in_array($excluded,array_column($second,'reviewer'),true),'Withdrawing the omitted source prevents later credit');
echo "PEER_INTEGRITY_V13=PASS mode=$mode roles=29 directions=$directions\n";
