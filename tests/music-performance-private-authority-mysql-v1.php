<?php
declare(strict_types=1);

/** Focused real two-connection tests of the canonical PR980 private boundaries. */
$dsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($dsn===''){echo "MUSIC_PERFORMANCE_PRIVATE_AUTHORITY_MYSQL_V1=SKIP no native test DSN; no database behavior verified.\n";exit(0);}
if(!str_starts_with($dsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native MySQL PDO is required.');
if(getenv('MUSIC_PERFORMANCE_RESET_TEST_DB')!=='1')throw new RuntimeException('Authorize resetting only the isolated vp3_music_test database with MUSIC_PERFORMANCE_RESET_TEST_DB=1.');
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{
    if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;
});
class PrivatePerformanceNativeStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        if(preg_match('/\bFROM\s+(?:music_listening_sessions_v1|music_provider_sessions_v1|track_play_sessions)\b/i',$this->queryString))$GLOBALS['privateNativeAggregates']++;
        $ok=parent::execute($params);
        if(($observe=$GLOBALS['privateNativeAfter']??null) instanceof Closure)$observe($this->queryString,$params??[]);
        return $ok;
    }
}
function private_native_connection(bool $observed=false):PDO
{
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
    if($observed)$options[PDO::ATTR_STATEMENT_CLASS]=[PrivatePerformanceNativeStatement::class,[]];
    $pdo=new PDO(getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',$options);
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('Only the isolated vp3_music_test database is permitted.');
    $pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=5');return $pdo;
}
function private_native_reset(PDO $pdo):void
{
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test'||getenv('MUSIC_PERFORMANCE_RESET_TEST_DB')!=='1')throw new RuntimeException('Isolated test reset was not authorized.');
    if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row){
        if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$row['TABLE_NAME']))throw new RuntimeException('Invalid fixture table.');
        $pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}
// These are the same host/entitlement adapters as the canonical native suite.
// Principal, exact Agent policy, workspace rights and every mutation are real.
function db():PDO{return $GLOBALS['pdo'];}
function current_user():?array{return ['id'=>1,'is_active'=>1];}
function has_permission(string $key,?array $user=null):bool{return $user!==null;}
function user_has_role(string $role,?array $user=null):bool{return ($user['role']??'member')===$role;}
function user_account_types_for_user_id(...$args):array{return ['member'];}
function music_workspace_enabled_v320(?array $user=null):bool{return !empty($user['is_active']);}
function table_exists(string $table):bool{$q=db()->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);return (bool)$q->fetchColumn();}
function column_exists(string $table,string $column):bool{$q=db()->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');$q->execute([$table,$column]);return (bool)$q->fetchColumn();}
function setting(string $key,mixed $default=''):mixed{return $default;}
function url(string $path):string{return $path;}
require_once dirname(__DIR__).'/includes/user-agent-system-v236.php';
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require_once __DIR__.'/fixtures/music-performance-v1.php';

$GLOBALS['privateNativeAggregates']=0;$checks=0;
function private_native_check(bool $condition,string $label):void
{if(!$condition)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
function private_native_denied(callable $call,int $code,string $label):void
{try{$call();}catch(RuntimeException $error){private_native_check((int)$error->getCode()===$code,$label.' ('.$error->getMessage().')');return;}throw new RuntimeException('FAIL '.$label.' accepted');}
function private_native_change(PDO $writer,string $kind):void
{
    $writer->beginTransaction();
    if($kind==='policy')$writer->exec("UPDATE user_agent_data_rules SET access_mode='deny' WHERE agent_id=17 AND resource_type='music_performance' AND resource_id='330'");
    else $writer->exec('UPDATE artist_catalog_tracks_v181 SET source_track_id=999 WHERE id=331');
    $writer->commit();
}
function private_native_restore(PDO $writer):void
{$writer->exec("UPDATE user_agent_data_rules SET access_mode='inherit' WHERE agent_id=17 AND resource_type='music_performance' AND resource_id='330'");$writer->exec('UPDATE artist_catalog_tracks_v181 SET source_track_id=331 WHERE id=331');}
function private_native_persist(PDO $pdo,array $tool,array $marker):int
{
    $context=['skip_brain_archive'=>true,'music_performance_v1'=>$marker,'tool_receipt'=>$tool['tool_receipt'],'chat_user_message_id'=>$tool['music_performance_user_message_id']];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
        ->execute([$marker['conversation_id'],'A private Music Workspace report is available from this saved reply.',json_encode($context,JSON_THROW_ON_ERROR)]);
    return (int)$pdo->lastInsertId();
}
$pdo=private_native_connection(true);$GLOBALS['pdo']=$pdo;$writer=private_native_connection();
try{
    private_native_reset($pdo);
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,role VARCHAR(32) NOT NULL,is_active INT NOT NULL) ENGINE=InnoDB; INSERT INTO users VALUES(1,'member',1),(2,'member',1)");
    user_agent_system_ensure_schema_v236($pdo);
    $pdo->exec("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name) VALUES(17,1,'private-guard','Guard Agent')");
    $pdo->exec("CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,user_id INT UNSIGNED NOT NULL,user_agent_id BIGINT UNSIGNED NULL,title VARCHAR(190) NOT NULL,updated_at DATETIME NULL,FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(user_agent_id) REFERENCES user_agents(id)) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO chat_conversations VALUES(170,1,17,'Original Chat',NULL),(171,1,17,'Another private Chat',NULL)");
    $pdo->exec("CREATE TABLE chat_messages(id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,conversation_id BIGINT UNSIGNED NOT NULL,user_id INT UNSIGNED NULL,role VARCHAR(20) NOT NULL,message LONGTEXT NOT NULL,context_json LONGTEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id),FOREIGN KEY(user_id) REFERENCES users(id)) ENGINE=InnoDB");
    $seed=music_performance_fixture_v1($pdo);$user=$seed['user'];$principal=vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($pdo,$user,17));
    $GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>'']];
    // Existing rule updates avoid fabricating a race blocked only by the Agent
    // foreign key's insertion lock; actual administrators edit this saved row.
    $pdo->exec("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(17,'music_performance','330','inherit')");
    private_native_check((int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn()!==(int)$writer->query('SELECT CONNECTION_ID()')->fetchColumn(),'authority writer uses a different actual database connection');
    $emulation=$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
    private_native_check(in_array($emulation,[false,0],true),'native prepare emulation is disabled ('.var_export($emulation,true).')');
    // Verify server-side preparation itself, independently of whether this
    // supported PDO version represents its disabled flag as false or integer0.
    $serverPrepared=false;
    try{$pdo->prepare('SELECT native_probe FROM private_performance_missing_native_prepare_probe WHERE id=?');}
    catch(PDOException $error){$serverPrepared=(string)$error->getCode()==='42S02';}
    private_native_check($serverPrepared,'server resolves the missing table during prepare, before any execute');
    // Authority mutations need fresh committed reads, while the two analytic
    // periods must retain one consistent snapshot. Commit a real prior-period
    // listening update after the current-period SELECT has begun.
    $periodRace=0;
    $GLOBALS['privateNativeAfter']=static function(string $sql,array $args)use($pdo,$writer,&$periodRace):void{
        if(!str_contains($sql,' FROM music_listening_sessions_v1 s')
            ||!in_array('vp3_music_performance_aggregate_v1',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'),true))return;
        $GLOBALS['privateNativeAfter']=null;++$periodRace;
        private_native_check($pdo->inTransaction(),'both analytic periods start inside the actual consistent snapshot');
        $writer->beginTransaction();$writer->exec('UPDATE music_listening_sessions_v1 SET accepted_played_ms=15000 WHERE session_id=3303');$writer->commit();
        private_native_check((int)$writer->query('SELECT accepted_played_ms FROM music_listening_sessions_v1 WHERE session_id=3303')->fetchColumn()===15000,'independent prior-period listening update is committed before the prior read');
    };
    $periodRequest=['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'30d','timezone'=>'UTC']];
    $periodContext=['kind'=>'api','request_id'=>music_song_metadata_v1_uuid(),'requested_conversation_id'=>170,'now_ms'=>$seed['now_ms']];
    $paired=vp3_music_performance_report_v1($pdo,$user,17,170,$periodRequest,$periodContext)['performance'];
    private_native_check($periodRace===1,'the current/prior writer seam really fired once');
    private_native_check($paired['comparison']['summary']['listening_ms']===5000&&$paired['comparison']['summary']['qualified_plays']===0,'prior period retains the original analytic snapshot despite a later committed write');
    $freshPair=vp3_music_performance_report_v1($pdo,$user,17,170,$periodRequest,array_replace($periodContext,['request_id'=>music_song_metadata_v1_uuid()]))['performance'];
    private_native_check($freshPair['comparison']['summary']['listening_ms']===15000&&$freshPair['comparison']['summary']['qualified_plays']===1,'an explicit later report observes the independently committed prior-period evidence');
    $writer->exec('UPDATE music_listening_sessions_v1 SET accepted_played_ms=5000 WHERE session_id=3303');
    $query='Show music performance for workspace 330';
    $plan=['operation'=>'music_performance_read','ids'=>['music.performance.read'],'workspace_id'=>330,'view'=>'dated','period'=>'7d','timezone'=>'UTC'];
    foreach(['policy'=>403,'source'=>404] as $kind=>$code){
        private_native_restore($writer);
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(170,1,'user',?,'{}')")->execute([$query]);$mid=(int)$pdo->lastInsertId();$requestId=music_song_metadata_v1_uuid();
        $tool=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,['conversation_id'=>170,'requested_conversation_id'=>0,'user_message_id'=>$mid,'request_id'=>$requestId,'query'=>$query]);
        $reference=$tool['music_performance_v1']['reference'];$before=(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn();$callback=0;
        $GLOBALS['privateNativeAggregates']=0;
        private_native_denied(static function()use($pdo,$writer,$user,$principal,$tool,$kind,&$callback):void{
            vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,170,$tool,static function(array $current,array $marker)use($pdo,$writer,$kind,&$callback):int{
                ++$callback;$id=private_native_persist($pdo,$current,$marker);
                private_native_check($pdo->inTransaction(),'binder callback is inside its real native transaction');
                private_native_change($writer,$kind);
                private_native_check(!$writer->inTransaction(),'independent '.$kind.' change commits before binder final load');
                return $id;
            });
        },$code,'post-insert '.$kind.' loss rejects the binder');
        private_native_check($callback===1&&!$pdo->inTransaction(),'failed binder calls persistence once and rolls back');
        private_native_check((int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn()===$before,'failed binder rolls back the inserted assistant');
        $q=$pdo->prepare('SELECT assistant_message_id FROM music_performance_snapshots_v1 WHERE id=?');$q->execute([$reference['id']]);
        private_native_check($q->fetchColumn()===null,'failed binder leaves the earlier durable snapshot unbound');
        private_native_check($GLOBALS['privateNativeAggregates']===0,'binder validation performs no new aggregate');
        private_native_restore($writer);
        $recovered=vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,0,$query,static fn(array $current,array $marker):int=>private_native_persist($pdo,$current,$marker));
        private_native_check($recovered['tool_result']['music_performance_v1']['reference']===$reference&&$recovered['tool_result']['music_performance_v1']['summary']===$tool['music_performance_v1']['summary'],'restored '.$kind.' recovery keeps the original snapshot and metrics');
        private_native_check((int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn()===$before+1&&$GLOBALS['privateNativeAggregates']===0,'recovery binds one assistant with no aggregate');
    }
    foreach(['policy'=>403,'source'=>404] as $kind=>$code){
        private_native_restore($writer);
        $result=vp3_music_performance_report_v1($pdo,$user,17,170,['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'7d','timezone'=>'UTC']],['kind'=>'api','request_id'=>music_song_metadata_v1_uuid(),'requested_conversation_id'=>170]);
        $p=$result['performance'];$proof=$result['music_performance_review_v1'];$fired=0;
        $GLOBALS['privateNativeAfter']=static function(string $sql,array $args)use($pdo,$writer,$kind,&$fired):void{
            if(!str_starts_with($sql,'UPDATE music_performance_snapshots_v1 SET reviewed_at='))return;
            $GLOBALS['privateNativeAfter']=null;++$fired;
            private_native_check($pdo->inTransaction(),'acknowledgment update is inside its real native transaction');
            private_native_change($writer,$kind);
        };
        $GLOBALS['privateNativeAggregates']=0;
        private_native_denied(static fn()=>vp3_music_performance_review_v1($pdo,$user,17,170,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']),$code,'post-update '.$kind.' loss rejects acknowledgment');
        private_native_check($fired===1&&!$pdo->inTransaction(),'acknowledgment race fires once and completes rollback');
        $q=$pdo->prepare('SELECT reviewed_at FROM music_performance_snapshots_v1 WHERE id=?');$q->execute([$p['reference']['id']]);
        private_native_check($q->fetchColumn()===null,'revoked acknowledgment never remains marked reviewed');
        private_native_check(vp3_music_performance_latest_reviewed_v1($pdo,$user,17,170)===null,'failed acknowledgment cannot populate Last report');
        private_native_check($GLOBALS['privateNativeAggregates']===0,'acknowledgment and Last report use no aggregates');
        private_native_restore($writer);
        private_native_denied(static fn()=>vp3_music_performance_review_v1($pdo,$user,17,171,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']),409,'proof remains bound to the original Chat after rollback');
        $ack=vp3_music_performance_review_v1($pdo,$user,17,170,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']);
        private_native_check($ack['replayed']===false,'restored original acknowledgment can complete exactly once');
        $pdo->exec('UPDATE music_performance_snapshots_v1 SET reviewed_at=NULL');
    }
    echo 'MUSIC_PERFORMANCE_PRIVATE_AUTHORITY_MYSQL_V1=PASS '.$checks.' native checks; zero skips; PHP '.PHP_VERSION.'; engine '.$pdo->query('SELECT VERSION()')->fetchColumn().PHP_EOL;
}finally{
    unset($GLOBALS['privateNativeAfter']);if($writer->inTransaction())$writer->rollBack();private_native_reset($pdo);
}
