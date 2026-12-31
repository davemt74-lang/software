<?php
declare(strict_types=1);
require_once __DIR__.'/ddd-proof-v13.php';
require_once __DIR__.'/ddd-reliability-v30.php';

// DDD is a passive observer. No test is allowed to request a worker pass,
// write a Chat message, wake a provider, or alter any notification setting.
const VP3_DDD_GAP_V10=120;
const VP3_DDD_QUIET_V10=90;
const VP3_DDD_ARM_V10=600;
// A queued initiative wake may still run 300 seconds after the last Chat signal.
const VP3_DDD_WAKE_V10=300;

function vp3_ddd_path_v10(int $owner):string
{
    if($owner<1||!defined('STONEFELLOW_ROOT'))throw new RuntimeException('Private test storage unavailable.');
    return STONEFELLOW_ROOT.'/private/runtime-v125/ddd-tests-v10/owner-'.$owner;
}

// A short per-owner lock covers JSON only. Source reads run outside this lock.
// Store the latest pair, plus an in-progress run. A failed retest never
// destroys a completed run. Files contain counts and timestamps only.
function vp3_ddd_store_v10(int $owner,callable $work,bool $create=false):mixed
{
    $base=vp3_ddd_path_v10($owner);
    $dir=dirname($base);
    if(!$create&&!is_file($base.'.json'))return null;
    if(is_link($dir)||(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))
        ||is_link($base.'.lock')||is_link($base.'.json')||!($lock=@fopen($base.'.lock','c+')))
        throw new RuntimeException('Test storage unavailable.');
    try{
        // History is optional. Never let a slow diagnostic writer take a
        // heartbeat or an execution lease hostage.
        $until=hrtime(true)+12000000;
        while(!flock($lock,LOCK_EX|LOCK_NB)){
            if(hrtime(true)>=$until)throw new RuntimeException('Test storage busy.',503);
            usleep(750);
        }
        $state=[];
        if(is_file($base.'.json')){
            $raw=file_get_contents($base.'.json',false,null,0,524289);
            if(!is_string($raw)||strlen($raw)>524288||!is_array($state=json_decode($raw,true,32,JSON_THROW_ON_ERROR)))
                throw new RuntimeException('Unreadable test history.');
        }
        $old=$state;
        $value=$work($state);
        if($old!==$state){
            $encoded=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            if(strlen($encoded)>524288)throw new RuntimeException('Test storage full.');
            $tmp=$base.'.'.bin2hex(random_bytes(10)).'.tmp';
            try{
                if(@file_put_contents($tmp,$encoded)!==strlen($encoded)||!@chmod($tmp,0600)||!@rename($tmp,$base.'.json'))
                    throw new RuntimeException('Test storage write failed.');
            }finally{if(file_exists($tmp))@unlink($tmp);}
        }
        return $value;
    }finally{fclose($lock);}
}

function vp3_ddd_begin_v10(array &$state,array $scope,string $access,string $settings,string $mode,int $minutes,int $now,int $interval=0):void
{
    if(!in_array($mode,['open','closed'],true)||!in_array($minutes,[30,35,40,45],true))
        throw new InvalidArgumentException('Unknown test.',422);
    if(isset($state['active']))throw new RuntimeException('Another test is active.',409);
    if(($state['access']??'')!==$access)$state=['access'=>$access,'runs'=>[]];
    $start=$now+($mode==='open'?1:VP3_DDD_QUIET_V10);
    // The second distinct mode completes a pair. Repeating either mode
    // after a finished pair creates a new generation, even with identical settings.
    $other=$state['runs'][$mode==='open'?'closed':'open']??[];
    $pending=$state['pair_pending']??null;
    $reuse=$pending!==null&&($other['pair']??'')===$pending&&$other['settings']===$settings
        &&$minutes===$other['minutes']&&empty($other['settings_changed'])&&empty($state['invalidated'][$other['mode']]);
    $pair=$reuse?$pending:bin2hex(random_bytes(8));
    $state['pair_pending']=$pair;
    $state['active']=['pair'=>$pair,'build'=>vp3_ddd_build_v13(),'id'=>bin2hex(random_bytes(12)),'mode'=>$mode,'minutes'=>$minutes,'requested'=>$now,
        'agent'=>$scope[1],'chat'=>$scope[2],'revision'=>$scope[3],'settings'=>$settings,
        'start'=>$start,'end'=>$start+$minutes*60,'last_chat'=>$now,'beats'=>0,'hidden'=>0,'max_gap'=>0,
        'loops'=>0,'sweeps'=>0,'jobs'=>0,'worker_ms'=>0,'first_worker'=>0,'last_worker'=>0,'longest_worker_gap'=>0,
        'series'=>array_fill_keys(['loops','jobs','late_jobs'],['first'=>0,'last'=>0,'longest'=>0,'count'=>0]),
        'plan_jobs'=>0,'prepare_jobs'=>0,'carry_in'=>0,
        'interval'=>$interval,'first_progress'=>0,'last_progress'=>0,'longest_progress_gap'=>0,
        'outcome'=>'running','reason'=>''];
}

// Window boundaries are integer UTC seconds [start,end). The grace period
// includes the departure beacon. A subsequent return ends a closed sample
// before the returning request can cause any work to be counted.
function vp3_ddd_tick_v10(array &$state,int $now,string $event='clock',int $chat=0,int $agent=-1,string $revision='',int $ms=0,string $capability='',array $detail=[]):void
{
    if(!isset($state['active']))return;
    $r=&$state['active'];
    if($r['outcome']!=='running'||$now<$r['requested'])return;
    $closed=$r['mode']==='closed';
    $signal=in_array($event,['visit','beat','hidden','depart'],true);
    $until=min($now,$r['end']);
    $stop=static function(string $why,int $cut)use(&$r):void{
        $r['outcome']='interrupted';$r['reason']=$why;$r['end']=max($r['start'],min($r['end'],$cut));
        unset($r['metrics'],$r['sampled']);
    };
    if(!$closed&&$until-$r['last_chat']>VP3_DDD_GAP_V10){$stop('heartbeat_gap',$r['last_chat']+1);return;}
    if($now>=$r['end']){
        $r['outcome']='complete';
        if(!$closed)$r['max_gap']=max($r['max_gap'],$r['end']-$r['last_chat']);
        return;
    }
    if($event==='dispatch'){
        if($now>=$r['start']&&$chat===$r['chat']&&$agent===$r['agent']&&$revision===$r['revision'])
            vp3_ddd_dispatch_record_v30($r,$now,$detail);
        return;
    }
    if($event==='grant_change'){
        $r['settings_changed']=true;
        $r['grant_changes']=1+($r['grant_changes']??0);
        return;
    }
    if($signal&&$event!=='visit'&&($closed||($chat===$r['chat']&&$agent===$r['agent']))){
        vp3_ddd_signal_v14($r,$event,$detail);
        if(!$closed&&($event==='hidden'||$event==='depart')&&$now<=$r['last_chat'])$r['hidden']++;
    }
    if($event==='expect'||$event==='loops'){
        if($chat===$r['chat']&&$agent===$r['agent']&&$revision===$r['revision']){
            if(isset($detail['access'])&&$detail['access']!==$state['access']){$r['settings_changed']=true;return;}
            if($event==='loops'&&isset($detail['cycle'])){
                if(($r['last_cycle']??0)>=$detail['cycle'])return;
                $r['last_cycle']=$detail['cycle'];
            }
            vp3_ddd_cycle_record_v14($r,$now,$event,$detail);
        }
        if($event==='expect')return;
    }
    if($signal&&$closed){
        if($now>=$r['start']){$stop('chat_returned',$now);return;}
        if($now-$r['requested']>=VP3_DDD_ARM_V10){$stop('chat_still_open',$r['start']);return;}
        $r['last_chat']=max($now,$r['last_chat']);
        $r['start']=$r['last_chat']+VP3_DDD_QUIET_V10;
        $r['end']=$r['start']+$r['minutes']*60;
        return;
    }
    if($signal&&!$closed&&$chat===$r['chat']&&($agent<0||$agent===$r['agent'])
        &&in_array($event,['beat','hidden','depart'],true)&&$now>$r['last_chat']){
        $r['max_gap']=max($r['max_gap'],$now-$r['last_chat']);
        $r['last_chat']=$now;$r['beats']++;
        if($event!=='beat')$r['hidden']++;
    }
    if($event==='foreground'&&$now>=$r['start']&&$chat===$r['chat']&&$agent===$r['agent']&&$revision===$r['revision']){
        if($closed){$stop('chat_returned',$now);return;}
        vp3_ddd_attempt_record_v13($r,$now,$detail,'foreground');return;
    }
    if($event==='save_failed'&&$chat===$r['chat']&&$agent===$r['agent'])$r['proof_gap']=true;
    if($now<$r['start']||!in_array($event,['loops','sweeps','jobs'],true)||$agent!==$r['agent']
        ||($chat>0&&$chat!==$r['chat'])||($revision!==''&&$revision!==$r['revision']))return;
    if($event!=='sweeps'&&($chat!==$r['chat']||$revision!==$r['revision']))return;
    if($event==='jobs'&&isset($detail['pass'])){
        $count=count($r['proof']['attempts']??[]);
        vp3_ddd_attempt_record_v13($r,$now,$detail,$detail['origin']??'');
        if(count($r['proof']['attempts']??[])===$count)return;
    }
    if(!$r['first_worker'])$r['first_worker']=$now;
    if($r['last_worker'])$r['longest_worker_gap']=max($r['longest_worker_gap'],$now-$r['last_worker']);
    $r['last_worker']=max($r['last_worker'],$now);$r[$event]++;
    if($event==='jobs')$r['worker_ms']+=max(0,$ms);
    // Only committed passes can supply observations. Keep versioned counts,
    // never message text, source identifiers or unbounded event lists.
    $origin=$detail['origin']??'';
    if(in_array($origin,['timer','cron','cloud','wake','continuation'],true)){
        if($event==='jobs'&&is_bool($detail['ok']??null)){
            $r['execution'][$origin]??=['ok'=>0,'unsuccessful'=>0,'late_ok'=>0,'started_inside_ok'=>0];
            $outcome=$detail['ok']?'ok':'unsuccessful';
            ++$r['execution'][$origin][$outcome];
            $began=isset($detail['pass'])?min($detail['began'],$detail['claimed']):$now-(int)ceil(max(0,$ms)/1000);
            if($detail['ok']&&(!isset($detail['pass'])||!empty($detail['committed']))&&$began>=$r['start']){
                ++$r['execution'][$origin]['started_inside_ok'];
                if($closed&&$began>$r['last_chat']+VP3_DDD_WAKE_V10)++$r['execution'][$origin]['late_ok'];
            }
        }elseif($event==='loops'){
            $r['cycle_sources'][$origin]=1+($r['cycle_sources'][$origin]??0);
            $allowed=function_exists('vp3_specialist_catalog_v1')?array_column(vp3_specialist_catalog_v1(),'id'):[];
            foreach($detail['observations']??[] as $role=>$observation){
                if(!in_array($role,$allowed,true)||!is_array($observation))continue;
                $status=$observation[0]??null;
                if(!in_array($status,['changed','same','baseline','limited','queue_only','unconfigured','unavailable',
                    'unknown','uncommitted','unreserved','budget'],true))$status='unknown';
                $x=&$r['service'][$role];
                $x['due']=1+($x['due']??0);
                $x[$status]=1+($x[$status]??0);
                $x['max_wait']=max($x['max_wait']??0,(int)($observation[1]??0));
                unset($x);
            }
        }
    }
    if(isset($r['series'][$event])){
        $series=[$event];
        if($event==='jobs'){
            if($capability==='initiative.plan')$r['plan_jobs']++;
            if($capability==='initiative.prepare')$r['prepare_jobs']++;
            // Use a conservative lower bound, excluding boundary-spanning
            // work. Completion time cannot identify which process woke it.
            $began=isset($detail['pass'])?min($detail['began'],$detail['claimed']):$now-(int)ceil(max(0,$ms)/1000);
            if($began<$r['start'])$r['carry_in']++;
            if($closed&&$began>$r['last_chat']+VP3_DDD_WAKE_V10)$series[]='late_jobs';
        }
        foreach($series as $key){
            $sample=&$r['series'][$key];
            if(!$sample['first'])$sample['first']=$now;
            if($sample['last'])$sample['longest']=max($sample['longest'],$now-$sample['last']);
            $sample['last']=max($now,$sample['last']);
            $sample['count']++;
            unset($sample);
        }
    }
    // A sweep visit says nothing about whether this binding committed a
    // cycle or ran an initiative job. Keep independent time series.
    if($event!=='sweeps'&&isset($r['first_progress'])){
        if(!$r['first_progress'])$r['first_progress']=$now;
        if($r['last_progress'])$r['longest_progress_gap']=max($r['longest_progress_gap'],$now-$r['last_progress']);
        $r['last_progress']=max($r['last_progress'],$now);
    }
}

// Heartbeats and workers must remain available during upgrades or a disk outage.
function vp3_ddd_observe_v10(int $owner,string $event,int $chat=0,int $agent=-1,string $revision='',int $ms=0,string $capability='',array $detail=[]):void
{
    if($owner<1||!defined('STONEFELLOW_ROOT'))return;
    try{
        $now=time();
        vp3_ddd_store_v10($owner,static function(array &$state)use($now,$event,$chat,$agent,$revision,$ms,$capability,$detail){
            vp3_ddd_tick_v10($state,$now,$event,$chat,$agent,$revision,$ms,$capability,$detail);
        });
    }catch(Throwable){
        // Even when the data file was full or locked, leave a minimal loss marker.
        try{$path=vp3_ddd_path_v10($owner);if(is_file($path.'.json'))@touch($path.'.gap');}catch(Throwable){}
        error_log('DDD test observation unavailable.');
    }
}

function vp3_ddd_public_v10(array $state,int $now,string $settings):array
{
    $public=static function(array $r)use($now,$settings):array{
        $r['evidence']=vp3_ddd_proof_summary_v13($r);
        if(!empty($r['signal_gap'])||!empty($r['competing_session'])||
            (!empty($r['tracked'])&&$r['mode']==='closed'&&empty($r['departed'])))$r['evidence']['repeated']=false;
        $r['leadership']=vp3_ddd_compare_v14($r,$now);
        $r['reliability']=vp3_ddd_reliability_v30($r,$now);
        unset($r['dispatch'],$r['dispatch_clock'],$r['last_cycle'],$r['proof'],$r['expected'],$r['document'],$r['sequence'],$r['sites'],$r['coverage'],$r['obligations'],$r['prior_holds']);
        $r['settings_match']=hash_equals($r['settings'],$settings);
        unset($r['agent'],$r['chat'],$r['revision'],$r['settings']);
        if($r['mode']==='closed'&&$r['outcome']==='running'&&$now<$r['start'])$r['outcome']='armed';
        $r['elapsed']=max(0,min($now,$r['end'])-$r['start']);
        $r['worker_observed']=$r['first_worker']>0;
        $r['worker_progress']=$r['worker_observed']&&(!empty($r['first_progress'])
            ||(!isset($r['first_progress'])&&($r['loops']||$r['jobs'])));
        $r['progress_gap']=!empty($r['first_progress'])?max($r['first_progress']-$r['start'],$r['longest_progress_gap'],
            $r['start']+$r['elapsed']-$r['last_progress']):null;
        // Only certify repeated coverage against a known configured cadence.
        // A single legitimate cycle can still be compared as a limited sample.
        $interval=$r['interval']??0;
        $r['regular_progress']=$interval&&$r['progress_gap']!==null
            ?($r['last_progress']-$r['first_progress']>=max(1,$interval-3)&&$r['progress_gap']<=$interval+30):null;
        foreach($r['series']??[] as $key=>$sample){
            $from=$key==='late_jobs'?$r['last_chat']+VP3_DDD_WAKE_V10:$r['start'];
            $gap=$sample['count']?max($sample['first']-$from,$sample['longest'],$r['start']+$r['elapsed']-$sample['last']):null;
            $r['series'][$key]['gap']=$gap;
            $r['series'][$key]['regular']=$interval&&$gap!==null
                ?($sample['last']-$sample['first']>=max(1,$interval-3)&&$gap<=$interval+30):null;
        }
        if($r['mode']==='open')unset($r['series']['late_jobs']);
        return $r;
    };
    $runs=[];
    foreach($state['runs']??[] as $mode=>$run)$runs[$mode]=$public($run);
    $active=isset($state['active'])?$public($state['active']):null;
    $comparable=isset($runs['open'],$runs['closed'])&&$runs['open']['minutes']===$runs['closed']['minutes']
        &&$runs['open']['settings_match']&&$runs['closed']['settings_match']
        &&$runs['open']['outcome']==='complete'&&$runs['closed']['outcome']==='complete'
        &&$runs['closed']['worker_progress']&&$runs['open']['beats']>0
        &&empty($runs['open']['metrics']['partial'])&&empty($runs['closed']['metrics']['partial'])
        &&isset($runs['open']['metrics']['totals'],$runs['closed']['metrics']['totals']);
    // Retained snapshots can still be inspected. Never certify an old
    // generation, partial evidence or changed settings as the new comparison.
    $current=$comparable&&empty($state['invalidated'])&&!$active&&empty($state['last_issue'])&&!empty($runs['open']['pair'])
        &&$runs['open']['pair']===($runs['closed']['pair']??null);
    foreach($runs as $r)if(!empty($r['proof_gap'])||!empty($r['settings_changed'])||!empty($r['signal_gap'])||!empty($r['competing_session'])
        ||(!empty($r['tracked'])&&$r['mode']==='closed'&&empty($r['departed']))
        ||empty($r['build'])||$r['build']!==vp3_ddd_build_v13()||!empty($r['hidden']))$current=false;
    $matched=$current&&$runs['open']['leadership']['matched_commits']>0
        &&$runs['closed']['leadership']['matched_commits']>0;
    $execution=$current&&$runs['open']['evidence']['commits']>0&&$runs['closed']['evidence']['independent']>0;
    $coverage=$current&&$runs['open']['reliability']['complete']&&$runs['closed']['reliability']['complete'];
    return ['all_specialists_served'=>$coverage,'matched_workers'=>$matched,'current_pair'=>$current,'repeated_independent'=>$execution&&$runs['closed']['evidence']['repeated'],
        'execution_comparable'=>$execution,'now'=>$now,'active'=>$active,'runs'=>(object)$runs,'comparable'=>$comparable,
        'last_issue'=>$state['last_issue']??null,'grace'=>VP3_DDD_QUIET_V10];
}

function vp3_ddd_test_scope_v10(PDO $db,array $user,int $agent,int $chat):array
{
    require_once __DIR__.'/agent-loop-v1.php';
    $policy=vp3_initiative_policy_v1($user,$agent);
    if(empty($policy['enabled'])||($policy['conversation_id']??null)!==$chat||vp3_initiative_binding_agent_v1($policy)!==$agent)
        throw new RuntimeException('Open the linked private Chat.',403);
    [$live,$scope,,$epochs]=vp3_loop_scope_v1($db,$user,$policy);
    ksort($epochs);
    $access=vp3_role_hash_v3([$scope,$epochs]);
    require_once __DIR__.'/agent-coordination-rules-v1.php';
    $rules=vp3_coordination_rules_v1($db,$live,$agent);
    $dir=STONEFELLOW_ROOT.'/private/runtime-v125/workers';
    require_once __DIR__.'/agent-worker-interval-v1.php';
    $interval=vp3_worker_interval_read_v1($dir);
    $grants=[];
    if(schema_metadata_table_exists($db,'music_provider_ops_receipts_v2')){
        $q=$db->prepare("SELECT site_id,grant_id,scopes,site_revision,schedule_json FROM music_provider_ops_v1
            WHERE owner_id=? AND access_state='active' ORDER BY site_id,grant_id");
        $q->execute([(int)$user['id']]);$grants=$q->fetchAll(PDO::FETCH_NUM);
    }
    $versions=vp3_ddd_site_versions_v13($db,(int)$user['id']);
    $settings=vp3_role_hash_v3([vp3_ddd_build_v13(),$versions,$grants,$policy,$rules['revision']??'', $interval['revision']??null,
        $interval['seconds']??null,$interval['timer']??null]);
    return [$live,$policy,$scope,$access,$settings,$interval['seconds']??0,isset($epochs['media']),$versions];
}

// Current consent is evaluated at read time. Never serialize site identity,
// track details, credentials or the current snapshot in a historical window.
function vp3_ddd_media_snapshot_v10(PDO $db,int $owner):?array
{
    try{
        require_once __DIR__.'/agent-media-stoneward-v1.php';
        if(!vp3_connected_sites_report_ready_v1($db)||!vp3_stoneward_schema_ready_v1($db))return null;
        $counts=['consent'=>0,'verified'=>0,'on_demand'=>0,'playable'=>0,'unavailable'=>0,'last_verified'=>null];
        foreach(vp3_stoneward_media_rows_v1($db,$owner) as $row){
            ++$counts['consent'];
            if($row['state']==='on_demand')++$counts['on_demand'];
            if(in_array($row['state'],['authorization_required','unavailable'],true))++$counts['unavailable'];
            if((int)$row['verified_at']<=0)continue;
            ++$counts['verified'];
            $counts['last_verified']=max((int)$row['verified_at'],(int)$counts['last_verified']);
            if($row['state']==='ready'&&!empty($row['saved']['track']['id']))++$counts['playable'];
        }
        return $counts;
    }catch(Throwable){return null;}
}

/** Sample the observer connection once on arming. No session variable changes.
 * A worker can use a different isolation level for a particular transaction. */
function vp3_ddd_database_v10(PDO $db):array
{
    $engine=$isolation='unknown';
    try{
        $driver=$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if($driver==='sqlite')return ['engine'=>'SQLite','isolation'=>'unknown'];
        if($driver==='mysql'){
            $version=(string)$db->getAttribute(PDO::ATTR_SERVER_VERSION);
            $engine=stripos($version,'mariadb')!==false?'MariaDB':'MySQL';
            $field=$engine==='MariaDB'||version_compare($version,'5.7.20','<')?'tx_isolation':'transaction_isolation';
            $level=strtoupper((string)$db->query('SELECT @@SESSION.'.$field)->fetchColumn());
            if(in_array($level,['READ-UNCOMMITTED','READ-COMMITTED','REPEATABLE-READ','SERIALIZABLE'],true))$isolation=$level;
        }
    }catch(Throwable){}
    return compact('engine','isolation');
}

function vp3_ddd_tests_v10(PDO $db,array $user,int $agent,int $chat,string $action,string $mode,int $minutes,string $id):array
{
    [$live,$policy,$scope,$access,$settings,$interval,$media,$versions]=vp3_ddd_test_scope_v10($db,$user,$agent,$chat);
    $owner=(int)$user['id'];
    $now=time();
    $database=$action==='start'?vp3_ddd_database_v10($db):null;
    $expected=$action==='start'?vp3_ddd_expected_v13($db,$live,$policy,$now+($mode==='open'?1:VP3_DDD_QUIET_V10)):[];
    $gap=(int)@filemtime(vp3_ddd_path_v10($owner).'.gap');
    $state=vp3_ddd_store_v10($owner,static function(array &$s)use($access,$scope,$settings,$now,$mode,$minutes,$id,$action,$interval,$expected,$versions,$gap,$database){
        foreach(['active','open','closed'] as $modeKey){
            if($modeKey==='active'&&isset($s['active']))$run=&$s['active'];
            elseif(isset($s['runs'][$modeKey]))$run=&$s['runs'][$modeKey];
            else continue;
            if($run){
                if($run['settings']!==$settings){
                    if($modeKey==='active')$run['settings_changed']=true;
                    else $s['invalidated'][$modeKey]=true;
                }
                if($gap&&$gap>=$run['requested']&&$gap<$run['end'])$run['proof_gap']=true;
            }
            unset($run);
        }

        vp3_ddd_tick_v10($s,$now);
        if(isset($s['active'])&&($s['access']??null)!==$access){
            $other=$s['active'];
            if($other['chat']===$scope[2]&&$other['agent']===$scope[1]){
                $s=['access'=>$access,'runs'=>[],'last_issue'=>'access_changed'];
            }elseif($other['outcome']==='running')throw new RuntimeException('Another test is active.',409);
            elseif($action!=='start')return [];
        }
        if(($s['access']??'')!==$access){
            if($action!=='start')return [];
            $s=['access'=>$access,'runs'=>[]];
        }
        foreach($s['runs']??[] as $key=>$row)if($row['end']<$now-86400)unset($s['runs'][$key]);
        if(isset($s['active'])&&$s['active']['start']<$now-86400){
            unset($s['active']);$s['last_issue']='history_expired';
        }
        if($action==='cancel'){
            if(!isset($s['active'])||$s['active']['id']!==$id||$s['active']['outcome']!=='running')
                throw new RuntimeException('Test changed.',409);
            unset($s['active']);$s['last_issue']='cancelled';
        }elseif($action==='start'){
            if(($s['runs'][$mode]['id']??'')!==$id)throw new RuntimeException('Test changed.',409);
            vp3_ddd_begin_v10($s,$scope,$access,$settings,$mode,$minutes,$now,$interval);
            $s['active']['expected']=$expected;
            $s['active']['observer_database']=$database;
            $tab=$_SERVER['HTTP_X_VP3_DDD_TAB']??'';
            if(is_string($tab)&&preg_match('/^[0-9a-f]{32}$/D',$tab)){
                $s['active']['tracked']=true;
                $s['active']['document']=vp3_ddd_key_v14($s['active'],'document',$tab);
            }
            $s['active']['stoneward']=$versions;
            if(!$expected||array_intersect(['unknown','incomplete'],$versions))$s['active']['proof_gap']=true;
            unset($s['last_issue']);
        }
        return $s;
    },$action==='start')??[];
    if($action==='cancel'&&!$state)throw new RuntimeException('Test changed.',409);
    $row=$state['active']??null;
    if($row&&($row['outcome']!=='running'||($now>$row['start']&&$now-($row['sampled']??0)>=30))){
        // Freeze completed windows on the first read. All sources are filtered
        // using the original exclusive end, even if the owner returns much later.
        $end=min($row['end'],$now);
        $metrics=null;$began=hrtime(true);
        if($row['outcome']!=='interrupted'&&$end>$row['start']){
            require_once __DIR__.'/agent-ddd-metrics-v10.php';
            $metrics=vp3_ddd_metrics_v10($db,$live,$policy,$row['start'],$end,$row);
        }
        [, ,,$check,$rules]=vp3_ddd_test_scope_v10($db,$user,$agent,$chat);
        if($check!==$access||$rules!==$settings)throw new RuntimeException('Test scope changed.',409);
        $state=vp3_ddd_store_v10($owner,static function(array &$s)use($access,$row,$now,$metrics,$began){
            if(($s['access']??null)!==$access)throw new RuntimeException('Test scope changed.',409);
            if(($s['active']['id']??'')!==$row['id'])return $s;
            if($s['active']['end']!==$row['end']||$s['active']['outcome']!==$row['outcome']
                ||($s['active']['sampled']??0)>$now)return $s;
            $s['active']['observer_ms']=($s['active']['observer_ms']??0)+(int)ceil((hrtime(true)-$began)/1e6);
            $s['active']['sampled']=$now;
            $s['active']['metrics']=$metrics;
            if($row['outcome']!=='running'){
                $prior=$s['runs'][$row['mode']]??null;
                // An incomplete read cannot replace the last full report.
                if($row['outcome']==='complete'&&!empty($metrics['partial'])&&isset($prior['metrics']['totals'])
                    &&empty($prior['metrics']['partial'])){
                    $s['last_issue']='partial_retest';
                }elseif($row['outcome']==='complete'){
                    $s['runs'][$row['mode']]=$s['active'];
                    unset($s['invalidated'][$row['mode']]);
                    if(($s['runs']['open']['pair']??'')===($s['runs']['closed']['pair']??null))unset($s['pair_pending']);
                    unset($s['last_issue']);
                }else $s['last_issue']=$row['reason'];
                unset($s['active']);
            }
            return $s;
        });
    }
    $public=vp3_ddd_public_v10($state,$now,$settings);
    if($media)$public['media_now']=vp3_ddd_media_snapshot_v10($db,$owner);
    return $public;
}
