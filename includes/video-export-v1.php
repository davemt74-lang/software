<?php
declare(strict_types=1);

require_once __DIR__.'/video-project-state-v1.php';
require_once __DIR__.'/media-studio-v86.php';
require_once __DIR__.'/music-media.php';
require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/production-cut-inputs-v5.php';

const VP3_VIDEO_EXPORT_LEASE_V1 = 90;
const VP3_VIDEO_EXPORT_ATTEMPTS_V1 = 3;
const VP3_VIDEO_EXPORT_HEARTBEAT_V1 = 'vp3_video_export_worker_v1';

final class Vp3VideoExportLeaseV1 extends RuntimeException {}

function vp3_video_export_install_v1(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $index = $mysql ? ', KEY vp3_video_export_queue_v1(state,lease_until,updated_epoch)' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_video_exports_v1 (
        id CHAR(32) NOT NULL PRIMARY KEY,
        owner_user_id INT UNSIGNED NOT NULL,
        project_id BIGINT UNSIGNED NOT NULL,
        revision CHAR(64) NOT NULL,
        plan_json MEDIUMTEXT NOT NULL,
        state VARCHAR(12) NOT NULL,
        progress SMALLINT NOT NULL DEFAULT 0,
        attempts SMALLINT NOT NULL DEFAULT 0,
        lease_id CHAR(32) NULL,
        lease_until BIGINT NOT NULL DEFAULT 0,
        asset_id BIGINT UNSIGNED NULL,
        error_message VARCHAR(190) NOT NULL DEFAULT '',
        updated_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,project_id,revision),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE".$index."
    )".$options);
    if (!$mysql) $pdo->exec('CREATE INDEX IF NOT EXISTS vp3_video_export_queue_v1 ON vp3_video_exports_v1(state,lease_until,updated_epoch)');
    $chatIndexes = $mysql ? ', KEY vp3_video_export_chat_pending_v1(delivered,export_id),
        KEY vp3_video_export_chat_feed_v1(conversation_id,agent_id,delivered,announced)' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_video_export_chat_v1 (
        export_id CHAR(32) NOT NULL PRIMARY KEY,
        agent_id INT UNSIGNED NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL,
        message_id BIGINT UNSIGNED NULL,
        delivered SMALLINT NOT NULL DEFAULT 0,
        announced SMALLINT NOT NULL DEFAULT 0,
        FOREIGN KEY(export_id) REFERENCES vp3_video_exports_v1(id) ON DELETE CASCADE
    ".$chatIndexes.")".$options);
    if (!$mysql) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS vp3_video_export_chat_pending_v1 ON vp3_video_export_chat_v1(delivered,export_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS vp3_video_export_chat_feed_v1 ON vp3_video_export_chat_v1(conversation_id,agent_id,delivered,announced)');
    }
}

function vp3_video_export_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_video_exports_v1') && media_studio_schema_ready();
}

function vp3_video_export_number_v1(mixed $value, float $min, float $max, float $default): float
{
    $number = is_numeric($value) ? (float)$value : $default;
    return max($min,min($max,is_finite($number) ? $number : $default));
}

/** Recheck the same local, viewer-authorized sources used by the editor player. */
function vp3_video_export_input_v1(PDO $pdo, array $user, string $kind, int $id): array
{
    $path = null;
    $type = 'audio';
    $site = realpath(STONEFELLOW_ROOT);
    if ($kind === 'asset') {
        $asset = media_studio_asset($id,$user);
        $type = (string)($asset['media_type']??'');
        $home = realpath(media_studio_user_root((int)$user['id']));
        $file = $asset ? realpath(STONEFELLOW_ROOT.'/'.ltrim((string)$asset['file_path'],'/')) : false;
        if ($home && $file && str_starts_with($file,$home.DIRECTORY_SEPARATOR)) $path = $file;
    } elseif ($kind === 'track') {
        $track = music_media_track($id,$user);
        if ($track) {
            $local = music_media_local_path((string)($track['audio_path']??''));
            $catalogId = (int)($track['artist_track_id']??0);
            if ($catalogId > 0 && !($id < 1000000000 && $local && music_media_mime($local,'audio'))) {
                $catalog = artist_music_v185_public_track($pdo,$catalogId,$user);
                $path = $catalog ? artist_music_v185_resolve_audio($pdo,$catalog) : null;
            }
            $path ??= $local;
            if ($path && !music_media_mime($path,'audio')) $path = null;
        }
    }
    if (!$site || !$path || !str_starts_with($path,$site.DIRECTORY_SEPARATOR)
        || !is_file($path) || !is_readable($path) || !in_array($type,['photo','video','audio'],true)) {
        throw new RuntimeException('A timeline source is unavailable for export. Check the files in the saved project.',409);
    }
    clearstatcache(true,$path);
    $info = stat($path);
    if (!$info || $info['size'] < 1) throw new RuntimeException('A timeline source is empty or unavailable.',409);
    return ['kind'=>$kind,'id'=>$id,'type'=>$type,'path'=>substr($path,strlen($site)+1),
        'bytes'=>(int)$info['size'],'modified'=>(int)$info['mtime']];
}

function vp3_video_export_plan_v1(PDO $pdo, array $user, array $project): array
{
    $settings = $project['settings'];
    $width = (int)vp3_video_export_number_v1($settings['width']??null,320,3840,1920);
    $height = (int)vp3_video_export_number_v1($settings['height']??null,240,2160,1080);
    $fps = (int)vp3_video_export_number_v1($settings['fps']??null,12,60,30);
    if ($width % 2 || $height % 2) throw new RuntimeException('Set an even project width and height for MP4 export.',422);
    if (!$project['timeline'] || count($project['timeline']) > 300) throw new RuntimeException('Save a timeline with 1 to 300 clips before exporting.',422);
    $clips = [];
    $inputs = [];
    $frames = 0;
    $solo = ['visual'=>false,'audio'=>false];
    foreach ($project['timeline'] as $order => $item) {
        if (!is_array($item) || (int)($item['source_id']??0) < 1) throw new RuntimeException('The saved timeline has an invalid clip.',422);
        $kind = ($item['source_kind']??null)==='track' ? 'track' : 'asset';
        $id = (int)$item['source_id'];
        $key = $kind.':'.$id;
        $source = $inputs[$key]??=vp3_video_export_input_v1($pdo,$user,$kind,$id);
        $type = $source['type'];
        $group = $type==='audio' ? 'audio' : 'visual';
        $trim = vp3_video_export_number_v1($item['trim_start']??null,0,86400,0);
        $endTrim = vp3_video_export_number_v1($item['trim_end']??null,0,86400,0);
        $duration = $endTrim > $trim ? max(0.1,$endTrim-$trim)
            : vp3_video_export_number_v1(($item['duration']??null)?:5,0.1,86400,5);
        $start = vp3_video_export_number_v1($item['start']??null,0,86400,0);
        $from = (int)round($start*$fps);
        $to = max($from+1,(int)round(($start+$duration)*$fps));
        $laneSolo = !empty($item['lane_solo']);
        $solo[$group] = $solo[$group] || $laneSolo;
        $clips[] = ['input'=>$key,'type'=>$type,'group'=>$group,'from'=>$from,'to'=>$to,'trim'=>$trim,
            'lane'=>(int)vp3_video_export_number_v1($item['lane']??null,0,7,0),'order'=>$order,
            'muted'=>!empty($item['muted'])||!empty($item['lane_muted']),'solo'=>$laneSolo,
            'opacity'=>vp3_video_export_number_v1($item['opacity']??null,0,1,1),
            'gain'=>vp3_video_export_number_v1($item['volume']??null,0,1.5,1)*vp3_video_export_number_v1($item['lane_volume']??null,0,1.5,1),
            'fade_in'=>vp3_video_export_number_v1($item['fade_in']??null,0,60,0),
            'fade_out'=>vp3_video_export_number_v1($item['fade_out']??null,0,60,0)];
        $frames = max($frames,$to);
    }
    $clips = array_values(array_filter($clips,static fn(array $clip): bool => !$clip['muted'] && (!$solo[$clip['group']] || $clip['solo'])));
    $inputs = array_intersect_key($inputs,array_fill_keys(array_column($clips,'input'),true));
    $plan=['title'=>$project['title'],'width'=>$width,'height'=>$height,'fps'=>$fps,'frames'=>$frames,'clips'=>$clips,'inputs'=>$inputs];
    vp3_cut_check_plan_v5($pdo,(int)$user['id'],(int)$project['project_id'],$plan);
    return $plan;
}

function vp3_video_export_enqueue_v1(PDO $pdo, int $owner, int $projectId, string $revision, callable $authority, ?array $origin=null): array
{
    return vp3_phone_transaction_v1($pdo,static function() use ($pdo,$owner,$projectId,$revision,$authority,$origin): array {
        $user = $authority(true);
        $row = vp3_video_project_row_v1($pdo,$owner,$projectId,true);
        if (!$row) throw new RuntimeException('Video project not found.',404);
        $project = vp3_video_project_snapshot_v1($row);
        if (!hash_equals($project['revision'],$revision)) throw new RuntimeException('The saved project changed. Reload it before exporting.',409);
        $statement = $pdo->prepare('SELECT * FROM vp3_video_exports_v1 WHERE owner_user_id=? AND project_id=? AND revision=?');
        $statement->execute([$owner,$projectId,$revision]);
        $job = $statement->fetch(PDO::FETCH_ASSOC);
        if ($job && ($job['state']==='queued' || $job['state']==='rendering' || vp3_video_export_asset_v1($job,$user))) {
            if ($origin!==null) {
                require_once __DIR__.'/video-export-chat-v1.php';
                vp3_video_export_chat_attach_v1($pdo,$user,$job['id'],$origin);
            }
            return ['export'=>vp3_video_export_public_v1($job,$user)];
        }
        $plan = json_encode(vp3_video_export_plan_v1($pdo,$user,$project),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if ($job) {
            $id = $job['id'];
            vp3_video_export_requeue_v1($pdo,$job,$plan);
        } else {
            $id = bin2hex(random_bytes(16));
            $pdo->prepare("INSERT INTO vp3_video_exports_v1(id,owner_user_id,project_id,revision,plan_json,state,updated_epoch)
                VALUES(?,?,?,?,?,'queued',?)")->execute([$id,$owner,$projectId,$revision,$plan,time()]);
        }
        if ($origin!==null) {
            require_once __DIR__.'/video-export-chat-v1.php';
            vp3_video_export_chat_attach_v1($pdo,$user,$id,$origin);
        }
        return ['export'=>['id'=>$id,'revision'=>$revision,'state'=>'queued','progress'=>0,'updated_at'=>time()]];
    });
}

/** Called under the export owner's write lock. */
function vp3_video_export_requeue_v1(PDO $pdo, array $job, string $plan): array
{
    $now = time();
    $pdo->prepare("UPDATE vp3_video_exports_v1 SET plan_json=?,state='queued',progress=0,attempts=0,lease_id=NULL,
        lease_until=0,asset_id=NULL,error_message='',updated_epoch=? WHERE id=? AND owner_user_id=?")
        ->execute([$plan,$now,$job['id'],$job['owner_user_id']]);
    if (schema_metadata_table_exists($pdo,'vp3_video_export_chat_v1')) {
        $pdo->prepare('UPDATE vp3_video_export_chat_v1 SET delivered=0,announced=1 WHERE export_id=?')->execute([$job['id']]);
    }
    return ['export'=>['id'=>$job['id'],'revision'=>$job['revision'],'state'=>'queued','progress'=>0,'updated_at'=>$now]];
}

function vp3_video_export_asset_v1(array $job, array $user): ?array
{
    if ($job['state']!=='ready' || !(int)$job['asset_id']) return null;
    $row = media_studio_asset((int)$job['asset_id'],$user);
    if (!$row || $row['source']!=='video_export') return null;
    $asset = media_studio_asset_payload($row);
    return $asset['available'] ? $asset : null;
}

function vp3_video_export_public_v1(array $job, array $user): array
{
    $asset = vp3_video_export_asset_v1($job,$user);
    $state = $job['state'];
    $message = $job['error_message'];
    if ($state==='rendering' && (int)$job['lease_until']<=time()) {
        $state='queued';
        $message='Waiting for the render worker to resume this export.';
    } elseif ($state==='ready' && !$asset) {
        $state='failed';
        $message='The exported file is unavailable. Export the saved project again.';
    }
    return ['id'=>$job['id'],'revision'=>$job['revision'],'state'=>$state,
        'progress'=>$state==='queued'?0:(int)$job['progress'],'updated_at'=>(int)$job['updated_epoch'],
        'message'=>$message,'asset'=>$asset ? ['id'=>$asset['id'],'title'=>$asset['title'],'url'=>$asset['url']] : null];
}

function vp3_video_export_list_v1(PDO $pdo, array $user, int $project): array
{
    $owner = (int)$user['id'];
    if (!vp3_video_project_row_v1($pdo,$owner,$project)) throw new RuntimeException('Video project not found.',404);
    $statement = $pdo->prepare('SELECT id,revision,state,progress,lease_until,asset_id,error_message,updated_epoch
        FROM vp3_video_exports_v1 WHERE project_id=? AND owner_user_id=?
        ORDER BY updated_epoch DESC,id DESC LIMIT 8');
    $statement->execute([$project,$owner]);
    $heartbeat = json_decode((string)setting(VP3_VIDEO_EXPORT_HEARTBEAT_V1,''),true);
    $worker = ($heartbeat['at']??0) >= time()-180 ? ($heartbeat['state']??'waiting') : 'waiting';
    return ['exports'=>array_map(static fn(array $job):array=>vp3_video_export_public_v1($job,$user),$statement->fetchAll(PDO::FETCH_ASSOC)),
        'worker'=>$worker];
}

function vp3_video_export_claim_v1(PDO $pdo): array
{
    return vp3_phone_transaction_v1($pdo,static function() use ($pdo): array {
        $now = time();
        $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
        $query = $pdo->prepare("SELECT * FROM vp3_video_exports_v1 WHERE state='queued'
            OR (state='rendering' AND lease_until<=?) ORDER BY updated_epoch,id LIMIT 1".$suffix);
        $query->execute([$now]);
        $job = $query->fetch(PDO::FETCH_ASSOC);
        if (!$job) return [];
        if ((int)$job['attempts']>=VP3_VIDEO_EXPORT_ATTEMPTS_V1) {
            $pdo->prepare("UPDATE vp3_video_exports_v1 SET state='failed',lease_id=NULL,lease_until=0,error_message=?,updated_epoch=? WHERE id=?")
                ->execute(['The render stopped before finishing. Try exporting again.',$now,$job['id']]);
            return ['expired'=>$job];
        }
        $lease = bin2hex(random_bytes(16));
        $pdo->prepare("UPDATE vp3_video_exports_v1 SET state='rendering',progress=1,attempts=attempts+1,
            lease_id=?,lease_until=?,updated_epoch=? WHERE id=?")->execute([$lease,$now+VP3_VIDEO_EXPORT_LEASE_V1,$now,$job['id']]);
        return array_replace($job,['prior_lease'=>$job['lease_id'],'lease_id'=>$lease,'state'=>'rendering']);
    });
}

function vp3_video_export_progress_v1(PDO $pdo, array $job, int $progress): void
{
    $now = time();
    $query = $pdo->prepare("UPDATE vp3_video_exports_v1 SET progress=CASE WHEN progress<? THEN ? ELSE progress END,
        lease_until=?,updated_epoch=? WHERE id=? AND state='rendering' AND lease_id=? AND lease_until>?");
    $query->execute([$progress,$progress,$now+VP3_VIDEO_EXPORT_LEASE_V1,$now,$job['id'],$job['lease_id'],$now]);
    if ($query->rowCount()===0) {
        $check = $pdo->prepare("SELECT 1 FROM vp3_video_exports_v1 WHERE id=? AND state='rendering' AND lease_id=? AND lease_until>?");
        $check->execute([$job['id'],$job['lease_id'],$now]);
        if (!$check->fetchColumn()) throw new Vp3VideoExportLeaseV1('The render job lease changed.');
    }
}
