<?php
declare(strict_types=1);
require_once __DIR__.'/phone-call-improvement-v1.php';
require_once __DIR__.'/phone-call-coach-v1.php';
require_once __DIR__.'/phone-call-guidance-v1.php';

/** These tables contain only explicitly saved, private feedback. Never copy recordings, reports or private notes. */
function vp3_call_learning_install_v1(PDO $pdo):void
{
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    vp3_call_guidance_install_v1($pdo,$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_improvements_v1 (
        binding_key CHAR(64) PRIMARY KEY,owner_user_id BIGINT NOT NULL,revision INTEGER NOT NULL,settings_json TEXT NOT NULL)".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_learning_v1 (
        binding_key CHAR(64) NOT NULL,call_id BIGINT NOT NULL,owner_user_id BIGINT NOT NULL,source_key CHAR(64) NOT NULL,
        lesson TEXT NOT NULL,revision INTEGER NOT NULL,PRIMARY KEY(binding_key,call_id))".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_strategies_v1 (
        binding_key CHAR(64) NOT NULL,strategy_id CHAR(32) NOT NULL,owner_user_id BIGINT NOT NULL,
        title VARCHAR(80) NOT NULL,approach TEXT NOT NULL,revision INTEGER NOT NULL,PRIMARY KEY(binding_key,strategy_id))".$suffix);
}

/** Suggest only objectives that still match the plan at the time of the call. Nothing implied about success. */
function vp3_call_learning_goals_v1(PDO $pdo,array $call,int $contact,array $line,?array $receipt):array
{
    if(!$receipt){
        $source=vp3_operator_objectives_resolve_v1($pdo,$call);
        if($source['state']!=='bound'||(int)$source['ref']['contact_id']!==$contact)return [];
        return array_column(vp3_operator_objectives_questions_v1($source['agenda']['questions']),'question');
    }
    require_once __DIR__.'/user-calendar-v1300.php';
    require_once __DIR__.'/section12-data.php';
    $q=$pdo->prepare('SELECT event_revision FROM phone_operator_scheduled_assignments_v1 WHERE owner_user_id=? AND event_id=?
        AND revision=? AND contact_id=? AND number_id=? AND conversation_id=? AND chat_agent_id=? AND agent_id=? AND destination_hash=? AND line_binding=?');
    $q->execute([$call['owner_user_id'],$receipt['event_id'],$receipt['assignment_revision'],$contact,$call['phone_number_id'],
        $call['conversation_id'],$call['chat_agent_id'],$call['agent_id'],hash('sha256',$call['peer_e164']),
        hash('sha256',$line['provider_sid'].'|'.$line['phone_e164'])]);
    $revision=$q->fetchColumn();
    if(!$revision)return [];
    $event=user_calendar_event_v1300($pdo,(int)$call['owner_user_id'],(int)$receipt['event_id']);
    if(!$event||$event['status']!=='active'||!hash_equals($revision,section12_revision($event)))return [];
    // Only the structured success field, never unrelated calendar notes, limits or a private agent request.
    if(preg_match('/\A(?:Discussion limits — [^\r\n]*\R)?Success means — ([^\r\n]{1,240})(?:\R|$)/u',(string)$event['description'],$match))return [trim($match[1])];
    return [];
}

function vp3_call_learning_strategies_v1(PDO $pdo,int $owner,string $binding):array
{
    $q=$pdo->prepare('SELECT strategy_id,title,approach,revision FROM phone_call_strategies_v1 WHERE binding_key=? AND owner_user_id=? ORDER BY title,strategy_id');
    $q->execute([$binding,$owner]);$rows=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $row['revision']=(int)$row['revision'];
        // Results belong to the version the owner said they used. An edited approach starts fresh.
        $rows[$row['strategy_id']]=['version'=>$row['strategy_id'].':'.$row['revision'],'uses'=>0,'rated'=>0,'wins'=>0]+$row;
    }
    return $rows;
}

function vp3_call_learning_strategy_write_v1(PDO $pdo,int $owner,string $binding,array $strategies,array $input):void
{
    $id=$input['strategy_id']??null;$remove=$input['mode']==='remove_strategy';
    if(!is_string($id)||($id===''?$remove:!isset($strategies[$id])))vp3_call_review_unavailable_v1();
    $revision=vp3_call_review_version_v1($input,$strategies[$id]??['revision'=>0]);
    if($remove){
        $pdo->prepare('DELETE FROM phone_call_strategies_v1 WHERE binding_key=? AND owner_user_id=? AND strategy_id=?')
            ->execute([$binding,$owner,$id]);
        return;
    }
    if($id===''&&count($strategies)>=10)vp3_phone_workspace_error_v1('phone_review_invalid',422,'Remove a strategy before adding another. You can keep ten for this contact.');
    $title=vp3_phone_contact_text_v1($input['title']??null,'a strategy name',80,true);
    $approach=vp3_phone_contact_text_v1($input['approach']??null,'an approach',500,true,true);
    foreach($strategies as $row){
        if($row['strategy_id']===$id){
            if($row['title']===$title&&$row['approach']===$approach)return;
        }elseif(mb_strtolower($row['title'])===mb_strtolower($title)){
            vp3_phone_workspace_error_v1('phone_review_invalid',422,'Choose another name or edit the saved strategy.');
        }
    }
    $sql=$id===''?'INSERT INTO phone_call_strategies_v1(title,approach,revision,binding_key,owner_user_id,strategy_id) VALUES(?,?,?,?,?,?)':
        'UPDATE phone_call_strategies_v1 SET title=?,approach=?,revision=? WHERE binding_key=? AND owner_user_id=? AND strategy_id=?';
    $pdo->prepare($sql)->execute([$title,$approach,$revision,$binding,$owner,$id===''?bin2hex(random_bytes(16)):$id]);
}

function vp3_call_learning_validate_v1(array $input,array $strategies,array $saved):array
{
    $goals=$input['goals']??null;$used=$input['used']??'';
    if(!is_array($goals)||!array_is_list($goals)||count($goals)>12)
        vp3_phone_workspace_error_v1('phone_review_invalid',422,'Choose up to twelve objectives.');
    if(!is_string($used)||($used!==''&&$used!==$saved['used']&&!in_array($used,array_column($strategies,'version'),true)))
        vp3_phone_workspace_error_v1('phone_review_conflict',409,'This strategy changed. Reopen the review.');
    $items=[];
    foreach($goals as $goal){
        $text=vp3_phone_contact_text_v1($goal['text']??null,'an objective',700,true);
        $status=$goal['status']??'';
        $key=vp3_operator_objectives_key_v1($text);
        if($key===''||isset($items[$key])||!in_array($status,['achieved','partial','missed','unknown'],true))
            vp3_phone_workspace_error_v1('phone_review_invalid',422,'Choose a result for each distinct objective.');
        $items[$key]=['text'=>$text,'status'=>$status];
    }
    $worked=vp3_phone_contact_text_v1($input['worked']??'','what worked',500,false,true);
    $change=vp3_phone_contact_text_v1($input['change']??'','what to try next',500,false,true);
    if(!$items&&$worked===''&&$change==='')vp3_phone_workspace_error_v1('phone_review_invalid',422,'Add an objective or feedback first.');
    return ['goals'=>array_values($items),'worked'=>$worked,'change'=>$change,'used'=>$used];
}

function vp3_call_learning_source_v1(array $call):string
{
    return hash('sha256',vp3_operator_objectives_call_hash_v1($call).'|'.$call['transport_kind'].'|'.$call['created_epoch']);
}

/** One bounded read shared by the line overview and contact reviews. Never expose unverified rows. */
function vp3_call_learning_window_v1(PDO $pdo,array $scope,array $line,?array $bound,?array $references=null):array
{
    $receipt='NULL';$scheduled='';$filter='';
    $args=[$scope['owner_user_id'],$scope['conversation_id'],$scope['agent_id'],$line['id'],$line['agent_id'],$line['phone_e164']];
    if($bound){
        $filter=' AND l.binding_key=? AND c.peer_e164=?';
        $args[]=$bound['binding'];$args[]=$bound['peer'];
    }
    if(vp3_operator_schedule_assignment_ready_v1($pdo)){
        $match=" FROM phone_operator_carrier_attempts_v1 a JOIN phone_operator_occurrences_v1 o
            ON o.owner_user_id=a.owner_user_id AND o.event_id=a.event_id AND o.start_epoch=a.start_epoch
            WHERE a.owner_user_id=c.owner_user_id AND a.call_public_id=c.public_id AND a.provider_sid=c.provider_call_sid
            AND a.state='submitted' AND o.state='ended' AND o.conversation_id=c.conversation_id AND o.chat_agent_id=c.chat_agent_id";
        if($bound){
            $scheduled=" OR (c.transport_kind='operator_scheduled' AND EXISTS (SELECT 1 $match AND o.contact_id=?))";
            $args[]=$bound['contact'];
        }else{
            $scheduled=" OR c.transport_kind='operator_scheduled'";
            $receipt="CASE WHEN c.transport_kind='operator_scheduled' THEN (SELECT o.contact_id $match LIMIT 1) END";
        }
    }
    $ids='';
    // A trial follows the exact calls that supplied its results, even after the rolling briefing advances.
    if($references!==null){
        if(!$references)return [];
        if(count($references)>8)throw new LogicException('Too many improvement references.');
        $ids=' AND c.id IN ('.implode(',',array_fill(0,count($references),'?')).')';
        $args=[...$args,...array_keys($references)];
    }
    $q=$pdo->prepare("SELECT l.binding_key,l.source_key,l.lesson,l.revision,$receipt AS receipt_contact,c.id,c.public_id,c.owner_user_id,c.agent_id,c.chat_agent_id,c.conversation_id,
            c.phone_number_id,c.peer_e164,c.provider_call_sid,c.transport_kind,c.created_epoch
        FROM phone_call_learning_v1 l JOIN phone_browser_calls_v1 c ON c.id=l.call_id AND c.owner_user_id=l.owner_user_id
        WHERE l.owner_user_id=? AND l.lesson<>'' AND c.conversation_id=? AND c.chat_agent_id=?
        AND c.phone_number_id=? AND c.agent_id=? AND c.phone_e164=?$filter
        AND c.state='completed' AND c.owner_phone_revision=0 AND c.paired_profile_id IS NULL AND c.paired_device_id IS NULL
        AND (c.transport_kind='browser'$scheduled)$ids ORDER BY c.created_epoch DESC,c.id DESC LIMIT 30");
    $q->execute($args);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Recompute from current evidence. Edits cannot change call order or create additional observations. */
function vp3_call_learning_rows_v1(PDO $pdo,array $scope,string $binding,int $contact,string $peer,array $line,?array $references=null):array
{
    $rows=[];
    foreach(vp3_call_learning_window_v1($pdo,$scope,$line,compact('binding','peer','contact'),$references) as $row){
        $id=(int)$row['id'];
        if(!hash_equals($row['source_key'],vp3_call_learning_source_v1($row))
            ||($references!==null&&$row['source_key']!==($references[$id]??null)))continue;
        $rows[$id]=['public_id'=>$row['public_id'],'transport_kind'=>$row['transport_kind'],'revision'=>(int)$row['revision'],
            'source_key'=>$row['source_key'],'created_epoch'=>(int)$row['created_epoch'],
            'lesson'=>json_decode($row['lesson'],true,16,JSON_THROW_ON_ERROR)];
    }
    return $rows;
}

function vp3_call_learning_summary_v1(array $rows,array $strategies):array
{
    $totals=['achieved'=>0,'partial'=>0,'missed'=>0,'unknown'=>0];
    $calls=0;$latest=[];$open=[];$seen=[];
    foreach($rows as $row){
        $lesson=$row['lesson'];
        if(!$calls)$latest=['worked'=>$lesson['worked'],'change'=>$lesson['change'],'created_epoch'=>(int)$row['created_epoch']];
        ++$calls;$rated=count($lesson['goals'])>0;$win=true;
        foreach($lesson['goals'] as $goal){
            $status=$goal['status'];++$totals[$status];
            if($status==='unknown'){$rated=false;continue;}
            if($status!=='achieved')$win=false;
            $key=vp3_operator_objectives_key_v1($goal['text']);
            if(isset($seen[$key]))continue;
            $seen[$key]=true;
            if($status!=='achieved')$open[]=$goal+['created_epoch'=>(int)$row['created_epoch']];
        }
        $id=explode(':',$lesson['used'],2)[0];
        if(isset($strategies[$id])&&$strategies[$id]['version']===$lesson['used']){
            ++$strategies[$id]['uses'];
            if($rated){
                ++$strategies[$id]['rated'];
                if($win)++$strategies[$id]['wins'];
            }
        }
    }
    // Favor repeat successes, never recommend on a single anecdote or count an unknown result as a loss.
    $pick=null;
    foreach($strategies as $s){
        if($s['wins']<2||2*$s['wins']<=$s['rated'])continue;
        if(!$pick||$s['wins']*($pick['rated']+2)>$pick['wins']*($s['rated']+2))$pick=$s;
    }
    return ['coaching'=>vp3_call_coach_stats_v1($rows),'calls'=>$calls,'totals'=>$totals,'latest'=>$latest,'open'=>$open,'suggested_version'=>$pick['version']??'',
        'strategies'=>array_values($strategies)];
}

/** The existing private review handler holds the owner lock and validates the original Chat, line and destination. */
function vp3_call_learning_v1(PDO $pdo,array $scope,string $binding,int $contact,string $peer,array $line,?array $call,?array $receipt,string $mode,array $input):array
{
    $owner=$scope['owner_user_id'];$reading=in_array($mode,['load','brief'],true);
    $match=$contact?vp3_phone_caller_contacts_lookup_v1($pdo,$owner,[$peer],true):[];
    if(!$contact||($match[$peer]['id']??0)!==$contact){
        if(!$reading)vp3_call_review_unavailable_v1();
        return ['available'=>false];
    }
    $strategies=vp3_call_learning_strategies_v1($pdo,$owner,$binding);
    if(in_array($mode,['strategy','remove_strategy'],true)){
        vp3_call_learning_strategy_write_v1($pdo,$owner,$binding,$strategies,$input);
        $strategies=vp3_call_learning_strategies_v1($pdo,$owner,$binding);
    }
    $eligible=$call&&$call['state']==='completed'&&preg_match('/^CA[0-9a-f]{32}$/iD',(string)$call['provider_call_sid']);
    $result=['available'=>true,'eligible'=>(bool)$eligible];
    if($eligible){
        $source=vp3_call_learning_source_v1($call);
        $key=[$binding,$call['id'],$owner];
        $q=$pdo->prepare('SELECT source_key,lesson,revision FROM phone_call_learning_v1 WHERE binding_key=? AND call_id=? AND owner_user_id=?');
        $q->execute($key);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if($row&&!hash_equals($row['source_key'],$source)){
            if(!$reading)vp3_call_review_unavailable_v1();
            return ['available'=>false];
        }
        $empty=['goals'=>[],'worked'=>'','change'=>'','used'=>''];
        $revision=(int)($row['revision']??0);$text=$row['lesson']??'';
        $lesson=$text===''?$empty:json_decode($text,true,16,JSON_THROW_ON_ERROR);
        if(in_array($mode,['learn','forget'],true)){
            $revision=vp3_call_review_version_v1($input,['revision'=>$revision]);
            $saved=$lesson;
            $lesson=$mode==='forget'?$empty:vp3_call_learning_validate_v1($input,$strategies,$saved);
            if($mode==='learn'){
                $grades=vp3_call_coach_grades_v1($pdo,$input,$saved,$lesson['goals'],$call,$binding);
                if($grades)$lesson['coaching']=$grades;
            }
            // Retain only a revision fence on forget. A stale tab cannot recreate erased feedback.
            $text=$mode==='forget'?'':json_encode($lesson,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $sql=$row?'UPDATE phone_call_learning_v1 SET lesson=?,revision=?,source_key=? WHERE binding_key=? AND call_id=? AND owner_user_id=?':
                'INSERT INTO phone_call_learning_v1(lesson,revision,source_key,binding_key,call_id,owner_user_id) VALUES(?,?,?,?,?,?)';
            $pdo->prepare($sql)->execute([$text,$revision,$source,...$key]);
        }
        // Resolve the label for a returning reviewer without storing another copy of the objective.
        foreach($lesson['coaching']??[] as $i=>$grade){
            foreach($lesson['goals'] as $g)if(vp3_operator_trial_key_v1($g['text'])===$grade['goal'])
                $lesson['coaching'][$i]['label']=$g['text'];
        }
        $result['lesson']=$lesson+['revision'=>$revision,'saved'=>$text!==''];
        if(!$revision)$result['suggestions']=vp3_call_learning_goals_v1($pdo,$call,$contact,$line,$receipt);
    }elseif(in_array($mode,['learn','forget'],true)){
        vp3_phone_workspace_error_v1('phone_review_invalid',409,'Wait for a completed call before saving feedback.');
    }
    $read=static fn(?array $refs=null)=>vp3_call_learning_rows_v1($pdo,$scope,$binding,$contact,$peer,$line,$refs);
    $rows=$read();
    $result['improvement']=vp3_call_improvement_v1($pdo,$owner,$binding,$rows,$read,$eligible?$call:null,$input);
    $result['guidance']=vp3_call_guidance_view_v1($pdo,$owner,$binding,$strategies,$result['improvement'],$rows,$eligible?$call:null,$input);
    return $result+vp3_call_learning_summary_v1($rows,$strategies);
}
