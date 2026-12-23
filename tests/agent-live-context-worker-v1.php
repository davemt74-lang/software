<?php
declare(strict_types=1);

// Execute the unchanged CLI worker and its real cycle/schedule functions in
// fresh processes. Only application host bootstrapping uses a disposable DB;
// no expiry, sweep, readiness, worker, or scheduling function is substituted.
require_once dirname(__DIR__).'/includes/agent-live-context-v1.php';
require_once __DIR__.'/fixtures/workflow-agent-schema-v1.php';

$workerChecks=0;$workerRoot=sys_get_temp_dir().'/vp3-live-worker-'.bin2hex(random_bytes(8));
mkdir($workerRoot,0700,true);mkdir($workerRoot.'/includes',0700,true);
function live_worker_check(bool $ok,string $label):void
{
    if(!$ok)throw new RuntimeException($label);
    ++$GLOBALS['workerChecks'];echo 'PASS '.$label.PHP_EOL;
}
function live_worker_remove(string $path):void
{
    if(is_dir($path)&&!is_link($path)){foreach(scandir($path)?:[] as $name)if($name!=='.'&&$name!=='..')live_worker_remove($path.'/'.$name);rmdir($path);}
    elseif(is_file($path)||is_link($path))unlink($path);
}
register_shutdown_function(static fn()=>live_worker_remove($workerRoot));
$production=dirname(__DIR__);
foreach(glob($production.'/includes/*.php')?:[] as $path){
    if(basename($path)!=='bootstrap.php')symlink($path,$workerRoot.'/includes/'.basename($path));
}
$source=file_get_contents($production.'/agent-worker-v1910.php');
file_put_contents($workerRoot.'/agent-worker-v1910.php',$source);
copy($production.'/agent-scheduled-worker-v1.php',$workerRoot.'/agent-scheduled-worker-v1.php');
live_worker_check(hash_file('sha256',$workerRoot.'/agent-worker-v1910.php')===hash_file('sha256',$production.'/agent-worker-v1910.php'),
    'the fresh-process CLI entry is byte-identical production worker code');

$bootstrap=<<<'PHP'
<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',getenv('VP3_LIVE_WORKER_ROOT'));
class LiveWorkerHostPDO extends PDO {
    public function prepare(string $sql,array $options=[]):PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE','INSERT IGNORE'],['','INSERT OR IGNORE'],$sql),$options);
    }
}
$GLOBALS['liveWorkerHostPDO']=new LiveWorkerHostPDO(getenv('VP3_LIVE_WORKER_DSN'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach(['NOW','UTC_TIMESTAMP'] as $clock)$GLOBALS['liveWorkerHostPDO']->sqliteCreateFunction($clock,static fn()=>gmdate('Y-m-d H:i:s'));
function db():PDO{return $GLOBALS['liveWorkerHostPDO'];}
function table_exists(string $table):bool {
    $q=db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return $q->fetchColumn()!==false;
}
function column_exists(string $table,string $column):bool {
    if(preg_match('/\A[a-z_0-9]+\z/D',$table)!==1)return false;
    return in_array($column,array_column(db()->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name'),true);
}
function setting(string $name,mixed $default=null):mixed{return $default;}
function has_permission(string $name,array $user):bool{return false;}
function current_user():?array{return null;}
function url(string $path=''):string{return $path;}
require_once getenv('VP3_LIVE_WORKER_PRODUCTION').'/includes/agent-memory-scope-v410.php';
require_once getenv('VP3_LIVE_WORKER_PRODUCTION').'/includes/agent-brain-v82.php';
require_once getenv('VP3_LIVE_WORKER_PRODUCTION').'/includes/agent-runtime-v125.php';
require_once getenv('VP3_LIVE_WORKER_PRODUCTION').'/includes/homeserver-https-relay-v1300.php';
PHP;
file_put_contents($workerRoot.'/includes/bootstrap.php',$bootstrap);
$driver=strpos($source,"\n\$executor=strtolower(agent_worker_runner_option_v1910(");
if($driver===false)throw new RuntimeException('Production worker driver boundary not found.');
$prefix=substr($source,0,$driver);
file_put_contents($workerRoot.'/cycle.php',$prefix."\n\$result=agent_worker_runner_cycle_v1910(db(),'cloud',20);echo json_encode(['cycle'=>\$result,'brain_ready'=>agent_brain_schema_ready(),'jobs_ready'=>agent_job_engine_schema_ready_v1900(db())],JSON_THROW_ON_ERROR).PHP_EOL;\n");
file_put_contents($workerRoot.'/schedule.php',"<?php\nrequire __DIR__.'/includes/bootstrap.php';require_once ".var_export($production.'/includes/agent-job-engine-v1900.php',true).";require_once ".var_export($production.'/includes/agent-initiative-v1.php',true).";vp3_initiative_schedule_v1(db(),['id'=>1,'is_active'=>0],17);echo json_encode(['brain_ready'=>agent_brain_schema_ready(),'jobs_ready'=>agent_job_engine_schema_ready_v1900(db()),'scope'=>\$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null],JSON_THROW_ON_ERROR).PHP_EOL;\n");

function live_worker_iso(int $milliseconds):string
{
    return gmdate('Y-m-d\TH:i:s',(int)floor($milliseconds/1000)).'.'.str_pad((string)($milliseconds%1000),3,'0',STR_PAD_LEFT).'Z';
}
function live_worker_seed(string $file,bool $jobs):PDO
{
    $pdo=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER);INSERT INTO users VALUES(1,0),(2,1);
        CREATE TABLE agent_activity_state(user_id INTEGER PRIMARY KEY,surface TEXT,context_key TEXT,activity_state TEXT,last_heartbeat_at TEXT,details_json TEXT);
        CREATE TABLE agent_activity_events(id INTEGER PRIMARY KEY,details_json TEXT);');
    if($jobs){workflow_agent_fixture_v1($pdo);$pdo->exec('DELETE FROM agent_workflow_runs');}
    $now=(int)floor(microtime(true)*1000);$insert=$pdo->prepare('INSERT INTO agent_activity_state VALUES(?,?,?,?,?,?)');
    foreach([[1,17,170,$now-120000,str_repeat('a',32)],[2,19,190,$now,str_repeat('b',32)]] as [$owner,$aid,$cid,$at,$tab]){
        $packet=vp3_live_context_sanitize_v1(['contract'=>'vp3.live-context.v1','owner_user_id'=>$owner,'agent_id'=>$aid,
            'conversation_id'=>$cid,'activity_tab'=>$tab,'session_id'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa'.$owner,
            'observed_at'=>live_worker_iso($at),'screens'=>[['source_id'=>'share-1','session_id'=>'11111111-1111-4111-8111-111111111111',
                'selected'=>true,'active'=>true,'context_allowed'=>true,'surface'=>'browser','captured_at'=>live_worker_iso($at),
                'summary'=>$owner===1?'WORKER_EXPIRED_RAW_SENTINEL':'WORKER_FRESH_RAW_SENTINEL','visible_text'=>'A current supplied scene.']],
            'eyes'=>null,'microphone'=>null],['owner_user_id'=>$owner,'agent_id'=>$aid,'conversation_id'=>$cid,
                'activity_tab'=>$tab,'visible'=>true,'focused'=>true],$at);
        if(!$packet)throw new RuntimeException('Worker fixture canonical packet was not created.');
        $details=['conversation_id'=>$cid,'activity_tab'=>$tab,'visible'=>true,'focused'=>true,'live_context'=>$packet];
        $insert->execute([$owner,'chat','chat:'.$cid,'idle',gmdate('Y-m-d H:i:s',(int)floor($at/1000)),
            json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)]);
    }
    return $pdo;
}
function live_worker_run(string $script,string $database,string $executor='cloud',array $extra=[]):array
{
    $environment=array_replace(getenv(),['VP3_LIVE_WORKER_DSN'=>'sqlite:'.$database,
        'VP3_LIVE_WORKER_ROOT'=>$GLOBALS['workerRoot'],'VP3_LIVE_WORKER_PRODUCTION'=>dirname(__DIR__)]);
    $binary=getenv('VP3_PHP_BINARY')?:PHP_BINARY;
    $path=$GLOBALS['workerRoot'].'/'.$script;
    $command=$script==='agent-scheduled-worker-v1.php'
        ?[$binary,'-d','register_argc_argv='.($extra?'1':'0'),$path,...$extra]
        :[$binary,$path,'--executor='.$executor,'--max-owners=20',...$extra];
    $process=proc_open($command,
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$GLOBALS['workerRoot'],$environment);
    if(!is_resource($process))throw new RuntimeException('Worker fixture process could not start.');
    fclose($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
    $output='';$error='';$end=microtime(true)+20;$exit=null;
    do{
        $output.=stream_get_contents($pipes[1]);$error.=stream_get_contents($pipes[2]);$status=proc_get_status($process);
        if(!$status['running']){$exit=$status['exitcode'];break;}
        if(microtime(true)>$end){proc_terminate($process);throw new RuntimeException('Worker fixture exceeded its bounded runtime.');}
        usleep(20000);
    }while(true);
    $output.=stream_get_contents($pipes[1]);$error.=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$closed=proc_close($process);
    return ['exit'=>$exit>=0?$exit:$closed,'output'=>$output,'error'=>$error];
}
function live_worker_verify(PDO $pdo,string $label):void
{
    $rows=$pdo->query('SELECT user_id,details_json FROM agent_activity_state ORDER BY user_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    live_worker_check(!isset(json_decode($rows[1],true)['live_context'])&&!str_contains($rows[1],'WORKER_EXPIRED_RAW_SENTINEL'),
        $label.' physically scrubs the expired inactive owner packet without any active policy');
    live_worker_check(str_contains($rows[2],'WORKER_FRESH_RAW_SENTINEL'),$label.' preserves the other owner fresh packet');
    live_worker_check((int)$pdo->query('SELECT COUNT(*) FROM agent_activity_events')->fetchColumn()===0,
        $label.' does not create an activity-history copy');
}

$missing=$workerRoot.'/entry-missing.sqlite';$pdo=live_worker_seed($missing,false);
$entry=live_worker_run('agent-worker-v1910.php',$missing);
live_worker_check($entry['exit']===3&&str_contains($entry['error'],'durable job schema is not ready'),
    'the actual partial-upgrade CLI entry preserves its established missing-job diagnostic');
live_worker_verify($pdo,'actual missing-job CLI entry');
live_worker_check($pdo->query("SELECT name FROM sqlite_master WHERE name IN ('agent_memory_items','agent_workflow_runs')")->fetchAll()===[],
    'entry cleanup does not provision missing Brain or durable-job schemas');

$cycleFile=$workerRoot.'/cycle-missing.sqlite';$pdo=live_worker_seed($cycleFile,false);
$cycle=live_worker_run('cycle.php',$cycleFile);
live_worker_check($cycle['exit']===0,'the actual worker-cycle functions finish on a partial upgrade'
    .($cycle['exit']===0?'':': '.substr($cycle['error'].$cycle['output'],0,400)));
$result=json_decode(trim($cycle['output']),true,32,JSON_THROW_ON_ERROR);
live_worker_check($result['brain_ready']===false&&$result['jobs_ready']===false,'the actual cycle observes missing Brain and job readiness without replacing those checks');
live_worker_verify($pdo,'actual missing-schema worker cycle');

$brainFile=$workerRoot.'/entry-brain-missing.sqlite';$pdo=live_worker_seed($brainFile,true);
$entry=live_worker_run('agent-worker-v1910.php',$brainFile);
live_worker_check($entry['exit']===0,'the unchanged CLI entry runs its cycle with durable jobs installed and Brain absent'
    .($entry['exit']===0?'':': '.substr($entry['error'].$entry['output'],0,400)));
$result=json_decode(trim($entry['output']),true,32,JSON_THROW_ON_ERROR);
live_worker_check($result['ok']===true&&$result['executor']==='cloud','the actual CLI entry produces its normal cycle result despite an absent optional Brain');
live_worker_verify($pdo,'actual Brain-missing CLI cycle');
live_worker_check($pdo->query("SELECT name FROM sqlite_master WHERE name='agent_memory_items'")->fetchColumn()===false,
    'Brain-missing worker cleanup installs no memory or policy table');

$minute=live_worker_run('agent-worker-v1910.php',$brainFile,'minute');
live_worker_check($minute['exit']===0,'single-pass minute CLI exits on its own');
$minuteStage=static fn()=>json_decode(file_get_contents($workerRoot.'/private/runtime-v125/workers/minute-launch-v1.json'),true,8,JSON_THROW_ON_ERROR)['stage'];
live_worker_check($minuteStage()==='result','a real CLI launch reaches the result checkpoint');
$short=json_decode(trim($minute['output']),true,32,JSON_THROW_ON_ERROR);
live_worker_check($short['executor']==='minute'&&$short['cycle']['owners']===0&&$short['cycle']['homeserver_completed']===0
    &&!array_intersect(['test_mode','profile_calls','profile_speech','product_launch_updates','youtube_saved_playlist_maintenance'],array_keys($short['cycle'])),
    'empty minute pass skips profile calls and broad maintenance');
live_worker_check(live_worker_run('agent-worker-v1910.php',$brainFile,'minute',['--loop'])['exit']===2,'minute mode forbids accidental persistent loops');
live_worker_check($minuteStage()==='invalid_loop','an invalid cron command is distinguishable from no startup');
$guardPath=$workerRoot.'/private/runtime-v125/workers/initiative-sweep-v1.lock';
$planning=fopen($guardPath,'c+');flock($planning,LOCK_EX);
try{
    $shortPass=live_worker_run('agent-scheduled-worker-v1.php',$brainFile);
    $during=json_decode(trim($shortPass['output']),true,32,JSON_THROW_ON_ERROR)['cycle'];
    $record=json_decode(file_get_contents(dirname($guardPath).'/minute-v1.json'),true,8,JSON_THROW_ON_ERROR);
    live_worker_check($shortPass['exit']===0&&isset($during['scheduled_followups'])&&array_key_exists('inbox_alerts',$during)
        &&!empty($during['initiative_deferred'])&&!isset($during['initiative_service'])
        &&$record['background']==='limited'&&!empty($record['initiative_deferred']),
        'a busy planner permits the short checks and explicitly defers only the review');
}finally{fclose($planning);}
$resumed=live_worker_run('agent-scheduled-worker-v1.php',$brainFile);
$after=json_decode(trim($resumed['output']),true,32,JSON_THROW_ON_ERROR)['cycle'];
live_worker_check(isset($after['initiative_service'])&&empty($after['initiative_deferred']),
    'the next eligible review resumes after the planner releases its guard');
$lock=fopen($workerRoot.'/private/runtime-v125/workers/distributed-v1910.lock','c+');flock($lock,LOCK_EX);
$alongside=live_worker_run('agent-worker-v1910.php',$brainFile,'minute');
$guarded=json_decode(trim($alongside['output']),true,32,JSON_THROW_ON_ERROR);
live_worker_check($alongside['exit']===0&&!empty($guarded['cycle']['dispatch_deferred'])
    &&isset($guarded['cycle']['scheduled_followups'])&&$guarded['cycle']['owners']===0&&$minuteStage()==='result',
    'a full worker cannot block the short sweep or permit a duplicate general dispatch');
fclose($lock);
$lock=fopen($workerRoot.'/private/runtime-v125/workers/minute-sweep-v1.lock','c+');flock($lock,LOCK_EX);
$busy=live_worker_run('agent-worker-v1910.php',$brainFile,'minute');
$fixedBusy=live_worker_run('agent-scheduled-worker-v1.php',$brainFile);
fclose($lock);
live_worker_check($busy['exit']===0&&str_contains($busy['output'],'runner_already_active'),'a second short pass cannot overlap the short sweep');

live_worker_check($fixedBusy['exit']===0&&str_contains($fixedBusy['output'],'runner_already_active'),'dedicated cron shares the same short lock');
live_worker_check(live_worker_run('agent-scheduled-worker-v1.php',$brainFile,'minute',['--executor=all'])['exit']===2,'dedicated script rejects mode changes');

// Exercise the same lock boundary as the CLI. The callback simulates only the
// claimed job's slow section. The nested minute pass is the unchanged CLI.
file_put_contents($workerRoot.'/overlap.php',$prefix."\n".<<<'PHP'
$runner=agent_worker_runner_lock_v1910('cloud');
$other=null;$yielded=false;
$result=agent_worker_runner_dispatch_v2(2,$runner,static function($authorized)use(&$other):array{
    $before=agent_worker_runner_lock_v1910('cloud');
    $authorized();
    $proc=proc_open([PHP_BINARY,__DIR__.'/agent-worker-v1910.php','--executor=minute'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,__DIR__);
    fclose($pipes[0]);
    $data=json_decode(stream_get_contents($pipes[1]),true);
    fclose($pipes[1]);fclose($pipes[2]);
    $exit=proc_close($proc);
    $other=agent_worker_runner_lock_v1910('cloud');
    $nested=false;
    $same=agent_worker_runner_dispatch_v2(2,$other,static fn()=>['reason'=>'duplicate'],$nested);
    $next=agent_worker_runner_dispatch_v2(3,$other,static function($ready){
        $ready();
        return ['held'=>agent_worker_runner_lock_v1910('cloud')===null];
    },$nested);
    return ['locked_before'=>$before===null,'ran'=>$exit===0&&isset($data['cycle'])&&empty($data['cycle']['dispatch_deferred'])&&$data['executor']==='minute',
        'same_owner'=>$same['reason'],'other_owner'=>$next['held']??false];
},$yielded);
fclose($other);
$recovered=agent_worker_runner_lock_v1910('cloud');
$lost=false;
try{
    agent_worker_runner_dispatch_v2(2,$recovered,static function($ready){$ready();throw new RuntimeException('fixture');},$lost);
}catch(RuntimeException $error){if($error->getMessage()!=='fixture')throw $error;}
$result['safe_return']=$yielded&&!$lost&&agent_worker_runner_lock_v1910('cloud')===null;
fclose($recovered);
$db=db();
$db->exec('CREATE TEMPORARY TABLE waiting(id INTEGER PRIMARY KEY);INSERT INTO waiting VALUES(1),(2),(3),(4),(5),(6),(7),(8)');
$visited=[];
for($pass=1;$pass<=7;$pass++){
    $rows=agent_job_fair_owners_v2($db,'SELECT id FROM waiting ORDER BY id',[],3,'fixture-owners');
    if($rows[0]['id']!=1||count(array_unique(array_column($rows,'id')))!==3)throw new RuntimeException('bad owner order');
    $visited[]=(int)$rows[1]['id'];
}
$result['fair']=$visited===range(2,8);
echo json_encode($result,JSON_THROW_ON_ERROR);
PHP);
$overlap=live_worker_run('overlap.php',$brainFile);
live_worker_check($overlap['exit']===0,'overlap fixture exits cleanly '.substr($overlap['error'],0,260));
$proof=json_decode(trim($overlap['output']),true,32,JSON_THROW_ON_ERROR);
live_worker_check($proof['locked_before']&&$proof['ran'],'the Cloud dispatch stays locked until a claim and the nested minute worker completes');
live_worker_check($proof['same_owner']==='owner_busy'&&$proof['other_owner'],'one more owner can run while the busy owner and a third execution stay protected');
live_worker_check($proof['safe_return'],'a competing pass keeps its lock and an interrupted action recovers its own scheduling guard');
live_worker_check($proof['fair'],'oldest owner stays first and the second slot covers all seven remaining owners in seven passes');

$fixed=live_worker_run('agent-scheduled-worker-v1.php',$brainFile);
$fixedReport=json_decode(trim($fixed['output']),true,32,JSON_THROW_ON_ERROR);
require_once $production.'/includes/agent-worker-health-v1.php';
$receipt=vp3_minute_launch_v1(time(),$workerRoot.'/private/runtime-v125/workers');
live_worker_check($fixed['exit']===0&&$fixedReport['executor']==='minute'&&$receipt['stage']==='result'&&$receipt['source']==='five_minutes',
    'with arguments disabled the dedicated script still completes the same single pass and reports its origin');

$fixed15=live_worker_run('agent-scheduled-worker-v1.php',$brainFile,'minute',['--interval=15']);
$receipt15=vp3_minute_launch_v1(time(),$workerRoot.'/private/runtime-v125/workers');
live_worker_check($fixed15['exit']===0&&$receipt15['source']==='quarter_hour','a configured 15-minute pass is labelled separately');
live_worker_check(live_worker_run('agent-scheduled-worker-v1.php',$brainFile,'minute',['--interval=2'])['exit']===2,'reject ambiguous schedule overrides');

$intervalDir=$workerRoot.'/private/runtime-v125/workers';
$settingRevision='';
foreach(['5','15','1'] as $minutes){
    $saved=vp3_worker_interval_save_v1($intervalDir,$minutes,$settingRevision);
    $settingRevision=$saved['revision'];
    $before=vp3_minute_status_v1(time(),$intervalDir);
    live_worker_check(!$before['setting_applied']&&!$before['cadence_verified'],'saving is separate from verifying the interval');
    if($saved['started']>0){
        // A change in the middle of a live minute may not replay its work.
        $sameMinute=vp3_worker_interval_tick_v1($intervalDir,$saved['started'],'timer');
        live_worker_check(!$sameMinute['due'],'switching schedules cannot reopen the current minute');
        // Advance the fixture to the next due slot without sleeping 15 minutes.
        vp3_worker_interval_update_v1($intervalDir,static function(array $row){
            $row['started']-=$row['seconds'];
            return [$row,[]];
        });
    }
    $configured=live_worker_run('agent-scheduled-worker-v1.php',$brainFile);
    $actual=vp3_minute_status_v1(time(),$intervalDir);
    live_worker_check($configured['exit']===0&&$actual['setting_applied']&&$actual['expected_seconds']===(int)$minutes*60
        &&!$actual['cadence_verified']&&$actual['interval_seconds']===null,
        "the argument-free worker reads the saved $minutes minute interval on the next invocation");
    $started=vp3_worker_interval_read_v1($intervalDir)['started'];
    $record=file_get_contents($intervalDir.'/minute-v1.json');
    $repeat=live_worker_run('agent-worker-v1910.php',$brainFile,'minute');
    live_worker_check($repeat['exit']===0&&(intdiv(time(),60)!==intdiv($started,60)
        ||($repeat['output']===''&&$record===file_get_contents($intervalDir.'/minute-v1.json'))),
        'the original minute command shares the same interval and cannot duplicate a scheduled pass');
}

// An optional mission scheduler failure and an incomplete first-review install
// must not prevent independent inbox and report work in the same CLI pass.
require_once $production.'/includes/agent-connection-gmail-inbox-initial-v1.php';
$pdo->exec('CREATE TABLE agent_connection_gmail_inbox_v1(owner_user_id INTEGER PRIMARY KEY)');
agent_connection_gmail_inbox_initial_install_v1($pdo);
$pdo->exec('DROP TABLE agent_cloud_mission_scheduler_v1');
$pdo->exec('CREATE TABLE agent_cloud_mission_scheduler_v1(incomplete INTEGER)');
$partial=live_worker_run('agent-worker-v1910.php',$brainFile);
live_worker_check($partial['exit']===0,'independent worker stages survive an incomplete mission scheduler');
$cycle=json_decode(trim($partial['output']),true,32,JSON_THROW_ON_ERROR)['cycle'];
live_worker_check(isset($cycle['gmail_inbox_review']) && !isset($cycle['gmail_first_review'])
    && $cycle['gmail_content_report']===0 && $cycle['failed']>=2,
    'a failed initial Gmail review still allows the running-report sweep in the same pass');

$scheduleFile=$workerRoot.'/schedule-missing.sqlite';$pdo=live_worker_seed($scheduleFile,false);
$scheduled=live_worker_run('schedule.php',$scheduleFile);
live_worker_check($scheduled['exit']===0,'the actual direct scheduling entry returns safely with durable jobs unavailable'
    .($scheduled['exit']===0?'':': '.substr($scheduled['error'].$scheduled['output'],0,700)));
$result=json_decode(trim($scheduled['output']),true,32,JSON_THROW_ON_ERROR);
live_worker_check($result['brain_ready']===false&&$result['jobs_ready']===false&&$result['scope']===null,
    'direct scheduling retains real missing-schema results and restores the incoming Agent namespace');
live_worker_verify($pdo,'actual direct schedule before job readiness');

// The observer resolves its paths relative to its own installation.
unlink($workerRoot.'/includes/cloud-process-debug-v1.php');
copy($production.'/includes/cloud-process-debug-v1.php',$workerRoot.'/includes/cloud-process-debug-v1.php');
file_put_contents($workerRoot.'/observe-worker.php',<<<'PHP'
<?php
require __DIR__.'/includes/cloud-process-debug-v1.php';
require __DIR__.'/includes/agent-specialist-catalog-v1.php';
require __DIR__.'/includes/schema-metadata.php';
putenv('VP3_PROCESS_DEBUG=on');
Vp3CloudProcessV1::begin();
$db=new PDO('sqlite::memory:');
$peer=new PDO('sqlite::memory:');
$peer->exec('CREATE TABLE read_fixture (id INT)');
try{
    schema_metadata_review_v1($db,static function()use($db,$peer){
        for($i=0;$i<10;$i++)if(schema_metadata_table_exists($db,'read_fixture'))throw new LogicException('Unexpected table');
        if(!schema_metadata_table_exists($peer,'read_fixture'))throw new LogicException('Leaked metadata');
        throw new RuntimeException('end pass');
    });
}catch(RuntimeException $e){if($e->getMessage()!=='end pass')throw $e;}
$db->exec('CREATE TABLE read_fixture (id INT)');
if(!schema_metadata_table_exists($db,'read_fixture'))throw new LogicException('Leaked missing table');
$start=hrtime(true);
foreach(array_keys(vp3_specialist_catalog_v1()) as $id)Vp3CloudProcessV1::duration('review.'.$id,$start);
Vp3CloudProcessV1::duration('ob1',$start);
Vp3CloudProcessV1::duration('db.owner_lock',$start);
Vp3CloudProcessV1::duration('review.PRIVATE_SENTINEL',$start);
Vp3CloudProcessV1::finish();
$file=__DIR__.'/private/runtime-v125/processes/jobs.jsonl';
$raw=file_get_contents($file);
$row=array_values(array_filter(Vp3CloudProcessV1::recent(),static fn($row)=>$row['route']==='observe-worker.php'))[0];
echo json_encode(['stages'=>$row['stages'],'private'=>str_contains($raw,'PRIVATE_SENTINEL')]);
PHP);
$observer=live_worker_run('observe-worker.php',$brainFile);
$metrics=json_decode(trim($observer['output']),true,32,JSON_THROW_ON_ERROR);
$details=implode("\n",$metrics['stages']);
live_worker_check(!$metrics['private']&&substr_count($details,'review.')===28&&str_contains($details,'ob1 · ')
    &&str_contains($details,'db.owner_lock · '),'all 28 specialist timings, OB1 and owner lock appear without arbitrary labels');
live_worker_check(preg_match('/db[.]schema .*?3 calls/',$details)===1,
    'a missing source is probed once, another connection is independent and an exception restores normal schema checks');

echo 'AGENT_LIVE_CONTEXT_WORKER_V1=PASS ('.$workerChecks." cases; actual CLI entry/cycle/direct scheduling and partial-upgrade cleanup)\n";
