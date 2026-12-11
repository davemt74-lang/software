<?php
declare(strict_types=1);

// Disposable HTTP host for the actual source/watch/Chat controllers. Shared native
// fixtures provide only authentication, host schema and fixed provider transports.
$fixtureRoot=(string)getenv('VP3_CSG_HTTP_ROOT');
if($fixtureRoot===''||!str_starts_with($fixtureRoot,sys_get_temp_dir().'/vp3-chat-github-http-'))throw new LogicException('Choose a disposable GitHub Chat fixture root.');
define('CSG_HTTP_FIXTURE',true);
function vp3_github_retry_post_v1(string $path,string $token,int $timeout):array
{
    $root=getenv('VP3_CSG_HTTP_ROOT');
    file_put_contents($root.'/retry-writes.jsonl',json_encode(['path'=>$path],JSON_THROW_ON_ERROR)."\n",FILE_APPEND|LOCK_EX);
    return rr_post($path,$token,$timeout);
}
function vp3_github_release_download_http_v1(array $proof,string $token,string $target,callable $guard):void
{
    file_put_contents(getenv('VP3_CSG_HTTP_ROOT').'/release-downloads.jsonl',json_encode(['artifact_id'=>$proof['artifact_id']])."\n",FILE_APPEND|LOCK_EX);
    if(!empty(csg_http_fixture_state()['release_hold'])){$root=getenv('VP3_CSG_HTTP_ROOT');file_put_contents($root.'/release-entered','entered');$until=microtime(true)+8;while(!is_file($root.'/release-release')&&microtime(true)<$until)usleep(10000);}
    r10_download($proof,$token,$target,$guard);
}
define('STONEFELLOW_ROOT',$fixtureRoot.'/host');
require_once __DIR__.'/chat-sources-github-native-v1.php';
$pdo=new CsgPDO('sqlite:'.$fixtureRoot.'/data.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$GLOBALS['csgPdo']=$pdo;$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[CsgStatement::class,[$pdo]]);
$pdo->exec('PRAGMA busy_timeout=10000');
foreach(['NOW','UTC_TIMESTAMP'] as $name)$pdo->sqliteCreateFunction($name,static fn():string=>gmdate('Y-m-d H:i:s'));
$config=['base_path'=>'','base_url'=>'http://127.0.0.1','uploads'=>[]];
function user_roles_for_user(?array $user=null,bool $currentRead=false):array
{ $user??=current_user();if($currentRead&&$user)$user=csg_user((int)$user['id'],true);return $user?[(string)$user['role']]:[]; }
function user_roles():array { return ['member'=>'Member','admin'=>'Administrator']; }
function artist_workspace_v181_scope_id(?array $user=null):int { return 0; }
function permissions_schema_ready():bool { return false; }

function csg_http_fixture_state():array
{
    $file=getenv('VP3_CSG_HTTP_ROOT').'/state.json';return is_file($file)?json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR):[];
}
function csg_http_fixture_load_state():void
{
    $state=csg_http_fixture_state();$GLOBALS['csgPrStates']=$state['states']??[];$GLOBALS['csgHeads']=$state['heads']??[];
    // Expose competing canonical reads after the real account lock. Deferred
    // SQLite transactions must reserve their write before either snapshot is read.
    if(!empty($state['owner_lock_pause'])){$paused=false;db()->beforeStatement=static function($sql,$params,$db)use(&$paused):void{
        if(!$paused&&$db->inTransaction()&&preg_match('/\ASELECT \* FROM agent_github_(?:ci_insights|releases|linked_plans)_v1 /D',$sql)){$paused=true;usleep(150000);}
    };}

    if(!empty($state['coordination_hold']))db()->beforeStatement=static function($sql,$params,$db):void{if(str_contains($sql,'INSERT INTO agent_github_linked_plans_v1')&&empty($GLOBALS['rcHeld'])){$GLOBALS['rcHeld']=true;$root=getenv('VP3_CSG_HTTP_ROOT');file_put_contents($root.'/linked-entered','entered');$until=microtime(true)+8;while(!is_file($root.'/linked-release')&&microtime(true)<$until)usleep(10000);}};
    $GLOBALS['csgReleaseMode']=!empty($state['releases']);
    if($GLOBALS['csgReleaseMode']){require_once __DIR__.'/github-release-native-v1.php';$GLOBALS['r10Runs']=$state['release_runs'];$GLOBALS['r10Reads']=[];$GLOBALS['r10Mode']=$state['release_mode']??'normal';$GLOBALS['r10Downloads']=0;$GLOBALS['r10Hook']=static function(string $path):void{file_put_contents(getenv('VP3_CSG_HTTP_ROOT').'/release-reads.jsonl',json_encode(['path'=>$path])."\n",FILE_APPEND|LOCK_EX);};}
    $GLOBALS['csgCiMode']=!empty($state['ci']);
    if($GLOBALS['csgCiMode']){require_once __DIR__.'/github-ci-insights-native-v1.php';$GLOBALS['ciReads']=[];$GLOBALS['ciMode']=$state['ci_mode']??'normal';$GLOBALS['ciPrReads']=0;
        $GLOBALS['ciHook']=static function(string $path):void{file_put_contents(getenv('VP3_CSG_HTTP_ROOT').'/ci-reads.jsonl',json_encode(['path'=>$path])."\n",FILE_APPEND|LOCK_EX);if(!empty(csg_http_fixture_state()['ci_hold'])&&str_contains($path,'/actions/runs/102')&&empty($GLOBALS['ciHeld'])){$GLOBALS['ciHeld']=true;$root=getenv('VP3_CSG_HTTP_ROOT');file_put_contents($root.'/ci-entered','entered');$until=microtime(true)+8;while(!is_file($root.'/ci-release')&&microtime(true)<$until)usleep(10000);}};}
    $GLOBALS['csgRepairMode']=!empty($state['repairs']);
    if(!empty($state['dependencies']))require_once __DIR__.'/github-dependencies-native-v1.php';
    $GLOBALS['csgRetryMode']=!empty($state['retries']);
    if($GLOBALS['csgRetryMode']){
        require_once __DIR__.'/github-retry-native-v1.php';
        $GLOBALS['rrWrites']=0;$GLOBALS['rrAttempt']=$state['retry_attempt']??1;$GLOBALS['rrLost']=!empty($state['retry_lost']);
        $GLOBALS['rrPostStatus']=$state['retry_status']??201;$GLOBALS['rrActions']=$state['retry_actions']??'write';
        $GLOBALS['rrPush']=$state['retry_push']??true;
    }
    if($GLOBALS['csgRepairMode']){
        require_once __DIR__.'/github-repair-native-v1.php';
        putenv('VP3_AGENT_DEVELOPMENT_BASE_SHA='.str_repeat('d',40));putenv('VP3_AGENT_DEVELOPMENT_RUNNER_TOKEN='.str_repeat('t',48));
        putenv('VP3_AGENT_DEVELOPMENT_PREVIEW_ORIGIN=https://isolated-stage.example.net');
        putenv('VP3_AGENT_DEVELOPMENT_GITHUB_PUBLICATION=1');
        if(isset($state['published_pr']))$GLOBALS['grPublishedPr']=$state['published_pr'];
    }
    $GLOBALS['csgCheckOrder']=!empty($state['check_order']);$GLOBALS['csgProviderStatus']=(int)($state['provider_status']??200);
    $GLOBALS['csgDenied']=$state['denied']??[];$GLOBALS['csgHttpReads']=[];
    $GLOBALS['csgHttpHook']=static function(string $path,int $timeout):void{
        $root=getenv('VP3_CSG_HTTP_ROOT');$input=$GLOBALS['csgHttpInput']??[];
        file_put_contents($root.'/provider-reads.jsonl',json_encode(['action'=>$input['action']??'cli','request_id'=>$input['request_id']??null,'path'=>$path],JSON_THROW_ON_ERROR)."\n",FILE_APPEND|LOCK_EX);
        if(($input['action']??'')==='create'&&!empty(csg_http_fixture_state()['hold_create'])&&!isset($GLOBALS['csgHttpHeld'])){
            $GLOBALS['csgHttpHeld']=true;file_put_contents($root.'/create-entered','entered');$until=microtime(true)+20;
            while(!is_file($root.'/create-release')&&microtime(true)<$until)usleep(10000);
        }
    };
}
function csg_http_fixture_session(?int $owner=1):void
{
    if(session_status()!==PHP_SESSION_ACTIVE)session_start();
    if(!isset($_SESSION['user_id'])||isset($_SERVER['HTTP_X_TEST_USER']))csg_session($owner);
}
function csg_http_fixture_seed(bool $repairs=false,bool $retries=false,bool $dependencies=false,bool $insights=false,bool $releases=false,bool $coordination=false):void
{
    csg_schema(db());csg_fixture(true);vp3_chat_github_watches_install_v1(db());
    if($repairs){require_once __DIR__.'/github-repair-native-v1.php';gr_fixture();}
    if($retries){require_once __DIR__.'/github-retry-native-v1.php';rr_fixture();}
    if($dependencies){require_once __DIR__.'/github-dependencies-native-v1.php';gd_fixture();}
    if($insights){require_once __DIR__.'/github-ci-insights-native-v1.php';ci_fixture();}
    if($releases){require_once __DIR__.'/github-release-native-v1.php';r10_service();}
    if($coordination){require_once __DIR__.'/github-release-coordination-v1.php';rc_fixture();}
    file_put_contents(getenv('VP3_CSG_HTTP_ROOT').'/state.json',json_encode(['releases'=>$releases,'release_runs'=>$GLOBALS['r10Runs']??[],'ci'=>$insights,'repairs'=>$repairs||$retries,'retries'=>$retries,'dependencies'=>$dependencies,'investigation'=>$repairs||$retries,'states'=>$dependencies?['17'=>'passed','18'=>'passed','19'=>'passed']:($repairs||$retries?['17'=>'failure']:[])],JSON_THROW_ON_ERROR));
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
}
function csg_http_fixture_worker(string $outcome='failure'):array
{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $pdo=db();$rows=$pdo->query("SELECT id,number FROM agent_github_watches_v1 WHERE status='active'")->fetchAll(PDO::FETCH_ASSOC);
    $state=csg_http_fixture_state();foreach($rows as $row)$state['states'][(string)$row['number']]=$outcome;
    file_put_contents(getenv('VP3_CSG_HTTP_ROOT').'/state.json',json_encode($state,JSON_THROW_ON_ERROR));csg_http_fixture_load_state();
    $pdo->exec("UPDATE agent_github_watches_v1 SET next_due_epoch=0,retry_until=0 WHERE status='active'");
    $result=vp3_github_watch_tick_v1($pdo,null,!empty($state['retries'])?'rr_http':(!empty($state['repairs'])?'gr_http':(!empty($state['investigation'])?'csg_http_fixture_investigation':'csg_http')),20);
    vp3_chat_github_watch_drain_v1($pdo,null,20);
    return $result;
}
/** Only the provider boundary is synthetic; collection and persistence are native. */
function csg_http_fixture_investigation(string $path,string $token,int $timeout):array
{
    static $head='';
    if(preg_match('~/pulls/([0-9]+)$~',$path,$match))$head=csg_pr((int)$match[1])['head']['sha'];
    $base='/repos/fixture/private-repo';
    $body=match($path){
        $base.'/actions/runs/102/attempts/1'=>['id'=>102,'head_sha'=>$head,'run_attempt'=>1,'repository'=>['id'=>7],'status'=>'completed','conclusion'=>'failure'],
        $base.'/actions/runs/102/attempts/1/jobs?per_page=100&page=1'=>['total_count'=>1,'jobs'=>[['id'=>201,'run_id'=>102,'head_sha'=>$head,'run_attempt'=>1,'status'=>'completed','conclusion'=>'failure','steps'=>[['conclusion'=>'failure']],'check_run_url'=>'https://api.github.com'.$base.'/check-runs/301']]],
        $base.'/actions/jobs/201/logs'=>vp3_github_investigation_log_sample_v1('##[error] SyntaxError: PRIVATE_RAW_LOG_SENTINEL',false),
        $base.'/check-runs/301'=>['id'=>301,'head_sha'=>$head,'output'=>['annotations_count'=>1]],
        $base.'/check-runs/301/annotations?per_page=30&page=1'=>[['annotation_level'=>'failure','message'=>'Syntax error PRIVATE_RAW_ANNOTATION_SENTINEL','path'=>'src/app.php']],
        default=>preg_match('~/pulls/[0-9]+/files\?~',$path)?[['filename'=>'src/app.php']]:null,
    };
    return $body===null?csg_http($path,$token,$timeout):['status'=>200,'headers'=>['x-ratelimit-remaining'=>'4990'],'body'=>$body];
}

csg_http_fixture_load_state();
if(PHP_SAPI!=='cli'){
    ini_set('session.use_cookies','1');$GLOBALS['csgHttpInput']=json_decode((string)file_get_contents('php://input'),true)?:[];
    $owner=isset($_SERVER['HTTP_X_TEST_USER'])?(int)$_SERVER['HTTP_X_TEST_USER']:1;csg_http_fixture_session($owner>0?$owner:null);
}
