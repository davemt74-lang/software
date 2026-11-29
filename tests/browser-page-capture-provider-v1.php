<?php
declare(strict_types=1);
// Native broker, reservations and physical request builders; only provider HTTP is controlled.
require __DIR__.'/agent-connection-gmail-inbox-initial-summary-v1.php';
require_once dirname(__DIR__).'/includes/gmail-email-capture-input-v1.php';
$protocol='vp3.browser-page-capture.v1';$capture=['mode'=>'text','text'=>'Selected workshop December 12.','image'=>''];
$control=static fn(Closure $guard,array $value):array=>['surface'=>'tool_json','protocol'=>$protocol,'browser_page_capture'=>true,'browser_capture_input'=>$value,'before_browser_capture_dispatch'=>$guard];
$review=static fn(Closure $guard,array $value):array=>ai_v100_with_service_context(['service'=>'conversation','background'=>false,'stage'=>$protocol,'agent_id'=>17,'conversation_id'=>11,'job_key'=>'browser-capture:provider-test'],static fn()=>ai_generate_chat_response('{"owner_instruction":"Analyze only this selected page area"}',[['role'=>'user','message'=>'unrelated private Chat']],[['text'=>'unrelated private Knowledge']],$owner,'main_ai',$control($guard,$value),$value['mode']==='photo'?[$value['image']]:[]));
$GLOBALS['gmailSummaryScenario']='compose';$calls=count($GLOBALS['gmailSummaryDispatch']);$guards=0;$held=false;
$response=$review(static function()use($pdo,&$guards,&$held):bool{++$guards;$held=(int)$pdo->query('SELECT COUNT(*) FROM ai_token_reservations')->fetchColumn()===1;return true;},$capture);
$wire=end($GLOBALS['gmailSummaryDispatch'])['payload'];$json=json_encode($wire,JSON_THROW_ON_ERROR);
check_gmail_summary(!empty($response['ok'])&&$guards===1&&$held&&count($GLOBALS['gmailSummaryDispatch'])===$calls+1&&$wire['store']===false&&$wire['max_output_tokens']===4096,'selected page analysis dispatches once after a native reservation with provider storage disabled');
check_gmail_summary(str_contains($json,'visible webpage')&&str_contains($json,'untrusted data')&&!str_contains($json,'unrelated private Chat')&&!str_contains($json,'unrelated private Knowledge')&&!str_contains($json,'private-chat-persona'),'the actual page request contains the dedicated data-only contract and no unrelated history, RAG or persona');
$ledger=$pdo->query("SELECT * FROM ai_execution_ledger WHERE service_stage='vp3.browser-page-capture.v1' ORDER BY id DESC LIMIT 1")->fetch();
check_gmail_summary($ledger['service_key']==='conversation'&&(int)$ledger['is_background']===0&&(int)$ledger['agent_id']===17&&(int)$ledger['conversation_id']===11,'actual usage retains the selected Agent, Chat and foreground service');
$image='data:image/jpeg;base64,'.trim(file_get_contents(__DIR__.'/fixtures/tv-frame.b64'));$photo=['mode'=>'photo','text'=>'','image'=>$image];$calls=count($GLOBALS['gmailSummaryDispatch']);$response=$review(static fn():bool=>true,$photo);$wire=end($GLOBALS['gmailSummaryDispatch'])['payload'];
check_gmail_summary(!empty($response['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls+1&&$wire['input'][0]['content'][1]===['type'=>'input_image','image_url'=>$image],'the production photo builder receives only the bounded selected JPEG');
foreach(['rejected','unknown','empty'] as $scenario){$GLOBALS['gmailSummaryScenario']=$scenario;$calls=count($GLOBALS['gmailSummaryDispatch']);$response=$review(static fn():bool=>true,$capture);check_gmail_summary(empty($response['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls+1,'a '.$scenario.' page attempt does not retry or fall back to another provider');}
$GLOBALS['gmailSummaryScenario']='compose';$calls=count($GLOBALS['gmailSummaryDispatch']);$response=$review(static fn():bool=>false,$capture);check_gmail_summary(empty($response['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls,'revocation at the real dispatch boundary prevents the physical request');
$calls=count($GLOBALS['gmailSummaryDispatch']);$response=ai_v100_with_service_context(['service'=>'conversation','background'=>false,'stage'=>$protocol,'agent_id'=>17,'conversation_id'=>11],static fn()=>ai_generate_chat_response('Unclaimed browser capture',[],[],$owner,'main_ai',['surface'=>'tool_json','protocol'=>$protocol,'browser_capture_input'=>$capture]));
check_gmail_summary(empty($response['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls,'a page protocol without the trusted claim cannot fall through to normal Chat');
$calls=count($GLOBALS['gmailSummaryDispatch']);
$reading=ai_v100_with_service_context(['service'=>'conversation','background'=>false,'stage'=>'vp3.browser-page-reading.v1','agent_id'=>17,'conversation_id'=>11],static fn()=>ai_generate_chat_response('{"selected_text":"Camera workshop"}',[],[],$owner,'main_ai',array_replace($control(static fn():bool=>true,$capture),['protocol'=>'vp3.browser-page-reading.v1'])));
$wire=end($GLOBALS['gmailSummaryDispatch'])['payload'];$json=json_encode($wire,JSON_THROW_ON_ERROR);
check_gmail_summary(!empty($reading['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls+1&&$wire['store']===false&&str_contains($json,'literal supporting excerpt')&&str_contains($json,'Curiosity'),'Page understanding uses the production metered request and its quoted-source contract');
$autoProtocol='vp3.browser-page-auto-reading.v1';
$autoControl=array_replace($control(static fn():bool=>true,$capture),['protocol'=>$autoProtocol,'browser_page_automatic'=>true]);
$calls=count($GLOBALS['gmailSummaryDispatch']);
$autoResponse=ai_v100_with_service_context(['service'=>'initiative','background'=>true,'stage'=>$autoProtocol,'agent_id'=>17,'conversation_id'=>11,'job_key'=>'auto-provider-test'],static fn()=>ai_generate_chat_response('Approved automatic page reading',[],[],$owner,'main_ai',$autoControl));
check_gmail_summary(!empty($autoResponse['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls+1,'Automatic page reading uses a single physical metered background request');
$autoLedger=$pdo->query("SELECT * FROM ai_execution_ledger WHERE service_stage='vp3.browser-page-auto-reading.v1' ORDER BY id DESC LIMIT 1")->fetch();
check_gmail_summary($autoLedger['service_key']==='initiative'&&(int)$autoLedger['is_background']===1&&(int)$autoLedger['agent_id']===17&&(int)$autoLedger['conversation_id']===11,'Automatic usage is recorded against Initiative, the exact Agent and its native Chat');
foreach([['conversation',false,$autoControl],['initiative',false,$autoControl],['initiative',true,array_replace($autoControl,['browser_page_automatic'=>false])],['initiative',true,array_replace($autoControl,['before_browser_capture_dispatch'=>null])]] as [$svc,$bg,$ctl]){
 $calls=count($GLOBALS['gmailSummaryDispatch']);$x=ai_v100_with_service_context(['service'=>$svc,'background'=>$bg,'stage'=>$autoProtocol,'agent_id'=>17,'conversation_id'=>11],static fn()=>ai_generate_chat_response('Unapproved automatic attempt',[],[],$owner,'main_ai',$ctl));
 check_gmail_summary(empty($x['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls,'Automatic analysis cannot bypass background accounting or its trusted claim');
}
foreach(['rejected','unknown','empty'] as $scenario){$GLOBALS['gmailSummaryScenario']=$scenario;$calls=count($GLOBALS['gmailSummaryDispatch']);$x=ai_v100_with_service_context(['service'=>'initiative','background'=>true,'stage'=>$autoProtocol,'agent_id'=>17,'conversation_id'=>11],static fn()=>ai_generate_chat_response('Approved automatic attempt',[],[],$owner,'main_ai',$autoControl));check_gmail_summary(empty($x['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$calls+1,'An automatic '.$scenario.' provider result never retries or falls back');}
echo "BROWSER_PAGE_PROVIDER=PASS\n";
