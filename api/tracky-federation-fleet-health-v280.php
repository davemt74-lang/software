<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
$user=current_user();$userId=(int)($user['id']??0);$pdo=db();
if($userId<1||!$pdo){http_response_code($userId<1?401:503);echo json_encode(['ok'=>false,'error'=>$userId<1?'Authentication required.':'Database unavailable.']);exit;}
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);echo json_encode(['ok'=>false,'error'=>'GET required.']);exit;}
try{echo json_encode(['ok'=>true,'federation_fleet_health'=>tracky_v280_ffh_report($pdo,$userId),'capability'=>tracky_v280_ffh_public_capability()],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
catch(Throwable $e){$status=in_array($e->getCode(),[401,403],true)?$e->getCode():503;http_response_code($status);echo json_encode(['ok'=>false,'error'=>$status===403?'Use an active owner account to view fleet diagnostics.':'Fleet diagnostics are unavailable. Try again.'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
