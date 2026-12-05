<?php
declare(strict_types=1);
(static function()use($pdo,$ownerCall,$otherPid,$sid,$id,$binding):void{
    $in=['id'=>$id(),'operation_id'=>$id(),'production_id'=>$otherPid,'story_id'=>null,'device_id'=>$binding['device_id'],
        'title'=>'Establish the venue','instructions'=>'Record the venue sign from the sidewalk.','media_type'=>'video'];
    $count=static fn()=>(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_production_tasks_v1 WHERE production_id=?',[$otherPid])->fetchColumn();
    $before=$count();
    review_reject(fn()=>$ownerCall('shot_assign',array_replace($in,['story_id'=>$sid])),422,'a shot cannot cross its selected story and production');
    review_ok($count()===$before,'a rejected shot leaves no native draft');
    $first=$ownerCall('shot_assign',$in);$again=$ownerCall('shot_assign',$in);
    $events=vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_production_events_v1 WHERE task_id=? AND label='assigned'",[$in['id']])->fetchColumn();
    review_ok($first['id']===$in['id']&&$again['replayed']&&$count()===$before+1&&(int)$events===1,'one chosen shot creates one native phone assignment even after an uncertain response');
    $t=array_column($ownerCall('detail',['id'=>$otherPid])['tasks'],null,'id')[$in['id']];
    review_ok($t['title']===$in['title']&&$t['instructions']===$in['instructions']&&$t['device_id']===$binding['device_id']&&$t['state']==='assigned','the selected phone receives the edited shot and the owner sees its native progress');
    review_reject(fn()=>$ownerCall('shot_assign',array_replace($in,['title'=>'Different shot'])),409,'a replay cannot silently replace the confirmed shot');
})();