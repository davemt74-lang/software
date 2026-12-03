<?php
declare(strict_types=1);
define('VP3_TASK_CONTROLS_FIXTURE_ONLY_V2',true);require __DIR__.'/agent-task-controls-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-v1.php';require __DIR__.'/fixtures/task-routines-state-v3.php';taskRoutinesFixtureV3($pdo);taskRoutinesFixtureV3($pdo);$pdo->exec('PRAGMA foreign_keys=ON');
$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$checks=0;
function fresh(array $r):array{return runControl(['action'=>'read','kind'=>$r['kind'],'id'=>$r['id']])['record'];}
function make(string $kind,string $title,array $extra=[]):array{return runControl(['action'=>'save','kind'=>$kind,'title'=>$title,'request_id'=>bin2hex(random_bytes(12))]+$extra)['record'];}
function change(array $r,string $action,array $extra=[]):array{return runControl(['action'=>$action,'kind'=>$r['kind'],'id'=>$r['id'],'revision'=>$r['revision'],'request_id'=>bin2hex(random_bytes(12))]+$extra);}
function fails(callable $f,?int $code,string $why):void{try{$f();}catch(Throwable $e){ck($code===null||$e->getCode()===$code,$why.' ('.$e->getMessage().')');return;}throw new RuntimeException('Expected rejection: '.$why);}
function saveTemplate(array $list,string $name):array{$preview=runControl(['action'=>'template_preview','source_list_id'=>$list['id'],'timezone'=>'America/Phoenix']);return runControl(['action'=>'template_save','source_list_id'=>$list['id'],'source_revision'=>$preview['source_revision'],'timezone'=>'America/Phoenix','name'=>$name,'request_id'=>bin2hex(random_bytes(12))])['template'];}
function clonePayload(array $t,string $name):array{return ['action'=>'template_instantiate','template_id'=>$t['id'],'expected_revision'=>$t['revision'],'name'=>$name,'request_id'=>bin2hex(random_bytes(12))];}
function ownerShares(array $list):array{return runControl(['action'=>'share_read','id'=>$list['id']]);}
function share(array $list,array $modes):array{$read=ownerShares($list);$changes=[];foreach($modes as $letter=>$mode){$d=array_values(array_filter($read['devices'],fn($d)=>$d['id']===str_repeat($letter,32)))[0];$changes[]=['device_id'=>$d['id'],'fingerprint'=>$d['fingerprint'],'expected_revision'=>$d['revision'],'enabled'=>$mode!==null,'can_check'=>$mode[0]??false,'can_add'=>$mode[1]??false];}return runControl(['action'=>'share_save','id'=>$list['id'],'revision'=>$read['record']['revision'],'shares'=>$changes,'request_id'=>bin2hex(random_bytes(12))]);}
function phone(string $letter,string $action,array $extra=[]):array{return vp3_task_phone_holder_v3($GLOBALS['pdo'],str_repeat($letter,43),$action,['device_id'=>str_repeat($letter,32),'generation'=>1]+$extra,$GLOBALS['now']);}
function phoneRead(string $letter,string $ref):array{return phone($letter,'task_list_read',['share_ref'=>$ref])['list'];}
function phoneCheck(string $ref,array $list,array $item,bool $done=true):array{return ['share_ref'=>$ref,'share_revision'=>$list['share_revision'],'task_id'=>$item['id'],'task_revision'=>$item['revision'],'done'=>$done,'request_id'=>bin2hex(random_bytes(12))];}

ck(vp3_task_routines_ready_v3()&&vp3_task_phone_shares_ready_v3(),'all five additive tables install idempotently');
$list=make('list','Opening checklist',['priority_rating'=>8]);$a=make('task','Prep dough',['list_id'=>$list['id'],'notes'=>'Private recipe notes','priority_rating'=>10,'due_at'=>$now->modify('+2 days')->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d'),'schedule'=>['days'=>1,'timezone'=>'America/Phoenix','recurrence'=>'daily']]);$b=make('task','Clean bench',['list_id'=>$list['id'],'priority_rating'=>3]);change($a,'status',['status'=>'completed']);
$t=saveTemplate($list,'Opening routine');$payload=clonePayload($t,'Monday opening');$copy=runControl($payload)['record'];$note=vp3_task_list_note_v1($pdo,$u,$p,$copy['id']);
ck($copy['id']!==$list['id']&&count($note['items'])===2,'template creates a fresh canonical list and tasks');
ck(count(array_intersect(array_column($note['items'],'id'),[$a['id'],$b['id']]))===0,'template instances have independent task identities');
ck($note['items'][0]['status']==='open'&&fresh($a)['status']==='completed','new cycle starts open and preserves earlier completions');
$cloneA=fresh(['kind'=>'task','id'=>$note['items'][0]['id']]);ck($cloneA['notes']==='Private recipe notes'&&$cloneA['priority_rating']===10&&$copy['priority_rating']===8,'template preserves notes and per-item/list priority');
ck($cloneA['due_at']===fresh($a)['due_at'],'template preserves relative local due dates');
ck(runControl($payload)['record']['id']===$copy['id'],'lost acknowledgement replay does not create another instance');
fails(fn()=>runControl([...$payload,'name'=>'Changed copy']),409,'template replay rejects a changed payload');
change(fresh($a),'status',['status'=>'open']);$tr=saveTemplate($list,'Reminder settings');$cc=runControl(clonePayload($tr,'Reminder copy'))['record'];$rr=vp3_task_list_note_v1($pdo,$u,$p,$cc['id']);
// A completed source paused its reminder; it remains disabled in a reusable copy.
ck(fresh(['kind'=>'task','id'=>$rr['items'][0]['id']])['reminder']===null,'a paused source reminder is not silently enabled in a copy');
$active=change(fresh($a),'resume')['record'];$activeT=saveTemplate($list,'Active reminder settings');$activeList=runControl(clonePayload($activeT,'Active reminder copy'))['record'];$activeItems=vp3_task_list_note_v1($pdo,$u,$p,$activeList['id']);
ck(fresh(['kind'=>'task','id'=>$activeItems['items'][0]['id']])['reminder']['recurrence']==='daily','manual template copy preserves enabled recurring reminder settings');
$preview=runControl(['action'=>'template_preview','source_list_id'=>$list['id'],'timezone'=>'UTC']);make('task','New after review',['list_id'=>$list['id']]);
fails(fn()=>runControl(['action'=>'template_save','source_list_id'=>$list['id'],'source_revision'=>$preview['source_revision'],'timezone'=>'UTC','name'=>'Stale snapshot','request_id'=>'stale-review-key']),409,'a changed membership invalidates a reviewed snapshot');
$before=[(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn(),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_lists_v1')->fetchColumn()];$pdo->rejectWrite=true;fails(fn()=>runControl(clonePayload($t,'Failure copy')),null,'late membership failure rejects instance');$pdo->rejectWrite=false;
ck($before===[(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn(),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_lists_v1')->fetchColumn()],'failed instance rolls back every list and task');
fails(fn()=>vp3_task_controls_execute_v1($pdo,$u,['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>8],11,clonePayload($t,'Foreign'),$now),404,'templates cannot cross Agent namespaces');
$GLOBALS['denied']['brain:'.$a['id']]=true;fails(fn()=>runControl($payload),403,'template receipt replay rechecks current source permission');ck(runControl(['action'=>'template_catalog'])['items']===[],'source revocation hides template metadata');unset($GLOBALS['denied']['brain:'.$a['id']]);
$archived=runControl(['action'=>'template_state','template_id'=>$t['id'],'expected_revision'=>$t['revision'],'enabled'=>false,'request_id'=>'archive-template-key'])['template'];fails(fn()=>runControl(clonePayload($archived,'Archived template copy')),404,'archived template cannot create a new instance');
$t=runControl(['action'=>'template_state','template_id'=>$t['id'],'expected_revision'=>$archived['revision'],'enabled'=>true,'request_id'=>'restore-template-key'])['template'];
ck($t['enabled']&&$t['revision']===3,'template archive and restore retain the saved snapshot');
$monthly=['start_local'=>'2027-01-31T09:00:00','timezone'=>'America/Phoenix','cadence'=>'monthly','interval_days'=>1];
ck(vp3_task_routine_next_v3($monthly,new DateTimeImmutable('2027-01-31T16:00:00Z'))->format('c')==='2027-02-28T16:00:00+00:00','monthly routine clamps a short month');
ck(vp3_task_routine_next_v3($monthly,new DateTimeImmutable('2027-02-28T16:00:00Z'))->format('c')==='2027-03-31T16:00:00+00:00','monthly routine returns to original month-end anchor');
$weekly=['start_local'=>'2027-03-07T02:30:00','timezone'=>'America/New_York','cadence'=>'weekly','interval_days'=>1];
ck(vp3_task_routine_next_v3($weekly,new DateTimeImmutable('2027-03-08T12:00:00Z'))->format('c')==='2027-03-14T07:30:00+00:00','missing DST clock time moves forward by the gap');
ck(vp3_task_routine_next_v3($weekly,new DateTimeImmutable('2027-03-15T12:00:00Z'))->format('c')==='2027-03-21T06:30:00+00:00','weekly clock returns to original time after DST gap');
$interval=$weekly+[];$interval['cadence']='interval';$interval['interval_days']=3;ck(vp3_task_routine_next_v3($interval,new DateTimeImmutable('2027-03-08T12:00:00Z'))->format('Y-m-d')==='2027-03-10','custom interval uses calendar days');
$start=$now->modify('+1 day')->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i:s');$routineInput=['action'=>'routine_save','template_id'=>$activeT['id'],'expected_revision'=>$activeT['revision'],'start_local'=>$start,'timezone'=>'America/Phoenix','cadence'=>'daily','interval_days'=>1,'request_id'=>'routine-save-key'];$routine=runControl($routineInput)['routine'];
ck(runControl($routineInput)['routine']['id']===$routine['id'],'routine creation is idempotent');
foreach([0,366,'2',1.5] as $days)fails(fn()=>runControl([...$routineInput,'request_id'=>bin2hex(random_bytes(12)),'interval_days'=>$days]),null,'routine interval validates 1–365 integers');
ck(vp3_task_routine_tick_v3($pdo,$now)===0,'future routine does not create work early');
$now=$now->modify('+6 days');ck(vp3_task_routine_tick_v3($pdo,$now)===1,'late worker creates one cycle without catch-up burst');ck(vp3_task_routine_tick_v3($pdo,$now)===0,'a competing repeated tick cannot duplicate the cycle');
$history=runControl(['action'=>'routine_history','routine_id'=>$routine['id']]);ck(count($history['cycles'])===1&&$history['routine']['next_epoch']>$now->getTimestamp(),'history contains the real list and next time is future');
$cycleList=$history['cycles'][0]['record'];$cycleItems=vp3_task_list_note_v1($pdo,$u,$p,$cycleList['id']);$cycleTask=fresh(['kind'=>'task','id'=>$cycleItems['items'][0]['id']]);
ck($cycleTask['reminder']['recurrence']==='none','routine manages repetition with a one-time reminder per cycle');
change($cycleTask,'status',['status'=>'completed']);$now=$now->modify('+1 day');ck(vp3_task_routine_tick_v3($pdo,$now)===1&&fresh($cycleTask)['status']==='completed','next cycle preserves completed history');
$routine=runControl(['action'=>'routine_catalog'])['items'][0];$routine=runControl(['action'=>'routine_state','routine_id'=>$routine['id'],'expected_revision'=>$routine['revision'],'enabled'=>false,'request_id'=>'pause-routine-key'])['routine'];$now=$now->modify('+10 days');ck(vp3_task_routine_tick_v3($pdo,$now)===0,'paused routine generates no cycles');
$routine=runControl(['action'=>'routine_state','routine_id'=>$routine['id'],'expected_revision'=>$routine['revision'],'enabled'=>true,'request_id'=>'resume-routine-key'])['routine'];ck($routine['next_epoch']>$now->getTimestamp()&&vp3_task_routine_tick_v3($pdo,$now)===0,'resume advances to next future cycle');
$GLOBALS['denied']['brain:'.$a['id']]=true;$now=$now->modify('+2 days');ck(vp3_task_routine_tick_v3($pdo,$now)===0,'source permission loss prevents worker copies');unset($GLOBALS['denied']['brain:'.$a['id']]);$routine=runControl(['action'=>'routine_catalog'])['items'][0];ck(!$routine['enabled']&&$routine['last_state']==='needs_review','unavailable routine pauses visibly for owner review');

// Restore a real-time clock for phone expiry tests.
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$secretList=make('list','Private owner list');$secretTask=make('task','Secret owner task',['list_id'=>$secretList['id'],'notes'=>'Never sent to a phone']);
ck(phone('a','task_lists')['lists']===[],'a paired phone receives no lists without an explicit share');
share($list,['a'=>[false,false],'b'=>[true,true]]);$la=phone('a','task_lists')['lists'][0];$lb=phone('b','task_lists')['lists'][0];$pa=phoneRead('a',$la['ref']);$pb=phoneRead('b',$lb['ref']);
ck($la['ref']!==$lb['ref']&&array_column($pa['items'],'id')===array_column($pb['items'],'id'),'selected phones receive independent grants to the same canonical tasks');
ck(!str_contains(json_encode($pa),'Private recipe notes')&&!str_contains(json_encode($pa),'Never sent')&&!str_contains(json_encode($pa),'token_hash')&&!isset($pa['items'][0]['notes']),'phone projection excludes notes, credentials and unrelated tasks');
ck(phone('c','task_lists')['lists']===[],'a different account cannot discover these shares');fails(fn()=>phoneRead('c',$lb['ref']),404,'foreign phone cannot read a guessed share');
$target=$pb['items'][0];fails(fn()=>phone('a','task_list_check',phoneCheck($la['ref'],$pa,$pa['items'][0])),403,'read-only permission rejects check-off');
$check=phoneCheck($lb['ref'],$pb,$target);phone('b','task_list_check',$check);ck(fresh(['kind'=>'task','id'=>$target['id']])['status']==='completed','phone check-off updates owner canonical task');
ck(phoneRead('a',$la['ref'])['items'][0]['status']==='completed','the second phone reads the completed canonical state');$events=(int)$pdo->query('SELECT COUNT(*) FROM agent_task_phone_activity_v3')->fetchColumn();
ck(phone('b','task_list_check',$check)['replayed']&&(int)$pdo->query('SELECT COUNT(*) FROM agent_task_phone_activity_v3')->fetchColumn()===$events,'lost check acknowledgement replays without duplicate activity');
fails(fn()=>phone('b','task_list_check',[...$check,'done'=>false]),409,'phone replay rejects a changed intended status');
$pb=phoneRead('b',$lb['ref']);$stale=phoneCheck($lb['ref'],$pb,$pb['items'][0],false);change(fresh(['kind'=>'task','id'=>$target['id']]),'status',['status'=>'in_progress']);fails(fn()=>phone('b','task_list_check',$stale),409,'stale phone status cannot overwrite an owner edit');
$add=['share_ref'=>$lb['ref'],'share_revision'=>$pb['share_revision'],'title'=>'Buy tomatoes','list_revision'=>$pb['revision'],'request_id'=>'phone-add-tomatoes'];$added=phone('b','task_list_add',$add);$count=(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn();
ck(phone('b','task_list_add',$add)['replayed']&&(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items')->fetchColumn()===$count,'lost add acknowledgement cannot duplicate an item');
$tomato=array_values(array_filter($added['list']['items'],fn($i)=>$i['title']==='Buy tomatoes'))[0];ck($tomato['priority_rating']===8&&count(fresh(['kind'=>'task','id'=>$tomato['id']])['lists'])===1,'phone add inherits list priority and only its shared membership');
fails(fn()=>phone('b','task_list_check',[...phoneCheck($lb['ref'],$pb,$target),'task_id'=>$secretTask['id']]),404,'guessed unshared task ID cannot be changed');
$pb=phoneRead('b',$lb['ref']);$denied=$pb['items'][0];$GLOBALS['denied']['brain:'.$denied['id']]=true;ck(!in_array($denied['id'],array_column(phoneRead('b',$lb['ref'])['items'],'id'),true),'per-task source policy is rechecked on phone reads');fails(fn()=>phone('b','task_list_check',phoneCheck($lb['ref'],$pb,$denied)),403,'per-task source revocation prevents phone writes');unset($GLOBALS['denied']['brain:'.$denied['id']]);
$pb=phoneRead('b',$lb['ref']);$removed=$pb['items'][0];$pdo->prepare('DELETE FROM agent_task_list_items_v1 WHERE list_id=? AND task_id=?')->execute([$list['id'],$removed['id']]);fails(fn()=>phone('b','task_list_check',phoneCheck($lb['ref'],$pb,$removed)),404,'removed membership immediately fences the old phone card');
share($list,['b'=>[false,false]]);fails(fn()=>phone('b','task_list_add',$add),409,'reduced permission revision fences an old write receipt');
share($list,['b'=>null]);fails(fn()=>phoneRead('b',$lb['ref']),404,'revoking a share immediately removes phone access');
$pdo->prepare('UPDATE vp3_phone_devices_v1 SET token_hash=? WHERE id=?')->execute([vp3_extension_hash_v2000(str_repeat('z',43)),str_repeat('a',32)]);fails(fn()=>phone('a','task_lists'),403,'rotated phone credential invalidates the old holder');
$new=vp3_task_phone_holder_v3($pdo,str_repeat('z',43),'task_lists',['device_id'=>str_repeat('a',32),'generation'=>1],$now);ck($new['lists']===[],'new credential does not inherit old list sharing');
share($list,['a'=>[true,false]]);$new=vp3_task_phone_holder_v3($pdo,str_repeat('z',43),'task_lists',['device_id'=>str_repeat('a',32),'generation'=>1],$now);ck(count($new['lists'])===1&&$new['lists'][0]['ref']!==$la['ref'],'explicit re-share binds the new credential and rotates grant');
$read=ownerShares($list);$foreignChange=['device_id'=>str_repeat('c',32),'fingerprint'=>'bad','enabled'=>true,'can_check'=>true,'can_add'=>true,'expected_revision'=>0];$aDevice=$read['devices'][0];$aChange=['device_id'=>$aDevice['id'],'fingerprint'=>$aDevice['fingerprint'],'enabled'=>false,'can_check'=>false,'can_add'=>false,'expected_revision'=>$aDevice['revision']];
fails(fn()=>runControl(['action'=>'share_save','id'=>$list['id'],'revision'=>$read['record']['revision'],'shares'=>[$aChange,$foreignChange],'request_id'=>'atomic-sharing-failure']),403,'a foreign second phone rejects the full sharing batch');ck(ownerShares($list)['devices'][0]['enabled'],'failed sharing batch leaves first phone unchanged');
$list=change(fresh($list),'archive')['record'];fails(fn()=>vp3_task_phone_holder_v3($pdo,str_repeat('z',43),'task_list_read',['device_id'=>str_repeat('a',32),'generation'=>1,'share_ref'=>$new['lists'][0]['ref']],$now),404,'archiving list hides it from connected phones');
ck(count(ownerShares($list)['activity'])>0,'owner can review real recent phone changes');
echo "TASK_ROUTINES_PHONE=PASS ($checks cases)\n";
