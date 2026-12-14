<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/fixtures/stem-private-reviews.php';
function version_check(string $ids,bool $condition): void{
    if(!$condition)throw new RuntimeException("Mix version check failed $ids");
    if($ids)echo "VERSION_CHECKS $ids\n";
}
$base=str_repeat('1',64);$after=str_repeat('2',64);
$rows=[];$windows=[];$clips=[];
foreach([1000,5000,9000,13000] as $i=>$at){
    $note=str_repeat((string)($i+1),32);
    $input=['note'=>$note,'ms'=>$at,'body'=>'delete the track','mix'=>$base];
    $owner('revision_add',$input);$owner('revision_add',$input);
    $rows[]=['note'=>$note,'version'=>1,'start'=>$at,'end'=>$at+750,'aligned'=>true,'keep'=>$i!==3,'moves'=>[[1,'volume',-15]]];
    if($i!==3){
        $windows[]=['from'=>$at,'length'=>1000];
        $hash=static fn($c)=>hash('sha256',hash('sha256',str_repeat($c,192000)));
        $clips[]=['index'=>$i,'a'=>$hash('a'),'b'=>$hash('b')];
    }
}
$versionId=str_repeat('b',32);
$save=compact('rows','base','versionId')+['cursor'=>1,'title'=>'Mix 2','generation'=>0,'stamp'=>$list()['stamp']];
version_check('1.04',count($list()['items'])===4&&denied(fn()=>$owner('version_save',['rows'=>[$rows[0],$rows[0]]]+$save),409));
version_check('1.10',denied(fn()=>$owner('version_list',[],null,12),403)&&denied(fn()=>$owner('version_save',$save,null,13),403)&&
    denied(fn()=>$phone('version_open',['id'=>$versionId]),404));
$owner('version_save',$save);
$owner('version_save',['generation'=>1]+$save);
$ref=['versionId'=>$versionId,'generation'=>2];$current=static fn()=>$owner('version_open',$ref);
$copy=$current()['record'];
version_check('1.08 1.09',$copy['selection']==$rows&&(int)$copy['cursor_idx']===1&&denied(fn()=>$owner('version_save',['generation'=>1]+$save),409)
    &&!str_contains(json_encode($copy),'delete the track')&&!(int)$p->query('SELECT COUNT(*) FROM stem_revision_edits')->fetchColumn());
$p->exec("INSERT INTO stem_mix_saves(id,user_id,track_id,mix_name,mix_json) VALUES(9,11,1,'Mix 2','{\"masterVolume\":0.9}')");
$seal=$ref+['before'=>8,'after'=>9,'afterHash'=>$after,'auditioned'=>true,'windows'=>$windows];
version_check('5.07',denied(fn()=>$owner('version_seal',['before'=>17]+$seal),409)&&!$current()['record']['sealed']);
version_check('5.06',denied(fn()=>$owner('version_seal',['auditioned'=>false]+$seal),409)&&
    denied(fn()=>$owner('version_seal',['windows'=>[$windows[0]]]+$seal),422));
$owner('version_seal',$seal);$ref['generation']=3;
version_check('5.01',$current()['record']['sealed']['afterHash']===$after&&denied(fn()=>$owner('version_save',$ref+$save),409));
$p->exec("UPDATE stem_mix_saves SET mix_json='{\"changed\":1}' WHERE id=8");
version_check('5.03 5.04',!$current()['available']&&denied(fn()=>$owner('version_verify',$ref),409));
$p->exec("UPDATE stem_mix_saves SET mix_json='{}' WHERE id=8");
$send=$ref+['windows'=>$clips,'device'=>$d,'binding'=>$list()['devices'][0]['binding'],'approved'=>true];
version_check('4.03',denied(fn()=>$owner('version_send',['windows'=>array_fill(0,7,$clips[0])]+$send),422)&&
    denied(fn()=>$owner('version_send',['binding'=>'expired']+$send),403)&&!(int)$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn());
$put=static function($id)use($owner){
    foreach([0,1,2] as $section)foreach(['a','b'] as $variant=>$char){
        $data=str_repeat($char,192000);
        $owner('put',compact('section','id','variant')+['part'=>0,'digest'=>hash('sha256',$data)],$data);
    }
};
$first=$owner('version_send',$send)['id'];
$put($first);$silent=$owner('send',['id'=>$first]);
version_check('',!$silent['notice']&&count($phone('inbox')['items'])===1&&!$phone('inbox',[],'b')['items']);
$owner('delete',['id'=>$first]);
version_check('',denied(fn()=>$phone('block',['id'=>$first,'section'=>0,'part'=>0,'slot'=>0]),404));
$exp=$owner('version_send',$send)['id'];$put($exp);stem_master_expire($p,time()+3601);
version_check('',!(int)$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn());
$exp=$owner('version_send',$send)['id'];$put($exp);$owner('send',['id'=>$exp]);
$old=$device['token_hash'];$p->exec("UPDATE vp3_phone_devices_v1 SET token_hash='".str_repeat('9',64)."' WHERE id='$d'");
version_check('',!stem_master_available($p,$p->query("SELECT * FROM stem_master_reviews WHERE review_id='$exp'")->fetch(),
    $p->query("SELECT * FROM vp3_phone_devices_v1 WHERE id='$d'")->fetch(),['id'=>11],time()));
$p->exec("UPDATE vp3_phone_devices_v1 SET token_hash='$old' WHERE id='$d'");
stem_master_expire($p,time()+86402);
version_check('4.09',!(int)$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn());
if($push)vp3_phone_notification_choice_v1($p,$device,true);
$id=$owner('version_send',$send)['id'];
version_check('',denied(fn()=>$owner('send',['id'=>$id]),409));
$put($id);$put($id);
$p->exec("UPDATE stem_mix_passages SET blind_order=CASE ordinal WHEN 0 THEN '10' ELSE '01' END");
$response=$owner('send',['id'=>$id]);
$inbox=$phone('inbox')['items'];
version_check('4.05',count($inbox)===1&&count($inbox[0]['passages'])===3&&!preg_match('/blind_order|Mix 2|delete the track|winner/',json_encode($inbox)));
if($push){
    $source=['type'=>'mix_review','id'=>$id,'revision'=>1,'expires_epoch'=>$now+80000];
    $events=$p->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_id='$id'")->fetchAll();
    version_check('4.04',$response['notice']&&count($events)===1&&vp3_phone_push_source_target_v1($p,$device,$source,time())===['tab'=>'requests','mix_ref'=>$id]&&
        !str_contains(json_encode($events),'delete the track'));
}
foreach([0,2,3] as $section=>$slot){
    $vote=compact('id','section','slot')+['confirmed'=>true];
    version_check('',denied(fn()=>$phone('vote',$vote),409));
    for($k=0;$k<2;$k++)$phone('block',compact('id','section')+['slot'=>$k,'part'=>0]);
    $out=$phone('vote',$vote);
    version_check('',$out===$phone('vote',$vote)&&denied(fn()=>$phone('vote',['slot'=>1]+$vote),409));
}
version_check('4.07 4.08',array_map('intval',array_column($current()['results'],'winner'))===[1,2,3]&&!$phone('inbox')['items']
    &&!(int)$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn());

$next=['versionId'=>str_repeat('f',32)]+$save;
$owner('version_save',$next);$second=['generation'=>1]+$next;
version_check('5.05',denied(fn()=>$owner('delete',['id'=>$id]),409)&&!$owner('version_open',$second)['results']&&count($current()['results'])===3&&
    denied(fn()=>$owner('version_seal',$ref+$seal),409));
$owner('version_seal',['versionId'=>$second['versionId'],'generation'=>1]+$seal);
$partial=$owner('version_send',['versionId'=>$second['versionId'],'generation'=>2]+$send)['id'];
$put($partial);$owner('send',['id'=>$partial]);
foreach([0,1] as $slot)$phone('block',['id'=>$partial,'section'=>0,'slot'=>$slot,'part'=>0]);
$phone('vote',['id'=>$partial,'section'=>0,'slot'=>2,'confirmed'=>true]);
stem_master_expire($p,time()+86402);
version_check('4.08 4.09',array_map('intval',array_column($owner('version_open',$second)['results'],'winner'))===[2,4,4]&&
    !(int)$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn()&&!$phone('inbox')['items']);
$commit=$ref+['approved'=>true,'auditioned'=>true,'afterHash'=>$after];
version_check('3.08',denied(fn()=>$owner('version_verify',['revision'=>str_repeat('a',64)]+$ref),409)&&
    denied(fn()=>$owner('version_apply',['afterHash'=>$base]+$commit),409));
$ok=$owner('version_apply',$commit);
version_check('5.08 5.09',$ok===$owner('version_apply',$commit)&&
    (int)$p->query('SELECT COUNT(*) FROM stem_revision_edits')->fetchColumn()===3&&
    denied(fn()=>$owner('version_apply',['extra'=>false]+$commit),409));
$history=$list();$items=array_column($history['items'],null,'note_id');
$records=array_map(static fn($n)=>$items[$n['note']]['versions'][0]??null,$rows);
$learn=static fn($i,$op='learn',$version=1)=>$owner('revision_change',['edit'=>$records[$i]['edit_id'],'op'=>$op,'version'=>$version]);
version_check('6.05 6.06',!$history['active']&&!$records[3]&&$items[$rows[3]['note']]['state']==='open'&&
    denied(fn()=>$learn(1),409)&&denied(fn()=>$learn(2),409));
$learn(0);
$preferences=stem_revision_preferences($p,['id'=>11]);
version_check('6.07',count($preferences)===1&&$preferences[0]['mix_version']===$versionId&&
    count($list()['active'])===1&&$list()['active'][0]['amount']===-15);
$learn(0,'pause',2);version_check('',!$list()['active']);
$learn(0,'resume',3);version_check('',count($list()['active'])===1);
$owner('version_history',$ref+['op'=>'undo']);version_check('',!$list()['active']);
$owner('version_history',$ref+['op'=>'redo']);version_check('',count($list()['active'])===1);
$learn(0,'forget',6);
version_check('6.08',!$list()['active']&&!stem_revision_preferences($p,['id'=>11])&&denied(fn()=>$learn(0,'resume',7),409));
version_check('6.10',!stem_soundbase_consent($p,11)['enabled']&&
    !str_contains(json_encode($preferences),'delete the track')&&!str_contains(json_encode($owner('summary')),'delete the track'));
echo 'STEM_VERSIONS_STORAGE=PASS '.$p->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
