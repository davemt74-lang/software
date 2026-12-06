<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/ad-partnerships.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit;}
$owner=(int)current_user()['id'];
if(isset($_GET['p']))$r=ad_row(db(),"SELECT d.clip FROM vp3_ad_placements p JOIN vp3_ad_deals d ON d.id=p.deal WHERE p.id=? AND p.shopper=? AND d.status='accepted' AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=p.campaign)",[(string)$_GET['p'],$owner]);
else $r=ad_row(db(),'SELECT clip FROM vp3_ad_deals WHERE id=? AND (brand=? OR artist=?)',[(string)($_GET['deal']??''),$owner,$owner]);
if(!$r){http_response_code(404);exit;}
$size=strlen($r['clip']);
$range=music_media_range($_SERVER['HTTP_RANGE']??'',$size);
if(!$range){http_response_code(416);header("Content-Range: bytes */$size");exit;}
[$start,$end,$code]=$range;http_response_code($code);header('Content-Type: audio/mpeg');header('Accept-Ranges: bytes');
if($code===206)header("Content-Range: bytes $start-$end/$size");
header('Content-Length: '.($end-$start+1));
if($_SERVER['REQUEST_METHOD']!=='HEAD')echo substr($r['clip'],$start,$end-$start+1);
