<?php
declare(strict_types=1);

/** Seed only: injected connection and explicit identities, no authentication globals. */
require_once dirname(__DIR__,2).'/includes/music-song-metadata-v1.php';
require_once dirname(__DIR__,2).'/includes/music-workspace-resources-v330.php';
require_once dirname(__DIR__,2).'/includes/music-performance-chat-v1.php';

function music_performance_fixture_columns_v1(PDO $pdo,string $table,array $columns): void
{
    $existing=music_analytics_v1_columns($pdo,$table);
    foreach($columns as $column=>$type)if(!in_array($column,$existing,true))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$type);
}

function music_performance_fixture_v1(PDO $pdo,int $owner=1,int $agent=17,int $cid=170,?int $nowMs=null): array
{
    $nowMs??=(int)floor(microtime(true)*1000);$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';$id=$mysql?'BIGINT UNSIGNED':'INTEGER';
    $tables=[
        'artist_workspaces_v181'=>['id'=>$id.' PRIMARY KEY','artist_user_id'=>$id,'workspace_name'=>'VARCHAR(190)'],
        'artist_team_members'=>['artist_user_id'=>$id,'member_user_id'=>$id,'team_role'=>'VARCHAR(32)'],
        'tracks'=>['id'=>$id.' PRIMARY KEY','workspace_id'=>$id,'owner_user_id'=>$id,'title'=>'VARCHAR(190)','is_published'=>'INTEGER DEFAULT 0','visibility'=>"VARCHAR(32) DEFAULT 'public'",'audio_path'=>"VARCHAR(500) DEFAULT ''"],
        'artist_catalog_tracks_v181'=>['id'=>$id.' PRIMARY KEY','workspace_id'=>$id,'source_track_id'=>$id,'title'=>'VARCHAR(190)','album_id'=>$id,
            'album'=>"VARCHAR(190) DEFAULT ''",'is_published'=>'INTEGER DEFAULT 0','visibility'=>"VARCHAR(32) DEFAULT 'public'",'audio_path'=>"VARCHAR(500) DEFAULT ''"],
        'artist_catalog_albums_v181'=>['id'=>$id.' PRIMARY KEY','workspace_id'=>$id,'title'=>'VARCHAR(190)'],
        'music_listening_sessions_v1'=>['session_id'=>$id.' PRIMARY KEY','workspace_id'=>$id,'catalog_track_id'=>$id,'recording_id'=>'CHAR(36)','created_ms'=>'BIGINT','accepted_played_ms'=>'BIGINT','duration_ms'=>'BIGINT NULL','last_seq'=>'INTEGER','state'=>'VARCHAR(20)','expires_ms'=>'BIGINT','clipped'=>'INTEGER DEFAULT 0','muted_seen'=>'INTEGER DEFAULT 0','loop_seen'=>'INTEGER DEFAULT 0','listen_class'=>'VARCHAR(50)','source_url'=>'VARCHAR(500)','source_context'=>'VARCHAR(40)','source_provenance'=>'VARCHAR(50)','metric_version'=>'VARCHAR(50)'],
        'music_provider_sessions_v1'=>['session_id'=>$id.' PRIMARY KEY','site_id'=>'CHAR(36)','workspace_id'=>$id,'catalog_track_id'=>$id,'recording_id'=>'CHAR(36)','created_ms'=>'BIGINT','accepted_played_ms'=>'BIGINT','duration_ms'=>'BIGINT NULL','started_ms'=>'BIGINT NULL','state'=>'VARCHAR(20)','expires_ms'=>'BIGINT','clipped'=>'INTEGER DEFAULT 0','muted_seen'=>'INTEGER DEFAULT 0','loop_seen'=>'INTEGER DEFAULT 0','listen_class'=>'VARCHAR(50)','source_json'=>'TEXT','emitted_bytes'=>'BIGINT DEFAULT 0','reserved_bytes'=>'BIGINT DEFAULT 0','media_requests'=>'BIGINT DEFAULT 0','last_received_ms'=>'BIGINT'],
        'music_provider_sites_v1'=>['site_id'=>'CHAR(36) PRIMARY KEY','workspace_id'=>$id,'label'=>'VARCHAR(190)','origin'=>'VARCHAR(190)','status'=>'VARCHAR(24)','environment'=>'VARCHAR(24)','credential_expires_ms'=>'BIGINT','creator_user_id'=>$id],
        'music_provider_selections_v1'=>['site_id'=>'CHAR(36)','recording_id'=>'CHAR(36)'],
        'music_provider_delivery_v1'=>['session_id'=>$id,'finished_ms'=>'BIGINT NULL','emitted_bytes'=>'BIGINT NULL'],
        'track_play_sessions'=>['id'=>$id.' PRIMARY KEY','track_id'=>$id,'started_at'=>'DATETIME','listened_seconds'=>'INTEGER'],
    ];
    foreach($tables as $table=>$columns){
        $definitions=[];foreach($columns as $name=>$type)$definitions[]=$name.' '.$type;
        $pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.implode(',',$definitions).')'.$tail);
        music_performance_fixture_columns_v1($pdo,$table,array_map(static fn(string $type):string=>str_replace(' PRIMARY KEY','',$type),$columns));
    }
    // Older history fixtures contain a deliberately smaller metadata shape.
    foreach([
        'music_recordings_v1'=>['work_id'=>'CHAR(36)','revision'=>'INTEGER DEFAULT 1','metadata_json'=>"TEXT",'archived_at'=>'DATETIME NULL','created_at'=>'DATETIME NULL','updated_at'=>'DATETIME NULL'],
        'music_assets_v1'=>['source_fingerprint'=>"CHAR(64) DEFAULT ''",'sha256'=>'CHAR(64)','byte_size'=>'BIGINT','created_at'=>'DATETIME NULL'],
    ] as $table=>$columns)if(music_analytics_v1_columns($pdo,$table))music_performance_fixture_columns_v1($pdo,$table,$columns);
    foreach(music_song_metadata_v1_schema_statements($mysql?'mysql':'sqlite') as $sql)$pdo->exec($sql);
    $insert=static function(string $table,array $row)use($pdo):void{
        $row=array_intersect_key($row,array_flip(music_analytics_v1_columns($pdo,$table)));
        $q=$pdo->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')');$q->execute(array_values($row));
    };
    $workspace=330;$recording='11111111-1111-4111-a111-111111111111';$second='22222222-2222-4222-a222-222222222222';$site='33333333-3333-4333-a333-333333333333';
    $q=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE id=?');$q->execute([$workspace]);
    if(!$q->fetchColumn())$insert('artist_workspaces_v181',['id'=>$workspace,'artist_user_id'=>$owner,'workspace_name'=>'Performance Studio']);
    $date=gmdate('Y-m-d H:i:s',intdiv($nowMs,1000));
    foreach([[331,$recording,'Performance song'],[332,$second,'Second performance song']] as [$catalogId,$recordingId,$title]){
        $q=$pdo->prepare('SELECT recording_id FROM music_recordings_v1 WHERE recording_id=?');$q->execute([$recordingId]);if($q->fetchColumn())continue;
        $insert('tracks',['id'=>$catalogId,'workspace_id'=>$workspace,'owner_user_id'=>$owner,'title'=>$title,'is_published'=>1,'visibility'=>'public','audio_path'=>'','lyrics'=>'']);
        $insert('artist_catalog_tracks_v181',['id'=>$catalogId,'workspace_id'=>$workspace,'source_track_id'=>$catalogId,'title'=>$title,'album_id'=>null,'is_published'=>1,'visibility'=>'public','audio_path'=>'']);
        $insert('music_works_v1',['work_id'=>$recordingId,'workspace_id'=>$workspace,'title'=>$title,'revision'=>1,'metadata_json'=>'{}','created_at'=>$date,'updated_at'=>$date]);
        $insert('music_recordings_v1',['recording_id'=>$recordingId,'workspace_id'=>$workspace,'catalog_track_id'=>$catalogId,'source_track_id'=>$catalogId,'work_id'=>$recordingId,'current_asset_id'=>null,'revision'=>1,
            'metadata_json'=>'{"rights_notes":"PRIVATE RIGHTS","contact_email":"private@example.test"}','archived_at'=>null,'created_at'=>$date,'updated_at'=>$date]);
    }
    $q=$pdo->prepare('SELECT site_id FROM music_provider_sites_v1 WHERE site_id=?');$q->execute([$site]);
    if(!$q->fetchColumn())$insert('music_provider_sites_v1',['site_id'=>$site,'workspace_id'=>$workspace,'label'=>'Artist site','origin'=>'https://artist.example.test','status'=>'revoked','environment'=>'production','credential_expires_ms'=>$nowMs+86400000,'creator_user_id'=>$owner]);
    $base=['workspace_id'=>$workspace,'catalog_track_id'=>331,'recording_id'=>$recording,'duration_ms'=>20000,'last_seq'=>2,'state'=>'ended','clipped'=>0,'muted_seen'=>0,'loop_seen'=>0,'listen_class'=>'audience','source_url'=>'https://vp3.example.test/player.php','source_context'=>'player','source_provenance'=>'same_origin_referrer_match','metric_version'=>MUSIC_LISTENING_V1_METRIC];
    foreach([[3301,2,20000,20000],[3302,2,15000,null],[3303,32,5000,20000]] as [$session,$days,$played,$duration]){
        $q=$pdo->prepare('SELECT session_id FROM music_listening_sessions_v1 WHERE session_id=?');$q->execute([$session]);if($q->fetchColumn())continue;
        $at=$nowMs-$days*86400000;
        $insert('track_play_sessions',['id'=>$session,'track_id'=>331,'user_id'=>$owner,'session_token'=>hash('sha256','performance-session-'.$session),
            'listener_hash'=>hash('sha256','performance-listener'),'started_at'=>gmdate('Y-m-d H:i:s',intdiv($at,1000)),'listened_seconds'=>$played/1000]);
        $insert('music_listening_sessions_v1',array_replace($base,['session_id'=>$session,'created_ms'=>$at,'expires_ms'=>$at+86400000,'accepted_played_ms'=>$played,'duration_ms'=>$duration,
            'listener_key'=>hash('sha256','performance-listener'),'play_id'=>sprintf('55555555-5555-4555-a555-%012d',$session),'request_hash'=>hash('sha256','performance-'.$session),
            'requested_track_id'=>331,'asset_id'=>null,'identity_status'=>'mapped','asset_binding'=>'catalog_snapshot_unverified_delivery','duration_source'=>'server_mp3_probe',
            'source_reason'=>'fixture','last_received_ms'=>$at+$played,'position_ms'=>$played,'natural_ended'=>1,'start_receipt_json'=>'{}']));
    }
    $q=$pdo->prepare('SELECT session_id FROM music_provider_sessions_v1 WHERE session_id=?');$q->execute([3304]);
    if(!$q->fetchColumn()){
        $at=$nowMs-2*86400000;
        $insert('music_provider_sessions_v1',['session_id'=>3304,'site_id'=>$site,'workspace_id'=>$workspace,'catalog_track_id'=>332,'recording_id'=>$second,
            'created_ms'=>$at,'accepted_played_ms'=>10000,'duration_ms'=>20000,'started_ms'=>$at,'state'=>'ended','expires_ms'=>$at+86400000,
            'clipped'=>0,'muted_seen'=>0,'loop_seen'=>0,'listen_class'=>'public_anonymous_unclassified',
            'source_json'=>json_encode(['verified_origin'=>'https://artist.example.test','url'=>'https://artist.example.test/track/public-performance?PRIVATE-QUERY','surface'=>'player']),
            'emitted_bytes'=>1000,'reserved_bytes'=>1500,'media_requests'=>1,'last_received_ms'=>$at+10000]);
    }
    $q=$pdo->prepare('SELECT id FROM track_play_sessions WHERE id=?');$q->execute([3305]);
    if(!$q->fetchColumn())$insert('track_play_sessions',['id'=>3305,'track_id'=>331,'user_id'=>$owner,
        'session_token'=>hash('sha256','performance-legacy-session'),'listener_hash'=>hash('sha256','performance-legacy-listener'),
        'started_at'=>gmdate('Y-m-d H:i:s',intdiv($nowMs-2*86400000,1000)),'listened_seconds'=>12]);
    vp3_music_performance_schema_v1($pdo);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);if(!$user)throw new RuntimeException('Seed the explicit owner in the host fixture first.');
    return ['workspace_id'=>$workspace,'recording_id'=>$recording,'second_recording_id'=>$second,'site_id'=>$site,
        'owner_user_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$cid,'now_ms'=>$nowMs,'user'=>$user];
}
