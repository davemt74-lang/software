<?php
declare(strict_types=1);
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_once dirname(__DIR__).'/includes/artist-listening.php';

function verify(bool $condition,string $message):void{
    if(!$condition)throw new LogicException($message);
    echo "PASS $message\n";
}
function denied(callable $work,int $code):void{
    try{$work();}catch(RuntimeException $error){verify($error->getCode()===$code,'rejected request with '.$code);return;}
    throw new LogicException('Expected rejection.');
}
if(($argv[1]??'')==='submit'){
    $job=json_decode((string)fgets(STDIN),true,flags:JSON_THROW_ON_ERROR);
    $GLOBALS['ppd_db']=$worker=ppd_connect($job['dsn']);
    echo "Ready\n";fflush(STDOUT);
    if(trim((string)fgets(STDIN))!=='go')exit(1);
    vp3_phone_transcript_holder($worker,$job['token'],'transcript_append',$job['input']);
    exit;
}
$server=null;$schema=null;
$dsn=getenv('VP3_TEST_MYSQL_DSN');
if($dsn){
    $server=ppd_connect($dsn);$schema='vp3_transcript_test_'.bin2hex(random_bytes(6));
    $server->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $dsn.=';dbname='.$schema;
}else $dsn='sqlite::memory:';
try{
    $GLOBALS['ppd_db']=$db=ppd_connect($dsn);ppd_schema($db);
    $db->exec("INSERT INTO permissions VALUES ('artist_listening.access')");
    $db->exec("INSERT INTO role_permissions VALUES ('fan','artist_listening.access')");
    $auto=$server?'BIGINT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $db->exec("CREATE TABLE artist_transcript_sessions_v172(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,status VARCHAR(12),title VARCHAR(190),metadata_json TEXT,language VARCHAR(20),duration_ms BIGINT,stopped_at DATETIME,last_activity_at DATETIME)");
    $db->exec("CREATE TABLE artist_transcript_segments_v172(id $auto,session_id INTEGER,client_segment_key CHAR(64),segment_index INTEGER,segment_type VARCHAR(20),speaker_label VARCHAR(80),transcript_text TEXT,started_ms BIGINT,ended_ms BIGINT,confidence DECIMAL(5,4),created_at DATETIME,updated_at DATETIME,UNIQUE(session_id,client_segment_key),UNIQUE(session_id,segment_index))");
    $db->exec("INSERT INTO artist_transcript_sessions_v172 VALUES(7,1,'draft','Interview','{}','en-US',0,NULL,CURRENT_TIMESTAMP),(8,2,'active','Private','{}','en-US',0,NULL,CURRENT_TIMESTAMP),(9,1,'active','Meeting','{\"video_meeting_id\":3}','en-US',0,NULL,CURRENT_TIMESTAMP)");
    $a=ppd_make($db,1,'Dave');$b=ppd_make($db,1,'Jules');
    $owner=['id'=>1,'role'=>'fan'];
    $configure=fn($p,$extra=[])=>vp3_phone_transcript_owner($db,$owner,'transcript_configure',$extra+['device_id'=>$p['device']['id'],'session_id'=>7,'allowed'=>true,'expected_grant'=>'','expected_plugins'=>[],'plugins'=>['research_brief']]);
    $call=fn($p,$action,$extra=[])=>vp3_phone_transcript_holder($db,$p['token'],'transcript_'.$action,$extra+['device_id'=>$p['device']['id'],'session_id'=>7]);
    verify(!$call($a,'list')['sessions'],'fresh phone has no transcript grants');
    denied(fn()=>$configure($a,['session_id'=>8]),403);
    denied(fn()=>$configure($a,['session_id'=>9]),403);
    denied(fn()=>$configure($a,['plugins'=>['invented']]),422);
    $model=$configure($a);
    verify(array_column($model['sessions'],'id')===[7]&&$model['sessions'][0]['plugins']===['research_brief']&&isset($model['catalog']['research_brief']),'owner selects an actual plugin and sees only eligible own transcripts');
    $configure($b,['expected_plugins'=>['research_brief']]);
    denied(fn()=>$call($a,'list',['device_id'=>$b['device']['id']]),403);
    $at=$call($a,'begin')['take'];$bt=$call($b,'begin')['take'];
    $segment=['start_ms'=>0,'end_ms'=>100,'key'=>'e82ad61d-66e9-454f-86ca-50b7d6326280','text'=>'Hello','speaker'=>'Jules'];
    if($server){
        $workers=[];
        foreach([[$a,$at],[$b,$bt]] as [$phone,$take]){
            $process=proc_open([PHP_BINARY,__FILE__,'submit'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
            fwrite($pipes[0],json_encode(['token'=>$phone['token'],'dsn'=>$dsn,'input'=>['session_id'=>7,'device_id'=>$phone['device']['id'],'take'=>$take]+$segment])."\n");
            if(trim((string)fgets($pipes[1]))!=='Ready')throw new LogicException('Worker failed to initialize.');
            $workers[]=[$process,$pipes];
        }
        foreach($workers as [$process,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
        foreach($workers as [$process,$pipes]){$message=stream_get_contents($pipes[1]);fclose($pipes[1]);if(proc_close($process)!==0)throw new LogicException('Concurrent write failed: '.$message);verify(true,'independent concurrent writer committed');}
    }else{
        $call($b,'append',['take'=>$bt]+$segment);$call($a,'append',['take'=>$at]+$segment);
    }
    $call($a,'append',['take'=>$at]+$segment);
    $saved=artist_listening_v172_segments($db,7);
    verify(count($saved)===2&&count(array_unique(array_column($saved,'phone_source_id')))===2,'overlapping sources and idempotent retries survive the transcript reader');
    $sourceLabels=array_column($saved,'speaker_label','phone_source_id');
    verify(str_contains($sourceLabels[$a['device']['id']],'Dave')&&str_contains($sourceLabels[$b['device']['id']],'Jules'),'labels come from each authenticated phone');
    $configure($a,['expected_grant'=>$model['sessions'][0]['grant'],'expected_plugins'=>['research_brief'],'allowed'=>false]);
    denied(fn()=>$call($a,'append',['take'=>$at]+$segment),403);
    verify($call($b,'ping',['take'=>$bt])['saved'],'one revocation leaves the other input available');
    $call($b,'end',['take'=>$bt]);denied(fn()=>$call($b,'append',['take'=>$bt]+$segment),409);
}finally{if($schema)$server->exec("DROP DATABASE $schema");}
