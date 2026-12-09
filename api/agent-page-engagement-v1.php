<?php
declare(strict_types=1);
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-page-engagement-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    $user=current_user();$pdo=db();
    if(!$user||!$pdo)throw new RuntimeException('Agent session unavailable.',403);
    $binding=(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??'');
    if($binding===''||!hash_equals(vp3_catch_up_page_binding_v1($user),$binding))throw new RuntimeException('Agent session changed.',403);
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true))throw new RuntimeException('Invalid method.',405);
    $raw=$method==='POST'?(string)file_get_contents('php://input'):'';
    if(strlen($raw)>4096)throw new RuntimeException('Invalid request.',422);
    $input=$method==='POST'?json_decode($raw,true,16,JSON_THROW_ON_ERROR):$_GET;
    if(!is_array($input)||array_is_list($input))throw new RuntimeException('Invalid request.',422);
    $agent=filter_var($input['agent_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($agent===false)throw new RuntimeException('Invalid Agent.',422);
    if($method==='POST'&&(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token'])))throw new RuntimeException('Session changed.',419);
    if(($input['action']??'state')!==($method==='GET'?'state':'pulse'))throw new RuntimeException('Invalid action.',422);
    $sessionId=session_id();$owner=(int)$user['id'];
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $state=vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$input,$method):array{
        $scope=vp3_agent_page_scope_v1($pdo,$user,$agent);
        $state=$method==='GET'?vp3_agent_page_state_v1($pdo,$scope):vp3_agent_page_pulse_v1($pdo,$scope,$input);
        if(isset($input['page'])&&($method==='GET'||($input['visible']&&$input['focused']&&!$input['page_busy']))){
            if(!is_string($input['page'])||vp3_agent_page_specialist_v1($input['page'])===null)throw new RuntimeException('Unknown page.',422);
            try{$state['opener']=vp3_agent_page_opener_v1($pdo,$scope,$input['page']);}
            catch(Throwable $failure){
                $state['opener']=null;
                error_log('VP3 page specialist read unavailable: '.get_class($failure));
            }
        }
        return $state;
    });
    // A response started before another tab signed out/switched account cannot
    // release private result text into the old page after its session changed.
    if($sessionId==='')throw new RuntimeException('Agent session changed.',403);
    $_SESSION=[];session_id($sessionId);
    $opened=session_start(['read_and_close'=>true,'use_cookies'=>false,'use_trans_sid'=>false,'use_strict_mode'=>true,'cache_limiter'=>'']);
    if(!$opened||!hash_equals($sessionId,session_id()))throw new RuntimeException('Agent session changed.',403);
    reset_current_user_cache();$fresh=current_user();
    if(!$fresh||(int)$fresh['id']!==$owner||!hash_equals(vp3_catch_up_page_binding_v1($fresh),$binding))
        throw new RuntimeException('Agent session changed.',403);
    $state['working_attention_binding']=$binding;
    echo json_encode(['ok'=>true,'state'=>$state],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){
    $status=in_array($error->getCode(),[403,405,409,419,422,503],true)?(int)$error->getCode():503;
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>$status===503?'Agent page engagement is temporarily unavailable.':'Agent page context changed.']);
}
