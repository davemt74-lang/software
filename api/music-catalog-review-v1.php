<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-catalog-review-v1.php';

const MUSIC_CATALOG_REVIEW_API_PROTOCOL_V1='vp3_music_catalog_review_v1';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function music_catalog_review_api_reply_v1(array $data,int $status=200): never
{
    http_response_code($status);
    echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}

try{
    $user=current_user();
    if(!$user)throw new RuntimeException('Please sign in to review your catalog.',401);
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        header('Allow: POST');throw new RuntimeException('Use a JSON POST to review the catalog.',405);
    }
    $type=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]));
    if($type!=='application/json')throw new RuntimeException('Send this catalog review as JSON.',415);
    $body=file_get_contents('php://input',false,null,0,131073);
    if($body===false||strlen($body)>131072)throw new RuntimeException('The catalog review request is too large.',422);
    try{$input=json_decode($body,true,24,JSON_THROW_ON_ERROR);}
    catch(JsonException){throw new RuntimeException('The catalog review request is invalid.',422);}
    if(!is_array($input)||array_is_list($input))throw new RuntimeException('The catalog review request must be an object.',422);
    if(($input['protocol']??null)!==MUSIC_CATALOG_REVIEW_API_PROTOCOL_V1)
        throw new RuntimeException('Reload the current catalog review before continuing.',422);
    $csrf=$input['csrf_token']??null;
    if(!is_string($csrf)||$csrf===''||!hash_equals(csrf_token(),$csrf))
        throw new RuntimeException('Your session changed. Reload before continuing.',419);
    $workspaceId=$input['workspace_id']??null;
    if(!is_int($workspaceId)||$workspaceId<1||$workspaceId>2147483647)
        throw new RuntimeException('Choose an exact Music Workspace.',422);
    $action=$input['action']??null;
    $allowed=match($action){
        'list'=>['query','issue','state','after'],
        'parties'=>['query','after'],
        'preview'=>['request_id','catalog_track_ids','change'],
        'read'=>['catalog_track_ids','preview_id','plan_hash'],
        'commit'=>['preview_id','plan_hash'],
        default=>throw new RuntimeException('Choose a supported catalog review action.',422),
    };
    if(array_diff(array_keys($input),['protocol','csrf_token','workspace_id','action',...$allowed]))
        throw new RuntimeException('The catalog review contains unsupported fields.',422);
    $fields=array_intersect_key($input,array_flip($allowed));
    if($action==='read'){
        $selection=array_key_exists('catalog_track_ids',$fields);
        if(($selection&&count($fields)!==1)||(!$selection&&(!isset($fields['preview_id'],$fields['plan_hash'])||count($fields)!==2)))
            throw new RuntimeException('Read a selected song set or one exact saved preview.',422);
    }
    if($action==='commit'&&(!is_string($fields['preview_id']??null)||!is_string($fields['plan_hash']??null)))
        throw new RuntimeException('Apply an exact reviewed preview.',422);
    if(!has_permission('account.access',$user))throw new RuntimeException('Account access is unavailable.',403);
    $pdo=db();if(!$pdo)throw new RuntimeException('The catalog database is unavailable.',503);
    // Long scans and concurrent retries are governed by the workspace transaction,
    // rather than holding unrelated Chat and page requests behind a PHP session lock.
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=match($action){
        'list'=>music_catalog_review_list_v1($pdo,$user,$workspaceId,$fields),
        'parties'=>music_catalog_review_parties_v1($pdo,$user,$workspaceId,$fields),
        'preview'=>music_catalog_review_preview_v1($pdo,$user,$workspaceId,$fields),
        'read'=>music_catalog_review_read_v1($pdo,$user,$workspaceId,$fields),
        'commit'=>music_catalog_review_commit_v1($pdo,$user,$workspaceId,$fields['preview_id'],$fields['plan_hash']),
    };
    music_catalog_review_api_reply_v1(array_replace($result,['owner_user_id'=>(int)$user['id']]));
}catch(Throwable $error){
    $status=(int)$error->getCode();
    $expected=$error instanceof RuntimeException&&!($error instanceof PDOException)
        &&in_array($status,[401,403,404,405,409,410,415,419,422,503],true);
    if(!$expected)error_log('Catalog review failed: '.$error->getMessage());
    $upgrade=$expected&&$status===503&&str_contains(strtolower($error->getMessage()),'upgrade');
    $code=$upgrade?'upgrade_required':match($expected?$status:500){
        401=>'sign_in_required',403=>'permission_denied',404=>'unavailable',409=>'conflict',
        410=>'expired',419=>'session_changed',405,415,422=>'invalid_request',503=>'unavailable',default=>'request_failed',
    };
    music_catalog_review_api_reply_v1(['ok'=>false,'protocol'=>MUSIC_CATALOG_REVIEW_API_PROTOCOL_V1,
        'code'=>$code,'error'=>$expected?$error->getMessage():'The catalog review could not be completed. Retry the same request.',
        'conflict'=>$expected&&$status===409,'upgrade_required'=>$upgrade],$expected?$status:500);
}
