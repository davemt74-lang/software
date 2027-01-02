<?php
declare(strict_types=1);
require_once __DIR__.'/vp3-builder-core.php';

/** VP3-only host adapter. No catalog writes, streaming grants, or network lookup. */
function vp3b_music_rows(PDO $pdo, string $sql, array $args): array
{
    $q=$pdo->prepare($sql);
    $q->execute($args);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3b_music_authorized(PDO $pdo, int $wid, int $uid, int $owner, bool $publish): bool
{
    if ($uid<1 || $wid<1 || $owner<1 || ($publish && $owner!==$uid)
        || (int)(current_user()['id']??0)!==$uid
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)) return false;
    $user=vp3b_music_rows($pdo,'SELECT * FROM users WHERE id=? AND is_active=1',[$uid])[0]??null;
    return $user && has_permission('account.access',$user)
        && music_workspace_resources_v330_workspace_owner_id($pdo,$wid)===$owner
        && music_workspace_resources_v330_workspace_enabled($pdo,$wid)
        && music_workspace_resources_v330_member_role($pdo,$wid,$uid)===($uid===$owner?'owner':'manager')
        && music_workspace_resources_v330_can_manage($pdo,$wid,'tracks',$user);
}

function vp3b_music_context(bool $api): array
{
    vp3b_private_headers();
    try {
        $user=current_user();
        vp3b_require($user!==null,'Sign in to VP3.',401);
        $pdo=db();
        vp3b_require($pdo && music_workspace_resources_v330_schema_ready($pdo)
            && music_song_metadata_v1_schema_ready($pdo),'Music Workspace is unavailable.',503);
        $params=[];
        foreach (explode('&',$_SERVER['QUERY_STRING']??'') as $part) {
            $key=urldecode(explode('=',$part,2)[0]);
            $params[explode('[',$key,2)[0]][]=$key;
        }
        $raw=$_GET['workspace']??null;
        $default=!$api && !isset($params['workspace']);
        vp3b_require($default || (($params['workspace']??[])===['workspace']
            && is_string($raw) && preg_match('/^[1-9][0-9]{0,9}$/D',$raw) && (int)$raw<=2147483647),
            'Choose one exact Music Workspace.',422);
        // Explicit API requests may not switch the session's active workspace.
        $workspace=$default ? music_workspace_resources_v330_resolve_active($pdo,$user)
            : music_workspace_resources_v330_workspace($pdo,(int)$raw);
        $wid=(int)($workspace['id']??0);
        $owner=(int)($workspace['artist_user_id']??0);
        $uid=(int)$user['id'];
        $authorized=static fn(bool $publish):bool=>vp3b_music_authorized($pdo,$wid,$uid,$owner,$publish);
        vp3b_require($authorized(false),'Your role cannot edit editions in this workspace.',403);
        $release=$_GET['release']??'';
        $title='';
        if (isset($params['release'])) {
            vp3b_require($params['release']===['release'] && is_string($release)
                && preg_match('/^(album|release)-([1-9][0-9]{0,9})$/D',$release,$m),
                'Choose an album or release from this workspace.',422);
            $table=$m[1]==='album'?'artist_catalog_albums_v181':'release_plans';
            $rows=vp3b_music_rows($pdo,"SELECT title FROM $table WHERE workspace_id=? AND id=?",[$wid,$m[2]]);
            vp3b_require(count($rows)===1,'This album or release is unavailable.',404);
            $title=(string)$rows[0]['title'];
        }
        $token=csrf_token();
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        return [
            'brand'=>'vp3','scope'=>"artist:$owner:workspace:$wid",'actor'=>(string)$uid,
            'authority'=>"vp3:artist:$owner:workspace:$wid",'authorized'=>$authorized,'publish'=>$owner===$uid,
            'workspaceId'=>$wid,'title'=>(string)$workspace['workspace_name'],'releaseTitle'=>$title,
            'back'=>url('/music-workspace.php?workspace='.$wid),
            'endpoint'=>url('/api/vp3-builder.php?workspace='.$wid.($release!==''?'&release='.$release:'')),
            'csrf'=>$token,
            'library'=>static fn():array=>vp3b_music_library($pdo,$wid,$owner,$release),
            'releaseLibrary'=>static fn(string $key):array=>vp3b_music_library($pdo,$wid,$owner,$key),
            'resolve'=>static fn(string $id):array=>vp3b_music_resolve($pdo,$wid,$owner,$id),
            'hostedPin'=>static fn(string $id,string $object):array=>vp3b_music_resolve($pdo,$wid,$owner,$id,$object),
        ];
    } catch (Throwable $error) {
        $public=$error instanceof Vp3BuilderProblem;
        http_response_code($public && $error->getCode()>=400 && $error->getCode()<=599 ? $error->getCode() : 503);
        $message=$public ? $error->getMessage() : 'VP3 Builder is unavailable. Try again later.';
        if ($api) {
            header('Content-Type: application/json');
            exit(json_encode(['ok'=>false,'error'=>$message]));
        }
        header('Content-Type: text/plain; charset=utf-8');
        exit($message);
    }
}

/** Only canonical music directory entries, never a URL, symlink or relative escape. */
function vp3b_music_local(string $stored, string $prefix): ?string
{
    if (!str_starts_with($stored,$prefix) || preg_match('~[\x00-\x1f\\\\]|(?:^|/)\.{1,2}(?:/|$)~',$stored)) return null;
    $root=realpath(STONEFELLOW_ROOT);
    if (!$root) return null;
    $file=$root.$stored;
    clearstatcache(true,$file);
    return realpath($file)===$file && is_file($file) && is_readable($file) && filesize($file)>0 ? $file : null;
}

/** Match metadata, workspace owner, backing track and exact asset. A previous take
 * stays distinct from the current master. No fallback to the Player audio URL. */
function vp3b_music_inventory(PDO $pdo, int $wid, int $owner, ?string $id=null): array
{
    $params=[$owner,$wid];
    $where='';
    if ($id!==null) {
        if (preg_match('/^track-([1-9][0-9]{0,18})$/D',$id,$m)) {
            $where=' AND c.id=? AND a.asset_id=r.current_asset_id';
        } elseif (preg_match('/^take-([0-9a-f-]{36})$/D',$id,$m)) {
            $where=' AND a.asset_id=? AND a.asset_id<>r.current_asset_id';
        } else {
            throw new Vp3BuilderProblem('Choose a local recording.',422);
        }
        $params[]=$m[1];
    }
    $provider=table_exists('music_provider_publications_v1') ?
        'EXISTS (SELECT 1 FROM music_provider_publications_v1 p WHERE p.workspace_id=r.workspace_id
         AND (p.asset_id=a.asset_id OR p.audio_sha256=a.sha256))' : '0';
    return vp3b_music_rows($pdo,"SELECT c.id,c.title,c.album,c.album_id,c.track_number,c.audio_path,
        c.source_track_id,t.audio_path AS backing_path,al.title AS album_title,
        r.recording_id,r.revision,r.archived_at,r.current_asset_id,
        a.asset_id,a.stored_path,a.sha256,a.byte_size,a.created_at,$provider AS hosted
        FROM artist_catalog_tracks_v181 c
        JOIN tracks t ON t.id=c.source_track_id AND t.workspace_id=c.workspace_id AND t.owner_user_id=?
        JOIN music_recordings_v1 r ON r.workspace_id=c.workspace_id AND r.catalog_track_id=c.id AND r.source_track_id=t.id
        JOIN music_assets_v1 a ON a.workspace_id=r.workspace_id AND a.recording_id=r.recording_id
        LEFT JOIN artist_catalog_albums_v181 al ON al.id=c.album_id AND al.workspace_id=c.workspace_id
        WHERE c.workspace_id=? $where
        ORDER BY c.album_id,c.track_number,c.id,(a.asset_id=r.current_asset_id) DESC,a.created_at DESC,a.asset_id",$params);
}

function vp3b_music_master(array $row, int $wid): ?string
{
    $stored=(string)$row['stored_path'];
    if ($row['hosted'] || !$row['current_asset_id'] || $row['audio_path']!==$row['backing_path']
        || ($row['asset_id']===$row['current_asset_id'] && $row['audio_path']!==$stored)
        || !preg_match('/^[0-9a-f]{64}$/D',(string)$row['sha256'])
        || !preg_match('/\.(mp3|wav)$/iD',$stored)) return null;
    $file=vp3b_music_local($stored,"/uploads/artist-music/$wid/");
    if (!$file || filesize($file)!==(int)$row['byte_size']) return null;
    if (artist_music_v185_protected_file($file)) return null;
    return $file;
}

function vp3b_music_library(PDO $pdo, int $wid, int $owner, string $release): array
{
    $items=[];
    $selected=[];
    $album=str_starts_with($release,'album-');
    if ($release!=='') {
        vp3b_require(preg_match('/^(album|release)-([1-9][0-9]{0,9})$/D',$release,$match),
            'Choose a release in this workspace.',409);
        $releaseId=$match[2];
        $table=$album?'artist_catalog_albums_v181':'release_plans';
        vp3b_require(vp3b_music_rows($pdo,"SELECT id FROM $table WHERE workspace_id=? AND id=?",[$wid,$releaseId]),
            'This album or release plan is unavailable.',409);
    }
    if ($album) {
        $selected=array_column(vp3b_music_rows($pdo,'SELECT id FROM artist_catalog_tracks_v181
            WHERE workspace_id=? AND album_id=? ORDER BY track_number,id',[$wid,$releaseId]),'id');
    } elseif ($release!=='' && column_exists('release_items','track_id')) {
        // Preserve the visible order of track-linked items, including repeats.
        // The earlier workspace schema has no sort or due columns.
        $sort=column_exists('release_items','sort_order')?'sort_order,':'';
        if (column_exists('release_items','due_at')) $sort.='due_at,';
        $rows=vp3b_music_rows($pdo,'SELECT track_id FROM release_items WHERE workspace_id=? AND release_id=?
            AND track_id IS NOT NULL AND track_id>0 ORDER BY '.$sort.'id',[$wid,$releaseId]);
        $selected=array_column($rows,'track_id');
    }
    $positions=[];
    foreach (vp3b_music_inventory($pdo,$wid,$owner) as $row) {
        $current=$row['asset_id']===$row['current_asset_id'];
        $key=$row['album_id']?'album-'.$row['album_id']:'';
        if ($selected && $current && !$row['archived_at']) {
            $positions[$row[$album?'id':'source_track_id']][]=count($items);
        }
        $eligible=vp3b_music_master($row,$wid)!==null;
        $items[]=[
            'id'=>$current?'track-'.$row['id']:'take-'.$row['asset_id'],
            'title'=>$row['title'].(!$current?' · Previous take '.$row['created_at']:($row['archived_at']?' · Archived':'')),
            'album'=>$row['album_title']??$row['album']??'',
            'release'=>$current && !$row['archived_at']?$key:'',
            'eligible'=>$eligible,'version'=>vp3b_hash($row),
            'reason'=>$eligible?'':($row['hosted']?'Hosted listening copy':'Local MP3 or WAV master required'),
        ];
    }
    if (!$selected) return $items;
    $ordered=[];
    foreach ($selected as $source) {
        $matches=$positions[$source]??[];
        if (count($matches)!==1) {
            $ordered[]=['id'=>'','title'=>'Unavailable position '.(count($ordered)+1),'release'=>$release,
                'eligible'=>false,'reason'=>'Check the linked recording in this workspace'];
            continue;
        }
        $entry=$items[$matches[0]];
        $entry['release']=$release;
        $ordered[]=$entry;
    }
    foreach ($selected as $source) foreach ($positions[$source]??[] as $i) unset($items[$i]);
    return array_merge($ordered,$items);
}

/** Studio inventory is supporting evidence only. Never infer a human performance
 * from an uploaded file. Include muted stems, bus/return rows and plugin changes. */
function vp3b_music_parts(PDO $pdo, int $wid, int $track, string $asset): array
{
    $projects=vp3b_music_rows($pdo,'SELECT * FROM track_projects WHERE track_id=? ORDER BY id',[$track]);
    $stems=vp3b_music_rows($pdo,'SELECT * FROM track_stems WHERE track_id=? ORDER BY id',[$track]);
    $ids=[];
    $parts=[];
    foreach ($projects as &$project) {
        vp3b_require((int)$project['workspace_id']===$wid,'Review the project workspace before importing.',409);
        $ids[(int)$project['id']]=true;
        $stored=(string)($project['rpp_file_path']??'');
        if ($stored!=='') {
            $file=vp3b_music_local($stored,"/uploads/projects/track-$track/");
            vp3b_require($file && ($project['fileHash']=hash_file('sha256',$file))!==false,
                'A project file is missing. Restore the project before importing.',409);
        }
    }
    unset($project);
    $projectRevision=vp3b_hash($projects);
    foreach ($stems as $stem) {
        vp3b_require((int)$stem['workspace_id']===$wid
            && (!$stem['project_id'] || isset($ids[(int)$stem['project_id']])),
            'A stem no longer belongs to this recording.',409);
        $stored=(string)($stem['file_path']??'');
        $hash=null;
        if ($stored!=='') {
            $file=vp3b_music_local($stored,"/uploads/stems/track-$track/");
            vp3b_require($file && !artist_music_v185_protected_file($file) && ($hash=hash_file('sha256',$file))!==false,
                'A stem is missing. Restore the original project before importing.',409);
        }
        // A return can exist without a discrete file. Carry it as unresolved.
        $role=trim((string)($stem['stem_role']??'')) ?: trim((string)($stem['stem_name']??''));
        if ($role==='' || strlen($role)>128 || preg_match('/[\x00-\x1f]/',$role)) $role='Studio part '.(int)$stem['id'];
        $part=[
            'id'=>substr(vp3b_hash([$asset,'stem',(int)$stem['id']]),0,32),
            'revision'=>substr(vp3b_hash([$projectRevision,$stem,$hash]),0,32),
            'role'=>$role,'origin'=>'unknown',
        ];
        if (!$hash) $part['actions']=['No separate source file documented'];
        $parts[]=$part;
    }
    return [$projects,$parts];
}

function vp3b_music_resolve(PDO $pdo, int $wid, int $owner, string $id, ?string $frozenObject=null): array
{
    $rows=vp3b_music_inventory($pdo,$wid,$owner,$id);
    $row=$rows[0]??null;
    $hosting=[];
    if ($frozenObject!==null) {
        // A publication is never a Builder input. Recheck only the previously
        // cleared master in the private vault and keep every original pin.
        vp3b_require($row && $row['hosted'] && !$row['archived_at'],'No frozen source to review.',409);
        $hosting=vp3b_music_rows($pdo,'SELECT * FROM music_provider_publications_v1
            WHERE workspace_id=? AND (asset_id=? OR audio_sha256=?)',[$wid,$row['asset_id'],$row['sha256']]);
        // A duplicate audio hash alone does not establish a hosting switch.
        vp3b_require(count($hosting)===1 && ($hosting[0]['recording_id']??null)===$row['recording_id']
            && (int)($hosting[0]['catalog_track_id']??0)===(int)$row['id']
            && $hosting[0]['asset_id']===$row['asset_id'] && $hosting[0]['audio_sha256']===$row['sha256']
            && !empty($hosting[0]['site_id']) && !empty($hosting[0]['grant_id']),
            'The hosting record changed.',409);
        $row['hosted']=is_string($row['hosted'])?'0':0;
        $file=$frozenObject;
    } else $file=$row ? vp3b_music_master($row,$wid) : null;
    vp3b_require(count($rows)===1 && $file && hash_file('sha256',$file)===$row['sha256'],
        'This local master changed or is unavailable. Review the Music Library source.',409);
    $track=(int)$row['source_track_id'];
    $catalog=(int)$row['id'];
    $backing=vp3b_music_rows($pdo,'SELECT id,workspace_id,owner_user_id,producer_user_id,title,album_id,lyrics,credits,
        audio_path,updated_at FROM tracks WHERE workspace_id=? AND id=?',[$wid,$track]);
    $recording=vp3b_music_rows($pdo,'SELECT * FROM music_recordings_v1 WHERE workspace_id=? AND recording_id=?',[$wid,$row['recording_id']]);
    vp3b_require($backing && $recording && $recording[0]['current_asset_id']===$row['current_asset_id']
        && (int)$recording[0]['revision']===(int)$row['revision'],'The recording changed. Reselect the master.',409);
    $work=vp3b_music_rows($pdo,'SELECT * FROM music_works_v1 WHERE workspace_id=? AND work_id=?',[$wid,$recording[0]['work_id']]);
    $credits=vp3b_music_rows($pdo,'SELECT * FROM track_credits WHERE workspace_id=? AND track_id=? ORDER BY id',[$wid,$track]);
    $folders=table_exists('music_folder_files_v1') ? vp3b_music_rows($pdo,
        'SELECT item_id,digest,user_id FROM music_folder_files_v1 WHERE workspace_id=? AND catalog_id=? ORDER BY item_id',
        [$wid,$catalog]) : [];
    [$projects,$knownParts]=vp3b_music_parts($pdo,$wid,$track,$row['asset_id']);
    $revision=vp3b_hash([$row,$backing,$recording,$work,$credits,$folders,$projects,$knownParts,
        artist_music_v185_track($pdo,$wid,$catalog)]);
    return ['path'=>$file,'revision'=>$revision,'knownParts'=>$knownParts,'digest'=>$row['sha256'],'hosting'=>vp3b_hash($hosting)];
}
