<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$option=$argv[1]??'';
if(count($argv)>2||!in_array($option,['','--dispatch','--preview-dispatch'],true)){
    fwrite(STDERR,"Usage: php phone-operator-schedule-worker.php [--preview-dispatch|--dispatch]\n");
    exit(2);
}
$mode=$option==='--dispatch'?'dispatch':'prepare';
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/phone-workspace-v1.php';
require_once __DIR__.'/includes/agent-operator-occurrences-v1.php';
require_once __DIR__.'/includes/phone-recording-pipeline-v1.php';
$directory=STONEFELLOW_ROOT.'/private/phone-recordings-v1';
if($option!=='--preview-dispatch'&&!is_dir($directory))@mkdir($directory,0700,true);
try{
    if($option==='--preview-dispatch'){
        require_once __DIR__.'/includes/agent-operator-dispatch-preview-v1.php';
        echo json_encode(['preview'=>vp3_operator_preview_due_v1(db(),time())],JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }
    require_once __DIR__.'/includes/agent-operator-schedule-runner-v1.php';
    $counts=vp3_operator_schedule_run_v1(db(),$mode);
    echo json_encode($counts,JSON_THROW_ON_ERROR).PHP_EOL;
    exit($counts['errors']?1:0);
}catch(Throwable){if($option!=='--preview-dispatch')vp3_phone_worker_observe_v1(true,'failed',$mode);fwrite(STDERR,"Operator schedule worker unavailable. Check the Cloud upgrade.\n");exit(1);}
