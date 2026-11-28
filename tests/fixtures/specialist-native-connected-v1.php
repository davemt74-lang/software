<?php
declare(strict_types=1);
require __DIR__.'/specialist-runtime-v1.php';
require_once dirname(__DIR__,2).'/includes/connected-sites-reports-v1.php';
vp3_specialist_management_ensure_schema_v1($pdo);
$user=sr_user();
sr_edit('connected-sites',['enabled'=>false]);
$siteCalls=0;$transport=static function()use(&$siteCalls):array{$siteCalls++;return [];};
sr_reject(fn()=>vp3_connected_sites_scan_v1($pdo,$user,transport:$transport),'disabled native Connected Sites tickets scan stops before source access');
sr_reject(fn()=>vp3_connected_sites_sales_scan_v1($pdo,$user,'fixture',['id'=>1],'fixture',0,new DateTimeImmutable(),$transport,null),
    'disabled native Connected Sites sales scan stops before source access');
sr_check($siteCalls===0,'disabled Connected Sites scans perform no external requests');
sr_edit('connected-sites',['enabled'=>true,'activity_mode'=>'on_request']);
sr_reject(fn()=>vp3_connected_sites_scan_v1($pdo,$user,transport:$transport),'native Connected Sites periodic scans require proactive activity');
sr_edit('connected-sites',['activity_mode'=>'proactive']);
sr_check(vp3_connected_sites_scan_v1($pdo,$user,transport:$transport)['state']==='upgrade_required'&&$siteCalls===0,
    'management availability does not bypass the native Connected Sites schema requirement');
echo 'SPECIALIST_NATIVE_CONNECTED_V1=PASS ('.$GLOBALS['runtimeChecks'].' cases)'.PHP_EOL;
