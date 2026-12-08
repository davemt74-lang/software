<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/agent-task-controls-v1.php';
require dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require dirname(__DIR__).'/includes/agent-brain-v122.php';
require dirname(__DIR__).'/includes/agent-memory-lifecycle-v123.php';
require dirname(__DIR__).'/includes/agent-task-lifecycle-v123.php';
require_once dirname(__DIR__).'/includes/phone-tracking-v1.php';
$dsn=(string)getenv('VP3_SECTION7_MYSQL_DSN');if(!$dsn)throw new RuntimeException('Explicit fixture DSN required.');
$pdo=new PDO($dsn,'root',(string)getenv('VP3_SECTION7_MYSQL_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$mode=$argv[1]??'';$dbName=(string)getenv('VP3_TASK_FOLLOWTHROUGH_DATABASE_V4');
if($mode===''){$dbName='taskfollowthrough_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE `'.$dbName.'`');putenv('VP3_TASK_FOLLOWTHROUGH_DATABASE_V4='.$dbName);}
if(!preg_match('/\Ataskfollowthrough_[a-f0-9]{12}\z/D',$dbName))throw new RuntimeException('Invalid fixture database.');$pdo->exec('USE `'.$dbName.'`');
function db(){return $GLOBALS['pdo'];}function table_exists($t){$q=db()->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$t]);return(bool)$q->fetchColumn();}
function column_exists($t,$c){$q=db()->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');$q->execute([$t,$c]);return(bool)$q->fetchColumn();}
function url($path){return $path;}function has_permission(...$a){return true;}function personal_capability_has_v242(...$a){return true;}
function knowledge_retrieval_v162_owner_session($u,$p){return (int)$u['id']===(int)($p['owner_user_id']??$u['id']);}function agent_brain_schema_ready(){return true;}function agent_brain_normalize($s){return mb_strtolower(trim($s));}
function user_data_policy_can_use_v236(...$a){return true;}function ck($ok,$why){if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;echo 'PASS '.$why.PHP_EOL;}
$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$checks=0;
$now=new DateTimeImmutable(getenv('VP3_TASK_FOLLOWTHROUGH_CLOCK_V4')?:'now',new DateTimeZone('UTC'));
if($mode!==''){
    $inputs=json_decode(getenv('VP3_TASK_FOLLOWTHROUGH_INPUT_V4')?:'{}',true,64,JSON_THROW_ON_ERROR);$index=(int)($argv[2]??0);$letter=$mode==='claim'?($index%2?'b':'a'):'a';
    try{
        if($mode==='tick')$out=['created'=>vp3_task_ft_tick_v4($pdo,$now)];
        elseif($mode==='decision')$out=nativeControlFtV4($inputs+['choice'=>$index%2?'look':'use']);
        elseif($mode==='owner')$out=vp3_task_controls_execute_v1($pdo,$u,$p,1,$inputs,$now);
        else{$input=$mode==='claim'?$inputs[$letter]:$inputs;if($mode==='claim')$input['request_id']='competing-claim-'.$index;$action=$mode==='remind'?'task_list_remind':'task_list_reply';$out=vp3_task_phone_holder_v3($pdo,str_repeat($letter,43),$action,['device_id'=>str_repeat($letter,32),'generation'=>1]+$input,$now);}
    }catch(RuntimeException $e){if(!in_array($mode,['claim','owner','decision'],true)||!in_array($e->getCode(),[403,409],true))throw $e;$out=['conflict'=>true,'code'=>$e->getCode()];}
    echo json_encode($out,JSON_THROW_ON_ERROR);exit;
}
function parallelFtV4(string $mode,array $input):array{
    putenv('VP3_TASK_FOLLOWTHROUGH_INPUT_V4='.json_encode($input,JSON_THROW_ON_ERROR));$jobs=[];
    for($i=0;$i<4;$i++){$pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,$mode,(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$jobs[]=[$proc,$pipes];}
    $out=[];foreach($jobs as [$proc,$pipes]){$text=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);if($code!==0||$error!=='')throw new RuntimeException('Native follow-through worker failed: '.$error.' '.$text);$out[]=json_decode($text,true,64,JSON_THROW_ON_ERROR);}return $out;
}
function nativeControlFtV4(array $input):array{return vp3_task_controls_execute_v1($GLOBALS['pdo'],$GLOBALS['u'],$GLOBALS['p'],1,$input,$GLOBALS['now']);}
function nativeMakeFtV4(string $kind,string $title,array $extra=[]):array{return nativeControlFtV4(['action'=>'save','kind'=>$kind,'title'=>$title,'request_id'=>bin2hex(random_bytes(12))]+$extra)['record'];}
function nativeReadFtV4(string $letter,array $l):array{$pdo=$GLOBALS['pdo'];$g=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE list_id=? AND device_id=?',[$l['id'],str_repeat($letter,32)]);return vp3_task_phone_holder_v3($pdo,str_repeat($letter,43),'task_list_read',['device_id'=>str_repeat($letter,32),'generation'=>1,'share_ref'=>$g['share_ref']],$GLOBALS['now'])['list'];}
function nativePhoneInputFtV4(array $list,int $id,array $extra=[]):array{$task=array_values(array_filter($list['items'],fn($i)=>$i['id']===$id))[0];return ['share_ref'=>$list['ref'],'share_revision'=>$list['share_revision'],'task_id'=>$id,'task_revision'=>$task['revision'],'assignment_revision'=>$task['followthrough']['assignment_revision'],'request_id'=>bin2hex(random_bytes(12))]+$extra;}
function nativePhoneFtV4(string $letter,string $action,array $input):array{return vp3_task_phone_holder_v3($GLOBALS['pdo'],str_repeat($letter,43),$action,['device_id'=>str_repeat($letter,32),'generation'=>1]+$input,$GLOBALS['now']);}
function nativeAssignFtV4(array $l,int $id,?string $letter):array{$v=nativeControlFtV4(['action'=>'list_followthrough_read','id'=>$l['id']]);$item=array_values(array_filter($v['items'],fn($i)=>$i['record']['id']===$id))[0];$g=$letter===null?null:vp3_task_row_v3($GLOBALS['pdo'],'SELECT * FROM agent_task_phone_shares_v3 WHERE list_id=? AND device_id=?',[$l['id'],str_repeat($letter,32)]);return ['action'=>'list_assign','id'=>$l['id'],'revision'=>$v['record']['revision'],'task_id'=>$id,'task_revision'=>$item['record']['revision'],'assignment_revision'=>$item['assignment_revision'],'assignee_ref'=>$g['share_ref']??null,'share_revision'=>(int)($g['revision']??0),'request_id'=>bin2hex(random_bytes(12))];}
require __DIR__.'/fixtures/task-followthrough-mysql-schema-v4.php';
try{
    ftMysqlBaseV4($pdo);vp3_task_lists_schema_v1($pdo);reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_daily_schema_v2($pdo);vp3_phone_schema_v1($pdo);vp3_task_routines_schema_v3($pdo);vp3_task_phone_shares_schema_v3($pdo);vp3_task_ft_schema_v4($pdo);vp3_task_ft_schema_v4($pdo);
    ck(vp3_task_ft_ready_v4(),'native MySQL installs all five follow-through tables idempotently');
    foreach(['a','b'] as $letter)$pdo->prepare("INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at) VALUES(?,1,?,?,'companion','approved',1,'off',?,?,?)")->execute([str_repeat($letter,32),vp3_extension_hash_v2000(str_repeat($letter,43)),'Phone '.$letter,time(),time()+86400*400,time()]);
    $l=nativeMakeFtV4('list','Native shared work');$t=nativeMakeFtV4('task','Concurrent claim',['list_id'=>$l['id']]);$share=nativeControlFtV4(['action'=>'share_read','id'=>$l['id']]);$changes=[];foreach($share['devices'] as $d)$changes[]=['device_id'=>$d['id'],'fingerprint'=>$d['fingerprint'],'expected_revision'=>$d['revision'],'enabled'=>true,'can_check'=>true,'can_add'=>true];
    nativeControlFtV4(['action'=>'share_save','id'=>$l['id'],'revision'=>$share['record']['revision'],'shares'=>$changes,'request_id'=>'native-ft-share']);
    $claims=[];foreach(['a','b'] as $letter)$claims[$letter]=nativePhoneInputFtV4(nativeReadFtV4($letter,$l),$t['id'],['choice'=>'claim','text'=>'']);
    $out=parallelFtV4('claim',$claims);$won=array_values(array_filter($out,fn($r)=>empty($r['conflict'])));
    ck(count($won)===1&&count(array_filter($out,fn($r)=>!empty($r['conflict'])))===3,'four competing phone claims produce one winner under native account locks');
    ck((int)$pdo->query("SELECT COUNT(*) FROM agent_task_list_events_v4 WHERE kind='accepted'")->fetchColumn()===1,'concurrent claim records exactly one native activity event');
    $a=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_assignments_v4 WHERE task_id=?',[$t['id']]);ck((int)$a['revision']===1&&$a['assignee_ref']!==null,'native winning claim saves exactly one assignment revision');
    $winner=nativeReadFtV4('a',$l)['items'][0]['followthrough']['assignment']==='this_phone'?'a':'b';
    $other=$winner==='a'?'b':'a';
    ck(nativeReadFtV4($other,$l)['items'][0]['followthrough']['claimed_by']==='Phone '.$winner,'second connection sees the committed claimant');
    $mine=nativeReadFtV4($winner,$l);
    $filtered=nativePhoneFtV4($winner,'task_list_read',['share_ref'=>$mine['ref'],'view'=>'mine'])['list'];
    ck(array_column($filtered['items'],'id')===[$t['id']],'native My items uses the same owner-scoped winning assignment');
    $free=nativePhoneFtV4($winner,'task_list_read',['share_ref'=>$mine['ref'],'view'=>'available'])['list'];
    ck($free['items']===[],'claimed item is absent from Available on native MySQL');
    require_once dirname(__DIR__).'/includes/shared-list-chat-v1.php';
    $reply=vp3_shared_list_answer_v1($pdo,$u,$p,1,['claim','Native shared work','Concurrent claim']);
    ck(str_contains($reply['answer'],'Phone '.$winner.' claimed')&&$reply['tool_receipt']['record_id']===$l['id'],'native Chat links the list and names the committed winning phone');
    $release=nativePhoneInputFtV4(nativeReadFtV4($winner,$l),$t['id'],['choice'=>'release']);
    nativePhoneFtV4($winner,'task_list_reply',$release);
    ck(nativePhoneFtV4($winner,'task_list_reply',$release)['replayed'],'release acknowledgement retries are idempotent');
    $available=nativeReadFtV4($other,$l);
    ck($available['items'][0]['status']==='open'&&$available['items'][0]['followthrough']['assignment']==='unassigned','release is visible to the other phone');
    nativeControlFtV4(nativeAssignFtV4($l,$t['id'],'a'));
    $input=nativePhoneInputFtV4(nativeReadFtV4('a',$l),$t['id'],['choice'=>'blocked','text'=>'Awaiting supplies']);$out=parallelFtV4('reply',$input);$oldReply=$input;
    ck(count(array_filter($out,fn($r)=>!empty($r['replayed'])))===3&&(int)$pdo->query("SELECT COUNT(*) FROM agent_task_list_events_v4 WHERE kind='blocked'")->fetchColumn()===1,'four identical native response retries produce one status change and one event');
    $panel=nativeControlFtV4(['action'=>'list_followthrough_read','id'=>$l['id']]);nativeControlFtV4(['action'=>'list_followthrough_settings','id'=>$l['id'],'revision'=>$panel['record']['revision'],'settings_revision'=>0,'settings'=>['owner_updates'=>true,'alerts'=>false,'timezone'=>'UTC','quiet_start'=>'00:00','quiet_end'=>'00:00'],'request_id'=>'native-ft-settings']);
    $input=nativePhoneInputFtV4(nativeReadFtV4('a',$l),$t['id'],['choice'=>'reply','text'=>'Native owner update']);nativePhoneFtV4('a','task_list_reply',$input);parallelFtV4('tick',[]);
    ck((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'four native workers post a verified response to private Chat once');
    $before=(int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn();
    $input=nativePhoneInputFtV4(nativeReadFtV4('a',$l),$t['id'],['days'=>1,'timezone'=>'America/Phoenix']);$out=parallelFtV4('remind',$input);
    ck(count(array_filter($out,fn($r)=>!empty($r['replayed'])))===3&&(int)$pdo->query('SELECT COUNT(*) FROM agent_task_list_reminders_v4')->fetchColumn()===1,'four native personal-reminder retries keep one schedule');
    ck((int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn()===$before+1,'native reminder retry keeps one durable request receipt');
    $now=$now->modify('+2 days');putenv('VP3_TASK_FOLLOWTHROUGH_CLOCK_V4='.$now->format(DATE_ATOM));$out=parallelFtV4('tick',[]);
    ck(array_sum(array_column($out,'created'))===1&&(int)$pdo->query("SELECT COUNT(*) FROM agent_task_list_events_v4 WHERE kind='reminder_due'")->fetchColumn()===1,'four native schedulers fire one phone reminder without duplicate events');
    $ownerInput=nativeAssignFtV4($l,$t['id'],'b');$out=parallelFtV4('owner',$ownerInput);
    ck(count(array_filter($out,fn($r)=>!empty($r['replayed'])))===3,'four identical native owner assignments share one receipt');
    $denied=false;try{nativePhoneFtV4('a','task_list_reply',$oldReply);}catch(RuntimeException $e){$denied=$e->getCode()===403;}ck($denied,'native reassignment fences the old phone');
    nativeControlFtV4(nativeAssignFtV4($l,$t['id'],'a'));nativePhoneFtV4('a','task_list_reply',nativePhoneInputFtV4(nativeReadFtV4('a',$l),$t['id'],['choice'=>'claim','text'=>'']));$input=nativePhoneInputFtV4(nativeReadFtV4('a',$l),$t['id'],['choice'=>'blocked','text'=>'Injected late failure']);
    $snapshot=[vp3_task_controls_record_v1($pdo,$u,$p,'task',$t['id'])['revision'],vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_assignments_v4 WHERE task_id=?',[$t['id']]),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn()];
    $pdo->exec("CREATE TRIGGER task_ft_fail_v4 BEFORE INSERT ON agent_task_list_events_v4 FOR EACH ROW BEGIN IF NEW.note='Injected late failure' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected late follow-through failure'; END IF; END");
    $failed=false;try{nativePhoneFtV4('a','task_list_reply',$input);}catch(PDOException){$failed=true;}$pdo->exec('DROP TRIGGER task_ft_fail_v4');
    ck($failed&&$snapshot===[vp3_task_controls_record_v1($pdo,$u,$p,'task',$t['id'])['revision'],vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_assignments_v4 WHERE task_id=?',[$t['id']]),(int)$pdo->query('SELECT COUNT(*) FROM agent_task_control_requests_v1')->fetchColumn()],'late native activity failure rolls back canonical task, assignment and receipt together');
    $view=nativeReadFtV4('a',$l);
    $added=nativePhoneFtV4('a','task_list_add',['title'=>'Shared milk','list_revision'=>$view['revision'],'share_ref'=>$view['ref'],'share_revision'=>$view['share_revision'],'request_id'=>'phone-milk-add']);
    $milk=array_values(array_filter($added['list']['items'],fn($row)=>$row['title']==='Shared milk'))[0];
    $secondList=nativeMakeFtV4('list','Second membership');
    vp3_task_list_attach_task_v1($pdo,$u,$p,$secondList,$milk['id'],$milk['title']);
    $current=nativeReadFtV4('a',$l);
    $input=nativePhoneInputFtV4($current,$milk['id'],['remove_ref'=>$milk['remove_ref']]);
    unset($input['assignment_revision']);
    nativePhoneFtV4('a','task_list_remove',$input);
    ck(nativePhoneFtV4('a','task_list_remove',$input)['replayed'],'native removal retry returns its original receipt');
    $remaining=$pdo->prepare('SELECT list_id FROM agent_task_list_items_v1 WHERE task_id=?');
    $remaining->execute([$milk['id']]);
    ck(array_map('intval',$remaining->fetchAll(PDO::FETCH_COLUMN))===[$secondList['id']],'native removal retains another list membership');
    $newItem=nativeMakeFtV4('task','Canned beans',['list_id'=>$l['id']]);
    $holder=static fn($choice,$text='')=>nativePhoneFtV4('a','task_list_reply',nativePhoneInputFtV4(nativeReadFtV4('a',$l),$newItem['id'],['choice'=>$choice,'text'=>$text]));
    $holder('claim');$holder('replacement','Black beans');
    $mid=(int)$pdo->query('SELECT MAX(message_id) FROM agent_task_replacements_v1')->fetchColumn();
    $pending=nativeControlFtV4(['action'=>'replacement_pending']);
    ck($pending['count']===1&&$pending['first']['message_id']===$mid,'owner count points to the live native decision');
    $answers=parallelFtV4('decision',['action'=>'replacement_decide','message_id'=>$mid]);
    $decisions=array_unique(array_column($answers,'decision'));
    ck(count($decisions)===1&&count(array_filter($answers,fn($answer)=>!empty($answer['conflict'])))===2,'contradictory owner decisions commit one outcome across four connections');
    ck(nativeControlFtV4(['action'=>'replacement_pending'])['count']===0,'racing owner decisions clear the unanswered count');
    $decision=reset($decisions);
    foreach(['a','b'] as $letter){
        $row=array_values(array_filter(nativeReadFtV4($letter,$l)['items'],fn($i)=>$i['id']===$newItem['id']))[0];
        ck($row['followthrough']['replacement']['decision']===$decision&&$row['followthrough']['claimed_by']==='Phone a'&&$row['title']===($decision==='use'?'Black beans':'Canned beans'),'phone '.$letter.' agrees on the decision, item and claimant');
    }
    $coffee=nativeMakeFtV4('task','Ground coffee',['list_id'=>$l['id']]);
    $reply=static fn($item,$choice,$text='')=>nativePhoneFtV4('a','task_list_reply',nativePhoneInputFtV4(nativeReadFtV4('a',$l),$item['id'],['choice'=>$choice,'text'=>$text]));
    $reply($coffee,'claim');$reply($coffee,'replacement','House blend');
    $card=(int)$pdo->query('SELECT MAX(message_id) FROM agent_task_replacements_v1')->fetchColumn();
    nativeControlFtV4(['action'=>'replacement_decide','message_id'=>$card,'choice'=>'remember']);
    $resume=nativePhoneFtV4('a','task_list_resume',[]);
    ck($resume['decision']['message_id']===$card,'native resume reads the latest approved item for the claimant');
    $approvedPickup=nativePhoneInputFtV4(nativeReadFtV4('a',$l),$coffee['id'],['choice'=>'pickup_decision','decision_message'=>$card]);
    $approvedReceipts=parallelFtV4('pickup',$approvedPickup);
    ck(count(array_filter($approvedReceipts,fn($r)=>$r['replayed']))===3,'four concurrent confirmations commit the approved occurrence once');
    $later=nativeMakeFtV4('task','Ground coffee',['list_id'=>$l['id']]);$reply($later,'claim');
    $pref=vp3_replacement_pref_v1($pdo,$l['id'],'Ground coffee');
    $pickup=nativePhoneInputFtV4(nativeReadFtV4('a',$l),$later['id'],['choice'=>'pickup','preference_version'=>$pref['version']]);
    $receipts=parallelFtV4('pickup',$pickup);
    ck(count(array_filter($receipts,fn($r)=>$r['replayed']))===3,'four simultaneous replacement pickups commit once');
    $otherRows=array_column(nativeReadFtV4('b',$l)['items'],null,'id');
    ck($otherRows[$later['id']]['followthrough']['picked_up']==='House blend'&&$otherRows[$later['id']]['status']==='completed','another phone reads the committed pickup on MySQL');
    $starts=parallelFtV4('owner',['action'=>'shopping_practice_start']);
    $training=$starts[0]['record'];$first=$starts[0]['practice']['target'];
    ck(count(array_unique(array_map(fn($r)=>$r['record']['id'],$starts)))===1,'four simultaneous starts create a single practice trip on MySQL');
    nativeControlFtV4(['action'=>'share_save','id'=>$training['id'],'revision'=>$training['revision'],'shares'=>$changes,'request_id'=>'native-training-share']);
    $trainingAct=static fn($id,$choice,$text='')=>nativePhoneFtV4('a','task_list_reply',nativePhoneInputFtV4(nativeReadFtV4('a',$training),$id,['choice'=>$choice,'text'=>$text]));
    $trainingAct($first,'claim');$trainingAct($first,'replacement','Soy milk');
    $lesson=nativeControlFtV4(['action'=>'shopping_practice_read']);
    parallelFtV4('owner',['action'=>'replacement_decide','message_id'=>$lesson['request']['message_id'],'choice'=>'remember']);
    $shop=nativeReadFtV4('a',$training);$repeat=$shop['practice']['target'];
    ck(count($shop['items'])===2&&$shop['practice']['completed']===2,'concurrent real approvals record one new shopping occurrence');
    $trainingAct($repeat,'claim');$shop=nativeReadFtV4('a',$training);
    $version=array_column($shop['items'],null,'id')[$repeat]['followthrough']['approved_replacement']['version'];
    parallelFtV4('pickup',nativePhoneInputFtV4($shop,$repeat,['choice'=>'pickup','preference_version'=>$version]));
    ck(nativeReadFtV4('b',$training)['practice']['completed']===3,'shared training completion survives simultaneous pickup retries');
    $input=nativePhoneInputFtV4(nativeReadFtV4('a',$l),$t['id'],['days'=>1,'timezone'=>'UTC']);nativePhoneFtV4('a','task_list_remind',$input);$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');$now=$now->modify('+2 days');
    ck(vp3_task_ft_tick_v4($pdo,$now)===0&&(int)$pdo->query("SELECT COUNT(*) FROM agent_task_list_reminders_v4 WHERE state='pending'")->fetchColumn()===0,'inactive native owner cancels pending work without breaking the reminder worker');
    $pdo->exec('DELETE FROM users WHERE id=1');foreach(['settings','assignments','phone_prefs','reminders','events'] as $name)ck((int)$pdo->query('SELECT COUNT(*) FROM agent_task_list_'.$name.'_v4')->fetchColumn()===0,'native owner cleanup cascades '.$name);
    echo "TASK_LIST_FOLLOWTHROUGH_MYSQL=PASS ($checks cases; native competing claims, responses, reminders, workers, rollback and owner cleanup)\n";
}finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('DROP DATABASE `'.$dbName.'`');}
