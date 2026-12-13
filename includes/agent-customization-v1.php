<?php
declare(strict_types=1);

/** An owner-selected presentation preference. No capabilities, commands, code or model output. */
const VP3_EDUCATION_ORDER_FORMAT_V1=1;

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
        &&in_array($body['value']??null,['standard','example_first'],true);
    $operator=$specialist==='operator'&&$name==='app_layout'&&($body['format']??null)===1
        &&function_exists('vp3_operator_layout_validate_v1')
        &&vp3_operator_layout_validate_v1($body['layout']??null)===$body['layout'];
    if(!$pdo->inTransaction()||!($education||$operator))throw new LogicException('Unsupported personal setting.');
    $args=[$revision+1,json_encode($body,JSON_THROW_ON_ERROR),$owner,$agent,$specialist,$name];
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
    $mutate=in_array($action,['education_preview_order','education_accept_order','education_dismiss_order','education_undo_order','education_reset_order'],true);
    if(!table_exists('agent_personal_settings_v1')){
        if($mutate)throw new RuntimeException('Run Database Upgrade.',503);
        return null;
    }
    $owner=(int)$user['id'];$aid=$state['agent'];
    $saved=vp3_personal_setting_read_v1($pdo,$owner,$aid,'education','example_order',$mutate);
    $revision=$saved['revision'];
    $body=$saved['body']+['value'=>'standard','dismissed'=>false,'format'=>VP3_EDUCATION_ORDER_FORMAT_V1];
    $compatible=$body['format']===VP3_EDUCATION_ORDER_FORMAT_V1;
    $active=$body['value']==='example_first';
    $canUse=$compatible&&$state['filing'];
    $requested=(int)($item['progress']['example_requests']??0);
    $evidence=[];
    if($item&&$canUse&&!$active&&!$body['dismissed']&&$requested>0){
        foreach(vp3_education_lessons_v1($pdo,$user,$aid,$state['cid']) as $lesson){
            if($lesson['examples']>0)$evidence[]=[(int)$lesson['id'],(int)$lesson['examples']];
        }
    }
    $suggest=array_sum(array_column($evidence,1))>=2;
    $stamp=hash('sha256',json_encode([$state['scope'],$state['revision'],$item['id']??0,$item['version']??0,
        $evidence,vp3_specialist_runtime_stamp_v1($access),$canUse,VP3_EDUCATION_ORDER_FORMAT_V1],JSON_THROW_ON_ERROR));
    $pending=$body['pending']??null;
    $valid=$suggest&&$pending&&$pending['expires']>=time()&&hash_equals($pending['stamp'],$stamp);
    if($mutate){
        if(($input['order_revision']??null)!==$revision)throw new RuntimeException('Your presentation setting changed.',409);
        $before=$body['value'];
        if($action==='education_undo_order'||$action==='education_reset_order'){
            if($action==='education_undo_order'&&(!$active||($body['previous']??null)!=='standard'))
                throw new RuntimeException('No previous exercise order is available.',409);
            $body=['format'=>VP3_EDUCATION_ORDER_FORMAT_V1,'value'=>'standard','dismissed'=>$action==='education_undo_order',
                'history'=>$body['history']??[]];
        }else{
            if(!$canUse||!$item)throw new RuntimeException('Private exercise access required.',403);
            if(!$suggest||($input['version']??null)!==$item['version'])throw new RuntimeException('Review this lesson again.',409);
            if($action==='education_preview_order'){
                $body['pending']=['stamp'=>$stamp,'nonce'=>bin2hex(random_bytes(16)),'expires'=>time()+900];
                $valid=true;
            }elseif($action==='education_accept_order'){
                if(!$valid||!is_string($input['preview']??null)||!hash_equals($pending['nonce'],$input['preview']))
                    throw new RuntimeException('Preview this change again.',409);
                $body['previous']=$before;$body['value']='example_first';
                $body['reason']='requested_examples';
            }else $body['dismissed']=true;
        }
        if($action!=='education_preview_order'){
            unset($body['pending']);
            $valid=$suggest=false;
            $entry=['at'=>time(),'event'=>$action,'from'=>$before,'to'=>$body['value'],
                'reason'=>$action==='education_accept_order'?'requested_examples':'owner_choice'];
            $body['history']=array_slice([$entry,...($body['history']??[])],0,8);
        }
        $revision=vp3_personal_setting_store_v1($pdo,$owner,$aid,'education','example_order',$revision,$body);
        $active=$body['value']==='example_first';
    }
    $first=$active&&$canUse;
    $view=['revision'=>$revision,'first'=>$first,'suggest'=>$suggest,'undo'=>$active,'dismissed'=>!empty($body['dismissed']),
        'paused'=>$active&&!$first,'preview'=>$valid?$body['pending']['nonce']:null,
        'reason'=>$active?'You requested worked examples and approved this order.':null];
    if($item&&$state['filing']&&($first||$valid||($item['progress']['example_round']??-1)===$item['progress']['checks']))
        $view['steps']=vp3_education_example_v1($item);
    return $view;
}
