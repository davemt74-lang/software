<?php
declare(strict_types=1);

// Real pairing, chunk transport, private files and receipts; no editor or Chat page opens.
require __DIR__.'/phone-media-submission-v1.php';
$pdo->exec('CREATE TABLE video_editor_projects(id INTEGER PRIMARY KEY,user_id INTEGER,title TEXT,settings_json TEXT,timeline_json TEXT,created_at TEXT,updated_at TEXT)');
$settings=['width'=>1920,'height'=>1080,'fps'=>30];
$project=vp3_video_project_write_v1($pdo,1,0,'Field project',$settings,[],'');$pid=$project['project_id'];
$otherProject=vp3_video_project_write_v1($pdo,2,0,'FOREIGN PRIVATE PROJECT',$settings,[],'');
$routed=$pair(1,8);
$routeInput=['device_id'=>$routed['device']['id'],'generation'=>$routed['device']['generation'],
    'expected_revision'=>0,'project_id'=>$pid,'auto_add'=>true];
reject_media(fn()=>vp3_phone_project_owner_v1($pdo,1,$routeInput),403);
vp3_phone_editor_owner_v1($pdo,1,['device_id'=>$routed['device']['id'],'generation'=>$routed['device']['generation'],
    'expected_revision'=>0,'enabled'=>true]);
reject_media(fn()=>vp3_phone_project_owner_v1($pdo,2,$routeInput),404);
reject_media(fn()=>vp3_phone_project_owner_v1($pdo,1,array_replace($routeInput,['project_id'=>$otherProject['project_id']])),404);
expect_media(vp3_phone_project_owner_v1($pdo,1,$routeInput)['editor_destination']['auto_add']===true,
    'only the owner selects an owned project and explicitly enables closed-editor auto-add');
$make=static fn(string $mime,string $bytes,int $revision=1):array=>[
    'device_id'=>$routed['device']['id'],'generation'=>$routed['device']['generation'],'editor_revision'=>1,
    'route_revision'=>$revision,'submission_id'=>bin2hex(random_bytes(16)),'index'=>0,'total_bytes'=>strlen($bytes),
    'mime_type'=>$mime,'title'=>'Field media','duration_seconds'=>0];
$upload=fn(array $fields,string $bytes):array=>vp3_phone_media_chunk_v1($pdo,$routed['token'],$fields,$bytes);
$read=fn():array=>vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$pid));
$firstFields=$make('image/png',$png);$first=$upload($firstFields,$png);
expect_media($first['routing']['state']==='timeline_added'&&$first['routing']['project_id']===$pid
    &&count($read()['timeline'])===1&&$read()['timeline'][0]['id']==='phone-'.$firstFields['submission_id'],
    'a phone submission appends directly to the saved timeline while every editor is closed');
    $noticeQuery=$pdo->prepare("SELECT target_url FROM vp3_phone_owner_notices_v1 WHERE kind='editor' AND source_ref=?");$noticeQuery->execute(['submission:'.$firstFields['submission_id']]);
expect_media($noticeQuery->fetchColumn()==='video-editor.php?project='.$pid,'accepted closed-editor notification opens the exact saved project');
$beforeAssets=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();
expect_media($upload($firstFields,$png)===$first&&count($read()['timeline'])===1
    &&(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$beforeAssets,
    'a lost-response retry produces one asset, receipt and project clip');
$secondFields=$make('image/png',$png);$upload($secondFields,$png);
$saved=$read();
expect_media(array_column($saved['timeline'],'start')===[0,5]&&array_column($saved['timeline'],'duration')===[5,5],
    'separate photo submissions append sequentially with five-second durations');
try{vp3_video_project_write_v1($pdo,1,$pid,'Stale browser',$settings,[],$project['revision']);throw new LogicException('Stale save accepted.');}
catch(Vp3VideoProjectConflictV1 $e){expect_media(count($e->project['timeline'])===2&&$e->getCode()===409,
    'an older browser save receives the current source and cannot erase phone arrivals');}
expect_media($read()['title']==='Field project'&&count($read()['timeline'])===2,'a rejected save leaves the complete saved project intact');
try{vp3_video_project_write_v1($pdo,1,$pid,'Missing revision',$settings,[],'');throw new LogicException('Unversioned save accepted.');}
catch(Vp3VideoProjectConflictV1){expect_media(true,'cached editors without a source revision cannot overwrite newer work');}
$saved=vp3_video_project_write_v1($pdo,1,$pid,'Reviewed field project',$settings,$saved['timeline'],$saved['revision']);
expect_media($saved['title']==='Reviewed field project'&&count($saved['timeline'])===2,'a current acknowledged owner save remains available');
$row=$pdo->query('SELECT receipt_id,asset_id FROM vp3_phone_media_submissions_v1 WHERE id='.$pdo->quote($firstFields['submission_id']))->fetch(PDO::FETCH_ASSOC);
$receipt=vp3_video_specialist_receipt_v1($pdo,1,0,8,(int)$row['receipt_id']);
expect_media(str_contains($receipt['speech'],'saved timeline')
    &&str_contains($receipt['signal']['editor_url'],'project='.$pid)
    &&$receipt['signal']['routing']['state']==='timeline_added',
    'the high-priority specialist receipt and editor link identify the actual routed project');
vp3_phone_project_owner_v1($pdo,1,array_replace($routeInput,['expected_revision'=>1,'auto_add'=>false]));
$media=$upload($make('image/png',$png,2),$png);
expect_media($media['routing']['state']==='project_media'&&count($read()['timeline'])===2
    &&count(vp3_phone_project_assets_v1($pdo,1,$pid))===3,'routing with auto-add off files project media without changing its timeline');
expect_media(vp3_phone_project_assets_v1($pdo,2,$pid)===[],'project media associations cannot cross account boundaries');
vp3_phone_project_owner_v1($pdo,1,array_replace($routeInput,['expected_revision'=>2,'project_id'=>0,'auto_add'=>false]));
$library=$upload($make('image/png',$png,3),$png);
expect_media($library['routing']['state']==='library'&&$library['routing']['managed']===true&&count($read()['timeline'])===2,
    'explicit library-only delivery prevents server placement and open-editor auto-add');
reject_media(fn()=>vp3_phone_project_owner_v1($pdo,1,$routeInput),409);
reject_media(fn()=>vp3_phone_project_owner_v1($pdo,1,array_replace($routeInput,['expected_revision'=>3,'project_id'=>0])),422);
vp3_phone_project_owner_v1($pdo,1,array_replace($routeInput,['expected_revision'=>3]));
$large=file_get_contents(__DIR__.'/fixtures/phone-camera-recording-vp8.webm')."\xec\x28\x00\x00".str_repeat("\0",524288);
$videoFields=$make('video/webm',$large,4);$chunk0=substr($large,0,VP3_PHONE_RECORD_CHUNK_V1);$chunk1=substr($large,VP3_PHONE_RECORD_CHUNK_V1);
$upload($videoFields,$chunk0);
vp3_phone_project_owner_v1($pdo,1,array_replace($routeInput,['expected_revision'=>4,'project_id'=>0,'auto_add'=>false]));
$changed=$upload(array_replace($videoFields,['index'=>1]),$chunk1);
expect_media($changed['submitted']&&$changed['routing']['state']==='needs_review'
    &&$changed['routing']['reason']==='destination_changed'&&count($read()['timeline'])===2,
    'a changed destination during upload preserves the media for review instead of routing it elsewhere');
$stale=$upload($make('image/png',$png,1),$png);
expect_media($stale['submitted']&&$stale['routing']['state']==='needs_review','a stale companion review never authorizes a different destination');
vp3_phone_project_owner_v1($pdo,1,array_replace($routeInput,['expected_revision'=>5]));
$legacy=$make('video/webm',$large,6);unset($legacy['route_revision']);$upload($legacy,$chunk0);
$pdo->prepare('DELETE FROM vp3_phone_project_deliveries_v1 WHERE submission_id=?')->execute([$legacy['submission_id']]);
$legacyResult=$upload(array_replace($legacy,['index'=>1]),$chunk1);
expect_media($legacyResult===['next_index'=>2,'submitted'=>true]
    &&vp3_phone_project_delivery_v1($pdo,1,$legacy['submission_id'])['state']==='needs_review'&&count($read()['timeline'])===2,
    'an old staged upload survives a database upgrade without authorizing a newly selected destination');
$base=$read();$full=[];for($i=0;$i<300;$i++)$full[]=array_replace($base['timeline'][0],['id'=>'existing-'.$i,'start'=>$i*5,'order'=>$i]);
vp3_video_project_write_v1($pdo,1,$pid,$base['title'],$settings,$full,$base['revision']);
$capacity=$upload($make('image/png',$png,6),$png);
expect_media($capacity['submitted']&&$capacity['routing']['reason']==='timeline_full'&&count($read()['timeline'])===300,
    'a full timeline keeps the new media and receipt without silently truncating saved work');
$pdo->prepare('UPDATE video_editor_projects SET timeline_json=? WHERE id=?')->execute(['broken-json',$pid]);
$broken=$upload($make('image/png',$png,6),$png);
expect_media($broken['submitted']&&$broken['routing']['reason']==='invalid_timeline','a malformed destination cannot discard an otherwise valid submission');
$collision=$make('image/png',$png,6);
$duplicate=array_replace($base['timeline'][0],['id'=>'phone-'.$collision['submission_id']]);
$pdo->prepare('UPDATE video_editor_projects SET timeline_json=? WHERE id=?')->execute([json_encode([$duplicate]),$pid]);
expect_media($upload($collision,$png)['routing']['reason']==='invalid_timeline','an existing clip ID cannot be duplicated by a later upload');
$limit=array_replace($base['timeline'][0],['start'=>86399,'duration'=>1]);
$pdo->prepare('UPDATE video_editor_projects SET timeline_json=? WHERE id=?')->execute([json_encode([$limit]),$pid]);
expect_media($upload($make('image/png',$png,6),$png)['routing']['reason']==='timeline_limit','media beyond the timeline duration limit is retained for review');
$pdo->prepare('UPDATE video_editor_projects SET timeline_json=?,user_id=2,title=? WHERE id=?')->execute(['[]','FOREIGN AFTER TRANSFER',$pid]);
$foreignTarget=$upload($make('image/png',$png,6),$png);
expect_media($foreignTarget['routing']['state']==='needs_review'&&$foreignTarget['routing']['project_id']===0
    &&$foreignTarget['routing']['project_title']===''&&$pdo->query('SELECT timeline_json FROM video_editor_projects WHERE id='.$pid)->fetchColumn()==='[]',
    'current source ownership is rechecked and a foreign destination is never disclosed or changed');
$holder=vp3_phone_device_v1($pdo,$routed['token'],'status',[])['device']['editor_access']['destination'];
expect_media($holder['needs_review']&&$holder['project_title']==='','the companion sees a withdrawn destination without another owner’s project title');
vp3_phone_editor_owner_v1($pdo,1,['device_id'=>$routed['device']['id'],'generation'=>$routed['device']['generation'],
    'expected_revision'=>1,'enabled'=>false]);
reject_media(fn()=>$upload($make('image/png',$png,6),$png),403);
expect_media(vp3_phone_device_v1($pdo,$routed['token'],'status',[])['device']['editor_access']['destination']['project_id']===0,
    'revoking Editor access removes the companion destination along with submission access');
echo "PHONE_PROJECT_ROUTING_V1=PASS\n";
