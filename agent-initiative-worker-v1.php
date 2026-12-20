<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc!==2||!preg_match('/\A[a-f0-9]{64}\z/D',$argv[1]))exit(2);
require __DIR__.'/includes/bootstrap.php';
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
require_once __DIR__.'/includes/agent-initiative-runtime-v1.php';
require_once __DIR__.'/includes/agent-initiative-wake-v1.php';

$pdo=db();
if(!$pdo)exit(3);
if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('initiative_work');
$outcome=vp3_initiative_wake_consume_v1($pdo,$argv[1]);
exit(in_array($outcome,['failed','invalid'],true)?1:0);
