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

$initial10=$checks;
$step10=static fn($op,$s,$extra=[])=>$app($extra+['operation'=>$op,'revision'=>$s['revision'],'visit'=>$s['personal']['visit'],
    'ticket'=>$s['personal']['ticket']??null,'preview'=>$s['personal']['preview']??null]);
$visit10=static fn($card,$s)=>$step10('observe',$s,['panel'=>$card]);
$begin10=$app();
$one10=$visit10('voicemail',$begin10);
bad(fn()=>$visit10('voicemail',$begin10),'second vote on same visit refused');
bad(fn()=>$visit10('bogus',$one10),'no custom panel events');
$two10=$visit10('calls',$one10);
$three10=$visit10('voicemail',$two10);
$four10=$visit10('voicemail',$three10);
c($four10['personal']['phase']==='learning'&&$four10===$app(),'reads are never visits and no offer before five');
$offer10=$visit10('voicemail',$four10);
c($offer10['personal']['before']===[4,5]&&$offer10['layout']===$begin10['layout'],'four of five first choices offer a change without applying it');
bad(fn()=>$step10('try',$offer10),'preview is mandatory');
bad(fn()=>$step10('keep',$offer10),'no silent approval');
$preview10=$step10('preview',$offer10);
c($preview10['personal']['candidate']['cards']===['voicemail','calls','insights','practice','contacts','schedules']&&$app()['layout']===$begin10['layout'],'read-only preview');
bad(fn()=>$step10('try',$preview10,['preview'=>'wrong']),'forged preview');
$renew10=$step10('preview',$offer10);
bad(fn()=>$step10('try',$preview10),'superseded preview');
$week10=$step10('try',$renew10);
c($week10['layout']===$preview10['personal']['candidate']&&$week10['revision']===0&&$week10['personal']['phase']==='trial','trial overlays original setting');
bad(fn()=>$step10('try',$renew10),'used preview');
c($app(['agent_id'=>7,'conversation_id'=>12])===$week10,'another private tab with this agent sees the trial');
c($app(['agent_id'=>9,'conversation_id'=>13,'line_agent'=>9,'number_id'=>3])===$begin10,'other agent unchanged');
c(action('operator_review',['conversation_id'=>21,'number_id'=>2,'line_agent'=>8]+$appInput,2)['app']===$begin10,'other owner unchanged');
$sample10=$visit10('contacts',$visit10('voicemail',$week10));
c($sample10['personal']['during']===[1,2],'counts first choices without storing contact details');
$expire10=static function()use($pdo){
    $row=vp3_trial_read_v1($pdo,1,7,'operator',true);$t=$row['body'];$t['until']=time()-1;
    $pdo->beginTransaction();vp3_trial_write_v1($pdo,1,7,'operator',$row,$t);$pdo->commit();
};
$expire10();
$review10=$app();
c($review10['layout']===$begin10['layout']&&$review10['personal']['phase']==='review'&&str_contains($review10['personal']['summary'],'1 of 2'),'after the week normal layout applies even if no worker ran');
$keep10=$step10('keep',$review10);
c($keep10['revision']===1&&$keep10['previous']===$begin10['layout']&&$keep10['layout']===$week10['layout'],'permanent confirmation preserves undo');
bad(fn()=>$step10('restore',$review10),'stale review cannot undo a new layout');
$undo10=$step10('undo',$keep10);
c($undo10['layout']===$begin10['layout']&&$undo10['personal']['phase']==='off','undo remains effective and further prompts stop');
$restart10=static function($s)use($step10,$visit10){
    $s=$step10('resume',$s);
    for($i=0;$i<5;$i++)$s=$visit10('voicemail',$s);
    return $s;
};
$decline10=$step10('dismiss',$restart10($undo10));
c($decline10['personal']['phase']==='off'&&$decline10['personal']['history'][0]['decision']==='dismiss','dismissal persists and can be reset');
$empty10=$step10('try',$step10('preview',$restart10($decline10)));
$expire10();
c(str_contains($app()['personal']['summary'],'No trial activity'),'no fabricated improvement during a quiet week');
$back10=$step10('restore',$app());
c($back10['layout']===$begin10['layout']&&$back10['revision']===$undo10['revision'],'restore without modifying permanent settings');
$manual10=$step10('try',$step10('preview',$restart10($back10)));
$alternative10=['cards'=>['contacts','voicemail','insights'],'compact'=>true,'pinned'=>false];
$changed10=$step10('save',$manual10,['layout'=>$alternative10]);
bad(fn()=>$step10('keep',$manual10),'manual edit supersedes trial');
$restricted10=$step10('preview',$restart10($changed10));
c($restricted10['personal']['candidate']===['cards'=>['voicemail','contacts','insights'],'compact'=>true,'pinned'=>false],'hidden panels, density and pinning respected');
$restore10=$step10('restore',$step10('try',$restricted10));
c($restore10['layout']===$alternative10&&$restore10['personal']['phase']==='off','early restore returns the exact custom layout');
$pause10=$step10('stop',$visit10('voicemail',$step10('resume',$restore10)));
c($pause10['personal']['phase']==='off'&&!isset(vp3_trial_read_v1($pdo,1,7,'operator',false)['body']['visits']),'pause clears observations');
c((int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn()===$beforeCalls,'testing presentation never makes calls');
$pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE specialist='operator' AND agent_id=7");
echo 'OPERATOR_TRIAL=PASS ('.($checks-$initial10)." additional checks)\n";
if(in_array('--emit-trial',$argv,true))echo 'TRIAL_JSON='.json_encode(compact('begin10','one10','offer10','renew10','week10','sample10','review10','keep10','decline10','back10','changed10'),JSON_THROW_ON_ERROR)."\n";

// Supply only the Initiative opt-in for this phone fixture. The Education
// integration suite additionally exercises the real policy and worker.
require_once dirname(__DIR__).'/includes/agent-initiative-scope-v1.php';
require_once dirname(__DIR__).'/includes/agent-personal-feed-v1.php';
if(!function_exists('vp3_initiative_report_gate_v1')){
    function vp3_initiative_report_gate_v1($pdo,$user,$cid,$aid){return $cid===11&&$aid===0?'ready':'paused';}
}
$phonePolicy=['conversation_id'=>11,'agent_id'=>0,'enabled'=>true,'revision'=>'test'];
$phoneDeliver=static fn()=>vp3_phone_workspace_atomic_v1(db(),static fn()=>vp3_personal_notices_v1(db(),user(),$phonePolicy,[],true));
$testPost=$app();
for($i=0;$i<5;$i++)$testPost=$visit10('voicemail',$testPost);
c(!vp3_personal_notices_v1($pdo,user(),$phonePolicy,['paused'=>true]),'pausing discovery suppresses Operator invitations');
$pdo->exec("UPDATE phone_cloud_numbers_v100 SET status='suspended' WHERE id=1");
c(!$phoneDeliver(),'a blocked line cannot send a pending invitation');
$pdo->exec("UPDATE phone_cloud_numbers_v100 SET status='ready' WHERE id=1");
$notice10=$phoneDeliver();
c(($notice10[0]['message_id']??0)>0&&!$phoneDeliver(),'selected assigned agent posts once to private system Main Feed');
$started10=$step10('try',$step10('preview',$testPost));
c(!$phoneDeliver(),'no premature result');
$expire10();
c($phoneDeliver()[0]['review']&&!$phoneDeliver(),'one end-of-week review on the same feed');
$pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE specialist='operator' AND agent_id=7");
echo 'OPERATOR_TRIAL_FEED=PASS (5 additional checks)'.PHP_EOL;
