<?php
declare(strict_types=1);

/**
 * A projection of authorized receipts. This class has no database, timer,
 * delivery or model dependencies. Only the caller can authorize a scope.
 * The window is inclusive. Earlier open work is retained as context only.
 */
function vp3_prod_metrics_v1(array $events,array $roles,int $since,int $now,array $coverage):array
{
    return (new Vp3ProductivityMetricsV1($roles,$since,$now,$coverage))->report($events);
}

final class Vp3ProductivityMetricsV1
{
    // Small, conservative defaults. All thresholds and durations accompany
    // every report. No inference is based on a per-token price estimate.
    private const RULES=['checks'=>120,'watch_seconds'=>1800,'findings'=>3,'unused_seconds'=>3600,
        'legs'=>3,'calls'=>5,'tokens'=>20000,'cost_micros'=>500000,
        'opportunity_seconds'=>3600,'reviews'=>3,'stalled_seconds'=>3600];
    private const COUNTERS=['checks','inspections','findings','shared','received','reviews','validated_decisions','opportunities',
        'advanced','completed','outputs','collaborations','changed','qualified','dissent','resolved','creative',
        'engagement','accepted','declined','useful','unhelpful','posts','calls','measured','tokens','cost_micros',
        'open','blocked','contributions','priced'];
    private const OPEN=['queued','approved','running','executing','paused','interrupted','blocked','awaiting_review','retry'];
    private const WAIT=['paused','awaiting_review'];
    private const METRIC_REFS=12;
    private const EVENT_LIMIT=300;
    private array $rules=self::RULES;
    private array $team,$ob1,$growth,$roles=[],$eligible=[],$warnings=[],$events=[];
    private array $starts=[],$lastReviews=[],$latestFinding=[],$mature=[],$engaged=[],$newSources=[],$reuse=[],
        $links=[],$failed=[],$consumed=[],$progress=[],$disputes=[],$advisors=[],$inFlight=[],$active=[],
        $work=[],$reviewTimes=[],$guards=[],$seenTasks=[],$openReviews=[],$revisionWork=[],$performed=[];
    private bool $gaps,$ownerGap,$usageGap,$proofGap;
    private array $uncertain=[];
    private int $first;

    public function __construct(array $labels,private int $since,private int $now,array $coverage)
    {
        // Optional server-side overrides are restricted to positive integers.
        foreach(self::RULES as $key=>$default){
            $value=$coverage['thresholds'][$key]??null;
            if(is_int($value)&&$value>0&&$value<=1000000000)$this->rules[$key]=$value;
        }
        $this->rules['legs']=max(3,$this->rules['legs']);
        $this->team=['ids'=>[]]+array_fill_keys(self::COUNTERS,0);
        $this->eligible=array_intersect_key($labels,array_fill_keys($coverage['eligible']??[],true));
        $this->first=max($since,(int)($coverage['since']??0));
        // An incomplete owner board affects opportunity state. Metering
        // gaps affect spending. Neither invalidates verified workflow and
        // exchange history. Unknown gaps fail closed for all warnings.
        $issues=$coverage['issues']??[];
        $owner=['owner_limit','owner_history','owner_evidence'];
        $usage=['usage_limit','usage_history','usage_data'];
        $this->ownerGap=(bool)array_intersect($issues,$owner);
        $this->usageGap=(bool)array_intersect($issues,$usage);
        $this->proofGap=in_array('workflow_proof',$issues,true);
        if(in_array('image_history',$issues,true))$this->uncertain['image-generator']=true;
        $this->gaps=(!$issues&&!empty($coverage['partial']))
            ||(bool)array_diff($issues,$owner,$usage,['post_history','image_history','workflow_proof']);
        $this->ob1=['eligible'=>count($this->eligible)-(int)isset($this->eligible['ob1']),'ids'=>[]]+
            array_fill_keys(['reviewed','waiting','opportunities','converted','cross_assignments','disagreements',
                'stalled','recovered','assigned','followed'],0);
        $this->growth=['ids'=>[]]+array_fill_keys(['new_sources','reused_sources','connections','decisions_changed',
            'qualified','conflicts','reopened','repeated_failures'],0);
        foreach($labels as $key=>$name){
            $this->roles[$key]=['label'=>$name,'eligible'=>isset($this->eligible[$key]),'last'=>0]+$this->team;
        }
    }

    private static function add(array &$row,string $key,string $id,int $n=1):void
    {
        if($n<=0)return;
        $row[$key]+=$n;
        $row['ids'][$key][]=$id;
        if(count($row['ids'][$key])>self::METRIC_REFS)array_shift($row['ids'][$key]);
    }

    private function count(string $key,string $role,string $id,int $n=1):void
    {
        self::add($this->team,$key,$id,$n);
        self::add($this->roles[$role],$key,$id,$n);
    }

    private static function pct(int $part,int $whole):?float
    {
        return $whole>0?round(100*$part/$whole,1):null;
    }

    private static function open(array $event):bool
    {
        return match($event['kind']){
            'assignment'=>in_array($event['status']??'',self::OPEN,true),
            'opportunity'=>($event['status']??'')==='open',
            default=>false,
        };
    }

    private function load(array $records):void
    {
        foreach($records as $event){
            $id=$event['id']??'';
            $at=$event['at']??0;
            if(!is_string($id)||!preg_match('/^[0-9a-f]{24}$/D',$id)||!isset($this->eligible[$event['role']??''])
                ||!is_int($at)||$at<=0||$at>$this->now||!isset($event['kind']))continue;
            if(isset($event['from'])&&(!isset($this->eligible[$event['from']])||$event['from']===$event['role']))continue;
            if(isset($this->events[$id])&&$this->events[$id]['at']>$at)continue;
            if(isset($event['contributors'])){
                $event['contributors']=array_values(array_intersect(array_keys($this->eligible),$event['contributors']));
            }
            // A later closed state supersedes an older open backlog entry.
            unset($event['backlog']);
            if($at<$this->since)$event['backlog']=true;
            $this->events[$id]=$event;
        }
        $missingProof=false;
        foreach($this->events as $id=>$e){
            if(!empty($e['backlog'])&&!self::open($e))unset($this->events[$id]);
            elseif($e['kind']==='assignment'&&($e['status']??'')==='unverified'){
                $this->uncertain[$e['role']]=true;
                $missingProof=true;
            }
        }
        // Restrict an unverified workflow to its known role. With no
        // matching record the affected role cannot be determined safely.
        if($this->proofGap&&!$missingProof)$this->gaps=true;
        uasort($this->events,static fn($a,$b)=>($a['at']<=>$b['at'])?:strcmp($a['id'],$b['id']));
    }

    /** Aggregate evidence in timestamp order. Only a verified outcome can be
     * counted as a completion. A workflow state or a sent post alone cannot. */
    private function collect(array $e):void
    {
        $r=$e['role'];$id=$e['id'];$kind=$e['kind'];$at=$e['at'];$status=$e['status']??'';
        $from=$e['from']??null;$parent=$e['parent']??null;$source=$e['source']??null;
        $start=min($at,(int)($e['start']??0)>0?(int)$e['start']:$at);
        $n=max(0,(int)($e['count']??1));
        if($kind==='assignment'&&self::open($e)){
            $this->count('open',$r,$id);
            if(in_array($status,['paused','interrupted','blocked','awaiting_review'],true))$this->count('blocked',$r,$id);
            if(!in_array($status,self::WAIT,true))$this->active[$r][$id]=$start;
            if(in_array($status,['running','executing'],true))$this->inFlight[$r]=true;
        }
        if(isset($e['backlog']))return;
        $this->roles[$r]['last']=$at;
        if($from!==null)$this->roles[$from]['last']=$at;
        if($parent!==null)$this->consumed[$parent][$kind][$id]=true;
        if($kind==='review'||$kind==='assignment'||$kind==='comparison'||$kind==='outcome'||$kind==='progress'){
            foreach(['source','project'] as $field){
                if(empty($e[$field]))continue;
                $key=$field.':'.$e[$field];
                if($kind==='review'){
                    // The newest receipts give the same threshold result
                    // as an unbounded scan for every task in a busy project.
                    $this->reviewTimes[$r][$key][$id]=$at;
                    if(count($this->reviewTimes[$r][$key])>max(self::METRIC_REFS,$this->rules['reviews'])){
                        unset($this->reviewTimes[$r][$key][array_key_first($this->reviewTimes[$r][$key])]);
                    }
                }
                if($kind==='outcome'||$kind==='progress')$this->progress[$key]=$at;
                if($kind==='assignment'){
                    $this->work[$key]=max($this->work[$key]??0,$start);
                    if($field==='source'&&$start>($this->revisionWork[$r][$source][0]??0)){
                        $this->revisionWork[$r][$source]=[$start,$id];
                    }
                }
            }
        }
        if($source&&in_array($kind,['review','assignment','comparison','progress','outcome'],true)){
            $this->reuse[$source][$id]=$at;
        }
        switch($kind){
            case 'check':$this->count('checks',$r,$id,$n);break;
            case 'inspection':$this->count('inspections',$r,$id,$n);break;
            case 'post':$this->count('posts',$r,$id);break;
            case 'decision':
                if(in_array($status,['held','deferred','declined'],true)&&$parent)$this->guards[$parent]=true;
                break;
            case 'finding':
                if($source){
                    if(isset($this->newSources[$source]))break;
                    $this->newSources[$source]=$at;
                    self::add($this->growth,'new_sources',$id);
                }
                $this->count('findings',$r,$id);
                $this->latestFinding[$r]=$id;
                if($at<=$this->now-$this->rules['unused_seconds'])$this->mature[$r][]=$id;
                break;
            case 'review':
                if($r==='ob1')break;
                $this->count('reviews',$r,$id);
                if(($e['validated']??null)===true){
                    $this->count('validated_decisions',$r,$id);
                    if(isset($this->roles['ob1'],$this->eligible['ob1']))self::add($this->roles['ob1'],'validated_decisions',$id);
                }
                if(isset($this->roles['ob1'])&&isset($this->eligible['ob1'])){
                    self::add($this->roles['ob1'],'reviews',$id);
                    $this->roles['ob1']['last']=$at;
                }
                if(!isset($this->lastReviews[$r]))self::add($this->ob1,'reviewed',$id);
                $this->lastReviews[$r]=$at;
                if(($e['count']??0)>0)$this->openReviews[$r][$id]=$at;
                break;
            case 'handoff':
                if(!$from)break;
                if($start>=$this->since)$this->count('shared',$from,$id);
                if(isset($e['received'])?$e['received']>=$this->since:
                    !in_array($status,['','pending','withdrawn','expired'],true))$this->count('received',$r,$id);
                if($r==='ob1'||$from==='ob1')break;
                if(in_array($status,['received','changed','unchanged','partial'],true)){
                    $this->connect($from,$r,$id);
                    // A changed peer scan alone cannot prove use of the sender’s finding.
                }
                break;
            case 'comparison':
                if(!$from||!in_array($status,['changed','qualified','dissent'],true))break;
                if($status==='changed'&&(!isset($e['next'],$e['original'])||$e['next']===$e['original']))break;
                $this->count($status,$r,$id);
                self::add($this->growth,['changed'=>'decisions_changed','qualified'=>'qualified','dissent'=>'conflicts'][$status],$id);
                if($status==='dissent')$this->disputes[$id]=$e;
                $this->engaged[$from]=true;
                if($r!=='ob1'&&$from!=='ob1')$this->connect($from,$r,$id);
                if($parent&&$from!=='ob1'&&$r!=='ob1'&&isset($e['advised_child'],$e['source']))
                    $this->advisors[$parent][$r][$e['advised_child']]=$e['source'];
                break;
            case 'assignment':
                if($status==='failed'&&isset($e['project'])){
                    $key=$r.':'.$e['project'];
                    if(isset($this->failed[$key]))self::add($this->growth,'repeated_failures',$id);
                    $this->failed[$key]=$id;
                }
                if($start>=$this->since)$this->starts[$id]=$start;
                break;
            case 'opportunity':
                if($start>=$this->since){
                    $this->count('opportunities',$r,$id);
                    self::add($this->ob1,'opportunities',$id);
                }
                break;
            case 'feedback':
                $this->count('engagement',$r,$id);
                if(in_array($status,['accepted','declined','useful','unhelpful'],true))$this->count($status,$r,$id);
                if($parent&&$status==='performed')$this->performed[$parent]=$id;
                if($parent&&in_array($status,['declined','dismissed','deferred','performed'],true))$this->guards[$parent]=true;
                break;
            case 'usage':
                $measured=min($n,max(0,(int)($e['measured']??0)));
                $this->count('calls',$r,$id,$n);
                $this->count('measured',$r,$id,$measured);
                if($measured>0)$this->count('tokens',$r,$id,(int)($e['tokens']??0));
                if(isset($e['value'])){
                    $this->count('priced',$r,$id,$n);
                    $this->count('cost_micros',$r,$id,(int)$e['value']);
                }
                break;
            case 'progress':
            case 'outcome':
                $task=$parent??$id;
                if(!isset($this->seenTasks[$r][$task])){
                    $this->seenTasks[$r][$task]=true;
                    $this->count('advanced',$r,$id);
                }
                if(in_array($status,['resolved','recovered'],true))$this->count('resolved',$r,$id);
                if(in_array($status,['reopened','recovered','resumed'],true)){
                    self::add($this->growth,'reopened',$id);
                    self::add($this->ob1,'recovered',$id);
                }
                if($kind!=='outcome')break;
                $this->count('completed',$r,$id);
                $this->count('outputs',$r,$id);
                if(in_array($status,['image','canvas','draft','document','music','video','audio','design'],true))$this->count('creative',$r,$id);
                // Coordination is tracked by OB1 assigned/followed. Count
                // only another actual specialist as a peer contributor.
                $peers=$r==='ob1'?[]:array_unique(array_diff($e['contributors']??[],[$r,'ob1']));
                if($peers)$this->count('collaborations',$r,$id);
                foreach($peers as $peer){
                    $this->count('contributions',$peer,$id);
                    $this->roles[$peer]['last']=$at;
                    $this->engaged[$peer]=true;
                }
                break;
        }
    }

    private function connect(string $from,string $to,string $id):void
    {
        $edge=$from.'/'.$to;
        if(!isset($this->links[$edge]))self::add($this->growth,'connections',$id);
        $this->links[$edge]=true;
    }

    private function warn(string $code,string $level,string $role,string $title,string $why,string $next,array $ids):void
    {
        // One current alert per condition and role, even when several aged
        // projects contribute. Preserve representative receipts for inspection.
        $ids=array_values(array_unique(array_filter($ids,fn($id)=>isset($this->events[$id]))));
        if(!$ids)return;
        $ids=array_slice($ids,0,self::METRIC_REFS);
        $at=max(array_map(fn($id)=>$this->events[$id]['at'],$ids));
        $this->warnings[]=compact('code','level','role','title','why','next','ids','at');
    }

    /** A rejected assignment, a wait for owner consent and a successful
     * workflow without a matching result are all different dispositions. */
    private function management():void
    {
        $aged=[];$stalled=[];$r=$this->rules;
        // Revisions seen only in work receipts may still be reused. A
        // task and its own result represent a single use of that version.
        foreach($this->reuse as $source=>$uses){
            $prior=null;
            foreach($uses as $id=>$at){
                $e=$this->events[$id];
                $key=$e['parent']??$id;
                if(in_array($e['kind'],['progress','outcome'],true))$key=$this->events[$key]['parent']??$key;
                if(($this->newSources[$source]??PHP_INT_MAX)<=$at||($prior!==null&&$prior!==$key)){
                    self::add($this->growth,'reused_sources',$id);
                    break;
                }
                $prior=$key;
            }
        }
        foreach($this->latestFinding as $role=>$id){
            if($role!=='ob1'&&$this->events[$id]['at']>($this->lastReviews[$role]??0))
                self::add($this->ob1,'waiting',$id);
        }
        foreach($this->disputes as $id=>$event){
            if(!empty($this->consumed[$id]['outcome']))continue;
            self::add($this->ob1,'disagreements',$id);
        }
        foreach($this->events as $id=>$e){
            $role=$e['role'];$state=$e['status']??'';
            $start=($e['start']??0)>0?min($e['at'],$e['start']):$e['at'];
            if($e['kind']==='opportunity'){
                $proof=$this->performed[$id]??array_key_first($this->consumed[$id]['assignment']??[])
                    ??array_key_first($this->consumed[$id]['outcome']??[]);
                // A later assignment for the same specialist and exact
                // primary revision shows work on the opportunity. It does
                // not establish causation, so it cannot join a replay.
                [$assignedAt,$job]=$this->revisionWork[$role][$e['source']??'']??[0,null];
                if($assignedAt>$start)$proof??=$job;
                foreach(['project','source'] as $field){
                    if(empty($e[$field]))continue;
                    // Same project is enough to suspend a neglect warning.
                    // It is never enough to award conversion credit.
                    if(($this->work[$field.':'.$e[$field]]??0)>=$start)$this->guards[$id]=true;
                }
                if($state==='assigned'||$proof){
                    if($start>=$this->since){
                        if($proof)$this->ob1['ids']['converted'][]=$proof;
                        self::add($this->ob1,'converted',$id);
                        $this->ob1['ids']['converted']=array_slice($this->ob1['ids']['converted'],-self::METRIC_REFS);
                    }
                }elseif(!$this->gaps&&!$this->ownerGap&&!isset($this->uncertain[$role])&&$state==='open'&&!isset($this->guards[$id])
                    &&in_array($e['priority']??'',['high','urgent','critical'],true)
                    &&$start<=$this->now-$r['opportunity_seconds']){
                    $aged[$role][$id]=$start;
                }
                continue;
            }
            if($e['kind']!=='assignment')continue;
            $parent=$e['parent']??null;
            if(isset($this->starts[$id],$this->events[$parent])){
                $plan=$this->events[$parent];
                if($plan['role']===$role&&$plan['kind']==='review'&&($plan['status']??'')==='queued'){
                    self::add($this->ob1,'assigned',$id);
                    if(isset($e['source'],$e['run'])&&($this->advisors[$parent][$role][$e['run']]??null)===$e['source'])
                        self::add($this->ob1,'cross_assignments',$id);
                    if(!empty($this->consumed[$id]['outcome']))self::add($this->ob1,'followed',$id);
                }
            }
            if($this->gaps||isset($this->uncertain[$role])||!isset($this->active[$role][$id])||isset($this->guards[$id])
                ||$this->now-$start<$r['stalled_seconds']||in_array($state,['running','executing'],true)
                ||!empty($this->consumed[$id]['outcome'])||!empty($this->consumed[$id]['progress']))continue;
            // A different assignment may share both a source and project.
            // Only consumption by this exact parent clears its own wait.
            $reviews=[];
            foreach(['project','source'] as $field){
                if(empty($e[$field]))continue;
                $key=$field.':'.$e[$field];
                $reviews+=$this->reviewTimes[$role][$key]??[];

            }

            $reviews=array_filter($reviews,static fn($at)=>$at>$start);
            foreach($this->consumed[$id]['review']??[] as $k=>$_){
                $at=$this->events[$k]['at'];
                if($at>$start)$reviews[$k]=$at;
            }
            // Receipts without a task identity can support a role-level
            // warning only if there is one outstanding assignment, at least
            // three reviews confirming open work and no role-level progress.
            $direct=count($reviews)>=$r['reviews'];
            if(!$direct&&count($this->active[$role])===1&&!$this->roles[$role]['advanced']){
                $reviews+=array_filter($this->openReviews[$role]??[],static fn($at)=>$at>$start);
            }
            if(count($reviews)<$r['reviews'])continue;
            self::add($this->ob1,'stalled',$id);
            $stalled[$role][$id]=[$start,array_keys($reviews),$direct];
        }
        foreach($aged as $role=>$items){
            asort($items);
            $n=count($items);$minutes=intdiv($this->now-min($items),60);
            $this->warn('neglected','high',$role,'Neglected opportunity',
                ($n===1?'One high-priority opportunity remains open':"$n high-priority opportunities remain open").
                " without a linked assignment. The oldest has waited $minutes minutes.",
                'Check the decision, assign a next step or defer it explicitly.',array_keys($items));
        }
        foreach($stalled as $role=>$items){
            asort($items);
            [$oldest,$ids,$direct]=reset($items);
            $minutes=intdiv($this->now-$oldest,60);$n=count($ids);
            $reason=$direct?"At least $n later reviews of the same work have no linked progress."
                :"OB1 reviewed this specialist’s open work $n times. No advancement was recorded. The reviews lack task IDs.";
            $this->warn('stalled','high',$role,'Stalled project',
                "An open task has waited $minutes minutes. ".$reason,
                'Check the latest blocker and verify that the assigned step can run.',[array_key_first($items),...$ids,...array_keys($items)]);
        }
        foreach(['coverage_pct'=>['reviewed','eligible'],'conversion_pct'=>['converted','opportunities'],
            'follow_pct'=>['followed','assigned']] as $key=>[$n,$d]){
            $this->ob1[$key]=self::pct($this->ob1[$n],$this->ob1[$d]);
            $this->ob1['ids'][$key]=$this->ob1['ids'][$n]??[];
        }
    }

    /** Only flag a chronological return of the same information. A single
     * two-way verification is ordinary collaboration. For mixed revisions
     * require a second full circuit with identical endpoints AND evidence
     * on each leg. A change or a decision breaks the candidate chain. */
    private function cycles():void
    {
        $trail=[];$warned=[];
        foreach($this->events as $id=>$e){
            $to=$e['role'];$from=$e['from']??null;
            if(in_array($e['kind'],['progress','outcome','comparison'],true)){
                unset($trail[$to]);
                if($from)unset($trail[$from]);
                continue;
            }
            if($e['kind']!=='handoff'||!$from||$to==='ob1'||$from==='ob1'||empty($e['source']))continue;
            $status=$e['status']??'';
            if($status==='changed'){
                unset($trail[$from],$trail[$to]);continue;
            }
            if($status!=='unchanged'||isset($this->uncertain[$to])||isset($this->uncertain[$from]))continue;
            $path=$trail[$from]??[];
            if($path&&$this->events[end($path)]['at']>($e['start']??$e['at']))$path=[];
            $path[]=$id;
            $trail[$to]=array_slice($path,-max(6,count($this->eligible)*2));
            $n=count($path);
            if($n<$this->rules['legs']||isset($warned[$to]))continue;
            $steps=array_map(fn($k)=>$this->events[$k],$path);
            $edges=array_map(static fn($step)=>[$step['from'],$step['role'],$step['source']],$steps);
            for($length=2;$length<=$n;$length++){
                if($edges[$n-$length][0]!==$to)continue;
                $last=array_slice($edges,-$length);
                $same=count(array_unique(array_column($last,2)))===1&&$length>=$this->rules['legs'];
                $repeated=2*$length<=$n&&array_slice($edges,-2*$length,$length)===$last;
                if(!$same&&!$repeated)continue;
                $legs=$same?$length:2*$length;
                foreach($last as $edge)$warned[$edge[0]]=true;
                $this->warn('circular','medium',$to,'Circular collaboration',
                    "$legs unchanged handoffs returned to the same specialist with repeated evidence.",
                    'Inspect the handoffs and determine what new evidence would justify another review.',array_slice($path,-$legs));
                break;
            }
        }
    }

    private function risks():void
    {
        if($this->gaps)return;
        $this->cycles();
        $rules=$this->rules;
        foreach($this->roles as $role=>$row){
            if(!$row['eligible']||isset($this->uncertain[$role]))continue;
            $ids=$row['ids'];
            $result=$row['advanced']+$row['contributions']+$row['useful']+$row['changed']+$row['qualified']+
                $row['dissent']+$row['resolved']+$row['accepted'];
            if($role==='ob1')$result+=$this->ob1['assigned']+$this->ob1['reviewed'];
            if(isset($this->mature[$role])&&count($this->mature[$role])>=$rules['findings']
                &&!isset($this->engaged[$role])&&$role!=='ob1'&&$this->ob1['eligible']>1){
                $n=count($this->mature[$role]);$minutes=intdiv($rules['unused_seconds'],60);
                $this->warn('isolated','medium',$role,'Isolated specialist',
                    "$n findings are at least $minutes minutes old with no recorded peer use for this specialist.",
                    'Check whether the intended recipient has relevant source access and an independent task.',
                    array_slice($this->mature[$role],-self::METRIC_REFS));
            }
            if($result||isset($this->inFlight[$role]))continue;
            $work=$this->active[$role]??[];
            if($row['checks']>=$rules['checks']&&$work&&$this->now-max($this->first,min($work))>=$rules['watch_seconds']){
                $n=$row['checks'];$m=count($work);
                $jobs=$m===1?'one outstanding assignment':"$m outstanding assignments";
                $this->warn('high_activity','medium',$role,'High activity, low productivity',
                    "$n rule checks, $jobs and no verified task advancement in this period.",
                    'Review the oldest assignment for a missing dependency or a repeated check.',
                    [...array_slice($ids['checks']??[],-3),...array_keys($work)]);
            }
            if(!$this->usageGap&&(($row['measured']>=$rules['calls']&&$row['tokens']>=$rules['tokens'])
                ||($row['priced']>=$rules['calls']&&$row['cost_micros']>=$rules['cost_micros']))){
                $calls=max($row['measured'],$row['priced']);$tokens=number_format($row['tokens']);
                $cost=$row['cost_micros']?', $'.number_format($row['cost_micros']/1000000,2).' estimated':'';
                $this->warn('spending','high',$role,'Unproductive spending',
                    "$calls measured calls, $tokens recorded tokens$cost and no verified advancement.",
                    'Review the highest-usage attempts before retrying the same work.',
                    array_unique([...array_slice($ids['cost_micros']??[],-6),...array_slice($ids['measured']??[],-6)]));
            }
        }
        usort($this->warnings,static fn($a,$b)=>[$a['level'],-$a['at'],$a['code'],$a['role']]
            <=>[$b['level'],-$b['at'],$b['code'],$b['role']]);
    }

    private static function cost(array &$row,bool $missing):void
    {
        $known=!$missing&&$row['calls']>0&&$row['priced']===$row['calls'];
        $row['cost_known']=$known;
        $row['cost_per_result_micros']=$known&&$row['completed']?round($row['cost_micros']/$row['completed']):null;
        if($row['cost_per_result_micros']!==null)
            $row['ids']['cost_per_result_micros']=[...array_slice($row['ids']['priced']??[],-6),
                ...array_slice($row['ids']['completed']??[],-6)];
    }

    private function brief():array
    {
        $t=$this->team;$o=$this->ob1;
        if(!$this->events)return [['title'=>'No evidence in this period','text'=>'No authorized activity was recorded for this window.','ids'=>[]]];
        $out=[];
        $line=static function(string $title,string $text,array $ids)use(&$out):void{
            $ids=array_slice(array_values(array_unique($ids)),0,self::METRIC_REFS);
            $out[]=compact('title','text','ids');
        };
        $highlights=[];
        foreach($this->roles as $row)if($row['completed'])$highlights[$row['label']]=$row['completed'];
        arsort($highlights);
        $top=[];
        foreach(array_slice($highlights,0,3,true) as $name=>$n)$top[]="$name ($n)";
        $line('Verified work',$t['completed']
            ?"Verified results · {$t['completed']}. Leading contributors · ".implode(', ',$top).'.'
            :"No verified completion recorded. Tasks with confirmed progress · {$t['advanced']}.",
            $t['ids']['completed']??$t['ids']['advanced']??[]);
        $line('What the team learned',"Findings · {$t['findings']}. Opportunities · {$t['opportunities']}. Decisions changed by a peer · {$t['changed']}.",
            [...($t['ids']['changed']??[]),...($t['ids']['opportunities']??[]),...($t['ids']['findings']??[])]);
        $line('How the team worked together',"Results with verified contributors · {$t['collaborations']}. OB1 reviewed {$o['reviewed']} of {$o['eligible']} eligible specialists. Linked assignments with results · {$o['followed']} of {$o['assigned']}.",
            [...($t['ids']['collaborations']??[]),...($o['ids']['followed']??[]),...($o['ids']['reviewed']??[])]);
        if($t['engagement'])$line('Your responses',"Accepted · {$t['accepted']}. Declined · {$t['declined']}. Rated useful · {$t['useful']}. Rated unhelpful · {$t['unhelpful']}.",
            $t['ids']['engagement']??[]);
        $attention=$this->warnings[0]??null;
        $text="Open assignments · {$t['open']}. Blocked or paused · {$t['blocked']}.";
        if($attention)$text.=' '.$this->roles[$attention['role']]['label'].' · '.$attention['title'].'. '.$attention['next'];
        elseif($this->gaps||$this->ownerGap||$this->usageGap)$text.=' Evidence is incomplete. Checks that depend on missing activity are paused.';
        $line('Where to look next',$text,$attention['ids']??$t['ids']['blocked']??$t['ids']['open']??[]);
        return $out;
    }

    /** Keep the full aggregate and a small inspection sample, reserving
     * space for warning receipts, all active roles and their exact parents. */
    private function sample(array $brief):array
    {
        $newest=array_reverse($this->events,true);
        if(count($newest)<=self::EVENT_LIMIT)return $newest;
        $selected=[];
        $add=function(string $id)use(&$selected):void{
            $queue=[$id];
            while($queue&&count($selected)<self::EVENT_LIMIT){
                $id=array_pop($queue);
                if(isset($selected[$id])||!isset($this->events[$id]))continue;
                $e=$selected[$id]=$this->events[$id];
                foreach(['parent','link'] as $k)if(isset($e[$k]))$queue[]=$e[$k];
            }
        };
        foreach($this->warnings as $item)$add($item['ids'][0]);
        $represented=[];
        foreach($newest as $id=>$e)if(!isset($represented[$e['role']])){
            $represented[$e['role']]=true;
            $add($id);
        }
        foreach([...$this->warnings,...$brief] as $item)foreach($item['ids'] as $id)$add($id);
        $groups=[$this->ob1,$this->growth,$this->team,...array_values($this->roles)];
        for($i=1;$i<=self::METRIC_REFS&&count($selected)<self::EVENT_LIMIT;$i++){
            foreach($groups as $group)foreach($group['ids'] as $refs){
                if(count($refs)>=$i)$add($refs[count($refs)-$i]);
            }
        }
        foreach([false,true] as $low)foreach($newest as $id=>$e){
            if(count($selected)>=self::EVENT_LIMIT)break 2;
            if(in_array($e['kind'],['check','inspection','usage','review'],true)===$low)$add($id);
        }
        return array_intersect_key($newest,$selected);
    }

    /** Components use exact receipt references only. A common topic or two
     * events in the same minute cannot create an edge in a replay. */
    private function journeys(array $events):array
    {
        $edges=[];$seen=[];$journeys=[];
        foreach($events as $id=>$e){
            foreach(['parent','link'] as $k)if(isset($events[$e[$k]??''])&&$e[$k]!==$id){
                $edges[$id][]=$e[$k];
                $edges[$e[$k]][]=$id;
            }
        }
        foreach($events as $id=>$e){
            if(isset($seen[$id]))continue;
            if(!isset($edges[$id])&&!in_array($e['kind'],['outcome','handoff','comparison'],true))continue;
            $queue=[$id];$items=[];$people=[];$outcome=false;
            while($queue){
                $current=array_pop($queue);
                if(isset($seen[$current]))continue;
                $seen[$current]=true;
                $item=$events[$current];
                $items[$current]=$item['at'];
                $people[$item['role']]=true;
                if(isset($item['from']))$people[$item['from']]=true;
                if($item['kind']==='review'&&isset($this->eligible['ob1']))$people['ob1']=true;
                foreach($item['contributors']??[] as $person)$people[$person]=true;
                if($item['kind']==='outcome')$outcome=true;
                foreach($edges[$current]??[] as $next)if(!isset($seen[$next]))$queue[]=$next;
            }
            $order=['finding'=>0,'handoff'=>1,'review'=>2,'comparison'=>3,'decision'=>4,'opportunity'=>5,
                'assignment'=>6,'progress'=>7,'outcome'=>8,'post'=>9,'feedback'=>10];
            $ids=array_keys($items);
            usort($ids,static fn($a,$b)=>[$items[$a],$order[$events[$a]['kind']]??11,$a]
                <=>[$items[$b],$order[$events[$b]['kind']]??11,$b]);
            $journeys[]=['id'=>$ids[0],'ids'=>$ids,'roles'=>array_keys($people),'at'=>$e['at'],'outcome'=>$outcome];
        }
        return $journeys;
    }

    public function report(array $records):array
    {
        $this->load($records);
        foreach($this->events as $event)$this->collect($event);
        $this->management();
        $this->risks();
        self::cost($this->team,$this->gaps||$this->usageGap||$this->uncertain);
        foreach($this->roles as $id=>&$role)self::cost($role,$this->gaps||$this->usageGap||isset($this->uncertain[$id]));
        unset($role);
        $brief=$this->brief();
        $sample=$this->sample($brief);
        if(count($sample)<count($this->events)){
            // The client can only inspect returned evidence. Avoid sending
            // thousands of dangling IDs on longer reports.
            $trim=static function(array &$row)use($sample):void{
                foreach($row['ids'] as $k=>$refs){
                    $row['ids'][$k]=array_values(array_filter($refs,static fn($id)=>isset($sample[$id])));
                }
            };
            $trim($this->team);$trim($this->ob1);$trim($this->growth);
            foreach($this->roles as &$row)$trim($row);
            unset($row);
        }
        return ['team'=>$this->team,'roles'=>$this->roles,'ob1'=>$this->ob1,'growth'=>$this->growth,
            'warnings'=>$this->warnings,'thresholds'=>$this->rules,'brief'=>$brief,
            'events'=>array_values($sample),'journeys'=>$this->journeys($sample),
            'truncated'=>count($sample)<count($this->events),'total_events'=>count($this->events)];
    }
}
