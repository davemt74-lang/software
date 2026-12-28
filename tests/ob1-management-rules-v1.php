<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/agent-specialist-catalog-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-metrics-v1.php';
require_once dirname(__DIR__).'/includes/ob1-management-rules-v1.php';

$labels=['ob1'=>'OB1']+array_column(vp3_specialist_catalog_v1(),'label','id');
$now=1780000000;
$loop=['roles'=>array_fill_keys(array_keys($labels),['coverage'=>'ready','found'=>1]),'exchanges'=>[]];
$check=static function(bool $ok,string $name):void{
    if(!$ok)throw new RuntimeException($name);
    echo "PASS $name\n";
};
$id=static fn($name)=>substr(hash('sha256',$name),0,24);
$e=static fn($key,$role,$kind,$age,$extra=[])=>['id'=>$id($key),'at'=>$now-$age,'role'=>$role,'kind'=>$kind]+$extra;
$evaluate=static function(array $events,array $learn=[],?array $current=null,array $issues=[])use($loop,$labels,$now):array{
    $current??=$loop;
    $coverage=['since'=>$now-86400,'last'=>$now,'eligible'=>array_keys($current['roles']),'issues'=>$issues,'partial'=>(bool)$issues];
    $report=vp3_prod_metrics_v1($events,$labels,$now-86400,$now,$coverage);
    return vp3_mgmt_rules_v1($current,$events,$report,$learn,$now);
};
$byCode=static fn($result)=>array_column($result['plans'],null,'code');
$independent=$evaluate([]);
$check(count($independent['reviews'])===29&&!$independent['plans'],'All specialists and OB1 evaluate themselves without inventing corrective work');
foreach($independent['reviews'] as $role=>$r){
    if(!$r['summary']||!$r['why']||!$r['next']||$r['at']!==$now||$r['role']!==$role||
        ($role!=='ob1'&&!isset(VP3_LOOP_LINKS_V1[$role][$r['peer']])))throw new RuntimeException('Invalid review for '.$role);
}
$check($independent['reviews']['ob1']['state']==='coordinate','Independent reviews offer only relevant routes');
$active=['status'=>'queued','active'=>true];
$project=['project'=>$id('project')];
$version=['source'=>$id('exact')];
$events=[
    $e('checks','coding','check',10,['count'=>130]),
    $e('queue','coding','assignment',7200,['run'=>1]+$active),
    $e('slow','canvas','assignment',7000,['run'=>2]+$active+$version+$project),
    $e('idea','media','opportunity',7200,['priority'=>'high','status'=>'open','active'=>true,'source'=>$id('fresh-media')]),
    $e('spent','video','assignment',50,['run'=>3,'status'=>'failed']+$version),
    $e('cost','video','usage',51,['run'=>3,'parent'=>$id('spent'),'count'=>5,'measured'=>5,'tokens'=>25000]),
];
for($i=0;$i<3;$i++){
    $events[]=$e('item'.$i,'research','finding',3700+$i,['source'=>$id('ref'.$i),'prompt'=>'PRIVATE TEXT']);
    $events[]=$e('review'.$i,'canvas','review',4200-$i*500,['count'=>1]+$version+$project);
}
$cycle=['tasks'=>'mission','mission'=>'planning','planning'=>'location','location'=>'tasks'];
for($lap=0;$lap<2;$lap++)foreach($cycle as $from=>$to){
    $events[]=$e($from.$lap,$to,'handoff',1000-count($events),['from'=>$from,'status'=>'unchanged','source'=>$id($from)]);
}
$baseline=$evaluate($events);
$plans=$byCode($baseline);
$expected=['spending'=>'limit_retry','high_activity'=>'inspect','isolated'=>'consult','stalled'=>'recover','circular'=>'break_cycle','neglected'=>'assign'];
$check(count($baseline['plans'])===6&&!array_diff_assoc($expected,array_column($plans,'action','code')),'All six warnings produce distinct evidence-backed actions');
foreach($plans as $plan){
    if(!in_array($plan['target'],$plan['ids'],true)||!$plan['why']||!$plan['next']||count($plan['ids'])>12)
        throw new RuntimeException('Plan lacks evidence or justification');
}
$check($plans['circular']['role']==='location'&&$plans['circular']['peer']==='tasks'
    &&$plans['circular']['target']===$id('location1')&&$plans['isolated']['target']===$id('item0')
    &&$plans['spending']['target']===$id('spent'),'Correct cycle direction, newest unused finding and exact source of spending');
$check(!str_contains(json_encode($baseline),'PRIVATE TEXT')&&!str_contains(json_encode($baseline),$id('project')),
    'No source material or internal project identifiers emitted');
$check(!$evaluate($events,[],null,['history_gap'])['plans'],'No absence-based intervention on missing evidence');

$pair=['role'=>'research','peer'=>'brainstorm','action'=>'collaboration','successes'=>4,'failures'=>0,'score'=>83,'ids'=>[]];
$learned=$evaluate($events,[$pair]);
$check($plans['isolated']['peer']==='annotation'&&$byCode($learned)['isolated']['peer']==='brainstorm'
    &&$learned['reviews']['research']['peer']==='brainstorm','Verified prior success changes both consultation and self-evaluation');
$silent=['successes'=>0]+$pair;
$check($evaluate($events,[$silent])===$baseline,'Silence cannot change decisions');
$failed=['peer'=>'annotation','successes'=>0,'failures'=>4,'score'=>17]+$pair;
$check($byCode($evaluate($events,[$failed]))['isolated']['peer']==='brainstorm','Repeated measured failures favor an eligible alternative');
$without=$loop;unset($without['roles']['brainstorm']);
$revoked=$evaluate($events,[$pair],$without);
$check(!isset($revoked['reviews']['brainstorm'])&&$byCode($revoked)['isolated']['peer']==='annotation',
    'Revocation overrides prior success');
$without['exchanges'][]=['from'=>'research','to'=>'annotation','completed'=>0];
$check($byCode($evaluate($events,[$pair],$without))['isolated']['action']==='observe','An outstanding request cannot be queued again');
$without=$loop;unset($without['roles']['ob1']);
$check(!$evaluate($events,[],$without)['plans'],'No corrective authority without OB1');
$recent=$e('new','research','finding',5,['source'=>$id('new')]);
$check($byCode($evaluate([...$events,$recent]))['isolated']['action']==='observe','A new revision invalidates an old isolation target');

$ambiguous=$events;
foreach($ambiguous as &$item){
    if($item['kind']==='review')unset($item['source']);
}
unset($item);
$check($byCode($evaluate($ambiguous))['stalled']['action']==='observe','Project-level reviews do not authorize recovery of a particular task');
$other=$e('other','canvas','assignment',6900,['run'=>4]+$active+$version);
$check($byCode($evaluate([...$events,$other]))['stalled']['action']==='observe','Shared revision cannot identify two separate jobs');
$direct=$ambiguous;
foreach($direct as &$item)if($item['kind']==='review')$item['parent']=$id('slow');
unset($item);
$check($byCode($evaluate([...$direct,$other]))['stalled']['action']==='recover','Reviews explicitly naming the assignment disambiguate its revision');
$mixed=[
    $e('paused','coding','assignment',9000,['run'=>7,'status'=>'paused','active'=>true]),
    $e('await','coding','assignment',9000,['run'=>8,'status'=>'awaiting_review','active'=>true]),
    $e('allowed','coding','assignment',7000,['run'=>9]+$active),
    $e('fresh','coding','assignment',12,['run'=>10]+$active),
    $e('down','media','feedback',5,['parent'=>$id('idea'),'status'=>'deferred']),
];
$progress=$evaluate([...$events,...$mixed]);
$targets=array_column($progress['plans'],'target');
$check(in_array($id('queue'),$targets,true)&&in_array($id('allowed'),$targets,true)
    &&!array_intersect(array_map($id,['paused','await','fresh','idea']),$targets),'Unrelated tasks can advance independently of pauses, deferrals and approvals');
$guarded=[...$events,$e('held','coding','decision',5,['parent'=>$id('queue'),'status'=>'held'])];
$check($byCode($evaluate($guarded))['high_activity']['action']==='observe','Held tasks cannot be escalated');
$overlap=$evaluate([...$events,$e('loop','canvas','check',10,['count'=>160])]);
$check(count(array_filter($overlap['plans'],fn($p)=>$p['target']===$id('slow')))===1&&isset($byCode($overlap)['stalled']),
    'An exact stalled assignment has only one corrective plan');
$meter=[$e('u','ob1','usage',50,['count'=>5,'measured'=>5,'tokens'=>30000])];
$check($byCode($evaluate($meter))['spending']['action']==='observe','Unattributed planner spending cannot disable unrelated work');
$meter=[...$meter,$e('plan','ob1','assignment',40,['run'=>44,'status'=>'failed']+$version)];
$meter[0]+=['run'=>44,'parent'=>$id('plan')];
$check($byCode($evaluate($meter))['spending']['action']==='limit_retry','OB1 is subject to the same revision-specific retry guard');

$onlyRole=$ambiguous;
foreach($onlyRole as &$row)if($row['kind']==='review')unset($row['project']);
unset($row);
$check($byCode($evaluate($onlyRole))['stalled']['action']==='observe',
    'Role-only confirmations of one open assignment never authorize a task-specific intervention');
$quieted=$loop;
$quieted['management']['guards'][]=['role'=>'research','peer'=>'brainstorm','action'=>'break_cycle','until'=>$now+60,'source'=>$id('ref0')];
$check($byCode($evaluate($events,[$pair],$quieted))['isolated']['peer']==='annotation',
    'A peer request cannot immediately undo the active cycle guard');
$quieted['management']['guards'][0]['source']=$id('past');
$check($byCode($evaluate($events,[$pair],$quieted))['isolated']['peer']==='brainstorm',
    'A cycle guard never excludes a new revision');
$prior=['action'=>'consult','successes'=>0,'failures'=>8]+$pair;
$check(vp3_mgmt_scores_v1([$prior,$pair])===['research'=>['brainstorm'=>36]]
    &&vp3_mgmt_scores_v1([$pair,$prior])===vp3_mgmt_scores_v1([$prior,$pair])
    &&!vp3_mgmt_scores_v1([['peer'=>'gmail']+$pair]),
    'Combine distinct consultation and outcome votes in either order without inventing routes');
$priority=[];
foreach(array_keys($labels) as $i=>$role){
    $priority[]=$e('idea-'.$role,$role,'opportunity',6000,['status'=>'open','priority'=>'high','active'=>true,'source'=>$id('proposed-'.$role)]);
}
$action=['role'=>'gmail','peer'=>null,'action'=>'assign','successes'=>3,'failures'=>0,'score'=>80];
$ordered=$evaluate($priority,[$action]);
$check(count($ordered['plans'])===29&&$ordered['plans'][0]['role']==='gmail'&&count(array_unique(array_column($ordered['plans'],'target')))===29,
    'All eligible roles can have separate work and measurable outcomes break equal-priority ties');
$executing=[...$events,$e('slow','canvas','assignment',10,['run'=>2,'status'=>'running','active'=>true]+$version)];
$check(!isset($byCode($evaluate($executing))['stalled']),'A newer executing state supersedes the old queued state');
$held=[...$events,$e('guard','coding','decision',60,['parent'=>$id('queue'),'status'=>'private']),
    $e('no','coding','feedback',20,['parent'=>$id('guard'),'status'=>'declined'])];
$check($byCode($evaluate($held))['high_activity']['action']==='observe','Owner declines remain effective through the decision-to-task link');
$running=$loop;
$running['roles']['research']+=['waiting'=>2,'paused'=>1];
$check($evaluate([],[],$running)['reviews']['research']['state']==='advance','A specialist can move eligible work while another item is paused');
