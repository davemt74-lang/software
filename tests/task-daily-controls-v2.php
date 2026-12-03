<?php
declare(strict_types=1);
define('VP3_TASK_CONTROLS_FIXTURE_ONLY_V2',true);
require __DIR__.'/agent-task-controls-v1.php';
$pdo->exec('PRAGMA foreign_keys=ON');
$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$now=new DateTimeImmutable('2026-12-03T03:00:00Z');$checks=0;
function dailyMake(string $title,array $extra=[]):array{return runControl(['action'=>'save','kind'=>'task','title'=>$title,'request_id'=>bin2hex(random_bytes(12))]+$extra)['record'];}
function dailyFresh(array $r):array{return runControl(['action'=>'read','kind'=>$r['kind'],'id'=>$r['id']])['record'];}
function dailyChange(array $r,string $action,array $extra=[]):array{return runControl(['action'=>$action,'kind'=>$r['kind'],'id'=>$r['id'],'revision'=>$r['revision'],'request_id'=>bin2hex(random_bytes(12))]+$extra);}
function dailyBulk(array $rows,string $op,array $extra=[]):array{return ['action'=>'bulk','operation'=>$op,'items'=>array_map(fn($r)=>array_intersect_key($r,array_flip(['kind','id','revision'])),$rows),'request_id'=>bin2hex(random_bytes(12))]+$extra;}
function dailyFails(callable $f,int $code,string $label):void{try{$f();}catch(Throwable $e){ck($e->getCode()===$code,$label.' ('.$e->getMessage().')');return;}throw new RuntimeException('Expected rejection: '.$label);}
function dailyIDs(string $view,string $zone='America/Phoenix'):array{$out=[];$cursor='';do{$r=runControl(['action'=>'list','day_view'=>$view,'timezone'=>$zone,'cursor'=>$cursor]);$out=array_merge($out,array_column($r['items'],'id'));$cursor=$r['next_cursor']??'';}while($cursor!=='');return $out;}
ck(vp3_task_daily_ready_v2(),'additive daily schemas install twice');
$today=dailyMake('Today',['due_at'=>'2026-12-02']);$old=dailyMake('Overdue',['due_at'=>'2026-12-01']);$later=dailyMake('Upcoming',['due_at'=>'2026-12-03']);$urgent=dailyMake('Undated urgent',['priority_rating'=>10]);
ck(in_array($today['id'],dailyIDs('today'),true)&&!in_array($later['id'],dailyIDs('today'),true),'Today uses selected local day before UTC midnight');
ck(in_array($old['id'],dailyIDs('overdue'),true)&&in_array($later['id'],dailyIDs('upcoming'),true),'Overdue and upcoming use local calendar days');
ck(in_array($urgent['id'],dailyIDs('today'),true),'undated priority 10 remains visible Today');
ck(vp3_task_daily_day_v2('2026-03-08T07:30:00Z','America/Los_Angeles')==='2026-03-07','timestamp deadline converts across local midnight');
ck(vp3_task_daily_day_v2('2026-03-08','America/Los_Angeles')==='2026-03-08','date-only deadline preserves its calendar day');
ck(vp3_task_daily_day_v2('2026-02-30T01:00:00Z','UTC')===null&&vp3_task_daily_day_v2('2026-03-03T24:00:00Z','UTC')===null,'invalid legacy dates and overflowing hours are excluded');
dailyChange($urgent,'archive');ck(!in_array($urgent['id'],dailyIDs('today'),true),'archived urgent tasks excluded from Today');
dailyChange($today,'status',['status'=>'completed']);ck(!in_array($today['id'],dailyIDs('today'),true),'closed tasks excluded from daily views');
dailyFails(fn()=>runControl(['action'=>'list','day_view'=>'tomorrow']),0,'unknown daily view rejected');
dailyFails(fn()=>runControl(['action'=>'list','day_view'=>'today','timezone'=>'Invalid/Zone']),0,'invalid timezone rejected');
$a=dailyMake('Bulk A');$b=dailyMake('Bulk B');$batch=dailyBulk([$a,$b],'priority',['priority_rating'=>9]);$out=runControl($batch);
ck($out['count']===2&&dailyFresh($a)['priority_rating']===9&&dailyFresh($b)['priority_rating']===9,'bulk priority persists canonical state');
ck(runControl($batch)===$out,'same bulk receipt replays after revisions change');
$GLOBALS['denied']['brain:'.$a['id']]=true;dailyFails(fn()=>runControl($batch),403,'bulk replay rechecks current source access');unset($GLOBALS['denied']['brain:'.$a['id']]);
dailyFails(fn()=>runControl($batch+['days'=>4]),409,'idempotency receipt rejects a changed payload');
foreach([0,11,2.5,'10'] as $rating)dailyFails(fn()=>runControl(dailyBulk([dailyFresh($a)],'priority',['priority_rating'=>$rating])),0,'invalid bulk priority rejected');
$a=dailyFresh($a);$b=dailyFresh($b);dailyChange($b,'status',['status'=>'in_progress']);
dailyFails(fn()=>runControl(dailyBulk([$a,$b],'complete')),409,'stale second selection rejects entire bulk operation');
ck(dailyFresh($a)['status']==='open','stale bulk leaves first task unchanged');
$b=dailyFresh($b);$before=(int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn();
$pdo->exec('CREATE TRIGGER daily_fail BEFORE UPDATE ON agent_memory_items WHEN OLD.id='.$b['id']." BEGIN SELECT RAISE(ABORT,'injected late write failure'); END");
try{runControl(dailyBulk([$a,$b],'complete'));throw new LogicException('Late write should fail');}catch(RuntimeException $e){ck($e->getCode()===409&&dailyFresh($a)['status']==='open','late SQL failure rolls back first task');}
$pdo->exec('DROP TRIGGER daily_fail');ck((int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn()===$before,'late failure leaves no parent or child receipts');
$a=dailyFresh($a);$b=dailyFresh($b);runControl(dailyBulk([$a,$b],'complete'));ck(dailyFresh($a)['status']==='completed'&&dailyFresh($b)['status']==='completed','bulk completion persists both tasks');
dailyFails(fn()=>runControl(dailyBulk([],'archive')),0,'empty batch rejected');dailyFails(fn()=>runControl(dailyBulk(array_fill(0,21,$a),'archive')),0,'batch larger than twenty rejected');dailyFails(fn()=>runControl(dailyBulk([dailyFresh($a),dailyFresh($a)],'archive')),409,'duplicate selected identity rejected');
$src=runControl(['action'=>'save','kind'=>'list','title'=>'Source','request_id'=>'daily-source-list'])['record'];$dest=runControl(['action'=>'save','kind'=>'list','title'=>'Destination','request_id'=>'daily-dest-list'])['record'];$other=runControl(['action'=>'save','kind'=>'list','title'=>'Other','request_id'=>'daily-other-list'])['record'];
$m=dailyMake('Membership',['list_id'=>$src['id']]);dailyChange($m,'save',['title'=>$m['title'],'list_id'=>$other['id']]);$m=dailyFresh($m);
runControl(dailyBulk([$m],'move',['source_list_id'=>$src['id'],'source_revision'=>$src['revision'],'destination_list_id'=>$dest['id'],'destination_revision'=>$dest['revision']]));$m=dailyFresh($m);$ids=array_map('intval',array_column($m['lists'],'id'));
ck(!in_array($src['id'],$ids,true)&&in_array($dest['id'],$ids,true)&&in_array($other['id'],$ids,true),'move removes only chosen source and preserves other memberships');
dailyFails(fn()=>runControl(dailyBulk([$m],'move',['source_list_id'=>$src['id'],'source_revision'=>$src['revision'],'destination_list_id'=>$dest['id'],'destination_revision'=>$dest['revision']])),409,'move rejects absent source membership');
$conflict=dailyMake('Conflict',['list_id'=>$src['id']]);dailyMake('Conflict',['list_id'=>$dest['id']]);$beforeLists=$pdo->query('SELECT COUNT(*) FROM agent_task_list_items_v1')->fetchColumn();
dailyFails(fn()=>runControl(dailyBulk([$conflict],'add',['destination_list_id'=>$dest['id'],'destination_revision'=>$dest['revision']])),409,'duplicate destination names fail atomically');ck($pdo->query('SELECT COUNT(*) FROM agent_task_list_items_v1')->fetchColumn()===$beforeLists,'failed destination write preserves memberships');
$r=dailyMake('Reminder task',['schedule'=>['days'=>1,'timezone'=>'America/Phoenix']]);$rid=(int)$r['reminder']['id'];$original=$r['reminder'];
$hist=dailyChange($r,'history');ck($hist['events']===[]&&!(int)$hist['followup_rule']['enabled']&&$hist['worker']===null,'history starts empty and follow-ups default off without fabricated heartbeat');
$test=dailyChange($r,'delivery_test');$r=dailyFresh($r);$h=dailyChange($r,'history');$e=$h['events'][0];
ck($e['kind']==='test'&&$e['chat_saved']&&$e['notification_saved'],'test saves real Chat and notification records');
ck($e['stage']==='not_configured'&&!$e['push_accepted_epoch']&&!$e['displayed_epoch'],'saved channels never imply device delivery');
ck(dailyFresh($r)['reminder']===$original,'test leaves original schedule untouched');
ck((int)$pdo->query('SELECT COUNT(*) FROM agent_reminder_occurrences_v1')->fetchColumn()===0,'test creates no canonical occurrence');
for($i=0;$i<3;$i++)dailyChange(dailyFresh($r),'delivery_retry',['event_ref'=>$e['event_ref']]);
dailyFails(fn()=>dailyChange(dailyFresh($r),'delivery_retry',['event_ref'=>$e['event_ref']]),409,'manual retries capped at three');
ck((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'retries reuse saved channels without duplicate Chat posts');
dailyChange(dailyFresh($r),'delivery_ack',['event_ref'=>$e['event_ref']]);ck(dailyFresh($r)['status']==='open','acknowledgement leaves task open');
$wake=new DateTimeImmutable($original['next_at']);$now=$wake;reminder_tick_v1($pdo,1,$now);$h=dailyChange(dailyFresh($r),'history');$due=array_values(array_filter($h['events'],fn($e)=>$e['kind']==='due'))[0];
ck($due['chat_saved']&&$due['notification_saved'],'due delivery records existing canonical channel rows');
ck((int)$pdo->query('SELECT COUNT(*) FROM agent_reminder_followup_state_v2')->fetchColumn()===1,'due occurrence seeds one bounded follow-up state');
$now=$wake->modify('+2 hours');reminder_tick_v1($pdo,1,$now);ck((int)$pdo->query("SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 WHERE kind='followup'")->fetchColumn()===0,'disabled follow-up rule sends nothing');
$rule=['enabled'=>true,'delay_minutes'=>15,'max_attempts'=>2,'quiet_start'=>'22:00','quiet_end'=>'08:00'];dailyChange(dailyFresh($r),'followup_rule',['followup_rule'=>$rule]);
$fresh=dailyFresh($r);ck((int)$fresh['followup_rule']['enabled']===1,'explicit follow-up opt-in persists and changes item revision');
dailyFails(fn()=>dailyChange($r,'followup_rule',['followup_rule'=>$rule]),409,'stale follow-up edit rejected');
foreach([['delay_minutes'=>14],['delay_minutes'=>10081],['max_attempts'=>6],['enabled'=>1],['quiet_start'=>'25:00']] as $bad)dailyFails(fn()=>dailyChange(dailyFresh($r),'followup_rule',['followup_rule'=>array_replace($rule,$bad)]),0,'invalid follow-up bound rejected');
$now=new DateTimeImmutable('2026-12-04T05:30:00Z');reminder_tick_v1($pdo,1,$now);ck((int)$pdo->query("SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 WHERE kind='followup'")->fetchColumn()===0,'overnight quiet hours defer follow-ups');
ck((int)$pdo->query('SELECT next_epoch FROM agent_reminder_followup_state_v2')->fetchColumn()===(new DateTimeImmutable('2026-12-04T15:00:00Z'))->getTimestamp(),'quiet occurrence defers to local quiet-hour end');
$now=new DateTimeImmutable('2026-12-04T15:01:00Z');reminder_tick_v1($pdo,1,$now);reminder_tick_v1($pdo,1,$now);
ck((int)$pdo->query("SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 WHERE kind='followup'")->fetchColumn()===1,'one follow-up per interval without catch-up or duplicate tick');
$now=$now->modify('+1 hour');reminder_tick_v1($pdo,1,$now);$now=$now->modify('+1 day');reminder_tick_v1($pdo,1,$now);
ck((int)$pdo->query("SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 WHERE kind='followup'")->fetchColumn()===2,'configured maximum bounds all later ticks');
$h=dailyChange(dailyFresh($r),'history');$current=array_values(array_filter($h['events'],fn($e)=>$e['kind']==='followup'))[0];dailyChange(dailyFresh($r),'delivery_ack',['event_ref'=>$current['event_ref']]);
ck(!vp3_task_daily_event_current_v2($pdo,vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE event_ref=?',[$due['event_ref']]),false),'acknowledgement stops all deliveries for same wake cycle');
dailyFails(fn()=>vp3_task_controls_execute_v1($pdo,$u,['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>8],11,['action'=>'delivery_open','event_ref'=>$due['event_ref']],$now),404,'delivery deep link rejects different Agent');
dailyFails(fn()=>vp3_task_controls_execute_v1($pdo,['id'=>2,'is_active'=>1],['kind'=>'user_agent','owner_user_id'=>2,'agent_id'=>9],12,['action'=>'delivery_open','event_ref'=>$due['event_ref']],$now),404,'delivery deep link rejects different owner');
$GLOBALS['denied']['brain:'.$r['id']]=true;dailyFails(fn()=>dailyChange(dailyFresh($r),'delivery_test'),403,'revoked task source denies delivery access');unset($GLOBALS['denied']['brain:'.$r['id']]);
$quiet=['quiet_start'=>'22:00','quiet_end'=>'08:00'];$dst=new DateTimeImmutable('2026-03-08T06:30:00Z');ck(vp3_task_daily_quiet_until_v2($quiet,'America/New_York',$dst)===(new DateTimeImmutable('2026-03-08T12:00:00Z'))->getTimestamp(),'quiet-hour end crosses DST by wall clock');
vp3_task_daily_heartbeat_v2($pdo,1000,true);vp3_task_daily_heartbeat_v2($pdo,900,false);ck((int)$pdo->query('SELECT observed_epoch FROM agent_reminder_worker_health_v2')->fetchColumn()===1000,'worker heartbeat never moves backwards');
$now=new DateTimeImmutable('2026-12-06T15:00:00Z');$quietTask=dailyMake('Quiet fairness',['schedule'=>['start_local'=>'2026-12-08T21:00:00','timezone'=>'America/Phoenix']]);$awakeTask=dailyMake('Awake fairness',['schedule'=>['start_local'=>'2026-12-09T04:00:00','timezone'=>'UTC']]);
dailyChange($quietTask,'followup_rule',['followup_rule'=>$rule]);dailyChange($awakeTask,'followup_rule',['followup_rule'=>array_replace($rule,['quiet_start'=>'00:00','quiet_end'=>'00:00'])]);
$now=new DateTimeImmutable('2026-12-09T04:00:00Z');reminder_tick_v1($pdo,1,$now);$now=new DateTimeImmutable('2026-12-09T05:30:00Z');
ck(vp3_task_daily_followup_tick_v2($pdo,1,$now,1)===0,'quiet head of bounded queue defers without sending');
ck(vp3_task_daily_followup_tick_v2($pdo,1,$now,1)===1,'deferred quiet item does not starve next eligible item');
$quietTask=dailyFresh($quietTask);dailyChange($quietTask,'archive');$quietTask=dailyFresh($quietTask);dailyChange($quietTask,'followup_rule',['followup_rule'=>array_replace($rule,['enabled'=>false])]);ck((int)dailyFresh($quietTask)['followup_rule']['enabled']===0,'follow-ups can be disabled after archiving their source');
$legacy=dailyMake('Legacy history',['schedule'=>['days'=>1,'timezone'=>'UTC']]);$lrid=(int)$legacy['reminder']['id'];for($i=1;$i<=15;$i++){$stamp=sprintf('2025-01-%02dT12:00:00Z',$i);$pdo->prepare('INSERT INTO agent_reminder_occurrences_v1(reminder_id,owner_user_id,scheduled_at,wake_at) VALUES(?,1,?,?)')->execute([$lrid,$stamp,$stamp]);}
$beforeEvents=(int)$pdo->query('SELECT COUNT(*) FROM agent_reminder_delivery_events_v2')->fetchColumn();$h=dailyChange($legacy,'history');ck($h['next_cursor']==='legacy:0','new history paginates into earlier canonical occurrences');
$h=runControl(['action'=>'history','kind'=>'task','id'=>$legacy['id'],'cursor'=>$h['next_cursor']]);ck(count($h['events'])===12&&str_starts_with($h['next_cursor'],'legacy:'),'legacy history first page bounded to twelve');
$h=runControl(['action'=>'history','kind'=>'task','id'=>$legacy['id'],'cursor'=>$h['next_cursor']]);ck(count($h['events'])===3&&$h['next_cursor']===null,'legacy history pagination reaches all earlier rows');
ck((int)$pdo->query('SELECT COUNT(*) FROM agent_reminder_delivery_events_v2')->fetchColumn()===$beforeEvents,'history reads never backfill or mutate delivery ledger');
$awakeTask=dailyFresh($awakeTask);$o=vp3_task_daily_row_v2($pdo,"SELECT * FROM agent_reminder_occurrences_v1 WHERE reminder_id=? AND status='pending'",[(int)$awakeTask['reminder']['id']]);
dailyChange($awakeTask,'occurrence',['operation'=>'snooze','minutes'=>10]);$now=$now->modify('+10 minutes');reminder_tick_v1($pdo,1,$now);
$state=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_followup_state_v2 WHERE occurrence_id=?',[(int)$o['id']]);ck($state['wake_at']!==$o['wake_at']&&(int)$state['attempts']===0,'snooze starts a new bounded wake cycle without changing recurrence');
$awakeTask=dailyFresh($awakeTask);$h=dailyChange($awakeTask,'history');$event=$h['events'][0];dailyChange($awakeTask,'delivery_ack',['event_ref'=>$event['event_ref']]);$now=$now->modify('+1 hour');ck(vp3_task_daily_followup_tick_v2($pdo,1,$now,200)===0,'acknowledged occurrence creates no later follow-ups');
$rate=dailyMake('Test rate guard',['schedule'=>['days'=>1,'timezone'=>'UTC']]);for($i=0;$i<5;$i++)dailyChange($rate,'delivery_test');dailyFails(fn()=>dailyChange($rate,'delivery_test'),429,'owner test reminder rate limit enforced');
echo "TASK_DAILY_CONTROLS=PASS ($checks cases)\n";
