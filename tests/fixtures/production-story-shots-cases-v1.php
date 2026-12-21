<?php
declare(strict_types=1);

(static function() use ($pdo,$id,$op,$ownerCall,$binding,$holderCall,$fields,$phone,$review,$reviewFields,$png,$mysql,&$race): void {
    $pid=$id();$sid=$id();$otherStory=$id();
    $ownerCall('production_save',$op($pid,0,['title'=>'Interview','brief'=>'','project_id'=>0]));
    foreach ([$sid,$otherStory] as $story) $ownerCall('story_save',$op($story,0,['production_id'=>$pid,'title'=>'Interview sequence','brief'=>'','project_id'=>0]));
    $scope=['production_id'=>$pid,'story_id'=>$sid];
    $read=static fn()=>$ownerCall('shot_list_read',$scope);
    $save=static fn($token,$rows)=>$scope+['operation_id'=>$id(),'token'=>$token,'shots'=>$rows];
    $send=static fn($token,$ids)=>$scope+['operation_id'=>$id(),'token'=>$token,'ids'=>$ids];
    $start=$read();
    $shots=array_map(static fn($title)=>['id'=>$id(),'title'=>$title,'instructions'=>'Frame '.$title,'media_type'=>'video','device_id'=>null],
        ['Wide','Interview','Poster','Reaction','Closing']);
    $shots[2]['media_type']='photo';
    $first=$save($start['token'],$shots);
    $stored=$ownerCall('shot_list_save',$first);$reopened=$read();
    review_ok($stored['saved'] && $reopened===$read() && array_column($reopened['shots'],'title')===array_column($shots,'title'),'five ordered shots reopen from storage with no phone selected');
    review_ok(!$ownerCall('detail',['id'=>$pid])['tasks'] && $ownerCall('shot_list_save',$first)['replayed'],'saving or retrying the plan dispatches zero capture assignments');
    $shots=[$shots[1],$shots[0],$shots[2],$shots[3],$shots[4]];
    foreach ([0,1,2,3] as $n) $shots[$n]['device_id']=$binding['device_id'];
    $plan=$ownerCall('shot_list_save',$save($stored['token'],$shots));
    review_reject(fn()=>$ownerCall('shot_list_save',$save($stored['token'],array_slice($shots,1))),409,'stale edits from another device cannot overwrite the saved order');
    $bad=$send($plan['token'],[$shots[0]['id'],$shots[4]['id']]);
    review_reject(fn()=>$ownerCall('shot_list_send',$bad),409,'a batch with a missing phone rolls back earlier assignments');
    review_ok(!$ownerCall('detail',['id'=>$pid])['tasks'],'a partially failed send leaves all five shots unsent');
    $dispatch=$send($plan['token'],array_column(array_slice($shots,0,2),'id'));
    $sent=$ownerCall('shot_list_send',$dispatch);
    review_ok($ownerCall('shot_list_send',$dispatch)['replayed'] && count($ownerCall('detail',['id'=>$pid])['tasks'])===2
        && array_column($read()['shots'],'state')===['assigned','assigned','planned','planned','planned'],'a lost batch response leaves five shots in order and exactly two assignments');
    review_reject(fn()=>$ownerCall('shot_list_save',$save($sent['token'],array_slice($shots,1))),409,'sent shots cannot be removed from their capture history');
    review_reject(fn()=>vp3_production_owner_v1($pdo,2,'shot_list_read',$scope,static fn()=>true),404,'another account cannot read the private shot plan');
    $video=file_get_contents(dirname(__DIR__).'/fixtures/phone-camera-recording-vp8.webm');
    $upload=static function($shot,$bytes,$mime,$retake=null) use ($holderCall,$id,$fields,$phone,$pdo) {
        if (!$retake) $holderCall('production_accept',['task_id'=>$shot['id'],'operation_id'=>$id(),'expected_revision'=>2,'note'=>'']);
        $in=array_replace($fields($shot['id'],1,$bytes),['editor_revision'=>3,'mime_type'=>$mime,'title'=>$shot['title'].' take','duration_seconds'=>1]);
        if ($retake) { unset($in['assignment_ref'],$in['assignment_revision']);$in['retake_request_ref']=$retake; }
        vp3_phone_media_chunk_v1($pdo,$phone['token'],$in,$bytes);
        return vp3_production_task_view_v1($pdo,1,vp3_production_row_v1($pdo,1,'task',$shot['id']))['review'];
    };
    $wide=$upload($shots[1],$video,'video/webm');$review('approve',$reviewFields($wide,0));
    $interview=$upload($shots[0],$video,'video/webm');$retry=$review('retake',$reviewFields($interview,0,['instructions'=>'Repeat the answer.']));
    review_ok(array_column($read()['shots'],'state')===['retake_requested','completed','planned','planned','planned'],'reopening shows a live retake request and an approved take beside the three unsent shots');
    $replacement=$upload($shots[0],$video,'video/webm',$retry['retake']['request_ref']);$review('approve',$reviewFields($replacement,0));
    $progress=$ownerCall('detail',['id'=>$pid]);
    review_ok($progress['progress']['completed']===2 && $progress['progress']['required']===5 &&
        $progress['progress']['unassigned']===3 && $progress['progress']['percent']===40 &&
        array_column($progress['stories'],null,'id')[$sid]['progress']===$progress['progress'],
        'two approved assignments leave three planned shots outstanding in both production and story progress');
    $ownerCall('shot_list_send',$send($read()['token'],[$shots[2]['id'],$shots[3]['id']]));
    $photo=$upload($shots[2],$png,'image/png');$review('approve',$reviewFields($photo,0));
    $upload($shots[3],$video,'video/webm');
    $wrong=vp3_production_row_v1($pdo,1,'task',$shots[2]['id']);
    $wrong['media_type']='video';
    $mismatch=vp3_production_task_view_v1($pdo,1,$wrong);
    review_ok($mismatch['state']==='type_mismatch'&&vp3_production_progress_v1([$mismatch])['needs_attention']===1,
        'an approved photo does not complete a request for video');
    $wrong['media_type']='photo';++$wrong['conversation_id'];
    review_ok(vp3_production_task_view_v1($pdo,1,$wrong)['state']==='media_unavailable',
        'a different private Chat cannot reuse the original receipt');
    $matchScope=$scope+['task_id'=>$shots[0]['id']];
    $match=static fn()=>$ownerCall('shot_match_read',$matchScope);
    $mark=$matchScope+['asset_id'=>$replacement['asset_id'],'expected_ms'=>0,'frame_ms'=>500];
    review_ok($match()['asset_id']===$replacement['asset_id'] && $match()['frame_ms']===0,'shot matching resolves the approved replacement and defaults to its first frame');
    review_reject(fn()=>$ownerCall('shot_match_save',array_replace($mark,['frame_ms'=>10000])),422,'a frame past the end of the take is rejected');
    $ownerCall('shot_match_save',$mark);$ownerCall('shot_match_save',$mark);
    review_ok($match()['frame_ms']===500,'the saved frame reopens on the exact take and a retried save is harmless');
    review_reject(fn()=>$ownerCall('shot_match_save',array_replace($mark,['frame_ms'=>250])),409,'a stale tab cannot overwrite a newer frame');
    review_reject(fn()=>$ownerCall('shot_match_save',array_replace($mark,['asset_id'=>$wide['asset_id']])),409,'a reference cannot be saved against a different take');
    review_reject(fn()=>$ownerCall('shot_match_read',array_replace($matchScope,['task_id'=>$shots[3]['id']])),409,'an unapproved take cannot become a reference');
    review_reject(fn()=>$ownerCall('shot_match_read',array_replace($matchScope,['story_id'=>$otherStory])),404,'another story cannot read the frame');
    review_reject(fn()=>vp3_production_owner_v1($pdo,2,'shot_match_read',$matchScope,static fn()=>true),404,'another account cannot read the frame');
    review_ok($ownerCall('shot_match_read',$scope+['task_id'=>$shots[2]['id']])['media_type']==='photo','approved still photos are available as shot references');
    $preview=vp3_video_rough_cut_story_preview_v1($pdo,1,$scope);
    review_ok(array_column($preview['takes'],'asset_id')===[$replacement['asset_id'],$wide['asset_id']]
        && $preview['project']['id']===0,'a story with no editor project proposes only current approved videos in shot order, across uploads and retakes');
    $keys=array_flip(['asset_id','review_revision','duration_ms','in_ms','out_ms']);
    $input=['project_revision'=>$preview['project']['revision'],'operation_id'=>$id(),'takes'=>array_map(static fn($r)=>array_intersect_key($r,$keys),$preview['takes'])];
    $cut=static fn($in,$which)=>vp3_video_rough_cut_save_v1($pdo,1,0,$in,static fn()=>true,$which);
    $otherScope=array_replace($scope,['story_id'=>$otherStory]);
    review_ok(!vp3_video_rough_cut_story_preview_v1($pdo,1,$otherScope)['takes'],'approved takes from one story do not appear in a neighboring story');
    $foreignInput=array_replace($input,['project_revision'=>vp3_video_rough_cut_story_preview_v1($pdo,1,$otherScope)['project']['revision']]);
    review_reject(fn()=>$cut($foreignInput,$otherScope),409,'a story cannot save selections copied from another story');
    $draft=$cut($input,$scope);$again=$cut($input,$scope);
    $timeline=vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$draft['draft']['id']))['timeline'];
    review_ok($again['replayed'] && $again['draft']===$draft['draft'] && array_column($timeline,'source_id')===array_column($preview['takes'],'asset_id')
        && array_column($timeline,'start')===[0,1],'retry opens the same editable draft with the selected shot sequence on its native timeline');
    $exportPlan=['clips'=>[['input'=>'asset:'.$replacement['asset_id'],'from'=>0,'to'=>30],
        ['input'=>'asset:'.$wide['asset_id'],'from'=>30,'to'=>60],
        ['input'=>'asset:'.$replacement['asset_id'],'from'=>90,'to'=>120]]];
    $reviewCut=static fn($plan)=>vp3_cut_conflicts_v5($pdo,1,$draft['draft']['id'],$plan);
    review_ok($reviewCut($exportPlan)===[],'an exact approved selection is current across repeated uses');
    $newOrder=[$shots[1],$shots[0],...array_slice($shots,2)];
    $ownerCall('shot_list_save',$save($read()['token'],$newOrder));
    review_reject(fn()=>$cut(array_replace($input,['operation_id'=>$id()]),$scope),409,'a reordered story requires a new preview before creating another draft');
    $legacy=$id();
    $ownerCall('shot_assign',['id'=>$legacy,'operation_id'=>$id(),'production_id'=>$pid,'story_id'=>$sid,'title'=>'Legacy shot','instructions'=>'Existing capture','media_type'=>'video','device_id'=>$binding['device_id']]);
    $withLegacy=$read();
    review_ok(end($withLegacy['shots'])['id']===$legacy && count($withLegacy['shots'])===6,'preexisting or independently assigned story captures join the list once');
    if ($mysql) {
        $stale=$save($withLegacy['token'],array_map('vp3_story_shot_fields_v1',$withLegacy['shots']));
        $stale['shots'][4]['title']='Changed on another device';
        $jobs=[['kind'=>'owner','action'=>'shot_list_save','fields'=>$stale],['kind'=>'owner','action'=>'shot_list_save','fields'=>$stale]];
        $out=$race($jobs);
        review_ok($out[0]['ok']&&$out[1]['ok']&&$out[0]['result']['replayed']!==$out[1]['result']['replayed'],'concurrent database saves produce one write and one replay');
    }
    $scopeShot=$scope+['task_id'=>$shots[0]['id']];
    $native=$match()['asset_id'];
    $sendPickup=$scopeShot+['expected_asset'=>$native,'pickup_id'=>$id(),'index'=>0,'total_bytes'=>strlen($video),
        'duration_ms'=>1000,'mime_type'=>'video/webm','chunk'=>base64_encode($video)];
    // An EBML Void element pads the streaming WebM to exercise a multi-request upload.
    $padded=$video.hex2bin('ec280000').str_repeat(chr(0),VP3_PHONE_RECORD_CHUNK_V1);
    $first=array_replace($sendPickup,['pickup_id'=>$id(),'total_bytes'=>strlen($padded),'chunk'=>base64_encode(substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1))]);
    $last=array_replace($first,['index'=>1,'chunk'=>base64_encode(substr($padded,VP3_PHONE_RECORD_CHUNK_V1))]);
    review_reject(fn()=>$ownerCall('shot_pickup_chunk',$last),409,'out-of-order pickup chunks cannot create a take');
    $receipt=$ownerCall('shot_pickup_chunk',$first);
    review_ok(!$receipt['saved'] && $ownerCall('shot_pickup_chunk',$first)===$receipt && !$match()['pending'],'replayed partial uploads remain invisible until complete');
    review_reject(fn()=>$ownerCall('shot_pickup_chunk',array_replace($first,['chunk'=>base64_encode(str_repeat('z',VP3_PHONE_RECORD_CHUNK_V1))])),409,'a retry cannot change accepted bytes');
    $ownerCall('shot_pickup_chunk',$last);
    $sendPickup['recorded_epoch']=time()-300;
    $candidate=$ownerCall('shot_pickup_chunk',$sendPickup);
    review_ok($candidate['saved'] && $ownerCall('shot_pickup_chunk',$sendPickup)===$candidate && count($match()['pending'])===2,'retrying the final pickup chunk produces one pending take');
    review_ok($match()['asset_id']===$native && in_array($native,array_column(vp3_video_rough_cut_story_preview_v1($pdo,1,$scope)['takes'],'asset_id'),true),'saving a pickup preserves the approved frame and rough cut');
    $choose=$scopeShot+['expected_asset'=>$native,'pickup_id'=>$sendPickup['pickup_id']];
    review_reject(fn()=>$ownerCall('shot_pickup_choose',array_replace($choose,['task_id'=>$shots[1]['id']])),404,'a pickup cannot be selected from a different shot');
    review_reject(fn()=>vp3_production_owner_v1($pdo,2,'shot_pickup_choose',$choose,static fn()=>true),404,'another owner cannot choose a pickup');
    $selected=$ownerCall('shot_pickup_choose',$choose);
    $obsolete=$reviewCut($exportPlan);
    require_once dirname(__DIR__,2).'/includes/agent-specialist-creative-v5.php';
    $affected=static function()use($pdo,$scopeShot){
        $t=vp3_production_row_v1($pdo,1,'task',$scopeShot['task_id']);
        return vp3_video_dependencies_v5($pdo,1,$t,vp3_cut_source_v5($pdo,1,$t));
    };
    review_ok(in_array('take_changed',array_column($affected(),'status'),true),
        'Video independently discovers the affected passage in a saved private draft');
    review_ok(array_column($obsolete,'from_frame')===[0,90]&&array_column($obsolete,'to_frame')===[30,120]
        &&$reviewCut(['clips'=>[$exportPlan['clips'][1]]])===[],
        'only the two affected passages need a new cut review, an independent use of the wide shot remains current');
    review_ok($selected['asset_id']!==$native && $ownerCall('shot_pickup_choose',$choose)['asset_id']===$selected['asset_id'],'one explicit choice selects the pickup and a retry preserves it');
    review_reject(fn()=>$ownerCall('shot_pickup_choose',array_replace($choose,['pickup_id'=>$first['pickup_id']])),409,'a second device cannot select an obsolete candidate');
    review_ok(in_array($selected['asset_id'],array_column(vp3_video_rough_cut_story_preview_v1($pdo,1,$scope)['takes'],'asset_id'),true)
        && !in_array($native,array_column(vp3_video_rough_cut_story_preview_v1($pdo,1,$scope)['takes'],'asset_id'),true),'new story rough cuts use only the chosen replacement for the shot');
    review_reject(fn()=>$ownerCall('shot_pickup_chunk',array_replace($sendPickup,['pickup_id'=>$id()])),409,'a stale browser cannot upload against a superseded source');
    $invalid=array_replace($sendPickup,['pickup_id'=>$id(),'expected_asset'=>$selected['asset_id'],'chunk'=>base64_encode(str_repeat('x',strlen($video)))]);
    review_reject(fn()=>$ownerCall('shot_pickup_chunk',$invalid),422,'invalid video is rolled back without altering the approved take');
    $history=static fn()=>$ownerCall('shot_history_read',$scopeShot);
    $select=static fn($snapshot,$asset)=>$ownerCall('shot_history_select',$scopeShot+['asset_id'=>$asset,'expected_asset'=>$snapshot['approved_asset'],'expected_revision'=>$snapshot['revision']]);
    $h=$history();$picked=$selected['asset_id'];
    review_ok(count($h['takes'])===3 && $h['approved_asset']===$picked && $h['takes'][0]['original']
        && $h['takes'][1]['recorded_epoch']===null && $h['takes'][1]['saved_epoch']>0
        && $h['takes'][2]['recorded_epoch']===$sendPickup['recorded_epoch'],'history distinguishes original, all completed pickups, recorded time and legacy save time');
    $ownerCall('shot_match_save',$scopeShot+['asset_id'=>$picked,'frame_ms'=>200,'expected_ms'=>0]);
    $cutWithPickup=vp3_video_rough_cut_story_preview_v1($pdo,1,$scope);
    $existing=$cut(['project_revision'=>$cutWithPickup['project']['revision'],'operation_id'=>$id(),
        'takes'=>array_map(static fn($r)=>array_intersect_key($r,$keys),$cutWithPickup['takes'])],$scope);
    $priorTimeline=vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$existing['draft']['id']))['timeline'];
    $restored=$select($h,$native);
    $changedDrafts=array_column(array_filter($affected(),static fn($item)=>$item['status']==='take_changed'),'draft');
    review_ok(!$reviewCut($exportPlan)&&!in_array($draft['draft']['id'],$changedDrafts,true)
        &&in_array($existing['draft']['id'],$changedDrafts,true),
        'restoring the original clears only that cut and flags the newer draft which uses the replacement');
    review_ok($restored['approved_asset']===$native && $select($h,$native)===$restored && $match()['frame_ms']===500,'restoring the original is idempotent and recovers its reference frame');
    $next=array_column(vp3_video_rough_cut_story_preview_v1($pdo,1,$scope)['takes'],'asset_id');
    review_ok(in_array($native,$next,true) && !in_array($picked,$next,true) && in_array($picked,array_column($priorTimeline,'source_id'),true)
        && $priorTimeline===vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$existing['draft']['id']))['timeline'],'future rough cuts use the restored take and the saved pickup edit stays intact');
    $again=$select($restored,$picked);
    review_ok($match()['frame_ms']===200 && $again['approved_asset']===$picked,'a previously approved pickup can be selected again with its own frame');
    review_reject(fn()=>$select($h,$native),409,'outdated approval cannot overwrite a complete switch away and back');
    review_reject(fn()=>$select($again,$wide['asset_id']),404,'a different shot cannot supply a history selection');
    review_reject(fn()=>vp3_production_owner_v1($pdo,2,'shot_history_read',$scopeShot,static fn()=>true),404,'another account cannot enumerate take history');
    $assetRow=vp3_phone_sql_v1($pdo,'SELECT file_path FROM user_media_assets WHERE id=?',[$picked])->fetchColumn();
    $file=STONEFELLOW_ROOT.'/'.$assetRow;rename($file,$file.'.temporarily-missing');
    try {
        $missing=$history();review_ok($missing['approved_asset']===$picked && end($missing['takes'])['media_url']===null,'a missing file keeps its place and its approval in history');
        $select($missing,$native);review_reject(fn()=>$select($history(),$picked),404,'the owner can restore the original while a missing pickup cannot be selected');
    } finally { rename($file.'.temporarily-missing',$file); }
    $ownerCall('production_archive',$op($pid,1));
    review_reject(fn()=>$select($history(),$picked),409,'archived shot history remains readable but cannot change its selection');
    review_reject(fn()=>$ownerCall('shot_pickup_choose',$choose),409,'archived productions reject replacement actions');
    review_ok(count($read()['shots'])===6,'archived shooting plans retain the ordered history');
    review_reject(fn()=>$ownerCall('shot_list_send',$dispatch),409,'an archived production cannot dispatch or replay a send');
    review_reject(fn()=>vp3_video_rough_cut_story_preview_v1($pdo,1,$scope),409,'an archived story cannot open a new rough cut');
})();
