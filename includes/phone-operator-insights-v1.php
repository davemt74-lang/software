<?php
declare(strict_types=1);

/** Private projections, loaded only when the owner opens Operator insights. */
function vp3_operator_insights_patterns_v1(array $rows):array
{
    $patterns=[];
    foreach(vp3_operator_trial_groups_v1($rows) as $key=>$items){
        if(!vp3_operator_trial_repeated_v1($items))continue;
        $counts=vp3_operator_trial_tally_v1($items);
        $patterns[$key]=['goal'=>reset($items)['text'],'unmet'=>$counts['partial']+$counts['missed']]+$counts;
    }
    uasort($patterns,static fn($a,$b)=>$b['unmet']<=>$a['unmet']);
    return $patterns;
}

/** One line window, one batched CRM lookup. A shared number or a reassigned contact never inherits history. */
function vp3_operator_insights_overview_v1(PDO $pdo,array $scope,array $line):array
{
    $rows=vp3_call_learning_window_v1($pdo,$scope,$line,null);
    $matches=vp3_phone_caller_contacts_lookup_v1($pdo,$scope['owner_user_id'],array_column($rows,'peer_e164'),true);
    $groups=[];$people=[];$totals=['achieved'=>0,'partial'=>0,'missed'=>0,'unknown'=>0];$calls=0;
    foreach($rows as $row){
        $peer=$row['peer_e164'];$contact=$matches[$peer]??null;
        if(!$contact||!preg_match('/^CA[0-9a-f]{32}$/iD',(string)$row['provider_call_sid'])
            ||($row['transport_kind']==='operator_scheduled'&&(int)$row['receipt_contact']!==$contact['id']))continue;
        $binding=vp3_call_review_binding_v1($scope,$line,$peer,$contact['id']);
        if(!hash_equals($binding,$row['binding_key'])||!hash_equals($row['source_key'],vp3_call_learning_source_v1($row)))continue;
        $lesson=json_decode($row['lesson'],true,16,JSON_THROW_ON_ERROR);
        $groups[$binding][$row['id']]=['lesson'=>$lesson,'source_key'=>$row['source_key']];
        $people[$binding]??=['name'=>$contact['name'],'peer'=>$peer,'binding'=>$binding,'call_id'=>$row['public_id'],
            'created_epoch'=>(int)$row['created_epoch'],'calls'=>0,'assessed'=>0,'achieved'=>0];
        ++$people[$binding]['calls'];++$calls;
        foreach($lesson['goals'] as $g){
            ++$totals[$g['status']];
            if($g['status']!=='unknown')++$people[$binding]['assessed'];
            if($g['status']==='achieved')++$people[$binding]['achieved'];
        }
    }
    $recurring=0;
    foreach($groups as $binding=>$items){
        $patterns=vp3_operator_insights_patterns_v1($items);
        $people[$binding]['recurring']=count($patterns);
        $recurring+=count($patterns);
    }
    return ['calls'=>$calls,'totals'=>$totals,'recurring'=>$recurring,'contacts'=>array_values($people)];
}

function vp3_operator_insights_detail_v1(PDO $pdo,array $scope,array $line,string $binding,int $contact,string $peer,array $call,array $input):array
{
    $owner=$scope['owner_user_id'];
    $match=vp3_phone_caller_contacts_lookup_v1($pdo,$owner,[$peer],true)[$peer]??null;
    if(!$match||$match['id']!==$contact)vp3_call_review_unavailable_v1();
    $read=static fn(?array $refs=null)=>vp3_call_learning_rows_v1($pdo,$scope,$binding,$contact,$peer,$line,$refs);
    $rows=$read();
    if(!isset($rows[$call['id']]))vp3_call_review_unavailable_v1();
    $summary=vp3_call_learning_summary_v1($rows,vp3_call_learning_strategies_v1($pdo,$owner,$binding));
    $trial=vp3_call_improvement_v1($pdo,$owner,$binding,$rows,$read,null,['mode'=>'load']);
    $patterns=vp3_operator_insights_patterns_v1($rows);
    $practice=vp3_operator_practice_v1($pdo,$owner,$line,$binding,$rows,$patterns,$trial,$summary['strategies'],$input);
    if($input['mode']==='practice')return ['practice'=>$practice];
    $strategies=[];$labels=[];
    foreach($summary['strategies'] as $s){
        $labels[$s['version']]=$s['title'];
        $suggested=$s['version']===$summary['suggested_version'];
        $strategies[]=['title'=>$s['title'],'uses'=>$s['uses'],'wins'=>$s['wins'],'rated'=>$s['rated'],
            'suggested'=>$suggested,'approach'=>$suggested?$s['approach']:''];
    }
    usort($strategies,static fn($a,$b)=>[$b['suggested'],$b['rated'],$b['uses']]<=>[$a['suggested'],$a['rated'],$a['uses']]);
    $history=[];
    foreach($rows as $item){
        $used=$item['lesson']['used'];
        $history[]=['call_id'=>$item['public_id'],'created_epoch'=>$item['created_epoch'],
            'agent'=>$item['transport_kind']==='operator_scheduled','goals'=>$item['lesson']['goals'],
            'strategy'=>$used===''?'':($labels[$used]??'Earlier strategy version')];
    }
    $guidance=vp3_call_guidance_report_v1($pdo,$owner,$binding,[],$rows,null);
    return ['name'=>$match['name'],'peer'=>$peer,'calls'=>$summary['calls'],'totals'=>$summary['totals'],
        'coaching'=>$summary['coaching'],'guided'=>$guidance['stats'],'patterns'=>array_values($patterns),
        'trial'=>array_intersect_key($trial,array_flip(['state','goal','instruction','round','before','after','delta','revision_idea'])),
        'strategies'=>$strategies,'history'=>$history,'practice'=>$practice];
}

/** A rehearsal is a separate training lesson. The outcome determines which skill needs practice. */
function vp3_operator_practice_steps_v1(string $status):array
{
    $partial=$status==='partial';$closed=$status==='achieved';
    $first=match($status){
        'partial'=>['Some details are still open. How would you pick up the conversation?',
            'Confirm what you know and ask for the missing detail.','Build on the part that was answered.'],
        'missed'=>['The objective went unanswered. How would you open the next call?',
            'Check that it’s a good time, then ask about this first.','One clear question gives the other person room to answer.'],
        default=>['You achieved this objective. How would you check it next time?',
            'Confirm that the previous answer still applies.','A past result is useful context. It can change.'],
    };
    // The first choice in each internal list is correct. Rotate before presenting the exercise.
    return [
        [$first[0],[$first[1],'Assume the previous call settled everything.','Ask about three other topics before returning to this one.'],$first[2]],
        [$closed?'“That has changed since our last call.” What would you ask?':'“I’ll have to check and get back to you.” How would you follow up?',
            [$closed?'“What has changed, and what should I confirm now?”':'“Who can confirm it, and when should I check back?”',
             '“So I can mark it as confirmed?”','“Can we move on without a follow-up?”'],
            $closed?'Check the new facts before relying on an earlier answer.':'A name and a time make a follow-up possible.'],
        [$partial?'One part was confirmed. You still need another detail. How would you rate the objective?':
            ($closed?'The other person confirms every detail. How would you rate the objective?':
            'The call ended without an answer or a next step. How would you rate the objective?'),
            match($status){
                'partial'=>['Partly achieved','Missed','Achieved'],
                'missed'=>['Missed','Achieved','Partly achieved'],
                default=>['Achieved','Partly achieved','Missed'],
            },$partial?'Keep the missing detail open.':($closed?'All parts were confirmed.':'A completed call can still leave an objective missed.')],
    ];
}

function vp3_operator_practice_conflict_v1():never
{
    vp3_phone_workspace_error_v1('phone_review_conflict',409,'The exercise or call feedback changed. Refresh Operator insights to continue.');
}

/** Owner lock and original call scope are held by the review endpoint. Store only a digest and progress. */
function vp3_operator_practice_v1(PDO $pdo,int $owner,array $line,string $binding,array $rows,array $patterns,array $trial,array $strategies,array $input):?array
{
    $writing=$input['mode']==='practice';
    $groups=vp3_operator_trial_groups_v1($rows);
    $key=vp3_operator_trial_key_v1($trial['goal']??'');
    if(!isset($groups[$key])){
        $open=array_filter($groups,static fn($items)=>reset($items)['status']!=='achieved');
        $key=array_key_first($patterns)??array_key_first($open)??array_key_first($groups);
    }
    if($key===null){
        if($writing)vp3_operator_practice_conflict_v1();
        return null;
    }
    if(!table_exists('specialist_training_runs_v1')){
        if($writing)vp3_call_review_unavailable_v1();
        return ['unavailable'=>true];
    }
    require_once __DIR__.'/specialist-training-v1.php';
    $items=$groups[$key];$latest=reset($items);
    $goal=$latest['text'];$status=$latest['status'];
    $steps=vp3_operator_practice_steps_v1($status);
    // Rehearse the approved wording, or a current method the owner confirmed on this successful call.
    $method='';
    if(in_array($trial['state'],['trying','kept'],true)&&vp3_operator_trial_key_v1($trial['goal'])===$key){
        $method=$trial['version'];
        $steps[0][0]='Which approach did you approve for this objective?';
        $steps[0][1][0]=$trial['instruction'];
        $steps[0][2]='Use the wording you approved. Practice does not extend its calling permission.';
    }elseif($status==='achieved'){
        $used=$rows[array_key_first($items)]['lesson']['used'];
        foreach($strategies as $strategy){
            if($strategy['version']!==$used)continue;
            $method=$used;
            $steps[0][0]='You reported using “'.$strategy['title'].'” on the last assessed call. Which approach was that?';
            $steps[0][1][0]=$strategy['approach'];
            $steps[0][2]='Check the approach you saved with that strategy.';
        }
    }
    if($method!==''){
        // Do not grade a custom instruction on its merits or produce duplicate choices.
        foreach([1,2] as $index)if($steps[0][1][$index]===$steps[0][1][0])$steps[0][1][$index]='Use a different approach.';
    }
    $lesson='operator.practice.v1';
    $id=substr(hash('sha256',$lesson.'|'.$binding),0,32);
    $sources=[];
    foreach($items as $callId=>$item)$sources[]=[$item['source'],$rows[$callId]['revision'],$item['status']];
    $token=hash('sha256',json_encode([$lesson,$binding,$key,$sources,$method],JSON_THROW_ON_ERROR));
    $identity=[$id,$owner,$lesson,$line['id'],vp3_training_line_key_v1($line)];
    $where="run_id=? AND owner_user_id=? AND lesson=? AND number_id=? AND line_key=? AND mode='learn'";
    $q=$pdo->prepare("SELECT revision,stage,started_epoch,updated_epoch,evidence FROM specialist_training_runs_v1 WHERE $where");
    $q->execute($identity);$saved=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    $evidence=$saved?json_decode($saved['evidence'],true,8,JSON_THROW_ON_ERROR):[];
    $current=($evidence['token']??null)===$token;
    $revision=(int)($saved['revision']??0);$stage=$current?(int)$saved['stage']:0;
    $attempts=$current?(int)$evidence['attempts']:0;
    $updated=$current?(int)$saved['updated_epoch']:0;
    $feedback='';$correct=null;
    $position=static fn(int $step)=>(hexdec(substr($token,0,2))+$step)%3;
    if($writing){
        if(($input['token']??null)!==$token||($input['revision']??null)!==$revision||($input['stage']??null)!==$stage)
            vp3_operator_practice_conflict_v1();
        $answer=$input['answer']??null;
        $updated=time();$start=$current?(int)$saved['started_epoch']:$updated;
        if($stage===3&&$answer==='again'){
            $stage=$attempts=0;$start=$updated;
        }else{
            if($stage>=3||!in_array($answer,[0,1,2],true))vp3_operator_practice_conflict_v1();
            ++$attempts;
            $correct=$answer===$position($stage);
            $feedback=$steps[$stage][2];
            if($correct)++$stage;
        }
        $data=json_encode(compact('token','attempts'),JSON_THROW_ON_ERROR);
        $fields=[$stage,$revision+1,$start,$updated,$data];
        if($saved){
            $q=$pdo->prepare("UPDATE specialist_training_runs_v1 SET stage=?,revision=?,started_epoch=?,updated_epoch=?,evidence=? WHERE $where AND revision=?");
            $q->execute([...$fields,...$identity,$revision]);
            if($q->rowCount()!==1)vp3_operator_practice_conflict_v1();
        }else{
            $pdo->prepare("INSERT INTO specialist_training_runs_v1
                (stage,revision,started_epoch,updated_epoch,evidence,run_id,owner_user_id,lesson,number_id,line_key,mode,browser,browser_floor,legacy_floor)
                VALUES (?,?,?,?,?,?,?,?,?,?,'learn','Phone',0,0)")->execute([...$fields,...$identity]);
        }
        ++$revision;
    }
    $question='';$choices=[];
    if($stage<3){
        [$question,$choices]=$steps[$stage];
        $index=$position($stage);
        [$choices[0],$choices[$index]]=[$choices[$index],$choices[0]];
    }
    return compact('goal','status','stage','attempts','revision','token','question','choices','correct','feedback','updated');
}
