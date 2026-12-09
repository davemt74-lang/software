<?php
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function player_library_json(
    bool $ok,
    array $data = [],
    int $status = 200
): never {
    http_response_code($status);
    echo json_encode(
        array_merge(['ok'=>$ok], $data),
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

$user = current_user();

if (!$user) {
    player_library_json(
        false,
        ['error'=>'Sign in to continue.'],
        401
    );
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    player_library_json(
        false,
        ['error'=>'POST is required.'],
        405
    );
}

$raw = (string)file_get_contents('php://input');
$input = json_decode($raw, true);

if (!is_array($input)) {
    $input = $_POST;
}

$csrf = (string)($input['csrf_token'] ?? '');

if (
    $csrf === '' ||
    !hash_equals(csrf_token(), $csrf)
) {
    player_library_json(
        false,
        ['error'=>'Session expired. Refresh and try again.'],
        419
    );
}

$pdo = db();

if (!$pdo) {
    player_library_json(
        false,
        ['error'=>'Database unavailable.'],
        503
    );
}

$action = trim((string)($input['action'] ?? ''));
if ($action === 'recent_history' && session_status() === PHP_SESSION_ACTIVE) session_write_close();
$userId = (int)$user['id'];

function player_library_playlist(
    PDO $pdo,
    int $playlistId
): ?array {
    $stmt = $pdo->prepare(
        'SELECT p.*,u.display_name AS owner_name
         FROM playlists p
         INNER JOIN users u ON u.id=p.owner_user_id
         WHERE p.id=?
         LIMIT 1'
    );
    $stmt->execute([$playlistId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function player_library_track_ids(
    array $input
): array {
    $ids = $input['track_ids'] ?? [];

    if (!is_array($ids)) {
        return [];
    }

    return array_values(
        array_unique(
            array_filter(
                array_map('intval', $ids),
                static fn(int $id): bool => $id > 0
            )
        )
    );
}

function player_library_visible_track_ids(
    array $ids,
    array $user
): array {
    $allowed = [];

    foreach ($ids as $trackId) {
        $track = music_media_track((int)$trackId,$user);

        if ($track && can_view_track($track, $user)) {
            $allowed[] = (int)$trackId;
        }
    }

    return $allowed;
}

try {
    if($action==='playback_action'){
        require_once dirname(__DIR__).'/includes/agent-media-playback-v1.php';
        $selection=$input['media_playback']??null;
        try{
            $playback=is_array($selection)?vp3_media_playback_resolve_v1($pdo,$user,$selection):null;
        }catch(RuntimeException $error){
            if($error->getCode()!==403)throw $error;
            player_library_json(false,['error'=>'Playback is unavailable in this Chat.'],403);
        }
        if($playback===null)player_library_json(false,['error'=>'This playback choice changed. Ask the Agent to check again.'],409);
        player_library_json(true,$playback);
    }

    if($action==='recent_history'){
        $tracks=player_recent_history($user,[],12);
        player_library_json(true,['user_id'=>$userId,'tracks'=>array_map(static fn(array $track):array=>[
            ...track_media_payload($track),
            'last_played_at'=>date('c',strtotime((string)$track['last_played_at'])),
            'last_position_seconds'=>(float)$track['last_position_seconds'],
        ],$tracks)]);
    }

    if ($action === 'favorite_album') {
        $albumId = (int)($input['album_id'] ?? 0);
        $responseAlbumId=$albumId;
        if($albumId>=1000000000){
            $catalog=$pdo->prepare('SELECT * FROM artist_catalog_albums_v181 WHERE id=? LIMIT 1');$catalog->execute([$albumId-1000000000]);$albumRow=$catalog->fetch();
            if(!$albumRow||!artist_music_v185_can_view($albumRow,$user))throw new RuntimeException('Album is unavailable.');
            $albumId=music_workspace_resources_v330_ensure_source_album($pdo,(int)$albumRow['workspace_id'],(int)$albumRow['id']);
        }

        if ($albumId < 1 || !table_exists('album_favorites')) {
            throw new RuntimeException('Album favorites are unavailable.');
        }

        $stmt = $pdo->prepare(
            'SELECT visibility,is_published,workspace_id
             FROM albums
             WHERE id=?
             LIMIT 1'
        );
        $stmt->execute([$albumId]);
        $album = $stmt->fetch();

        if (
            !$album ||
            (
                (int)$album['is_published'] !== 1 &&
                !music_workspace_resources_v330_can_manage($pdo,(int)($album['workspace_id']??0),'albums',$user)
            ) ||
            !can_view_visibility((string)$album['visibility'], $user)
        ) {
            throw new RuntimeException('Album is unavailable.');
        }

        $check = $pdo->prepare(
            'SELECT 1
             FROM album_favorites
             WHERE user_id=? AND album_id=?'
        );
        $check->execute([$userId, $albumId]);
        $favorite = (bool)$check->fetchColumn();

        if ($favorite) {
            $pdo->prepare(
                'DELETE FROM album_favorites
                 WHERE user_id=? AND album_id=?'
            )->execute([$userId, $albumId]);
            $favorite = false;
        } else {
            $pdo->prepare(
                'INSERT IGNORE INTO album_favorites
                 (user_id,album_id)
                 VALUES (?,?)'
            )->execute([$userId, $albumId]);
            $favorite = true;
        }

        player_library_json(
            true,
            [
                'album_id'=>$responseAlbumId,
                'favorite'=>$favorite,
            ]
        );
    }

    if ($action === 'favorite_playlist') {
        $playlistId = (int)($input['playlist_id'] ?? 0);

        if ($playlistId < 1 || !table_exists('playlist_favorites')) {
            throw new RuntimeException('Playlist favorites are unavailable.');
        }

        $playlist = player_library_playlist($pdo, $playlistId);

        if (
            !$playlist ||
            (
                (int)$playlist['owner_user_id'] !== $userId &&
                !in_array(
                    (string)$playlist['visibility'],
                    ['public'],
                    true
                )
            )
        ) {
            throw new RuntimeException('Playlist is unavailable.');
        }

        $check = $pdo->prepare(
            'SELECT 1
             FROM playlist_favorites
             WHERE user_id=? AND playlist_id=?'
        );
        $check->execute([$userId, $playlistId]);
        $favorite = (bool)$check->fetchColumn();

        if ($favorite) {
            $pdo->prepare(
                'DELETE FROM playlist_favorites
                 WHERE user_id=? AND playlist_id=?'
            )->execute([$userId, $playlistId]);
            $favorite = false;
        } else {
            $pdo->prepare(
                'INSERT IGNORE INTO playlist_favorites
                 (user_id,playlist_id)
                 VALUES (?,?)'
            )->execute([$userId, $playlistId]);
            $favorite = true;
        }

        player_library_json(
            true,
            [
                'playlist_id'=>$playlistId,
                'favorite'=>$favorite,
            ]
        );
    }

    if ($action === 'show_reminder') {
        $showId = (int)($input['show_id'] ?? 0);

        if ($showId < 1 || !table_exists('show_reminders')) {
            throw new RuntimeException('Show reminders are unavailable.');
        }

        $stmt = $pdo->prepare(
            'SELECT id
             FROM shows
             WHERE id=? AND is_published=1 AND show_date>=NOW()
             LIMIT 1'
        );
        $stmt->execute([$showId]);

        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Show is unavailable.');
        }

        $check = $pdo->prepare(
            'SELECT 1
             FROM show_reminders
             WHERE user_id=? AND show_id=?'
        );
        $check->execute([$userId, $showId]);
        $enabled = (bool)$check->fetchColumn();

        if ($enabled) {
            $pdo->prepare(
                'DELETE FROM show_reminders
                 WHERE user_id=? AND show_id=?'
            )->execute([$userId, $showId]);
            $enabled = false;
        } else {
            $pdo->prepare(
                'INSERT IGNORE INTO show_reminders
                 (user_id,show_id)
                 VALUES (?,?)'
            )->execute([$userId, $showId]);
            $enabled = true;
        }

        player_library_json(
            true,
            [
                'show_id'=>$showId,
                'enabled'=>$enabled,
            ]
        );
    }

    if ($action === 'playlist_update') {
        $playlistId = (int)($input['playlist_id'] ?? 0);
        $pdo->beginTransaction();
        $lock=$pdo->prepare('SELECT id FROM playlists WHERE id=? AND owner_user_id=? FOR UPDATE');$lock->execute([$playlistId,$userId]);if(!$lock->fetchColumn())throw new RuntimeException('Playlist is unavailable.');
        $playlist = player_library_playlist($pdo, $playlistId);

        if (!$playlist || (int)$playlist['owner_user_id'] !== $userId) {
            throw new RuntimeException('Playlist is unavailable.');
        }

        $title = trim((string)($input['title'] ?? ''));
        $description = trim((string)($input['description'] ?? ''));
        $visibility = trim((string)($input['visibility'] ?? 'members'));
        $trackIds = player_library_visible_track_ids(
            player_library_track_ids($input),
            $user
        );

        if ($title === '' || mb_strlen($title)>190 || strlen($description)>65535 || count($trackIds)>500) {
            throw new RuntimeException('Choose a playlist title of 1 to 190 characters, a shorter description and at most 500 tracks.');
        }

        if (!in_array($visibility, ['public','members'], true)) {
            throw new RuntimeException('Choose a valid playlist visibility.');
        }



        $pdo->prepare(
            'UPDATE playlists
             SET title=?,description=?,visibility=?,updated_at=NOW()
             WHERE id=? AND owner_user_id=?'
        )->execute([
            $title,
            $description,
            $visibility,
            $playlistId,
            $userId,
        ]);

        $pdo->prepare(
            'DELETE FROM playlist_tracks
             WHERE playlist_id=?'
        )->execute([$playlistId]);
        if (table_exists('artist_workspace_playlist_tracks_v181')) $pdo->prepare('DELETE FROM artist_workspace_playlist_tracks_v181 WHERE playlist_id=?')->execute([$playlistId]);

        if ($trackIds) {
            $insert = $pdo->prepare(
                'INSERT INTO playlist_tracks
                 (playlist_id,track_id,sort_order)
                 VALUES (?,?,?)'
            );
            $artistInsert = table_exists('artist_workspace_playlist_tracks_v181') ? $pdo->prepare('INSERT INTO artist_workspace_playlist_tracks_v181 (playlist_id,artist_track_id,sort_order) VALUES (?,?,?)') : null;

            foreach ($trackIds as $index => $trackId) {
                if ($trackId >= 1000000000) { if (!$artistInsert) throw new RuntimeException('Playlist storage is not ready. Run the database upgrade.'); $artistInsert->execute([$playlistId,$trackId-1000000000,$index]); }
                else $insert->execute([$playlistId,$trackId,$index]);
            }
        }

        $pdo->commit();

        player_library_json(
            true,
            [
                'playlist_id'=>$playlistId,
                'title'=>$title,
                'visibility'=>$visibility,
                'track_ids'=>$trackIds,
            ]
        );
    }

    if ($action === 'playlist_add_track') {
        $playlistId = (int)($input['playlist_id'] ?? 0);
        $trackId = (int)($input['track_id'] ?? 0);
        $pdo->beginTransaction();
        $lock=$pdo->prepare('SELECT id FROM playlists WHERE id=? AND owner_user_id=? FOR UPDATE');$lock->execute([$playlistId,$userId]);if(!$lock->fetchColumn())throw new RuntimeException('Playlist is unavailable.');
        $playlist = player_library_playlist($pdo, $playlistId);
        $track = music_media_track($trackId,$user);

        if (
            !$playlist ||
            (int)$playlist['owner_user_id'] !== $userId ||
            !$track ||
            !can_view_track($track, $user)
        ) {
            throw new RuntimeException('Playlist or track is unavailable.');
        }

        $artistTrackId = $trackId >= 1000000000 ? $trackId - 1000000000 : 0;
        $sortStmt=$pdo->prepare('SELECT COALESCE(MAX(sort_order),-1) FROM playlist_tracks WHERE playlist_id=?');$sortStmt->execute([$playlistId]);$sortOrder=(int)$sortStmt->fetchColumn();
        if(table_exists('artist_workspace_playlist_tracks_v181')){$sortStmt=$pdo->prepare('SELECT COALESCE(MAX(sort_order),-1) FROM artist_workspace_playlist_tracks_v181 WHERE playlist_id=?');$sortStmt->execute([$playlistId]);$sortOrder=max($sortOrder,(int)$sortStmt->fetchColumn());}
        $sortOrder++;

        if ($artistTrackId > 0) {
            if (!table_exists('artist_workspace_playlist_tracks_v181')) throw new RuntimeException('Playlist storage is not ready. Run the database upgrade.');
            $pdo->prepare('INSERT IGNORE INTO artist_workspace_playlist_tracks_v181 (playlist_id,artist_track_id,sort_order) VALUES (?,?,?)')->execute([$playlistId,$artistTrackId,$sortOrder]);
        } else {
            $pdo->prepare('INSERT IGNORE INTO playlist_tracks (playlist_id,track_id,sort_order) VALUES (?,?,?)')->execute([$playlistId,$trackId,$sortOrder]);
        }

        $pdo->prepare(
            'UPDATE playlists SET updated_at=NOW() WHERE id=?'
        )->execute([$playlistId]);

        $pdo->commit();

        player_library_json(
            true,
            [
                'playlist_id'=>$playlistId,
                'track_id'=>$trackId,
            ]
        );
    }

    if ($action === 'playlist_delete') {
        $playlistId = (int)($input['playlist_id'] ?? 0);
        $playlist = player_library_playlist($pdo, $playlistId);

        if (!$playlist || (int)$playlist['owner_user_id'] !== $userId) {
            throw new RuntimeException('Playlist is unavailable.');
        }

        $pdo->prepare(
            'DELETE FROM playlists
             WHERE id=? AND owner_user_id=?'
        )->execute([$playlistId, $userId]);

        player_library_json(
            true,
            ['playlist_id'=>$playlistId]
        );
    }

    if ($action === 'playlist_duplicate') {
        $playlistId = (int)($input['playlist_id'] ?? 0);
        $playlist = player_library_playlist($pdo, $playlistId);

        if (
            !$playlist ||
            (
                (int)$playlist['owner_user_id'] !== $userId &&
                !in_array(
                    (string)$playlist['visibility'],
                    ['public'],
                    true
                )
            )
        ) {
            throw new RuntimeException('Playlist is unavailable.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO playlists
             (owner_user_id,title,description,visibility)
             VALUES (?,?,?,?)'
        );
        $stmt->execute([
            $userId,
            trim((string)$playlist['title']) . ' Copy',
            (string)$playlist['description'],
            'members',
        ]);
        $newId = (int)$pdo->lastInsertId();

        $rows=music_catalog_playlist_tracks($pdo,$playlistId,$user);
        $insert=$pdo->prepare('INSERT INTO playlist_tracks (playlist_id,track_id,sort_order) VALUES (?,?,?)');
        $artistInsert=table_exists('artist_workspace_playlist_tracks_v181')?$pdo->prepare('INSERT INTO artist_workspace_playlist_tracks_v181 (playlist_id,artist_track_id,sort_order) VALUES (?,?,?)'):null;
        foreach($rows as $index=>$track){$trackId=(int)$track['id'];if($trackId>=1000000000){if(!$artistInsert)throw new RuntimeException('Artist playlist storage is unavailable.');$artistInsert->execute([$newId,$trackId-1000000000,$index]);}else $insert->execute([$newId,$trackId,$index]);}

        $pdo->commit();

        player_library_json(
            true,
            [
                'playlist_id'=>$newId,
                'message'=>'Playlist duplicated.',
            ]
        );
    }

    throw new RuntimeException('Unsupported library action.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    player_library_json(
        false,
        ['error'=>$e->getMessage()],
        422
    );
}
