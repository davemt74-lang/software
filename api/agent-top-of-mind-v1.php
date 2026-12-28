<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-top-of-mind-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
try{
    if($_SERVER['REQUEST_METHOD']!=='GET')throw new RuntimeException('Use a status read.',405);
    $user=current_user();
    if(!$user||!has_permission('chat.access',$user))throw new RuntimeException('Agent access is unavailable.',403);
    $binding=(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??'');
    if($binding===''||!hash_equals(vp3_catch_up_page_binding_v1($user),$binding))throw new RuntimeException('Your Agent session changed.',403);
    $agent=filter_var($_GET['agent_id']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $cid=filter_var($_GET['conversation_id']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($agent===false||$cid===false)throw new RuntimeException('Choose an exact Agent and conversation.',422);
    $view=$_GET['view']??'';
    if(!is_string($view)||!in_array($view,['','work','engagements'],true))throw new RuntimeException('Choose an exact status view.',422);
    $scope=$_GET['scope']??'';
    if(!in_array($scope,['','chat'],true)||($scope==='chat'&&!array_key_exists('conversation_id',$_GET)))
        throw new RuntimeException('Choose an exact Chat scope.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if($view==='engagements'){
        $specialist=$_GET['specialist']??'';
        $before=filter_var($_GET['before']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if($cid<1||$scope!=='chat'||!is_string($specialist)||$before===false){
            throw new RuntimeException('Choose an exact Chat and engagement page.',422);
        }
        $state=vp3_top_of_mind_engagements_v1(db(),$user,$agent,$cid,$specialist,$before);
    }else{
        $stage='access';
        $state=$view==='work'?vp3_top_of_mind_work_v1(db(),$user,$agent,$cid,$scope==='chat',stage:$stage)
            :vp3_top_of_mind_v1(db(),$user,$agent,$cid,$scope==='chat',stage:$stage);
    }
    $issues=($state['report_issues']??[])+($state['specialist_issues']??[]);
    if($issues){
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::issue('partial');
        header('X-VP3-Work-Stage: '.(!empty($state['report_issues'])?'report':'specialists'));
        header('X-VP3-Work-Component: '.implode(',',array_keys($issues)));
        header('X-VP3-Work-Failure: '.reset($issues));
    }
    $stage='encoding';
    $state['working_attention_binding']=$binding;
    echo json_encode(['ok'=>true,'state'=>$state],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}catch(Throwable $error){
    $status=in_array($error->getCode(),[403,405,409,422,503],true)?(int)$error->getCode():503;
    if($status===503&&isset($stage)&&$view!=='engagements'){
        // Only a fixed stage and coarse failure class may leave the server.
        // Preserve the error status and never present a failed read as idle.
        $fault=vp3_initiative_coordination_failure_v1($error,'work_status');
        header('X-VP3-Work-Stage: '.$stage);
        header('X-VP3-Work-Failure: '.$fault['code']);
    }
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>$status===403?'Your Agent session or access changed.':'Top of Mind could not be refreshed.'],JSON_UNESCAPED_SLASHES);
}
