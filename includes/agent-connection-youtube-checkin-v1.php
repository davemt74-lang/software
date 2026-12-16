<?php
declare(strict_types=1);

require_once __DIR__.'/agent-connection-youtube-owner-history-v1.php';
require_once __DIR__.'/agent-casual-checkin-settings-v1.php';
require_once __DIR__.'/agent-idle-media-preferences-v1.php';
require_once __DIR__.'/agent-media-preferences-v1.php';
require_once __DIR__.'/agent-coordination-rules-v1.php';

/** A viewing topic is distinct from music taste and never turns on playback recording. */
function vp3_youtube_checkin_interest_v1(PDO $pdo,int $owner): string
{
    $q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $q->execute(['youtube_interest_owner_'.$owner]);
    return (string)$q->fetchColumn();
}

/** Keep this projection private and ephemeral. The invitation itself stores no watch list. */
function vp3_youtube_checkin_scope_v1(PDO $pdo,array $user,int $agent,int $chat,int $mid): array
{
    $scope=vp3_youtube_owner_history_scope_v1($pdo,$user,$agent,$chat,time());
    $owner=(int)$user['id'];
    if(!$scope||$chat<1||$mid<1||!$scope['allow_history']||!$scope['playback_ready']
        ||vp3_casual_checkin_preference_v1($pdo,$owner)===false
        ||!vp3_youtube_idle_personalized_enabled_v1($pdo,$owner)
        ||vp3_coordination_route_v1(vp3_coordination_rules_v1($pdo,$scope['user'],$agent),'media',['recent_search'])['action']!=='ask'
        ||!vp3_idle_media_preferences_v1($pdo,$scope['user'],$agent)['allow_youtube'])
        throw new RuntimeException('YouTube check-in unavailable.',403);
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL");
    $q->execute([$mid,$chat]);
    $context=json_decode((string)$q->fetchColumn(),true);
    $output=$context['initiative_output']??null;
    $refs=$output['evidence_revisions']??null;
    if(($context['source']??null)!=='agent_initiative'||($output['type']??null)!=='initiative_coordination'
        ||($output['state']??null)!=='needs_owner'||($context['initiative_followthrough_state']['state']??'open')!=='open'
        ||!is_array($refs)||count($refs)!==1||!in_array(array_key_first($refs),['casual:youtube','casual:youtube_history','casual:media'],true))
        throw new RuntimeException('This check-in changed.',409);
    return $scope;
}

function vp3_youtube_checkin_save_v1(PDO $pdo,array $user,int $agent,int $chat,int $mid,string $topic,string $revision): void
{
    $topic=trim($topic);
    if(mb_strlen($topic)>120||!preg_match('/\A[^<>\p{C}]*\z/uD',$topic))throw new InvalidArgumentException('Invalid topic.');
    agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$chat,$mid,$topic,$revision):void{
        $owner=(int)$user['id'];
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.agent_commerce_lock_pa2($pdo));
        $q->execute([$owner]);
        if(!$q->fetchColumn())throw new RuntimeException('Account unavailable.',403);
        $scope=vp3_youtube_checkin_scope_v1($pdo,$user,$agent,$chat,$mid);
        $prior=vp3_youtube_checkin_interest_v1($pdo,$owner);
        if($prior===$topic)return;
        if(!hash_equals(hash('sha256',$scope['accepted_at'].'|'.$prior),$revision))throw new RuntimeException('Interest changed.',409);
        $key='youtube_interest_owner_'.$owner;
        $pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([$key]);
        if($topic!=='')$pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)')->execute([$key,$topic]);
    });
}

/** Rank other unplayed results from searches that led to a confirmed play. Never infer a play from a search. */
function vp3_youtube_checkin_v1(PDO $pdo,array $user,int $agent,int $chat,int $mid): array
{
    $scope=vp3_youtube_checkin_scope_v1($pdo,$user,$agent,$chat,$mid);
    $owner=$scope['owner_id'];$topic=vp3_youtube_checkin_interest_v1($pdo,$owner);
    $capture=vp3_youtube_capture_key_v1($pdo,$owner);
    $data=['owner'=>$owner,'agent'=>$agent,'chat'=>$chat,'message'=>$mid,'recording'=>$capture!=='',
        'interest'=>$topic,'revision'=>hash('sha256',$scope['accepted_at'].'|'.$topic),
        'recent'=>[],'resume'=>[],'suggestions'=>[],'searches'=>[]];
    if($capture==='')return $data;
    $now=time();
    $plays=vp3_youtube_owner_history_plays_v1($pdo,$scope,$now,includeReturnedResults:true);
    if(!$plays)return $data;
    $allowed=array_flip(['video_id','title','channel_title','thumbnail_url','made_for_kids','message_id','expires_at','playlist_id','resume_ms','played_at']);
    $seen=array_fill_keys(array_column($plays,'video_id'),true);
    // Hidden entries cannot seed suggestions, reappear as recent or be offered as an unseen alternative.
    $hasPreferences=vp3_media_preferences_ready_v1($pdo);
    if(vp3_music_history_columns_v1($pdo,'music_history_hidden_v1','owner_id,entry_ref')){
        $refs=array_map(static fn($play)=>vp3_music_history_reference_v1($owner,isset($play['playlist_id'])?'p':'y',$play['play_id']),$plays);
        $q=$pdo->prepare('SELECT entry_ref FROM music_history_hidden_v1 WHERE owner_id=? AND entry_ref IN ('.implode(',',array_fill(0,count($refs),'?')).')');
        $q->execute([$owner,...$refs]);
        $hidden=array_flip($q->fetchAll(PDO::FETCH_COLUMN));
        foreach($refs as $i=>$ref)if(isset($hidden[$ref]))unset($plays[$i]);
        if(!$plays)return $data;
    }
    $playsById=[];$options=[];$weights=[];$queries=[];
    foreach($plays as $index=>$play){
        $id=$play['video_id'];
        $playsById[$id]??=array_intersect_key($play,$allowed);
        $query=$play['results']['query']??'';
        if($query!=='')$queries[$id]??=mb_substr($query,0,120);
        foreach($play['results']['videos'] as $video){
            $other=$video['video_id'];
            if(isset($seen[$other])||($video['made_for_kids']??null)!==false)continue;
            $sameChannel=$play['channel_title']!==''&&$play['channel_title']===$video['channel_title'];
            $match=$topic!==''&&mb_stripos($video['title'].' '.$video['channel_title'],$topic)!==false;
            $score=($match?120:0)+($sameChannel?60:0)+36-$index;
            if(($weights[$other]??-1)>=$score)continue;
            $weights[$other]=$score;
            $options[$other]=array_intersect_key($video,$allowed)+['message_id'=>$play['message_id'],'expires_at'=>$play['expires_at'],
                'because'=>$id,'reason'=>($sameChannel?'Same channel as ':'From the same search as ').'“'.$play['title'].'”'];
        }
    }
    $prefs=['ready'=>false];
    if($hasPreferences){
        $candidates=vp3_media_preferences_candidates_v1(array_values($playsById+$options),'youtube');
        $prefs=vp3_media_preferences_read_v1($pdo,$scope['user'],$agent,$chat,$candidates);
    }
    foreach($playsById as $id=>$play){
        if(($prefs['items']['youtube:'.$id]['preference']??null)==='dislike'){unset($playsById[$id]);continue;}
        $resume=($play['resume_ms']??0)>=1000&&$play['resume_ms']<=VP3_YOUTUBE_MAX_POSITION_MS_V1;
        $group=$resume?'resume':'recent';
        if(count($data[$group])<2)$data[$group][]=$play;
        $query=$queries[$id]??($play['channel_title']?:$play['title']);
        if($query!==''&&count($data['searches'])<2&&!in_array($query,$data['searches'],true))$data['searches'][]=mb_substr($query,0,120);
    }
    $options=array_filter($options,static fn(array $video):bool=>isset($playsById[$video['because']]));
    uasort($options,static fn($a,$b)=>$weights[$b['video_id']]<=>$weights[$a['video_id']]);
    $data['suggestions']=array_slice(vp3_media_preferences_rank_v1($options,$prefs,'youtube',$weights),0,3);
    $current=vp3_youtube_checkin_scope_v1($pdo,$user,$agent,$chat,$mid);
    if($scope['accepted_at']!==$current['accepted_at']||!hash_equals($capture,vp3_youtube_capture_key_v1($pdo,$owner)))
        throw new RuntimeException('History changed.',409);
    return $data;
}
