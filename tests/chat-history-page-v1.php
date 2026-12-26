<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/agent-chat-history-page-v1.php';
function check(bool $value): void {if(!$value)throw new RuntimeException('History page assertion failed');}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,role TEXT,message TEXT,context_json TEXT,created_at TEXT)');
$q=$pdo->prepare('INSERT INTO chat_messages VALUES(?,?,?,?,?,?)');
for($i=1;$i<=325;$i++)$q->execute([$i,35,'assistant','Saved '.$i,'{}',sprintf('2026-11-%02d 12:00:00',30-($i%29))]);
$q->execute([900,99,'assistant','Foreign conversation','{}','2099-01-01']);
$seen=[];$input=[];$pages=0;
do{
 $view=vp3_chat_history_window_v1($pdo,35,$input);$rows=$view['rows'];$page=$view['page'];$pages++;
 check(count($rows)<=15);check($page['limit']===15);
 $ids=array_column($rows,'id');$sorted=$ids;sort($sorted);check($ids===$sorted);
 foreach($rows as $row){check(!isset($seen[$row['id']]));check($row['id']!==900);$seen[$row['id']]=true;}
 $input=['before_message_id'=>$page['before_message_id']];
}while($page['has_more']);
check(count($seen)===325&&$pages===22);
$first=vp3_chat_history_window_v1($pdo,35,[]);check(array_column($first['rows'],'id')===range(311,325));
$brief=json_encode(['source'=>'agent_initiative_morning_brief']);
$mark=$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?');
$mark->execute([$brief,318]);
$quick=vp3_chat_history_window_v1($pdo,35,['start_main_feed'=>true]);
check(array_column($quick['rows'],'id')===range(319,325)&&$quick['page']['resume_history']==='older');
$back=vp3_chat_history_window_v1($pdo,35,['before_message_id'=>$quick['page']['before_message_id']]);
check(array_column($back['rows'],'id')===range(304,318));
check(count(vp3_chat_history_window_v1($pdo,35,['start_main_feed'=>true,'source_message_id'=>318])['rows'])===15);
$mark->execute(['{}',318]);$mark->execute([$brief,324]);
check(count(vp3_chat_history_window_v1($pdo,35,['start_main_feed'=>true])['rows'])===15);
foreach([-1,1.5,true,[],9007199254740992,'35 OR 1=1'] as $invalid){
 try{vp3_chat_history_window_v1($pdo,35,['before_message_id'=>$invalid]);throw new LogicException('Accepted invalid cursor');}
 catch(RuntimeException $e){check($e->getCode()===422);}
}
check(vp3_chat_history_window_v1($pdo,99,[])['rows'][0]['id']===900);
check(vp3_chat_history_window_v1($pdo,100,[])['rows']===[]);
$pdo->exec('CREATE TABLE agent_chat_read_rollout_v1(singleton_id INTEGER PRIMARY KEY)');
$pdo->exec('INSERT INTO agent_chat_read_rollout_v1 VALUES(1)');
$pdo->exec('CREATE TABLE agent_chat_read_receipts_v1(owner_user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,message_id INTEGER,read_at TEXT)');
$r=$pdo->prepare("INSERT INTO agent_chat_read_receipts_v1 VALUES(1,0,35,?,'2026-11-30')");for($i=1;$i<200;$i++)$r->execute([$i]);
$landing=vp3_chat_history_window_v1($pdo,35,[],1,0);check($landing['page']['oldest_unread_message_id']===200);
check(array_column($landing['rows'],'id')===range(200,214));check($landing['page']['has_more']&&$landing['page']['has_newer']);
$mark->execute([$brief,208]);
$deferred=['defer_briefs'=>true,'start_main_feed'=>true];
$fast=vp3_chat_history_window_v1($pdo,35,$deferred,1,0);
check(array_column($fast['rows'],'id')===range(200,214)&&!isset($fast['page']['resume_history']));
check($fast['rows'][8]['brief_pending']&&$fast['rows'][8]['message']===''&&$fast['rows'][8]['context_json']==='{}');
check(!str_contains(json_encode($fast),'Saved 208'));
$mark->execute([$brief,200]);
$firstBrief=vp3_chat_history_window_v1($pdo,35,$deferred,1,0);
check($firstBrief['rows'][0]['brief_pending']&&$firstBrief['page']['oldest_unread_message_id']===200);
check(vp3_chat_history_window_v1($pdo,35,$deferred+['compact_history'=>true],1,0)['rows'][0]['brief_pending']);
check(vp3_chat_history_window_v1($pdo,35,$deferred+['before_message_id'=>201],1,0)['rows'][14]['message']==='Saved 200');
check(vp3_chat_history_window_v1($pdo,35,$deferred+['source_message_id'=>324],1,0)['rows'][13]['message']==='Saved 324');
$mark->execute(['{}',200]);
$quick=vp3_chat_history_window_v1($pdo,35,['start_main_feed'=>true],1,0);
check(array_column($quick['rows'],'id')===range(200,207)&&$quick['page']['resume_history']==='newer');
check($quick['page']['oldest_unread_message_id']===200&&$quick['page']['latest_message_id']===325);
$back=vp3_chat_history_window_v1($pdo,35,['after_message_id'=>207,'through_message_id'=>325],1,0);
check(array_column($back['rows'],'id')===range(208,222));
$small=vp3_chat_history_window_v1($pdo,35,['compact_history'=>true],1,0);
check($small['page']['limit']===3 && array_column($small['rows'],'id')===range(200,202));
check($small['page']['has_more'] && $small['page']['has_newer'] && $small['page']['oldest_unread_message_id']===200);
$following=vp3_chat_history_window_v1($pdo,35,['after_message_id'=>202,'through_message_id'=>325,'compact_history'=>true],1,0);
check($following['page']['limit']===15 && array_column($following['rows'],'id')===range(203,217));
$next=vp3_chat_history_window_v1($pdo,35,['after_message_id'=>214,'through_message_id'=>325],1,0);check(array_column($next['rows'],'id')===range(215,229));
$older=vp3_chat_history_window_v1($pdo,35,['before_message_id'=>200],1,0);check(array_column($older['rows'],'id')===range(185,199));
$explicit=vp3_chat_history_window_v1($pdo,35,['source_message_id'=>10],1,0);check($explicit['page']['oldest_unread_message_id']===0);
// The first page may contain a Top of Mind report at the oldest unread id.
$update=$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?');
$update->execute([json_encode(['initiative_output'=>['type'=>'initiative_coordination','private'=>'SECRET']]),200]);
$update->execute([json_encode(['initiative_coordination_reply_v1'=>true,'private'=>'SECRET']),202]);
$first=vp3_chat_history_window_v1($pdo,35,['defer_findings'=>true],1,0);
check(array_column($first['rows'],'id')===range(200,214));
check($first['page']['oldest_unread_message_id']===200&&$first['page']['latest_message_id']===325);
foreach([0,2] as $i){
    $slot=$first['rows'][$i];
    check($slot['finding_pending']===true&&$slot['message']===''&&$slot['context_json']==='{}');
}
check(!str_contains(json_encode($first),'SECRET')&&$first['rows'][1]['message']==='Saved 201');
check(vp3_chat_history_window_v1($pdo,35,[],1,0)['rows'][0]['message']==='Saved 200');
check(vp3_chat_history_window_v1($pdo,35,['defer_findings'=>true,'before_message_id'=>203],1,0)['rows'][14]['message']==='Saved 202');
// A page of specialist events still has one slot per saved id. The
// secondary fetch must be the first possible place to verify the contents.
for($id=200;$id<215;$id++)$update->execute([json_encode(['source'=>'specialist_event_v1',
    'specialist_event_id'=>$id,'specialist_copy_v1'=>'PROTECTED']),$id]);
$events=vp3_chat_history_window_v1($pdo,35,['defer_findings'=>true],1,0);
check($events['page']===$first['page']&&array_column($events['rows'],'id')===range(200,214));
foreach($events['rows'] as $slot)check($slot['specialist_pending']&&$slot['finding_pending']&&!$slot['brief_pending']
    &&$slot['message']===''&&$slot['context_json']==='{}');
check(!str_contains(json_encode($events),'PROTECTED'));
check(vp3_chat_history_window_v1($pdo,35,['defer_findings'=>true,'source_message_id'=>325],1,0)['rows'][14]['message']==='Saved 325');
check(vp3_chat_history_window_v1($pdo,35,['defer_findings'=>true,'after_message_id'=>199],1,0)['rows'][0]['message']==='Saved 200');
foreach([[],[0],['202'],[true],range(1,16)] as $invalid){
    try{vp3_chat_history_findings_v1($pdo,['id'=>1],0,35,['message_ids'=>$invalid]);throw new LogicException('Invalid card selection');}
    catch(RuntimeException $e){check($e->getCode()===422);}
}
$q->execute([901,35,'assistant','','{}','2026-11-30']);
$pending=vp3_chat_history_window_v1($pdo,35,[],1,0);check($pending['page']['pending_message_ids']===[901]);
check($pdo->query('SELECT COUNT(*) FROM agent_chat_read_receipts_v1')->fetchColumn()===199);
echo "CHAT_HISTORY_PAGE_V1=PASS (325 saved messages across 22 bounded pages, 15 protected specialist slots, canonical order, cursor validation and exact conversation filter)\n";
