<?php
declare(strict_types=1);

/** Real independent connections; destructively resets only vp3_music_test. */
$dsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($dsn===''){echo "MUSIC_CATALOG_REVIEW_AUTHORITY_MYSQL_V1=SKIP no native database configured\n";exit(0);}
if(!str_starts_with($dsn,'mysql:')||getenv('MUSIC_CATALOG_REVIEW_RESET_TEST_DB')!=='1')throw new RuntimeException('Authorize the isolated vp3_music_test reset.');
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-catalog-authority-native-'.bin2hex(random_bytes(8)));
require __DIR__.'/fixtures/music-catalog-review-authority-v1.php';
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{
    if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;
});
$pdo=catalog_authority_connection($dsn);catalog_authority_reset($pdo);$seed=catalog_authority_seed($pdo);$peer=catalog_authority_connection($dsn);
$user=current_user();
try{
    $driverVersion=$pdo->query('SELECT VERSION()')->fetchColumn();
    $defaultIsolation=catalog_authority_isolation($pdo);
    catalog_authority_check(!(bool)$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),'native prepare mode is enabled independent of PHP boolean/integer representation');
    $nativePrepare=false;
    try{$pdo->prepare('SELECT id FROM catalog_authority_missing_prepare_probe_v1');}
    catch(PDOException $error){$nativePrepare=(string)$error->getCode()==='42S02';}
    catalog_authority_check($nativePrepare,'the server resolves an intentionally absent table during prepare, before any execute');
    catalog_authority_check(strtoupper($defaultIsolation)==='REPEATABLE-READ','native starting isolation is the ordinary repeatable-read default');
    catalog_authority_check($pdo->query('SELECT CONNECTION_ID()')->fetchColumn()!==$peer->query('SELECT CONNECTION_ID()')->fetchColumn(),'revocation uses an independent actual native connection');
    $cases=[
        'account permission'=>["DELETE FROM role_permissions WHERE role='artist' AND permission_key='account.access'","INSERT INTO role_permissions VALUES('artist','account.access')"],
        'plugin installation'=>["UPDATE user_plugin_installations SET status='disabled' WHERE user_id=11 AND plugin_key='music_workspace'","UPDATE user_plugin_installations SET status='enabled' WHERE user_id=11 AND plugin_key='music_workspace'"],
        'package entitlement'=>["UPDATE package_entitlements SET is_enabled=0 WHERE package_id=1 AND capability_key='music_workspace.access'","UPDATE package_entitlements SET is_enabled=1 WHERE package_id=1 AND capability_key='music_workspace.access'"],
        'subscription'=>["UPDATE user_subscriptions SET status='cancelled' WHERE id=1","UPDATE user_subscriptions SET status='active' WHERE id=1"],
        'explicit role'=>["DELETE FROM user_account_types WHERE user_id=11 AND role='artist'","INSERT INTO user_account_types VALUES(11,'artist','2026-01-01 00:00:00')"],
        'direct entitlement'=>["UPDATE user_entitlement_grants SET status='revoked' WHERE id=1","UPDATE user_entitlement_grants SET status='active' WHERE id=1"],
    ];
    foreach($cases as $label=>[$revoke,$restore]){
        if($label==='explicit role'){
            $pdo->exec("UPDATE users SET role='fan' WHERE id=11");$pdo->exec("INSERT INTO user_account_types VALUES(11,'artist','2026-01-01 00:00:00')");
        }
        if($label==='direct entitlement'){
            $pdo->exec('UPDATE package_entitlements SET is_enabled=0');
            $pdo->exec("INSERT INTO user_entitlement_grants VALUES(1,11,'music_workspace.access','active',1,'2020-01-01 00:00:00',NULL,NULL)");
        }
        $current=music_song_metadata_v1_get($pdo,1,$seed['shared_catalog_ids'][0],$user);$seed['source_credit']=$current['metadata']['writers'][0];
        $preview=music_catalog_review_preview_v1($pdo,$user,1,catalog_authority_request($seed,'Independent '.$label.' target'));
        catalog_authority_check($preview['plan']['can_commit'],'native '.$label.' test begins with an explicitly reviewed valid plan');
        $before=catalog_authority_snapshot($pdo);$writes=0;$fired=false;$committed=false;$sawUncommitted=false;
        $GLOBALS['catalogAuthorityObserver']=static function(string $phase,string $sql,array $args)use($pdo,$peer,$revoke,&$writes,&$fired,&$committed,&$sawUncommitted,$before):void{
            if($phase!=='after'||!str_starts_with($sql,'UPDATE music_recordings_v1 SET ')||$fired)return;
            if(++$writes!==3)return;$fired=true;
            $sawUncommitted=$pdo->inTransaction()
                &&(int)$pdo->query('SELECT COUNT(*) FROM music_parties_v1')->fetchColumn()===count($before['music_parties_v1'])+1
                &&(int)$pdo->query('SELECT COUNT(*) FROM music_work_revisions_v1')->fetchColumn()===count($before['music_work_revisions_v1'])+1;
            $peer->beginTransaction();$peer->exec($revoke);$peer->commit();$committed=!$peer->inTransaction();
        };
        try{$status=catalog_authority_status(fn()=>music_catalog_review_commit_v1($pdo,$user,1,$preview['plan']['id'],$preview['plan']['plan_hash']));}
        finally{unset($GLOBALS['catalogAuthorityObserver']);}
        catalog_authority_check($fired&&$committed&&$sawUncommitted,'native '.$label.' change independently commits after real party/work/recording mutations');
        catalog_authority_check($status===403,'native '.$label.' withdrawal is denied at the current authority boundary (status '.$status.')');
        catalog_authority_check(!$pdo->inTransaction()&&catalog_authority_snapshot($pdo)===$before,'native '.$label.' denial rolls back every new party, work/recording snapshot and receipt');
        $peer->exec($restore);
        catalog_authority_check(catalog_authority_isolation($pdo)===$defaultIsolation,'native '.$label.' operation does not change the connection default isolation');
        if($label==='explicit role'){$pdo->exec("DELETE FROM user_account_types WHERE user_id=11");$pdo->exec("UPDATE users SET role='artist' WHERE id=11");}
        if($label==='direct entitlement'){$pdo->exec('DELETE FROM user_entitlement_grants');$pdo->exec('UPDATE package_entitlements SET is_enabled=1');}
    }
    echo 'MUSIC_CATALOG_REVIEW_AUTHORITY_MYSQL_V1='.(empty($GLOBALS['catalogAuthorityFailures'])?'PASS ':'FAIL ').($GLOBALS['catalogAuthorityChecks']??0).' checks; '.count($GLOBALS['catalogAuthorityFailures']??[]).' failures; engine '.$driverVersion.PHP_EOL;
}finally{unset($GLOBALS['catalogAuthorityObserver']);if($peer->inTransaction())$peer->rollBack();catalog_authority_reset($pdo);catalog_authority_cleanup();}
