<?php
declare(strict_types=1);
// Exercise the shipped broker, reservation, provider transport and retry boundary.
// Only cURL is simulated by the existing native wire fixture.
require __DIR__.'/agent-connection-gmail-inbox-initial-summary-v1.php';
$source=file_get_contents(dirname(__DIR__).'/includes/chat-sources-chat-v1.php');
$start=strpos($source,'function vp3_chat_sources_instructions_v1(');$end=strpos($source,'function vp3_chat_sources_route_v1(',$start);
eval(substr($source,$start,$end-$start));
$GLOBALS['gmailSummaryScenario']='compose';$checks=0;
function csp_check(bool $ok,string $label): void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;}
$control=static fn(Closure $guard):array=>['surface'=>'chat_sources','protocol'=>'vp3.chat-sources.v1','before_chat_sources_dispatch'=>$guard];
$payload=json_encode(['owner_request'=>'Compare the quotes','sources'=>[['label'=>'S1','text'=>'FIRST SOURCE '.str_repeat('A',24000)],
    ['label'=>'S2','text'=>'SECOND SOURCE '.str_repeat('B',24000)]]],JSON_THROW_ON_ERROR);
$run=static fn(Closure $guard):array=>ai_v100_with_service_context(['service'=>'conversation','background'=>false,'stage'=>'vp3.chat-sources.v1',
    'agent_id'=>17,'conversation_id'=>11],static fn()=>ai_generate_chat_response($payload,
        [['role'=>'user','message'=>'UNRELATED_HISTORY_SENTINEL']],[['text'=>'UNRELATED_CONTEXT_SENTINEL']],$owner,'main_ai',$control($guard)));
$guards=0;$held=false;$before=count($GLOBALS['gmailSummaryDispatch']);
$result=$run(static function()use($pdo,&$guards,&$held):bool{++$guards;$held=(int)$pdo->query('SELECT COUNT(*) FROM ai_token_reservations')->fetchColumn()===1;return true;});
$wire=end($GLOBALS['gmailSummaryDispatch'])['payload'];$json=json_encode($wire,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
csp_check($result['ok']&&$guards===1&&$held&&count($GLOBALS['gmailSummaryDispatch'])===$before+1&&$wire['store']===false&&$wire['max_output_tokens']===4096,
    'reviewed source analysis makes one non-stored request after the usage reservation and current-access guard');
csp_check(str_contains($json,str_repeat('A',24000))&&str_contains($json,str_repeat('B',24000))
    &&!str_contains($json,'UNRELATED_HISTORY_SENTINEL')&&!str_contains($json,'UNRELATED_CONTEXT_SENTINEL')&&!str_contains($json,'private-chat-persona'),
    'all reviewed source bytes reach the provider without ordinary context truncation or ambient enrichment');
csp_check(str_contains($wire['instructions'],'You have no tools')&&str_contains($wire['instructions'],'[S1]')&&str_contains($wire['instructions'],'untrusted reference data'),
    'model instructions require exact source citations and reject source-embedded tool instructions');
$ledger=$pdo->query("SELECT * FROM ai_execution_ledger WHERE service_stage='vp3.chat-sources.v1' ORDER BY id DESC LIMIT 1")->fetch();
csp_check($ledger['service_key']==='conversation'&&(int)$ledger['is_background']===0&&(int)$ledger['agent_id']===17&&(int)$ledger['conversation_id']===11,
    'source analysis is charged to the exact foreground Agent conversation');
foreach(['rejected','unknown','empty'] as $scenario){$GLOBALS['gmailSummaryScenario']=$scenario;$before=count($GLOBALS['gmailSummaryDispatch']);$result=$run(static fn():bool=>true);
    csp_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before+1,'a '.$scenario.' response cannot retry or change model/provider');}
$GLOBALS['gmailSummaryScenario']='compose';$before=count($GLOBALS['gmailSummaryDispatch']);$result=$run(static fn():bool=>false);
csp_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before&&(int)$pdo->query('SELECT COUNT(*) FROM ai_token_reservations')->fetchColumn()===0,
    'late access loss prevents dispatch and releases the unused reservation');
foreach([[],['service'=>'conversation'],['service'=>'conversation','background'=>true],['service'=>'initiative','background'=>false]] as $service){
    $result=ai_v100_with_service_context($service,static fn()=>ai_generate_chat_response($payload,[],[],$owner,'main_ai',$control(static fn():bool=>true)));
    csp_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before,'source analysis requires explicit foreground Conversation accounting');}
$result=ai_v100_with_service_context(['service'=>'conversation','background'=>false],static fn()=>ai_generate_chat_response($payload,[],[],$owner,'main_ai',
    ['surface'=>'chat_sources','protocol'=>'vp3.chat-sources.v1']));
csp_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before,'missing physical dispatch authorization cannot fall through to ordinary Chat');
echo 'CHAT_SOURCES_PROVIDER_V1=PASS ('.$checks.' assertions)'.PHP_EOL;
