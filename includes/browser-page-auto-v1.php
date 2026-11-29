<?php
declare(strict_types=1);
require_once __DIR__.'/browser-page-capture-v1.php';
function browser_page_auto_ready_v1(): bool
{
    return table_exists('browser_page_captures_v1')&&table_exists('browser_page_auto_grants_v1')&&table_exists('browser_page_auto_reads_v1');
}
function browser_page_auto_origin_v1(string $raw): string
{
    $u=parse_url($raw);
    if(!$u||!in_array($u['scheme']??'',['http','https'],true)||empty($u['host'])||isset($u['user'])||isset($u['pass']))throw new DomainException('Choose a normal website.',422);
    $port=$u['port']??null;$scheme=strtolower($u['scheme']);
    return $scheme.'://'.strtolower($u['host']).($port!==null&&!(($scheme==='https'&&$port===443)||($scheme==='http'&&$port===80))?':'.$port:'');
}
function browser_page_auto_atomic_v1(PDO $pdo,callable $work): mixed
{
    if($pdo->inTransaction())throw new LogicException('Automatic reading owns its short transaction.');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return agent_commerce_atomic_pa2($pdo,$work);
}
function browser_page_auto_owner_lock_v1(PDO $pdo,array $user): void
{
    $q=$pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo));$q->execute([(int)$user['id']]);
    if(!$q->fetchColumn())throw new DomainException('The connected account is unavailable.',403);
}
function browser_page_auto_public_v1(array $row): array
{
    $used=$row['day_key']===gmdate('Y-m-d')?(int)$row['used_reads']:0;
    return ['id'=>$row['id'],'site'=>$row['site'],'generation'=>$row['generation'],'enabled'=>(bool)$row['enabled'],
        'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['conversation_id'],'daily_limit'=>(int)$row['daily_limit'],
        'used_reads'=>$used,'remaining'=>max(0,(int)$row['daily_limit']-$used),'interval_seconds'=>(int)$row['interval_seconds'],
        'next_allowed_epoch'=>(int)$row['last_dispatch_epoch']+(int)$row['interval_seconds'],
        'reset_epoch'=>(new DateTimeImmutable('tomorrow',new DateTimeZone('UTC')))->getTimestamp()];
}
function browser_page_auto_list_v1(PDO $pdo,array $user,array $session): array
{
    if(!browser_page_auto_ready_v1())return ['ready'=>false,'grants'=>[]];
    $q=$pdo->prepare('SELECT * FROM browser_page_auto_grants_v1 WHERE owner_user_id=? AND device_id=? ORDER BY site,id LIMIT 100');
    $q->execute([(int)$user['id'],(string)$session['device_id']]);
    return ['ready'=>true,'annotation'=>vp3_annotation_access_v1($pdo,$user,true),'grants'=>array_map('browser_page_auto_public_v1',$q->fetchAll(PDO::FETCH_ASSOC))];
}
function browser_page_auto_grant_v1(PDO $pdo,array $user,array $session,?array $agent,int $chat,string $id,string $generation,Closure $current): array
{
    browser_page_scope_v1($pdo,$user,$session,$agent,$chat,$current);
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!preg_match('/\A[a-f0-9]{32}\z/D',$generation)||$chat<1)throw new DomainException('Enable automatic reading in this Agent Chat first.',422);
    $q=$pdo->prepare('SELECT * FROM browser_page_auto_grants_v1 WHERE id=? AND owner_user_id=? AND device_id=?'.($pdo->inTransaction()?agent_commerce_lock_pa2($pdo):''));
    $q->execute([$id,(int)$user['id'],(string)$session['device_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!(int)$row['enabled']||!hash_equals($row['generation'],$generation)||(int)$row['agent_id']!==vp3_agent_chat_agent_id_v380($agent)||(int)$row['conversation_id']!==$chat)
        throw new DomainException('Automatic reading was paused or its Agent Chat changed.',403);
    return $row;
}
function browser_page_auto_enable_v1(PDO $pdo,array $user,array $session,?array $agent,int $chat,array $input,Closure $current): array
{
    if(!browser_page_auto_ready_v1())throw new DomainException('Run Database Upgrade to enable automatic page reading.',503);
    $site=browser_page_text_v1($input['site']??'',255);if($site!==browser_page_auto_origin_v1($site))throw new DomainException('Choose an exact website origin.',422);
    $request=$input['request_id']??'';if(!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request))throw new DomainException('Choose a new website permission request.',422);
    $limit=$input['daily_limit']??3;$interval=$input['interval_seconds']??120;
    if(!is_int($limit)||$limit<1||$limit>20||!is_int($interval)||$interval<120||$interval>3600)throw new DomainException('Choose 1–20 daily analyses and an interval of 2–60 minutes.',422);
    vp3_annotation_require_v1($pdo,$user,true);
    browser_page_scope_v1($pdo,$user,$session,$agent,$chat,$current);
    return browser_page_auto_atomic_v1($pdo,static function()use($pdo,$user,$session,$agent,$chat,$site,$limit,$interval,$request,$current):array{
        browser_page_auto_owner_lock_v1($pdo,$user);browser_page_scope_v1($pdo,$user,$session,$agent,$chat,$current);
        $id=substr(browser_page_hash_v1([(int)$user['id'],(string)$session['device_id'],$site]),0,32);
        $q=$pdo->prepare('SELECT * FROM browser_page_auto_grants_v1 WHERE id=?'.agent_commerce_lock_pa2($pdo));$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
        $requestHash=browser_page_hash_v1([vp3_agent_chat_agent_id_v380($agent),$chat,$site,$limit,$interval]);
        if($old&&$old['request_key']===$request){
            $adopted=$chat===(int)$old['conversation_id']&&hash_equals($old['request_hash'],browser_page_hash_v1([vp3_agent_chat_agent_id_v380($agent),0,$site,$limit,$interval]));
            if(!(int)$old['enabled']||(!hash_equals($old['request_hash'],$requestHash)&&!$adopted))throw new DomainException('This website permission request changed or was paused.',409);
            browser_page_scope_v1($pdo,$user,$session,$agent,(int)$old['conversation_id'],$current);
            vp3_annotation_job_v1($pdo,$user,true,'annotation-auto',$old['id'].':'.$old['generation']);
            return browser_page_auto_public_v1($old);
        }
        if(!$old){$n=$pdo->prepare('SELECT COUNT(*) FROM browser_page_auto_grants_v1 WHERE owner_user_id=? AND device_id=?');$n->execute([(int)$user['id'],(string)$session['device_id']]);if((int)$n->fetchColumn()>=100)throw new DomainException('This browser already has many enabled websites.',429);}
        $cid=$chat?:((int)vp3_agent_chat_create_conversation_v380($pdo,$user,$agent,'Page suggestions')['id']);
        $generation=bin2hex(random_bytes(16));$now=time();
        if($old)$pdo->prepare('UPDATE browser_page_auto_grants_v1 SET agent_id=?,conversation_id=?,generation=?,request_key=?,request_hash=?,enabled=1,daily_limit=?,interval_seconds=?,updated_epoch=? WHERE id=?')->execute([vp3_agent_chat_agent_id_v380($agent),$cid,$generation,$request,$requestHash,$limit,$interval,$now,$id]);
        else $pdo->prepare('INSERT INTO browser_page_auto_grants_v1(id,owner_user_id,device_id,agent_id,conversation_id,site,generation,request_key,request_hash,enabled,daily_limit,interval_seconds,day_key,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,?,?,1,?,?,?,?,?)')->execute([$id,(int)$user['id'],(string)$session['device_id'],vp3_agent_chat_agent_id_v380($agent),$cid,$site,$generation,$request,$requestHash,$limit,$interval,gmdate('Y-m-d'),$now,$now]);
        vp3_annotation_job_v1($pdo,$user,true,'annotation-auto',$id.':'.$generation,true);
        return browser_page_auto_public_v1(browser_page_auto_grant_v1($pdo,$user,$session,$agent,$cid,$id,$generation,$current));
    });
}
function browser_page_auto_pause_v1(PDO $pdo,array $user,array $session,?string $id): array
{
    if($id!==null&&!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new DomainException('Choose a saved website.',422);
    if(!browser_page_auto_ready_v1())return ['paused'=>true];
    return browser_page_auto_atomic_v1($pdo,static function()use($pdo,$user,$session,$id):array{
        browser_page_auto_owner_lock_v1($pdo,$user);
        $q=$pdo->prepare('UPDATE browser_page_auto_grants_v1 SET enabled=0,generation=?,updated_epoch=? WHERE owner_user_id=? AND device_id=?'.($id!==null?' AND id=?':''));
        $args=[bin2hex(random_bytes(16)),time(),(int)$user['id'],(string)$session['device_id']];if($id!==null)$args[]=$id;$q->execute($args);
        return ['paused'=>true];
    });
}
function browser_page_auto_fingerprint_v1(array $source,int $agent,int $chat): string
{
    // Query strings and title counters are provenance, not another paid reading.
    return browser_page_hash_v1([$agent,$chat,browser_page_auto_origin_v1($source['url']),parse_url($source['url'],PHP_URL_PATH)?:'/',
        $source['text'],(bool)$source['page']['truncated']]);
}
function browser_page_auto_prepare_v1(PDO $pdo,array $user,array $session,?array $agent,int $chat,array $input,Closure $current): array
{
    $grant=browser_page_auto_grant_v1($pdo,$user,$session,$agent,$chat,(string)($input['grant_id']??''),(string)($input['generation']??''),$current);
    vp3_annotation_job_v1($pdo,$user,true,'annotation-auto',$grant['id'].':'.$grant['generation']);
    $raw=$input['source']??null;
    if(!is_array($raw)||array_diff(array_keys($raw),['url','title','text','mode','image','captured_at','page'])||($raw['mode']??null)!=='text'||($raw['image']??'')!==''||!isset($raw['page']))throw new DomainException('Automatic reading accepts only captured page text.',422);
    $source=['url'=>browser_page_text_v1($raw['url']??'',2048),'text'=>browser_page_text_v1($raw['text']??'',6000),'page'=>browser_page_reading_source_v1($raw['page'])];
    if(mb_strlen($source['text'])<40||browser_page_auto_origin_v1($source['url'])!==$grant['site'])throw new DomainException('Choose readable text from this approved website.',422);
    $fingerprint=browser_page_auto_fingerprint_v1($source,vp3_agent_chat_agent_id_v380($agent),$chat);
    return browser_page_auto_atomic_v1($pdo,static function()use($pdo,$user,$session,$agent,$chat,$input,$current,$fingerprint):array{
        browser_page_auto_owner_lock_v1($pdo,$user);
        $g=browser_page_auto_grant_v1($pdo,$user,$session,$agent,$chat,$input['grant_id'],$input['generation'],$current);
        $q=$pdo->prepare('SELECT * FROM browser_page_auto_reads_v1 WHERE grant_id=? AND fingerprint=?'.agent_commerce_lock_pa2($pdo));$q->execute([$g['id'],$fingerprint]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old){
            $row=browser_page_row_v1($pdo,$user,$session,$agent,$old['capture_id'],$current);
            if(in_array($row['state'],['ready','dispatching','failed'],true)||($row['state']==='prepared'&&$old['generation']===$g['generation']&&(int)$old['expires_epoch']>=time()))return browser_page_public_v1($row)+['cached'=>true];
            $pdo->prepare("UPDATE browser_page_captures_v1 SET state='cancelled',reason='page_changed' WHERE id=? AND state='prepared'")->execute([$old['capture_id']]);
            $pdo->prepare('DELETE FROM browser_page_auto_reads_v1 WHERE capture_id=?')->execute([$old['capture_id']]);
        }
        $public=browser_page_auto_public_v1($g);
        if($public['remaining']<1)throw new DomainException('This website reached its daily automatic reading limit.',429);
        if($public['next_allowed_epoch']>time())throw new DomainException('This website is waiting for its next reading interval.',429);
        $request=$input['request_id']??'';if(!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request))throw new DomainException('Choose a new automatic capture request.',422);
        $key=substr(browser_page_hash_v1(['automatic',$g['id'],$g['generation'],$request]),0,32);
        $row=browser_page_prepare_v1($pdo,$user,$session,$agent,['conversation_id'=>$chat,'request_id'=>$key,'source'=>$input['source']],$current);
        if(browser_page_auto_binding_v1($pdo,$row['id'])!==null)throw new DomainException('Choose a new automatic capture.',409);
        $pdo->prepare('INSERT INTO browser_page_auto_reads_v1(capture_id,grant_id,generation,fingerprint,expires_epoch,created_epoch) VALUES(?,?,?,?,?,?)')->execute([$row['id'],$g['id'],$g['generation'],$fingerprint,time()+30,time()]);
        return $row+['cached'=>false];
    });
}
/** Constructed only after resolving live owner/device/site/Agent/Chat consent. */
final class BrowserPageAutomaticDispatchV1
{
    private function __construct(private PDO $pdo,private array $user,private array $session,private ?array $agent,private int $chat,
        private string $capture,private string $grant,private string $generation,private Closure $current){}
    public static function resolve(PDO $pdo,array $user,array $session,?array $agent,int $chat,string $capture,string $grant,string $generation,Closure $current): self
    {
        browser_page_auto_grant_v1($pdo,$user,$session,$agent,$chat,$grant,$generation,$current);
        $b=browser_page_auto_binding_v1($pdo,$capture);$row=browser_page_row_v1($pdo,$user,$session,$agent,$capture,$current);
        if(!$b||$b['grant_id']!==$grant||(int)$row['conversation_id']!==$chat)throw new DomainException('This automatic result belongs to another Agent Chat.',403);
        return new self($pdo,$user,$session,$agent,$chat,$capture,$grant,$generation,$current);
    }
    public function annotation(): Vp3SpecialistRuntimeV1{return vp3_annotation_job_v1($this->pdo,$this->user,true,'annotation-auto',$this->grant.':'.$this->generation);}
    public function matches(string $capture): bool{return $capture===$this->capture;}
    public function route(?array $reserved=null): array
    {
        return agent_gmail_document_cloud_route_v1($this->pdo,$this->user,vp3_agent_chat_agent_id_v380($this->agent),$reserved,['service'=>'initiative','background'=>true]);
    }
    public function claim(Closure $claimCapture): void
    {
        browser_page_auto_atomic_v1($this->pdo,function()use($claimCapture):void{
            browser_page_auto_owner_lock_v1($this->pdo,$this->user);
            $g=browser_page_auto_grant_v1($this->pdo,$this->user,$this->session,$this->agent,$this->chat,$this->grant,$this->generation,$this->current);
            $b=browser_page_auto_binding_v1($this->pdo,$this->capture);
            if(!$b||$b['generation']!==$g['generation']||(int)$b['expires_epoch']<time())throw new DomainException('The active page reading expired or was paused.',409);
            $q=$this->pdo->prepare("SELECT COUNT(*) FROM browser_page_captures_v1 c INNER JOIN browser_page_auto_reads_v1 a ON a.capture_id=c.id WHERE c.owner_user_id=? AND c.device_id=? AND c.state='dispatching' AND c.lease_epoch>? AND c.id<>?");
            $q->execute([(int)$this->user['id'],(string)$this->session['device_id'],time(),$this->capture]);
            if((int)$q->fetchColumn()>0)throw new DomainException('Another automatic page reading is still running.',429);
            $p=browser_page_auto_public_v1($g);
            if($p['remaining']<1||$p['next_allowed_epoch']>time())throw new DomainException('The automatic reading limit or interval was reached.',429);
            $this->annotation()->assertCurrent();
            $claimCapture();
            $this->pdo->prepare('UPDATE browser_page_auto_grants_v1 SET day_key=?,used_reads=?,last_dispatch_epoch=?,updated_epoch=? WHERE id=?')->execute([gmdate('Y-m-d'),$p['used_reads']+1,time(),time(),$g['id']]);
            browser_page_auto_grant_v1($this->pdo,$this->user,$this->session,$this->agent,$this->chat,$this->grant,$this->generation,$this->current);
        });
    }
}
function browser_page_auto_cancel_v1(PDO $pdo,array $user,array $session,?array $agent,string $id,Closure $current): array
{
    browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
    if(!browser_page_auto_binding_v1($pdo,$id))throw new DomainException('Choose an automatic capture.',422);
    $pdo->prepare("UPDATE browser_page_captures_v1 SET state='cancelled',reason='page_changed' WHERE id=? AND state='prepared'")->execute([$id]);
    return ['cancelled'=>true];
}
