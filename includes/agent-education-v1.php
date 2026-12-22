<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/agent-learning-knowledge-v1.php';
require_once __DIR__.'/agent-customization-v1.php';

/** Save the shareable demonstration, not the evidence, raw Chat or private assessment. */
function vp3_education_archive_v1(PDO $pdo,array $user,int $aid,int $cid,array $trial,array $response): void
{
    if(!isset($trial['activity'])||$response['answer']==='pass'||!table_exists('agent_education_lessons_v1'))return;
    $activity=vp3_discovery_trial_v1($trial['activity']);
    if(!$activity)return;
    $saved=['activity'=>$activity,'share'=>$trial['lesson']['share'],'teach'=>$trial['lesson']['teach'],
        'from'=>array_values(array_unique(array_column($trial['basis']??[],'from'))),
        'marker'=>personal_knowledge_note_marker($response['archive']['key'])];
    $initial=vp3_education_attempt_v1($response);
    $q=$pdo->prepare('INSERT INTO agent_education_lessons_v1
        (knowledge_id,owner_user_id,agent_id,conversation_id,revision,lesson_json,progress_json,updated_epoch)
        VALUES(?,?,?,?,1,?,?,?)');
    $q->execute([$response['archive']['id'],(int)$user['id'],$aid,$cid,
        json_encode($saved,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
        json_encode(['initial'=>$initial,'attempts'=>[],'checks'=>0,'correct'=>0],JSON_THROW_ON_ERROR),$response['at']]);
}

function vp3_education_attempt_v1(array $response): array
{
    return array_intersect_key($response,array_flip(['at','choice','priorities','inputs','result']));
}

function vp3_education_unlink_v1(PDO $pdo,int $uid,int $id): void
{
    if(table_exists('agent_education_lessons_v1'))$pdo->prepare('DELETE FROM agent_education_lessons_v1 WHERE owner_user_id=? AND knowledge_id=?')->execute([$uid,$id]);
}

function vp3_education_note_links_v1(PDO $pdo,int $uid,array $items): array
{
    if(!$items||!table_exists('agent_education_lessons_v1'))return [];
    $out=[];
    foreach(array_chunk(array_column($items,'id'),100) as $ids){
        $slots=implode(',',array_fill(0,count($ids),'?'));
        $q=$pdo->prepare("SELECT l.knowledge_id,l.agent_id,l.conversation_id FROM agent_education_lessons_v1 l
            JOIN knowledge_items k ON k.id=l.knowledge_id AND k.created_by_user_id=l.owner_user_id
            WHERE l.owner_user_id=? AND k.visibility='private' AND k.knowledge_scope='personal' AND k.is_published=0 AND k.file_type='personal_note'
            AND l.knowledge_id IN ($slots)");
        $q->execute([$uid,...$ids]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $id=(int)$row['knowledge_id'];
            $out[$id]=url('/chat.php?agent='.((int)$row['agent_id']?:'system').'&conversation_id='.(int)$row['conversation_id'].'&education='.$id);
        }
    }
    return $out;
}

/** One lesson has its own revision so a second tab cannot overwrite a later attempt. */
function vp3_education_lessons_v1(PDO $pdo,array $user,int $aid,int $cid,int $id=0,int $offset=0,bool $lock=false,
    bool $unfinished=false,?array &$coverage=null,bool $stableOrder=false): array
{
    $coverage=['scanned'=>0,'invalid'=>0,'more'=>false];
    if(!personal_knowledge_available($user)||!table_exists('agent_education_lessons_v1'))return [];
    $params=[(int)$user['id'],$aid,$cid];
    if($id)$params[]=$id;
    $q=$pdo->prepare("SELECT l.*,k.folder_id,k.file_name FROM agent_education_lessons_v1 l
        JOIN knowledge_items k ON k.id=l.knowledge_id AND k.created_by_user_id=l.owner_user_id
        WHERE l.owner_user_id=? AND l.agent_id=? AND l.conversation_id=?
        AND k.visibility='private' AND k.knowledge_scope='personal' AND k.is_published=0 AND k.file_type='personal_note'"
        // Find unfinished work before limiting the page. Completed lessons keep their normal history order.
        .($unfinished?" AND JSON_EXTRACT(CASE WHEN JSON_VALID(l.progress_json) THEN l.progress_json ELSE '{}' END,'$.reflection') IS NULL":'')
        .($id?' AND l.knowledge_id=?':'').($stableOrder?' ORDER BY l.knowledge_id':' ORDER BY l.updated_epoch DESC,l.knowledge_id DESC')
        .' LIMIT 13 OFFSET '.max(0,$offset)
        .($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute($params);$records=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        ++$coverage['scanned'];
        $coverage['more']=$coverage['scanned']>12;
        $lesson=json_decode((string)$r['lesson_json'],true,16);
        $progress=json_decode((string)$r['progress_json'],true,16);
        if(!is_array($lesson)||($lesson['marker']??null)!==$r['file_name']||!vp3_discovery_trial_v1($lesson['activity']??null)
            ||!is_array($lesson['from']??null)||array_filter($lesson['from'],static fn($v)=>!is_string($v))
            ||!is_array($progress['attempts']??null)||!is_int($progress['checks']??null)||!is_int($progress['correct']??null)
            ||(isset($progress['examples_seen'])&&!is_array($progress['examples_seen']))
            ||$progress['correct']<0||$progress['correct']>$progress['checks']){
            ++$coverage['invalid'];
            continue;
        }
        if(!$id&&$coverage['scanned']>12)break;
        unset($lesson['marker']);
        $item=['id'=>(int)$r['knowledge_id'],'version'=>(int)$r['revision'],'updated'=>(int)$r['updated_epoch'],
            'title'=>$lesson['activity']['title'],'topic'=>$lesson['activity']['topic'],'kind'=>$lesson['activity']['kind'],
            'stage'=>vp3_education_stage_v1($progress),'fresh_example'=>!empty($progress['fresh_example']),'checks'=>$progress['checks'],'correct'=>$progress['correct'],
            'examples'=>(int)($progress['example_requests']??0),'practice'=>count($progress['attempts']),'from'=>$lesson['from'],'last_correct'=>$progress['last_check']['correct']??null,
            'url'=>url('/knowledge.php?folder='.((int)$r['folder_id']?:'unfiled'))];
        if($id)$item+=['lesson'=>$lesson,'progress'=>$progress];
        $records[]=$item;
    }
    return $records;
}

function vp3_education_stage_v1(array $progress): string
{
    if(isset($progress['reflection']))return 'completed';
    if($progress['correct'])return 'apply';
    return $progress['attempts']?'check':'practice';
}

/** Use verifiable examples only. A choice or a view does not earn a correct answer. */
function vp3_education_problem_v1(array $a,int $round,array $progress=[]): array
{
    $guided=($progress['last_check']['correct']??null)===false;
    $challenge=!$guided&&($progress['correct']??0)>=2;
    $step=$guided?['level'=>'guided','support'=>match($a['kind']){
        'snippet'=>'Use the worked answer above. Substitute one input at a time and calculate the innermost operation first.',
        'lab'=>'Use the rating on just the named axis. Each point on a ten-point scale represents ten percent.',
        default=>'Find the key change in the outcome and compare it with each choice before deciding.'
    }]:['level'=>'practice'];
    $index=$round%count($a['choices']);$option=$a['choices'][$index];
    if($a['kind']==='snippet'){
        $values=array_column($a['inputs'],'initial');$i=$round%count($values);$spec=$a['inputs'][$i];
        $values[$i]=$spec['min']+($round+1)%($spec['max']-$spec['min']+1);
        if($values[$i]===$spec['initial'])$values[$i]=$spec['initial']===$spec['min']?$spec['max']:$spec['min'];
        if(vp3_learning_run_v1($a['program'],$values)===null)$values[$i]=$spec['initial'];
        if($challenge&&count($values)>1){
            $j=($i+1)%count($values);$next=$a['inputs'][$j];
            $pair=$values;$pair[$j]=$values[$j]===$next['max']?$next['min']:$next['max'];
            if($values[$i]!==$spec['initial']&&$pair[$j]!==$values[$j]&&vp3_learning_run_v1($a['program'],$pair)!==null){
                $values=$pair;$step=['level'=>'challenge','support'=>'Two inputs have changed. Predict their combined effect.'];
            }
        }
        $parts=[];
        foreach($a['inputs'] as $j=>$x)$parts[]='x'.$j.' ('.$x['label'].') = '.$values[$j];
        $formula=vp3_learning_formula_v1($a['program']);
        return $step+['prompt'=>'Predict '.$a['output'].' for '.implode(', ',$parts).'. Round to four decimal places if needed.',
            'hint'=>$formula,'expected'=>round(vp3_learning_run_v1($a['program'],$values),4)];
    }
    if($a['kind']==='lab'){
        $axis=$round%count($a['axes']);
        if($challenge&&count($a['axes'])>1){
            $other=($axis+1)%count($a['axes']);
            return ['level'=>'challenge','support'=>'Combine two ratings with equal weight.',
                'prompt'=>'Give half the weight to '.$a['axes'][$axis].' and half to '.$a['axes'][$other].'. What percentage fit would '.$option['label'].' have?',
                'hint'=>'Average the two ratings before converting to a percentage.',
                'expected'=>5*($option['ratings'][$axis]+$option['ratings'][$other])];
        }
        return $step+['prompt'=>'Give all the weight to '.$a['axes'][$axis].'. What percentage fit would '.$option['label'].' have?',
            'hint'=>'The rating is '.$option['ratings'][$axis].' out of 10. Convert this to a percentage.','expected'=>10*$option['ratings'][$axis]];
    }
    $choices=array_column($a['choices'],'label');
    if($challenge&&count($choices)>2){
        $other=($index+1)%count($choices);
        return ['level'=>'challenge','support'=>'Compare the effects of two decisions.',
            'prompt'=>'Which alternative to '.$choices[$index].' produces this outcome? '.$a['choices'][$other]['result'],
            'options'=>$choices,'hint'=>'Eliminate the starting choice and compare the other outcomes.','expected'=>$other];
    }
    return $step+['prompt'=>'Which option leads to this outcome? '.$option['result'],'options'=>$choices,
        'hint'=>'Compare the consequences of the choices above.','expected'=>$index];
}

function vp3_education_progress_v1(PDO $pdo,array $user,array $item,array $input): array
{
    if(!personal_capability_has_v242('personal_knowledge.manage',$user))throw new RuntimeException('Knowledge access changed.',403);
    if(($input['version']??null)!==$item['version'])throw new RuntimeException('Lesson changed.',409);
    $p=$item['progress'];$a=$item['lesson']['activity'];$now=time();$notice='';
    switch($input['action']){
        case 'education_example':
            // Count at most one explicit request per question. Viewing or reopening never signals a preference.
            if(($p['example_round']??-1)===$p['checks'])return $item;
            $p['example_round']=$p['checks'];
            $p['example_requests']=min(2,1+(int)($p['example_requests']??0));
            $notice='Example shown. Your practice and score are unchanged.';
            break;
        case 'education_practice':
            $trial=['activity'=>$a,'id'=>'practice','expires'=>$now+1];
            // Reuse the original choice and input validation. Never accept a browser-computed result.
            $answer=vp3_discovery_change_v1(['trial'=>$trial],['action'=>'answer','answer'=>'more','id'=>'practice']+$input,$now);
            $attempt=vp3_education_attempt_v1($answer['responses'][0]);
            vp3_discovery_require_v1(isset($attempt['choice']));
            $p['attempts']=array_slice([$attempt,...$p['attempts']],0,10);
            $notice='Practice saved. Compare it with your first attempt.';
            break;
        case 'education_check':
            vp3_discovery_require_v1((bool)$p['attempts']);
            $problem=vp3_education_problem_v1($a,$p['checks'],$p);
            $value=$input['prediction']??null;
            vp3_discovery_require_v1((is_int($value)||is_float($value))&&is_finite($value));
            if(isset($problem['options']))vp3_discovery_require_v1(is_int($value)&&isset($problem['options'][$value]));
            $right=abs($value-$problem['expected'])<0.00005;
            $assisted=!empty($item['example_first'])||($p['example_round']??-1)===$p['checks']
                ||($p['last_check']['correct']??null)===false;
            // Count a new, independently solved problem only after a previous correct prediction.
            // A replay, example request, reflection or a second view cannot supply that evidence.
            $example=hash('sha256',$problem['prompt']);
            $seen=$p['examples_seen']??[];
            if($right&&!$assisted&&!empty($p['first_solved'])&&!isset($seen[$example])&&count($seen)<128)
                $p['fresh_example']=true;
            if(empty($p['fresh_example'])&&count($seen)<128)$p['examples_seen'][$example]=true;
            if(!empty($p['fresh_example']))unset($p['examples_seen']);
            if($right)$p['first_solved']=true;
            if(!$assisted){
                $p['unassisted_checks']=1+($p['unassisted_checks']??0);
                $p['unassisted_correct']=(int)$right+($p['unassisted_correct']??0);
            }
            $p['checks']++;
            if($right)$p['correct']++;
            $p['last_check']=['at'=>$now,'correct'=>$right,'prompt'=>$problem['prompt'],
                'answer'=>isset($problem['options'])?$problem['options'][$problem['expected']]:$problem['expected'],'hint'=>$problem['hint']];
            $notice=$right?'Correct. Try applying this to your own project.':'Review the worked answer and try another example.';
            break;
        case 'education_apply':
            $reflection=vp3_discovery_text_v1($input['reflection']??null,300);
            vp3_discovery_require_v1($reflection!==null&&$p['correct']>0);
            $p['reflection']=$reflection;$p['completed']=$now;$notice='Application saved. You completed this exercise.';
            break;
        default:throw new InvalidArgumentException('Choose an Education action.',422);
    }
    $q=$pdo->prepare('UPDATE agent_education_lessons_v1 SET revision=revision+1,updated_epoch=?,progress_json=?
        WHERE owner_user_id=? AND knowledge_id=? AND revision=?');
    $q->execute([$now,json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),(int)$user['id'],$item['id'],$item['version']]);
    if($q->rowCount()!==1)throw new RuntimeException('Lesson changed.',409);
    $item['fresh_example']=!empty($p['fresh_example']);
    $item['progress']=$p;$item['version']++;$item['stage']=vp3_education_stage_v1($p);$item['notice']=$notice;
    $item['practice']=count($p['attempts']);$item['checks']=$p['checks'];$item['correct']=$p['correct'];
    return $item;
}

function vp3_education_controls_v1(PDO $pdo,array $user,array $binding,array $row,array $input,string $scope,bool $write): array
{
    $aid=vp3_initiative_binding_agent_v1($binding);$cid=(int)$binding['conversation_id'];
    $state=['owner'=>(int)$user['id'],'cid'=>$cid,'agent'=>$aid,'scope'=>$scope,'revision'=>$row['revision']];
    $access=vp3_specialist_runtime_access_v1($pdo,$user,'education');
    if(!$access['allowed'])return $state+['available'=>false,'reason'=>$access['reason']];
    if(!table_exists('agent_education_lessons_v1'))throw new RuntimeException('Run Database Upgrade.',503);
    $creating=in_array($input['action'],['education_create','education_workshop'],true);
    if(($write||$creating)&&(($input['scope']??null)!==$scope||($input['revision']??null)!==$row['revision']))throw new RuntimeException('This Chat changed.',409);
    $state+=['available'=>true,'name'=>$access['display_name']?:'Education','mode'=>$access['activity_mode'],
        'filing'=>vp3_learning_can_file_v1($pdo,$user)];
    if($input['action']==='education_status'){
        require_once __DIR__.'/agent-education-workshops-v1.php';
        require_once __DIR__.'/agent-initiative-learning-v1.php';
        return $state+['history'=>vp3_learning_diagnostics_v1($pdo,$user,$aid,$cid),'status'=>vp3_education_readiness_v1($pdo,$user,$binding,$row['body'])];
    }
    if($input['action']==='education_sources'){
        require_once __DIR__.'/agent-education-sources-v1.php';
        $allowed=vp3_education_catalog_v1($pdo,$user);
        return $state+['tracks'=>array_values($allowed)]+vp3_education_sources_v1($pdo,$user,$binding,$allowed);
    }
    if($creating){
        require_once __DIR__.'/agent-education-build-v1.php';
        return vp3_education_create_v1($pdo,$user,$binding,$row,$input)+$state;
    }
    if(in_array($input['action'],['education_home','education_undo_order','education_reset_order',
        'education_keep_order','education_restore_order','education_modify_order','education_file_order'],true)){
        require_once __DIR__.'/agent-discovery-home-v1.php';
        $state['home']=vp3_discovery_home_v1($pdo,$user,$aid,'education');
        $state['order']=vp3_education_order_v1($pdo,$user,$state,$access,null,$input);
        $offset=$input['offset']??0;
        vp3_discovery_require_v1(is_int($offset)&&$offset>=0&&$offset<=1000000);
        $items=vp3_education_lessons_v1($pdo,$user,$aid,$cid,0,$offset,false,false,$page);
        $pending=vp3_education_lessons_v1($pdo,$user,$aid,$cid,0,0,false,true,$practice);
        $active=$row['body']['trial']??null;
        if($active&&!vp3_learning_current_v1($pdo,$user,$aid,$active))$active=null;
        $canSuggest=vp3_specialist_runtime_access_v1($pdo,$user,'education',true)['allowed']
            &&vp3_specialist_runtime_access_v1($pdo,$user,'curiosity',true)['allowed'];
        require_once __DIR__.'/agent-education-workshops-v1.php';
        $menu=!$active&&empty($row['body']['paused'])?vp3_education_workshop_menu_v1($pdo,$user):[];
        return $state+['workshops'=>$menu,'next'=>vp3_education_next_v1($pending),'coverage'=>['history'=>$page,'practice'=>$practice],'active'=>$active['activity']['title']??null,'can_suggest'=>$canSuggest,'items'=>array_slice($items,0,12),'more'=>$page['more'],'offset'=>$offset,
            'goal'=>$row['body']['goal']??'','paused'=>!empty($row['body']['paused']),'next_at'=>$row['body']['next_at']??0];
    }
    $id=$input['knowledge']??0;
    vp3_discovery_require_v1(is_int($id)&&$id>0);
    $item=vp3_education_lessons_v1($pdo,$user,$aid,$cid,$id,0,$write)[0]??null;
    if(!$item)throw new RuntimeException('Private lesson unavailable.',403);
    $setting=in_array($input['action'],['education_preview_order','education_accept_order','education_try_order','education_dismiss_order'],true);
    if($input['action']==='education_example'&&!$state['filing'])throw new RuntimeException('Private exercise access required.',403);
    if($write&&!$setting){
        if($input['action']==='education_check'){
            // Inspect the order before grading. Count the result only after a successful save.
            $display=vp3_education_order_v1($pdo,$user,$state,$access,$item,['action'=>'education_open']);
            $item['example_first']=!empty($display['first'])||!empty($display['preview']);
        }
        $item=vp3_education_progress_v1($pdo,$user,$item,$input);
        unset($item['example_first']);
    }
    $state['order']=vp3_education_order_v1($pdo,$user,$state,$access,$item,$input);
    $problem=vp3_education_problem_v1($item['lesson']['activity'],$item['progress']['checks'],$item['progress']);
    unset($problem['expected']);
    return $state+['item'=>$item,'problem'=>$problem];
}
