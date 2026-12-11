<?php
declare(strict_types=1);

// Actual encrypted capture rows, canonical sources, leased specialists and private delivery.
// Only the already-paid analysis and the physical model response are synthetic.
define('VP3_CURIOSITY_ANALYSIS_FIXTURE',true);
require __DIR__.'/agent-curiosity-analysis-v1.php';
require_once dirname(__DIR__).'/includes/agent-gmail-capture-findings-v1.php';
require_once dirname(__DIR__).'/includes/gmail-email-capture-v1.php';
$captureStart=$checks;
function cc_check(bool $ok,string $message): void {canvas_pipeline_check($ok,$message);}
function cc_reject(callable $fn,string $message): void {
    try{$fn();}catch(RuntimeException|DomainException|InvalidArgumentException $error){
        if($error instanceof PDOException)throw $error;cc_check(true,$message);return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}
$pdo->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,1,'user','Help me review this workshop offer',NULL)");
$without=vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding);
cc_check(!vp3_initiative_opportunity_private_message_v1(json_encode(['skip_brain_archive'=>true]))
    &&vp3_initiative_opportunity_private_message_v1(json_encode(['source'=>'agent_initiative','skip_brain_archive'=>true]),false),
    'Owner recall exclusions remain strict while an assistant report cannot retroactively hide the owner');
cc_check(!vp3_initiative_opportunity_private_message_v1(json_encode(['participant_context'=>['id'=>3]]),false)
    &&!vp3_initiative_opportunity_private_message_v1(json_encode(['agent_context'=>['shared_chat'=>true]]),false),
    'Following participant and nested shared contexts still exclude a turn from private owner history');
gmail_email_capture_install_v1($pdo);
cc_check(vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding)['revision']===$without['revision'],
    'Installing empty capture storage does not invalidate existing Curiosity analysis or manufacture paid work');
$captureMail=['message_id'=>'saved_capture_message','thread_id'=>'saved_capture_thread','subject'=>'Workshop product finding',
    'from'=>'private-sender@example.test','body'=>'RAW_CAPTURE_TEXT_PRIVATE https://private.example/action?token=CAPTURE_PRIVATE_TOKEN','labels'=>['INBOX']];
$captureSource=gmail_email_capture_source_open_v1($owner,gmail_email_capture_source_v1($pdo,$owner,88,str_repeat('d',64),$captureMail));
$captureScope=vp3_curiosity_private_scope_v1($pdo,$owner,7,11);
$captureResult=['coverage'=>'partial','summary'=>'A camera workshop offer may relate to saved preparation work.',
    'extracted_text'=>'RAW_CAPTURE_TEXT_PRIVATE','product_query'=>'Example Camera X2',
    'dates'=>[['title'=>'Workshop review','start_local'=>'2026-12-12T10:00','end_local'=>'','timezone'=>'America/Phoenix','note'=>'Review the date before using it.']]];
function cc_seed(string $name,array $changes=[]): string {
    $pdo=db();$source=$GLOBALS['captureSource'];unset($source['expires']);
    $id=md5($name);$mode=str_contains($name,'photo')?'photo':'text';
    $record=['source'=>$source,'subject'=>$GLOBALS['captureMail']['subject'],'from'=>$GLOBALS['captureMail']['from'],
        'mode'=>$mode,'selected_text'=>$GLOBALS['captureMail']['body'],'image_sha256'=>$mode==='photo'?hash('sha256','fixture-pixels'):null];
    $row=['id'=>$id,'owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>11,'request_key'=>$id,
        'source_hash'=>gmail_email_capture_source_hash_v1($GLOBALS['captureSource'],7,11),'input_hash'=>hash('sha256',$name),
        'state'=>'ready','capture_enc'=>ai_encrypt_secret(json_encode($record,JSON_THROW_ON_ERROR)),
        'answer_enc'=>ai_encrypt_secret('RAW_RECEIVED_CAPTURE_PRIVATE'),'result_enc'=>ai_encrypt_secret(json_encode($GLOBALS['captureResult'],JSON_THROW_ON_ERROR)),
        'reason'=>null,'lease_epoch'=>0,'created_epoch'=>(int)floor(microtime(true)*1000000),'updated_epoch'=>time()];
    $row=array_replace($row,$changes);
    $pdo->prepare('INSERT INTO agent_gmail_captures_v1('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
    return $id;
}
$textId=cc_seed('text finding');$photoId=cc_seed('photo finding');$ref='email-capture:'.$textId;
$findings=vp3_gmail_capture_findings_v1($pdo,$owner,$binding);
cc_check(count($findings)===2&&array_column(array_column($findings,'capture_finding'),'mode')!==[],
    'Ready text and photo interpretations are dedicated source-bound Gmail findings');
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(14,1,NULL,'System capture Chat')");
$systemId=cc_seed('system capture',['agent_id'=>0,'conversation_id'=>14,'source_hash'=>gmail_email_capture_source_hash_v1($captureSource,0,14)]);
$systemBinding=array_replace($binding,['agent_id'=>0,'conversation_id'=>14]);$systemFindings=vp3_gmail_capture_findings_v1($pdo,$owner,$systemBinding);
cc_check(count($systemFindings)===1&&isset($systemFindings['email-capture:'.$systemId]),
    'The system Agent can consume its own exact private saved capture');
cc_check(!isset(vp3_gmail_capture_findings_v1($pdo,$owner,$binding)['email-capture:'.$systemId])
    &&str_contains($systemFindings['email-capture:'.$systemId]['url'],'agent=system&conversation_id=14'),
    'System and named Agents keep separate capture sources and correct native links');
$encoded=json_encode($findings,JSON_THROW_ON_ERROR);
cc_check(!str_contains($encoded,'RAW_CAPTURE_TEXT_PRIVATE')&&!str_contains($encoded,'RAW_RECEIVED_CAPTURE_PRIVATE')
    &&!str_contains($encoded,'CAPTURE_PRIVATE_TOKEN')&&!str_contains($encoded,'private-sender')&&!str_contains($encoded,str_repeat('d',64)),
    'The adapter excludes raw excerpts, received answers, pixels, addresses and Gmail authority');
cc_check($findings[$ref]['capture_finding']['historical']&&$findings[$ref]['capture_finding']['coverage']==='partial'
    &&$findings[$ref]['capture_finding']['preferences_confirmed']===false
    &&str_contains($findings[$ref]['url'],'agent=7&conversation_id=11&email_capture='.$textId),
    'Coverage and historical uncertainty survive, with an exact private source link instead of a claimed preference');
cc_check(vp3_gmail_capture_findings_v1($pdo,$owner,$binding,['task:1'])===[],
    'An exact non-capture source lookup does not scan capture history');
cc_reject(static fn()=>vp3_gmail_capture_findings_v1($pdo,$owner,$binding,['email-capture:not-a-capture']),
    'Malformed exact capture references are rejected');
foreach([[$owner,array_replace($binding,['conversation_id'=>12,'agent_id'=>8])],[$owner,array_replace($binding,['conversation_id'=>99])],
    [['id'=>2,'is_active'=>1],array_replace($binding,['owner_user_id'=>2,'agent_id'=>9,'conversation_id'=>13])]] as [$viewer,$otherBinding]){
    $other=[];try{$other=vp3_gmail_capture_findings_v1($pdo,$viewer,$otherBinding);}catch(RuntimeException $error){if($error->getCode()!==403)throw $error;}
    cc_check($other===[],'A foreign owner, Agent or Chat cannot borrow a capture finding');
}
cc_seed('failed finding',['state'=>'failed']);cc_seed('pending finding',['state'=>'dispatched','lease_epoch'=>time()+300]);
$manualOrigin=$captureSource;unset($manualOrigin['expires']);
$manualRecord=['source'=>$manualOrigin,'subject'=>$captureMail['subject'],'mode'=>'text','kind'=>'annotation','selected_text'=>$captureMail['body'],'note'=>'An owner note, not an AI interpretation.','anchor'=>null];
$manualId=cc_seed('manual owner annotation',['state'=>'saved','capture_enc'=>ai_encrypt_secret(json_encode($manualRecord,JSON_THROW_ON_ERROR)),'answer_enc'=>null,'result_enc'=>null]);
cc_check(vp3_gmail_capture_findings_v1($pdo,$owner,$binding,['email-capture:'.$manualId])===[],
    'A saved owner note cannot enter the Gmail AI-interpretation adapter as a paid analysis');
cc_seed('unreadable finding',['result_enc'=>ai_encrypt_secret(json_encode(array_replace($captureResult,['coverage'=>'unreadable']),JSON_THROW_ON_ERROR))]);
cc_seed('malformed finding',['result_enc'=>ai_encrypt_secret('{"unverified":true}')]);
cc_seed('sensitive finding',['result_enc'=>ai_encrypt_secret(json_encode(array_replace($captureResult,['summary'=>'The password is private.']),JSON_THROW_ON_ERROR))]);
cc_check(count(vp3_gmail_capture_findings_v1($pdo,$owner,$binding))===2,
    'Failed, pending, unreadable, malformed and unsafe passive summaries cannot enter the specialist loop');
$older=cc_seed('older duplicate',['input_hash'=>hash('sha256','text finding'),'created_epoch'=>1]);
cc_check(count(vp3_gmail_capture_findings_v1($pdo,$owner,$binding))===2
    &&vp3_gmail_capture_findings_v1($pdo,$owner,$binding,['email-capture:'.$older])===[],
    'Repeated paid selections contribute one latest interpretation and cannot revive an older planning source');
foreach(['unreadable'=>json_encode(array_replace($captureResult,['coverage'=>'unreadable']),JSON_THROW_ON_ERROR),
    'malformed'=>'{"unverified":true}',
    'unsafe'=>json_encode(array_replace($captureResult,['summary'=>'The password is private.']),JSON_THROW_ON_ERROR)] as $reason=>$answer){
    $newest=cc_seed('unusable duplicate '.$reason,['input_hash'=>hash('sha256','text finding'),'result_enc'=>ai_encrypt_secret($answer)]);
    cc_check(!isset(vp3_gmail_capture_findings_v1($pdo,$owner,$binding)[$ref])
        &&vp3_gmail_capture_findings_v1($pdo,$owner,$binding,[$ref])===[],
        'A newer '.$reason.' interpretation cannot revive a superseded discovery source');
    $pdo->prepare('DELETE FROM agent_gmail_captures_v1 WHERE id=?')->execute([$newest]);
}
$pdo->prepare('UPDATE agent_gmail_captures_v1 SET updated_epoch=? WHERE id=?')->execute([time()-31*86400,$photoId]);
cc_check(count(vp3_gmail_capture_findings_v1($pdo,$owner,$binding))===1
    &&isset(vp3_gmail_capture_findings_v1($pdo,$owner,$binding,['email-capture:'.$photoId])['email-capture:'.$photoId]),
    'Bounded discovery ages historical findings out while exact authorized references remain resolvable');
$pdo->prepare('UPDATE agent_gmail_captures_v1 SET updated_epoch=? WHERE id=?')->execute([time(),$photoId]);
$bad=cc_seed('tampered provenance',['source_hash'=>str_repeat('0',64)]);
cc_check(vp3_gmail_capture_findings_v1($pdo,$owner,$binding,['email-capture:'.$bad])===[],
    'Stored provenance must agree with its exact source hash');
$beforeReads=$httpCalls;$beforeMessages=canvas_pipeline_count('chat_messages');
if(!$mysql)$pdo->exec('PRAGMA query_only=ON');
try{$again=vp3_gmail_capture_findings_v1($pdo,$owner,$binding);}
finally{if(!$mysql)$pdo->exec('PRAGMA query_only=OFF');}
cc_check(count($again)===2&&$httpCalls===$beforeReads&&canvas_pipeline_count('chat_messages')===$beforeMessages,
    'Capture status discovery needs no HTTP, model, DDL, memory write or Chat announcement');

// Exercise actual calendar and Brain retrieval; no copied completion payload is introduced.
$auto=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec("CREATE TABLE user_calendar_events(id $auto,owner_user_id INT,created_by_user_id INT,created_by_agent_id INT,
    title VARCHAR(190),description TEXT,location VARCHAR(500),start_at_utc DATETIME,end_at_utc DATETIME,timezone VARCHAR(80),
    all_day INT,source VARCHAR(32),source_reference VARCHAR(190),status VARCHAR(24),cancelled_at DATETIME,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
$event=user_calendar_create_local_event_v1300($pdo,$owner,['title'=>'Workshop already on calendar','date'=>'2026-12-12','start_time'=>'10:00','end_date'=>'2026-12-12','end_time'=>'11:00','timezone'=>'America/Phoenix'],'user',null,'capture-fixture');
agent_commerce_atomic_pa2($pdo,static function()use($pdo,$owner,$captureScope,$captureSource,$textId,$event):void{
    gmail_email_capture_record_action_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,$textId,hash('sha256','canonical calendar'),'calendar',(int)$event['id']);
});
$withAction=vp3_gmail_capture_findings_v1($pdo,$owner,$binding);
cc_check($withAction[$ref]['revision']!==$findings[$ref]['revision']
    &&$withAction[$ref]['capture_finding']['saved_actions'][0]['record_id']===(int)$event['id'],
    'Current native calendar actions participate in capture context and semantic revisions');
$pdo->prepare("UPDATE user_calendar_events SET status='cancelled',title='Cancelled workshop event' WHERE id=?")->execute([$event['id']]);
$cancelled=vp3_gmail_capture_findings_v1($pdo,$owner,$binding);
cc_check($cancelled[$ref]['capture_finding']['saved_actions'][0]['status']==='cancelled'
    &&$cancelled[$ref]['revision']!==$withAction[$ref]['revision'],
    'A native cancellation is current context, not an invented completed objective');
$pdo->prepare('DELETE FROM user_calendar_events WHERE id=?')->execute([$event['id']]);
$missing=vp3_gmail_capture_findings_v1($pdo,$owner,$binding);
cc_check($missing[$ref]['capture_finding']['saved_actions'][0]['available']===false
    &&$missing[$ref]['capture_finding']['saved_actions'][0]['status']==='unavailable',
    'Unavailable native actions remain unknown instead of being recreated by discovery');
$nativeTask=(int)$pdo->query("SELECT id FROM agent_memory_items WHERE user_id=1 AND user_agent_id=7 AND memory_type='task' AND subject='Workshop preparation' LIMIT 1")->fetchColumn();
agent_commerce_atomic_pa2($pdo,static function()use($pdo,$owner,$captureScope,$captureSource,$textId,$nativeTask):void{
    gmail_email_capture_record_action_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,$textId,hash('sha256','canonical task'),'task',$nativeTask);
});
$taskView=vp3_gmail_capture_findings_v1($pdo,$owner,$binding);
$q=$pdo->prepare('SELECT metadata_json FROM agent_memory_items WHERE id=?');$q->execute([$nativeTask]);$taskMeta=json_decode($q->fetchColumn(),true);$taskMeta['task_status']='completed';
$pdo->prepare('UPDATE agent_memory_items SET metadata_json=? WHERE id=?')->execute([json_encode($taskMeta,JSON_THROW_ON_ERROR),$nativeTask]);
$completed=vp3_gmail_capture_findings_v1($pdo,$owner,$binding);$tasks=array_values(array_filter($completed[$ref]['capture_finding']['saved_actions'],static fn($a)=>$a['kind']==='task'));
cc_check(count($tasks)===1&&$tasks[0]['record_id']===$nativeTask&&$tasks[0]['status']==='completed'
    &&$completed[$ref]['revision']!==$taskView[$ref]['revision']&&!isset($tasks[0]['detail']),
    'Native completed tasks inform planning without copying task notes or proposing another save');
foreach(['canvas.prepare','image.prepare','topic.research','calendar.create','tasks.read'] as $tool){
    cc_reject(static fn()=>vp3_initiative_jobs_v1(json_encode(['jobs'=>[['tool'=>$tool,'primary'=>$ref,'refs'=>[$ref],'focus'=>'A private interpretation is not an action grant','report'=>true]]]),$missing,[$tool]),
        'A saved email capture does not grant '.$tool);
}
cc_check(count(vp3_initiative_jobs_v1(json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],'focus'=>'Review a useful next step','report'=>true]]]),$missing))===1,
    'A source-backed private proposal is eligible without broadening the capture permission');

// Captures can inform this exact Agent even when automatic inbox monitoring is disabled.
$pdo->exec('UPDATE agent_connection_gmail_inbox_v1 SET enabled=0');
$snapshot=vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding);
cc_check(count($snapshot['email_captures'])===2&&in_array('gmail',$snapshot['input_specialists'],true),
    'Explicit saved captures enter Curiosity without requiring a separate automatic mailbox scan');
cc_check(vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='queued','A fresh capture context schedules one canonical Curiosity worker');
$runs=canvas_pipeline_runs('initiative.prepare');$analyst=(int)end($runs)['id'];$models=0;
$done=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($analyst),static function(string $prompt,string $protocol)use(&$models):string{
    ++$models;$input=json_decode($prompt,true);
    cc_check($input['role']==='curiosity'&&count($input['email_captures'])===2&&$input['email_samples']===[],
        'The leased analyst receives saved capture interpretations instead of re-reading their mailbox sources');
    cc_check(!str_contains($prompt,'RAW_CAPTURE_TEXT_PRIVATE')&&!str_contains($prompt,'CAPTURE_PRIVATE_TOKEN')
        &&!str_contains($prompt,'RAW_RECEIVED_CAPTURE_PRIVATE')&&!str_contains($prompt,'fixture-pixels'),
        'Actual analyst inference contains neither private literal capture data nor retained screenshot pixels');
    cc_check(str_contains($input['focus'],'Do not propose an equivalent')&&str_contains($input['focus'],'unavailable does not establish completion'),
        'The analyst is told to respect current saved work and unknown native action states');
    return json_encode(['draft'=>'The historical workshop product interpretation may support a useful comparison. Its unavailable calendar reference does not prove completion. Ask the owner before choosing a new action.']);
},['gmail_http'=>static function(){throw new RuntimeException('Saved capture reuse must not fetch Gmail.');}],false);
cc_check($done['ok']&&$models===1&&canvas_pipeline_count('chat_messages')===$beforeMessages,
    'One private analysis receipt is committed without reanalyzing a capture, sending email or announcing raw thoughts');
$analysis=vp3_curiosity_analysis_report_v1($pdo,$owner,$binding);
cc_check($analysis!==null&&vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding)['revision']===$snapshot['revision']
    &&vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='already_handled',
    'Reopening and completed analyst output do not manufacture a second paid analysis');
$brain=vp3_brainstorm_snapshot_v1($pdo,$owner,$binding);
cc_check(isset($brain['evidence'][$ref])&&count(array_filter($brain['reports'],static fn($r)=>($r['outcome']??null)==='analysis_ready'))===1,
    'Brainstorming receives the curated Gmail source and the same canonical Curiosity report');
cc_check(vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='queued','The capture finding admits a source-backed creative assessment');
$runs=canvas_pipeline_runs('initiative.prepare');$creative=(int)end($runs)['id'];
$done=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($creative),static function(string $prompt)use($ref):string{
    $input=json_decode($prompt,true);cc_check($input['role']==='brainstorm'&&count(array_filter($input['specialist_reports'],static fn($r)=>($r['outcome']??null)==='analysis_ready'))===1,
        'The actual creative worker reasons over the saved analyst finding');
    return json_encode(['jobs'=>[],'opportunities'=>[['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],
        'objective'=>'Offer a useful workshop product comparison','rationale'=>'The historical capture supports a reviewed next step, not an assumed purchase.']]]);
},null,false);
cc_check($done['ok'],'The exact capture-backed Brainstorming opportunity is committed');
$sources=array_column($brain['evidence'],'revision','ref');
vp3_initiative_enqueue_v1($pdo,$owner,'initiative.plan',['binding'=>$binding,'sources'=>$sources,'canonical_sources'=>$sources],hash('sha256','capture-ob1-plan'));
$runs=canvas_pipeline_runs('initiative.plan');$executive=(int)end($runs)['id'];
$done=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($executive),static function(string $prompt)use($ref):string{
    $input=json_decode($prompt,true);cc_check(count(array_filter($input['specialist_reports'],static fn($r)=>($r['outcome']??null)==='analysis_ready'))===1
        &&count(array_filter($input['specialist_reports'],static fn($r)=>($r['specialist']??null)==='brainstorm'))===1,
        'OB1 receives the canonical analysis and creative proposal together');
    return json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>$ref,'refs'=>[$ref],'focus'=>'Offer a reviewed product comparison without recreating saved actions','report'=>true]]]);
},null,false);
cc_check($done['ok']&&(int)canvas_pipeline_result($executive)['jobs']===1,'OB1 alone admits the next private preparation');
$runs=array_values(array_filter(canvas_pipeline_runs('initiative.prepare'),static fn($r)=>(json_decode($r['goal'],true)['tool']??null)==='work.prepare_private'));
$proposal=(int)end($runs)['id'];
$done=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($proposal),static fn():string=>json_encode(['draft'=>'Would you like to compare the workshop camera with alternatives? The saved capture is historical; review the original email before choosing a product or date.']),null,true);
cc_check($done['ok']&&canvas_pipeline_count('chat_messages')===$beforeMessages+1,
    'The existing private proposal presenter surfaces one useful capture-backed question in Chat');
$post=$pdo->query("SELECT id,message,context_json FROM chat_messages WHERE conversation_id=11 AND role='assistant' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
cc_check(str_contains($post['message'],'compare the workshop camera')&&str_contains($post['context_json'],'email_capture='.$textId),
    'The delivered proposal retains its exact original-email source link');
$before=canvas_pipeline_count('chat_messages');vp3_initiative_deliver_pending_v1($pdo,$owner,7);
cc_check(canvas_pipeline_count('chat_messages')===$before,'Replaying private delivery cannot duplicate the proposal');
cc_check(vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding)['revision']===$snapshot['revision']
    &&vp3_curiosity_analysis_report_v1($pdo,$owner,$binding)!==null,
    'The delivered assistant proposal does not erase its preceding owner context or manufacture a new analysis');
$beforeSnapshot=vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding);
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=0 WHERE id=88');
cc_check(vp3_gmail_capture_findings_v1($pdo,$owner,$binding)===[]&&vp3_curiosity_analysis_report_v1($pdo,$owner,$binding)===null
    &&vp3_brainstorm_report_v1($pdo,$owner,$binding)===null,
    'Withdrawing Gmail access withdraws capture inputs and both derived specialist reports');
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=1 WHERE id=88');
$pdo->exec("UPDATE agent_connections_v1 SET client_fingerprint='replaced-client' WHERE id=88");
cc_check(vp3_gmail_capture_findings_v1($pdo,$owner,$binding)===[], 'A replaced Gmail client cannot inherit capture access');
$pdo->prepare('UPDATE agent_connections_v1 SET client_fingerprint=? WHERE id=88')->execute([$captureSource['fingerprint']]);
cc_check(vp3_curiosity_analysis_report_v1($pdo,$owner,$binding)!==null,'Restoring the exact original authority can revalidate the saved report without inference');
$loaded=vp3_initiative_followthrough_load_v1($pdo,$owner,$captureScope['principal'],11,(int)$post['id']);
$reply=['message_id'=>(int)$post['id'],'reply_ref'=>$loaded['state']['reply_ref'],'revision'=>$loaded['state']['revision']];
$pdo->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,1,'user','No thanks',NULL)");$replyId=(int)$pdo->lastInsertId();
$decision=vp3_initiative_followthrough_reply_v1($pdo,$owner,$captureScope['principal'],11,$replyId,$reply,'No thanks',null,
    static fn():string=>json_encode(['intent'=>'decline','focus'=>'Keep this exact proposal closed.']));
cc_check(($decision['initiative_followthrough']['state']??null)==='declined',
    'The existing owner reply system can close this exact capture-backed proposal');
$feedback=vp3_creative_feedback_v1($pdo,$owner,$binding,vp3_gmail_capture_findings_v1($pdo,$owner,$binding));
cc_check(!vp3_creative_feedback_allows_v1(['tool'=>'work.prepare_private','primary'=>$ref],$feedback,vp3_gmail_capture_findings_v1($pdo,$owner,$binding)),
    'A declined unchanged capture proposal is suppressed by the existing cross-specialist feedback');
$pdo->prepare('DELETE FROM agent_gmail_captures_v1 WHERE id=?')->execute([$textId]);
cc_check(vp3_gmail_capture_findings_v1($pdo,$owner,$binding,[$ref])===[]
    &&vp3_curiosity_analysis_report_v1($pdo,$owner,$binding)===null&&vp3_brainstorm_report_v1($pdo,$owner,$binding)===null,
    'Deleting a source withdraws derived reports rather than preserving a copied findings ledger');
cc_check(vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='queued','A real changed owner situation can admit a new bounded analysis');
$runs=canvas_pipeline_runs('initiative.prepare');$staleRun=(int)end($runs)['id'];
$stale=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($staleRun),static function()use($pdo,$photoId,$captureResult):string{
    $result=array_replace($captureResult,['summary'=>'A newly revised interpretation must replace the previous workshop finding.']);
    $pdo->prepare('UPDATE agent_gmail_captures_v1 SET result_enc=? WHERE id=?')->execute([ai_encrypt_secret(json_encode($result,JSON_THROW_ON_ERROR)),$photoId]);
    return json_encode(['draft'=>'An outdated analyst interpretation must not be committed.']);
},null,false);
cc_check(!$stale['ok']&&vp3_curiosity_analysis_report_v1($pdo,$owner,$binding)===null,
    'A changed paid capture during inference fences the stale derived report before commit');

// Exercise the real manual-save kernel on this existing SQLite/MySQL source fixture.
// SQLite retains the fixture's established SQL adapter; native row-lock acceptance
// remains in annotation-gmail-native-v1.php and is never claimed by this fallback.
$manualHttpCalls=0;
$manualTransport=static function(string $method,string $url,array $headers,?array $body,bool $form)use(&$manualHttpCalls,$captureMail):array{
    ++$manualHttpCalls;
    cc_check($method==='GET'&&str_contains($url,'/messages/'.$captureMail['message_id'].'?format=full')&&$body===null&&!$form,
        'Manual annotation source validation reads only its original Gmail message');
    return ['status'=>200,'json'=>['id'=>$captureMail['message_id'],'threadId'=>$captureMail['thread_id'],'internalDate'=>(string)((time()-100)*1000),
        'labelIds'=>$captureMail['labels'],'payload'=>['mimeType'=>'text/plain','headers'=>[['name'=>'Subject','value'=>$captureMail['subject']],['name'=>'From','value'=>$captureMail['from']]],
            'body'=>['data'=>rtrim(strtr(base64_encode($captureMail['body']),'+/','-_'),'=')]]]];
};
$manualGuard=static fn()=>agent_connection_email_chat_authority_v1($pdo,$owner,$captureScope['principal'],11)!==[];
$manualAnchor=['version'=>1,'text'=>['exact'=>$captureMail['body'],'prefix'=>'','suffix'=>'','start'=>0,'end'=>strlen($captureMail['body'])]];
$manualInput=['request_id'=>bin2hex(random_bytes(16)),'text'=>$captureMail['body'],'note'=>'Owner-reviewed preparation note','anchor'=>$manualAnchor];
$manualRuns=canvas_pipeline_count('agent_workflow_runs');$manualCount=canvas_pipeline_count('agent_gmail_captures_v1');
$savedManual=gmail_email_capture_annotate_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,$manualInput,$manualGuard,$manualTransport);
$replayedManual=gmail_email_capture_annotate_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,$manualInput,$manualGuard,$manualTransport);
cc_check($savedManual===$replayedManual&&$savedManual['kind']==='annotation'&&$savedManual['state']==='saved'&&$savedManual['result']===null
    &&canvas_pipeline_count('agent_gmail_captures_v1')===$manualCount+1&&canvas_pipeline_count('agent_workflow_runs')===$manualRuns,
    'The actual manual-save kernel and lost-reply replay keep one annotation without any specialist job');
$manualRow=gmail_email_capture_row_v1($pdo,1,7,11,$savedManual['id']);$encodedManual=json_encode($manualRow);
cc_check($manualRow['answer_enc']===null&&$manualRow['result_enc']===null&&!str_contains($encodedManual,$manualInput['note'])&&!str_contains($encodedManual,'RAW_CAPTURE_TEXT_PRIVATE'),
    'The actual saved note and highlight are encrypted without storing a fabricated analysis');
$beforeReadHttp=$manualHttpCalls;$highlightPage=gmail_email_capture_highlights_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,null,$manualGuard);
$ownManual=array_values(array_filter($highlightPage['items'],static fn($x)=>$x['id']===$savedManual['id']))[0];
cc_check($ownManual['anchor']===$manualAnchor&&$ownManual['note']===$manualInput['note']&&$manualHttpCalls===$beforeReadHttp,
    'Saved highlight restoration returns the actual stored selection and note without repeating Gmail traffic');
cc_reject(static fn()=>gmail_email_capture_annotate_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,array_replace($manualInput,['note'=>'Different owner note']),$manualGuard,$manualTransport),
    'Reusing a save request cannot overwrite different reviewed annotation content');
$rolledInput=array_replace($manualInput,['request_id'=>bin2hex(random_bytes(16))]);$rolledId=substr(gmail_email_capture_hash_v1([1,7,11,$rolledInput['request_id']]),0,32);
$rolledGuard=static function()use($manualGuard,$pdo,$rolledId):bool{$manualGuard();return !$pdo->inTransaction()||gmail_email_capture_row_v1($pdo,1,7,11,$rolledId)===null;};
cc_reject(static fn()=>gmail_email_capture_annotate_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,$rolledInput,$rolledGuard,$manualTransport),
    'A late owner-authority failure rejects the saved note transaction');
cc_check(gmail_email_capture_row_v1($pdo,1,7,11,$rolledId)===null,'A rejected manual save rolls back its encrypted note and highlight together');
$reopenedManual=gmail_email_capture_reopen_v1($pdo,$owner,$captureScope['principal'],11,$savedManual['id'],$manualGuard,$manualTransport);
cc_check($reopenedManual['capture']['note']===$manualInput['note']&&$reopenedManual['capture']['anchor']===$manualAnchor&&$reopenedManual['capture']['result']===null,
    'Reopening the actual manual source preserves its note and highlight without asking for an interpretation');

// Exercise reviewed action notes with the same established SQLite/MySQL adapter.
// The native MySQL capture tests retain independent row-lock and receipt-fence coverage.
reminder_schema_v1($pdo);
$reviewedNotes='Bring the selected workshop comparison.';
$futureReminderTime=(new DateTimeImmutable('tomorrow 10:00',new DateTimeZone('America/Phoenix')))->format('Y-m-d\TH:i');
foreach (['calendar'=>['user_calendar_events',['title'=>'Review selected workshop','timezone'=>'America/Phoenix','date'=>'2026-12-12','start_time'=>'10:00']],
    'reminder'=>['agent_reminders_v1',['title'=>'Review selected workshop','timezone'=>'America/Phoenix','start_local'=>$futureReminderTime]]] as $kind=>[$table,$fields]) {
    $saveAction=static fn(array $reviewed,?Closure $guard=null):array=>gmail_email_capture_save_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,$kind,
        ['text'=>$captureMail['body'],'fields'=>$reviewed,'capture_id'=>$savedManual['id']],$guard??$manualGuard,$manualTransport);
    $legacyAction=$saveAction($fields);$blankAction=$saveAction($fields+['notes'=>" \n "]);
    cc_check($legacyAction['id']===$blankAction['id'],'Actual '.$kind.' saves preserve legacy idempotency when optional notes are blank');
    $notedAction=$saveAction($fields+['notes'=>$reviewedNotes]);$notedAgain=$saveAction($fields+['notes'=>$reviewedNotes]);
    cc_check($notedAction===$notedAgain&&$notedAction['id']!==$legacyAction['id'],
        'Actual '.$kind.' notes participate in the native effect identity and replay one reviewed record');
    if ($kind==='calendar') {
        $native=user_calendar_event_v1300($pdo,1,$notedAction['id']);
        cc_check(str_ends_with($native['description'],"Owner notes:\n".$reviewedNotes)&&str_contains($native['description'],"Selected email text:\n".$captureMail['body']),
            'Actual calendar notes remain distinct from the captured source text');
    } else {
        $reopenedActions=gmail_email_capture_actions_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,$savedManual['id']);
        $reopenedAction=array_values(array_filter($reopenedActions,static fn(array $entry):bool=>$entry['id']===$notedAction['action']['id']))[0];
        cc_check(str_contains($reopenedAction['detail'],"Notes:\n".$reviewedNotes),'Actual reminder reopening returns its verified encrypted owner notes');
    }
    $nativeCount=canvas_pipeline_count($table);$receiptCount=canvas_pipeline_count('agent_gmail_capture_actions_v1');$turnCount=canvas_pipeline_count('agent_reminder_turns_v1');
    $lateGuard=static function()use($manualGuard,$table,$nativeCount):bool{$manualGuard();return canvas_pipeline_count($table)===$nativeCount;};
    cc_reject(static fn()=>$saveAction(array_replace($fields,['title'=>'Fail final source guard','notes'=>'Roll back the reviewed note.']),$lateGuard),
        'Actual noted '.$kind.' save rechecks final owner authority');
    cc_check(canvas_pipeline_count($table)===$nativeCount&&canvas_pipeline_count('agent_gmail_capture_actions_v1')===$receiptCount
        &&canvas_pipeline_count('agent_reminder_turns_v1')===$turnCount,
        'A rejected noted '.$kind.' save rolls back native data and receipts together');
}
$calendarCount=canvas_pipeline_count('user_calendar_events');$tooLong=false;
try {
    gmail_email_capture_save_v1($pdo,$owner,$captureScope['principal'],11,$captureSource,'calendar',
        ['text'=>str_repeat('x',6000),'fields'=>['title'=>'Oversized selected notes','date'=>'2026-12-12','start_time'=>'10:00','timezone'=>'America/Phoenix','notes'=>str_repeat('y',4000)]],
        $manualGuard,$manualTransport);
} catch (DomainException $error) {$tooLong=$error->getCode()===422&&str_contains($error->getMessage(),'10,000');}
cc_check($tooLong&&canvas_pipeline_count('user_calendar_events')===$calendarCount,
    'The actual calendar kernel rejects combined excerpt/notes overflow without truncation or partial data');
echo 'CURIOSITY_EMAIL_CAPTURES=PASS ('.($checks-$captureStart).' checks, '.($mysql?'mysql':'sqlite').')'.PHP_EOL;
