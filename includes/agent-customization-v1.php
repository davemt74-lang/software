<?php
declare(strict_types=1);

/** An owner-selected presentation preference. No capabilities, commands, code or model output. */
const VP3_EDUCATION_ORDER_FORMAT_V1=1;
require_once __DIR__.'/agent-personal-trials-v1.php';

function vp3_personal_setting_read_v1(PDO $pdo,int $owner,int $agent,string $specialist,string $name,bool $lock=false): array
{
    $q=$pdo->prepare('SELECT revision,body_json FROM agent_personal_settings_v1
        WHERE owner_user_id=? AND agent_id=? AND specialist=? AND setting_name=?'
        .($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$owner,$agent,$specialist,$name]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    return ['revision'=>(int)($row['revision']??0),'body'=>$row?json_decode($row['body_json'],true,12,JSON_THROW_ON_ERROR):[]];
}

/** Only internal allowlisted handlers can save. The caller holds the owner transaction. */
function vp3_personal_setting_store_v1(PDO $pdo,int $owner,int $agent,string $specialist,string $name,int $revision,array $body): int
{
    $education=$specialist==='education'&&$name==='example_order'
        &&in_array($body['value']??null,['standard','example_first','after_miss'],true);
    $operator=$specialist==='operator'&&$name==='app_layout'&&($body['format']??null)===1
        &&function_exists('vp3_operator_layout_validate_v1')
        &&vp3_operator_layout_validate_v1($body['layout']??null)===$body['layout'];
    $trial=in_array($specialist,['operator','education'],true)&&$name==='presentation_trial'
        &&($body['format']??null)===1&&!array_diff(array_keys($body),['format','disabled','history','ticket','base','offered',
            'before','during','until','preview','expires','post','visits','sequence','stamp','lesson','note']);
    $home=$name==='home_layout'&&($body['format']??null)===1&&function_exists('vp3_discovery_home_layout_v1')
        &&array_keys($body)===['format','layout','previous']
        &&vp3_discovery_home_layout_v1($specialist,$body['layout'])===$body['layout']
        &&vp3_discovery_home_layout_v1($specialist,$body['previous'])===$body['previous'];
    $directory=$specialist==='directory'&&$name==='pinned_specialists'
        &&function_exists('vp3_directory_pins_valid_v1')&&vp3_directory_pins_valid_v1($body);
    $prompts=$name==='chat_prompts'&&function_exists('vp3_dashboard_prompts_valid_v1')
        &&vp3_dashboard_prompts_valid_v1($specialist,$body);
    $hardware=$specialist==='hardware'&&$name==='notices'&&count($body)===2
        &&is_int($body['bench']??null)&&$body['bench']>=0&&is_int($body['offer']??null)&&$body['offer']>=0;
    $preferences=$specialist==='directory'&&$name==='personal_preferences'
        &&function_exists('vp3_pref_valid_v1')&&vp3_pref_valid_v1($body);
    $plans=$specialist==='directory'&&$name==='project_plans'
        &&function_exists('vp3_plan_valid_v1')&&vp3_plan_valid_v1($body);
    $strategies=$specialist==='directory'&&$name==='strategy_library'
        &&function_exists('vp3_strategy_valid_v1')&&vp3_strategy_valid_v1($body);
    $improvements=$specialist==='directory'&&$name==='improvement_reports'
        &&function_exists('vp3_improve_valid_v1')&&vp3_improve_valid_v1($body);
    $learning=$name==='response_learning'&&function_exists('vp3_response_valid_v1')&&vp3_response_valid_v1($specialist,$body);
    if(!$pdo->inTransaction()||!($education||$operator||$trial||$home||$directory||$prompts||$learning||$hardware||$improvements||$strategies||$plans||$preferences))throw new LogicException('Unsupported personal setting.');
    $args=[$revision+1,json_encode($body,JSON_THROW_ON_ERROR|($prompts?JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES:0)),$owner,$agent,$specialist,$name];
    if(!$revision){
        $q=$pdo->prepare('INSERT INTO agent_personal_settings_v1 (revision,body_json,owner_user_id,agent_id,specialist,setting_name) VALUES(?,?,?,?,?,?)');
    }else{
        $q=$pdo->prepare('UPDATE agent_personal_settings_v1 SET revision=?,body_json=?
            WHERE owner_user_id=? AND agent_id=? AND specialist=? AND setting_name=? AND revision=?');
        $args[]=$revision;
    }
    $q->execute($args);
    if($q->rowCount()!==1)throw new RuntimeException('Your setting changed. Reopen '.ucfirst($specialist).'.',409);
    return $revision+1;
}

/** Compute a demonstration with different inputs, using only an authorized saved exercise. */
function vp3_education_example_v1(array $item): array
{
    $a=$item['lesson']['activity'];
    $round=$item['progress']['checks'];
    $choice=$a['choices'][($round+1)%count($a['choices'])];
    if($a['kind']==='snippet'){
        $values=array_column($a['inputs'],'initial');
        $steps=[];
        foreach($values as $i=>$value)$steps[]='x'.$i.' ('.$a['inputs'][$i]['label'].') = '.$value;
        $result=vp3_learning_run_v1($a['program'],$values);
        if($result===null)return [$item['lesson']['teach'],$item['lesson']['share']];
        $formula=vp3_learning_formula_v1($a['program']);
        $numeric=preg_replace_callback('/\bx(\d+)\b/',static fn($m)=>(string)$values[(int)$m[1]],$formula);
        return ['Start with '.implode(', ',$steps).'.','Substitute those values into '.$formula.'.',
            $a['output'].' = '.$numeric.' = '.round($result,4).'.'];
    }
    if($a['kind']==='lab'){
        $axis=($round+1)%count($a['axes']);
        $rating=$choice['ratings'][$axis];
        return ['Consider '.$choice['label'].' using only '.$a['axes'][$axis].'.',
            'It scores '.$rating.' out of 10. Multiply by ten to convert the score to a percentage.',
            $rating.' × 10 = '.($rating*10).'% fit.'];
    }
    return ['Consider the choice “'.$choice['label'].'”.',$choice['result'],$item['lesson']['teach']];
}

/** Pending approvals are per Chat and expire. Accepted order is per Agent, across private Education lessons. */
function vp3_education_order_v1(PDO $pdo,array $user,array $state,array $access,?array $item,array $input): ?array
{
    $action=$input['action']??'';
    $review=in_array($action,['education_keep_order','education_restore_order','education_modify_order','education_file_order'],true);
    $mutate=$review||in_array($action,['education_preview_order','education_accept_order','education_try_order',
        'education_dismiss_order','education_undo_order','education_reset_order'],true);
    if(!table_exists('agent_personal_settings_v1')){
        if($mutate)throw new RuntimeException('Run Database Upgrade.',503);
        return null;
    }
    $owner=(int)$user['id'];$aid=$state['agent'];
    $saved=vp3_personal_setting_read_v1($pdo,$owner,$aid,'education','example_order',$mutate);
    $revision=$saved['revision'];
    $body=$saved['body']+['value'=>'standard','dismissed'=>false,'format'=>VP3_EDUCATION_ORDER_FORMAT_V1];
    $compatible=$body['format']===VP3_EDUCATION_ORDER_FORMAT_V1;
    $active=in_array($body['value'],['example_first','after_miss'],true);
    $canUse=$compatible&&$state['filing'];
    $now=time();
    $trialRow=vp3_trial_read_v1($pdo,$owner,$aid,'education',$mutate||in_array($action,['education_check','education_example'],true));
    $t=$trialRow['body'];
    $accessStamp=hash('sha256',json_encode([$state['scope'],vp3_specialist_runtime_stamp_v1($access)],JSON_THROW_ON_ERROR));
    $testing=isset($t['until']);
    $trialAllowed=$canUse&&($t['stamp']??null)===$accessStamp&&($t['base']??null)===$revision;
    $lessons=[];
    $requested=(int)($item['progress']['example_requests']??0);
    $evidence=[];
    if(!$testing&&$item&&$canUse&&!$active&&!$body['dismissed']&&$requested>0){
        $lessons=vp3_education_lessons_v1($pdo,$user,$aid,$state['cid']);
        foreach($lessons as $lesson){
            if($lesson['examples']>0)$evidence[]=[(int)$lesson['id'],(int)$lesson['examples']];
        }
    }
    $suggest=array_sum(array_column($evidence,1))>=2;
    if($suggest&&in_array($action,['education_example','education_preview_order'],true)){
        if(!$trialAllowed){
            $t=vp3_trial_offer_v1($t,$revision,array_sum(array_column($lessons,'correct')),array_sum(array_column($lessons,'checks')),$now);
            $t['stamp']=$accessStamp;
        }
        $t['lesson']=$item['id'];
        // Refresh the baseline up to the actual decision, including intervening answers.
        $t['before']=[array_sum(array_column($lessons,'correct')),array_sum(array_column($lessons,'checks'))];
    }
    $stamp=hash('sha256',json_encode([$state['scope'],$state['revision'],$item['id']??0,$item['version']??0,
        $evidence,vp3_specialist_runtime_stamp_v1($access),$canUse,VP3_EDUCATION_ORDER_FORMAT_V1],JSON_THROW_ON_ERROR));
    $pending=$body['pending']??null;
    $valid=$suggest&&$pending&&$pending['expires']>=time()&&hash_equals($pending['stamp'],$stamp);
    if($mutate){
        if(($input['order_revision']??null)!==$revision)throw new RuntimeException('Your presentation setting changed.',409);
        $before=$body['value'];
        if($review){
            vp3_trial_require_v1($t,$input,$action==='education_file_order'?['review']:['trial','review'],$now);
            if($action!=='education_restore_order'&&!$trialAllowed)throw new RuntimeException('Check your Education access.',409);
            if($action==='education_file_order'){
                vp3_trial_file_v1($pdo,$user,$aid,$state['cid'],'education',$t);
            }else{
                $decision=match($action){'education_keep_order'=>'keep','education_modify_order'=>'modify',default=>'restore'};
                $t=vp3_trial_end_v1($t,$decision,$now);
                $body['previous']='standard';
                $body['value']=match($decision){'keep'=>'example_first','modify'=>'after_miss',default=>'standard'};
                $body['dismissed']=$decision==='restore';
            }
        }elseif($testing){
            throw new RuntimeException('Finish the trial first.',409);
        }elseif($action==='education_undo_order'||$action==='education_reset_order'){
            if($action==='education_undo_order'&&(!$active||($body['previous']??null)!=='standard'))
                throw new RuntimeException('No previous exercise order is available.',409);
            $t=['format'=>1,'history'=>$t['history']??[]];
            $body=['format'=>VP3_EDUCATION_ORDER_FORMAT_V1,'value'=>'standard','dismissed'=>$action==='education_undo_order',
                'history'=>$body['history']??[]];
        }else{
            if(!$canUse||!$item)throw new RuntimeException('Private exercise access required.',403);
            if(!$suggest||($input['version']??null)!==$item['version'])throw new RuntimeException('Review this lesson again.',409);
            if($action==='education_preview_order'){
                $body['pending']=['stamp'=>$stamp,'nonce'=>bin2hex(random_bytes(16)),'expires'=>time()+900];
                $valid=true;
                $t['base']=$revision+1;
            }elseif($action==='education_accept_order'||$action==='education_try_order'){
                if(!$valid||!is_string($input['preview']??null)||!hash_equals($pending['nonce'],$input['preview']))
                    throw new RuntimeException('Preview this change again.',409);
                if($action==='education_try_order'){
                    if(!$trialAllowed||!isset($t['ticket']))throw new RuntimeException('Preview the trial again.',409);
                    $t=vp3_trial_begin_v1($t,$now);
                    $t['base']=$revision+1;
                }else{
                    $body['previous']=$before;$body['value']='example_first';
                    $body['reason']='requested_examples';
                    if(isset($t['ticket']))$t=vp3_trial_end_v1($t,'accept',$now);
                }
            }else{
                $body['dismissed']=true;
                if(isset($t['ticket']))$t=vp3_trial_end_v1($t,'dismiss',$now);
            }
        }
        if(!in_array($action,['education_preview_order','education_file_order'],true)){
            unset($body['pending']);
            $valid=$suggest=false;
            $entry=['at'=>time(),'event'=>$action,'from'=>$before,'to'=>$body['value'],
                'reason'=>$action==='education_accept_order'?'requested_examples':'owner_choice'];
            $body['history']=array_slice([$entry,...($body['history']??[])],0,8);
        }
        if($action!=='education_file_order')$revision=vp3_personal_setting_store_v1($pdo,$owner,$aid,'education','example_order',$revision,$body);
        $active=in_array($body['value'],['example_first','after_miss'],true);
    }
    $testing=isset($t['until']);
    $trialAllowed=$canUse&&($t['stamp']??null)===$accessStamp&&($t['base']??null)===$revision;
    $during=$testing&&$trialAllowed&&$now<$t['until'];
    if($during&&$action==='education_check')vp3_trial_result_v1($t,!empty($item['progress']['last_check']['correct']));
    vp3_trial_write_v1($pdo,$owner,$aid,'education',$trialRow,$t);
    $adaptive=$body['value']==='after_miss';
    $first=$during||($active&&$canUse&&(!$adaptive||($item['progress']['last_check']['correct']??null)===false));
    $view=['revision'=>$revision,'first'=>$first,'suggest'=>$suggest,'undo'=>$active,'dismissed'=>!empty($body['dismissed']),
        'paused'=>$active&&!$canUse,'adaptive'=>$adaptive,'preview'=>$valid?$body['pending']['nonce']:null,
        'reason'=>$active?'You requested worked examples and approved this order.':null];
    if($testing||!empty($t['history'])){
        $view['personal']=vp3_trial_view_v1('education',$t,$now)+['blocked'=>$testing&&!$trialAllowed];
    }
    if($item&&$state['filing']&&($first||$valid||($item['progress']['example_round']??-1)===$item['progress']['checks']))
        $view['steps']=vp3_education_example_v1($item);
    return $view;
}
