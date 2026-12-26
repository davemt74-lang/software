<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/conversation-trace-v1.php';
$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{
    if(!$ok)throw new RuntimeException($message);
    $checks++;
};
unset($_SERVER['HTTP_X_VP3_CONVERSATION_TRACE']);
Vp3ConversationTraceV1::start();
$check(!isset($GLOBALS['vp3_conversation_trace_v1']),'Tracing should be opt-in');
$_SERVER['HTTP_X_VP3_CONVERSATION_TRACE']='1';
$start=static function():Vp3ConversationTraceV1{
    Vp3ConversationTraceV1::start();
    return $GLOBALS['vp3_conversation_trace_v1'];
};
$trace=$start();
$trace->begin('planner',['prompt'=>'private-content']);
$trace->begin('provider',['model'=>'gpt-5.2','provider'=>'openai','api_key'=>'private-content']);
$trace->firstToken();
$trace->firstToken();
$trace->providerEnd(['status'=>429,'ok'=>false,'error'=>'private-content']);
$trace->end('planner','error',['reason'=>'provider_unavailable']);
$trace->begin('provider',['model'=>'gpt-private-content','provider'=>'private-content']);
$trace->providerEnd(['ok'=>true]);
$trace->specialist('private-content');
$trace->specialist('ob1');
$trace->begin('private-content');
$payload=['ok'=>true,'answer'=>'private-content','execution'=>['source'=>'vp3_tool','fallback_used'=>true,'fallback_reason'=>'private-content'],
    'tool_receipt'=>['contract'=>'vp3.tool-receipt.v1','capability'=>'images.generate','description'=>'private-content']];
$data=$trace->response($payload)['conversation_trace_v1'];
$events=$data['events'];
$check(!str_contains(json_encode($data,JSON_THROW_ON_ERROR),'private-content'),'Private payload exposed');
$check(!isset($GLOBALS['vp3_conversation_trace_v1'])&&!isset($payload['conversation_trace_v1']),'Trace leaked to saved payload');
$check($events[0]['stage']==='server.request'&&end($events)['stage']==='server.done','Missing boundaries');
$check(count(array_keys(array_column($events,'stage'),'server.token',true))===1,'First token duplicated');
$check($events[2]['model']==='gpt-5.2'&&$events[2]['provider']==='openai'&&$events[2]['reason']==='rate_limited','Provider reason lost');
$check(array_column($events,'specialist')===['ob1','image-generator'],'Specialist or receipt missing');
$check(array_column($events,'route')===['vp3_tool'],'Missing executed route');
$last=0;
foreach($events as $event){
    $check($event['at_ms']>=$last&&$event['at_ms']+($event['duration_ms']??0)<=$data['duration_ms'],'Invalid span');
    $last=$event['at_ms'];
}
$trace=$start();
$trace->begin('persist');
$failure=$trace->response(['type'=>'error'],new PDOException('private-content'))['conversation_trace_v1'];
$check(!str_contains(json_encode($failure,JSON_THROW_ON_ERROR),'private-content'),'Failure message exposed');
$check($failure['events'][1]['status']==='error'&&end($failure['events'])['reason']==='storage','Failure misclassified');
$trace=$start();
for($i=0;$i<500;$i++)$trace->skip('planner','plain_chat');
$events=$trace->response(['ok'=>true])['conversation_trace_v1']['events'];
$check(count($events)<=48&&end($events)['reason']==='truncated','Trace unbounded');
$events=$start()->response(['replayed'=>true,'conversation_trace_v1'=>$data]+$payload)['conversation_trace_v1']['events'];
$check(count($events)===2&&end($events)['reason']==='replayed','Prior work presented as current');
require_once __DIR__.'/../includes/agent-specialist-catalog-v1.php';
foreach([...array_keys(vp3_specialist_catalog_v1()),'ob1'] as $role){
    $t=$start();
    $t->begin('planner',['attempt'=>2]);$t->end('planner');
    $t->begin('route');$t->end('route','ok',['route'=>'vp3_cloud']);
    $t->specialist($role);
    $roleEvents=$t->response(['ok'=>true,'execution'=>['source'=>'vp3_cloud']])['conversation_trace_v1']['events'];
    $check(array_column($roleEvents,'specialist')===[$role],'Missing canonical role '.$role);
    $check(array_column($roleEvents,'attempt')===[2]&&array_column($roleEvents,'stage')===
        ['server.request','server.planner','server.route','server.specialist','server.execution','server.done'],'Planning, measured routing and completion must be distinct');
}
foreach(['email.read'=>'gmail','calendar.manage'=>'planning','reminders.manage'=>'tasks','topic.research'=>'research','artist.research'=>'research','photos.library.read'=>'media'] as $name=>$role){
    $events=$start()->response(['ok'=>true,'tool_receipt'=>['contract'=>'vp3.tool-receipt.v1','capability'=>$name]])['conversation_trace_v1']['events'];
    $check(array_column($events,'specialist')===[$role],'Missing alias '.$name);
}
foreach(['blocked'=>'skipped','clarification_required'=>'skipped','failed'=>'error'] as $status=>$expected){
    $events=$start()->response(['ok'=>true,'tool_receipt'=>['contract'=>'vp3.tool-receipt.v1','capability'=>'images.generate','status'=>$status]])['conversation_trace_v1']['events'];
    $check($events[1]['status']===$expected&&$events[2]['status']===$expected,'Misleading success for '.$status);
}
echo "PASS conversation trace, $checks checks\n";
