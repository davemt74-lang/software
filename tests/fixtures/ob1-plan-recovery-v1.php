<?php
declare(strict_types=1);

// Real assessment scheduling, transport boundary, leases, commits and reads.
// Run these scenarios in their own scope in the existing SQLite worker fixture.
(function()use($pdo,$user,$queueMixedAssessment,$sourceClaim,$insertActivity,$activityRef,$calendarRef,$prepareCount,$policy):void{
    $pdo->exec('DELETE FROM notifications WHERE id>1');
    $job=static fn(string $ref,array $more=[])=>['tool'=>'work.prepare_private','primary'=>$ref,
        'refs'=>[$ref,...$more],'focus'=>'PRIVATE_MIXED_PLAN','report'=>false];
    $idea=static fn(string $ref,array $more=[])=>['tool'=>'work.prepare_private','primary'=>$ref,
        'refs'=>[$ref,...$more],'objective'=>'PRIVATE_MIXED_PLAN','rationale'=>'PRIVATE_MIXED_REASON'];
    $execute=static function(int $id,callable $model)use($pdo,$user,$sourceClaim):array{
        $result=vp3_initiative_execute_v1($pdo,$user,$sourceClaim($id),$model);
        $row=$pdo->query("SELECT r.goal,r.status,a.result_json,c.result_json AS receipt FROM agent_workflow_runs r
            JOIN agent_workflow_actions a ON a.run_id=r.id JOIN agent_workflow_receipts c ON c.action_id=a.id
            WHERE r.id=".$id)->fetch();
        runtime_check($row['result_json']===$row['receipt'],'OB1 action and persisted receipt agree for run '.$id);
        return [$result,json_decode($row['goal'],true,32,JSON_THROW_ON_ERROR),json_decode($row['receipt'],true,32,JSON_THROW_ON_ERROR)];
    };
    // Replay repeated, pre-request read receipts using an actual worker and database.
    $pdo->exec("CREATE TEMP TRIGGER ob1_drawer_read AFTER UPDATE OF progress_message ON agent_workflow_runs
        WHEN NEW.progress_message='Assessing priorities across specialists.'
        BEGIN UPDATE notifications SET is_read=1 WHERE id=1; END");
    for($i=0;$i<8;$i++){
        $pdo->exec("UPDATE notifications SET is_read=0 WHERE id=1");
        $id=$queueMixedAssessment('Review feed notice '.$i,$activityRef);
        $calls=0;
        [$done,,$proof]=$execute($id,static function()use(&$calls){++$calls;return '{"jobs":[]}';});
        runtime_check($done['ok']&&$calls===1&&!isset($proof['ob1_rebuilt'])
            &&(int)$pdo->query('SELECT is_read FROM notifications WHERE id=1')->fetchColumn()===1,
            'a passive feed read leaves the original assessment fresh without a rebuild');
    }
    $pdo->exec('DROP TRIGGER ob1_drawer_read; UPDATE notifications SET is_read=0 WHERE id=1');
    $mixed=$queueMixedAssessment('Review the event after an activity change',$activityRef);
    $calls=0;$before=$prepareCount();
    [$result,$goal,$proof]=$execute($mixed,static function($request)use(&$calls,$calendarRef,$activityRef,$job,$idea,$insertActivity){
        $calls++;
        runtime_check(count(json_decode($request,true)['evidence'])===2,'both independent inputs were current at dispatch');
        for($i=2;$i<=33;$i++)$insertActivity->execute([$i,'Replacement outside scope',gmdate('Y-m-d H:i:s',time()-10)]);
        return json_encode(['jobs'=>[$job($calendarRef),$job($activityRef)],'opportunities'=>[$idea($calendarRef),$idea($activityRef)]]);
    });
    runtime_check($result['ok']&&$calls===1&&$prepareCount()===$before+1,'one model call saves the unaffected job without replay');
    runtime_check(array_keys($goal['sources'])===[$calendarRef]&&array_keys($goal['canonical_sources'])===[$calendarRef]
        &&!isset($goal['capability_sources'][$activityRef]),'narrowed assessment retains only current source bindings');
    runtime_check((int)$proof['jobs']===1&&(int)$proof['ob1_jobs_held']===1&&(int)$proof['ob1_ideas_held']===1,
        'receipt distinguishes queued jobs from withheld jobs and ideas');
    $child=(int)$proof['ob1_assignment_run_ids'][0];
    $work=json_decode(agent_workflow_row_v1400($pdo,1,$child)['goal'],true);
    runtime_check($work['sources']===$goal['sources']&&$work['ob1_assessment_run_id']===$mixed
        &&!str_contains(json_encode([$proof,$work]),'PRIVATE_MIXED'),'verified child cannot quote the discarded source through model text');
    $ideas=vp3_initiative_opportunities_v1($pdo,$user,0);
    runtime_check(count($ideas)===1&&$ideas[0]['state']==='queued'&&$ideas[0]['run_id']===$mixed,
        'only the verified idea survives the strict read path');
    $last=vp3_initiative_worker_health_v1($pdo,$user,0,42)['last_assessment'];
    $change=$last['input_changes'][0]??[];
    runtime_check($last['run_id']===$mixed&&$change['changed_source']==='activity_situations'
        &&$change['detail']==='outside_window'&&$change['change_checkpoint']==='before_save'
        &&preg_match('/^[a-f0-9]{10}$/D',$change['input_code'])&&!str_contains(json_encode($last),'PRIVATE_'),
        'verified success shows the displaced activity code, cause and checkpoint without personal content');
    $pdo->exec('DELETE FROM notifications WHERE id>1');
    $mixed=$queueMixedAssessment('Joint sources cannot be trimmed',$activityRef);
    $before=$prepareCount();
    [$result,$goal,$proof]=$execute($mixed,static function()use($calendarRef,$activityRef,$job,$idea){
        $GLOBALS['runtimeCalendarTitle']='PRIVATE_REVISED_SOURCE';
        return json_encode(['jobs'=>[$job($activityRef,[$calendarRef])],'opportunities'=>[$idea($activityRef,[$calendarRef])]]);
    });
    runtime_check(!$result['ok']&&$result['reason']==='assessment_sources_changed'&&$prepareCount()===$before
        &&count($goal['sources'])===2,'when a supporting source changes the entire dependent row is withheld');
    $detail=vp3_initiative_worker_health_v1($pdo,$user,0,42)['failure_detail'];
    $event=$detail['input_changes'][0]??[];
    runtime_check(($event['detail']??null)==='title'&&$event['changed_source']==='calendar'
        &&!str_contains(json_encode($detail),'PRIVATE_'),'exact changed field on a full rejection is private and receipt-backed');
    $mixed=$queueMixedAssessment('Source changes before dispatch',$activityRef);
    $GLOBALS['runtimeCalendarTitle']='PRIVATE_NEW_CALENDAR';
    $calls=0;
    [$result,$goal,$proof]=$execute($mixed,static function($request)use(&$calls,$activityRef,$job){
        ++$calls;
        runtime_check(!str_contains($request,'PRIVATE_NEW_CALENDAR')&&array_column(json_decode($request,true)['evidence'],'ref')===[$activityRef],
            'only the original still-current input reaches the model');
        return json_encode(['jobs'=>[$job($activityRef)]]);
    });
    $pre=Vp3Ob1PlanChangesV1::diagnostics($proof)['input_changes'][0]??[];
    runtime_check($result['ok']&&$calls===1&&$pre['input_code']===$event['input_code']&&$pre['change_checkpoint']==='collecting',
        'same source code identifies repeat changes before and after inference');
    $mixed=$queueMixedAssessment('No unchanged source remains',$activityRef);
    $GLOBALS['runtimeCalendarTitle']='New title outside the review';
    for($i=2;$i<=33;$i++)$insertActivity->execute([$i,'Outside the feed',gmdate('Y-m-d H:i:s',time()-10)]);
    $calls=0;
    [$result,$goal,$proof]=$execute($mixed,static function()use(&$calls){++$calls;return '{"jobs":[]}';});
    runtime_check(!$result['ok']&&$calls===0&&(int)$proof['ob1_change_count']===2,'all stale inputs stop before any model request');
    $pdo->exec('DELETE FROM notifications WHERE id>1');
    $mixed=$queueMixedAssessment('Temporary loss of access during inference',$activityRef);
    $before=$prepareCount();
    [$result]=$execute($mixed,static function()use($job,$activityRef){
        $GLOBALS['runtimeCalendarUnavailable']=true;return json_encode(['jobs'=>[$job($activityRef)]]);
    });
    unset($GLOBALS['runtimeCalendarUnavailable']);
    runtime_check(!$result['ok']&&$result['reason']==='source_unavailable'&&$prepareCount()===$before,
        'an outage is never accepted as an unrelated update');
    // Reproduce the "Recent activity / Updated / Before the AI request"
    // timing. The committed progress heartbeat updates a real SQLite record
    // after prompt assembly, immediately before the transport guard.
    $pdo->exec("CREATE TEMP TRIGGER ob1_change_at_dispatch AFTER UPDATE OF progress_message ON agent_workflow_runs
        WHEN NEW.progress_message='Assessing priorities across specialists.'
        BEGIN UPDATE notifications SET title='Current activity '||NEW.id WHERE id=1; END");
    $requests=0;$codes=[];
    for($example=1;$example<=8;$example++){
        $id=$queueMixedAssessment('Replay '.$example,$activityRef);
        $original=json_decode(agent_workflow_row_v1400($pdo,1,$id)['goal'],true);
        [$result,$goal,$proof]=$execute($id,static function($prompt)use(&$requests,$id,$activityRef){
            ++$requests;
            $input=array_column(json_decode($prompt,true)['evidence'],null,'ref');
            runtime_check($input[$activityRef]['title']==='Current activity '.$id,'only the refreshed version reaches transport');
            return '{"jobs":[]}';
        });
        $audit=Vp3Ob1PlanChangesV1::diagnostics($proof);
        $event=$audit['input_changes'][0]??[];
        runtime_check($result['ok']&&($audit['ob1_rebuilt']??0)===1&&$event['changed_source']==='activity_situations'
            &&$event['change_kind']==='revised'&&$event['change_checkpoint']==='before_request'&&$event['channel']==='notifications'
            &&$goal['sources'][$activityRef]!==$original['sources'][$activityRef]
            &&$goal['sources'][$activityRef]===$goal['canonical_sources'][$activityRef]
            &&$goal['sources'][$calendarRef]===$original['sources'][$calendarRef],
            'preflight update retains the same run, policy and independent Calendar source');
        $codes[]=$event['input_code'];
    }
    runtime_check($requests===8&&count(array_unique($codes))===1,'eight preflight changes yield one request per run and a stable input code');
    $pdo->exec('DROP TRIGGER ob1_change_at_dispatch');
    $pdo->exec("CREATE TEMP TRIGGER ob1_continuous_changes AFTER UPDATE OF progress_message ON agent_workflow_runs
        WHEN NEW.progress_message='Assessing priorities across specialists.'
        BEGIN UPDATE notifications SET title=title||'!' WHERE id=1; END");
    $id=$queueMixedAssessment('Continually changing source',$activityRef);
    $requests=0;
    [$result,$goal,$proof]=$execute($id,static function()use(&$requests){++$requests;return '{"jobs":[]}';});
    runtime_check(!$result['ok']&&$result['reason']==='assessment_sources_changed'&&$requests===0
        &&($proof['change_checkpoint']??null)==='before_request'&&(int)$proof['ob1_rebuilt']===1,
        'a second update during rebuild ends safely before any request, with no loop');
    $pdo->exec('DROP TRIGGER ob1_continuous_changes');
    $id=$queueMixedAssessment('Changed before attempted output repair',$activityRef);
    $requests=0;
    [$result]=$execute($id,static function()use(&$requests,$pdo){
        ++$requests;
        $pdo->exec("UPDATE notifications SET title='Changed during output repair' WHERE id=1");
        return '{"jobs":[{"tool":"work.prepare_private","primary":"missing","refs":["missing"],"focus":"Review","report":false}]}';
    });
    runtime_check(!$result['ok']&&$result['reason']==='assessment_sources_changed'&&$requests===1,
        'a changed item after the first model response cannot trigger another paid request');
    $rows=['cal'=>['kind'=>'calendar','title'=>'Meeting'],'report'=>['specialist'=>'brainstorm','kind'=>'specialist_finding']];
    $payload=['sources'=>['cal'=>'a','report'=>'b']];
    $changes=new Vp3Ob1PlanChangesV1($policy['revision'],$payload['sources']);
    $changes->stage='before_save';
    $changes->report('brainstorm','superseded','237');
    $jobs=[$job('cal'),$job('report')];$ideas=[$idea('report')];$finding=['text'=>'PRIVATE_FINDING'];
    $changes->reconcile($payload,$rows,$jobs,$ideas,$finding);
    runtime_check(array_column($jobs,'primary')===['cal']&&!$ideas&&!$finding&&$changes->receipt()['ob1_finding_held']===1,
        'a replaced Brainstorm report holds its own work and the combined finding without blocking Planning');
    runtime_check(!Vp3Ob1PlanChangesV1::diagnostics(['ob1_changes'=>'[["calendar","revised","before_save","cdf1234500","PRIVATE_BODY","notifications"]]']),
        'malformed diagnostic evidence cannot enter a report');
})();
