<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-catalog-review-v1.php';

header('Content-Type: application/json; charset=utf-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
function vp3_music_catalog_review_api_reply_v1(int $status,array $value): never
{http_response_code($status);echo json_encode($value,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');vp3_music_catalog_review_error_v1('method_not_allowed',405,'Use POST.');}
    $user=current_user();if(!$user)vp3_music_catalog_review_error_v1('sign_in_required',401,'Sign in to your account.');
    if((int)($_SERVER['CONTENT_LENGTH']??0)>65536)vp3_music_catalog_review_error_v1('request_too_large',413,'The catalog request is too large.');
    $raw=file_get_contents('php://input',false,null,0,65537);if($raw===false||strlen($raw)>65536)vp3_music_catalog_review_error_v1('request_too_large',413,'The catalog request is too large.');
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')vp3_music_catalog_review_error_v1('unsupported_media_type',415,'Send a JSON catalog review request.');
    try{$input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){$input=null;}
    if(!is_array($input)||array_is_list($input)||($input['protocol']??null)!==VP3_MUSIC_CATALOG_REVIEW_PROTOCOL_V1)vp3_music_catalog_review_error_v1('invalid_request',422,'Use the supported catalog review request.');
    if(!is_string($input['csrf_token']??null)||$input['csrf_token']===''||!is_string($_SESSION['csrf_token']??null)||!hash_equals($_SESSION['csrf_token'],$input['csrf_token']))vp3_music_catalog_review_error_v1('csrf_expired',419,'Refresh this private workspace before continuing.');
    $workspaceId=vp3_music_catalog_review_int_v1($input['workspace_id']??null);$action=$input['action']??null;
    $allowed=match($action){'list'=>['filters','cursor'],'read'=>['reference'],'lookup'=>['entity','query','cursor','selected_ids'],'preview'=>['selection','change'],'read_preview'=>['preview_id','preview_hash'],'apply'=>['request_id','preview_id','preview_hash','selected_recording_ids'],default=>null};
    if($allowed===null)vp3_music_catalog_review_error_v1('invalid_request',422,'Choose a supported catalog review action.');vp3_music_catalog_review_fields_v1($input,['protocol','csrf_token','workspace_id','action',...$allowed]);
    $array=static function(string $key,?array $default=null)use($input):array{$value=$input[$key]??$default;if(!is_array($value))vp3_music_catalog_review_error_v1('invalid_request',422,'Choose valid catalog request fields.');return $value;};
    $string=static function(string $key,?string $default=null)use($input):string{$value=$input[$key]??$default;if(!is_string($value))vp3_music_catalog_review_error_v1('invalid_request',422,'Choose valid catalog request text.');return $value;};
    $cursor=$input['cursor']??null;if($cursor!==null&&!is_string($cursor))vp3_music_catalog_review_error_v1('invalid_cursor',422,'Use the returned review cursor.');
    $pdo=db();if(!$pdo)vp3_music_catalog_review_error_v1('temporarily_unavailable',503,'Catalog review is temporarily unavailable.');
    $result=match($action){
        'list'=>vp3_music_catalog_review_list_v1($pdo,$user,$workspaceId,$array('filters',[]),$cursor),
        'read'=>vp3_music_catalog_review_read_v1($pdo,$user,$workspaceId,$array('reference')),
        'lookup'=>vp3_music_catalog_review_lookup_v1($pdo,$user,$workspaceId,$string('entity'),$string('query',''),$cursor,$array('selected_ids',[])),
        'preview'=>vp3_music_catalog_review_preview_v1($pdo,$user,$workspaceId,$array('selection'),$array('change')),
        'read_preview'=>vp3_music_catalog_review_read_preview_v1($pdo,$user,$workspaceId,$string('preview_id'),$string('preview_hash')),
        'apply'=>vp3_music_catalog_review_apply_v1($pdo,$user,$workspaceId,$string('request_id'),$string('preview_id'),$string('preview_hash'),$array('selected_recording_ids')),
    };
    vp3_music_catalog_review_api_reply_v1(200,$result);
}catch(MusicCatalogReviewV1Exception $error){
    vp3_music_catalog_review_api_reply_v1($error->httpStatus,['ok'=>false,'code'=>$error->publicCode,'error'=>$error->getMessage(),'conflict'=>$error->httpStatus===409,'conflicts'=>$error->conflicts]);
}catch(Throwable){vp3_music_catalog_review_api_reply_v1(503,['ok'=>false,'code'=>'temporarily_unavailable','error'=>'Catalog review is temporarily unavailable.','conflict'=>false,'conflicts'=>[]]);}
