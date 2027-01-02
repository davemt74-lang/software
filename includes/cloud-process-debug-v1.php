<?php
declare(strict_types=1);

/** Operation metadata only. No input stream, URLs, identities, exception text or response bodies. */
final class Vp3CloudProcessV1
{
    private static bool $registered=false;
    private static int $start=0;
    private static ?string $bufferedTiming=null;
    private static array $clock=[];
    private static array $durations=[];
    private static array $decisions=[],$jobEvents=[];
    private static float $jobFloor=0;
    private static int $claimId=0;
    private static float $claimStart=0;
    private const OWNER_SOURCES=['heartbeat','adoption','cleanup','coordination','office','receipt','assessment','review','recovery','job'];
    private static array $ownerHeaders=[];
    private const CODES=[
        'owner'=>self::OWNER_SOURCES,'overlap'=>self::OWNER_SOURCES,
        'auth'=>['signed_in','restored','session_missing','credential_missing','session_unavailable',
            'lookup_unavailable','invalid','revoked','disabled','expired','logout','logout_pending','changed','login_required','retry','active'],
        'job'=>['claim','claimed','stale','conflict','busy','deadlock','rollback','retry','timeout','committed','ambiguous',
            'reconciled','duplicate','failed','save_failed','provider_rejected','source_changed']
    ];
    private const SQL=['db.commit','db.rollback','db.owner_lock','db.owner_hold','db.job_claim','db.job_save','db.receipt'];
    private const HTTP=['session.open'=>'open','session.restore'=>'restore','db.account_read'=>'account',
        'db.device_write'=>'device','db.team_read'=>'teamread','db.team_write'=>'teamwrite',
        'db.owner_hold'=>'hold','db.commit'=>'commit','db.rollback'=>'rollback','db.job_claim'=>'claim','db.job_save'=>'save'];

    private const SPANS=['db.owner_lock','db.chat_access','db.review_save','db.find_owners','db.schema',
        'provider.routing','session.routing','provider.voice','db.phone_owner','coordination','ob1','followups','inbox','initiative'];
    private static string $prior='';
    private static array $locations=[];
    private static int $startedAt=0;
    private static string $route='',$id='',$phase='entry',$issue='';
    private static bool $page=false;
    private const MARKERS=['opening','identity','features','account','gates','runtime','maintenance_begin',
        'runtime_jobs','commerce','referrals','cognition','outcomes','radar','signal_scan','owner_lock','owner_locked',
        'account_read','session_rechecked','activity_saved','eyes_write','eyes_saved','eyes_memory','adoption','notices','diagnostic_core','specialist_read',
        'speech_lookup','speech_access','speech_lock','speech_locked','speech_append','speech_project','speech_verify','speech_complete'];
    public static function isAnnotationRoute(string $route):bool
    {
        return in_array($route, [
            'api/annotated-onboarding-v1.php', 'api/browser-share.php', 'api/browser-share-media-v2040.php',
            'api/browser-source-feed-v2050.php', 'api/browser-trust-v2080.php', 'api/live-rooms-v2070.php',
            'api/research-projects-v2060.php', 'api/search-v2090.php',
        ], true);
    }

    public static function canView():bool
    {
        if(!function_exists('current_user')||!function_exists('user_has_role')||!function_exists('has_permission'))return false;
        $user=current_user();
        return $user && user_has_role('admin',$user) && has_permission('admin.access',$user)
            && has_permission('account.access',$user) && !isset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1'])
            && (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1()===null);
    }
    /** The only history kept in a session is a bounded list of opaque request IDs. */
    private static function remember(string $key,int $limit):void
    {
        $recent=is_array($_SESSION[$key]??null)?$_SESSION[$key]:[];
        $recent[]=self::$id;
        $_SESSION[$key]=array_slice($recent,-$limit);
    }
    public static function begin():void
    {
        if(self::$start||getenv('VP3_PROCESS_DEBUG')==='off')return;
        try{
            $root=dirname(__DIR__).'/';
            $path=realpath($_SERVER['SCRIPT_FILENAME']??'');
            if(!$path||!str_starts_with($path,$root))return;
            $route=substr($path,strlen($root));
            if(!preg_match('~\A(?:(?:api|admin|cron|jobs|scripts)/)?[a-zA-Z0-9_-]{1,92}\.php\z~D',$route))return;
            $timerPass=$route==='agent-cloud-timer-v1.php'&&defined('VP3_TIMER_PASS_V1')&&VP3_TIMER_PASS_V1;
            if(PHP_SAPI==='cli'&&!$timerPass&&!preg_match('~(?:worker|^cron/|^scripts/|^jobs/|hardware-store-reservations)~',$route))return;
            // Schema reports are deliberately read-only, even for diagnostics.
            if(PHP_SAPI==='cli'&&str_starts_with($route,'scripts/music-')&&!in_array('--migrate',$GLOBALS['argv']??[],true))return;
            self::$route=$route;self::$id=bin2hex(random_bytes(8));self::$start=hrtime(true);self::$startedAt=(int)round(microtime(true)*1000);
            self::$ownerHeaders=[];
            if(PHP_SAPI!=='cli'&&!headers_sent())header_register_callback([self::class,'headers']);
            if(!self::$registered){
                register_shutdown_function([self::class,'finish']);
                self::$registered=true;
            }
        }catch(Throwable){}
    }
    private static function ms():int{return min(86400000,max(0,(int)round((hrtime(true)-self::$start)/1000000)));}
    // Wall time per operation, including failures. Nested operations overlap.
    // Keep a bounded aggregate, never identifiers, queries or argument values.
    private static function validSpan(string $key):bool
    {
        if(in_array($key,self::SPANS,true)||isset(self::HTTP[$key])||in_array($key,self::SQL,true))return true;
        if(!preg_match('/\A(?:source|review)[.]([a-z0-9-]{1,40})\z/D',$key,$m))return false;
        if(!function_exists('vp3_specialist_catalog_v1')&&is_file(__DIR__.'/agent-specialist-catalog-v1.php'))
            require_once __DIR__.'/agent-specialist-catalog-v1.php';
        return function_exists('vp3_specialist_catalog_v1')&&isset(vp3_specialist_catalog_v1()[$m[1]]);
    }
    /** Only fixed reason codes. Do not capture IDs, exception messages or SQL. */
    public static function decision(string $kind,string $code):void
    {
        if(!self::$start||!in_array($code,self::CODES[$kind]??[],true))return;
        $key=$kind.'.'.$code;
        self::$decisions[$key]=min(1000000,(self::$decisions[$key]??0)+1);
        if($kind==='job')self::jobEvent($key,1);
        if($kind==='auth'&&in_array($code,['restored','signed_in'],true)
            &&($_SESSION['vp3_trace_owner_v1']??null)!==($_SESSION['user_id']??null)){
            // Restoration follows the initial session marker. Associate this
            // single navigation with the new account without moving the timer.
            self::stage('authenticated');
        }
    }
    private static function jobEvent(string $key,int $value):void
    {
        if(count(self::$jobEvents)>=128)self::$jobFloor=array_shift(self::$jobEvents)[0];
        self::$jobEvents[]=[microtime(true),$key,$value];
    }
    /** Zero-byte local markers only. A lock on a marker never grants authority,
     * queues work or participates in database locking. An unlocked remnant of
     * a crashed worker is not evidence. Never emit the path or an account key. */
    private static function ownerMarker(int $owner,string $source):?string
    {
        $dir=dirname(self::path('jobs'));
        if(!is_dir($dir)||is_link($dir)||is_link(dirname($dir))||is_link(dirname($dir,2)))return null;
        $path=$dir.'/hold-'.hash('sha256',$source.'|'.$owner).'.lock';
        return is_link($path)?null:$path;
    }
    /** Call only after locking users.id, and release in the transaction's
     * finally block. A missing or read-only process directory loses only the
     * local overlap sample. Durations and request attribution still work. */
    public static function ownerHold(int $owner,string $source):?Closure
    {
        if(!self::$start||$owner<1||!in_array($source,self::OWNER_SOURCES,true))return null;
        $since=hrtime(true);
        self::decision('owner',$source);
        self::$ownerHeaders['Source']??=$source;
        $handle=$file=null;
        try{
            $file=self::ownerMarker($owner,$source);
            if($file&&(!file_exists($file)||is_file($file))&&($fp=@fopen($file,'c'))){
                if(@flock($fp,LOCK_EX|LOCK_NB))$handle=$fp;
                else fclose($fp);
            }
        }catch(Throwable){}
        return static function()use($since,$handle,$file):void{
            self::duration('db.owner_hold',$since);
            if(is_resource($handle)){
                try{@unlink($file);}catch(Throwable){}
                fclose($handle);
            }
        };
    }
    /** Sample only a failed users.id NOWAIT read. Local overlap is evidence
     * of a competing section, never proof of which DB session blocked us. */
    public static function ownerOverlap(int $owner):void
    {
        if(!self::$start||$owner<1)return;
        try{
            foreach(self::OWNER_SOURCES as $source){
                $file=self::ownerMarker($owner,$source);
                if(!$file||!is_file($file)||!($fp=@fopen($file,'rb')))continue;
                try{
                    if(!@flock($fp,LOCK_SH|LOCK_NB,$busy)&&$busy){
                        self::decision('overlap',$source);
                        self::$ownerHeaders['Overlap']=$source;
                        return;
                    }
                }finally{fclose($fp);}
            }
        }catch(Throwable){}
    }
    /** Workers can process different owners in one PHP invocation. A request-wide
     * aggregate must never be treated as evidence for a single workflow attempt. */
    public static function claim(int $runId):void
    {
        if(!self::$start)return;
        // In memory only. Claim timestamps travel with the lease *after* the
        // lock work, so count the earlier wait only for this exact run.
        self::$claimId=$runId;
        self::$claimStart=microtime(true);
        self::decision('job','claim');
    }
    public static function jobEvidence(float $since,int $runId):array
    {
        if(!self::$start||$since<=0||!is_finite($since))return [];
        if($runId>0&&self::$claimId===$runId)$since=self::$claimStart;
        self::$claimId=0;
        self::$claimStart=0;
        $details=[];
        foreach(self::$jobEvents as [$at,$key,$value])if($at>=$since)
            $details[$key]=min(86400000000,($details[$key]??0)+$value);
        if(self::$jobFloor>=$since)$details['truncated']=1;
        return $details;
    }
    private static function safeDecisions(mixed $values):array
    {
        if(!is_array($values))return [];
        $out=[];
        foreach(self::CODES as $kind=>$codes)foreach($codes as $code){
            $key=$kind.'.'.$code;
            $n=$values[$key]??null;
            if(is_int($n)&&$n>0&&$n<=1000000)$out[$key]=$n;
        }
        return $out;
    }
    public static function duration(string $key,int|float $since):void
    {
        if(!self::$start)return;
        try{
            $us=(int)min(86400000000,max(0,round((hrtime(true)-$since)/1000)));
            if(!self::validSpan($key))return;
            if(in_array($key,self::SQL,true))self::jobEvent($key,$us);
            [$count,$total,$max]=self::$durations[$key]??[0,0,0];
            if($count<1000000)self::$durations[$key]=[$count+1,min(86400000000,$total+$us),max($max,$us)];
        }catch(Throwable){}
    }
    private static function durationDetails(mixed $values,array &$ownerTimes):array
    {
        if(!is_array($values))return [];
        $details=[];
        foreach($values as $key=>$v){
            if(!is_string($key)||!self::validSpan($key)||!is_array($v)||!array_is_list($v)||count($v)!==3)continue;
            [$count,$total,$max]=$v;
            if(!is_int($count)||!is_int($total)||!is_int($max)||$count<1||$count>1000000
                ||$max<0||$max>$total||$total>86400000000)continue;
            $details[$key]=$v;
        }
        uasort($details,static fn($a,$b)=>$b[1]<=>$a[1]);
        $lines=[];
        foreach($details as $key=>[$count,$total,$max]){
            if($key==='db.owner_lock')$ownerTimes['owner_wait_ms']=(int)round($total/1000);
            if($key==='db.owner_hold')$ownerTimes['owner_hold_ms']=(int)round($total/1000);
            $lines[]=$key.' · '.round($total/1000,2).' ms total · '.$count.' calls · '.round($max/1000,2).' ms longest';
        }
        return $lines;
    }
    public static function stage(string $phase):void
    {
        if(!self::$start)return;
        if(in_array($phase,['session','authenticated'],true) && PHP_SAPI!=='cli' && session_status()===PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])){
            // No session id, hash, account or payload is logged.
            if(($_SESSION['vp3_trace_owner_v1']??null)!==$_SESSION['user_id']){
                unset($_SESSION['vp3_annotation_traces_v1'],$_SESSION['vp3_previous_process_v1'],$_SESSION['vp3_page_traces_v1'],
                    $_SESSION['vp3_phone_traces_v1'],$_SESSION['vp3_wait_traces_v1'],
                    $_SESSION['vp3_activity_traces_v1'],$_SESSION['vp3_eyes_traces_v1']);
                self::$prior='';
                $_SESSION['vp3_trace_owner_v1']=$_SESSION['user_id'];
            }
            $prior=$_SESSION['vp3_previous_process_v1']??null;
            if($phase==='session'&&self::ms()>=250 && is_string($prior)&&preg_match('/\A[a-f0-9]{16}\z/D',$prior))self::$prior=$prior;
            $_SESSION['vp3_previous_process_v1']=self::$id;
            $get=($_SERVER['REQUEST_METHOD']??'')==='GET';
            self::$page=$get && (in_array(self::$route,['chat.php','upgrade.php'],true)
                ||str_starts_with(self::$route,'admin/')||($_SERVER['HTTP_SEC_FETCH_DEST']??'')==='document');
            if(self::$route==='api/agent-activity-v94.php')self::remember('vp3_activity_traces_v1',3);
            if(self::$route==='api/agent-eyes.php')self::remember('vp3_eyes_traces_v1',3);
            // Only include the signed-in web session. Bearer clients can belong to a different account.
            if (self::isAnnotationRoute(self::$route) && !isset($_SERVER['HTTP_AUTHORIZATION'])
                && !isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && !isset($_SERVER['HTTP_X_VP3_CONTRACT_VERSION'])
                && self::$route !== 'api/browser-trust-v2080.php') self::remember('vp3_annotation_traces_v1',4);
            if(self::$page||$phase==='authenticated'){
                self::remember('vp3_page_traces_v1',8);
            }elseif(self::$route==='api/phone-workspace-v1.php'){
                self::remember('vp3_phone_traces_v1',10);
            }elseif(self::$prior!==''){
                self::remember('vp3_wait_traces_v1',4);
            }
        }
        if(in_array($phase,self::MARKERS,true)){
            self::$clock[$phase]=self::ms();
            return;
        }
        if($phase==='released'){
            if(isset(self::$clock['session']))self::$clock['held']??=max(0,self::ms()-self::$clock['session']);
            return;
        }
        if(in_array($phase,['session','bootstrap','controller','initiative_work','upgrade_check','followups','inbox','maintenance','initiative','initiative_busy','initiative_unavailable','dispatch','complete','busy'],true)){
            self::$clock[$phase]=self::ms();self::$phase=$phase;
        }
    }
    /** Current opaque trace for HTTP response correlation. Empty when disabled. */
    public static function requestId():string
    {
        return self::$id;
    }
    /** Milliseconds to the session-ready marker, including request startup. */
    public static function sessionReadyMs():?int
    {
        return isset(self::$clock['session'])?(int)self::$clock['session']:null;
    }

    public static function issue(string $code):void
    {
        if(in_array($code,['partial','failed','busy','timeout','stale','unavailable','account_unavailable','session_changed','activity_busy','activity_changed','activity_unavailable'],true))self::$issue=$code;
    }
    /** Admin only. Never persist a path, exception message, identity or stack. */
    public static function faultLocation(string $part,Throwable $error):void
    {
        if(!self::$start||!in_array($part,['annotation','image','initiative'],true))return;
        $file=$error->getFile();
        if(!in_array(dirname($file),[__DIR__,dirname(__DIR__).'/api'],true))return;
        $name=basename($file);
        if(preg_match('/\A[a-zA-Z0-9_-]{1,92}\.php\z/D',$name)&&$error->getLine()>0)
            self::$locations[$part]=$name.':'.$error->getLine();
    }
    private static function timing():string
    {
        $latency='vp3_total;dur='.self::ms();
        if(isset(self::$clock['session']))$latency.=', vp3_session;dur='.self::$clock['session'];
        if(isset(self::$clock['bootstrap']))$latency.=', vp3_init;dur='.self::$clock['bootstrap'];
        if(isset(self::$clock['held']))$latency.=', vp3_held;dur='.self::$clock['held'];
        foreach(self::HTTP as $key=>$field){
            if(isset(self::$durations[$key]))$latency.=', vp3_'.$field.';dur='.(int)round(self::$durations[$key][1]/1000);
        }
        if(isset(self::$clock['owner_lock'],self::$clock['owner_locked']))
            $latency.=', vp3_owner;dur='.max(0,self::$clock['owner_locked']-self::$clock['owner_lock']);
        elseif(isset(self::$durations['db.owner_lock']))
            $latency.=', vp3_owner;dur='.(int)round(self::$durations['db.owner_lock'][1]/1000);
        if(isset(self::$clock['account_read'],self::$clock['session_rechecked']))
            $latency.=', vp3_recheck;dur='.max(0,self::$clock['session_rechecked']-self::$clock['account_read']);
        if(self::$route==='chat.php'||self::$route==='upgrade.php'||str_starts_with(self::$route,'admin/')){
            $latency.=', vp3_trace;desc="'.self::$id.'"';
        }
        return $latency;
    }
    private static string $bufferedAuth='';
    private static function authCodes():string
    {
        $codes=[];
        foreach(self::CODES['auth'] as $code)if(isset(self::$decisions['auth.'.$code]))$codes[]=$code;
        return implode(',',$codes);
    }
    public static function headers():void
    {
        try{
            $latency=self::$bufferedTiming??self::timing();
            header('X-VP3-Process: '.self::$id);
            foreach(self::$ownerHeaders as $key=>$source)header('X-VP3-Owner-'.$key.': '.$source);
            $auth=self::$bufferedAuth?:self::authCodes();
            if($auth!=='')header('X-VP3-Auth-Decision: '.$auth);
            $action=self::action();
            if($action!=='')header('X-VP3-Operation: '.$action);
            header('Server-Timing: '.$latency,false);
        }catch(Throwable){}
    }
    private static function action():string
    {
        // Accept only literals in the shipped vocabulary. Never infer a name
        // from a document, message, error text or arbitrary parameter.
        $value=self::$route==='api/phone-workspace-v1.php'?($GLOBALS['input']['action']??null):($GLOBALS['action']??null);
        if(!is_string($value)){
            foreach(['input','payload','data','json'] as $field){
                $item=$GLOBALS[$field]??null;
                if(is_array($item)&&is_string($item['action']??null)){$value=$item['action'];break;}
            }
        }
        if(PHP_SAPI==='cli')$value=$GLOBALS['executor']??(str_starts_with(self::$route,'scripts/music-')?'migrate':null);
        elseif(!is_string($value))$value=$_GET['action']??$_GET['view']??$_POST['action']??'';
        if(!is_string($value)||$value===''||strlen($value)>64)return '';
        static $keys=null;
        $keys??=is_file(__DIR__.'/cloud-action-names-v1.php')?require __DIR__.'/cloud-action-names-v1.php':[];
        return isset($keys[$value])?$value:'';
    }
    public static function build():string
    {
        $path=dirname(__DIR__).'/VP3_RELEASE.json';
        if(!is_file($path)||!is_readable($path))return '';
        $v=json_decode((string)@file_get_contents($path,false,null,0,65536),true,12);
        foreach(['overlay_id'=>12,'commit'=>40] as $key=>$length){
            $value=$v[$key]??null;
            if(is_string($value)&&strlen($value)===$length&&preg_match('/\A[a-f0-9]+\z/D',$value))return substr($value,0,12);
        }
        return '';
    }
    private static function path(string $name):string
    {
        return dirname(__DIR__).'/private/runtime-v125/processes/'.$name.'.jsonl';
    }
    public static function finish():void
    {
        try{
            if(!self::$start)return;
            $error=error_get_last();
            $fatal=in_array($error['type']??0,[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR,E_RECOVERABLE_ERROR],true);
            $cli=PHP_SAPI==='cli';
            // With output buffering, PHP may run shutdown handlers before
            // sending headers. Preserve the measured duration and stages
            // before clearing the clock for the next worker cycle.
            if(!$cli&&!headers_sent()){
                self::$bufferedTiming=self::timing();
                self::$bufferedAuth=self::authCodes();
            }
            $item=['at'=>time(),'trace'=>self::$id,'route'=>self::$route,'action'=>self::action(),
                'method'=>$cli?'CLI':match($_SERVER['REQUEST_METHOD']??''){'POST'=>'POST','GET'=>'GET','PUT'=>'PUT','PATCH'=>'PATCH','DELETE'=>'DELETE','HEAD'=>'HEAD',default=>'OTHER'},
                'phase'=>self::$phase,'status'=>$cli?0:(http_response_code()?:200),
                'issue'=>$fatal?'fatal':self::$issue,'ms'=>self::ms(),'timing'=>self::$clock];
            if(self::$durations)$item['durations']=self::$durations;
            if(self::$decisions)$item['decisions']=self::$decisions;
            if(!$cli){
                $item['started_ms']=self::$startedAt;
                if(self::$page)$item['build']=self::build();
                if(self::$locations)$item['locations']=self::$locations;
                if(self::$prior!=='')$item['prior']=self::$prior;
                if(!isset($item['timing']['held'])&&session_status()===PHP_SESSION_ACTIVE&&isset(self::$clock['session'])){
                    $item['timing']['held_min']=max(0,$item['ms']-self::$clock['session']);
                }
            }
            // Keep page and slow observations through several poll-log
            // rotations. The reader still scopes exports to this session.
            if(!$cli&&(self::$page||$item['ms']>=2000))self::write('navigation',$item);
            self::write($cli?'jobs':'requests',$item);
        }catch(Throwable){} // Never change a response because observation failed.
        finally{self::$start=0;self::$clock=[];self::$durations=[];self::$decisions=[];self::$jobEvents=[];self::$jobFloor=0;self::$claimId=0;self::$claimStart=0;self::$locations=[];self::$prior='';self::$issue='';self::$phase='entry';}
    }
    private static function write(string $name,array $item):void
    {
        $file=self::path($name);$dir=dirname($file);
        if(is_link($dir)||is_link(dirname($dir))||is_link(dirname($dir,2))||is_link($file))return;
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return;
        if(is_link($dir.'/.htaccess'))return;
        if(!is_file($dir.'/.htaccess'))@file_put_contents($dir.'/.htaccess',"Require all denied\n",LOCK_EX);
        if(!is_file($dir.'/.htaccess')||!filesize($dir.'/.htaccess'))return;
        $fp=@fopen($file,'c+b');
        if(!$fp)return;
        try{
            if(!flock($fp,LOCK_EX|LOCK_NB))return;
            $size=fstat($fp)['size'];
            if(!$size)@chmod($file,0600);
            // Bound both the log and the memory needed by the admin screen.
            if($size>=524288){
                fseek($fp,-262144,SEEK_END);fgets($fp);
                $tail=stream_get_contents($fp,262144);
                if($tail===false||!ftruncate($fp,0))return;
                rewind($fp);fwrite($fp,$tail);
            }
            fseek($fp,0,SEEK_END);
            fwrite($fp,json_encode($item,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
        }finally{fclose($fp);}
    }
    /** Installation-wide records are available to administrators only. */
    public static function recent(bool $pageTimingsOnly=false):array
    {
        $rows=[];$seen=[];
        foreach(($pageTimingsOnly?['requests','navigation']:['jobs','requests','navigation']) as $bucket){
            $file=self::path($bucket);
            if(!is_file($file)||is_link($file)||is_link(dirname($file)))continue;
            $fp=@fopen($file,'rb');
            if(!$fp)continue;
            try{
                if(!flock($fp,LOCK_SH|LOCK_NB))continue;
                $data=stream_get_contents($fp,530000);
            }finally{fclose($fp);}
            foreach(explode("\n",(string)$data) as $line){
                $v=json_decode($line,true,5);
                if(!is_array($v)||!is_int($v['at']??null)||$v['at']<time()-86400||$v['at']>time()
                    ||!is_int($v['ms']??null)||!is_int($v['status']??null))continue;
                foreach(['route','action','trace','method','phase','issue'] as $key)
                    if(!is_string($v[$key]??null)||!preg_match('~\A[a-zA-Z0-9_./:-]{0,115}\z~D',$v[$key]))continue 2;
                if(isset($seen[$v['trace']]))continue;
                $seen[$v['trace']]=true;
                // Background diagnostics need only slow page timings. Avoid constructing
                // traces of unrelated requests or walking the session history in the worker.
                if($pageTimingsOnly){
                    if($v['method']==='GET'&&in_array($v['route'],['chat.php','upgrade.php'],true)&&$v['ms']>=2000){
                        $rows[]=array_intersect_key($v,array_flip(['at','route','trace','method','ms']))+
                            ['session'=>$v['timing']['session']??null,'setup'=>$v['timing']['bootstrap']??null];
                    }
                    continue;
                }
                $stages=[];
                $marks=[];
                foreach([...self::MARKERS,'controller','followups','inbox','initiative','initiative_busy','initiative_unavailable','maintenance','dispatch','complete'] as $stage){
                    $ms=$v['timing'][$stage]??null;
                    if(is_int($ms)&&$ms>=0&&$ms<=$v['ms'])$marks[$stage]=$ms;
                }
                asort($marks,SORT_NUMERIC);
                foreach($marks as $stage=>$ms)$stages[]=$stage.' +'.$ms.' ms';
                $ownerTimes=[];
                array_push($stages,...self::durationDetails($v['durations']??null,$ownerTimes));
                $decisions=self::safeDecisions($v['decisions']??null);
                foreach($decisions as $code=>$n)$stages[]=$code.' × '.$n;
                foreach(['annotation','image','initiative'] as $part){
                    $location=$v['locations'][$part]??null;
                    if(is_string($location)&&preg_match('/\A[a-zA-Z0-9_-]{1,92}\.php:[1-9][0-9]{0,6}\z/D',$location))
                        $stages[]=$part.' · '.$location;
                }
                $prior=$v['prior']??null;
                $held=$v['timing']['held']??$v['timing']['held_min']??null;
                $started=$v['started_ms']??null;
                $rows[]=$ownerTimes+array_intersect_key($v,array_flip(['at','route','action','trace','method','phase','issue','status','ms']))+
                    ['stages'=>$stages,'decisions'=>$decisions,'prior'=>is_string($prior)&&preg_match('/\A[a-f0-9]{16}\z/D',$prior)?$prior:'',
                     'held'=>is_int($held)&&$held>=0&&$held<=$v['ms']?$held:null,
                     'minimum'=>isset($v['timing']['held_min']),'marks'=>$marks,
                     'build'=>is_string($v['build']??null)&&preg_match('/\A[a-f0-9]{12}\z/D',$v['build'])?$v['build']:'',
                     'started'=>is_int($started)&&$started>0&&$started<=($v['at']+1)*1000?$started:null,
                     'session'=>(int)($v['timing']['session']??0),'setup'=>(int)($v['timing']['bootstrap']??0)];
            }
        }
        if($pageTimingsOnly)return $rows;
        // A queue can have many short readers after the actual slow holder.
        // Walk only overlapping, measured locks in this same session chain.
        $byTrace=array_column($rows,null,'trace');
        if(self::$route==='chat.php'&&self::$prior!==''){
            // The current navigation is logged at shutdown. Provide its wait
            // even when a subsequent DDD fetch cannot finish.
            $rows[]=['at'=>time(),'trace'=>self::$id,'route'=>self::$route,'action'=>'','method'=>'GET','prior'=>self::$prior,
                'started'=>self::$startedAt,'session'=>self::$clock['session'],'held'=>self::$clock['held']??null,
                'minimum'=>false,'setup'=>self::$clock['bootstrap']??null,'ms'=>null,'build'=>self::build(),'marks'=>[]];
        }
        foreach($rows as &$row){
            $row['blocker']='';
            if($row['started']===null||$row['session']<250)continue;
            $next=$row['prior'];$longest=0;
            for($n=0;$n<64 && isset($byTrace[$next]);$n++){
                $previous=$byTrace[$next];
                if($previous['started']===null)break;
                $acquired=$previous['started']+$previous['session'];
                if($acquired>$row['started']+$row['session']+2)break;
                $until=min($acquired+($previous['held']??0),$row['started']+$row['session']);
                $span=$until-max($acquired,$row['started']);
                if($span>=1 && $span>$longest){
                    $longest=$span;
                    $row['blocker']=trim($previous['route'].' '.$previous['action']).' · '.$span.' ms · '.$next;
                    $row['overlap']=['trace'=>$next,'route'=>$previous['route'],'action'=>$previous['action'],'ms'=>$span,
                        'held'=>$previous['held'],'minimum'=>$previous['minimum'],'total'=>$previous['ms'],'setup'=>$previous['setup'],
                        'method'=>$previous['method'],'marks'=>$previous['marks']];
                }
                if($acquired<=$row['started'])break;
                $next=$previous['prior'];
            }
        }
        unset($row);
        usort($rows,static fn($a,$b)=>$b['at']<=>$a['at']);
        return $rows;
    }
    /** Bounded metadata for this signed-in session. No installation log, paths,
     * message IDs, request bodies, provider responses or error text in DDD. */
    public static function report(bool $opening=false):?array
    {
        try{
            if(!self::$start||!self::canView())return null;
            $result=['rows'=>[]];
            if($opening){
                $result['trace']=self::$id;
                $result['url']=url('/admin/process-debug-v1.php');
                if(self::$prior==='')return $result;
                $ids=[self::$id];
            }else{
                $ids=[];
                foreach(['vp3_page_traces_v1'=>8,'vp3_wait_traces_v1'=>4,'vp3_phone_traces_v1'=>10,
                    'vp3_activity_traces_v1'=>3,'vp3_eyes_traces_v1'=>3,'vp3_annotation_traces_v1'=>4] as $key=>$max){
                    if(is_array($_SESSION[$key]??null))$ids=array_merge($ids,array_slice($_SESSION[$key],-$max));
                }
            }
            if(!$ids)return $result;
            $allowed=is_file(__DIR__.'/cloud-action-names-v1.php')?require __DIR__.'/cloud-action-names-v1.php':[];
            $clean=static function(array $row)use($allowed):?array{
                if(!preg_match('/\A[a-f0-9]{16}\z/D',$row['trace'])
                    ||!preg_match('~\A(?:(?:api|admin)/)?[a-zA-Z0-9_-]{1,92}\.php\z~D',$row['route'])
                    ||!in_array($row['method'],['GET','POST','PUT','PATCH','DELETE','HEAD'],true))return null;
                if(!isset($allowed[$row['action']]))$row['action']='';
                return array_intersect_key($row,array_flip(['at','trace','route','action','method','prior','status','session',
                    'held','minimum','setup','ms','total','build','marks','decisions','owner_wait_ms','owner_hold_ms']));
            };
            foreach(self::recent() as $row){
                if(!in_array($row['trace'],$ids,true)||!($safe=$clean($row)))continue;
                if(isset($row['overlap']))$safe['overlap']=$clean($row['overlap']);
                $result['rows'][]=$safe;
                if(count($result['rows'])>=count($ids))break;
            }
            return $result;
        }catch(Throwable){return null;}
    }
}
