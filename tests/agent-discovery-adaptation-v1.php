<?php
declare(strict_types=1);

// The same private user, entitlement rules, settings and message tables as the
// directory suite. Save a real owner prompt before asking for a turn marker.
(static function()use($pdo,$owner,$learn,$step,$vote,$write,$full,$stored,$setPlanning){
    $scores=[];
    $check=static function(string $name,bool $ok,string $title)use(&$scores){
        canvas_pipeline_check($ok,'Adaptation / '.$name.' / '.$title);
        $scores[$name]=($scores[$name]??0)+1;
    };
    $blocked=static function(callable $action,int $status=409){
        try{$action();return false;}catch(Throwable $e){if($e->getCode()!==$status)throw $e;return true;}
    };
    $principal=vp3_initiative_principal_v1($pdo,$owner,7);
    $record=static function(string $text,array $tool=[],array $extra=[],int $cid=11,int $aid=7)use($pdo,$owner,$principal){
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(?,1,'user',?,CURRENT_TIMESTAMP)")
            ->execute([$cid,$text]);
        $id=(int)$pdo->lastInsertId();
        $turn=vp3_everyday_turn_v1($pdo,$owner,$principal,$aid,$cid,$id,$text,$tool);
        $ctx=$extra+['chat_user_message_id'=>$id,'tool_receipt'=>$tool['tool_receipt']??null];
        if($turn)$ctx['everyday_learning_v1']=$turn;
        $reply=isset($turn['change'])?vp3_everyday_ack_v1($turn):'Test reply';
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")
            ->execute([$cid,$reply,json_encode($ctx,JSON_THROW_ON_ERROR)]);
        return ['id'=>(int)$pdo->lastInsertId(),'mid'=>$id,'turn'=>$turn,'answer'=>$reply];
    };
    $fresh=static fn($id)=>$step($learn($id),'forget');
    $start=static fn($l,$style)=>$step($step($l,'preview',['style'=>$style]),'start');
    $keep=static fn($l)=>$step($l,'keep',['outcome_revision'=>$l['outcomes']['revision']]);
    $recent=static fn()=>$write($full,['action'=>'specialist_learning','operation'=>'recent'])['recent'];
    $replies=static fn($id)=>array_column($learn($id)['replies'],null,'reply');
    $cal=static fn($ok,$id=0)=>['handled'=>true,'tool_receipt'=>vp3_tool_receipt_v1('calendar.manage','create',
        $ok?'completed':'failed',$ok?'':'execution_failed',$id,1)];
    $read=static fn($kind,$focus)=>$write($full,['action'=>'specialist_learning','kind'=>$kind,'operation'=>'open','focus'=>$focus])['learning'];
    $act=static fn($l,$op,$data=[])=>$step($l,$op,['focus'=>$l['focus']]+$data);
    $try=static fn($l,$style)=>$act($act($l,'preview',['style'=>$style]),'start');
    $mark=static function($l,$choice)use($act){
        $reply=$l['replies'][0];
        return $act($l,'rate',['reply'=>$reply['reply'],'hash'=>$reply['hash'],'choice'=>$choice]);
    };
    $scope=static fn($focus)=>$read('media',$focus);
    $s='tasks';
    $all=vp3_specialist_catalog_v1();
    $check($s,count($all)===28&&!array_filter(array_keys($all),static fn($k)=>count(vp3_adapt_activities_v1($k))<2),'Every specialist has named task choices');
    $examples=[
        'media'=>['Play Earth Girl','Recommend similar songs','Review this mix'],
        'tasks'=>['Create a task','Show my lists','Remind me tomorrow'],
        'planning'=>['Book a meeting','Show my agenda'],
        'research'=>['Verify this claim','Compare these materials'],
        'brainstorm'=>['Give me ideas','Test feasibility'],
        'education'=>['Quiz me on dates','Teach me the alphabet'],
        'curiosity'=>['Explore local history','Ask me about sports'],
        'operator'=>['Which calls need a callback','Summarize my voicemail'],
        'gmail'=>['Read my inbox','Draft an email'],
        'github'=>['Review my changes','Which checks failed'],
        'coding'=>['Debug the payment logic','Write a loop'],
        'production'=>['Which shots are ready','Outline the schedule'],
        'profile'=>['How is my bio','Answer a visitor question'],
        'app-suggestions'=>['Give me app ideas','Evaluate this project'],
        'transcripts'=>['Summarize this transcript','What decisions came out of the meeting'],
        'video'=>['Trim this video','Export at 1080p'],
        'image-generator'=>['Generate an image of a lake','Remove the blue lines'],
        'annotation'=>['Highlight the first line','What is the meaning of this text'],
        'canvas'=>['Build me a dashboard','Update my page'],
        'mission'=>['Plan project stages','Check our progress'],
        'connected-sites'=>['Link my blog','Review the changes'],
        'advertising'=>['Plan the budget','Show creative concepts'],
        'marketing'=>['Define the target audience','Improve my messaging'],
        'hardware'=>['What components are needed', 'Test the new board'],
        'commerce'=>['Review my orders','Review the catalog'],
        'eyes'=>['What is on my screen','Check the camera'],
        'location'=>['Create an arrival alert','Share my position'],
        'development'=>['Diagnose the issue','Propose changes'],
    ];
    foreach($all as $kind=>$specialist){
        $keys=array_keys(vp3_adapt_activities_v1($kind));
        $actual=array_map(static fn($text)=>vp3_adapt_task_v1($kind,$kind.', '.$text),$examples[$kind]??[]);
        canvas_pipeline_check($keys===$actual,'Named request for each type of work in '.$kind);
    }
    foreach(['brainstorm','app-suggestions'] as $role){
        foreach([$role,$all[$role]['label']] as $address){
            canvas_pipeline_check(vp3_adapt_task_v1($role,$address.', test feasibility')==='test'
                &&vp3_adapt_task_v1($role,'@'.$address.': evaluate this idea')==='test'
                &&vp3_adapt_task_v1($role,'Ask '.$address.', suggest ideas and test one')==='',
                'Address is separate from the task for '.$address);
        }
    }
    $l=$fresh('media');
    $check($s,count($l['activities'])===3&&$scope('play')['stamp']!==$scope('mix')['stamp'],'Media separates play, discovery and mixing');
    $check($s,$blocked(fn()=>$read('media','book'),422)&&$blocked(fn()=>$step($scope('play'),'pause',['focus'=>'mix'])),'Reject forged and crossed task scopes');
    $t=$try($scope('play'),'short');
    $check($s,$record('Play Earth Girl')['turn']['style']==='short','Playback uses the short trial');
    $check($s,$record('Can you review my mix?')['turn']['style']==='standard','A playback trial leaves mix advice alone');
    $check($s,$record('Media, suggest music for a drive')['turn']['style']==='standard','Discovery inherits the default');
    $check($s,$record('Media, play and review my mix')['turn']['activity']==='','An ambiguous request uses the default');
    $m=$try($scope('mix'),'example');
    $a=$record('Media, review my mix');
    $check($s,str_contains(vp3_everyday_context_v1([],$a['turn'])[0]['text'],'equal volume')&&$scope('play')['effective']==='short','Mix and playback trials can run independently');
    $check($s,$blocked(fn()=>$act($t,'restore'))&&$blocked(fn()=>$act($m,'offers'),422),'Task trials share a revision and stay private');
    $step($learn('media'),'pause');$off=$record('Play Earth Girl');$step($learn('media'),'resume');
    $check($s,!$off['turn']&&$scope('play')['phase']==='learning'&&!$scope('mix')['candidate'],'Specialist pause stops both trials and requires a fresh start');

    $s='language';
    $say=static fn($q)=>vp3_everyday_correction_v1($q);
    $check($s,$say('Could you please make that a bit shorter?')===[null,'short'],'Polite phrasing and degree');
    $check($s,$say('Research, I’d prefer to see more evidence.')===['research','proof'],'Contraction with named specialist');
    $check($s,$say('Give me one practical next step, please.')===[null,'next'],'One actionable step');
    $check($s,$say('Would you show me a real-world example?')===[null,'example'],'Worked example in question form');
    $check($s,$say('When I ask you to play a song, please skip the explanation and just play it.')===['media','short','play'],'Explicit playback context before a change');
    $check($s,$say('Please show me an example for mix reviews.')===['media','example','mix']
        &&$say('When I ask about my mix, please go deeper.')===['media','detail','mix'],'Task before or after a request for detailed advice');
    $check($s,!$say('Just play it')&&!$say('What should I do next?')&&!$say('Where did that come from?'),'Commands and ordinary questions remain requests');
    $check($s,!$say('She said “be brief”')&&!$say("Don't be brief")&&!$say('Keep it short and delete my tasks')&&!$say("Please\nbe brief"),'Reject quotes, negations, compound requests and copied text');
    $fresh('media');$q=$record('For song requests, please be more concise.');$l=$scope('play');
    $check($s,$l['feedback']['reply']===$q['id']&&$recent()[0]['focus']==='play'&&$blocked(fn()=>$step($learn('media'),'accept_feedback',['feedback'=>$q['id']])),'Explicit context cannot silently become a global preference');
    $p=$act($l,'accept_feedback',['feedback'=>$q['id']]);
    $check($s,$p['phase']==='preview'&&$p['effective']==='standard'&&!$scope('mix')['feedback'],'The change waits for approval in its own task');

    $s='behavior';
    $fresh('planning');
    $record('Schedule a meeting',$cal(false));$record('Schedule a meeting',$cal(false));$record('Schedule a meeting',$cal(true,71001));
    $l=$learn('planning');
    $check($s,$l['signals']['retries']===2&&$l['idea']['style']==='example','Repeated requests after failed attempts');
    $check($s,$l['signals']['completed']===1,'Only a verified completion counts');
    $record('Schedule a meeting',$cal(true,71001));$l=$learn('planning');
    $check($s,$l['signals']['retries']===2&&$l['signals']['completed']===1,'Replayed successful receipt adds no retry or win');
    $fresh('education');
    $one=$record('Teach me about stars');$correction=$record('Could you be more concise?');
    $l=$learn('education');
    $check($s,$l['signals']['corrections']===1&&!$l['idea'],'One correction is not a pattern');
    $l=$vote($l,'short');
    $check($s,$l['signals']['corrections']===1,'A rating and correction on the same reply count once');
    $two=$record('Teach me about planets');$record('Please give me shorter replies.');
    $l=$learn('education');
    $check($s,$l['signals']['corrections']===2&&$l['idea']['style']==='short','Two independent corrections become a suggestion');
    $pdo->exec('DELETE FROM chat_messages WHERE id='.$two['mid']);
    $check($s,$learn('education')['signals']['corrections']===1,'Deleting a source withdraws its correction');
    $fresh('education');$record('Teach me about minerals');
    $check($s,$learn('education')['signals']['unused']===0,'Silence never means abandonment');
    $vote($learn('education'),'unused');$record('Teach me about rocks');$l=$vote($learn('education'),'unused');
    $check($s,$l['signals']['unused']===2&&$l['idea']['style']==='next','Explicitly unused suggestions invite a next step');
    $r=$l['replies'][0];$l=$step($l,'remove',['hash'=>$r['hash'],'reply'=>$r['reply']]);
    $check($s,$l['signals']['unused']===1&&!$l['idea'],'Withdrawing an unused rating removes the pattern');

    $s='scoring';
    $evaluate=static function($prior,$new,$a,$b,$extra=[]) {
        $before=['series'=>['playback'=>$prior]+($extra[0]??[]),'pending'=>0,'clarifications'=>0];
        $after=['series'=>['playback'=>$new]+($extra[1]??[]),'pending'=>0,'clarifications'=>0];
        $buckets=static fn($r)=>array_map(static fn($i)=>['choice'=>$i<$r[0]?'helpful':'short'],array_keys(array_fill(0,$r[1],0)));
        $decision=vp3_response_comparison_v1(['ratings'=>$buckets($a),'test'=>['ratings'=>$buckets($b)]]);
        return vp3_outcome_evaluate_v1($before,$after,$decision,'short',true);
    };
    $tie=[3,3];$low=[1,3];$none=[0,0];
    $check($s,$evaluate($tie,$tie,$low,$tie)['can_keep'],'3/3 to 3/3 permits a measured ratings improvement');
    $check($s,!$evaluate($tie,$tie,$none,$none)['can_keep'],'Perfect action rates alone cannot prove improvement');
    $check($s,!$evaluate($tie,$tie,$tie,$tie)['can_keep'],'All ties are neutral');
    $check($s,$evaluate($tie,[2,3],$low,$tie)['veto'],'Any measured completion drop blocks a ratings win');
    $check($s,$evaluate($low,$tie,$none,$none)['can_keep'],'Measured action improvement can stand alone');
    $check($s,!$evaluate($low,$tie,$tie,[2,3])['can_keep'],'Worse ratings veto an action improvement');
    $check($s,!$evaluate($low,$low,$low,$tie)['can_keep'],'Low completion rates never qualify on a tie');
    $check($s,!$evaluate([0,2],[2,2],$none,$none)['can_keep'],'Insufficient comparable evidence');
    $check($s,$evaluate($tie,$tie,$tie,$tie,[['task'=>$low],['task'=>$tie]])['can_keep'],'A neutral operation cannot cancel a real win elsewhere');
    $check($s,!$evaluate($low,$tie,$low,$tie,[['task'=>$tie],['task'=>[2,3]]])['can_keep'],'A gain cannot hide a different operation’s decline');

    // Exercise the actual Keep decision and the saved completion benchmark as well as the pure comparisons.
    $fresh('planning');
    foreach(['short','helpful','short'] as $index=>$choice){
        $record('Schedule a meeting '.$index,$cal(true,72000+$index));$vote($learn('planning'),$choice);
    }
    $start($learn('planning'),'short');
    for($i=0;$i<3;$i++){
        $record('Schedule a follow-up '.$i,$cal(true,73000+$i));$l=$vote($learn('planning'),'helpful');
    }
    $held=$keep($l);
    canvas_pipeline_check($held['current']==='short'&&$l['comparison']['delta']===67
        &&$stored('planning')['body']['monitor']['bench']['calendar.manage:create']===[3,3],'3/3 tie survives explicit Keep with a completion benchmark');

    $s='suggestions';
    $fresh('media');$act($scope('mix'),'forget');
    foreach(['one','two'] as $what){
        $record('Media, review my mix '.$what);
        $record('Would you give me one concrete example?');
    }
    $l=$scope('mix');$idea=$l['idea'];
    $check($s,$idea['style']==='example'&&str_contains($idea['cue'],'mix adjustment'),'A repeated mix problem generates a specific, editable change');
    $check($s,!$scope('play')['idea']&&!$learn('media')['idea'],'Private task evidence stays in its own scope');
    $check($s,!str_contains(json_encode($l),'review my mix')&&!str_contains(json_encode($stored('media')),'concrete example'),'No raw owner language in settings or proposals');
    $check($s,$blocked(fn()=>$act($l,'preview_idea',['token'=>str_repeat('e',64)])),'Reject fabricated proposals');
    $check($s,$blocked(fn()=>$act($l,'preview_idea',['token'=>$idea['token'],'style'=>'arbitrary']),422),'Edits must use safe instructions');
    $quiet=$act($l,'skip_idea',['token'=>$idea['token']]);
    $check($s,!$quiet['idea']&&!$scope('mix')['idea']&&$quiet['current']==='standard','Dismissal survives reopening without changing the active style');
    $record('Media, review this mix again');$record('Show me a worked example');
    $l=$scope('mix');
    $check($s,$l['idea']['token']!==$idea['token']&&$blocked(fn()=>$act($l,'preview_idea',['token'=>$idea['token']])),'New evidence can justify a fresh idea and invalidates the old decision');
    $preview=$act($l,'preview_idea',['token'=>$l['idea']['token'],'style'=>'proof']);
    $check($s,$preview['candidate']==='proof'&&$preview['phase']==='preview'&&$preview['effective']==='standard','Editing changes only the preview');
    $test=$act($preview,'start');
    $check($s,$test['effective']==='proof'&&$test['current']==='standard'&&$test['remaining']<=604800,'Explicit start is temporary');
    $check($s,$blocked(fn()=>$act($test,'keep'))&&$act($test,'restore')['effective']==='standard','No adoption without evidence and an owner decision');

    $s='recovery';
    $fresh('media');$t=$try($scope('mix'),'proof');
    $record('Media, review my mix');$record('Please give me a worked example');
    $check($s,$scope('mix')['phase']==='trial','One correction alone keeps the trial running');
    $record('Media, review my second mix');$record('Please give me a worked example');
    $l=$scope('mix');
    $check($s,$l['phase']==='review'&&$l['effective']==='standard'&&$l['recovered']==='corrections','Repeated corrections automatically restore the prior style');
    $check($s,$l['idea']['style']==='example'&&!$l['comparison']['can_keep']&&$blocked(fn()=>$act($l,'keep')),'Offer the owner’s alternative and block a failed trial');
    $check($s,empty($stored('media')['body']['activities']['mix']['recovered']),'Review is read-only');
    $restored=$record('Media, review the new mix');
    $check($s,$restored['turn']['style']==='standard'&&$stored('media')['body']['activities']['mix']['recovered']==='corrections','Next request latches recovery before applying guidance');
    $l=$scope('mix');$p=$act($l,'preview_idea',['token'=>$l['idea']['token']]);
    $check($s,$p['phase']==='preview'&&isset($p['avoid']['proof'])&&$p['current']==='standard','The failed approach remains excluded when revising');
    $act($p,'start');
    foreach([1,2,3] as $i){
        $record('Media, review my mix '.$i);$l=$mark($scope('mix'),'helpful');
    }
    $kept=$act($l,'keep');
    $check($s,$l['current']==='standard'&&$kept['current']==='example'&&$scope('play')['effective']==='standard','Only the approved task keeps the successful alternative');
    $check($s,$act($kept,'undo')['effective']==='standard','Undo restores the inherited approach');
    $fresh('planning');$start($learn('planning'),'proof');
    $record('Schedule a meeting',$cal(false));$record('Schedule another meeting',$cal(false));
    $l=$learn('planning');
    $check($s,$l['recovered']==='failures'&&$l['idea']['style']!=='proof','Repeated failed operations stop the trial without any ratings');
    $fresh('education');$start($learn('education'),'short');
    foreach([1,2] as $i){$record('Teach me about topic '.$i);$l=$vote($learn('education'),'unused');}
    $check($s,$l['recovered']==='ratings'&&$l['effective']==='standard'&&$l['idea']!==null,'Unhelpful ratings restore and propose another approach');
    $fresh('planning');
    for($i=0;$i<3;$i++)$record('Book event '.$i,$cal(true,74000+$i));
    $start($learn('planning'),'detail');
    $record('Book event one',$cal(false));$record('Book event two',$cal(true,75001));$record('Book event three',$cal(false));
    canvas_pipeline_check($learn('planning')['recovered']==='decline','Two separated misses also stop a trial when the comparable rate drops');
    $pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE setting_name='response_learning'");
    foreach($scores as $key=>$score)canvas_pipeline_check($score===10,'Ten adaptation checks for '.$key);
    canvas_pipeline_check(count($scores)===6,'Six adaptation sections');
    echo 'SPECIALIST_ADAPTATION=PASS '.json_encode($scores)."\n";
})();
