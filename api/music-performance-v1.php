<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-performance-v1.php';

header('Cache-Control: no-store, private, no-transform');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header('Content-Type: application/json; charset=utf-8');
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){header('Allow: POST');throw new RuntimeException('Use a JSON performance request.',405);}
    if($_GET)throw new RuntimeException('Send selectors in the JSON request.',422);
    $user=current_user();if(!$user)throw new RuntimeException('Sign in to open your music report.',401);
    if(!preg_match('#^application/json(?:\s*;|$)#i',(string)($_SERVER['CONTENT_TYPE']??'')))throw new RuntimeException('Send a JSON request.',415);
    $raw=file_get_contents('php://input',false,null,0,16385);if($raw===false||strlen($raw)>16384)throw new RuntimeException('The report request is too large.',413);
    try{$input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('The report request is invalid.',422);}
    if(!is_array($input)||array_is_list($input)||($input['protocol']??null)!==VP3_MUSIC_PERFORMANCE_PROTOCOL_V1)throw new RuntimeException('Use the supported performance protocol.',422);
    $_POST=$input;if(!verify_csrf())throw new RuntimeException('Your session changed. Refresh the page.',419);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $base=['protocol','csrf_token','action','agent_id','conversation_id'];$action=$input['action']??'';
    $allowed=match($action){'report'=>['request_id','view','selectors'],'read'=>['reference','result_hash'],'review'=>['reference','result_hash','review_token','review_generation'],default=>throw new RuntimeException('Choose report, read or review.',422)};
    vp3_music_performance_fields_v1($input,[...$base,...$allowed]);
    foreach(['agent_id'=>0,'conversation_id'=>1] as $key=>$min)if(!is_int($input[$key]??null)||$input[$key]<$min||$input[$key]>9007199254740991)throw new RuntimeException('Use a valid private Chat scope.',422);
    $pdo=db();if(!$pdo)throw new RuntimeException('Performance reporting is temporarily unavailable.',503);
    $agent=$input['agent_id'];$cid=$input['conversation_id'];
    if($action==='report'){
        if(!is_string($input['request_id']??null)||!is_string($input['view']??null)||!is_array($input['selectors']??null))throw new RuntimeException('Choose a report and stable request.',422);
        $result=vp3_music_performance_report_v1($pdo,$user,$agent,$cid,['view'=>$input['view'],'selectors'=>$input['selectors']],['kind'=>'api','request_id'=>$input['request_id'],'requested_conversation_id'=>$cid]);
    }else{
        if(!is_array($input['reference']??null)||!is_string($input['result_hash']??null))throw new RuntimeException('Choose an exact saved report.',422);
        if($action==='read')$result=['ok'=>true,'performance'=>vp3_music_performance_read_v1($pdo,$user,$agent,$cid,$input['reference'],$input['result_hash'])];
        else{
            if(!is_string($input['review_token']??null)||!is_string($input['review_generation']??null))throw new RuntimeException('Use the original displayed report acknowledgment.',422);
            $result=vp3_music_performance_review_v1($pdo,$user,$agent,$cid,$input['reference'],$input['result_hash'],$input['review_token'],$input['review_generation']);
        }
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){
    $status=$error instanceof MusicAnalyticsV1Exception?$error->httpStatus:(int)$error->getCode();if(!in_array($status,[401,403,404,405,409,410,413,415,419,422,503],true))$status=503;
    $upgrade=$error instanceof MusicPerformanceUpgradeRequiredV1;$known=$error instanceof RuntimeException&&!$error instanceof PDOException;
    http_response_code($status);echo json_encode(['ok'=>false,'protocol'=>VP3_MUSIC_PERFORMANCE_PROTOCOL_V1,'code'=>$upgrade?'upgrade_required':($error instanceof MusicAnalyticsV1Exception?$error->publicCode:($status===503?'temporarily_unavailable':'request_rejected')),
        'error'=>$known?$error->getMessage():'Music performance is temporarily unavailable. Retry shortly.'],JSON_THROW_ON_ERROR);
}
