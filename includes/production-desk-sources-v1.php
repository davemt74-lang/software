<?php
declare(strict_types=1);
require_once __DIR__.'/production-desk-email-v1.php';
require_once __DIR__.'/music-catalog.php';

function vp3_desk_table_v1(PDO $pdo, string $table): bool
{
    if (!preg_match('/\A[a-z0-9_]+\z/D',$table)) throw new LogicException('Invalid native table.');
    try { $pdo->query('SELECT 1 FROM '.$table.' WHERE 1=0'); return true; } catch (PDOException) { return false; }
}
/** Native ownership is checked on every projection, not just when attaching. */
function vp3_desk_source_spec_v1(string $kind): ?array
{
    return match($kind) {
        'knowledge_folder'=>['artist_transcript_folders_v177','created_by_user_id','folder_name','', '/knowledge.php?folder='],
        'knowledge_item'=>['knowledge_items','created_by_user_id','title'," AND knowledge_scope='personal'",'/knowledge.php?edit='],
        'media'=>['user_media_assets','user_id','title','', '/media-library.php?asset='],
        'music'=>['tracks','owner_user_id','title','', '/track.php?id='],
        'playlist'=>['playlists','owner_user_id','title','', '/player.php?playlist='],
        'canvas'=>['vp3_coding_canvases_v1','owner_user_id','title',' AND chat_hidden=0', '/chat.php?canvas_id='],
        'task'=>['agent_memory_items','user_id','subject'," AND memory_type='task' AND is_active=1", '/chat.php?task='],
        'task_list'=>['agent_task_lists_v1','owner_user_id','name','', '/chat.php?task_list='],
        'contact'=>['crm_contacts','owner_user_id','name'," AND status<>'archived'", '/contacts.php?edit_cloud='],
        'scheduled_call'=>['user_calendar_events','owner_user_id','title'," AND source='user' AND source_reference LIKE 'operator-call-v1:%'", '/calendar-event.php?id='],
        'story'=>['vp3_production_stories_v1','owner_user_id','title','', '/productions.php?production='],
        default=>null
    };
}
function vp3_desk_knowledge_permission_v1(PDO $pdo, int $owner, bool $manage=false): void
{
    $u=vp3_desk_user_v1($pdo,$owner);
    if (!function_exists('personal_capability_has_v242')||!personal_capability_has_v242('personal_knowledge.'.($manage?'manage':'access'),$u,true))
        throw new RuntimeException('Knowledge access changed.',403);
}
function vp3_desk_youtube_v1(mixed $url): array
{
    if (!is_string($url)||strlen($url)>500||preg_match('/[\x00-\x20\x7f\\\\]/',$url)) throw new RuntimeException('Paste a YouTube video or playlist URL.',422);
    $p=parse_url($url);
    if (!$p||($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['port'])
        ||!in_array(strtolower($p['host']??''),['youtube.com','www.youtube.com','m.youtube.com','youtu.be'],true)) throw new RuntimeException('Use an HTTPS YouTube link.',422);
    parse_str($p['query']??'',$q);$video='';$playlist='';
    if (($p['host']??'')==='youtu.be') $video=ltrim($p['path']??'','/');
    elseif (preg_match('~\A/(?:shorts|embed)/([A-Za-z0-9_-]{11})\z~D',$p['path']??'',$m)) $video=$m[1];
    elseif (($p['path']??'')==='/watch') $video=$q['v']??'';
    elseif (($p['path']??'')!=='/playlist') throw new RuntimeException('Choose a YouTube video or playlist link.',422);
    $playlist=$q['list']??'';
    if (!is_string($video)||!is_string($playlist)||($video!==''&&!preg_match('/\A[A-Za-z0-9_-]{11}\z/D',$video))
        ||($playlist!==''&&!preg_match('/\A[A-Za-z0-9_-]{10,100}\z/D',$playlist))||($video===''&&$playlist==='')) throw new RuntimeException('Invalid YouTube video or playlist.',422);
    return ['video_id'=>$video,'playlist_id'=>$playlist];
}
/** Explicitly filing one's own Knowledge item uses the same ownership and
 * saved-Canvas guard as the main Knowledge move form. Cross-account sources
 * remain references on the shared desk; this never transfers a private file.
 */
function vp3_desk_place_knowledge_v1(PDO $pdo,array $s,array $n,?string $parent): void
{
    if ($n['kind']!=='knowledge_item'||(int)$n['source_owner_id']!==$s['actor']||$parent===null) return;
    $folder=vp3_desk_row_v1($pdo,$s,'nodes',$parent);
    if ($folder['kind']!=='knowledge_folder'||(int)$folder['source_owner_id']!==$s['actor']) return;
    vp3_desk_knowledge_permission_v1($pdo,$s['actor'],true);
    require_once __DIR__.'/coding-canvas-store-v1.php';
    $canonical=shared_folders_v161_get($pdo,['id'=>$s['actor']],(int)$folder['source_id']);
    $item=vp3_desk_source_row_v1($pdo,$n);
    if (!$canonical||!$item) throw new RuntimeException('Knowledge item or folder unavailable.',404);
    vp3_coding_canvas_assert_knowledge_editable_v1($pdo,$s['actor'],[(int)$n['source_id']]);
    vp3_desk_q_v1($pdo,"UPDATE knowledge_items SET folder_id=? WHERE id=? AND created_by_user_id=? AND knowledge_scope='personal'",[(int)$folder['source_id'],$n['source_id'],$s['actor']]);
}
function vp3_desk_source_row_v1(PDO $pdo, array $n): ?array
{
    $spec=vp3_desk_source_spec_v1($n['kind']);
    if (!$spec||!vp3_desk_table_v1($pdo,$spec[0])) return null;
    [$table,$owner,$title,$extra]=$spec;
    $r=vp3_desk_q_v1($pdo,"SELECT * FROM $table WHERE id=? AND $owner=?".$extra,[$n['source_id'],(int)$n['source_owner_id']])->fetch(PDO::FETCH_ASSOC);
    if ($r&&$n['kind']==='story'&&$r['production_id']!==$n['production_id']) return null;
    return $r?:null;
}
function vp3_desk_source_safe_v1(PDO $pdo, array $s, array $n): array
{
    try { return vp3_desk_source_v1($pdo,$s,$n); }
    catch (RuntimeException $e) {
        if ($e instanceof PDOException || !in_array((int)$e->getCode(),[401,403,404,409,503],true)) throw $e;
        return ['available'=>false,'reason'=>'source_permission_changed'];
    }
}
function vp3_desk_source_v1(PDO $pdo, array $s, array $n): array
{
    $kind=$n['kind'];$owner=(int)$n['source_owner_id'];$mine=$owner===$s['actor'];
    if ($owner>0) {
        if (isset($s['read_accounts'][$owner])) {
            if (!$s['read_accounts'][$owner]) return ['available'=>false,'reason'=>'source_permission_changed'];
        } else vp3_desk_user_v1($pdo,$owner);
    }
    if (!vp3_desk_contributor_v1($pdo,$s,$n)) return ['available'=>false,'reason'=>'contributor_unavailable'];
    if ($kind==='production_task') return vp3_desk_task_view_v1($pdo,$s,$n);
    if ($kind==='series') return ['available'=>true,'title'=>$n['title'],'summary'=>'Series','url'=>''];
    if ($kind==='youtube') {
        $p=json_decode($n['payload_json'],true,512,JSON_THROW_ON_ERROR);
        $url=$p['video_id']!==''?'https://www.youtube.com/watch?v='.rawurlencode($p['video_id']):'https://www.youtube.com/playlist';
        if ($p['playlist_id']!=='') $url.=($p['video_id']!==''?'&':'?').'list='.rawurlencode($p['playlist_id']);
        return ['available'=>true,'title'=>$p['video_id']!==''?'YouTube video':'YouTube playlist','summary'=>'YouTube reference · opens in YouTube','url'=>$url,'external'=>true];
    }
    if ($kind==='music') {
        if (!function_exists('get_track_by_id')||!ctype_digit($n['source_id'])) return ['available'=>false,'reason'=>'music_permission_required'];
        $r=get_track_by_id((int)$n['source_id']);$viewer=vp3_desk_user_v1($pdo,$s['actor']);
        if (!$r||!can_view_track($r,$viewer)) return ['available'=>false,'reason'=>'music_permission_required'];
        return ['available'=>true,'title'=>$r['title'],'summary'=>(string)($r['album']??'').' · '.(string)($r['duration']??''),'url'=>url('/track.php?id='.(int)$r['id'])];
    }
    if (in_array($kind,['email','email_filter'],true)) {
        if((int)$n['source_owner_id']!==(int)$s['production']['owner_user_id']||$kind==='email_filter'&&(int)$n['contributor_id']!==(int)$s['production']['owner_user_id'])return ['available'=>false,'reason'=>'production_owner_email_only'];
        $c=vp3_desk_email_grant_v1($pdo,$n);
        $out=['available'=>true,'title'=>$kind==='email_filter'?'Email filter':'Linked email','summary'=>'Gmail · read-only reference','url'=>''];
        if ($kind==='email') {
            $cached=vp3_desk_email_cached_v1($pdo,$n);
            if ($cached) $out+=['email'=>$cached];
            if ($cached) {$out['title']=$cached['subject']?:'Email';$out['summary']=$cached['from'];}
            if ($mine) $out['url']='https://mail.google.com/mail/u/?authuser='.rawurlencode($c['account_email']).'#all/'.rawurlencode($n['source_id']);
        }
        return $out;
    }
    if (in_array($kind,['knowledge_folder','knowledge_item','canvas'],true)) vp3_desk_knowledge_permission_v1($pdo,$owner);
    $r=vp3_desk_source_row_v1($pdo,$n);
    if (!$r) return ['available'=>false,'reason'=>'source_unavailable'];
    $spec=vp3_desk_source_spec_v1($kind);
    $out=['available'=>true,'title'=>(string)$r[$spec[2]],'summary'=>'Linked '.str_replace('_',' ',$kind),'url'=>$mine?url($spec[4].rawurlencode($kind==='story'?$n['production_id']:$n['source_id'])):''];
    if (in_array($kind,['task','task_list'],true)) $out['url']='';
    if ($mine&&$kind==='media') $out['url']=url('/media-library.php');
    if ($mine&&$kind==='playlist') $out['url']=url('/chat.php?view=player');
    if ($mine&&$kind==='canvas') {
        $params=['canvas_id'=>$n['source_id']];
        if ((int)($r['agent_id']??0)>0) $params['agent']=(int)$r['agent_id'];
        if ((int)($r['conversation_id']??0)>0) $params['conversation_id']=(int)$r['conversation_id'];
        $out['url']=url('/chat.php?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
    }
    if ($kind==='media') {
        $delivery=vp3_desk_video_row_v1($pdo,$n['id']);
        if ($delivery && !vp3_desk_video_source_matches_v1($delivery,$n,$r)) return ['available'=>false,'reason'=>'media_file_unavailable'];
        $payload=media_studio_asset_payload($r);
        if (!$payload['available']) return ['available'=>false,'reason'=>'media_file_unavailable'];
        if (!media_studio_mime_allowed((string)$r['media_type'],(string)$r['mime_type'])) return ['available'=>false,'reason'=>'unsupported_media'];
        $out+=['media_type'=>$r['media_type'],'mime'=>$r['mime_type'],'duration'=>(float)$r['duration_seconds'],'file_size'=>(int)$r['file_size'],
            'preview_url'=>url('/production-desk-media-v1.php?production='.$n['production_id'].'&node='.$n['id'])];
        // Existing native review remains the sole take/approval authority.
        if (function_exists('vp3_phone_media_review_row_v1')&&vp3_desk_table_v1($pdo,'vp3_phone_media_reviews_v1')) {
            $review=vp3_phone_media_review_row_v1($pdo,$owner,(int)$n['source_id']);
            if ($review) $out['review_state']=$review['state'];
        }
    } elseif ($kind==='contact') $out['summary']=(string)($r['phone']??'');
    elseif ($kind==='scheduled_call') {
        $zone=new DateTimeZone($r['timezone']);
        $when=(new DateTimeImmutable($r['start_at_utc'],new DateTimeZone('UTC')))->setTimezone($zone);
        $out['summary']=$when->format('D, M j, Y g:i A T').' · '.$r['status'].' · '.$r['recurrence'];
        $out['scheduled_at']=$when->format(DATE_ATOM);$out['timezone']=$zone->getName();
        $out['execution_enabled']=false; // Attaching a call never dispatches it.
    } elseif ($kind==='story') {
        $out['summary']=mb_substr((string)$r['brief'],0,600);
        $tasks=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_production_tasks_v1 WHERE production_id=? AND story_id=? AND owner_user_id=?',[$n['production_id'],$n['source_id'],$owner])->fetchAll(PDO::FETCH_ASSOC);
        $views=array_map(static fn($t)=>vp3_production_task_view_v1($pdo,$owner,$t),$tasks);
        $unassigned=vp3_story_unassigned_v5($pdo,$owner,$n['production_id'],$n['source_id']);
        $out['progress']=vp3_production_progress_v1($views,$unassigned[$n['source_id']]??0);
    }
    return $out;
}
/** Bounded explicit previews. No untrusted HTML, Canvas execution or source mutation. */
function vp3_desk_source_detail_v1(PDO $pdo, array $s, array $n, mixed $after=''): array
{
    $source=vp3_desk_source_safe_v1($pdo,$s,$n);
    if (!$source['available']) throw new RuntimeException('Source permission or content is unavailable.',404);
    if (!is_string($after)||($after!==''&&!preg_match('/\A[0-9]{1,18}\z/D',$after))) throw new RuntimeException('Invalid source cursor.',422);
    $kind=$n['kind'];$owner=(int)$n['source_owner_id'];$ref=$n['source_id'];$items=[];$more=false;$next='';
    if ($kind==='knowledge_folder'&&vp3_desk_table_v1($pdo,'knowledge_items')) {
        $rows=vp3_desk_q_v1($pdo,"SELECT id,title,description,content_text,file_type FROM knowledge_items WHERE created_by_user_id=? AND knowledge_scope='personal' AND folder_id=? AND id>? ORDER BY id LIMIT 31",[$owner,$ref,$after?:0])->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>30;
        foreach (array_slice($rows,0,30) as $r) $items[]=['id'=>(string)$r['id'],'title'=>$r['title'],'text'=>mb_substr($r['content_text']?:$r['description'],0,10000),'type'=>$r['file_type']];
    } elseif ($kind==='knowledge_item') {
        $r=vp3_desk_source_row_v1($pdo,$n);$items[]=['id'=>$ref,'title'=>$r['title'],'text'=>mb_substr($r['content_text']?:$r['description'],0,20000),'type'=>$r['file_type']];
    } elseif ($kind==='task') {
        $r=vp3_desk_source_row_v1($pdo,$n);$items[]=['id'=>$ref,'title'=>$r['subject'],'text'=>mb_substr($r['memory_text'],0,10000)];
    } elseif ($kind==='task_list'&&vp3_desk_table_v1($pdo,'agent_task_list_items_v1')) {
        $rows=vp3_desk_q_v1($pdo,"SELECT t.id,t.subject,t.memory_text FROM agent_task_list_items_v1 li JOIN agent_memory_items t ON t.id=li.task_id AND t.user_id=? AND t.is_active=1 WHERE li.list_id=? AND t.id>? ORDER BY t.id LIMIT 31",[$owner,$ref,$after?:0])->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>30;
        foreach (array_slice($rows,0,30) as $r) $items[]=['id'=>(string)$r['id'],'title'=>$r['subject'],'text'=>mb_substr($r['memory_text'],0,2000)];
    } elseif ($kind==='playlist'&&vp3_desk_table_v1($pdo,'playlist_tracks')) {
        $rows=music_catalog_playlist_tracks($pdo,(int)$ref,vp3_desk_user_v1($pdo,$s['actor']));
        $offset=(int)($after?:0);$more=count($rows)>$offset+30;
        foreach (array_slice($rows,$offset,30) as $r) $items[]=['id'=>(string)$r['id'],'title'=>$r['title'],'url'=>url('/track.php?id='.(int)$r['id']),'text'=>''];
        return ['items'=>$items,'next'=>$more?(string)($offset+30):'','source'=>$source];
    }
    if ($more&&$items) $next=end($items)['id'];
    return ['items'=>$items,'next'=>$next,'source'=>$source];
}
function vp3_desk_choices_v1(PDO $pdo, array $s, array $input): array
{
    $kind=$input['kind']??'';
    if (!in_array($kind,VP3_DESK_KINDS_V1,true)) throw new RuntimeException('Choose a source type.',422);
    $search=vp3_production_text_v1($input['search']??'',120);
    $after=$input['after']??'';
    if (!is_string($after)||($after!==''&&!preg_match('/\A[A-Za-z0-9-]{1,64}\z/D',$after))) throw new RuntimeException('Invalid source cursor.',422);
    if (in_array($kind,['email','email_filter'],true)) {
        vp3_desk_email_owner_v1($s);
        if (!vp3_desk_table_v1($pdo,'agent_connections_v1')) return ['ok'=>true,'items'=>[],'next'=>''];
        $connections=vp3_desk_q_v1($pdo,"SELECT id,account_email AS title FROM agent_connections_v1 WHERE owner_user_id=? AND provider='gmail' AND status='connected' AND read_enabled=1 ORDER BY id",[$s['actor']])->fetchAll(PDO::FETCH_ASSOC);
        return ['ok'=>true,'items'=>$connections,'next'=>''];
    }
    $spec=vp3_desk_source_spec_v1($kind);
    if (!$spec||!vp3_desk_table_v1($pdo,$spec[0])) return ['ok'=>true,'items'=>[],'next'=>''];
    if (in_array($kind,['knowledge_folder','knowledge_item'],true)) vp3_desk_knowledge_permission_v1($pdo,$s['actor']);
    [$table,$owner,$title,$extra]=$spec;
    if ($kind==='music') {
        if (!function_exists('get_tracks')) throw new RuntimeException('The native music catalog is unavailable.',503);
        $viewer=vp3_desk_user_v1($pdo,$s['actor']);$rows=array_values(array_filter(get_tracks(),static fn($r)=>
            (int)$r['id']>(int)($after?:0)&&can_view_track($r,$viewer)&&($search===''||mb_stripos($r['title'],$search)!==false)));
        usort($rows,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);
        $more=count($rows)>30;$page=array_slice($rows,0,30);$items=[];
        foreach ($page as $r) $items[]=['id'=>(string)$r['id'],'title'=>$r['title']];
        return ['ok'=>true,'items'=>$items,'next'=>$more?(string)end($page)['id']:''];
    }
    $args=[$s['actor'],$after===''?'0':$after,'%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%'];
    if ($kind==='story') {$extra.=' AND production_id=?';$args[]=$s['production']['id'];}
    $rows=vp3_desk_q_v1($pdo,"SELECT id,$title AS title FROM $table WHERE $owner=? AND id>? AND $title LIKE ? ESCAPE '!'".$extra.' ORDER BY id LIMIT 31',$args)->fetchAll(PDO::FETCH_ASSOC);
    $more=count($rows)>30;$rows=array_slice($rows,0,30);
    return ['ok'=>true,'items'=>$rows,'next'=>$more?(string)end($rows)['id']:''];
}
