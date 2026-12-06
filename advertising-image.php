<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
$key=(string)($_GET['creative']??'');$row=vp3_ad_live(db(),$key,true);
if(!$row&&preg_match('/\Aad-([a-f0-9]{32})-([1-9][0-9]*)\z/D',$key,$m)&&vp3_participant_scope_v1()===null){
    $q=db()->prepare('SELECT mime,artwork FROM vp3_ad_campaigns_v1 WHERE id=? AND revision=? AND owner_user_id=?');
    $q->execute([$m[1],$m[2],(int)current_user()['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
}
if(!$row){http_response_code(404);exit;}
header('Content-Type: '.$row['mime']);header('Content-Length: '.strlen($row['artwork']));echo $row['artwork'];
