<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-intake-v1.php';

const MUSIC_INTAKE_API_PROTOCOL_V1='vp3_music_intake_v1';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function music_intake_api_reply_v1(array $data,int $status=200): never
{
    http_response_code($status);
    echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}

try{
    $user=current_user();
    if(!$user)throw new RuntimeException('Please sign in to import your songs.',401);
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        header('Allow: POST');throw new RuntimeException('Use POST for song intake.',405);
    }
    $type=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]));
    $multipart=$type==='multipart/form-data';$files=[];
    if($multipart){
        if(!$_POST&&(int)($_SERVER['CONTENT_LENGTH']??0)>0)throw new RuntimeException('This chunk exceeds the server upload limit. Pause and check the current upload limits.',413);
        $input=$_POST;$files=$_FILES;
        if(array_diff(array_keys($files),['chunk']))throw new RuntimeException('Choose one upload chunk.',422);
        foreach(['workspace_id','chunk_index'] as $field){
            $value=$input[$field]??null;
            if(!is_string($value)||!preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D',$value)||(float)$value>2147483647)
                throw new RuntimeException('The upload target or chunk index is invalid.',422);
            $input[$field]=(int)$value;
        }
    }elseif($type==='application/json'){
        $raw=file_get_contents('php://input',false,null,0,65537);
        if($raw===false||strlen($raw)>65536)throw new RuntimeException('The intake request is too large.',413);
        try{$input=json_decode($raw,true,20,JSON_THROW_ON_ERROR);}
        catch(JsonException){throw new RuntimeException('The intake request is invalid.',422);}
        if(!is_array($input)||array_is_list($input))throw new RuntimeException('Send one intake request object.',422);
    }else throw new RuntimeException('Send JSON, or multipart data for one file chunk.',415);
    if(($input['protocol']??null)!==MUSIC_INTAKE_API_PROTOCOL_V1)throw new RuntimeException('Reload the current song intake before continuing.',422);
    $csrf=$input['csrf_token']??null;
    if(!is_string($csrf)||$csrf===''||!hash_equals(csrf_token(),$csrf))throw new RuntimeException('Your session changed. Reload before continuing.',419);
    $wid=$input['workspace_id']??null;
    if(!is_int($wid)||$wid<1||$wid>2147483647)throw new RuntimeException('Choose an exact Music Workspace.',422);
    $action=$input['action']??null;
    $allowed=match($action){
        'probe'=>[],
        'start'=>['batch_id','item_id','title','album_id','duration_seconds','assets','project'],
        'list'=>['batch_id','after'],
        'read','pause','resume','cancel','commit'=>['session_id'],
        'chunk'=>['session_id','asset_key','chunk_index'],
        default=>throw new RuntimeException('Choose a supported intake action.',422),
    };
    if($multipart!==($action==='chunk'))throw new RuntimeException('Only file chunks use multipart requests.',415);
    if(array_diff(array_keys($input),['protocol','action','csrf_token','workspace_id',...$allowed]))throw new RuntimeException('The intake request contains unsupported fields.',422);
    if(!has_permission('account.access',$user))throw new RuntimeException('Account access is unavailable.',403);
    $pdo=db();if(!$pdo)throw new RuntimeException('The music database is unavailable.',503);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=music_intake_action_v1($pdo,$user,$wid,$action,array_intersect_key($input,array_flip($allowed)),$files);
    music_intake_api_reply_v1(array_replace($result,['owner_user_id'=>(int)$user['id']]));
}catch(Throwable $error){
    $status=(int)$error->getCode();
    $expected=$error instanceof RuntimeException&&!($error instanceof PDOException)
        &&in_array($status,[401,403,404,405,409,410,413,415,419,422,423,429,503],true);
    if(!$expected)error_log('Music intake failed: '.$error->getMessage());
    $upgrade=$expected&&$status===503&&str_contains(strtolower($error->getMessage()),'upgrade');
    $code=$upgrade?'upgrade_required':match($expected?$status:500){
        401=>'sign_in_required',403=>'permission_denied',404=>'unavailable',409=>'conflict',410=>'expired',
        413=>'upload_limit',419=>'session_changed',423=>'busy',429=>'quota',405,415,422=>'invalid_request',503=>'unavailable',default=>'request_failed',
    };
    music_intake_api_reply_v1(['ok'=>false,'protocol'=>MUSIC_INTAKE_API_PROTOCOL_V1,'code'=>$code,
        'error'=>$expected?$error->getMessage():'The intake request could not be completed. Recheck its saved progress before retrying.',
        'conflict'=>$expected&&$status===409,'upgrade_required'=>$upgrade],$expected?$status:500);
}
