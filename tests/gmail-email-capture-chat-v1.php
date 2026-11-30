<?php
declare(strict_types=1);

// Production MySQL, native source/grant guards, encryption and canonical Chat/action records.
// Gmail transport and model output are the same explicit doubles as the capture acceptance suite.
require __DIR__.'/gmail-email-capture-v1.php';

$cardChecks=0;
function gcc_check(bool $ok,string $label): void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['cardChecks'];echo 'PASS '.$label.PHP_EOL;}
function gcc_prepare(array $input): array
{return gmail_email_capture_chat_prepare_v1(db(),pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$input,gc_current(),'gc_http');}
function gcc_resolve(string $id,bool $live=false): array
{return gmail_email_capture_chat_resolve_v1(db(),pec_user_v1(),7,11,$id,gc_current(),$live,'gc_http');}
function gcc_handoff(array $input): array
{return gmail_email_capture_chat_handoff_v1(db(),pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$input,gc_current(),'gc_http');}
function gcc_issue(string $capture,string $request,string $kind='calendar'): array
{return gmail_email_capture_chat_issue_v1(db(),pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],['capture_id'=>$capture,'request_id'=>$request,'kind'=>$kind,'status'=>'unconfirmed'],gc_current());}

$count=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();$models=$GLOBALS['gcCalls'];
$input=['request_id'=>bin2hex(random_bytes(16)),'text'=>$GLOBALS['gcText'],'note'=>'Please compare this with our launch plan.','anchor'=>null];
$prepared=gcc_prepare($input);$capture=$prepared['capture']['id'];$replay=gcc_prepare($input);
gcc_check($prepared['capture']['kind']==='annotation'&&$prepared['capture']['state']==='saved'&&$prepared===$replay,
    'direct selected text becomes one canonical encrypted capture without requiring analysis');
gcc_check($prepared['card']['chat_message_id']===0&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$count&&$GLOBALS['gcCalls']===$models,
    'preparing and replaying an attachment posts no Chat message and spends no model call');
gcc_check($prepared['card']['owner_user_id']===1&&$prepared['card']['agent_id']===7&&$prepared['card']['conversation_id']===11
    &&$prepared['card']['selected_text']===$GLOBALS['gcText']&&$prepared['card']['note']===$input['note']&&$prepared['card']['historical'],
    'the draft card contains the selected content, owner annotation and explicit private scope');
$row=gmail_email_capture_row_v1($pdo,1,7,11,$capture);$original=json_decode(ai_decrypt_secret($row['capture_enc']),true,24,JSON_THROW_ON_ERROR);
$updated=gcc_prepare($input+['capture_id'=>$capture]);$edited=gcc_prepare(array_replace($input,['capture_id'=>$capture,'note'=>'Edited for the Agent request.']));
$editedRow=gmail_email_capture_row_v1($pdo,1,7,11,$capture);$stored=json_decode(ai_decrypt_secret($editedRow['capture_enc']),true,24,JSON_THROW_ON_ERROR);
gcc_check($edited['card']['note']==='Edited for the Agent request.'&&$stored['note']===$original['note']&&$editedRow['input_hash']===$row['input_hash']
    &&$edited['card']['source_revision']!==$prepared['card']['source_revision'],
    'editing the Chat annotation preserves the original saved annotation and inference identity');
gc_reject(static fn()=>gcc_prepare(array_replace($input,['capture_id'=>$capture,'text'=>'Another selected area'])),
    'an existing capture cannot be relabeled with another selected passage',[409]);
gc_reject(static fn()=>gmail_email_capture_chat_resolve_v1($pdo,pec_user_v1(),7,12,$capture),'a capture attachment cannot cross owned Chats',[404]);
gc_reject(static fn()=>gmail_email_capture_chat_resolve_v1($pdo,pec_user_v1(),8,13,$capture),'a capture attachment cannot cross owned Agents',[404]);

$reading=gc_analyze();$models=$GLOBALS['gcCalls'];
$enriched=gcc_prepare(array_replace($input,['capture_id'=>$capture,'reading_id'=>$reading['id']]));
gcc_check($enriched['capture']['id']===$capture&&$enriched['capture']['reading']['id']===$reading['id']
    &&$enriched['card']['summary']===$reading['result']['summary']&&$GLOBALS['gcCalls']===$models,
    'a later saved analysis enriches the same manual capture without repeating inference');
$restored=gmail_email_capture_get_v1($pdo,pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$capture,gc_current(),'gc_http');
$opened=gmail_email_capture_reopen_v1($pdo,pec_user_v1(),$GLOBALS['gcPrincipal'],11,$capture,gc_current(),'gc_http');
gcc_check($restored['reading']['id']===$reading['id']&&$opened['capture']['reading']['result']===$reading['result'],
    'get and exact-source reopen preserve the linked ready reading for subsequent actions');
$otherReading=gc_analyze(['text'=>'A different capture in the same message'],static function($prompt,$service,$control):array{$control['before_gmail_capture_dispatch']();return ['ok'=>true,'answer'=>gc_answer()];});
gc_reject(static fn()=>gcc_prepare(array_replace($input,['capture_id'=>$capture,'reading_id'=>$otherReading['id']])),
    'a ready analysis of another passage cannot enrich this source card',[409]);

$card=gmail_email_capture_chat_ensure_card_v1($pdo,pec_user_v1(),7,11,$capture);$message=$card['chat_message_id'];
$again=gmail_email_capture_chat_ensure_card_v1($pdo,pec_user_v1(),7,11,$capture);
gcc_check($card===$again&&$message>0&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$count+1,
    'publishing the same capture creates one canonical source card');
$q=$pdo->prepare('SELECT * FROM chat_messages WHERE id=?');$q->execute([$message]);$native=$q->fetch(PDO::FETCH_ASSOC);$context=json_decode($native['context_json'],true,24,JSON_THROW_ON_ERROR);
gcc_check($native['message']==='Email capture'&&!str_contains($native['context_json'],'Camera launch')&&!str_contains($native['context_json'],'grant')
    &&$context===['source'=>'gmail_capture_card_v1','gmail_capture_id'=>$capture],
    'canonical Chat storage contains only a reference, with private content remaining encrypted');
$projected=gmail_email_capture_chat_project_message_v1($pdo,pec_user_v1(),7,11,$context);
gcc_check($projected['gmail_capture_card_v1']['capture_id']===$capture&&$projected['gmail_capture_card_v1']['selected_text']===$GLOBALS['gcText'],
    'history resolves the current authorized source instead of trusting a cached card snapshot');

$fields=['title'=>'Capture card acceptance event','timezone'=>'America/Phoenix','date'=>'2026-12-12','start_time'=>'10:00','end_date'=>'2026-12-12','end_time'=>'11:00','location'=>'Phoenix'];
$request=bin2hex(random_bytes(16));$saveInput=['capture_id'=>$capture,'request_id'=>$request,'text'=>$GLOBALS['gcText'],'fields'=>$fields];
$save=static fn(array $value)=>gmail_email_capture_save_v1($pdo,pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],'calendar',$value,gc_current(),'gc_http');
$events=(int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn();$saved=$save($saveInput);$savedAgain=$save($saveInput);
gcc_check($saved===$savedAgain&&$saved['chat_message_id']===$message&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$count+1
    &&(int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===$events+1,
    'native save and response recovery update the same card and canonical event once');
$lost=gcc_issue($capture,$request);
gcc_check(!array_filter($lost['card']['actions'],static fn($a)=>$a['status']==='unconfirmed'),
    'an interrupted response cannot label an already committed native action unconfirmed');
gc_reject(static fn()=>$save(array_replace($saveInput,['fields'=>array_replace($fields,['title'=>'Different effect with the same request'])])),
    'a native attempt identity cannot create a different effect on retry',[409]);
gcc_check((int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===$events+1,
    'a mismatched retry rolls back its proposed native effect');
$pending=bin2hex(random_bytes(16));$issue=gcc_issue($capture,$pending);
gcc_check(count(array_filter($issue['card']['actions'],static fn($a)=>$a['status']==='unconfirmed'&&!empty($a['retry'])))===1,
    'an unknown native response appears truthfully with a path to review and retry');
$resolved=$save(array_replace($saveInput,['request_id'=>$pending]));
gcc_check(!array_filter($resolved['card']['actions'],static fn($a)=>$a['status']==='unconfirmed')&&$resolved['id']===$saved['id'],
    'confirming a retry clears its uncertainty without repeating the native effect');
$pdo->prepare("UPDATE user_calendar_events SET title='Updated native event',status='cancelled' WHERE id=?")->execute([$saved['id']]);
$current=gcc_resolve($capture)['card'];$event=array_values(array_filter($current['actions'],static fn($a)=>$a['kind']==='calendar'))[0];
gcc_check($event['title']==='Updated native event'&&$event['status']==='cancelled'&&$current['source_revision']===$card['card']['source_revision'],
    'source-card action rows read current canonical native state without changing the reviewed source revision');

$finding=gmail_email_capture_finding_v1($pdo,pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],'chat',
    ['capture_id'=>$capture,'request_id'=>bin2hex(random_bytes(16)),'text'=>$GLOBALS['gcText'],'fields'=>['message'=>'Reviewed finding <script>never execute</script>']],gc_current(),'gc_http');
gcc_check($finding['id']===$message&&$finding['action']['detail']==='Reviewed finding <script>never execute</script>'
    &&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$count+1,
    'a reviewed finding is another encrypted result on the same capture card');

$researchRequest=bin2hex(random_bytes(16));$research=['capture_id'=>$capture,'request_id'=>$researchRequest,'route'=>'research','query'=>'Example Camera X2','status'=>'prepared'];
$researchSaved=gcc_handoff($research);$researchAgain=gcc_handoff($research);
gcc_check($researchSaved===$researchAgain&&count(array_filter($researchSaved['card']['actions'],static fn($a)=>$a['kind']==='research'&&$a['status']==='prepared'))===1,
    'preparing a public research query records one prepared action without claiming a result');
gc_reject(static fn()=>gcc_handoff(array_replace($research,['query'=>'Changed public topic'])),'one handoff identity cannot silently change its query',[409]);
gc_reject(static fn()=>gcc_handoff(array_replace($research,['request_id'=>bin2hex(random_bytes(16)),'query'=>'owner@example.test'])),'private contact text cannot become a research receipt',[422]);
$amazon=gcc_handoff(['capture_id'=>$capture,'request_id'=>bin2hex(random_bytes(16)),'route'=>'amazon','query'=>'Example Camera X2','status'=>'opened']);
$search=array_values(array_filter($amazon['card']['actions'],static fn($a)=>$a['kind']==='amazon'))[0];
gcc_check($search['status']==='opened'&&$search['href']==='https://www.amazon.com/s?k=Example%20Camera%20X2'&&!str_contains(json_encode($search),'secret'),
    'an Amazon handoff records only the reviewed search opening, never an inferred purchase');

$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,1,'user',?,'{\"keep\":true}')")->execute(['What do I need to prepare?']);$userMessage=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant',?,?)")
    ->execute(['Bring the revised proposal and product comparison.',json_encode(['chat_user_message_id'=>$userMessage],JSON_THROW_ON_ERROR)]);$assistantMessage=(int)$pdo->lastInsertId();
$turnRequest=bin2hex(random_bytes(16));
$linked=gmail_email_capture_chat_link_turn_v1($pdo,pec_user_v1(),7,11,$capture,$turnRequest,'agent',$userMessage,$assistantMessage);
$linkedAgain=gmail_email_capture_chat_link_turn_v1($pdo,pec_user_v1(),7,11,$capture,$turnRequest,'agent',$userMessage,$assistantMessage);
gcc_check($linked===$linkedAgain&&count(array_filter($linked['card']['actions'],static fn($a)=>$a['kind']==='agent'&&$a['status']==='answered'))===1,
    'the native request and NULL-owner assistant response attach to one source card without a second Agent turn');
$q->execute([$userMessage]);$userRow=$q->fetch(PDO::FETCH_ASSOC);$requestContext=json_decode($userRow['context_json'],true);
$q->execute([$assistantMessage]);$assistantRow=$q->fetch(PDO::FETCH_ASSOC);$answerContext=json_decode($assistantRow['context_json'],true);
gcc_check($requestContext['keep']===true&&$answerContext['chat_user_message_id']===$userMessage
    &&!isset($requestContext['gmail_capture_ref_v1'])&&!isset($answerContext['gmail_capture_ref_v1'])&&$answerContext['gmail_capture_id']===$capture
    &&gmail_email_capture_chat_project_message_v1($pdo,pec_user_v1(),7,11,$requestContext)['gmail_capture_ref_v1']['chat_message_id']===$message,
    'source links preserve ordinary metadata while their private subject is projected instead of stored in Chat');
$pdo->prepare('DELETE FROM chat_messages WHERE id=?')->execute([$assistantMessage]);
$missing=gcc_resolve($capture)['card'];$reply=array_values(array_filter($missing['actions'],static fn($a)=>$a['kind']==='agent'))[0];
gcc_check(!$reply['available']&&$reply['detail']==='','a removed response is unavailable rather than replayed from a copied result');

$spoof=$context+['gmail_capture_card_v1'=>['selected_text'=>'Untrusted cached private text']];
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=0 WHERE id=7');
$unavailable=gmail_email_capture_chat_project_message_v1($pdo,pec_user_v1(),7,11,$spoof);
gcc_check(!$unavailable['gmail_capture_card_v1']['available']&&!isset($unavailable['gmail_capture_card_v1']['selected_text'])
    &&!str_contains(json_encode($unavailable),'Camera launch')&&!str_contains(json_encode($unavailable),'Untrusted cached'),
    'revoked Gmail access removes cached source text and results from the history projection');
gc_reject(static fn()=>gcc_resolve($capture,true),'revoked source authority cannot enter a new Agent request');
gc_reject(static fn()=>gcc_issue($capture,bin2hex(random_bytes(16))),'revoked source authority cannot publish an action error card');
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=1 WHERE id=7');
$GLOBALS['pecMessages']['capture_one']['payload']['body']['data']=rtrim(strtr(base64_encode('Changed original email'),'+/','-_'),'=');
gc_reject(static fn()=>gcc_resolve($capture,true),'Send verifies the exact current original email revision',[409]);
$GLOBALS['pecMessages']['capture_one']=$raw;
gcc_check($GLOBALS['gcCalls']===$models,'card publication, actions, links, reload and source recovery never repeat paid analysis');

$archive=gcc_prepare(['request_id'=>bin2hex(random_bytes(16)),'text'=>$GLOBALS['gcText'],'note'=>'Durable event history.','anchor'=>null]);$archiveId=$archive['capture']['id'];
agent_commerce_atomic_pa2($pdo,static function()use($pdo,$archiveId):void{
    $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([1]);
    for($i=0;$i<82;$i++)gmail_email_capture_chat_event_v1($pdo,pec_user_v1(),7,11,$archiveId,hash('sha256','retained-event-'.$i),
        ['kind'=>'chat','status'=>'saved','message'=>'Saved finding '.$i]);
});
$archiveRow=gmail_email_capture_row_v1($pdo,1,7,11,$archiveId);$archiveEvents=json_decode(ai_decrypt_secret($archiveRow['capture_enc']),true,24,JSON_THROW_ON_ERROR)['chat_events'];
gcc_check(count($archiveEvents)===82&&$archiveEvents[hash('sha256','retained-event-0')]['message']==='Saved finding 0',
    'more than eighty saved results retain their original encrypted findings instead of deleting older events');
$messagesBeforeCapacity=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
gc_reject(static fn()=>agent_commerce_atomic_pa2($pdo,static function()use($pdo,$archiveId):void{
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,1,'user','Capacity rollback marker','{}')")->execute();
    gmail_email_capture_chat_event_v1($pdo,pec_user_v1(),7,11,$archiveId,hash('sha256','over-capacity'),['kind'=>'chat','status'=>'saved','message'=>str_repeat('x',2000000)]);
}),'an oversized result append fails explicitly without discarding prior events',[422]);
gcc_check(gmail_email_capture_row_v1($pdo,1,7,11,$archiveId)['capture_enc']===$archiveRow['capture_enc']
    &&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$messagesBeforeCapacity,
    'result-capacity failure preserves every prior byte and rolls back the corresponding Chat mutation');
echo 'GMAIL_EMAIL_CAPTURE_CHAT=PASS ('.$cardChecks.' assertions, native MySQL)'.PHP_EOL;
