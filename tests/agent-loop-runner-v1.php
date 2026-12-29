<?php
declare(strict_types=1);

// Real clock, CLI child, worker settings, locks, SQLite selection, and scope.
// Only the main worker and the owner work itself are local doubles.
if(PHP_SAPI!=='cli')exit(64);
$source=dirname(__DIR__);
$root=sys_get_temp_dir().'/vp3-loop-test-'.bin2hex(random_bytes(8));
$dir=$root.'/private/runtime-v125/workers';
mkdir($root.'/includes',0700,true);
function loop_check(bool $ok,string $name):void{
    if(!$ok)throw new RuntimeException($name);
    echo "PASS $name\n";
}
function loop_wait(callable $done,int $seconds):bool{
    $until=microtime(true)+$seconds;
    do{clearstatcache();if($done())return true;usleep(50000);}while(microtime(true)<$until);
    return false;
}
function loop_clean(string $dir):void{
    if(!is_dir($dir)){unlink($dir);return;}
    foreach(scandir($dir) as $name)if($name!=='.'&&$name!=='..')loop_clean($dir.'/'.$name);
    rmdir($dir);
}
$clock=null;
try{
    foreach(['agent-cloud-timer-v1.php','agent-loop-worker-v1.php','includes/agent-worker-interval-v1.php',
        'includes/agent-worker-timer-v1.php','includes/agent-loop-runner-v1.php','includes/agent-initiative-scope-v1.php',
        'includes/agent-memory-scope-v410.php','includes/request-performance.php'] as $path)copy($source.'/'.$path,$root.'/'.$path);
    file_put_contents($root.'/agent-scheduled-worker-v1.php',<<<'MAIN'
<?php
require_once __DIR__.'/includes/agent-worker-interval-v1.php';
$dir=__DIR__.'/private/runtime-v125/workers';
if(!defined('VP3_TIMER_PASS_V1')||!vp3_worker_interval_tick_v1($dir,time(),'timer')['due'])exit(1);
file_put_contents(__DIR__.'/main',"pass\n",FILE_APPEND);
$until=time()+25;
while(!is_file(__DIR__.'/release')&&time()<$until)usleep(50000);
file_put_contents(__DIR__.'/finished','yes');
MAIN);
    foreach(['agent-initiative-v1.php','agent-job-worker-v1900.php','agent-loop-v1.php'] as $file)
        file_put_contents($root.'/includes/'.$file,'<?php');
    file_put_contents($root.'/includes/bootstrap.php',<<<'FIXTURE'
<?php
if(!defined('VP3_SPECIALIST_USAGE_READ_ONLY')||!VP3_SPECIALIST_USAGE_READ_ONLY)throw new RuntimeException('Maintenance guard missing');
require_once __DIR__.'/agent-memory-scope-v410.php';
require_once __DIR__.'/agent-initiative-scope-v1.php';
function db():PDO{
    static $db;
    return $db??=new PDO('sqlite:'.dirname(__DIR__).'/loop.db',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
}
function agent_brain_schema_ready():bool{return true;}
function agent_job_engine_schema_ready_v1900(PDO $db):bool{return true;}
function agent_cognitive_loop_v310_user(int $uid):array{return ['id'=>$uid];}
function vp3_initiative_policy_v1(array $user,int $agent):array{
    return ['enabled'=>true,'agent_id'=>$agent===41?99:$agent];
}
function vp3_initiative_access_v1(PDO $db,array $user,array $policy):array{
    if($policy['agent_id']===51)throw new RuntimeException('withdrawn',403);
    return $user+['verified'=>true];
}
function vp3_agent_loop_pass_v1(PDO $db,array $user,array $policy,int $now,string $origin):array{
    $agent=$policy['agent_id'];
    if(empty($user['verified'])||vp3_agent_memory_scope_current_v410($user)!==$agent)throw new LogicException('Scope lost');
    if($agent===82||$agent===83)return ['state'=>$agent===82?'authority_changed':'superseded'];
    if($agent===61)$db->beginTransaction();
    $db->prepare('INSERT INTO observed VALUES(?,?,?,?)')->execute([$user['id'],$agent,$now,$origin]);
    if($agent===61)throw new RuntimeException('secret payload');
    return ['state'=>'complete'];
}
FIXTURE);
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
    require_once $root.'/includes/bootstrap.php';
    require_once $root.'/includes/agent-worker-interval-v1.php';
    require_once $root.'/includes/agent-loop-runner-v1.php';
    $db=db();
    $db->exec("CREATE TABLE observed(uid INTEGER,agent INTEGER,at INTEGER,origin TEXT);
        CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER);
        INSERT INTO users VALUES(1,1),(2,1),(3,1),(4,1),(5,1),(6,1),(7,1),(8,0);
        CREATE TABLE agent_memory_items(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,
            memory_type TEXT DEFAULT 'initiative_policy',subject TEXT DEFAULT 'owner-opt-in',
            is_active INTEGER DEFAULT 1,metadata_json TEXT DEFAULT '{\"enabled\":true}');
        INSERT INTO agent_memory_items(id,user_id,user_agent_id) VALUES(1,8,81),(2,7,72),(3,7,73),(4,7,74),
            (5,1,NULL),(6,2,21),(7,1,11),(8,3,31),(9,4,41),(10,5,51),(11,6,61),(12,7,71),
            (13,7,82),(14,7,83);
        UPDATE agent_memory_items SET is_active=0 WHERE id=2 OR id>8;
        UPDATE agent_memory_items SET metadata_json='broken' WHERE id=3;
        UPDATE agent_memory_items SET metadata_json='{\"enabled\":false}' WHERE id=4;");
    $log=$root.'/log';
    ini_set('error_log',$log);
    $launch=static function(string $file,array $args=[])use($root,$log){
        return proc_open([PHP_BINARY,'-d','register_argc_argv=1',$root.'/'.$file,...$args],
            [['file','/dev/null','r'],['file',$log,'a'],['file',$log,'a']],$pipes,$root);
    };
    $checkpoint=$dir.'/agent-loop-v1.json';
    $receipt=static fn()=>is_file($checkpoint)?json_decode((string)file_get_contents($checkpoint),true):[];
    loop_check(proc_close($launch('agent-loop-worker-v1.php',['--timer']))===0&&!is_file($checkpoint),
        'no timer work before the first saved interval');
    $saved=vp3_worker_interval_save_v1($dir,'5','');
    $clock=$launch('agent-cloud-timer-v1.php');
    loop_check(loop_wait(static fn()=>($receipt()['state']??'')==='complete'&&is_file($root.'/main'),6),
        'the real CLI clock and its local child run without a browser');
    loop_check(vp3_agent_loop_run_v1($db,'cron',$dir)['state']==='recent','fresh timer prevents a duplicate cron pass');
    loop_check($receipt()['cursor']===8&&$receipt()['completed']===4,'fast scopes share the same bounded visit');
    $firstAt=$receipt()['started'];
    loop_check(loop_wait(static fn()=>($receipt()['started']??0)>$firstAt&&$receipt()['state']==='complete',14),
        'a second local turn runs while the main worker is busy');
    $rows=$db->query('SELECT * FROM observed ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
    loop_check(array_column($rows,'agent')===[0,21,11,31,0,21,11,31]&&array_unique(array_column($rows,'origin'))===['timer']
        &&$rows[4]['at']-$rows[0]['at']>=9&&$rows[4]['at']-$rows[0]['at']<=13,
        'rotates opted-in scopes every ten seconds, skipping inactive, invalid and disabled policies');
    loop_check(file_get_contents($root.'/main')==="pass\n"&&!is_file($root.'/finished')
        &&vp3_worker_interval_read_v1($dir)['seconds']===300,'local turns cannot claim or accelerate the main interval');
    vp3_worker_interval_save_v1($dir,'5',$saved['revision'],false);
    touch($root.'/release');
    loop_check(loop_wait(static fn()=>!proc_get_status($clock)['running']&&is_file($root.'/finished'),6),
        'switching off the clock stops both timers and lets admitted work finish');
    proc_close($clock);$clock=null;
    loop_check(proc_close($launch('agent-loop-worker-v1.php',['--timer']))===0&&$receipt()['cursor']===8,
        'a child launched after the clock was disabled cannot advance work');
    $lease=fopen($dir.'/agent-loop-v1.lock','c+');
    flock($lease,LOCK_EX);
    loop_check(vp3_agent_loop_run_v1($db,'cron',$dir)['state']==='busy','a concurrent worker yields without waiting');
    fclose($lease);
    $db->exec("UPDATE agent_memory_items SET is_active=1 WHERE id>8");
    $recover=static function(int $limit=2)use($receipt,$checkpoint,$db,$dir){
        $old=$receipt();$old['started']=time()-60;
        vp3_agent_loop_save_cursor_v1($checkpoint,$old);
        return vp3_agent_loop_run_v1($db,'cron',$dir,$limit);
    };
    $db->beginTransaction();
    loop_check(vp3_agent_loop_run_v1($db,'cron',$dir)['state']==='skipped'&&$db->inTransaction(),
        'never run inside a caller transaction or roll it back');
    $db->rollBack();
    loop_check(vp3_agent_loop_run_v1($db,'browser',$dir)['state']==='skipped',
        'an interactive origin cannot use the scheduled runner');
    vp3_agent_memory_scope_set_current_v410(900,1234);
    loop_check($recover()['skipped']===2,'wrong-agent policies and withdrawn access are rechecked before work');
    $turn=$recover();
    loop_check($turn['completed']===1&&$turn['failed']===1&&!$db->inTransaction()
        &&$db->query("SELECT agent FROM observed WHERE origin='cron'")->fetchAll(PDO::FETCH_COLUMN)===[71],
        'cron recovers the saved cursor, rolls back a failed owner and continues to the next');
    $turn=$recover();
    loop_check($turn['skipped']===2&&$turn['completed']===0,
        'superseded and revoked turns never count as completed work');
    loop_check(vp3_agent_memory_scope_current_v410(['id'=>900])===1234&&$recover(1)['cursor']===5,
        'restores caller scope and wraps the cursor while respecting the owner limit');
    // Three bounded passes under a backlog of distinct opted-in owners.
    $db->exec('UPDATE agent_memory_items SET is_active=0');
    foreach(range(101,124) as $i){
        $db->exec("INSERT INTO users VALUES($i,1);INSERT INTO agent_memory_items(id,user_id,user_agent_id) VALUES($i,$i,$i)");
    }
    foreach(range(1,3) as $round){
        $batch=$recover(8);
        loop_check($batch['completed']===8&&$batch['attempted']===8&&!$batch['failed'],
            "Contended rotation $round commits eight eligible owners");
    }
    loop_check($db->query('SELECT uid FROM observed WHERE uid>=101 ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN)===range(101,124),
        'Three passes serve 24 active owners exactly once with no duplicate or starvation');
    loop_check(!str_contains(file_get_contents($log).file_get_contents($checkpoint),'secret payload'),
        'worker receipts and errors exclude raw source content');
}finally{
    if(is_resource($clock)){touch($root.'/release');proc_terminate($clock);proc_close($clock);}
    loop_clean($root);
}
