<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli' || function_exists('db')) exit(64);
putenv('VP3_FITNESS_CLIENT_SECRET='.bin2hex(random_bytes(32)));
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
require __DIR__.'/fixtures/connected-sources-v5.php';
foreach (['fitness-followups-v28','connected-sites-chat-v1','agent-chat-replay-v1','agent-initiative-followups-v1','agent-owner-decisions-v6'] as $file)
    require_once dirname(__DIR__).'/includes/'.$file.'.php';
$pdo->exec("CREATE TABLE user_connected_sites(id INTEGER PRIMARY KEY,user_id INTEGER,app_key TEXT,client_id TEXT,status TEXT,metadata_json TEXT);
    INSERT INTO user_connected_sites VALUES(1,1,'fitness','fitness','active',NULL);
    ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER DEFAULT 0;
    UPDATE chat_conversations SET is_shared=1 WHERE id=171");
vp3_main_feed_install_v1($pdo);
$pdo->exec('INSERT INTO agent_main_feeds_v1 VALUES(1,170)');
vp3_role_install_v3($pdo);
vp3_owner_install_v6($pdo);
vp3_fit_install_v1($pdo);
vp3_fit_follow_install_v28($pdo);
vp3_fit_follow_install_v28($pdo);
require_once dirname(__DIR__).'/includes/agent-review-domains-v8.php';
$principal=vp3_initiative_principal_v1($pdo,$one,17);
$ask=static function(string $query,int $cid=170)use($one,$principal,$pdo):string {
    $plan=vp3_connected_sites_chat_request_v1($pdo,$one,$principal,$query,$cid);
    if ($plan===null) return '';
    return vp3_connected_sites_chat_v1($pdo,$one,$principal,$query,$cid,12,$plan)['answer'];
};
$wire=static function(string $op,array $extra=[])use($pdo):array {
    $key=getenv('VP3_FITNESS_CLIENT_SECRET');
    $body=json_encode(['uid'=>1,'ts'=>time(),'op'=>$op]+$extra,JSON_THROW_ON_ERROR);
    return vp3_fit_receive_v1($pdo,$key,$body,hash_hmac('sha256',"VP3-Fitness/13\n".$body,$key));
};
require_once dirname(__DIR__).'/includes/fitness-chat-card-v1.php';
$card=static fn()=>vp3_fitness_chat_card_sync_v1($pdo,$one,17,170);
$both='Compare my meals and workouts';
$meal='Fitness Specialist, compare my meals';
scope_check(str_contains($ask($meal),'no active'),'Disabled specialist cannot read nutrition');
si_edit('fitness',['enabled'=>true]);
scope_check($wire('nutrition-check')['state']==='consent' && str_contains($ask($both),'Workout sharing is off')
    && str_contains($ask($both),'Nutrition sharing is off'),'Identity alone grants neither scope');
vp3_fit_choice_v1($pdo,$one,'allow');
$workout=['ref'=>hash('sha256','example'),'started'=>time()-180,'seconds'=>75,'moves'=>[['Bicycle',75,6]]];
$pdo->prepare('INSERT INTO vp3_fit_reports_v1 VALUES(?,?,?,?)')->execute([1,$workout['ref'],$workout['started'],json_encode($workout)]);
scope_check(!str_contains($ask($meal),'Bicycle')&&str_contains($ask($both),'Bicycle')&&str_contains($ask($both),'Nutrition sharing is off'),
    'Workout-only accounts never substitute workouts for meal questions');
vp3_fit_choice_v1($pdo,$one,'pause');
$choice=static fn($op)=>vp3_nutrition_choice_v29($pdo,$one,'nutrition-'.$op,vp3_nutrition_settings_v29($pdo,1)['revision']??'');
scope_check($choice('allow')&&!vp3_nutrition_choice_v29($pdo,$one,'nutrition-pause',''),'Explicit nutrition grant rejects a stale settings form');
$key=$wire('nutrition-check')['approval'];
$local=(new DateTimeImmutable('now',new DateTimeZone('America/Phoenix')))->modify('+1 day')->setTime(9,0);
$now=$local->getTimestamp()-86400;
$day=$local->modify('-1 day')->format('Y-m-d');
$totals=array_fill_keys(array_keys(VP3_NUTRIENTS_V29),['value'=>null,'known'=>0,'partial'=>false]);
$totals['kcal']=['value'=>314,'known'=>2,'partial'=>false];
$totals['protein']=['value'=>17.5,'known'=>1,'partial'=>true];
$s=['day'=>$day,'zone'=>'America/Phoenix','revision'=>1,'meals'=>1,'items'=>2,'waterMl'=>200,'drinkMl'=>0,'totals'=>$totals];
$send=static fn(array $s,?string $approval=null)=>$wire('nutrition-send',['summary'=>$s,'approval'=>$approval??$key])['state'];
scope_check($send($s)==='sent' && $send($s)==='sent' && $send($s,'')==='consent','Signed replacement is idempotent and requires the current grant');
foreach ([$s+['photo'=>'jpeg'],['totals'=>['protein'=>['notes'=>'secret']+$totals['protein']]+$totals]+$s,
    ['zone'=>'owner@example.org']+$s,['day'=>'2027-02-29']+$s,['items'=>1]+$s] as $bad) {
    try { $send($bad); throw new LogicException('Accepted invalid summary'); }
    catch (InvalidArgumentException $e) {}
}
$diary=$card();
scope_check(!$diary['workouts_allowed'] && !$diary['workouts'] && $diary['nutrition_allowed']
    && $diary['nutrition']===['day'=>$day,'kcal'=>314,'partial'=>false,'water_ml'=>200]
    && !$diary['activity'],'Nutrition-only Chat card keeps the diary date and omits unshared workouts');
scope_check(str_contains($ask('Compare my meals'),'314 kcal')&&str_contains($ask($meal),'17.5 g protein (partial)')
    &&str_contains($ask($both),'Workout sharing is off')&&!str_contains($ask('Compare my workouts'),'314 kcal'),
    'Nutrition-only accounts get dated coverage with missing and partial facts');
scope_check(!str_contains($ask($meal,171),'314')&&!str_contains($ask($meal,190),'314')&&!$ask('Send my meals')
    &&!$ask('Review their meals')&&!$ask('Schedule my meals'),'Shared, third-party and scheduling routes receive no reports');
vp3_fit_choice_v1($pdo,$one,'allow');
scope_check(str_contains($ask($both),'Bicycle')&&str_contains($ask($both),'314 kcal')
    && !str_contains($ask($meal),'Bicycle') && !str_contains($ask('Compare my workouts'),'314 kcal'),'Combined review retains independent permissions');
scope_check(str_contains($ask($meal.' today'),'314 kcal') && !str_contains($ask($meal.' yesterday'),'314 kcal'),
    'Single-day questions respect the diary clock and never substitute a different date');
$setStart=static function(int $time)use($pdo,$workout):void {
    $pdo->prepare('UPDATE vp3_fit_reports_v1 SET started=?,summary=? WHERE owner_id=1 AND session_ref=?')
        ->execute([$time,json_encode(['started'=>$time]+$workout),$workout['ref']]);
};
$first=$local->modify('-7 days')->setTime(0,0)->getTimestamp();
$setStart($first);
scope_check(str_contains($ask($both),'Bicycle')&&str_contains($ask($both),$day.' America/Phoenix'),'Combined review includes the first instant of the local diary week');
$setStart($first-1);
scope_check(!str_contains($ask($both),'Bicycle') && str_contains($ask($both),'No shared workouts') && str_contains($ask('Compare my workouts'),'Bicycle'),
    'A workout before the diary week stays available only in the separate workout review');
$setStart($workout['started']);
$fact=['source_kind'=>'nutrition_summary','nutrition_authorized'=>true,'coverage_checked'=>true,'revision'=>1,'current_revision'=>1];
scope_check(!vp3_review_domain_stop_v8('fitness',$fact) && vp3_review_domain_stop_v8('fitness',['current_revision'=>2]+$fact)
    && vp3_review_domain_stop_v8('fitness',['nutrition_authorized'=>false]+$fact),'Review rules refuse stale or revoked nutrition evidence');
vp3_fit_choice_v1($pdo,$one,'pause');
scope_check(!vp3_fit_follow_scope_v28($pdo,$one,$now,true),'On request cannot subscribe to private delivery');
si_edit('fitness',['activity_mode'=>'proactive']);
$scope=vp3_fit_follow_scope_v28($pdo,$one,$now,true);
$config=['digest'=>'1','clock'=>'09:00','zone'=>'America/Phoenix','policy_stamp'=>$scope['stamp'],
    'nutrition_revision'=>vp3_nutrition_settings_v29($pdo,1)['revision']];
scope_check(vp3_nutrition_schedule_v29($pdo,$one,$config,$now)&&!vp3_nutrition_schedule_v29($pdo,$one,$config,$now)
    &&vp3_nutrition_tick_v29($pdo,1,$local->getTimestamp()-1)===0,'Digest requires independent opt-in and a completed local date');
$policy=vp3_initiative_policy_v1($one,17);
$pdo->prepare('INSERT INTO vp3_owner_quiet_v6 VALUES(1,17,170,?,0,1440,?,1)')->execute([$policy['revision'],'UTC']);
scope_check(!vp3_nutrition_tick_v29($pdo,1,$local->getTimestamp()),'Quiet hours defer delivery');
$pdo->exec('DELETE FROM vp3_owner_quiet_v6');
$s['totals']['kcal']['value']=428;$s['revision']=2;
scope_check($send($s)==='sent','Correct pending report');
$pdo->exec('DELETE FROM agent_activity_state');
scope_check(vp3_fit_follow_tick_v28($pdo,5,$local->getTimestamp())['processed']===1 &&
    vp3_fit_follow_tick_v28($pdo,5,$local->getTimestamp()+90)['processed']===0,'Regular worker posts exactly once even with Chat closed');
$rows=$pdo->query("SELECT id,role,message,context_json,created_at FROM chat_messages WHERE conversation_id=170 AND context_json LIKE '%fitness_followup_v28%'")->fetchAll();
$read=static fn()=>vp3_agent_chat_history_content_v2160($pdo,$one,17,170,$rows)[0]['message'];
scope_check(count($rows)===1 && !str_contains(json_encode($rows),'428 kcal') && str_contains($read(),'428 kcal') && !str_contains($read(),'314 kcal'),
    'Stored receipts are generic, replay projects the corrected day');
$delivered=$card();
scope_check($delivered['nutrition']['kcal']===428 && array_column($delivered['activity'],'action')===['nutrition_review'],
    'Nutrition card receipt matches the approved, published digest');
$s['revision']=3;$s['totals']['kcal']['value']=501;
scope_check($send($s)==='sent'&&str_contains($read(),'501 kcal')&&!str_contains($read(),'428 kcal'),'Existing posts update without duplication');
scope_check($wire('nutrition-remove',['summary'=>['day'=>$day,'revision'=>4],'approval'=>$key])['state']==='sent'
    &&$send($s)==='stale'&&!str_contains($read(),'501 kcal')&&!str_contains($ask($meal),'501 kcal'),'Tombstones prevent stale delivery and replay');
$retracted=$card();
scope_check(!$retracted['nutrition'] && !$retracted['activity'] && $retracted['nutrition_allowed'],
    'Removing a day hides both the totals and the review from the card');
$s['revision']=5;$send($s);
scope_check($choice('pause')&&$send($s)==='consent'&&!str_contains($read(),'501 kcal')&&$choice('allow')&&$send($s)==='consent'
    &&!str_contains($ask($meal),'501 kcal'),'Resume requires a new preview and cannot resurface hidden days');
$s['revision']=6;$send($s,$wire('nutrition-check')['approval']);
si_edit('fitness',['enabled'=>false]);
scope_check(!vp3_nutrition_grant_v29($pdo,1)&&!$pdo->query('SELECT COUNT(*) FROM vp3_fit_days_v29')->fetchColumn()
    &&!$pdo->inTransaction()&&empty($GLOBALS['scopeInference']),'Disabling Specialist clears nutrition without a model call');
