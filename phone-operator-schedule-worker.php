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
    $pdo=db();
    $counts=['prepared'=>0,'blocked'=>0,'missed'=>0,'review'=>0,'errors'=>0];
    // A failed phase stays visible to cron while independent receipts keep moving.
    $run=static function(string $phase,callable $work)use(&$counts){
        try{
            $result=$work();
            $counts['errors']+=(int)($result['errors']??0);
            return $result;
        }catch(Throwable){
            ++$counts['errors'];
            $counts['failed_phases'][]=$phase;
            return null;
        }
    };
    $prepared=$run('prepare',fn()=>vp3_operator_occurrences_tick_v1($pdo,time()));
    foreach(['prepared','blocked','missed','review'] as $key)$counts[$key]=$prepared[$key]??0;
    if($mode==='dispatch'){
        require_once __DIR__.'/includes/agent-operator-dispatch-worker-v1.php';
        $sourceBudget=null;
        $dispatch=static function(int $afterEvent=0)use($pdo,$run,&$counts,&$sourceBudget){
            $result=$run('dispatch',static function()use($pdo,$afterEvent,&$sourceBudget){
                return vp3_operator_dispatch_tick_v1($pdo,'vp3_operator_submit_scheduled_v1',null,$afterEvent,$sourceBudget);
            });
            if($result!==null){
                foreach($result as $key=>$value)$counts['dispatch'][$key]=($counts['dispatch'][$key]??0)+$value;
                $counts['errors']+=$result['uncertain'];
            }
        };
        $dispatch();
    }
    require_once __DIR__.'/includes/agent-operator-outcome-chat-v1.php';
    $expired=$run('expiry',fn()=>vp3_operator_expire_prepared_v1($pdo,time()));
    $counts['missed']+=(int)$expired;
    $notices=$run('chat',fn()=>vp3_operator_outcome_chat_tick_v1($pdo,time()));
    $counts['chat_delivered']=$notices['delivered']??0;
    $counts['chat_deferred']=$notices['deferred']??0;
    require_once __DIR__.'/includes/agent-github-escalations-schema-v1.php';
    if($mode==='dispatch'){
        // Every optional producer creates a new Calendar event. Dispatch only those
        // new events on the second pass, under the same worker verification budget.
        $lastEvent=$run('calendar_cursor',fn()=>(int)$pdo->query('SELECT MAX(id) FROM user_calendar_events')->fetchColumn());
        require_once __DIR__.'/includes/agent-operator-outreach-v1.php';
        require_once __DIR__.'/includes/phone-agent-email-calls-schema-v1.php';
        $producers=[
            'outreach'=>static function()use($pdo){
                if(vp3_operator_outreach_schema_ready_v1($pdo))return vp3_operator_outreach_tick_v1($pdo,time());
                if(schema_metadata_table_exists($pdo,'phone_operator_agendas_v1'))throw new RuntimeException('Incomplete outreach upgrade.');
                return null;
            },
            'email_calls'=>static function()use($pdo){
                if(!vp3_phone_agent_email_calls_ready_v1($pdo))return null;
                require_once __DIR__.'/includes/phone-agent-email-call-sources-v1.php';
                return vp3_phone_agent_email_call_sweep_v1($pdo,time());
            },
            'github_calls'=>static function()use($pdo){
                if(!vp3_github_escalations_ready_v1($pdo))return null;
                require_once __DIR__.'/includes/agent-operator-owner-github-v1.php';
                return vp3_github_owner_call_sweep_v1($pdo,time());
            }
        ];
        $newCalls=0;
        foreach($producers as $phase=>$producer){
            $result=$run($phase,$producer);
            if($result!==null){
                $counts[$phase]=$result;
                $newCalls+=$result['prepared'];
            }
        }
        if($newCalls>0&&$lastEvent!==null)$dispatch($lastEvent);
    }
    $githubReceipts=$run('github_receipts',static function()use($pdo){
        if(!vp3_github_escalations_ready_v1($pdo))return null;
        require_once __DIR__.'/includes/agent-operator-owner-github-v1.php';
        return vp3_operator_owner_github_notices_v1($pdo,time());
    });
    if($githubReceipts!==null)$counts['github_receipts']=$githubReceipts;
    vp3_phone_worker_observe_v1(true,$counts['errors']?'failed':'completed',$mode);
    echo json_encode($counts,JSON_THROW_ON_ERROR).PHP_EOL;
    exit($counts['errors']?1:0);
}catch(Throwable){if($option!=='--preview-dispatch')vp3_phone_worker_observe_v1(true,'failed',$mode);fwrite(STDERR,"Operator schedule worker unavailable. Check the Cloud upgrade.\n");exit(1);}
