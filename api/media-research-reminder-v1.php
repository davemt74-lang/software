<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-media-research-reminders-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('POST required.',405);
    $user=current_user();if(!$user)throw new RuntimeException('Sign in to schedule research reminders.',401);
    if(strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]))!=='application/json')throw new RuntimeException('Use a JSON research reminder request.',415);
    if((int)($_SERVER['CONTENT_LENGTH']??0)>12000)throw new RuntimeException('Research reminder request is too large.',413);
    $raw=file_get_contents('php://input',false,null,0,12001);
    if(strlen($raw)>12000)throw new RuntimeException('Research reminder request is too large.',413);
    $input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    $fields=['csrf_token','owner_key','agent_id','conversation_id','reference','result_hash','request_id','start_local','timezone'];
    if(!is_array($input)||array_is_list($input)||array_diff(array_keys($input),$fields))throw new InvalidArgumentException('Use the supported research reminder fields.');
    if(!hash_equals(csrf_token(),(string)($input['csrf_token']??'')))throw new RuntimeException('Refresh this page before scheduling a reminder.',419);
    if((string)($input['owner_key']??'')!==(string)$user['id'])throw new RuntimeException('Research account changed. Refresh this page.',409);
    if(!is_int($input['agent_id']??null)||$input['agent_id']<0||!is_int($input['conversation_id']??null)||$input['conversation_id']<1
        ||!is_array($input['reference']??null))throw new InvalidArgumentException('Choose an exact result in a private Agent Chat.');
    foreach(['result_hash','request_id','start_local','timezone'] as $field)if(!is_string($input[$field]??null))throw new InvalidArgumentException('Complete the research reminder date, time and timezone.');
    $result=vp3_media_research_reminder_create_v1(db(),$user,$input['agent_id'],$input['conversation_id'],$input['reference'],
        $input['result_hash'],$input['start_local'],$input['timezone'],$input['request_id']);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){
    $code=(int)$error->getCode();
    $known=$error instanceof RuntimeException&&!($error instanceof PDOException)&&in_array($code,[401,403,404,405,409,410,413,415,419,422,429,503],true);
    $invalid=$error instanceof JsonException||$error instanceof InvalidArgumentException;
    http_response_code($known?$code:($invalid?422:503));
    echo json_encode(['ok'=>false,'error'=>$error instanceof JsonException?'Invalid research reminder request.':
        (($known||$invalid)?$error->getMessage():'Research reminders are temporarily unavailable. Try again.')]);
}
