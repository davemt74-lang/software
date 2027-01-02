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
vp3_agent_memory_scope_set_current_v410(1,17);
$principal=vp3_initiative_principal_v1($pdo,$one,17);
$ask=static function(string $query='Compare my workouts',int $cid=170,?array $actor=null)use($one,$principal,$pdo):?array {
    $plan=vp3_connected_sites_chat_request_v1($pdo,$one,$actor??$principal,$query,$cid);
    return $plan===null?null:vp3_connected_sites_chat_v1($pdo,$one,$actor??$principal,$query,$cid,12,$plan);
};
scope_check(str_contains($ask()['answer'],'no active'),'Chat respects disabled Fitness');
scope_check(!$ask('Remind me to review my workouts')&&!$ask('Review their workouts')&&!$ask('Compare my invoices'),'Other commands keep their normal path');
si_edit('fitness',['enabled'=>true]);
scope_check(str_contains($ask()['answer'],'no active'),'Account linking never implies report consent');
vp3_fit_choice_v1($pdo,$one,'allow-detail');
scope_check(str_contains($ask()['answer'],'No shared'),'An empty history never implies inactivity');
$now=time()-120;
$sample=['ref'=>hash('sha256','workout1'),'started'=>$now-120,'seconds'=>75,'moves'=>[['Dumbbell curl',75,7]],
    'details'=>['sets'=>[['Dumbbell curl',4,10,10,3,7,90,9,90,90]],'totalSets'=>1,'totalReps'=>3,
        'totalVolume'=>60,'effort'=>9,'muscles'=>array_fill(0,24,10)]];
$save=static function(array $s)use($pdo):void {
    $pdo->prepare('INSERT OR REPLACE INTO vp3_fit_reports_v1 VALUES(?,?,?,?)')
        ->execute([1,$s['ref'],$s['started'],json_encode($s,JSON_THROW_ON_ERROR)]);
};
$save($sample);
$answer=$ask('How have my workouts changed, and what could I try next?');
scope_check(str_contains($answer['answer'],'Dumbbell curl')&&str_contains($answer['answer'],'75 seconds')
    &&str_contains($answer['answer'],'Unshared days')&&str_contains($answer['answer'],'#plan-review'),'A normal private question reaches dated Fitness evidence and an editable preview');
scope_check(!str_contains($ask('Compare my workouts',171)['answer'],'Dumbbell')
    && !str_contains($ask('Compare my workouts',170,['viewer_user_id'=>2]+$principal)['answer'],'Dumbbell')
    && !str_contains($ask('Compare my workouts',190)['answer'],'Dumbbell'),'Shared chats and other owners cannot read results');
[$stored,$context]=vp3_connected_sites_chat_storage_v1($answer,$answer['answer'],[]);
scope_check(!str_contains($stored.json_encode($context),'Dumbbell'),'Chat history retains only a generic response receipt');
scope_check(vp3_fit_follow_scope_v28($pdo,$one,$now)===null,'On-request mode cannot schedule background reads');
si_edit('fitness',['activity_mode'=>'proactive']);
$scope=vp3_fit_follow_scope_v28($pdo,$one,$now);
scope_check($scope && !$scope['quiet'] && $scope['conversation_id']===170,'Proactive access is verified against the private Main Feed');
$day=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('America/Phoenix'))->modify('+2 days')->setTime(9,0);
$weeklyAt=$day->getTimestamp();
$config=['fitness_revision'=>vp3_fit_revision_v1(1,$scope['grant']),'follow_revision'=>'','policy_stamp'=>$scope['stamp'],
    'weekly'=>'1','after_workout'=>'1','day'=>$day->format('N'),'clock'=>'09:00','zone'=>'America/Phoenix'];
scope_check(vp3_fit_follow_save_v28($pdo,$one,$config,$now)&&!vp3_fit_follow_save_v28($pdo,$one,$config,$now),
    'Settings require an explicit choice and reject a replayed form');
$follow=vp3_fit_follow_settings_v28($pdo,1);
scope_check(vp3_fit_week_v28($follow,$weeklyAt-1)===null&&vp3_fit_week_v28($follow,$weeklyAt)->format('Y-m-d')===$day->format('Y-m-d'),
    'The weekly time is evaluated in the chosen local zone');
$session=['ref'=>hash('sha256','workout2'),'started'=>$now+2]+$sample;
$save($session);
$policy=vp3_initiative_policy_v1($one,17);
$pdo->prepare('INSERT INTO vp3_owner_quiet_v6 VALUES(1,17,170,?,0,1440,?,1)')->execute([$policy['revision'],'UTC']);
scope_check(vp3_fit_follow_user_v28($pdo,1,$now+10)===0,'Quiet hours defer reviews');
$pdo->exec('DELETE FROM vp3_owner_quiet_v6');
reminder_schema_v1($pdo);
$service=vp3_initiative_followup_worker_maintenance_v1($pdo,3);
scope_check(($service['fitness']['processed']??-1)===1,'An open Chat receives one review through the regular worker');
$save($session);
scope_check(vp3_fit_follow_user_v28($pdo,1,$now+220)===0,'A repeated submission or worker pass cannot duplicate a post');
$pdo->exec('DELETE FROM agent_activity_state');
scope_check(vp3_fit_follow_user_v28($pdo,1,$weeklyAt)===1&&vp3_fit_follow_user_v28($pdo,1,$weeklyAt+3600)===0,
    'A closed Chat receives one weekly review and ignores retries');
$rows=$pdo->query("SELECT id,role,message,context_json,created_at FROM chat_messages WHERE conversation_id=170 AND context_json LIKE '%fitness_followup_v28%' ORDER BY id")->fetchAll();
scope_check(count($rows)===2 && !str_contains(json_encode($rows),'Dumbbell')&&!str_contains(json_encode($rows),$session['ref']),
    'Posts persist no workout data or references in Chat');
require_once dirname(__DIR__).'/includes/fitness-chat-card-v1.php';
$card=static fn()=>vp3_fitness_chat_card_sync_v1($pdo,$one,17,170);
$summary=$card();
scope_check($summary['workouts']['seconds']===150 && $summary['workouts']['count']===2
    && $summary['workouts']['sets']===2 && $summary['workouts']['reps']===6
    && $summary['workouts']['latest']['move']==='Dumbbell curl'
    && array_column($summary['activity'],'action')===['weekly_review','workout_review']
    && $summary['nutrition']===null && !str_contains(json_encode($summary),$session['ref']),
    'Connection card shows authorized detailed totals and only delivered reviews');
$visible=vp3_agent_chat_history_content_v2160($pdo,$one,17,170,$rows);
scope_check(str_contains($visible[0]['message'],'Dumbbell curl')&&str_contains($visible[1]['message'],'150 seconds')&&str_contains($visible[1]['message'],'America/Phoenix'),
    'Current authorized history displays matching workout and local calendar totals');
scope_check(!str_contains(vp3_fit_replay_v28($pdo,$one,18,180,(int)$rows[0]['id']),'Dumbbell')
    && !str_contains(vp3_fit_replay_v28($pdo,$two,19,190,(int)$rows[0]['id']),'Dumbbell'),'Feed receipts cannot cross agent or account boundaries');

// A corrected legacy workout keeps its existing private Feed receipt. The
// same message is re-projected under current permissions on every display.
$send30=static function(array $operation)use($pdo,$scope):string {
    $secret=(string)getenv('VP3_FITNESS_CLIENT_SECRET');
    $body=json_encode($operation+['uid'=>1,'ts'=>time(),'approval'=>vp3_fit_wire_key23($scope['grant'])],JSON_THROW_ON_ERROR);
    return vp3_fit_receive_v1($pdo,$secret,$body,hash_hmac('sha256',"VP3-Fitness/13\n".$body,$secret))['state'];
};
$stable30=hash('sha256','stable personal workout');
$revision30=['op'=>'workout-send','revision'=>1,'legacyRef'=>$session['ref'],'automatic'=>false,
    'summary'=>['ref'=>$stable30,'seconds'=>80,'moves'=>[['Bicycle',80,null]]]+$session];
unset($revision30['summary']['details']);
$replay30=static fn()=>vp3_fit_replay_v28($pdo,$one,17,170,(int)$rows[0]['id']);
scope_check($send30($revision30)==='sent'&&str_contains($replay30(),'80 tracked seconds')&&
    !str_contains($replay30(),'Dumbbell')&&str_contains(vp3_fit_replay_v28($pdo,$one,17,170,(int)$rows[1]['id']),'155 seconds'),
    'Corrected owner totals replace prior activity in weekly and workout Feed replay');
scope_check($send30(['op'=>'workout-remove','ref'=>$stable30,'revision'=>2,'legacyRef'=>$session['ref']])==='removed'&&
    $send30($revision30)==='stale'&&!str_contains($replay30(),'tracked seconds')&&
    !str_contains($ask('Compare my workouts',171)['answer'],'Bicycle'),'Withdrawal hides the Feed entry and keeps shared Chat private');
$corrected=$card();
scope_check($corrected['workouts']['count']===1 && !in_array('workout_review',array_column($corrected['activity'],'action'),true),
    'Withdrawal removes the session and its review from the next card');
scope_check($send30(['revision'=>3,'summary'=>['ref'=>$stable30]+$session]+$revision30)==='sent'&&
    vp3_fit_follow_user_v28($pdo,1,$weeklyAt+3600)===0,'Explicit reshare cannot duplicate an existing Feed post');

// The scope fixture supplies the model router. A handled local tool needs only
// these execution labels. No network or fallback model is available.
function vp3_agent_runtime_tool_plan_v420(...$args):array {return ['route'=>'vp3_tool'];}
function vp3_agent_runtime_finalize_v420($plan,$execution,...$args):array {return $execution;}
function vp3_agent_runtime_public_plan_v420($plan):array {return $plan;}
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
$turn=static function()use($one,$principal,$pdo):string {
    $response=vp3_agent_chat_send_v2160($pdo,$one,['id'=>17],$principal,
        ['conversation_id'=>170,'message'=>'Compare my workouts','agent_id'=>17],true,allowConnectedSites:true);
    return $response['answer'];
};
scope_check(str_contains($turn(),'Dumbbell curl') && empty($GLOBALS['scopeInference']),'The ordinary Chat dispatcher gives a grounded answer without provider inference');
$plan=['reviewed'=>'1','repeat'=>'weekly','when'=>$day->format('Y-m-d\TH:i')]+$config;
scope_check(str_contains(vp3_fit_reminder_v28($pdo,$one,$plan),'Saved reminder') &&
    (int)$pdo->query("SELECT COUNT(*) FROM agent_reminders_v1 WHERE owner_user_id=1 AND recurrence='weekly' AND delivery='chat' AND timezone='America/Phoenix'")->fetchColumn()===1,
    'The reviewed local workout reminder uses the existing owner ledger');
try {
    vp3_fit_reminder_v28($pdo,$one,$plan);
    throw new LogicException('Duplicate reminder accepted.');
} catch(InvalidArgumentException $e) {
    scope_check(str_contains($e->getMessage(),'already'),'A double click creates only one reminder');
}
$edit=['follow_revision'=>$follow['revision'],'zone'=>'America/New_York']+$config;
scope_check(vp3_fit_follow_save_v28($pdo,$one,$edit,$now+300)
    && vp3_fit_follow_user_v28($pdo,1,$weeklyAt+60)===0,'Changing time zone cannot replay an already delivered week');
$pending=['ref'=>hash('sha256','withdrawn'),'started'=>time()-1]+$sample;
$save($pending);
vp3_fit_choice_v1($pdo,$one,'allow');
$reduced=$turn();
$basic=$card();
scope_check($basic['workouts']['sets']===null && $basic['workouts']['reps']===null && !$basic['activity']
    && !str_contains(json_encode($basic),'Dumbbell'),'Summary downgrade redacts prior details and invalidates old action receipts');
scope_check(str_contains($reduced,'225 seconds')&&!str_contains($reduced,'Dumbbell')&&!str_contains($reduced,'detected reps'),
    'Ordinary Chat drops exercise-level details immediately after downgrade');
scope_check(vp3_fit_follow_user_v28($pdo,1,$weeklyAt+120)===0
    && !str_contains(vp3_fit_replay_v28($pdo,$one,17,170,(int)$rows[0]['id']),'Dumbbell'),
    'Downgrade cancels pending posts and redacts previously delivered details');
vp3_fit_choice_v1($pdo,$one,'pause');
scope_check(!str_contains($turn(),'225 seconds')&&vp3_fit_follow_scope_v28($pdo,$one,time())===null,
    'Pause prevents new reads, including browser replay');
vp3_fit_choice_v1($pdo,$one,'allow-detail');
$again=vp3_fit_follow_scope_v28($pdo,$one,time());
$resubscribe=['fitness_revision'=>vp3_fit_revision_v1(1,$again['grant']),'policy_stamp'=>$again['stamp']]+$config;
scope_check(vp3_fit_follow_save_v28($pdo,$one,$resubscribe,$now),'New access requires a fresh subscription');
si_edit('fitness',['activity_mode'=>'on_request']);
scope_check(vp3_fit_follow_user_v28($pdo,1,time())===0,'On-request mode invalidates the pending background job');
si_edit('fitness',['enabled'=>false]);
scope_check(!str_contains($turn(),'Dumbbell')&&!vp3_fit_approval_v1($pdo,1),'Disabled Fitness cannot answer using old details');
scope_check(!$pdo->inTransaction()&&empty($GLOBALS['scopeInference']),'The review leaves no open transaction or AI request');
