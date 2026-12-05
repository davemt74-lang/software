<?php
declare(strict_types=1);

(static function() use($pdo,$authority,$queue):void {
    $id=static fn()=>bin2hex(random_bytes(16));
    $pid=$id();$story=$id();$node=$id();
    $owner=static fn(string $action,array $in)=>vp3_production_owner_v1($pdo,1,$action,$in,$authority);
    $owner('production_save',['id'=>$pid,'operation_id'=>$id(),'expected_revision'=>0,'title'=>'Field shoot','brief'=>'Film the street. Interview the owner.','project_id'=>0]);
    $act=static fn(int $who,string $a,array $in=[])=>vp3_desk_call_v1($pdo,$who,$a,['production_id'=>$pid]+$in,$authority);
    $act(1,'member_save',['email'=>'member@example.test','role'=>'contributor','expected_revision'=>0,'operation_id'=>$id()]);
    $act(1,'member_save',['email'=>'viewer@example.test','role'=>'viewer','expected_revision'=>0,'operation_id'=>$id()]);
    $act(1,'story_create',['id'=>$story,'title'=>'Interview','note'=>'Frame the sign. Record the interview.','shared'=>true,'folder_id'=>null,'operation_id'=>$id()]);
    $before=(int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();$at=intdiv(time(),60)*60+86400;
    $in=['id'=>$node,'operation_id'=>$id(),'title'=>'Confirm interview location','note'=>'Ask the venue','story_id'=>$story,
        'assignee_id'=>2,'due_local'=>'','reminder_local'=>gmdate('Y-m-d\TH:i',$at),'timezone'=>'UTC','priority'=>10,'repeat_days'=>2];
    no(fn()=>$act(2,'task_create',$in),403,'contributors cannot create owner assignments');
    no(fn()=>$act(1,'task_create',array_replace($in,['story_id'=>$id()])),422,'a task cannot use a different or missing story');
    no(fn()=>$act(1,'task_create',array_replace($in,['assignee_id'=>3])),422,'a viewer cannot be assigned a production task');
    no(fn()=>$act(1,'task_create',array_replace($in,['priority'=>11])),422,'the native priority range ends at ten');
    $act(1,'task_create',$in);$replay=$act(1,'task_create',$in);
    yes($replay['replayed']&&$replay['id']===$node&&(int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===$before+1,'retry commits one canonical manual task and one assignment notice');
    yes(in_array($node,array_column($queue(2)['items'],'id'),true)&&in_array($node,array_column($queue(1,'open',$pid)['items'],'id'),true),'the same manual task reaches the assignee and team queues');
    $task=$act(2,'node_read',['id'=>$node])['node']['source']['task'];
    yes($task['priority']===10&&$task['repeat_days']===2&&$task['reminder_epoch']===$at&&$task['story_id']===$story&&$task['email_id']===null,'manual task priority, link and local reminder survive a native read');
    vp3_desk_task_reminders_v1($pdo,2,$at,200);
    $next=$act(2,'node_read',['id'=>$node])['node']['source']['task']['reminder_epoch'];
    yes($next===$at+2*86400,'the manual recurring reminder advances by its configured interval');
    $edit=['id'=>$node,'expected_revision'=>1,'operation_id'=>$id(),'title'=>$in['title'],'note'=>'Edited team instructions','assignee_id'=>2,'due_local'=>'',
        'reminder_local'=>gmdate('Y-m-d\TH:i',$next),'timezone'=>'UTC','priority'=>9,'repeat_days'=>3];
    $act(1,'task_edit',$edit);
    $changed=$act(1,'node_read',['id'=>$node])['node']['source']['task'];
    yes($changed['priority']===9&&$changed['repeat_days']===3&&$changed['story_id']===$story,'editing manual scheduling keeps the same task and attached story');
    $act(2,'task_progress',['id'=>$node,'expected_revision'=>2,'progress'=>'blocked','note'=>'Need venue contact','operation_id'=>$id()]);
    $sn=$act(1,'node_read',['id'=>$story])['node'];
    $act(1,'story_mark_ready',['id'=>$story,'expected_revision'=>$sn['revision'],'review_token'=>$sn['readiness']['review_token'],'operation_id'=>$id()]);
    $native=$sn['video_story_id'];
    $owner('task_save',['production_id'=>$pid,'story_id'=>$native,'id'=>$id(),'expected_revision'=>0,'operation_id'=>$id(),
        'title'=>'Interview close-up','instructions'=>'Record interview','media_type'=>'video','due_epoch'=>0]);
    $nativeOnly=$id();$longBrief=str_repeat('Camera direction. ',50).'End on the interview.';
    $owner('story_save',['id'=>$nativeOnly,'operation_id'=>$id(),'expected_revision'=>0,'production_id'=>$pid,'title'=>'Native capture story','brief'=>$longBrief,'project_id'=>0]);
    $readsBefore=$GLOBALS['email_http_calls']??0;
    $counts=static fn()=>array_map(static fn($table)=>(int)$pdo->query("SELECT COUNT(*) FROM ".$table)->fetchColumn(),
        ['vp3_desk_activity_v1','vp3_desk_video_review_signals_v1','notifications','vp3_production_operations_v1']);
    $beforeReads=$counts();$board=$act(1,'specialist_briefing')['boards'][0];
    $member=$act(2,'specialist_briefing')['boards'][0];$viewer=$act(3,'specialist_briefing')['boards'][0];
    yes($board['stories'][0]['editorial']==='ready'&&$board['stories'][0]['captures']['completed']===0&&$board['stories'][0]['captures']['required']===1&&$board['stories'][0]['blocked']===1,'editorial review, missing required shot and blocked team work are independent');
    $briefs=array_column($board['capture_stories'],null,'native_id');
    yes($briefs[$nativeOnly]['brief']===$longBrief&&$briefs[$native]['id']===$story&&!$viewer['capture_stories'],'shot planning includes full native briefs and shared Desk stories without exposing private briefs to viewers');
    yes($board['can_manage']&&count($board['captures'])===1&&!$member['can_manage']&&!$member['captures']&&$member['tasks'][0]['mine']&&!$viewer['tasks'][0]['can_update'],'briefing scopes phone details, assignment responses and owner actions by role');
    no(fn()=>$act(4,'specialist_briefing'),404,'an unrelated account cannot open the production briefing');
    yes($counts()===$beforeReads&&($GLOBALS['email_http_calls']??0)===$readsBefore,'opening the briefing adds zero events, notifications, review signals or inbox calls');
    $owner('production_archive',['id'=>$pid,'operation_id'=>$id(),'expected_revision'=>1]);
    yes(!$act(1,'specialist_briefing')['boards'][0]['can_manage'],'an archived briefing is readable with manual controls disabled');
    no(fn()=>$act(1,'task_create',array_replace($in,['id'=>$id(),'operation_id'=>$id()])),409,'archived productions reject new manual team tasks');
})();
