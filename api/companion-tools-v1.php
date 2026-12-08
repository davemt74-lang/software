<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/companion-contact-card.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
vp3_phone_http_headers_v1();
try{
    vp3_phone_http_transport_v1();
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('Use POST.',405);
    $in=vp3_phone_http_json_v1([],['remote_publish'=>51000,'card_extract'=>1410000,'card_save'=>1410000]);
    $action=$in['action']??'';$db=db();if(!$db)throw new RuntimeException('Storage unavailable.',503);
    if(defined('VP3_COMPANION_REMOTE_HOLDER')){
        if(!in_array($action,['remote_read','remote_command'],true)||($_SERVER['HTTP_X_VP3_PHONE']??'')!=='1'||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin'||(!empty($_SERVER['HTTP_ORIGIN'])&&$_SERVER['HTTP_ORIGIN']!==(vp3_phone_http_secure_v1()?'https://':'http://').$_SERVER['HTTP_HOST']))throw new RuntimeException('Open the remote in your companion.',403);
        $scope=vp3_phone_agent_workspace_scope_v1($db,current_user(),(string)($_COOKIE['vp3_phone_device_v1']??''),vp3_phone_agent_workspace_id_v1($in['device_id']??null));
        $user=$scope['user'];
    }else{
        $user=vp3_phone_agent_workspace_owner_v1($db,current_user());
        if(!is_string($in['csrf']??null)||!hash_equals(csrf_token(),$in['csrf'])||($in['owner']??null)!==(int)$user['id'])throw new RuntimeException('Refresh your owner session.',419);
        if(!in_array($action,['remote_close','remote_publish','card_read','card_match','card_save','card_extract'],true))throw new RuntimeException('Unknown action.',422);
    }
    $owner=(int)$user['id'];if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if($action==='remote_command'){
        $out=section12_owner_transaction($db,$owner,function()use($db,$owner,$scope,$action,$in){
            vp3_phone_agent_workspace_scope_current_v1($db,$scope,true);
            $grant=['device'=>$scope['device']['id'],'grant'=>$scope['enrollment']['grant_id'],'revision'=>(int)$scope['enrollment']['revision']];
            return vp3_remote_state($db,$owner,$action,$in,time(),$grant);
        });
    }elseif(str_starts_with($action,'remote_'))$out=vp3_remote_state($db,$owner,$action,$in,time());
    elseif($action==='card_extract')$out=vp3_card_extract($user,$in['image']??'');
    elseif($action==='card_read')$out=vp3_card_read($db,$owner,(int)($in['contact_id']??0),(int)($in['before']??0));
    elseif($action==='card_save')$out=vp3_card_save($db,$owner,$in);
    else{
        $r=vp3_card_match($db,$owner,vp3_card_fields($in));
        $out=['match'=>$r?['name'=>$r['name'],'company'=>$r['company'],'phone'=>$r['phone'],'email'=>$r['email'],'revision'=>section12_revision($r)]:null];
    }
    vp3_phone_http_send_v1($out);
}catch(Throwable $e){
    $code=(int)$e->getCode();
    if($e instanceof PDOException||!in_array($code,[400,401,403,405,409,413,415,419,422,503],true)){http_response_code(503);echo '{"ok":false,"error":"Storage unavailable. Check Database Upgrade."}';}
    else{http_response_code($code);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);}
}
