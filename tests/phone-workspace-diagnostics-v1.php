<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/phone-workspace-diagnostics-v1.php';

$cases=[1054=>'missing_column',1146=>'missing_table',1205=>'storage_busy',1213=>'storage_busy',
    2006=>'storage_connection',1040=>'storage_connection',1142=>'storage_permission',1267=>'storage_collation',1064=>'storage_query'];
foreach($cases as $driver=>$expected){
    $error=new PDOException('PRIVATE_QUERY_AND_VALUE_CANARY');
    $error->errorInfo=['HY000',$driver,'PRIVATE_DRIVER_MESSAGE_CANARY'];
    $actual=vp3_phone_workspace_failure_v1($error);
    if($actual['failure']!==$expected||$actual['source']!==''||$actual['line']!==0
        ||str_contains(json_encode($actual),'PRIVATE_'))throw new RuntimeException('Phone fault metadata was not closed and private.');
}
foreach([new TypeError('PRIVATE_EXCEPTION_CANARY'),new RuntimeException('PRIVATE_EXCEPTION_CANARY')] as $error){
    $actual=vp3_phone_workspace_failure_v1($error);
    if($actual['failure']!==($error instanceof Error?'runtime_error':'unexpected_error')
        ||str_contains(json_encode($actual),'PRIVATE_'))throw new RuntimeException('Unexpected error leaked private text.');
}
echo "PHONE_WORKSPACE_DIAGNOSTICS=PASS (11 private fault classifications)\n";
