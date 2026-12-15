<?php
declare(strict_types=1);

// Exercise the same personal settings, saved turns, owner checks and delivery worker as Cloud.
(static function()use($pdo,$owner,$learn,$step,$stored,$pair,$answer,$write,$full,$setPlanning){
    $totals=[];
    $check=static function(string $section,bool $pass,string $title)use(&$totals){
        canvas_pipeline_check($pass,'Monitor / '.$section.' / '.$title);
        $totals[$section]=($totals[$section]??0)+1;
    };
    $blocked=static function(callable $f,int $status=409){
        try{$f();return false;}catch(Throwable $e){if($e->getCode()!==$status)throw $e;return true;}
    };
    $new=static fn($k)=>$step($learn($k),'forget');
    $open=static fn($l)=>$learn($l['kind']);
    $trial=static fn($l,$style)=>$step($step($l,'preview',['style'=>$style]),'start');
    $keep=static fn($l)=>$step($l,'keep',['outcome_revision'=>$l['outcomes']['revision']]);
    $mon=static fn($l)=>$l['outcomes']['monitor'];
    $act=static fn($l,$op)=>$step($l,$op,['token'=>$mon($l)['token']]);
    $overview=static fn()=>array_column($write($full,['action'=>'specialist_learning','operation'=>'overview'])['overview'],null,'kind');
    $poll=static fn()=>array_column(vp3_discovery_controls_v1($pdo,$owner,7,11,['action'=>'read'])['learning_reviews'],null,'kind');
    $idx=50000;
    $record=static function($l,bool $done,string $op='create',?int $id=null)use(&$idx,$pair){
        $receipt=vp3_tool_receipt_v1('calendar.manage',$op,$done?'completed':'failed',$done?'':'execution_failed',$id??($done?++$idx:0),1);
        return $pair($l['prefix'].'Private monitoring fixture '.bin2hex(random_bytes(4)),11,['tool_receipt'=>$receipt]);
    };
    $series=static function($l,$pattern,$op='create')use($record,$open){
        foreach(str_split($pattern) as $v)$record($l,$v==='1',$op);
        return $open($l);
    };
    $gain=static fn($kind)=>$keep($series($trial($series($new($kind),'100'),'proof'),'111'));
    $rate=static function($l,array $votes)use($answer){foreach($votes as $v)$l=$answer($l,$v);return $l;};
    $help=['helpful','helpful','helpful'];
    $read=static fn($kind)=>$stored($kind)['body'];
    $policy=vp3_initiative_policy_v1($owner,7);

    $g='benchmark';
    $l=$new('tasks');
    $check($g,$mon($l)===null,'No invented benchmark before a decision');
    $l=$series($l,'100');$t=$trial($l,'proof');
    $check($g,$mon($t)===null,'Trial results stay provisional');
    $l=$keep($series($t,'111'));$m=$mon($l);
    $check($g,$m['metric']==='calendar.manage:create'&&$m['benchmark']===[3,3],'Save the approved success rate and action');
    $check($g,$m['recent']===[0,0]&&$m['level']==='collecting','Start a fresh period after Keep');
    $check($g,!$m['notify']&&!$m['attention'],'No automatic alerts on approval');
    $check($g,$open($l)===$l&&$read('tasks')['monitor']['bench']===['calendar.manage:create'=>[3,3]],'Reopening preserves the benchmark');
    $legacy=$read('tasks');unset($legacy['monitor']);
    $check($g,vp3_monitor_saved_v1($legacy)['bench']===$read('tasks')['monitor']['bench'],'Read a Phase 2 approval without migrating it');
    $legacy['monitor']=$read('tasks')['monitor'];$legacy['monitor']['bench']['calendar.manage:create']=[5,1];
    $check($g,!vp3_response_valid_v1('tasks',$legacy),'Reject impossible stored ratios');
    $r=$keep($rate($trial($new('research'),'short'),$help));
    $check($g,$mon($r)['metric']==='ratings'&&$mon($r)['benchmark']===[3,3],'Independent benchmark for approved reply ratings');
    $check($g,!str_contains(json_encode($read('tasks')['monitor']),'Private monitoring')&&!str_contains(json_encode($read('research')['monitor']),'PRIVATE QUESTION'),'Benchmarks contain no private question text');

    $g='detection';
    $l=$series($l,'000','update');
    $check($g,$mon($l)['recent']===[0,0],'A different operation does not count');
    $record($l,false,'create',61000);$record($l,false,'create',61000);
    $check($g,$mon($open($l))['recent']===[0,1],'Retries count once');
    $l=$series($l,'0');
    $check($g,!$mon($l)['attention']&&$mon($l)['level']==='collecting','Two misses alone are insufficient');
    $l=$series($l,'1');$m=$mon($l);
    $check($g,$m['attention']&&$m['delta']===-67&&$m['level']==='decline','Three results with two misses trigger review');
    $check($g,$m['suggested']==='example'&&$l['effective']==='proof','Suggest a different style without switching');
    $l=$series($l,'1111');
    $check($g,$mon($l)['recent']===[5,5]&&$mon($l)['level']==='steady'&&!$mon($l)['attention'],'Recovery clears the alert automatically');
    $l=$series($l,'0');
    $check($g,$mon($l)['level']==='watching'&&!$mon($l)['attention'],'One miss never raises an alert');
    $r=$rate($r,['proof','proof','helpful']);
    $check($g,$mon($r)['metric']==='ratings'&&$mon($r)['suggested']==='proof'&&$mon($r)['attention'],'Specific owner feedback guides the correction');
    $saved=$read('tasks')['monitor'];$saved['bench']=['task'=>[3,4]];
    $just=vp3_monitor_compare_v1($saved,['series'=>['task'=>[3,5]],'rows'=>[]],[]);
    $check($g,$just['delta']===-15&&!$just['attention'],'Small changes stay under observation');
    $saved['bench']=['task'=>[4,5]];
    $check($g,vp3_monitor_compare_v1($saved,['series'=>['task'=>[3,5]],'rows'=>[]],[])['attention'],'Twenty points with two misses qualifies');

    $g='dashboard';$l=$series($l,'0');$all=$overview();
    $check($g,$all['tasks']['monitor']['attention']&&$all['research']['monitor']['attention'],'Several specialists can need review at once');
    $check($g,$all['tasks']['monitor']['recent']===[3,5]&&$all['research']['monitor']['recent']===[1,3],'Independent comparisons by specialist');
    $check($g,!isset($all['tasks']['monitor']['token'])&&!isset($all['tasks']['monitor']['post'])&&!str_contains(json_encode($all),'Private monitoring'),'Summary omits private evidence and approval references');
    $check($g,isset($poll()['tasks'],$poll()['research']),'Private Chat refresh finds outstanding reviews');
    $check($g,$overview()===$all&&$open($l)===$l,'Reading twice makes no changes');
    $check($g,$blocked(fn()=>$step($l,'acknowledge',['token'=>'stale'])),'Stale acknowledgement refused');
    $quiet=$act($l,'acknowledge');
    $check($g,!$mon($quiet)['attention']&&!isset($poll()['tasks'])&&$quiet['current']==='proof','Keep watching clears only this alert');
    $pair('Different private request');$record($quiet,false,'update');
    $check($g,!$mon($open($quiet))['attention'],'Unrelated work cannot reissue a quiet alert');
    $l=$act($open($quiet),'revisit');
    $check($g,$mon($l)['attention'],'Restore a review by choice');
    $l=$series($act($l,'acknowledge'),'0');
    $check($g,$mon($l)['attention']&&$mon($l)['recent']===[2,5],'A new relevant outcome reopens the review');

    $g='alerts';
    $send=static fn()=>vp3_monitor_pending_v1($pdo,$owner,$policy);
    $posts=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE context_json LIKE '%specialist_review_v1%'")->fetchColumn();
    $chats=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();$before=$chats();
    $check($g,!$send()&&$posts()===0&&$mon($l)['can_notify'],'Main Feed notices require opt-in');
    $check($g,$blocked(fn()=>$step($l,'notify',['enabled'=>1])),'Require an explicit boolean choice');
    $l=$step($l,'notify',['enabled'=>true]);
    $pdo->exec('UPDATE agent_main_feeds_v1 SET conversation_id=12 WHERE owner_user_id=1');
    $check($g,!$send()&&!$mon($open($l))['can_notify'],'No notice to a different Main Feed');
    $pdo->exec('UPDATE agent_main_feeds_v1 SET conversation_id=11 WHERE owner_user_id=1');
    $check($g,!vp3_monitor_pending_v1($pdo,$owner,['revision'=>'stale']+$policy),'Changed agent binding prevents delivery');
    $check($g,vp3_learning_pending_v1($pdo,$owner,$policy)&&$posts()===1&&$chats()===$before,'Worker posts once to the existing private conversation');
    $l=$open($l);$id=$mon($l)['post'];
    $message=$pdo->query("SELECT message,context_json FROM chat_messages WHERE id=".(int)$id." AND conversation_id=11")->fetch(PDO::FETCH_ASSOC);
    $check($g,$id>0&&$poll()['tasks']['message_id']===$id,'The notice points to the matching review');
    $check($g,str_contains($message['message'],'Calendar bookings')&&str_contains($message['message'],'2/5')&&!str_contains(json_encode($message),'Private monitoring'),'Notice explains the drop without private text');
    $check($g,!$send()&&$posts()===1,'A worker retry cannot repeat a notice');
    $l=$series($l,'0');
    $check($g,!$send()&&$posts()===1&&$mon($l)['post']===0,'New results respect the daily limit and retire old links');
    $l=$step($l,'notify',['enabled'=>false]);
    $check($g,!$mon($l)['notify']&&!$send(),'Owner can stop notices');

    $g='repair';
    $check($g,$blocked(fn()=>$step($l,'correct',['token'=>'stale'])),'A correction requires current evidence');
    $p=$act($l,'correct');
    $check($g,$p['phase']==='preview'&&$p['effective']==='proof'&&$p['candidate']==='example','A preview leaves the saved approach active');
    $p=$series($p,'11111');
    $check($g,!$p['outcomes']['repair']['valid']&&$blocked(fn()=>$step($p,'start')),'Recovered results invalidate an old preview');
    $l=$series($step($p,'dismiss'),'000');$t=$step($act($l,'correct'),'start');
    $check($g,$t['outcomes']['repair']['target']===[3,3]&&$t['outcomes']['repair']['during']===[0,0],'The trial starts with a clear recovery target');
    $t=$series($t,'111','update');
    $check($g,!$t['comparison']['can_keep']&&$blocked(fn()=>$keep($t)),'Unrelated successes cannot repair a decline');
    $t=$rate($t,$help);
    $check($g,!$t['comparison']['can_keep']&&$blocked(fn()=>$keep($t)),'Positive ratings cannot override missing work results');
    $t=$series($t,'011');
    $check($g,!$t['outcomes']['repair']['reached']&&$blocked(fn()=>$keep($t)),'Partial recovery below the saved rate remains a trial');
    $t=$series($t,'111');
    $check($g,$t['outcomes']['repair']['reached']&&$t['comparison']['can_keep']&&$open($t)['current']==='proof','Reaching the goal still needs owner approval');
    $fixed=$keep($t);
    $check($g,$fixed['effective']==='example'&&$mon($fixed)['recent']===[0,0]&&$fixed['history'][0]['decision']==='kept','A confirmed repair starts the next monitoring cycle');
    $rt=$rate($step($act($r,'correct'),'start'),$help);
    $check($g,$rt['outcomes']['repair']['reached']&&$keep($rt)['current']==='proof','Rating-based repairs require fresh helpful replies');

    $g='privacy';
    $d=$step($gain('planning'),'share',['shared'=>true]);$other=$new('education');$observer=$new('curiosity');
    $offers=static fn()=>array_column($step($observer,'offers')['outcomes']['offers'],null,'kind');
    $offer=$offers()['planning'];
    $preview=$step($other,'borrow',['donor'=>'planning','token'=>$offer['token']]);
    $d=$series($d,'001');
    $check($g,!isset($offers()['planning'])&&!$overview()['planning']['shared'],'Stop offering a declining approach');
    $check($g,$blocked(fn()=>$step($preview,'start')),'Recheck the donor before starting an imported trial');
    $check($g,$blocked(fn()=>$step($d,'share',['shared'=>true])),'Cannot enable sharing while results are down');
    $d=$act($d,'acknowledge');
    $check($g,!isset($offers()['planning']),'Quieting an alert cannot bypass the sharing check');
    $d=$series($d,'11111');
    $check($g,isset($offers()['planning'])&&$mon($d)['level']==='steady','Recovered evidence restores an existing sharing choice');
    $setPlanning(false);
    $check($g,!isset($overview()['planning'])&&!isset($offers()['planning'])&&!isset($poll()['planning']),'A disabled specialist stays hidden');
    $setPlanning(true);
    $check($g,$learn('planning')['rebound']&&$mon($learn('planning'))===null,'Reactivation cannot revive prior monitoring');
    $paused=$step($step($fixed,'notify',['enabled'=>true]),'pause');$back=$step($paused,'resume');
    $check($g,$mon($paused)===null&&!$mon($back)['notify']&&!$overview()['tasks']['monitor']['attention'],'Pause clears notices until a new opt-in');
    $undo=$step($back,'undo');
    $check($g,$undo['effective']==='proof'&&$undo['outcomes']['repair']===null&&$mon($undo)['benchmark']===[3,3]
        &&$mon($undo)['recent']===[0,0]&&!$mon($undo)['notify'],'Undo restores the prior style and benchmark with a fresh window');
    $forgot=$step($undo,'forget');
    $check($g,$mon($forgot)===null&&!$forgot['history']&&!isset($read('tasks')['monitor']),'Forget removes the benchmark and all review decisions');
    $pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE setting_name='response_learning'");
    foreach($totals as $name=>$n)canvas_pipeline_check($n===10,'Ten monitor checks for '.$name);
    canvas_pipeline_check(count($totals)===6,'All monitoring sections covered');
    echo 'SPECIALIST_MONITOR=PASS '.json_encode($totals)."\n";
})();
