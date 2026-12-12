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
