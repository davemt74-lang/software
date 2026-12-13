<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/stem-soundbase.php';
require_once dirname(__DIR__).'/includes/ai-service-policy-v1.php';
require_once dirname(__DIR__).'/includes/ai-service-usage-v1.php';

header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
try{
    $user=current_user();$pdo=db();
    if(!$pdo||!$user)throw new DomainException('Sign in required.',403);
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('POST required.',405);
    $csrf=(string)($_SERVER['HTTP_X_VP3_CSRF']??'');
    if($csrf===''||!hash_equals(csrf_token(),$csrf))throw new DomainException('Session expired. Reload Studio.',419);
    if(!stem_listening_ready($pdo))throw new DomainException('Run Database Upgrade to enable AI listening.',503);
    $raw=(string)($_SERVER['HTTP_X_VP3_SELECTION']??'');
    if(strlen($raw)>2048)throw new DomainException('Invalid selection.',422);
    $input=json_decode($raw,true,6);
    $uid=(int)$user['id'];$track=(int)($input['track']??0);$action=$input['action']??'';
    if(!stem_soundbase_artist($pdo,$track,$user))throw new DomainException('Only the artist who owns this track can use AI listening.',403);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $out=[];
    if($action==='consent'&&is_bool($input['enabled']??null)&&is_int($input['version']??null)){
        $out['consent']=stem_soundbase_switch($pdo,$uid,$input['version'],$input['enabled']);
    }elseif($action==='prepare'){
        $loaded=json_decode((string)file_get_contents('php://input',false,null,0,131072),true,5);
        $out['revision']=stem_soundbase_revision($pdo,$track,$user,is_array($loaded)?$loaded:[]);
    }elseif(in_array($action,['submit','generate'],true)){
        $length=(int)($_SERVER['CONTENT_LENGTH']??0);
        if($length>5760044||($_SERVER['CONTENT_TYPE']??'')!=='audio/wav')
            throw new DomainException('Use a stereo passage of at most 30 seconds.',422);
        $wav=(string)file_get_contents('php://input',false,null,0,5760045);
        if($action==='submit')$out['review']=stem_soundbase_submit($pdo,$user,$track,$input,$wav);
        else $out['asset']=stem_soundbase_generate($pdo,$user,$track,$input,$wav);
    }elseif(in_array($action,['vote','remove','download'],true)){
        $asset=$input['asset']??'';
        if(!is_string($asset)||!preg_match('/\A[a-f0-9]{32}\z/D',$asset))throw new DomainException('Unknown reference.',404);
        $content=stem_soundbase_asset($pdo,$uid,$track,$asset,$action,is_int($input['vote']??null)?$input['vote']:9);
        if($content!==null){
            header('Content-Type: audio/wav');
            header('Content-Disposition: attachment; filename="VP3-reference-'.$asset.'.wav"');
            echo $content;exit;
        }
    }elseif($action!=='history')throw new DomainException('Invalid action.',422);
    if(!stem_soundbase_artist($pdo,$track,$user))throw new DomainException('Track access changed.',403);
    $out['consent']=stem_soundbase_consent($pdo,$uid);
    $out+=stem_soundbase_history($pdo,$uid,$track,max(0,(int)($input['before']??0)));
    echo json_encode(['ok'=>true]+$out,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $known=$e instanceof DomainException&&in_array($e->getCode(),[403,404,405,409,419,422,503],true);
    http_response_code($known?$e->getCode():503);
    echo json_encode(['ok'=>false,'error'=>$known?$e->getMessage():'Listening unavailable. Check review history before trying again.']);
}
