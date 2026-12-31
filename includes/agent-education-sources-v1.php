<?php
declare(strict_types=1);

require_once __DIR__.'/agent-discovery-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';

/** Each existing specialist can teach without granting access to its private records. */
function vp3_education_tracks_v1(): array
{
    return [
        'education'=>['Build a learning path','Choose one useful skill, teach a worked example, then ask for a prediction.'],
        'production'=>['Storyboarding','Compare two shot sequences for clarity, continuity and production time.'],
        'tasks'=>['Breaking down a project','Turn an outcome into verifiable steps and compare ways to order them.'],
        'planning'=>['Planning with buffers','Calculate a realistic schedule from durations and uncertainty.'],
        'research'=>['Evaluating a source','Compare primary evidence with commentary and identify a claim worth checking.'],
        'brainstorm'=>['Creative alternatives','Prototype two unusual solutions. Change one constraint and compare their tradeoffs.'],
        'curiosity'=>['Discover a new angle','Try an unexpected visual or interactive analogy. Leave room for a different direction.'],
        'profile'=>['Writing an introduction','Compare a concrete, audience-specific introduction with a general one.'],
        'media'=>['Music and video','Use timing, editing, arrangement or an authorized video as a worked example. Suggest an experiment to try after watching.'],
        'gmail'=>['A clearer email','Use invented messages to compare subject lines, direct requests and follow-ups.'],
        'github'=>['Reading a change','Explain a small illustrative change, its tradeoffs and a useful regression test.'],
        'coding'=>['Programming with inputs','Build a small formula and make it easy to reason about boundary cases.'],
        'app-suggestions'=>['Choosing a tool','Compare ways to accomplish the same task, accounting for setup, effort and reuse.'],
        'transcripts'=>['Learn from a conversation','Identify one concept or open question. Teach a transferable idea with an example without copying any conversation.'],
        'video'=>['Editing a sequence','Compare cuts, pacing and transitions using a short example timeline.'],
        'image-generator'=>['Composition and contrast','Illustrate a specific design principle with original shapes and contrasting choices.'],
        'annotation'=>['Reading critically','Choose what to highlight in an invented passage and explain how to separate fact from interpretation.'],
        'canvas'=>['Prototyping a tool','Build an interactive model and compare two interface or input choices.'],
        'mission'=>['Setting checkpoints','Define what evidence would demonstrate progress, then choose a useful next milestone.'],
        'connected-sites'=>['Interpreting site activity','Model a small illustrative funnel and distinguish a visit from an outcome.'],
        'advertising'=>['Comparing ad creative','Use fictional figures to compare two ads. No pitches, tracking, endorsements or budget changes.'],
        'marketing'=>['Testing an audience hypothesis','Design a comparison with one changed variable and one measurable outcome.'],
        'hardware'=>['Testing a prototype','Compare a 3D schematic, simulated check, device report and real bench test. Explain what each can establish using a sample audio kit.'],
        'commerce'=>['Product setup and use','Distinguish an owner listing, a confirmed purchase and a saved offer. For a purchase teach a safe first-use or feature comparison. Do not invent specifications. Never promote a seller.'],
        'eyes'=>['Visual observation','Illustrate framing and lighting with abstract shapes. Do not identify a person.'],
        'location'=>['Planning a route','Use fictional destinations to compare distance, time and detours.'],
        'operator'=>['Handling a call','Role-play a fictional callback, demonstrate clarification and agree on a next step.'],
        'development'=>['Reviewing a release','Compare test evidence and practice interpreting a deployment result.']
    ];
}

function vp3_education_catalog_v1(PDO $pdo,array $user): array
{
    $states=[];
    if(vp3_specialist_management_rollout_v1($pdo)!==null){
        $states=array_column(vp3_specialist_management_state_v1($pdo,$user)['specialists'],null,'id');
    }
    $out=[];
    foreach(vp3_education_tracks_v1() as $id=>[$example,$instruction]){
        $def=vp3_specialist_catalog_v1()[$id]??null;
        if(!$def||($def['admin_only']&&!vp3_specialist_management_internal_admin_v1($user)))continue;
        $item=$states[$id]??vp3_specialist_runtime_access_v1($pdo,$user,$id);
        if(!$item['allowed'])continue;
        $out[$id]=['id'=>$id,'name'=>$item['display_name']?:$def['label'],'example'=>$example,
            'automatic'=>$item['activity_mode']==='proactive'];
    }
    return $out;
}

/** Opaque keys are re-derived from the current source, never taken as authority. */
function vp3_education_pick_v1(string $family,string $ref,string $revision,string $type,string $title,string $summary='',array $resource=[]): array
{
    return ['family'=>$family,'key'=>hash('sha256',json_encode([$family,$ref,$revision],JSON_THROW_ON_ERROR)),
        'type'=>$type,'title'=>mb_substr(trim($title),0,130),'summary'=>mb_substr(trim($summary),0,320),'resource'=>$resource];
}

function vp3_education_recordings_v1(PDO $pdo,array $user,array $binding,bool $background=false): array
{
    require_once __DIR__.'/agent-initiative-transcripts-v1.php';
    require_once __DIR__.'/agent-initiative-tools-v1.php';
    $scope=vp3_initiative_tools_scope_v1($pdo,$user,$binding);
    return vp3_education_transcript_picks_v1($pdo,$scope,$binding,$background);
}

function vp3_education_transcript_picks_v1(PDO $pdo,array $scope,array $binding,bool $background=false): array
{
    $scope=vp3_initiative_transcript_capabilities_scope_v1($pdo,$scope,$binding);
    $catalog=vp3_transcript_catalog_v1($pdo,$scope['user'],$scope['principal'],forInference:$background);
    $items=[];
    $sessions=$catalog['sessions'];
    if($background)usort($sessions,static fn($a,$b)=>strcmp($b['last_activity_at']??'',$a['last_activity_at']??''));
    foreach(array_slice($sessions,0,$background?3:5) as $row){
        $id=(int)$row['id'];
        try{$snap=vp3_initiative_transcript_capabilities_snapshot_v1($pdo,$scope,$id);}
        catch(RuntimeException $e){if(in_array($e->getCode(),[403,404,409],true))continue;throw $e;}
        if($background){
            $meta=json_decode((string)($snap['session']['metadata_json']??'{}'),true);
            if(!is_array($meta)||($meta['source']??'')==='phone_call_v1'||isset($meta['phone_recording_v1']))continue;
        }
        $candidates=[];
        foreach(array_slice($snap['map']['pages'],0,20) as $page){
            foreach($page['segments'] as $seg){
                $text=trim(preg_replace('/\s+/u',' ',(string)$seg['transcript_text'])??'');
                if(mb_strlen($text)<12)continue;
                $question=preg_match('/[?？]|\b(how|why|explain|learn|teach|understand|wonder)\b/iu',$text);
                if($background&&!$question)continue;
                $candidates[]=['question'=>$question,'text'=>$text,'ms'=>(int)$seg['started_ms'],'id'=>(int)$seg['id'],'page'=>(int)$page['page_number']];
                if(count($candidates)===90)break 2;
            }
        }
        usort($candidates,static fn($a,$b)=>$b['question']<=>$a['question']?:$a['ms']<=>$b['ms']);
        foreach(array_slice($candidates,0,$background?1:2) as $c){
            $at=artist_listening_v172_time($c['ms']);
            $items[]=vp3_education_pick_v1('transcripts','recording:'.$id.':'.$c['id'],$snap['revision'],
                $c['question']?'Conversation question':'Transcript excerpt',$snap['session']['title'].' · '.$at,
                $c['text'],['kind'=>'transcript','label'=>'Page '.$c['page'].' · '.$at,
                    'url'=>url('/artist-listening.php?session='.$id.'&page='.$c['page'])]);
        }
    }
    return $items;
}

function vp3_education_videos_v1(PDO $pdo,array $user,array $binding): array
{
    require_once __DIR__.'/agent-connection-youtube-owner-history-v1.php';
    if(!function_exists('agent_connection_youtube_enabled_v1'))require_once __DIR__.'/agent-connection-youtube-v1.php';
    $aid=vp3_initiative_binding_agent_v1($binding);$cid=(int)$binding['conversation_id'];
    $activity=vp3_youtube_owner_activity_v1($pdo,$user,$aid,$cid);
    if($activity['status']!=='ready')throw new RuntimeException('YouTube history unavailable.',403);
    $items=[];
    foreach(['plays','searches'] as $lane){
        foreach($activity[$lane] as $record){
            if((int)$record['source_agent_id']!==$aid||(int)$record['conversation_id']!==$cid||$record['expires_at']<=time())continue;
            foreach($lane==='plays'?[$record]:($record['results']['videos']??[]) as $meta){
                $video=vp3_youtube_owner_history_video_v1($meta);
                if(!$video||isset($items[$video['video_id']]))continue;
                $mid=(int)$record['message_id'];$vid=$video['video_id'];
                $resource=['kind'=>'youtube','label'=>'Watch in Chat','source_message_id'=>$mid,
                    'videos'=>[$video],'expires_at'=>(int)$record['expires_at'],'query'=>'Watch and practice'];
                if(isset($record['playlist_id']))$resource['playlist_id']=$record['playlist_id'];
                $items[$vid]=vp3_education_pick_v1('media','youtube:'.$mid.':'.$vid,
                    hash('sha256',json_encode([$video,$record['expires_at']],JSON_THROW_ON_ERROR)),
                    $lane==='plays'?'YouTube · played':'YouTube · search result',$video['title'],
                    $video['public_context']['description']??$video['channel_title'],$resource);
                if(count($items)>=8)break 2;
            }
        }
    }
    return array_values($items);
}

/** An Inbox save, a click and consideration are not proof of a purchase. No order details leave this adapter. */
function vp3_education_purchases_v1(PDO $pdo,array $user): array
{
    foreach(['vp3_ad_offers','vp3_ad_placements','vp3_ad_holds','vp3_ad_events'] as $table)if(!table_exists($table))return [];
    if(!has_permission('account.access',$user))return [];
    $refund=table_exists('vp3_aff_orders')?'AND NOT EXISTS (SELECT 1 FROM vp3_aff_orders a WHERE a.placement=o.placement GROUP BY a.placement HAVING SUM(a.eligible-a.returned)<=0)':'';
    $q=$pdo->prepare("SELECT o.placement,o.product_name,o.brand_name,o.saved_at FROM vp3_ad_offers o
        JOIN vp3_ad_placements p ON p.id=o.placement AND p.shopper=o.shopper
        WHERE o.shopper=? AND o.saved_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=p.campaign)
        AND EXISTS (SELECT 1 FROM vp3_ad_events e WHERE e.placement=o.placement AND e.kind='purchase')
        $refund ORDER BY o.saved_at DESC,o.placement LIMIT 6");
    $q->execute([(int)$user['id']]);$items=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $p){
        $items[]=vp3_education_pick_v1('commerce','purchase:'.$p['placement'],hash('sha256',json_encode($p,JSON_THROW_ON_ERROR)),
            'Recorded purchase · sponsored source',$p['product_name'],$p['brand_name']);
    }
    return $items;
}

function vp3_education_activity_picks_v1(array $evidence,array $binding,array $allowed): array
{
    $out=[];$seen=[];
    foreach($evidence as $ref=>$s){
        if(empty($s['revision'])||empty($s['title'])||!empty($s['private_summary_only'])||!empty($s['public_evidence_untrusted']))continue;
        $kind=$s['kind']??'';
        if($kind==='chat_history'&&$ref==='chat-history:'.$binding['conversation_id'])$family='education';
        elseif($kind==='chat_history')continue;
        else $family=vp3_initiative_source_specialist_v1($s);
        if(!$family||!isset($allowed[$family])||in_array($family,['gmail','eyes','location','operator','transcripts','profile','curiosity','fitness'],true)
            ||str_ends_with($kind,'readiness')||in_array($kind,['creative_starter','order','reward','screen_followup','email_capture_finding','email_canvas_opportunity'],true)
            ||($seen[$family]??0)>=2)continue;
        $seen[$family]=($seen[$family]??0)+1;
        $type=match($kind){'chat_history'=>'Recent owner Chat','product_content'=>'Your catalog listing','song_history'=>'Listening activity',
            default=>$allowed[$family]['name'].' activity'};
        $out[]=vp3_education_pick_v1($family,$ref,$s['revision'],$type,$s['title'],$kind==='chat_history'?($s['detail']??''):'');
    }
    return $out;
}

/** Read only when the owner asks. Each optional connector fails independently. */
function vp3_education_sources_v1(PDO $pdo,array $user,array $binding,array $allowed,?string $only=null,?string $find=null): array
{
    $rows=[];$status=[];
    foreach(['transcripts'=>'vp3_education_recordings_v1','media'=>'vp3_education_videos_v1','commerce'=>'vp3_education_purchases_v1'] as $id=>$fn){
        if(!isset($allowed[$id])||($only!==null&&$id!==$only))continue;
        try{$list=$fn($pdo,$user,$binding);array_push($rows,...$list);$status[$id]=$list?'ready':'empty';}
        catch(Throwable $e){$status[$id]=$e->getCode()===403?'restricted':'unavailable';}
    }
    // A direct recording, video or purchase lookup does not need an unrelated activity scan.
    if($only==='transcripts'||($find!==null&&in_array($find,array_column($rows,'key'),true)))return ['sources'=>$rows,'coverage'=>$status];
    try{
        $coverage=[];
        $evidence=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],$coverage,null,
            vp3_initiative_binding_agent_v1($binding),false);
        $picks=vp3_education_activity_picks_v1($evidence,$binding,$only===null?$allowed:array_intersect_key($allowed,[$only=>1]));
        array_push($rows,...$picks);$status['activity']=$picks?'ready':'empty';
    }catch(Throwable){$status['activity']='unavailable';}
    return ['sources'=>$rows,'coverage'=>$status];
}

function vp3_education_source_v1(PDO $pdo,array $user,array $binding,string $family,string $key): ?array
{
    if(!isset(vp3_education_tracks_v1()[$family])||!preg_match('/^[a-f0-9]{64}$/D',$key))return null;
    $current=vp3_specialist_runtime_access_v1($pdo,$user,$family);
    if(!$current['allowed']||(!empty($current['admin_only'])&&!vp3_specialist_management_internal_admin_v1($user)))return null;
    foreach(vp3_education_sources_v1($pdo,$user,$binding,[$family=>['name'=>$current['display_name']]],$family,$key)['sources'] as $pick){
        if(hash_equals($pick['key'],$key))return $pick;
    }
    return null;
}
