<?php
declare(strict_types=1);

// Private, bounded state. Owner data and source text stay with the systems
// that authorize them. The history only retains opaque evidence references.
const VP3_MGMT_HISTORY_LIMIT_V1=180;
const VP3_MGMT_HISTORY_AGE_V1=30*86400;

function vp3_mgmt_key_valid_v1(mixed $key):bool
{
    return is_string($key)&&preg_match('/^[0-9a-f]{24}$/D',$key)===1;
}

function vp3_mgmt_ids_v1(array $ids):array
{
    return array_slice(array_values(array_unique(array_filter($ids,'vp3_mgmt_key_valid_v1'))),0,12);
}

/** A peer, advisor or contributor losing access invalidates the whole joint
 * receipt. Rebuild derived rankings and reviews only on the next worker pass. */
function vp3_mgmt_filter_v1(array $state,array $epochs):array
{
    $prior=$state['epochs']??[];
    if(!isset($epochs['ob1'])||($prior['ob1']??null)!==$epochs['ob1'])return [];
    $allowed=array_intersect_assoc($epochs,$prior);
    if($prior!=$epochs){
        $state['reviews']=$state['learning']=[];
        $state['partial']=true;
    }
    foreach($state['records']??[] as $id=>$row){
        $valid=vp3_mgmt_key_valid_v1($id)&&($row['id']??null)===$id&&vp3_mgmt_key_valid_v1($row['target']??null)
            &&is_int($row['at']??null)&&is_int($row['until']??null)&&is_int($row['resolved']??null)
            &&in_array($row['status']??null,['active','verified','failed','held','expired'],true)
            &&in_array($row['action']??null,['assign','inspect','recover','consult','break_cycle','limit_retry','observe'],true);
        if(!empty($row['proof'])&&vp3_mgmt_ids_v1($row['proof'])!==$row['proof'])$valid=false;
        $roles=[$row['role']??''];
        if(isset($row['peer']))$roles[]=$row['peer'];
        foreach(array_merge($roles,$row['contributors']??[]) as $role)
            if(!is_string($role)||!isset($allowed[$role]))$valid=false;
        if(!$valid){
            unset($state['records'][$id]);
            $state['learning']=$state['reviews']=[];
            $state['partial']=true;
        }
    }
    foreach($state['reviews']??[] as $role=>$review){
        if(!isset($allowed[$role])||($review['role']??'')!==$role||
            (isset($review['peer'])&&!isset($allowed[$review['peer']])))unset($state['reviews'][$role]);
    }
    foreach($state['learning']??[] as $item){
        if(!isset($allowed[$item['role']])||(isset($item['peer'])&&!isset($allowed[$item['peer']]))){
            $state['learning']=[];
            $state['partial']=true;
            break;
        }
    }
    $state['epochs']=$epochs;
    $state['prevented']=vp3_mgmt_preventions_v1($state);
    return $state;
}

/** A budget guard or cycle breaker earns credit only when the worker
 * actually vetoed a duplicate during the authorized intervention. */
function vp3_mgmt_preventions_v1(array $state):array
{
    $out=[];
    foreach($state['prevented']??[] as $p){
        $id=$p['id']??null;$ref=$p['link']??null;
        if(!vp3_mgmt_key_valid_v1($id)||!vp3_mgmt_key_valid_v1($ref)||($p['kind']??'')!=='prevented')continue;
        $r=$state['records'][$ref]??null;
        if(!$r||($p['role']??'')!==$r['role']||!in_array($r['action'],['limit_retry','break_cycle'],true)
            ||!in_array($r['status'],['active','verified'],true)||!is_int($p['at']??null)
            ||$p['at']<$r['at']||$p['at']>$r['until'])continue;
        $out[$id]=array_intersect_key($p,array_flip(['id','kind','at','link','role']));
    }
    return array_slice(array_values($out),-360);
}

function vp3_mgmt_prune_v1(array $state,int $now):array
{
    $records=$state['records']??[];
    foreach($records as $id=>$r)if($r['at']<$now-VP3_MGMT_HISTORY_AGE_V1)unset($records[$id]);
    if(count($records)>VP3_MGMT_HISTORY_LIMIT_V1){
        // Keep outstanding controls ahead of resolved and observation rows.
        uasort($records,static fn($a,$b)=>[$a['status']!=='active',-$a['at'],$a['id']]<=>
            [$b['status']!=='active',-$b['at'],$b['id']]);
        $state['omitted_at']=$now;
        $records=array_slice($records,0,VP3_MGMT_HISTORY_LIMIT_V1,true);
    }
    $state['records']=$records;
    if(count($state['prevented']??[])>360)$state['omitted_at']=$now;
    $state['prevented']=vp3_mgmt_preventions_v1($state);
    return $state;
}

function vp3_mgmt_record_v1(array $state,array $entry):array
{
    $id=$entry['id']??null;
    if(!vp3_mgmt_key_valid_v1($id)||isset($state['records'][$id])
        ||!vp3_mgmt_key_valid_v1($entry['target']??null)
        ||!is_int($entry['at']??null)||!is_int($entry['until']??null)
        ||$entry['at']<1||$entry['until']<$entry['at']
        ||!in_array($entry['status']??null,['active','held'],true))return $state;
    $row=array_intersect_key($entry,array_flip(['id','role','code','action','target','peer','why','next','status','at','until']));
    $row['peer']??=null;
    $row['ids']=vp3_mgmt_ids_v1([$entry['target'],...($entry['ids']??[])]);
    $row['contributors']=array_values(array_unique($entry['contributors']??[]));
    foreach(['link','project','source','handle'] as $key)if(vp3_mgmt_key_valid_v1($entry[$key]??null))$row[$key]=$entry[$key];
    if(is_int($entry['run']??null)&&$entry['run']>0)$row['run']=$entry['run'];
    if(is_int($entry['discovered']??null)&&$entry['discovered']>0&&$entry['discovered']<=$entry['at'])
        $row['discovered']=$entry['discovered'];
    $row['resolved']=0;
    $row['proof']=[];
    $row['outcome']=$row['status']==='held'?'Held for review. No action taken.':'Waiting for linked evidence.';
    $state['records'][$id]=$row;
    return vp3_mgmt_prune_v1($state,$entry['at']);
}

function vp3_mgmt_comparison_v1(array $event):bool
{
    return $event['kind']==='comparison'&&isset($event['from'])&&(
        in_array($event['status']??null,['qualified','dissent'],true)||
        (($event['status']??null)==='changed'&&isset($event['original'],$event['next'])&&$event['original']!==$event['next'])
    );
}

/** Return a disposition only for a subsequent receipt of this particular
 * action. A changed status, receipt of a request or disappearance from the
 * queue alone never establishes that work progressed. */
function vp3_mgmt_match_v1(array $r,array $event):?array
{
    $kind=$event['kind'];$status=$event['status']??'';
    $at=$kind==='assignment'&&$r['action']==='assign'?($event['start']??$event['at']):$event['at'];
    if($at>$r['until']||$at<$r['at']||($at===$r['at']&&$kind!=='prevented'))return null;
    if($kind==='prevented'&&$event['link']===$r['id'])
        return ['verified',$at,'The worker stopped a repeated request.'];
    if($r['action']==='consult'){
        if(empty($r['link'])||$event['role']!==$r['peer']||($event['from']??null)!==$r['role'])return null;
        if(($event['link']??null)===$r['link']&&vp3_mgmt_comparison_v1($event))
            return ['verified',$at,'The receiving specialist used this handoff in a verified comparison.'];
        if($kind==='handoff'&&$event['id']===$r['link']&&$status==='unavailable')
            return ['failed',$at,'The receiving specialist could not access the required source.'];
        return null;
    }
    if($r['role']!==$event['role'])return null;
    if($r['action']==='assign'){
        if($kind!=='assignment'||!in_array($status,['queued','approved','running','executing','completed'],true))return null;
        if(isset($event['source'],$r['source'])&&$event['source']!==$r['source'])return null;
        $linked=($event['parent']??null)===$r['target'];
        if(!$linked&&(!isset($r['source'])||($event['source']??null)!==$r['source']))return null;
        return ['verified',$at,'The same opportunity received a matching assignment. Completion is tracked separately.'];
    }
    if(!in_array($r['action'],['recover','inspect'],true))return null;
    if(isset($r['run'],$event['run'])&&$r['run']!==$event['run'])return null;
    if(isset($r['source'],$event['source'])&&$r['source']!==$event['source'])return null;
    if($kind==='outcome'&&($event['parent']??null)===$r['target'])
        return ['verified',$at,'The exact assignment produced a verified result after this intervention.'];
    if($kind==='assignment'&&$event['id']===$r['target']&&$status==='failed')
        return ['failed',$at,'The exact assignment failed after this intervention.'];
    return null;
}

/** Reconcile using full native receipts, before the UI takes its smaller
 * evidence sample. One receipt can settle only one intervention. */
function vp3_mgmt_reconcile_v1(array $state,array $events,int $now,bool $complete):array
{
    $state=vp3_mgmt_prune_v1($state,$now);
    $rows=$byRef=$used=[];
    foreach([...$events,...$state['prevented']] as $event){
        $id=$event['id']??null;
        if(!vp3_mgmt_key_valid_v1($id)||!is_int($event['at']??null)||$event['at']>$now||$event['at']<1
            ||!isset($event['role'],$event['kind'])||(isset($rows[$id])&&$event['at']<=$rows[$id]['at']))continue;
        if(isset($state['epochs'])){
            foreach([$event['role'],$event['from']??$event['role'],...($event['contributors']??[])] as $role)
                if(!isset($state['epochs'][$role]))continue 2;
        }
        $rows[$id]=$event;
    }
    foreach($rows as $id=>$e){
        if(!in_array($e['kind'],['assignment','outcome','comparison','handoff','prevented'],true))continue;
        $byRef[$id][$id]=true;
        foreach(['parent','link','source'] as $key)if(isset($e[$key]))$byRef[$e[$key]][$id]=true;
    }
    foreach($state['records'] as $row)foreach($row['proof']??[] as $id)$used[$id]=true;
    // Prefer the most recent applicable intervention on a shared target.
    uasort($state['records'],static fn($a,$b)=>[$b['at'],$b['id']]<=>[$a['at'],$a['id']]);
    foreach($state['records'] as &$row){
        if($row['status']!=='active')continue;
        $candidates=$byRef[$row['id']]??[];
        $candidates+=$byRef[$row['target']]??[];
        if(isset($row['link'])){
            $candidates+=$byRef[$row['link']]??[];
            $request=$rows[$row['link']]??null;
            if($row['action']==='consult'&&$request&&(
                ($request['from']??null)!==$row['role']||$request['role']!==$row['peer']
                ||(isset($request['start'])&&$request['start']<$row['at'])
                ||(isset($request['source'],$row['source'])&&$request['source']!==$row['source'])
            ))$candidates=[];
        }
        if($row['action']==='assign'&&isset($row['source']))$candidates+=$byRef[$row['source']]??[];
        $best=null;
        foreach($candidates as $id=>$_){
            if(isset($used[$id]))continue;
            $match=vp3_mgmt_match_v1($row,$rows[$id]);
            if($match&&(!$best||[$match[1],$id]<[$best[1],$best[3]]))$best=[...$match,$id];
        }
        if($best){
            [$row['status'],$row['resolved'],$row['outcome'],$proof]=$best;
            $used[$proof]=true;
            $row['proof']=[$proof];
            $row['contributors']=array_values(array_unique(array_merge($row['contributors']??[],$rows[$proof]['contributors']??[])));
        }elseif($now>=$row['until']){
            $row['status']='expired';$row['resolved']=$row['until'];
            $row['outcome']=$complete?'The review window closed without a verified result.':'The review window closed with incomplete evidence.';
        }
    }
    unset($row);
    // An assignment is an intermediate step. Track the actual deliverable
    // separately, even when it arrives on a later worker pass.
    foreach($state['records'] as &$record){
        if($record['status']!=='verified'||isset($record['result_at'])||empty($record['discovered']))continue;
        if(in_array($record['action'],['recover','inspect'],true)){
            $record['result_at']=$record['resolved'];
        }elseif($record['action']==='assign'){
            $assignment=$record['proof'][0]??'';
            foreach($byRef[$assignment]??[] as $id=>$_){
                $out=$rows[$id];
                if($out['kind']!=='outcome'||($out['parent']??null)!==$assignment||$out['role']!==$record['role']
                    ||$out['at']<$record['resolved']||isset($used[$id])
                    ||isset($out['source'],$record['source'])&&$out['source']!==$record['source'])continue;
                $record['result_at']=$out['at'];
                $record['proof'][]=$id;
                $record['contributors']=array_values(array_unique([...$record['contributors'],...($out['contributors']??[])]));
                $used[$id]=true;
                break;
            }
        }
    }
    unset($record);
    $state['learning']=vp3_mgmt_learning_v1($state['records'],$rows);
    return $state;
}

/** Recompute from verified receipts rather than increment counters on each
 * poll. Explicit owner usefulness replaces the default outcome signal for
 * that work only. A missing answer, held task or timeout is never a vote. */
function vp3_mgmt_learning_v1(array $records,array $rows):array
{
    $groups=$observed=$feedback=[];
    foreach($rows as $e){
        if($e['kind']!=='feedback'||!in_array($e['status']??null,['useful','unhelpful'],true))continue;
        $parent=$rows[$e['parent']??'']??null;
        if(!$parent||$e['role']!==$parent['role'])continue;
        $task=($parent['kind']==='assignment')?$parent['id']:($parent['parent']??'');
        if(!vp3_mgmt_key_valid_v1($task)||!in_array($parent['kind'],['assignment','decision','outcome'],true))continue;
        if(($feedback[$e['role']][$task]['at']??0)<$e['at'])$feedback[$e['role']][$task]=$e;
    }
    $observe=static function(string $role,?string $peer,string $action,string $id,bool $good)use(&$groups,&$observed){
        $key=$role.'|'.$peer;
        if(isset($observed[$key][$id]))return;
        $observed[$key][$id]=true;
        $key.='|'.$action;
        $groups[$key]??=compact('role','peer','action')+['successes'=>0,'failures'=>0,'ids'=>[]];
        ++$groups[$key][$good?'successes':'failures'];
        if(count($groups[$key]['ids'])<8)$groups[$key]['ids'][]=$id;
    };
    foreach($records as $r){
        if(!in_array($r['status'],['verified','failed'],true)||empty($r['proof']))continue;
        // Consultations have an exact advisor receipt. A suggestion to seek
        // advice on a recovered task does not establish peer participation.
        $peer=$r['action']==='consult'?$r['peer']:null;
        $proof=$r['proof'][0];
        $good=$r['status']==='verified';
        $task=$r['action']==='assign'?$proof:$r['target'];
        if($good&&isset($feedback[$r['role']][$task]))$good=$feedback[$r['role']][$task]['status']==='useful';
        $observe($r['role'],$peer,$r['action'],$proof,$good);
    }
    foreach($rows as $e){
        if(vp3_mgmt_comparison_v1($e))$observe($e['from'],$e['role'],'collaboration',$e['id'],true);
        if($e['kind']!=='outcome'||empty($e['parent']))continue;
        $vote=$feedback[$e['role']][$e['parent']]??null;
        foreach($e['contributors']??[] as $from){
            if($from===$e['role']||$from==='ob1')continue;
            $observe($from,$e['role'],'collaboration',$e['id'],!$vote||$vote['status']==='useful');
        }
    }
    // One prior in each direction keeps an untested pairing neutral and a
    // single success from permanently outweighing repeated observations.
    foreach($groups as &$g){
        $g['score']=(int)round(100*($g['successes']+1)/($g['successes']+$g['failures']+2));
    }
    unset($g);
    return array_slice(array_values($groups),0,180);
}

/** Latest reviews and learned preferences describe the latest worker pass.
 * The timeline includes active carry-over and changes in the selected period. */
function vp3_mgmt_report_v1(array $state,int $since,int $now):array
{
    $stats=array_fill_keys(['interventions','assessed','active','verified','failed','expired','held','recovered',
        'assigned','collaborations','prevented'],0)+['median_seconds'=>null,'cost_saved_micros'=>null];
    $timeline=$durations=$learning=$reviews=$times=[];
    $stats+=['results'=>0,'discovery_seconds'=>null];
    $at=(int)($state['at']??0);
    $partial=!$at||!empty($state['partial'])||(isset($state['omitted_at'])&&$state['omitted_at']>=$since);
    $preventions=[];
    foreach(vp3_mgmt_preventions_v1($state) as $p){
        if($p['at']>=$since&&$p['at']<=$now){
            $stats['prevented']++;
            $preventions[$p['link']]=true;
        }
    }
    foreach($state['records']??[] as $entry){
        $status=$entry['status'];
        if($entry['at']>$now||($entry['resolved']??0)>$now||!in_array($status,['held','active','verified','failed','expired'],true))continue;
        if($entry['at']<$since&&$status!=='active'&&max($entry['resolved']??0,$entry['result_at']??0)<$since&&!isset($preventions[$entry['id']]))continue;
        $entry['backlog']=$entry['at']<$since;
        $timeline[]=array_intersect_key($entry,array_flip(['id','role','peer','code','action','at','until','target',
            'status','why','next','outcome','resolved','ids','proof','backlog','result_at','discovered']));
        $stats['assessed']++;
        $stats[$status]++;
        if($status!=='held')$stats['interventions']++;
        if($status!=='verified')continue;
        if(isset($entry['result_at'],$entry['discovered'])&&$entry['result_at']>=$since&&$entry['result_at']<=$now){
            $times[]=$entry['result_at']-$entry['discovered'];
            $stats['results']++;
        }
        $durations[]=$entry['resolved']-$entry['at'];
        if($entry['action']==='recover')$stats['recovered']++;
        if($entry['action']==='assign')$stats['assigned']++;
        if($entry['action']==='consult')$stats['collaborations']++;
    }
    usort($timeline,static fn($a,$b)=>[max($b['at'],$b['resolved'],$b['result_at']??0),$b['id']]<=>[max($a['at'],$a['resolved'],$a['result_at']??0),$a['id']]);
    if($times){
        sort($times);
        $n=count($times);
        $stats['discovery_seconds']=(int)round(($times[intdiv($n-1,2)]+$times[intdiv($n,2)])/2);
    }
    $n=count($durations);
    if($n){
        sort($durations);
        $stats['median_seconds']=(int)round(($durations[intdiv($n-1,2)]+$durations[intdiv($n,2)])/2);
    }
    foreach($state['reviews']??[] as $role=>$review){
        $reviews[$role]=array_intersect_key($review,array_flip(['role','peer','state','at','summary','next','why']));
        $reviews[$role]['ids']=vp3_mgmt_ids_v1($review['ids']??[]);
    }
    foreach($state['learning']??[] as $item){
        $learning[]=array_intersect_key($item,array_flip(['role','peer','action','successes','failures','score']))
            +['ids'=>vp3_mgmt_ids_v1($item['ids']??[])];
    }
    return compact('at','partial','reviews','timeline','learning','stats');
}
