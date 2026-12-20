<?php
declare(strict_types=1);
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/phone-test-mode-native-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    $user=current_user();$pdo=db();if(!$user||!$pdo)throw new RuntimeException('Sign in to the admin account.',403);
    $user=vp3_phone_test_user_v1($pdo,(int)$user['id']);$owner=(int)$user['id'];
    vp3_phone_test_need_v1(!function_exists('vp3_participant_scope_v1')||vp3_participant_scope_v1()===null,'Open your private admin account for TEST MODE.',403);
    $binding=(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??'');
    vp3_phone_test_need_v1($binding!==''&&hash_equals(vp3_catch_up_page_binding_v1($user),$binding),'Your account session changed.',403);
    vp3_phone_test_need_v1(vp3_phone_test_ready_v1($pdo),'Run Database Upgrade for TEST MODE.',503);
    $method=$_SERVER['REQUEST_METHOD']??'';vp3_phone_test_need_v1(in_array($method,['GET','POST'],true),'Use GET or POST.',405);
    $input=$_GET;
    if($method==='POST'){
        vp3_phone_test_need_v1(str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE']??'')),'application/json'),'Use JSON.',415);
        $raw=(string)file_get_contents('php://input',false,null,0,8193);vp3_phone_test_need_v1(strlen($raw)<=8192,'Test request too large.',413);
        try{$input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('Invalid JSON.',422);}
        vp3_phone_test_need_v1(is_array($input)&&!array_is_list($input)&&is_string($input['csrf_token']??null)&&hash_equals(csrf_token(),$input['csrf_token']),'Refresh this account session.',419);
    }
    $action=$input['action']??'state';$now=time();
    $keys=match($action){'state'=>['action','agent_id'],'tab'=>['action','agent_id','csrf_token','tab_id','sequence','closed'],
        'save_number'=>['action','agent_id','csrf_token','phone_e164','expected_revision'],
        'arm'=>['action','agent_id','csrf_token','mode','confirmed','request_id','number_id','conversation_id','phone_revision','device_id','request','image','conversation'],
        'cancel'=>['action','agent_id','csrf_token','test_id'],default=>[]};
    vp3_phone_test_need_v1($keys&&!array_diff(array_keys($input),$keys),'Unsupported TEST MODE request.',422);
    if($method==='POST'&&$action==='tab'){
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        request_performance_poll_transaction_v1($pdo,static fn()=>vp3_phone_test_tab_v1($pdo,$owner,$input,$now));
        echo json_encode(['ok'=>true,'owner_user_id'=>$owner]);exit;
    }
    $aid=vp3_phone_workspace_id_v1($input['agent_id']??0,true);$scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid]);
    if($method==='POST'&&$action==='save_number'){
        VP3OperatorOwnerPhoneV1::saveNumber($pdo,$scope['user'],['phone_e164'=>$input['phone_e164']??null,'expected_revision'=>$input['expected_revision']??null],$now);
    }elseif($method==='POST'&&$action==='arm'){
        $run=vp3_phone_test_arm_v1($pdo,$scope['user'],$input,$now);
    }elseif($method==='POST'&&$action==='cancel'){
        $id=vp3_phone_information_id_v1($input['test_id']??null);
        vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id):array{
            $pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo))->execute([$owner]);
            $row=vp3_phone_test_row_v1($pdo,$owner,$id,true);vp3_phone_test_need_v1(in_array($row['state'],['waiting_tabs','countdown'],true),'This test has already started.');
            $pdo->prepare("UPDATE vp3_phone_test_runs_v1 SET state='cancelled' WHERE owner_user_id=? AND test_id=?")->execute([$owner,$id]);
            return [];
        });
    }elseif(!($method==='GET'&&$action==='state'))throw new RuntimeException('Unsupported TEST MODE action.',422);
    $phone=VP3OperatorOwnerPhoneV1::read($pdo,$scope['user']);$devices=[];
    if(vp3_phone_schema_ready_v1($pdo))foreach(vp3_phone_sql_v1($pdo,"SELECT id,device_name FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved' AND expires_at>?",[$owner,$now])->fetchAll(PDO::FETCH_ASSOC) as $d)
        {$enrollment=vp3_phone_agent_workspace_ready_v1($pdo)?vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$d['id']):null;
        $devices[]=['id'=>$d['id'],'name'=>trim($d['device_name'])?:'Connected phone #'.substr($d['id'],0,8),
            'inbox_notifications_enabled'=>$enrollment&&(int)$enrollment['enabled']===1&&(int)$enrollment['selected_agent_id']===$aid&&(int)$enrollment['notifications_enabled']===1];}
    $q=$pdo->prepare('SELECT * FROM vp3_phone_test_runs_v1 WHERE owner_user_id=? ORDER BY created_epoch DESC LIMIT 1');$q->execute([$owner]);$last=$q->fetch(PDO::FETCH_ASSOC);
    $healthPath=agent_runtime_v125_root().'/workers/phone-test-mode-health-v1.json';$health=null;
    if(is_file($healthPath)&&!is_link($healthPath)){$raw=@file_get_contents($healthPath,false,null,0,512);$h=is_string($raw)?json_decode($raw,true):null;
        if(is_array($h)&&($h['source']??null)==='phone_test_cli'&&is_int($h['observed_epoch']??null)&&$h['observed_epoch']<=$now)$health=['observed_epoch'=>$h['observed_epoch'],'fresh'=>$now-$h['observed_epoch']<120];}
    echo json_encode(['ok'=>true,'owner_user_id'=>$owner,'state'=>['mode'=>'TEST MODE','phone_e164'=>$phone['phone_e164'],
        'phone_revision'=>$phone['phone_revision'],'revision'=>$phone['revision'],'agent_id'=>$aid,
        'numbers'=>vp3_phone_workspace_numbers_v1($pdo,$scope),'devices'=>$devices,'tabs'=>vp3_phone_test_tabs_v1($pdo,$owner,$now),'worker'=>$health,
        'worker_command'=>'/usr/local/bin/php '.escapeshellarg(STONEFELLOW_ROOT.'/phone-test-mode-worker.php').' --loop',
        'run'=>$run??($last?vp3_phone_test_view_v1($pdo,$last,$now):null)]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){
    if(($action??'')==='tab'&&request_performance_poll_busy_v1($error)){
        header('Retry-After: 2');http_response_code(409);
        echo json_encode(['ok'=>false,'error'=>'Tab check deferred while the account is busy.']);exit;
    }
    $code=$error instanceof VP3PhoneWorkspaceException?$error->httpStatus:(in_array($error->getCode(),[403,404,405,409,413,415,419,422,429,503],true)?$error->getCode():503);
    if($code===503)error_log(json_encode(['event'=>'phone_test_mode_unavailable','class'=>get_class($error),'file'=>basename($error->getFile()),'line'=>$error->getLine()]));
    http_response_code($code);echo json_encode(['ok'=>false,'error'=>$code===503?'TEST MODE is unavailable. Check Database Upgrade and the server worker.':$error->getMessage()]);}
