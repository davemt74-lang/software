<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-v1.php';
require_once __DIR__.'/agent-initiative-followthrough-v1.php';
require_once __DIR__.'/agent-role-continuity-v3.php';
require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/agent-loop-rules-v1.php';
require_once __DIR__.'/agent-stoneward-cases-v1.php';

const VP3_LOOP_SUBJECT_V1='continuous-agent-loop-v1';
const VP3_LOOP_WINDOW_V1=86400;
const VP3_LOOP_COVERAGE_V1=['ready','limited','queue_only','unconfigured','unavailable','unknown'];

/** A checkpoint is private telemetry and work hints. Neither it nor a link confers a grant. */
function vp3_loop_scope_v1(PDO $db,array $user,array $policy,?array &$unavailable=null):array
{
    $live=vp3_initiative_access_v1($db,$user,$policy);
    $scope=vp3_role_scope_v3($live,$policy);
    if($db!==db()||vp3_agent_memory_scope_current_v410($live)!==$scope[1])
        throw new RuntimeException('Invalid loop owner.',403);
    vp3_private_owner_chat_scope_v1($db,$live,$scope[1],$scope[2],false,true);
    $roster=vp3_specialist_cycle_access_v1($db,$live);
    $grants=array_filter($roster,static fn($g)=>!empty($g['allowed']));
    $epochs=['ob1'=>vp3_role_epoch_v3($live,'ob1')];
    foreach($grants as $id=>$g){
        try{$epochs[$id]=vp3_role_epoch_v3($live,$id,$g);}
        catch(RuntimeException $e){unset($grants[$id]);}
    }
    if(func_num_args()>3){
        $unavailable=[];
        foreach(array_diff_key($roster,$grants) as $id=>$row){
            $unavailable[$id]=match($row['reason']??''){
                'on_request','on_request_only'=>'on_request',
                'user_disabled','owner_disabled'=>'disabled',
                'slots_exceeded','no_extra_slots'=>'no_slot',
                default=>'access_unavailable'
            };
        }
    }
    return [$live,$scope,$grants,$epochs];
}

function vp3_loop_load_v1(PDO $db,array $scope,array $epochs):array
{
    $q=$db->prepare("SELECT metadata_json FROM agent_memory_items WHERE user_id=?
        AND CAST(COALESCE(user_agent_id,0) AS CHAR)=? AND memory_type='initiative_sweep'
        AND subject=? AND is_active=1 ORDER BY id DESC LIMIT 1");
    $q->execute([$scope[0],(string)$scope[1],VP3_LOOP_SUBJECT_V1]);
    $raw=$q->fetchColumn();
    if($raw===false)return [];
    $state=json_decode((string)$raw,true,16,JSON_THROW_ON_ERROR);
    if(($state['scope']??null)!==$scope)return [];
    if(!is_array($state['roles']??null)||!is_array($state['exchanges']??null))
        throw new RuntimeException('Invalid continuous activity checkpoint.');
    foreach($state['roles'] as $id=>$r){
        if(!isset($epochs[$id])||($r['authority']??null)!==$epochs[$id])unset($state['roles'][$id]);
    }
    foreach($state['exchanges'] as $key=>$link){
        if(!isset($state['roles'][$link['from']],$state['roles'][$link['to']])
            ||(isset($link['site_proof'])&&!isset($state['roles']['connected-sites'])))unset($state['exchanges'][$key]);
    }
    // Directives and route preferences are never transferable across grants.
    if(isset($state['management'])){
        ksort($epochs);
        if(($state['management']['fence']??'')!==vp3_role_hash_v3($epochs))unset($state['management']);
    }
    return $state;
}

/** Use the native team journal. A check, a claim or an OB1 queue slot is never an acknowledgment. */
function vp3_loop_journal_v1(PDO $db,array $scope,array $epochs,int $now):array
{
    if(!vp3_role_ready_v3($db))throw new RuntimeException('Team journal unavailable.');
    $q=$db->prepare("SELECT role_id,authority,
        MAX(CASE WHEN kind='report' THEN id ELSE 0 END) AS latest,
        SUM(CASE WHEN kind='report' AND ob1_epoch=0 THEN 1 ELSE 0 END) AS waiting,
        MAX(CASE WHEN kind='assessment' THEN observed_epoch ELSE ob1_epoch END) AS reviewed FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND expiry_epoch>? AND (
            (kind='report' AND status='verified' AND mind_epoch>0 AND superseded_by IS NULL)
            OR (kind='inspection' AND ob1_epoch>0) OR (kind='assessment' AND status='verified'))
        GROUP BY role_id,authority");
    $q->execute([...$scope,$now]);
    $out=[];
    foreach($q as $row){
        $id=$row['role_id'];
        if(($epochs[$id]??null)!==$row['authority'])continue;
        $out[$id]=array_map('intval',array_intersect_key($row,array_flip(['latest','waiting','reviewed'])));
    }
    return $out;
}

function vp3_loop_observations_v1(PDO $db,array $scope,array $grants,array $epochs):array
{
    $cycle=vp3_review_load_v2($db,$scope[0],$scope[1]);
    $rows=[];
    foreach($grants as $id=>$grant){
        if(isset($cycle['invalid'][$id]))continue;
        $row=($cycle['binding_revision']??null)===$scope[3]?($cycle['specialists'][$id]??[]):[];
        $stamp=vp3_specialist_runtime_stamp_v1($grant);
        if(($row['stamp']??null)!==$stamp)$row=vp3_review_initial_v2($stamp,0);
        if(($row['role_epoch']??null)!==$epochs[$id]){
            $row=array_intersect_key($row,array_flip(['stamp','attempt_epoch','lease_until','retry_epoch']));
            $row['next_review_epoch']=0;
        }
        $rows[$id]=$row;
    }
    return $rows;
}

/** Decide which native adapters need service. Preserve part of each batch
 * for the oldest deadlines even when a busy peer is constantly changing. */
function vp3_loop_targets_v1(array $state,array $rows,array $epochs,array $work,int $now):array
{
    $inbox=$siteInbox=[];
    foreach($state['exchanges']??[] as $e){
        if($e['completed'])continue;
        if(isset($e['site_proof'])){
            $route=$rows['connected-sites']['site_routes'][$e['site_key']??'']??null;
            if(empty($route['covered'])||$route['proof']!==$e['site_proof'])continue;
            $siteInbox[$e['to']]=true;
        }elseif($e['at']<=$now-VP3_LOOP_WINDOW_V1)continue;
        $inbox[$e['to']]=true;
    }
    $order=$urgent=$targets=[];
    $priority=$state['management']['priority']??[];
    foreach($rows as $id=>$row){
        $prior=$state['roles'][$id]??[];
        $attempt=$row['attempt_epoch'];
        if(max($attempt+30,$row['retry_epoch']??0,$row['lease_until']??0)>$now)continue;
        $counts=vp3_review_workload_v1($work[$id]['workload']??[]);
        $active=$counts['waiting']+$counts['running'];
        $coverage=$row['coverage']??'unknown';
        $freshWork=$active>($prior['waiting']??0)+($prior['running']??0);
        $siteDue=!empty($row['site_due'])||isset($siteInbox[$id]);
        $nativeDue=$siteDue||$row['next_review_epoch']<=$now;
        $early=$coverage==='ready'&&empty($row['scan_v7'])&&empty($row['review_offset']);
        $due=$nativeDue||($early&&$attempt+($active?60:180)<=$now);
        $directed=isset($priority[$id])&&$priority[$id]['until']>$now&&$attempt<=$priority[$id]['at'];
        $first=(int)($prior['urgent_since']??0);
        if($first<=$attempt||$first<=$now-VP3_LOOP_WINDOW_V1||$first>$now)$first=0;
        $due=$due||($early&&($directed||$first));
        $facts=$counts+['coverage'=>$coverage,'due'=>$due,'inbox'=>(int)isset($inbox[$id]),
            'finished'=>!empty($prior['running'])&&!$counts['running']];
        $rule=vp3_loop_rule_v1($id,$facts);
        if(!$nativeDue&&(!$early||(!$rule['inspect']&&!$freshWork)))continue;
        $targets[$id]=['stamp'=>$row['stamp'],'epoch'=>$epochs[$id],'attempt'=>$attempt];
        // A skipped inspection keeps its first due instant until it is
        // offered. Never bypass an active lease, backoff or changed grant.
        $carried=(int)($prior['unserved_since']??0);
        if($carried<=$attempt||$carried>$now)$carried=0;
        $order[$id]=[$carried?0:1,$carried,$attempt,$id];
        if($directed||$siteDue||isset($inbox[$id])||$freshWork||$counts['expired']||$facts['finished']||$first){
            // Preserve the first eligible instant even when a short pass
            // exhausts its budget before reserving this reader.
            $urgent[$id]=[$first?:$now,$directed?0:1,$siteDue?0:1,$attempt,$id];
            $targets[$id]['urgent_since']=$first?:$now;
        }
    }
    asort($order);asort($urgent);
    // Every slice includes oldest checks. A busy peer cannot repeatedly
    // consume all of a short pass, and a quiet owner can drain all due work.
    $out=[];
    while($order){
        $picks=array_slice(array_slice($urgent,0,intdiv(VP3_REVIEW_BATCH_V2,2),true)+$order,0,VP3_REVIEW_BATCH_V2,true);
        foreach($picks as $id=>$_){
            $out[$id]=$targets[$id];
            unset($urgent[$id],$order[$id]);
        }
    }
    return $out;
}

function vp3_loop_presence_v1(PDO $db,array $live,int $cid):string
{
    try{
        return match(vp3_initiative_presence_v1($db,$live,$cid,true)){
            'no_heartbeat','stale'=>'away',
            'busy','quiet','not_focused','not_visible'=>'recent',
            default=>'unknown',
        };
    }catch(Throwable $e){return 'unknown';}
}

/** One outstanding request per cause and direction. A later revision supersedes
 * the old request, and a replay of an unchanged observation cannot start a chain. */
function vp3_loop_send_v1(array &$state,string $from,string $to,string $kind,string $reason,int $at,int $count,
    string $version,int $baseline=0,?string $siteProof=null,?string $siteKey=null):?string
{
    if(!isset($state['roles'][$from],$state['roles'][$to])||vp3_loop_purpose_v1($from,$to)==='')return null;
    $id=substr(vp3_role_hash_v3([$state['scope'],$from,$to,$kind,$state['roles'][$from]['authority'],
        $state['roles'][$to]['authority'],$version]),0,12);
    if(isset($state['exchanges'][$id]))return null;
    if(!empty($state['management']['guards'])&&$kind!=='request'){
        require_once __DIR__.'/ob1-management-v1.php';
        if(vp3_mgmt_stop_echo_v1($state,$from,$to,$kind,$version,$at))return null;
    }
    foreach($state['exchanges'] as &$old){
        if(($old['site_key']??null)===$siteKey&&$old['from']===$from&&$old['to']===$to&&$old['kind']===$kind&&!$old['completed']){
            $old['completed']=$at;$old['outcome']='withdrawn';
        }
    }
    unset($old);
    ++$state['roles'][$from]['sent'];
    // A private revision key survives retries. It is never sent to the
    // model, browser or delivery channels as raw evidence.
    $revision=$kind==='report'?$version:($state['roles'][$from]['proof']??'');
    $origin=$kind!=='request'&&$revision!==''?vp3_role_hash_v3([$state['scope'],$from,$revision]):'';
    $state['exchanges'][$id]=compact('id','from','to','kind','reason','at','count','baseline','origin')+
        ['received'=>0,'completed'=>0,'outcome'=>'pending'];
    if($siteProof!==null)$state['exchanges'][$id]+=['site_proof'=>$siteProof,'site_key'=>$siteKey];
    if($from==='ob1'&&$kind==='request'){
        $state['exchanges'][$id]+=['decision'=>match($reason){'expired_work'=>'recover','queued_work'=>'advance',default=>'inspect'},
            'decision_at'=>$at,'decision_reason'=>$reason];
    }
    return $id;
}

function vp3_loop_role_v1(string $epoch):array
{
    return ['authority'=>$epoch,'action'=>'watch','reason'=>'no_change','coverage'=>'unknown']+
        array_fill_keys(['at','next','cycles','waiting','running','expired','paused','found','inbox','sent',
            'received','inspections','blocked','changes','away_cycles','last_change','last_inspection','last_ob1',
            'last_report','last_work'],0);
}

/** Reduce an actual observation. Quiet roles have a slower rule clock. A
 * changed queue, a new report or a message bypasses that clock immediately. */
function vp3_loop_decide_v1(array &$r,array $facts,string $presence,int $now,bool $force):array
{
    $rule=vp3_loop_rule_v1($facts['id'],$facts);
    foreach(['waiting','running','expired','paused','coverage','found','inbox'] as $k){
        if($r[$k]!==$facts[$k])$force=true;
        $r[$k]=$facts[$k];
    }
    if($force||$r['next']<=$now){
        $r['at']=$now;$r['next']=$now+$rule['interval'];$r['cycles']++;
        $r['action']=$rule['action'];$r['reason']=$rule['reason'];
        if($rule['action']==='blocked')$r['blocked']++;
        if($presence==='away')$r['away_cycles']++;
    }
    return $rule;
}

function vp3_loop_reduce_v1(array $state,array $scope,array $epochs,array $rows,array $jobs,array $journal,
    string $presence,int $now,string $origin):array
{
    $management=$state['management']??null;
    $state=['scope'=>$scope,'conversation_id'=>$scope[2],'began'=>$state['began']??$now,'presence'=>$presence,
        'at'=>$now,'origin'=>$origin,'cycles'=>1+($state['cycles']??0),'roles'=>$state['roles']??[],
        'exchanges'=>$state['exchanges']??[],'site_seen'=>$state['site_seen']??[]];
    if(is_array($management))$state['management']=$management;
    $roles=&$state['roles'];
    foreach($epochs as $id=>$epoch)$roles[$id]??=vp3_loop_role_v1($epoch);
    $team=vp3_review_workload_v1([])+['reports'=>0,'found'=>0,'changed'=>false,'due'=>false,'finished'=>false];
    $pending=[];
    foreach($state['exchanges'] as $key=>$x){
        if($x['at']<=$now-VP3_LOOP_WINDOW_V1&&($x['completed']||!isset($x['site_proof']))){unset($state['exchanges'][$key]);continue;}
        if(!$x['completed'])$pending[$x['to']]=($pending[$x['to']]??0)+1;
    }
    $changedSources=[];
    foreach($epochs as $id=>$epoch){
        if($id==='ob1')continue;
        $r=&$roles[$id];
        $row=$rows[$id]??[];
        $coverage=$row['coverage']??(isset($rows[$id])?'unknown':'unavailable');
        if(!in_array($coverage,VP3_LOOP_COVERAGE_V1,true))$coverage='unknown';
        $counts=vp3_review_workload_v1($jobs[$id]['workload']??[]);
        foreach($counts as $key=>$value)$team[$key]+=$value;
        $report=$journal[$id]??[];
        $latest=$report['latest']??0;
        $newReport=$latest>$r['last_report']&&in_array($coverage,['ready','limited','queue_only'],true);
        $lastReview=$report['reviewed']??0;
        $ack=$lastReview>$r['last_ob1'];
        $reports=max((int)$newReport,$report['waiting']??0);
        $lastWork=(int)($row['last_work_epoch']??0);
        $finished=$lastWork>$r['last_work']&&$r['at']>0&&$lastWork>=$r['at']&&!$counts['running'];
        $checked=(int)($row['recent_checks'][0]['at']??$row['checked_epoch']??0);
        $inspected=$checked>$r['last_inspection'];
        // Keep the exact page count on the native receipt. The graph needs
        // a positive lower bound for the entire certified traversal.
        $found=max((int)($row['found']??0),(int)!empty($row['archive_has_findings']));
        $proof=$row['evidence']??'';
        $ready=$coverage==='ready'&&$proof!==''&&$checked>$now-VP3_LOOP_WINDOW_V1;
        $changed=$ready&&$proof!==($r['proof']??'')&&($found>0||isset($r['proof']));
        // Site assignments are dispatched independently below. Comparing
        // the composite digest here would turn album-only changes into native
        // requests for unrelated peers on a mixed page.
        $nativeCount=$found;
        if($ready&&!empty($row['native_page_pending'])){
            // A previous mixed receipt cannot identify which source just
            // changed. Preserve the last native baseline until reinspection.
            $changed=false;
        }elseif($ready&&isset($row['native_page_proof'])){
            $nativeCount=(int)$row['native_page_count'];
            $changed=$row['native_page_proof']!==($r['native_page_proof']??'')
                &&($nativeCount>0||isset($r['native_page_proof']));
            $r['native_page_proof']=$row['native_page_proof'];
        }elseif($ready)unset($r['native_page_proof']);
        $changedSources[$id]=$changed;
        $due=isset($rows[$id])&&max($row['next_review_epoch'],$row['retry_epoch']??0,$row['lease_until']??0)<=$now;
        $facts=$counts+compact('id','coverage','found','reports','changed','finished','due')+
            ['inbox'=>$pending[$id]??0,'verified_report_changed'=>$newReport,'eligible_peers'=>array_keys($rows)];
        $decision=vp3_loop_decide_v1($r,$facts,$presence,$now,$inspected||$changed||$newReport||$ack||$finished);
        if($inspected){$r['inspections']++;$r['last_inspection']=$checked;}
        if($ready)$r['proof']=$proof;
        if($newReport)$r['last_report']=$latest;
        $r['last_work']=max($r['last_work'],$lastWork);
        $r['last_ob1']=max($r['last_ob1'],$lastReview);
        if($changed||$newReport){
            $r['changes']++;$r['last_change']=$now;
            $kind=$newReport?'report':'finding';
            $why=$newReport?'new_report':($nativeCount?'changed_source':'cleared_source');
            // A → B → A is a real transition. Identical consecutive A checks
            // keep their sequence number and cannot produce another request.
            $version=$newReport?'report:'.$latest:'source:'.$proof.':'.$r['changes'];
            if($changed&&!$nativeCount){
                foreach($state['exchanges'] as &$shared){
                    if(!isset($shared['site_proof'])&&$shared['from']===$id&&$shared['kind']==='finding'&&!$shared['completed']){
                        $shared['completed']=$now;$shared['outcome']='withdrawn';
                    }
                }
                unset($shared);
            }
            $count=$newReport?1:$nativeCount;
            if(empty($row['site_only'])||$newReport)vp3_loop_send_v1($state,$id,'ob1',$kind,$why,$now,$count,$version);
            // A site-only inspection has its own scoped route. Do not fan out into unrelated default peers.
            foreach(!empty($row['site_only'])&&!$newReport?[]:$decision['peers'] as $peer){
                vp3_loop_send_v1($state,$id,$peer,$kind,$why,$now,$count,$version,
                    (int)($rows[$peer]['attempt_epoch']??0));
            }
        }
        // OB1 checks the entire team's workload independently of whether a
        // model is available. Coalesce a blocked queue into one recheck.
        $pressure=$counts['expired']?'expired_work':($counts['waiting']>0&&!$counts['running']?'queued_work':'');
        if($pressure!==''&&($r['pressure']??'')!==$pressure&&isset($rows[$id])){
            vp3_loop_send_v1($state,'ob1',$id,'request',$pressure,$now,$counts['expired']?:$counts['waiting'],
                'work:'.$state['cycles'],(int)$row['attempt_epoch']);
        }
        $r['pressure']=$pressure;
        $team['reports']+=$reports;
        $team['found']+=$found;
        $team['changed']=$team['changed']||$changed;
        $team['finished']=$team['finished']||$finished;
        $team['due']=$team['due']||$due;
        unset($r);
    }
    vp3_site_case_dispatch_v1($state,$rows,$now);
    $ob=&$roles['ob1'];
    $last=$journal['ob1']['reviewed']??0;
    $inbox=0;
    foreach($state['exchanges'] as $x)if(!$x['completed']&&$x['to']==='ob1')$inbox++;
    vp3_loop_decide_v1($ob,$team+['id'=>'ob1','inbox'=>$inbox,'coverage'=>'ready'],$presence,$now,
        $inbox>0||$last>$ob['last_ob1']||$team['finished']);
    $ob['last_ob1']=max($ob['last_ob1'],$last);
    if($inbox){$ob['changes']+=$inbox;$ob['last_change']=$now;}
    foreach($roles as &$r)$r['inbox']=0;
    unset($r);
    foreach($state['exchanges'] as &$x){
        if($x['completed'])continue;
        $to=$x['to'];$from=$x['from'];
        if($to==='ob1'){
            // Disposition belongs to this input. An unrelated team's expired
            // job must never turn a source clearance into a recovery order.
            // This is a local receipt. Only the journal can prove assessment.
            $x['received']=$x['completed']=$now;$ob['received']++;
            $x['decision_reason']=$x['reason'];$x['decision_at']=$now;
            $x['outcome']=$x['decision']=match($x['reason']){
                'cleared_source'=>'verify','new_report'=>'coordinate',
                'changed_source'=>isset($x['site_proof'])?'inspect':'compare',
                default=>'watch',
            };
            if(!empty($x['site_resolved']))$x['recovered_at']=$now;
            continue;
        }
        if(isset($x['held_since']))continue;
        if(!isset($rows[$to])||($from!=='ob1'&&!isset($rows[$from]))){
            $x['completed']=$now;$x['outcome']='withdrawn';continue;
        }
        if(!$x['received']&&isset($pending[$to])&&$x['at']<$now){
            $x['received']=$now;$x['outcome']='received';$roles[$to]['received']++;
        }
        $read=$roles[$to]['last_inspection'];
        $attempt=(int)$rows[$to]['attempt_epoch'];
        if($x['received']&&$attempt>$x['baseline']&&$attempt>=$x['at']&&$read>=$attempt&&empty($rows[$to]['lease'])){
            if(isset($x['site_proof'])&&empty($rows['connected-sites']['site_routes'][$x['site_key']]['verified'])){
                $roles[$to]['inbox']++;continue;
            }
            $x['outcome']=match(isset($x['site_proof'])?'ready':$roles[$to]['coverage']){
                // A different case inspected by this recipient cannot claim progress for this one.
                'ready'=>(isset($x['site_proof'])?in_array($x['site_delta']??'',['revised','resolved'],true):$changedSources[$to])?'changed':'unchanged',
                'limited','queue_only'=>'partial',default=>'unavailable',
            };
            $x['completed']=$now;
            if(isset($x['site_proof'])){
                if(!empty($rows['connected-sites']['site_routes'][$x['site_key']]['album_review'])
                    &&($state['site_seen'][$x['site_key']]['proof']??null)===$x['site_proof'])
                    $state['site_seen'][$x['site_key']]['verified_at']=$now;
                $x['decision_at']=$now;
                $x['decision']=!empty($x['site_resolved'])?'verify':'compare';
                $x['decision_reason']=!empty($x['site_resolved'])?'cleared_source':'peer_input';
                if(!empty($x['site_resolved']))$x['recovered_at']=$now;
            }
        }else $roles[$to]['inbox']++;
    }
    unset($x);
    // History is bounded separately from active assignments. Never evict
    // an unfinished specialist request to keep a more recent receipt.
    uasort($state['exchanges'],static fn($a,$b)=>[(int)!!$a['completed'],-$a['at'],$a['id']]
        <=>[(int)!!$b['completed'],-$b['at'],$b['id']]);
    $limit=max(192,count(array_filter($state['exchanges'],static fn($link)=>!$link['completed'])));
    $state['exchanges']=array_slice($state['exchanges'],0,$limit,true);
    return $state;
}

/** Independent of the worker clock and Chat presence. A probe that sees
 * a changed authority, coverage, source proof or inbox invalidates the retry. */
function vp3_loop_version_v13(array $epochs,array $rows,array $journal):string
{
    $sources=[];
    foreach($rows as $role=>$row)$sources[$role]=array_intersect_key($row,array_flip([
        'role_epoch','coverage','evidence','checked_epoch','attempt_epoch','last_work_epoch','found',
        'archive_has_findings','lease_until','retry_epoch','next_review_epoch']));
    ksort($epochs);ksort($sources);ksort($journal);
    return vp3_role_hash_v3([$epochs,$sources,$journal]);
}

/** Reserve a single retry on the committed observation. The management
 * transaction also rechecks policy, observed sources, cycle and owner facts.
 * A failed or partial pass is never counted as a complete decision. */
function vp3_loop_retry_management_v13(PDO $db,array $live,array $policy,array $scope,array $grants,
    array $epochs,array $prior,int $now):?string
{
    $at=$prior['at']??0;
    if(!$at||$at>$now||($prior['management']['at']??0)>=$at||empty($prior['version_v13'])
        ||isset($prior['management_retry_v13']))return null;
    require_once __DIR__.'/ddd-productivity-v1.php';
    require_once __DIR__.'/ob1-management-v1.php';
    if($now-$at>vp3_prod_cadence_v1($prior))return 'superseded';
    $retry=vp3_initiative_followthrough_transaction_v1($db,static function()use(
        $db,$live,$policy,$scope,$epochs,$prior,$at,$now
    ){
        vp3_initiative_owner_lock_v1($db,$live);
        [$current,$bound,$active,$authority]=vp3_loop_scope_v1($db,$live,$policy);
        if($authority!=$epochs||$bound!==$scope)return 'scope_changed';
        $saved=vp3_loop_load_v1($db,$scope,$epochs);
        if(($saved['at']??0)!==$at||($saved['cycles']??0)!==$prior['cycles']
            ||($saved['version_v13']??null)!==$prior['version_v13']||isset($saved['management_retry_v13'])
            ||($saved['management']['at']??0)>=$at)return 'superseded';
        $rows=vp3_loop_observations_v1($db,$scope,$active,$epochs);
        $journal=vp3_loop_journal_v1($db,$scope,$epochs,$now);
        $valid=$saved['version_v13']===vp3_loop_version_v13($epochs,$rows,$journal);
        $saved['management_retry_v13']=$valid?'reserved':'superseded';
        if(agent_brain_v122_upsert_system_memory($current,'initiative_sweep',VP3_LOOP_SUBJECT_V1,
            'Private specialist activity and handoffs.',$saved)<1)throw new RuntimeException('Retry reservation failed.');
        return $valid?$saved:'superseded';
    });
    if(!is_array($retry))return $retry;
    return vp3_mgmt_tick_v1($db,$live,$policy,$scope,$grants,$epochs,$retry);
}

/** A budget skip and a reservation refusal are different outcomes. */
function vp3_loop_debt_v30(array &$roles,array $dueAt,array $offered,array $claimed,array $accepted):void
{
    foreach($roles as $id=>&$role){
        $skipped=isset($dueAt[$id])&&!isset($offered[$id]);
        if($skipped){
            $role['unserved_since']=$dueAt[$id];
            $role['budget_skips']=min(65535,1+(int)($role['budget_skips']??0));
        }else unset($role['unserved_since'],$role['budget_skips']);
        if(isset($dueAt[$id])){
            $role['last_offer']=isset($accepted[$id])?'finished':(isset($claimed[$id])?'uncommitted':
                (isset($offered[$id])?'unreserved':'budget'));
        }
    }
    unset($role);
}

/** CLI only. The timer and scheduled worker share the same lease and reducer.
 * Source IO is outside the owner transaction. Native discovery performs its
 * own permission, lease and evidence checks before publishing the observation. */
function vp3_agent_loop_pass_v1(PDO $db,array $user,array $policy,int $now,string $origin):array
{
    if(PHP_SAPI!=='cli'||!in_array($origin,['timer','cron'],true)||$db->inTransaction())
        throw new LogicException('Server loop requires an independent worker.');
    [$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($db,$user,$policy);
    $prior=vp3_loop_load_v1($db,$scope,$epochs);
    try{
        $retry=vp3_loop_retry_management_v13($db,$live,$policy,$scope,$grants,$epochs,$prior,$now);
    }catch(Throwable $fault){
        if($db->inTransaction())throw $fault;
        $retry='unavailable';
    }
    if($retry!==null)$prior=vp3_loop_load_v1($db,$scope,$epochs);
    $retryStatus=$retry!==null?['management_retry'=>$retry]:[];
    if(($prior['at']??0)>$now-8)return ['state'=>'recent']+$retryStatus;
    $rows=vp3_loop_observations_v1($db,$scope,$grants,$epochs);
    $jobs=vp3_specialist_task_activity_v1($db,$scope[0],$scope[1],$grants,$policy,true);
    $sites=[];
    if(isset($rows['connected-sites'])){
        $sites=vp3_site_loop_views_v1($db,$live,$scope);
        vp3_site_case_routes_v1($rows,$sites);
    }
    $targets=vp3_loop_targets_v1($prior,$rows,$epochs,$jobs,$now);
    if(defined('STONEFELLOW_ROOT')&&is_file(__DIR__.'/ddd-windows-v10.php')){
        require_once __DIR__.'/ddd-windows-v10.php';
        try{vp3_ddd_cycle_v14($scope,$epochs,$rows,$targets,$prior);}
        catch(Throwable){vp3_ddd_observe_v10($scope[0],'save_failed',$scope[2],$scope[1]);}
    }
    $dueAt=[];
    foreach($targets as $id=>$target){
        $due=(int)($rows[$id]['next_review_epoch']??0);
        $carried=(int)($prior['roles'][$id]['unserved_since']??0);
        $dueAt[$id]=min($due>0&&$due<=$now?$due:$now,$target['urgent_since']??$now,
            $carried>($rows[$id]['attempt_epoch']??0)?$carried:$now);
    }
    // Claim only a single bounded slice at a time, never speculatively.
    // Leave room in the runner budget for committing and the next owner.
    $deadline=hrtime(true)+($origin==='timer'?700000000:350000000);
    $claimed=$accepted=$offered=[];
    foreach(array_chunk($targets,VP3_REVIEW_BATCH_V2,true) as $i=>$slice){
        if($i&&hrtime(true)>=$deadline)break;
        $offered+=$slice;
        $claims=vp3_review_reserve_v2($db,$live,$policy,[],[],false,$slice);
        if(!$claims)continue;
        $claimed+=$claims;
        $accepted+=vp3_review_discover_v2($db,$live,$policy,$claims,[]);
    }
    if($claimed){
        $rows=vp3_loop_observations_v1($db,$scope,$grants,$epochs);
        // The inspection can span a scope withdrawal or new site revision.
        if(isset($rows['connected-sites'])&&array_intersect(array_keys($claimed),['connected-sites','commerce','media','marketing',...VP3_ALBUM_LATER_V3]))
            $sites=vp3_site_loop_views_v1($db,$live,$scope);
        vp3_site_case_routes_v1($rows,$sites);
    }
    $now=time();
    $journal=vp3_loop_journal_v1($db,$scope,$epochs,$now);
    $presence=vp3_loop_presence_v1($db,$live,$scope[2]);
    $next=vp3_loop_reduce_v1($prior,$scope,$epochs,$rows,$jobs,$journal,$presence,$now,$origin);
    $next['version_v13']=vp3_loop_version_v13($epochs,$rows,$journal);
    vp3_loop_debt_v30($next['roles'],$dueAt,$offered,$claimed,$accepted);
    foreach($next['roles'] as $id=>&$role){
        $urgent=$targets[$id]['urgent_since']??$role['urgent_since']??0;
        if($urgent>$now-VP3_LOOP_WINDOW_V1&&$urgent>($rows[$id]['attempt_epoch']??0)&&!isset($accepted[$id]))
            $role['urgent_since']=$urgent;
        else unset($role['urgent_since']);
    }
    unset($role);
    $result=vp3_initiative_followthrough_transaction_v1($db,static function()use(
        $db,$live,$policy,$epochs,$scope,$prior,$next,$accepted
    ){
        vp3_initiative_owner_lock_v1($db,$live);
        [$current,,,$active]=vp3_loop_scope_v1($db,$live,$policy);
        if($active!=$epochs)return ['state'=>'authority_changed'];
        $stored=vp3_loop_load_v1($db,$scope,$epochs);
        if(($stored['cycles']??0)!==($prior['cycles']??0)||($stored['at']??0)!==($prior['at']??0)
            ||($stored['management']['at']??0)!==($prior['management']['at']??0))
            return ['state'=>'superseded'];
        // An assessment can record a prevention while the scanners run.
        if(isset($stored['management']['prevented'],$next['management'])){
            $next['management']['prevented']=($next['management']['prevented']??[])+$stored['management']['prevented'];
        }
        if(agent_brain_v122_upsert_system_memory($current,'initiative_sweep',VP3_LOOP_SUBJECT_V1,
            'Private specialist activity and handoffs.',$next)<1)throw new RuntimeException('Loop checkpoint write failed.');
        return ['state'=>'complete','cycles'=>$next['cycles'],'roles'=>count($active),'inspected'=>count($accepted)];
    });
    // Telemetry runs after the work commit. A slow or failed collector cannot
    // roll back a completed inspection or hold the Chat transaction open.
    if($result['state']==='complete'){
        if(is_file(__DIR__.'/ddd-windows-v10.php')){
            require_once __DIR__.'/ddd-windows-v10.php';
            $observations=[];
            foreach($dueAt as $id=>$due){
                $status=$accepted[$id]??(isset($claimed[$id])?'uncommitted':(isset($offered[$id])?'unreserved':'budget'));
                if($status==='ready'){
                    $before=$prior['roles'][$id]['proof']??null;
                    $after=$next['roles'][$id]['proof']??null;
                    $status=$before===null||$after===null?'baseline':($before===$after?'same':'changed');
                }
                $observations[$id]=[$status,max(0,$now-$due)];
            }
            vp3_ddd_observe_v10($scope[0],'loops',$scope[2],$scope[1],$scope[3],0,'',compact('origin','observations','rows')+['cycle'=>$next['cycles'],'exchanges'=>$next['exchanges']??[]]);
        }
        try{
            require_once __DIR__.'/ddd-productivity-v1.php';
            $result['productivity']=vp3_prod_capture_v1($db,$live,$policy,$scope,$grants,$epochs,$prior,$next);
        }catch(Throwable $fault){
            $result['productivity']='unavailable';
            error_log('DDD productivity capture failed ('.($fault instanceof PDOException?'database':'checkpoint').').');
        }
    }
    if(in_array($result['productivity']??null,['saved','partial'],true)){
        try{
            require_once __DIR__.'/ob1-management-v1.php';
            $result['management']=vp3_mgmt_tick_v1($db,$live,$policy,$scope,$grants,$epochs,$next);
        }catch(Throwable $fault){
            $result['management']='unavailable';
            error_log('OB1 management unavailable ('.($fault instanceof PDOException?'storage':'evaluation').').');
        }
    }
    return $result+$retryStatus;
}

/** Read only. Regenerate descriptions from packaged codes. Never return the
 * private fingerprints, permission generations, user content or work payloads. */
function vp3_agent_loop_diagnostics_v1(PDO $db,array $user,int $agent,int $cid,int $now,?callable $observeAccess=null):array
{
    $policy=vp3_initiative_policy_v1($user,$agent);
    if(empty($policy['enabled']))return ['status'=>'off'];
    if(($policy['conversation_id']??null)!==$cid||vp3_initiative_binding_agent_v1($policy)!==$agent)
        return ['status'=>'unavailable'];
    [, $scope,,$epochs]=vp3_loop_scope_v1($db,$user,$policy);
    // The dashboard may invalidate its own earlier optional section. Never
    // return grants, claim tokens or raw epochs as part of the public view.
    if($observeAccess!==null)$observeAccess($scope,$epochs);
    $state=vp3_loop_load_v1($db,$scope,$epochs);
    if(!$state)return ['status'=>'pending']+vp3_loop_worker_hint_v1($now);
    $labels=vp3_loop_labels_v1();
    $age=$now-(int)$state['at'];
    $origin=$state['origin']==='timer'?'timer':'cron';
    $interval=60;
    if($origin==='cron'&&function_exists('agent_runtime_v125_root')){
        require_once __DIR__.'/agent-worker-interval-v1.php';
        $dir=agent_runtime_v125_root().'/workers';
        $configured=vp3_worker_interval_read_v1($dir)['seconds']??null;
        if(!$configured&&function_exists('vp3_minute_status_v1'))
            $configured=vp3_minute_status_v1($now,$dir)['expected_seconds']??null;
        $interval=($configured?:60)+30;
    }
    $status=$age<0||$age>$interval?'late':'running';
    $out=compact('status','origin','labels')+['roles'=>[],'exchanges'=>[],
        'presence'=>in_array($state['presence'],['recent','away'],true)?$state['presence']:'unknown'];
    if($status==='late')$out+=vp3_loop_worker_hint_v1($now);
    $trace=$state['management']['trace']??[];
    if($trace){
        $out['management']=array_intersect_key($trace,array_flip(['at','partial','actions','omitted','assignments']));
        $out['management']['behind']=$trace['at']!==$state['at'];
    }
    try{$offers=vp3_loop_offers_v1($db,$scope,$epochs['ob1'],$now);}
    catch(Throwable){$offers=[];$out['offers_unavailable']=true;}
    foreach(['began','at','cycles'] as $k)$out[$k]=(int)$state[$k];
    foreach($state['roles'] as $id=>$r){
        $role=[];
        foreach(['action','reason'] as $k)$role[$k]=isset($labels[$r[$k]])?$r[$k]:'unknown';
        $role['coverage']=in_array($r['coverage'],VP3_LOOP_COVERAGE_V1,true)?$r['coverage']:'unknown';
        foreach(['at','next','cycles','waiting','running','expired','paused','found','inbox','sent','received',
            'inspections','blocked','changes','away_cycles','last_change','last_inspection','last_ob1'] as $k)
            $role[$k]=max(0,(int)$r[$k]);
        if(!empty($r['urgent_since']))$role['urgent_since']=max(0,(int)$r['urgent_since']);
        if(!empty($r['unserved_since'])){
            $role['unserved_since']=max(0,(int)$r['unserved_since']);
            $role['budget_skips']=min(65535,max(0,(int)$r['budget_skips']));
            $role['repeated_skip']=$role['budget_skips']>=2;
        }
        if(in_array($r['last_offer']??'', ['budget','unreserved','uncommitted','finished'],true))
            $role['last_offer']=$r['last_offer'];
        $check=$trace['checks'][$id]??null;
        if($check)$role+=['review_at'=>$check['at'],'review_state'=>$check['state']]+
            (isset($state['roles'][$check['peer']??''])?['review_peer'=>$check['peer']]:[]);
        $out['roles'][$id]=$role;
    }
    $out['decisions']=['routed'=>0,'held'=>0,'inspected'=>0,'verified_recovery'=>0,'deferred'=>max(0,(int)($state['site_deferred']??0))];
    $outcomes=['pending','received','changed','unchanged','partial','unavailable','withdrawn'];
    foreach($state['exchanges'] as $link){
        if(!preg_match('/^[a-f0-9]{12}$/D',$link['id'])||($link['at']<=$now-VP3_LOOP_WINDOW_V1&&($link['completed']||!isset($link['site_proof'])))
            ||!in_array($link['kind'],['report','finding','request'],true)||!isset($labels[$link['reason']])
            ||(!isset($labels[$link['outcome']])&&!in_array($link['outcome'],$outcomes,true)))continue;
        $e=array_intersect_key($link,array_flip(['id','from','to','reason','kind','outcome']));
        if(isset($labels[$link['decision']??''],$labels[$link['decision_reason']??''])){
            $e['decision']=$link['decision'];$e['decision_reason']=$link['decision_reason'];
            $e['decision_at']=max(0,(int)$link['decision_at']);
            if(!empty($link['held_since'])){
                $e['held_since']=max(0,(int)$link['held_since']);$out['decisions']['held']++;
            }elseif($link['outcome']!=='withdrawn'){
                ++$out['decisions']['routed'];
                if(in_array($link['outcome'],['changed','unchanged'],true))++$out['decisions']['inspected'];
                if(!empty($link['recovered_at'])){
                    $e['recovered_at']=(int)$link['recovered_at'];++$out['decisions']['verified_recovery'];
                }
            }
        }
        $e['purpose']=isset($link['site_proof'])?'Recheck the assigned site evidence at its current revision.':vp3_loop_purpose_v1($link['from'],$link['to']);
        foreach(['at','received','completed','count'] as $k)$e[$k]=(int)$link[$k];
        if($offers&&isset($offers[$offer=vp3_loop_offer_key_v1($scope,$link['id'])])){
            $e['offered_run']=(int)$offers[$offer];
            $verified=$trace['comparisons'][vp3_prod_id_v1($scope,'handoff',(string)$link['id'])]??null;
            if($verified===[$link['from'],$link['to'],$e['offered_run']])$e['compared_run']=$e['offered_run'];
        }
        $out['exchanges'][]=$e;
    }
    usort($out['exchanges'],static fn($a,$b)=>max($b['at'],$b['received'],$b['completed'])
        <=>max($a['at'],$a['received'],$a['completed']));
    return $out;
}

// Persist only opaque, scope-bound comparison identities. Offering a pair is
// not proof the planner used it; only a validated comparison can establish that.
function vp3_loop_offer_key_v1(array $scope,string $id):string
{
    require_once __DIR__.'/ddd-productivity-v1.php';
    return vp3_role_hash_v3([$scope,'offered',vp3_prod_id_v1($scope,'handoff',$id)]);
}

function vp3_loop_offers_v1(PDO $db,array $scope,string $authority,int $now):array
{
    $q=$db->prepare('SELECT evidence,run_id FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3."
        AND role_id='ob1' AND kind='peer_offer' AND authority=? AND expiry_epoch>? AND superseded_by IS NULL");
    $q->execute([...$scope,$authority,$now]);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

function vp3_loop_record_offers_v1(PDO $db,array $scope,array $epochs,array $links,int $run,int $now):void
{
    foreach($links as $to=>$peers)foreach($peers as $from=>$link){
        if(!isset($epochs[$from],$epochs[$to],$epochs['ob1'],VP3_LOOP_LINKS_V1[$from][$to]))continue;
        $proof=vp3_role_hash_v3([$scope,'offered',$link]);
        vp3_role_record_v3($db,$scope,'ob1','peer_offer',$proof,$epochs['ob1'],$proof,
            'offered',1,$now,$now,$now+VP3_LOOP_WINDOW_V1,$run);
    }
}

/** Enrich the next already-budgeted assessment with at most two possible
 * comparisons. No extra planner job, private content, inherited sources or
 * command. OB1 still needs two independently authorized items and the normal
 * decision validator. A peer check is not evidence that a link exists. */
function vp3_loop_comparisons_v1(PDO $db,array $scope,array $epochs,array $catalog,array $inputs,int $now,?array &$links=null,?array &$controls=null):array
{
    $links=$controls=[];
    $state=vp3_loop_load_v1($db,$scope,$epochs);
    if(!$state||!isset($state['roles']['ob1']))return [];
    $controls=$state['management']??[];
    // A successful assessment only consumes pairs actually put in that
    // request. A third, competing pair remains eligible on the next turn.
    $offered=vp3_loop_offers_v1($db,$scope,$epochs['ob1'],$now);
    // This is only a window for suggesting a comparison. Never extend the
    // validity of either source or consume a pair until a real review commits.
    $lookback=600;
    if(($state['origin']??null)==='cron'){
        $cadence=900;
        if(function_exists('agent_runtime_v125_root')){
            require_once __DIR__.'/agent-worker-interval-v1.php';
            $cadence=vp3_worker_interval_read_v1(agent_runtime_v125_root().'/workers')['seconds']??900;
        }
        $lookback=max($lookback,$cadence+75);
    }
    $candidates=[];
    foreach($state['exchanges'] as $link){
        $from=$link['from'];$to=$link['to'];
        if(!isset(VP3_LOOP_LINKS_V1[$from][$to])||!in_array($link['outcome'],['changed','unchanged'],true)
            ||$link['completed']<=$now-$lookback||$link['completed']>$now)continue;
        $stamp=vp3_loop_offer_key_v1($scope,$link['id']);
        if(isset($offered[$stamp]))continue;
        if(isset($link['management_source'])){
            require_once __DIR__.'/ob1-management-v1.php';
            if(!vp3_mgmt_current_v1($state,$from,$link['management_source']))continue;
        }elseif(!empty($link['origin'])){
            $rev=$link['kind']==='report'?'report:'.($state['roles'][$from]['last_report']??0):($state['roles'][$from]['proof']??'');
            if($rev===''||$link['origin']!==vp3_role_hash_v3([$scope,$from,$rev]))continue;
        }
        foreach([$from,$to] as $id){
            if(($catalog[$id]['review_access']['review']??'')!=='eligible'
                ||($inputs[$id]['evidence_count']??0)+($inputs[$id]['report_count']??0)<1)continue 2;
        }
        $mgmt=$state['management']??[];
        $score=($mgmt['until']??0)>$now?($mgmt['scores'][$from][$to]??50):50;
        $requested=($mgmt['consult'][$link['id']]??0)>$now;
        $candidates[]=[$requested?0:1,$link['outcome']==='changed'?0:1,-$score,$link['completed'],$from,$to,$link['id']];
    }
    sort($candidates);
    $out=[];$used=[];
    foreach($candidates as [,,,,$from,$to,$id]){
        if(isset($used[$from])||isset($used[$to]))continue;
        require_once __DIR__.'/ddd-productivity-v1.php';
        $links[$to][$from]=vp3_prod_id_v1($scope,'handoff',(string)$id);
        $out[]=['from'=>$from,'to'=>$to,'check'=>vp3_loop_purpose_v1($from,$to)];
        $used[$from]=$used[$to]=true;
        if(count($out)===2)break;
    }
    return $out;
}

/** A host pulse can help an administrator troubleshoot a missing receipt,
 * but must never be substituted for a specific owner's successful pass. */
function vp3_loop_worker_hint_v1(int $now):array
{
    if(!class_exists('Vp3CloudProcessV1',false)||!Vp3CloudProcessV1::canView()
        ||!function_exists('agent_runtime_v125_root'))return [];
    require_once __DIR__.'/agent-worker-timer-v1.php';
    $dir=agent_runtime_v125_root().'/workers';
    $config=vp3_worker_interval_read_v1($dir);
    if($config===null)return ['fault'=>'worker_settings_unavailable'];
    $file=$dir.'/agent-loop-v1.json';
    if(!is_link($dir)&&!is_link($file)&&is_file($file)){
        $host=json_decode((string)@file_get_contents($file,false,null,0,1024),true);
        if(($host['started']??0)>$now-90){
            if(($host['state']??null)==='schema_unavailable')return ['fault'=>'worker_schema_unavailable'];
            if(in_array($host['issue']??'', ['database','owner_pass','selector'],true))return ['fault'=>'host_'.$host['issue']];
            if(($host['state']??'')==='running'&&$now-$host['started']>20)return ['fault'=>'worker_interrupted'];
        }
    }
    if(!$config||!($config['timer']??true))return ['fault'=>'waiting_for_scheduled_worker'];
    $timer=vp3_timer_status_v1($dir,$now)['state']??'unavailable';
    return ['fault'=>match($timer){
        'running','starting'=>'waiting_for_owner_pass',
        'stopped'=>'cloud_timer_stopped','stalled'=>'cloud_timer_stalled',default=>'check_cloud_timer',
    }];
}
