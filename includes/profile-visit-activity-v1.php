<?php
declare(strict_types=1);

function vp3_profile_visit_turns_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT turn_id,arrival_item_id,kind FROM profile_visit_turns_v1 WHERE 1=0');
        return true;
    }catch(PDOException $e){
        if(in_array((string)$e->getCode(),['42S02','42S22'],true)||($e->errorInfo[1]??0)===1)return false;
        throw $e;
    }
}

/** Bind an admitted native turn once. A CRM contact, timestamp or display name alone is not a visit. */
function vp3_profile_visit_link_turn_v1(PDO $pdo,array $turn,bool $image): void
{
    if($turn['transport']!=='native'||!$pdo->inTransaction())return;
    $owner=(int)$turn['owner_user_id'];$visitor=(int)$turn['visitor_user_id'];
    $principal=hash('sha256','profile-speech|'.$owner.'|'.$visitor.'|'.$turn['credential_hash']);
    $now=vp3_profile_speech_now_pa4a();
    $q=$pdo->prepare("INSERT INTO profile_visit_turns_v1(turn_id,arrival_item_id,kind)
        SELECT ?,s.id,? FROM profile_visitor_voices_pa4a v JOIN profile_speech_items_pa4a s
          ON s.voice_assignment_id=v.id AND s.arrival_generation=v.arrival_generation AND s.owner_user_id=v.owner_user_id
        WHERE v.owner_user_id=? AND v.principal_hash=? AND s.kind='arrival' AND s.profile_agent_id=?
          AND s.profile_session_id=? AND s.visitor_user_id=? AND s.credential_hash=? AND s.created_at_ms<=?
          AND v.last_activity_at_ms BETWEEN ? AND ? ORDER BY s.id DESC LIMIT 1");
    $q->execute([(int)$turn['id'],$image?'image':'chat',$owner,$principal,(int)$turn['profile_agent_id'],
        (int)$turn['profile_session_id'],$visitor,$turn['credential_hash'],$now,$now-VP3_PROFILE_SPEECH_ARRIVAL_MS_PA4A+1,$now]);
}

/** Two indexed lookups per poll avoid two joins per inactive card. Only
 * candidate IDs already authorized in this owner's response are supplied. */
function vp3_profile_visit_activity_index_v1(PDO $pdo,array $candidates): array
{
    $ids=[];
    foreach($candidates as $item)if($item['kind']==='arrival')$ids[]=(int)$item['id'];
    if(!$ids)return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));$index=[];
    foreach(['turns'=>'profile_visit_turns_v1','music'=>'profile_visit_music_v1'] as $kind=>$table){
        try{
            $q=$pdo->prepare("SELECT DISTINCT arrival_item_id FROM $table WHERE arrival_item_id IN ($slots)");
            $q->execute($ids);
            foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id)$index[(int)$id][$kind]=true;
        }catch(PDOException $e){
            if(!in_array((string)$e->getCode(),['42S02','42S22'],true)&&($e->errorInfo[1]??0)!==1)throw $e;
        }
    }
    return $index;
}

/**
 * Only project into the authorized owner's saved arrival. Keep mutable details
 * out of the marker, speech text, provider input, and notification preview.
 */
function vp3_profile_visit_activity_v1(PDO $pdo,array $item,array $source,?array $available=null): array
{
    $result=['songs'=>[],'images'=>0,'chat'=>''];
    if($item['kind']!=='arrival'||!is_array($source['arrival_context']??null))return $result;
    $owner=(int)$item['owner_user_id'];$visitor=(int)$item['visitor_user_id'];
    if((int)$source['user']['id']!==$owner||(int)$source['session']['id']!==(int)$item['profile_session_id'])return $result;
    if((int)$item['source_event_id']>0&&($available===null||isset($available['music']))){
        require_once __DIR__.'/profile-visit-music-v1.php';
        $result['songs']=vp3_profile_visit_music_v1($pdo,$item);
    }
    if($available!==null&&!isset($available['turns']))return $result;
    try{
        // Read links through the arrival index. No scan of earlier chats or visitor prompts.
        $q=$pdo->prepare("SELECT l.kind,t.id,t.conversation_id,t.visitor_message_id,t.accepted_json,t.state,t.answer_message_id,
                m.message,thread.epoch,t.conversation_epoch
            FROM profile_visit_turns_v1 l JOIN profile_agent_handoff_turns_pa3 t ON t.id=l.turn_id
            JOIN profile_agent_messages m ON m.id=t.visitor_message_id AND m.conversation_id=t.conversation_id
            JOIN profile_agent_handoff_conversations_pa3 thread ON thread.conversation_id=t.conversation_id AND thread.owner_user_id=t.owner_user_id
            WHERE l.arrival_item_id=? AND t.owner_user_id=? AND t.profile_agent_id=? AND t.profile_session_id=?
              AND t.transport='native' AND t.credential_hash=? AND t.visitor_user_id=? AND m.sender_type='visitor'
              AND COALESCE(m.sender_user_id,0)=t.visitor_user_id ORDER BY l.turn_id DESC LIMIT 40");
        $q->execute([(int)$item['id'],$owner,(int)$item['profile_agent_id'],(int)$item['profile_session_id'],$item['credential_hash'],$visitor]);
        $turns=$q->fetchAll(PDO::FETCH_ASSOC);
    }catch(PDOException $e){return $result;}
    if(!$turns)return $result;
    require_once __DIR__.'/profile-agent-accepted-turn-pa3.php';
    $binding=['contract'=>'vp3.profile-conversation-authority.v1','transport'=>'native','owner_user_id'=>$owner,
        'visitor_user_id'=>$visitor,'credential_hash'=>$item['credential_hash']];
    $session=vp3_profile_agent_accepted_fingerprint_pa3($source['session'],['id','owner_user_id','session_key']);
    $revision=json_decode($item['authority_json'],true)['visitor_auth_revision']??null;
    $conversations=[];$statuses=[];$imageChecks=0;
    foreach($turns as $turn){
        $snapshot=json_decode($turn['accepted_json'],true);
        if(($snapshot['contract']??null)!=='vp3.profile-accepted-turn.pa3'||($snapshot['session_fingerprint']??null)!==$session
            ||($snapshot['visitor_auth_revision']??null)!==$revision||($snapshot['message_sha256']??null)!==hash('sha256',$turn['message']))continue;
        $cid=(int)$turn['conversation_id'];
        $conversations[$cid]??=(bool)vp3_profile_agent_public_conversation_v390($pdo,$cid,$owner,(int)$item['profile_agent_id'],(int)$item['profile_session_id'],false,$binding);
        if(!$conversations[$cid])continue;
        if($turn['kind']==='image'){
            if($imageChecks++>=5)continue;
            require_once __DIR__.'/profile-image-owner-notice-v1.php';
            try{
                $q=$pdo->prepare("SELECT request_id FROM profile_image_edits_v1 WHERE owner_user_id=? AND conversation_id=? AND turn_id=?
                    AND visitor_message_id=? AND state='completed' AND result_message_id>0 LIMIT 1");
                $q->execute([$owner,$cid,(int)$turn['id'],(int)$turn['visitor_message_id']]);$request=$q->fetchColumn();
                if($request&&vp3_profile_image_owner_notice_source_v1($pdo,$owner,$request,$cid))$result['images']++;
            }catch(VP3ProfileAgentPublicException|PDOException $e){continue;}
            continue;
        }
        if($turn['kind']!=='chat'||isset($statuses[$cid]))continue;
        // A pending turn means a reply is due, not that the guest is still online.
        $current=(int)$turn['epoch']===(int)$turn['conversation_epoch'];
        $statuses[$cid]=match($turn['state']){
            'owner_requested','owner_claimed','awaiting_owner'=>$current?'owner':'sent',
            'awaiting_delivery'=>$current?'pending':'sent',
            'agent_ready','agent_running'=>$current?'agent':'sent',
            'replied'=>(int)$turn['answer_message_id']>0?'answered':'closed',
            'blocked','cancelled'=>'closed',
            default=>'sent'
        };
    }
    foreach(['owner','pending','agent','answered','closed','sent'] as $state){
        if(in_array($state,$statuses,true)){$result['chat']=$state;break;}
    }
    return $result;
}
