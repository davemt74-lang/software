<?php
declare(strict_types=1);
// Diagnostics must not trigger the request-time workers they measure.
// The normal bootstrap still enforces account, subscription and permission gates.
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
require_once dirname(__DIR__).'/includes/schema-metadata.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

function vp3_ddd_tests_reply_v10(int $status,array $payload=[]):never
{
    http_response_code($status);
    echo json_encode(['ok'=>$status===200]+$payload,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){
    header('Allow: POST');
    vp3_ddd_tests_reply_v10(405);
}
$user=current_user();
$token=$_POST['csrf_token']??null;
$binding=$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??'';
if(!$user||($_POST['owner']??null)!==(string)$user['id']||!has_permission('chat.access',$user)
    ||!has_permission('account.access',$user)||vp3_participant_scope_v1()!==null
    ||$binding===''||!hash_equals(vp3_catch_up_page_binding_v1($user),$binding))vp3_ddd_tests_reply_v10(403);
if(!is_string($token)||$token===''||!hash_equals(csrf_token(),$token))vp3_ddd_tests_reply_v10(419);
$agent=filter_var($_POST['agent']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
$chat=filter_var($_POST['chat']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$action=$_POST['action']??null;$mode=$_POST['mode']??'';$minutes=$_POST['minutes']??'';$id=$_POST['id']??'';
if($_GET||$_FILES||array_diff(array_keys($_POST),['action','owner','agent','chat','csrf_token','mode','minutes','id'])
    ||$chat===false||$agent===false||$_POST['chat']!==(string)$chat||$_POST['agent']!==(string)$agent
    ||!in_array($action,['status','start','cancel'],true)
    ||!is_string($id)||($id!==''&&!preg_match('/^[a-f0-9]{24}$/D',$id))||($action==='cancel'&&$id==='')
    ||($action==='status'&&$id!=='')||($action==='start'
        ?(!in_array($mode,['open','closed'],true)||!in_array($minutes,['30','35','40','45'],true))
        :($mode!==''||$minutes!=='')))vp3_ddd_tests_reply_v10(422);
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
try{
    $db=db();
    $data=schema_metadata_review_v1($db,static fn()=>vp3_initiative_in_scope_v1($user,$agent,
        static fn()=>vp3_ddd_tests_v10($db,$user,$agent,$chat,$action,$mode,(int)$minutes,$id)));
    if(schema_metadata_table_exists($db,'music_provider_ops_receipts_v2')){
        require_once dirname(__DIR__).'/includes/stoneward-operations-v1.php';
        $feed=vp3_main_feed_v1($db,(int)$user['id'],false);
        if($feed&&$agent===$feed['agent_id']&&$chat===$feed['conversation_id'])
            try{$data['siteChecks']=sw_ops_diagnostics($db,(int)$user['id'],$data);}
            catch(Throwable){$data['site_checks_unavailable']=true;}
    }
    vp3_ddd_tests_reply_v10(200,compact('agent','chat','data')+['owner'=>(int)$user['id']]);
}catch(Throwable $error){
    $code=(int)$error->getCode();
    vp3_ddd_tests_reply_v10(in_array($code,[403,404,409,422],true)?$code:503);
}
