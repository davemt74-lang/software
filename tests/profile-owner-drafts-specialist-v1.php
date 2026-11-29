<?php
declare(strict_types=1);

$podsRoot=sys_get_temp_dir().'/vp3-profile-draft-specialist-'.bin2hex(random_bytes(8));
mkdir($podsRoot,0700,true);define('STONEFELLOW_ROOT',$podsRoot);
register_shutdown_function(static function()use($podsRoot):void{
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($podsRoot,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir($podsRoot);
});
require __DIR__.'/fixtures/profile-specialist-workspace-v1.php';
require_once __DIR__.'/../includes/subscription-schema.php';
require_once __DIR__.'/../includes/subscription-entitlements-v340.php';
require_once __DIR__.'/../includes/subscription-access.php';

$checks=0;$physical=0;
function pods_check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$checks).' '.$label.PHP_EOL;}
function pods_edit(array $changes):void{$state=vp3_specialist_management_state_v1(db(),pa3_owner());vp3_specialist_management_update_v1(db(),pa3_owner(),'profile',$state['revision'],$changes);}
function pods_input(int $cid):array{
    $view=pws_request('conversation',['public_conversation_id'=>$cid])['data'];
    return ['public_conversation_id'=>$cid,'turn_id'=>$view['current_turn']['turn_id'],'revision'=>$view['current_turn']['revision'],
        'source_revision'=>$view['source']['source_revision'],'prepare_request_id'=>bin2hex(random_bytes(16)),'instruction'=>'Prepare a short reviewed reply.'];
}
function pods_prepare(array $input,?callable $model=null):array{
    return pws_request('draft_prepare',$input,7,11,null,$model??static function($prompt,$dispatch,$scope,$wire,$runtime):array{
        if(!$dispatch())return ['ok'=>false];$GLOBALS['physical']++;
        pods_check(!db()->inTransaction(),'physical draft inference holds no SQL transaction');
        pods_check($runtime instanceof Vp3SpecialistRuntimeV1&&$runtime->specialist()==='profile','executor receives the sealed private Profile runtime');
        return ['ok'=>true,'answer'=>'{"body":"Here is the reviewed response."}'];
    })['data']['draft'];
}
function pods_install():void{
    $pdo=db();
    $pdo->exec('CREATE TABLE IF NOT EXISTS subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(100),name VARCHAR(100),description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS package_entitlements(package_id INTEGER,capability_key VARCHAR(100),is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key VARCHAR(100),is_enabled INTEGER,limit_value INTEGER,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)');
    foreach(['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table)$pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.'(id INTEGER PRIMARY KEY)');
    foreach(['subscription_packages','package_entitlements','user_subscriptions','user_entitlement_grants'] as $table)$pdo->exec('DELETE FROM '.$table);
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'profile-fixture','Profile fixture','Fixture',1000,0,0,0,1,1)");
    $pdo->exec("INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),(1,'profile_agent.access',1,NULL,NULL)");
    $pdo->exec("INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL)");
    vp3_specialist_management_ensure_schema_v1($pdo);pods_edit(['enabled'=>true]);
}
function pods_seed():array{
    $pdo=db();
    foreach(['agent_specialist_management_v1','agent_specialist_management_admin_v1','agent_specialist_management_jobs_v1'] as $table)if(table_exists($table))$pdo->exec('DELETE FROM '.$table);
    if(table_exists('settings'))$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'vp3_specialist_saved_v1_%'");
    $ids=pws_reset();pods_install();pws_claim($ids['primary']);$GLOBALS['physical']=0;return $ids;
}

// A pre-upgrade reservation must not acquire a new SM1 assignment on resume.
$ids=pws_reset();pws_claim($ids['primary']);$input=pods_input($ids['primary']);
$legacy=pods_prepare($input,static fn()=>['ok'=>false]);
pods_check($legacy['state']==='queued'&&$legacy['can_resume'],'wholly uninstalled management preserves native draft preparation');
pods_install();$blocked=pods_prepare($input,static function(){throw new RuntimeException('Unstamped assignment reached provider');});
pods_check($blocked['state']==='failed'&&$blocked['reason']==='specialist_superseded_assignment'&&!$blocked['can_resume']&&$blocked['can_regenerate'],'installation leaves old assignments terminal and offers only explicit fresh preparation');

$ids=pods_seed();$input=pods_input($ids['primary']);$before=pa4b_snapshot();pods_edit(['enabled'=>false]);
$view=pws_request('conversation',['public_conversation_id'=>$ids['primary']])['data'];
pods_check(!$view['assistance']['can_prepare']&&$view['assistance']['reason']==='specialist_user_disabled'&&$view['conversation']['can_manual_reply'],'disabled specialist is scoped assistance data and preserves manual owner reply');
$failed=pods_prepare($input,static function(){throw new RuntimeException('Disabled specialist dispatched');});
pods_check($failed['state']==='failed'&&$failed['reason']==='specialist_user_disabled'&&!$failed['can_resume']&&!$failed['can_regenerate']&&!$failed['attempted'],'new denied request is a durable terminal failure without provider work');
pods_check(pa4b_snapshot()===$before,'private specialist denial does not change public messages, attention or responder state');
pods_edit(['enabled'=>true]);$again=pods_prepare($input);
pods_check($again['state']==='failed'&&$again['reason']==='specialist_user_disabled'&&$again['can_regenerate']&&$physical===0,'re-enabling does not revive a denied request');
$next=pods_input($ids['primary']);$next['supersedes_request_id']=$input['prepare_request_id'];$ready=pods_prepare($next);
pods_check($ready['state']==='ready'&&$physical===1,'explicit new request is admitted under current specialist policy');
$row=vp3_profile_owner_draft_row_v1(db(),1,$next['prepare_request_id']);$proof=json_decode($row['source_json'],true);
pods_check(($proof['specialist_assignment']['id']??null)==='profile'&&($proof['specialist_receipt']['specialist_key']??null)==='profile'
    &&!isset($ready['source']['specialist_assignment'])&&!isset($ready['source']['specialist_receipt']),'original assignment and execution receipt persist privately without becoming UI source input');
pods_edit(['enabled'=>false]);pods_edit(['enabled'=>true]);$again=pods_prepare($next);
pods_check($again['state']==='failed'&&$again['reason']==='specialist_superseded_assignment'&&$again['text']===''&&$physical===1,'off/on invalidates a previously prepared draft without refreshing its assignment');
$send=['public_conversation_id'=>$ids['primary'],'turn_id'=>$next['turn_id'],'revision'=>$next['revision'],'operation'=>'reply',
    'request_id'=>bin2hex(random_bytes(16)),'prepare_request_id'=>$next['prepare_request_id'],'message'=>'Owner-written manual answer.'];
try{pws_request('conversation_action',$send);throw new RuntimeException('Superseded draft send accepted');}catch(RuntimeException $error){pods_check($error->getCode()===409,'stale prepared-draft controls cannot bypass the saved specialist fence');}
unset($send['prepare_request_id']);$send['request_id']=bin2hex(random_bytes(16));pods_edit(['enabled'=>false]);
$sent=pws_request('conversation_action',$send)['data'];pods_check((int)$sent['message_id']>0&&$physical===1,'manual owner reply remains authorized while private specialist is disabled');
pa3_age();$admitted=pa3_admit('Public native chat is still separate.',0,bin2hex(random_bytes(16)),0,'z');
pods_check((int)$admitted['conversation_id']>0,'private specialist preference does not block native public visitor admission');

$ids=pods_seed();$input=pods_input($ids['primary']);$queued=pods_prepare($input,static fn()=>['ok'=>false]);
$proofBefore=vp3_profile_owner_draft_row_v1(db(),1,$input['prepare_request_id'])['source_json'];pods_edit(['enabled'=>false]);pods_edit(['enabled'=>true]);
$terminal=pods_prepare($input);
pods_check($terminal['state']==='failed'&&$terminal['reason']==='specialist_superseded_assignment'&&!$terminal['can_resume']&&$physical===0,'reserved same-ID retry is fenced across disable and re-enable');
pods_check(vp3_profile_owner_draft_row_v1(db(),1,$input['prepare_request_id'])['source_json']===$proofBefore,'retry never replaces the originally saved assignment');

foreach(['before','after'] as $phase){
    $ids=pods_seed();$input=pods_input($ids['primary']);
    $failed=pods_prepare($input,static function($prompt,$dispatch)use($phase):array{
        if($phase==='after'&&$dispatch())$GLOBALS['physical']++;
        pods_edit(['enabled'=>false]);
        if($phase==='before'&&$dispatch())$GLOBALS['physical']++;
        return ['ok'=>true,'answer'=>'{"body":"MUST NOT BE STORED"}'];
    });
    pods_check($failed['state']==='failed'&&$failed['reason']==='specialist_user_disabled'&&$failed['text']===''&&!$failed['can_resume']
        &&$physical===($phase==='after'?1:0),'specialist revocation '.$phase.' physical dispatch withholds generated text and blocks replay');
}

// A fresh authorized regeneration may supersede an old in-flight assignment;
// its late result must not replace the new draft or its execution receipt.
$ids=pods_seed();$input=pods_input($ids['primary']);$replacement=null;
$old=pods_prepare($input,static function($prompt,$dispatch)use($input,&$replacement):array{
    if($dispatch())$GLOBALS['physical']++;
    pods_edit(['enabled'=>false]);pods_edit(['enabled'=>true]);
    $next=pods_input($input['public_conversation_id']);$next['supersedes_request_id']=$input['prepare_request_id'];
    $replacement=pods_prepare($next);
    return ['ok'=>true,'answer'=>'{"body":"OLD ASSIGNMENT MUST NOT REPLACE NEW RESULT"}'];
});
pods_check($old['state']==='stale'&&$replacement['state']==='ready'&&$physical===2,'late revoked execution cannot replace explicit preparation under the new assignment');
$latest=pws_request('draft_status',['public_conversation_id'=>$ids['primary'],'latest'=>1])['data']['draft'];
pods_check($latest===$replacement,'read-only latest recovery keeps the replacement result and receipt');

if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
    $ids=pods_seed();$input=pods_input($ids['primary']);
    $denied=pods_prepare($input,static function($prompt,$dispatch):array{
        $pdo=db();$cfg=$GLOBALS['pa3Config'];
        $second=new PDO($cfg['dsn'],$cfg['user']??null,$cfg['password']??null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
        try{
            $old=$pdo->query('SELECT revision FROM agent_specialist_management_v1 WHERE owner_user_id=1')->fetchColumn();
            $state=vp3_specialist_management_state_v1($second,pa3_owner());
            vp3_specialist_management_update_v1($second,pa3_owner(),'profile',$state['revision'],['enabled'=>false]);
            pods_check($pdo->query('SELECT revision FROM agent_specialist_management_v1 WHERE owner_user_id=1')->fetchColumn()===$old,'native queue fixture has a real stale repeatable-read specialist snapshot');
            if($dispatch())$GLOBALS['physical']++;
            return ['ok'=>true,'answer'=>'{"body":"Stale queue must not dispatch"}'];
        }finally{if($pdo->inTransaction())$pdo->rollBack();}
    });
    pods_check($denied['state']==='failed'&&$denied['reason']==='specialist_user_disabled'&&$physical===0,'dispatch inside an existing native transaction sees current specialist revocation');
}

foreach([null,1] as $target){
    $ids=pods_seed();db()->exec("UPDATE users SET role='admin' WHERE id=4");
    db()->exec("INSERT INTO role_permissions VALUES('admin','account.access'),('admin','chat.access'),('admin','users.manage')");
    $admin=profile_user_row(db(),4);$state=vp3_specialist_management_admin_state_v1(db(),$admin,$target);
    vp3_specialist_management_admin_update_v1(db(),$admin,$target,$state['revision'],'profile',false);
    $view=pws_request('conversation',['public_conversation_id'=>$ids['primary']])['data'];
    $expected=$target===null?'specialist_platform_disabled':'specialist_account_disabled';
    pods_check($view['assistance']['reason']===$expected&&!$view['assistance']['can_prepare']&&$view['conversation']['can_manual_reply'],'administrator restriction returns exact '.$expected.' without closing owner conversation');
}
$ids=pods_seed();$input=pods_input($ids['primary']);
db()->exec("UPDATE agent_specialist_management_meta_v1 SET meta_value='{}' WHERE meta_key='rollout'");
$view=pws_request('conversation',['public_conversation_id'=>$ids['primary']])['data'];$failed=pods_prepare($input);
pods_check($view['assistance']['reason']==='specialist_access_unavailable'&&$failed['state']==='failed'&&$failed['reason']==='specialist_access_unavailable'
    &&!$failed['can_resume']&&$physical===0,'partial management state fails closed as scoped data without provider inference');
echo 'PASS Profile draft specialist: '.$checks.' checks ('.db()->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
