<?php
declare(strict_types=1);

/** Seed only: callers own authentication, PDO and private Chat fixtures. */
require_once dirname(__DIR__,2).'/includes/music-song-metadata-v1.php';
require_once dirname(__DIR__,2).'/includes/music-workspace-resources-v330.php';
require_once dirname(__DIR__,2).'/includes/music-analytics-v1.php';
require_once dirname(__DIR__,2).'/includes/music-listening-totals-v1.php';

function music_performance_fixture_tables_v1(PDO $pdo): array
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $integer = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $nativeId = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $sessionId = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
    $nativeNumber = $mysql ? 'DECIMAL(12,2)' : 'REAL';
    $number = $mysql ? 'DECIMAL(16,3)' : 'REAL';
    $time = $mysql ? 'DATETIME' : 'TEXT';
    return [
        'users' => "id $integer PRIMARY KEY, role VARCHAR(32), is_active INTEGER, enabled INTEGER, display_name VARCHAR(190)",
        'artist_workspaces_v181' => "id $integer PRIMARY KEY, artist_user_id $integer, workspace_name VARCHAR(190)",
        'artist_team_members' => "artist_user_id $integer, member_user_id $integer, team_role VARCHAR(32)",
        'albums' => "id $id, workspace_id $integer, title VARCHAR(190), release_date DATE, description TEXT,
            cover_path VARCHAR(500) DEFAULT '', visibility VARCHAR(32) DEFAULT 'public', sort_order INTEGER DEFAULT 0, is_published INTEGER DEFAULT 0",
        'artist_catalog_albums_v181' => "id $id, workspace_id $integer, source_album_id $integer, title VARCHAR(190), release_date DATE,
            description TEXT, cover_path VARCHAR(500) DEFAULT '', cover_photo_id $integer, sort_order INTEGER DEFAULT 0,
            visibility VARCHAR(32) DEFAULT 'public', is_published INTEGER DEFAULT 0, updated_at $time DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_photos_v181' => "id $id, workspace_id $integer, image_path VARCHAR(500), title VARCHAR(190), caption TEXT,
            alt_text VARCHAR(190), visibility VARCHAR(32) DEFAULT 'public', is_published INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0,
            updated_at $time DEFAULT CURRENT_TIMESTAMP",
        'tracks' => "id $id, workspace_id $integer, owner_user_id $integer, producer_user_id $integer, album_id $integer,
            title VARCHAR(190), album VARCHAR(190) DEFAULT '', duration VARCHAR(32) DEFAULT '', lyrics TEXT NOT NULL,
            description TEXT, credits TEXT, genre VARCHAR(120) DEFAULT '', mood VARCHAR(255) DEFAULT '', energy VARCHAR(20) DEFAULT '',
            tempo_bpm $number, keywords VARCHAR(500) DEFAULT '', audio_path VARCHAR(500) DEFAULT '', cover_path VARCHAR(500) DEFAULT '',
            visibility VARCHAR(32) DEFAULT 'public', is_published INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0,
            updated_at $time DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_tracks_v181' => "id $id, workspace_id $integer, source_track_id $integer, title VARCHAR(190),
            album VARCHAR(190) DEFAULT '', album_id $integer, description TEXT, genre VARCHAR(120) DEFAULT '', duration_seconds INTEGER,
            track_number INTEGER DEFAULT 0, audio_path VARCHAR(500) DEFAULT '', cover_path VARCHAR(500) DEFAULT '', cover_photo_id $integer,
            visibility VARCHAR(32) DEFAULT 'public', is_published INTEGER DEFAULT 0, updated_at $time DEFAULT CURRENT_TIMESTAMP",
        'playlists' => "id $integer PRIMARY KEY, owner_user_id $integer, artist_workspace_id $integer, title VARCHAR(190), description TEXT, visibility VARCHAR(32), updated_at $time",
        'playlist_tracks' => "playlist_id $integer, track_id $integer, sort_order INTEGER DEFAULT 0, added_at $time DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(playlist_id,track_id), FOREIGN KEY(playlist_id) REFERENCES playlists(id), FOREIGN KEY(track_id) REFERENCES tracks(id)",
        'artist_workspace_playlist_tracks_v181' => "playlist_id $integer, artist_track_id $integer, sort_order INTEGER DEFAULT 0, added_at $time DEFAULT CURRENT_TIMESTAMP",
        'track_favorites' => "user_id $integer, track_id $integer, PRIMARY KEY(user_id,track_id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(track_id) REFERENCES tracks(id)",
        'artist_workspace_track_favorites_v181' => "user_id $integer, artist_track_id $integer",
        'track_play_sessions' => "id $nativeId, session_token CHAR(64) NOT NULL UNIQUE, track_id $integer NOT NULL, user_id $integer,
            listener_hash CHAR(64) NOT NULL, device_type VARCHAR(30) NOT NULL DEFAULT 'unknown', referrer_host VARCHAR(190) NOT NULL DEFAULT '',
            source_context VARCHAR(30) NOT NULL DEFAULT 'player', duration_seconds $nativeNumber NOT NULL DEFAULT 0,
            last_position_seconds $nativeNumber NOT NULL DEFAULT 0, max_position_seconds $nativeNumber NOT NULL DEFAULT 0,
            listener_city VARCHAR(120) NOT NULL DEFAULT '', listener_region VARCHAR(120) NOT NULL DEFAULT '', listener_country VARCHAR(80) NOT NULL DEFAULT '',
            listener_latitude $number, listener_longitude $number, started_at $time NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_event_at $time NOT NULL DEFAULT CURRENT_TIMESTAMP, ended_at $time, listened_seconds $nativeNumber NOT NULL DEFAULT 0,
            completion_percent $nativeNumber NOT NULL DEFAULT 0, qualified_play INTEGER NOT NULL DEFAULT 0, completed INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY(track_id) REFERENCES tracks(id), FOREIGN KEY(user_id) REFERENCES users(id)",
        'track_play_events' => "id $nativeId, session_id $sessionId NOT NULL, event_type VARCHAR(30) NOT NULL,
            position_seconds $nativeNumber NOT NULL DEFAULT 0, listened_delta_seconds $nativeNumber NOT NULL DEFAULT 0,
            created_at $time NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(session_id) REFERENCES track_play_sessions(id)",
        'notifications' => "id $id, user_id $integer, type VARCHAR(50), title VARCHAR(190), body TEXT, target_url VARCHAR(500),
            source_type VARCHAR(80), source_id $integer, is_read INTEGER DEFAULT 0, created_at $time DEFAULT CURRENT_TIMESTAMP",
    ];
}


function music_performance_fixture_insert_v1(PDO $pdo,string $table,array $values): void
{
    $columns=music_analytics_v1_columns($pdo,$table);
    $values=array_intersect_key($values,array_flip($columns));
    $pdo->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')')->execute(array_values($values));
}

function music_performance_fixture_seed_v1(PDO $pdo,int $owner=1,int $agent=7,int $cid=14,?int $nowMs=null): array
{
    $nowMs??=(int)floor(microtime(true)*1000);
    $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);$tail=$driver==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    foreach(music_performance_fixture_tables_v1($pdo) as $table=>$definition)$pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.$definition.')'.$tail);
    // Existing Chat fixtures intentionally have a smaller legacy schema. Add
    // only columns required by the real reporting services, preserving all rows.
    $extras=[
        'users'=>['role'=>"VARCHAR(32) DEFAULT 'member'",'enabled'=>'INTEGER DEFAULT 1','display_name'=>"VARCHAR(190) DEFAULT 'Fixture owner'"],
        'artist_workspaces_v181'=>['workspace_name'=>"VARCHAR(190) DEFAULT 'Workspace'"],
        'tracks'=>['workspace_id'=>'BIGINT','owner_user_id'=>'BIGINT','producer_user_id'=>'BIGINT','album_id'=>'BIGINT','title'=>"VARCHAR(190) DEFAULT ''",'audio_path'=>"VARCHAR(500) DEFAULT ''",'visibility'=>"VARCHAR(32) DEFAULT 'public'",'is_published'=>'INTEGER DEFAULT 0'],
        'artist_catalog_tracks_v181'=>['source_track_id'=>'BIGINT','title'=>"VARCHAR(190) DEFAULT ''",'album'=>"VARCHAR(190) DEFAULT ''",'album_id'=>'BIGINT','description'=>'TEXT','genre'=>"VARCHAR(120) DEFAULT ''",'duration_seconds'=>'INTEGER','visibility'=>"VARCHAR(32) DEFAULT 'public'",'is_published'=>'INTEGER DEFAULT 0','audio_path'=>"VARCHAR(500) DEFAULT ''"],
    ];
    foreach($extras as $table=>$columns){$known=music_analytics_v1_columns($pdo,$table);foreach($columns as $column=>$type)if(!in_array($column,$known,true))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$type);}
    foreach(music_song_metadata_v1_schema_statements($driver) as $sql)if(str_starts_with($sql,'CREATE TABLE'))$pdo->exec($sql);
    foreach(['music_recordings_v1'=>['work_id'=>'CHAR(36)','current_asset_id'=>'CHAR(36)','revision'=>'INTEGER DEFAULT 1','metadata_json'=>'TEXT','archived_at'=>'DATETIME','created_at'=>'DATETIME','updated_at'=>'DATETIME'],
        'music_assets_v1'=>['stored_path'=>'TEXT','source_fingerprint'=>'CHAR(64)','sha256'=>'CHAR(64)','byte_size'=>'BIGINT','created_at'=>'DATETIME']] as $table=>$columns){
        $known=music_analytics_v1_columns($pdo,$table);foreach($columns as $column=>$type)if(!in_array($column,$known,true))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$type);
    }
    foreach(music_song_metadata_v1_schema_statements($driver) as $sql)if(!str_starts_with($sql,'CREATE TABLE'))$pdo->exec($sql);
    music_listening_v1_install($pdo);
    foreach(music_provider_v1_schema_statements($driver) as $sql)$pdo->exec($sql);
    $workspace=330;$album=330;$recordings=[];
    music_performance_fixture_insert_v1($pdo,'artist_workspaces_v181',['id'=>$workspace,'artist_user_id'=>$owner,'workspace_name'=>'Performance Studio']);
    music_performance_fixture_insert_v1($pdo,'artist_catalog_albums_v181',['id'=>$album,'workspace_id'=>$workspace,'title'=>'Measured recordings']);
    $pdo->beginTransaction();
    try{
        foreach([3301=>'Two short listens',3302=>'One longer listen',3303=>'Connected-site recording'] as $id=>$title){
            music_performance_fixture_insert_v1($pdo,'tracks',['id'=>$id,'workspace_id'=>$workspace,'owner_user_id'=>$owner,'title'=>$title,'lyrics'=>'','album'=>'Measured recordings','audio_path'=>'','visibility'=>'public','is_published'=>0]);
            music_performance_fixture_insert_v1($pdo,'artist_catalog_tracks_v181',['id'=>$id,'workspace_id'=>$workspace,'source_track_id'=>$id,'title'=>$title,'album'=>'Measured recordings','album_id'=>$album,'duration_seconds'=>30,'audio_path'=>'','visibility'=>'public','is_published'=>0]);
            $catalog=music_song_metadata_v1_catalog($pdo,$workspace,$id);
            music_song_metadata_v1_import_legacy($pdo,$catalog);
            $row=music_song_metadata_v1_row($pdo,$workspace,$id);$recordings[$id]=$row['recording_id'];
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $clock=(new DateTimeImmutable('@'.intdiv($nowMs,1000)))->setTimezone(new DateTimeZone('UTC'))->setTime(12,0)->modify('-2 days')->getTimestamp()*1000;
    foreach([[33001,3301,10000,'audience',0],[33002,3301,10000,'audience',60000],[33003,3302,25000,'audience',120000],[33004,3302,10000,'owner_or_manager_preview',180000],[33005,3301,3000,'audience',-400*86400000]] as [$session,$track,$played,$class,$offset]){
        $time=$clock+$offset;$hex=hash('sha256','performance-native-'.$session);
        music_performance_fixture_insert_v1($pdo,'track_play_sessions',['id'=>$session,'session_token'=>$hex,'listener_hash'=>$hex,'track_id'=>$track,'user_id'=>null,'started_at'=>gmdate('Y-m-d H:i:s',intdiv($time,1000)),'last_event_at'=>gmdate('Y-m-d H:i:s',intdiv($time+$played,1000)),'listened_seconds'=>$played/1000,'duration_seconds'=>30,'qualified_play'=>$played>=10000?1:0]);
        music_performance_fixture_insert_v1($pdo,'music_listening_sessions_v1',['session_id'=>$session,'listener_key'=>$hex,'play_id'=>music_song_metadata_v1_uuid(),'request_hash'=>$hex,'requested_track_id'=>$track,'workspace_id'=>$workspace,'catalog_track_id'=>$track,'recording_id'=>$recordings[$track],'asset_id'=>null,'identity_status'=>'canonical','asset_binding'=>$hex,'duration_ms'=>30000,'duration_source'=>'fixture_known_duration','source_url'=>'https://vp3.example.test/player.php','source_reason'=>'accepted','source_provenance'=>'same_origin_referrer_match','source_context'=>'player','listen_class'=>$class,'metric_version'=>MUSIC_LISTENING_V1_METRIC,'state'=>'ended','created_ms'=>$time,'expires_ms'=>$time+86400000,'last_received_ms'=>$time+$played,'accepted_played_ms'=>$played,'last_seq'=>2,'natural_ended'=>1,'start_receipt_json'=>'{}']);
    }
    $site=music_song_metadata_v1_uuid();$session=music_song_metadata_v1_uuid();$hex=hash('sha256','performance-provider');
    music_performance_fixture_insert_v1($pdo,'music_provider_sites_v1',['site_id'=>$site,'workspace_id'=>$workspace,'creator_user_id'=>$owner,'label'=>'Artist site','origin'=>'https://artist.example.test','environment'=>'production','status'=>'active','revision'=>1,'challenge'=>$hex,'token_hash'=>$hex,'credential_expires_ms'=>$nowMs+86400000,'selection_revision'=>0,'created_ms'=>$clock,'updated_ms'=>$clock,'verified_ms'=>$clock]);
    music_performance_fixture_insert_v1($pdo,'music_provider_sessions_v1',['session_id'=>$session,'site_id'=>$site,'site_revision'=>1,'selection_revision'=>0,'workspace_id'=>$workspace,'catalog_track_id'=>3303,'recording_id'=>$recordings[3303],'asset_id'=>music_song_metadata_v1_uuid(),'metadata_revision'=>1,'play_id'=>music_song_metadata_v1_uuid(),'playback_key_hash'=>$hex,'begin_hash'=>$hex,'asset_sha256'=>$hex,'asset_size'=>10000,'mime'=>'audio/mpeg','duration_ms'=>30000,'duration_source'=>'fixture_known_duration','source_json'=>json_encode(['verified_origin'=>'https://artist.example.test','url'=>'https://artist.example.test/track/measured','surface'=>'player']),'listen_class'=>'public_anonymous_unclassified','state'=>'ended','created_ms'=>$clock,'expires_ms'=>$clock+86400000,'last_received_ms'=>$clock+15000,'started_ms'=>$clock,'accepted_played_ms'=>15000,'last_seq'=>2,'natural_ended'=>1,'begin_receipt_json'=>'{}']);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);
    return ['user'=>$user,'agent_id'=>$agent,'conversation_id'=>$cid,'workspace_id'=>$workspace,'album_id'=>$album,'recordings'=>$recordings,'site_id'=>$site,'now_ms'=>$nowMs,'clock_ms'=>$clock,
        'selectors'=>['workspace_id'=>$workspace,'period'=>'custom','start_date'=>gmdate('Y-m-d',intdiv($clock,1000)-86400),'end_date'=>gmdate('Y-m-d',intdiv($clock,1000)+86400),'timezone'=>'UTC','channel'=>'all','traffic'=>'audience','recording_id'=>'','album_id'=>0,'site_id'=>'']];
}
