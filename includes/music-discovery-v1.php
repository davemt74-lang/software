<?php
declare(strict_types=1);

require_once __DIR__.'/music-discovery-profile-v1.php';

const VP3_MUSIC_DISCOVERY_PROTOCOL_V1='vp3_music_discovery_v1';

function vp3_music_discovery_hash_v1(mixed $value): string
{
    $sort=static function(mixed $v)use(&$sort):mixed{if(!is_array($v))return $v;if(!array_is_list($v))ksort($v,SORT_STRING);return array_map($sort,$v);};
    return hash('sha256',json_encode($sort($value),JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}

/** Recheck the original saved private reply without imposing listening-history
 * consent on an ordinary public music result or private saved playlist. */
function vp3_music_discovery_origin_message_v1(PDO $pdo,array $scope,int $id,?string $resultId=null): array
{
    require_once __DIR__.'/music-history-v1.php';
    $q=$pdo->prepare('SELECT m.id,m.conversation_id,m.user_id,m.role,m.context_json,c.user_id AS owner_user_id,c.user_agent_id
        FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id WHERE m.id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['role']!=='assistant'||($row['user_id']!==null&&(int)$row['user_id']!==$scope['owner_user_id'])
        ||(int)$row['owner_user_id']!==$scope['owner_user_id']||!vp3_music_history_private_context_v1($row['context_json']))throw new RuntimeException('The original private music reply is unavailable.',409);
    vp3_music_chat_scope_v1($pdo,$scope['user'],(int)($row['user_agent_id']??0),(int)$row['conversation_id']);
    $context=$row['context_json']===null||$row['context_json']===''?[]:vp3_music_chat_json_v1($row['context_json'],262144);
    $marker=$context['music_chat_v1']??$context['music_chat_followup_v1']??null;
    if($resultId!==null){
        $q=$pdo->prepare('SELECT agent_id,conversation_id,assistant_message_id,revision FROM music_chat_results_v1 WHERE result_id=? AND owner_user_id=?');
        $q->execute([$resultId,$scope['owner_user_id']]);$bound=$q->fetch(PDO::FETCH_ASSOC);
        if(!$bound||(int)$bound['assistant_message_id']!==$id||(int)$bound['conversation_id']!==(int)$row['conversation_id']
            ||(int)$bound['agent_id']!==(int)($row['user_agent_id']??0))throw new RuntimeException('The original music reply binding changed.',409);
        if($marker!==null){
            if(!is_array($marker)||($marker['result_id']??null)!==$resultId)throw new RuntimeException('The displayed music reply changed.',409);
            foreach(['revision'=>$bound['revision'],'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>(int)$bound['agent_id'],'conversation_id'=>(int)$bound['conversation_id']] as $key=>$expected)
                if(array_key_exists($key,$marker)&&$marker[$key]!==$expected)throw new RuntimeException('The displayed music reply scope changed.',409);
        }
    }
    if(isset($context['chat_user_message_id'])){
        $turn=$context['chat_user_message_id'];if(!is_int($turn)||$turn<1||$turn>=$id)throw new RuntimeException('The original music request changed.',409);
        $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
        $q->execute([$turn,(int)$row['conversation_id'],$scope['owner_user_id']]);$request=$q->fetch(PDO::FETCH_ASSOC);
        if(!$request||!vp3_music_history_private_context_v1($request['context_json']))throw new RuntimeException('The original private music request is unavailable.',409);
    }
    return $row;
}

/** Read only canonical locally verified provider metadata. No refresh callback. */
function vp3_music_discovery_video_v1(PDO $pdo,array $scope,?string $id,int $message,?string $child=null,?string $sourceKey=null): array
{
    if(!vp3_music_chat_youtube_allowed_v1($pdo,$scope))throw new RuntimeException('YouTube access changed.',403);
    if($child!==null){
        $saved=vp3_youtube_playlist_row_v1($pdo,$scope['owner_user_id'],vp3_music_chat_id_v1($child));
        if(!$saved||(int)$saved['cached_until']<=time()||(int)$saved['references_until']<=time())throw new RuntimeException('The saved provider details expired. Refresh the source playlist first.',409);
        $message=(int)$saved['source_message_id'];$payload=vp3_music_chat_json_v1($saved['videos_json']);$expires=(int)$saved['cached_until'];
    }else{
        $q=$pdo->prepare('SELECT payload_json,expires_at FROM agent_connection_youtube_results_v1 WHERE message_id=?');$q->execute([$message]);$saved=$q->fetch(PDO::FETCH_ASSOC);
        if(!$saved||(int)$saved['expires_at']<=time())throw new RuntimeException('The verified video details expired. Search again.',409);
        $cache=vp3_music_chat_json_v1($saved['payload_json']);$payload=$cache['videos']??[];$expires=min((int)$saved['expires_at'],(int)($cache['expires_at']??$saved['expires_at']));
    }
    if($expires<=time()||!is_array($payload))throw new RuntimeException('The verified video details are unavailable.',409);
    vp3_music_discovery_origin_message_v1($pdo,$scope,$message);
    foreach($payload as $raw){
        $videoId=is_array($raw)?($raw['video_id']??null):null;
        if(!is_string($videoId)||($id!==null?$videoId!==$id:($sourceKey===null||!hash_equals($sourceKey,hash('sha256',$videoId)))))continue;
        $video=vp3_music_chat_video_v1($raw,$videoId);
        $channel=$raw['channel_id']??null;
        if(!is_string($channel)||!preg_match('/\AUC[A-Za-z0-9_-]{22}\z/D',$channel))$channel=null;
        return ['source'=>'youtube','source_id'=>$videoId,'title'=>$video['title'],
            'artist'=>['kind'=>'youtube_channel','name'=>$video['channel_title']?:'YouTube channel','channel_id'=>$channel,
                'channel_url'=>$channel===null?null:'https://www.youtube.com/channel/'.$channel,
                'video_url'=>'https://www.youtube.com/watch?v='.$videoId,
                'reason'=>$channel===null?'This saved video does not include a verified channel identifier.':null],
            'fence'=>vp3_music_discovery_hash_v1([$message,$child,$expires,$raw])];
    }
    throw new RuntimeException('This video is no longer in the verified source.',409);
}

function vp3_music_discovery_selection_v1(PDO $pdo,array $user,int $agent,int $cid,array $selection): array
{
    require_once __DIR__.'/music-chat-library-v1.php';
    $scope=vp3_music_chat_scope_v1($pdo,$user,$agent,$cid);$kind=$selection['kind']??null;
    if(!in_array($kind,['result','playlist','session'],true))throw new RuntimeException('Choose one exact displayed music item.',422);
    vp3_music_discovery_fields_v1($selection,['kind',$kind.'_id','revision','index']);
    $id=vp3_music_chat_id_v1($selection[$kind.'_id']??null);$index=vp3_music_discovery_integer_v1($selection['index']??null);
    if($index>=($kind==='result'?25:100))throw new RuntimeException('Choose an exact displayed music item.',422);
    $revision=$selection['revision']??null;$ref=null;$message=0;$child=null;$sourceKey=null;$sourceFence=[];
    if($kind==='result'){
        if(!is_string($revision)||!preg_match('/\A[a-f0-9]{64}\z/D',$revision))throw new RuntimeException('Choose the displayed music result revision.',422);
        $row=vp3_music_chat_result_row_v1($pdo,$scope,$id);
        if($row['playlist_id']!==null||!hash_equals($row['revision'],$revision)||(int)$row['assistant_message_id']<1)throw new RuntimeException('The displayed music selection changed. Reopen it.',409);
        vp3_music_chat_history_selection_v1($pdo,$scope,$row);
        $refs=vp3_music_chat_json_v1($row['items_json']);$ref=$refs[$index]??null;$message=(int)$row['assistant_message_id'];
        vp3_music_discovery_origin_message_v1($pdo,$scope,$message,$id);$sourceFence=[$row['revision'],$row['items_json'],$message];
    }elseif($kind==='playlist'){
        vp3_music_discovery_integer_v1($revision,1);$row=vp3_music_chat_playlist_row_v1($pdo,$scope,$id);
        if((int)$row['revision']!==$revision)throw new RuntimeException('The displayed playlist changed. Reopen it.',409);
        $refs=vp3_music_chat_json_v1($row['items_json']);$ref=$refs[$index]??null;
        $q=$pdo->prepare('SELECT assistant_message_id,agent_id,conversation_id FROM music_chat_results_v1 WHERE result_id=? AND owner_user_id=?');
        $q->execute([$row['source_result_id'],$scope['owner_user_id']]);$origin=$q->fetch(PDO::FETCH_ASSOC);
        if(!$origin)throw new RuntimeException('The original playlist source is unavailable.',409);
        $message=(int)$origin['assistant_message_id'];vp3_music_discovery_origin_message_v1($pdo,$scope,$message,$row['source_result_id']);
        $child=is_array($ref)?($ref['youtube_playlist_id']??null):null;$sourceKey=is_array($ref)?($ref['source_key']??null):null;
        $sourceFence=[$row['revision'],$row['items_json'],$row['source_result_id'],$message];
    }else{
        vp3_music_discovery_integer_v1($revision,1);require_once __DIR__.'/music-session-v1.php';
        $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid);$row=vp3_music_session_row_v1($pdo,$scope);vp3_music_session_expected_v1($row,$id,$revision);
        $entries=$row?vp3_music_session_entries_v1($row):[];$entry=$entries[$index]??null;
        if(!$row||$row['status']!=='active'||!is_array($entry))throw new RuntimeException('The displayed listening session changed.',409);
        $sources=vp3_music_history_sources_v1($pdo,$scope);$current=vp3_music_session_item_v1($pdo,$scope,$sources,$entry);
        if(!$current)throw new RuntimeException('The listening session source is unavailable.',409);
        $ref=$current;$message=(int)$entry['origin_message_id'];$child=$entry['youtube_playlist_id']??null;$sourceKey=$entry['source_key'];
        $sourceFence=[$row['session_id'],(int)$row['revision'],$row['entries_json'],$entry['consent_at']];
    }
    if(!is_array($ref)||!in_array($ref['source']??null,['vp3','youtube'],true))throw new RuntimeException('Choose an exact displayed music item.',422);
    $artist=null;$catalogId=null;$reason=null;
    if($ref['source']==='youtube'){
        if($kind==='result'&&(int)($ref['expires_at']??0)<=time())throw new RuntimeException('The selected video expired. Search again.',409);
        $video=vp3_music_discovery_video_v1($pdo,$scope,is_string($ref['source_id']??null)?$ref['source_id']:null,$message,$child,is_string($sourceKey)?$sourceKey:null);
        $sourceId=$video['source_id'];$title=$video['title'];$artist=$video['artist'];$sourceFence[]=$video['fence'];$trackUrl=$artist['video_url'];
    }else{
        $sourceId=(string)($ref['source_id']??'');$native=vp3_music_chat_native_item_v1($pdo,$scope,$sourceId,$kind==='result'?($ref['native_revision']??null):null);
        if($native===null)throw new RuntimeException('The selected recording changed or is unavailable.',409);
        $title=$native['title'];$trackUrl=url('/track.php?id='.$sourceId);$sourceFence[]=$native['native_revision'];
        if(!vp3_music_discovery_profile_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable canonical music discovery.',503);
        $numeric=(int)$sourceId;
        $q=$pdo->prepare($numeric>=1000000000?'SELECT * FROM artist_catalog_tracks_v181 WHERE id=?':'SELECT * FROM artist_catalog_tracks_v181 WHERE source_track_id=? ORDER BY id LIMIT 2');
        $q->execute([$numeric>=1000000000?$numeric-1000000000:$numeric]);$matches=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($matches)===1){
            $candidate=$matches[0];
            if(!vp3_music_discovery_audience_v1($candidate,$scope['user']))throw new RuntimeException('The selected catalog recording is no longer published for this audience.',409);
            $metadata=music_song_metadata_v1_row($pdo,(int)$candidate['workspace_id'],(int)$candidate['id']);
            if($metadata!==null&&(!empty($metadata['archived_at'])||(int)($metadata['source_track_id']??0)!==(int)($candidate['source_track_id']??0)))throw new RuntimeException('The selected canonical recording changed or was archived.',409);
            $currentArtist=vp3_music_discovery_artist_v1($pdo,(int)$candidate['workspace_id'],$scope['user']);
            $recording=$currentArtist?vp3_music_discovery_recording_v1($pdo,$currentArtist,(int)$candidate['id'],$scope['user'],$scope):null;
            if($metadata!==null&&$currentArtist!==null&&($recording===null||!$recording['available']))throw new RuntimeException('The current canonical recording or its backing is unavailable.',409);
            if($recording!==null&&$recording['available']){
                $artist=$currentArtist;$catalogId=$recording['catalog_track_id'];
                $sourceFence[]=$recording;$metadata=music_song_metadata_v1_row($pdo,$artist['workspace_id'],$catalogId);
                $sourceFence[]=[$metadata['recording_id'],$metadata['revision'],$metadata['current_asset_id']];
            }
        }
        if($artist===null)$reason='This playable song has no currently available canonical artist profile. Its exact recording link remains available.';
    }
    $origin=['selection'=>$selection,'source'=>$ref['source'],'source_id'=>$sourceId,'title'=>$title,'catalog_track_id'=>$catalogId,'track_url'=>$trackUrl];
    return ['scope'=>$scope,'origin'=>$origin,'artist'=>$artist,'reason'=>$reason,'fence'=>vp3_music_discovery_hash_v1([$origin,$artist,$sourceFence])];
}

function vp3_music_discovery_research_cursor_v1(array $selected,?string $inner=null,?string $cursor=null): ?string
{
    $binding=vp3_music_discovery_hash_v1([$selected['scope']['owner_user_id'],$selected['scope']['agent_id'],$selected['scope']['conversation_id'],$selected['origin']['selection'],$selected['artist']]);
    if($cursor!==null){
        if(strlen($cursor)>4000||!preg_match('/\Amdc1\.([A-Za-z0-9_-]+)\z/D',$cursor,$match))throw new RuntimeException('This research page is unavailable. Start again.',422);
        $raw=base64_decode(strtr($match[1],'-_','+/'),true);$value=is_string($raw)?vp3_music_chat_json_v1($raw,3500):[];
        if(($value['binding']??null)!==$binding||!is_int($value['until']??null)||$value['until']<time()||!is_string($value['cursor']??null))throw new RuntimeException('This research page belongs to another selection or expired.',409);
        return $value['cursor'];
    }
    if($inner===null)return null;
    $body=rtrim(strtr(base64_encode(json_encode(['binding'=>$binding,'until'=>time()+3600,'cursor'=>$inner],JSON_THROW_ON_ERROR)),'+/','-_'),'=');
    // Continuations are addresses, never grants. Every result is reauthorized
    // by the canonical reader; browsing does not create a playback secret.
    return 'mdc1.'.$body;
}

function vp3_music_discovery_research_v1(PDO $pdo,array $selected,?string $cursor): array
{
    $artist=$selected['artist'];$scope=$selected['scope'];
    if(($artist['kind']??null)!=='vp3_artist')return ['items'=>[],'next_cursor'=>null,'has_more'=>false,'scanned'=>0,'reason'=>'Earlier research requires an exact canonical native artist identity.'];
    require_once __DIR__.'/agent-media-research-v1.php';
    if(!vp3_media_research_ready_v1($pdo)||!table_exists('agent_workflow_runs')||!table_exists('agent_workflow_actions'))return ['items'=>[],'next_cursor'=>null,'has_more'=>false,'scanned'=>0,'reason'=>'The research library is not available on this installation.'];
    $after=$cursor===null?null:vp3_music_discovery_research_cursor_v1($selected,null,$cursor);
    $page=vp3_media_research_list_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],'recent',$after,20);
    $items=[];$proofs=[];
    foreach($page['items'] as $entry){
        if($entry['kind']!=='artist')continue;
        try{$bound=vp3_media_research_capture_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],$entry['reference'],$entry['result_hash']);}
        catch(PDOException $error){throw $error;}catch(RuntimeException $error){if(in_array($error->getCode(),[403,404,409,410],true))continue;throw $error;}
        $proof=$bound['provenance'];
        if(($proof['family']??null)!=='native'||($proof['workspace_id']??null)!==$artist['workspace_id']||($proof['artist_user_id']??null)!==$artist['artist_user_id'])continue;
        $items[]=$entry;$proofs[]=$bound;
    }
    foreach($items as $i=>&$entry){$proof=$proofs[$i];$entry=vp3_media_research_read_bound_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],$proof['reference'],$proof['result_hash'],$proof['provenance']);}unset($entry);
    $next=vp3_music_discovery_research_cursor_v1($selected,$page['next_cursor']);
    return ['items'=>$items,'next_cursor'=>$next,'has_more'=>$next!==null,'scanned'=>count($page['items']),'_proofs'=>$proofs,
        'reason'=>$items?null:($next!==null?'No matching artist research appears in this segment. Earlier results are available.':'No currently available research is bound to this exact artist.')];
}

function vp3_music_discovery_action_v1(PDO $pdo,array $user,int $agent,int $cid,string $action,array $input): array
{
    $fields=match($action){'read'=>['selection','view','album_id','albums_after','tracks_after'],'research'=>['selection','cursor'],
        'play'=>['selection','catalog_track_id','native_revision','album_id'],'prompt'=>['selection'],default=>throw new RuntimeException('Choose a discovery action.',422)};
    vp3_music_discovery_fields_v1($input,$fields);if(!is_array($input['selection']??null))throw new RuntimeException('Choose the displayed music source.',422);
    $selected=vp3_music_discovery_selection_v1($pdo,$user,$agent,$cid,$input['selection']);$scope=$selected['scope'];$artist=$selected['artist'];$album=null;
    $out=['ok'=>true,'protocol'=>VP3_MUSIC_DISCOVERY_PROTOCOL_V1]+vp3_music_chat_scope_fields_v1($scope)+['checked_at'=>gmdate('c'),'origin'=>$selected['origin'],'artist'=>$artist];
    if($action==='read'){
        $view=array_key_exists('view',$input)?$input['view']:'artist';if(!in_array($view,['artist','album'],true))throw new RuntimeException('Choose artist or album discovery.',422);
        $albumId=array_key_exists('album_id',$input)?vp3_music_discovery_integer_v1($input['album_id'],1):null;
        $aa=vp3_music_discovery_integer_v1(array_key_exists('albums_after',$input)?$input['albums_after']:0);$ta=vp3_music_discovery_integer_v1(array_key_exists('tracks_after',$input)?$input['tracks_after']:0);
        if($view==='artist'&&$albumId!==null)throw new RuntimeException('An album selection requires album view.',422);
        $albums=vp3_music_discovery_empty_page_v1();$recordings=vp3_music_discovery_empty_page_v1();$recordingsCursor=null;$reason=$selected['reason'];
        if(($artist['kind']??null)==='vp3_artist'){
            if($view==='album'){
                if($albumId===null){$q=$pdo->prepare('SELECT album_id FROM artist_catalog_tracks_v181 WHERE id=? AND workspace_id=?');$q->execute([$selected['origin']['catalog_track_id'],$artist['workspace_id']]);$albumId=(int)$q->fetchColumn();}
                $album=vp3_music_discovery_album_v1($pdo,$artist,$albumId,$scope['user']);
                if($album===null)$reason='This song has no currently published album available to your account.';
            }
            $albums=vp3_music_discovery_page_v1($pdo,$artist,$scope['user'],'albums',$aa,null,$scope);
            if($view==='artist'||$album!==null)$recordings=vp3_music_discovery_page_v1($pdo,$artist,$scope['user'],'recordings',$ta,$view==='album'?$album['id']:null,$scope,$recordingsCursor);
        }elseif(($artist['kind']??null)==='youtube_channel')$reason=$view==='album'?'This verified YouTube result does not establish a native album.':$artist['reason'];
        $out+=['view'=>$view,'status'=>$artist!==null&&($view==='artist'||$album!==null)?'available':'unavailable','reason'=>$reason,
            'album'=>$album,'albums'=>$albums,'recordings'=>$recordings,'capabilities'=>['play'=>($artist['kind']??null)==='vp3_artist','ask'=>$artist!==null,'research'=>($artist['kind']??null)==='vp3_artist']];
    }elseif($action==='play'){
        if(($artist['kind']??null)!=='vp3_artist')throw new RuntimeException('Use the original source card to play this item.',409);
        $id=vp3_music_discovery_integer_v1($input['catalog_track_id']??null,1);$revision=$input['native_revision']??null;
        if(!is_string($revision)||!preg_match('/\A[a-f0-9]{64}\z/D',$revision))throw new RuntimeException('Choose the current displayed recording.',422);
        $recording=vp3_music_discovery_recording_v1($pdo,$artist,$id,$scope['user'],$scope);
        if(!$recording||!$recording['available']||!hash_equals($recording['native_revision'],$revision))throw new RuntimeException('This recording changed or is no longer available. Reopen it.',409);
        if(array_key_exists('album_id',$input)){$aid=vp3_music_discovery_integer_v1($input['album_id'],1);$album=vp3_music_discovery_album_v1($pdo,$artist,$aid,$scope['user']);if(!$album||($recording['album']['id']??null)!==$aid)throw new RuntimeException('This recording is no longer in the selected album.',409);}
        $out['item']=$recording;
    }elseif($action==='prompt'){
        $draft=null;$reason=$selected['reason'];
        if(($artist['kind']??null)==='vp3_artist')$draft='Research '.$artist['name'].' using this exact public artist profile as the identity source: '.$artist['profile_url'].'. Find recent releases, performances, upcoming shows and merchandise. Include dates and supporting sources, and state what you could not verify.';
        elseif(($artist['kind']??null)==='youtube_channel'){
            $source=$artist['channel_url']??$artist['video_url'];
            $draft='Explore the artist or channel behind this exact verified YouTube source: '.$source.'. Its saved channel title is '.$artist['name'].'. Verify the identity from the source before researching releases, performances, shows or merchandise. Include dates and supporting sources; state any identity or coverage gaps.';
        }
        $out+=['draft'=>$draft,'requires_send'=>true,'reason'=>$reason];
    }else{
        $cursor=$input['cursor']??null;if($cursor!==null&&(!is_string($cursor)||$cursor===''))throw new RuntimeException('Choose a valid research continuation.',422);
        $research=vp3_music_discovery_research_v1($pdo,$selected,$cursor);
        $researchProofs=$research['_proofs']??[];unset($research['_proofs']);$out+=$research;
    }
    // A later album, recording or research candidate may revoke an earlier one.
    // Resolve the exact source again and validate the complete page before return.
    $fresh=vp3_music_discovery_selection_v1($pdo,$user,$agent,$cid,$input['selection']);
    if(!hash_equals($fresh['fence'],$selected['fence']))throw new RuntimeException('The selected music source changed while loading. Reopen it.',409);
    $scope=$fresh['scope'];
    if($action==='read'&&($artist['kind']??null)==='vp3_artist'){
        vp3_music_discovery_verify_page_v1($pdo,$artist,$scope['user'],$out['albums'],'albums',$scope);
        vp3_music_discovery_verify_page_v1($pdo,$artist,$scope['user'],$out['recordings'],'recordings',$scope);
        if($recordingsCursor!==null&&vp3_music_discovery_album_cursor_v1($pdo,$artist,$album['id'],$ta)!==$recordingsCursor)throw new RuntimeException('Album order changed while loading. Open it again.',409);
        if($album!==null&&vp3_music_discovery_album_v1($pdo,$artist,$album['id'],$scope['user'])!==$album)throw new RuntimeException('This album changed while loading.',409);
    }
    if($action==='play'){
        $again=vp3_music_discovery_recording_v1($pdo,$artist,$out['item']['catalog_track_id'],$scope['user'],$scope);
        if($again!==$out['item'])throw new RuntimeException('The recording changed before playback.',409);
        $out['media_playback']=vp3_media_playback_action_v1($scope['user'],$agent,$cid,'play',['track_id'=>(int)$again['source_id'],'revision'=>$again['native_revision']]);
    }
    $last=vp3_music_discovery_selection_v1($pdo,$user,$agent,$cid,$input['selection']);
    if(!hash_equals($last['fence'],$selected['fence']))throw new RuntimeException('The selected music source changed while loading. Reopen it.',409);
    if($action==='research')foreach($researchProofs as $i=>$proof){
        // The later music-source reread may observe a grant or original Chat
        // changing. Do not disclose a research projection from before that read.
        $out['items'][$i]=vp3_media_research_read_bound_v1($pdo,$user,$agent,$cid,$proof['reference'],$proof['result_hash'],$proof['provenance']);
    }
    vp3_music_chat_scope_v1($pdo,$user,$agent,$cid);
    return $out;
}
