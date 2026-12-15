<?php
declare(strict_types=1);

// Uses the actual private Chat, task store, specialist settings and authenticated
// controller from the preceding learning suite. The assistant turns are fixtures.
(static function()use($pdo,$learn,$step,$pair,$stored,$write,$full,$answer,$setPlanning){
    $totals=[];
    $check=static function(string $group,bool $ok,string $label)use(&$totals){
        canvas_pipeline_check($ok,'Outcomes / '.$group.' / '.$label);
        $totals[$group]=($totals[$group]??0)+1;
    };
    $denied=static function(callable $action,int $code){
        try{$action();return false;}catch(Throwable $e){if($e->getCode()!==$code)throw $e;return true;}
    };
    $overview=static fn()=>array_column($write($full,['action'=>'specialist_learning','operation'=>'overview'])['overview'],null,'kind');
    $new=static fn(string $kind)=>$step($learn($kind),'forget');
    $put=static function(string $title,int $owner=1,int $agent=7,int $cid=11,string $status='open',array $extra=[])use($pdo){
        $pdo->prepare("INSERT INTO agent_memory_items(user_id,user_agent_id,memory_type,subject,memory_text,memory_hash,
            metadata_json,is_active,first_seen_at,last_seen_at) VALUES(?,?,'task',?,'private body',?,?,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)")
            ->execute([$owner,$agent,$title,bin2hex(random_bytes(22)),json_encode($extra+['conversation_id'=>$cid,'task_status'=>$status])]);
        return (int)$pdo->lastInsertId();
    };
    $change=static fn($id,$status)=>$pdo->prepare("UPDATE agent_memory_items SET metadata_json=? WHERE id=?")
        ->execute([json_encode(['conversation_id'=>11,'task_status'=>$status]),$id]);
    $replies=static fn($l)=>array_column($l['replies'],null,'reply');
    $attach=static function($l,$reply,$task)use($replies,$step){
        return $step($l,'track',['reply'=>$reply,'hash'=>$replies($l)[$reply]['hash'],'task'=>$task['id'],'key'=>$task['key'],
            'outcome_revision'=>$l['outcomes']['revision']]);
    };
    $record=static function($l,$state,$record=0,$op='create')use($pair){
        $receipt=$state==='clarification_required'?vp3_tool_receipt_v1('reminders.manage','clarify',$state):
            vp3_tool_receipt_v1('calendar.manage',$op,$state,$state==='failed'?'execution_failed':'',$record,1);
        return $pair($l['prefix'].'Test operation '.bin2hex(random_bytes(4)),11,['tool_receipt'=>$receipt]);
    };
    $keep=static fn($l)=>$step($l,'keep',['outcome_revision'=>$l['outcomes']['revision']]);
    $look=static fn($l)=>$learn($l['kind']);
    $trial=static fn($l,$style)=>$step($step($l,'preview',['style'=>$style]),'start');
    $g='tracking';
    $start=$new('tasks');$id=$pair($start['prefix'].'Private task question');
    $valid=$put('Owner secret');$foreign=$put('Wrong owner',2);$wrongAgent=$put('Other agent',1,8);
    $chat=$put('Other Chat',1,7,12);$done=$put('Already done',1,7,11,'completed');
    $participant=$put('Assigned elsewhere',1,7,11,'open',['assigned_user_id'=>2]);
    $l=$look($start);$options=array_column($step($l,'tasks')['outcomes']['options'],null,'id');
    $check($g,isset($options[$valid])&&!isset($options[$foreign])&&!isset($options[$wrongAgent]),'Owner and agent isolation');
    $check($g,!isset($options[$chat])&&!isset($options[$done])&&!isset($options[$participant]),'Only eligible open work in this Chat');
    $check($g,$denied(fn()=>$attach($l,$id,['id'=>$foreign]+$options[$valid]),409),'Cannot forge a task reference');
    $link=$attach($l,$id,$options[$valid]);
    $check($g,$link['outcomes']['pending']===1&&!$link['outcomes']['groups'],'Open work is pending');
    $check($g,!str_contains(json_encode($stored('tasks')),'Owner secret')&&!str_contains(json_encode($stored('tasks')),'Private task question'),'No task or Chat text persisted');
    $check($g,$denied(fn()=>$attach($link,$id,$options[$valid]),409),'Duplicate attachment rejected');
    $change($valid,'completed');$finished=$look($link);
    $check($g,$finished['outcomes']['groups'][0]['before']===[1,1]&&$finished['revision']===$link['revision'],'Native task completion observed on read');
    $change($valid,'open');$reopened=$look($link);
    $check($g,$reopened['outcomes']['pending']===1&&!$reopened['outcomes']['groups'],'Reopening removes completion');
    $pdo->exec('UPDATE agent_memory_items SET is_active=0 WHERE id='.$valid);
    $gone=$look($link);
    $check($g,$gone['outcomes']['tracked'][0]['state']==='unavailable'&&!str_contains(json_encode($gone),'Owner secret'),'Deactivated work hidden');
    $unlink=$step($gone,'untrack',['reply'=>$id]);
    $check($g,!$unlink['outcomes']['tracked']&&(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items WHERE id='.$valid)->fetchColumn()===1,'Unlink leaves source untouched');

    $g='evaluation';$l=$new('planning');
    $same=$record($l,'completed',290);$record($l,'completed',290);
    $check($g,$look($l)['outcomes']['groups'][0]['before']===[1,1]&&$look($l)['outcomes']['duplicates']===1,'One result per distinct record');
    $pair($l['prefix'].'read',11,['tool_receipt'=>vp3_tool_receipt_v1('tasks.read','list','read_complete')]);
    $pair($l['prefix'].'queued',11,['tool_receipt'=>vp3_tool_receipt_v1('images.generate','queue','completed','',42,1)]);
    $pair($l['prefix'].'blocked',11,['tool_receipt'=>vp3_tool_receipt_v1('reminders.manage','create','blocked','permission_denied')]);
    $pair($l['prefix'].'claim',11,['tool_receipt'=>['status'=>'completed','record_id'=>99]]);
    $check($g,count($look($l)['outcomes']['rows'])===1,'Read, queue, permission denial and unsupported claims excluded');
    $record($l,'failed');$record($l,'failed');$l=$look($l);
    $check($g,$l['outcomes']['groups'][0]['before']===[1,3]&&$l['comparison']['before']===[0,0],'Independent results without votes');
    $preview=$step($l,'preview',['style'=>'proof']);$t=$step($preview,'start');
    $record($t,'completed',290);$record($t,'completed',302);$record($t,'completed',303);
    $t=$look($t);
    $check($g,$t['outcomes']['groups'][0]['during']===[2,2]&&!$t['comparison']['can_keep'],'Baseline records excluded from trial');
    $record($t,'completed',304,'update');$different=$look($t);
    $check($g,count($different['outcomes']['groups'])===2&&!$different['comparison']['can_keep'],'Actions compared by operation');
    $record($t,'completed',305);$t=$look($t);
    $check($g,$t['outcomes']['basis']['delta']===67&&$t['comparison']['can_keep']&&$t['comparison']['during']===[0,0],'Measured improvement qualifies without rating');
    $check($g,$denied(fn()=>$step($t,'keep',['outcome_revision'=>str_repeat('0',64)]),409),'Outdated evidence blocked');
    $kept=$keep($t);
    $check($g,$kept['current']==='proof'&&$kept['history'][0]['measure']['during']===[3,3]&&$kept['outcomes']['can_share'],'Owner confirmation keeps measured result');
    $l=$new('research');foreach([310,311,312] as $i)$record($l,'completed',$i);
    $t=$trial($look($l),'short');$record($t,'completed',313);$record($t,'completed',314);$record($t,'failed');
    $t=$answer($answer($answer($t,'helpful'),'helpful'),'helpful');
    $check($g,$t['outcomes']['veto']&&$t['outcomes']['basis']['delta']===-33&&!$t['comparison']['can_keep'],'Worse results veto positive votes');
    $check($g,$denied(fn()=>$keep($t),409),'Server rejects weaker trial');

    $g='assessment';$l=$new('brainstorm');
    $check($g,!$l['recommendation']&&str_contains($l['outcomes']['assessment'],'No verified result'),'No invented progress');
    $record($l,'failed');$l=$look($l);
    $check($g,!$l['recommendation'],'Single miss is insufficient');
    $lost=$record($l,'failed');$two=$look($l);
    $check($g,str_contains($two['outcomes']['assessment'],'failed 2 times'),'Repeated failure explained');
    $check($g,$look($two)===$two,'Opening twice cannot generate evidence');
    $pdo->exec('DELETE FROM chat_messages WHERE id='.$lost);
    $check($g,!$look($l)['recommendation'],'Deleted result removed');
    $record($l,'clarification_required');$record($l,'clarification_required');$clarify=$look($l);
    $check($g,$clarify['outcomes']['groups'][0]['before']===[0,1]&&$clarify['recommendation']['style']==='example','Repeated questions flag ambiguity without lowering completion');
    $l=$new('education');
    for($i=0;$i<2;$i++){
        $todo=$put('No longer needed '.$i);$id=$pair($l['prefix'].'Lesson '.$i);
        $current=$look($l);$task=array_column($step($current,'tasks')['outcomes']['options'],null,'id')[$todo];
        $l=$attach($current,$id,$task);$change($todo,'cancelled');
    }
    $cancelled=$look($l);
    $check($g,$cancelled['outcomes']['groups'][0]['before']===[0,2]&&str_contains($cancelled['outcomes']['assessment'],'without completion'),'Cancellation distinct from execution failure');
    $check($g,$cancelled['recommendation']['style']==='next'&&$cancelled['comparison']['before']===[0,0],'Closed work never becomes an owner vote');
    $stopped=$step($cancelled,'pause');
    $check($g,!$stopped['outcomes']['groups']&&!$stopped['outcomes']['tracked']&&$denied(fn()=>$step($stopped,'tasks'),409),'Pause hides evidence and blocks picker');
    $check($g,!$step($stopped,'forget')['outcomes']['groups'],'Forget clears linked evidence');

    $g='sharing';$l=$new('brainstorm');
    $offers=static fn($l)=>array_column($step($l,'offers')['outcomes']['offers'],null,'kind');
    $borrow=static fn($l,$o)=>$step($l,'borrow',['donor'=>$o['kind'],'token'=>$o['token']]);
    $check($g,$offers($l)===[],'Off by default');
    $check($g,$denied(fn()=>$step($l,'share',['shared'=>true]),409),'Unproven approaches stay private');
    $shared=$step($kept,'share',['shared'=>true]);$offer=$offers($l)['planning'];
    $check($g,array_keys($offer)===['kind','style','token']&&$offer['style']==='proof','Only a style and scoped token cross roles');
    $check($g,$denied(fn()=>$borrow($l,['token'=>'stale']+$offer),409),'Untrusted imports rejected');
    $import=$borrow($l,$offer);
    $check($g,$import['phase']==='preview'&&$import['current']==='standard'&&!$import['outcomes']['groups'],'Receiving role needs its own approval');
    $off=$step($shared,'share',['shared'=>false]);
    $check($g,$denied(fn()=>$step($import,'start'),409)&&!$offers($new('curiosity')),'Withdrawn offer cannot start');
    $shared=$step($off,'share',['shared'=>true]);$l=$step($import,'dismiss');$replacement=$offers($l)['planning'];
    $check($g,$replacement['token']!==$offer['token'],'Re-sharing cannot replay old consent');
    $accepted=$step($borrow($l,$replacement),'start');
    $check($g,$accepted['effective']==='proof'&&!$accepted['outcomes']['shared']&&$accepted['comparison']['during']===[0,0],'Recipient starts with a clean trial');
    $paused=$step($shared,'pause');
    $check($g,!$offers($new('tasks'))&&$look($accepted)['phase']==='trial','Pausing source withdraws offer without changing independent decisions');
    $resumed=$step($paused,'resume');
    $check($g,!$resumed['outcomes']['shared']&&$denied(fn()=>$borrow($new('tasks'),$replacement),409),'Resume requires fresh opt-in');

    $g='proposals';$l=$new('coding');$record($l,'failed');$record($l,'failed');$l=$look($l);
    $check($g,$l['recommendation']['style']==='proof'&&$l['effective']==='standard','Propose evidence without silently applying it');
    $check($g,str_contains($l['recommendation']['reason'],'Calendar bookings'),'Operation named in explanation');
    $check($g,$denied(fn()=>$step($l,'preview',['style'=>'proof','outcome_revision'=>'bad']),409),'Stale suggestions cannot change state');
    $test=$trial($l,'proof');$record($test,'failed');$record($test,'failed');$test=$look($test);
    $check($g,$test['recommendation']['style']==='example','Avoid trying the same failing approach');
    $edit=$step($test,'revise',['style'=>'example']);
    $check($g,$edit['phase']==='preview'&&!$edit['outcomes']['tracked']&&$edit['effective']==='standard','A revision ends the old experiment');
    $next=$step($edit,'start');
    $check($g,$next['outcomes']['groups'][0]['during']===[0,0],'Revised trials exclude older results');
    $restored=$step($next,'restore');
    $check($g,!$restored['outcomes']['rows']&&!$restored['recommendation'],'Restore opens a new window');
    $l=$answer($answer($restored,'short'),'short');$record($l,'failed');$record($l,'failed');$l=$look($l);
    $check($g,$l['recommendation']['style']==='short','Owner corrections have priority');
    $check($g,$denied(fn()=>$step($l,'preview',['style'=>'arbitrary instruction']),422),'Only approved guidance is selectable');
    $check($g,$step($resumed,'undo')['effective']==='standard','Undo measured improvement');

    $g='dashboard';$rows=$overview();
    $check($g,count($rows)===count(vp3_specialist_catalog_v1()),'Complete permitted roster');
    $check($g,$rows['brainstorm']['phase']==='trial'&&$rows['brainstorm']['until']>time(),'Trial and deadline');
    $check($g,$rows['planning']['decision']==='undo'&&$rows['planning']['style']==='Standard','Last decision survives reopening');
    $check($g,$rows['research']['phase']==='trial','Active experiments separated by specialist');
    $check($g,!str_contains(json_encode($rows),'PRIVATE QUESTION')&&!str_contains(json_encode($rows),'Owner secret'),'No record content in summary');
    $check($g,$denied(fn()=>$write($full,['action'=>'specialist_learning','operation'=>'overview','style'=>'short']),422),'Overview rejects mutation fields');
    $check($g,$denied(fn()=>$write($full,['action'=>'specialist_learning','operation'=>'overview','scope'=>'other']),409),'Overview bound to private Chat');
    $check($g,$overview()===$rows,'Refresh does not mutate');
    $setPlanning(false);
    $check($g,!isset($overview()['planning']),'Disabled roles disappear');
    $setPlanning(true);
    $check($g,!isset($overview()['planning']),'Reactivation hides the old access period');
    $pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE setting_name='response_learning'");
    foreach($totals as $section=>$count)canvas_pipeline_check($count===10,'Ten checks for '.$section);
    canvas_pipeline_check(count($totals)===6,'All outcome sections covered');
    echo 'SPECIALIST_OUTCOMES=PASS '.json_encode($totals)."\n";
})();
