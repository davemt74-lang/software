<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-session-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
function vp3_music_session_api_reply_v1(int $status,array $value): never
{
    http_response_code($status);echo json_encode($value,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){
    header('Allow: POST');vp3_music_session_api_reply_v1(405,['ok'=>false,'error'=>'Use POST.']);
}
$user=current_user();if(!$user)vp3_music_session_api_reply_v1(401,['ok'=>false,'error'=>'Sign in to your account.']);
try{
    if((int)($_SERVER['CONTENT_LENGTH']??0)>65536)throw new RuntimeException('Listening session request is too large.',413);
    $raw=file_get_contents('php://input',false,null,0,65537);
    if($raw===false||strlen($raw)>65536)throw new RuntimeException('Listening session request is too large.',413);
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')throw new RuntimeException('Send a JSON listening session request.',415);
    try{$input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Invalid listening session request.',422);}
    if(!is_array($input)||array_is_list($input))throw new RuntimeException('Invalid listening session request.',422);
    if(!is_string($input['csrf_token']??null)||$input['csrf_token']===''||!is_string($_SESSION['csrf_token']??null)
        ||!hash_equals($_SESSION['csrf_token'],$input['csrf_token']))throw new RuntimeException('Refresh the page before using listening sessions.',419);
    $integer=static function(string $name,int $minimum=0)use($input):int{
        $value=$input[$name]??null;if(!is_int($value)||$value<$minimum||$value>9007199254740991)throw new RuntimeException('Invalid '.$name.'.',422);return $value;
    };
    $string=static function(string $name)use($input):string{if(!is_string($input[$name]??null))throw new RuntimeException('Invalid '.$name.'.',422);return $input[$name];};
    $agent=$integer('agent_id');$cid=$integer('conversation_id',1);$action=$string('action');
    $fields=match($action){
        'read'=>['session_id'],'checkpoint'=>['entries','current_index','receipt','expected_revision','request_id'],
        'resolve'=>['session_id','revision','index','resume'],'remove'=>['session_id','expected_revision','index','request_id'],
        'end'=>['session_id','expected_revision','request_id'],'save_playlist'=>['session_id','expected_revision','title','request_id'],
        default=>throw new RuntimeException('Unknown listening session action.',422),
    };
    vp3_music_preferences_fields_v1($input,['csrf_token','agent_id','conversation_id','action',...$fields]);
    $pdo=db();if(!$pdo)throw new RuntimeException('Listening sessions are temporarily unavailable.',503);
    if($action==='read')$value=['session'=>vp3_music_session_read_v1($pdo,$user,$agent,$cid,isset($input['session_id'])?$string('session_id'):null)];
    elseif($action==='checkpoint'){
        if(!is_array($input['entries']??null)||(isset($input['receipt'])&&(!is_array($input['receipt'])||array_is_list($input['receipt']))))throw new RuntimeException('Choose an exact listening queue and acknowledged receipt.',422);
        $value=vp3_music_session_checkpoint_v1($pdo,$user,$agent,$cid,$input['entries'],$integer('current_index'),$input['receipt']??null,$integer('expected_revision'),$string('request_id'));
    }elseif($action==='resolve'){
        if(isset($input['resume'])&&!is_bool($input['resume']))throw new RuntimeException('Invalid resume choice.',422);
        $value=vp3_music_session_resolve_v1($pdo,$user,$agent,$cid,$string('session_id'),$integer('revision'),$integer('index'),$input['resume']??false);
    }elseif($action==='end')$value=vp3_music_session_end_v1($pdo,$user,$agent,$cid,$string('session_id'),$integer('expected_revision'),$string('request_id'));
    elseif($action==='remove')$value=vp3_music_session_remove_v1($pdo,$user,$agent,$cid,$string('session_id'),$integer('expected_revision'),$integer('index'),$string('request_id'));
    else $value=vp3_music_session_save_playlist_v1($pdo,$user,$agent,$cid,$string('session_id'),$integer('expected_revision'),$string('title'),$string('request_id'));
    vp3_music_session_api_reply_v1(200,['ok'=>true]+$value);
}catch(RuntimeException $error){
    $status=(int)$error->getCode();if(!in_array($status,[401,403,404,409,410,413,415,419,422,503],true))$status=503;
    $upgrade=$status===503&&str_contains($error->getMessage(),'Upgrade');
    vp3_music_session_api_reply_v1($status,['ok'=>false,'code'=>$upgrade?'upgrade_required':($status===409?'session_conflict':'session_unavailable'),
        'error'=>$upgrade?$error->getMessage():($status===503?'Listening sessions are temporarily unavailable. Try again shortly.':$error->getMessage())]);
}catch(Throwable){vp3_music_session_api_reply_v1(503,['ok'=>false,'error'=>'Listening sessions are temporarily unavailable. Try again shortly.']);}
