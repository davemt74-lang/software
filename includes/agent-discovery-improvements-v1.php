<?php
declare(strict_types=1);

require_once __DIR__.'/agent-discovery-learning-v1.php';

// No transcripts, assignments, filenames or phone details in this record.
// The worker only needs consent, a destination binding and deduplication keys.
function vp3_improve_valid_v1(array $b):bool
{
    if(array_keys($b)!==['format','scope','reports','last','post','seen','quiet']||$b['format']!==1
        ||!is_bool($b['reports'])||!is_int($b['last'])||$b['last']<0||!is_int($b['post'])||$b['post']<0)return false;
    foreach(['seen','quiet'] as $list){
        if(!is_array($b[$list])||!array_is_list($b[$list])||count($b[$list])>32)return false;
        foreach($b[$list] as $token)if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
    }
    return is_string($b['scope'])&&preg_match('/^[a-f0-9]{64}$/D',$b['scope'])===1;
}

function vp3_improve_state_v1(PDO $pdo,int $uid,int $aid,string $scope,bool $lock=false):array
{
    $row=vp3_personal_setting_read_v1($pdo,$uid,$aid,'directory','improvement_reports',$lock);
    if(!$row['revision']||!vp3_improve_valid_v1($row['body'])||$row['body']['scope']!==$scope){
        $row['body']=['format'=>1,'scope'=>$scope,'reports'=>false,'last'=>0,'post'=>0,'seen'=>[],'quiet'=>[]];
    }
    return $row;
}

function vp3_improve_hash_v1(array $data):string
{
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}

function vp3_improve_need_v1(bool $ok,int $status=409):void
{
    if(!$ok)throw new RuntimeException('Refresh the private improvement review.',$status);
}

function vp3_improve_options_v1(array $l,array $signals):array
{
    $votes=$signals['choices'];arsort($votes);
    $idea=$l['idea'];$blocked=$l['avoid'];$list=[];
    $blocked[$l['current']]=true;
    if($l['candidate'])$blocked[$l['candidate']]=true;
    if(($l['history'][0]['decision']??'')==='dismissed')$blocked[$l['history'][0]['to']]=true;
    // A vote describes a requested change. Never treat it as a predicted win.
    $preferred=[$idea['style']??null,...array_keys($votes)];
    if($l['signals']['retries'])array_push($preferred,'example','proof');
    if($l['signals']['unused'])array_push($preferred,'next','short');
    foreach([...$preferred,'next','example','proof','short','detail'] as $style){
        if(!$style||$style==='standard'||isset($blocked[$style])||!isset($l['styles'][$style]))continue;
        $blocked[$style]=true;
        $list[]=['style'=>$style,'label'=>$l['styles'][$style]['label'],'instruction'=>$l['styles'][$style]['cue'],
            'matches'=>$votes[$style]??0,'total'=>$l['signals']['corrections']];
        if(count($list)===3)break;
    }
    return $list;
}

function vp3_improve_specialist_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,string $kind,string $focus):?array
{
    $signals=[];
    $l=vp3_response_learning_v1($pdo,$user,$aid,$cid,$scope,['kind'=>$kind,'operation'=>'open','focus'=>$focus],$signals);
    if($l['rebound']||in_array($l['phase'],['paused','preview'],true))return null;
    $name=vp3_specialist_catalog_v1()[$kind]['label'];
    if($focus!=='')$name.=' · '.vp3_adapt_activities_v1($kind)[$focus];
    $stage=$l['phase'];$why='';$options=[];$summary='';$canKeep=false;
    $before=$l['comparison']['before'];$during=$l['comparison']['during'];$metric='helpful ratings';
    if($l['recovered']){
        $stage='recovery';
        $why=match($l['recovered']){
            'ratings'=>'Two consecutive ratings were unhelpful.',
            'corrections'=>'Two consecutive replies needed corrections.',
            'decline'=>'The completion rate dropped.',
            default=>'Two consecutive attempts failed.'
        };
        $summary=$name.' · '.$why.' The previous approach is back in use.';
    }elseif($stage==='learning'){
        if($l['idea']){
            $why=$l['idea']['why'];
            $summary=$name.' · '.$why;
        }else{
            $last=$l['history'][0]??null;
            if(($last['decision']??null)!=='kept'||$last['to']!==$l['current'])return null;
            $stage='kept';$why='You kept “'.$l['styles'][$l['current']]['label'].'”.';
            $scores=$last['measure']??$last;
            $before=$scores['before'];$during=$scores['during'];
            if(isset($last['measure']))$metric='comparable actions completed';
        }
    }else{
        $canKeep=$l['comparison']['can_keep'];
        foreach($l['outcomes']['groups'] as $g){
            if(!$g['during'][1]||($l['outcomes']['basis']&&$g['metric']!==$l['outcomes']['basis']['metric']))continue;
            if($canKeep&&($g['delta']??0)<=0)continue;
            $before=$g['before'];$during=$g['during'];$metric=$g['label'].' completed';break;
        }
        $why='Testing '.$l['styles'][$l['candidate']]['label'].'.';
    }
    if($stage==='trial'||$stage==='review'||$stage==='kept'){
        $summary=$name.' · '.$why;
        if($before[1])$summary.=' Before the trial · '.implode('/',$before).' '.$metric.'.';
        $summary.=$during[1]?' During the trial · '.implode('/',$during).' '.$metric.'.':' Waiting for trial results.';
        if($canKeep)$summary.=' Ready for your decision.';
        elseif($stage==='review')$summary.=' The trial ended without enough evidence to keep this change.';
    }
    if(in_array($stage,['learning','recovery'],true)){
        $options=$l['idea']?vp3_improve_options_v1($l,$signals):[];
        if(!$options&&$stage==='learning')return null;
        if($options)$summary.=' Consider “'.$options[0]['label'].'”.';
    }
    $id=vp3_improve_hash_v1([$scope,$kind,$focus,$l['stamp']]);
    $token=vp3_improve_hash_v1([$id,$l['revision'],$stage,$l['idea']['token']??null,$l['outcomes']['revision'],
        $l['candidate'],$signals,$options,$before,$during,$canKeep]);
    $private=['kind'=>$kind,'focus'=>$focus,'stamp'=>$l['stamp'],'learning_revision'=>$l['revision'],
        'phase'=>$l['phase'],'outcome_revision'=>$l['outcomes']['revision']];
    return ['type'=>'specialist','id'=>$id,'token'=>$token,'title'=>$name,'stage'=>$stage,'reason'=>$why,'summary'=>$summary,
        'kind'=>$kind,'focus'=>$focus,'options'=>$options,'before'=>$before,'during'=>$during,'metric'=>$metric,
        'counts'=>$l['signals'],'canKeep'=>$canKeep,'canStop'=>$l['candidate']!==null,'until'=>$l['until'],
        'priority'=>$stage==='recovery'?0:($canKeep||$stage==='review'?1:($stage==='learning'?2:3)),
        'impact'=>array_sum(array_intersect_key($l['signals'],array_flip(['corrections','unused','retries']))),'_native'=>$private,'_idea'=>$l['idea']['token']??null];
}

// Enumerate roles with saved evidence or recent native activity. Only the
// canonical paired-turn reader may count votes, task receipts or retries.
function vp3_improve_scan_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,bool $worker=false):array
{
    $uid=(int)$user['id'];$management=vp3_specialist_management_state_v1($pdo,$user);
    vp3_improve_need_v1(!empty($management['ready']),403);
    $roles=[];
    foreach($management['specialists'] as $p){
        if(!empty($p['allowed'])&&!empty($p['rail_visible'])&&(!$worker||$p['activity_mode']==='proactive'))$roles[$p['id']]=$p;
    }
    $q=$pdo->prepare("SELECT specialist,body_json FROM agent_personal_settings_v1 WHERE owner_user_id=? AND agent_id=? AND setting_name='response_learning' LIMIT 40");
    $q->execute([$uid,$aid]);$saved=array_column($q->fetchAll(PDO::FETCH_ASSOC),'body_json','specialist');
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE conversation_id=? AND role='assistant' AND user_id IS NULL
        ORDER BY id DESC LIMIT 100");
    $q->execute([$cid]);$hints=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){
        $m=json_decode((string)$raw,true,32)['everyday_learning_v1']??null;
        if(!is_array($m)||!is_string($m['kind']??null)||!isset($roles[$m['kind']]))continue;
        $k=$m['kind'];$focus=$m['activity']??'';
        if(!is_string($focus)||!isset(vp3_adapt_activities_v1($k)[$focus]))$focus='';
        $hints[$k][$focus]=true;
    }
    // A guided question can have a receipt without a stored learning profile.
    // Read only a short prefix to select candidates. The paired reader below
    // revalidates every answer and never treats a prefix alone as evidence.
    $q=$pdo->prepare("SELECT SUBSTR(message,1,100) FROM chat_messages WHERE conversation_id=? AND user_id=? AND role='user'
        ORDER BY id DESC LIMIT 100");
    $q->execute([$cid,$uid]);
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $prefix){
        if(!str_starts_with((string)$prefix,'Help me with '))continue;
        foreach(vp3_specialist_catalog_v1() as $k=>$def){
            if(isset($roles[$k])&&str_starts_with($prefix,'Help me with '.$def['label'].'. '))$hints[$k]['']=true;
        }
    }
    $rows=[];$projects=isset($roles['tasks']);
    foreach($roles as $kind=>$permission){
        if(!isset($saved[$kind])&&!isset($hints[$kind]))continue;
        $stamp=vp3_response_stamp_v1($scope,$permission);
        $b=isset($saved[$kind])?json_decode($saved[$kind],true,12):vp3_response_initial_v1($stamp);
        if(!is_array($b)||!vp3_response_valid_v1($kind,$b)||$b['paused']||$b['stamp']!==$stamp){
            if($kind==='tasks')$projects=false;
            continue;
        }
        $tasks=$hints[$kind]??[];
        foreach($b['activities']??[] as $focus=>$child)if(!$child['paused'])$tasks[$focus]=true;
        if($b['ratings']||$b['test']||!empty($b['progress']['links'])||!empty($b['monitor']))$tasks['']=true;
        foreach($tasks as $focus=>$_){
            if(!empty($b['activities'][$focus]['paused']))continue;
            $entry=vp3_improve_specialist_v1($pdo,$user,$aid,$cid,$scope,$kind,$focus);
            if($entry)$rows[]=$entry;
        }
    }
    if($projects&&vp3_monitor_feed_v1($pdo,$uid,$aid,$cid)
        &&schema_metadata_table_exists($pdo,'vp3_phone_project_learning_v1')
        &&schema_metadata_table_exists($pdo,'vp3_phone_projects_v1')){
        // A specialist without phone permissions can still review its own work.
        try{
            require_once __DIR__.'/phone-tracking-chat-v1.php';
            $ctx=vp3_dispatch_context_v1($pdo,$uid,['agent_id'=>$aid,'conversation_id'=>$cid]);
            if(vp3_request_thread_ready_v1($pdo)){
                $report=vp3_lesson_decide_v1($pdo,$ctx,['decision'=>'review'],time());
                array_push($rows,...vp3_improve_projects_v1($scope,$report));
            }
        }catch(RuntimeException $e){
            if($e instanceof PDOException||!in_array($e->getCode(),[403,404,409,503],true))throw $e;
        }
    }
    usort($rows,static fn($a,$b)=>($a['priority']<=>$b['priority'])?:(($b['impact']??0)<=>($a['impact']??0))?:strcmp($a['id'],$b['id']));
    return $rows;
}


function vp3_improve_projects_v1(string $scope,array $report):array
{
    $rows=[];
    foreach($report['groups'] as $g){
        if($g['suspended']||in_array($g['retired'],['declined','undo'],true))continue;
        $active=$g['active'];$options=$g['replacements']??$g['proposals'];
        $decision=$g['decision']??null;
        $unresolved=$decision?array_sum($decision['totals'])-$decision['totals']['completed']:0;
        if(!$options&&!$active&&$unresolved<3)continue;
        $stage=$g['retired']==='regression'?'recovery':'learning';
        $id=vp3_improve_hash_v1([$scope,'project',$g['key']]);
        $token=vp3_improve_hash_v1([$id,$report['token']]);
        $r=$active['results']??null;$choices=[];
        foreach($options as $p){
            $label=match($p['kind']){
                'collect'=>!empty($p['numbered'])?'Numbered checklist':'Ask for details first',
                'timing'=>'Allow '.$p['hours'].' hours','parallel'=>'Prepare in parallel'
            };
            $choices[]=['label'=>$label,'step'=>$p['step'],'instruction'=>$p['instruction'],'kind'=>$p['kind'],
                'matches'=>$p['affected'],'total'=>$p['observed'],'complete'=>$p['complete'],'hits'=>$p['hits'],'seconds'=>$p['seconds']];
        }
        if(isset($active['branches'])){
            $stage='trial';$reason='Original workflow (A) against step '.$active['step'].' (B) · '.$active['instruction'];
            $lines=[];
            foreach($decision['contexts'] as $comparison){
                if($comparison['reverted'])$stage='recovery';
                elseif($comparison['canAdopt']&&$stage!=='recovery')$stage='review';
                elseif($comparison['kept']&&$stage==='trial')$stage='kept';
                if($comparison['a']['started']+$comparison['b']['started']+$comparison['missing'])$lines[]=$comparison['summary'];
            }
            $summary='Phone projects · '.($lines?implode(' ',$lines):'A/B comparison approved. Choose routine or unfamiliar work for the first project.');
        }elseif($active){
            $stage=$r['kept']?'kept':($r['can_keep']?'review':'trial');
            $reason='Step '.$active['step'].' · '.$active['instruction'];
            $method=match($active['kind']){'collect'=>'a checklist','timing'=>'an adjusted deadline','parallel'=>'parallel preparation'};
            $summary='Phone projects · '.($r['kept']?'Using ':'Testing ').$method.' on step '.$active['step'].'. Prior setbacks · '.implode('/',$r['prior']).'.';
            if($r['recent'][1]){
                $summary.=' Trials with setbacks · '.implode('/',$r['recent']).'.';
                if($r['recent'][1]>=3&&abs($r['difference'])>=60){
                    $summary.=' Average completion was '.round(abs($r['difference'])/60).' min '.($r['difference']>0?'faster.':'slower.');
                }
            }else $summary.=' The approved trial is waiting for its first result.';
            if($r['can_keep'])$summary.=' Ready for your decision.';
            if($r['kept'])$summary.=' You kept the change.';
        }elseif(!$options){
            $reason=$unresolved.' unfinished projects. Review outstanding work before proposing a change.';
            $summary='Phone projects · '.$reason;
        }else{
            $top=$options[0];
            $reason=($stage==='recovery'?$g['reason'].' The previous workflow was restored. ':'')
                .'Step '.$top['step'].' · '.match($top['kind']){
                    'collect'=>'Repeated requests for missing details.',
                    'timing'=>'Repeated late submissions.',
                    'parallel'=>'Independent preparation waited for another phone.'
                };
            $summary='Phone projects · '.$reason.' “'.$choices[0]['label'].'” matched '.$top['affected'].' of '.$top['observed'].' past projects in replay.';
        }
        if($decision&&!isset($active['branches'])){
            $totals=$decision['totals'];
            $summary.=' Priority · '.$decision['label'].'. Completed '.$totals['completed'].'/'.array_sum($totals).' starts.';
            foreach(['pending','overdue','abandoned','rejected','unsuccessful'] as $status)if($totals[$status])$summary.=' '.$totals[$status].' '.$status.'.';
        }
        $rows[]=['type'=>'project','decision'=>$decision,'id'=>$id,'token'=>$token,'title'=>$g['title'],'stage'=>$stage,'reason'=>$reason,
            'summary'=>$summary,'options'=>$choices,'results'=>$r,'canKeep'=>!empty($r['can_keep']),'canStop'=>(bool)$active,
            'priority'=>$stage==='recovery'?0:($stage==='review'?1:($stage==='learning'?2:3)),
            'impact'=>$options[0]['affected']??0,'_quiet'=>vp3_improve_hash_v1([$id,$stage,$choices,$g['observations'],$decision['totals']??[]]),'_native'=>['revision'=>$report['revision'],'token'=>$report['token'],'key'=>$g['key']]];
    }
    return $rows;
}

function vp3_improve_act_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,array $item,string $decision,?int $option):void
{
    $native=$item['_native'];
    if($decision==='trial')vp3_improve_need_v1($option!==null&&isset($item['options'][$option]));
    elseif($decision==='stop')vp3_improve_need_v1($item['canStop']);
    elseif($decision==='keep')vp3_improve_need_v1($item['canKeep']);
    else vp3_improve_need_v1(false,422);
    if($item['type']==='project'){
        $action=match($decision){'trial'=>$item['stage']==='recovery'?'refine':'approve','stop'=>'undo','keep'=>'keep'};
        vp3_lesson_decide_v1($pdo,[(int)$user['id'],$aid,$cid],$native+['decision'=>$action,'option'=>$option],time());
        return;
    }
    if($decision==='trial'){
        // Both transitions share the discovery owner lock. If either loses
        // its authorization or baseline, neither the preview nor trial commits.
        $preview=vp3_response_learning_v1($pdo,$user,$aid,$cid,$scope,$native+['operation'=>'preview_idea',
            'token'=>$item['_idea'],'style'=>$item['options'][$option]['style']]);
        vp3_improve_need_v1($preview['phase']==='preview');
        $native['learning_revision']=$preview['revision'];$native['phase']='preview';
        $native['outcome_revision']=$preview['outcomes']['revision'];
        $decision='start';
    }
    $native['operation']=$decision==='stop'?'restore':$decision;
    if($native['operation']==='restore')unset($native['outcome_revision']);
    vp3_response_learning_v1($pdo,$user,$aid,$cid,$scope,$native);
}

// Tokens bind an explicit choice to the live scope, native evidence and
// preference revision. Never accept a client-generated method or proof.
function vp3_improve_board_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,array $input):array
{
    $uid=(int)$user['id'];$decision=$input['decision']??'review';
    vp3_improve_need_v1(in_array($decision,['review','reports','trial','keep','stop','draft','dismiss','goal','compare','adopt'],true),422);
    $allowed=['action','operation','decision','scope','agent','cid','owner','csrf_token'];
    $write=$decision!=='review';
    if($write)array_push($allowed,'revision','confirmed');
    if($decision==='reports')$allowed[]='enabled';
    if($write&&$decision!=='reports')array_push($allowed,'id','token');
    if(in_array($decision,['trial','compare'],true))$allowed[]='option';
    if($decision==='goal')$allowed[]='goal';
    if(in_array($decision,['draft','adopt'],true))$allowed[]='context';
    vp3_improve_need_v1(!array_diff(array_keys($input),$allowed),422);
    vp3_improve_need_v1(!$write||($pdo->inTransaction()&&($input['confirmed']??null)===true),403);
    vp3_improve_need_v1(schema_metadata_table_exists($pdo,'agent_personal_settings_v1'),503);
    $row=vp3_improve_state_v1($pdo,$uid,$aid,$scope,$write);$prefs=$row['body'];$revision=$row['revision'];
    vp3_improve_need_v1(!$write||($input['revision']??null)===$revision);
    $feed=vp3_monitor_feed_v1($pdo,$uid,$aid,$cid);
    if($decision==='reports'){
        vp3_improve_need_v1(is_bool($input['enabled']??null),422);
        vp3_improve_need_v1($feed||!$input['enabled'],403);
        $prefs['reports']=$input['enabled'];
    }elseif($write){
        $rows=vp3_improve_scan_v1($pdo,$user,$aid,$cid,$scope);
        $id=$input['id']??null;
        vp3_improve_need_v1(is_string($id),422);
        $item=array_column($rows,null,'id')[$id]??null;
        vp3_improve_need_v1($item&&$item['token']===($input['token']??null)&&!in_array($item['_quiet']??$item['token'],$prefs['quiet'],true));
        if($decision==='draft'){
            vp3_improve_need_v1($item['type']==='project'&&$item['canStop']);
            $native=$item['_native'];
            $report=vp3_lesson_decide_v1($pdo,[$uid,$aid,$cid],['decision'=>'review'],time());
            $active=array_column($report['groups'],null,'key')[$native['key']]['active']??null;
            vp3_improve_need_v1($active&&$native['token']===$report['token']);
            if(isset($active['branches'])){
                $context=$input['context']??null;
                vp3_improve_need_v1(is_string($context)&&!empty($active['branches'][$context]));
                $active=$active['branches'][$context];
            }else vp3_improve_need_v1(!array_key_exists('context',$input),422);
            return ['draft'=>['steps'=>$active['steps'],'active'=>$active]];
        }
        if(in_array($decision,['goal','compare','adopt'],true)){
            vp3_improve_need_v1($item['type']==='project',422);
            $params=array_intersect_key($input,array_flip(['goal','option','context','decision']));
            vp3_lesson_decide_v1($pdo,[$uid,$aid,$cid],$item['_native']+$params,time());
        }elseif($decision==='dismiss'){
            vp3_improve_need_v1(!$item['canStop']);
            $prefs['quiet']=array_slice([...$prefs['quiet'],$item['_quiet']??$item['token']],-32);
        }else{
            vp3_improve_need_v1($decision!=='trial'||is_int($input['option']??null),422);
            vp3_improve_act_v1($pdo,$user,$aid,$cid,$scope,$item,$decision,$input['option']??null);
        }
    }
    if($write)$revision=vp3_personal_setting_store_v1($pdo,$uid,$aid,'directory','improvement_reports',$revision,$prefs);
    $items=[];
    foreach(vp3_improve_scan_v1($pdo,$user,$aid,$cid,$scope) as $entry){
        if(in_array($entry['_quiet']??$entry['token'],$prefs['quiet'],true))continue;
        unset($entry['_native'],$entry['_idea'],$entry['_quiet']);
        $items[]=$entry;
    }
    return ['items'=>$items,'revision'=>$revision,'feed'=>$feed,'reports'=>$feed&&$prefs['reports']];
}

function vp3_improve_pending_v1(PDO $pdo,array $user,array $policy):bool
{
    $uid=(int)$user['id'];$aid=vp3_initiative_binding_agent_v1($policy);$cid=(int)($policy['conversation_id']??0);
    if($pdo->inTransaction()||empty($policy['enabled'])||!$cid||empty($policy['revision'])||vp3_participant_scope_v1()!==null
        ||!has_permission('chat.access',$user)||!table_exists('agent_personal_settings_v1')||!vp3_monitor_feed_v1($pdo,$uid,$aid,$cid))return false;
    $scope=vp3_improve_hash_v1([$policy['revision'],$uid,$aid,$cid]);
    $ready=static fn($b)=>$b['reports']&&$b['last']<=time()-86400;
    if(!$ready(vp3_improve_state_v1($pdo,$uid,$aid,$scope)['body']))return false;
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$uid,$aid,$cid,$user,$scope,$policy,$ready){
        vp3_initiative_owner_lock_v1($pdo,$user);
        if(vp3_initiative_policy_v1($user,$aid)!==$policy||!vp3_monitor_feed_v1($pdo,$uid,$aid,$cid))return false;
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        if(!has_permission('chat.access',$live)||vp3_initiative_report_gate_v1($pdo,$live,$cid,$aid)!=='ready'
            ||!vp3_agent_chat_conversation_v380($pdo,$cid,$uid,$aid?['id'=>$aid]:null,$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'))return false;
        $row=vp3_improve_state_v1($pdo,$uid,$aid,$scope,true);$b=$row['body'];
        if(!$ready($b))return false;
        require_once __DIR__.'/agent-preferences-v1.php';
        $prefs=vp3_pref_read_v1($pdo,$uid,$aid,$scope)['body'];
        if(!vp3_pref_report_due_v1(vp3_pref_active_v1($prefs,time()),$b['last'],time()))return false;
        require_once __DIR__.'/agent-strategy-board-v1.php';
        require_once __DIR__.'/agent-project-board-v1.php';
        $items=[...vp3_plan_summaries_v1($pdo,$live,$aid,$cid,$scope),...vp3_strategy_summaries_v1($pdo,$live,$aid,$cid,$scope),...vp3_improve_scan_v1($pdo,$live,$aid,$cid,$scope,true)];
        usort($items,static fn($a,$b)=>$a['priority']<=>$b['priority']);
        foreach($items as $item){
            // Per-topic state changes are independent of activity in other projects.
            $parts=[$item['id'],$item['stage'],$item['summary']];
            if(isset($item['material']))$parts[]=$item['material'];
            $fingerprint=vp3_improve_hash_v1($parts);
            if(in_array($fingerprint,$b['seen'],true)||in_array($item['_quiet']??$item['token'],$b['quiet'],true))continue;
            $text=$item['summary'].(!empty($item['plan'])?' Open Specialists → Improvements → Project planner.':
                (!empty($item['strategy'])?' Open Specialists → Improvements → Strategy library.':' Open Specialists → Improvements to review.'));
            $context=json_encode(['source'=>'improvement_review_v1','skip_brain_archive'=>true],JSON_THROW_ON_ERROR);
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
                VALUES (?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")->execute([$cid,$text,$context]);
            $b['post']=(int)$pdo->lastInsertId();$b['last']=time();
            require_once __DIR__.'/cloud-alert-wake-v1.php';
            require_once __DIR__.'/owner-alert-events-v3.php';
            vp3_owner_alert_event_v3($pdo,$uid,'agent_post',(string)$b['post']);
            vp3_cloud_alert_wake_v1($pdo);
            $b['seen']=array_slice([...$b['seen'],$fingerprint],-32);
            $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$cid,$uid]);
            vp3_personal_setting_store_v1($pdo,$uid,$aid,'directory','improvement_reports',$row['revision'],$b);
            return true;
        }
        return false;
    });
}
