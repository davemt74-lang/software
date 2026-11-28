<?php
declare(strict_types=1);
$root=sys_get_temp_dir().'/vp3-sm1-package-'.bin2hex(random_bytes(8));mkdir($root,0700);
putenv('VP3_SM1_TEST_ROOT='.$root);putenv('VP3_SM1_TEST_DSN=sqlite::memory:');
require __DIR__.'/fixtures/specialist-management-http-v1.php';
require dirname(__DIR__).'/includes/agent-specialist-package-v1.php';
require dirname(__DIR__).'/includes/agent-specialist-installer-v1.php';
$checks=0;
function pkg_check(bool $condition,string $label):void {if(!$condition)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;}
function pkg_reject(callable $fn,int $status,string $label):void {
    try{$fn();}catch(Throwable $error){pkg_check($error->getCode()===$status,$label.' '.$error->getMessage());return;}
    throw new RuntimeException('FAIL '.$label.' did not reject');
}
$admin=$pdo->query('SELECT * FROM users WHERE id=3')->fetch();
$user=$pdo->query('SELECT * FROM users WHERE id=1')->fetch();
$initial=vp3_specialist_package_policy_v1($pdo,1);
$eligible=array_filter($initial['eligible']);
function pkg_save(array $actor,int $id,?string $revision,mixed $slots,mixed $eligible):array {
    $pdo=db();$pdo->beginTransaction();
    try{$result=vp3_specialist_package_save_v1($pdo,$actor,$id,$revision,$slots,$eligible);$pdo->commit();return $result;}
    catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
}
try {
    pkg_check(vp3_specialist_install_complete_v1($pdo),'new-account installer is complete after explicit schema setup');
    pkg_check($initial['configured']&&$initial['slots']===5,'existing real package has a finite five-slot policy');
    $usageBefore=$pdo->query('SELECT * FROM ai_usage_ledger')->fetchAll();
    $periodBefore=$pdo->query('SELECT * FROM user_subscriptions')->fetchAll();
    $current=pkg_save($admin,1,$initial['revision'],'5',$eligible);
    pkg_check($current['revision']===$initial['revision'],'unchanged save retains queued-work policy epoch');
    $current=pkg_save($admin,1,$current['revision'],'2',$eligible);
    pkg_check($current['slots']===2&&$current['revision']!==$initial['revision'],'editing capacity changes policy identity');
    $metadata=json_decode($current['rows']['specialists.extra_slots']['metadata_json'],true);
    pkg_check(preg_match('/\A[a-f0-9]{64}\z/D',$metadata['specialist_policy_revision'])===1,'policy epoch is persisted on the canonical entitlement');
    pkg_reject(fn()=>pkg_save($admin,1,$initial['revision'],'7',$eligible),409,'stale package editor cannot overwrite newer limits');
    $changed=$eligible;unset($changed['specialist.gmail.access']);
    $next=pkg_save($admin,1,$current['revision'],'2',$changed);
    pkg_check(!$next['eligible']['specialist.gmail.access']&&$next['revision']!==$current['revision'],'eligibility change also replaces the policy epoch');
    $current=pkg_save($admin,1,$next['revision'],'5',$eligible);
    pkg_check($current['revision']!==$initial['revision'],'returning to original values cannot replay work from the original epoch');
    foreach(['','-1','1.5','10000','01','unlimited'] as $invalid)
        pkg_reject(fn()=>pkg_save($admin,1,$current['revision'],$invalid,$eligible),0,'invalid configured allowance rejected');
    pkg_reject(fn()=>pkg_save($admin,1,$current['revision'],'5',['permission.admin'=>true]),0,'specialist policy cannot grant security roles');
    pkg_reject(fn()=>pkg_save($admin,1,$current['revision'],'5',['specialist.gmail.access'=>'false']),0,'malformed eligibility cannot become truthy');
    pkg_reject(fn()=>pkg_save($user,1,$current['revision'],'9',$eligible),403,'member cannot update a package');
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=3');
    pkg_reject(fn()=>pkg_save($admin,1,$current['revision'],'9',$eligible),403,'cached administrator identity is rechecked against live user authority');
    $pdo->exec('UPDATE users SET is_active=1 WHERE id=3');
    $current=pkg_save($admin,1,$current['revision'],'0',[]);
    pkg_check($current['slots']===0&&!array_filter($current['eligible']),'zero is explicit no-extra capacity');
    $pdo->exec("INSERT INTO subscription_packages VALUES(2,'legacy','Legacy','Fixture',1000,0,0,0,1,1)");
    $legacy=vp3_specialist_package_policy_v1($pdo,2);
    $legacy=pkg_save($admin,2,$legacy['revision'],'',[]);
    pkg_check(!$legacy['configured']&&$legacy['rows']===[],'unrelated save of an old blank package preserves original access policy');
    $legacy=pkg_save($admin,2,$legacy['revision'],'0',[]);
    pkg_check($legacy['configured']&&$legacy['slots']===0,'explicit zero converts a legacy package to managed capacity');
    pkg_reject(fn()=>pkg_save($admin,2,$legacy['revision'],'',[]),0,'configured package cannot silently revert to legacy mode');
    pkg_check($pdo->query('SELECT * FROM ai_usage_ledger')->fetchAll()===$usageBefore,'package selections never reset recorded compute');
    pkg_check($pdo->query('SELECT * FROM user_subscriptions')->fetchAll()===$periodBefore,'package policy never extends billing periods or modifies subscriptions');
    pkg_check($pdo->query("SELECT COUNT(*) FROM package_entitlements WHERE capability_key LIKE 'permission.%'")->fetchColumn()===0,'no permission rows are written');
    $pdo->exec('DROP TABLE agent_specialist_management_v1');
    pkg_check(!vp3_specialist_install_complete_v1($pdo),'partial schema leaves Database Upgrade accessible for repair');
    echo 'PASS specialist package policy: '.$checks.' behavioral checks'.PHP_EOL;
} finally {rmdir($root);}
