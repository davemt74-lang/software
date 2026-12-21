<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/agent-brain-v82.php';
require __DIR__.'/agent-education-signals-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-learning-v1.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
$begin=$checks;
// The underlying worker fixture provides its own payment functions. Supply just its current product here.
if(!function_exists('subscription_schema_ready')){
    function subscription_schema_ready(PDO $pdo): bool{return true;}
    function subscription_current_for_user_id(int $id,PDO $pdo,bool $lock=false): array{return ['id'=>1,'status'=>'active','package_id'=>1,'package_name'=>'Existing package'];}
    function subscription_current(...$args): array{return subscription_current_for_user_id(1,db());}
}
$pdo->exec("CREATE TABLE package_entitlements(package_id INT,capability_key VARCHAR(120),is_enabled INT,limit_value INT,metadata_json TEXT);
    INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),(1,'profile_agent.access',1,NULL,NULL),(1,'transcription.access',1,NULL,NULL);
    CREATE TABLE user_entitlement_grants(id INT PRIMARY KEY,user_id INT,capability_key VARCHAR(120),is_enabled INT,limit_value INT,status VARCHAR(32),starts_at DATETIME,ends_at DATETIME)");
vp3_specialist_management_ensure_schema_v1($pdo);
$mode=static function(string $id,string $mode)use($pdo,$owner):void{
    $state=vp3_specialist_management_state_v1($pdo,$owner);
    vp3_specialist_management_update_v1($pdo,$owner,$id,$state['revision'],['enabled'=>true,'activity_mode'=>$mode]);
};
$resetExercise=static function(array $body=[])use($pdo,$owner,$binding):void{
    $pdo->beginTransaction();
    $row=vp3_discovery_read_v1($pdo,$owner,$binding,true);
    vp3_discovery_store_v1($pdo,$owner,$binding,$row['revision'],$body);
    $pdo->commit();
};
$resetExercise();
$roster=static fn()=>vp3_learning_roster_v1($pdo,$owner);
$history=static fn()=>vp3_learning_diagnostics_v1($pdo,$owner,7,11);
$snapshot=static fn()=>vp3_initiative_in_scope_v1($owner,7,static fn()=>vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding));
canvas_pipeline_check($roster()['reason']==='education_on_request'&&!$snapshot()['learning']['extra'],'Education is opt-in and performs no automatic source selection before activation');
require_once dirname(__DIR__).'/includes/agent-specialist-apps-v5.php';
$mode("education","on_request");
$educationReview=static function()use($pdo,$owner,$binding){
    $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$owner,'education',true));
    return vp3_app_discovery_v5($pdo,$owner,$binding,'education',['stamp'=>$stamp]);
};
try{
    $educationReview();
    throw new LogicException('On-request lessons cannot run proactively.');
}catch(Vp3SpecialistUnavailableV1 $e){
    canvas_pipeline_check($edu('home')['available'],'On-request Education remains available without starting a background lesson');
}
$mode('education','proactive');
$mode('curiosity','proactive');
$policy=$roster();
canvas_pipeline_check($policy['managed']&&$policy['reason']==='ready','Owner enabled both automatic specialists');
$pdo->prepare('INSERT INTO agent_connection_youtube_consent_v1 VALUES (1,?,?)')->execute([VP3_YOUTUBE_CONSENT_POLICY_V1,time()-300]);
// Simulate a fresh view after restoring access. Some backends purge playback on consent removal.
$pdo->prepare('INSERT INTO vp3_youtube_playback_v1(owner_user_id,play_id,message_id,video_id,played_at) VALUES(1,?,?,?,?)')
    ->execute(['00000000-0000-4000-8000-000000000003',$message,$vid,time()]);
$pdo->exec("UPDATE vp3_aff_orders SET returned=0 WHERE placement=1");
$question=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(11,1,'user',?,CURRENT_TIMESTAMP)");
$question->execute(['For workshop preparation, can I learn about studio mic placement and a studio interface?']);
$nowSnapshot=$snapshot();
$review=$nowSnapshot['learning'];

$mediaRef=array_search('media',array_map(static fn($s)=>$s['from'],$review['extra']),true);
$commerceRef=array_search('commerce',array_map(static fn($s)=>$s['from'],$review['extra']),true);
canvas_pipeline_check($mediaRef&&$commerceRef&&count($review['extra'])===2&&$review['coverage']['transcripts']==='unavailable'
    &&!preg_match('/Saved only|Second option|abc_def|Fiction|https:/i',json_encode($review['extra'])),
    'Only the confirmed purchase and actual play supply topics when recording storage is unavailable');
canvas_pipeline_check(!array_diff_key($policy['members'],$review['methods'])&&!array_diff_key($review['methods'],$policy['members']),
    'All and only the authorized proactive specialists contribute methods');
$chatRef='chat-history:11';
canvas_pipeline_check(in_array([$chatRef,$mediaRef],$review['connections'],true)&&in_array([$chatRef,'task:3'],$review['connections'],true),
    'Both the video and the preparation task have a concrete connection to the owner question');
$project=['evidence'=>$nowSnapshot['evidence'],'tools'=>['build'=>['ready'=>true,'source_refs'=>['task:3']],
    'off'=>['ready'=>false,'source_refs'=>['task:3']]]];
$project['evidence']['chat-history:12']=$project['evidence'][$chatRef];
$projects=vp3_learning_brainstorm_v1($project,$policy,11);
canvas_pipeline_check($projects['related_projects'][0]['available_tools']===['build']&&!str_contains(json_encode($projects),'chat-history:12'),
    'Brainstorm and OB1 can propose one joint project with a ready executor in this Chat only');
$limited=$policy;unset($limited['members']['tasks']);
canvas_pipeline_check(!vp3_learning_brainstorm_v1($project,$limited,11)&&!vp3_learning_connections_v1([
    ['from'=>'chat','subject'=>'camera lenses'],['from'=>'tasks','subject'=>'mixing vocals']]),
    'No manufactured links between unrelated sources or disabled specialists');
$before=canvas_pipeline_count('chat_messages');
canvas_pipeline_check(vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='queued','Normal worker schedules the review without a manual exercise request');
$runs=canvas_pipeline_runs('initiative.prepare');$run=(int)end($runs)['id'];$calls=0;
$busy=canvas_pipeline_claim($run);
$savedExercise=['marker'=>'continuing-private-lesson','activity'=>$trial,'from'=>['chat'],'share'=>'Demonstration','teach'=>'Test'];
$pdo->exec("INSERT INTO knowledge_items(id,file_name,file_type,visibility,is_published,created_by_user_id,knowledge_scope)
    VALUES(71011,'continuing-private-lesson','personal_note','private',0,1,'personal')");
$pdo->prepare('INSERT INTO agent_education_lessons_v1(knowledge_id,owner_user_id,agent_id,conversation_id,revision,lesson_json,progress_json,updated_epoch)
    VALUES(71011,1,7,11,5,?,?,?)')->execute([json_encode($savedExercise),json_encode(['attempts'=>[],'checks'=>0,'correct'=>0]),time()+60]);
$pendingView=$edu('home');$review=$educationReview();
canvas_pipeline_check($review['found']>=1&&$pendingView['next']['id']===71011&&$edu('open',['knowledge'=>71011])['item']['version']===5
    &&!str_contains(json_encode($review),'continuing-private-lesson')&&canvas_pipeline_count('chat_messages')===$before,
    'Education resumes exact private practice while Curiosity holds a worker lease, without a new invitation');
$pdo->exec('DELETE FROM agent_education_lessons_v1 WHERE knowledge_id=71011;DELETE FROM knowledge_items WHERE id=71011');
$done=vp3_initiative_execute_v1($pdo,$owner,$busy,static function($prompt,$protocol)use(&$calls,$trial,$demoLesson,$mediaRef,$chatRef){
    ++$calls;$input=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);
    canvas_pipeline_check(in_array([$chatRef,$mediaRef],$input['possible_connections'],true)
        &&$input['selected_activity'][$mediaRef]['subject']==='Mic placement'&&isset($input['specialist_methods']['commerce'])
        &&!str_contains($prompt,'abc_def-123'),'One review considers permitted methods and safe source topics');
    return json_encode(['draft'=>'Compare recording positions.','lesson'=>$demoLesson,
        'lesson_sources'=>[$chatRef,$mediaRef],'discovery'=>$trial],JSON_THROW_ON_ERROR);
},['gmail_http'=>$http],false);
canvas_pipeline_check($done['ok']&&$calls===1&&canvas_pipeline_count('chat_messages')===$before&&$history()['state']==='pending',
    'Single inference produces one deferred, private invitation');
canvas_pipeline_check(vp3_initiative_deliver_pending_v1($pdo,$owner,7)&&!vp3_initiative_deliver_pending_v1($pdo,$owner,7)
    &&canvas_pipeline_count('chat_messages')===$before+1,'Delivery and replay produce exactly one saved Chat post');
$posted=$read();$reports=$history();$latest=$reports['reviews'][0];
canvas_pipeline_check($latest['run']===$run&&$latest['state']==='posted'&&$latest['message_id']===$posted['trial']['message_id']
    &&$latest['connected']>0&&count($latest['selected'])===2&&$latest['coverage']['media']==='ready'
    &&$posted['trial']['material']['resource']['videos'][0]['video_id']===$vid,'Verified receipt points at the right saved post and authorized playback');
canvas_pipeline_check(!preg_match('/abc_def|Studio interface|Mic placement|chat-history:|learn-media:|room noise|PRIVATE_/i',json_encode($reports))
    &&$history()===$reports&&$edu('status')['history']===$reports&&vp3_learning_diagnostics_v1($pdo,$owner,7,12)['reviews']===[],
    'Diagnostics agree in both views and omit private source text, links and other Chats');
canvas_pipeline_check(vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='already_handled',
    'Opening reports or posting the activity does not create a new review');
$nextRun=$run;
$proposal=['output'=>['lesson'=>$demoLesson,'lesson_sources'=>vp3_discovery_basis_v1([$chatRef,$mediaRef],$nowSnapshot),'discovery'=>$trial]];
$reviewOnce=static function(array $candidate,?array $snapshot=null)use($pdo,$owner,$binding,&$nextRun,$nowSnapshot):void{
    $pdo->beginTransaction();
    vp3_discovery_publish_v1($pdo,$owner,$binding,$candidate,++$nextRun,time(),false,$snapshot??$nowSnapshot);
    $pdo->commit();
};
$reviewOnce($proposal);
canvas_pipeline_check($history()['reviews'][0]['state']==='active'&&$read()['revision']===$posted['revision'],
    'A postponed decision leaves the active form and its version intact');
$resetExercise(['next_at'=>time()+120]);
$reviewOnce($proposal);
$cooling=vp3_discovery_read_v1($pdo,$owner,$binding)['body'];
canvas_pipeline_check($cooling['review_after']['revision']===$nowSnapshot['revision']&&$history()['reviews'][0]['state']==='cooldown'
    &&vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='already_handled','Limit delivery and avoid repeated reviews during cooldown');
$cooling['next_at']=$cooling['review_after']['time']=time()-1;
$resetExercise($cooling);
canvas_pipeline_check(vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='queued'
    &&vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='already_handled','One postponed review becomes due once, even with no new message');
foreach(['different'=>'change_format','pass'=>'passed'] as $answer=>$reason){
    $resetExercise(['responses'=>[['answer'=>$answer,'topic'=>$trial['topic'],'kind'=>$trial['kind']]]]);
    $reviewOnce($proposal);
    canvas_pipeline_check($history()['reviews'][0]['state']===$reason&&!$read()['trial'],'Respect owner response '.$answer);
}
$resetExercise();
$forged=$proposal;$forged['output']['lesson_sources']['fake:1']=['revision'=>'invented','from'=>'media'];
$reviewOnce($forged);
canvas_pipeline_check($history()['reviews'][0]['state']==='unverified_sources'&&!$read()['trial'],'Reject a mixed valid and invented basis');
for($i=0;$i<7;$i++)$reviewOnce(['output'=>[]]);
canvas_pipeline_check(count($history()['reviews'])===6&&$history()['reviews'][0]['state']==='no_activity',
    'Only the six most recent decisions remain in private diagnostics');
$reviewOnce($proposal);
$before=canvas_pipeline_count('chat_messages');
$pdo->exec('DELETE FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=1');
canvas_pipeline_check(!vp3_learning_pending_v1($pdo,$owner,$binding)&&$history()['state']==='unverified_sources'&&!$read()['trial'],
    'Removing playback consent suspends the pending activity before delivery');
$mode('media','on_request');
$mode('media','proactive');
canvas_pipeline_check(!vp3_learning_pending_v1($pdo,$owner,$binding)&&$history()['reviews'][0]['state']==='access_changed'
    &&empty(vp3_discovery_read_v1($pdo,$owner,$binding)['body']['trial'])&&canvas_pipeline_count('chat_messages')===$before,
    'Turning a specialist off and back on cannot revive a pending exercise from before the change');
$mode('curiosity','on_request');
canvas_pipeline_check($history()['state']==='curiosity_off'&&!$snapshot()['learning']['extra'],'Curiosity must also permit automatic invitations');
$mode('curiosity','proactive');$mode('education','on_request');
canvas_pipeline_check($history()['state']==='education_on_request'&&!$snapshot()['discovery_ready'],'Education On request cannot create an automatic lesson');
$baseStep=['topic'=>'Studio acoustics','kind'=>'snippet','correct'=>2,'stage'=>'completed'];
canvas_pipeline_check(!vp3_learning_adapt_v1(['learning_progress'=>[['topic'=>'Bass guitar']]],'Bass fishing')
    &&vp3_learning_adapt_v1(['learning_progress'=>[$baseStep]],'Studio acoustics')[0]['next']==='variation',
    'A shared word or an old score alone cannot establish transfer to a new example');
$steps=vp3_learning_adapt_v1(['learning_progress'=>[$baseStep+['last_correct'=>false],$baseStep+['last_correct'=>true,'fresh_example'=>true]]],'Studio acoustics for vocals');
canvas_pipeline_check(array_column($steps,'next')===['worked_example','transfer']&&
    !vp3_learning_guidance_v1(['learning_progress'=>[$baseStep]],'Layout design'),'Only related topics adapt and the latest missed answer takes priority');
$hard=vp3_education_problem_v1($trial,2,['correct'=>2,'last_check'=>['correct'=>true]]);
$guided=vp3_education_problem_v1($trial,3,['correct'=>2,'last_check'=>['correct'=>false]]);
canvas_pipeline_check($hard['level']==='challenge'&&$hard['expected']===55&&$guided['level']==='guided'
    &&$guided['expected']===90&&!isset($missed['problem']['expected'])&&$missed['problem']['level']==='guided',
    'Checks progress to two weighted criteria and return to guided practice after a miss without revealing answers');
canvas_pipeline_check(vp3_education_problem_v1($program,2,['correct'=>2])['level']==='challenge'
    &&vp3_education_problem_v1($program,8,['correct'=>0])['level']==='practice','Attempts alone never increase the difficulty of code exercises');
echo 'INITIATIVE_LEARNING=PASS ('.($checks-$begin).' checks, '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
