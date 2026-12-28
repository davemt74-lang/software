<?php
declare(strict_types=1);

/** End-to-end loopback. Use --mysql only with an empty disposable database. */
if(PHP_SAPI!=='cli')exit;
$mysql=in_array('--mysql',$argv,true);
if($mysql){
    $dsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
    if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Set MUSIC_TEST_MYSQL_DSN for --mysql.');
    $pdo=new PDO($dsn,getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    if(!preg_match('/\Avp3_music_test[a-zA-Z0-9_]*\z/',(string)$pdo->query('SELECT DATABASE()')->fetchColumn())||
        (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()!==0)
        throw new RuntimeException('Use an empty disposable vp3_music_test database.');
    $GLOBALS['musicSongTestConnection']=$pdo;
}
define('MUSIC_PROVIDER_PUBLISH_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-provider-publish-v1.php';


function operations_test(array $fixture):void {
    $db=db(); $check='provider_playback_test_equal';
    $site=$fixture['site']; $id=$site['site_id']; $revision=(int)$site['revision'];
    $base=['site_id'=>$id,'installation_id'=>$fixture['installation_id'],'origin'=>$site['origin'],
        'expected_workspace_id'=>1,'expected_site_revision'=>$revision];
    $now=time();
    if($root=getenv('SW_OPS_FIXTURE')){
        $read=static fn($name)=>json_decode(file_get_contents($root.'/'.$name.'.json'),true,32,JSON_THROW_ON_ERROR);
        $offer=$base+$read('offer');$data=$base+$read('snapshot');
    }else{
        $offer=$base+['action'=>'operations.sync','enabled'=>true,'instance'=>bin2hex(random_bytes(16)),
            'grant'=>bin2hex(random_bytes(16)),'scopes'=>array_keys(SW_OP_EVENTS),'through'=>$now,'seq'=>1,
            'events'=>[],'pending'=>0,'oldest'=>0,'incomplete'=>[],'metrics'=>[]];
        $data=['seq'=>3,'metrics'=>['accounts'=>1,'open_orders'=>1,'db_ok'=>1,'requests_open'=>1,'published'=>1],
            'events'=>[]]+$offer;
        foreach(['signup'=>0,'verified'=>0,'purchase'=>4100,'invoice'=>1299,'vinyl_request'=>0] as $type=>$amount){
            $data['events'][]=['type'=>$type,'at'=>$now,'id'=>hash('sha256',$type),'ref'=>hash('sha256','ref-'.$type)]
                +($amount?['amount'=>$amount,'currency'=>'USD']:[]);
        }
    }
    $grant=$offer['grant'];
    $post=static fn($b,$status=200,$code=null)=>provider_publish_test_post($fixture,$b,null,$status,$code,true);
    provider_publish_test_post($fixture,$offer,null,403,null,true,null,true);
    $post(['expected_workspace_id'=>2]+$offer,409);
    $check($post($offer)['access'],'pending','No implicit activation');
    $check($post($data)['accepted'],[],'No preapproval ingestion');
    $check(sw_ops_views($db,12),[],'Unrelated workspace');
    $settings=['frequency'=>'daily','time'=>'08:00','zone'=>'America/Phoenix','live'=>true];
    $choose=['site_id'=>$id,'revision'=>$revision,'grant'=>$grant,'action'=>'approve',
        'scopes'=>'audience,health,music,store,vinyl']+$settings;
    try{sw_ops_decide($db,12,$choose);throw new RuntimeException('Unexpected access');}
    catch(MusicProviderV1Exception $e){$check($e->httpStatus,403,'Owner only');}
    sw_ops_decide($db,11,$choose);
    $check(sw_ops_views($db,11)[0]['status'],'awaiting','No false all-clear');
    $bad=$data;$bad['events'][0]['email']='redacted@example.test';$post($bad,422);
    $post(['scopes'=>['health']]+$data,422);
    $check($post($data)['accepted'],array_column($data['events'],'id'),'Acknowledged event IDs');
    $post($data);
    $post(['through'=>$now,'seq'=>4]+$data);
    $post($data,409,'stale_operations');
    $bad=$data;$bad['seq']=5;$bad['events'][0]['ref']=str_repeat('a',64);
    $post($bad,409,'event_conflict');
    $row=sw_ops_row($db,$id,$grant);
    $period=sw_ops_series($db,$row,0,$now+1);
    $check($period['counts']['signup'],1,'Retry de-duplication');
    $check($period['counts']['vinyl_request'],1,'Vinyl requests');
    $check($period['money']['USD'],['purchase'=>4100,'refund'=>0,'invoice'=>1299],'Ledger classes');
    $check((int)$row['repeat_count'],count($data['events']),'Repeat counter');
    $check((int)$row['seq'],4,'Conflict rollback');
    $owner=music_provider_v1_manager($db,1,11);
    [$cards,$etag]=sw_ops_feed($db,$owner,0,2,'');
    $check(count($cards),1,'One live Main Feed card');
    $check(sw_ops_feed($db,$owner,0,2,$etag)[0],null,'Unchanged version');
    $check(sw_ops_feed($db,$owner,0,1,'')[0],[],'Shared feed excluded');
    $check(count(sw_ops_brain($db,$owner,0,2,'Stoneward purchases')),1,'Private context');
    $check(sw_ops_brain($db,$owner,1,2,'Stoneward purchases'),[],'Other agent excluded');
    $due=sw_ops_window($settings,$now)[2];
    if($due>$now)$due-=86400;
    $db->prepare('UPDATE music_provider_ops_v1 SET next_due=?')->execute([$due]);
    sw_ops_worker($db);sw_ops_worker($db);
    $check(count(sw_ops_feed($db,$owner,0,2,$etag)[0]),2,'One scheduled card after two worker passes');
    $check(sw_ops_window(['zone'=>'America/New_York']+$settings,strtotime('2026-03-09 15:00 UTC'))[1]-
           sw_ops_window(['zone'=>'America/New_York']+$settings,strtotime('2026-03-09 15:00 UTC'))[0],82800,'DST');
    $post(['seq'=>5,'pending'=>1,'oldest'=>$now,'through'=>$now]+$data);
    $check(sw_ops_diagnostics($db,11)[0]['status'],'partial','Backlog visible');
    $db->exec('UPDATE music_provider_ops_v1 SET last_seen=1');
    $check(sw_ops_views($db,11)[0]['status'],'stale','Stale heartbeat');
    sw_ops_decide($db,11,['action'=>'revoke']+$choose);
    $check(sw_ops_feed($db,$owner,0,2,$etag)[0],[],'No retained feed projection');
    $check(sw_ops_brain($db,$owner,0,2,'Stoneward sales'),[],'No retained brain context');
    $check($post($data)['access'],'revoked','Delayed receipt rejected');
    $check($post($offer)['access'],'revoked','Delayed offer rejected');
    $check((int)$db->query("SELECT COUNT(*) FROM chat_messages WHERE message LIKE '%4100%'")->fetchColumn(),0,'No business data embedded in chat');
}

$process=null;
try{
    $fixture=provider_publish_test_fixture();
    $GLOBALS["musicSongTestPermissionResolver"]=static fn($permission,$user)=>$user&&in_array($permission,["chat.access","account.access"],true);
    $pk=$mysql?'BIGINT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
    db()->exec("CREATE TABLE chat_conversations(id $pk,user_id INT,user_agent_id INT,is_shared INT)");
    db()->exec("INSERT INTO chat_conversations(user_id,user_agent_id,is_shared) VALUES(11,NULL,1),(11,NULL,0),(12,NULL,0)");
    db()->exec("CREATE TABLE chat_messages(id $pk,conversation_id INT,user_id INT NULL,role VARCHAR(32),message TEXT,context_json TEXT,created_at DATETIME)");
    $fixture['base_url']=provider_publish_test_server($process);
    file_put_contents(STONEFELLOW_ROOT."/public/includes/music-provider-bootstrap-v1.php",'$GLOBALS["musicSongTestPermissionResolver"]=static fn($permission,$user)=>$user&&in_array($permission,["chat.access","account.access"],true);',FILE_APPEND);
    operations_test($fixture);
    echo 'STONEWARD_OPERATIONS_V1=PASS '.db()->getAttribute(PDO::ATTR_DRIVER_NAME)." HTTP consent, receipts, duplicates, private feed, worker, DST, revocation\n";
}finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    music_listening_test_clean_files(STONEFELLOW_ROOT);
    if($mysql){
        if(db()->inTransaction())db()->rollBack();
        db()->exec('SET FOREIGN_KEY_CHECKS=0');
        try{
            $tables=db()->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            foreach($tables as $name){
                if(!preg_match('/\A[a-zA-Z0-9_]+\z/',$name))throw new RuntimeException('Unexpected fixture table.');
                db()->exec('DROP TABLE '.$name);
            }
        }finally{db()->exec('SET FOREIGN_KEY_CHECKS=1');}
    }
}
