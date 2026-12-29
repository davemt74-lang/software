<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(64);
define('VP3_TASK_RESEARCH_READY_V5',true);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
$one['role']='admin';
foreach(['annotation','research','tasks'] as $id)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
require __DIR__.'/agent-initiative-task-research-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-evidence-review-v5.php';
require_once dirname(__DIR__).'/includes/agent-initiative-transcripts-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-brainstorm-specialist-v1.php';
vp3_role_install_v3($pdo);

if(isset($argv[1])){
    require_once __DIR__.'/fixtures/peer-presence-v13.php';
    vp3_test_peer_presence_v13($pdo,$scope,$argv[1]);
}
$url='https://example.org/venue/edition-7/section-3';
$quote='The deposit deadline is Friday. Room A.';
$completed=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$runId),
    static fn()=>json_encode(['findings'=>[['source'=>'topic-web:'.hash('sha256',$url),'quote'=>$quote]]],JSON_THROW_ON_ERROR),[
        'search'=>static fn()=>['ok'=>true,'results'=>[['url'=>$url,'title'=>'Commercial pizza oven ventilation']]],
        'request'=>static fn()=>['status'=>200,'content_type'=>'text/plain',
            'body'=>$quote.' Confirm these installation details with the venue before accepting any new terms or placing an order.']
    ],allowDelivery:false);
scope_check($completed['ok'],'a task with owner approval supplied a verified original excerpt');
require __DIR__.'/fixtures/delivery-annotations-v5.php';
require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';
require_once dirname(__DIR__).'/includes/agent-review-decisions-v8.php';
require_once dirname(__DIR__).'/includes/agent-ob1-next-steps-v10.php';
$pdo->prepare("UPDATE browser_shares_v2010 SET source_url=?,selected_text=? WHERE id=1")->execute([$url,$quote]);
$pdo->exec("UPDATE browser_capture_deliveries_r4 SET created_at=datetime('now','-2 minutes') WHERE id=1");
$written='specialist-result:'.$runId;
$coverage=[];
$evidence=vp3_initiative_result_evidence_v1($pdo,$user,$policy,new DateTimeImmutable(),[$written],$coverage);
[, $notes]=vp3_delivery_annotation_v5($pdo,$scope,0);
scope_check(isset($evidence[$written])&&count($notes)===1&&!str_contains(json_encode($notes),$quote)
    &&!str_contains(json_encode($notes),$url),'Current public excerpt and opaque private annotation');
$roles=['annotation'=>['review_access'=>['review'=>'eligible']],
    'research'=>['review_access'=>['review'=>'eligible'],'current_sources'=>[$written]],
    'ob1'=>['review_access'=>['review'=>'coordinator']]];
$packet=['evidence'=>array_values($evidence),'specialist_reports'=>array_values($notes),'specialists'=>$roles,
    'review_contract'=>['roles'=>$roles],'budget'=>['max_jobs'=>1]];
$match=static function(array $p,array $source,?int $at=null):bool{
    $vetoes=[];
    $menu=vp3_ob1_next_steps_v10($p,$source,$at??time(),$vetoes);
    return !$vetoes&&($menu['compare'][0]['check']??'')==='same_excerpt';
};
scope_check($match($packet,$evidence),'Native exact excerpt match works with a full independent receipt');
$answers=[];
foreach(['annotation'=>'@report:1','research'=>$written] as $id=>$ref){
    $answers[$id]=['basis'=>'new_fact','depth'=>'routine','source'=>$ref,'next'=>'review','alternative'=>'wait',
        'peer'=>$id==='annotation'?'research':null];
}
$seen=vp3_peer_reviews_v8($answers,$packet,time(),time());
scope_check($seen['annotation']['comparison']['effect']==='same_excerpt'&&$seen['annotation']['next']==='verify'
    &&$seen['annotation']['inspection']['gap']==='incomplete','Matching words never verify a private interpretation');
scope_check(!$match($packet,$evidence,time()+1900),'Expired research cannot be promoted');
$denied=$packet;$denied['specialists']['research']['review_access']['review']='unavailable';
scope_check(!$match($denied,$evidence),'Withdrawn research access retires the comparison');
$edit=$pdo->prepare("UPDATE browser_shares_v2010 SET source_url=?,selected_text=? WHERE id=1");
foreach([[str_replace('edition-7','edition-8',$url),$quote],[str_replace('section-3','section-8',$url),$quote],[$url.'/other',$quote],[$url,$quote.' More'],[$url,''],[$url,substr($quote,0,-1)]] as $changed){
    $edit->execute($changed);
    [, $latest]=vp3_delivery_annotation_v5($pdo,$scope,0);
    $p=$packet;$p['specialist_reports']=array_values($latest);
    scope_check(!$match($p,$evidence),'Different URL or selection never establishes a match');
}
echo "PEER_EXCERPT_V12=PASS\n";
