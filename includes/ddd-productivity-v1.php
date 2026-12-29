<?php
declare(strict_types=1);

require_once __DIR__.'/agent-loop-v1.php';

// Reuse the private, non-conversational initiative store. Four-hour slots
// rotate in place. 181 slots cover a complete rolling 30 days at any hour.
const VP3_PROD_SLOT_V1=14400;
const VP3_PROD_RING_V1=181;
const VP3_PROD_EVENTS_V1=2400;
const VP3_PROD_READ_LIMIT_V1=12000;

function vp3_prod_id_v1(array $scope,string ...$parts):string
{
    return substr(vp3_role_hash_v3(['productivity.v1',$scope,$parts]),0,24);
}

function vp3_prod_key_v1(int $slot):string
{
    return 'ddd-productivity-v1-'.($slot%VP3_PROD_RING_V1);
}

function vp3_prod_roles_v1():array
{
    return ['ob1'=>'OB1']+array_column(vp3_specialist_catalog_v1(),'label','id');
}

/** Safe, short receipt facts only. Source names, human text, prompts, private
 * identifiers and arbitrary fields never travel in the retained projection. */
function vp3_prod_event_v1(array $row,array $epochs):?array
{
    $role=$row['role']??'';
    $id=$row['id']??'';
    $kind=$row['kind']??'';
    if(!is_string($role)||!isset($epochs[$role])||!is_int($row['at']??null)||$row['at']<=0
        ||!is_string($id)||!preg_match('/^[a-f0-9]{24}$/D',$id)
        ||!in_array($kind,['review','comparison','progress','outcome','feedback','decision','opportunity',
            'assignment','finding','handoff','usage','post'],true))return null;
    $out=compact('id','kind','role')+['at'=>$row['at']];
    if(isset($row['from'])){
        if(!is_string($row['from'])||!isset($epochs[$row['from']]))return null;
        $out['from']=$row['from'];
    }
    if(isset($row['contributors'])){
        if(!is_array($row['contributors']))return null;
        foreach($row['contributors'] as $other)if(!is_string($other)||!isset($epochs[$other]))return null;
        $out['contributors']=array_values(array_unique($row['contributors']));
    }
    foreach(['source','project','link','parent'] as $k){
        if(is_string($row[$k]??null)&&preg_match('/^[a-f0-9]{24}$/D',$row[$k]))$out[$k]=$row[$k];
    }
    foreach(['status','reason','priority','original','next'] as $k){
        if(is_string($row[$k]??null)&&preg_match('/^[a-z][a-z0-9_]{0,60}$/D',$row[$k]))$out[$k]=$row[$k];
    }
    if($kind==='comparison'&&is_int($row['advised_child']??null)&&$row['advised_child']>0)
        $out['advised_child']=$row['advised_child'];
    if($kind==='review'&&is_bool($row['validated']??null))$out['validated']=$row['validated'];
    if($kind==='assignment'&&in_array($row['delivery']??null,['private','pending','withheld'],true))$out['delivery']=$row['delivery'];
    foreach(['start','count','run','message','value','tokens','measured','received','completed','attempts','assessment'] as $k)
        if(is_int($row[$k]??null)&&$row[$k]>=0)$out[$k]=$row[$k];
    if(($row['active']??false)===true)$out['active']=true;
    return $out;
}

function vp3_prod_pack_v1(array $block):string
{
    $payload=json_encode($block,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if(strlen($payload)>3145728)throw new LengthException('Productivity slot capacity reached.');
    if(function_exists('gzdeflate')&&function_exists('gzinflate')){
        $packed=gzdeflate($payload,2);
        if(is_string($packed))return 'z'.base64_encode($packed);
    }
    return 'j'.$payload;
}

function vp3_prod_unpack_v1(string $packed):array
{
    $raw=substr($packed,1);
    if(($packed[0]??'')==='z'){
        $data=base64_decode($raw,true);
        $raw=$data!==false&&function_exists('gzinflate')?@gzinflate($data,3145728):false;
    }elseif(($packed[0]??'')!=='j')$raw=false;
    if(!is_string($raw)||strlen($raw)>3145728)throw new RuntimeException('Productivity history unavailable.');
    return json_decode($raw,true,14,JSON_THROW_ON_ERROR);
}

/** Select by the same per-agent unique key as the native writer. Read small
 * pages newest-first to bound memory even for high-volume 30-day reports. */
function vp3_prod_blocks_v1(PDO $db,array $scope,array $epochs,int $first,int $last,array &$errors):Generator
{
    $first=max(0,$first,$last-VP3_PROD_RING_V1+1);
    for($end=$last;$end>=$first;$end-=5){
        $hashes=[];
        foreach(range($end,max($first,$end-4)) as $slot){
            $hashes[$slot]=vp3_agent_memory_scope_hash_v410($scope[1],
                agent_brain_v122_memory_hash('initiative_sweep',vp3_prod_key_v1($slot)));
        }
        $marks=implode(',',array_fill(0,count($hashes),'?'));
        $q=$db->prepare("SELECT subject,memory_hash,metadata_json FROM agent_memory_items
            WHERE user_id=? AND CAST(COALESCE(user_agent_id,0) AS CHAR)=? AND memory_type='initiative_sweep'
            AND is_active=1 AND memory_hash IN ($marks)");
        $q->execute([$scope[0],(string)$scope[1],...array_values($hashes)]);
        $records=$q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        $ordered=[];
        foreach($records as $item){
            $slot=array_search($item['memory_hash'],$hashes,true);
            if($slot===false||$item['subject']!==vp3_prod_key_v1($slot))continue;
            try{
                $meta=json_decode($item['metadata_json'],true,12,JSON_THROW_ON_ERROR);
                if(($meta['scope']??null)!==$scope||($meta['slot']??null)!==$slot)continue;
                $block=vp3_prod_unpack_v1($meta['history']);
                if(!isset($block['at'],$block['began'],$block['epochs'],$block['events'],$block['minutes'],$block['issues'])
                    ||intdiv($block['at'],VP3_PROD_SLOT_V1)!==$slot)throw new RuntimeException('Invalid slot.');
                // Grant changes affect old results immediately, including the
                // entire joint result if any contributing authority changed.
                $allowed=array_intersect_assoc($epochs,$block['epochs']);
                if(!isset($allowed['ob1']))continue;
                foreach($block['events'] as $id=>$e){
                    $safe=vp3_prod_event_v1($e,$allowed);
                    if(!$safe||$safe['id']!==(string)$id)unset($block['events'][$id]);
                    else $block['events'][$id]=$safe;
                }
                foreach($block['minutes'] as $min=>$counts)
                    $block['minutes'][$min]=array_intersect_key($counts,$allowed);
                $block['totals']=array_intersect_key($block['totals']??[],$allowed);
                $ordered[$slot]=$block;
            }catch(Throwable $error){$errors[]='history_unreadable';}
        }
        krsort($ordered);
        yield from $ordered;
    }
}

/** Capture one finding per source version and one edge per distinct recipient.
 * Advancing a request changes its status in place. An OB1 rule acknowledgment
 * is kept separate from a verified planner assessment. */
function vp3_prod_handoffs_v1(array $scope,array $epochs,array $state,int $after):array
{
    $events=[];
    foreach($state['exchanges']??[] as $x){
        $at=max($x['at'],$x['received'],$x['completed']);
        $from=$x['from'];$to=$x['to'];
        if($at<=$after||!isset($epochs[$from],$epochs[$to]))continue;
        $key=vp3_prod_id_v1($scope,'handoff',(string)$x['id']);
        $edge=['id'=>$key,'kind'=>'handoff','role'=>$to,'from'=>$from,'at'=>$at,'start'=>$x['at'],
            'received'=>$x['received'],'completed'=>$x['completed'],'status'=>$x['outcome'],'reason'=>$x['reason']];
        if(!empty($x['origin'])&&$x['count']>0&&in_array($x['kind'],['report','finding'],true)){
            $revision=vp3_prod_id_v1($scope,'revision',$from,$x['origin']);
            $parent=vp3_prod_id_v1($scope,'finding',$from,$revision);
            $edge+=['source'=>$revision,'parent'=>$parent];
            if($x['at']>$after)$events[$parent]=['id'=>$parent,'kind'=>'finding','role'=>$from,'at'=>$x['at'],
                'source'=>$revision,'status'=>$x['kind']==='report'?'verified_report':'observed','reason'=>$x['reason']];
        }
        if(isset($x['management_source']))$edge['source']=$x['management_source'];
        $events[$key]=$edge;
    }
    return $events;
}

/** Counter differences, never raw totals across a reset or grant change. */
function vp3_prod_counts_v1(array $current,array $prior):array
{
    $totals=$changes=[];
    foreach($current['roles'] as $id=>$r){
        $totals[$id]=[$r['cycles'],$r['inspections']];
        $base=$prior[$id]??[0,0];
        $diff=[];
        foreach($totals[$id] as $i=>$n)$diff[]=$n<$base[$i]?$n:$n-$base[$i];
        if(array_sum($diff)>0)$changes[$id]=[$r['at'],...$diff];
    }
    return [$totals,$changes];
}

function vp3_prod_cadence_v1(array $state):int
{
    if(($state['origin']??null)==='cron'){
        $interval=900;
        if(function_exists('agent_runtime_v125_root')){
            require_once __DIR__.'/agent-worker-interval-v1.php';
            $dir=agent_runtime_v125_root().'/workers';
            $interval=vp3_worker_interval_read_v1($dir)['seconds']??900;
        }
        return $interval*2+75;
    }
    return 180;
}

function vp3_prod_issues_v1(array $issues):array
{
    return array_values(array_unique(array_filter($issues,
        static fn($i)=>is_string($i)&&preg_match('/^[a-z][a-z0-9_]{0,45}$/D',$i))));
}

/** Analytics never schedule work. A CLI turn samples new work once a minute
 * with overlap for late transactions. The DDD reader adds the live delta. */
function vp3_prod_capture_v1(PDO $db,array $live,array $policy,array $scope,array $grants,array $epochs,
    array $prior,array $state):string
{
    if(PHP_SAPI!=='cli'||$db->inTransaction()||$state['scope']!==$scope)throw new LogicException('Invalid productivity writer.');
    $now=$state['at'];$slot=intdiv($now,VP3_PROD_SLOT_V1);
    $prev=$prior['at']??0;
    if($prev&&intdiv($prev,60)===intdiv($now,60)&&($prior['origin']??'')===$state['origin'])return 'live';
    $issues=[];
    $history=iterator_to_array(vp3_prod_blocks_v1($db,$scope,$epochs,$slot-1,$slot,$issues));
    if(in_array('history_unreadable',$issues,true))return 'unreadable';
    $last=$history[$slot]??$history[$slot-1]??[];
    $at=$last['at']??0;
    if($at>=$now)return 'current';
    $bucket=$history[$slot]??['began'=>$last['began']??$now,'first'=>$now,'events'=>[],'minutes'=>[],
        'issues'=>[],'omitted'=>0];
    $elapsed=$at?$now-$at:0;
    if($elapsed>vp3_prod_cadence_v1($state))$bucket['gap']=$now;
    $base=$last['totals']??[];
    if(!$at&&$prior){
        // Never backdate counters from an older deployment.
        foreach($prior['roles'] as $id=>$r){
            if(($r['authority']??null)===($epochs[$id]??null))$base[$id]=[$r['cycles'],$r['inspections']];
        }
    }
    [$totals,$increments]=vp3_prod_counts_v1($state,$base);
    $bucket['minutes'][$now]=$increments;
    $bucket['totals']=$totals;
    $bucket['at']=$now;
    $bucket['epochs']=$epochs;
    $bucket['scope']=$scope;
    $after=$at?:($prev?:$now-1);
    $changes=vp3_prod_handoffs_v1($scope,$epochs,$state,$after);
    $since=$at?max($now-86400,$at-120):$now-3600;
    try{
        require_once __DIR__.'/ddd-productivity-sources-v1.php';
        $native=vp3_prod_sources_v1($db,$live,$scope,$grants,$epochs,$since,$now,$issues,false);
        foreach($native as $raw){
            $e=vp3_prod_event_v1($raw,$epochs);
            if($e&&$e['at']<=$now)$changes[$e['id']]=$e;
            else $issues[]='record_unverified';
        }
    }catch(Throwable $error){
        $issues[]=$error instanceof PDOException?'source_database':'source_unavailable';
    }
    // If an open item disappears after a complete authorized refresh, its
    // previous status is stale. It cannot be counted as completed by absence.
    $active=[];
    foreach($changes as $id=>$e)if(!empty($e['active']))$active[$id]=$e['kind'];
    foreach($last['active']??[] as $id=>$kind){
        $type=$kind==='assignment'?'workflow':'owner';
        if(!isset($changes[$id])&&array_intersect($issues,[$type.'_history',$type.'_limit','source_unavailable','source_database']))
            $active[$id]=$kind;
    }
    $bucket['active']=$active;
    foreach($bucket['events'] as $id=>$e){
        if(!empty($e['active'])&&!isset($active[$id]))unset($bucket['events'][$id]);
    }
    foreach($changes as $id=>$e){
        if($e['at']>=($bucket['events'][$id]['at']??0))$bucket['events'][$id]=$e;
    }
    if(count($bucket['events'])>VP3_PROD_EVENTS_V1){
        uasort($bucket['events'],static fn($a,$b)=>[empty($a['active']),-$a['at']]<=>[empty($b['active']),-$b['at']]);
        $bucket['omitted']+=count($bucket['events'])-VP3_PROD_EVENTS_V1;
        $bucket['events']=array_slice($bucket['events'],0,VP3_PROD_EVENTS_V1,true);
    }
    $bucket['issues']=vp3_prod_issues_v1($issues);
    $record=['scope'=>$scope,'conversation_id'=>$scope[2],'slot'=>$slot,'history'=>vp3_prod_pack_v1($bucket)];
    // Source joins, aggregation and compression are complete before this short
    // commit. Check policy, grants and the same saved loop turn once more.
    return vp3_initiative_followthrough_transaction_v1($db,static function()use(
        $db,$live,$policy,$scope,$epochs,$slot,$record,$state,$issues
    ){
        vp3_initiative_owner_lock_v1($db,$live);
        [$current,,,$active]=vp3_loop_scope_v1($db,$live,$policy);
        if($active!=$epochs)return 'scope_changed';
        $saved=vp3_loop_load_v1($db,$scope,$epochs);
        if(($saved['at']??0)!==$state['at']||($saved['cycles']??0)!==$state['cycles'])return 'superseded';
        if(agent_brain_v122_upsert_system_memory($current,'initiative_sweep',vp3_prod_key_v1($slot),
            'Private DDD activity totals and result receipts.',$record)<1)throw new RuntimeException('Productivity storage unavailable.');
        return $issues?'partial':'saved';
    });
}

function vp3_prod_merge_counts_v1(array &$counters,array $increments,int $since,int $now):void
{
    foreach($increments as $id=>[$at,$checks,$reads]){
        if($at<$since||$at>$now)continue;
        $counters[$id]??=[$at,$at,0,0];
        $counters[$id][0]=min($at,$counters[$id][0]);
        $counters[$id][1]=max($at,$counters[$id][1]);
        $counters[$id][2]+=$checks;
        $counters[$id][3]+=$reads;
    }
}

/** Newest status wins by stable event ID. Current open work is included
 * across window boundaries but never manufactures historical completions. */
function vp3_prod_window_v1(PDO $db,array $scope,array $epochs,array $loop,int $since,int $now):array
{
    $issues=[];$items=[];$counters=[];$head=null;$oldest=null;
    $first=intdiv($since,VP3_PROD_SLOT_V1);$last=intdiv($now,VP3_PROD_SLOT_V1);
    foreach(vp3_prod_blocks_v1($db,$scope,$epochs,$first,$last,$issues) as $slot=>$b){
        if($b['at']<$since){$oldest=$slot;continue;}
        $head??=$b;
        if($oldest!==null&&$oldest-$slot>1)$issues[]='history_gap';
        $oldest=$slot;
        if(($b['gap']??0)>=$since)$issues[]='worker_gap';
        if(!empty($b['omitted']))$issues[]='retention_limit';
        $issues=array_merge($issues,$b['issues']);
        foreach($b['minutes'] as $at=>$increments){
            if($at>=$since)vp3_prod_merge_counts_v1($counters,$increments,$since,$now);
        }
        foreach($b['events'] as $id=>$e){
            if(isset($items[$id]))continue;
            if(!empty($e['active'])&&!isset($head['active'][$id]))continue;
            if($e['at']<$since&&empty($e['active']))continue;
            if(count($items)>=VP3_PROD_READ_LIMIT_V1){$issues[]='report_limit';break;}
            $items[$id]=$e;
        }
    }
    $at=(int)($head['at']??0);
    if(!$head)$issues[]='awaiting_checkpoint';
    if($head&&$head['began']<$since&&$oldest>$first)$issues[]='history_gap';
    if(!$loop||$now-($loop['at']??0)>vp3_prod_cadence_v1($loop))$issues[]='worker_late';
    if($at&&($loop['at']??0)-$at>vp3_prod_cadence_v1($loop))$issues[]='capture_late';
    if($head&&($loop['at']??0)>$at&&$loop['at']<=$now){
        [, $increments]=vp3_prod_counts_v1($loop,$head['totals']??[]);
        vp3_prod_merge_counts_v1($counters,$increments,$since,$now);
        foreach(vp3_prod_handoffs_v1($scope,$epochs,$loop,$at) as $id=>$e)$items[$id]=$e;
    }
    foreach($counters as $role=>[$start,$end,$checks,$reads]){
        foreach(['check'=>$checks,'inspection'=>$reads] as $kind=>$count){
            if(!$count)continue;
            $id=vp3_prod_id_v1($scope,$kind,$role,(string)$since);
            $items[$id]=compact('id','role','kind','count','start')+['at'=>$end];
        }
    }
    $issues=vp3_prod_issues_v1($issues);
    $coverage=['since'=>max($since,(int)($head['began']??$now)),'last'=>$at,'partial'=>(bool)$issues,
        'issues'=>$issues,'eligible'=>array_keys($epochs)];
    return [array_values($items),$coverage];
}

function vp3_prod_report_v1(PDO $db,array $user,int $agent,int $cid,int $hours,int $now):array
{
    if(!in_array($hours,[1,24,168,720],true))throw new InvalidArgumentException('Invalid reporting period.',422);
    $policy=vp3_initiative_policy_v1($user,$agent);
    if(empty($policy['enabled'])||($policy['conversation_id']??null)!==$cid||vp3_initiative_binding_agent_v1($policy)!==$agent)
        throw new RuntimeException('Productivity scope unavailable.',403);
    [$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($db,$user,$policy);
    $loop=vp3_loop_load_v1($db,$scope,$epochs);
    $since=$now-3600*$hours;
    [$events,$coverage,$metrics]=vp3_prod_context_v1($db,$live,$scope,$grants,$epochs,$loop,$since,$now);
    try{
        require_once __DIR__.'/ob1-management-v1.php';
        $metrics['management']=vp3_mgmt_read_v1($db,$scope,$epochs,$since,$now);
    }catch(Throwable $error){
        // Keep the productivity report readable if the independent journal is missing or damaged.
        $coverage['issues'][]='management_history';
        $coverage['partial']=true;
    }
    [, ,,$active]=vp3_loop_scope_v1($db,$user,$policy);
    if($active!=$epochs)throw new RuntimeException('Productivity access changed.',409);
    $stamp=vp3_prod_id_v1($scope,'report',vp3_role_hash_v3($epochs));
    return ['agent_id'=>$agent,'conversation_id'=>$cid]+compact('stamp','now','since','hours','coverage')+$metrics;
}

/** The worker and the read-only dashboard must agree on evidence and coverage.
 * Decisions require the full scoped set, never the 300 display examples. */
function vp3_prod_context_v1(PDO $db,array $live,array $scope,array $grants,array $epochs,array $loop,int $since,int $now):array
{
    [$events,$coverage]=vp3_prod_window_v1($db,$scope,$epochs,$loop,$since,$now);
    // Recheck owner feedback and open opportunities at read time. A forgotten
    // decision, withdrawn post or newly private topic leaves no cached copy.
    require_once __DIR__.'/ddd-productivity-sources-v1.php';
    $index=array_column($events,null,'id');
    $issues=$coverage['issues'];
    $posts=[];
    foreach($index as $id=>$e){
        if($e['kind']!=='post')continue;
        unset($index[$id]);
        if(!empty($e['message']))$posts[$e['message']]=$e;
    }
    try{
        foreach(array_chunk($posts,200,true) as $page)$index+=vp3_prod_posts_v1($db,$scope,$page);
    }catch(Throwable $error){$issues[]='post_history';}
    try{
        foreach(vp3_prod_owner_events_v1($db,$live,$scope,$grants,$epochs,$now,$issues) as $id=>$raw){
            $e=vp3_prod_event_v1($raw,$epochs);
            if(!$e||$e['at']>$now){$issues[]='record_unverified';continue;}
            if($e['at']>=$since||!empty($e['active']))$index[$id]??=$e;
        }
    }catch(Throwable $error){$issues[]='owner_history';}
    $coverage['issues']=vp3_prod_issues_v1($issues);
    $coverage['partial']=(bool)$coverage['issues'];
    $events=array_values($index);
    require_once __DIR__.'/ddd-productivity-metrics-v1.php';
    $metrics=vp3_prod_metrics_v1($events,vp3_prod_roles_v1(),$since,$now,$coverage);
    return [$events,$coverage,$metrics];
}
