<?php
declare(strict_types=1);
define('VP3_IMAGE_SUGGESTION_EXPORT',true);
require __DIR__.'/agent-image-visual-findings-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';
require __DIR__.'/fixtures/owner-alert-install-v3.php';
install_alert_target_v3($pdo,(int)$owner['id']);
$state=static fn()=>vp3_image_auto_state_v1($pdo,$owner,7,11);
canvas_pipeline_check($state()===['enabled'=>true],'a ready auto-create route is available to the owner');
$originalRoute=$pipelineRuntimePlan??null;
$pipelineRuntimePlan=['route'=>'homeserver','effective_preference'=>'auto','allow_vp3_fallback'=>true,
    'cloud'=>['ready'=>true],'home'=>['cloud_allowed'=>true]];
canvas_pipeline_check($state()['enabled']&&str_contains($state()['blocked'],'VP3 Cloud'),
    'the owner sees why the manual fallback cannot be used for automatic generation');
$pipelineRuntimePlan=$originalRoute;
$append=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant','An older test idea',?)");
$closed=$context;
$closed['initiative_work']['followthrough']['state']='closed';
for($i=0;$i<25;++$i)$append->execute([json_encode($closed,JSON_THROW_ON_ERROR)]);
$broken=$context;
unset($broken['initiative_work']['followthrough']['reply_ref']);
$append->execute([json_encode($broken,JSON_THROW_ON_ERROR)]);
$scan=static fn()=>vp3_image_auto_scan($pdo,$owner,7,11,$pref);
canvas_pipeline_check($scan(),'closed and incomplete suggestions cannot hide an earlier open concept');
$job=vp3_image_concept_queue($pdo,$owner,7,11,$approval);
$runId=$job['job_id'];
if(in_array('--after-dispatch',$argv,true)){
    $calls=0;
    $provider=static function()use($pdo,$owner,$runId,&$calls){
        ++$calls;
        $pdo->prepare("UPDATE agent_workflow_runs SET lease_expires_at='2001-01-01 00:00:00' WHERE id=?")->execute([$runId]);
        agent_job_recover_expired_v1900($pdo,$owner,1,$runId);
        throw new RuntimeException('provider_outcome_unconfirmed');
    };
    $advance=static fn()=>vp3_image_concept_advance_v1($pdo,$owner,7,11,$message,$job['id'],$provider);
    $lost=$advance();
    canvas_pipeline_check($lost['status']==='failed'&&$lost['provider_started']&&$advance()['status']==='failed'
        &&!$scan()&&$calls===1&&(int)$pdo->query("SELECT COUNT(*) FROM vp3_main_pending_v2 WHERE kind='image_ready'")->fetchColumn()===0,
        'a lost response after dispatch fails once without replay or a false completion alert');
    return;
}
$claim=agent_job_claim_run_v1900($pdo,$owner,$runId,'cloud',agent_worker_cloud_worker_id_v1910(1),300);
canvas_pipeline_check($claim&&!$scan(),'another scan does not duplicate the active request');
$pdo->prepare("UPDATE agent_workflow_runs SET lease_expires_at='2001-01-01 00:00:00' WHERE id=?")->execute([$runId]);
$calls=0;
$advance=static function()use($pdo,$owner,$message,$job,&$calls){
    return vp3_image_concept_advance_v1($pdo,$owner,7,11,$message,$job['id'],static function($url,$body)use(&$calls){
        $calls++;
        return image_fixture_response_v1($body['size']);
    });
};
$waiting=$advance();
canvas_pipeline_check($waiting['status']==='queued'&&$calls===0&&!$scan(),
    'the expired lease requeues the same automatic job with a delay and no provider call');
$pdo->prepare("UPDATE agent_workflow_runs SET next_attempt_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$runId]);
$pdo->prepare("UPDATE agent_workflow_actions SET available_at=CURRENT_TIMESTAMP WHERE run_id=?")->execute([$runId]);
$finished=$advance();
canvas_pipeline_check($finished['status']==='completed'&&$advance()['status']==='completed'&&!$scan()&&$calls===1,
    'an automatic request interrupted before dispatch recovers with only one provider call');
canvas_pipeline_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_main_pending_v2 WHERE kind='image_ready'")->fetchColumn()===1
    &&(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE conversation_id=11 AND JSON_EXTRACT(context_json,'$.image_concept_message_id')=".$message)->fetchColumn()===1,
    'one automatic completion creates one owner alert and one image on the original timeline');
$dir=media_studio_ensure_user_root(1);
foreach(glob($dir.'/generated-*.png') as $file)unlink($file);
rmdir($dir);rmdir(dirname($dir));
echo "IMAGE_AUTO_RECOVERY=PASS\n";
