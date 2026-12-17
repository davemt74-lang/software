<?php
declare(strict_types=1);

/** Operation metadata only. No input stream, URLs, identities, exception text or response bodies. */
final class Vp3CloudProcessV1
{
    private static bool $registered=false;
    private static int $start=0;
    private static array $clock=[];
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
            self::$route=$route;self::$id=bin2hex(random_bytes(8));self::$start=hrtime(true);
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
        if(self::$start&&in_array($phase,['session','bootstrap','controller','followups','inbox','maintenance','initiative','dispatch','complete','busy'],true)){
            self::$clock[$phase]=self::ms();self::$phase=$phase;
        }
    }
    public static function issue(string $code):void
    {
        if(in_array($code,['partial','failed','busy','timeout','stale','unavailable'],true))self::$issue=$code;
    }
    public static function headers():void
    {
        try{
            $latency='vp3_total;dur='.self::ms();
            if(isset(self::$clock['session']))$latency.=', vp3_session;dur='.self::$clock['session'];
            if(isset(self::$clock['bootstrap']))$latency.=', vp3_init;dur='.self::$clock['bootstrap'];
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
            $item=['at'=>time(),'trace'=>self::$id,'route'=>self::$route,'action'=>self::action(),
                'method'=>$cli?'CLI':match($_SERVER['REQUEST_METHOD']??''){'POST'=>'POST','GET'=>'GET','PUT'=>'PUT','PATCH'=>'PATCH','DELETE'=>'DELETE','HEAD'=>'HEAD',default=>'OTHER'},
                'phase'=>self::$phase,'status'=>$cli?0:(http_response_code()?:200),
                'issue'=>$fatal?'fatal':self::$issue,'ms'=>self::ms(),'timing'=>self::$clock];
            self::write($cli?'jobs':'requests',$item);
        }catch(Throwable){} // Never change a response because observation failed.
        finally{self::$start=0;self::$clock=[];self::$issue='';self::$phase='entry';}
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
    public static function recent():array
    {
        $rows=[];
        foreach(['jobs','requests'] as $bucket){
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
                $stages=[];
                foreach(['followups','inbox','initiative','maintenance','dispatch','complete'] as $stage){
                    $ms=$v['timing'][$stage]??null;
                    if(is_int($ms)&&$ms>=0&&$ms<=$v['ms'])$stages[]=$stage.' +'.$ms.' ms';
                }
                $rows[]=array_intersect_key($v,array_flip(['at','route','action','trace','method','phase','issue','status','ms']))+
                    ['stages'=>$stages,'session'=>(int)($v['timing']['session']??0),'setup'=>(int)($v['timing']['bootstrap']??0)];
            }
        }
        usort($rows,static fn($a,$b)=>$b['at']<=>$a['at']);
        return $rows;
    }
}
