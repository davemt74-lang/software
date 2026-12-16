<?php
declare(strict_types=1);
require_once __DIR__.'/phone-project-improvements-v1.php';
require_once __DIR__.'/phone-project-decisions-v1.php';

// A private lesson references existing evidence. No messages, step labels,
// photos, answers, assignees or contact information are copied into settings.
function vp3_lesson_install_v1(PDO $pdo):void
{
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_project_learning_v1(
        owner_user_id INT UNSIGNED NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,
        revision INT NOT NULL,preferences TEXT NOT NULL,PRIMARY KEY(owner_user_id,agent_id,conversation_id))".$suffix);
}

function vp3_lesson_initial_v1():array
{
    return ['revision'=>0,'paused'=>false,'after'=>0,'excluded'=>[],'active'=>[],'retired'=>[]];
}

function vp3_lesson_available_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_project_learning_v1');
}

function vp3_lesson_read_v1(PDO $pdo,array $ctx):array
{
    $row=vp3_phone_sql_v1($pdo,'SELECT revision,preferences FROM vp3_phone_project_learning_v1
        WHERE owner_user_id=? AND agent_id=? AND conversation_id=?'.vp3_phone_lock_v1($pdo),$ctx)->fetch(PDO::FETCH_ASSOC);
    if(!$row)return vp3_lesson_initial_v1();
    $body=json_decode($row['preferences'],true,12,JSON_THROW_ON_ERROR);
    vp3_phone_information_need_v1(is_array($body)&&is_bool($body['paused']??null)&&is_int($body['after']??null)
        &&is_array($body['active']??null)&&is_array($body['retired']??null),409);
    return ['revision'=>(int)$row['revision']]+$body;
}

function vp3_lesson_store_v1(PDO $pdo,array $ctx,array $state):void
{
    // vp3_dispatch_context_v1 has already locked this owner in the enclosing transaction.
    $rev=$state['revision'];unset($state['revision']);
    $data=json_encode($state,JSON_THROW_ON_ERROR);
    vp3_phone_information_need_v1(strlen($data)<60000,409);
    if(!$rev){
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_project_learning_v1(owner_user_id,agent_id,conversation_id,revision,preferences)
            VALUES(?,?,?,1,?)',[...$ctx,$data]);
    }else{
        $q=vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_project_learning_v1 SET revision=revision+1,preferences=?
            WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND revision=?',[$data,...$ctx,$rev]);
        vp3_phone_information_need_v1($q->rowCount()===1,409);
    }
}

function vp3_lesson_digest_v1(array $values):string
{
    return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
}

function vp3_lesson_shape_v1(array $steps):string
{
    $shape=[];
    foreach($steps as $s){
        $shape[]=[mb_strtolower(trim($s['label'])),$s['need'],$s['after'],$s['when']??'always',$s['hold'],$s['hours']];
    }
    return vp3_lesson_digest_v1($shape);
}

function vp3_lesson_fields_v1():array
{
    return ['model'=>'model number','schedule'=>'available times','size'=>'measurements','cost'=>'parts and labor breakdown',
        'location'=>'location of the issue','serial'=>'serial number'];
}

// Match a small vocabulary in an owner's correction request. Never interpret
// a holder's response, an arbitrary sentence or a filename as an instruction.
function vp3_lesson_missing_v1(string $request):array
{
    if(preg_match('~\b(?:no|never|without|avoid|omit|exclude|not|don.t|skip|unnecessary|remove|instead of)\b~iu',$request))return [];
    $keys=[];
    foreach(['model'=>'model (number|no|id)','schedule'=>'availability|available times?|time slots?',
        'size'=>'measurements?|dimensions?','cost'=>'parts and labo[u]?r|cost breakdown',
        'location'=>'location of (the )?(issue|problem)','serial'=>'serial (number|no|id)'] as $key=>$pattern){
        if(preg_match('~\b(?:'.$pattern.')\b~iu',$request))$keys[]=$key;
    }
    return $keys;
}

/** Project history is reconstructed on demand from current grants, current
 * route and completed task. A changed or expired grant withdraws its evidence. */
function vp3_lesson_case_v1(PDO $pdo,array $ctx,array $project,int $now):?array
{
    if($project['state']!=='complete'||[(int)$project['owner_user_id'],(int)$project['agent_id'],(int)$project['conversation_id']]!==$ctx)return null;
    // A separated branch is not a comparable completion of the original strategy.
    if(vp3_recovery_links_v1($pdo,$ctx[0],$project['project_id']))return null;
    $steps=vp3_project_steps_v1($pdo,$ctx[0],$project['project_id']);
    if(count($steps)<2||count($steps)>8)return null;
    $facts=[];$phones=[];$start=$now;$end=0;$skipped=0;
    foreach($steps as $i=>$s){
        $base=['label'=>$s['label'],'after'=>(int)$s['prerequisite'],'when'=>$s['trigger_on'],'hold'=>(bool)$s['hold'],
            'need'=>$s['requirement'],'hours'=>(int)$s['hours_due']];
        if($s['state']==='skipped'){
            $facts[$i]=$base+['skip'=>true];$skipped++;continue;
        }
        if($s['state']!=='approved'||!$s['task_id'])return null;
        try{$route=vp3_dispatch_route_v1($pdo,$ctx,(int)$s['task_id']);}
        catch(RuntimeException $e){if(!$e instanceof PDOException&&$e->getCode()===404)return null;throw $e;}
        $metadata=json_decode($route['metadata_json']??'{}',true);
        if(($metadata['task_status']??'')!=='completed'||!empty($metadata['archived_at']))return null;
        $approved=null;
        foreach(vp3_dispatch_rows_v1($pdo,$route,$now) as $r){
            if($r['work_stage']==='approved'&&$r['state']==='completed'){$approved=$r;break;}
        }
        if(!$approved)return null;
        $phones[$i]=$approved['device_id'];
        $began=(int)$approved['created_epoch'];$submitted=(int)$approved['updated_epoch'];$finished=0;
        $questions=$blocks=$corrections=0;$missing=[];
        $rounds=[$approved];
        foreach(vp3_dispatch_rows_v1($pdo,$route,$now,true) as $prior){
            if($prior['work_stage']==='changes'&&$prior['state']==='completed'&&$prior['device_id']===$approved['device_id'])$rounds[]=$prior;
        }
        usort($rounds,static fn($a,$b)=>(int)$a['thread_step']<=>(int)$b['thread_step']);
        foreach($rounds as $r){
            $began=min($began,(int)$r['created_epoch']);
            if($corrections)$missing=array_values(array_unique([...$missing,...vp3_lesson_missing_v1($r['message'])]));
            if($r['work_stage']==='changes')$corrections++;
            foreach(vp3_work_log_v1($r) as $e){
                if($e['type']==='ask')$questions++;
                if($e['type']==='blocked')$blocks++;
                if($e['type']==='approved')$finished=(int)$e['at'];
            }
        }
        if(!$finished||$submitted<$began||$finished<$submitted||$finished>$now)return null;
        $start=min($start,$began);$end=max($end,$finished);
        $facts[$i]=$base+['skip'=>false,'start'=>$began,'finish'=>$finished,'work'=>$submitted-$began,
            'review'=>$finished-$submitted,'late'=>max(0,$submitted-(int)$approved['work_due']),
            'questions'=>$questions,'blocks'=>$blocks,'corrections'=>$corrections,'missing'=>$missing];
    }
    if(!$end)return null;
    // A common structural form for comparing two independently staffed steps.
    foreach($facts as $i=>$s){
        $parent=$s['after'];
        $facts[$i]['independent']=count($facts)===2&&!$s['skip']&&$parent===1&&isset($phones[$parent])&&$phones[$parent]!==$phones[$i]
            &&!$s['hold']&&$s['when']==='always'&&$s['need']==='answer'&&!$facts[$parent]['hold']
            &&$facts[$parent]['after']===0&&$facts[$parent]['need']!=='confirm'
            &&preg_match('/\A(?:collect |check |confirm |request |report |send )?(?:availability|available times|model number|measurements|dimensions)\z/iu',$s['label'])===1;
    }
    return ['id'=>$project['project_id'],'key'=>vp3_lesson_shape_v1($facts),'title'=>$project['title'],'start'=>$start,
        'finish'=>$end,'duration'=>$end-$start,'skipped'=>$skipped,'steps'=>$facts];
}

function vp3_lesson_history_v1(PDO $pdo,array $ctx,array $state,int $now,?array &$outcomes=null):array
{
    $outcomes=[];$history=[];
    if($state['paused'])return [];
    foreach(vp3_decision_projects_v1($pdo,$ctx,$state,$now) as $project){
        $id=$project['project_id'];$case=null;
        if($project['state']==='complete'){
            $case=vp3_lesson_case_v1($pdo,$ctx,$project,$now);
            if(!$case)continue;
            $row=vp3_decision_completed_v1($case);
        }else $row=vp3_decision_open_v1($pdo,$ctx,$project,$now);
        if(!$row)continue;
        $from=min($row['start'],(int)$project['started_epoch']);
        if($from<=$state['after']||$from<=$now-VP3_PHONE_INFO_RETENTION_V1)continue;
        $end=$case['finish']??($project['state']==='stopped'?(int)$project['updated_epoch']:$now);
        foreach($state['excluded'] as [$pause,$resume])if($from<=$resume&&$end>=$pause)continue 2;
        $outcomes[$id]=$row;
        if($case)$history[$id]=$case;
    }
    return $history;
}

function vp3_lesson_instruction_v1(array $plan):string
{
    $fields=vp3_lesson_fields_v1();
    if($plan['kind']==='collect'){
        $items=array_map(static fn($key)=>$fields[$key],$plan['fields']);
        if(!empty($plan['numbered'])){
            $lines=[];
            foreach($items as $i=>$label)$lines[]=($i+1).'. '.ucfirst($label);
            return "Please answer each item separately. Mark unavailable items as unknown.\n".implode("\n",$lines);
        }
        $last=array_pop($items);
        return 'Please include '.($items?implode(', ',$items).' and ':'').$last.' in your response.';
    }
    return match($plan['kind']){
        'timing'=>'Allow '.$plan['hours'].' hours for this step.',
        'parallel'=>'Request this preparation at project start alongside the first step.'
    };
}

// Replay the dependency graph using the same observed service and review
// durations. Never speculate about time saved by a better written request.
function vp3_lesson_replay_v1(array $case,array $plan):array
{
    $step=$case['steps'][$plan['step']];$seconds=0;$hits=0;
    if($step['skip'])return ['covered'=>0,'seconds'=>0];
    if($plan['kind']==='collect'){
        $hits=count(array_intersect($plan['fields'],$step['missing']));
    }elseif($plan['kind']==='timing'){
        $hits=(int)($step['late']>0&&$step['work']<=$plan['hours']*3600);
    }elseif($plan['kind']==='parallel'&&$step['independent']){
        // Parallel suggestions are restricted to two steps with different recipients.
        $other=$case['steps'][1];
        $longest=max($other['finish']-$other['start'],$step['finish']-$step['start']);
        $seconds=max(0,$case['duration']-$longest);$hits=(int)($seconds>0);
    }
    return ['covered'=>$hits,'seconds'=>$seconds];
}

function vp3_lesson_analyze_v1(array $cases):array
{
    $first=reset($cases);$issues=[];$plans=[];
    foreach($first['steps'] as $i=>$template){
        $rows=[];
        foreach($cases as $case)if(!$case['steps'][$i]['skip'])$rows[]=$case['steps'][$i];
        if(!$rows)continue;
        $n=count($rows);$fields=[];$durations=[];$parallel=0;
        foreach($rows as $row){
            foreach($row['missing'] as $f)$fields[$f]=1+($fields[$f]??0);
            if($row['late']>0)$durations[]=$row['work'];
            $parallel+=(int)$row['independent'];
        }
        $issues[]=['step'=>$i,'label'=>$template['label'],'observed'=>$n,'late'=>count($durations),
            'questions'=>array_sum(array_column($rows,'questions')),'blocks'=>array_sum(array_column($rows,'blocks')),
            'corrections'=>array_sum(array_column($rows,'corrections')),'review'=>round(array_sum(array_column($rows,'review'))/$n),
            'work'=>round(array_sum(array_column($rows,'work'))/$n)];
        if($n<3)continue;
        $repeated=array_keys(array_filter($fields,static fn($count)=>$count>=2));
        $candidates=[];
        if($repeated&&!$template['hold'])$candidates[]=['kind'=>'collect','step'=>$i,'fields'=>$repeated];
        if(count($durations)>=2&&!$template['hold']){
            $hours=(int)ceil(max($durations)/3600);
            if($hours>$template['hours']&&$hours<=672)$candidates[]=['kind'=>'timing','step'=>$i,'hours'=>$hours];
        }
        if($parallel===$n&&!$first['skipped'])$candidates[]=['kind'=>'parallel','step'=>$i];
        foreach($candidates as $candidate){
            $affected=$hits=$time=0;
            foreach($cases as $case){
                $r=vp3_lesson_replay_v1($case,$candidate);
                $affected+=(int)($r['covered']>0);$hits+=$r['covered'];$time+=$r['seconds'];
            }
            if($affected>=2)$plans[]=$candidate+['affected'=>$affected,'observed'=>$n,'hits'=>$hits,
                'seconds'=>$time,'instruction'=>vp3_lesson_instruction_v1($candidate),'label'=>$template['label']];
        }
    }
    usort($plans,static fn($a,$b)=>$b['affected']<=>$a['affected']);
    return ['issues'=>$issues,'proposals'=>$plans];
}

// Authorization is live. Approval covers a specific set of observations. A
// missing, re-scoped, altered or aged-out observation suspends reuse.
function vp3_lesson_trusted_v1(array $saved,array $cases):bool
{
    if(count($saved['proof'])<3)return false;
    foreach($saved['proof'] as $id=>$digest){
        if(!isset($cases[$id])||!hash_equals($digest,vp3_lesson_digest_v1($cases[$id])))return false;
    }
    return true;
}

function vp3_lesson_receipt_v1(array $ctx,string $key,array $saved):array
{
    return ['key'=>$key,'approval'=>vp3_lesson_digest_v1([$ctx,$key,$saved['nonce'],$saved['plan'],$saved['proof']])];
}

function vp3_lesson_template_v1(array $case,?array $plan=null):array
{
    $steps=[];
    foreach($case['steps'] as $i=>$s){
        $row=array_intersect_key($s,array_flip(['label','after','when','need','hold','hours']));
        if($plan&&$i===$plan['step']){
            if($plan['kind']==='timing')$row['hours']=$plan['hours'];
            if($plan['kind']==='parallel')$row['after']=0;
            if($plan['kind']==='collect')$row['message']=vp3_lesson_instruction_v1($plan);
        }
        $steps[]=$row;
    }
    return $steps;
}

function vp3_lesson_results_v1(array $saved,array $history):array
{
    $plan=$saved['plan'];$prior=0;$recent=0;$good=0;$bad=0;$streak=0;
    foreach($saved['proof'] as $id=>$_)$prior+=$history[$id]['duration'];
    $baseline=(int)round($prior/count($saved['proof']));
    foreach($saved['finished'] as $id){
        $case=$history[$id]??null;
        $step=$case['steps'][$plan['step']]??null;
        if(!$step||$step['skip']){$streak=0;continue;}
        $recent+=$case['duration'];
        $problem=$step['corrections']||$step['blocks']||$step['late']||$step['questions']
            ||($plan['kind']==='parallel'&&$case['duration']>=$baseline);
        if($problem){$bad++;$streak++;}else{$good++;$streak=0;}
    }
    return vp3_improve_project_result_v1($saved,$history,['baseline'=>$baseline,'actual'=>$good+$bad?(int)round($recent/($good+$bad)):null,
        'good'=>$good,'problems'=>$bad,'streak'=>$streak]);
}

function vp3_lesson_report_v1(array $ctx,array $state,array $history,array $outcomes,?array $priority=null):array
{
    $report=['token'=>vp3_lesson_digest_v1([$ctx,$state,$history,$outcomes]),'revision'=>$state['revision'],'paused'=>$state['paused'],
        'count'=>count($history),'groups'=>[]];
    if($state['paused'])return $report;
    if($priority)$report['token']=vp3_lesson_digest_v1([$report['token'],$priority]);
    $sets=[];$all=[];
    foreach($outcomes as $id=>$row)$all[$row['key']][$id]=$row;
    foreach($history as $case)$sets[$case['key']][$case['id']]=$case;
    foreach($state['active'] as $key=>$_)$sets[$key]??=[];
    foreach($all as $key=>$_)$sets[$key]??=[];
    foreach($sets as $key=>$cases){
        $first=reset($cases);$projectRows=$all[$key]??[];
        $latest=reset($projectRows);
        $personal=$priority&&!isset($state['goals'][$key])&&!isset($state['active'][$key]);
        $decision=vp3_decision_goal_v1($projectRows,$state['goals'][$key]??($personal?$priority['goal']:null));
        if($personal){
            $decision['manual']=false;
            $decision['why']='Your approved project priority. Choose a different priority for this workflow to override it.';
        }
        $group=['key'=>$key,'title'=>$first['title']??$latest['title']??'Unavailable strategy','observations'=>[],'decision'=>$decision,
            'retired'=>$state['retired'][$key]??null,'issues'=>[],'proposals'=>[],'active'=>null,'suspended'=>false];
        foreach($cases as $case){
            $group['observations'][]=array_intersect_key($case,array_flip(['id','title','finish','duration','skipped']));
        }
        if($first){
            $analysis=vp3_lesson_analyze_v1($cases);
            $group['issues']=$analysis['issues'];
            $group['steps']=vp3_lesson_template_v1($first);
            $failed=$state['failures'][$key]??[];
            $group['reason']=vp3_improve_failure_reason_v1($failed,$history);
            if(!isset($state['active'][$key])&&(!$group['retired']||$group['retired']==='regression')){
                $choices=vp3_improve_alternatives_v1($cases,$analysis['proposals'],$failed);
                if(!$group['retired'])$group['proposals']=$choices;
                elseif($group['reason'])$group['replacements']=$choices;
            }
        }
        if(isset($state['active'][$key])){
            $saved=$state['active'][$key];$group['proposals']=[];
            if(!vp3_lesson_trusted_v1($saved,$history))$group['suspended']=true;
            else{
                $plan=$saved['plan'];
                $base=$history[array_key_first($saved['proof'])];
                $active=['step'=>$plan['step'],'kind'=>$plan['kind'],'instruction'=>vp3_lesson_instruction_v1($plan)];
                if(isset($saved['test'])){
                    $goal=$saved['test']['goal'];
                    $group['decision']=array_replace($decision,['goal'=>$goal,'label'=>VP3_DECISION_GOALS_V1[$goal],
                        'why'=>'Priority fixed at approval for a fair comparison.']);
                    $active['branches']=[];
                    foreach(VP3_DECISION_CONTEXTS_V1 as $context=>$_){
                        $r=vp3_decision_comparison_v1($saved,$context,$outcomes,$base['steps'][$plan['step']]['hours']);
                        $r['summary']=vp3_decision_summary_v1($r);
                        $group['decision']['contexts'][$context]=$r;
                        $active['branches'][$context]=vp3_decision_draft_v1($ctx,$key,$saved,$base,$r);
                    }
                }else{
                    $results=vp3_lesson_results_v1($saved,$history);
                    $results['outcomes']=vp3_decision_totals_v1(array_intersect_key($outcomes,array_flip($saved['trials'])));
                    // Older, unpaired approvals cannot hide abandoned, omitted or pending starts.
                    if(array_diff($saved['trials'],$saved['finished'])||count($saved['trials'])!==$results['recent'][1])$results['can_keep']=false;
                    $active+=['results'=>$results,'steps'=>vp3_lesson_template_v1($base,$plan),
                        'receipt'=>vp3_lesson_receipt_v1($ctx,$key,$saved)];
                }
                $group['active']=$active;
            }
        }
        $report['groups'][]=$group;
    }
    return $report;
}

function vp3_lesson_prompt_v1(string $target,array $plan):string
{
    $lead=match($target){
        'tasks'=>'Help me with Tasks & Lists. Draft a checklist for a new project.',
        'planning'=>'Help me with Planning & Scheduling. Draft a project schedule with review points.',
        'operator'=>'Help me with Operator. Draft a call script for gathering project details.',
        default=>throw new RuntimeException('Unknown specialist.',422)
    };
    return $lead.' Use this method for step '.$plan['step'].'. '.vp3_lesson_instruction_v1($plan)
        .' Ask me for the project details. Keep this a draft and do not contact anyone.';
}

function vp3_lesson_retire_v1(array &$state,string $key,string $why):void
{
    unset($state['active'][$key]);
    $state['retired'][$key]=$why;
    $state['retired']=array_slice($state['retired'],-24,null,true);
}

function vp3_lesson_decide_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    vp3_phone_information_need_v1(vp3_lesson_available_v1($pdo),503);
    $state=vp3_lesson_read_v1($pdo,$ctx);
    $decision=$input['decision']??null;
    $history=vp3_lesson_history_v1($pdo,$ctx,$state,$now,$outcomes);
    require_once __DIR__.'/agent-preference-projects-v1.php';
    $priority=vp3_pref_phone_v1($pdo,$ctx);
    $report=vp3_lesson_report_v1($ctx,$state,$history,$outcomes,$priority);
    if($decision==='review')return $report;
    vp3_phone_information_need_v1(($input['revision']??null)===$state['revision']&&($input['token']??null)===$report['token'],409);
    if($decision==='forget'){
        $state=['revision'=>$state['revision'],'paused'=>$state['paused'],'after'=>$now]+vp3_lesson_initial_v1();
        if($state['paused'])$state['since']=$now;
        $history=$outcomes=[];
    }elseif($decision==='resume'){
        vp3_phone_information_need_v1($state['paused'],409);
        $state['excluded'][]=[$state['since'],$now];
        $state['excluded']=array_values(array_filter($state['excluded'],static fn($x)=>$x[1]>$now-VP3_PHONE_INFO_RETENTION_V1));
        // Conservatively coalesce old pause windows to bound private storage.
        if(count($state['excluded'])>32){
            $old=array_shift($state['excluded']);$state['excluded'][0][0]=$old[0];
        }
        unset($state['since']);$state['paused']=false;
        $history=vp3_lesson_history_v1($pdo,$ctx,$state,$now,$outcomes);
    }else{
        vp3_phone_information_need_v1(!$state['paused'],409);
        if($decision==='pause'){
            $state['paused']=true;$state['since']=$now;$history=$outcomes=[];
        }else{
            $key=$input['key']??null;
            vp3_phone_information_need_v1(is_string($key));
            $group=array_column($report['groups'],null,'key')[$key]??null;
            vp3_phone_information_need_v1((bool)$group,409);
            if($decision==='goal'){
                $goal=$input['goal']??null;
                vp3_phone_information_need_v1(!isset($state['active'][$key]),409);
                vp3_phone_information_need_v1(is_string($goal)&&($goal==='auto'||isset(VP3_DECISION_GOALS_V1[$goal])));
                if($goal==='auto')unset($state['goals'][$key]);
                else{
                    $state['goals'][$key]=$goal;
                    $state['goals']=array_slice($state['goals'],-48,null,true);
                }
            }elseif($decision==='adopt'){
                $context=$input['context']??null;
                vp3_phone_information_need_v1(is_string($context)&&!empty($group['decision']['contexts'][$context]['canAdopt']),409);
                $state['active'][$key]['test']['kept'][$context]=true;
            }elseif($decision==='transfer'){
                vp3_phone_information_need_v1((bool)$group['active']&&!isset($group['active']['branches']),409);
                $target=$input['target']??null;
                vp3_phone_information_need_v1(is_string($target));
                $prompt=vp3_lesson_prompt_v1($target,$state['active'][$key]['plan']);
                require_once __DIR__.'/agent-specialist-runtime-v1.php';
                [$user]=vp3_dispatch_actor_v1($pdo,$ctx);
                $access=vp3_specialist_runtime_access_v1($pdo,$user,$target);
                vp3_phone_information_need_v1(!empty($access['ready'])&&!empty($access['allowed'])&&!empty($access['rail_visible']),403);
                return ['prompt'=>$prompt];
            }elseif($decision==='keep'){
                vp3_phone_information_need_v1(!empty($group['active']['results']['can_keep']),409);
                $state['active'][$key]['kept']=true;
            }elseif(in_array($decision,['approve','refine','compare'],true)){
                $choices=($decision==='refine'||($decision==='compare'&&$group['retired']==='regression'))?($group['replacements']??[]):$group['proposals'];
                $option=$input['option']??null;
                vp3_phone_information_need_v1(is_int($option)&&isset($choices[$option]),409);
                vp3_phone_information_need_v1(count($state['active'])<8,429);
                $plan=vp3_improve_method_v1($choices[$option]);
                unset($state['retired'][$key]);
                $proof=[];
                foreach($history as $id=>$case)if($case['key']===$key&&count($proof)<24)$proof[$id]=vp3_lesson_digest_v1($case);
                $state['active'][$key]=['nonce'=>bin2hex(random_bytes(16)),'plan'=>$plan,'proof'=>$proof,'trials'=>[],'finished'=>[]];
                if($decision==='compare')$state['active'][$key]['test']=['goal'=>$group['decision']['goal'],'runs'=>[],'watch'=>[],'kept'=>[]];
            }elseif($decision==='decline'){
                vp3_phone_information_need_v1(!empty($group['proposals'])||!empty($group['replacements']),409);
                vp3_lesson_retire_v1($state,$key,'declined');
            }elseif($decision==='undo'){
                vp3_phone_information_need_v1(isset($state['active'][$key]),409);
                vp3_lesson_retire_v1($state,$key,'undo');
            }elseif($decision==='reconsider'){
                vp3_phone_information_need_v1((bool)$group['retired'],409);
                unset($state['retired'][$key]);
            }else vp3_phone_information_need_v1(false);
        }
    }
    vp3_lesson_store_v1($pdo,$ctx,$state);
    $state['revision']++;
    return vp3_lesson_report_v1($ctx,$state,$history,$outcomes,$priority);
}

// This runs before any messages leave the project transaction. Ordinary
// projects have no receipt, never count as trials and keep their old contract.
function vp3_lesson_register_v1(PDO $pdo,array $ctx,array $input,int $now):void
{
    vp3_phone_information_need_v1(vp3_lesson_available_v1($pdo),503);
    $state=vp3_lesson_read_v1($pdo,$ctx);
    $receipt=$input['lesson'];$key=$receipt['key']??null;
    vp3_phone_information_need_v1(!$state['paused']&&is_string($key)&&isset($state['active'][$key]),409);
    $saved=$state['active'][$key];
    $history=vp3_lesson_history_v1($pdo,$ctx,$state,$now,$outcomes);
    vp3_phone_information_need_v1(vp3_lesson_trusted_v1($saved,$history),409);
    $plan=$saved['plan'];$base=$history[array_key_first($saved['proof'])];
    $control=false;
    if(isset($saved['test'])){
        $context=$receipt['context']??null;
        vp3_phone_information_need_v1(is_string($context)&&isset(VP3_DECISION_CONTEXTS_V1[$context]),409);
        $r=vp3_decision_comparison_v1($saved,$context,$outcomes,$base['steps'][$plan['step']]['hours']);
        $draft=vp3_decision_draft_v1($ctx,$key,$saved,$base,$r);
        vp3_phone_information_need_v1($draft&&$receipt===$draft['receipt'],409);
        $control=$r['arm']==='A';
        if($r['kept']){
            $watch=$saved['test']['watch'][$context]??[];
            $state['active'][$key]['test']['watch'][$context]=array_slice([...$watch,$input['project_id']],-8);
        }else $state['active'][$key]['test']['runs'][$context][]=[$input['project_id'],$r['arm']];
    }else{
        vp3_phone_information_need_v1($receipt===vp3_lesson_receipt_v1($ctx,$key,$saved),409);
        $state['active'][$key]['trials']=array_slice([...$saved['trials'],$input['project_id']],-24);
    }
    $expected=vp3_lesson_template_v1($base,$control?null:$plan);$steps=$input['steps'];
    vp3_phone_information_need_v1(vp3_lesson_shape_v1($steps)===vp3_lesson_shape_v1($expected),409);
    $index=$plan['step']-1;
    if($plan['kind']==='collect')vp3_phone_information_need_v1(str_contains($steps[$index]['message'],vp3_lesson_instruction_v1($plan))!==$control,409);
    if($plan['kind']==='parallel')vp3_phone_information_need_v1($steps[0]['recipient']['device_id']!==$steps[$index]['recipient']['device_id'],409);
    vp3_lesson_store_v1($pdo,$ctx,$state);
}

function vp3_lesson_complete_v1(PDO $pdo,array $ctx,string $id,int $now):void
{
    if(!vp3_lesson_available_v1($pdo))return;
    $state=vp3_lesson_read_v1($pdo,$ctx);
    if($state['paused'])return;
    foreach($state['active'] as $key=>$saved){
        if(!in_array($id,$saved['trials'],true)||in_array($id,$saved['finished'],true))continue;
        $history=vp3_lesson_history_v1($pdo,$ctx,$state,$now,$outcomes);
        if(!isset($history[$id])||!vp3_lesson_trusted_v1($saved,$history))return;
        $saved['finished']=array_slice([...$saved['finished'],$id],-24);
        $state['active'][$key]=$saved;
        if(vp3_lesson_results_v1($saved,$history)['streak']>=2){
            vp3_improve_failure_v1($state,$key,$saved);
            vp3_lesson_retire_v1($state,$key,'regression');
        }
        vp3_lesson_store_v1($pdo,$ctx,$state);
        return;
    }
}
