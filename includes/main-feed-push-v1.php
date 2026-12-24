<?php
declare(strict_types=1);
require_once __DIR__.'/cloud-alert-wake-v1.php';
require_once __DIR__.'/main-feed-v1.php';
require_once __DIR__.'/phone-agent-workspace-v1.php';
require_once __DIR__.'/phone-push-worker-v1.php';

function vp3_main_push_session_v1():string
{
    return hash('sha256','vp3-main-push:'.session_id());
}

function vp3_main_push_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_main_push_v1') && vp3_phone_push_delivery_ready_v1($pdo);
}

function vp3_main_push_feed_v1(PDO $pdo,array $user):array
{
    $feed=vp3_main_feed_v1($pdo,(int)$user['id']);
    if(!$feed)throw new RuntimeException('main_feed_required',409);
    return $feed;
}

/** Registration belongs to the authenticated owner on this browser, never a paired holder. */
function vp3_main_push_control_v1(PDO $pdo,array $user,array $input,int $now):array
{
    $action=$input['action']??'';
    $hash=$input['endpoint_hash']??'';
    vp3_phone_push_need_v1(in_array($action,['status','enable','disable','test','preview'],true)
        &&is_string($hash)&&($hash===''||preg_match('/^[a-f0-9]{64}$/D',$hash))
        &&!array_diff(array_keys($input),['action','endpoint_hash','subscription','key_id','installation','preview']));
    if(!vp3_main_push_ready_v1($pdo))return ['state'=>'upgrade_required','subscribed'=>false];
    $report=null;
    $result=vp3_phone_transaction_v1($pdo,static function()use($pdo,$user,$input,$now,$hash,$action,&$report):array{
        $user=vp3_phone_agent_workspace_owner_v1($pdo,$user,$action!=='status');
        $owner=(int)$user['id'];
        $session=vp3_main_push_session_v1();
        $password=hash('sha256',$owner.':'.$user['password_hash']);
        $lookup=static function()use($pdo,$owner,$hash,$session,$action){
            $sql='SELECT * FROM vp3_main_push_v1 WHERE owner_user_id=? AND '.($hash!==''?'endpoint_hash=?':'session_hash=?');
            return vp3_phone_sql_v1($pdo,$sql.($action==='status'?'':vp3_phone_lock_v1($pdo)),[$owner,$hash?:$session])->fetch(PDO::FETCH_ASSOC);
        };
        $row=$lookup();
        if($action==='disable'){
            if($row){
                vp3_phone_push_need_v1($row['installation']===($input['installation']??null),409);
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_main_push_v1 WHERE installation=? AND owner_user_id=?',[$row['installation'],$owner]);
            }
            return ['state'=>'off','subscribed'=>false];
        }
        $feed=vp3_main_push_feed_v1($pdo,$user);
        $push=vp3_phone_push_config_v1($pdo,$action!=='status');
        $delivery=vp3_phone_push_delivery_status_v1($pdo,$now);
        $master=vp3_phone_push_master_v1();
        $valid=vp3_phone_push_config_valid_v1($push,$master);
        $keyId=$valid?hash('sha256',$push['public_key']):'';
        $canEnroll=$valid&&!empty($push['enrollment_enabled']);
        if($action==='enable'){
            vp3_phone_push_need_v1($canEnroll&&$delivery['enabled']&&($input['key_id']??null)===$keyId,409);
            $sub=vp3_phone_push_parse_v1($input['subscription']??null,$now);
            vp3_phone_push_need_v1(hash_equals(hash('sha256',$sub['endpoint']),$hash));
            // A Phone endpoint is never a Main Feed subscription, even for the same owner.
            vp3_phone_push_need_v1(!vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_push_subscriptions_v1 WHERE endpoint_hash=?',[$hash])->fetchColumn(),409);
            $old=vp3_phone_sql_v1($pdo,'SELECT owner_user_id FROM vp3_main_push_v1 WHERE endpoint_hash=?',[$hash])->fetchColumn();
            vp3_phone_push_need_v1(!$old||(int)$old===$owner,409);
            $same=$row&&$row['owner_hash']===$password&&$row['key_id']===$keyId&&$row['last_result']!=='expired'
                &&(int)$row['conversation_id']===$feed['conversation_id']&&(int)$row['agent_id']===$feed['agent_id'];
            $id=$same?$row['installation']:bin2hex(random_bytes(16));
            $cipher=ai_encrypt_secret_with_key(json_encode(['owner'=>$owner,'installation'=>$id,'subscription'=>$sub],JSON_THROW_ON_ERROR),$master);
            vp3_phone_sql_v1($pdo,'DELETE FROM vp3_main_push_v1 WHERE owner_user_id=? AND session_hash=? AND endpoint_hash<>?',[$owner,$session,$hash]);
            if($same){
                vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET session_hash=?,subscription_cipher=? WHERE installation=?',[$session,$cipher,$id]);
            }else{
                if($row)vp3_phone_sql_v1($pdo,'DELETE FROM vp3_main_push_v1 WHERE installation=?',[$row['installation']]);
                vp3_phone_push_need_v1((int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_main_push_v1 WHERE owner_user_id=?',[$owner])->fetchColumn()<10,429);
                $cursor=(int)vp3_phone_sql_v1($pdo,'SELECT MAX(id) FROM chat_messages WHERE conversation_id=?',[$feed['conversation_id']])->fetchColumn();
                vp3_phone_sql_v1($pdo,'INSERT INTO vp3_main_push_v1(installation,owner_user_id,session_hash,owner_hash,endpoint_hash,key_id,
                    subscription_cipher,agent_id,conversation_id,cursor_id,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                    [$id,$owner,$session,$password,$hash,$keyId,$cipher,$feed['agent_id'],$feed['conversation_id'],$cursor,$now]);
            }
            $row=$lookup();
        }
        $active=$row&&$hash!==''&&$row['key_id']===$keyId&&$row['owner_hash']===$password&&$row['last_result']!=='expired'
            &&(int)$row['conversation_id']===$feed['conversation_id']&&(int)$row['agent_id']===$feed['agent_id'];
        if($active&&$row['session_hash']!==$session){
            vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET session_hash=? WHERE installation=?',[$session,$row['installation']]);
        }
        $expanded=schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')
            &&schema_metadata_table_exists($pdo,'vp3_main_pending_v2')
            &&schema_metadata_column_exists($pdo,'vp3_main_push_v1','allow_preview');
        if($action==='preview'){
            vp3_phone_push_need_v1($expanded&&$active&&$row['installation']===($input['installation']??null)&&is_bool($input['preview']??null),409);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_main_push_v1 SET allow_preview=? WHERE installation=? AND owner_user_id=?',
                [(int)$input['preview'],$row['installation'],$owner]);
            $row=$lookup();
        }
        if($action==='test'){
            vp3_phone_push_need_v1($active&&$row['installation']===($input['installation']??null)&&$delivery['ready'],409);
            if(!$row['test_pending']){
                vp3_phone_push_need_v1((int)$row['test_at']<=$now-60,429);
                vp3_cloud_alert_wake_v1($pdo);
                vp3_phone_sql_v1($pdo,"UPDATE vp3_main_push_v1 SET test_pending=1,test_at=?,next_at=0 WHERE installation=?",[$now,$row['installation']]);
                $row=$lookup();
            }
        }
        // Ordinary alerts can replace last_result before the test is opened.
        // Keep the result tied to this registration and this specific test.
        $test=null;
        if($active&&$expanded&&(int)$row['test_at']>0&&(int)$row['test_at']>=$now-86400
            &&schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','opened_epoch')){
            $attempt=vp3_phone_sql_v1($pdo,"SELECT outcome,opened_epoch,observed_epoch,accepted_epoch FROM vp3_main_receipts_v2
                WHERE installation=? AND category='test' AND post_epoch=? AND attempt_epoch>=?
                ORDER BY attempt_epoch DESC LIMIT 1",[$row['installation'],$row['test_at'],$row['test_at']])->fetch(PDO::FETCH_ASSOC);
            $test=['age'=>max(0,$now-(int)$row['test_at']),'stage'=>match(true){
                !empty($attempt['opened_epoch'])=>'opened',
                !empty($row['test_pending'])=>'queued',
                !$attempt=>'unconfirmed',
                $attempt['outcome']==='not_displayed'=>'not_displayed',
                $attempt['outcome']==='shown'&&!empty($attempt['observed_epoch'])=>'shown',
                !empty($attempt['accepted_epoch'])=>'accepted',
                in_array($attempt['outcome'],['failed','expired','retry'],true)=>$attempt['outcome'],
                default=>'unconfirmed'
            }];
        }
        $report=[$owner,$feed,$password,$keyId,$active?$row['installation']:null,$now];
        return ['state'=>$delivery['state']==='ready'&&!$canEnroll&&!$active?'enrollment_off':$delivery['state'],
            'last_test'=>$test,
            'subscribed'=>(bool)$active,'installation'=>$row['installation']??null,
            'expanded'=>$expanded,'preview'=>$active&&!empty($row['allow_preview']),
            'display_seconds'=>$row&&!empty($row['post_epoch'])&&(int)$row['observed_at']>=(int)$row['post_epoch']
                ?(int)$row['observed_at']-(int)$row['post_epoch']:null,
            'application_server_key'=>$canEnroll?$push['public_key']:null,'key_id'=>$keyId,
            'result'=>!$row?null:(!empty($row['test_pending'])?'queued':$row['last_result']),
            'observed'=>(int)($row['observed_at']??0),'worker_at'=>(int)$delivery['worker']['last_observed_epoch']];
    });
    if($report){
        try{
            require_once __DIR__.'/main-feed-alert-health-v3.php';
            $result['routes']=vp3_main_alert_health_v3($pdo,...$report);
        }catch(Throwable $error){
            // Diagnostic storage must never invalidate a successful subscription or test.
            $result['routes']=['available'=>false];
            error_log('VP3 owner route summary unavailable ('.get_class($error).').');
        }
    }
    return $result;
}

/** The display proof cannot read a message, subscribe a browser or mark Chat read. */
function vp3_main_push_observed_v1(PDO $pdo,array $in,int $now):void
{
    vp3_phone_push_need_v1(is_string($in['event']??null)&&preg_match('/^[a-f0-9]{32}$/D',$in['event'])
        &&vp3_phone_push_decode_v1($in['proof']??null,32)!==null);
    $ok=($in['action']??'displayed')==='displayed';
    $hash=hash('sha256',$in['proof']);
    if(($in['action']??null)==='test_opened'){
        if(!schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')
            || !schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','opened_epoch'))return;
        vp3_phone_transaction_v1($pdo,static function()use($pdo,$in,$hash,$now):array{
            // Match the sender's lock order. Delayed taps can only confirm
            // their own test, never change the result for a newer event.
            $current=vp3_phone_sql_v1($pdo,'SELECT installation FROM vp3_main_push_v1 WHERE last_event=?'.vp3_phone_lock_v1($pdo),
                [$in['event']])->fetchColumn();
            $saved=vp3_phone_sql_v1($pdo,"UPDATE vp3_main_receipts_v2 SET opened_epoch=?,open_hash=NULL,outcome='opened'
                WHERE category='test' AND event_ref=? AND open_hash=? AND opened_epoch=0 AND attempt_epoch BETWEEN ? AND ?",
                [$now,$in['event'],$hash,$now-600,$now]);
            if($saved->rowCount()===1&&$current){
                vp3_phone_sql_v1($pdo,"UPDATE vp3_main_push_v1 SET last_result='opened',proof_hash=NULL,next_at=0,attempts=0
                    WHERE installation=? AND last_event=? AND test_pending=0",[$current,$in['event']]);
            }
            return [];
        });
        return;
    }
    $result=$ok?'shown':'not_displayed';
    // Update the summary only when this is still the current event. A delayed
    // receipt is valid for its own row even after another send or a retry.
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$now,$in,$ok,$result,$hash):array{
        vp3_phone_sql_v1($pdo,"UPDATE vp3_main_push_v1 SET observed_at=?,last_result=?,proof_hash=NULL,next_at=0,attempts=0
            WHERE last_event=? AND proof_hash=? AND observed_at=0 AND updated_at>=?",
            [$ok?$now:0,$result,$in['event'],$hash,$now-86400]);
        if(schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')){
            vp3_phone_sql_v1($pdo,"UPDATE vp3_main_receipts_v2 SET observed_epoch=?,outcome=CASE WHEN outcome='opened' THEN outcome ELSE ? END,proof_hash=NULL
                WHERE event_ref=? AND proof_hash=? AND observed_epoch=0 AND attempt_epoch>=?",
                [$now,$result,$in['event'],$hash,$now-86400]);
        }
        return [];
    });
}
