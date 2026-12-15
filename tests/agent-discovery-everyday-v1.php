<?php
declare(strict_types=1);

// The same private user, entitlement rules, settings and message tables as the
// directory suite. Save a real owner prompt before asking for a turn marker.
(static function()use($pdo,$owner,$learn,$step,$vote,$write,$full,$stored,$setPlanning){
    $scores=[];
    $check=static function(string $name,bool $ok,string $title)use(&$scores){
        canvas_pipeline_check($ok,'Everyday / '.$name.' / '.$title);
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
    $s='assignment';
    $examples=['tasks'=>'What is on my shopping list?','planning'=>'Check my calendar','research'=>'Find sources for this claim',
        'production'=>'Prepare a shot list','brainstorm'=>'Brainstorm new ways to visit','education'=>'Quiz me on fractions',
        'curiosity'=>'Ask me about my day','profile'=>'How can I improve my profile?','media'=>'Play Earth Girl',
        'gmail'=>'Check my inbox','github'=>'Review my pull request','coding'=>'Help debug this function',
        'app-suggestions'=>'Suggest an app for shopping','transcripts'=>'Summarize the transcript','video'=>'Trim this video',
        'image-generator'=>'Create an image of a train','annotation'=>'Annotate this page','canvas'=>'Open my canvas',
        'mission'=>'List my missions','connected-sites'=>'Check my connected sites','advertising'=>'Review our ad spend',
        'marketing'=>'Review our marketing strategy','hardware'=>'Review this bill of materials','commerce'=>'Check my orders',
        'eyes'=>'Read this screenshot','location'=>'Review my arrival alerts','operator'=>'List missed calls','development'=>'Improve my agent'];
    $matched=[];$named=[];
    foreach($examples as $kind=>$text){
        $matched[$kind]=vp3_everyday_route_v1($text)[0]??'';
        $named[$kind]=vp3_everyday_route_v1(vp3_specialist_catalog_v1()[$kind]['label'].', can you help?')[0]??'';
    }
    $check($s,array_values($matched)===array_keys($examples)&&count($matched)===28,'Recognize one ordinary request for every specialist');
    $check($s,array_values($named)===array_keys($examples),'Explicit specialist names work across the roster');
    $check($s,vp3_everyday_route_v1('Review my email and my calendar')===null,'Abstain on mixed topics');
    $check($s,vp3_everyday_route_v1('What about that?')===null,'Leave vague requests unassigned');
    $check($s,vp3_everyday_route_v1('Check email',$cal(true,128))===['planning','receipt'],'A verified operation outranks topic words');
    $check($s,vp3_everyday_route_v1('Check my calendar',['tool_receipt'=>['capability'=>'calendar.manage']])===null,'Incomplete tool data cannot assign a specialist');
    $check($s,vp3_everyday_route_v1('Check my calendar',['handled'=>true])===null,'Do not guess the owner of an unknown tool');
    $l=$fresh('tasks');
    $check($s,vp3_everyday_route_v1($l['prefix'].'Review my calendar')===null,'Leave guided requests on the original path');
    $x=$record('Show my shopping list');
    $check($s,isset($replies('tasks')[$x['id']])&&!isset($replies('planning')[$x['id']]),'Only the assigned specialist sees the linked reply');
    $check($s,$recent()[0]['reply']===$x['id']&&!str_contains(json_encode($recent()),'shopping'),'Recent controls use IDs without private prose');

    $s='preferences';
    $q='Which tasks are left?';$context=[['source'=>'sample','text'=>'Unmodified']];
    $cue=static fn($turn)=>vp3_everyday_context_v1($context,$turn);
    $check($s,$cue($x['turn'])===$context,'Standard replies receive no extra instruction');
    $preview=$step($l,'preview',['style'=>'next']);
    $check($s,$record($q)['turn']['style']==='standard','Preview alone does not change Chat');
    $trial=$step($preview,'start');
    $x=$record($q);$items=$cue($x['turn']);
    $check($s,$x['turn']['style']==='next'&&str_contains($items[0]['text'],$trial['styles']['next']['cue']),'An approved trial affects ordinary private Chat');
    $check($s,$items[0]['source']==='agent-context:reply-style'&&$items[1]===$context[0],'Only an internal fixed cue precedes existing context');
    $check($s,!str_contains(json_encode($items),$q)&&!str_contains(json_encode($items),$trial['stamp']),'Keep request text and permission stamps out of the cue');
    $check($s,$record('Research, what should I investigate?')['turn']['style']==='standard','Do not spread a trial to another role');
    $check($s,$record($q,[],[],12)['turn']===null,'A second conversation receives no preference');
    $check($s,$record($q,[],[],11,8)['turn']===null,'Another agent cannot inherit a preference');
    $repeat=static function($kind,$text,$votes)use($record,$vote,$learn){
        foreach($votes as $v){$record($text);$l=$vote($learn($kind),$v);}return $l;
    };
    $kept=$keep($repeat('tasks',$q,['helpful','helpful','helpful']));
    $check($s,$kept['current']==='next'&&$record($q)['turn']['style']==='next','Approval persists for later unprefixed requests');
    $check($s,$cue(['source'=>'receipt','style'=>'next','kind'=>'tasks'])===$context,'Never change an execution instruction or tool result');

    $s='corrections';
    $x=$record('Keep it short.');$l=$learn('tasks');$f=$l['feedback'];
    $check($s,$x['turn']['target']>0&&$f['reply']===$x['id']&&$f['change']==='short','Resolve an explicit correction against the last linked answer');
    $check($s,$l['effective']==='next'&&!isset($replies('tasks')[$x['id']]),'The correction proposes a trial without rating itself');
    $check($s,$blocked(fn()=>$step($l,'accept_feedback',['feedback'=>$f['reply']+1])),'Stale or fabricated correction IDs fail');
    $p=$step($l,'accept_feedback',['feedback'=>$f['reply']]);
    $check($s,$p['phase']==='preview'&&$p['candidate']==='short'&&$p['effective']==='next','Require explicit approval after a correction');
    $check($s,!$step($p,'dismiss')['feedback'],'A reviewed correction does not return on reload');
    $record('What about that?');
    $check($s,!$record('Give me an example')['turn'],'Do not attach a correction across unrelated messages');
    $check($s,!vp3_everyday_correction_v1('"Keep it short"')&&!vp3_everyday_correction_v1('Keep it short and delete the tasks'),'Reject quotes and compound commands');
    $x=$record('Stop giving me explanations when I ask you to play a song. Just play it.');
    $check($s,$x['turn']['kind']==='media'&&$x['turn']['change']==='short'&&str_contains($x['answer'],'Review'),'Recognize the direct play request preference');
    $check($s,!vp3_everyday_correction_v1('Just play it')&&vp3_everyday_correction_v1('Planning, show me the evidence.')===['planning','proof'],'Separate play commands from named feedback');
    $l=$learn('media');$ignored=$step($l,'skip_feedback',['feedback'=>$x['id']]);
    $check($s,!$ignored['feedback']&&$ignored['effective']==='standard','Skipping a suggestion keeps the existing approach');

    $s='results';$fresh('planning');$question='Schedule a meeting';
    $calendar=static function(string $pattern,int $base)use($record,$question,$cal,$learn){
        foreach(str_split($pattern) as $i=>$bit)$record($question,$cal($bit==='1',$bit==='1'?$base+$i:0));
        return $learn('planning');
    };
    $base=$calendar('100',58000);
    $check($s,$base['outcomes']['groups'][0]['before']===[1,3],'Count actual completed and failed calendar operations');
    $record($question,$cal(true,58000));$base=$learn('planning');
    $check($s,$base['outcomes']['duplicates']===1&&$base['outcomes']['groups'][0]['before']===[1,3],'Do not count the same action twice');
    $record('Planning, the calendar entry was created');
    $check($s,$learn('planning')['outcomes']['groups'][0]['before']===[1,3],'A statement of success is insufficient');
    $record('Check my calendar',['tool_receipt'=>vp3_tool_receipt_v1('calendar.read','list','read_complete')]);
    $check($s,count($learn('planning')['outcomes']['groups'])===1,'Exclude read-only results');
    $start($learn('planning'),'proof');$half=$calendar('11',58100);
    $check($s,!$half['comparison']['can_keep'],'Two verified results are insufficient');
    $won=$keep($calendar('1',58102));
    $check($s,$won['outcomes']['monitor']['benchmark']===[3,3],'Keep the approved result as a new benchmark');
    $slip=$calendar('001',58200);
    $check($s,$slip['outcomes']['monitor']['level']==='decline','Detect a subsequent decline from ordinary actions');
    $play=['source'=>'player','style'=>'short'];$song=['autoplay'=>['index'=>0],'items'=>[['available'=>true]]];
    $check($s,vp3_everyday_player_answer_v1('Long answer',$play,$song)==='Starting playback…','Short playback leaves native controls responsible for progress');
    $check($s,vp3_everyday_player_answer_v1('No matches',$play,[])==='No matches','Do not mask unavailable playback');
    $check($s,!$write($full,['action'=>'specialist_learning','operation'=>'playback','reply'=>1,'play'=>1,'play_action'=>str_repeat('a',32)])['confirmed'],'A browser playback claim alone cannot count');

    $s='memory';$kind='research';$question='Find sources for our decision';$l=$fresh($kind);
    $start($l,'proof');$bad=$repeat($kind,$question,['next','next']);
    $check($s,$bad['phase']==='review'&&!$bad['comparison']['can_keep'],'Two negative corrections end a weak trial');
    $l=$step($bad,'restore');
    $check($s,($l['avoid']['proof']??null)==='restored','Remember which approach failed');
    $again=$repeat($kind,$question,['proof','proof']);
    $check($s,!$again['recommendation'],'Do not repeat a failed recommendation');
    $check($s,vp3_everyday_suggestion_v1($stored('research')['body'],'proof')==='next','A correction can use an untried alternative');
    $check($s,empty($learn('education')['avoid']),'Avoidance stays specialist-specific');
    $retry=$start($again,'proof');
    $check($s,$retry['phase']==='trial','Allow a deliberate owner retry');
    $retry=$repeat($kind,$question,['helpful','helpful','helpful']);
    $success=$keep($retry);
    $check($s,empty($success['avoid']['proof']),'A proven improvement supersedes an earlier failed trial');
    $undo=$step($success,'undo');
    $check($s,($undo['avoid']['proof']??null)==='undo','Avoid automatically repeating an undone preference');
    $l=$step($start($undo,'short'),'restore');
    $check($s,!isset($l['avoid']['short']),'An untested trial is not a failed trial');
    $check($s,$fresh($kind)['avoid']===[],'Forget clears remembered setbacks');

    $s='control';
    $l=$learn('tasks');
    $check($s,$l['history'][0]['decision']==='dismissed'&&$l['history'][1]['decision']==='kept','Explain previous decisions and their order');
    $record($q);$r=$learn('tasks')['replies'][0];
    $check($s,$r['source']==='request'&&!isset($r['question']),'Expose the reason and a link without private content');
    $check($s,$blocked(fn()=>$step($l,'rate',['reply'=>$r['reply'],'hash'=>$r['hash'],'choice'=>'helpful','kind_override'=>'media']),422),'Reject client attempts to change attribution');
    $pdo->prepare("UPDATE chat_messages SET message='Edited' WHERE id=?")->execute([$r['reply']-1]);
    $check($s,!isset($replies('tasks')[$r['reply']]),'An edited request loses its old attribution');
    $pause=$step($learn('tasks'),'pause');
    $check($s,$record($q)['turn']===null&&$pause['replies']===[],'Pause stops collection and application');
    $undo=$step($step($pause,'resume'),'undo');
    $check($s,$undo['current']==='standard'&&$record($q)['turn']['style']==='standard','Undo restores ordinary Chat behavior');
    $forged=$record($q,[],['participant_id'=>3]);$skip=$record($q,[],['skip_brain_archive'=>true]);
    $check($s,!isset($replies('tasks')[$forged['id']])&&!isset($replies('tasks')[$skip['id']]),'Exclude participants and protected messages');
    $partial=$record($q,[],['stream_partial'=>true]);
    $check($s,!isset($replies('tasks')[$partial['id']]),'Do not learn from an interrupted voice response');
    $setPlanning(false);
    $check($s,$record('Check my calendar')['turn']===null&&$blocked(fn()=>$learn('planning'),403),'Recheck specialist permissions on every turn');
    $setPlanning(true);
    $forgot=$fresh('tasks');
    $check($s,!$forgot['replies']&&!$forgot['history']&&!$forgot['feedback'],'Forget prevents older ordinary Chat turns from returning');
    $pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE setting_name='response_learning'");
    foreach($scores as $key=>$score)canvas_pipeline_check($score===10,'Ten everyday checks for '.$key);
    canvas_pipeline_check(count($scores)===6,'Six everyday sections');
    echo 'SPECIALIST_EVERYDAY=PASS '.json_encode($scores)."\n";
})();
