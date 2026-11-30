<?php
declare(strict_types=1);
define('MUSIC_ANALYTICS_TEST_LIBRARY_ONLY',true);
require_once __DIR__.'/music-analytics-v1.php';
require_once dirname(__DIR__).'/includes/admin-music-summary-v1.php';

try{
    $pdo=db();$now=1795802400000;music_analytics_test_seed($now);
    $context=['now_ms'=>$now];$viewer=['id'=>91];
    $before=music_listening_test_snapshot();
    $result=vp3_admin_music_summary_v1($pdo,$viewer,$context);
    music_analytics_test_equal($result['state'],'ready','Authorized platform summary');
    $report=$result['report'];
    music_analytics_test_equal([$report['summary']['qualified_plays'],$report['summary']['starts'],$report['summary']['listening_ms'],$report['summary']['completed_plays']],[2,2,40000,2],'Native and connected-site audience playback, excluding previews and tests');
    music_analytics_test_equal([$report['channels']['native']['qualified_plays'],$report['channels']['provider']['qualified_plays']],[1,1],'Sources retain their measured identities');
    music_analytics_test_equal($report['filters']['limit'],5,'Workspace preview is bounded');
    music_analytics_test_equal($report['filters']['scope'],'platform','Platform report scope');
    music_analytics_test_equal(music_listening_test_snapshot(),$before,'Dashboard is read only');
    foreach(['PRIVATE','listener_hash','session_token','subscription_cipher','contact_email'] as $secret)
        music_analytics_test_equal(str_contains(json_encode($result,JSON_THROW_ON_ERROR),$secret),false,'No private detail: '.$secret);
    music_analytics_test_equal(vp3_admin_music_summary_v1(null,$viewer)['state'],'unavailable','Database outage is not a zero');
    music_analytics_test_equal(vp3_admin_music_summary_v1($pdo,['id'=>11,'role'=>'admin'],$context)['state'],'restricted','A supplied admin role does not bypass current permission');
    $pdo->exec("DELETE FROM role_permissions WHERE role='supervisor' AND permission_key='listening.view'");
    music_analytics_test_equal(vp3_admin_music_summary_v1($pdo,$viewer,$context)['state'],'restricted','Grant revocation is respected');
    $pdo->exec("INSERT INTO role_permissions VALUES ('supervisor','listening.view')");
    $pdo->exec('ALTER TABLE music_provider_sessions_v1 RENAME TO unavailable_provider');
    $partial=vp3_admin_music_summary_v1($pdo,$viewer,$context);
    music_analytics_test_equal($partial['state'],'ready','Available native source remains useful');
    music_analytics_test_equal($partial['report']['summary']['listening_ms'],20000,'Partial coverage is exact');
    music_analytics_test_equal($partial['report']['coverage']['missing_sources'],['provider'],'Missing provider remains explicit');
    $pdo->exec('ALTER TABLE music_listening_sessions_v1 RENAME TO unavailable_native');
    music_analytics_test_equal(vp3_admin_music_summary_v1($pdo,$viewer,$context)['state'],'unavailable','No measurement source does not become zero');
    foreach([0=>'0 s',40000=>'40 s',61000=>'1 min 1 s',3660000=>'1 h 1 min'] as $milliseconds=>$expected)
        music_analytics_test_equal(vp3_admin_music_duration_v1($milliseconds),$expected,'Readable accepted listening duration');
    echo 'ADMIN_MUSIC_SUMMARY_V1=PASS '.$GLOBALS['musicAnalyticsChecks'].' checks'.PHP_EOL;
}finally{
    if(db()->inTransaction())db()->rollBack();
    music_listening_test_clean_files(STONEFELLOW_ROOT);
}
