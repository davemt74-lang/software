<?php
declare(strict_types=1);
require_once __DIR__.'/agent-preferences-v1.php';
require_once __DIR__.'/agent-project-evidence-v1.php';

// Reduce existing verified owner observations in memory. Every source has to
// be eligible on this read. No second store of transcripts or task titles.
function vp3_pref_evidence_v1(PDO $pdo,array $user,int $aid,int $cid,array $b):array
{
    $uid=(int)$user['id'];$scope=$b['scope'];$observations=[];$catalog=vp3_specialist_management_state_v1($pdo,$user);
    vp3_pref_need_v1(!empty($catalog['ready']),403);
    $roles=[];
    foreach($catalog['specialists'] as $p)if(!empty($p['allowed'])&&!empty($p['rail_visible']))$roles[$p['id']]=$p;
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE conversation_id=? AND role='assistant'
        AND user_id IS NULL AND id>? ORDER BY id DESC LIMIT 100");
    $q->execute([$cid,$b['after']]);$kinds=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){
        $m=json_decode((string)$raw,true,32)['everyday_learning_v1']??null;
        if(is_array($m)&&is_string($m['kind']??null))$kinds[$m['kind']]=true;
    }
    $q=$pdo->prepare("SELECT specialist,body_json FROM agent_personal_settings_v1
        WHERE owner_user_id=? AND agent_id=? AND setting_name='response_learning' LIMIT 40");
    $q->execute([$uid,$aid]);$saved=array_column($q->fetchAll(PDO::FETCH_ASSOC),'body_json','specialist');
    $projectAccess=false;
    foreach($roles as $kind=>$role){
        if($kind!=='tasks'&&!isset($kinds[$kind])&&!isset($saved[$kind]))continue;
        $stamp=vp3_response_stamp_v1($scope,$role);
        $s=isset($saved[$kind])?json_decode($saved[$kind],true,12):vp3_response_initial_v1($stamp);
        if(!is_array($s)||!vp3_response_valid_v1($kind,$s)||$s['stamp']!==$stamp||$s['paused'])continue;
        if($kind==='tasks')$projectAccess=true;
        if($s['test']||(!isset($kinds[$kind])&&!$s['ratings']))continue;
        $notes=['preference_review'=>true];
        $pairs=vp3_response_pairs_v1($pdo,$uid,$aid,$cid,$kind,$s['style'],$s['after'],$s['ratings'],0,0,$s,$user,$notes);
        $ratings=array_column($s['ratings'],null,'question');
        $changes=array_column($notes['changes']??[],null,'question');
        foreach($pairs as $question=>$pair){
            if($question<=$b['after']||!in_array($pair['source']??'', ['named','request'],true))continue;
            $ref=vp3_pref_hash_v1(['chat',$question]);$questions[$ref]=$question;
            foreach($notes['presentation'][$question]??[] as $key=>$value)$observations[$key][$ref]=[$value,'request'];
            // A correction supersedes a rating on the same turn. A vote and a
            // follow-up on one answer never become two independent examples.
            $rating=$ratings[$question]??null;
            if($rating&&$rating['hash']===$pair['hash']&&($key=vp3_pref_style_field_v1($rating['choice']))){
                $observations[$key][$ref]=[$rating['choice'],'rating'];
            }
            $change=$changes[$question]['style']??null;
            if($change&&($key=vp3_pref_style_field_v1($change)))$observations[$key][$ref]=[$change,'correction'];
        }
    }
    foreach($observations as $field=>$votes){
        foreach($votes as $ref=>$_)if(($questions[$ref]??0)<=($b['fences'][$field]??0))unset($observations[$field][$ref]);
    }
    require_once __DIR__.'/agent-discovery-improvements-v1.php';
    $improve=vp3_improve_state_v1($pdo,$uid,$aid,$scope)['body'];
    if($improve['reports'])foreach($improve['quiet'] as $dismissal){
        $observations['frequency'][$dismissal]=['weekly','review'];
    }
    if(!$projectAccess)return $observations;
    $plans=vp3_plan_read_v1($pdo,$uid,$aid,$scope)['body'];
    $facts=vp3_plan_facts_v1($pdo,$user,$aid,$cid,$plans);
    foreach($facts['history'] as $h){
        if(!$h['closed']||array_diff($h['roles'],array_keys($roles)))continue;
        $signal=match(true){
            $h['over']=>'cost',$h['late']=>'speed',$h['changes']>=2=>'interruptions',
            in_array(false,$h['clean'],true)=>'accuracy',default=>null
        };
        if($signal)$observations['priority'][$h['id']]=[$signal,'project'];
    }
    if(schema_metadata_table_exists($pdo,'vp3_phone_project_learning_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_projects_v1')){
        try{
            require_once __DIR__.'/phone-tracking-chat-v1.php';
            $ctx=vp3_dispatch_context_v1($pdo,$uid,['agent_id'=>$aid,'conversation_id'=>$cid]);
            $state=vp3_lesson_read_v1($pdo,$ctx);
            if(!$state['paused']&&!empty($state['goals'])&&vp3_request_thread_ready_v1($pdo)){
                $history=vp3_lesson_history_v1($pdo,$ctx,$state,time(),$outcomes);
                foreach($state['goals'] as $group=>$goal){
                    if(!isset(VP3_DECISION_GOALS_V1[$goal])||!in_array($group,array_column($history,'key'),true))continue;
                    $observations['priority'][vp3_pref_hash_v1(['phone',$group,$goal])]=[$goal,'phone'];
                }
            }
        }catch(RuntimeException $e){
            if($e instanceof PDOException||!in_array($e->getCode(),[403,404,409,503],true))throw $e;
        }
    }
    return $observations;
}

function vp3_pref_patterns_v1(array $b,array $observations):array
{
    $out=[];
    foreach(VP3_PREF_FIELDS_V1 as $field=>$options){
        $rows=array_diff_key($observations[$field]??[],array_flip($b['omit'][$field]??[]));
        $counts=$sources=[];
        foreach($rows as [$value,$source]){
            if(!vp3_pref_choice_v1($field,$value)||!isset(VP3_PREF_SOURCES_V1[$source]))continue;
            $counts[$value]=1+($counts[$value]??0);
            $sources[$value][$source]=1+($sources[$value][$source]??0);
        }
        arsort($counts);$n=array_sum($counts);$best=array_key_first($counts);$wins=$counts[$best]??0;
        $token=vp3_pref_hash_v1([$field,$rows]);
        $muted=($b['dismissed'][$field]??null)===$token;
        $choice=$wins>=2&&$wins*2>$n&&!$muted?$best:null;
        $proof=[];
        foreach($counts as $value=>$total){
            $lines=[];
            foreach($sources[$value] as $source=>$amount)$lines[]=VP3_PREF_SOURCES_V1[$source].' · '.$amount;
            $proof[]=['label'=>$options[$value],'count'=>$total,'sources'=>$lines];
        }
        $out[$field]=['total'=>$n,'leading'=>$wins,'suggestion'=>$choice,'muted'=>$muted,'proof'=>$proof,'token'=>$token];
    }
    return $out;
}
