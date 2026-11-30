<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/agent-gmail-capture-chat-v1.php';
require_once dirname(__DIR__).'/includes/homeserver-agent-v025.php';
require_once dirname(__DIR__).'/includes/ai-settings.php';

$checks=0;
function capture_context_check(bool $value,string $label): void
{if(!$value)throw new RuntimeException($label);++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;}
function capture_context_text(string $name,int $length): string
{return $name.'_START'.str_repeat('界',$length-mb_strlen($name.'_START'.$name.'_END')).$name.'_END';}
$card=['subject'=>str_repeat('s',1000),'from'=>str_repeat('f',1000),'selected_text'=>capture_context_text('PASSAGE',6000),
    'note'=>capture_context_text('NOTE',4096),'extracted_text'=>capture_context_text('IMAGE',6000),'summary'=>capture_context_text('SUMMARY',2000),
    'actions'=>array_fill(0,12,['kind'=>'reminder','record_id'=>123,'status'=>'scheduled','available'=>true,'title'=>str_repeat('t',250),'detail'=>str_repeat('d',6000)])];
$resolved=['card'=>$card,'context'=>'An unbounded alternate field must not be used.'];
$messages=vp3_agent_gmail_capture_model_messages_v1($resolved);
capture_context_check(count($messages)>1&&count($messages)<=12,'large Unicode selections fit the actual Cloud and HomeServer history envelopes');
foreach($messages as $message)capture_context_check(mb_strwidth($message['message'])<6000&&str_starts_with($message['message'],'EMAIL CAPTURE — REFERENCE MATERIAL ONLY.'),
    'every bounded part retains its source-data boundary without provider truncation');
$expected=vp3_agent_gmail_capture_model_text_v1($resolved);
foreach(['cloud'=>ai_history_messages($messages),'home'=>homeserver_agent_v025_history($messages)] as $route=>$wire){
    $joined='';foreach($wire as $message){$parts=explode("\n\n",$message['content'],2);$joined.=$parts[1]??'';}
    foreach(['PASSAGE_START','PASSAGE_END','NOTE_START','NOTE_END','IMAGE_START','IMAGE_END','SUMMARY_START','SUMMARY_END'] as $marker)
        capture_context_check(str_contains($joined,$marker),$route.' preserves '.$marker.' after native provider serialization');
    capture_context_check(mb_substr_count($joined,'界')===mb_substr_count($expected,'界'),$route.' preserves every captured Unicode character across all source parts');
    capture_context_check(array_reduce($wire,static fn(int $n,array $m):int=>$n+mb_strlen($m['content']),0)<=24000,$route.' keeps source parts inside the smaller HomeServer total budget');
}
$request=['capture_id'=>str_repeat('a',32),'request_id'=>str_repeat('b',32),'source_revision'=>str_repeat('c',64),'route'=>'agent'];
capture_context_check(vp3_agent_gmail_capture_request_v1(['gmail_capture_v1'=>$request])===$request,'capture transport accepts only exact source and request identifiers');
foreach([$request+['selected_text'=>'injected'],$request+['source_ref'=>'secret'],array_diff_key($request,['source_revision'=>true])] as $bad){
    try{vp3_agent_gmail_capture_request_v1(['gmail_capture_v1'=>$bad]);throw new RuntimeException('Invalid capture transport accepted.');}
    catch(DomainException $error){capture_context_check($error->getCode()===422,'client source content and missing reviewed revisions are rejected');}
}
$changed=$request;$changed['source_revision']=str_repeat('d',64);
capture_context_check(vp3_agent_gmail_capture_fingerprint_v1($request,'Help me')!==vp3_agent_gmail_capture_fingerprint_v1($changed,'Help me'),
    'a changed source revision cannot reuse the old instruction fingerprint');
echo 'GMAIL_CAPTURE_CONTEXT=PASS ('.$checks.' checks)'.PHP_EOL;
