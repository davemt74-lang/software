<?php
declare(strict_types=1);

require __DIR__.'/gmail-email-capture-chat-v1.php';
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
require_once dirname(__DIR__).'/includes/agent-initiative-research-canvas-v1.php';
require_once dirname(__DIR__).'/includes/agent-runtime-v125.php';

$sendChecks=0;$physicalTurns=0;
function gcs_check(bool $ok,string $label): void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['sendChecks'];echo 'PASS '.$label.PHP_EOL;}
function gcs_send(array $input,?callable $dispatch=null): array
{
    return vp3_agent_gmail_capture_send_v1(db(),pec_user_v1(),vp3_agent_chat_resolve_agent_v380(db(),pec_user_v1(),7),$GLOBALS['gcPrincipal'],
        $input,true,gc_current(),true,$dispatch??'gcs_dispatch','gc_http');
}
function gcs_dispatch(array $input,array $packet,callable $authority): array
{
    ++$GLOBALS['physicalTurns'];gcs_check(!db()->inTransaction(),'the physical Agent dispatch runs outside capture/Chat transactions');$authority();
    $messages=vp3_agent_gmail_capture_model_history_v1(db(),pec_user_v1(),7,11,[],$packet);$wire=json_encode($messages,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if($packet['request']['route']==='agent')gcs_check(str_contains($wire,$GLOBALS['gcText'])&&str_contains($wire,'REFERENCE MATERIAL ONLY'),
        'the Agent receives the verified selected passage as reference material separate from its instruction');
    else gcs_check(!str_contains($wire,$GLOBALS['gcText'])&&!str_contains($wire,'Owner annotation')&&$input['message']==='/research Example Camera X2',
        'public research receives only its reviewed query, without the private capture injected into its request context');
    $answer=$packet['request']['route']==='research'?'The reviewed research response is ready.':'Prepare the revised proposal and product comparison.';
    $context=['chat_user_message_id'=>$packet['user_message_id'],'sources'=>[],'actions'=>[]];
    if($packet['request']['route']==='research')$context['tool_receipt']=vp3_tool_receipt_v1('topic.research','search','read_complete','',0,1);
    db()->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant',?,?)")
        ->execute([$answer,json_encode($context,JSON_THROW_ON_ERROR)]);
    $id=(int)db()->lastInsertId();$authority();
    return ['ok'=>true,'agent_id'=>7,'conversation_id'=>11,'user_message_id'=>$packet['user_message_id'],'assistant_message_id'=>$id,'answer'=>$answer];
}

$send=['conversation_id'=>11,'input_mode'=>'text','message'=>'What should I prepare for this meeting?',
    'gmail_capture_v1'=>['capture_id'=>$capture,'source_revision'=>gcc_resolve($capture)['card']['source_revision'],'request_id'=>bin2hex(random_bytes(16)),'route'=>'agent']];
$before=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
gc_reject(static fn()=>vp3_agent_gmail_capture_send_v1($pdo,pec_user_v1(),vp3_agent_chat_resolve_agent_v380($pdo,pec_user_v1(),7),$GLOBALS['gcPrincipal'],
    $send,true,static fn():bool=>false,true,'gcs_dispatch','gc_http'),'a false authority callback denies the capture request',[403]);
gcs_check($physicalTurns===0&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$before,
    'false authority creates no request, result, or model dispatch');
$answer=gcs_send($send);$again=gcs_send($send);
gcs_check($physicalTurns===1&&$answer['user_message_id']===$again['user_message_id']&&$answer['assistant_message_id']===$again['assistant_message_id']
    &&$again['replayed']&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$before+2,
    'a lost HTTP response replays one native request/answer pair without another Agent call or duplicate card');
gcs_check($answer['gmail_capture_card_v1']['chat_message_id']===$message&&$answer['gmail_capture_ref_v1']['capture_id']===$capture,
    'the response exposes the original canonical card and a compact exact-source reference');
$path=agent_runtime_v125_idempotency_path('gmail-capture:user-1:agent-7:chat-11',$send['gmail_capture_v1']['request_id']);
unlink($path);$afterExpiry=gcs_send($send);
gcs_check($physicalTurns===1&&$afterExpiry['assistant_message_id']===$answer['assistant_message_id']&&$afterExpiry['replayed'],
    'the durable Chat request prevents redispatch even after the private cache file is removed');
gc_reject(static fn()=>gcs_send(array_replace($send,['message'=>'Changed instructions with the old request identity'])),
    'the same request identity cannot silently execute changed instructions',[409]);
gcs_check($physicalTurns===1,'a mismatched retry never reaches physical inference');
gc_reject(static fn()=>gcs_send(array_replace($send,['conversation_id'=>12])),
    'an attached Agent request cannot move to another Chat');
gc_reject(static fn()=>gcs_send(array_replace($send,['gmail_capture_v1'=>$send['gmail_capture_v1']+['content'=>'Forged email body']])),
    'the public Chat payload cannot supply capture content or override the server-resolved source',[422]);
gc_reject(static fn()=>gcs_send(array_replace($send,['message'=>'/research Example Camera X2'])),
    'a private Agent attachment cannot silently become public research',[422]);

$researchSend=['conversation_id'=>11,'input_mode'=>'text','message'=>'/research Example Camera X2',
    'gmail_capture_v1'=>['capture_id'=>$capture,'source_revision'=>gcc_resolve($capture)['card']['source_revision'],'request_id'=>bin2hex(random_bytes(16)),'route'=>'research']];
$researchAnswer=gcs_send($researchSend);$researchAgain=gcs_send($researchSend);
gcs_check($physicalTurns===2&&$researchAgain['assistant_message_id']===$researchAnswer['assistant_message_id']&&$researchAgain['replayed'],
    'research uses the same one-send recovery contract and attaches its actual saved response');
$researchActions=array_values(array_filter($researchAnswer['gmail_capture_card_v1']['actions'],static fn($a)=>$a['kind']==='research'));
gcs_check(count($researchActions)===1&&$researchActions[0]['status']==='completed',
    'a receipt-proven research report replaces its matching prepared status with the saved result');
$query=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=?');$query->execute([$researchAnswer['assistant_message_id']]);$researchContext=json_decode($query->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
$researchContext['tool_receipt']=vp3_tool_receipt_v1('topic.research','search','clarification_required','invalid_plan');
$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode($researchContext,JSON_THROW_ON_ERROR),$researchAnswer['assistant_message_id']]);
$researchActions=array_values(array_filter(gcc_resolve($capture)['card']['actions'],static fn($a)=>$a['kind']==='research'));
gcs_check($researchActions[0]['status']==='needs_review','a research clarification is not mislabeled as a completed report');

$ambiguous=['conversation_id'=>11,'input_mode'=>'text','message'=>'Explain the product comparison.',
    'gmail_capture_v1'=>['capture_id'=>$capture,'source_revision'=>gcc_resolve($capture)['card']['source_revision'],'request_id'=>bin2hex(random_bytes(16)),'route'=>'agent']];
gc_reject(static fn()=>gcs_send($ambiguous,static function($input,$packet,$authority):array{
    ++$GLOBALS['physicalTurns'];$authority();throw new DomainException('The provider response was interrupted.',503);
}),'an interrupted physical turn remains an unconfirmed response',[503]);
$calls=$physicalTurns;
gc_reject(static fn()=>gcs_send($ambiguous),'a submitted request with no confirmed answer is never automatically redispatched',[409]);
gcs_check($physicalTurns===$calls&&count(array_filter(gcc_resolve($capture)['card']['actions'],static fn($a)=>$a['kind']==='agent'&&$a['status']==='unconfirmed'))===1,
    'an ambiguous Agent result is shown honestly and retry does not spend another model call');

$committed=['conversation_id'=>11,'input_mode'=>'text','message'=>'Review the selected date.',
    'gmail_capture_v1'=>['capture_id'=>$capture,'source_revision'=>gcc_resolve($capture)['card']['source_revision'],'request_id'=>bin2hex(random_bytes(16)),'route'=>'agent']];
$recovered=gcs_send($committed,static function($input,$packet,$authority):array{
    gcs_dispatch($input,$packet,$authority);throw new DomainException('The response connection was lost after persistence.',503);
});
$calls=$physicalTurns;$recoveredAgain=gcs_send($committed);
gcs_check($recovered['replayed']&&$recoveredAgain['assistant_message_id']===$recovered['assistant_message_id']&&$physicalTurns===$calls,
    'a committed answer survives an interrupted response and is recovered instead of regenerated');

$reviewed=gcc_resolve($capture)['card'];
$stale=['conversation_id'=>11,'input_mode'=>'text','message'=>'Use the note I just reviewed.',
    'gmail_capture_v1'=>['capture_id'=>$capture,'source_revision'=>$reviewed['source_revision'],'request_id'=>bin2hex(random_bytes(16)),'route'=>'agent']];
gcc_prepare(['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$capture,'text'=>$GLOBALS['gcText'],'note'=>'Changed in another open email view.','anchor'=>null]);
gc_reject(static fn()=>gcs_send($stale),'a changed owner note cannot enter Send under an older reviewed capture revision',[409]);
gcs_check($physicalTurns===$calls,'unreviewed capture changes are rejected before physical inference');
gcc_prepare(['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$capture,'text'=>$GLOBALS['gcText'],'note'=>$reviewed['note'],'anchor'=>null]);

$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=0 WHERE id=7');
gc_reject(static fn()=>gcs_send($send),'replaying a completed response rechecks current Gmail authority');
$history=vp3_agent_gmail_capture_history_v1($pdo,pec_user_v1(),7,11,$pdo->query('SELECT * FROM chat_messages WHERE conversation_id=11 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
$found=false;foreach($history as $row)if((int)$row['id']===$answer['assistant_message_id']){$found=true;gcs_check($row['message']==='The email source for this response is no longer available.',
    'revoked source access hides the associated private answer on history reload');}
gcs_check($found&&$physicalTurns===$calls,'source revocation cannot trigger a new Agent request');
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=1 WHERE id=7');
echo 'AGENT_GMAIL_CAPTURE_CHAT=PASS ('.$sendChecks.' assertions, native MySQL and private runtime cache)'.PHP_EOL;
