<?php
declare(strict_types=1);

/** Private, owner-approved trials. These functions cannot call a provider or change a schedule or calling permission. */
function vp3_operator_trial_key_v1(string $goal):string
{
    return hash('sha256',vp3_operator_objectives_key_v1($goal));
}

function vp3_operator_trial_tally_v1(array $observations):array
{
    $counts=['achieved'=>0,'partial'=>0,'missed'=>0,'rated'=>0];
    foreach($observations as $observation){
        ++$counts[$observation['status']];++$counts['rated'];
    }
    return $counts;
}

/** Rows arrive in call order, newest first. One assessed result per matching goal per call. */
function vp3_operator_trial_groups_v1(array $rows):array
{
    $groups=[];
    foreach($rows as $id=>$row){
        foreach($row['lesson']['goals'] as $goal){
            if($goal['status']==='unknown')continue;
            $key=vp3_operator_trial_key_v1($goal['text']);
            if(count($groups[$key]??[])>=5)continue;
            $groups[$key][$id]=['text'=>$goal['text'],'status'=>$goal['status'],'source'=>$row['source_key'],
                'change'=>$row['lesson']['change']];
        }
    }
    return $groups;
}

function vp3_operator_trial_repeated_v1(array $items):bool
{
    if(count($items)<2||reset($items)['status']==='achieved')return false;
    $counts=vp3_operator_trial_tally_v1($items);
    $unmet=$counts['missed']+$counts['partial'];
    return $unmet>=2&&2*$unmet>=$counts['rated'];
}

/** Prefer the most frequent open problem. Ties retain the most recent call's agenda order. */
function vp3_operator_trial_candidate_v1(array $groups,array $hidden):?array
{
    $pick=null;$best=0;
    foreach($groups as $key=>$items){
        if(!vp3_operator_trial_repeated_v1($items))continue;
        $before=vp3_operator_trial_tally_v1($items);
        $unmet=$before['missed']+$before['partial'];
        if($unmet<=$best)continue;
        $signature=hash('sha256',json_encode([$key,$items],JSON_THROW_ON_ERROR));
        if(in_array($signature,$hidden,true))continue;
        $goal=reset($items)['text'];
        $reason=$before['partial']>$before['missed']?'partial':'missed';
        $instruction=$reason==='partial'
            ?'Ask which details are still missing. Before closing, confirm who will provide them and when.'
            :'Bring this up first. Ask one direct question, wait for the answer and confirm what was agreed.';
        // Use the owner's own recurring correction only when independently saved on two calls about this goal.
        $changes=[];
        foreach($items as $item){
            if($item['status']==='achieved'||$item['change']==='')continue;
            $normalized=mb_strtolower(trim(preg_replace('/\s+/u',' ',$item['change'])));
            if(isset($changes[$normalized])){$instruction=$changes[$normalized];$reason='repeated_feedback';break;}
            $changes[$normalized]=$item['change'];
        }
        $best=$unmet;
        $pick=['key'=>$key,'signature'=>$signature,'sources'=>array_map(static fn($i)=>$i['source'],$items),
            'proposal'=>compact('goal','reason','instruction','before')];
    }
    return $pick;
}

function vp3_operator_trial_conflict_v1():never
{
    vp3_phone_workspace_error_v1('phone_review_conflict',409,'The call evidence or trial changed. Reopen this review before trying again.');
}

/** Re-read both groups by their original signed call references. Never slide the baseline forward or count a lost receipt. */
function vp3_operator_trial_view_v1(array $trial,callable $read,?array $call):array
{
    $evidence=$read($trial['before']+$trial['uses']);
    $key=$trial['key'];
    $prior=vp3_operator_trial_groups_v1(array_intersect_key($evidence,$trial['before']))[$key]??[];
    $used=vp3_operator_trial_groups_v1(array_intersect_key($evidence,$trial['uses']))[$key]??[];
    $before=vp3_operator_trial_tally_v1($prior);$after=vp3_operator_trial_tally_v1($used);
    $id=(int)($call['id']??0);
    $version=$trial['version'];
    $valid=vp3_operator_trial_repeated_v1($prior);
    $state=!$valid?'paused':($after['rated']<3?'trying':'review');
    // A changed comparison requires a fresh keep decision. No persistent behaviour is silently promoted.
    $resultKey=hash('sha256',json_encode([$version,array_column($prior,'status','source'),array_column($used,'status','source')],JSON_THROW_ON_ERROR));
    if($state==='review'&&($trial['kept']??'')===$resultKey)$state='kept';
    $confirmed=isset($used[$id]);
    $canUse=$state==='trying'&&$id>$trial['through_id']&&(int)$call['created_epoch']>=$trial['started'];
    $delta=$state==='review'||$state==='kept'
        ?(int)round(100*($after['achieved']/$after['rated']-$before['achieved']/$before['rated'])):null;
    $revision='';
    if($state==='review'&&$delta<=0){
        $clarify='Ask what is blocking a complete answer. Agree on one concrete follow-up question and repeat the answer back.';
        $focus='After checking that it is a good time, ask for one specific detail. If it is unavailable, ask who can confirm it.';
        $revision=$after['partial']>$after['missed']?$clarify:$focus;
        if($revision===$trial['instruction'])$revision=$revision===$focus?$clarify:$focus;
    }
    return ['public'=>compact('state','version','before','after','confirmed','delta')+[
        'revision_idea'=>$revision,'round'=>$trial['round'],
        'can_use'=>$canUse,'started'=>$trial['started'],'goal'=>$valid?reset($prior)['text']:'',
        'instruction'=>$valid?$trial['instruction']:''],
        'result_key'=>$resultKey,'valid_uses'=>array_intersect_key($trial['uses'],$used)];
}

/** Only the owner can confirm use on a later completed call. Feedback edits and erasure update the same observation. */
function vp3_operator_trial_observe_v1(?array $trial,?array $view,array $input,array $call,callable $read):?array
{
    $id=(int)$call['id'];$forget=$input['mode']==='forget';
    $selection=$forget?'':($input['improvement_used']??null);
    $previous=isset($trial['uses'][$id]);
    if($selection!==null&&!is_string($selection))vp3_operator_trial_conflict_v1();
    if($selection===null||$selection===''){
        if(!$previous)return $trial;
        if($selection===''||!$view['public']['confirmed'])unset($trial['uses'][$id]);
        return $trial;
    }
    if(!$trial||$selection!==$trial['version']||(!$previous&&!$view['public']['can_use']))vp3_operator_trial_conflict_v1();
    $source=vp3_call_learning_source_v1($call);
    $verified=$read([$id=>$source]);
    if(!isset(vp3_operator_trial_groups_v1($verified)[$trial['key']][$id]))
        vp3_phone_workspace_error_v1('phone_review_invalid',422,'Add the trial objective and assess it, or clear the trial checkbox.');
    $trial['uses']=$view['valid_uses']+[$id=>$source];
    if(count($trial['uses'])>3)vp3_operator_trial_conflict_v1();
    return $trial;
}

function vp3_operator_trial_public_v1(array $settings,?array $view,?array $candidate,int $revision,string $binding):array
{
    $data=$view['public']??($candidate?['state'=>'proposed']+$candidate['proposal']:['state'=>'idle']);
    $data['has_hidden']=!empty($settings['hidden']);
    $data['token']=hash('sha256',json_encode([$binding,$revision,$data['state'],$candidate['signature']??'',$view['result_key']??''],JSON_THROW_ON_ERROR));
    return $data;
}

/** Called within the existing authenticated private review transaction, under its owner lock. */
function vp3_call_improvement_v1(PDO $pdo,int $owner,string $binding,array $rows,callable $read,?array $call,array $input):array
{
    $q=$pdo->prepare('SELECT revision,settings_json FROM phone_call_improvements_v1 WHERE binding_key=? AND owner_user_id=?');
    $q->execute([$binding,$owner]);$saved=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    $revision=(int)($saved['revision']??0);
    $settings=$saved?json_decode($saved['settings_json'],true,16,JSON_THROW_ON_ERROR):['hidden'=>[],'trial'=>null];
    $previous=$settings;$trial=$settings['trial'];
    $view=$trial?vp3_operator_trial_view_v1($trial,$read,$call):null;
    $mode=$input['mode'];
    if($mode==='learn'||$mode==='forget'){
        $settings['trial']=vp3_operator_trial_observe_v1($trial,$view,$input,$call,$read);
        if($settings!==$previous)$view=vp3_operator_trial_view_v1($settings['trial'],$read,$call);
        // Reverting a correction later must not silently restore a revoked keep decision.
        if(isset($settings['trial']['kept'])&&$view['public']['state']!=='kept')unset($settings['trial']['kept']);
    }
    $groups=$trial?[]:vp3_operator_trial_groups_v1($rows);
    $candidate=$trial?null:vp3_operator_trial_candidate_v1($groups,$settings['hidden']);
    if($mode==='improvement'){
        $public=vp3_operator_trial_public_v1($settings,$view,$candidate,$revision,$binding);
        if(($input['token']??null)!==$public['token'])vp3_operator_trial_conflict_v1();
        $decision=$input['decision']??'';
        $retry=$decision==='revise'&&!empty($public['revision_idea']);
        if(($decision==='start'&&$candidate)||$retry){
            $instruction=vp3_phone_contact_text_v1($input['instruction']??null,'a change to try',500,true,true);
            if($retry&&mb_strtolower($instruction)===mb_strtolower($trial['instruction']))
                vp3_phone_workspace_error_v1('phone_review_invalid',422,'Change the approach before starting a new trial.');
            $q=$pdo->prepare('SELECT MAX(id) FROM phone_browser_calls_v1 WHERE owner_user_id=?');
            $q->execute([$owner]);$through=(int)$q->fetchColumn();$q->closeCursor();
            // Keep the same comparison group. Earlier uses and in-flight calls cannot count for revised wording.
            $settings['trial']=['key'=>$trial['key']??$candidate['key'],'before'=>$trial['before']??$candidate['sources'],
                'instruction'=>$instruction,'round'=>($trial['round']??0)+1,'signature'=>$trial['signature']??$candidate['signature'],
                'version'=>bin2hex(random_bytes(16)),'uses'=>[],'started'=>time(),'through_id'=>$through];
        }elseif($decision==='skip'&&$candidate){
            $settings['hidden'][]=$candidate['signature'];
        }elseif($decision==='restore'&&!$trial&&$settings['hidden']){
            $settings['hidden']=[];
        }elseif($decision==='stop'&&$trial){
            $settings['hidden'][]=$trial['signature'];
            $current=vp3_operator_trial_groups_v1($rows)[$trial['key']]??[];
            if($current)$settings['hidden'][]=hash('sha256',json_encode([$trial['key'],$current],JSON_THROW_ON_ERROR));
            $settings['trial']=null;
        }elseif($decision==='keep'&&$public['state']==='review'){
            $settings['trial']['kept']=$view['result_key'];
        }else vp3_operator_trial_conflict_v1();
        $settings['hidden']=array_slice(array_unique($settings['hidden']),-30);
        $trial=$settings['trial'];
        $view=$trial?vp3_operator_trial_view_v1($trial,$read,$call):null;
        $candidate=$trial?null:vp3_operator_trial_candidate_v1(vp3_operator_trial_groups_v1($rows),$settings['hidden']);
    }
    if($settings!==$previous){
        $sql=$revision?'UPDATE phone_call_improvements_v1 SET revision=?,settings_json=? WHERE binding_key=? AND owner_user_id=?':
            'INSERT INTO phone_call_improvements_v1(revision,settings_json,binding_key,owner_user_id) VALUES(?,?,?,?)';
        $pdo->prepare($sql)->execute([++$revision,json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$binding,$owner]);
    }
    return vp3_operator_trial_public_v1($settings,$view,$candidate,$revision,$binding);
}
