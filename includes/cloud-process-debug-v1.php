<?php
declare(strict_types=1);

/** Operation metadata only. No input stream, URLs, identities, exception text or response bodies. */
final class Vp3CloudProcessV1
{
    private static bool $registered=false;
    private static int $start=0;
    private static ?string $bufferedTiming=null;
    private static array $clock=[];
    private static string $prior='';
    private static array $locations=[];
    private static int $startedAt=0;
    private static string $route='',$id='',$phase='entry',$issue='';
    public static function begin():void
    {
        if(self::$start||getenv('VP3_PROCESS_DEBUG')==='off')return;
        try{
            $root=dirname(__DIR__).'/';
            $path=realpath($_SERVER['SCRIPT_FILENAME']??'');
            if(!$path||!str_starts_with($path,$root))return;
            $route=substr($path,strlen($root));
            if(!preg_match('~\A(?:(?:api|admin|cron|jobs|scripts)/)?[a-zA-Z0-9_-]{1,92}\.php\z~D',$route))return;
            if(PHP_SAPI==='cli'&&!preg_match('~(?:worker|^cron/|^scripts/|^jobs/|hardware-store-reservations)~',$route))return;
            // Schema reports are deliberately read-only, even for diagnostics.
            if(PHP_SAPI==='cli'&&str_starts_with($route,'scripts/music-')&&!in_array('--migrate',$GLOBALS['argv']??[],true))return;
            self::$route=$route;self::$id=bin2hex(random_bytes(8));self::$start=hrtime(true);self::$startedAt=(int)round(microtime(true)*1000);
            if(PHP_SAPI!=='cli'&&!headers_sent())header_register_callback([self::class,'headers']);
            if(!self::$registered){
                register_shutdown_function([self::class,'finish']);
                self::$registered=true;
            }
        }catch(Throwable){}
    }
    private static function ms():int{return min(86400000,max(0,(int)round((hrtime(true)-self::$start)/1000000)));}
    public static function stage(string $phase):void
    {
        if(!self::$start)return;
        if($phase==='session' && PHP_SAPI!=='cli' && session_status()===PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])){
            // Single opaque breadcrumb. No session id, hash, account or payload is logged.
            $prior=$_SESSION['vp3_previous_process_v1']??null;
            if(self::ms()>=250 && is_string($prior)&&preg_match('/\A[a-f0-9]{16}\z/D',$prior))self::$prior=$prior;
            $_SESSION['vp3_previous_process_v1']=self::$id;
        }
        if($phase==='released'){
            if(isset(self::$clock['session']))self::$clock['held']??=max(0,self::ms()-self::$clock['session']);
            return;
        }
        if(in_array($phase,['session','bootstrap','controller','initiative_work','upgrade_check','followups','inbox','maintenance','initiative','dispatch','complete','busy'],true)){
            self::$clock[$phase]=self::ms();self::$phase=$phase;
        }
    }
    public static function issue(string $code):void
    {
        if(in_array($code,['partial','failed','busy','timeout','stale','unavailable'],true))self::$issue=$code;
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
        if(self::$route==='chat.php'||self::$route==='upgrade.php'){
            $latency.=', vp3_trace;desc="'.self::$id.'"';
        }
        return $latency;
    }
    public static function headers():void
    {
        try{
            $latency=self::$bufferedTiming??self::timing();
            header('X-VP3-Process: '.self::$id);
            $action=self::action();
            if($action!=='')header('X-VP3-Operation: '.$action);
            header('Server-Timing: '.$latency,false);
        }catch(Throwable){}
    }
    private static function action():string
    {
        // Accept only literals in the shipped vocabulary. Never infer a name
        // from a document, message, error text or arbitrary parameter.
        $value=$GLOBALS['action']??null;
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
            if(!$cli&&!headers_sent())self::$bufferedTiming=self::timing();
            $item=['at'=>time(),'trace'=>self::$id,'route'=>self::$route,'action'=>self::action(),
                'method'=>$cli?'CLI':match($_SERVER['REQUEST_METHOD']??''){'POST'=>'POST','GET'=>'GET','PUT'=>'PUT','PATCH'=>'PATCH','DELETE'=>'DELETE','HEAD'=>'HEAD',default=>'OTHER'},
                'phase'=>self::$phase,'status'=>$cli?0:(http_response_code()?:200),
                'issue'=>$fatal?'fatal':self::$issue,'ms'=>self::ms(),'timing'=>self::$clock];
            if(!$cli){
                $item['started_ms']=self::$startedAt;
                if(self::$locations)$item['locations']=self::$locations;
                if(self::$prior!=='')$item['prior']=self::$prior;
                if(!isset($item['timing']['held'])&&session_status()===PHP_SESSION_ACTIVE&&isset(self::$clock['session'])){
                    $item['timing']['held_min']=max(0,$item['ms']-self::$clock['session']);
                }
            }
            self::write($cli?'jobs':'requests',$item);
        }catch(Throwable){} // Never change a response because observation failed.
        finally{self::$start=0;self::$clock=[];self::$locations=[];self::$prior='';self::$issue='';self::$phase='entry';}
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
        $rows=[];
        foreach(($pageTimingsOnly?['requests']:['jobs','requests']) as $bucket){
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
                foreach(['followups','inbox','initiative','maintenance','dispatch','complete'] as $stage){
                    $ms=$v['timing'][$stage]??null;
                    if(is_int($ms)&&$ms>=0&&$ms<=$v['ms'])$stages[]=$stage.' +'.$ms.' ms';
                }
                foreach(['annotation','image','initiative'] as $part){
                    $location=$v['locations'][$part]??null;
                    if(is_string($location)&&preg_match('/\A[a-zA-Z0-9_-]{1,92}\.php:[1-9][0-9]{0,6}\z/D',$location))
                        $stages[]=$part.' · '.$location;
                }
                $prior=$v['prior']??null;
                $held=$v['timing']['held']??$v['timing']['held_min']??null;
                $started=$v['started_ms']??null;
                $rows[]=array_intersect_key($v,array_flip(['at','route','action','trace','method','phase','issue','status','ms']))+
                    ['stages'=>$stages,'prior'=>is_string($prior)&&preg_match('/\A[a-f0-9]{16}\z/D',$prior)?$prior:'',
                     'held'=>is_int($held)&&$held>=0&&$held<=$v['ms']?$held:null,
                     'minimum'=>isset($v['timing']['held_min']),
                     'started'=>is_int($started)&&$started>0&&$started<=($v['at']+1)*1000?$started:null,
                     'session'=>(int)($v['timing']['session']??0),'setup'=>(int)($v['timing']['bootstrap']??0)];
            }
        }
        if($pageTimingsOnly)return $rows;
        // A queue can have many short readers after the actual slow holder.
        // Walk only overlapping, measured locks in this same session chain.
        $byTrace=array_column($rows,null,'trace');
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
                if($span>=200 && $span>$longest){
                    $longest=$span;
                    $row['blocker']=trim($previous['route'].' '.$previous['action']).' · '.$span.' ms · '.$next;
                }
                if($acquired<=$row['started'])break;
                $next=$previous['prior'];
            }
        }
        unset($row);
        usort($rows,static fn($a,$b)=>$b['at']<=>$a['at']);
        return $rows;
    }
}
