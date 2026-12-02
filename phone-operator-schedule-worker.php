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
    $counts=vp3_operator_occurrences_tick_v1(db(),time());
    if($mode==='dispatch'){
        require_once __DIR__.'/includes/agent-operator-dispatch-worker-v1.php';
        require_once __DIR__.'/includes/agent-operator-outreach-v1.php';
        if(vp3_operator_outreach_schema_ready_v1(db())){
            $counts['outreach']=vp3_operator_outreach_tick_v1(db(),time());
            $counts['errors']+=$counts['outreach']['errors'];
        }
        require_once __DIR__.'/includes/phone-agent-email-calls-schema-v1.php';
        if(vp3_phone_agent_email_calls_ready_v1(db())){
            require_once __DIR__.'/includes/phone-agent-email-call-sources-v1.php';
            $counts['email_calls']=vp3_phone_agent_email_call_sweep_v1(db(),time());
        }
        require_once __DIR__.'/includes/agent-github-escalations-schema-v1.php';
        if(vp3_github_escalations_ready_v1(db())){
            require_once __DIR__.'/includes/agent-operator-owner-github-v1.php';
            $counts['github_calls']=vp3_github_owner_call_sweep_v1(db(),time());
            $counts['errors']+=$counts['github_calls']['errors'];
        }
        $counts['dispatch']=vp3_operator_dispatch_tick_v1(db(),'vp3_operator_submit_scheduled_v1');
        $counts['errors']+=$counts['dispatch']['errors']+$counts['dispatch']['uncertain'];
    }
    require_once __DIR__.'/includes/agent-operator-outcome-chat-v1.php';
    $counts['missed']+=vp3_operator_expire_prepared_v1(db(),time());
    require_once __DIR__.'/includes/agent-github-escalations-schema-v1.php';
    if(vp3_github_escalations_ready_v1(db())){
        require_once __DIR__.'/includes/agent-operator-owner-github-v1.php';
        $counts['github_receipts']=vp3_operator_owner_github_notices_v1(db(),time());
    }
    $notices=vp3_operator_outcome_chat_tick_v1(db(),time());
    $counts['chat_delivered']=$notices['delivered'];
    $counts['chat_deferred']=$notices['deferred'];
    $counts['errors']+=$notices['errors'];
    vp3_phone_worker_observe_v1(true,$counts['errors']?'failed':'completed',$mode);
    echo json_encode($counts,JSON_THROW_ON_ERROR).PHP_EOL;
    exit($counts['errors']?1:0);
}catch(Throwable){if($option!=='--preview-dispatch')vp3_phone_worker_observe_v1(true,'failed',$mode);fwrite(STDERR,"Operator schedule worker unavailable. Check the Cloud upgrade.\n");exit(1);}
