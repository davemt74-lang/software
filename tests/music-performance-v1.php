<?php
declare(strict_types=1);

// Host authentication/entitlement adapters only. Scope, data policy, catalog,
// analytics, totals, snapshots, transactions and proof code are production.
if(!function_exists('db')){function db(): PDO{return $GLOBALS['musicPerformanceTestPdo'];}}
if(!function_exists('current_user')){function current_user(): ?array{return ['id'=>1,'is_active'=>1];}}
if(!function_exists('has_permission')){function has_permission($permission,$user): bool{return empty($GLOBALS['musicPerformanceDenied']);}}
if(!function_exists('user_has_role')){function user_has_role($role,$user): bool{return ($user['role']??'member')===$role;}}
if(!function_exists('music_workspace_enabled_v320')){function music_workspace_enabled_v320($user): bool{return !empty($user['enabled']);}}
if(!function_exists('valid_visibility')){function valid_visibility($visibility): bool{return in_array($visibility,['public','private','connections','collaborators'],true);}}
if(!function_exists('url')){function url($path): string{return $path;}}
if(!function_exists('setting')){function setting($key,$default=''){return $default;}}
if(!function_exists('table_exists')){function table_exists($table): bool{return music_analytics_v1_columns(db(),$table)!==[];}}
if(!function_exists('column_exists')){function column_exists($table,$column): bool{return in_array($column,music_analytics_v1_columns(db(),$table),true);}}

require_once __DIR__.'/fixtures/music-performance-v1.php';
require_once dirname(__DIR__).'/includes/music-performance-chat-v1.php';

class MusicPerformanceTestStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame)if(in_array($frame['function']??'', ['music_analytics_v1_report','music_listening_totals_v1_report'],true)){
            $GLOBALS['musicPerformanceAggregateSql']=($GLOBALS['musicPerformanceAggregateSql']??0)+1;break;
        }
        $ok=parent::execute($params);
        if(($after=$GLOBALS['musicPerformanceAfterStatement']??null) instanceof Closure)$after($this->queryString,$params??[]);
        return $ok;
    }
}

function music_performance_test_check_v1(bool $ok,string $message): void
{
    if(!$ok)throw new RuntimeException($message);
    $GLOBALS['musicPerformanceChecks']=($GLOBALS['musicPerformanceChecks']??0)+1;echo "PASS $message\n";
}
function music_performance_test_denied_v1(callable $call,array $statuses,string $message): void
{
    try{$call();}catch(Throwable $error){
        music_performance_test_check_v1(in_array((int)$error->getCode(),$statuses,true),$message.' ('.get_class($error).': '.$error->getCode().')');return;
    }
    throw new RuntimeException($message.' unexpectedly succeeded.');
}
function music_performance_test_boot_v1(PDO $pdo): array
{
    $GLOBALS['musicPerformanceTestPdo']=$pdo;$GLOBALS['musicPerformanceAggregateSql']=0;
    $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicPerformanceTestStatement::class]);
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$auto=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';$tail=$mysql?' ENGINE=InnoDB':'';
    if(!$mysql){$pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));$pdo->sqliteCreateFunction('UTC_TIMESTAMP',static fn()=>gmdate('Y-m-d H:i:s'));}
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INTEGER,role VARCHAR(32),enabled INTEGER,display_name VARCHAR(190))'.$tail);
    $pdo->exec("INSERT INTO users VALUES(1,1,'member',1,'Owner'),(2,1,'member',1,'Other owner'),(3,1,'member',1,'Manager'),(4,1,'member',1,'Producer')");
    $pdo->exec('CREATE TABLE user_agents(id INT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED,is_active INTEGER,display_name VARCHAR(190))'.$tail);
    $pdo->exec("INSERT INTO user_agents VALUES(7,1,1,'Artist Agent'),(8,1,1,'Sibling Agent'),(9,2,1,'Other Agent'),(10,3,1,'Manager Agent')");
    $pdo->exec('CREATE TABLE chat_conversations(id '.$auto.',user_id INT UNSIGNED,user_agent_id INT UNSIGNED NULL,artist_workspace_id INT UNSIGNED NULL,title VARCHAR(190),updated_at DATETIME)'.$tail);
    $pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(14,1,7,'Origin'),(15,1,7,'Another private Chat'),(16,1,8,'Sibling'),(17,2,9,'Foreign'),(18,1,NULL,'System'),(19,3,10,'Manager')");
    $pdo->exec('CREATE TABLE chat_messages(id '.$auto.',conversation_id BIGINT UNSIGNED,user_id INT UNSIGNED NULL,role VARCHAR(20),message TEXT,context_json TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)'.$tail);
    $pdo->exec('CREATE TABLE user_data_policies(owner_user_id INT UNSIGNED,resource_type VARCHAR(80),resource_id VARCHAR(100),audience_scope VARCHAR(24),owner_agents_allowed INTEGER,profile_agent_allowed INTEGER,stonefellow_shared INTEGER)'.$tail);
    $pdo->exec('CREATE TABLE user_agent_data_rules(agent_id INT UNSIGNED,resource_type VARCHAR(80),resource_id VARCHAR(100),access_mode VARCHAR(24))'.$tail);
    $fixture=music_performance_fixture_seed_v1($pdo,1,7,14);
    $pdo->exec("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(331,2,'Other studio')");
    $pdo->exec("INSERT INTO artist_team_members(artist_user_id,member_user_id,team_role) VALUES(1,3,'manager'),(1,4,'producer')");
    vp3_music_performance_schema_v1($pdo);
    $fixture['principal']=vp3_music_performance_scope_v1($pdo,$fixture['user'],7,14)['principal'];
    return $fixture;
}
function music_performance_test_context_v1(?string $key=null,int $cid=14): array
{return ['kind'=>'api','request_id'=>$key??music_song_metadata_v1_uuid(),'requested_conversation_id'=>$cid,'chat_user_message_id'=>0];}
function music_performance_test_report_v1(PDO $pdo,array $fixture,string $view='dated',?array $selectors=null,?array $context=null): array
{
    $selectors??=$view==='dated'?$fixture['selectors']:['workspace_id'=>330,'channel'=>'all','traffic'=>'audience'];
    return vp3_music_performance_report_v1($pdo,$fixture['user'],7,14,['view'=>$view,'selectors'=>$selectors],$context??music_performance_test_context_v1());
}

function music_performance_test_suite_v1(?PDO $connection=null): array
{
    $pdo=$connection??new PDO('sqlite::memory:');$f=music_performance_test_boot_v1($pdo);$u=$f['user'];$GLOBALS['musicPerformanceChecks']=0;
    music_performance_test_check_v1(vp3_music_performance_ready_v1($pdo),'schema is ready and additive installer is callable');
    vp3_music_performance_schema_v1($pdo);
    music_performance_test_check_v1(vp3_music_performance_permission_v1($pdo,$u),'inventory permission uses current enabled manageable workspace');
    $key=music_song_metadata_v1_uuid();$request=['view'=>'dated','selectors'=>$f['selectors']];$ctx=music_performance_test_context_v1($key);
    $first=music_performance_test_report_v1($pdo,$f,'dated',null,$ctx);$p=$first['performance'];$proof=$first['music_performance_review_v1'];
    $canonical=music_analytics_v1_report($pdo,$u,vp3_music_performance_report_input_v1('dated',$f['selectors']));
    music_performance_test_check_v1($p['summary']==$canonical['summary'],'snapshot summary exactly matches canonical dated analytics');
    music_performance_test_check_v1($p['summary']['qualified_plays']===4&&$p['summary']['listening_ms']===60000,'audience totals separate preview traffic and old receipts');
    music_performance_test_check_v1(array_column($p['ranking']['items'],'catalog_track_id')===[3302,3301,3303]&&$p['ranking']['metric']==='listening_ms','dated ranking preserves accepted listening order');
    music_performance_test_check_v1($p['ranking']['pagination']==['total'=>3,'offset'=>0,'limit'=>20,'has_more'=>false],'snapshot ranking is bounded first page with complete count');
    music_performance_test_check_v1($p['owner_user_id']===1&&$p['agent_id']===7&&$p['conversation_id']===14&&$p['origin']===['conversation_id'=>14,'message_id'=>null],'API snapshot carries distinct current and origin scope');
    music_performance_test_check_v1($p['selectors']==$f['selectors']&&$p['period']==$canonical['period'],'absolute selectors and canonical dated cohort survive projection');
    music_performance_test_check_v1($p['coverage']==$canonical['coverage']&&$p['availability']==$canonical['availability'],'coverage and availability retain canonical evidence limits');
    music_performance_test_check_v1(preg_match('/\A[a-f0-9]{32}\z/',$p['reference']['id'])===1&&preg_match('/\A[a-f0-9]{64}\z/',$p['result_hash'])===1,'snapshot identity and hash are opaque bounded references');
    music_performance_test_check_v1($proof['reference']===$p['reference']&&$proof['result_hash']===$p['result_hash']&&preg_match('/\A[a-f0-9]{64}\z/',$proof['token'])===1,'live result issues an exact separate review proof');
    music_performance_test_check_v1(vp3_music_performance_latest_reviewed_v1($pdo,$u,7,14)===null,'creation without rendered acknowledgment does not become Last report');
    $before=$GLOBALS['musicPerformanceAggregateSql'];$replay=music_performance_test_report_v1($pdo,$f,'dated',null,$ctx);
    music_performance_test_check_v1($replay['replayed']&&$replay['performance']===$p&&$replay['music_performance_review_v1']===$proof,'exact API retry returns immutable snapshot and original proof');
    $read=vp3_music_performance_read_v1($pdo,$u,7,15,$p['reference'],$p['result_hash']);
    music_performance_test_check_v1($read['conversation_id']===15&&$read['origin']['conversation_id']===14&&$read['summary']===$p['summary'],'another authorized private Chat reopens the exact original snapshot');
    music_performance_test_check_v1(!isset($read['music_performance_review_v1'],$read['review_nonce'],$read['review_token']),'ordinary read exposes no acknowledgment or private nonce');
    music_performance_test_check_v1($GLOBALS['musicPerformanceAggregateSql']===$before,'saved read and exact retry perform no aggregate queries');
    music_performance_test_denied_v1(fn()=>music_performance_test_report_v1($pdo,$f,'totals',null,$ctx),[409],'same request UUID cannot change report selectors');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_report_v1($pdo,$u,7,15,$request,music_performance_test_context_v1($key,15)),[409],'same request UUID cannot switch current API Chat');
    foreach([[1,8,16],[2,9,17],[1,0,18]] as [$owner,$agent,$cid])music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,['id'=>$owner],$agent,$cid,$p['reference'],$p['result_hash']),[404],'snapshot rejects foreign owner or Agent namespace '.$owner.':'.$agent);
    music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,$u,7,0,$p['reference'],$p['result_hash']),[403],'saved report requires a positive private Chat');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,$u,7,14,$p['reference'],str_repeat('0',64)),[409],'wrong result hash exposes no snapshot');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_review_v1($pdo,$u,7,15,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']),[409],'review proof cannot be consumed from another Chat');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_review_v1($pdo,$u,7,14,$p['reference'],$p['result_hash'],str_repeat('0',64),$proof['generation']),[403],'forged review token is rejected');
    $ack=vp3_music_performance_review_v1($pdo,$u,7,14,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']);
    $ackAgain=vp3_music_performance_review_v1($pdo,$u,7,14,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']);
    music_performance_test_check_v1(!$ack['replayed']&&$ackAgain['replayed']&&$ack['reviewed_at']===$ackAgain['reviewed_at'],'acknowledgment is compare-once and exact retry preserves review time');
    $last=vp3_music_performance_latest_reviewed_v1($pdo,$u,7,15);
    music_performance_test_check_v1($last['reference']===$p['reference']&&$last['conversation_id']===15&&!isset($last['ranking'],$last['music_performance_review_v1']),'Last report is compact, scoped and proof-free');
    $totals=music_performance_test_report_v1($pdo,$f,'totals');$t=$totals['performance'];
    $ct=music_listening_totals_v1_report($pdo,$u,vp3_music_performance_report_input_v1('totals',$t['selectors']));
    music_performance_test_check_v1($t['summary']==$ct['summary']&&$t['summary']['listening_ms']===63000,'retained-history totals reuse canonical SQL including older measured receipts');
    music_performance_test_check_v1(array_column($t['ranking']['items'],'catalog_track_id')===[3301,3302,3303]&&$t['ranking']['metric']==='qualified_plays','all-time ranking preserves qualified plays before listening');
    music_performance_test_check_v1($t['history']==$ct['history']&&$t['period']===null&&array_keys($t['selectors'])===['channel','traffic','workspace_id'],'totals disclose retained history without dated selectors');
    $tp=$totals['music_performance_review_v1'];vp3_music_performance_review_v1($pdo,$u,7,14,$t['reference'],$t['result_hash'],$tp['token'],$tp['generation']);
    vp3_music_performance_review_v1($pdo,$u,7,14,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']);
    music_performance_test_check_v1(vp3_music_performance_latest_reviewed_v1($pdo,$u,7,14)['reference']===$t['reference'],'older lost-ack retry cannot promote an older generation over a newer report');
    $before=$GLOBALS['musicPerformanceAggregateSql'];vp3_music_performance_latest_reviewed_v1($pdo,$u,7,14);
    music_performance_test_check_v1($GLOBALS['musicPerformanceAggregateSql']===$before,'Last report polling does no aggregate work');
    foreach(['period'=>'30d','timezone'=>'UTC','recording_id'=>$f['recordings'][3301],'album_id'=>330,'site_id'=>$f['site_id'],'offset'=>1,'limit'=>21] as $field=>$value)
        music_performance_test_denied_v1(fn()=>music_performance_test_report_v1($pdo,$f,'totals',$t['selectors']+[$field=>$value]),[422],'totals reject unsupported '.$field);
    foreach([['timezone'=>'Mars/Base'],['start_date'=>'2026-02-30'],['channel'=>'legacy'],['channel'=>'native','site_id'=>$f['site_id']],['recording_id'=>'not-a-uuid'],['limit'=>21],['offset'=>1]] as $change)
        music_performance_test_denied_v1(fn()=>music_performance_test_report_v1($pdo,$f,'dated',array_replace($f['selectors'],$change)),[422],'dated report rejects invalid '.implode(',',array_keys($change)));
    $single=music_performance_test_report_v1($pdo,$f,'dated',array_replace($f['selectors'],['recording_id'=>$f['recordings'][3301]]));
    music_performance_test_check_v1($single['performance']['summary']['listening_ms']===20000&&count($single['performance']['ranking']['items'])===1,'exact recording filter is retained by real canonical report');
    music_performance_test_check_v1($single['performance']['selection_labels']['recording']==='Two short listens','recording filter uses a canonical saved selection label');
    $provider=music_performance_test_report_v1($pdo,$f,'dated',array_replace($f['selectors'],['site_id'=>$f['site_id'],'channel'=>'provider']));
    music_performance_test_check_v1($provider['performance']['summary']['listening_ms']===15000,'exact site filter uses canonical provider evidence');
    music_performance_test_check_v1($provider['performance']['selection_labels']['site']==='Artist site','connected-site label is read from the exact authorized site');
    $preview=music_performance_test_report_v1($pdo,$f,'dated',array_replace($f['selectors'],['traffic'=>'tests']));
    music_performance_test_check_v1($preview['performance']['summary']['listening_ms']===10000,'explicit test traffic remains separate');
    $empty=music_performance_test_report_v1($pdo,$f,'dated',array_replace($f['selectors'],['channel'=>'legacy','traffic'=>'all']));
    music_performance_test_check_v1($empty['performance']['summary']['qualified_plays']===0,'no matching legacy evidence stays an explicit empty measured report');
    $href=$p['actions'][0]['url'];$query=(string)parse_url($href,PHP_URL_QUERY);$route=vp3_music_performance_destination_parse_v1($query);
    music_performance_test_check_v1(str_ends_with($href,'#musicOverview')&&$route['workspace_id']===330&&$route['view']==='dated'&&$route['input']==vp3_music_performance_report_input_v1('dated',$f['selectors']),'dated Open report restores exact native selectors and panel');
    music_performance_test_check_v1(str_ends_with($t['actions'][0]['url'],'#musicListeningTotals'),'all-time Open report selects totals panel');
    music_performance_test_check_v1(vp3_music_performance_destination_parse_v1('workspace=330&ordinary=1')===null,'ordinary workspace URLs retain existing defaults');
    foreach([$query.'&mp_channel=native',$query.'&mp_offset=1',str_replace('workspace=330&','',$query),$query.'&mp_bad=1',$query.'&workspace%5B%5D=331',$query.'&mp_timezone=Bad%ZZ'] as $bad)
        music_performance_test_denied_v1(fn()=>vp3_music_performance_destination_parse_v1($bad),[422],'strict native destination rejects duplicate, missing or unsupported report fields');
    foreach([
        ['UPDATE users SET is_active=0 WHERE id=1','UPDATE users SET is_active=1 WHERE id=1'],
        ['UPDATE users SET enabled=0 WHERE id=1','UPDATE users SET enabled=1 WHERE id=1'],
        ['UPDATE chat_conversations SET user_agent_id=8 WHERE id=14','UPDATE chat_conversations SET user_agent_id=7 WHERE id=14'],
        ['UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330','UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330'],
        ["INSERT INTO user_agent_data_rules VALUES(7,'music_performance','330','deny')","DELETE FROM user_agent_data_rules WHERE agent_id=7"],
    ] as [$disable,$restore]){
        $pdo->exec($disable);
        music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,$u,7,15,$p['reference'],$p['result_hash']),[403,404],'saved content revalidates current source and origin authority');
        music_performance_test_check_v1(vp3_music_performance_latest_reviewed_v1($pdo,$u,7,15)===null,'authority loss clears Last report rather than serving old numbers');
        $pdo->exec($restore);
    }
    $GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant'=>1];
    music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,$u,7,14,$p['reference'],$p['result_hash']),[403],'participant scope cannot read private workspace reports');unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
    $pdo->exec('UPDATE music_recordings_v1 SET workspace_id=331 WHERE catalog_track_id=3301');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,$u,7,14,$p['reference'],$p['result_hash']),[404],'moved recording invalidates retained report source binding');
    $pdo->exec('UPDATE music_recordings_v1 SET workspace_id=330 WHERE catalog_track_id=3301');
    $row=vp3_music_performance_row_v1($pdo,$p['reference']);$tampered=json_decode($row['result_json'],true);$tampered['data']['summary']['qualified_plays']=999;
    $pdo->prepare('UPDATE music_performance_results_v1 SET result_json=? WHERE id=?')->execute([json_encode($tampered),$row['id']]);
    music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,$u,7,14,$p['reference'],$p['result_hash']),[409],'changed stored metrics fail immutable hash verification');
    $pdo->prepare('UPDATE music_performance_results_v1 SET result_json=? WHERE id=?')->execute([$row['result_json'],$row['id']]);
    $expired=music_performance_test_report_v1($pdo,$f);$er=$expired['performance']['reference'];
    $pdo->prepare('UPDATE music_performance_results_v1 SET review_expires_ms=? WHERE id=?')->execute([1,$er['id']]);$expiredRow=vp3_music_performance_row_v1($pdo,$er);$expiredProof=vp3_music_performance_proof_v1($expiredRow,0);
    music_performance_test_denied_v1(fn()=>vp3_music_performance_review_v1($pdo,$u,7,14,$er,$expiredRow['result_hash'],$expiredProof['token'],$expiredProof['generation']),[409],'expired original proof cannot acknowledge a report');
    music_performance_test_check_v1(vp3_music_performance_proof_v1($expiredRow)===null&&vp3_music_performance_read_v1($pdo,$u,7,14,$er,$expiredRow['result_hash'])['reference']===$er,'proof expiry does not destroy an authorized saved report');
    $pdo->beginTransaction();music_performance_test_denied_v1(fn()=>music_performance_test_report_v1($pdo,$f),[409],'aggregate creation refuses caller-owned transactions');$pdo->rollBack();
    $count=$GLOBALS['musicPerformanceChecks'];echo "Music performance service: $count checks passed\n";
    return ['checks'=>$count,'fixture'=>$f,'performance'=>$p,'pdo'=>$pdo];
}
if(!defined('MUSIC_PERFORMANCE_TEST_LIBRARY_ONLY'))music_performance_test_suite_v1($GLOBALS['musicPerformanceTestPdo']??null);
