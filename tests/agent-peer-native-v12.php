<?php
declare(strict_types=1);

// Real owner, grants, local calendar, transcript, mail status, order,
// application, lab replay, video task and holder-approved phone fix.
// The only controlled input is the decision to request a second opinion.
if(PHP_SAPI!=='cli'||!in_array($argv[1]??'',['--open','--closed'],true))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-connected-v5.php';
require_once dirname(__DIR__).'/includes/agent-review-decisions-v8.php';
$open=$argv[1]==='--open';
if($open)$pdo->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
    ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
$scope=vp3_initiative_tools_scope_v1($pdo,$one,$binding);
$presence=vp3_initiative_owner_context_v1($pdo,$one,$binding,false);
scope_check(!empty($presence['quiet_chat'])===$open,'Bound owner presence agrees with requested mode');
$coverage=$authority=[];
$evidence=vp3_initiative_evidence_v1($pdo,$one,new DateTimeImmutable(),false,[],$coverage,null,17,false);
$reports=vp3_initiative_specialist_reports_v1($pdo,$one,$binding,[],$authority,true);
$index=array_column($reports,null,'specialist');
$native=static fn($batch,$kind)=>array_column($batch[1],null,'source_kind')[$kind];
$calendar=$evidence['calendar:event:701'];
$transcript=$evidence['transcript:940201'];
$canvas=$evidence['canvas-work:'.$appId];
$hardware=$native(vp3_connected_lab_page_v5($pdo,$scope,0),'prototype_lab');
$location=$native(vp3_connected_location_page_v5($pdo,$scope,0),'phone_arrival');
$capture=$native(vp3_creative_capture_page_v5($pdo,$scope,'production',0),'production_capture');
$video=$native(vp3_creative_video_page_v5($pdo,$scope,0),'production_capture');
$order=$native(vp3_business_commerce_v5($pdo,$scope,$binding,0,new DateTimeImmutable()),'overdue_fulfillment');
scope_check($hardware['simulated']&&$hardware['device_revision']===$hardware['saved_revision']
    &&$hardware['physical_measurement']==='unknown','Replayed lab proof is scoped to the saved prototype revision only');
scope_check($location['consent_active']&&!$location['delayed_fix']&&!isset($location['delay_minutes']),
    'A fresh fix establishes arrival, not a travel estimate');
scope_check($capture['capture_state']==='unassigned'&&isset($index['email']),'Real capture and local mailbox status');
$pairCases=[
    ['planning','location',$calendar,$location,'A recent arrival has no linked occurrence or measured delay'],
    ['transcripts','gmail',$transcript,$index['email'],'A scan does not establish a dated booking or the latest reply'],
    ['production','operator',$capture,$index['operator']??null,'The shot remains open without a verified callback for this request'],
    ['commerce','canvas',$order,$canvas,'A canvas draft is not a verified resolution of this paid order'],
    ['hardware','video',$hardware,$video,'A production clip does not establish a physical device measurement'],
];
$now=time();
foreach($pairCases as [$lead,$peer,$a,$b,$why]){
    $packet=['evidence'=>[],'specialist_reports'=>[],'owner_context'=>$presence];
    $asks=[];
    foreach([$lead=>$a,$peer=>$b] as $role=>$source){
        $ref=null;$list=[];
        if(isset($source['ref'])){
            $packet['evidence'][]=$source;$list[]=$ref=$source['ref'];
        }elseif($source!==null){
            $packet['specialist_reports'][]=$source;$ref='@report:'.count($packet['specialist_reports']);
        }
        $packet['specialists'][$role]=['review_access'=>['review'=>'eligible'],'current_sources'=>$list];
        $packet['review_contract']['roles'][$role]=[];
        $asks[$role]=['source'=>$ref,'peer'=>$role===$lead?$peer:null,'basis'=>$ref===null?'no_evidence':'new_fact',
            'next'=>'review','alternative'=>'none','depth'=>'routine'];
    }
    $solo=$asks;$solo[$lead]['peer']=null;
    $before=vp3_peer_reviews_v8($solo,$packet,$now,$now)[$lead];
    $after=vp3_peer_reviews_v8($asks,$packet,$now,$now)[$lead];
    scope_check($after['comparison']['outcome']==='unverified'&&$after['next']===$before['next']
        &&$after['peer']===null&&$after['inspection']['observations']===1&&!isset($after['comparison']['effect']),
        "$lead / $peer · $why");
}
echo 'PEER_NATIVE_V12=PASS mode='.substr($argv[1],2).' pairs='.count($pairCases)."\n";
