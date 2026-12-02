<?php
declare(strict_types=1);

// Real journals, native owner locks and atomic card/watch persistence. Only
// provider edges are fake; all interleavings act through independent SQL work.
$child=($argv[1]??'')==='child';$input=null;
if($child){
    $path=$argv[2]??'';
    if(!str_starts_with($path,sys_get_temp_dir().'/vp3-chat-github-')||!str_ends_with($path,'/private/race.json'))throw new RuntimeException('Isolated race input required.');
    $input=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$input['root']);
}
require_once __DIR__.'/fixtures/chat-sources-github-native-v1.php';

if($child){
    if(!preg_match('/\Amysql:.*;dbname=vp3_chat_github_[a-f0-9]{10}\z/D',(string)$input['dsn']))throw new RuntimeException('Disposable native database required.');
    $pdo=new CsgPDO($input['dsn'],$input['user'],$input['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $GLOBALS['csgPdo']=$pdo;$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[CsgStatement::class,[$pdo]]);
    $GLOBALS['csgDenied']=[];$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=null;$GLOBALS['csgHttpHook']=null;$GLOBALS['csgHttpReads']=[];
    $GLOBALS['csgPrStates']=[];$GLOBALS['csgHeads']=[];$GLOBALS['csgCheckOrder']=false;$GLOBALS['csgProviderStatus']=200;
    csg_session(1);csg_load_groups();$scope=csg_scope();$mode=$argv[3]??'';$connection=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    if($mode==='hold_reserved'||$mode==='crash_reserved')$pdo->afterCommit=static function(CsgPDO $pdo)use($input,$connection,$mode):void{
        $row=vp3_chat_github_watch_request_row_v1($pdo,1,$input['request']['request_id']);if(!$row||$row['state']!=='pending')return;
        $pdo->afterCommit=null;
        if($mode==='crash_reserved'){echo json_encode(['phase'=>'reserved','connection'=>$connection])."\n";flush();exit;}
        $pdo->beginTransaction();$pdo->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
        echo json_encode(['phase'=>'reserved_locked','connection'=>$connection])."\n";flush();
        if(trim((string)fgets(STDIN))!=='release')throw new RuntimeException('Missing release signal.');$pdo->commit();
    };
    else{echo json_encode(['phase'=>'ready','connection'=>$connection])."\n";flush();}
    $result=vp3_chat_github_watch_create_v1($pdo,$scope,$input['request'],static function($path,$token,$timeout)use($input):array{
        file_put_contents($input['root'].'/private/provider.log',$path."\n",FILE_APPEND|LOCK_EX);return csg_http($path,$token,$timeout);
    },(int)$input['now']);
    echo json_encode(['phase'=>'finished','status'=>$result['request']['status'],'group'=>$result['request']['group_id'],'reads'=>count($GLOBALS['csgHttpReads'])],JSON_THROW_ON_ERROR)."\n";exit;
}
function cgr_count(string $table,string $where='1=1'):int{return (int)db()->query('SELECT COUNT(*) FROM '.$table.' WHERE '.$where)->fetchColumn();}
function cgr_setup(array $numbers=[17,18]):array
{
    $f=csg_fixture(true);csg_load_groups();$f['source']=csg_group($numbers);$f['input']=csg_watch_input($f['source']);$GLOBALS['csgHttpReads']=[];return $f;
}
function cgr_create(array $f,?callable $http=null):array{return vp3_chat_github_watch_create_v1($f['pdo'],$f['scope'],$f['input'],$http??'csg_http',$f['now']);}
function cgr_empty():bool
{
    foreach(['agent_github_watches_v1','chat_github_watch_groups_v1','chat_github_watch_members_v1','chat_github_watch_outbox_v1','chat_messages'] as $table)if(cgr_count($table)!==0)return false;return true;
}
function cgr_card(int $id):?array
{
    $q=db()->prepare('SELECT * FROM chat_messages WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function cgr_card_version(int $id):int{return (int)(json_decode((string)(cgr_card($id)['context_json']??''),true)['chat_github_watch_projection_version']??0);}
function cgr_source_bytes(string $id):string
{
    $q=db()->prepare('SELECT sources_enc FROM chat_source_sets_v1 WHERE id=?');$q->execute([$id]);$value=$q->fetchColumn();$q->closeCursor();return (string)$value;
}
function cgr_child(string $path,string $mode):array
{
    $process=proc_open([PHP_BINARY,__FILE__,'child',$path,$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot start native watch contender.');stream_set_timeout($pipes[1],15);stream_set_blocking($pipes[2],false);return [$process,$pipes];
}
function cgr_message(array $process):array
{
    $line=fgets($process[1][1]);$message=is_string($line)?json_decode($line,true):null;
    if(!is_array($message))throw new RuntimeException('Missing native contender handshake: '.stream_get_contents($process[1][2]));return $message;
}
function cgr_children_cleanup(array $children):void
{
    foreach($children as [$process,$pipes]){$status=proc_get_status($process);if($status['running'])proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
}
function cgr_race_input(array $f):string
{
    $n=$GLOBALS['csgNative'];$path=STONEFELLOW_ROOT.'/private/race.json';
    file_put_contents($path,json_encode(['root'=>STONEFELLOW_ROOT,'dsn'=>$n['dsn'],'user'=>$n['user'],'password'=>$n['password'],'request'=>$f['input'],'now'=>$f['now']],JSON_THROW_ON_ERROR));
    chmod($path,0600);file_put_contents(STONEFELLOW_ROOT.'/private/provider.log','');return $path;
}
function cgr_owner_wait(PDO $pdo,int $requester,int $blocker):bool
{
    $maria=str_contains((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB');$database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $q=$pdo->prepare($maria?"SELECT 1 FROM information_schema.innodb_lock_waits w
        JOIN information_schema.innodb_trx requester ON requester.trx_id=w.requesting_trx_id
        JOIN information_schema.innodb_trx blocker ON blocker.trx_id=w.blocking_trx_id
        JOIN information_schema.innodb_locks requested ON requested.lock_id=w.requested_lock_id
        WHERE requester.trx_mysql_thread_id=? AND blocker.trx_mysql_thread_id=? AND requester.trx_state='LOCK WAIT'
          AND requested.lock_table=? AND requested.lock_index='PRIMARY' AND requested.lock_type='RECORD' AND requested.lock_data='1' LIMIT 1"
        :"SELECT 1 FROM performance_schema.data_lock_waits w
        JOIN performance_schema.threads requester ON requester.THREAD_ID=w.REQUESTING_THREAD_ID
        JOIN performance_schema.threads blocker ON blocker.THREAD_ID=w.BLOCKING_THREAD_ID
        JOIN performance_schema.data_locks requested ON requested.ENGINE=w.ENGINE AND requested.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
        WHERE requester.PROCESSLIST_ID=? AND blocker.PROCESSLIST_ID=? AND requested.OBJECT_SCHEMA=?
          AND requested.OBJECT_NAME='users' AND requested.INDEX_NAME='PRIMARY' AND requested.LOCK_TYPE='RECORD'
          AND requested.LOCK_STATUS='WAITING' AND requested.LOCK_DATA='1' LIMIT 1");
    $until=hrtime(true)+5_000_000_000;
    do{$q->execute([$requester,$blocker,$maria?'`'.$database.'`.`users`':$database]);$waiting=$q->fetchColumn()!==false;$q->closeCursor();if($waiting)return true;
        // MariaDB's snapshot cache requires >100ms between unsuccessful reads;
        // MySQL 8 exposes a live wait edge. A running process is never the proof.
        usleep($maria?150000:10000);
    }while(hrtime(true)<$until);return false;
}
/** Probe the real PHP files-session lock from a second file descriptor. */
function cgr_session_lock_available():bool
{
    if(ini_get('session.save_handler')!=='files'||session_id()==='')throw new LogicException('Native files-session fixture required.');
    $file=fopen(session_save_path().'/sess_'.session_id(),'r+');if($file===false)throw new RuntimeException('Missing native session file.');
    try{$available=flock($file,LOCK_EX|LOCK_NB);if($available)flock($file,LOCK_UN);return $available;}
    finally{fclose($file);}
}
/** A separate PHP process changes the session using its actual advisory lock. */
function cgr_switch_persisted_session(int $owner):void
{
    if(session_status()===PHP_SESSION_ACTIVE)throw new LogicException('A peer cannot change a session while this request owns its lock.');
    $code='ini_set("session.use_cookies","0");ini_set("session.cache_limiter","");session_save_path($argv[1]);session_id($argv[2]);'
        .'if(!session_start())throw new RuntimeException("Session lock unavailable");$_SESSION["user_id"]=(int)$argv[3];session_write_close();echo "changed\\n";';
    $process=proc_open([PHP_BINARY,'-r',$code,session_save_path(),session_id(),(string)$owner],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot start the session peer.');
    fclose($pipes[0]);stream_set_timeout($pipes[1],5);stream_set_blocking($pipes[2],false);
    try{$line=fgets($pipes[1]);if($line!=="changed\n")throw new RuntimeException('Session peer failed: '.stream_get_contents($pipes[2]));}
    finally{$status=proc_get_status($process);if($status['running'])proc_terminate($process);fclose($pipes[1]);fclose($pipes[2]);proc_close($process);}
}
function cgr_browser_guard(array $f):Closure
{
    csg_session(1);$current=agent_email_preferences_http_current_v1($f['pdo'],$f['owner'],$f['scope']['principal'],$f['scope']['conversation_id']);
    session_write_close();$current();return $current;
}
function cgr_pending_receipt(array $f):void
{
    $f['pdo']->afterCommit=static function(CsgPDO $pdo)use($f):void{
        $row=vp3_chat_github_watch_request_row_v1($pdo,1,$f['input']['request_id']);
        if($row&&$row['state']==='pending'){$pdo->afterCommit=null;throw new DomainException('Stopped immediately after request reservation',503);}
    };
    try{cgr_create($f);throw new LogicException('Reservation interruption was not reached.');}
    catch(DomainException $error){if($error->getCode()!==503)throw $error;}
    finally{$f['pdo']->afterCommit=null;}
}

$f=cgr_setup();$pdo=$f['pdo'];$id=$f['input']['request_id'];
$missing=vp3_chat_github_watch_request_v1($pdo,$f['scope'],$id,$f['now']);
csg_check($missing['request']['status']==='not_found'&&$missing['request']['reason']==='unconfirmed'&&cgr_count('chat_github_watch_requests_v1')===0,
    'missing lookup is explicitly unconfirmed and creates no request reservation');
$canceled=vp3_chat_github_watch_cancel_v1($pdo,$f['scope'],$id,$f['now']);$late=cgr_create($f);
csg_check($canceled['request']['status']==='canceled'&&$late['request']['status']==='canceled'&&$late['replayed']&&$GLOBALS['csgHttpReads']===[]&&cgr_empty(),
    'cancel-before-reservation leaves a tombstone that fences an arbitrarily late create');

$f=cgr_setup();$nested=null;$reserved=false;$readsDuring=0;
$GLOBALS['csgHttpHook']=static function()use($f,&$nested,&$reserved,&$readsDuring):void{
    $GLOBALS['csgHttpHook']=null;$row=vp3_chat_github_watch_request_row_v1(db(),1,$f['input']['request_id']);
    $reserved=$row!==null&&$row['state']==='pending'&&!db()->inTransaction()&&cgr_empty();$before=count($GLOBALS['csgHttpReads']);$nested=cgr_create($f);$readsDuring=count($GLOBALS['csgHttpReads'])-$before;
};
$created=cgr_create($f);
csg_check($reserved&&$nested['request']['status']==='pending'&&$nested['replayed']&&$readsDuring===0,'the real journal commits before HTTP and an in-flight exact retry starts no second verification');
csg_check($created['request']['status']==='completed'&&cgr_count('agent_github_watches_v1')===2&&cgr_count('chat_github_watch_groups_v1')===1
    &&cgr_count('chat_github_watch_members_v1')===2&&cgr_count('chat_messages')===1,'all canonical watches, ordered members, one original card and completed receipt commit together');
$reads=count($GLOBALS['csgHttpReads']);$again=cgr_create($f);$cancelAfter=vp3_chat_github_watch_cancel_v1($pdo,$f['scope'],$f['input']['request_id'],$f['now']);
csg_check($again['replayed']&&$again['group']['message_id']===$created['group']['message_id']&&count($GLOBALS['csgHttpReads'])===$reads,
    'completed replay returns the canonical saved card without provider work');
csg_check($cancelAfter['request']['status']==='completed'&&$cancelAfter['group']['id']===$created['group']['id']&&cgr_count('chat_messages')===1,
    'cancel after completion returns saved work and never removes or duplicates it');
$reordered=$f;$reordered['input']=array_reverse($f['input'],true);$sameValues=cgr_create($reordered);
csg_check($sameValues['replayed']&&$sameValues['group']['id']===$created['group']['id']&&count($GLOBALS['csgHttpReads'])===$reads,
    'identical reviewed field values recover the same request regardless of JSON object key order');
$conflict=$f;$conflict['input']['review_revision']=str_repeat('0',64);
csg_reject(static fn()=>cgr_create($conflict),'one request key rejects a changed reviewed payload');
csg_reject(static fn()=>vp3_chat_github_watch_request_v1($pdo,csg_scope(7,12),$f['input']['request_id']),'request receipts cannot cross exact private Chats');
$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");$GLOBALS['csgProviderStatus']=503;
$revoked=cgr_create($f);$revokedWire=json_encode($revoked,JSON_THROW_ON_ERROR);
csg_check($revoked['request']['status']==='completed'&&$revoked['group']['message_id']===$created['group']['message_id']
    &&!str_contains($revokedWire,'PRIVATE_PR_')&&!str_contains($revokedWire,'fixture/private-repo')&&count($GLOBALS['csgHttpReads'])===$reads,
    'completed recovery precedes live proof, preserves its receipt and redacts unavailable private metadata');

foreach(['cancel','expire','revoke','stale review'] as $mode){
    $f=cgr_setup();$seen=null;
    $GLOBALS['csgHttpHook']=static function()use($f,$mode,&$seen):void{
        $GLOBALS['csgHttpHook']=null;
        if($mode==='cancel')$seen=vp3_chat_github_watch_cancel_v1(db(),$f['scope'],$f['input']['request_id'],$f['now']);
        elseif($mode==='expire')$seen=vp3_chat_github_watch_request_v1(db(),$f['scope'],$f['input']['request_id'],$f['now']+35);
        elseif($mode==='revoke')db()->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");
        else{db()->prepare('UPDATE chat_source_sets_v1 SET revision=? WHERE id=?')->execute([str_repeat('0',64),$f['source']['id']]);}
    };
    $result=cgr_create($f);$expected=match($mode){'cancel'=>'canceled','expire'=>'expired',default=>'rejected'};
    csg_check($result['request']['status']===$expected&&cgr_empty(),$mode.' during provider verification fences every final watch/card write');
    $reads=count($GLOBALS['csgHttpReads']);$replay=cgr_create($f);
    csg_check($replay['request']['status']===$expected&&$replay['replayed']&&count($GLOBALS['csgHttpReads'])===$reads,$mode.' is terminal and the exact key cannot restart HTTP');
}

$f=cgr_setup();$writes=0;
$pdo->beforeStatement=static function(string $sql)use(&$writes):void{
    if(str_starts_with($sql,'INSERT INTO chat_github_watch_members_v1')&&++$writes===2)throw new PDOException('Injected second member write failure');
};
$failed=cgr_create($f);$pdo->beforeStatement=null;
csg_check($writes===2&&$failed['request']['status']==='rejected'&&cgr_empty(),
    'Nth member write failure rolls back new watches, group, members, outbox and native card');
csg_check(cgr_count('chat_github_watch_requests_v1',"state='rejected'")===1,'atomic save failure persists a separate conclusive request receipt');

// Two explicitly reviewed overlapping selections compete while the first is
// outside all SQL locks. No automatic re-review may change the original intent.
$f=cgr_setup([17,18]);$otherSource=csg_group([18,19]);$other=$f;$other['source']=$otherSource;$other['input']=csg_watch_input($otherSource);$winner=null;
$GLOBALS['csgHttpHook']=static function()use($other,&$winner):void{$GLOBALS['csgHttpHook']=null;$winner=cgr_create($other);};
$loser=cgr_create($f);
csg_check($winner['request']['status']==='completed'&&$loser['request']['status']==='rejected'&&cgr_count('agent_github_watches_v1')===2
    &&cgr_count('chat_github_watch_groups_v1')===1&&cgr_count('chat_messages')===1,'overlapping concurrent batch invalidates stale review without partial extra watches or a duplicate canonical PR');
$numbers=$pdo->query('SELECT number FROM agent_github_watches_v1 ORDER BY number')->fetchAll(PDO::FETCH_COLUMN);
csg_check(array_map('intval',$numbers)===[18,19],'only the winning exact ordered selection is retained');

$f=cgr_setup([17]);
for($n=100;$n<149;$n++)vp3_github_watch_create_v1($pdo,$f['owner'],7,$n,'csg_http',$f['now'],$f['github_revision']);
$f['input']=csg_watch_input($f['source']);$otherSource=csg_group([18]);$other=$f;$other['source']=$otherSource;$other['input']=csg_watch_input($otherSource);$winner=null;
$GLOBALS['csgHttpHook']=static function()use($other,&$winner):void{$GLOBALS['csgHttpHook']=null;$winner=cgr_create($other);};
$loser=cgr_create($f);
csg_check($winner['request']['status']==='completed'&&$loser['request']['status']==='rejected'&&cgr_count('agent_github_watches_v1')===50
    &&cgr_count('chat_github_watch_groups_v1')===1,'two batches competing for the final capacity slot cannot create a 51st watch or partial card');

// A member may be reused without changing any existing owner control or call
// consent. Source verification by itself must never publish an observation.
$f=cgr_setup();$w1=vp3_github_watch_create_v1($pdo,$f['owner'],7,17,'csg_http',$f['now'],$f['github_revision']);
$w2=vp3_github_watch_create_v1($pdo,$f['owner'],7,18,'csg_http',$f['now'],$f['github_revision']);
vp3_github_watch_control_v1($pdo,$f['owner'],$w1['id'],$w1['revision'],'pause',$f['now']);
vp3_github_watch_control_v1($pdo,$f['owner'],$w2['id'],$w2['revision'],'stop',$f['now']);
$f['input']=csg_watch_input($f['source']);$saved=cgr_create($f);
csg_check($saved['request']['status']==='completed'&&array_column(array_column($saved['group']['members'],'watch'),'status')===['paused','stopped'],
    'batch save truthfully reuses paused and stopped canonical watches without resuming them');
csg_check(cgr_count('settings',"setting_key LIKE 'agent_github_baseline_v1.%' OR setting_key LIKE 'agent_github_event_v1.%' OR setting_key LIKE 'agent_github_cache_v1.%'")===0
    &&(!table_exists('agent_github_escalation_policies_v1')||cgr_count('agent_github_escalation_policies_v1')===0),'batch verification does not publish milestones, current cache or call consent');

// The canonical source must commit before a bounded, separate card drain. One
// watch can belong to two original private Chats without multiplying feed posts.
$f=cgr_setup();$report=csg_send($f['source'],bin2hex(random_bytes(16)));$frozen=cgr_source_bytes($f['source']['id']);$first=cgr_create($f);$g1=$first['group'];
$second=$f;$second['scope']=csg_scope(7,12);$second['source']=csg_group([17,18],$second['scope']);$second['input']=csg_watch_input($second['source'],$second['scope']);$secondSaved=cgr_create($second);$g2=$secondSaved['group'];
$messages=cgr_count('chat_messages');$ids=array_column($g1['members'],'watch_id');
csg_check($messages===4&&array_column($g2['members'],'watch_id')===$ids&&$g1['id']!==$g2['id']&&$g1['message_id']!==$g2['message_id'],
    'two explicit Chat selections retain two original ordered cards sharing the same canonical watches');
$stats=vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');$pending=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g1['id'],$f['now']);
csg_check($stats['updated']===2&&$pending['members'][0]['watch']['record']['state']==='running'&&$pending['projection_version']>$g1['projection_version']
    &&$pending['delivery']['state']==='pending'&&cgr_card_version($g1['message_id'])===$g1['projection_version'],
    'worker stores its new canonical observation before signaling an undelivered card generation');
$reads=count($GLOBALS['csgHttpReads']);$drain=vp3_chat_github_watch_drain_v1($pdo,$f['now']);
$fresh1=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g1['id'],$f['now']);$fresh2=vp3_chat_github_watch_group_v1($pdo,$second['scope'],$g2['id'],$f['now']);
csg_check($drain['projected']===2&&$fresh1['delivery']['state']==='current'&&$fresh2['delivery']['state']==='current'
    &&cgr_card_version($g1['message_id'])===$fresh1['projection_version']&&cgr_card_version($g2['message_id'])===$fresh2['projection_version']
    &&count($GLOBALS['csgHttpReads'])===$reads&&cgr_count('chat_messages')===$messages,'separate outbox drain updates both original messages in place with no network or additional Chat bubble');
$pdo->exec("UPDATE chat_conversations SET updated_at='2000-01-01 00:00:00' WHERE id IN(11,12)");
vp3_github_watch_wake_v1($pdo,5,7,null,$f['now']+1);vp3_github_watch_tick_v1($pdo,$f['now']+1,'csg_http');vp3_chat_github_watch_drain_v1($pdo,$f['now']+1);
$identical=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g1['id'],$f['now']+1);
csg_check($identical['projection_version']>$fresh1['projection_version']&&$identical['projection_revision']===$fresh1['projection_revision']
    &&$pdo->query('SELECT updated_at FROM chat_conversations WHERE id=11')->fetchColumn()==='2000-01-01 00:00:00',
    'identical polling advances monotonic freshness without moving the Chat to the top of the conversation list');
$oldSecond=vp3_chat_github_watch_group_row_v1($pdo,1,$g2['id']);$pdo->exec('UPDATE chat_conversations SET user_id=3 WHERE id=12');
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title,updated_at) VALUES(16,1,7,'Newest default fallback must stay empty','2050-01-01 00:00:00')");
$GLOBALS['csgPrStates'][17]='failure';$GLOBALS['csgPrStates'][18]='passed';vp3_github_watch_wake_v1($pdo,5,7,null,$f['now']+2);
$stats=vp3_github_watch_tick_v1($pdo,$f['now']+2,'csg_http');$reads=count($GLOBALS['csgHttpReads']);$drain=vp3_chat_github_watch_drain_v1($pdo,$f['now']+2);
$current=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g1['id'],$f['now']+2);$blocked=vp3_chat_github_watch_group_row_v1($pdo,1,$g2['id']);
csg_check($stats['updated']===2&&$current['members'][0]['watch']['record']['state']==='failure'&&$current['members'][1]['watch']['record']['state']==='passed'
    &&$current['delivery']['state']==='current'&&$blocked['delivery_state']==='blocked'&&(int)$blocked['delivered_version']===(int)$oldSecond['delivered_version'],
    'one unavailable destination does not roll back source observations or another original Chat delivery');
csg_check(cgr_count('chat_messages')===$messages&&cgr_count('chat_messages','conversation_id=16')===0&&count($GLOBALS['csgHttpReads'])===$reads,
    'explicit bindings suppress default-Chat milestone fallback even when an original Chat was transferred');
csg_check(cgr_source_bytes($f['source']['id'])===$frozen&&cgr_card($report['assistant_message_id'])['message']===$report['answer'],
    'live watch changes never rewrite the frozen source selection or its earlier report');
$rows=[cgr_card($g1['message_id'])];$hydrated=vp3_chat_github_watches_history_v1($pdo,$f['owner'],7,11,$rows);$ctx=json_decode($hydrated[0]['context_json'],true);
csg_check($ctx['chat_github_watches_v1']['id']===$g1['id']&&$ctx['chat_github_watches_v1']['members'][0]['watch']['record']['state']==='failure'
    &&$ctx['skip_brain_archive']===true&&!str_contains(cgr_card($g1['message_id'])['context_json'],'PRIVATE_PR_'),
    'native saved history hydrates the current card under authority while at-rest message context stays generic');
$ordinary=vp3_chat_github_watches_history_v1($pdo,$f['owner'],7,11,$hydrated,true);
csg_check(!str_contains(json_encode($ordinary),'PRIVATE_PR_')&&!str_contains(json_encode($ordinary),'fixture/private-repo')
    &&!isset(json_decode($ordinary[0]['context_json'],true)['chat_github_watches_v1']),'live private card projections are removed from ordinary model history');
$pdo->exec('UPDATE chat_conversations SET user_id=1 WHERE id=12');$reads=count($GLOBALS['csgHttpReads']);vp3_chat_github_watch_drain_v1($pdo,$f['now']+33);
$repaired=vp3_chat_github_watch_group_v1($pdo,$second['scope'],$g2['id'],$f['now']+33);
csg_check($repaired['delivery']['state']==='current'&&$repaired['message_id']===$g2['message_id']&&$repaired['projection_version']>$oldSecond['delivered_version']
    &&cgr_count('chat_messages')===$messages&&count($GLOBALS['csgHttpReads'])===$reads,'durable per-binding retry repairs the original restored Chat without a new provider read or message');

foreach(['deleted','replaced'] as $damage){
    $f=cgr_setup([17]);$saved=cgr_create($f);$g=$saved['group'];$card=cgr_card($g['message_id']);$old=vp3_chat_github_watch_group_row_v1($pdo,1,$g['id']);
    if($damage==='deleted')$pdo->prepare('DELETE FROM chat_messages WHERE id=?')->execute([$g['message_id']]);
    else $pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode(['chat_github_watch_group_id'=>str_repeat('0',32)]),$g['message_id']]);
    vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');vp3_chat_github_watch_drain_v1($pdo,$f['now']);$blocked=vp3_chat_github_watch_group_row_v1($pdo,1,$g['id']);
    $watch=vp3_github_watch_row_v1($pdo,1,$g['members'][0]['watch_id']);
    csg_check($blocked['delivery_state']==='blocked'&&$blocked['delivery_reason']==='card_unavailable'&&(int)$blocked['delivered_version']===(int)$old['delivered_version']
        &&$watch['record_enc']!==''&&cgr_count('chat_messages')===($damage==='deleted'?0:1),
        $damage.' original card cannot be recreated or falsely marked delivered after a valid source update');
}

$f=cgr_setup([17]);$saved=cgr_create($f);$g=$saved['group'];$version=cgr_card_version($g['message_id']);
$pdo->exec("UPDATE chat_conversations SET updated_at='2000-01-01 00:00:00' WHERE id=11");vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');$failed=false;
$pdo->beforeStatement=static function(string $sql)use(&$failed):void{
    if(!$failed&&str_starts_with($sql,'UPDATE chat_github_watch_groups_v1 SET delivered_version')){$failed=true;throw new PDOException('Injected delivery marker failure');}
};
vp3_chat_github_watch_drain_v1($pdo,$f['now']);$pdo->beforeStatement=null;$blocked=vp3_chat_github_watch_group_row_v1($pdo,1,$g['id']);
csg_check($failed&&$blocked['delivery_state']==='blocked'&&(int)$blocked['delivered_version']===$version&&cgr_card_version($g['message_id'])===$version
    &&$pdo->query('SELECT updated_at FROM chat_conversations WHERE id=11')->fetchColumn()==='2000-01-01 00:00:00',
    'delivery marker failure atomically rolls back card context and Chat timestamp while preserving the source update');
csg_check(cgr_count('chat_github_watch_outbox_v1','pending=1')===0&&cgr_count('chat_github_watch_groups_v1',"delivery_state='blocked'")===1,
    'cursor completion cannot erase the separate pending destination retry');
$reads=count($GLOBALS['csgHttpReads']);vp3_chat_github_watch_drain_v1($pdo,$f['now']+31);$recovered=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g['id'],$f['now']+31);
csg_check($recovered['delivery']['state']==='current'&&cgr_card_version($g['message_id'])>$version&&cgr_count('chat_messages')===1&&count($GLOBALS['csgHttpReads'])===$reads,
    'destination retry after cursor advancement applies the latest projection to the same message');

$f=cgr_setup([17]);$saved=cgr_create($f);$g=$saved['group'];$version=cgr_card_version($g['message_id']);vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');$lost=false;
$pdo->afterCommit=static function()use($g,$version,&$lost):void{if(!$lost&&cgr_card_version($g['message_id'])>$version){$lost=true;throw new RuntimeException('Lost card commit response');}};
vp3_chat_github_watch_drain_v1($pdo,$f['now']);$pdo->afterCommit=null;$committed=vp3_chat_github_watch_group_row_v1($pdo,1,$g['id']);
csg_check($lost&&(int)$committed['delivered_version']>$version&&cgr_card_version($g['message_id'])===(int)$committed['delivered_version'],
    'a response lost after real card commit retains its matching durable applied markers');
vp3_chat_github_watch_drain_v1($pdo,$f['now']+31);
csg_check(cgr_count('chat_messages')===1&&vp3_chat_github_watch_group_row_v1($pdo,1,$g['id'])['delivery_state']==='current',
    'post-commit delivery retry is idempotent and appends no replacement card');

$f=cgr_setup([17]);$saved=cgr_create($f);$g=$saved['group'];$watch=$g['members'][0]['watch'];
$stopped=vp3_chat_github_watch_control_v1($pdo,$f['scope'],$g['id'],$watch['id'],$watch['revision'],'stop',null,$f['now']);$watch=$stopped['members'][0]['watch'];
$removed=vp3_chat_github_watch_control_v1($pdo,$f['scope'],$g['id'],$watch['id'],$watch['revision'],'remove',null,$f['now']);
$replacement=vp3_github_watch_create_v1($pdo,$f['owner'],7,17,'csg_http',$f['now'],$f['github_revision']);$old=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g['id']);
csg_check($removed['members'][0]['removed']&&$old['members'][0]['watch']===null&&$old['members'][0]['watch_id']===$watch['id']&&$replacement['id']!==$watch['id'],
    'removing and recreating a canonical PR never relinks an older explicit watch card');
csg_check(vp3_chat_github_watch_bound_v1($pdo,1,$watch['id'])&&!vp3_chat_github_watch_bound_v1($pdo,1,$replacement['id'])
    &&vp3_chat_github_watch_bound_v1($pdo,1,null,7,17),'retained exact bindings distinguish a new watch and conservatively suppress ambiguous old untagged milestones');
$pdo->prepare('DELETE FROM chat_source_sets_v1 WHERE id=?')->execute([$f['source']['id']]);
csg_check(cgr_count('chat_github_watch_groups_v1')===1&&cgr_count('chat_github_watch_members_v1')===1&&cgr_count('chat_github_watch_requests_v1',"state='completed'")===1,
    'deleting a frozen source set cannot cascade away the original watch group or request receipt');

$f=cgr_setup();$saved=cgr_create($f);$g=$saved['group'];vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');vp3_chat_github_watch_drain_v1($pdo,$f['now']);
$old=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g['id'],$f['now']);$GLOBALS['csgProviderStatus']=429;
vp3_github_watch_wake_v1($pdo,5,7,null,$f['now']+1);vp3_github_watch_tick_v1($pdo,$f['now']+1,'csg_http');$reads=count($GLOBALS['csgHttpReads']);vp3_chat_github_watch_drain_v1($pdo,$f['now']+1);
$limited=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$g['id'],$f['now']+1);
csg_check($limited['projection_version']>$old['projection_version']&&array_column(array_column($limited['members'],'watch'),'reason')===['rate_limited','rate_limited']
    &&array_column(array_column(array_column($limited['members'],'watch'),'health'),'state')===['deferred','deferred']&&count($GLOBALS['csgHttpReads'])===$reads,
    'credential-wide provider backoff updates every bound member without claiming historical observations are fresh');
$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");$rows=[cgr_card($g['message_id'])];
$redacted=vp3_chat_github_watches_history_v1($pdo,$f['owner'],7,11,$rows);$wire=json_encode($redacted,JSON_THROW_ON_ERROR);$ctx=json_decode($redacted[0]['context_json'],true);
csg_check(!$ctx['chat_github_watches_v1']['available']&&!str_contains($wire,'PRIVATE_PR_')&&!str_contains($wire,'fixture/private-repo')
    &&!str_contains($wire,'PRIVATE_CHECK_'),'current grant loss redacts live watch history as well as its frozen source details');

$f=cgr_setup([17]);$saved=cgr_create($f);$g=$saved['group'];$watch=$g['members'][0]['watch_id'];$version=$g['projection_version'];$GLOBALS['csgHttpReads']=[];
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');vp3_chat_github_watch_drain_v1($pdo,$f['now']);
$blocked=vp3_chat_github_watch_group_row_v1($pdo,1,$g['id']);$row=vp3_github_watch_row_v1($pdo,1,$watch);
csg_check($row['status']==='blocked'&&$row['reason']==='account_unavailable'&&vp3_chat_github_watch_generation_v1($pdo,1,$watch)>$version
    &&$blocked['delivery_state']==='blocked'&&(int)$blocked['delivered_version']===$version&&$GLOBALS['csgHttpReads']===[],
    'inactive-owner worker cleanup durably queues the changed watch without publishing a private card or doing provider work');

// Browser authority is the persisted authenticated session, not cached $_SESSION
// from the previous outside-transaction check. Hold its actual lock before the
// owner database lock; the source transport and sessionless drain hold neither.
$f=cgr_setup([17]);$guard=cgr_browser_guard($f);$checks=[];$commits=[];$network=[];$guarded=false;
$current=static function()use($guard,&$checks,&$guarded):bool{
    if(db()->inTransaction()){$checks[]=session_status()===PHP_SESSION_ACTIVE&&!cgr_session_lock_available();$guarded=true;}
    return $guard();
};
$pdo->afterCommit=static function()use(&$guarded,&$commits):void{if($guarded){$commits[]=session_status()===PHP_SESSION_ACTIVE&&!cgr_session_lock_available();$guarded=false;}};
$saved=vp3_chat_github_watch_create_v1($pdo,$f['scope'],$f['input'],static function($path,$token,$timeout)use(&$network):array{
    $network[]=session_status()!==PHP_SESSION_ACTIVE&&cgr_session_lock_available();return csg_http($path,$token,$timeout);
},$f['now'],null,$current);$pdo->afterCommit=null;
csg_check($saved['request']['status']==='completed'&&count($commits)===2&&$checks!==[]&&!in_array(false,$checks,true)&&!in_array(false,$commits,true),
    'real browser session lock is held before database authority checks through reservation and final commit');
csg_check($network!==[]&&!in_array(false,$network,true)&&session_status()!==PHP_SESSION_ACTIVE&&cgr_session_lock_available(),
    'browser watch creation releases its real session lock before every provider read and after saving');
csg_session(null);session_write_close();$tick=vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');$drain=vp3_chat_github_watch_drain_v1($pdo,$f['now']);
csg_check($tick['updated']===1&&$drain['projected']===1&&session_status()!==PHP_SESSION_ACTIVE&&current_user()===null,
    'worker observation and original-card delivery remain independent of an authenticated browser session');

$f=cgr_setup([17]);$guard=cgr_browser_guard($f);cgr_switch_persisted_session(3);
csg_reject(static fn()=>vp3_chat_github_watch_create_v1($pdo,$f['scope'],$f['input'],'csg_http',$f['now'],null,$guard),
    'changed persisted browser identity blocks the initial request reservation',[401]);
csg_check(cgr_count('chat_github_watch_requests_v1')===0&&cgr_empty()&&$GLOBALS['csgHttpReads']===[],
    'stale browser reservation has no request journal, source HTTP, watch or card writes');

$f=cgr_setup([17]);$guard=cgr_browser_guard($f);$providerSeen=false;$switched=false;
$current=static function()use($guard,&$providerSeen,&$switched):bool{
    $outside=!db()->inTransaction();$valid=$guard();
    if($outside&&$providerSeen&&!$switched){cgr_switch_persisted_session(3);$switched=true;}return $valid;
};
$blocked=vp3_chat_github_watch_create_v1($pdo,$f['scope'],$f['input'],static function($path,$token,$timeout)use(&$providerSeen):array{
    $providerSeen=true;return csg_http($path,$token,$timeout);
},$f['now'],null,$current);
csg_check($switched&&$blocked['request']['status']==='rejected'&&$blocked['request']['reason']==='access_changed'&&cgr_empty(),
    'a real peer session switch after the last outside guard is reread before final commit and rejects every new watch/card');

foreach(['cancel','control','request'] as $operation){
    $f=cgr_setup([17]);$watch=null;$group=null;
    if($operation==='control'){
        $saved=cgr_create($f);$group=$saved['group'];$watch=$group['members'][0]['watch'];
        $paused=vp3_chat_github_watch_control_v1($pdo,$f['scope'],$group['id'],$watch['id'],$watch['revision'],'pause',null,$f['now']);$watch=$paused['members'][0]['watch'];
    }elseif($operation==='request')cgr_pending_receipt($f);
    $guard=cgr_browser_guard($f);cgr_switch_persisted_session(3);
    $work=static fn()=>match($operation){
        'cancel'=>vp3_chat_github_watch_cancel_v1($pdo,$f['scope'],$f['input']['request_id'],$f['now'],$guard),
        'control'=>vp3_chat_github_watch_control_v1($pdo,$f['scope'],$group['id'],$watch['id'],$watch['revision'],'resume',$f['github_revision'],$f['now'],$guard),
        'request'=>vp3_chat_github_watch_request_v1($pdo,$f['scope'],$f['input']['request_id'],$f['now']+35,$guard),
    };
    csg_reject($work,'stale persisted browser session blocks '.$operation.' mutation',[401]);
    $unchanged=match($operation){
        'cancel'=>cgr_count('chat_github_watch_requests_v1')===0,
        'control'=>vp3_github_watch_row_v1($pdo,1,$watch['id'])['revision']===$watch['revision']&&vp3_github_watch_row_v1($pdo,1,$watch['id'])['status']==='paused',
        'request'=>vp3_chat_github_watch_request_row_v1($pdo,1,$f['input']['request_id'])['state']==='pending',
    };
    csg_check($unchanged,$operation.' leaves its authoritative saved state unchanged after session loss');
    $guard=cgr_browser_guard($f);$guarded=false;$commits=[];$checks=[];
    $current=static function()use($guard,&$guarded,&$checks):bool{if(db()->inTransaction()){$guarded=true;$checks[]=session_status()===PHP_SESSION_ACTIVE&&!cgr_session_lock_available();}return $guard();};
    $pdo->afterCommit=static function()use(&$guarded,&$commits):void{if($guarded){$commits[]=session_status()===PHP_SESSION_ACTIVE&&!cgr_session_lock_available();$guarded=false;}};
    $valid=match($operation){
        'cancel'=>vp3_chat_github_watch_cancel_v1($pdo,$f['scope'],$f['input']['request_id'],$f['now'],$current),
        'control'=>vp3_chat_github_watch_control_v1($pdo,$f['scope'],$group['id'],$watch['id'],$watch['revision'],'resume',$f['github_revision'],$f['now'],$current),
        'request'=>vp3_chat_github_watch_request_v1($pdo,$f['scope'],$f['input']['request_id'],$f['now']+35,$current),
    };$pdo->afterCommit=null;
    $ok=match($operation){'cancel'=>$valid['request']['status']==='canceled','control'=>$valid['members'][0]['watch']['status']==='active','request'=>$valid['request']['status']==='expired'};
    csg_check($ok&&$commits!==[]&&$checks!==[]&&!in_array(false,$commits,true)&&!in_array(false,$checks,true)&&session_status()!==PHP_SESSION_ACTIVE,
        'unchanged authenticated '.$operation.' holds its session lock through commit and then releases it');
}

// Native REPEATABLE READ: current authority must beat a caller's established
// snapshot. Keep a positive unchanged case so blanket denial cannot pass.
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
    $n=$GLOBALS['csgNative'];$peer=new PDO($n['dsn'],$n['user'],$n['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $f=cgr_setup();$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
    try{$pdo->query('SELECT * FROM users WHERE id=1')->fetch();$plan=vp3_chat_github_watch_plan_v1($pdo,$f['scope'],$f['source']['id'],$f['source']['revision']);
        csg_check($plan['ready']&&$plan['review_revision']===$f['input']['review_revision'],'unchanged watch review stays eligible inside an established native snapshot');
    }finally{if($pdo->inTransaction())$pdo->rollBack();}
    $mutations=[
        'owner suspended'=>"UPDATE users SET is_active=0 WHERE id=1",
        'owner password changed'=>"UPDATE users SET password_hash='peer-changed' WHERE id=1",
        'private Chat transferred'=>"UPDATE chat_conversations SET user_id=3 WHERE id=11",
        'private Agent became Profile'=>"UPDATE user_agents SET is_profile_agent=1 WHERE id=7",
        'private Agent retired'=>"UPDATE user_agents SET retired_at=CURRENT_TIMESTAMP WHERE id=7",
        'GitHub read revoked'=>"UPDATE agent_connections_v1 SET read_enabled=0 WHERE owner_user_id=1 AND provider='github'",
        'source group deleted'=>static function(PDO $peer,array $f):void{$peer->prepare('DELETE FROM chat_source_sets_v1 WHERE id=?')->execute([$f['source']['id']]);},
        'AI product access revoked'=>"UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='main_ai.access'",
    ];
    foreach($mutations as $label=>$mutation){
        $f=cgr_setup();$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
        try{
            $pdo->query('SELECT * FROM users WHERE id=1')->fetch();if(is_string($mutation))$peer->exec($mutation);else $mutation($peer,$f);$denied=false;
            try{$plan=vp3_chat_github_watch_plan_v1($pdo,$f['scope'],$f['source']['id'],$f['source']['revision']);$denied=!$plan['ready']||$plan['review_revision']!==$f['input']['review_revision'];}
            catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1020)throw $error;$denied=true;}
            catch(RuntimeException|DomainException $error){if(!in_array((int)$error->getCode(),[401,403,404,409,503],true))throw $error;$denied=true;}
            csg_check($denied,'current native review rejects '.$label.' hidden by the old snapshot');
        }finally{if($pdo->inTransaction())$pdo->rollBack();}
    }

    $f=cgr_setup();$path=cgr_race_input($f);if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$children=[];
    try{
        $holder=cgr_child($path,'hold_reserved');$children[]=$holder;$locked=cgr_message($holder);
        csg_check($locked['phase']==='reserved_locked','first native writer committed the journal and holds the exact owner row');
        $contender=cgr_child($path,'same_request');$children[]=$contender;$ready=cgr_message($contender);
        csg_check($ready['phase']==='ready'&&cgr_owner_wait($pdo,(int)$ready['connection'],(int)$locked['connection']),
            'second real request is observed waiting on the first writer owner primary record');
        fwrite($holder[1][0],"release\n");fflush($holder[1][0]);$first=cgr_message($holder);$second=cgr_message($contender);
        csg_check($first['status']==='completed'&&in_array($second['status'],['pending','completed'],true)&&$second['reads']===0,
            'concurrent exact retry returns the journal without repeating the first provider verification');
        csg_check(cgr_count('chat_github_watch_groups_v1')===1&&cgr_count('chat_messages')===1&&cgr_count('agent_github_watches_v1')===2,
            'two real SQL sessions leave exactly one group and original Chat card');
    }finally{cgr_children_cleanup($children);csg_session(1);}
    $f=cgr_setup();$path=cgr_race_input($f);if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$children=[];
    try{
        $crash=cgr_child($path,'crash_reserved');$children[]=$crash;$reserved=cgr_message($crash);
        csg_check($reserved['phase']==='reserved'&&trim((string)file_get_contents(STONEFELLOW_ROOT.'/private/provider.log'))===''&&cgr_empty(),
            'a process crash after durable reservation performs no provider work or partial card save');
        $receipt=vp3_chat_github_watch_request_v1($pdo,$f['scope'],$f['input']['request_id'],$f['now']+35);$retry=cgr_create($f);
        csg_check($receipt['request']['status']==='expired'&&$retry['request']['status']==='expired'&&$retry['replayed']&&cgr_empty(),
            'request lookup expires a crashed lease and the old key never restarts execution');
    }finally{cgr_children_cleanup($children);csg_session(1);}
}

echo 'AGENT_GITHUB_WATCH_GROUPS_RACE_V1=PASS ('.($GLOBALS['csgChecks']??0).' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
