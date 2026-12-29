<?php
declare(strict_types=1);
require_once __DIR__.'/agent-strategy-library-v1.php';

// Intents select a dependency graph. Text supplied by the owner is always
// project data. It cannot supply a tool invocation, a grant or a result.
const VP3_PLAN_KINDS_V1=[
    'launch'=>'Product launch','repair'=>'Repair','event'=>'Event','research'=>'Research',
    'production'=>'Creative production','general'=>'General project','release'=>'Release campaign'
];
const VP3_PLAN_BLOCKS_V1=['information'=>'Missing details','access'=>'Access needed','delay'=>'Waiting for work','funds'=>'Cost concern'];
const VP3_PLAN_MODES_V1=['parallel'=>'Parallel preparation','sequence'=>'One step at a time'];

function vp3_plan_require_v1(bool $ok,int $status=409):void
{
    if(!$ok)throw new RuntimeException('Review the current project and its tasks.',$status);
}

function vp3_plan_intent_v1(string $goal):string
{
    if(preg_match('/\b(album|song|recording|single|ep|music|vinyl)\b/iu',$goal)
        &&preg_match('/\b(launch|campaign|promot(?:e|ion)|market(?:ing)?)\b/iu',$goal))return 'release';
    foreach(['launch'=>'launch|shop|store|product|listing|campaign|sell','repair'=>'repair|fix|plumber|maintenance|replace',
        'event'=>'event|birthday|party|workshop|conference|meeting|trip','production'=>'record|album|song|video|film|podcast|shoot',
        'research'=>'research|investigate|compare|evaluate|study'] as $k=>$words){
        if(preg_match('/\b(?:'.$words.')\b/iu',$goal))return $k;
    }
    return 'general';
}

/** Dependency indices are earlier steps only. Effort is a planning allowance
 * in elapsed hours, refined using prior projects of the same shape. */
function vp3_plan_graph_v1(string $kind,array $extra):array
{
    $rows=match($kind){
        'launch'=>[
            ['Define the offer, audience and launch criteria',[],3,'research brainstorm planning'],
            ['Check product details, stock and pricing',[0],6,'commerce research tasks'],
            ['Prepare a product photography brief',[0],12,'image-generator production brainstorm tasks'],
            ['Draft the launch copy and channel plan',[0],6,'marketing brainstorm planning'],
            ['Review the listing against the offer and assets',[1,2,3],4,'commerce research tasks'],
            ['Compare promotion options and proposed costs',[1,3],3,'advertising marketing planning'],
        ],
        'repair'=>[
            ['Identify the issue, model and access limits',[],2,'tasks research planning'],
            ['Compare service options and estimates',[0],8,'research tasks'],
            ['Check availability and scheduling constraints',[0],4,'planning operator tasks'],
            ['Review the proposed service and inspection criteria',[1,2],3,'tasks planning'],
        ],
        'event'=>[
            ['Define attendance, dates and success criteria',[],3,'planning tasks'],
            ['Compare venues, capacity and costs',[0],8,'research planning tasks'],
            ['Draft an agenda and invitation outline',[0],4,'brainstorm planning tasks'],
            ['Check logistics and accessibility',[1,2],4,'planning tasks'],
        ],
        'research'=>[
            ['Define the question and decision criteria',[],2,'research planning'],
            ['Gather sources and record limitations',[0],6,'research tasks'],
            ['Identify competing explanations',[0],3,'brainstorm research'],
            ['Check evidence and prepare a recommendation',[1,2],4,'research planning'],
        ],
        'production'=>[
            ['Define the audience, format and creative brief',[],3,'production brainstorm planning'],
            ['Prepare a storyboard or outline',[0],6,'production brainstorm tasks'],
            ['Review the asset list and usage permissions',[0],4,'media research tasks'],
            ['Review the first cut against the brief',[1,2],8,'production media planning'],
        ],
        default=>[
            ['Define the deliverable and acceptance criteria',[],2,'planning tasks'],
            ['Identify prerequisites and missing information',[0],3,'tasks research'],
            ['Compare approaches and resources',[0],4,'research brainstorm planning'],
            ['Prepare the deliverable for review',[1,2],6,'tasks planning'],
        ]
    };
    foreach($extra as $label)$rows[]=[$label,[0],4,'tasks planning research'];
    $rows[]=['Verify the results and decide what to release',range(1,count($rows)-1),2,'planning tasks'];
    return array_map(static fn($row)=>['label'=>$row[0],'needs'=>$row[1],'hours'=>$row[2],'roles'=>explode(' ',$row[3])],$rows);
}

// V1 stays frozen for saved projects. A graph change needs a new version.
// A declared specialist on a milestone is a planning preference, never access.
function vp3_plan_nodes_v2(array $spec):array
{
    $version=$spec['graph_version']??1;
    vp3_plan_require_v1(in_array($version,[1,2],true));
    $kind=$spec['kind'];$extra=$spec['extra'];
    vp3_plan_require_v1($version===2||$kind!=='release');
    $nodes=vp3_plan_graph_v1($kind,$extra);
    if($version===2&&$kind==='release'){
        $rows=[
            ['Review the release, settled periods and track evidence',[],3,'media research'],
            ['Identify the audience and compare promotion options',[0],5,'marketing research'],
            ['Check supported sales and pressing constraints',[0],4,'commerce research'],
            ['Verify current opportunities for this release',[0],4,'research planning'],
            ['Prepare an artwork brief within permitted uses',[0],6,'image-generator brainstorm'],
            ['Propose review dates with setup time and dependencies',[1,2,3,4],3,'planning tasks']
        ];
        $nodes=[];
        foreach($rows as [$label,$needs,$hours,$roles])$nodes[]=compact('label','needs','hours')+['roles'=>explode(' ',$roles)];
        foreach($extra as $label)$nodes[]=['label'=>$label,'needs'=>[0],'hours'=>4,'roles'=>['tasks','planning','research']];
        $nodes[]=['label'=>'Verify the brief and decide whether to proceed','needs'=>range(1,count($nodes)-1),
            'hours'=>2,'roles'=>['planning','research']];
    }
    vp3_plan_require_v1(count($nodes)<=10,422);
    $custom=count($nodes)-1-count($extra);
    foreach($nodes as $i=>&$node){
        if($version===2&&$i>=$custom&&$i<count($nodes)-1){
            foreach(vp3_specialist_catalog_v1() as $id=>$cap){
                if(str_starts_with(mb_strtolower($node['label']),mb_strtolower($cap['label']).':')){
                    $node['roles']=array_values(array_unique([$id,...$node['roles']]));
                    break;
                }
            }
        }
        $node['step_id']=substr(vp3_strategy_hash_v1([$version,$kind,vp3_task_list_key_v1($node['label'])]),0,24);
    }
    return $nodes;
}

function vp3_plan_input_v1(array $spec,int $now,bool $saved=false):array
{
    vp3_plan_require_v1(!array_diff(array_keys($spec),['kind','goal','extra','due','budget','mode','roles','context','graph_version','release_ref']),422);
    $goal=$spec['goal']??null;$due=$spec['due']??null;$extra=$spec['extra']??[];$budget=$spec['budget']??null;
    $clean=static fn($v,$limit)=>is_string($v)&&trim($v)!==''&&mb_strlen($v)<=$limit&&!preg_match('/[\x00-\x1f\x7f]/u',$v);
    vp3_plan_require_v1($clean($goal,200)&&mb_strlen(trim($goal))>=4&&is_int($due)&&$due>$now&&$due<=$now+366*86400
        &&($budget===null||(is_int($budget)&&$budget>=0&&$budget<=1000000000))
        &&is_array($extra)&&array_is_list($extra)&&count($extra)<=3,422);
    foreach($extra as $x)vp3_plan_require_v1($clean($x,84),422);
    $goal=vp3_task_list_text_v1($goal,200);$extra=array_map(static fn($x)=>vp3_task_list_text_v1($x,84),$extra);$kind=$spec['kind']??'auto';
    if($kind==='auto')$kind=vp3_plan_intent_v1($goal);
    $context=$spec['context']??'routine';$mode=$spec['mode']??'auto';$roles=$spec['roles']??[];
    vp3_plan_require_v1(is_string($kind)&&isset(VP3_PLAN_KINDS_V1[$kind])&&is_string($mode)&&($mode==='auto'||isset(VP3_PLAN_MODES_V1[$mode]))
        &&in_array($context,['routine','unfamiliar'],true)&&is_array($roles)&&array_is_list($roles),422);
    $version=$saved?($spec['graph_version']??1):2;
    vp3_plan_require_v1(!array_key_exists('graph_version',$spec)||$spec['graph_version']===2,422);
    $shape=compact('kind','extra');
    if($version===2)$shape['graph_version']=2;
    if(array_key_exists('release_ref',$spec)){
        vp3_plan_require_v1($version===2&&$kind==='release'&&is_string($spec['release_ref'])&&preg_match('/^[a-f0-9]{64}$/D',$spec['release_ref']),422);
        $shape['release_ref']=$spec['release_ref'];
    }
    $graph=vp3_plan_nodes_v2($shape);
    vp3_plan_require_v1((!$roles||count($roles)===count($graph))&&count(array_unique(array_map('vp3_task_list_key_v1',array_column($graph,'label'))))===count($graph),422);
    foreach($roles as $k)vp3_plan_require_v1(is_string($k),422);
    return compact('kind','goal','extra','due','budget','mode','roles','context')+$shape;
}

function vp3_plan_cohort_v1(array $spec):string
{
    // Never group arbitrary owner milestones merely because their counts agree.
    $key=[$spec['kind'],$spec['context'],array_map('vp3_task_list_key_v1',$spec['extra'])];
    if(isset($spec['graph_version']))$key[]=vp3_strategy_hash_v1(vp3_plan_nodes_v2($spec));
    return vp3_strategy_hash_v1($key);
}

function vp3_plan_rank_v1(array $node,array $roles,array $load,array $history,int $i,string $preferred=''):array
{
    $options=[];
    foreach($node['roles'] as $priority=>$k){
        $role=$roles[$k]??null;
        if(!$role||$role['busy'])continue;
        $wins=$n=0;
        foreach($history as $h){
            if(empty($h['used'][$i])||($h['roles'][$i]??null)!==$k)continue;
            $n++;$wins+=(int)($h['clean'][$i]??false);
        }
        $busy=$load[$k]??0;
        $score=100-9*$priority-12*$busy+round(80*(($wins+1)/($n+2)-.5));
        $reason=$n?"$wins/$n owner-confirmed contributions on time without revision.":'Role fits this step. No comparable results yet.';
        if($busy)$reason.=" Other unfinished steps for this specialist: $busy.";
        $options[$k]=['kind'=>$k,'name'=>$role['name'],'why'=>$reason,'score'=>$score,'stamp'=>$role['stamp']];
    }
    uasort($options,static fn($a,$b)=>$b['score']<=>$a['score']);
    if(!$options)vp3_plan_require_v1($preferred==='');
    if(!$options)return ['role'=>null,'stamp'=>'','options'=>[],'why'=>'No available specialist. Check access or finish the current trial.'];
    $pick=$preferred!==''?$preferred:array_key_first($options);
    vp3_plan_require_v1(isset($options[$pick]));
    return ['role'=>$pick,'stamp'=>$options[$pick]['stamp'],'options'=>array_values(array_map(static fn($o)=>array_intersect_key($o,['kind'=>1,'name'=>1,'why'=>1]),$options)),
        'why'=>$options[$pick]['why']];
}

// Parallel steps can share an assignee. Backward scheduling leaves
// each prerequisite a deadline before its earliest dependent must start.
function vp3_plan_schedule_v1(array $steps,string $mode,int $now,int $due):array
{
    $finish=$deadlines=$deps=[];$last=null;
    foreach($steps as $i=>$s){
        if($s['done'])continue;
        $wait=$s['needs'];
        if($mode==='sequence'&&$last!==null)$wait[]=$last;
        $deps[$i]=array_values(array_filter(array_unique($wait),static fn($j)=>isset($finish[$j])));
        $from=$now;
        foreach($deps[$i] as $j)$from=max($from,$finish[$j]);
        $finish[$i]=$from+$s['hours']*3600;
        $deadlines[$i]=$due;$last=$i;
    }
    foreach(array_reverse(array_keys($finish)) as $i)foreach($deps[$i] as $j){
        $deadlines[$j]=min($deadlines[$j],$deadlines[$i]-$steps[$i]['hours']*3600);
    }
    return ['finish'=>$finish?max($finish):$now,'due'=>$deadlines,'deps'=>$deps];
}
