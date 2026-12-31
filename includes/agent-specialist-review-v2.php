<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-continuity-v3.php';
require_once __DIR__.'/agent-specialist-diagnostics-v1.php';

const VP3_REVIEW_PAGED_V5=['education','coding','production','video','profile','commerce','marketing','advertising','github','development','annotation','mission',
    'connected-sites','hardware','location','eyes','fitness','tasks','transcripts'];

/** Only the server worker owns inspection state. A planner, task, event or browser cannot attest coverage. */
const VP3_REVIEW_LEASE_V2=90;
const VP3_REVIEW_BATCH_V2=6;
const VP3_REVIEW_SOURCE_PAGES_V12=4;
const VP3_REVIEW_PREFIX_V2='specialist-review-v2:';

function vp3_review_initial_v2(array $stamp,int $now):array
{
    return ['stamp'=>$stamp,'idle_since_epoch'=>$now,'last_work_epoch'=>0,'checked_epoch'=>0,
        'next_review_epoch'=>$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1,'outcome'=>'resting',
        'attempt_epoch'=>0,'retry_epoch'=>0,'failures'=>0,'coverage'=>'unobserved',
        'assignment'=>'none','pending'=>false,'handoff'=>false,'found'=>0];
}

function vp3_review_valid_v2(string $id,mixed $row,bool $legacy=false):bool
{
    if(!isset(vp3_specialist_catalog_v1()[$id])||!is_array($row)||($row['stamp']['id']??null)!==$id
        ||!is_string($row['stamp']['entitlement_revision']??null))return false;
    foreach(['generation','global_generation','account_generation'] as $field){
        if(!is_int($row['stamp'][$field]??null)||$row['stamp'][$field]<0)return false;
    }
    foreach(['idle_since_epoch','last_work_epoch','checked_epoch','next_review_epoch'] as $field){
        if(!is_int($row[$field]??null)||$row[$field]<0)return false;
    }
    if(!in_array($row['outcome']??null,['resting','paused','on_request','assigned','work_checked','review_queued','work_found','no_work'],true)
        ||(isset($row['assessment_run_id'])&&(!is_int($row['assessment_run_id'])||$row['assessment_run_id']<1)))return false;
    if(!in_array($row['outcome'],['paused','on_request'],true)&&$row['next_review_epoch']<1)return false;
    if($legacy)return true;
    foreach(['attempt_due_epoch','eligible_delay_seconds','attempt_gap_seconds','inactive_since_epoch'] as $field){
        if(isset($row[$field])&&(!is_int($row[$field])||$row[$field]<0))return false;
    }
    if(isset($row['archive_has_findings'])&&!is_bool($row['archive_has_findings']))return false;
    foreach(['source_pages','creative_pages'] as $field){
        if(!isset($row[$field]))continue;
        if(!is_array($row[$field])||count($row[$field])>VP3_REVIEW_SOURCE_PAGES_V12)return false;
        foreach($row[$field] as $page){
            if(!is_int($page['offset']??null)||$page['offset']<0||!is_array($page['keys']??null)||count($page['keys'])>24)return false;
            if(isset($page['at'])&&(!is_int($page['at'])||$page['at']<1))return false;
            if(isset($page['priority'])&&!is_bool($page['priority']))return false;
            foreach($page['keys'] as $digest)if(!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest))return false;
        }
    }
    if(isset($row['review_offset'])&&(!is_int($row['review_offset'])||$row['review_offset']<0))return false;
    if(isset($row['role_epoch'])&&(!is_string($row['role_epoch'])||!preg_match('/^[a-f0-9]{64}$/D',$row['role_epoch'])))return false;
    foreach(['attempt_epoch','retry_epoch','failures','found'] as $field){
        if(!is_int($row[$field]??null)||$row[$field]<0)return false;
    }
    if(!is_bool($row['handoff']??null)||!is_bool($row['pending']??null)
        ||!in_array($row['assignment']??null,['none','queued','admitted','unassigned'],true)
        ||!in_array($row['coverage']??null,['unobserved','ready','limited','unavailable','unconfigured','queue_only'],true))return false;
    if(isset($row['lease'])||isset($row['lease_until'])){
        if(!is_string($row['lease']??null)||!preg_match('/^[a-f0-9]{32}$/D',$row['lease'])
            ||($row['lease_until']??null)!==$row['attempt_epoch']+VP3_REVIEW_LEASE_V2)return false;
    }
    if($row['checked_epoch']>0&&(!is_string($row['evidence']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['evidence'])
        ||$row['checked_epoch']>=$row['attempt_epoch']+VP3_REVIEW_LEASE_V2))return false;
    return true;
}

/** The old subject remains an index for owner selection. Each role now has its own durable record. */
function vp3_review_load_v2(PDO $pdo,int $owner,int $agentId):array
{
    if($owner<1||$agentId<0)throw new InvalidArgumentException('Invalid specialist cycle scope.');
    $q=$pdo->prepare("SELECT subject,metadata_json FROM agent_memory_items WHERE user_id=? AND CAST(COALESCE(user_agent_id,0) AS CHAR)=?
        AND memory_type='initiative_sweep' AND (subject='specialist-work-cycle' OR subject LIKE 'specialist-review-v2:%')
        AND is_active=1 ORDER BY id DESC");
    $q->execute([$owner,(string)$agentId]);$parts=[];
    foreach($q as $record){
        $key=$record['subject'];
        if(!array_key_exists($key,$parts))$parts[$key]=json_decode((string)$record['metadata_json'],true,16);
    }
    if(!$parts)return [];
    $summary=$parts['specialist-work-cycle']??null;
    unset($parts['specialist-work-cycle']);
    $valid=is_array($summary)&&($summary['contract']??null)==='vp3.specialist-cycle.v1'
        &&($summary['owner_user_id']??null)===$owner&&($summary['agent_id']??null)===$agentId
        &&is_array($summary['specialists']??null)&&is_int($summary['next_review_epoch']??null)
        &&is_string($summary['binding_revision']??'');
    if(!$valid&&!$parts)throw new RuntimeException('Specialist review checkpoint is unavailable.',503);
    $split=$parts||($summary['split']??0)===2;
    $state=['owner_user_id'=>$owner,'agent_id'=>$agentId,'specialists'=>[],'invalid'=>[],
        'next_review_epoch'=>$valid?$summary['next_review_epoch']:0,'binding_revision'=>$valid?($summary['binding_revision']??''):''];
    // A torn or missing index can be rebuilt from individually scoped receipts.
    if(!$valid&&$parts){
        $bindings=[];
        foreach($parts as $record){
            if(is_string($record['binding_revision']??null))$bindings[$record['binding_revision']]=true;
        }
        if(count($bindings)===1)$state['binding_revision']=(string)array_key_first($bindings);
    }
    foreach(vp3_specialist_catalog_v1() as $id=>$definition){
        $part=$parts[VP3_REVIEW_PREFIX_V2.$id]??null;
        if(!$split&&!isset($summary['specialists'][$id]))continue;
        $row=$split?($part['progress']??null):$summary['specialists'][$id];
        if(($split&&(($part['contract']??null)!=='vp3.specialist-review.v2'||($part['owner']??null)!==$owner
            ||($part['agent']??null)!==$agentId||($part['role']??null)!==$id))
            ||!vp3_review_valid_v2($id,$row,!$split)){
            if(isset($summary['specialists'][$id])||isset($summary['quarantined'][$id])
                ||array_key_exists(VP3_REVIEW_PREFIX_V2.$id,$parts))$state['invalid'][$id]=true;
            continue;
        }
        if($split&&($part['binding_revision']??null)!==$state['binding_revision']){
            // Never carry a clock or outstanding offer between policy versions.
            $state['next_review_epoch']=0;
            continue;
        }
        if(!$split){
            // The old checked time conflated admissions and inspections. Preserve age, never import it as proof.
            $row=array_replace(vp3_review_initial_v2($row['stamp'],$row['idle_since_epoch']),array_intersect_key($row,
                array_flip(['idle_since_epoch','last_work_epoch','next_review_epoch','outcome','assessment_run_id'])));
            if(!in_array($row['outcome'],['on_request','paused'],true))$row['outcome']='resting';
        }
        $state['specialists'][$id]=$row;
    }
    if($split&&$state['specialists']){
        $state['next_review_epoch']=min($state['next_review_epoch'],vp3_review_next_v2($state['specialists'],time()));
    }
    $state['split']=$split;
    return $state;
}

function vp3_review_eligible_at_v2(array $row):int
{
    if(!$row['next_review_epoch'])return 0;
    return max($row['next_review_epoch'],$row['retry_epoch']??0,$row['lease_until']??0);
}
function vp3_review_next_v2(array $rows,int $now):int
{
    $times=array_filter(array_map('vp3_review_eligible_at_v2',$rows));
    return $times?min($times):$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
}

/** A change can advance a review, never prove that a source was read. */
function vp3_review_capture_checkpoint_v8(array $roles):array
{
    foreach(['production','video'] as $id){
        $row=$roles[$id]??null;
        if(!$row||empty($row['next_review_epoch'])||in_array($row['outcome'],['paused','on_request'],true))continue;
        // Leave an outstanding reservation or retry on its own clock.
        if(isset($row['lease'])||!empty($row['retry_epoch']))break;
        return [$id,(int)($row['attempt_epoch']??0)];
    }
    return ['',-1];
}

function vp3_review_save_v2(PDO $pdo,array $user,int $agentId,array $state):void
{
    if(!$pdo->inTransaction()||vp3_agent_memory_scope_current_v410($user)!==$agentId||$pdo!==db())
        throw new LogicException('Specialist checkpoints require the native locked owner/Agent scope.');
    $owner=(int)$user['id'];
    $prior=vp3_review_load_v2($pdo,$owner,$agentId);
    $index=[];
    foreach($state['specialists'] as $id=>$row){
        if(!vp3_review_valid_v2($id,$row)||isset($prior['invalid'][$id]))throw new RuntimeException('Invalid specialist progress.',503);
        if(empty($prior['split'])||($prior['binding_revision']??'')!==($state['binding_revision']??'')
            ||($prior['specialists'][$id]??null)!==$row){
            $record=['contract'=>'vp3.specialist-review.v2','owner'=>$owner,'agent'=>$agentId,'role'=>$id,
                'binding_revision'=>$state['binding_revision']??'','progress'=>$row];
            if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep',VP3_REVIEW_PREFIX_V2.$id,'Specialist review progress.',$record)<1)
                throw new RuntimeException('Specialist progress could not be saved.',503);
        }
        // Keep a compact legacy-readable index. V2 never accepts an index as an inspection receipt.
        $index[$id]=array_intersect_key($row,array_flip(['stamp','idle_since_epoch','last_work_epoch','checked_epoch',
            'next_review_epoch','outcome','assessment_run_id']));
    }
    $record=['contract'=>'vp3.specialist-cycle.v1','owner_user_id'=>$owner,'agent_id'=>$agentId,
        'capture_after_v8'=>vp3_review_capture_checkpoint_v8($state['specialists'])[1],
        'split'=>2,'quarantined'=>$prior['invalid']??[],'binding_revision'=>$state['binding_revision']??'','specialists'=>$index,'next_review_epoch'=>$state['next_review_epoch']];
    if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep','specialist-work-cycle','Specialist work discovery checkpoint.',$record)<1)
        throw new RuntimeException('Specialist review checkpoint could not be saved.',503);
}

function vp3_review_claim_v2(array &$row,int $now):?string
{
    $at=vp3_review_eligible_at_v2($row);
    if(!$at||$at>$now||in_array($row['outcome'],['on_request','paused'],true))return null;
    // A missed commit breaks continuity. Keep the cursor for fairness only.
    if(isset($row['lease']))unset($row['scan_v7'],$row['brief_scan']);
    $row['attempt_due_epoch']=$row['next_review_epoch'];
    $row['eligible_delay_seconds']=$now-$at;
    if($row['attempt_epoch'])$row['attempt_gap_seconds']=max(0,$now-$row['attempt_epoch']);
    $row['attempt_epoch']=$now;
    $row['lease_until']=$now+VP3_REVIEW_LEASE_V2;
    $row['lease']=bin2hex(random_bytes(16));
    return $row['lease'];
}

/** Record bounded coverage facts. Source contents, links, questions and model output stay in their native stores. */
function vp3_review_result_v2(string $id,array $snapshot):array
{
    $coverage=$snapshot['coverage'][$id]??null;
    if(!in_array($coverage,['ready','limited','unconfigured','queue_only'],true)
        ||isset($snapshot['failures'][$id])||!is_array($snapshot['items']??null))$coverage='unavailable';
    $versions=[];
    if(!empty($snapshot['items']))require_once __DIR__.'/agent-coordination-sources-v1.php';
    foreach(is_array($snapshot['items']??null)?$snapshot['items']:[] as $ref=>$item){
        if(!is_string($ref)||!is_array($item)||($item['specialist']??null)!==$id
            ||($item['ref']??null)!==$ref||!is_string($item['revision']??null)||!preg_match('/^[a-f0-9]{64}$/D',$item['revision'])
            ||vp3_coordination_source_owner_v4($ref)!==$id
            ||!vp3_coordination_source_ref_valid_v1($ref)){
            $coverage='unavailable';$versions=[];break;
        }
        if(!empty($item['limited'])&&$coverage==='ready')$coverage='limited';
        $versions[$ref]=$item['revision'];
    }
    ksort($versions);
    $failure=vp3_specialist_fault_public_v1(['stage'=>'inspection','code'=>$snapshot['failures'][$id]??null]);
    return ($failure?['reader_fault'=>$failure]:[])+['role'=>$id,'coverage'=>$coverage,'found'=>count($versions),
        'evidence'=>hash('sha256',json_encode([$id,$coverage,$versions],JSON_THROW_ON_ERROR))];
}

/** Export only fixed reason codes. No source names, keys, grant data or adapter errors. */
function vp3_review_detail_v7(array $data):array
{
    $safe=[];
    foreach(['native','catalog','inputs','watch','briefs','pages'] as $field){
        $code=$data[$field]??null;
        $allowed=match($field){
            'watch'=>['awaiting_first_observation','observed_current','worker_busy','watch_deferred','snapshot_unavailable'],
            'briefs'=>['scanning','reviewed','empty'],
            'pages'=>['scanning','confirming','restarting'],
            default=>['limited','unconfigured','unavailable','queue_only'],
        };
        if(in_array($code,$allowed,true))$safe[$field]=$code;
    }
    return $safe;
}

function vp3_review_workload_v1(mixed $counts):array
{
    $out=[];
    foreach(['waiting','running','expired','paused'] as $key){
        $n=is_array($counts)?($counts[$key]??0):0;
        $out[$key]=is_int($n)?min(1000000,max(0,$n)):0;
    }
    return $out;
}

/** Compare the native inspection with this role's last verified input and live
 * queue. A check is not an inference, a new assignment, or permission to post.
 * Shorter deadlines apply only to active work and materially changed evidence. */
function vp3_review_reflect_v1(array $row,array $result,int $now):array
{
    $counts=vp3_review_workload_v1($row['workload']??[]);
    $active=$counts['waiting']+$counts['running'];
    $changed=isset($row['evidence'])?$row['evidence']!==$result['evidence']:($result['found']>0||!empty($result['archive_has_findings']));
    $finished=$row['checked_epoch']>0&&($row['last_work_epoch']??0)>$row['checked_epoch']&&!$counts['running'];
    $backlog=$counts['waiting']>0&&$counts['running']===0;
    $reason=match(true){
        isset($row['queue_fault'])=>'verify_queue',
        $counts['expired']>0=>'recover_interrupted',
        $changed=>'changed_evidence',
        $finished=>'check_progress',
        $backlog=>'check_queue',
        $active>0=>'monitor_active',
        $counts['paused']>0=>'respect_pause',
        default=>'watch_sources',
    };
    $pressure=$active+($changed?$result['found']:0);
    $interval=match(true){
        $counts['expired']>0||isset($row['queue_fault'])||$pressure>=5=>30,
        $pressure>=2||$changed||$finished||$backlog=>60,
        $active>0=>120,
        default=>VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1,
    };
    return ['reason'=>$reason,'interval'=>$interval,'changed'=>$changed,'at'=>$now];
}

function vp3_review_finish_v2(array &$row,string $lease,array $result,int $now):bool
{
    if(($row['lease']??null)!==$lease||($row['lease_until']??0)<=$now||$row['attempt_epoch']>$now
        ||($result['role']??null)!==$row['stamp']['id']
        ||!in_array($result['coverage']??null,['ready','limited','unconfigured','unavailable','queue_only'],true)
        ||!is_int($result['found']??null)||$result['found']<0||!is_string($result['evidence']??null)
        ||!preg_match('/^[a-f0-9]{64}$/D',$result['evidence']))return false;
    if(in_array($result['role'],VP3_REVIEW_PAGED_V5,true)&&isset($result['review_offset'])
        &&in_array($result['coverage'],['limited','ready'],true)){
        if(!is_int($result['review_offset'])||$result['review_offset']<0)return false;
        $row['review_offset']=$result['review_offset'];
    }
    if($result['role']==='brainstorm'&&isset($result['brief_positions'])&&in_array($result['coverage'],['ready','limited'],true)){
        if(!is_array($result['brief_positions'])||count($result['brief_positions'])>32)return false;
        foreach($result['brief_positions'] as $role=>$hash){
            if(!is_string($role)||!preg_match('/^[a-z0-9-]{1,48}$/D',$role)
                ||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))return false;
        }
        $row['brief_positions']=$result['brief_positions'];
        $row['brief_scan']=$result['brief_scan']??null;
    }elseif($result['role']==='brainstorm'&&$result['coverage']!=='unavailable'){
        unset($row['brief_positions'],$row['brief_scan']);
    }
    unset($row['lease'],$row['lease_until']);
    $row['coverage']=$result['coverage'];$row['found']=$result['found'];
    unset($row['archive_has_findings']);
    if($result['coverage']==='ready'&&isset($result['archive_has_findings']))
        $row['archive_has_findings']=$result['archive_has_findings'];
    unset($row['reader_fault'],$row['coordination_fault']);
    foreach(['reader_fault','coordination_fault'] as $key){
        if($failure=vp3_specialist_fault_public_v1($result[$key]??null))$row[$key]=$failure;
    }
    $old=is_array($row['recent_checks']??null)?$row['recent_checks']:[];
    $row['recent_checks']=array_slice(array_merge([['at'=>$now,'ms'=>(int)($result['elapsed_ms']??0),
        'coverage'=>$row['coverage'],'found'=>$row['found'],'failure'=>$row['reader_fault']??$row['coordination_fault']??null]],$old),0,5);
    // A partial inspection can contain fresh, actionable work. Track its
    // fingerprint separately from verified coverage. Cursor movement alone
    // never starts a new assessment and a failed reader cannot grant access.
    unset($row['partial_changed']);
    if($result['coverage']==='limited'&&$result['found']>0&&empty($result['more_records'])
        &&empty($result['reader_fault'])&&empty($result['coordination_fault'])
        &&empty($result['coverage_detail']['pages'])){
        if(($row['partial_evidence']??null)!==$result['evidence']){
            $row['partial_changed']=true;
            $row['partial_evidence']=$result['evidence'];
            $row['partial_epoch']=$now;
        }
    }elseif($result['coverage']==='ready'){
        unset($row['partial_evidence'],$row['partial_epoch']);
    }
    unset($row['coverage_detail']);
    if($result['coverage']!=='ready'){
        $detail=vp3_review_detail_v7($result['coverage_detail']??[]);
        if(!empty($result['more_records']))$detail['pages']='scanning';
        if(!$detail)$detail['native']=$result['coverage'];
        $row['coverage_detail']=$detail;
    }
    if($result['coverage']!=='unconfigured')unset($row['inactive_since_epoch']);
    if($result['coverage']==='ready'){
        $row['reflection']=vp3_review_reflect_v1($row,$result,$now);
        $row['checked_epoch']=$now;$row['evidence']=$result['evidence'];
        $row['next_review_epoch']=$now+$row['reflection']['interval'];
        $row['failures']=0;$row['retry_epoch']=0;
    }elseif($result['coverage']==='unconfigured'){
        // A disconnected or unconfigured source has nothing to inspect yet.
        // Keep its history and poll for reactivation without certifying a read.
        $row['inactive_since_epoch']??=$now;
        $row['failures']=0;$row['retry_epoch']=$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
    }else{
        // A limited page or a workflow-only read leaves the source deadline outstanding.
        $row['failures']=min(5,$row['failures']+1);
        $row['retry_epoch']=$now+($result['coverage']==='queue_only'
            ?VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1:min(300,30*(1<<($row['failures']-1))));
    }
    // A bounded review that has more records is progress. It still receives no full coverage credit.
    if($result['coverage']==='limited'&&(!empty($result['more_records'])
        ||($row['coverage_detail']['pages']??null)==='confirming')){
        $row['failures']=0;
        $row['retry_epoch']=$now+30;
    }
    if(!empty($row['partial_changed'])){
        // Recheck changed inputs even after repeated incomplete scans.
        $row['retry_epoch']=min($row['retry_epoch'],$now+60);
    }
    // A partial catalog is not a storage fault. Jobs can continue while waiting
    // for missing inputs. Avoid leaving a large queue on a five-minute backoff.
    if($result['coverage']==='limited'&&!isset($row['reader_fault'])&&!isset($row['coordination_fault'])){
        $work=vp3_review_workload_v1($row['workload']??[]);
        $interval=match(true){
            $work['expired']>0||$work['waiting']>=5=>30,
            $work['waiting']>0=>60,
            $work['running']>0=>120,
            default=>VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1,
        };
        $row['retry_epoch']=min($row['retry_epoch'],$now+$interval);
    }
    // A failed recheck cannot re-offer stale material as a fresh handoff.
    $row['handoff']=$result['coverage']!=='unavailable';
    return true;
}

/** A plan can acknowledge a handoff. It cannot certify any source inspection. */
function vp3_review_assignment_v2(array &$row,int $runId,bool $admitted):void
{
    if(($row['assessment_run_id']??null)!==$runId)return;
    $row['assignment']=$admitted?'admitted':'unassigned';
    $row['outcome']=$admitted?'work_found':'resting';
    unset($row['assessment_run_id']);
}
/** Reserve a bounded slice under the native owner lock. No source or model call runs here. */
function vp3_review_reserve_v2(PDO $pdo,array $user,array $policy,array $omit=[],array $capture=[],bool $firstPass=false,?array $targets=null):array
{
    require_once __DIR__.'/agent-initiative-followthrough-v1.php';
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$omit,$capture,$firstPass,$targets){
        vp3_initiative_owner_lock_v1($pdo,$user);
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        $agent=vp3_initiative_binding_agent_v1($policy);
        $now=time();
        $cycle=vp3_specialist_cycle_tick_v1($pdo,$live,$policy,$now,false,$targets!==null);
        // Discovery can start on the first authorized worker pass. The
        // independent invitation policy still limits owner interruptions.
        if($firstPass)foreach($cycle['specialists'] as $id=>&$initial){
            if($initial['attempt_epoch']===0&&$initial['next_review_epoch']>$now
                &&empty($initial['retry_epoch'])&&empty($initial['lease'])&&$initial['coverage']==='unobserved'){
                $initial['next_review_epoch']=$now;
                $cycle['due'][]=$id;
            }
        }
        unset($initial);
        // Compare against the locked checkpoint. Never reset another worker's
        // lease, a retry, a disabled reader or the order of older due work.
        if($capture&&$capture===vp3_review_capture_checkpoint_v8($cycle['specialists'])
            &&$capture[1]>=0&&$capture[1]<$now&&!in_array($capture[0],$cycle['due'],true)){
            $cycle['specialists'][$capture[0]]['next_review_epoch']=$now;
            $cycle['due'][]=$capture[0];
        }
        // Only a server loop can request an extra inspection. Compare its
        // observed attempt and grant under lock. A lease, retry or paused
        // reader always wins, including when a different worker got here first.
        $early=[];
        if($targets!==null){
            $cycle['due']=[];
            foreach($targets as $id=>$target){
                $row=$cycle['specialists'][$id]??null;
                if(!$row||!$row['next_review_epoch']||$row['stamp']!==$target['stamp']
                    ||$row['attempt_epoch']!==$target['attempt']||($row['retry_epoch']??0)>$now
                    ||($row['lease_until']??0)>$now||$row['attempt_epoch']>$now-30)continue;
                $cycle['due'][]=$id;
            }
        }
        $claims=[];
        foreach(array_diff($cycle['due'],$omit) as $id){
            if(count($claims)>=VP3_REVIEW_BATCH_V2)break;
            $stamp=$cycle['specialists'][$id]['stamp'];
            try{$epoch=vp3_role_epoch_v3($live,$id,$stamp);}
            catch(RuntimeException $error){
                $cycle['specialists'][$id]['coverage']='unavailable';
                $cycle['specialists'][$id]['reader_fault']=vp3_specialist_fault_v1($error,'eligibility');
                $cycle['specialists'][$id]['retry_epoch']=$now+60;
                $cycle['specialists'][$id]['handoff']=false;
                continue;
            }
            if($targets!==null){
                if($epoch!==$targets[$id]['epoch'])continue;
                if($cycle['specialists'][$id]['next_review_epoch']>$now){
                    $early[$id]=$cycle['specialists'][$id]['next_review_epoch'];
                    $cycle['specialists'][$id]['next_review_epoch']=$now;
                }
            }
            $token=vp3_review_claim_v2($cycle['specialists'][$id],$now);
            if($token!==null){
                $claims[$id]=compact('token','stamp','epoch');
                if(isset($early[$id]))$claims[$id]['original_due']=$early[$id];
                $saved=$cycle['specialists'][$id];
                if(in_array($id,VP3_REVIEW_PAGED_V5,true)&&($saved['role_epoch']??null)===$epoch)
                    $claims[$id]['review_offset']=$saved['review_offset']??0;
                if($id==='brainstorm'&&($saved['role_epoch']??null)===$epoch&&is_array($saved['brief_positions']??null)){
                    $claims[$id]['brief_positions']=$saved['brief_positions'];
                    if(is_array($saved['brief_scan']??null))$claims[$id]['brief_scan']=$saved['brief_scan'];
                }
            }
        }
        $cycle['next_review_epoch']=vp3_review_next_v2($cycle['specialists'],$now);
        vp3_review_save_v2($pdo,$live,$agent,$cycle);
        return $claims;
    });
}

/** A coordination scan can serve an existing claim only if it ran during this pass and committed. */
function vp3_review_observations_v2(array $snapshot):array
{
    if(!is_array($snapshot['items']??null)||!is_array($snapshot['coverage']??null))return [];
    $out=[];
    foreach($snapshot['coverage'] as $id=>$coverage){
        if(!isset(vp3_specialist_catalog_v1()[$id]))continue;
        $one=$snapshot;
        $one['items']=array_filter($snapshot['items']??[],static fn($item)=>($item['specialist']??null)===$id);
        $out[$id]=vp3_review_result_v2($id,$one);
        if($id==='canvas'&&(!empty($snapshot['canvas_scan']['more_apps'])||!empty($snapshot['canvas_scan']['remaining'])))
            $out[$id]['more_records']=true;
    }
    return $out;
}

/** The recent feed deliberately rotates or truncates these two collections.
 * Advance the worker's own cursor under its bound claim. A missing, restricted
 * or stale read cannot be upgraded by reaching the last page. */
function vp3_review_window_v1(PDO $pdo,array $user,array $policy,string $id,array $claim):array
{
    $live=vp3_initiative_access_v1($pdo,$user,$policy);
    vp3_specialist_runtime_assert_v1($pdo,$live,$id,true,$claim['stamp']);
    $offset=$claim['review_offset']??0;
    $snapshot=vp3_coordination_sources_v1($pdo,$live,$policy,specialistOnly:$id,reviewOffset:$offset);
    $result=vp3_review_result_v2($id,$snapshot);
    if(!in_array($result['coverage'],['limited','ready'],true))return $result;
    $page=$snapshot['review_page']??null;
    if(!is_int($page['next']??null)||($page['next']!==0&&$page['next']<=$offset)
        ||!preg_match('/^[a-f0-9]{64}$/D',$page['inventory']??''))return vp3_review_result_v2($id,[]);
    $next=$page['next'];
    $complete=$result['coverage']==='ready';
    if($offset||$next){
        $result['coverage']='limited';
        $result['evidence']=vp3_role_hash_v3([$result['evidence'],$page['inventory']]);
    }
    if(!$complete)$result['coverage_detail']['native']='limited';
    return $result+['source_page'=>$offset,'review_offset'=>$next,'more_records'=>$next>0,'page_complete'=>$complete];
}

/**
 * An offset by itself never proves full coverage. Compare two contiguous, complete
 * traversals in the same role generation. A missing page, an incomplete source or a
 * changed page breaks the proof. Store constant-size digests, never an archive of rows.
 * The item count continues to describe the current inspection, not distinct records.
 */
function vp3_review_scan_v7(array $row,array $result,string $epoch,int $now):array
{
    $offset=$result['source_page']??null;$next=$result['review_offset']??null;
    if(!in_array($result['role']??null,VP3_REVIEW_PAGED_V5,true)||($result['coverage']??null)!=='limited'
        ||($result['page_complete']??false)!==true||!is_int($offset)||$offset<0||!is_int($next)
        ||($next!==0&&$next<=$offset)||(!$next&&!$offset)
        ||!is_string($result['evidence']??null)||!preg_match('/^[a-f0-9]{64}$/D',$result['evidence']))return [$result,null];
    $same=($row['role_epoch']??null)===$epoch;
    if($offset!==($same?($row['review_offset']??0):0))return [$result,null];
    $prior=$same?($row['scan_v7']??null):null;
    if(!is_array($prior)||!is_int($prior['at']??null)||$prior['at']>$now
        ||$now-$prior['at']>=VP3_INSPECTION_TTL_V7)$prior=null;
    // Bound the age of the first page of each traversal, not just the
    // most recent page. Advancing a cursor never refreshes an old digest.
    $started=$offset?($prior['started']??$prior['at']??null):$now;
    if(!is_int($started)||$started>$now||$now-$started>=VP3_INSPECTION_TTL_V7)return [$result,null];
    $reference=$prior['reference']??null;
    $referenceAt=$prior['reference_at']??$prior['at']??null;
    if(!is_int($referenceAt)||$referenceAt>$started||$now-$referenceAt>=VP3_INSPECTION_TTL_V7)$reference=null;
    // Never combine an older build's partial traversal with a new whole-archive claim.
    // The boolean is separate from the count, since a catalog can repeat on every page.
    $positive=$result['found']>0;
    if(!$offset)$hash=vp3_role_hash_v3(['archive-v12',$epoch,$result['role']]);
    elseif(($prior['next']??null)===$offset&&is_string($prior['hash']??null)&&is_bool($prior['positive']??null)){
        $hash=$prior['hash'];
        $positive=$positive||$prior['positive'];
    }else return [$result,null];
    $hash=vp3_role_hash_v3([$hash,$offset,$next,$result['evidence'],$result['found'],$positive]);
    if($next)return [$result,['hash'=>$hash,'next'=>$next,'positive'=>$positive,'reference'=>$reference,
        'reference_at'=>$referenceAt,'started'=>$started,'at'=>$now]];
    if($reference===$hash){
        $result['coverage']='ready';
        $result['evidence']=$hash;
        $result['archive_has_findings']=$positive;
    }else{
        $result['coverage_detail']['pages']='confirming';
    }
    return [$result,['reference'=>$hash,'reference_at'=>$started,'next'=>0,'at'=>$now]];
}

/**
 * Retain the two freshest pages plus up to two older native lookups. Prefer a
 * page with an unresolved blocker, then the earliest outstanding page. Keys
 * are opaque digests. A later planner must reread them under live authority.
 */
function vp3_review_pages_v12(array $pages,array $result,int $now):array
{
    $offset=$result['source_page'];
    $next=$result['review_offset']??0;
    $pages=array_values(array_filter($pages,static fn($p)=>$p['offset']!==$offset
        &&($next||$p['offset']<$offset)&&($p['at']??$now)>$now-VP3_INSPECTION_TTL_V7&&($p['at']??$now)<=$now));
    $keys=array_slice($result['source_keys'],0,24);
    if($keys)$pages[]=['offset'=>$offset,'keys'=>$keys,'at'=>$now,'priority'=>!empty($result['page_priority'])];
    if(count($pages)<=VP3_REVIEW_SOURCE_PAGES_V12)return $pages;
    $recent=array_splice($pages,-2);
    usort($pages,static fn($a,$b)=>((int)($b['priority']??false)<=>(int)($a['priority']??false))?:$a['offset']<=>$b['offset']);
    return array_merge(array_slice($pages,0,VP3_REVIEW_SOURCE_PAGES_V12-2),$recent);
}

/** A short, fenced commit. A replaced, revoked or expired claim has no authority to advance a clock. */
function vp3_review_commit_v2(PDO $pdo,array $user,array $policy,array $claims,array $results):array
{
    require_once __DIR__.'/agent-initiative-followthrough-v1.php';
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$claims,$results){
        vp3_initiative_owner_lock_v1($pdo,$user);
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        $agent=vp3_initiative_binding_agent_v1($policy);
        $state=vp3_review_load_v2($pdo,(int)$live['id'],$agent);$changed=false;
        if(($state['binding_revision']??null)!==$policy['revision'])return [];
        $access=vp3_specialist_cycle_access_v1($pdo,$live);$accepted=[];$now=time();
        foreach($claims as $id=>$claim){
            if(!isset($state['specialists'][$id],$results[$id])||empty($access[$id]['allowed'])
                ||$claim['stamp']!==vp3_specialist_runtime_stamp_v1($access[$id])
                ||$claim['stamp']!==$state['specialists'][$id]['stamp'])continue;
            try{$epoch=vp3_role_epoch_v3($live,$id,$access[$id]);}catch(RuntimeException $error){$epoch=null;}
            $row=&$state['specialists'][$id];
            if(!$epoch||$epoch!==($claim['epoch']??null)){
                if(($row['lease']??null)===$claim['token']){
                    unset($row['lease'],$row['lease_until']);
                    unset($row['scan_v7']);
                    $row['retry_epoch']=$now+1;$row['handoff']=false;$changed=true;
                }
                unset($row);
                continue;
            }
            $due=$row['next_review_epoch'];
            if(($row['role_epoch']??null)!==$epoch){
                unset($row['brief_positions'],$row['brief_scan'],$row['review_offset'],$row['inactive_since_epoch']);
            }
            [$results[$id],$scan]=vp3_review_scan_v7($row,$results[$id],$epoch,$now);
            if(!$scan&&$results[$id]['coverage']==='limited'&&($results[$id]['source_page']??0)>0
                &&($results[$id]['review_offset']??null)===0){
                // A broken traversal cannot treat its final page as new evidence.
                $results[$id]['coverage_detail']['pages']='restarting';
            }
            $unchanged=isset($claim['original_due'])&&($row['role_epoch']??'')===$epoch
                &&$row['coverage']==='ready'&&$results[$id]['coverage']==='ready'
                &&($row['evidence']??null)===$results[$id]['evidence']&&$row['found']===$results[$id]['found'];
            $handoff=$row['handoff']??false;
            if(vp3_review_finish_v2($row,$claim['token'],$results[$id],$now)){
                if($scan!==null)$row['scan_v7']=$scan;
                else unset($row['scan_v7']);
                if(isset($row['creative_pages'])){
                    $row['source_pages']??=$row['creative_pages'];
                    unset($row['creative_pages']);
                }
                if(($row['role_epoch']??null)!==$epoch||($results[$id]['coverage']==='ready'&&!$scan)
                    ||!empty($results[$id]['reset_pages']))
                    unset($row['source_pages']);
                if(isset($results[$id]['source_keys'])&&in_array($row['coverage'],['ready','limited'],true)){
                    $row['source_pages']=vp3_review_pages_v12($row['source_pages']??[],$results[$id],$now);
                }
                $row['role_epoch']=$epoch;
                $accepted[$id]=$results[$id]['coverage'];
                // An unchanged early read must neither postpone the ordinary
                // review nor manufacture another OB1 assessment request.
                if($unchanged){
                    $row['next_review_epoch']=min($row['next_review_epoch'],$claim['original_due']);
                    $row['handoff']=$handoff;
                }elseif(vp3_role_ready_v3($pdo))vp3_role_inspection_v3($pdo,vp3_role_scope_v3($live,$policy),$id,$claim,$results[$id],$due,$now);
            }
            unset($row);
        }
        if($accepted||$changed){
            $state['next_review_epoch']=vp3_review_next_v2($state['specialists'],$now);
            vp3_review_save_v2($pdo,$live,$agent,$state);
        }
        return $accepted;
    });
}

function vp3_review_discover_v2(PDO $pdo,array $user,array $policy,array $claims,array $observations,?array $coordinationFault=null):array
{
    if(!$claims)return [];
    require_once __DIR__.'/agent-stoneward-cases-v1.php';
    if(function_exists('vp3_site_pass_v2'))vp3_site_pass_v2('start');
    try{
        $results=vp3_review_read_slice_v12($pdo,$user,$policy,$claims,$observations,$coordinationFault);
        if(function_exists('vp3_site_recheck_pass_v2'))vp3_site_recheck_pass_v2($results);
    }finally{
        if(function_exists('vp3_site_pass_v2'))vp3_site_pass_v2('end');
    }
    $saveStart=hrtime(true);
    try{return vp3_review_commit_v2($pdo,$user,$policy,$claims,$results);}
    finally{if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('db.review_save',$saveStart);}
}

function vp3_review_read_slice_v12(PDO $pdo,array $user,array $policy,array $claims,array $observations,?array $coordinationFault):array
{
    require_once __DIR__.'/agent-coordination-sources-v1.php';
    $sources=array_column(vp3_coordination_source_registry_v1(),'sweep','specialist');
    $results=[];
    foreach($claims as $id=>$claim){
        $reviewStart=hrtime(true);
        // There is no generic source permission. Respect the adapter, private scope and current grant.
        try{
            if(in_array($id,['research','brainstorm'],true)){
                require_once __DIR__.'/agent-specialist-discovery-v5.php';
                $results[$id]=vp3_specialist_discovery_v5($pdo,$user,$policy,$id,$claim);
            }elseif(in_array($id,['education','app-suggestions','coding'],true)){
                require_once __DIR__.'/agent-specialist-apps-v5.php';
                $results[$id]=vp3_app_discovery_v5($pdo,$user,$policy,$id,$claim);
            }elseif(in_array($id,['production','video','media','image-generator'],true)){
                require_once __DIR__.'/agent-specialist-creative-v5.php';
                $results[$id]=vp3_creative_discovery_v5($pdo,$user,$policy,$id,$claim,$observations[$id]??null);
            }elseif(in_array($id,['profile','commerce','marketing','advertising'],true)){
                require_once __DIR__.'/agent-specialist-business-v5.php';
                $results[$id]=vp3_business_discovery_v5($pdo,$user,$policy,$id,$claim,$observations[$id]??null);
            }elseif(in_array($id,['github','development','annotation','mission'],true)){
                require_once __DIR__.'/agent-specialist-delivery-v5.php';
                $results[$id]=vp3_delivery_discovery_v5($pdo,$user,$policy,$id,$claim,$observations[$id]??null);
            }elseif(in_array($id,['connected-sites','hardware','location','eyes','fitness'],true)){
                require_once __DIR__.'/agent-specialist-connected-v5.php';
                $results[$id]=vp3_connected_discovery_v5($pdo,$user,$policy,$id,$claim,$observations[$id]??null);
            }elseif(in_array($id,['tasks','transcripts'],true)
                &&(!isset($observations[$id])||$observations[$id]['coverage']==='limited')){
                $results[$id]=vp3_review_window_v1($pdo,$user,$policy,$id,$claim);
            }elseif(isset($observations[$id])){
                $results[$id]=$observations[$id];
                if(in_array($id,['tasks','transcripts'],true)&&$results[$id]['coverage']==='ready')
                    $results[$id]['review_offset']=0;
            }elseif(isset($sources[$id])&&$sources[$id]!=='never'){
                $live=vp3_initiative_access_v1($pdo,$user,$policy);
                vp3_specialist_runtime_assert_v1($pdo,$live,$id,true,$claim['stamp']);
                $snapshot=vp3_coordination_sources_v1($pdo,$live,$policy,specialistOnly:$id);
                $results[$id]=vp3_review_result_v2($id,$snapshot);
            }else{
                // The workload query succeeded in the reservation. A role with no registered source
                // reader may still submit work to OB1, but it gets no claim of full domain coverage.
                $results[$id]=vp3_review_result_v2($id,['coverage'=>[$id=>'queue_only'],'items'=>[]]);
            }
            if(function_exists('vp3_album_review_v3'))
                vp3_album_review_v3($pdo,$user,$policy,$id,$claim,$results[$id]);
        }catch(Throwable $error){
            $results[$id]=vp3_review_result_v2($id,[]);
            $results[$id]['reader_fault']=vp3_specialist_fault_v1($error,'inspection');
            if(function_exists('agent_runtime_v125_trace'))agent_runtime_v125_trace('initiative.role_read_failed',
                ['specialist'=>$id,'error_class'=>get_class($error)]);
        }finally{
            if(isset($results[$id])){
                $results[$id]['elapsed_ms']=(int)round((hrtime(true)-$reviewStart)/1000000);
                if($coordinationFault)$results[$id]['coordination_fault']=$coordinationFault;
            }
            if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('review.'.$id,$reviewStart);
        }
    }
    return $results;
}

/** The executive can consume checked handoffs later, including ones produced while it was busy. */
function vp3_review_handoffs_v2(PDO $pdo,array $user,array $policy):array
{
    $state=vp3_review_load_v2($pdo,(int)$user['id'],vp3_initiative_binding_agent_v1($policy));
    $state['due']=[];
    if(($state['binding_revision']??null)!==$policy['revision'])return $state;
    $access=vp3_specialist_cycle_access_v1($pdo,$user);
    $pending=[];$heads=[];$now=time();
    if(vp3_role_ready_v3($pdo)){
        foreach(vp3_role_waiting_v7($pdo,vp3_role_scope_v3($user,$policy),$now) as $entry)
            $pending[$entry['role_id']][$entry['authority']]=$entry;
    }
    foreach($state['specialists'] as $id=>$row){
        if((!$row['handoff']&&empty($pending[$id]))||empty($access[$id]['allowed'])
            ||$row['stamp']!==vp3_specialist_runtime_stamp_v1($access[$id]))continue;
        try{$epoch=vp3_role_epoch_v3($user,$id,$access[$id]);}
        catch(RuntimeException $error){continue;}
        if(isset($row['role_epoch'])&&$row['role_epoch']!==$epoch)continue;
        $entry=$pending[$id][$epoch]??null;
        if(!$entry&&!$row['handoff'])continue;
        $state['due'][]=$id;
        // Hand changed evidence to the executive on this worker pass. Exact
        // batch identity and the existing pending-plan fence prevent replays.
        if($row['handoff']&&$row['coverage']==='limited'&&!empty($row['partial_changed'])
            &&($row['partial_epoch']??0)>=$row['attempt_epoch'])$state['inspection_due']=true;
        if($row['handoff']&&$row['coverage']==='ready'
            &&in_array($row['reflection']['reason']??null,['changed_evidence','check_progress','recover_interrupted'],true)
            &&($row['reflection']['at']??null)===$row['checked_epoch']){
            $state['inspection_due']=true;
        }
        if($entry){
            $heads[$id]=(int)$entry['first_id'];
            if($entry['oldest']<=$now-VP3_INSPECTION_WAIT_V7)$state['inspection_due']=true;
        }
    }
    if($heads)$state['inspection_batch']=vp3_role_hash_v3($heads);
    return $state;
}
/** DDD receives only current, scoped counters and timestamps. Never export leases, proofs or source records. */
function vp3_review_diagnostics_v2(PDO $pdo,array $user,array $policy,int $now,?array &$projection=null):array
{
    $state=vp3_review_load_v2($pdo,(int)$user['id'],vp3_initiative_binding_agent_v1($policy));
    if(empty($policy['enabled'])||($state&&$state['binding_revision']!==$policy['revision']))return [];
    require_once __DIR__.'/agent-review-decisions-v8.php';
    $access=vp3_specialist_cycle_access_v1($pdo,$user);
    $rules=vp3_review_rules_v8($pdo,$user,vp3_initiative_binding_agent_v1($policy));
    $out=['roles'=>[],'oldest_wait_seconds'=>0,'overdue'=>0,'awaiting_ob1'=>0,'invalid'=>0,
        'inactive'=>0,'partial'=>0,'complete'=>0,'failed'=>0,'queue_only'=>0,'unobserved'=>0,
        'active_overdue'=>0,'oldest_active_wait_seconds'=>0,
        'worker_overdue'=>0,'oldest_worker_wait_seconds'=>0,'retrying'=>0,'inspecting'=>0,
        'authority'=>vp3_review_rights_v8($access,$rules)];
    require_once __DIR__.'/agent-specialist-starters-v1.php';
    require_once __DIR__.'/agent-finding-engagement-v1.php';
    $out['engagement_routes']=vp3_engagement_routes_v2($out['authority']);
    $out['onboarding']=vp3_starter_status_v1($pdo,$user,vp3_initiative_binding_agent_v1($policy),(int)$policy['conversation_id'],$policy,$access);
    if(!$state)return $out;
    $progress=vp3_role_progress_v3($pdo,$user,$policy,$access,$now,$proof);
    try{$out['decisions']=vp3_review_latest_v8($pdo,$user,$policy,$access,$rules['revision']??'unavailable',$proof);}
    catch(PDOException $error){$out['decisions']=null;}
    // This internal bundle is for the owner projection only. Never return it to a client.
    if(func_num_args()>4)$projection=compact('state','access','progress');
    if(isset($progress['ob1']))$out['ob1']=$progress['ob1'];
    foreach($access as $id=>$permission){
        if(empty($permission['allowed']))continue;
        if(isset($state['invalid'][$id])){
            $out['roles'][$id]=['coverage'=>'invalid'];++$out['invalid'];continue;
        }
        $row=$state['specialists'][$id]??null;
        if(!$row||$row['stamp']!==vp3_specialist_runtime_stamp_v1($permission))continue;
        $due=$row['next_review_epoch'];
        $facts=vp3_specialist_review_facts_v1($row,$now);
        $kind=match($row['coverage']){
            'unconfigured'=>'inactive','limited'=>'partial','ready'=>'complete','unavailable'=>'failed',
            'queue_only'=>'queue_only',default=>'unobserved',
        };
        ++$out[$kind];
        if(in_array($facts['phase'],['due','inspection_interrupted'],true)){
            $out['worker_overdue']++;
            $out['oldest_worker_wait_seconds']=max($out['oldest_worker_wait_seconds'],$facts['worker_wait_seconds']);
        }elseif($facts['phase']==='retry_scheduled')$out['retrying']++;
        elseif($facts['phase']==='inspecting')$out['inspecting']++;
        $role=['diagnostics'=>$facts,'coverage'=>$row['coverage'],'awaiting_ob1'=>$row['handoff'],'assignment'=>$row['assignment'],
            'checking'=>($row['lease_until']??0)>$now,'pending'=>$row['pending']];
        foreach(['attempt_epoch'=>'attempt','checked_epoch'=>'checked','next_review_epoch'=>'due','retry_epoch'=>'retry'] as $field=>$label){
            if($row[$field]>0)$role[$label]=gmdate(DATE_ATOM,$row[$field]);
        }
        foreach(['eligible_delay_seconds','attempt_gap_seconds'] as $field){
            if(isset($row[$field]))$role[$field]=$row[$field];
        }
        if(isset($row['attempt_due_epoch']))$role['attempt_due']=gmdate(DATE_ATOM,$row['attempt_due_epoch']);
        if(is_array($row['coverage_detail']??null))$role['coverage_detail']=vp3_review_detail_v7($row['coverage_detail']);
        if(isset($progress[$id]))$role['report_progress']=$progress[$id];
        if(!empty($progress[$id]['waiting_inspection']))$role['awaiting_ob1']=true;
        if($role['awaiting_ob1'])++$out['awaiting_ob1'];
        if($due>0&&$due<=$now){
            $out['oldest_wait_seconds']=max($out['oldest_wait_seconds'],$now-$due);
            ++$out['overdue'];
            if($kind!=='inactive'){
                $out['oldest_active_wait_seconds']=max($out['oldest_active_wait_seconds'],$now-$due);
                ++$out['active_overdue'];
            }
        }
        if($id==='brainstorm'&&schema_metadata_table_exists($pdo,'agent_workflow_runs')){
            require_once __DIR__.'/agent-specialist-discovery-v5.php';
            try{$role['brief']=vp3_brainstorm_progress_v5($pdo,$user,$policy,$now);}
            catch(Throwable $error){$role['brief']=['state'=>'unavailable'];}
        }
        $out['roles'][$id]=$role;
    }
    return $out;
}
