<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-performance-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
function vp3_music_performance_api_reply_v1(int $status,array $value): never
{
    http_response_code($status);echo json_encode($value,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){
    header('Allow: POST');vp3_music_performance_api_reply_v1(405,['ok'=>false,'error'=>'Use POST.','code'=>'method_not_allowed']);
}
$user=current_user();if(!$user)vp3_music_performance_api_reply_v1(401,['ok'=>false,'error'=>'Sign in to your account.','code'=>'sign_in_required']);
try{
    if((int)($_SERVER['CONTENT_LENGTH']??0)>16384)throw new RuntimeException('The report request is too large.',413);
    $raw=file_get_contents('php://input',false,null,0,16385);
    if($raw===false||strlen($raw)>16384)throw new RuntimeException('The report request is too large.',413);
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')throw new RuntimeException('Send a JSON report request.',415);
    try{$input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Invalid report request.',422);}
    if(!is_array($input)||array_is_list($input)||($input['protocol']??null)!==VP3_MUSIC_PERFORMANCE_PROTOCOL_V1)throw new RuntimeException('Use the supported performance request.',422);
    if(!is_string($input['csrf_token']??null)||$input['csrf_token']===''||!is_string($_SESSION['csrf_token']??null)||!hash_equals($_SESSION['csrf_token'],$input['csrf_token']))throw new RuntimeException('Refresh this private Chat before requesting reports.',419);
    $integer=static function(string $key,int $minimum=0)use($input):int{
        $value=$input[$key]??null;if(!is_int($value)||$value<$minimum||$value>9007199254740991)throw new RuntimeException('Invalid report scope.',422);return $value;
    };
    $string=static function(string $key)use($input):string{if(!is_string($input[$key]??null))throw new RuntimeException('Invalid report request.',422);return $input[$key];};
    $agent=$integer('agent_id');$cid=$integer('conversation_id',1);$action=$string('action');
    $fields=match($action){'report'=>['request_id','view','selectors'],'read'=>['reference','result_hash'],'review'=>['reference','result_hash','review_token','review_generation'],default=>throw new RuntimeException('Unknown report action.',422)};
    vp3_music_performance_fields_v1($input,['protocol','csrf_token','agent_id','conversation_id','action',...$fields]);
    $pdo=db();if(!$pdo)throw new RuntimeException('Workspace reports are temporarily unavailable.',503);
    if($action==='report'){
        if(!is_array($input['selectors']??null)||array_is_list($input['selectors']))throw new RuntimeException('Choose exact report selectors.',422);
        $value=vp3_music_performance_report_v1($pdo,$user,$agent,$cid,['view'=>$string('view'),'selectors'=>$input['selectors']],
            ['kind'=>'api','request_id'=>$string('request_id'),'requested_conversation_id'=>$cid,'chat_user_message_id'=>0]);
    }else{
        if(!is_array($input['reference']??null)||array_is_list($input['reference']))throw new RuntimeException('Choose an exact saved report.',422);
        $value=$action==='read'
            ?['performance'=>vp3_music_performance_read_v1($pdo,$user,$agent,$cid,$input['reference'],$string('result_hash'))]
            :vp3_music_performance_review_v1($pdo,$user,$agent,$cid,$input['reference'],$string('result_hash'),$string('review_token'),$string('review_generation'));
    }
    vp3_music_performance_api_reply_v1(200,['ok'=>true]+$value);
}catch(MusicAnalyticsV1Exception $error){
    $status=in_array($error->httpStatus,[401,403,404,409,413,415,419,422,503],true)?$error->httpStatus:503;
    vp3_music_performance_api_reply_v1($status,['ok'=>false,'code'=>$error->publicCode,'error'=>$status===503?($error->publicCode==='upgrade_required'?'Run Database Upgrade to enable workspace reports.':'Workspace reports are temporarily unavailable.'):$error->getMessage()]);
}catch(RuntimeException $error){
    $status=(int)$error->getCode();if(!in_array($status,[401,403,404,409,413,415,419,422],true))$status=503;
    vp3_music_performance_api_reply_v1($status,['ok'=>false,'code'=>$status===503?'temporarily_unavailable':'invalid_request','error'=>$status===503?'Workspace reports are temporarily unavailable.':$error->getMessage()]);
}catch(Throwable){vp3_music_performance_api_reply_v1(503,['ok'=>false,'code'=>'temporarily_unavailable','error'=>'Workspace reports are temporarily unavailable.']);}
