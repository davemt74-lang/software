<?php
declare(strict_types=1);

/** Additive data fixture for an existing actual music Chat host. Authentication
 * is supplied by the host. Canonical work/recording/assets use the legacy importer
 * and displayed results/playlists use their real production storage and binder. */
require_once dirname(__DIR__,2).'/includes/music-discovery-v1.php';
require_once dirname(__DIR__,2).'/includes/music-catalog.php';

function music_discovery_fixture_columns_v1(PDO $pdo,string $table,array $columns): void
{
    $existing=music_song_metadata_v1_columns($pdo,$table);
    foreach($columns as $name=>$type)if(!in_array($name,$existing,true))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$name.' '.$type);
}

function music_discovery_fixture_bound_v1(PDO $pdo,array $items,string $key,bool $playlist=false,int $cid=42,int $agent=7): array
{
    $user=current_user();$result=vp3_music_chat_result_store_v1($pdo,$user,$agent,$cid,$key,hash('sha256',$key),$items,
        ['intent'=>$playlist?'playlist':'show','source'=>count(array_unique(array_column($items,'source')))===1?$items[0]['source']:'both',
            'requested_count'=>count($items),'create_playlist'=>$playlist,'title'=>'Discovery source']);
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message) VALUES(?,'assistant','Your music selection is ready.')")->execute([$cid]);$message=(int)$pdo->lastInsertId();
    $result=vp3_music_chat_result_bind_v1($pdo,$user,$agent,$cid,$result['result_id'],$message);
    $pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode(['music_chat_v1'=>vp3_music_chat_result_reference_v1($result)],JSON_THROW_ON_ERROR),$message]);
    return $result;
}

function music_discovery_fixture_v1(PDO $pdo): array
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    music_discovery_fixture_columns_v1($pdo,'artist_workspaces_v181',[
        'workspace_name'=>"VARCHAR(190) DEFAULT 'Fixture studio'",'profile_slug'=>'VARCHAR(190)','bio'=>'TEXT',
        'profile_image_path'=>"VARCHAR(500) DEFAULT ''",'cover_image_path'=>"VARCHAR(500) DEFAULT ''",'website_url'=>"VARCHAR(500) DEFAULT ''",'instagram_url'=>"VARCHAR(500) DEFAULT ''",'tiktok_url'=>"VARCHAR(500) DEFAULT ''",'youtube_url'=>"VARCHAR(500) DEFAULT ''",'spotify_url'=>"VARCHAR(500) DEFAULT ''",'apple_music_url'=>"VARCHAR(500) DEFAULT ''",
    ]);
    music_discovery_fixture_columns_v1($pdo,'tracks',['album_id'=>'BIGINT','description'=>'TEXT','credits'=>'TEXT','lyrics'=>'TEXT',
        'cover_path'=>"VARCHAR(500) DEFAULT ''",'energy'=>"VARCHAR(20) DEFAULT ''",'tempo_bpm'=>'DECIMAL(10,2)','keywords'=>"VARCHAR(500) DEFAULT ''"]);
    $tables=[
        'artist_catalog_tracks_v181'=>"id BIGINT NOT NULL PRIMARY KEY,workspace_id BIGINT NOT NULL,source_track_id BIGINT,title VARCHAR(190),album_id BIGINT,album VARCHAR(190) DEFAULT '',description TEXT,genre VARCHAR(190) DEFAULT '',duration_seconds INT DEFAULT 60,track_number INT DEFAULT 0,audio_path VARCHAR(500),cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,is_published INT DEFAULT 1,visibility VARCHAR(30) DEFAULT 'public',updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_albums_v181'=>"id BIGINT NOT NULL PRIMARY KEY,workspace_id BIGINT NOT NULL,source_album_id BIGINT,title VARCHAR(190),description TEXT,release_date DATE,cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,is_published INT DEFAULT 1,visibility VARCHAR(30) DEFAULT 'public',sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'albums'=>"id BIGINT NOT NULL PRIMARY KEY,workspace_id BIGINT,title VARCHAR(190),is_published INT DEFAULT 1,visibility VARCHAR(30) DEFAULT 'public'",
    ];
    foreach($tables as $table=>$columns)$pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.$columns.')'.$tail);
    music_discovery_fixture_columns_v1($pdo,'artist_catalog_tracks_v181',['album_id'=>'BIGINT','album'=>"VARCHAR(190) DEFAULT ''",'description'=>'TEXT','genre'=>"VARCHAR(190) DEFAULT ''",'duration_seconds'=>'INT DEFAULT 60','track_number'=>'INT DEFAULT 0','cover_path'=>"VARCHAR(500) DEFAULT ''",'cover_photo_id'=>'BIGINT','updated_at'=>'DATETIME']);
    foreach(['artist_catalog_photos_v181','artist_catalog_merch_v181','artist_catalog_shows_v181','artist_posts_v181','artist_release_plans_v181','artist_workspace_track_favorites_v181','artist_workspace_playlist_tracks_v181','artist_workspace_saved_shows_v181','artist_workspace_saved_photos_v181'] as $table)
        if(!table_exists($table))$pdo->exec('CREATE TABLE '.$table.' (id BIGINT PRIMARY KEY)'.$tail);
    music_song_metadata_v1_install($pdo);
    $pdo->exec("UPDATE users SET display_name='Dawn Ensemble' WHERE id IN(11,22)");
    $pdo->exec("UPDATE user_profiles SET username='dawn-ensemble',is_public=1 WHERE user_id=11");
    $pdo->exec("UPDATE user_profiles SET username='other-dawn',is_public=1 WHERE user_id=22");
    $album=$pdo->prepare('INSERT INTO artist_catalog_albums_v181(id,workspace_id,title,release_date,is_published,visibility) VALUES(?,?,?,?,?,?)');
    for($i=1;$i<=65;++$i)$album->execute([$i,14,'Album '.$i,'2026-01-01',1,'public']);
    $album->execute([90,14,'SECRET UNPUBLISHED ALBUM','2026-01-01',0,'public']);$album->execute([91,14,'Members album','2026-01-01',1,'members']);$album->execute([92,15,'Other artist album','2026-01-01',1,'public']);
    for($i=1001;$i<=1200;++$i)$album->execute([$i,14,'PRIVATE FILTERED ALBUM '.$i,null,1,'private']);
    $album->execute([1201,14,'Beyond filtered albums',null,1,'public']);
    $track=$pdo->prepare('INSERT INTO tracks(id,owner_user_id,workspace_id,title,album,album_id,genre,mood,audio_path,duration,is_published,visibility,lyrics) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $catalog=$pdo->prepare('INSERT INTO artist_catalog_tracks_v181(id,workspace_id,source_track_id,title,album_id,album,description,audio_path,is_published,visibility) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $add=static function(int $id,int $source,string $title,int $albumId=1,string $visibility='public',int $published=1,int $wid=14,int $owner=11,string $path='native.wav')use($pdo,$track,$catalog):void{
        $q=$pdo->prepare('SELECT id FROM tracks WHERE id=?');$q->execute([$source]);
        if(!$q->fetchColumn())$track->execute([$source,$owner,$wid,$title,'Album '.$albumId,$albumId,'Ambient','calm',$path,'1:00',$published,$visibility,'PRIVATE LYRICS '.$source]);
        else $pdo->prepare('UPDATE tracks SET owner_user_id=?,workspace_id=?,title=?,album=?,album_id=?,audio_path=?,is_published=?,visibility=?,lyrics=? WHERE id=?')->execute([$owner,$wid,$title,'Album '.$albumId,$albumId,$path,$published,$visibility,'PRIVATE LYRICS '.$source,$source]);
        $catalog->execute([$id,$wid,$source,$title,$albumId,'Album '.$albumId,'Public recording description',$path,$published,$visibility]);
    };
    $add(141,41,'Native Midnight');$add(142,42,'First Light');
    for($i=1;$i<=110;++$i)$add(200+$i,2000+$i,'Discovery recording '.$i,1+(($i-1)%65));
    $add(401,2401,'Public song with a private album',90);$add(402,2402,'Member recording',91,'members');
    $add(403,2403,'Unpublished recording',1,'public',0);$add(404,2404,'Archived recording');
    $add(405,2405,'Missing audio',1,'public',1,14,11,'missing-discovery.wav');
    $add(406,2406,'Broken backing');$add(407,2407,'Public song under unpublished backing');
    $add(501,2501,'Other Dawn recording',92,'public',1,15,22);
    for($i=1001;$i<=1200;++$i)$add($i,4000+$i,'PRIVATE FILTERED RECORDING '.$i,1,'private');
    $add(1201,5201,'Beyond filtered recordings');
    $rows=$pdo->query('SELECT * FROM artist_catalog_tracks_v181 ORDER BY workspace_id,id')->fetchAll(PDO::FETCH_ASSOC);
    foreach([14,15] as $wid)music_catalog_transaction($pdo,$wid,static function()use($pdo,$rows,$wid):void{
        foreach($rows as $row)if((int)$row['workspace_id']===$wid&&!music_song_metadata_v1_row($pdo,$wid,(int)$row['id']))music_song_metadata_v1_import_legacy($pdo,$row);
    });
    $pdo->exec("UPDATE music_recordings_v1 SET archived_at='2026-11-01 00:00:00' WHERE catalog_track_id=404");
    $pdo->exec('UPDATE tracks SET workspace_id=15 WHERE id=2406');$pdo->exec('UPDATE tracks SET is_published=0 WHERE id=2407');
    // Deliberate album order differs from catalog identity order and spans a
    // complete page. A filtered, unmapped cursor row exercises empty segments.
    $pdo->exec("UPDATE artist_catalog_tracks_v181 SET album_id=65,album='Album 65',track_number=236-id,genre='Ambient' WHERE id BETWEEN 201 AND 235");
    $pdo->exec("UPDATE tracks SET album_id=65,album='Album 65' WHERE id BETWEEN 2001 AND 2035");
    $pdo->exec("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,source_track_id,title,album_id,is_published,visibility) VALUES(999,14,NULL,'PRIVATE CURSOR ADDRESS',1,0,'private')");
    $metadata=music_song_metadata_v1_row($pdo,14,141);$private=json_decode($metadata['metadata_json'],true,64,JSON_THROW_ON_ERROR);$private['rights_notes']='PRIVATE RIGHTS SENTINEL';$private['contact_email']='private@example.test';
    $pdo->prepare('UPDATE music_recordings_v1 SET metadata_json=? WHERE recording_id=?')->execute([json_encode($private,JSON_THROW_ON_ERROR),$metadata['recording_id']]);
    $video=['source'=>'youtube','source_id'=>'vp300000001','expires_at'=>time()+1800,'youtube_video'=>['video_id'=>'vp300000001','title'=>'Verified video','channel_title'=>'Dawn Ensemble','thumbnail_url'=>'https://i.ytimg.com/vi/vp300000001/mqdefault.jpg','made_for_kids'=>false,'music_category'=>true]];
    $result=music_discovery_fixture_bound_v1($pdo,[['source'=>'vp3','source_id'=>'41'],$video,['source'=>'vp3','source_id'=>'2501'],['source'=>'vp3','source_id'=>'45']],'discovery-result');
    $saved=music_discovery_fixture_bound_v1($pdo,[['source'=>'vp3','source_id'=>'41'],$video],'discovery-playlist',true);
    $selections=[];foreach(['native'=>0,'youtube'=>1,'other'=>2,'legacy'=>3] as $name=>$index)$selections[$name]=['kind'=>'result','result_id'=>$result['result_id'],'revision'=>$result['revision'],'index'=>$index];
    $selections['playlist']=['kind'=>'playlist','playlist_id'=>$saved['playlist']['id'],'revision'=>$saved['playlist']['revision'],'index'=>0];
    $selections['playlist_youtube']=$selections['playlist'];$selections['playlist_youtube']['index']=1;
    return ['owner_user_id'=>11,'agent_id'=>7,'conversation_id'=>42,'workspace_id'=>14,'artist_user_id'=>11,
        'result'=>$result,'playlist'=>$saved,'selections'=>$selections,'late_track_id'=>310,'late_album_id'=>65,'recording_id'=>$metadata['recording_id'],
        'profile'=>['user_id'=>11,'username'=>'dawn-ensemble','is_public'=>1,'is_active'=>1]];
}

/** Historical, completed canonical worker records. No worker/provider behavior
 * is replaced: the real result, receipt, provenance and read validators are used.
 * Two exact artists intentionally share a display name. Historical bookmark
 * provenance, rather than the current name or listening-interest window, binds
 * each result to its original workspace. */
function music_discovery_research_fixture_v1(PDO $pdo,array $seed): array
{
    require_once dirname(__DIR__,2).'/includes/agent-media-research-v1.php';
    require_once dirname(__DIR__,2).'/includes/agent-initiative-native-music-v1.php';
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $tables=[
        'agent_workflow_runs'=>'id BIGINT PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_id BIGINT,workflow_type VARCHAR(30),source_kind VARCHAR(40),capability_key VARCHAR(80),execution_target VARCHAR(30),status VARCHAR(30),goal TEXT',
        'agent_workflow_actions'=>'id BIGINT PRIMARY KEY,run_id BIGINT NOT NULL,owner_user_id INT UNSIGNED NOT NULL,sequence_no INT,action_key VARCHAR(80),capability_key VARCHAR(80),execution_target VARCHAR(30),status VARCHAR(30),attempt_count INT,result_json TEXT,completed_at DATETIME,updated_at DATETIME',
        'agent_workflow_receipts'=>'id BIGINT PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,run_id BIGINT NOT NULL,action_id BIGINT NOT NULL,attempt_no INT,executor VARCHAR(30),status VARCHAR(30),result_json TEXT',
        'user_data_policies'=>'id BIGINT PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,resource_type VARCHAR(60),resource_id VARCHAR(100),audience_scope VARCHAR(30),owner_agents_allowed INT,profile_agent_allowed INT,stonefellow_shared INT',
        'user_agent_data_rules'=>'agent_id BIGINT UNSIGNED NOT NULL,resource_type VARCHAR(60),resource_id VARCHAR(100),access_mode VARCHAR(20),PRIMARY KEY(agent_id,resource_type,resource_id)',
    ];
    foreach($tables as $table=>$columns)$pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.$columns.')'.$tail);
    $q=$pdo->prepare("SELECT access_mode FROM user_agent_data_rules WHERE agent_id=7 AND resource_type='knowledge' AND resource_id='playback-history'");$q->execute();
    if($q->fetchColumn()===false)$pdo->exec("INSERT INTO user_agent_data_rules VALUES(7,'knowledge','playback-history','allow')");
    vp3_media_research_schema_v1($pdo);vp3_native_music_research_save_v1($pdo,11,true);
    $scope=vp3_media_research_scope_v1($pdo,current_user(),7,42);$out=['matching'=>[],'other'=>[]];
    // One fixture clock keeps the asserted historical order across a wall-clock second boundary.
    $fixtureNow=time();
    foreach(range(1,24) as $i){
        $own=$i<=2;$wid=$own?14:15;$artist=$own?11:22;$username=$own?'dawn-ensemble':'other-dawn';$id=10000+$i;
        $at=$fixtureNow-($own?31*86400+$i:1800+$i);$checked=gmdate('Y-m-d\TH:i:s\Z',$at);$ref='native-artist-interest:'.hash('sha256','dawn ensemble');
        $revision=hash('sha256','historical-native-discovery-'.$id);$url='https://research.example/native-'.$wid.'/result-'.$id;
        $draft='A public performance listing was checked. Confirm its current availability before making plans.';
        $source=['source'=>'artist-web:'.hash('sha256',$url),'url'=>$url,'title'=>'Public performance listing '.$id,
            'coverage'=>'page_excerpt','checked_at'=>$checked,'evidence_hash'=>hash('sha256','Historical checked page '.$id)];
        $work=vp3_initiative_research_tool_result_v1(['draft'=>$draft,'sources'=>[$source],
            'tool_receipt'=>vp3_tool_receipt_v1('artist.research','search','read_complete','',0,1),
            'output'=>['type'=>'initiative_artist_research','status'=>'read_complete','reason'=>'','checked_at'=>$checked,'source_ref'=>$ref,'source_revision'=>$revision]]);
        if($work===null)throw new RuntimeException('Canonical discovery research fixture result was rejected.');
        $goal=['binding'=>['owner_user_id'=>11,'agent_id'=>7,'conversation_id'=>43],'tool'=>'artist.research','primary'=>$ref,'sources'=>[$ref=>$revision],'report'=>false,'focus'=>'overview'];
        $result=['effect_state'=>'private_draft_ready','initiative_draft'=>$draft,'initiative_tool_result'=>$work,'initiative_delivery'=>'private','initiative_message_id'=>0];
        $json=json_encode($result,JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO agent_workflow_runs(id,owner_user_id,agent_id,workflow_type,source_kind,capability_key,execution_target,status,goal) VALUES(?,11,7,'initiative','agent_initiative','initiative.prepare','cloud','completed',?)")->execute([$id,json_encode($goal,JSON_THROW_ON_ERROR)]);
        $pdo->prepare("INSERT INTO agent_workflow_actions(id,run_id,owner_user_id,sequence_no,action_key,capability_key,execution_target,status,attempt_count,result_json,completed_at,updated_at) VALUES(?,?,11,1,'initiative.prepare','initiative.prepare','cloud','completed',1,?,?,?)")->execute([$id,$id,$json,gmdate('Y-m-d H:i:s',$at),gmdate('Y-m-d H:i:s',$at)]);
        $pdo->prepare("INSERT INTO agent_workflow_receipts(id,owner_user_id,run_id,action_id,attempt_no,executor,status,result_json) VALUES(?,11,?,?,1,'cloud','completed',?)")->execute([$id,$id,$id,$json]);
        $reference=['kind'=>'initiative','run_id'=>$id];$canonical=vp3_media_research_initiative_v1($pdo,$scope,$reference);
        $proof=vp3_media_research_provenance_v1($pdo,$scope,$canonical,['title'=>'Dawn Ensemble','url'=>url('/'.$username),
            'archive_identity'=>['workspace_id'=>$wid,'artist_user_id'=>$artist]]);
        $saved=substr(hash('sha256','discovery-research-'.$id),0,32);
        $pdo->prepare('INSERT INTO media_research_saved_v1(id,owner_user_id,agent_id,reference_key,source_kind,source_id,result_hash,origin_conversation_id,provenance_json,revision,saved,created_at,updated_at) VALUES(?,11,7,?,?,?,?,?,?,1,1,?,?)')
            ->execute([$saved,vp3_media_research_hash_v1($reference),'initiative',$id,$canonical['result_hash'],43,json_encode($proof,JSON_THROW_ON_ERROR),$at,$at]);
        $read=vp3_media_research_read_v1($pdo,current_user(),7,42,$reference);
        $out[$own?'matching':'other'][]=['reference'=>$reference,'result_hash'=>$read['result_hash'],'saved_id'=>$saved,'proof'=>$proof];
    }
    return $out;
}

/** Fresh unbookmarked result with real current native-interest evidence. The
 * caller explicitly installs the existing native listening fixture first. */
function music_discovery_research_current_fixture_v1(PDO $pdo,array $research): array
{
    $now=time();$q=$pdo->prepare("INSERT INTO track_play_sessions(session_token,track_id,user_id,listener_hash,source_context,started_at,last_event_at,listened_seconds,qualified_play) VALUES(?,?,11,?,'player',?,?,65,1)");
    foreach([41=>3600,42=>1200] as $track=>$age)$q->execute([bin2hex(random_bytes(32)),$track,hash('sha256','discovery-listening-fixture'),gmdate('Y-m-d H:i:s',$now-$age),gmdate('Y-m-d H:i:s',$now-$age+65)]);
    $scope=vp3_media_research_scope_v1($pdo,current_user(),7,42);$ref='native-artist-interest:'.hash('sha256','dawn ensemble');$coverage=[];
    $sources=vp3_initiative_native_music_evidence_v1($pdo,$scope,new DateTimeImmutable('now',new DateTimeZone('UTC')),[$ref],$coverage,true);
    $source=$sources[$ref]??null;if(!$source)throw new RuntimeException('Current native discovery evidence is unavailable: '.json_encode($coverage));
    $old=$research['matching'][0]['reference']['run_id'];$q=$pdo->prepare('SELECT r.goal,a.result_json FROM agent_workflow_runs r JOIN agent_workflow_actions a ON a.run_id=r.id WHERE r.id=?');$q->execute([$old]);$row=$q->fetch(PDO::FETCH_ASSOC);
    $goal=json_decode($row['goal'],true,64,JSON_THROW_ON_ERROR);$result=json_decode($row['result_json'],true,64,JSON_THROW_ON_ERROR);
    $id=(int)$pdo->query('SELECT MAX(id) FROM agent_workflow_runs')->fetchColumn()+1;$checked=gmdate('Y-m-d\TH:i:s\Z',$now-1);
    $goal['sources'][$ref]=$source['revision'];$result['initiative_tool_result']['output']['source_revision']=$source['revision'];$result['initiative_tool_result']['output']['checked_at']=$checked;
    foreach($result['initiative_tool_result']['sources'] as &$entry)$entry['checked_at']=$checked;unset($entry);
    $result['initiative_tool_result']=vp3_initiative_research_tool_result_v1($result['initiative_tool_result']);
    if($result['initiative_tool_result']===null)throw new RuntimeException('Fresh canonical discovery research was rejected.');
    $json=json_encode($result,JSON_THROW_ON_ERROR);$at=gmdate('Y-m-d H:i:s',$now-1);
    $pdo->prepare("INSERT INTO agent_workflow_runs(id,owner_user_id,agent_id,workflow_type,source_kind,capability_key,execution_target,status,goal) VALUES(?,11,7,'initiative','agent_initiative','initiative.prepare','cloud','completed',?)")->execute([$id,json_encode($goal,JSON_THROW_ON_ERROR)]);
    $pdo->prepare("INSERT INTO agent_workflow_actions(id,run_id,owner_user_id,sequence_no,action_key,capability_key,execution_target,status,attempt_count,result_json,completed_at,updated_at) VALUES(?,?,11,1,'initiative.prepare','initiative.prepare','cloud','completed',1,?,?,?)")->execute([$id,$id,$json,$at,$at]);
    $pdo->prepare("INSERT INTO agent_workflow_receipts(id,owner_user_id,run_id,action_id,attempt_no,executor,status,result_json) VALUES(?,11,?,?,1,'cloud','completed',?)")->execute([$id,$id,$id,$json]);
    return vp3_media_research_read_v1($pdo,current_user(),7,42,['kind'=>'initiative','run_id'=>$id]);
}
