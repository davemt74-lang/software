<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-media-research-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
function vp3_media_research_api_reply_v1(int $status,array $value): never
{
    http_response_code($status);echo json_encode($value,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){
    header('Allow: POST');vp3_media_research_api_reply_v1(405,['ok'=>false,'error'=>'Use POST.']);
}
$user=current_user();if(!$user)vp3_media_research_api_reply_v1(401,['ok'=>false,'error'=>'Sign in to your account.']);
try{
    if((int)($_SERVER['CONTENT_LENGTH']??0)>16384)throw new RuntimeException('Research request is too large.',413);
    $raw=file_get_contents('php://input',false,null,0,16385);
    if($raw===false||strlen($raw)>16384)throw new RuntimeException('Research request is too large.',413);
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')throw new RuntimeException('Send a JSON research request.',415);
    try{$input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Invalid research request.',422);}
    if(!is_array($input)||array_is_list($input))throw new RuntimeException('Invalid research request.',422);
    if(!is_string($input['csrf_token']??null)||$input['csrf_token']===''||!is_string($_SESSION['csrf_token']??null)
        ||!hash_equals($_SESSION['csrf_token'],$input['csrf_token']))throw new RuntimeException('Refresh the page before opening research.',419);
    $integer=static function(string $name,int $minimum=0)use($input):int{
        $value=$input[$name]??null;if(!is_int($value)||$value<$minimum||$value>9007199254740991)throw new RuntimeException('Invalid '.$name.'.',422);return $value;
    };
    $string=static function(string $name)use($input):string{if(!is_string($input[$name]??null))throw new RuntimeException('Invalid '.$name.'.',422);return $input[$name];};
    $agent=$integer('agent_id');$cid=$integer('conversation_id',1);$action=$string('action');
    $fields=match($action){'list'=>['view','cursor','limit','query'],'read'=>['reference'],'followup'=>['reference','result_hash','intent'],
        'save'=>['reference','result_hash','expected_revision','request_id','saved'],default=>throw new RuntimeException('Unknown research action.',422)};
    vp3_media_research_fields_v1($input,['csrf_token','agent_id','conversation_id','action',...$fields]);
    $pdo=db();if(!$pdo)throw new RuntimeException('Research is temporarily unavailable.',503);
    if($action==='list'){
        if(isset($input['cursor'])&&!is_string($input['cursor']))throw new RuntimeException('Invalid library cursor.',422);
        $value=['library'=>vp3_media_research_list_v1($pdo,$user,$agent,$cid,$string('view'),$input['cursor']??null,isset($input['limit'])?$integer('limit',1):20,isset($input['query'])?$string('query'):'')];
    }else{
        if(!is_array($input['reference']??null)||array_is_list($input['reference']))throw new RuntimeException('Choose an exact research result.',422);
        if($action==='read')$value=['research'=>vp3_media_research_read_v1($pdo,$user,$agent,$cid,$input['reference'])];
        elseif($action==='followup'){
            require_once dirname(__DIR__).'/includes/agent-media-research-followup-v1.php';
            $value=['followup'=>vp3_media_research_followup_v1($pdo,$user,$agent,$cid,$input['reference'],$string('result_hash'),$string('intent'))];
        }
        else{
            if(!is_bool($input['saved']??null))throw new RuntimeException('Choose whether to save this research.',422);
            $value=vp3_media_research_save_v1($pdo,$user,$agent,$cid,$input['reference'],$string('result_hash'),$integer('expected_revision'),$string('request_id'),$input['saved']);
        }
    }
    vp3_media_research_api_reply_v1(200,['ok'=>true]+$value);
}catch(RuntimeException $error){
    $status=(int)$error->getCode();if(!in_array($status,[401,403,404,409,413,415,419,422,503],true))$status=503;
    $upgrade=$status===503&&str_contains($error->getMessage(),'Database Upgrade');
    vp3_media_research_api_reply_v1($status,['ok'=>false,'code'=>$upgrade?'upgrade_required':($status===409?'research_conflict':'research_unavailable'),
        'error'=>$upgrade?$error->getMessage():($status===503?'Research is temporarily unavailable. Try again shortly.':$error->getMessage())]);
}catch(Throwable){vp3_media_research_api_reply_v1(503,['ok'=>false,'error'=>'Research is temporarily unavailable. Try again shortly.']);}
