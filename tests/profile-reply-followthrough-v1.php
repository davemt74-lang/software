<?php
declare(strict_types=1);

require_once __DIR__.'/fixtures/profile-specialist-workspace-v1.php';
require_once __DIR__.'/fixtures/profile-reply-followthrough-data-v1.php';

$checks=0;
function prf_check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$GLOBALS['checks']).' '.$label.PHP_EOL;}
function prf_reject(callable $run,int $status,string $label): void
{
    try{$run();}catch(Throwable $error){prf_check(($error->httpStatus??$error->status??(int)$error->getCode())===$status,$label);return;}
    throw new RuntimeException('FAIL '.$label.' unexpectedly accepted');
}
function prf_seed(): array{pws_reset();return profile_reply_followthrough_fixture_v1(db());}
function prf_item(array $case,?int $now=null): ?array{return vp3_profile_reply_followthrough_item_v1(db(),1,$case['message_id'],$case['cid'],$now);}
function prf_input(array $case,string $operation='reviewed',?int $at=null): array
{
    $item=prf_item($case);if(!$item)throw new RuntimeException('Fixture current review is unavailable.');
    return ['public_conversation_id'=>$case['cid'],'reply_message_id'=>$case['message_id'],'operation'=>$operation,'revision'=>$item['revision'],
        'source_revision'=>$item['source_revision'],'request_id'=>bin2hex(random_bytes(16))]+($operation==='review_later'?['review_at_ms'=>$at??vp3_profile_reply_followthrough_now_v1()+120000]:[]);
}
function prf_request(array $input,?callable $guard=null,string $method='POST'): array
{
    pa3_login(1);$user=pa3_owner();
    return vp3_profile_workspace_request_v1(db(),$user,$method,['action'=>'reply_followthrough_action','chat_agent_id'=>7,'chat_conversation_id'=>11]+$input,vp3_catch_up_page_binding_v1($user),$guard)['data'];
}
function prf_ledger(): array
{
    $out=[];foreach(['profile_agent_messages','profile_visitor_reply_events_v1','profile_visitor_reply_tokens_v1','profile_visitor_reply_subscriptions_v1','profile_visitor_reply_grants_v1'] as $table)$out[$table]=db()->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
    return $out;
}

$seed=prf_seed();$pdo=db();
prf_check(vp3_profile_reply_followthrough_ready_v1($pdo),'additive schema is ready');
vp3_profile_reply_followthrough_install_v1($pdo);
$pdo->beginTransaction();try{prf_reject(fn()=>vp3_profile_reply_followthrough_install_v1($pdo),0,'installation rejects an active application transaction');}finally{$pdo->rollBack();}
$snapshot=prf_ledger();$mail=$GLOBALS['vrMail'];$queryCount=0;
$pdo->beforeSql=static function(string $sql)use(&$queryCount):void{if(!preg_match('/\A\s*(SELECT|SHOW|PRAGMA)\b/i',$sql))throw new RuntimeException('Read attempted a write');$queryCount++;};
$list=vp3_profile_reply_followthrough_list_v1($pdo,1);$pdo->beforeSql=null;
prf_check($list['ready']&&count($list['items'])===2&&!$list['truncated']&&$queryCount>20,'global read derives two current findings without writes');
prf_check(array_column($list['items'],'reason')===['notification_failed','notification_unconfirmed'],'failure and unconfirmed sending retain distinct reasons');
prf_check(prf_item($seed['sent'])['eligible']===false&&prf_item($seed['no_consent'])['can_review']&&prf_item($seed['viewed'])['eligible']===false,'unviewed, no-consent and viewed replies are not automatic attention');
prf_check(prf_item($seed['obsolete'])===null,'a real later canonical visitor message retires an earlier reply finding');
$failed=prf_item($seed['failed']);$later=prf_item($seed['failed'],vp3_profile_reply_followthrough_now_v1()+3600000);
prf_check($failed['source_revision']===$later['source_revision'],'observation clock alone never changes a source revision');
prf_check($failed['crm_contact']===['id'=>$seed['failed']['crm_contact_id'],'label'=>'Open CRM contact','url'=>'/contacts.php?edit_cloud='.$seed['failed']['crm_contact_id']],'current owner-verified CRM link opens its readable exact contact');
$public=json_encode($list,JSON_THROW_ON_ERROR);
prf_check(!str_contains($public,'@example.test')&&!str_contains($public,'email_hash')&&!str_contains($public,'binding_hash')&&!str_contains($public,'token')&&!str_contains($public,'Soul'),'public projection excludes recipient, token and private source material');
prf_check(prf_ledger()===$snapshot&&$GLOBALS['vrMail']===$mail,'discovery leaves public messages, delivery, subscriptions and mail untouched');
$thread=pws_request('conversation',['public_conversation_id'=>$seed['failed']['cid']])['data'];
prf_check($thread['reply_followthrough']['items'][0]===$failed&&$thread['conversation']['can_manual_reply'],'actual workspace carries review alongside canonical manual controls');
$read=pws_request('reply_followthrough',['public_conversation_id'=>$seed['failed']['cid'],'reply_message_id'=>$seed['failed']['message_id']])['data'];
prf_check($read['item']===$failed&&count($read['reply_followthrough']['items'])===1,'exact GET recovers the same source and saved disposition');
prf_reject(fn()=>pws_request('reply_followthrough',['public_conversation_id'=>999999,'reply_message_id'=>$seed['failed']['message_id']]),404,'exact GET requires the owned target conversation');
prf_check(vp3_profile_reply_followthrough_item_v1($pdo,4,$seed['failed']['message_id'])===null&&vp3_profile_reply_followthrough_list_v1($pdo,4)['items']===[],'another authorized owner cannot discover or read this reply finding');
$wrongConversation=prf_input($seed['failed']);$wrongConversation['public_conversation_id']=$seed['sent']['cid'];
prf_reject(fn()=>prf_request($wrongConversation),409,'a valid message cannot be rebound to another owned conversation');
$foreignInput=prf_input($seed['failed']);pa3_login(4);$foreign=profile_user_row($pdo,4);
prf_reject(fn()=>vp3_profile_workspace_request_v1($pdo,$foreign,'POST',['action'=>'reply_followthrough_action','chat_agent_id'=>9,'chat_conversation_id'=>13]+$foreignInput,vp3_catch_up_page_binding_v1($foreign)),404,'another private owner cannot mutate the exact foreign review');
pa3_login(1);

$input=prf_input($seed['failed']);$result=prf_request($input);$duplicate=prf_request($input);
prf_check($result['operation']==='reviewed'&&$result['request_id']===$input['request_id']&&!$result['duplicate']&&$result['item']['state']==='reviewed'&&!$result['item']['eligible'],'review acknowledgement saves only exact private disposition');
prf_check($duplicate['duplicate']&&$duplicate['item']===$result['item']&&(int)$pdo->query('SELECT COUNT(*) FROM profile_reply_followthrough_operations_v1')->fetchColumn()===1,'same request recovers one durable review operation');
prf_check(count(vp3_profile_reply_followthrough_list_v1($pdo,1)['items'])===1,'reviewed finding is quiet globally while its thread retains disposition');
prf_reject(fn()=>prf_request(array_replace($input,['operation'=>'reopen'])),409,'reused request cannot change its operation');
prf_reject(fn()=>prf_request(array_replace($input,['request_id'=>bin2hex(random_bytes(16))])),409,'stale source revision cannot overwrite a newer disposition');
prf_reject(fn()=>prf_request(array_replace($input,['recipient_email'=>'forged@example.test'])),422,'review endpoint accepts no recipient or sending parameters');
prf_reject(fn()=>prf_request($input,null,'GET'),405,'review writes require POST');
$reopen=prf_request(prf_input($seed['failed'],'reopen'));
prf_check($reopen['item']['state']==='pending'&&$reopen['item']['eligible']&&$reopen['item']['revision']===2,'explicit reopen uses current proof and advances state once');
$snapshot=prf_ledger();$mail=$GLOBALS['vrMail'];$draftSource=pws_request('conversation',['public_conversation_id'=>$seed['failed']['cid']])['data']['source']['source_revision'];
$future=vp3_profile_reply_followthrough_now_v1()+120000;$schedule=prf_request(prf_input($seed['failed'],'review_later',$future));
prf_check($schedule['item']['state']==='later'&&!$schedule['item']['eligible']&&$schedule['item']['review_at_ms']===$future,'owner-selected later review stays quiet before its due time');
$before=prf_item($seed['failed'],$future-1);$due=prf_item($seed['failed'],$future);$again=prf_item($seed['failed'],$future+1000000);
prf_check(!$before['eligible']&&$due['eligible']&&$due['reason']==='owner_review_due'&&$due['source_revision']!==$before['source_revision']&&$due['source_revision']===$again['source_revision'],'due boundary changes source once without periodic churn or a delivery write');
prf_check(prf_ledger()===$snapshot&&$GLOBALS['vrMail']===$mail,'review scheduling never retries failed or unconfirmed mail');
prf_check(pws_request('conversation',['public_conversation_id'=>$seed['failed']['cid']])['data']['source']['source_revision']===$draftSource,'private review state cannot invalidate canonical prepared-reply source');
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_viewed');
prf_check(prf_item($seed['failed'],$future)['reason']==='owner_review_due','view acknowledgement does not erase an explicit owner review');
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_opt_out');
prf_check(prf_item($seed['failed'],$future)['eligible']&&prf_item($seed['failed'])['state']==='later','visitor opt-out does not erase an internal owner reminder');
$noConsent=prf_request(prf_input($seed['no_consent'],'review_later'));
prf_check($noConsent['item']['state']==='later'&&$noConsent['item']['evidence']['notification_status']==='none','a canonical reply without any subscription supports explicit private later review');
prf_reject(fn()=>prf_request(prf_input($seed['sent'],'review_later',vp3_profile_reply_followthrough_now_v1()+500)),422,'too-soon review time is rejected');
prf_reject(fn()=>prf_request(prf_input($seed['sent'],'review_later',vp3_profile_reply_followthrough_now_v1()+31*86400000)),422,'review time beyond thirty days is rejected');

$seed=prf_seed();$input=prf_input($seed['failed']);
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_opt_out');
prf_check(!prf_item($seed['failed'])['eligible']&&prf_item($seed['failed'])['can_review'],'opt-out clears automatic attention while keeping internal review available');
prf_reject(fn()=>prf_request($input),409,'recipient consent change fences a stale automatic finding action');
$freshInput=prf_input($seed['failed'],'review_later');$fresh=prf_request($freshInput);
prf_check($fresh['item']['state']==='later','fresh owner action can explicitly review after notification opt-out');
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_new_owner');
prf_check(prf_item($seed['failed'])===null,'new canonical owner message suppresses the earlier explicit review');
$replayed=prf_request($freshInput);
prf_check($replayed['duplicate']&&$replayed['item']===null,'lost acknowledgement recovers the exact operation after newer work without resurrecting its finding');

$seed=prf_seed();$input=prf_input($seed['uncertain']);
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_resolve','uncertain');
prf_check(prf_item($seed['uncertain'])===null,'resolution quietly retires the exact reply finding');
prf_reject(fn()=>prf_request($input),409,'a stale unresolved page cannot review a now-resolved source');
$seed=prf_seed();$input=prf_input($seed['failed']);
profile_reply_followthrough_fixture_control_v1($pdo,$seed,'rpf_viewed');
prf_check(!prf_item($seed['failed'])['eligible']&&prf_item($seed['failed'])['evidence']['viewed_at_ms']!==null,'view acknowledgement suppresses automatic failure without inventing sending success');
prf_reject(fn()=>prf_request($input),409,'a viewed evidence change fences previously rendered review controls');
$seed=prf_seed();$snapshot=prf_ledger();$input=prf_input($seed['failed']);$guardCalls=0;
prf_reject(fn()=>prf_request($input,static function()use(&$guardCalls):array{$guardCalls++;return $guardCalls>=3?profile_user_row(db(),4):pa3_owner();}),403,'a changed account at final commit guard rolls back the review');
prf_check((int)$pdo->query('SELECT COUNT(*) FROM profile_reply_followthrough_operations_v1')->fetchColumn()===0&&prf_item($seed['failed'])['revision']===0&&prf_ledger()===$snapshot,'failed session guard leaves no disposition, receipt or public mutation');
$guardCalls=0;
prf_reject(fn()=>prf_request($input,static function()use(&$guardCalls):array{
    if(++$guardCalls===3)db()->exec("UPDATE profile_visitor_reply_subscriptions_v1 SET status='stopped',revision=revision+1 WHERE conversation_id=".(int)$GLOBALS['seed']['failed']['cid']);
    return pa3_owner();
}),409,'final exact facts check rejects consent changed during the action');
prf_check(prf_item($seed['failed'])['revision']===0&&prf_item($seed['failed'])['eligible'],'source change and review mutation roll back together');
$guardCalls=0;
prf_reject(fn()=>prf_request($input,static function()use(&$guardCalls):array{
    if(++$guardCalls===3)db()->exec("DELETE FROM role_permissions WHERE role='member' AND permission_key='profile_chat.access'");
    return pa3_owner();
}),403,'permission revocation at final guard prevents commit');
$pdo->beginTransaction();try{prf_reject(fn()=>prf_request($input),409,'existing application snapshots cannot authorize a review mutation');}finally{$pdo->rollBack();}

if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
    $seed=prf_seed();$input=prf_input($seed['failed']);$guardCalls=0;$cfg=$GLOBALS['pa3Config'];
    $second=new PDO($cfg['dsn'],$cfg['user']??null,$cfg['password']??null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    try{
        prf_reject(fn()=>prf_request($input,static function()use(&$guardCalls,$second):array{
            if(++$guardCalls===3)$second->exec("DELETE FROM role_permissions WHERE role='member' AND permission_key='profile_chat.access'");
            return pa3_owner();
        }),403,'separate native connection revocation rejects the in-flight review');
        prf_check((int)$pdo->query('SELECT COUNT(*) FROM profile_reply_followthrough_operations_v1')->fetchColumn()===0
            &&(int)$pdo->query('SELECT COUNT(*) FROM profile_reply_followthrough_v1')->fetchColumn()===0,
            'concurrent committed permission revocation is seen before disposition and receipt commit');
    }finally{$second->exec("INSERT IGNORE INTO role_permissions(role,permission_key) VALUES('member','profile_chat.access')");}
    $attempts=0;
    try{
        $current=vp3_profile_visitor_replies_atomic_v1($pdo,static function()use($pdo,$second,&$attempts):int{
            $attempts++;
            $sql="SELECT COUNT(*) FROM role_permissions WHERE role='member' AND permission_key='profile_chat.access'";
            $before=(int)$pdo->query($sql)->fetchColumn();
            if($before!==1)throw new RuntimeException('Native isolation fixture needs its initial permission.');
            if($attempts===1){$error=new PDOException('Simulated database-only serialization retry.',40001);$error->errorInfo=['40001',1213,'fixture retry'];throw $error;}
            $second->exec("DELETE FROM role_permissions WHERE role='member' AND permission_key='profile_chat.access'");
            return(int)$pdo->query($sql)->fetchColumn();
        },true);
        prf_check($attempts===2&&$current===0,'retried native review transaction retains current-read isolation for committed permission changes');
    }finally{$second->exec("INSERT IGNORE INTO role_permissions(role,permission_key) VALUES('member','profile_chat.access')");}
}

$seed=prf_seed();$row=$seed['failed'];$baseline=prf_item($row);$snapshot=prf_ledger();
$pdo->beginTransaction();
try{
    $pdo->prepare('UPDATE profile_agent_messages SET message=? WHERE id=?')->execute(['Edited after canonical commit',$row['message_id']]);
    prf_check(prf_item($row)===null,'changed exact owner-message proof cannot create a review source');
}finally{$pdo->rollBack();}
$pdo->beginTransaction();
try{
    $pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET failed_at_ms=? WHERE reply_message_id=?')->execute([vp3_profile_reply_followthrough_now_v1()+3600000,$row['message_id']]);
    prf_check(prf_item($row)===null,'future failure timestamps cannot become current findings');
}finally{$pdo->rollBack();}
$pdo->beginTransaction();
try{
    $pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET sending_at_ms=? WHERE reply_message_id=?')->execute([vp3_profile_reply_followthrough_now_v1()+3600000,$seed['uncertain']['message_id']]);
    prf_check(prf_item($seed['uncertain'])===null,'future send claims cannot create an unconfirmed-outcome finding');
}finally{$pdo->rollBack();}
$pdo->beginTransaction();
try{
    $pdo->prepare('UPDATE profile_visitor_reply_crm_links_v1 SET contact_id=? WHERE owner_user_id=1 AND conversation_id=?')->execute([$seed['uncertain']['crm_contact_id'],$row['cid']]);
    prf_check(prf_item($row)['crm_contact']===null,'an unrelated CRM contact is never inherited through a changed association');
}finally{$pdo->rollBack();}
$pdo->beginTransaction();
try{
    $pdo->prepare("UPDATE crm_contacts SET status='archived' WHERE id=?")->execute([$row['crm_contact_id']]);
    prf_check(prf_item($row)['crm_contact']===null,'archived contacts have no link to an unreadable edit target');
}finally{$pdo->rollBack();}
$pdo->beginTransaction();
try{
    $pdo->exec("UPDATE users SET password_hash='changed-visitor-password' WHERE id=2");
    prf_check(prf_item($seed['uncertain'])===null&&prf_item($seed['no_consent'])===null,'changed authenticated visitor identity invalidates original native accepted proof');
}finally{$pdo->rollBack();}
$pdo->beginTransaction();
try{
    $pdo->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=1');
    $private=prf_item($row);prf_check($private!==null&&!$private['eligible']&&$private['can_review'],'private Profile stops automatic delivery attention while preserving native owner review');
}finally{$pdo->rollBack();}
$pdo->beginTransaction();
try{
    $pdo->exec("DELETE FROM role_permissions WHERE role='member' AND permission_key='account.access'");
    prf_reject(fn()=>prf_item($row),403,'direct source reads recheck the owner account permission');
}finally{$pdo->rollBack();}
$pdo->failSql='FROM profile_visitor_reply_events_v1 WHERE';
try{
    $outage=pws_request('conversation',['public_conversation_id'=>$row['cid']])['data'];
    prf_check(!$outage['reply_followthrough']['ready']&&$outage['reply_followthrough']['items']===[]&&$outage['conversation']['can_manual_reply'],'optional review evidence outage preserves conversation and manual reply controls');
}finally{$pdo->failSql='';}
prf_check(prf_ledger()===$snapshot,'source validation and failed optional reads leave canonical evidence unchanged');

$pdo->exec('DROP TABLE profile_reply_followthrough_operations_v1');$pdo->exec('DROP TABLE profile_reply_followthrough_v1');
$unconfigured=pws_request('conversation',['public_conversation_id'=>$row['cid']])['data'];
prf_check(!$unconfigured['reply_followthrough']['ready']&&$unconfigured['reply_followthrough']['items']===[]&&!table_exists('profile_reply_followthrough_v1'),'pre-upgrade ordinary reads never install schema and keep the conversation available');
prf_reject(fn()=>prf_request($input),503,'review writes fail clearly until the additive upgrade is installed');
vp3_profile_reply_followthrough_install_v1($pdo);
echo 'PASS Profile reply follow-through: '.$checks.' checks ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
