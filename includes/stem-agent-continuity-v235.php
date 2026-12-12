<?php
declare(strict_types=1);

/** Private drafts use the same current production authority as the editor. */
function stem_agent_authorized_track_v235(PDO $pdo,int $trackId,array $user): ?array
{
    if($trackId<1)return null;
    $s=$pdo->prepare('SELECT * FROM tracks WHERE id=? LIMIT 1');$s->execute([$trackId]);$track=$s->fetch();
    return $track&&can_manage_track_production($track,$user)?$track:null;
}

/** Resolve only this owner's live Agent conversation; never fall across Agents. */
function stem_agent_v131_conversation(PDO $pdo,int $userId,int $requested,bool $create=false,string $title='Stem Studio',?array $agent=null): int
{
    if(!table_exists('chat_conversations')||!table_exists('chat_messages'))return 0;
    if($requested>0){
        if(!vp3_agent_chat_conversation_v380($pdo,$requested,$userId,$agent))throw new RuntimeException('Conversation access changed.',403);
        return $requested;
    }
    [$scope,$params]=vp3_agent_chat_scope_sql_v380($agent,'c');
    $s=$pdo->prepare("SELECT c.id FROM chat_conversations c WHERE c.user_id=? AND {$scope} ORDER BY c.updated_at DESC,c.id DESC LIMIT 1");
    $s->execute([$userId,...$params]);$found=(int)($s->fetchColumn()?:0);
    if($found>0||!$create)return $found;
    return 0;
}

/** A client result may reconcile only the exact proposal issued to this session. */
function stem_agent_result_binding_v235(PDO $pdo,int $userId,int $sessionId,int $historyId,int $conversationId,int $messageId,int $agentId): array
{
    $s=$pdo->prepare("SELECT command_json,status FROM agent_studio_history WHERE id=? AND session_id=? AND user_id=? AND role='assistant' LIMIT 1");
    $s->execute([$historyId,$sessionId,$userId]);$row=$s->fetch();
    $binding=json_decode((string)($row['command_json']??''),true);
    if(!$row||$row['status']!=='pending'||!is_array($binding)
        ||(int)($binding['conversation_id']??0)!==$conversationId
        ||(int)($binding['assistant_message_id']??0)!==$messageId
        ||(int)($binding['agent_id']??-1)!==$agentId){
        throw new RuntimeException('That Studio result does not match the active proposal.',409);
    }
    return $binding;
}

// Evidence from a browser can describe readiness, never what the mix sounds like.
function stem_media_evidence(array $sources,array $health): array
{
    $versions=[];
    foreach($sources as $row){
        if(str_contains((string)($row['rpp_fx_summary']??''),'Empty recording track'))continue;
        $versions[(int)$row['id']]=hash('sha256',(string)$row['file_path'].':'.(string)($row['updated_at']??''));
    }
    ksort($versions);
    $states=array_fill_keys(array_keys($versions),'unknown');
    $stale=false;
    $observed=$health['loader']['stems']??[];
    foreach(is_array($observed)?$observed:[] as $item){
        if(!is_array($item))continue;
        $id=(int)($item['id']??0);
        if(!isset($versions[$id])||($item['version']??'')!==$versions[$id]){
            $stale=true;
            continue;
        }
        if(in_array($item['state']??null,['ready','loading','failed'],true))$states[$id]=$item['state'];
    }
    foreach(is_array($health['failures']??null)?$health['failures']:[] as $failure){
        $id=(int)($failure['id']??0);
        if(isset($states[$id]))$states[$id]='failed';
    }
    $counts=array_count_values($states);
    $ready=$counts['ready']??0;
    return ['revision'=>hash('sha256',json_encode($versions,JSON_THROW_ON_ERROR)),
        'expected'=>count($states),'ready'=>$ready,'failed'=>$counts['failed']??0,
        'loading'=>$counts['loading']??0,'unknown'=>$counts['unknown']??0,
        'complete'=>!$stale && $ready>0 && $ready===count($states),'stale'=>$stale,'states'=>$states];
}

// A preference is one reviewed control value. Never include a recording,
// device identity, raw prompt, or the rest of the mix in a suggestion.
function stem_review_candidate(array $binding,array $changes): ?array
{
    if(empty($binding['media']['complete'])||empty($binding['event_id'])
        ||($binding['outcome']??'')!=='success'||count($binding['commands']??[])!==1
        ||($binding['observations'][0]['status']??'')!=='success'
        ||($binding['observations'][0]['verified']??false)!==true)return null;
    $command=$binding['commands'][0];
    $group=($command['type']??'')==='v159_track_state';
    if($group && count($command['stem_ids']??[])!==1)return null;
    $id=(int)($group?($command['stem_ids'][0]??0):($command['stem_id']??0));
    $control=$group?($command['action']??''):($command['type']??'');
    if($control==='track_trim')$control='trim';
    if(($binding['media']['states'][$id]??'')!=='ready'||!in_array($control,['volume','pan','trim'],true))return null;
    $match=null;
    foreach($changes as $change){
        $path=$change['path']??'';
        if(in_array($path,['playhead','playing','selectedStemId'],true))continue;
        if($match || $path!=="stems.$id.$control" || !is_numeric($change['before']??null)
            || !is_numeric($change['after']??null) || !is_numeric($command['value']??null))return null;
        $value=(float)$change['after'];
        if(abs($value-(float)$command['value'])>.001 || abs($value-(float)$change['before'])<.00001
            || !stem_review_valid_value($control,$value))return null;
        $match=['stem_id'=>$id,'control'=>$control,'value'=>$value,'previous'=>(float)$change['before']];
    }
    return $match;
}

function stem_review_valid_value(string $control,float $value): bool
{
    return is_finite($value) && match($control){
        'volume'=>$value>=0 && $value<=1.5,
        'pan'=>abs($value)<=1,
        'trim'=>abs($value)<=24,
        default=>false
    };
}

function stem_review_save(PDO $pdo,int $uid,int $trackId,int $agentId,int $conversationId,array $input,array $media): array
{
    $id=(int)($input['history_id']??0);
    $choice=$input['choice']??'';
    if(!in_array($choice,['accepted','corrected','rejected','undone','forgotten'],true))throw new RuntimeException('Unknown mix feedback.');
    $q=$pdo->prepare("SELECT h.command_json,h.id FROM agent_studio_history h JOIN agent_studio_sessions s ON s.id=h.session_id
        WHERE h.id=? AND h.user_id=? AND s.user_id=? AND s.track_id=? AND h.role='assistant' AND h.status='success'");
    $q->execute([$id,$uid,$uid,$trackId]);
    $original=$q->fetchColumn();
    $record=json_decode((string)$original,true);
    $candidate=$record['candidate']??null;
    if(!$candidate||($record['agent_id']??-1)!==$agentId||($record['conversation_id']??0)!==$conversationId)
        throw new RuntimeException('Mix feedback unavailable.');
    if(($record['feedback_version']??0)!==($input['version']??-1))throw new RuntimeException('Feedback changed. Reload Studio.');
    $review=['choice'=>$choice];
    if(in_array($choice,['accepted','corrected'],true)){
        if(empty($media['complete'])||$record['media']['revision']!==$media['revision'])throw new RuntimeException('Reload all current audio first.');
        $value=$input['value']??null;
        if(!is_numeric($value)||!stem_review_valid_value($candidate['control'],(float)$value))throw new RuntimeException('Mixer value unavailable.');
        if(($choice==='accepted')!==(abs((float)$value-$candidate['value'])<.00001))throw new RuntimeException('Check the current fader and try again.');
        $review['value']=(float)$value;
    }
    $record['feedback_version']=($record['feedback_version']??0)+1;
    $record['feedback']=$review;
    $u=$pdo->prepare('UPDATE agent_studio_history SET command_json=? WHERE id=? AND user_id=? AND command_json=?');
    $u->execute([json_encode($record,JSON_THROW_ON_ERROR),$id,$uid,$original]);
    if($u->rowCount()!==1)throw new RuntimeException('Feedback changed. Reload Studio.');
    return ['feedback'=>$review,'version'=>$record['feedback_version']];
}

function stem_review_suggestions(PDO $pdo,int $uid,int $trackId,int $agentId,int $conversationId,array $media,?array &$controls=null): array
{
    if(empty($media['complete']))return [];
    $q=$pdo->prepare("SELECT h.command_json,h.id FROM agent_studio_history h JOIN agent_studio_sessions s ON s.id=h.session_id
        WHERE h.user_id=? AND s.user_id=? AND s.track_id=? AND h.role='assistant' AND h.status='success'
        AND h.command_json LIKE '%\"feedback\"%' ORDER BY h.id DESC LIMIT 200");
    $q->execute([$uid,$uid,$trackId]);
    $seen=[];$suggestions=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $record=json_decode($row['command_json'],true);
        if(($record['agent_id']??-1)!==$agentId||($record['conversation_id']??0)!==$conversationId
            ||($record['media']['revision']??'')!==$media['revision']||empty($record['candidate']))continue;
        $candidate=$record['candidate'];$feedback=$record['feedback']??[];
        $key=$candidate['stem_id'].'.'.$candidate['control'];
        if(isset($seen[$key]))continue;
        $seen[$key]=true;
        if(!in_array($feedback['choice']??'',['accepted','corrected'],true))continue;
        if($controls!==null)$controls[]=['history_id'=>(int)$row['id'],'candidate'=>$candidate,
            'feedback'=>$feedback,'version'=>$record['feedback_version']??0];
        $suggestions[]=['stem_id'=>$candidate['stem_id'],'control'=>$candidate['control'],'value'=>$feedback['value']];
        if(count($suggestions)>=12)break;
    }
    return $suggestions;
}
