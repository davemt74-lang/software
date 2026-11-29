<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/extension-device-auth-v2001.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
require_once dirname(__DIR__).'/includes/browser-page-auto-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
vp3_extension_apply_cors_v2001();
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-VP3-Extension-Version, X-VP3-Contract-Version');
header('Access-Control-Allow-Methods: POST, OPTIONS');
function browser_page_json_v1(int $status,array $body=[]): never {if(($body['ok']??true)===false&&is_string($body['error']??null)){$body['error']=['code'=>$body['code']??match($status){401=>'authentication_required',403=>'capability_denied',404=>'not_found',409=>'source_changed',429=>'rate_limited',default=>'page_action_unavailable'},'message'=>$body['error']];unset($body['code']);}http_response_code($status);if($status!==204)echo json_encode($body,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
if(($_SERVER['REQUEST_METHOD']??'')==='OPTIONS')browser_page_json_v1(204);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')browser_page_json_v1(405,['ok'=>false,'error'=>'POST required.']);
if(($_SERVER['HTTP_X_VP3_CONTRACT_VERSION']??'')!=='1')browser_page_json_v1(422,['ok'=>false,'error'=>'Update Browser Companion.']);
try{
    $raw=(string)file_get_contents('php://input');if(strlen($raw)>500000)throw new DomainException('Selected page request is too large.',413);
    $input=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input))throw new DomainException('A selected page request is required.',422);
    $action=$input['action']??'';if(!is_string($action)||!in_array($action,['options','history','prepare','status','analyze','save','auto_list','auto_enable','auto_pause','auto_prepare','auto_analyze','auto_cancel'],true))throw new DomainException('Choose a page action.',422);
    $keys=['action','agent_id','conversation_id'];$keys=array_merge($keys,match($action){'prepare'=>['request_id','source'],'status'=>['id'],'analyze'=>['id','image','timezone','confirmed'],'save'=>['id','kind','fields','confirmed'],'auto_enable'=>['site','daily_limit','interval_seconds','request_id','confirmed'],'auto_pause'=>['grant_id'],'auto_prepare'=>['grant_id','generation','source','request_id'],'auto_analyze'=>['grant_id','generation','id','timezone'],'auto_cancel'=>['id'],default=>[]});
    if(array_diff(array_keys($input),$keys))throw new DomainException('Unsupported page action fields.',422);
    foreach(['agent_id','conversation_id'] as $key)if(!is_int($input[$key]??null)||$input[$key]<0)throw new DomainException('Choose an exact Agent and Chat.',422);
    if(in_array($action,['analyze','save','auto_enable'],true)&&($input['confirmed']??null)!==true)throw new DomainException('Review and confirm this action.',422);
    $pdo=db();if(!$pdo)throw new DomainException('Storage is unavailable.',503);
    $session=vp3_extension_session_authenticate_v2001($pdo);if(!$session)throw new DomainException('Connect Browser Companion to VP3.',401);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([(int)$session['user_id']]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user||empty($user['is_active']))throw new DomainException('The connected account is unavailable.',403);
    $user['roles']=user_account_types_for_user_id((int)$user['id'],(string)($user['role']??''));
    $agent=vp3_agent_chat_resolve_agent_v380($pdo,$user,$input['agent_id']);$chat=$input['conversation_id'];
    $current=static function()use($pdo,$session,$user,$input,$action):bool{
        $fresh=vp3_extension_session_authenticate_v2001($pdo);
        if(!$fresh||(int)$fresh['user_id']!==(int)$user['id']||(string)$fresh['device_id']!==(string)$session['device_id']||!vp3_extension_session_has_capability_v2001($fresh,'agent.message'))return false;
        $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([(int)$user['id']]);$live=$q->fetch(PDO::FETCH_ASSOC);if(!$live||empty($live['is_active']))return false;
        $live['roles']=user_account_types_for_user_id((int)$live['id'],(string)($live['role']??''));if(!has_permission('chat.access',$live))return false;
        if($action==='save'){
            $kind=$input['kind']??'';
            if($kind==='knowledge'&&(!vp3_extension_session_has_capability_v2001($fresh,'knowledge.write')||(!personal_capability_has_v242('personal_knowledge.manage',$live)||!personal_capability_has_v242('personal_knowledge.access',$live))))return false;
            if($kind==='task'&&(!vp3_extension_session_has_capability_v2001($fresh,'task.propose')||!personal_capability_has_v242('agent_brain.access',$live)))return false;
            if(in_array($kind,['calendar','reminder'],true)&&!has_permission('account.access',$live))return false;
        }return true;
    };
    browser_page_scope_v1($pdo,$user,$session,$agent,$chat,$current);
    if($action==='options'){
        require_once dirname(__DIR__).'/includes/agent-specialist-management-v1.php';
        $specialists=[];
        foreach(['curiosity','research'] as $specialist)$specialists[$specialist]=(bool)vp3_specialist_management_access_v1($pdo,$user,$specialist,false)['allowed'];
        $knowledge=vp3_extension_session_has_capability_v2001($session,'knowledge.write')&&personal_capability_has_v242('personal_knowledge.manage',$user)&&personal_capability_has_v242('personal_knowledge.access',$user);
        $result=['contract'=>BROWSER_PAGE_CAPTURE_V1,'agent_id'=>vp3_agent_chat_agent_id_v380($agent),'timezone'=>user_calendar_default_timezone_v1300($pdo,$user),'specialists'=>$specialists,
            'knowledge'=>$knowledge,'folders'=>$knowledge?personal_knowledge_folders($pdo,$user):[],
            'annotation'=>vp3_extension_session_has_capability_v2001($session,'team.share.create'),
            'annotation_specialist'=>vp3_annotation_access_v1($pdo,$user),
            'annotation_background'=>vp3_annotation_access_v1($pdo,$user,true),
            'task'=>vp3_extension_session_has_capability_v2001($session,'task.propose')&&personal_capability_has_v242('agent_brain.access',$user),
            'calendar'=>has_permission('account.access',$user),'ready'=>table_exists('browser_page_captures_v1')];
    }elseif($action==='history'){
        if(!table_exists('browser_page_captures_v1'))throw new DomainException('Run Database Upgrade to enable selected page actions.',503);
        $sql='SELECT * FROM browser_page_captures_v1 WHERE owner_user_id=? AND device_id=? AND agent_id=?'.($chat>0?' AND conversation_id=?':'').' ORDER BY created_epoch DESC,id DESC LIMIT 20';
        $args=[(int)$user['id'],(string)$session['device_id'],vp3_agent_chat_agent_id_v380($agent)];if($chat>0)$args[]=$chat;
        $q=$pdo->prepare($sql);$q->execute($args);$items=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){if(!vp3_agent_chat_conversation_v380($pdo,(int)$row['conversation_id'],(int)$user['id'],$agent))continue;$source=json_decode(ai_decrypt_secret($row['source_enc']),true,32,JSON_THROW_ON_ERROR);$items[]=['id'=>$row['id'],'title'=>$source['title'],'state'=>$row['state'],'conversation_id'=>(int)$row['conversation_id'],'created_epoch'=>(int)$row['created_epoch']];}
        $result=['contract'=>BROWSER_PAGE_CAPTURE_V1,'items'=>$items];
    }elseif($action==='auto_list')$result=browser_page_auto_list_v1($pdo,$user,$session);
    elseif($action==='auto_enable')$result=browser_page_auto_enable_v1($pdo,$user,$session,$agent,$chat,$input,$current);
    elseif($action==='auto_pause')$result=browser_page_auto_pause_v1($pdo,$user,$session,isset($input['grant_id'])?(string)$input['grant_id']:null);
    elseif($action==='auto_prepare')$result=browser_page_auto_prepare_v1($pdo,$user,$session,$agent,$chat,$input,$current);
    elseif($action==='prepare')$result=browser_page_prepare_v1($pdo,$user,$session,$agent,$input,$current);
    else{
        if(!is_string($input['id']??null)||$chat<1)throw new DomainException('Choose a saved selection in this Chat.',422);
        $row=browser_page_row_v1($pdo,$user,$session,$agent,$input['id'],$current);if((int)$row['conversation_id']!==$chat)throw new DomainException('The selected Chat changed.',409);
        $result=match($action){'status'=>browser_page_status_v1($pdo,$user,$session,$agent,$input['id'],$current),'analyze'=>browser_page_analyze_v1($pdo,$user,$session,$agent,$input['id'],$input,$current),
            'auto_analyze'=>browser_page_analyze_v1($pdo,$user,$session,$agent,$input['id'],$input,$current,null,BrowserPageAutomaticDispatchV1::resolve($pdo,$user,$session,$agent,$chat,$input['id'],(string)($input['grant_id']??''),(string)($input['generation']??''),$current)),
            'auto_cancel'=>browser_page_auto_cancel_v1($pdo,$user,$session,$agent,$input['id'],$current),
            'save'=>is_string($input['kind']??null)&&is_array($input['fields']??null)&&!array_is_list($input['fields'])?browser_page_save_v1($pdo,$user,$session,$agent,$input['id'],$input['kind'],$input['fields'],$current):throw new DomainException('Review the action fields.',422)};
    }
    if(!$current())throw new DomainException('Browser access changed.',403);
    browser_page_json_v1(200,['ok'=>true]+$result);
}catch(VP3ExtensionSecurityExceptionV2001 $e){browser_page_json_v1($e->httpStatus,['ok'=>false,'error'=>$e->getMessage(),'code'=>$e->apiCode]);}
catch(DomainException $e){$code=(int)$e->getCode();browser_page_json_v1(in_array($code,[401,403,404,409,413,422,429,503],true)?$code:422,['ok'=>false,'error'=>$e->getMessage()]);}
catch(JsonException){browser_page_json_v1(422,['ok'=>false,'error'=>'The selected page request is malformed.']);}
catch(Throwable $e){error_log('VP3 selected page action failed: '.get_class($e));browser_page_json_v1(503,['ok'=>false,'error'=>'The page action could not be confirmed. Review its saved status before retrying.']);}
