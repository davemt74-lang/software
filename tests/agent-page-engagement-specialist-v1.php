<?php
declare(strict_types=1);
define('VP3_COORDINATION_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-coordination-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-page-engagement-v1.php';
require_once dirname(__DIR__).'/includes/chat-settings-v237.php';
function get_tracks():array{return db()->query('SELECT * FROM tracks')->fetchAll(PDO::FETCH_ASSOC);}
function get_track_by_id(int $id):?array{foreach(get_tracks() as $track)if((int)$track['id']===$id)return $track;return null;}
function can_view_track(array $track,?array $viewer):bool{return (bool)$track['is_published'];}
$binding=vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null)['initiative_policy'];
coordination_fixture_calendar($pdo);
$scope=vp3_agent_page_scope_v1($pdo,$owner,7);
$read=fn($page)=>vp3_agent_page_opener_v1($pdo,$scope,$page);
$before=canvas_pipeline_count('chat_messages');
$calendar=$read('calendar.php');
canvas_pipeline_check($calendar!==null&&str_contains($calendar['text'],'Vendor launch rehearsal')
    &&!str_contains($calendar['text'],'OTHER_OWNER')&&str_contains($calendar['report_url'],'specialist=planning#finding-'),
    'Calendar opens the owner’s current Planning finding with its exact report anchor');
canvas_pipeline_check($read('scheduling.php')['token']===$calendar['token'],'Scheduling shares the current Calendar finding');
$pdo->exec("CREATE TABLE tracks(id INTEGER PRIMARY KEY,title TEXT,album TEXT,genre TEXT,mood TEXT,audio_path TEXT,is_published INTEGER);
    INSERT INTO tracks VALUES(71,'Summer Rain','Fixture','Pop','Calm','sample.wav',1)");
$sample=STONEFELLOW_ROOT.'/sample.wav';
file_put_contents($sample,'RIFF'.pack('V',44).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',8).str_repeat("\0",8));
try{$media=$read('media-library.php');}finally{unlink($sample);}
canvas_pipeline_check($media!==null&&str_contains($media['text'],'Summer Rain')&&!str_contains($media['text'],'rehearsal')
    &&str_contains($media['report_url'],'specialist=media#finding-'),'Media opens its own playable track finding');
canvas_pipeline_check($read('chat.php')===null&&$read('index.php')===null&&canvas_pipeline_count('chat_messages')===$before,
    'reading the opener creates no saved Chat turn and leaves unmapped pages alone');
$row=['state'=>'open','held'=>null,'proposed_action'=>'ask','timeline'=>[],'token'=>'first'];
$later=array_replace($row,['timeline'=>['Posted in Chat'=>'2026-12-09 17:30:00 UTC'],'token'=>'later']);
$held=array_replace($later,['held'=>['until_epoch'=>9999999999],'token'=>'held']);
$handled=array_replace($later,['scan_disposition'=>'already_handled','token'=>'handled']);
canvas_pipeline_check(vp3_agent_page_finding_v1([$held,$handled,$row,$later])['token']==='later','newest eligible finding wins over deferred and handled records');
echo "PAGE_SPECIALIST_ACCEPTANCE=PASS\n";
