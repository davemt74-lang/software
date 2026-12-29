<?php
declare(strict_types=1);

require_once __DIR__.'/ddd-productivity-v1.php';

// A scoped journal and a small dispatch list. The regular worker owns the
// journal. Opening DDD or changing the displayed date range never schedules work.
const VP3_MGMT_KEY_V1='ob1-productivity-management-v1';
const VP3_MGMT_WINDOW_V1=86400;
const VP3_MGMT_ACTIONS_V1=8;

function vp3_mgmt_load_v1(PDO $db,array $scope,array $epochs):array
{
    require_once __DIR__.'/ob1-management-history-v1.php';
    $q=$db->prepare("SELECT metadata_json FROM agent_memory_items WHERE user_id=?
        AND CAST(COALESCE(user_agent_id,0) AS CHAR)=? AND memory_type='initiative_sweep'
        AND memory_hash=? AND subject=? AND is_active=1 LIMIT 1");
    $q->execute([$scope[0],(string)$scope[1],vp3_agent_memory_scope_hash_v410($scope[1],
        agent_brain_v122_memory_hash('initiative_sweep',VP3_MGMT_KEY_V1)),VP3_MGMT_KEY_V1]);
    $raw=$q->fetchColumn();
    if($raw===false)return [];
    $m=json_decode((string)$raw,true,10,JSON_THROW_ON_ERROR);
    if(($m['scope']??null)!==$scope)return [];
    $state=vp3_prod_unpack_v1($m['journal']);
    if(($state['scope']??null)!==$scope)return [];
    return vp3_mgmt_filter_v1($state,$epochs);
}

function vp3_mgmt_read_v1(PDO $db,array $scope,array $epochs,int $since,int $now):array
{
    $state=vp3_mgmt_load_v1($db,$scope,$epochs);
    $report=vp3_mgmt_report_v1($state,$since,$now);
    if(!$state||$now-($state['at']??0)>($state['cadence']??180))$report['partial']=true;
    return $report;
}

/** A new revision, opposite direction, independent work or owner request
 * cannot be suppressed by a cooldown on a specific repeated exchange. */
function vp3_mgmt_stop_echo_v1(array &$loop,string $from,string $to,string $kind,string $version,int $now):bool
{
    $revision=$kind==='report'?$version:($loop['roles'][$from]['proof']??'');
    if($revision==='')return false;
    $scope=$loop['scope'];
    $source=vp3_prod_id_v1($scope,'revision',$from,vp3_role_hash_v3([$scope,$from,$revision]));
    foreach($loop['management']['guards'] as $id=>$guard){
        if($guard['action']!=='break_cycle'||$guard['until']<=$now||$guard['role']!==$from
            ||$guard['peer']!==$to||$guard['source']!==$source)continue;
        vp3_mgmt_prevent_v1($loop,$id,$from,$now,$version);
        return true;
    }
    return false;
}

function vp3_mgmt_prevent_v1(array &$loop,string $link,string $role,int $at,string $attempt):void
{
    $id=vp3_prod_id_v1($loop['scope'],'prevented',$link,$attempt);
    $loop['management']['prevented'][$id]??=compact('id','link','role','at')+['kind'=>'prevented'];
    $loop['management']['prevented']=array_slice($loop['management']['prevented'],-64,null,true);
}

/** Resolve the live native finding. The scoped revision must still be the
 * sender's current proof or most recently verified report. */
function vp3_mgmt_current_v1(array $loop,string $role,string $source):bool
{
    $r=$loop['roles'][$role]??[];
    $scope=$loop['scope'];
    $revs=[];
    if(!empty($r['proof'])&&$r['coverage']==='ready'&&$r['found']>0)$revs[]=$r['proof'];
    if(!empty($r['last_report']))$revs[]='report:'.$r['last_report'];
    foreach($revs as $rev){
        if($source===vp3_prod_id_v1($scope,'revision',$role,vp3_role_hash_v3([$scope,$role,$rev])))return true;
    }
    return false;
}

/** Recheck a claimed stalled run inside the authority fence. A retry, a
 * change of lease, a held action, or a different goal invalidates the plan. */
function vp3_mgmt_open_run_v1(PDO $db,array $scope,array $e,int $now):bool
{
    $issues=[];
    if(empty($e['run'])||$e['kind']!=='assignment'||empty($e['active']))return false;
    $rows=vp3_prod_run_rows_v1($db,$scope,0,[$e['run']],$issues);
    if($issues||count($rows)!==1)return false;
    $r=$rows[0];
    if((int)$r['changed_epoch']!==$e['at']||in_array($r['status'],['paused','completed','denied','cancelled'],true))return false;
    $state=vp3_top_of_mind_state_v1($r,['id'=>$r['action_id'],'status'=>$r['action_state'],
        'result_json'=>$r['result_json']],null,[],$now);
    return in_array($state,['queued','interrupted'],true)&&$state===$e['status'];
}

/** Validate evidence again before the local request is issued. Nothing in a
 * productivity warning is a capability, an approval or a delivery instruction. */
function vp3_mgmt_eligible_v1(PDO $db,array $loop,array $plan,array $e,array $owners,int $now):bool
{
    $role=$plan['role'];$peer=$plan['peer']??null;
    if(!isset($loop['roles'][$role])||($peer!==null&&!isset($loop['roles'][$peer])))return false;
    if($plan['action']==='break_cycle')return $e['kind']==='handoff'&&($e['from']??null)===$role
        &&$peer===$e['role']&&isset(VP3_LOOP_LINKS_V1[$role][$peer])&&!empty($e['source']);
    if($e['role']!==$role)return false;
    return match($plan['action']){
        'consult'=>$e['kind']==='finding'&&isset(VP3_LOOP_LINKS_V1[$role][$peer])
            &&vp3_mgmt_current_v1($loop,$role,$e['source']??''),
        'assign'=>$e['kind']==='opportunity'&&!empty($e['source'])&&($owners[$e['id']]['status']??null)==='open'
            &&($owners[$e['id']]['source']??null)===$e['source']&&$owners[$e['id']]['at']===$e['at']
            &&in_array($owners[$e['id']]['priority']??null,['high','urgent','critical'],true),
        'inspect','recover'=>vp3_mgmt_open_run_v1($db,$loop['scope'],$e,$now),
        'limit_retry'=>!empty($e['source'])&&$e['kind']==='assignment',
        default=>false,
    };
}

/** Dispatch a bounded, private review into the ordinary source-inspection
 * queue. A comparison is offered to the planner only after a later peer read.
 * A corrective request never replaces a pending native handoff. */
function vp3_mgmt_dispatch_v1(array &$loop,array &$entry,array $rows):void
{
    $role=$entry['role'];$peer=$entry['peer']??null;$at=$entry['at'];
    $to=$entry['action']==='consult'?$peer:$role;
    $from=$entry['action']==='consult'?$role:'ob1';
    if($to==='ob1'||!isset($rows[$to])){
        $entry['status']='held';
        $entry['next']='Recheck the recipient and current source on the next worker pass.';
        return;
    }
    foreach($loop['exchanges'] as $k=>$x){
        if($x['from']===$from&&$x['to']===$to&&!$x['completed']&&$x['kind']==='request'){
            // Let an existing request finish. Never take credit for it.
            $entry['status']='held';
            $entry['next']='Waiting for the existing request to finish on this route.';
            return;
        }
    }
    $before=$loop['exchanges'];
    vp3_loop_send_v1($loop,$from,$to,'request','peer_input',$at,1,'management:'.$entry['id'],(int)$rows[$to]['attempt_epoch']);
    $added=array_diff_key($loop['exchanges'],$before);
    if($added){
        $x=reset($added);
        $entry['link']=vp3_prod_id_v1($loop['scope'],'handoff',$x['id']);
        if($entry['action']==='consult'){
            // This carries only a scoped hash. No raw data crosses into another role.
            $loop['exchanges'][$x['id']]['management_source']=$entry['source'];
        }
        ++$loop['roles'][$to]['inbox'];
    }else{
        $entry['status']='held';
        $entry['next']='No new request was accepted. Recheck the route on the next worker pass.';
    }
}


/** Only live, directly bound work can influence later planner/worker turns. */
function vp3_mgmt_controls_v1(array $state,array $loop,array $index,int $now):array
{
    $epochs=$state['epochs'];ksort($epochs);
    $controls=['fence'=>vp3_role_hash_v3($epochs),'at'=>$now,'until'=>$now+max(300,$state['cadence']),
        'guards'=>[],'priority'=>[],'consult'=>[],'scores'=>[],'focus'=>[]];
    require_once __DIR__.'/ob1-management-rules-v1.php';
    foreach(vp3_mgmt_scores_v1($state['learning']??[]) as $role=>$peers){
        foreach($peers as $peer=>$score)if(isset(VP3_LOOP_LINKS_V1[$role][$peer]))$controls['scores'][$role][$peer]=$score;
    }
    foreach($state['records']??[] as $id=>$r){
        if($r['until']<=$now)continue;
        $role=$r['role'];$action=$r['action'];$peer=$r['peer']??null;
        if(in_array($action,['break_cycle','limit_retry'],true)){
            if(in_array($r['status'],['active','verified'],true)&&!empty($r['source']))
                $controls['guards'][$id]=array_intersect_key($r,array_flip(['role','peer','source','objective','action','until']));
            continue;
        }
        if($r['status']!=='active')continue;
        $target=$index[$r['target']]??null;
        if(!$target)continue;
        if($action==='assign'&&($target['status']??null)!=='open')continue;
        if(in_array($action,['recover','inspect'],true)&&!in_array($target['status']??null,['queued','interrupted'],true))continue;
        if($action==='consult'){
            foreach($loop['exchanges'] as $x){
                if(($x['management_source']??null)!==($r['source']??'')||$x['from']!==$role||$x['to']!==$peer)continue;
                if(($r['link']??'')===vp3_prod_id_v1($loop['scope'],'handoff',$x['id']))$controls['consult'][$x['id']]=$r['until'];
            }
        }
        $recipient=$action==='consult'?$peer:$role;
        if($recipient!==null){
            $controls['priority'][$recipient]=['at'=>$r['at'],'until'=>$r['until']];
        }
        if($action!=='consult'&&isset($r['source'])&&count($controls['focus'])<8){
            $controls['focus'][]=array_intersect_key($r,array_flip(['role','peer','source','action','target','until','run']))
                +['observed'=>$target['at'],'work_state'=>$target['status']];
        }
    }
    return $controls;
}

/** A timeout is not evidence of failure. A complete pass may redirect an
 * exact, still-open private request once, while its source is current. */
function vp3_mgmt_silent_v9(array $loop,array $record,int $now):?string
{
    if(($record['action']??null)!=='consult'||($record['status']??null)!=='expired'
        ||empty($record['link'])||!empty($record['proof'])||empty($record['source'])
        ||($record['until']??0)>$now||($record['resolved']??0)!==$record['until']
        ||!vp3_mgmt_current_v1($loop,$record['role'],$record['source']))return null;
    foreach($loop['exchanges'] as $id=>$edge){
        if(($edge['management_source']??null)===$record['source']&&$edge['from']===$record['role']
            &&$edge['to']===$record['peer']&&$edge['kind']==='request'&&!$edge['completed']
            &&$edge['at']===$record['at']&&vp3_prod_id_v1($loop['scope'],'handoff',(string)$id)===$record['link'])
            return (string)$id;
    }
    return null;
}

function vp3_mgmt_apply_v1(PDO $db,array &$loop,array $state,array $plans,array $index,array $owners,array $rows,int $now):array
{
    $scope=$loop['scope'];
    $acted=$held=0;
    if(count($plans)>VP3_MGMT_ACTIONS_V1){
        $primary=$other=[];
        foreach($plans as $item){
            if(isset($primary[$item['role']]))$other[]=$item;
            else $primary[$item['role']]=$item;
        }
        $plans=[...array_values($primary),...$other];
    }
    foreach($plans as $plan){
        if($acted>=VP3_MGMT_ACTIONS_V1&&$held>=VP3_MGMT_ACTIONS_V1)break;
        $target=$plan['target'];$e=$index[$target]??null;
        if(!$e)continue;
        $action=$plan['action'];$role=$plan['role'];$peer=$plan['peer']??null;
        $observe=$action==='observe';
        if($observe?$held>=VP3_MGMT_ACTIONS_V1:$acted>=VP3_MGMT_ACTIONS_V1)continue;
        // A moving reporting window, polling again or a replayed proof is
        // never a fresh request. Only a different task/revision can restart it.
        $key=match($action){
            'limit_retry'=>$e['objective']??$e['source']??$target,
            'break_cycle','consult'=>$e['source']??$target,
            default=>$target,
        };
        // Earlier builds keyed a consultation solely by revision. Keep their
        // receipts authoritative, except when an exact route can be replaced.
        $silent=null;
        if($action==='consult'){
            foreach($state['records']??[] as $past){
                if($past['action']!=='consult'||$past['role']!==$role||($past['source']??null)!==$key
                    ||$past['status']==='held')continue;
                if($past['peer']===$peer)continue 2;
                if($past['status']==='failed'&&!empty($past['proof']))continue;
                if(($state['partial']??true)||$silent!==null||($silent=vp3_mgmt_silent_v9($loop,$past,$now))===null)continue 2;
            }
        }
        $id=vp3_prod_id_v1($scope,'intervention',$role,$action,$key,in_array($action,['break_cycle','consult'],true)?(string)$peer:'');
        if(isset($state['records'][$id]))continue;
        if(!$observe&&!vp3_mgmt_eligible_v1($db,$loop,$plan,$e,$owners,$now))continue;
        $duration=match($action){
            'limit_retry','break_cycle'=>max(1800,$state['cadence']),
            'observe'=>0,
            default=>max(3600,$state['cadence']*2),
        };
        $contributors=[];
        foreach($plan['ids'] as $proof){
            $part=$index[$proof]??[];
            foreach([$part['role']??null,$part['from']??null,...($part['contributors']??[])] as $other)
                if($other!==null&&$other!==$role)$contributors[$other]=true;
        }
        $entry=$plan+compact('id')+['discovered'=>min($now,$e['start']??$e['at']),'at'=>$now,'until'=>$now+$duration,'status'=>$observe?'held':'active',
            'contributors'=>array_keys($contributors)]+array_intersect_key($e,array_flip(['source','project','run','objective']));
        if(in_array($action,['inspect','recover','assign','consult'],true))vp3_mgmt_dispatch_v1($loop,$entry,$rows);
        if($entry['status']==='held'){
            // An in-flight request is temporary. Its eventual completion
            // must not suppress the actual intervention on the next pass.
            if(!$observe)$entry['id']=vp3_prod_id_v1($scope,'busy',$id);
            $held++;
        }else{
            if($silent!==null){
                // Retire only the superseded request, after the alternative
                // has been admitted. Neither peer gets completion credit.
                $old=&$loop['exchanges'][$silent];
                $old['outcome']='withdrawn';
                $old['completed']=$now;
                $recipient=&$loop['roles'][$old['to']];
                $recipient['inbox']=max(0,$recipient['inbox']-1);
                unset($old,$recipient);
            }
            $acted++;
        }
        $state=vp3_mgmt_record_v1($state,$entry);
    }
    return $state;
}

/**
 * Build a small, read-only projection from the worker's already scoped
 * receipts. No task contents, private source identifiers or message text.
 * Keep the latest assignment for each role before filling remaining slots.
 */
function vp3_mgmt_trace_v1(array $state,array $index,array $epochs,int $now):array
{
    $jobs=$results=$posts=$checks=$actions=$links=$decisions=$workPosts=[];
    foreach($index as $e){
        if(!isset($epochs[$e['role']])||$e['at']>$now)continue;
        if($e['kind']==='assignment'&&!empty($e['run']))$jobs[$e['id']]=$e;
        if($e['kind']==='outcome'&&isset($e['parent']))$results[$e['parent']]=$e;
        if($e['kind']==='post'&&isset($e['parent']))$posts[$e['parent']]=$e;
        if($e['kind']==='decision'&&isset($e['parent'],$e['run'])&&$e['status']==='posted')$decisions[]=$e;
        if($e['kind']==='comparison'&&isset($e['link'],$e['from'],$epochs[$e['from']])&&vp3_mgmt_comparison_v1($e))
            $links[$e['link']]=[$e['from'],$e['role'],$e['run']??0];
    }
    // A post can be indexed by its owner work decision before the
    // corresponding output is ingested. Require the entire link back to
    // the assignment. Report-only posts must never satisfy this check.
    foreach($decisions as $decision){
        $post=$posts[$decision['id']]??null;
        if($post&&$post['role']===$decision['role']&&($post['run']??0)===$decision['run'])
            $workPosts[$decision['parent']]=$post;
    }
    uasort($jobs,static fn($a,$b)=>[$b['at'],$b['run']]<=>[$a['at'],$a['run']]);
    $first=$rest=[];
    foreach($jobs as $id=>$e){
        $row=array_intersect_key($e,array_flip(['role','run','start','at','attempts','assessment','status','reason','delivery']));
        $row['delivery']??='unverified';
        $result=$results[$id]??null;
        if($result&&$result['role']===$e['role']&&($result['run']??0)===$e['run']&&$e['status']==='completed'){
            $row['output']=$result['status'];
            $post=$posts[$result['id']]??$workPosts[$id]??null;
            if($post&&$post['role']===$e['role']&&($post['run']??0)===$e['run']){
                $row['delivery']='posted';
                $row['posted_at']=$post['at'];
            }
        }
        if(!isset($first[$e['role']]))$first[$e['role']]=$row;
        else $rest[]=$row;
    }
    foreach($state['reviews']??[] as $role=>$review){
        if(!isset($epochs[$role]))continue;
        $checks[$role]=array_intersect_key($review,array_flip(['at','state','peer']));
    }
    $records=$state['records']??[];
    uasort($records,static fn($a,$b)=>max($b['at'],$b['resolved'])<=>max($a['at'],$a['resolved']));
    foreach(array_slice($records,0,24) as $r){
        $actions[]=array_intersect_key($r,array_flip(['role','peer','action','code','status','at','resolved','until','run']));
    }
    return ['at'=>$now,'partial'=>!empty($state['partial']),'checks'=>$checks,'actions'=>$actions,
        'omitted'=>max(0,count($jobs)-64),'assignments'=>array_slice([...array_values($first),...$rest],0,64),
        'comparisons'=>$links];
}

/** No HTTP/Chat dependency. Do analytics before the owner lock. Revalidate
 * grants, owner decisions and the exact saved turn at the point of dispatch. */
function vp3_mgmt_tick_v1(PDO $db,array $live,array $policy,array $scope,array $grants,array $epochs,array $loop):string
{
    if(PHP_SAPI!=='cli'||$db->inTransaction()||$loop['scope']!==$scope)throw new LogicException('Independent worker required.');
    require_once __DIR__.'/ob1-management-rules-v1.php';
    $now=$loop['at'];
    $state=vp3_mgmt_load_v1($db,$scope,$epochs);
    if(($state['at']??0)>=$now)return 'current';
    [$events,$coverage,$metrics]=vp3_prod_context_v1($db,$live,$scope,$grants,$epochs,$loop,$now-VP3_MGMT_WINDOW_V1,$now);
    if($coverage['last']!==$now)return 'missing_checkpoint';
    $state['scope']=$scope;$state['epochs']=$epochs;
    $state['cadence']=vp3_prod_cadence_v1($loop);
    $state['prevented']=array_merge($state['prevented']??[],array_values($loop['management']['prevented']??[]));
    $state=vp3_mgmt_reconcile_v1($state,$events,$now,!$coverage['partial']);
    // Exclude the affected peer only for that exact revision.
    $routing=$loop;
    foreach($state['records']??[] as $record){
        if($record['action']==='consult'&&isset($record['source'],$record['peer'])
            &&(($record['status']==='failed'&&!empty($record['proof']))
                ||(!$coverage['partial']&&vp3_mgmt_silent_v9($loop,$record,$now)!==null)))
            $routing['failed_routes'][$record['role']][$record['peer']][$record['source']]=true;
    }
    $decision=vp3_mgmt_rules_v1($routing,$events,$metrics,$state['learning']??[],$now);
    $state['reviews']=$decision['reviews'];$state['at']=$now;$state['partial']=$coverage['partial'];
    $index=array_column($events,null,'id');
    return vp3_initiative_followthrough_transaction_v1($db,static function()use(
        $db,$live,$policy,$scope,$epochs,$now,$loop,$state,$decision,$index
    ){
        vp3_initiative_owner_lock_v1($db,$live);
        [$user,$bound,$active,$current]=vp3_loop_scope_v1($db,$live,$policy);
        if($current!=$epochs||$bound!==$scope)return 'scope_changed';
        $saved=vp3_loop_load_v1($db,$scope,$epochs);
        if(($saved['at']??0)!==$now||$saved['cycles']!==$loop['cycles']
            ||($saved['management']['at']??0)>=$now)return 'superseded';
        $rows=$decision['plans']?vp3_loop_observations_v1($db,$scope,$active,$epochs):[];
        $owners=$issues=[];
        if(in_array('assign',array_column($decision['plans'],'action'),true)){
            $owners=vp3_prod_owner_events_v1($db,$user,$scope,$active,$current,$now,$issues);
            if($issues)$owners=[];
        }
        $state=vp3_mgmt_apply_v1($db,$saved,$state,$decision['plans'],$index,$owners,$rows,$now);
        $controls=vp3_mgmt_controls_v1($state,$saved,$index,$now);
        $controls['trace']=vp3_mgmt_trace_v1($state,$index,$epochs,$now);
        // Preserve prevention receipts committed by another worker while
        // the analytics projection was reading.
        $controls['prevented']=array_diff_key($saved['management']['prevented']??[],$loop['management']['prevented']??[]);
        $saved['management']=$controls;
        $meta=['scope'=>$scope,'conversation_id'=>$scope[2],'journal'=>vp3_prod_pack_v1($state)];
        if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep',VP3_MGMT_KEY_V1,
            'Private OB1 management history.',$meta)<1||
            agent_brain_v122_upsert_system_memory($user,'initiative_sweep',VP3_LOOP_SUBJECT_V1,
                'Private specialist activity and handoffs.',$saved)<1)
            throw new RuntimeException('Cannot commit management turn.');
        return $state['partial']?'partial':'saved';
    });
}


/** These are scheduling hints for an existing, budgeted assessment.
 * Only the current planner's own authorized source references may appear.
 * No historical text, cross-role data, or raw management records enter a prompt. */
function vp3_mgmt_focus_v1(PDO $db,array $live,array $scope,array $epochs,array $catalog,array $evidence,
    array $controls,int $now):array
{
    if(($controls['until']??0)<=$now||empty($controls['focus']))return [];
    $items=[];$owners=null;
    foreach($controls['focus'] as $r){
        $role=$r['role'];
        if(!isset($epochs[$role])||$r['until']<=$now||($catalog[$role]['review_access']['review']??null)!=='eligible')continue;
        $directive=match($r['action']){
            'assign'=>'Consider one private follow-up on this opportunity within existing permissions and budget.',
            'recover'=>'Check the dependency and consider a different independent step. Respect holds and approvals.',
            'inspect'=>'Verify the missing input before repeating this work.',
            default=>null,
        };
        if(!$directive)continue;
        foreach($catalog[$role]['current_sources']??[] as $ref){
            $rev=$evidence[$ref]['revision']??null;
            if(!is_string($rev)||$r['source']!==vp3_prod_id_v1($scope,'source',vp3_role_hash_v3([$scope,$ref,$rev])))continue;
            if($r['action']==='assign'){
                if($owners===null){
                    require_once __DIR__.'/ddd-productivity-sources-v1.php';
                    $issues=[];
                    $owners=vp3_prod_owner_events_v1($db,$live,$scope,vp3_specialist_cycle_access_v1($db,$live),$epochs,$now,$issues);
                    if($issues)$owners=[];
                }
                $owner=$owners[$r['target']]??[];
                if(($owner['status']??null)!=='open'||($owner['source']??null)!==$r['source']||
                    !in_array($owner['priority']??null,['high','urgent','critical'],true))continue;
            }else{
                // The recorded task must still be actionable. No inference
                // from the presence of a different open task in this role.
                require_once __DIR__.'/ddd-productivity-sources-v1.php';
                if(!vp3_mgmt_open_run_v1($db,$scope,['kind'=>'assignment','active'=>true,'run'=>$r['run'],
                    'at'=>$r['observed'],'status'=>$r['work_state']],$now))continue;
            }
            $item=compact('role','ref','directive');
            $peer=$r['peer']??null;
            if(isset(VP3_LOOP_LINKS_V1[$role][$peer],$epochs[$peer])&&($catalog[$peer]['review_access']['review']??null)==='eligible')
                $item['possible_reviewer']=$peer;
            $items[]=$item;
            if(count($items)===VP3_MGMT_ACTIONS_V1)break 2;
            break;
        }
    }
    return $items;
}

/** Only repeated discretionary, single-source private preparations can be
 * cooled. Owner work, delivery, scheduled alerts, existing runs and unrelated
 * or changed inputs are never blocked. This runs inside the usual owner lock. */
function vp3_mgmt_gate_v1(PDO $db,array $user,array $scope,array $epochs,array $jobs,array $sources,int $plan,int $now):array
{
    if(!$db->inTransaction()||!$jobs||!$epochs||$plan<1)return $jobs;
    require_once __DIR__.'/agent-idea-intent-v8.php';
    $candidates=[];
    foreach($jobs as $offset=>$job){
        $ref=$job['primary']??null;
        if(($job['report']??null)!==false||($job['tool']??null)!=='work.prepare_private'||!is_string($ref)
            ||!in_array($ref,$job['refs']??[],true)||!is_string($sources[$ref]??null))continue;
        $candidates[$offset]=[vp3_initiative_goal_specialist_v1($job)??'ob1',
            vp3_prod_id_v1($scope,'source',vp3_role_hash_v3([$scope,$ref,$sources[$ref]]))];
    }
    if(!$candidates)return $jobs;
    $saved=vp3_loop_load_v1($db,$scope,$epochs);
    $next=$jobs;
    foreach($saved['management']['guards']??[] as $id=>$g){
        if($g['action']!=='limit_retry'||$g['until']<=$now)continue;
        foreach($candidates as $offset=>[$role,$source]){
            if(!isset($next[$offset])||$role!==$g['role']||$source!==$g['source'])continue;
            $job=$jobs[$offset];
            if(isset($g['objective'])){
                $intent=vp3_idea_intent_v8($job['focus']??'')['key'];
                if(vp3_prod_id_v1($scope,'retry',$source,$intent)!==$g['objective'])continue;
            }elseif(count($job['refs'])!==1)continue; // Legacy source-only restriction.
            vp3_mgmt_prevent_v1($saved,$id,$role,$now,'assessment:'.$plan.':'.$offset);
            unset($next[$offset]);
        }
    }
    if(count($next)===count($jobs))return $jobs;
    if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep',VP3_LOOP_SUBJECT_V1,
        'Private specialist activity and handoffs.',$saved)<1)return $jobs;
    return array_values($next);
}
