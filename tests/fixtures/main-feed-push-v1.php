<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/phone-push-cloud-v1.php';
(static function():void{
    $previous=$GLOBALS['ppd_db'];$session=$_SESSION??[];
    $db=$GLOBALS['ppd_db']=ppd_connect('sqlite::memory:');$now=time();
    try{
        ppd_schema($db);vp3_phone_push_delivery_install_v1($db);vp3_phone_push_vapid_cache_install_v1($db);
        $db->exec("ALTER TABLE users ADD COLUMN password_hash TEXT DEFAULT 'fixture';
            CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,is_shared INTEGER DEFAULT 0);
            INSERT INTO chat_conversations(id,user_id) VALUES(11,1),(21,2);
            CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,user_id INTEGER,role TEXT,context_json TEXT,created_at TEXT);");
        vp3_main_feed_install_v1($db);vp3_main_feed_install_v1($db);
        $owner=['id'=>1];$admin=['role'=>'admin'];
        $_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:fixture')];
        $control=static fn(string $action,array $input=[])=>vp3_main_push_control_v1($db,$owner,['action'=>$action]+$input,$now);
        $post=static fn(int $chat)=>vp3_phone_sql_v1($db,"INSERT INTO chat_messages(conversation_id,role,context_json,created_at) VALUES(?,'assistant',?,?)",
            [$chat,'{"phone_v1":{"kind":"voicemail"}}',gmdate('Y-m-d H:i:s',$now)]);
        ppd_check($control('status')['state']==='off'&&vp3_cloud_push_backup_v1($db,$now)==='off','both senders respect admin Off');
        vp3_phone_push_configure_v1($db,$admin,true,$now);
        vp3_phone_push_delivery_configure_v1($db,$admin,['enabled'=>true,'subject'=>'mailto:worker@example.test','revision'=>1],$now);
        require_once dirname(__DIR__,2).'/includes/phone-push-cron-v1.php';
        $device=['status'=>'approved','push'=>['state'=>'registered','default_enabled'=>true,
            'delivery'=>['enabled'=>true,'state'=>'worker_unavailable']]];
        $due=static fn(array $extra)=>vp3_phone_push_wake_due_v1(array_replace_recursive($device,$extra),$now);
        ppd_check($due([])&&!$due(['status'=>'pending'])&&!$due(['push'=>['state'=>'off']])
            &&!$due(['push'=>['default_enabled'=>false]])&&!$due(['push'=>['delivery'=>['enabled'=>false]]]),
            'only an approved subscribed phone with delivery enabled may request overdue recovery');
        $recent=static fn(string $code,int $age)=>$due(['push'=>['delivery'=>['state'=>'ready',
            'worker'=>['code'=>$code,'last_observed_epoch'=>$now-$age]]]]);
        ppd_check(!$recent('ready',70)&&!$recent('cloud_backup',70)&&!$recent('temporary_run',59)&&$recent('temporary_run',60),
            'a temporary check-in allows another wake after one minute without competing with scheduled workers');
        $status=$control('status');
        ppd_check($status['state']==='worker_unavailable'&&!$status['subscribed'],'owner sees a missing cron before registration');
        $sub=['endpoint'=>'https://web.push.apple.com/Qowner_'.bin2hex(random_bytes(16)),'expirationTime'=>null,
            'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
        $identity=['endpoint_hash'=>hash('sha256',$sub['endpoint'])];
        $request=$identity+['subscription'=>$sub,'key_id'=>$status['key_id']];
        $post(11);
        $enabled=$control('enable',$request);
        $identity['installation']=$enabled['installation'];
        ppd_check($enabled['subscribed']&&!str_contains($db->query('SELECT subscription_cipher FROM vp3_main_push_v1')->fetchColumn(),$sub['endpoint']),'owner enrollment is encrypted at rest');
        $denied=false;
        try{vp3_main_push_control_v1($db,['id'=>2],['action'=>'disable']+$identity,$now);}catch(RuntimeException $e){$denied=$e->getCode()===401;}
        ppd_check($denied,'another owner cannot change the registration');
        $writes=[];
        $send=static function(array $wire)use($db,&$writes):array{
            ppd_check(!vp3_phone_transaction_active_v1($db),'Main Feed provider communication is outside the transaction');
            $writes[]=$wire;return ppd_accepted();
        };
        $post(21);
        ppd_check(vp3_main_push_tick_v1($db,$now,$send)==='idle'&&!$writes,'skip other accounts and pre-enrollment history');
        $post(11);
        $sequence=[];
        $launch=static function()use(&$sequence){$sequence[]='launch';};
        vp3_cloud_alert_handoff_v1($db,static fn()=>false,$launch);
        ppd_check(!$sequence,'no CLI launch if the response could not be released');
        vp3_cloud_alert_handoff_v1($db,static function()use(&$sequence){$sequence[]='released';return true;},$launch);
        ppd_check($sequence===['released','launch'],'fast event handoff runs only after releasing the client');
        ppd_check(vp3_cloud_push_backup_v1($db,$now,$send)==='checked','Cloud cron covers a missing worker');
        $current=$control('status',$identity);
        $checks=array_column($current['push_debug']['checkpoints'],null,'mode');
        ppd_check(($checks['cloud_backup']['stage']??'')==='finished','Scheduled worker checkpoint is recorded independently of receipts.');
        ppd_check($current['result']==='accepted'&&$current['observed']===0&&count($writes)===1&&!str_contains($writes[0]['body'],'voicemail'),'one encrypted alert with no display claim');
        ppd_check(vp3_cloud_push_backup_v1($db,$now,$send)==='covered'&&vp3_cloud_push_dispatch_v1($db,$now,$send)['main_feed']==='idle'&&count($writes)===1,'a second scheduler cannot repeat the alert');
        $first=$db->query('SELECT * FROM vp3_main_receipts_v2')->fetch(PDO::FETCH_ASSOC);
        ppd_check($first['category']!=='test'&&strlen($first['open_hash'])===64,'ordinary Main Feed pushes also have an independent tap proof');
        $opening=vp3_phone_push_b64_v1(random_bytes(32));
        $display=vp3_phone_push_b64_v1(random_bytes(32));
        $match=['event'=>$first['event_ref'],'proof'=>$display]+$identity;
        vp3_phone_sql_v1($db,'UPDATE vp3_main_receipts_v2 SET proof_hash=?,open_hash=? WHERE event_ref=?',
            [hash('sha256',$display),hash('sha256',$opening),$first['event_ref']]);
        ppd_check(vp3_main_push_confirm_v4($db,$match,$now)
            &&!vp3_main_push_confirm_v4($db,['endpoint_hash'=>str_repeat('0',64)]+$match,$now)
            &&!vp3_main_push_confirm_v4($db,$match,$now+601),'closed marker check is bound to the consented endpoint and short receipt window');
        $stamp=['event'=>$first['event_ref'],'proof'=>$opening];
        vp3_main_push_observed_v1($db,['action'=>'test_opened']+$stamp,$now);
        ppd_check(!(int)$db->query('SELECT opened_epoch FROM vp3_main_receipts_v2')->fetchColumn(),'an activity tap cannot confirm a test');
        vp3_main_push_observed_v1($db,['action'=>'displayed']+$match,$now);
        vp3_main_push_observed_v1($db,['action'=>'opened']+$stamp,$now+1);
        vp3_main_push_observed_v1($db,['action'=>'opened']+$stamp,$now+2);
        ppd_check((int)$db->query('SELECT opened_epoch FROM vp3_main_receipts_v2')->fetchColumn()===$now+1
            &&!vp3_main_push_confirm_v4($db,$match,$now),'activity display and opening are independently single-use');
        ppd_check($control('test',$identity)['result']==='queued'&&$control('test',$identity)['result']==='queued','double taps queue a single owner test');
        $compact=vp3_main_push_control_v1($db,$owner,['action'=>'status']+$identity,$now,false);
        ppd_check(!isset($compact['routes'])&&$compact['test_at']===$now&&$compact['subscribed']
            &&$compact['installation']===$identity['installation']&&$compact['last_test']['stage']==='queued',
            'the fast recovery read verifies this browser test without device audit queries');
        ppd_check(vp3_main_push_tick_v1($db,$now,$send)==='accepted'&&count($writes)===2,'owner test uses the same encrypted transport');
        ppd_check($control('status',$identity)['last_test']['stage']==='accepted','provider receipt alone cannot confirm opening');
        $event=$db->query('SELECT last_event FROM vp3_main_push_v1')->fetchColumn();
        $proof=vp3_phone_push_b64_v1(random_bytes(32));
        vp3_main_push_observed_v1($db,compact('event','proof'),$now);
        ppd_check(!$control('status',$identity)['observed'],'a guessed display proof cannot confirm the alert');
        vp3_phone_sql_v1($db,'UPDATE vp3_main_push_v1 SET proof_hash=?',[hash('sha256',$proof)]);
        vp3_phone_sql_v1($db,'UPDATE vp3_main_receipts_v2 SET proof_hash=? WHERE event_ref=?',[hash('sha256',$proof),$event]);
        vp3_main_push_observed_v1($db,compact('event','proof'),$now);
        vp3_main_push_observed_v1($db,compact('event','proof'),$now+1);
        ppd_check($control('status',$identity)['observed']===$now,'display acknowledgement is single-use');
        ppd_check($control('status',$identity)['last_test']['stage']==='shown','test has a browser receipt only');
        $tap=vp3_phone_push_b64_v1(random_bytes(32));
        $opened=['action'=>'test_opened','event'=>$event,'proof'=>$tap];
        $readTap=static fn()=>vp3_phone_sql_v1($db,'SELECT opened_epoch FROM vp3_main_receipts_v2 WHERE event_ref=?',[$event])->fetchColumn();
        ppd_check((bool)vp3_phone_sql_v1($db,'SELECT open_hash FROM vp3_main_receipts_v2 WHERE event_ref=?',[$event])->fetchColumn(),
            'worker registers an independent opening receipt for a Main Feed test');
        vp3_main_push_observed_v1($db,$opened,$now+1);
        ppd_check(!$readTap()&&$control('status',$identity)['result']==='shown','a guessed tap cannot turn browser acceptance into a verified opening');
        vp3_phone_sql_v1($db,'UPDATE vp3_main_receipts_v2 SET open_hash=? WHERE event_ref=?',[hash('sha256',$tap),$event]);
        vp3_main_push_observed_v1($db,$opened,$now+601);
        ppd_check(!$readTap(),'expired test taps are ignored');
        vp3_main_push_observed_v1($db,$opened,$now+2);
        vp3_main_push_observed_v1($db,$opened,$now+3);
        vp3_main_push_observed_v1($db,compact('event','proof'),$now+4);
        ppd_check((int)$readTap()===$now+2&&$control('status',$identity)['result']==='opened','tap is single use and a late browser receipt cannot downgrade it');
        vp3_phone_sql_v1($db,"UPDATE vp3_main_push_v1 SET last_result='accepted' WHERE installation=?",[$identity['installation']]);
        $separate=$control('status',$identity);
        ppd_check($separate['result']==='accepted'&&$separate['last_test']['stage']==='opened','a newer delivery cannot displace the test receipt');
        $post(11);
        $busy=static fn()=>vp3_phone_push_transport_result_v1('retry','provider_busy',503,30,true);
        // The worker schedules from completion time. Encryption can cross a second boundary.
        $rejectedAt=time();
        ppd_check(vp3_main_push_tick_v1($db,$rejectedAt,$busy)==='retry','a confirmed temporary rejection schedules a retry');
        $retryAt=(int)$db->query('SELECT next_at FROM vp3_main_push_v1')->fetchColumn();
        ppd_check($retryAt>=$rejectedAt+30&&$retryAt<=time()+30
            &&vp3_main_push_tick_v1($db,$retryAt-1,$send)==='idle'
            &&vp3_main_push_tick_v1($db,$retryAt,$send)==='accepted'&&count($writes)===3,'a confirmed temporary rejection retries exactly when backoff ends');
        require_once dirname(__DIR__,2).'/includes/agent-owner-decisions-v6.php';
        $message=(int)$db->query('SELECT MAX(id) FROM chat_messages WHERE conversation_id=11')->fetchColumn();
        $receipt=vp3_owner_channels_v6($db,[1,0,11,str_repeat('a',32)],[$message]);
        ppd_check(($receipt[$message]['main_push']??null)===['accepted']&&!$receipt[$message]['phone_push']
            &&(int)$db->query("SELECT COUNT(*) FROM vp3_main_receipts_v2 WHERE message_id=".$message)->fetchColumn()===2,
            'retry receipts share one Chat message, separate from companion and browser observation');
        require_once dirname(__DIR__,2).'/includes/cloud-delivery-status-v1.php';
        $scope=['owner_user_id'=>1,'user'=>$owner,'conversation_id'=>11,'agent_id'=>0];
        require_once dirname(__DIR__,2).'/includes/agent-specialist-catalog-v1.php';
        $db->exec('CREATE TABLE agent_workflow_runs(id INTEGER PRIMARY KEY,owner_user_id INTEGER,goal TEXT)');
        $caption=static fn(array $meta,string $role='assistant')=>vp3_main_push_caption_v1($db,$owner,$scope,
            ['role'=>$role,'user_id'=>null,'id'=>42,'context_json'=>json_encode($meta)],$now);
        $initiative=['source'=>'agent_initiative','initiative_run_id'=>42];
        foreach(vp3_specialist_catalog_v1() as $key=>$spec){
            vp3_phone_sql_v1($db,'INSERT OR REPLACE INTO agent_workflow_runs VALUES(42,1,?)',
                [json_encode(['coordination_route'=>['specialist'=>$key],'private'=>'do not disclose'])]);
            // A role label in an unverified goal is insufficient. The positive
            // path uses a persisted open receipt in specialist-remediation-v8.php.
            ppd_check($caption($initiative)===null,'unverified '.$key.' goal cannot create a push');
        }
        $db->exec('UPDATE agent_workflow_runs SET owner_user_id=2');
        ppd_check($caption($initiative)===null&&$caption($initiative,'user')===null,
            'private workflow details from another owner and user text cannot supply a caption');
        foreach(['phone_feed_reference','agent_initiative_morning_brief','advertising_budget_notice','agent_coding_canvas',
            'music_folder_review_v1','agent_curiosity_activity','improvement_review_v1'] as $source){
            ppd_check($caption(['source'=>$source])!==null,'saved '.$source.' card has an owner alert');
        }
        ppd_check($caption(['source'=>'unrelated'])===null,'unrecognized cards stay quiet');
        $other=$scope;$other['conversation_id']=21;
        $db->beginTransaction();$post(11);
        ppd_check(!vp3_cloud_alert_due_v1($db,$now+45),'never start delivery from an open transaction');
        $db->rollBack();
        ppd_check(!vp3_cloud_alert_due_v1($db,$now+45),'rollbacks leave no notification to send');
        $heartbeat=$db->query('SELECT worker_epoch FROM vp3_phone_push_delivery_config_v1')->fetchColumn();
        $post(11);
        ppd_check(vp3_cloud_alert_due_v1($db,$now+45),'fresh cron cannot conceal a new post');
        $eventWrites=0;
        $fast=static function(array $wire)use(&$eventWrites,$db):array{
            ppd_check(!vp3_phone_transaction_active_v1($db),'event delivery happens outside source locks');
            $eventWrites++;
            return ppd_accepted();
        };
        $gate=STONEFELLOW_ROOT.'/private/phone-push-v1';
        $locked=fopen($gate.'/worker.lock','c+');flock($locked,LOCK_EX);
        ppd_check(vp3_cloud_alert_run_v1($db,$now+45,$fast)==='busy'&&!$eventWrites,'event respects the scheduled worker lock');
        fclose($locked);
        ppd_check(vp3_cloud_alert_run_v1($db,$now+45,$fast)==='checked'&&$eventWrites===1,'event consumes the existing Main Feed cursor');
        ppd_check(vp3_cloud_alert_run_v1($db,$now+46,$fast)==='idle'&&$eventWrites===1,'repeated wake does not repeat an alert');
        ppd_check($heartbeat===$db->query('SELECT worker_epoch FROM vp3_phone_push_delivery_config_v1')->fetchColumn(),'an event cannot certify cron health');
        $delivery=vp3_delivery_status_v1($db,$scope,$now+46);
        ppd_check($delivery['main']['accepted_seconds']===45&&!isset($delivery['main']['displayed_seconds']),'accepted time does not imply a device display');
        ppd_check(!isset(vp3_delivery_status_v1($db,$other,$now+46)['main']),'timing does not cross Chat boundaries');
        ppd_check(!str_contains(json_encode($delivery),$identity['installation'])&&!str_contains(json_encode($delivery),$sub['endpoint']),'timing omits installation identity and endpoint');
        $proof=vp3_phone_push_b64_v1(random_bytes(32));
        vp3_phone_sql_v1($db,'UPDATE vp3_main_push_v1 SET proof_hash=?',[hash('sha256',$proof)]);
        $event=$db->query('SELECT last_event FROM vp3_main_push_v1')->fetchColumn();
        vp3_main_push_observed_v1($db,compact('event','proof'),$now+47);
        ppd_check(vp3_delivery_status_v1($db,$scope,$now+48)['main']['displayed_seconds']===47,'display duration uses the signed receipt');
        $count=0;$run=static function() use(&$count){$count++;};
        ppd_check(vp3_cloud_alert_gate_v1($gate,$now,$run)==='started'&&vp3_cloud_alert_gate_v1($gate,$now+1,$run)==='coalesced'
            &&vp3_cloud_alert_gate_v1($gate,$now+2,$run)==='started'&&$count===2,'overlapping web requests share a bounded event gate');
        unlink($gate.'/event-wake.lock');
        $post(11);
        ppd_check(vp3_cloud_alert_run_v1($db,$now+49,$busy)==='checked'&&!vp3_cloud_alert_due_v1($db,$now+50),'event respects backoff on a known rejection');
        ppd_check(vp3_cloud_alert_run_v1($db,$now+80,$fast,'minute')==='checked'&&$eventWrites===2,'minute runner recovers the rejected delivery');
        // The transport double can observe an acknowledgement before the sender
        // returns, and can deliver two real proofs in reverse order.
        $mainStatus=$control('status',$identity);
        ppd_check($mainStatus['expanded']&&!$mainStatus['preview'],'owner preview starts private');
        ppd_check($control('preview',$identity+['preview'=>true])['preview'],'explicit preview is scoped to this installation');
        $control('preview',$identity+['preview'=>false]);
        $known=static function()use($db):array{
            $event=$db->query('SELECT last_event FROM vp3_main_push_v1')->fetchColumn();
            $proof=vp3_phone_push_b64_v1(random_bytes(32));$hash=hash('sha256',$proof);
            vp3_phone_sql_v1($db,'UPDATE vp3_main_push_v1 SET proof_hash=? WHERE last_event=?',[$hash,$event]);
            vp3_phone_sql_v1($db,'UPDATE vp3_main_receipts_v2 SET proof_hash=? WHERE event_ref=?',[$hash,$event]);
            return compact('event','proof');
        };
        $stamp=$now+85;$post(11);$post(11);
        vp3_phone_sql_v1($db,'UPDATE chat_messages SET created_at=? WHERE id>(SELECT cursor_id FROM vp3_main_push_v1)',[gmdate('Y-m-d H:i:s',$stamp)]);
        $early=static function()use($known,$db,$stamp){
            vp3_main_push_observed_v1($db,$known(),$stamp);
            return ppd_accepted();
        };
        ppd_check(vp3_main_push_tick_v1($db,$stamp,$early)==='accepted'
            &&$control('status',$identity)['result']==='shown'&&vp3_cloud_alert_due_v1($db,$stamp),
            'early display survives provider completion without the sixty-second hold');
        ppd_check(vp3_main_push_tick_v1($db,$stamp,$fast)==='accepted','another post can send in the same second');
        $first=$known();$post(11);
        vp3_main_push_tick_v1($db,$stamp,$fast);$second=$known();
        vp3_main_push_observed_v1($db,$second+['action'=>'not_displayed'],$stamp+1);
        vp3_main_push_observed_v1($db,$first,$stamp+2);
        vp3_main_push_observed_v1($db,$second,$stamp+3);
        $outcome=static fn(array $e)=>vp3_phone_sql_v1($db,'SELECT outcome FROM vp3_main_receipts_v2 WHERE event_ref=?',[$e['event']])->fetchColumn();
        ppd_check($outcome($first)==='shown'&&$outcome($second)==='not_displayed','reverse-order receipts retain both outcomes without replay');
        ppd_check($control('status',$identity)['result']==='not_displayed'&&!$control('status',$identity)['observed'],
            'failed display never creates a successful display time');
        $db->exec("CREATE TABLE notifications(id INTEGER PRIMARY KEY,user_id INTEGER,type TEXT,source_type TEXT,source_id INTEGER,is_read INTEGER DEFAULT 0,body TEXT)");
        $notice=static function(int $n,int $account=1)use($db,$stamp){
            vp3_phone_sql_v1($db,"INSERT INTO notifications(id,user_id,type) VALUES(?,?,'github_update')",[$n,$account]);
            vp3_main_queue_v2($db,$account,'github_update',(string)$n,$stamp);
        };
        $db->beginTransaction();$notice(100);$db->rollBack();$notice(101,2);
        vp3_main_queue_v2($db,1,'connected_phone_activity','101',$stamp);
        ppd_check(!vp3_cloud_alert_due_v1($db,$stamp),'rollback, another owner and a Chat echo leave no work');
        $notice(102);vp3_main_queue_v2($db,1,'github_update','102',$stamp);
        $db->exec('UPDATE notifications SET is_read=1 WHERE id=102');
        ppd_check(vp3_main_push_tick_v1($db,$stamp,$fast)==='idle','already-read activity stays quiet');
        $notice(103);vp3_main_queue_v2($db,1,'github_update','103',$stamp);
        $readMilestone=static fn()=>vp3_main_native_v2($db,['owner_user_id'=>1],
            ['kind'=>'github_update','source_ref'=>'103','created_epoch'=>$stamp],$stamp)['body'];
        $db->exec("UPDATE notifications SET source_type='github_tracking_v1',body='Private repository title' WHERE id=103");
        ppd_check($readMilestone()==='A GitHub update is ready for review.','Unknown milestone text stays inside the workspace');
        $db->exec("UPDATE notifications SET body='Checks passed. Open your private GitHub workspace for details.' WHERE id=103");
        ppd_check($readMilestone()==='GitHub · Checks passed.','The lock screen reports the actual milestone without a private repo or URL');
        ppd_check(vp3_main_push_tick_v1($db,$stamp,$busy)==='retry'
            &&!vp3_cloud_alert_due_v1($db,$stamp+28)&&vp3_main_push_tick_v1($db,$stamp+30,$fast)==='accepted'
            &&!vp3_cloud_alert_due_v1($db,$stamp+30),'native alerts honor retry backoff and do not repeat');
        ppd_check((int)$db->query("SELECT COUNT(DISTINCT event_ref) FROM vp3_main_receipts_v2
            WHERE category='github_update' AND source_ref='103'")->fetchColumn()===2,
            'Both attempts retain the native notice reference after the pending row is consumed');
        $db->exec("UPDATE vp3_main_push_v1 SET next_at=0");
        $countBefore=$eventWrites;
        vp3_main_queue_v2($db,1,'github_update','103',$stamp);
        ppd_check(vp3_main_push_tick_v1($db,$stamp+31,$fast)==='idle'&&$countBefore===$eventWrites,
            'Recovering a pending row never repeats an accepted notice');
        $notice(104);
        $db->exec("INSERT INTO vp3_main_receipts_v2(event_ref,installation,category,post_epoch,attempt_epoch,source_ref)
            SELECT 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',installation,'github_update',$stamp,$stamp,'104' FROM vp3_main_push_v1");
        ppd_check(vp3_main_push_tick_v1($db,$stamp+32,$fast)==='idle'&&$countBefore===$eventWrites,
            'A lost provider result blocks another native send');
        for($i=0;$i<5;$i++)$post(11);
        ppd_check(vp3_cloud_alert_drain_v2($db,$fast)==='checked'&&$eventWrites===$countBefore+5
            &&!vp3_cloud_alert_due_v1($db,time()),'a burst of five posts drains across bounded event passes');
        $snapshot=vp3_delivery_status_v1($db,$scope,$stamp+120);
        ppd_check($snapshot['main_day']['rejected']===1&&$snapshot['main_day']['unconfirmed']>0
            &&$snapshot['main_day']['prompt']>=1,'five-second metrics separate rejection and missing receipts');
        $db->exec("INSERT INTO chat_conversations(id,user_id) VALUES(12,1)");
        $fresh=static function(int $cid)use($db,$post):int{
            $post($cid);$mid=(int)$db->lastInsertId();
            vp3_owner_alert_event_v3($db,1,'agent_post',(string)$mid);
            vp3_owner_alert_event_v3($db,1,'agent_post',(string)$mid);
            return $mid;
        };
        $db->beginTransaction();$fresh(11);$db->rollBack();
        ppd_check(!(int)$db->query('SELECT COUNT(*) FROM vp3_main_pending_v2')->fetchColumn(),'a rolled-back agent post leaves no push');
        $begin=$eventWrites;
        $a=$fresh(11);$b=$fresh(12);$fresh(21);
        $db->exec("UPDATE chat_messages SET created_at='2000-01-01 00:00:00' WHERE id=$a");
        vp3_cloud_alert_drain_v2($db,$fast);
        $verify=$db->query("SELECT message_id FROM vp3_main_receipts_v2 WHERE category='agent_post' ORDER BY message_id")->fetchAll(PDO::FETCH_COLUMN);
        ppd_check($eventWrites===$begin+2&&array_map('intval',$verify)===[$a,$b],
            'one send per private post, including another saved Chat, despite host clock skew and duplicate producers');
        $fresh(11);vp3_cloud_alert_drain_v2($db,$fast);
        ppd_check($eventWrites===$begin+3&&vp3_main_push_tick_v1($db,time(),$fast)==='idle','normal feed cursor and immediate wake never double-send');
        $post(11);$early=(int)$db->lastInsertId();
        vp3_cloud_alert_drain_v2($db,$fast);
        vp3_owner_alert_event_v3($db,1,'agent_post',(string)$early);
        vp3_cloud_alert_drain_v2($db,$fast);
        ppd_check($eventWrites===$begin+4,'a late producer cannot resend a post already sent by the Main Feed cursor');
        $withdrawn=$fresh(11);
        $db->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([
            json_encode(['phone_v1'=>['kind'=>'voicemail'],'origin'=>['chat_storage'=>'home',
                'title'=>'PRIVATE_TITLE','album'=>'PRIVATE_ALBUM','reaction_cue'=>'PRIVATE_REACTION']]),$withdrawn]);
        vp3_cloud_alert_drain_v2($db,$fast);
        ppd_check($eventWrites===$begin+4&&!$db->query("SELECT 1 FROM vp3_main_pending_v2 WHERE source_ref='$withdrawn'")->fetchColumn()
            &&!$db->query("SELECT 1 FROM vp3_main_receipts_v2 WHERE message_id=$withdrawn")->fetchColumn(),
            'a protected source invalidates both a queued reference and cursor fallback before any provider receipt');
        $post(11);
        $replacement=$sub;$replacement['endpoint'].='_renewed';
        $recovery=['endpoint_hash'=>hash('sha256',$replacement['endpoint']),'installation'=>$identity['installation'],
            'subscription'=>$replacement,'key_id'=>$status['key_id']];
        $oldCursor=$db->query('SELECT cursor_id FROM vp3_main_push_v1')->fetchColumn();
        ppd_check($control('status')['restore']===$identity['installation']&&$control('restore',$recovery)['subscribed']
            &&$oldCursor===$db->query('SELECT cursor_id FROM vp3_main_push_v1')->fetchColumn(),'renew a previously approved browser without replaying the feed');
        $control('disable',['endpoint_hash'=>$recovery['endpoint_hash']]+$identity);
        $rejected=false;
        try{$control('restore',$recovery);}catch(RuntimeException $e){$rejected=$e->getCode()===409;}
        ppd_check($rejected,'Off cannot be reversed by a late recovery request');
        ppd_check(vp3_main_push_tick_v1($db,$now,$send)==='idle'&&count($writes)===3,'Off cancels pending Main Feed notifications');
        $control('enable',$request);$post(11);
        $db->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=11');
        vp3_main_push_tick_v1($db,$now,$send);
        ppd_check(count($writes)===3&&!$db->query('SELECT COUNT(*) FROM vp3_main_push_v1')->fetchColumn(),'shared conversation cannot send owner alerts');
    }finally{
        foreach(glob(STONEFELLOW_ROOT.'/private/phone-push-v1/checkpoint-*.json') as $checkpoint)unlink($checkpoint);
        @unlink(STONEFELLOW_ROOT.'/private/phone-push-v1/worker.lock');
        @rmdir(STONEFELLOW_ROOT.'/private/phone-push-v1');
        $GLOBALS['ppd_db']=$previous;$_SESSION=$session;
    }
})();
