<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/agent-specialist-catalog-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-metrics-v1.php';

$labels=['ob1'=>'OB1']+array_column(vp3_specialist_catalog_v1(),'label','id');
$now=1750000000;$start=$now-86400;
$coverage=['since'=>$start,'last'=>$now,'partial'=>false,'issues'=>[],'eligible'=>array_keys($labels)];
$reduce=static fn(array $events,array $options=[])=>vp3_prod_metrics_v1($events,$labels,$start,$now,$options+$coverage);
$id=static fn(string $name)=>substr(hash('sha256',$name),0,24);
$e=static fn(string $name,string $role,string $kind,int $age,array $extra=[])=>
    ['id'=>$id($name),'role'=>$role,'kind'=>$kind,'at'=>$now-$age]+$extra;
$check=static function(bool $ok,string $description):void{
    if(!$ok)throw new RuntimeException($description);
    echo 'PASS '.$description.PHP_EOL;
};
$empty=$reduce([]);
$check(count($empty['roles'])===29&&$empty['ob1']['eligible']===28&&!$empty['warnings']&&
    $empty['ob1']['follow_pct']===null&&$empty['team']['cost_per_result_micros']===null,'Empty report and undefined ratios');

$team=[];
foreach(array_keys($labels) as $r){
    $team[]=$e($r.'checks',$r,'check',3,['count'=>80]);
    $team[]=$e($r.'reads',$r,'inspection',4,['count'=>5]);
    if($r==='ob1')continue;
    $team[]=$e($r.'review',$r,'review',150,['status'=>'queued']);
    $team[]=$e($r.'job',$r,'assignment',110,['status'=>'completed','parent'=>$id($r.'review'),'source'=>$id($r.'source'),'run'=>$r==='tasks'?37:38]);
    $team[]=$e($r.'work',$r,'outcome',90,['status'=>$r==='image-generator'?'image':'report',
        'parent'=>$id($r.'job'),'contributors'=>$r==='tasks'?['research','research','tasks','ob1']:['ob1']]);
}
$team[]=$e('new','tasks','finding',220,['source'=>$id('taskssource')]);
$team[]=$e('to-research','research','handoff',200,['from'=>'tasks','status'=>'received','parent'=>$id('new')]);
$team[]=$e('advice','tasks','comparison',140,['status'=>'changed','from'=>'research','original'=>'watch','next'=>'assign',
    'parent'=>$id('tasksreview'),'link'=>$id('to-research'),'source'=>$id('taskssource'),'advised_child'=>37]);
$team[]=$e('no-change','tasks','comparison',145,['status'=>'changed','from'=>'gmail','original'=>'watch','next'=>'watch']);
$team[]=$e('conflict','tasks','comparison',142,['status'=>'dissent','from'=>'gmail']);
$team[]=$e('chance','tasks','opportunity',155,['status'=>'assigned']);
$team[]=$e('feedback','tasks','feedback',80,['status'=>'accepted','parent'=>$id('chance')]);
$team[]=$e('feedback2','gmail','feedback',75,['status'=>'useful']);
$team[]=$e('mail','gmail','post',75,['status'=>'posted']);
$team[]=$e('usage','gmail','usage',75,['count'=>3,'tokens'=>500,'measured'=>3,'value'=>210000]);
$team[]=$e('cli','tasks','usage',74,['count'=>1,'measured'=>0]);
$report=$reduce(array_reverse([...$team,...$team]));
$t=$report['team'];$o=$report['ob1'];$g=$report['growth'];
$check($report['total_events']===count($team)&&$t['checks']===29*80&&$t['inspections']===29*5&&
    $t['completed']===28&&$t['advanced']===28&&$t['posts']===1&&$t['creative']===1,'All specialists and OB1, duplicate imports, separation of checks, posts and results');
$check($o['reviewed']===28&&$o['assigned']===28&&$o['followed']===28&&$o['cross_assignments']===1&&
    $o['disagreements']===1&&$o['coverage_pct']===100.0&&$o['conversion_pct']===100.0&&$o['follow_pct']===100.0,'OB1 coverage, cross-assignment, dissent and follow-through');
$check($t['collaborations']===1&&$t['contributions']===1&&$report['roles']['research']['contributions']===1&&
    $report['roles']['ob1']['reviews']===28&&$t['reviews']===28&&$g['decisions_changed']===1&&$g['connections']===3&&
    $g['new_sources']===1&&$g['reused_sources']===1&&$t['shared']===1&&$t['received']===1,'Attribution without duplicate team credit, real peer changes and revision reuse');
$check($t['engagement']===2&&$t['accepted']===1&&$t['useful']===1&&$t['calls']===4&&$t['measured']===3&&
    $t['cost_per_result_micros']===null&&$report['roles']['gmail']['cost_per_result_micros']===210000.0,'Independent user feedback and incomplete metering');
$journey=array_values(array_filter($report['journeys'],static fn($path)=>$path['id']===$id('new')));
$check(count($journey)===1&&$journey[0]['ids']===array_map($id,['new','to-research','tasksreview','advice','tasksjob','taskswork'])
    &&$journey[0]['outcome']&&in_array('ob1',$journey[0]['roles'],true),'Replay uses only direct links and orders by time');

$queue=['status'=>'queued'];
$project=['project'=>$id('project')];
$watch=[
    $e('a','tasks','assignment',88000,$queue),
    $e('b','tasks','check',10,['count'=>120]),
    $e('c','coding','usage',10,['count'=>5,'measured'=>5,'tokens'=>20000]),
    $e('d','media','opportunity',4400,['priority'=>'high','status'=>'open']),
    $e('f','canvas','assignment',7200,$queue+$project),
];
$cycle=[];
foreach(['gmail'=>'production','production'=>'profile','profile'=>'gmail'] as $from=>$to){
    $i=count($cycle);
    $watch[]=$e('finding'.$i,'research','finding',4100+$i,['source'=>$id('s'.$i)]);
    $watch[]=$e('review'.$i,'canvas','review',6400-$i*1000,$project);
    $cycle[]=$e('cycle'.$i,$to,'handoff',700-$i*10,['from'=>$from,'status'=>'unchanged','source'=>$id('one-revision')]);
}
$risks=[...$watch,...$cycle];
$report=$reduce($risks);
$warnings=array_column($report['warnings'],null,'code');
$check(count($warnings)===6&&!array_diff(['high_activity','spending','stalled','neglected','isolated','circular'],array_keys($warnings))
    &&$report['warnings'][0]['level']==='high'&&$report['ob1']['stalled']===1,'All six evidence-based warnings, prioritized by severity');
foreach($warnings as $warning){
    if(!$warning['why']||!$warning['next']||!$warning['ids']||array_diff($warning['ids'],array_column($report['events'],'id')))
        throw new RuntimeException('Missing warning evidence');
}
$check(!$reduce($risks,['partial'=>true])['warnings']&&!$reduce($risks,['issues'=>['missing_source']])['warnings']&&
    !isset(array_column($reduce($risks,['thresholds'=>['checks'=>121]])['warnings'],null,'code')['high_activity']),
    'Suppress unsupported conclusions and apply server-side threshold overrides');
$resolved=[
    $e('old-closed','tasks','assignment',89000,['status'=>'completed']),
    $e('a','tasks','assignment',3,['status'=>'paused']),
    $e('c-done','coding','outcome',2,['status'=>'report']),
    $e('f-step','canvas','progress',3,['parent'=>$id('f'),'status'=>'recovered']),
    $e('decision','media','feedback',150,['parent'=>$id('d'),'status'=>'deferred']),
    $e('proven','profile','outcome',3,['contributors'=>['research']]),
];
$report=$reduce([...$resolved,...$watch]);
$check(!$report['warnings']&&$report['team']['blocked']===1&&$report['ob1']['recovered']===1&&
    $report['growth']['reopened']===1&&$report['total_events']===count($watch)+count($resolved)-2,
    'Progress, deferred opportunities, paused tasks, actual contributions and newer task states clear alerts');
$check(!$reduce(array_slice($cycle,0,2))['warnings']&&!$reduce($cycle,['eligible'=>['production','gmail']])['warnings']&&
    !$reduce([...$cycle,$e('intervening','production','progress',695)])['warnings'],'Incomplete, revoked and interrupted chains do not trigger circular warnings');
$cycle[2]['source']=$id('other');
$again=[];
foreach($cycle as $k=>$event)$again[]=['id'=>$id('again'.$k),'at'=>$event['at']+300]+$event;
$check(!$reduce($cycle)['warnings']&&count($reduce([...$cycle,...$again])['warnings'])===1,
    'Distinct revisions must repeat across the full path before a warning');
$events=[];
for($i=0;$i<400;$i++)$events[]=$e('check'.$i,'tasks','check',$i+1);
$report=$reduce([...$events,...$watch]);
$check($report['truncated']&&count($report['events'])===300&&$report['team']['checks']===520&&
    count($report['team']['ids']['checks'])===12&&in_array($id('a'),array_column($report['events'],'id'),true),
    'Bounded samples preserve complete metrics and old open warning evidence');

$owner=$reduce($risks,['issues'=>['owner_limit'],'partial'=>true]);
$usage=$reduce($risks,['issues'=>['usage_history'],'partial'=>true]);
$check(count($owner['warnings'])===5&&!in_array('neglected',array_column($owner['warnings'],'code'),true)
    &&count($usage['warnings'])===5&&!in_array('spending',array_column($usage['warnings'],'code'),true),
    'Owner and usage gaps suppress only affected checks');
$version=['source'=>$id('source-exact')];
$evidence=[
    $e('offer','media','opportunity',7100,$version+['priority'=>'high','status'=>'open']),
    $e('firstReview','media','review',6100,$version),
    $e('nextReview','media','review',6000,$version),
    $e('follow-up','media','assignment',5900,$version+['parent'=>$id('nextReview'),'status'=>'completed']),
    $e('verified','media','outcome',5800,$version+['parent'=>$id('follow-up')]),
    $e('performed','tasks','opportunity',5000,['status'=>'closed']),
    $e('response','tasks','feedback',4000,['parent'=>$id('performed'),'status'=>'performed']),
    $e('closed','gmail','opportunity',3000,['status'=>'closed']),
    $e('rejected','gmail','feedback',2000,['parent'=>$id('closed'),'status'=>'declined']),
    $e('projectA','tasks','assignment',5100,$project+['status'=>'failed']),
    $e('projectB','tasks','assignment',4100,$project+['status'=>'failed']),
];
$report=$reduce($evidence);
$check($report['ob1']['converted']===2&&$report['ob1']['opportunities']===3&&$report['growth']['reused_sources']===1&&
    $report['growth']['repeated_failures']===1&&$report['team']['declined']===1&&!$report['warnings'],
    'Later revision-specific work and explicit performance count separately from declined items');
$report=$reduce(array_slice($evidence,2,3));
$check($report['growth']['reused_sources']===0&&$report['team']['completed']===1,
    'One review, its assignment and result do not inflate evidence reuse');
$report=$reduce([
    $e('hidden','research','outcome',3),
    $e('hidden-peer','tasks','comparison',3,['from'=>'research','status'=>'dissent']),
    $e('visible','tasks','outcome',3,['contributors'=>['research']]),
    $e('future','tasks','outcome',-1),
    $e('meter','tasks','usage',4,['count'=>1,'value'=>50000,'measured'=>0]),
],['eligible'=>['tasks','ob1']]);
$check($report['team']['completed']===1&&$report['team']['dissent']===0&&$report['team']['contributions']===0
    &&$report['team']['cost_per_result_micros']===50000.0&&!$report['roles']['research']['eligible']
    &&$report['ob1']['eligible']===1&&$report['total_events']===2,
    'Future entries and unauthorized roles excluded, known USD cost independent of token metering');

$report=$reduce([...$risks,$e('unknown','coding','assignment',20,['status'=>'unverified'])],
    ['issues'=>['workflow_proof'],'partial'=>true]);
$check(count($report['warnings'])===5&&!in_array('spending',array_column($report['warnings'],'code'),true)
    &&!$reduce($risks,['issues'=>['workflow_proof'],'partial'=>true])['warnings'],
    'Missing proof isolated to known role and suppressed globally when author unknown');
$report=$reduce([
    $e('open','media','assignment',5500,$queue),
    $e('review-a','media','review',5200,['count'=>2]),
    $e('review-b','media','review',4900,['count'=>1]),
    $e('review-c','media','review',4500,['count'=>1]),
]);
$check($report['ob1']['stalled']===1&&str_contains($report['warnings'][0]['why'],'lack task IDs'),
    'Role-only review evidence explicitly discloses lack of exact task linkage');
foreach([3599,3600,3601] as $age){
    $case=$reduce([
        $e('older','canvas','assignment',$age,$queue+$project),
        $e('sibling','canvas','assignment',3200,$queue+$project),
        $e('seen-1','canvas','review',3100,$project),
        $e('seen-2','canvas','review',2500,$project),
        $e('seen-3','canvas','review',1500,$project),
        $e('sibling-result','canvas','outcome',500,['parent'=>$id('sibling')]+$project),
    ]);
    $check($case['ob1']['stalled']===(int)($age>=3600)&&$case['team']['completed']===1,
        'A sibling completion preserves the exact stalled item at '.$age.' seconds');
}
