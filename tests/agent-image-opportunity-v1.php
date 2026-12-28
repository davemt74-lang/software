<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-image-opportunity-'.bin2hex(random_bytes(8)));
register_shutdown_function(static function():void{
    if(!is_dir(STONEFELLOW_ROOT))return;
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){
        $entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());
    }
    rmdir(STONEFELLOW_ROOT);
});
define('VP3_IMAGE_OPPORTUNITY_FIXTURE',true);
require __DIR__.'/agent-initiative-brainstorm-specialist-v1.php';
require_once dirname(__DIR__).'/includes/agent-image-concept-actions.php';
require_once dirname(__DIR__).'/includes/agent-coordination-chat-v1.php';
require_once dirname(__DIR__).'/includes/chat-image-studio-v1.php';
$project=static fn()=>vp3_coordination_chat_history_v1($pdo,$owner,7,$chat,[$post])[0];
$projected=$project();
$approval=json_decode($projected['context_json'],true)['image_opportunity_v1']??null;
canvas_pipeline_check(str_contains($projected['message'],'High priority · Image Generator')&&strlen((string)$approval)===64
    &&!str_contains($post['context_json'],'image_opportunity_v1'),'the original saved event acquires a verified image button on replay');
$ref=['message'=>(int)$post['id'],'opportunity'=>$approval];
if(defined('VP3_IMAGE_SUGGESTION_EXPORT'))return;
$rejectImage=static function(callable $fn,int $code,string $label):void{
    try{$fn();}catch(Throwable $e){if($e->getCode()===$code){canvas_pipeline_check(true,$label);return;}throw $e;}
    throw new LogicException($label);
};
$queue=static fn($proposal)=>vp3_image_concept_queue($pdo,$owner,7,$chat,$proposal);
$rejectImage(fn()=>$queue(['opportunity'=>str_repeat('f',64)]+$ref),409,'a stale approval cannot authorize another image');
$pipelineRuntimePlan=['route'=>'homeserver','effective_preference'=>'homeserver_only','cloud'=>['ready'=>true]];
$rejectImage(fn()=>$queue($ref),503,'the local-only Agent cannot send a prompt to the Cloud');
$pipelineRuntimePlan=['route'=>'homeserver','effective_preference'=>'auto','allow_vp3_fallback'=>true,
    'cloud'=>['ready'=>true],'home'=>['cloud_allowed'=>true]];
$job=$queue($ref);
canvas_pipeline_check($job['status']==='queued'&&$job['prompt']===$idea['objective']
    &&$queue($ref)['id']===$job['id'],'automatic Chat with permitted Cloud images admits one reviewed objective and reuses the same job');
$calls=0;
$advance=static function($message)use($pdo,$owner,$chat,$job,&$calls){
    return vp3_image_concept_advance_v1($pdo,$owner,7,$chat,$message,$job['id'],static function($url,$body)use(&$calls){
        $calls++;return image_fixture_response_v1($body['size']);
    });
};
$rejectImage(fn()=>$advance($ref['message']+1),404,'the job cannot be started from an unrelated message');
require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';
require __DIR__.'/fixtures/owner-alert-install-v3.php';
install_alert_target_v3($pdo,(int)$owner['id']);
$finished=$advance($ref['message']);
canvas_pipeline_check($finished['status']==='completed'&&$advance($ref['message'])['status']==='completed'
    &&$calls===1&&$queue($ref)['status']==='completed','open Chat advances the exact job once and a delayed retry cannot repeat billing');
$posted=$pdo->query('SELECT context_json FROM chat_messages WHERE conversation_id='.$chat.' ORDER BY id DESC LIMIT 1')->fetchColumn();
$result=json_decode($posted,true);
canvas_pipeline_check($result['image_concept_message_id']===$ref['message']&&count($result['canvas_media']['asset_ids'])===1,
    'one separate image post links back to the original suggestion');
$notice=$pdo->query("SELECT * FROM vp3_main_pending_v2 WHERE kind='image_ready'")->fetchAll(PDO::FETCH_ASSOC);
canvas_pipeline_check(count($notice)===1&&$notice[0]['source_ref']===$job['id'],'completed concept and delayed retries produce a single private alert');
$target=['owner_user_id'=>(int)$owner['id'],'agent_id'=>7,'conversation_id'=>$chat,'allow_preview'=>1];
$imageAlert=vp3_main_native_v2($pdo,$target,$notice[0],time());
canvas_pipeline_check(($imageAlert['conversation']??null)===$chat&&str_contains($imageAlert['body'],'image is ready'),
    'image completion resolves the generated file and private destination on the current grant');
vp3_opportunity_action($pdo,$owner,7,$chat,['action'=>'dismiss','id'=>$idea['id'],'revision'=>$idea['revision']]);
$rejectImage(fn()=>$queue($ref),409,'dismissing the opportunity revokes the old action');
canvas_pipeline_check(!isset(json_decode($project()['context_json'],true)['image_opportunity_v1']),'the old button disappears on replay');
echo "IMAGE_OPPORTUNITY=PASS\n";
