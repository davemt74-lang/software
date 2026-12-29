<?php
declare(strict_types=1);

require_once __DIR__.'/agent-tool-receipts-v1.php';
require_once __DIR__.'/agent-task-lists-v1.php';
require_once __DIR__.'/agent-task-controls-state-v1.php';

/** A link is an owner-confirmed association, never a copy of the task or reply. */
function vp3_outcome_empty_v1(): array
{
    return ['links'=>[],'shared'=>false,'from'=>null];
}

function vp3_outcome_progress_valid_v1(mixed $p): bool
{
    if(!is_array($p)||array_keys($p)!==array_keys(vp3_outcome_empty_v1())||!is_bool($p['shared'])
        ||!is_array($p['links'])||!array_is_list($p['links'])||count($p['links'])>10)return false;
    $digest=static fn($v)=>is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v);
    if($p['from']!==null&&(!is_array($p['from'])||array_keys($p['from'])!==['kind','token']
        ||!is_string($p['from']['kind'])||!isset(vp3_specialist_catalog_v1()[$p['from']['kind']])||!$digest($p['from']['token'])))return false;
    $seen=[];$replies=[];$groups=[];
    foreach($p['links'] as $link){
        if(!is_array($link)||array_keys($link)!==['reply','hash','task','key','period']
            ||!is_int($link['reply'])||$link['reply']<1||!is_int($link['task'])||$link['task']<1
            ||!$digest($link['hash'])||!$digest($link['key'])||!in_array($link['period'],['before','during'],true)
            ||isset($seen[$link['task']])||isset($replies[$link['reply']]))return false;
        $seen[$link['task']]=true;$replies[$link['reply']]=true;
        $groups[$link['period']]=($groups[$link['period']]??0)+1;
        if($groups[$link['period']]>5)return false;
    }
    return true;
}

/** Return each factual assistant action at most once. We never credit reads,
 * queued work, drafts, permission gates or a model's claim of success. */
function vp3_outcome_operations_v1(): array
{
    return [
        'tasks.lists:create_task'=>'Task creation','tasks.lists:create_list'=>'List creation',
        'tasks.lists:add'=>'List additions','tasks.manage:set_status'=>'Task status changes',
        'reminders.manage:create'=>'Reminder creation','reminders.manage:complete'=>'Reminder completion',
        'reminders.manage:update'=>'Reminder updates','calendar.manage:create'=>'Calendar bookings',
        'calendar.manage:update'=>'Calendar updates','scheduling.manage:create'=>'Appointments',
        'scheduling.manage:reschedule'=>'Rescheduling','team_scheduling.manage:create'=>'Team bookings',
        'music.playlists.manage:create'=>'Playlist creation','music.playlists.manage:add'=>'Playlist additions',
        'music.sessions:save_playlist'=>'Saved sessions','transcripts.analyze:run_analysis'=>'Transcript analyses',
        'transcripts.analyze:run_research'=>'Transcript research','transcripts.highlight:highlight'=>'Transcript highlights',
        'workflows.manage:reschedule'=>'Workflow rescheduling','workflows.manage:resume'=>'Workflow resumes',
        'task'=>'Linked tasks','playback'=>'Confirmed playback starts',
    ];
}

function vp3_outcome_receipt_v1(mixed $raw): ?array
{
    if(!is_array($raw)||!is_string($raw['operation']??null)||!is_string($raw['capability']??null))return null;
    $key=$raw['capability'].':'.$raw['operation'];
    if(!isset(vp3_outcome_operations_v1()[$key])&&$key!=='reminders.manage:clarify')return null;
    $receipt=vp3_tool_receipt_normalize_v1($raw);
    if(!$receipt)return null;
    $status=match(true){
        $receipt['status']==='completed'&&$receipt['record_id']>0=>'completed',
        $receipt['status']==='failed'&&$receipt['reason']==='execution_failed'=>'failed',
        $receipt['status']==='clarification_required'&&$receipt['reason']===''=>'clarification',
        default=>null
    };
    if($key==='reminders.manage:clarify'){
        if($status!=='clarification')return null;
        $key='reminders.manage:create';
    }
    return $status?['metric'=>$key,'record'=>$receipt['record_id'],'state'=>$status]:null;
}

/** Recheck both the current owner and the Tasks specialist on every read.
 * Only the picker needs task titles. Archived, reassigned, or foreign items disappear. */
function vp3_outcome_tasks_v1(PDO $pdo,array $user,int $aid,int $cid,?array $ids=null,bool $projectProof=false): array
{
    if($ids===[])return [];
    try{
        $access=vp3_specialist_runtime_access_v1($pdo,$user,'tasks');
        if(!$access['allowed']||!$access['ready']||empty($access['rail_visible'])||!table_exists('agent_memory_items')
            ||($aid>0&&!function_exists('user_data_policy_can_use_v236')))return [];
        $principal=vp3_initiative_principal_v1($pdo,$user,$aid);
        vp3_task_list_authorize_v1($pdo,$user,$principal,$cid);
        $uid=(int)$user['id'];$args=$aid?[$uid,$aid]:[$uid];
        $where=$aid?'user_agent_id=?':'user_agent_id IS NULL';
        if($ids!==null){
            $where.=' AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
            array_push($args,...$ids);
        }
        $q=$pdo->prepare("SELECT id,subject,memory_type,metadata_json,first_seen_at FROM agent_memory_items
            WHERE user_id=? AND $where AND memory_type IN ('task','commitment') AND is_active=1
            ORDER BY last_seen_at DESC,id DESC LIMIT 80");
        $q->execute($args);$out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $m=json_decode((string)$row['metadata_json'],true,24);
            $id=(int)$row['id'];$status=$m['task_status']??'open';
            if(!is_array($m)||($m['conversation_id']??null)!==$cid||!empty($m['participant_id'])
                ||!empty($m['paired_phone_turn'])||!empty($m['skip_brain_archive'])
                ||!in_array($m['assigned_user_id']??0,[0,'0',$uid,(string)$uid],true)
                ||!in_array($status,['open','waiting','in_progress','completed','cancelled'],true)
                ||($ids===null&&in_array($status,['completed','cancelled'],true))
                ||!vp3_task_controls_active_v1($pdo,$uid,$aid,'task',$id)
                ||!vp3_task_list_task_allowed_v1($pdo,$user,$principal,$id))continue;
            $key=hash('sha256',json_encode([$uid,$aid,$cid,$id,$row['first_seen_at'],$row['memory_type'],
                vp3_specialist_runtime_stamp_v1($access)],JSON_THROW_ON_ERROR));
            $out[$id]=['id'=>$id,'key'=>$key,'status'=>$status,'title'=>mb_substr(trim((string)$row['subject']),0,90)?:'Task #'.$id];
            // Only the planner needs to distinguish completion from reopening
            // and later re-completion. Never send task history to specialists.
            if($projectProof)$out[$id]['completion']=hash('sha256',json_encode([$m['status_history']??[],$m['closed_at']??null],JSON_THROW_ON_ERROR));
            if($ids===null&&count($out)>=20)break;
        }
        return $out;
    }catch(RuntimeException $e){
        if($e instanceof PDOException||in_array($e->getCode(),[401,403,404,409,503],true))return [];
        throw $e;
    }
}

/** Newest observation wins for retries of one record. A task must be open at
 * attachment. Open work is pending, never a failure. Deleted proof counts zero. */
function vp3_outcome_summary_v1(array $pairs,array $links,array $tasks,array &$seen): array
{
    $linked=array_column($links,null,'reply');$rows=[];$series=[];$pending=0;$clarify=0;$excluded=0;
    foreach($pairs as $pair){
        $reply=$pair['reply'];$link=$linked[$reply]??null;
        $signal=$pair['signal']??null;$task=null;
        if($link){
            $task=$tasks[$link['task']]??null;
            if(!$task||$link['hash']!==$pair['hash']||$task['key']!==$link['key'])continue;
            $signal=['metric'=>'task','record'=>$task['id'],'state'=>match($task['status']){
                'completed'=>'completed','cancelled'=>'cancelled',default=>'pending'}];
        }
        if(!$signal)continue;
        $key=$signal['metric'];$state=$signal['state'];
        $identity=$key.':'.($signal['record']?:'q'.$pair['question']);
        if(isset($seen[$identity])){$excluded++;continue;}
        $seen[$identity]=true;
        if($state==='pending')$pending++;
        elseif($state==='clarification')$clarify++;
        else{
            $series[$key]??=[0,0];
            if($series[$key][1]===5)continue;
            $series[$key][1]++;
            if($state==='completed')$series[$key][0]++;
        }
        $rows[]=['reply'=>$reply,'metric'=>$key,'label'=>$state==='clarification'?'Clarification requested':vp3_outcome_operations_v1()[$key],
            'state'=>$state,'title'=>$task['title']??null];
    }
    return ['rows'=>$rows,'series'=>$series,'pending'=>$pending,'clarifications'=>$clarify,'duplicates'=>$excluded];
}

/** Compare like with like. A helpful reply and an executed action are distinct
 * measurements. Stable results protect a ratings improvement. Ties alone prove nothing. */
function vp3_outcome_evaluate_v1(array $before,array $during,array $ratings,string $style,bool $trial): array
{
    $basis=null;$veto=false;$actionWin=false;$groups=[];$proposal=null;$worst=1;
    $current=$trial?$during:$before;
    foreach(array_unique([...array_keys($current['series']),...array_keys($before['series'])]) as $key){
        [$a,$n]=$before['series'][$key]??[0,0];[$b,$m]=$during['series'][$key]??[0,0];
        $delta=$n>=3&&$m>=3?(int)round(100*($b/$m-$a/$n)):null;
        $group=['metric'=>$key,'label'=>vp3_outcome_operations_v1()[$key],
            'before'=>[$a,$n],'during'=>[$b,$m],'delta'=>$delta];
        $groups[]=$group;
        if($delta!==null){
            $bad=$delta<0||$b*2<=$m;
            if($bad){
                if(!$veto||$delta<$basis['delta'])$basis=$group;
                $veto=true;
            }elseif(!$veto&&(!$basis||$delta>$basis['delta']))$basis=$group;
            if(!$bad&&$delta>0)$actionWin=true;
        }
        [$done,$count]=$current['series'][$key]??[0,0];
        $miss=$count-$done;
        if($miss>$worst&&($delta===null||$delta<=0)){
            $worst=$miss;
            $wanted=$key==='task'?'next':'proof';
            if($wanted===$style)$wanted='example';
            $proposal=['style'=>$wanted,'count'=>$miss,'reason'=>$key==='task'
                ?"$miss linked tasks closed without completion. Try a smaller first step."
                :vp3_outcome_operations_v1()[$key]." failed $miss times. Ask for evidence and a way to verify the result."];
        }
    }
    if(!$proposal&&$current['clarifications']>=2&&$basis===null){
        $proposal=['style'=>$style==='example'?'next':'example','count'=>$current['clarifications'],
            'reason'=>'Several actions needed clarification. Try an example that makes the goal easier to check.'];
    }
    [$hits,$votes]=$ratings['during'];
    $conflict=$votes>0&&($hits*2<=$votes||($ratings['delta']!==null&&$ratings['delta']<0));
    $ratingsWin=$ratings['can_keep']&&(!$basis||($ratings['delta']??0)>0);
    $canKeep=!$veto&&!$conflict&&($actionWin||$ratingsWin);
    $assessment=match(true){
        $veto=>'A completion rate fell or too few actions succeeded. Keep the original approach or try a revision.',
        $basis!==null&&$conflict=>'Your ratings do not support keeping the change.',
        $actionWin=>'More actions succeeded. Review the results before keeping this approach.',
        $basis!==null&&$ratingsWin=>'Your ratings improved and completion rates held steady. You can keep this change.',
        $basis!==null=>'Completion rates held steady. An improvement in ratings or results is still needed.',
        $proposal!==null=>$proposal['reason'],
        $current['pending']>0=>'Linked work is still open. It stays out of the completion rate.',
        $current['series']!==[]=>'Completed actions are recorded separately from your helpful ratings.',
        default=>'No verified result yet. Link an open task to a guided reply or use a supported Chat action.'
    };
    return ['groups'=>$groups,'basis'=>$basis,'veto'=>$veto,'can_keep'=>$canKeep,
        'assessment'=>$assessment,'proposal'=>$proposal];
}

function vp3_outcome_positive_v1(array $b): bool
{
    if($b['paused']||$b['style']==='standard'||$b['test'])return false;
    foreach($b['history'] as $entry){
        if($entry['decision']==='undo')return false;
        if($entry['decision']!=='kept')continue;
        if($entry['to']!==$b['style'])return false;
        $score=$entry['measure']??$entry;
        [$a,$n]=$score['before'];[$c,$m]=$score['during'];
        return $n>=3&&$m>=3&&$c*2>$m&&$c*$n>$a*$m;
    }
    return false;
}

/** One permission-filtered settings lookup. Only a proven, explicitly shared
 * style key crosses roles. Review notes and raw evidence stay with the owner. */
function vp3_outcome_roster_v1(PDO $pdo,array $user,int $agent,string $scope,int $cid,bool $offersOnly=false): array
{
    $management=vp3_specialist_management_state_v1($pdo,$user);
    if(!$management['ready'])throw new RuntimeException('Specialist access changed.',403);
    $q=$pdo->prepare("SELECT specialist,revision,body_json FROM agent_personal_settings_v1
        WHERE owner_user_id=? AND agent_id=? AND setting_name='response_learning'");
    $q->execute([(int)$user['id'],$agent]);
    $records=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'specialist');$items=[];$now=time();
    foreach($management['specialists'] as $permission){
        if(!$permission['allowed']||empty($permission['rail_visible']))continue;
        $kind=$permission['id'];$record=$records[$kind]??null;
        $stamp=vp3_response_stamp_v1($scope,$permission);
        $b=$record?json_decode($record['body_json'],true,12):vp3_response_initial_v1($stamp);
        if(!vp3_response_valid_v1($kind,$b)||$b['stamp']!==$stamp)continue;
        $shared=!empty($b['progress']['shared'])&&vp3_outcome_positive_v1($b);
        if($offersOnly&&!$shared)continue;
        $monitor=vp3_monitor_live_v1($pdo,$user,$agent,$cid,$kind,$b);
        if(!empty($monitor['token']))$shared=false;
        if($offersOnly){
            if($shared)$items[$kind]=['kind'=>$kind,'style'=>$b['style'],'token'=>hash('sha256',
                json_encode([$stamp,(int)$record['revision'],$b['style']],JSON_THROW_ON_ERROR))];
            continue;
        }
        $b=vp3_adapt_guard_v1($pdo,$user,$agent,$cid,$kind,$b,$now);
        $last=$b['history'][0]??null;
        $items[$kind]=['kind'=>$kind,'phase'=>vp3_response_phase_v1($b,$now),
            'style'=>vp3_response_styles_v1($kind)[vp3_response_effective_v1($b,$now)]['label'],
            'decision'=>$last['decision']??null,'when'=>$last['at']??null,'shared'=>$shared,
            'monitor'=>vp3_monitor_summary_v1($monitor),'saved_measure'=>$last['measure']??null,'tracked'=>$b['paused']?0:count($b['progress']['links']??[]),
            'until'=>$b['test']['until']??0,'activities'=>$b['paused']?[]:vp3_adapt_options_v1($kind,$b,$now)];
    }
    return $items;
}

function vp3_outcome_offer_v1(PDO $pdo,array $user,int $agent,string $scope,int $cid,string $kind,mixed $from,mixed $token): array
{
    if(!is_string($from)||$from===$kind||!is_string($token))throw new InvalidArgumentException('Choose another specialist.',422);
    $offer=vp3_outcome_roster_v1($pdo,$user,$agent,$scope,$cid,true)[$from]??null;
    if(!$offer||!hash_equals($offer['token'],$token))throw new RuntimeException('Shared approach has changed.',409);
    return $offer;
}

function vp3_outcome_measure_valid_v1(mixed $measure): bool
{
    if(!is_array($measure)||array_keys($measure)!==['metric','before','during']||!is_string($measure['metric'])
        ||!isset(vp3_outcome_operations_v1()[$measure['metric']]))return false;
    foreach([$measure['before'],$measure['during']] as $s){
        if(!is_array($s)||array_keys($s)!==[0,1]||!is_int($s[0])||!is_int($s[1])
            ||$s[0]<0||$s[0]>$s[1]||$s[1]<3||$s[1]>5)return false;
    }
    return true;
}

function vp3_outcome_snapshot_v1(PDO $pdo,array $user,int $aid,int $cid,array $beforePairs,array $trialPairs,array $b,bool $during,array $ratings): array
{
    $progress=$b['progress']??vp3_outcome_empty_v1();
    $links=$progress['links'];
    $tasks=vp3_outcome_tasks_v1($pdo,$user,$aid,$cid,array_column($links,'task'));
    $seen=[];
    $prior=vp3_outcome_summary_v1($beforePairs,$links,$tasks,$seen);
    $after=vp3_outcome_summary_v1($trialPairs,$links,$tasks,$seen);
    $current=$during?$after:$prior;
    $ev=vp3_outcome_evaluate_v1($prior,$after,$ratings,$during?$b['test']['style']:$b['style'],$during);
    $ev['revision']=hash('sha256',json_encode([$prior,$after,$seen],JSON_THROW_ON_ERROR));
    $ev['rows']=array_slice($current['rows'],0,10);
    $ev['pending']=$current['pending'];$ev['duplicates']=$current['duplicates'];
    $ev['tracked']=[];
    $byReply=array_column($current['rows'],null,'reply');
    foreach($links as $link){
        if($link['period']!==($during?'during':'before'))continue;
        $r=$byReply[$link['reply']]??null;
        $ev['tracked'][]=['reply'=>$link['reply'],'title'=>$r['title']??null,'state'=>$r['state']??'unavailable'];
    }
    $saved=vp3_monitor_saved_v1($b);
    $ev['monitor']=$saved?vp3_monitor_compare_v1($saved,$prior,$b['ratings']):null;
    if(!empty($ev['monitor']['suggested']))
        $ev['monitor']['suggested']=vp3_everyday_suggestion_v1($b,$ev['monitor']['suggested']);
    $ev['repair']=$saved?vp3_monitor_recovery_v1($saved,$ev['monitor'],$after,$b['test']['ratings']??[]):null;
    if($ev['repair']&&!$ev['repair']['reached'])$ev['can_keep']=false;
    $ev['shared']=$progress['shared'];
    $ev['can_share']=empty($ev['monitor']['token'])&&vp3_outcome_positive_v1($b);
    $ev['from']=$progress['from']['kind']??null;
    return $ev;
}
