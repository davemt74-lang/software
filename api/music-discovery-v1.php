<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-discovery-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, no-transform');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){header('Allow: POST');throw new RuntimeException('Use a JSON discovery request.',405);}
    if($_GET)throw new RuntimeException('Send discovery selectors in the JSON request.',422);
    $user=current_user();if(!$user)throw new RuntimeException('Sign in to explore this artist.',401);
    if(!preg_match('#^application/json(?:\s*;|$)#i',(string)($_SERVER['CONTENT_TYPE']??'')))throw new RuntimeException('Send a JSON request.',415);
    if((int)($_SERVER['CONTENT_LENGTH']??0)>32768)throw new RuntimeException('The discovery request is too large.',413);
    $raw=file_get_contents('php://input',false,null,0,32769);
    if($raw===false||strlen($raw)>32768)throw new RuntimeException('The discovery request is too large.',413);
    try{$input=json_decode($raw,true,20,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('The discovery request is invalid.',422);}
    if(!is_array($input)||array_is_list($input)||($input['protocol']??null)!==VP3_MUSIC_DISCOVERY_PROTOCOL_V1)throw new RuntimeException('Use the supported discovery protocol.',422);
    if(!is_string($input['csrf_token']??null)||$input['csrf_token']==='')throw new RuntimeException('Your session changed. Refresh the page.',419);
    $_POST=$input;if(!verify_csrf())throw new RuntimeException('Your session changed. Refresh the page.',419);
    $action=$input['action']??null;
    $fields=match($action){
        'read'=>['selection','view','album_id','albums_after','tracks_after'],
        'research'=>['selection','cursor'],
        'play'=>['selection','catalog_track_id','native_revision','album_id'],
        'prompt'=>['selection'],
        default=>throw new RuntimeException('Choose a supported discovery action.',422),
    };
    $common=['protocol','csrf_token','action','agent_id','conversation_id'];
    if(array_diff(array_keys($input),[...$common,...$fields]))throw new RuntimeException('Unexpected discovery request field.',422);
    foreach(['agent_id'=>0,'conversation_id'=>1] as $key=>$minimum)
        if(!is_int($input[$key]??null)||$input[$key]<$minimum||$input[$key]>9007199254740991)throw new RuntimeException('Use a valid private Chat scope.',422);
    if(!is_array($input['selection']??null)||array_is_list($input['selection']))throw new RuntimeException('Choose an exact current song.',422);
    // The established Player proof is session-bound. Persist a first-use secret
    // before releasing the PHP session lock; browse requests mint no proof.
    if($action==='play'){
        require_once dirname(__DIR__).'/includes/agent-media-playback-v1.php';
        if(vp3_media_playback_secret_v1()===null)throw new RuntimeException('Refresh Chat before playing this song.',409);
    }
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $pdo=db();if(!$pdo)throw new RuntimeException('Artist discovery is temporarily unavailable.',503);
    $selectors=array_diff_key($input,array_fill_keys($common,true));
    $result=vp3_music_discovery_action_v1($pdo,$user,$input['agent_id'],$input['conversation_id'],$action,$selectors);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){
    $status=(int)$error->getCode();if(!in_array($status,[401,403,404,405,409,410,413,415,419,422,503],true))$status=503;
    $known=$error instanceof RuntimeException&&!$error instanceof PDOException;
    $upgrade=$known&&$status===503&&str_contains($error->getMessage(),'Database Upgrade');
    http_response_code($status);
    echo json_encode(['ok'=>false,'protocol'=>'vp3_music_discovery_v1',
        'code'=>$upgrade?'upgrade_required':($status===503?'temporarily_unavailable':'request_rejected'),
        'error'=>$known&&($status!==503||$upgrade)?$error->getMessage():'Artist discovery is temporarily unavailable. Retry shortly.'],JSON_THROW_ON_ERROR);
}
