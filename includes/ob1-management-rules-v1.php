<?php
declare(strict_types=1);

require_once __DIR__.'/agent-loop-rules-v1.php';

/**
 * Deterministic recommendations from one worker snapshot. Use the complete
 * scoped receipts, never the smaller set sampled for the DDD screen. This
 * layer grants no authority to execute a job or contact a user.
 */
function vp3_mgmt_rules_v1(array $loop,array $events,array $metrics,array $learning,int $now):array
{
    return (new Vp3ManagementRulesV1($loop,$events,$metrics,$learning,$now))->evaluate();
}

/** One smoothed preference per directed pairing, even if the same
 * specialists have consultation history and independent joint results.
 * Explicit successes and failures are the only votes. A missing answer,
 * expired intervention, handoff count or model call contributes nothing. */
function vp3_mgmt_scores_v1(array $learning):array
{
    $votes=$scores=[];
    foreach($learning as $row){
        $from=$row['role'];$to=$row['peer']??null;
        if($to!==null&&!isset(VP3_LOOP_LINKS_V1[$from][$to]))continue;
        if($row['action']==='break_cycle')continue;
        $yes=max(0,(int)$row['successes']);$no=max(0,(int)$row['failures']);
        if(!$yes&&!$no)continue;
        $key=$to??'action:'.$row['action'];
        $votes[$from][$key]??=[0,0];
        $votes[$from][$key][0]+=$yes;
        $votes[$from][$key][1]+=$no;
    }
    foreach($votes as $from=>$groups)foreach($groups as $key=>[$yes,$no]){
        $scores[$from][$key]=(int)round(100*($yes+1)/($yes+$no+2));
    }
    return $scores;
}

final class Vp3ManagementRulesV1
{
    private const ORDER=['circular'=>0,'spending'=>1,'neglected'=>2,'stalled'=>3,'isolated'=>4,'high_activity'=>5];
    private array $roles=[],$items=[],$guards=[],$latest=[],$reviews=[],$jobs=[],$edges=[],$scores=[],$pending=[],$cycles=[];

    public function __construct(array $loop,array $events,private array $metrics,array $learning,private int $now)
    {
        foreach($loop['roles'] as $id=>$row){
            if(($id==='ob1'||isset(VP3_LOOP_LINKS_V1[$id]))&&($metrics['roles'][$id]['eligible']??false)===true)
                $this->roles[$id]=$row;
        }
        foreach($loop['exchanges']??[] as $x){
            if(empty($x['completed']))$this->pending[$x['from']][$x['to']]=true;
        }
        foreach($events as $e){
            $id=$e['id'];
            if(!isset($this->roles[$e['role']])||!self::valid($id)||$e['at']>$now||$e['at']<1
                ||(isset($e['from'])&&!isset($this->roles[$e['from']]))
                ||(!empty($e['contributors'])&&array_diff($e['contributors'],array_keys($this->roles)))
                ||($this->items[$id]['at']??0)>$e['at'])continue;
            $this->items[$id]=$e;
        }
        // Keep a separate guard for each task. A paused item must never
        // block a second, independent assignment for the same specialist.
        foreach($this->items as $id=>$e){
            $role=$e['role'];$kind=$e['kind'];$status=$e['status']??'';
            if($kind==='assignment'&&self::valid($e['source']??null))
                $this->jobs[$role][$e['source']][$id]=true;
            if($kind==='review')$this->reviews[$role][$id]=$e;
            if($kind==='finding'&&($this->latest[$role]['at']??0)<$e['at'])$this->latest[$role]=$e;
            if($kind==='handoff'&&isset($e['from'])&&($this->edges[$e['from']][$role]['start']??0)<($e['start']??$e['at']))
                $this->edges[$e['from']][$role]=['start'=>$e['start']??$e['at'],'id'=>$id];
            if(!isset($e['parent']))continue;
            if(in_array($kind,['progress','outcome'],true)
                ||($kind==='decision'&&in_array($status,['held','declined','deferred'],true))
                ||($kind==='feedback'&&in_array($status,['declined','dismissed','deferred','performed'],true))){
                $this->guards[$e['parent']]=true;
                $decision=$this->items[$e['parent']]??null;
                if(($decision['kind']??null)==='decision'&&isset($decision['parent']))$this->guards[$decision['parent']]=true;
            }
        }
        // A consultation must not immediately reopen a cycle the same pass
        // is breaking. New revisions on that edge remain eligible.
        $this->cycles=$loop['failed_routes']??[];
        foreach($loop['management']['guards']??[] as $g){
            if($g['action']==='break_cycle'&&$g['until']>$now)$this->cycles[$g['role']][$g['peer']][$g['source']]=true;
        }
        foreach($metrics['warnings'] as $w){
            if($w['code']!=='circular')continue;
            foreach($w['ids'] as $id){
                $x=$this->items[$id]??null;
                if(isset($x['from'],$x['source']))$this->cycles[$x['from']][$x['role']][$x['source']]=true;
            }
        }
        $this->scores=vp3_mgmt_scores_v1($learning);
    }

    private static function valid(mixed $key):bool
    {
        return is_string($key)&&preg_match('/^[a-f0-9]{24}$/D',$key)===1;
    }

    private function score(string $from,string $key):int
    {
        return $this->scores[$from][$key]??50;
    }

    private function available(string $role):bool
    {
        return in_array($this->roles[$role]['coverage']??'', ['ready','limited','queue_only'],true);
    }

    /** A score can reorder approved routes. It cannot invent a new one. */
    private function partner(string $role,?string $source=null):?string
    {
        $rank=[];
        foreach(VP3_LOOP_LINKS_V1[$role]??[] as $to=>$_){
            $row=$this->roles[$to]??null;
            if(!$this->available($to)||isset($this->pending[$role][$to])||isset($this->cycles[$role][$to][$source]))continue;
            if(!empty($row['running'])||(!empty($row['paused'])&&empty($row['waiting'])&&empty($row['found'])))continue;
            $rank[$to]=[(int)($row['coverage']!=='ready'),-$this->score($role,$to),
                (int)($row['inbox']??0)+(int)($row['waiting']??0),count($rank)];
        }
        asort($rank);
        return array_key_first($rank);
    }

    /** A role-level stall warning can be informative in DDD. To intervene,
     * the reviews must identify the actual task or a unique source revision. */
    private function taskReviews(array $job):array
    {
        $role=$job['role'];$matches=[];$revision=$job['source']??'';
        $unique=count($this->jobs[$role][$revision]??[])===1;
        foreach($this->reviews[$role]??[] as $id=>$r){
            if($r['at']<=($job['start']??$job['at']))continue;
            if(isset($r['parent'])?$r['parent']===$job['id']:($unique&&($r['source']??'')===$revision))
                $matches[$id]=$r['at'];
        }
        arsort($matches);
        return array_keys($matches);
    }

    private static function plan(array $item,string $code,string $action,string $why,string $next,array $ids=[],?string $peer=null):array
    {
        $role=$action==='break_cycle'?$item['from']:$item['role'];
        $target=$item['id'];
        $ids=array_slice(array_values(array_unique([$target,...$ids])),0,12);
        return compact('role','code','action','peer','target','ids','why','next');
    }

    private function work(array $items,string $code):array
    {
        $stalled=$code==='stalled';$plans=[];
        $age=$this->metrics['thresholds'][$stalled?'stalled_seconds':'watch_seconds'];
        foreach($items as $job){
            $role=$job['role'];
            if($job['kind']!=='assignment'||empty($job['active'])||empty($job['run'])||isset($this->guards[$job['id']])
                ||!in_array($job['status']??'',['queued','interrupted'],true)||!$this->available($role)
                ||($job['start']??$job['at'])>$this->now-$age)continue;
            if($stalled){
                $ids=$this->taskReviews($job);
                if(count($ids)<$this->metrics['thresholds']['reviews'])continue;
                $peer=$this->partner($role);
                $plans[]=self::plan($job,$code,'recover',count($ids).' reviews of this work show no linked progress.',
                    $peer?'If independent evidence is available, ask a second specialist to verify the blocker.':'Recheck the dependency and permissions on this task.',$ids,$peer);
            }else{
                $plans[]=self::plan($job,$code,'inspect','Frequent checks have produced no verified progress on this outstanding work.',
                    'Prioritize a fresh source check for the outstanding task.',array_keys(array_filter($items,static fn($e)=>$e['kind']==='check')));
            }
        }
        return $plans;
    }

    private function spending(array $items):array
    {
        // Five calls across five unrelated projects do not justify blocking
        // any one of them. Guard only repeated use of an exact revision.
        $groups=$plans=[];
        foreach($items as $id=>$usage){
            if($usage['kind']!=='usage'||(empty($usage['measured'])&&!isset($usage['value'])))continue;
            $job=$this->items[$usage['parent']??'']??null;
            if(($job['kind']??null)!=='assignment'||$job['role']!==$usage['role']||empty($job['run'])
                ||$job['run']!==($usage['run']??null)||isset($this->guards[$job['id']])
                ||!in_array($job['status']??'',['failed','no_action','interrupted','queued','completed'],true)
                ||!self::valid($job['source']??null))continue;
            $key=$job['objective']??$job['source'];
            $groups[$key]['ids'][]=$id;
            $groups[$key]['calls']=($groups[$key]['calls']??0)+(int)($usage['count']??1);
            if(($groups[$key]['job']['at']??0)<$job['at'])$groups[$key]['job']=$job;
        }
        foreach($groups as $g){
            if($g['calls']<2)continue;
            $plans[]=self::plan($g['job'],'spending','limit_retry','Repeated model calls on this revision have no linked progress.',
                'Limit automatic retries for the same evidence and keep fresh work eligible.',$g['ids']);
        }
        return $plans;
    }

    private function proposals(array $warning):array
    {
        $role=$warning['role'];$code=$warning['code'];
        $items=[];
        foreach($warning['ids'] as $id){
            $item=$this->items[$id]??null;
            if($item&&($item['role']===$role||$code==='circular'))$items[$id]=$item;
        }
        if(!$items)return [];
        uasort($items,static fn($a,$b)=>[$b['at'],$b['id']]<=>[$a['at'],$a['id']]);
        $plans=[];
        switch($code){
            case 'high_activity':
            case 'stalled':
                $plans=$this->work($items,$code);
                $why=$code==='stalled'?'The reviews do not confirm a currently actionable task and its exact identity.'
                    :'No eligible outstanding assignment could be confirmed for these checks.';
                break;
            case 'spending':
                $plans=$this->spending($items);
                $why='The measured calls could not be attributed to repeated work on an eligible revision.';
                break;
            case 'neglected':
                foreach($items as $id=>$item){
                    if($item['kind']!=='opportunity'||($item['status']??'')!=='open'||isset($this->guards[$id])
                        ||empty($item['active'])||!self::valid($item['source']??null)
                        ||!in_array($item['priority']??'',['high','urgent','critical'],true)
                        ||!$this->available($role)||($item['start']??$item['at'])>$this->now-$this->metrics['thresholds']['opportunity_seconds'])continue;
                    $plans[]=self::plan($item,$code,'assign','A high-priority opportunity has no confirmed follow-up.',
                        'Assign a private follow-up to the responsible specialist and check the outcome.');
                }
                $why='The opportunity is held or its current availability cannot be verified.';
                break;
            case 'isolated':
                $source=$this->latest[$role]??null;
                $peer=$this->partner($role,$source['source']??null);
                if($source&&isset($items[$source['id']])&&self::valid($source['source']??null)&&$this->available($role)&&$peer
                    &&(($source['status']??'')==='verified_report'||($this->roles[$role]['found']??0)>0)){
                    $plans[]=self::plan($source,$code,'consult','Several findings have no recorded use by another specialist.',
                        vp3_loop_purpose_v1($role,$peer),array_keys($items),$peer);
                }
                $why='A current finding and an available independent specialist are both required.';
                break;
            case 'circular':
                foreach($items as $item){
                    $to=$item['role'];$from=$item['from']??null;
                    if($item['kind']!=='handoff'||($item['status']??'')!=='unchanged'||!isset(VP3_LOOP_LINKS_V1[$from][$to])
                        ||($this->edges[$from][$to]['id']??null)!==$item['id']||!self::valid($item['source']??null))continue;
                    $plans[]=self::plan($item,$code,'break_cycle','The same evidence returned through an unchanged chain of checks.',
                        'Skip another identical handoff on this route until the evidence changes.',array_keys($items),$to);
                    break;
                }
                $why='The last repeated handoff is no longer current or eligible.';
                break;
            default:return [];
        }
        if(!$plans){
            foreach($items as $item){
                if($item['role']!==$role||$item['kind']==='check'||$item['kind']==='review')continue;
                return [self::plan($item,$code,'observe',$why,'Wait for verifiable evidence and continue unrelated work.',array_keys($items))];
            }
        }
        return $plans;
    }

    private function review(string $role,array $plans):array
    {
        $r=$this->roles[$role];$m=$this->metrics['roles'][$role];$at=$this->now;
        $plan=$plans[$role]??null;
        $summary=$m['advanced'].($m['advanced']===1?' task advanced. ':' tasks advanced. ')
            .$m['completed'].($m['completed']===1?' verified result. ':' verified results. ')
            .$m['contributions'].($m['contributions']===1?' contribution to another result.':' contributions to other results.');
        $peer=null;
        $ids=array_merge($m['ids']['completed']??[],$m['ids']['advanced']??[],$m['ids']['contributions']??[],
            $m['ids']['findings']??[],$m['ids']['open']??[],$m['ids']['checks']??[]);
        if($role==='ob1'){
            $ob=$this->metrics['ob1'];
            $summary="Reviewed {$ob['reviewed']} of {$ob['eligible']} eligible specialists.";
            $summary.=$ob['assigned']?" Linked results on {$ob['followed']} of {$ob['assigned']} new assignments.":' No new assignments recorded.';
            $ids=array_merge($ob['ids']['waiting']??[],$ob['ids']['followed']??[],$ob['ids']['reviewed']??[],$ids);
        }
        if($plan&&($plan['action']!=='observe'||$role==='ob1')){
            $state=$plan['action'];$why=$plan['why'];$next=$plan['next'];$peer=$plan['peer'];$ids=$plan['ids'];
        }elseif($role==='ob1'){
            $state='coordinate';
            $why=$ob['waiting'].($ob['waiting']===1?' specialist has':' specialists have').' findings newer than the last recorded review.';
            $next=$ob['waiting']?'Review the outstanding evidence before assigning more work.':
                'Check for unverified outcomes and unresolved disagreements at the next review.';
        }elseif(!$this->available($role)){
            $state='blocked';$why='Current source access is unavailable or has not yet been checked.';
            $next='Check access on the next authorized pass. Keep unrelated work moving.';
        }elseif(!empty($r['expired'])){
            $state='verify';$why='A work lease expired without a verified result.';
            $next='Check for a late result and verify ownership before retrying.';
        }elseif(!empty($r['waiting'])){
            $state='advance';$why='An assignment is waiting.';
            if(!empty($r['paused']))$why.=' Separate paused work remains on hold.';
            $next='Check the next eligible task for missing inputs and dependencies.';
            $peer=$this->partner($role);
        }elseif(!empty($r['inbox'])){
            $state='compare';$why='Another specialist requested a check.';
            $next='Compare the request with independently available evidence before sharing a conclusion.';
        }elseif($plan){
            $state='observe';$why=$plan['why'];$next=$plan['next'];$ids=$plan['ids'];
        }elseif(!empty($r['running'])){
            $state='monitor';$why='Work is already in progress.';
            $next='Verify its output when ready and continue independent checks.';
        }elseif(($r['coverage']??'')!=='ready'){
            $state='verify';$why='Only part of the source is available.';
            $next='Resume at the last verified point on the next permitted read.';
        }elseif(!empty($r['found'])&&($peer=$this->partner($role))!==null){
            $state='compare';$why='The current source contains findings for an independent check.';
            $next=vp3_loop_purpose_v1($role,$peer);
        }elseif(!empty($r['paused'])){
            $state='observe';$why='There is work on hold.';
            $next='Respect the hold and continue checking for independent work.';
        }else{
            $state='watch';$why='There is no confirmed blocker to act on.';
            $next='Watch for a changed input, a new assignment or a request from another specialist.';
        }
        if($peer&&$state!=='break_cycle'){
            $score=$this->scores[$role][$peer]??null;
            $why.=$score!==null?' The prior results for this pairing scored '.$score.' out of 100.':' This check matches the specialist’s responsibilities.';
        }
        $ids=array_slice(array_values(array_unique(array_filter($ids,fn($id)=>isset($this->items[$id])))),0,12);
        return compact('role','at','state','summary','next','peer','ids','why');
    }

    public function evaluate():array
    {
        $ranked=$best=$reviews=$plans=[];
        foreach($this->metrics['warnings'] as $warning){
            if(!isset($this->roles['ob1'],$this->roles[$warning['role']]))continue;
            foreach($this->proposals($warning) as $plan){
                $target=$plan['target'];$item=$this->items[$target];
                $score=$this->score($plan['role'],$plan['peer']??'action:'.$plan['action']);
                $rank=[$plan['action']==='observe',self::ORDER[$plan['code']],-$score,$item['start']??$item['at'],$target];
                // One task can surface in both inactivity and stall reports.
                // Prefer an actionable, exact recovery over another inspection.
                $key=$plan['code']==='spending'?'spending:'.$target:$target;
                if(!isset($ranked[$key])||$rank<$ranked[$key][0])$ranked[$key]=[$rank,$plan];
            }
        }
        asort($ranked);
        foreach($ranked as [,$plan]){
            $best[$plan['role']]??=$plan;
            $plans[]=$plan;
        }
        foreach($this->roles as $role=>$_)$reviews[$role]=$this->review($role,$best);
        return compact('reviews','plans');
    }
}
