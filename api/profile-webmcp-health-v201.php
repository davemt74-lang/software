<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/profile-webmcp-v100.php';
require_once dirname(__DIR__).'/includes/profile-webmcp-tool-router-v191.php';
require_once dirname(__DIR__).'/includes/profile-webmcp-actions-v150.php';
require_once dirname(__DIR__).'/includes/profile-webmcp-external-v120.php';
require_once dirname(__DIR__).'/includes/profile-webmcp-continuity-v194.php';
require_once dirname(__DIR__).'/includes/profile-webmcp-continuity-v195.php';
require_once dirname(__DIR__).'/includes/profile-webmcp-owner-health-v201.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$respond=static function(int $status,array $payload):never{
    http_response_code($status);echo json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
};
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){
    header('Allow: GET');$respond(405,['ok'=>false,'error'=>['code'=>'METHOD_NOT_ALLOWED']]);
}
$viewer=current_user();
if(!is_array($viewer)||(int)($viewer['id']??0)<1)$respond(401,['ok'=>false,'error'=>['code'=>'AUTH_REQUIRED']]);
try{
    if(array_diff(array_keys($_GET),['property_id']))throw new InvalidArgumentException('Invalid diagnostic request.',400);
    $value=$_GET['property_id']??'0';
    if(!is_string($value)||!preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/D',$value)
        ||filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]])===false){
        throw new InvalidArgumentException('Choose a valid property.',400);
    }
    $pdo=db();if(!$pdo)throw new RuntimeException('Profile storage unavailable.',503);
    $profile=profile_for_user($pdo,(int)$viewer['id'],false);
    if(!is_array($profile))throw new RuntimeException('Profile unavailable.',404);
    // Do not release the session lock during this bounded owner read.
    $health=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$viewer,(int)$value);
    $respond(200,['ok'=>true,'health'=>$health]);
}catch(Throwable $error){
    $status=in_array($error->getCode(),[400,403,404,409],true)?(int)$error->getCode():503;
    if($status===503)error_log('Private Profile WebMCP diagnostics unavailable.');
    $code=match($status){400=>'INVALID_REQUEST',403=>'OWNER_ACCESS_REQUIRED',404=>'PROFILE_PROPERTY_UNAVAILABLE',409=>'SCOPE_CHANGED',default=>'HEALTH_UNAVAILABLE'};
    $respond($status,['ok'=>false,'error'=>['code'=>$code]]);
}
