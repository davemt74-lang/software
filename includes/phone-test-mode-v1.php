<?php
declare(strict_types=1);
require_once __DIR__.'/phone-workspace-v1.php';
require_once __DIR__.'/agent-phone-shell-v1.php';
require_once __DIR__.'/agent-operator-owner-phone-v1.php';

const VP3_PHONE_TEST_DELAY_V1=30;
const VP3_PHONE_TEST_TAB_TTL_V1=95;

function vp3_phone_test_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT owner_user_id,tab_id,sequence_no,closed,seen_epoch,expires_epoch FROM vp3_phone_test_tabs_v1 WHERE 1=0');
        $pdo->query('SELECT test_id,owner_user_id,state,config_json,result_json,created_epoch,expires_epoch,closed_epoch,due_epoch,worker_epoch FROM vp3_phone_test_runs_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
function vp3_phone_test_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install TEST MODE outside a transaction.');
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec('CREATE TABLE IF NOT EXISTS vp3_phone_test_tabs_v1(owner_user_id BIGINT NOT NULL,tab_id CHAR(32) NOT NULL,sequence_no BIGINT NOT NULL,closed SMALLINT NOT NULL,seen_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,PRIMARY KEY(owner_user_id,tab_id))'.$tail);
    $pdo->exec('CREATE TABLE IF NOT EXISTS vp3_phone_test_runs_v1(test_id CHAR(32) PRIMARY KEY,owner_user_id BIGINT NOT NULL,state VARCHAR(24) NOT NULL,config_json TEXT NOT NULL,result_json TEXT NOT NULL,created_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,closed_epoch BIGINT NOT NULL DEFAULT 0,due_epoch BIGINT NOT NULL DEFAULT 0,worker_epoch BIGINT NOT NULL DEFAULT 0)'.$tail);
}
function vp3_phone_test_need_v1(bool $ok,string $message,int $code=409): void{if(!$ok)throw new RuntimeException($message,$code);}
function vp3_phone_test_user_v1(PDO $pdo,int $owner): array
{
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if($user&&function_exists('user_account_types_for_user_id'))$user['roles']=user_account_types_for_user_id($owner,(string)($user['role']??''));
    vp3_phone_test_need_v1($user&&!empty($user['is_active'])&&user_has_role('admin',$user)&&has_permission('chat.access',$user),'TEST MODE requires the active admin account.',403);
    $user['id']=(int)$user['id'];return $user;
}
function vp3_phone_test_tab_v1(PDO $pdo,int $owner,array $input,int $now): void
{
    $tab=$input['tab_id']??null;$sequence=$input['sequence']??null;$closed=$input['closed']??null;
    vp3_phone_test_need_v1(is_string($tab)&&preg_match('/\A[a-f0-9]{32}\z/D',$tab)&&is_int($sequence)&&$sequence>0&&$sequence<=2147483647&&is_bool($closed),'Invalid workspace-tab observation.',422);
    // Renew only a tab that is still open with ample time before expiry.
    // A single conditional write can extend its lease without contending
    // with unrelated work on users. A first sighting, reopening, closing or
    // expired lease still serializes with the countdown and dispatch.
    if(!$closed&&!$pdo->inTransaction()){
        $renew=$pdo->prepare('UPDATE vp3_phone_test_tabs_v1 SET sequence_no=?,seen_epoch=?,expires_epoch=?
            WHERE owner_user_id=? AND tab_id=? AND closed=0 AND sequence_no<? AND expires_epoch>? AND seen_epoch<=?');
        $renew->execute([$sequence,$now,$now+VP3_PHONE_TEST_TAB_TTL_V1,$owner,$tab,$sequence,$now+5,$now]);
        if($renew->rowCount()===1)return;
    }
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$tab,$sequence,$closed,$now):array{
        $pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo))->execute([$owner]);
        $q=$pdo->prepare('SELECT sequence_no FROM vp3_phone_test_tabs_v1 WHERE owner_user_id=? AND tab_id=?');$q->execute([$owner,$tab]);$previous=$q->fetchColumn();
        if($previous!==false&&(int)$previous>=$sequence)return [];
        if($previous===false)$pdo->prepare('INSERT INTO vp3_phone_test_tabs_v1(owner_user_id,tab_id,sequence_no,closed,seen_epoch,expires_epoch) VALUES(?,?,?,?,?,?)')->execute([$owner,$tab,$sequence,(int)$closed,$now,$closed?$now:$now+VP3_PHONE_TEST_TAB_TTL_V1]);
        else $pdo->prepare('UPDATE vp3_phone_test_tabs_v1 SET sequence_no=?,closed=?,seen_epoch=?,expires_epoch=? WHERE owner_user_id=? AND tab_id=?')->execute([$sequence,(int)$closed,$now,$closed?$now:$now+VP3_PHONE_TEST_TAB_TTL_V1,$owner,$tab]);
        $pdo->prepare('DELETE FROM vp3_phone_test_tabs_v1 WHERE owner_user_id=? AND expires_epoch<?')->execute([$owner,$now-86400]);
        // Reopening a workspace tab resets a pending countdown immediately.
        if(!$closed)$pdo->prepare("UPDATE vp3_phone_test_runs_v1 SET state='waiting_tabs',closed_epoch=0,due_epoch=0 WHERE owner_user_id=? AND state='countdown'")->execute([$owner]);
        return [];
    });
}
function vp3_phone_test_tabs_v1(PDO $pdo,int $owner,int $now): array
{
    $q=$pdo->prepare('SELECT closed,seen_epoch,expires_epoch FROM vp3_phone_test_tabs_v1 WHERE owner_user_id=?');$q->execute([$owner]);$count=0;$last=0;$expired=false;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $tab){if(!(int)$tab['closed']&&(int)$tab['expires_epoch']>$now)$count++;
        else{$last=max($last,(int)$tab['closed']?(int)$tab['seen_epoch']:(int)$tab['expires_epoch']);$expired=$expired||!(int)$tab['closed'];}}
    return ['open_tabs'=>$count,'last_closed_epoch'=>$last,'used_lease_expiry'=>$expired];
}
function vp3_phone_test_owner_number_v1(PDO $pdo,int $owner): array
{
    $q=$pdo->prepare('SELECT phone_e164,phone_revision FROM phone_operator_owner_preferences_v1 WHERE owner_user_id=?');$q->execute([$owner]);
    return $q->fetch(PDO::FETCH_ASSOC)?:['phone_e164'=>'','phone_revision'=>0];
}
function vp3_phone_test_save_v1(PDO $pdo,array $row,array $result,?string $state=null): void
{
    $pdo->prepare('UPDATE vp3_phone_test_runs_v1 SET result_json=?,state=? WHERE owner_user_id=? AND test_id=?')
        ->execute([json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$state??$row['state'],(int)$row['owner_user_id'],$row['test_id']]);
}
function vp3_phone_test_row_v1(PDO $pdo,int $owner,string $id,bool $lock=false): array
{
    vp3_phone_test_need_v1(preg_match('/\A[a-f0-9]{32}\z/D',$id)===1,'Invalid test.',422);
    $q=$pdo->prepare('SELECT * FROM vp3_phone_test_runs_v1 WHERE owner_user_id=? AND test_id=?'.($lock?vp3_phone_workspace_lock_v1($pdo):''));$q->execute([$owner,$id]);
    $row=$q->fetch(PDO::FETCH_ASSOC);vp3_phone_test_need_v1((bool)$row,'TEST MODE run unavailable.',404);return $row;
}
function vp3_phone_test_view_v1(PDO $pdo,array $row,int $now): array
{
    $result=json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR);$config=json_decode($row['config_json'],true,32,JSON_THROW_ON_ERROR);
    $recipient=$config['recipient']??null;
    if(is_array($recipient)&&isset($result['exchange_id'])){
        $q=$pdo->prepare('SELECT state FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?');
        $q->execute([(int)$row['owner_user_id'],$recipient['device_id'],$result['exchange_id']]);$response=$q->fetchColumn();
        if(is_string($response))$result['request_receipt']=$response;
    }
    if(is_array($recipient)&&isset($result['item_ref'])){
        $q=$pdo->prepare('SELECT seen_epoch,read_epoch FROM vp3_phone_agent_receipts_v1 WHERE owner_user_id=? AND device_id=? AND grant_id=? AND item_ref=?');
        $q->execute([(int)$row['owner_user_id'],$recipient['device_id'],$recipient['grant_id'],$result['item_ref']]);$receipt=$q->fetch(PDO::FETCH_ASSOC);
        if($receipt){$result['image_seen_epoch']=(int)$receipt['seen_epoch'];$result['image_opened_epoch']=(int)$receipt['read_epoch'];}
    }
    require_once __DIR__.'/phone-test-mode-notifications-v1.php';
    $result=vp3_phone_test_notification_view_v1($pdo,$row,$result);
    // Private request answers and provider credentials never enter the status projection.
    unset($result['model_text'],$result['provider_sid'],$result['voice_turns']);
    return ['test_id'=>$row['test_id'],'mode'=>'TEST MODE','state'=>$row['state'],'created_epoch'=>(int)$row['created_epoch'],
        'expires_epoch'=>(int)$row['expires_epoch'],'closed_epoch'=>(int)$row['closed_epoch'],'due_epoch'=>(int)$row['due_epoch'],
        'worker_epoch'=>(int)$row['worker_epoch'],'delay_seconds'=>30,'tabs'=>vp3_phone_test_tabs_v1($pdo,(int)$row['owner_user_id'],$now),
        'conversation_enabled'=>(bool)($config['conversation']??false),'request_enabled'=>(bool)$config['request'],'image_enabled'=>(bool)$config['image'],'result'=>$result];
}
function vp3_phone_test_arm_v1(PDO $pdo,array $user,array $input,int $now): array
{
    // The schema installer is also used by narrow Phone integrations. Load the
    // Chat principal runtime only when admitting an actual background test.
    require_once __DIR__.'/user-agent-system-v236.php';
    vp3_phone_test_need_v1(($input['confirmed']??null)===true&&($input['mode']??null)==='TEST MODE','Confirm one TEST MODE call to your saved admin number.',422);
    vp3_phone_test_need_v1(!array_key_exists('conversation',$input)||is_bool($input['conversation']),'Choose the test call mode.',422);
    $id=vp3_phone_information_id_v1($input['request_id']??null);$owner=(int)$user['id'];
    $aid=vp3_phone_workspace_id_v1($input['agent_id']??0,true);$number=vp3_phone_workspace_id_v1($input['number_id']??null);
    foreach(['request','image'] as $key)vp3_phone_test_need_v1(is_bool($input[$key]??null),'Choose the test steps.',422);
    $requestedConversation=vp3_phone_workspace_id_v1($input['conversation_id']??0,true);
    $scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid,'conversation_id'=>$requestedConversation]);$line=vp3_phone_workspace_number_v1($pdo,$scope,$number,true);
    $phone=vp3_phone_test_owner_number_v1($pdo,$owner);
    vp3_phone_test_need_v1($phone['phone_e164']!==''&&(int)$phone['phone_revision']===($input['phone_revision']??null),'Save and review your admin phone number first.');
    require_once __DIR__.'/phone-test-mode-native-v1.php';
    $recipient=($input['request']||$input['image'])?vp3_phone_test_recipient_v1($pdo,$user,$aid,(string)($input['device_id']??''),$now,$input['image'],$input['request']):null;
    $ctx=$requestedConversation?['conversation_id'=>$scope['conversation_id']]:vp3_agent_phone_shell_context_v1($pdo,$user,$aid,true);
    $config=['mode'=>'TEST MODE','agent_id'=>$aid,'conversation_id'=>$ctx['conversation_id'],'number_id'=>$number,
        'line_hash'=>hash('sha256',$line['phone_e164'].'|'.$line['provider_sid']),'phone_revision'=>(int)$phone['phone_revision'],
        'destination_hash'=>hash('sha256',$phone['phone_e164']),'owner_fingerprint'=>hash('sha256',$owner.':'.$user['password_hash']),
        'request'=>$input['request'],'image'=>$input['image'],'recipient'=>$recipient,'conversation'=>$input['conversation']??false];
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$config,$now):array{
        $pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo))->execute([$owner]);
        $q=$pdo->prepare('SELECT * FROM vp3_phone_test_runs_v1 WHERE test_id=?');$q->execute([$id]);$existing=$q->fetch(PDO::FETCH_ASSOC);
        if($existing){vp3_phone_test_need_v1((int)$existing['owner_user_id']===$owner&&json_decode($existing['config_json'],true)===$config,'The test request changed.');return vp3_phone_test_view_v1($pdo,$existing,$now);}
        $q=$pdo->prepare("SELECT COUNT(*) FROM vp3_phone_test_runs_v1 WHERE owner_user_id=? AND ((state IN ('waiting_tabs','countdown','running') AND expires_epoch>?) OR created_epoch>?)");$q->execute([$owner,$now,$now-120]);
        vp3_phone_test_need_v1((int)$q->fetchColumn()===0,'An active or recent TEST MODE run already exists. Cancel it or wait.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM vp3_phone_test_runs_v1 WHERE owner_user_id=? AND created_epoch>?');$q->execute([$owner,$now-86400]);
        vp3_phone_test_need_v1((int)$q->fetchColumn()<3,'Three TEST MODE runs have already been armed today.',429);
        $result=['call'=>'waiting','model'=>'waiting','request'=>$config['request']?'waiting':'off','image'=>$config['image']?'waiting':'off','conversation'=>$config['conversation']?'waiting':'off'];
        $pdo->prepare("INSERT INTO vp3_phone_test_runs_v1(test_id,owner_user_id,state,config_json,result_json,created_epoch,expires_epoch) VALUES(?,?,'waiting_tabs',?,?,?,?)")
            ->execute([$id,$owner,json_encode($config,JSON_THROW_ON_ERROR),json_encode($result,JSON_THROW_ON_ERROR),$now,$now+900]);
        return vp3_phone_test_view_v1($pdo,vp3_phone_test_row_v1($pdo,$owner,$id),$now);
    });
}

/** This entry point is called by the real CLI worker, never a browser API. */
function vp3_phone_test_tick_v1(PDO $pdo,?int $clock=null,array $adapters=[]): array
{
    if(PHP_SAPI!=='cli')throw new LogicException('TEST MODE runs only in the server worker.');
    if(!vp3_phone_test_ready_v1($pdo))return ['checked'=>0];$now=$clock??time();
    require_once __DIR__.'/phone-test-mode-native-v1.php';
    $q=$pdo->query("SELECT owner_user_id,test_id FROM vp3_phone_test_runs_v1 WHERE state IN ('waiting_tabs','countdown','running') ORDER BY created_epoch LIMIT 20");$runs=$q->fetchAll(PDO::FETCH_ASSOC);$checked=0;
    foreach($runs as $hint){$owner=(int)$hint['owner_user_id'];$id=$hint['test_id'];
        $row=vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$now):array{
            $pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo))->execute([$owner]);
            $row=vp3_phone_test_row_v1($pdo,$owner,$id,true);if(!in_array($row['state'],['waiting_tabs','countdown','running'],true))return [];
            if((int)$row['expires_epoch']<=$now){$pdo->prepare("UPDATE vp3_phone_test_runs_v1 SET state='expired' WHERE test_id=?")->execute([$id]);return [];}
            $tabs=vp3_phone_test_tabs_v1($pdo,$owner,$now);$close=(int)$row['closed_epoch'];$due=(int)$row['due_epoch'];
            if($row['state']!=='running'){
                if($tabs['open_tabs']){$close=0;$due=0;$state='waiting_tabs';}
                else{$close=max((int)$row['created_epoch'],$tabs['last_closed_epoch']);$due=$close+30;$state=$now>=$due?'running':'countdown';}
                $pdo->prepare('UPDATE vp3_phone_test_runs_v1 SET state=?,closed_epoch=?,due_epoch=?,worker_epoch=? WHERE test_id=?')->execute([$state,$close,$due,$now,$id]);
                if($state!=='running')return [];
            }else $pdo->prepare('UPDATE vp3_phone_test_runs_v1 SET worker_epoch=? WHERE test_id=?')->execute([$now,$id]);
            return vp3_phone_test_row_v1($pdo,$owner,$id);
        });
        $checked++;if(!$row)continue;
        try{vp3_phone_test_execute_v1($pdo,$row,$now,$adapters);}
        catch(Throwable $error){$fresh=vp3_phone_test_row_v1($pdo,$owner,$id);$r=json_decode($fresh['result_json'],true);$r['failure']='The recorded step could not be completed. Recheck permissions, route and worker status.';vp3_phone_test_save_v1($pdo,$fresh,$r,'failed');}
    }
    require_once __DIR__.'/phone-test-mode-conversation-v1.php';
    vp3_phone_test_conversation_tick_v1($pdo,$now,$adapters['conversation_model']??null);
    return ['checked'=>$checked];
}
