<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit;}
if($_SERVER['REQUEST_METHOD']!=='GET'||stripos(($_SERVER['HTTP_SEC_PURPOSE']??'').' '.($_SERVER['HTTP_PURPOSE']??''),'prefetch')!==false){http_response_code(204);exit;}
try{$to=ad_visit(db(),(int)current_user()['id'],(string)($_GET['p']??''),true);}
catch(Throwable){http_response_code(404);exit('Placement unavailable.');}
$_SESSION['vp3_ad_checkout_click']=(string)$_GET['p'];
header('Location: '.$to,true,302);
