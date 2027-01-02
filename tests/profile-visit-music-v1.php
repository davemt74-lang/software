<?php
declare(strict_types=1);

require_once __DIR__.'/fixtures/profile-visitor-speech-pa4a.php';
require_once dirname(__DIR__).'/includes/profile-visit-confirmation-v1.php';
require_once dirname(__DIR__).'/includes/profile-visit-music-v1.php';
require_once dirname(__DIR__).'/includes/music-discovery-profile-v1.php';

function valid_visibility(string $v): bool{return in_array($v,['public','members'],true);}
function can_view_visibility(string $v,?array $viewer): bool{return $v==='public'||($v==='members'&&$viewer);}
function visit_music_check(bool $ok,string $case): void
{
    if(!$ok)throw new RuntimeException('FAIL '.$case);
    $GLOBALS['checks']++;
}

$checks=0;
session_start();
ps_reset();
$p=db();
$ctx=ps_context();
$profile=$ctx['profile'];
$viewer=$ctx['visitor'];
$_SERVER['REQUEST_METHOD']='GET';
$ticket=vp3_profile_visit_ticket_v1($p,$profile,$viewer);
$visit=profile_runtime_record_view($p,$profile,$viewer);
$item=$p->query("SELECT * FROM profile_speech_items_pa4a WHERE kind='arrival'")->fetch(PDO::FETCH_ASSOC);
visit_music_check(!vp3_profile_visit_music_ready_v1($p)&&vp3_profile_visit_music_v1($p,$item)===[]&&!table_exists('profile_visit_music_v1'),'old schema reads stay optional');
vp3_profile_visit_music_install_v1($p);
vp3_profile_visit_music_install_v1($p);
visit_music_check(vp3_profile_visit_music_ready_v1($p),'idempotent upgrade');

// Local silent WAV and the actual canonical recording reader. No external songs.
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-visit-'.bin2hex(random_bytes(8)));
$base=STONEFELLOW_ROOT.'/uploads/artist-music/41';
mkdir($base,0700,true);
register_shutdown_function(static function()use($base){
    unlink($base.'/silent.wav');
    foreach([$base,dirname($base),dirname($base,2),STONEFELLOW_ROOT] as $path)rmdir($path);
});
file_put_contents($base.'/silent.wav','RIFF'.pack('V',64036).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',64000).str_repeat("\0",64000));
foreach([
    'artist_workspaces_v181(id INTEGER PRIMARY KEY,artist_user_id INTEGER)',
    'music_recordings_v1(recording_id CHAR(36),workspace_id INTEGER,catalog_track_id INTEGER,source_track_id INTEGER,work_id CHAR(36),current_asset_id CHAR(36),archived_at DATETIME)',
    'music_works_v1(work_id CHAR(36),workspace_id INTEGER)',
    'music_assets_v1(asset_id CHAR(36),recording_id CHAR(36),workspace_id INTEGER,stored_path TEXT)',
    'artist_catalog_tracks_v181(id INTEGER,workspace_id INTEGER,source_track_id INTEGER,title TEXT,is_published INTEGER,visibility VARCHAR(20),audio_path TEXT)',
    'tracks(id INTEGER,workspace_id INTEGER,owner_user_id INTEGER,is_published INTEGER,visibility VARCHAR(20))'
] as $ddl)$p->exec('CREATE TABLE '.$ddl);
$p->exec("INSERT INTO artist_workspaces_v181 VALUES(41,1),(42,2)");
$p->exec("INSERT INTO music_works_v1 VALUES('work',41)");
$artist=vp3_music_discovery_artist_v1($p,41,$viewer);
$tracks=[];
foreach([10,11,12] as $id){
    $p->exec("INSERT INTO artist_catalog_tracks_v181 VALUES($id,41,NULL,'Track $id',1,'public','/uploads/artist-music/41/silent.wav')");
    $p->exec("INSERT INTO music_recordings_v1 VALUES('rec$id',41,$id,NULL,'work','asset$id',NULL)");
    $p->exec("INSERT INTO music_assets_v1 VALUES('asset$id','rec$id',41,'/uploads/artist-music/41/silent.wav')");
    if($id!==12)$tracks[]=vp3_music_discovery_recording_v1($p,$artist,$id,$viewer);
}
$page=&$_SESSION['vp3_profile_visits_v1'][$ticket];
$page['music']=vp3_profile_visit_music_page_v1(41,$tracks);
$report=static fn(string $id='10',array $extra=[])=>vp3_profile_visit_music_report_v1($p,$profile,$viewer,
    $extra+['vp3_music_visit'=>$ticket,'catalog_track_id'=>$id]);
$_SERVER['REQUEST_METHOD']='POST';
visit_music_check(!$report(),'unconfirmed page cannot record a song');
$page['event_id']=$visit['profile_view_event_id'];
visit_music_check(!$report(),'no immediate play on render');
$GLOBALS['pa3Now']+=3100;
visit_music_check(!$report('12')&&!$report('10',['title'=>'forged'])&&!$report('10',['vp3_music_visit'=>str_repeat('0',32)]),'only a rendered native recording and confirmed receipt');
$cookie=$_COOKIE['sf_profile_conversation'];
$_COOKIE['sf_profile_conversation']=str_repeat('f',64);
visit_music_check(!$report(),'a different credential in the same CRM session cannot contribute');
$_COOKIE['sf_profile_conversation']=$cookie;
$_SERVER['HTTP_SEC_FETCH_SITE']='cross-site';
visit_music_check(!$report(),'cross-site reports denied');
unset($_SERVER['HTTP_SEC_FETCH_SITE']);
$page['music']['workspace_id']=42;
visit_music_check(!$report(),'another workspace cannot be credited');
$page['music']['workspace_id']=41;
$before=static fn()=>[pa3_count('profile_events'),pa3_count('notifications'),pa3_count('chat_messages'),
    $p->query('SELECT view_count FROM profile_visit_sessions')->fetchColumn(),$p->query('SELECT metadata_json FROM profile_events')->fetchColumn()];
$baseline=$before();
visit_music_check($report()&&$report()&&pa3_count('profile_visit_music_v1')===1,'same song and retries collapse');
visit_music_check(vp3_profile_visit_music_v1($p,$item)===['Track 10'],'only canonical titles projected');
$GLOBALS['pa3Now']++;
visit_music_check($report('11')&&vp3_profile_visit_music_v1($p,$item)===['Track 10','Track 11'],'another recording attaches to same arrival');
visit_music_check($before()===$baseline&&!table_exists('track_play_events'),'no new visits, alerts, posts or playback counters');
$card=ps_state()['items'][0];
visit_music_check($card['visit_activity']['songs']===['Track 10','Track 11']&&!str_contains($card['display_text'],'Track 10'),
    'authorized owner detail is separate from the announcement text');
foreach(['id','owner_user_id','source_event_id'] as $key){
    visit_music_check(vp3_profile_visit_music_v1($p,[$key=>999]+$item)===[],'wrong '.$key.' cannot read songs');
}
$p->exec("UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE id=10");
$p->exec("UPDATE artist_catalog_tracks_v181 SET visibility='members' WHERE id=11");
visit_music_check(!$report()&&!$report('11')&&vp3_profile_visit_music_v1($p,$item)===[],'revoked songs disappear');
$p->exec("UPDATE artist_catalog_tracks_v181 SET is_published=1,visibility='public'");
$page['until']=time()-1;
visit_music_check(!$report(),'expired page denied');
$page['until']=time()+1800;
$GLOBALS['pa3Now']+=VP3_PROFILE_SPEECH_ARRIVAL_MS_PA4A;
visit_music_check(!$report(),'expired arrival denied even from a valid page');
echo 'PROFILE_VISIT_MUSIC_V1=PASS ('.$checks." checks)\n";
