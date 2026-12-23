<?php
declare(strict_types=1);

$healthRoot=sys_get_temp_dir().'/vp3-observer-health-'.bin2hex(random_bytes(6));
mkdir($healthRoot,0755);
define('STONEFELLOW_ROOT',$healthRoot);
require_once dirname(__DIR__).'/includes/agent-runtime-v125.php';
require_once dirname(__DIR__).'/includes/agent-worker-health-v1.php';
set_error_handler(static function(int $severity,string $message,string $file,int $line):never{
    throw new ErrorException($message,0,$severity,$file,$line);
});
$healthChecks=0;
function observer_check(bool $condition,string $label):void
{
    if(!$condition)throw new RuntimeException($label);
    ++$GLOBALS['healthChecks'];echo 'PASS '.$label.PHP_EOL;
}
function observer_remove(string $path):void
{
    if(is_dir($path)&&!is_link($path)){
        foreach(scandir($path)?:[] as $name)if($name!=='.'&&$name!=='..')observer_remove($path.'/'.$name);
        rmdir($path);
    }elseif(file_exists($path)||is_link($path))unlink($path);
}
register_shutdown_function(static function()use($healthRoot):void{restore_error_handler();observer_remove($healthRoot);});

$path=agent_worker_health_path_v1();
observer_check($path===agent_runtime_v125_root().'/workers/initiative-runner-health-v1.json'
    &&!file_exists($healthRoot.'/private'),'observer path resolution uses the canonical root without provisioning storage');
observer_check(agent_worker_health_read_v1(null,2000)['state']==='never_seen'&&!file_exists($healthRoot.'/private'),
    'reading a missing observer leaves the entire runtime directory absent');
observer_check(agent_worker_health_observe_v1(true,null,1000)&&is_file($path),
    'only an actual sweep observation creates canonical runtime storage and its heartbeat');
observer_check(agent_worker_health_read_v1(null,1100)['state']==='fresh'
    &&agent_worker_health_read_v1(null,1400)['state']==='stale','validated successful observations become fresh then stale');
observer_check(agent_worker_health_observe_v1(false,null,1450)
    &&agent_worker_health_read_v1(null,1500)===['state'=>'failed','observation_scope'=>'server',
        'last_attempt_at'=>gmdate(DATE_ATOM,1450),'last_success_at'=>gmdate(DATE_ATOM,1000)],
    'a failed real sweep retains the prior verified success while reporting failure');
observer_check(agent_worker_health_observe_v1(true,null,1495,['visited'=>2,'failed'=>1])
    &&agent_worker_health_read_v1(null,1500)['state']==='fresh'
    &&agent_worker_health_read_v1(null,1500)['service_result']==='partial',
    'a fresh server heartbeat and partial service can coexist');
chmod(dirname($path),0777);chmod($path,0644);clearstatcache();
$beforeMode=[fileperms(dirname($path))&0777,fileperms($path)&0777];$before=file_get_contents($path);
agent_worker_health_read_v1(null,1500);clearstatcache();
observer_check($beforeMode===[fileperms(dirname($path))&0777,fileperms($path)&0777]&&file_get_contents($path)===$before,
    'status reads neither chmod the existing directory/file nor rewrite heartbeat content');

$valid=['source'=>'initiative_cli_sweep','last_attempt_at'=>gmdate(DATE_ATOM,1000),
    'last_success_at'=>gmdate(DATE_ATOM,1000),'outcome'=>'success'];
$badCases=[
    'corrupt JSON'=>'{broken',
    'oversized metadata'=>str_repeat('x',4097),
    'unrecognized producer'=>json_encode(array_replace($valid,['source'=>'browser_poll']),JSON_THROW_ON_ERROR),
    'malformed timestamp'=>json_encode(array_replace($valid,['last_attempt_at'=>[]]),JSON_THROW_ON_ERROR),
    'future timestamp'=>json_encode(array_replace($valid,['last_attempt_at'=>gmdate(DATE_ATOM,3000)]),JSON_THROW_ON_ERROR),
    'unknown outcome'=>json_encode(array_replace($valid,['outcome'=>'configured']),JSON_THROW_ON_ERROR),
    'success without successful observation'=>json_encode(array_replace($valid,['last_success_at'=>'']),JSON_THROW_ON_ERROR),
    'inconsistent observation ordering'=>json_encode(array_replace($valid,['last_attempt_at'=>gmdate(DATE_ATOM,900)]),JSON_THROW_ON_ERROR),
];
foreach($badCases as $label=>$raw){
    file_put_contents($path,$raw);$unknown=agent_worker_health_read_v1(null,2000);
    observer_check($unknown===agent_worker_health_empty_v1('unknown')&&file_get_contents($path)===$raw,
        $label.' is unknown worker evidence and stays read-only');
}
file_put_contents($path,json_encode($valid,JSON_THROW_ON_ERROR));
$lock=fopen($path,'r+');flock($lock,LOCK_EX);
$started=microtime(true);$locked=agent_worker_health_read_v1(null,1100);
observer_check($locked['state']==='unknown'&&microtime(true)-$started<1,
    'an observer write lock cannot stall a status read or manufacture a healthy runner');
observer_check(!agent_worker_health_observe_v1(false,null,1100),'an overlapping observation does not overwrite the active writer');
flock($lock,LOCK_UN);fclose($lock);
observer_check(agent_worker_health_read_v1(null,1100)['state']==='fresh','releasing the observer lock restores the actual saved observation');

// Test OS permission denial as a real non-owner when the runner is privileged.
$protected=$healthRoot.'/protected';mkdir($protected,0755);
$protectedPath=agent_worker_health_path_v1($protected);
file_put_contents($protectedPath,json_encode($valid,JSON_THROW_ON_ERROR));chmod($protectedPath,0000);
$uid=function_exists('posix_geteuid')?posix_geteuid():null;
$dropped=$uid===0&&function_exists('posix_seteuid')&&posix_seteuid(65534);
if($dropped){
    try{$denied=agent_worker_health_read_v1($protected,1100);$deniedWrite=agent_worker_health_observe_v1(false,$protected,1100);}
    finally{if(!posix_seteuid(0))throw new RuntimeException('Could not restore filesystem fixture identity.');}
}elseif($uid!==0){$denied=agent_worker_health_read_v1($protected,1100);$deniedWrite=agent_worker_health_observe_v1(false,$protected,1100);}
else{
    // Some sandboxed root runners lack SETUID. Exercise a failed real stream
    // open plus the OS-protected proc destination; normal CI uses chmod above.
    class ObserverDeniedStream {
        public mixed $context;
        public function url_stat(string $path,int $flags):array{return ['mode'=>0100000,'size'=>20];}
        public function stream_open(string $path,string $mode,int $options,?string &$opened):bool{return false;}
    }
    stream_wrapper_register('observerdenied',ObserverDeniedStream::class);
    try{$denied=agent_worker_health_read_v1('observerdenied://fixture',1100);}
    finally{stream_wrapper_unregister('observerdenied');}
    $deniedWrite=agent_worker_health_observe_v1(false,'/proc/self',1100);
}
chmod($protectedPath,0600);
observer_check($denied['state']==='unknown'&&!$deniedWrite&&file_get_contents($protectedPath)===json_encode($valid,JSON_THROW_ON_ERROR),
    ($dropped||$uid!==0?'OS permission-denied observer metadata':'failed observer stream and OS-protected write destination')
        .' degrades without throwing or changing its contents');

// Reuse the canonical runtime fixture, not a substitute worker-health projection.
// It exercises real policy/queue/lease/receipt logic with provider transport fixtures.
file_put_contents($path,'corrupt observer state');
require __DIR__.'/agent-initiative-runtime-v1.php';
$user=['id'=>1,'is_active'=>1];$policy=runtime_enable($user,0,42);
$health=vp3_initiative_worker_health_v1(db(),$user,0,42);
observer_check($health['runner_state']==='unknown'&&$health['reason']==='worker_observation_unavailable'
    &&$health['configuration_ready']&&$health['execution_ready']&&$health['pump_available'],
    'optional observer corruption cannot become a Chat access failure or disable an authorized foreground pump');
$modelCalls=0;
$pumped=vp3_initiative_pump_v1(db(),$user,0,42,$policy['revision'],static function()use(&$modelCalls):string{
    ++$modelCalls;if(db()->inTransaction())throw new RuntimeException('Inference cannot hold a transaction.');
    return '{"jobs":[]}';
});
observer_check($pumped['ok']&&$modelCalls===1&&$pumped['health']['runner_state']==='unknown'
    &&$pumped['health']['pump_available']&&file_get_contents($path)==='corrupt observer state',
    'the actual canonical pump completes permitted assessment while leaving an unreadable observation separate and unchanged');

class ObserverFailurePDO extends InitiativeRuntimePDO
{
    public Throwable $failure;
    public function prepare(string $sql,array $options=[]):PDOStatement|false
    {
        if(str_contains($sql,'SELECT * FROM users WHERE id=?'))throw $this->failure;
        return parent::prepare($sql,$options);
    }
}
$realPdo=$pdo;$failurePdo=new ObserverFailurePDO('sqlite:'.$fixtureFile,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach([[new Error('PRIVATE_SQL_AND_CREDENTIAL_SHOULD_NOT_LEAK'),'runtime_unavailable'],
    [new RuntimeException('PRIVATE_STORAGE_DETAILS',503),'storage_unavailable'],
    [new RuntimeException('PRIVATE_ACCOUNT_DETAILS',403),'context_unavailable']] as [$error,$reason]){
    $failurePdo->failure=$error;$pdo=$failurePdo;
    try{$failureHealth=vp3_initiative_worker_health_v1($failurePdo,$user,0,42);}
    finally{$pdo=$realPdo;}
    observer_check($failureHealth['reason']===$reason&&!$failureHealth['pump_available']
        &&!str_contains(json_encode($failureHealth,JSON_THROW_ON_ERROR),'PRIVATE_'),
        'runtime health distinguishes '.$reason.' without exposing the underlying failure text');
}
$trace=file_get_contents(agent_runtime_v125_root().'/traces/'.gmdate('Y-m-d').'.jsonl');
observer_check(str_contains($trace,'agent_core.health_unavailable')&&str_contains($trace,'"error_class":"Error"')
    &&!str_contains($trace,'PRIVATE_SQL_AND_CREDENTIAL'),
    'unexpected health failures record a class-only diagnostic instead of private SQL, paths or credentials');
$clock=time();
observer_check(vp3_minute_status_v1($clock,$healthRoot)['state']==='never_seen','a normal worker cannot certify the minute schedule');
$calls=0;
$pass=static function()use(&$calls):array{$calls++;return ['failed'=>0];};
observer_check(vp3_minute_backup_v1($pass,$healthRoot)==='completed'&&$calls===1,'a missing minute invocation can be covered');
observer_check(vp3_minute_status_v1(time(),$healthRoot)['state']==='never_seen'&&!vp3_minute_status_v1(time(),$healthRoot,true)['cadence_verified'],'backup cannot verify the primary timer');
observer_check(vp3_minute_backup_v1($pass,$healthRoot)==='cooldown'&&$calls===1,'a second backup skips a recent pass');
unlink($healthRoot.'/minute-recovery-v1.json');
vp3_minute_observe_v1('completed',$clock-80,$healthRoot);
$ok=vp3_minute_status_v1($clock,$healthRoot);
observer_check($ok['state']==='completed'&&$ok['age']===80,'minute completion uses CLI time');
vp3_minute_observe_v1('busy',$clock-20,$healthRoot);
observer_check(vp3_minute_backup_v1($pass,$healthRoot)==='skipped'&&$calls===1,'active primary excludes backup');
$busy=vp3_minute_status_v1($clock,$healthRoot);
observer_check($busy['state']==='busy'&&$busy['last_success']===$ok['last_success'],'busy does not overwrite the last complete pass');
observer_check(vp3_minute_status_v1($clock+131,$healthRoot)['state']==='overdue','a missed minute schedule is independently overdue');
observer_check(vp3_minute_status_v1($clock-40,$healthRoot)['state']==='unknown','future evidence cannot claim readiness');
observer_check(!$busy['cadence_verified'],'a busy invocation does not constitute a second pass');
vp3_minute_observe_v1('completed',$clock-19,$healthRoot);
$five=$healthRoot.'/five';
mkdir($five,0700);
vp3_minute_observe_v1('completed',$clock-620,$five,false,300);
vp3_minute_observe_v1('completed',$clock-320,$five,false,300);
agent_worker_health_observe_v1(true,$five,$clock-318);
$fiveStatus=vp3_minute_status_v1($clock,$five);
observer_check($fiveStatus['cadence_verified']&&$fiveStatus['expected_seconds']===300&&$fiveStatus['interval_seconds']===300
    &&agent_worker_health_read_v1($five,$clock)['state']==='fresh','two genuine five-minute runs verify the short worker');
observer_check(vp3_minute_status_v1($clock+71,$five)['state']==='overdue','five-minute mode still detects missed runs');
vp3_minute_observe_v1('completed',$clock-260,$five,false,300);
observer_check(!vp3_minute_status_v1($clock,$five)['cadence_verified'],'a one-minute gap cannot verify a five-minute schedule');
// Compare independent host starts with the selected worker interval. The
// lightweight check runs before bootstrap and never writes a success receipt.
$managed=$healthRoot.'/managed';
observer_check(vp3_worker_interval_tick_v1($managed,$clock)===[]&&!file_exists($managed),
    'no saved interval preserves existing schedules and creates no files');
foreach(['0','2','1.0','-5','05','60','5 ',5,['15'],null] as $bad){
    try{vp3_worker_interval_save_v1($managed,$bad,'');throw new RuntimeException('Accepted an invalid interval');}
    catch(DomainException){}
}
observer_check(!file_exists($managed),'malformed interval submissions cannot create a setting');
$intervalRevision='';
foreach([1,5,15,1] as $minutes){
    $interval=vp3_worker_interval_save_v1($managed,(string)$minutes,$intervalRevision);
    try{vp3_worker_interval_save_v1($managed,'15',$intervalRevision);throw new RuntimeException('Stale save accepted');}
    catch(DomainException){}
    $intervalRevision=$interval['revision'];
    $expected=$interval['saved']+$minutes*60+90;
    observer_check(!vp3_minute_status_v1($expected,$managed)['host_overdue']
        &&vp3_minute_status_v1($expected+1,$managed)['host_overdue'],
        "missing host starts become visible after the $minutes minute interval and grace period");
    $start=$clock-$clock%60-3600;
    $decisions=[];
    for($index=0;$index<=$minutes*2;$index++){
        $time=$start+$index*60+($index%2?1:3);
        $decision=vp3_worker_interval_tick_v1($managed,$time);
        if($decision['due'])$decisions[]=$index;
        if(vp3_worker_interval_tick_v1($managed,$time+2)['due'])throw new RuntimeException('Double launch');
        if($index===0)vp3_worker_interval_save_v1($managed,(string)$minutes,$intervalRevision);
    }
    $status=vp3_minute_status_v1($time,$managed);
    observer_check($decisions===[0,$minutes,2*$minutes]&&$status['configured_seconds']===$minutes*60
        &&$status['state']==='never_seen'&&!$status['cadence_verified']&&!$status['setting_applied'],
        "host jitter, duplicate starts and repeated saves preserve the $minutes minute interval without claiming a pass");
}
observer_check(vp3_worker_interval_tick_v1($managed,$clock)['due']
    &&!vp3_worker_interval_tick_v1($managed,$clock)['due'],'missed host checks resume with a single opportunity');
observer_check(vp3_minute_status_v1($clock,$managed)['host_overdue'],
    'a late host check is visible even when the short worker can start');
vp3_minute_observe_v1('completed',$clock-65,$managed);
vp3_minute_observe_v1('completed',$clock-5,$managed);
observer_check(!vp3_minute_status_v1($clock,$managed)['cadence_verified'],
    'matching legacy receipts cannot verify a new Admin choice');
file_put_contents($managed.'/worker-interval-v1.json','{"seconds":0}');
try{vp3_worker_interval_tick_v1($managed,$clock+60);throw new LogicException('Unreadable preference accepted');}
catch(RuntimeException){}
observer_check(!empty(vp3_minute_status_v1($clock,$managed)['interval_error'])
    &&vp3_worker_interval_save_v1($managed,'5','')['seconds']===300,
    'a broken setting blocks early work and can be repaired by an explicit save');

$shared=$healthRoot.'/shared';
mkdir($shared,0700);
vp3_minute_observe_v1('completed',$clock-1820,$shared,false,900);
observer_check(!vp3_minute_status_v1($clock-1819,$shared)['cadence_verified'],'a single scheduled run cannot verify its own interval');
vp3_minute_observe_v1('completed',$clock-920,$shared,false,900);
agent_worker_health_observe_v1(true,$shared,$clock-918);
$quarter=vp3_minute_status_v1($clock,$shared);
observer_check($quarter['state']==='completed'&&$quarter['cadence_verified']&&$quarter['interval_seconds']===900
    &&$quarter['expected_seconds']===900&&agent_worker_health_read_v1($shared,$clock)['state']==='fresh',
    'two successful shared-host passes verify 15 minutes and remain fresh during startup grace');
observer_check(vp3_minute_status_v1($clock+71,$shared)['state']==='overdue'&&agent_worker_health_read_v1($shared,$clock+71)['state']==='stale',
    'a genuinely missed quarter-hour pass goes overdue after 90 seconds of grace');
agent_worker_health_observe_v1(false,$shared,$clock-1);
observer_check(agent_worker_health_read_v1($shared,$clock)['state']==='failed','a newer failed sweep cannot borrow a successful scheduled receipt');
vp3_minute_observe_v1('completed',$clock-20,$shared);
observer_check(!vp3_minute_status_v1($clock,$shared)['cadence_verified']&&vp3_minute_status_v1($clock,$shared)['expected_seconds']===60,
    'a worker mode change resets the interval history');
vp3_minute_observe_v1('busy',$clock-1,$shared,false,900);
observer_check(vp3_minute_status_v1($clock,$shared)['state']==='busy'&&!vp3_minute_status_v1($clock,$shared)['cadence_verified'],
    'an overlapping run never verifies shared hosting cadence');
$cadence=vp3_minute_status_v1($clock,$healthRoot);
observer_check($cadence['cadence_verified']&&$cadence['interval_seconds']===61,'two recent completed passes verify cadence');
observer_check(!vp3_minute_status_v1($clock+160,$healthRoot)['cadence_verified'],'elapsed time invalidates cadence evidence');
vp3_minute_observe_v1('failed',$clock-1,$healthRoot);
observer_check(!vp3_minute_status_v1($clock,$healthRoot)['cadence_verified'],'a new failure supersedes two earlier successful passes');
file_put_contents($healthRoot.'/minute-v1.json','{"outcome":"PRIVATE_DATA"}');
observer_check(vp3_minute_status_v1($clock,$healthRoot)===['state'=>'unknown'],'invalid minute metadata is discarded');
$dir=$healthRoot.'/launch';
observer_check(vp3_minute_launch_v1($clock,$dir)===['stage'=>'unrecorded']&&!is_dir($dir),'status reads never provision missing storage');
observer_check(vp3_minute_checkpoint_v1($dir,$clock-37,'database'),'a CLI startup can be recorded before a database connection');
observer_check(vp3_minute_launch_v1($clock,$dir)['age']===37&&vp3_minute_status_v1($clock,$dir)['state']==='never_seen','a startup does not imply a completed pass');
observer_check(vp3_minute_backup_v1($pass,$dir)==='completed'&&$calls===2,
    'a failed startup cannot suppress recovery under the shared lock');
vp3_minute_checkpoint_v1($dir,$clock-97,'result');
observer_check(vp3_minute_launch_v1($clock,$dir)['stage']==='database','an older process cannot replace the latest invocation');
observer_check(!vp3_minute_checkpoint_v1($dir,$clock,'PRIVATE')&&vp3_minute_launch_v1($clock-100,$dir)===['stage'=>'unreadable'],'invalid checkpoints and future launches cannot claim readiness');
file_put_contents($dir.'/minute-launch-v1.json','{"stage":"PRIVATE"}');
observer_check(vp3_minute_launch_v1($clock,$dir)===['stage'=>'unreadable'],'malformed checkpoints disclose no raw data');
$late=$healthRoot.'/overlap';
vp3_minute_checkpoint_v1($late,$clock-2,'result');
vp3_minute_observe_v1('busy',$clock-2,$late);
vp3_minute_observe_v1('completed',$clock-63,$late);
$record=vp3_minute_status_v1($clock,$late);
observer_check($record['state']==='busy'&&strtotime($record['last_success'])===$clock-63&&!$record['cadence_verified'],
    'a slow lock holder completing after the next tick keeps both observations');
vp3_minute_checkpoint_v1($late,$clock-1,'database');
observer_check(vp3_minute_status_v1($clock+89,$late)['completion_overdue']===true,'a later startup without completion is visible after ninety seconds');
observer_check(!isset(vp3_minute_status_v1($clock+89,$late,true)['pending_seconds']),'backup cannot inherit a primary launch');
$separate=$healthRoot.'/separate';
mkdir($separate,0700);
vp3_minute_observe_v1('completed',$clock-61.25,$separate,background:true);
$inFlight=vp3_minute_status_v1($clock-10,$separate);
observer_check($inFlight['state']==='completed'&&$inFlight['background']==='running','local sweep is visible before delivery completes');
vp3_minute_observe_v1('completed',$clock-1.25,$separate,background:true);
vp3_minute_background_v1($clock-61.25,'failed',false,$separate);
$stillRunning=vp3_minute_status_v1($clock,$separate);
observer_check($stillRunning['background']==='running'&&$stillRunning['cadence_verified'],'prior delivery cannot replace a newer minute');
vp3_minute_background_v1($clock-1.25,'failed',false,$separate);
$failedDelivery=vp3_minute_status_v1($clock,$separate);
observer_check($failedDelivery['background']==='failed'&&$failedDelivery['state']==='completed','report a failed delivery separately from a completed sweep');
$entry=$healthRoot.'/entries';
observer_check(vp3_runner_readiness_v1($entry,time())['storage']==='missing'&&!is_dir($entry),'runner probes have no write side effects');
observer_check(vp3_runner_entry_v1($entry,'cloud')&&vp3_runner_readiness_v1($entry,time())['entry']==='cloud'
    &&vp3_minute_status_v1(time(),$entry)['state']==='never_seen','an actual non-minute entry cannot report a successful minute sweep');
observer_check(!vp3_runner_entry_v1($entry,'PRIVATE_PATH'),'never store raw arguments');
file_put_contents($entry.'/runner-entry-v1.json','{"mode":"PRIVATE_PATH"}');
observer_check(vp3_runner_readiness_v1($entry,time())['entry']==='unreadable','refuse unrecognized CLI startup evidence');
require __DIR__.'/fixtures/cloud-timer-cases-v1.php';
echo 'AGENT_WORKER_HEALTH_V1=PASS ('.$healthChecks.' cases)'.PHP_EOL;
