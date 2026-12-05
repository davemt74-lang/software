<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/video-export-render-v1.php';
require_once dirname(__DIR__).'/includes/video-export-chat-v1.php';

function db(): PDO {return $GLOBALS['pdo'];}
function url(string $path): string {return '/vp3'.$path;}
function table_exists(string $name): bool {return schema_metadata_table_exists(db(),$name);}
function has_permission(string $permission,?array $user=null): bool {return !empty($user['is_active']);}
function setting(string $key,mixed $default=''): mixed {
    $q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);return $q->fetchColumn()?:$default;
}
function video_export_check(bool $result,string $label):void {
    if(!$result)throw new LogicException($label);
    echo 'PASS '.$label.PHP_EOL;$GLOBALS['video_export_cases']++;
}
function video_export_reject(callable $work,int $status,string $label):void {
    try{$work();}catch(RuntimeException $error){video_export_check($error->getCode()===$status,$label);return;}
    throw new LogicException($label.' was accepted');
}

function video_export_connect(string $dsn): PDO {
    $pdo=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') $pdo->exec('SET SESSION innodb_lock_wait_timeout=10');
    else {
        $pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
        $pdo->exec('PRAGMA foreign_keys=ON');
    }
    return $pdo;
}

if (in_array($argv[1]??'',['--claim','--deliver','--attach-production','--revision-mutate','--revision-deliver','--review-deliver'],true)) {
    $pdo=video_export_connect(trim((string)fgets(STDIN)));
    if (in_array($argv[1],['--attach-production','--revision-mutate','--revision-deliver','--review-deliver'],true)) {
        $command=json_decode((string)fgets(STDIN),true,32,JSON_THROW_ON_ERROR);
        define('STONEFELLOW_ROOT',$command['root']);
        require_once dirname(__DIR__).'/includes/production-desk-v1.php';
        require_once dirname(__DIR__).'/includes/production-video-revision-chat-v1.php';
    }
    echo "READY\n";fflush(STDOUT);
    if (trim((string)fgets(STDIN))!=='GO') exit(1);
    $result = [];
    if ($argv[1]==='--claim') $result=vp3_video_export_claim_v1($pdo);
    elseif ($argv[1]==='--deliver') vp3_video_export_chat_flush_v1($pdo);
    elseif ($argv[1]==='--revision-mutate') $result=vp3_desk_call_v1($pdo,$command['actor'],$command['action'],$command['input'],static fn()=>true);
    elseif ($argv[1]==='--revision-deliver') vp3_desk_video_revision_chat_flush_v1($pdo);
    elseif ($argv[1]==='--review-deliver') {
        require_once dirname(__DIR__).'/includes/production-video-review-chat-v1.php';
        vp3_desk_video_review_chat_flush_v1($pdo,2,0,10);
    }
    else $result=vp3_desk_call_v1($pdo,1,'video_attach',$command['input'],static fn()=>true);
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

function video_export_compete(string $dsn,string $mode,array $commands=[]): array
{
    $writers=[];
    try {
        for ($i=0;$i<2;$i++) {
            $pipes=[];
            $process=proc_open([PHP_BINARY,__FILE__,$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('Could not start a competing MySQL worker.');
            $writers[]=[$process,$pipes];
            stream_set_timeout($pipes[1],20);
            fwrite($pipes[0],$dsn.PHP_EOL);
            if ($commands) fwrite($pipes[0],json_encode($commands[$i],JSON_THROW_ON_ERROR).PHP_EOL);
            fflush($pipes[0]);
            if (trim((string)fgets($pipes[1]))!=='READY') throw new RuntimeException('MySQL worker did not start.');
        }
        foreach ($writers as [, $pipes]) {fwrite($pipes[0],"GO\n");fclose($pipes[0]);}
        $results=[];
        foreach ($writers as [$process,$pipes]) {
            $results[]=json_decode((string)fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
            $error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            if (proc_close($process)!==0||$error!=='') throw new RuntimeException('MySQL worker failed: '.$error);
        }
        return $results;
    } finally {
        foreach ($writers as [$process,$pipes]) {
            if (is_resource($process)) proc_terminate($process);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        }
    }
}

$video_export_cases=0;
$mysql=($argv[1]??'')==='--mysql';
$dsn='sqlite::memory:';
if ($mysql) {
    $serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');
    if (!str_starts_with($serverDsn,'mysql:')) throw new RuntimeException('VP3_TEST_MYSQL_DSN is required.');
    $server=video_export_connect($serverDsn);
    $database='vp3_video_export_'.bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS `'.$database.'`'));
    $dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',$serverDsn),';').';dbname='.$database;
}
$pdo=video_export_connect($dsn);
$engine=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci':'';
$identity=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY';
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,display_name VARCHAR(100),is_active INTEGER)'.$engine);
$pdo->exec("INSERT INTO users VALUES(1,'Owner',1),(2,'Other owner',1)");
$pdo->exec('CREATE TABLE settings(setting_key VARCHAR(120) PRIMARY KEY,setting_value TEXT)'.$engine);
$pdo->exec("CREATE TABLE chat_conversations(id {$identity},user_id INT UNSIGNED,user_agent_id INT UNSIGNED NULL,
    artist_workspace_id INT UNSIGNED NULL,team_workspace_id INT UNSIGNED NULL,is_shared SMALLINT DEFAULT 0,
    title VARCHAR(190),updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)".$engine);
$pdo->exec("CREATE TABLE chat_messages(id {$identity},conversation_id BIGINT UNSIGNED,user_id INT UNSIGNED,
    role VARCHAR(20),message TEXT,context_json TEXT)".$engine);
$pdo->exec("INSERT INTO chat_conversations(id,user_id,title,is_shared,updated_at) VALUES
    (8,1,'Private origin',0,'2026-01-01'),(9,1,'Shared Chat',1,'2026-12-01'),
    (10,2,'Outsider Chat',0,'2026-12-01'),(11,1,'Other private Chat',0,'2025-01-01')");
vp3_phone_schema_v1($pdo);
vp3_phone_chat_schema_v1($pdo);
$pdo->exec("CREATE TABLE video_editor_projects(id {$identity},user_id INT UNSIGNED,title VARCHAR(190),settings_json TEXT,timeline_json MEDIUMTEXT,created_at DATETIME,updated_at DATETIME)".$engine);
$pdo->exec("CREATE TABLE user_media_assets(id {$identity},user_id INT UNSIGNED,media_type VARCHAR(16),title VARCHAR(190),mime_type VARCHAR(80),file_path TEXT,file_size BIGINT,
    duration_seconds DOUBLE,source VARCHAR(32),metadata_json TEXT,created_at DATETIME,updated_at DATETIME)".$engine);
vp3_video_export_install_v1($pdo);
vp3_video_export_install_v1($pdo);
video_export_check(vp3_video_export_ready_v1($pdo),'the export schema upgrades idempotently');

define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-video-export-'.bin2hex(random_bytes(8)));
mkdir(STONEFELLOW_ROOT,0700,true);
$store=media_studio_ensure_user_root(1);
$staging=STONEFELLOW_ROOT.'/private/video-exports-v1';
mkdir($staging,0700);
register_shutdown_function(static function():void{
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir()&&!$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname());
    }
    rmdir(STONEFELLOW_ROOT);
});
$ffmpeg=vp3_video_export_binary_v1('ffmpeg');
$ffprobe=vp3_video_export_binary_v1('ffprobe');
if(!$ffmpeg||!$ffprobe)throw new RuntimeException('Install FFmpeg and FFprobe for the video export gate.');
$owner=$pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$other=$pdo->query('SELECT * FROM users WHERE id=2')->fetch(PDO::FETCH_ASSOC);
$authority=static fn(bool $lock)=>vp3_phone_agent_workspace_user_v1($pdo,1,$lock);
$run=static fn(array $args):string=>vp3_video_export_process_v1([$ffmpeg,'-hide_banner','-loglevel','error','-nostdin','-y',...$args],
    $staging,microtime(true)+35,static fn()=>null,'The fixture media command failed.');
$clipIds=[];
foreach([['red',400],['blue',620],['green',880]] as $index=>[$color,$frequency]){
    $name='take-'.$index.'.mp4';
    $args=['-f','lavfi','-i',"color=c={$color}:s=320x240:r=24:d=2",'-f','lavfi','-i',"sine=frequency={$frequency}:sample_rate=48000:duration=2"];
    if($color==='blue')$args=[...$args,'-vf',"drawbox=x=0:y=0:w=iw:h=ih:c=white:t=fill:enable='lt(t,0.45)'"];
    $run([...$args,'-c:v','libx264','-threads','1','-c:a','aac',$store.'/'.$name]);
    $clipIds[]=media_studio_create_asset($owner,'video','video/mp4','private/user-media/1/'.$name,filesize($store.'/'.$name),$color,'phone_companion',2.0);
}
$clip=static fn(int $source,float $start,float $trim=0):array=>['source_kind'=>'asset','source_id'=>$source,'media_type'=>'video',
    'start'=>$start,'duration'=>1,'trim_start'=>$trim,'trim_end'=>$trim+1,'lane'=>0];
$format=['width'=>640,'height'=>360,'fps'=>24];
$cut=vp3_video_project_write_v1($pdo,1,0,'Three reviewed takes',$format,[
    $clip($clipIds[1],0,0.5),$clip($clipIds[0],1),$clip($clipIds[2],2),
],'');
$project=$cut['project_id'];
$revision=$cut['revision'];
$queued=vp3_video_export_enqueue_v1($pdo,1,$project,$revision,$authority,['agent_id'=>0,'conversation_id'=>8])['export'];
video_export_check($queued['state']==='queued'&&$queued['progress']===0,'the job starts in a durable queued state');
video_export_check(vp3_video_export_enqueue_v1($pdo,1,$project,$revision,$authority,['agent_id'=>0,'conversation_id'=>11])['export']['id']===$queued['id'],
    'repeat export clicks for the same revision use one job');
video_export_reject(fn()=>vp3_video_export_list_v1($pdo,$other,$project),404,'another account cannot see private export status');
video_export_reject(fn()=>vp3_video_export_enqueue_v1($pdo,1,$project,str_repeat('1',64),$authority),409,'stale saved revisions cannot enqueue an export');
// A later save can reorder and retime the source project while the earlier snapshot runs.
$later=vp3_video_project_write_v1($pdo,1,$project,'Later edit',$format,[$clip($clipIds[2],0)],$revision);
$outcome=vp3_video_export_tick_v1($pdo,$staging,$ffmpeg,$ffprobe);
if($outcome!=='ready'){
    $info=$pdo->query('SELECT plan_json,error_message FROM vp3_video_exports_v1 LIMIT 1')->fetch();
    $plan=json_decode($info['plan_json'],true,32,JSON_THROW_ON_ERROR);
    $inputs=array_map(static fn(array $input):array=>$input+['absolute'=>STONEFELLOW_ROOT.'/'.$input['path']],$plan['inputs']);
    $diagnostic=$staging.'/diagnostic';mkdir($diagnostic,0700);
    try {vp3_video_export_render_v1($plan,$inputs,$diagnostic,$ffmpeg,$ffprobe,microtime(true)+30,static fn()=>null);}
    catch(Throwable $error){throw new RuntimeException($info['error_message'].' '.($error->getPrevious()?->getMessage()??$error->getMessage()));}
    throw new RuntimeException($info['error_message']);
}
$job=vp3_video_export_list_v1($pdo,$owner,$project)['exports'][0];
$result=media_studio_asset($job['asset']['id'],$owner);
$file=STONEFELLOW_ROOT.'/'.$result['file_path'];
video_export_check($job['revision']===$revision&&$job['progress']===100&&$job['state']==='ready'&&is_file($file),
    'the worker publishes the exact queued revision as a private ready asset after a later edit');
video_export_check(media_studio_asset($job['asset']['id'],$other)===null&&$result['mime_type']==='video/mp4',
    'the finished MP4 is visible only to its owner');
if ($mysql) video_export_compete($dsn,'--deliver');
else vp3_video_export_chat_flush_v1($pdo);
vp3_video_export_chat_flush_v1($pdo);
$notices=vp3_video_export_chat_updates_v1($pdo,$owner,0,8,false);
video_export_check(count($notices)===1&&$notices[0]['state']==='ready'
    && (int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_chat_turns_v1 WHERE map_link='video_export'")->fetchColumn()===1
    && vp3_video_export_chat_updates_v1($pdo,$owner,0,11,false)===[],
    'worker replay and competing delivery preserve one result in the original private Chat');
video_export_check(array_column($notices[0]['actions'],'type')===['video_export_preview','video_export_download','video_export_production','open_url']
    && $notices[0]['actions'][0]['asset_id']===$job['asset']['id']
    && vp3_video_export_chat_updates_v1($pdo,$other,0,8,false)===[],
    'ready actions target the exact private rendered asset and exclude another owner');
video_export_check(count(vp3_video_export_chat_updates_v1($pdo,$owner,0,8,true))===1
    && vp3_video_export_chat_updates_v1($pdo,$owner,0,8,true)===[]
    && $pdo->query('SELECT message FROM chat_messages')->fetchColumn()==='Private phone tracking update.',
    'Top of Mind claims the notice once and raw chat history retains a neutral marker');
$pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=8');
video_export_check(vp3_video_export_chat_updates_v1($pdo,$owner,0,8,false)===[],
    'revoking a Chat’s private scope immediately hides the export result');
$pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=8');
$probe=vp3_video_export_probe_v1($ffprobe,$file,$staging,microtime(true)+12,static fn()=>null);
video_export_check((int)$probe['streams'][0]['nb_frames']===72&&(int)$probe['streams'][0]['width']===640
    &&(int)$probe['streams'][0]['height']===360&&$probe['streams'][0]['r_frame_rate']==='24/1'
    &&abs((float)$probe['format']['duration']-3)<0.05&&$probe['streams'][1]['codec_name']==='aac',
    'decoded MP4 has the saved frame count, 640×360 resolution, 24 fps, three-second duration and AAC audio');

$frame=static function(string $file,float $time)use($run):array{
    $rgb=$run(['-ss',(string)$time,'-i',$file,'-map','0:v:0','-vf','crop=20:20:(iw-20)/2:(ih-20)/2,scale=1:1',
        '-frames:v','1','-pix_fmt','rgb24','-f','rawvideo','-']);
    return array_values(unpack('C*',$rgb));
};
$blue=$frame($file,0.25);$red=$frame($file,1.25);$green=$frame($file,2.25);
video_export_check($blue[2]>180&&$blue[0]<45&&$red[0]>180&&$red[1]<45&&$green[1]>90&&$green[0]<45,
    'all three decoded colors follow the saved reordered sequence and the blue take starts after its white lead-in');

$tone=static function(string $bytes,int $frequency):float{
    $re=0.0;$im=0.0;
    foreach(array_values(unpack('v*',$bytes)) as $i=>$sample){
        if($sample>=32768)$sample-=65536;
        $phase=2*M_PI*$i*$frequency/8000;
        $re+=$sample*cos($phase);$im+=$sample*sin($phase);
    }
    return hypot($re,$im);
};
foreach([620,400,880] as $index=>$frequency){
    $bytes=$run(['-ss',(string)($index+0.25),'-i',$file,'-map','0:a:0','-t','0.2','-ar','8000','-ac','1','-f','s16le','-']);
    $others=array_diff([620,400,880],[$frequency]);
    video_export_check($tone($bytes,$frequency)>3*max(array_map(static fn(int $f):float=>$tone($bytes,$f),$others)),
        'decoded audio follows the saved video order at clip '.($index+1));
}
video_export_check(vp3_video_export_tick_v1($pdo,$staging,$ffmpeg,$ffprobe)==='idle'
    &&(int)$pdo->query("SELECT COUNT(*) FROM user_media_assets WHERE source='video_export'")->fetchColumn()===1,
    'another worker pass creates no duplicate MP4 or media asset');

$run(['-f','lavfi','-i','color=c=yellow:s=320x240','-frames:v','1','-threads','1',$store.'/photo.png']);
$run(['-f','lavfi','-i','sine=frequency=240:sample_rate=48000:duration=1.5',$store.'/bed.wav']);
$photo=media_studio_create_asset($owner,'photo','image/png','private/user-media/1/photo.png',filesize($store.'/photo.png'),'Still');
$bed=media_studio_create_asset($owner,'audio','audio/wav','private/user-media/1/bed.wav',filesize($store.'/bed.wav'),'Audio bed');
$layered=vp3_video_project_write_v1($pdo,1,0,'Photo and audio over video',$format,[
    $clip($clipIds[0],0),
    ['source_kind'=>'asset','source_id'=>$photo,'media_type'=>'photo','lane'=>1,'start'=>0.25,'duration'=>0.5,'opacity'=>0.5,'fade_in'=>0.1],
    ['source_kind'=>'asset','source_id'=>$bed,'media_type'=>'audio','start'=>0,'duration'=>1.5],
],'');
vp3_video_export_enqueue_v1($pdo,1,$layered['project_id'],$layered['revision'],$authority);
if (vp3_video_export_tick_v1($pdo,$staging,$ffmpeg,$ffprobe)!=='ready') {
    $error=vp3_video_export_list_v1($pdo,$owner,$layered['project_id'])['exports'][0]['message'];
    throw new RuntimeException($error);
}
$layeredJob=vp3_video_export_list_v1($pdo,$owner,$layered['project_id'])['exports'][0];
$layeredFile=STONEFELLOW_ROOT.'/'.media_studio_asset($layeredJob['asset']['id'],$owner)['file_path'];
$still=$frame($layeredFile,0.5);
$gap=$frame($layeredFile,1.2);
video_export_check($still[0]>95&&$still[0]<160&&$still[1]>95&&$still[2]<40&&max($gap)<15,
    'a faded translucent still on the top lane and a black gap render as the editor shows them');
$bedSample=$run(['-ss','0.36','-i',$layeredFile,'-map','0:a:0','-t','0.2','-ar','8000','-ac','1','-f','s16le','-']);
video_export_check($tone($bedSample,240)>3*$tone($bedSample,400),'the independent audio lane remains audible under the still');

$laterJob=vp3_video_export_enqueue_v1($pdo,1,$project,$later['revision'],$authority,[])['export'];
if ($mysql) {
    $claimed=array_values(array_filter(video_export_compete($dsn,'--claim')));
    video_export_check(count($claimed)===1,'two native MySQL workers claim one export exactly once');
    $held=$claimed[0];
} else $held=vp3_video_export_claim_v1($pdo);
video_export_check($held['id']===$laterJob['id']&&vp3_video_export_claim_v1($pdo)===[],
    'an active render lease excludes another claimant');
$pdo->prepare('UPDATE vp3_video_exports_v1 SET lease_until=? WHERE id=?')->execute([time()-2,$held['id']]);
$replacement=vp3_video_export_claim_v1($pdo);
video_export_check($replacement['id']===$held['id']&&$replacement['lease_id']!==$held['lease_id'],'an expired worker lease can recover the same job');
try{vp3_video_export_progress_v1($pdo,$held,50);throw new LogicException('Expired worker accepted');}
catch(Vp3VideoExportLeaseV1){video_export_check(true,'the stale claimant cannot report progress or publish');}
$pdo->prepare('UPDATE vp3_video_exports_v1 SET lease_until=? WHERE id=?')->execute([time()-2,$held['id']]);
rename($store.'/take-2.mp4',$store.'/take-2.unavailable');
video_export_check(vp3_video_export_tick_v1($pdo,$staging,$ffmpeg,$ffprobe)==='failed',
    'a deleted source fails the queued job without registering a partial MP4');
$failed=vp3_video_export_list_v1($pdo,$owner,$project)['exports'][0];
video_export_check($failed['state']==='failed'&&$failed['asset']===null,'a failed render reports its state without a download link');
vp3_video_export_chat_flush_v1($pdo);
$failure=vp3_video_export_chat_updates_v1($pdo,$owner,0,8,false)[0];
$message=$failure['message_id'];
video_export_check($failure['state']==='failed' && array_column($failure['actions'],'type')===['video_export_retry','open_url']
    && vp3_video_export_chat_updates_v1($pdo,$owner,0,9,false)===[],
    'a standalone export delivers its failure to a private Main Agent Chat and offers no download');
video_export_reject(fn()=>vp3_video_export_chat_retry_v1($pdo,$laterJob['id'],$message,
    static fn(bool $lock)=>vp3_phone_agent_workspace_user_v1($pdo,2,$lock)),404,'a different owner cannot use the retry receipt');
video_export_reject(fn()=>vp3_video_export_chat_retry_v1($pdo,$laterJob['id'],$message,$authority),409,
    'a failed receipt cannot retry while its exact source is missing');
rename($store.'/take-2.unavailable',$store.'/take-2.mp4');
foreach ([1,2] as $_) {
    $retry=vp3_video_export_chat_retry_v1($pdo,$laterJob['id'],$message,$authority)['export'];
    if ($retry['id']!==$laterJob['id'] || $retry['state']!=='queued') throw new LogicException('Idempotent retry changed the job');
}
video_export_check(vp3_video_export_tick_v1($pdo,$staging,$ffmpeg,$ffprobe)==='ready',
    'retrying the same failure twice renders the same saved cut once after the source returns');
vp3_video_export_chat_flush_v1($pdo);
$recovered=vp3_video_export_chat_updates_v1($pdo,$owner,0,8,false)[0];
video_export_check($recovered['state']==='ready'&&$recovered['message_id']!==$message,
    'one ready receipt replaces the failed result in the Video Specialist feed');
video_export_reject(fn()=>vp3_video_export_chat_retry_v1($pdo,$laterJob['id'],$message,$authority),404,
    'a superseded failure receipt cannot start another render');
echo 'VIDEO_EXPORT_'.($mysql?'MYSQL_':'')."V1=PASS ({$video_export_cases} cases)\n";

require __DIR__.'/fixtures/production-video-delivery-cases-v1.php';
