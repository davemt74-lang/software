<?php
declare(strict_types=1);
// Run in the real Operator review fixture on SQLite and MySQL.
require_once dirname(__DIR__).'/includes/agent-discovery-schema-v1.php';
$beforeApp=$checks;
if(!function_exists('vp3_participant_scope_v1')){
    function vp3_participant_scope_v1(){return $GLOBALS['operator_app_participant']??null;}
}
$appInput=['mode'=>'app_layout','line_agent'=>7,'number_id'=>1,'operation'=>'load'];
$app=static fn(array $extra=[])=>action('operator_review',$extra+$appInput)['app'];
if(!table_exists('agent_personal_settings_v1')){
    c(!$app()['writable'],'layout is read-only before the settings upgrade');
    bad(fn()=>$app(['operation'=>'reset','revision'=>0]),'upgrade required for writes');
}
vp3_discovery_install_v1($pdo);
$pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE specialist='operator' AND setting_name='app_layout'");
$firstApp=$app();
c($firstApp['revision']===0&&$firstApp['writable']&&$firstApp['layout']===$firstApp['defaults'],'standard layout on first open');
// Assignment and purchase store "unconfigured". Voice activation only updates voice_enabled.
$lineProjection=static fn()=>array_column(api('GET',['conversation_id'=>11])['state']['numbers'],null,'id')[1];
$pdo->exec("UPDATE phone_cloud_numbers_v100 SET status='unconfigured',voice_enabled=0 WHERE id=1");
c(!$lineProjection()['operator_review_ready'],'assignment without activation stays unavailable');
bad(fn()=>$app(['operator_review_ready'=>true]),'browser cannot grant review access');
bad(fn()=>$dash8(),'unactivated line cannot load the dashboard');
$pdo->exec('UPDATE phone_cloud_numbers_v100 SET voice_enabled=1 WHERE id=1');
$activated=$lineProjection();
c($activated['status']==='unconfigured'&&$activated['operator_review_ready']===true,'activated line is usable without rewriting carrier state');
c($app()===$firstApp&&$dash8()['calls']>0,'both dashboard requests work after voice activation');
c(isset($dash8($detail8)['practice']),'activated line opens the original private training detail');
c($app(['operation'=>'save','revision'=>0,'layout'=>['compact'=>true]+$firstApp['layout']])['layout']['compact'],'activated line saves the layout');
$pdo->exec("UPDATE phone_cloud_numbers_v100 SET status='suspended' WHERE id=1");
c(!$lineProjection()['operator_review_ready'],'explicit block wins over an old voice flag');
bad(fn()=>$app(['operation'=>'undo','revision'=>1]),'a suspended line cannot change an existing layout');
bad(fn()=>$dash8($detail8),'suspended line loses access to private training');
$pdo->exec("UPDATE phone_cloud_numbers_v100 SET status='ready' WHERE id=1");
$pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE specialist='operator' AND setting_name='app_layout'");
c($lineProjection()['operator_review_ready']&&$app()===$firstApp,'ready line still opens the original layout');
bad(fn()=>api('GET',['action'=>'operator_review']+$appInput),'no layout reads by GET');
bad(fn()=>$app(['csrf_token'=>'']),'CSRF checked');
bad(fn()=>$app(['conversation_id'=>0]),'saved Chat required');
bad(fn()=>$app(['conversation_id'=>21]),'foreign Chat');
bad(fn()=>$app(['number_id'=>2,'line_agent'=>8]),'foreign number');
bad(fn()=>$app(['line_agent'=>9]),'reassigned number');
bad(fn()=>$app(['number_id'=>3,'line_agent'=>9]),'same owner but not selected');
bad(fn()=>$app(['operation'=>'dial']),'unknown operation');
$GLOBALS['operator_app_participant']=['id'=>5];
bad(fn()=>$app(),'participant view rejected');
unset($GLOBALS['operator_app_participant']);
$draftApp=['cards'=>['voicemail','practice','contacts'],'compact'=>true,'pinned'=>false];
$saveApp=['operation'=>'save','revision'=>0,'layout'=>$draftApp];
foreach([['cards'=>[]],['cards'=>['calls','calls']],['cards'=>['dial']],['cards'=>[['calls']]],
    ['cards'=>[1=>'calls']],['cards'=>['../calls']],['compact'=>1],['pinned'=>'on'],['script'=>'call()'],
    ['enabled'=>true],['destination'=>'+16025550122']] as $badLayout){
    bad(fn()=>$app(['layout'=>$badLayout+$draftApp]+$saveApp),'reject malformed layout and behavioral fields');
}
bad(fn()=>$app(['operation'=>'undo','revision'=>0]),'no undo before first change');
$beforeCalls=(int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn();
$savedApp=$app($saveApp);
c($savedApp['layout']===$draftApp&&$savedApp['previous']===$firstApp['layout']&&$savedApp['revision']===1,'first save and recoverable original');
c($app(['agent_id'=>7,'conversation_id'=>12])===$savedApp,'another private Chat with the same line agent reads the saved layout');
c($app(['agent_id'=>9,'conversation_id'=>13,'line_agent'=>9,'number_id'=>3])===$firstApp,'isolated by agent even for same account');
c(action('operator_review',['conversation_id'=>21,'number_id'=>2,'line_agent'=>8]+$appInput,2)['app']===$firstApp,'isolated by account');
bad(fn()=>$app(['layout'=>$firstApp['layout']]+$saveApp),'stale write');
bad(fn()=>$app(['operation'=>'undo','revision'=>'1']),'malformed version');
c($app(['revision'=>1]+$saveApp)===$savedApp,'no-op leaves undo and version intact');
$resetApp=$app(['operation'=>'reset','revision'=>1]);
c($resetApp['layout']===$firstApp['defaults']&&$resetApp['revision']===2,'reset');
bad(fn()=>$app(['operation'=>'undo','revision'=>1]),'stale undo');
$undoApp=$app(['operation'=>'undo','revision'=>2]);
c($undoApp['layout']===$draftApp&&$undoApp['revision']===3,'undo reset');
for($v=3;$v<12;$v++)$undoApp=$app(['operation'=>'undo','revision'=>$v]);
c(count($undoApp['history'])===8&&$undoApp['history'][0]['revision']===12,'bounded layout history, newest first');
$rawApp=$pdo->query("SELECT body_json FROM agent_personal_settings_v1 WHERE specialist='operator' AND agent_id=7")->fetchColumn();
c(!str_contains($rawApp,'+1602')&&!str_contains($rawApp,'conversation')&&!str_contains($rawApp,'binding'),'no call data in layout');
c((int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn()===$beforeCalls,'layout changes never place calls');
$pdo->exec("UPDATE agent_personal_settings_v1 SET body_json='{\"format\":2}' WHERE specialist='operator' AND agent_id=7");
bad(fn()=>$app(['operation'=>'reset','revision'=>12]),'unknown format cannot be overwritten');
$pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE specialist='operator' AND setting_name='app_layout'");
echo "OPERATOR_APP=PASS (".($checks-$beforeApp)." additional checks)\n";
