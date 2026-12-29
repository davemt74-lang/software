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
    $probe=sw_ops_row($db,$id,$grant);
    $check(sw_ops_cases($probe,['metrics'=>['worker_at'=>0],'run_source'=>'manual'],[]),[],'New approval gets worker grace');
    $open=['metrics'=>['db_ok'=>0],'run_source'=>'worker'];
    $before=music_provider_v1_json(sw_ops_cases($probe,$open,[]));
    $check(music_provider_v1_json(sw_ops_cases($probe,$open,json_decode($before,true))),$before,'Unchanged case survives storage order');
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
    // A new offer must never destroy a working schedule or its receipts.
    $other=bin2hex(random_bytes(16));
    $check($post(['grant'=>$other]+$offer)['access'],'pending','Replacement awaits owner');
    sw_ops_decide($db,11,['action'=>'revoke','grant'=>$other]+$choose);
    $check(sw_ops_row($db,$id,$grant)['access_state'],'active','Declined new key preserves existing grant');
    $check($post(['grant'=>$other]+$offer)['access'],'revoked','Delayed old approval stays retired');
    $scopes=explode(',',$choose['scopes']);
    $now=time();$window=sw_ops_window($settings,$due);
    $db->prepare('UPDATE music_provider_ops_v1 SET approved=? WHERE grant_id=?')->execute([$window[0]-1,$grant]);
    $ctl=sw_ops_state(sw_ops_row($db,$id,$grant));
    foreach($scopes as $scope)$ctl['coverage'][$scope]=['from'=>$window[0]-1,'through'=>$window[0]];
    $db->prepare('UPDATE music_provider_ops_v1 SET control_json=? WHERE grant_id=?')->execute([json_encode($ctl),$grant]);
    $late=['id'=>hash('sha256','late'),'ref'=>hash('sha256','purchase'),'type'=>'refund','at'=>$window[1]-1,'amount'=>300,'currency'=>'USD'];
    $batch=['seq'=>6,'ops_version'=>2,'run_source'=>'worker','through'=>$now,'metrics'=>['db_ok'=>1,'open_orders'=>2,'paid_blocked'=>1],
        'incomplete'=>['music'],'events'=>[$late],'releases'=>[['ref'=>hash('sha256','vinyl'),'open'=>2,'blocked'=>1,'paid'=>1]],
        'pending'=>1,'pending_by_scope'=>['audience'=>1]]+$offer;
    $post(['releases'=>[['ref'=>'private@example.com']]]+$batch,422);
    $checked=$post($batch);$post($batch);
    $check($checked['accepted'],[$late['id']],'Late event accepted exactly once');
    $view=sw_ops_views($db,11,true)[0];
    $check($view['incomplete'],['music','audience'],'Independent dataset backlog');
    $check(in_array('vinyl_blocked',array_column($view['cases'],'kind'),true),true,'Healthy scope routed despite music gap');
    $period=array_values(array_filter($view['reports'],static fn($r)=>isset($r['period'])))[0]['period'];
    $check($period['money']['USD']['refund'],300,'Correction applied by event date');
    $check($period['revision'],2,'Original scheduled card retained with one correction');
    $check($period['partial'],['audience','music'],'Current and historical coverage are independent');
    $post(['seq'=>7,'run_source'=>'manual','events'=>[],'pending'=>0,'pending_by_scope'=>[],'incomplete'=>[]]+$batch);
    $post(['seq'=>8,'events'=>[],'pending'=>0,'pending_by_scope'=>[],'incomplete'=>['store']]+$batch);
    $view=sw_ops_views($db,11,true)[0];
    $check(array_values(array_filter($view['reports'],static fn($r)=>isset($r['period'])))[0]['period']['partial'],[],'Current outage leaves earlier complete day intact');
    $check($view['previous']['store']['open_orders'],2,'Last full snapshot kept separately');
    $check(count($view['reports']),2,'Corrections never duplicate Chat cards');
    // Use deterministic half-open windows. A receipt on the boundary belongs to the second run.
    $db->prepare('UPDATE music_provider_ops_receipts_v2 SET received=? WHERE grant_id=? AND seq IN (6,7)')->execute([$now-4,$grant]);
    $db->prepare('UPDATE music_provider_ops_receipts_v2 SET received=? WHERE grant_id=? AND seq=8')->execute([$now-2,$grant]);
    $diag=sw_ops_diagnostics($db,11,['runs'=>['open'=>['mode'=>'open','start'=>$now-4,'end'=>$now-2],
        'closed'=>['mode'=>'closed','start'=>$now-2,'end'=>$now-1]]])[0]['windows'];
    $check([$diag['open']['worker'],$diag['open']['manual'],$diag['closed']['worker'],$diag['closed']['manual']],[1,1,1,0],'Independent closed window excludes manual sync');
    $check($diag['open']['accepted_by_source'],['worker'=>1,'manual'=>0,'legacy'=>0],'Event origins remain distinct');
    $check($diag['closed']['accepted_by_source']['worker'],0,'A batch alone never implies new events');
    $db->prepare('UPDATE music_provider_ops_events_v1 SET received=? WHERE site_id=? AND grant_id=? AND event_id=?')->execute([$now-2,$id,$grant,$late['id']]);
    $eventTime=$db->prepare('SELECT received,occurred FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND event_id=?');
    $eventTime->execute([$id,$grant,$late['id']]);
    [$received,$occurred]=$eventTime->fetch(PDO::FETCH_NUM);$eventTime->closeCursor();
    $delayed=sw_ops_diagnostics($db,11,['runs'=>['sample'=>['mode'=>'open','start'=>$received,'end'=>$received+1]]])[0]['windows']['sample'];
    $check($delayed['event_lag']>=$received-$occurred,true,'Late event age measured from actual source time');
    $retain=['store','vinyl'];
    $trim=['seq'=>9,'requested_scopes'=>$retain,'request_seq'=>1,'metrics'=>['open_orders'=>1],'incomplete'=>[],
        'pending'=>0,'pending_by_scope'=>[],'events'=>[]]+$batch;
    $check($post($trim)['effective_scopes'],$retain,'Immediate withdrawal');
    $check((int)$db->query("SELECT COUNT(*) FROM music_provider_ops_events_v1 WHERE event_type='signup'")->fetchColumn(),0,'Withdrawn data purged');
    $check(count(sw_ops_views($db,11,true)[0]['reports']),2,'Continuing schedule and reports');
    $add=['health','store','vinyl'];
    $change=['seq'=>10,'scopes'=>$retain,'requested_scopes'=>$add,'request_seq'=>2]+$trim;
    $check($post($change)['pending_scopes'],$add,'No implicit expansion');
    $decision=['action'=>'decline_change','scopes'=>'store,vinyl','request_seq'=>2,'requested_scopes'=>$add]+$choose;
    sw_ops_decide($db,11,$decision);
    $check($post(['seq'=>11]+$change)['pending_scopes'],[],'Stale replacement cannot re-open after decline');
    $post(['seq'=>12,'request_seq'=>3]+$change);
    try{sw_ops_decide($db,11,$decision);throw new RuntimeException('Superseded decision allowed');}
    catch(MusicProviderV1Exception $e){$check($e->httpStatus,422,'Reject stale approval');}
    sw_ops_decide($db,11,['request_seq'=>3,'action'=>'approve_change']+$decision);
    $check($post(['seq'=>13]+array_diff_key($change,['requested_scopes'=>true,'request_seq'=>true]))['effective_scopes'],$add,'One old-wire batch after approval');
    $check(sw_ops_views($db,11)[0]['incomplete'],['health'],'No retroactive coverage');
    $post(['seq'=>14,'scopes'=>$add,'metrics'=>['open_orders'=>0,'db_ok'=>1]]+array_diff_key($change,['requested_scopes'=>true,'request_seq'=>true]));
    $check(sw_ops_views($db,11)[0]['status'],'current','Approved expansion received');
    $db->exec('UPDATE music_provider_ops_v1 SET last_seen=1');
    $check(sw_ops_views($db,11)[0]['status'],'stale','Stale heartbeat');
    sw_ops_decide($db,11,['action'=>'revoke']+$choose);
    $check(sw_ops_feed($db,$owner,0,2,$etag)[0],[],'No retained feed projection');
    $check(sw_ops_brain($db,$owner,0,2,'Stoneward sales'),[],'No retained brain context');
    $check($post($data)['access'],'revoked','Delayed receipt rejected');
    $check($post($offer)['access'],'revoked','Delayed offer rejected');
    $check((int)$db->query("SELECT COUNT(*) FROM chat_messages WHERE message LIKE '%4100%'")->fetchColumn(),0,'No business data embedded in chat');
    // A backlog of invalid connections cannot monopolize twelve delivery slots.
    // Work with disposable replicas that share only this fixture's owner.
    $now=time();$query=$db->prepare('SELECT * FROM music_provider_sites_v1 WHERE site_id=?');
    $query->execute([$id]);$template=$query->fetch(PDO::FETCH_ASSOC);
    $replicate=static function(string $table,array $data)use($db){
        $cols=implode(',',array_keys($data));$marks=implode(',',array_fill(0,count($data),'?'));
        $db->prepare("INSERT INTO $table ($cols) VALUES ($marks)")->execute(array_values($data));
    };
    $copy=sw_ops_row($db,$id,$grant);
    $copy['access_state']='active';$copy['scopes']='health';$copy['last_seen']=$now;
    $copy['schedule_json']=json_encode(['live'=>true,'frequency'=>'off']+$settings);
    $copy['snapshot']='{"metrics":{"db_ok":1}}';$copy['verified_to']=$now;
    for($i=1;$i<=63;$i++){
        $copy['site_id']=music_song_metadata_v1_uuid();$copy['offered']=$now-$i;
        $copy['live_pending']=$i<=13?1:0;$copy['last_seen']=$now-100+$i;
        $copy['site_revision']=$template['revision'];
        if($i>12){
            $replicate('music_provider_sites_v1',['site_id'=>$copy['site_id'],'origin'=>"https://site-$i.example.com",
                'token_hash'=>hash('sha256','test-'.$i)]+$template);
        }
        $replicate('music_provider_ops_v1',$copy);
    }
    $check(count(sw_ops_views($db,11,false,null,true)),51,'51 validated sites after filtering invalid grants');
    $check(count(sw_ops_views($db,12)),0,'No tenant bleed');
    $answer=sw_ops_brain($db,$owner,0,2,'Stoneward site health at site-63.example.com');
    $check(count($answer)===1&&str_contains($answer[0]['text'],'site-63.example.com'),true,'Named site before context cap');
    $check(sw_ops_brain($db,$owner,0,2,'Stoneward health at unrelated.example.com'),[],'Unknown site gives no unrelated answer');
    sw_ops_worker($db);
    $check((int)$db->query('SELECT COUNT(*) FROM music_provider_ops_v1 WHERE retry_at IS NOT NULL')->fetchColumn(),12,'Twelve blocked sites back off');
    $db->exec('UPDATE music_provider_ops_v1 SET retry_at=1 WHERE retry_at IS NOT NULL');
    sw_ops_worker($db);
    $check((int)$db->query("SELECT COUNT(*) FROM music_provider_ops_reports_v1 WHERE report_key='live'")->fetchColumn(),1,'Healthy thirteenth live-only site progresses');
    // Exercise the real feed with eight histories per site. A quiet repeat must
    // validate grants and skip all period assembly. No personal fixtures.
    $sites=sw_ops_views($db,11,false,null,true);
    $dates=$db->prepare("UPDATE music_provider_ops_v1 SET scopes='store',last_seen=?,verified_to=? WHERE site_id=? AND grant_id=?");
    $marker=$db->prepare("INSERT INTO music_provider_ops_reports_v1(site_id,grant_id,report_key,window_start,window_end,due,sent,message_id,conversation_id)
        VALUES (?,?,?,?,?,?,?,?,?)");
    $receipt=$db->prepare("INSERT INTO music_provider_ops_events_v1(site_id,grant_id,event_id,occurred,received,event_type,detail)
        VALUES(?,?,?,?,?,?,?)");
    $periodCount=0;
    foreach($sites as $index=>$site){
        $pair=[$site['site_id'],$site['grant']];
        $dates->execute([$now,$now,...$pair]);
        foreach(['USD','EUR'] as $unit){
            $receipt->execute([...$pair,hash('sha256',$unit),$now-2,$now,'purchase',
                json_encode(['type'=>'purchase','at'=>$now-2,'amount'=>$index+1,'currency'=>$unit])]);
        }
        for($w=0;$w<8;$w++){
            $marker->execute([...$pair,'period-'.$w,$now-2-$w,$now-1,$now-1,$now-1,10000+$periodCount++,2]);
        }
        if(!in_array($index,[0,9,50],true))continue;
        $before=hrtime(true);
        [$cards,$version]=sw_ops_feed($db,$owner,0,2,'');
        $built=hrtime(true);
        $check(sw_ops_feed($db,$owner,0,2,$version)[0],null,'Quiet history stays unchanged');
        $done=hrtime(true);
        $periods=array_values(array_filter($cards,static fn($c)=>isset($c['period'])));
        $check(count($periods),$periodCount,'All authorized historical periods');
        foreach($periods as $card){
            $expected=intdiv($card['id']-10000,8)+1;
            $check($card['period']['money']['USD']['purchase'],$expected,'Separate grant and USD total');
            $check($card['period']['money']['EUR']['purchase'],$expected,'Separate grant and EUR total');
        }
        printf("PASS %d sites · %d historical cards · rebuild %.1f ms · unchanged %.1f ms\n",$index+1,$periodCount,($built-$before)/1e6,($done-$built)/1e6);
    }
    sw_ops_install($db);
    $check(sw_ops_ready($db),true,'Schema re-install preserves reports');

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
