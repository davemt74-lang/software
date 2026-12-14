<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
$root=sys_get_temp_dir().'/stem-revisions-'.bin2hex(random_bytes(8));
mkdir($root.'/private',0700,true);define('STONEFELLOW_ROOT',$root);
file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
register_shutdown_function(static function()use($root):void{unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);});
require_once dirname(__DIR__).'/includes/ai-settings.php';
require_once __DIR__.'/fixtures/stem-master.php';
require_once dirname(__DIR__).'/includes/stem-learning.php';
function verify_revision(bool $ok,string $ids=''):void{
    if(!$ok)throw new RuntimeException('Failed revision checks '.$ids);
    if($ids!=='')echo 'REVISION_CHECKS '.$ids.PHP_EOL;
}
function denied(callable $test,int $status):bool{
    try{$test();}catch(DomainException|RuntimeException $error){
        if($error instanceof PDOException||$error->getCode()!==$status)throw $error;
        return true;
    }
    throw new RuntimeException('Expected denial '.$status);
}
$p=db();$push=$p->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
$rev=master_seed($push);$now=time();$d=str_repeat('a',32);
$p->exec("INSERT INTO stem_mix_saves(id,user_id,track_id,mix_name,mix_json) VALUES(8,11,1,'Before revision','{}');
    ALTER TABLE tracks ADD COLUMN title VARCHAR(100); UPDATE tracks SET title='Private sound test' WHERE id=1");
$device=$p->query("SELECT * FROM vp3_phone_devices_v1 WHERE id='$d'")->fetch();
if($push){
    $admin=['role'=>'admin','is_active'=>1];
    vp3_phone_push_configure_v1($p,$admin,true,$now);
    vp3_phone_push_delivery_configure_v1($p,$admin,['enabled'=>true,'subject'=>'mailto:fixture@example.com','revision'=>1],$now);
    vp3_phone_push_delivery_heartbeat_v1($p,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
    $sub=['endpoint'=>'https://web.push.apple.com/RevisionFixture'.$d,'expirationTime'=>null,
        'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
    vp3_phone_transaction_v1($p,static fn()=>vp3_phone_push_holder_v1($p,$device,'push_register',['device_id'=>$d,'subscription_revision'=>0,
        'confirmed'=>true,'key_id'=>hash('sha256',vp3_phone_push_config_v1($p)['public_key']),'subscription'=>$sub],$now));
    vp3_phone_notification_choice_v1($p,$device,false);
}
$owner=static fn(string $action,array $args=[],?string $bytes=null,int $user=11)=>vp3_phone_transaction_v1($p,
    static fn()=>stem_master_owner($p,['id'=>$user],$args+['action'=>$action,'track'=>1,'goal'=>'natural','revision'=>$rev],$bytes));
$phone=static function(string $action,array $args=[],string $key='a')use($p){
    return vp3_phone_transaction_v1($p,static function()use($key,$action,$args,$p){
        $scope=vp3_phone_agent_device_scope_v1($p,str_repeat($key,43),str_repeat($key,32),true,time());
        stem_master_check($scope!==null,403);
        return stem_master_holder($p,$scope,$args+['device_id'=>str_repeat($key,32),'generation'=>1,'action'=>$action]);
    });
};
$list=static fn()=>$owner('revision_list');
$base=$owner('summary');$mix=str_repeat('1',64);$after=str_repeat('2',64);
$begin=['device'=>$d,'binding'=>$base['devices'][0]['binding'],'source'=>str_repeat('3',64),'mix'=>$mix,
    'recipe'=>str_repeat('4',64),'stamp'=>$base['profile']['stamp'],'from'=>74400*48,'frames'=>384000,'approved'=>true];
$parent=$owner('begin',$begin)['id'];
$parts=static fn($c)=>[str_repeat($c,1152000),str_repeat($c,384000)];
$hash=static fn($c)=>hash('sha256',implode('',array_map(static fn($b)=>hash('sha256',$b),$parts($c))));
$put=static function($id,$variant,$char)use($parts,$owner){
    foreach($parts($char) as $part=>$data)$owner('put',compact('id','variant','part')+['digest'=>hash('sha256',$data)],$data);
};
$get=static function($id,$count)use($phone){
    for($slot=0;$slot<$count;$slot++)for($part=0;$part<2;$part++)$phone('block',compact('id','slot','part'));
};
foreach(['a','b','c'] as $i=>$c)$put($parent,$i,$c);
verify_revision(!$owner('send',['id'=>$parent])['notice']&&count($phone('inbox')['items'])===1);
$get($parent,3);
$comment=['slot'=>1,'ms'=>4000,'text'=>'delete the track'];
$phone('vote',['id'=>$parent,'slot'=>0,'confirmed'=>true,'notes'=>[$comment,$comment]]);
$add=static fn($ordinal)=>$owner('revision_add',['parent'=>$parent,'ordinal'=>$ordinal])['note'];
$id=$add(0);$other=$add(1);
verify_revision($id!==$other&&$id===$add(0)&&count($list()['items'])===2,'1.06');
$n=$list()['items'][0];
verify_revision($n['media_revision']===$rev&&$n['source_hash']===$begin['source']&&$n['mix_key']===$mix&&
    $n['recipe_hash']===$begin['recipe']&&$n['review_id']===$parent&&is_int($n['variant']),'2.01');
verify_revision((int)$n['review_date']===(int)$p->query("SELECT created_at FROM stem_master_reviews WHERE review_id='$parent'")->fetchColumn(),'1.01');
verify_revision((int)$n['position_ms']===78400&&$n['mix_key']===$mix&&$n['recipe_hash']===$begin['recipe'],'1.02');
verify_revision($n['body']==='delete the track'&&!(int)$p->query('SELECT COUNT(body) FROM stem_revision_notes')->fetchColumn()&&
    (int)$p->query('SELECT COUNT(*) FROM tracks')->fetchColumn()===2,'1.05');
$update=static fn($state,$v)=>$owner('revision_state',['note'=>$id,'state'=>$state,'version'=>$v]);
$update('deferred',1);
verify_revision(denied(fn()=>$update('resolved',1),409),'1.08');
$update('open',2);
verify_revision(denied(fn()=>$owner('revision_list',[],null,12),403)&&denied(fn()=>$owner('revision_list',[],null,13),403)&&
    denied(fn()=>$phone('revision_state',['id'=>$parent]),404)&&denied(fn()=>$owner('revision_add',['parent'=>$parent,'ordinal'=>8]),404),'1.10');
$edit=str_repeat('5',32);
$args=['edit'=>$edit,'note'=>$id,'version'=>3,'stamp'=>$list()['stamp'],'stem'=>1,'control'=>'volume','amount'=>-15,
    'start'=>77200,'end'=>80200,'from'=>$begin['from'],'frames'=>$begin['frames'],'checkpoint'=>8,'before'=>$mix,'after'=>$after,
    'peakA'=>510000,'peakB'=>483000,'rmsA'=>230000,'rmsB'=>192000,'original'=>$hash('a'),'changed'=>$hash('b'),
    'heard'=>true,'confirmed'=>true,'aligned'=>false];
$commit=static fn(array $override=[])=>$owner('revision_commit',$override+$args);
verify_revision(denied(fn()=>$commit(['before'=>str_repeat('c',64)]),409)&&denied(fn()=>$commit(['revision'=>'stale']),409),'2.04');
verify_revision(denied(fn()=>$commit(['stamp'=>'stale']),409)&&denied(fn()=>$commit(['heard'=>false]),422)&&
    denied(fn()=>$commit(['checkpoint'=>12]),409)&&!$list()['active'],'4.04');
verify_revision($commit()===$commit()&&denied(fn()=>$commit(['amount'=>-30]),409));
$change=static fn($op,$version,$key=null)=>$owner('revision_change',['edit'=>$key??$edit,'version'=>$version,'op'=>$op]);
verify_revision(!$list()['active']&&denied(fn()=>$change('learn',1),409));
$change('keep',1);$change('learn',2);
$learned=$list()['active'];
verify_revision(count($learned)===1&&$learned[0]['amount']===-15&&$learned[0]['stem']===1,'6.05');
$preferences=stem_revision_preferences($p,['id'=>11]);
verify_revision(count($preferences)===1&&!stem_revision_preferences($p,['id'=>12])&&$preferences[0]['title']==='Private sound test'&&
    $preferences[0]['start']===77200&&!str_contains(json_encode($preferences),'delete the track'),'6.06');
$change('pause',3);verify_revision(!$list()['active']);$change('resume',4);verify_revision($list()['active']===$learned);
$change('undo',5);verify_revision(!$list()['active']);$change('redo',6);verify_revision($list()['active']===$learned);
$change('forget',7);
verify_revision(!$list()['active']&&denied(fn()=>$change('resume',8),409)&&!stem_revision_preferences($p,['id'=>11]),'6.07');
$update('resolved',4);$update('open',5);
$new=str_repeat('6',32);
$commit(['edit'=>$new,'version'=>6]);
verify_revision((int)$p->query("SELECT COUNT(*) FROM stem_revision_edits WHERE note_id='$id'")->fetchColumn()===2,'6.03');
$pair=['edit'=>$new,'goal'=>'revision','source'=>$after]+$begin;
verify_revision(denied(fn()=>$owner('begin',['frames'=>19200]+$pair),409)&&denied(fn()=>$owner('begin',['source'=>$mix]+$pair),409));
$bad=$owner('begin',$pair)['id'];
$put($bad,0,'a');$put($bad,1,'a');
verify_revision(denied(fn()=>$owner('send',['id'=>$bad]),409)&&!$phone('inbox')['items'],'5.04');
$owner('delete',['id'=>$bad]);
if($push)vp3_phone_notification_choice_v1($p,$device,true);
foreach(['10','01','10','01'] as $i=>$order){
    $review=$owner('begin',$pair)['id'];$ref=['id'=>$review];
    $p->exec("UPDATE stem_master_reviews SET blind_order='$order' WHERE review_id='$review'");
    $put($review,0,'a');$put($review,1,'b');
    $sent=$owner('send',$ref);
    $source=['type'=>'mix_review','id'=>$review,'revision'=>1,'expires_epoch'=>$now+80000];
    $inbox=$phone('inbox')['items'];
    verify_revision($inbox[0]['pair']&&count($inbox)===1&&!$phone('inbox',[],'b')['items']);
    verify_revision(denied(fn()=>$phone('block',['slot'=>2,'part'=>0]+$ref),422));
    if($push&&$i===0){
        verify_revision($sent['notice']&&vp3_phone_push_source_target_v1($p,$device,$source,time())===['tab'=>'requests','mix_ref'=>$review]);
        $event=$p->query('SELECT * FROM vp3_phone_push_outbox_v1')->fetch();
        $p->exec("UPDATE vp3_phone_push_outbox_v1 SET state='accepted',send_started_epoch=$now WHERE source_id='$review'");
        $preview=vp3_phone_transaction_v1($p,static fn()=>vp3_phone_push_activity_preview_v1($p,$device,['event_ref'=>$event['event_ref']],$now,'',true));
        verify_revision(str_contains(json_encode($preview),'Compare A and B')&&!str_contains(json_encode([$event,$preview]),'delete the track')
            &&!str_contains(json_encode($preview),'Private sound test'),'5.08');
        vp3_phone_notification_choice_v1($p,$device,false);
    }
    if($i>0)verify_revision(!$sent['notice']);
    $vote=$ref+['confirmed'=>true,'slot'=>$i<2?0:$i,'notes'=>[]];
    verify_revision(denied(fn()=>$phone('vote',$vote),409));
    $get($review,2);
    $result=$phone('vote',$vote);
    verify_revision($result['winner']===($i<2?(int)$order[0]:$i)&&$result===$phone('vote',$vote));
    verify_revision(!$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn()&&
        !vp3_phone_push_source_target_v1($p,$device,$source,time())&&denied(fn()=>$owner('learning',$ref+['enabled'=>true,'was'=>false]),409));
    if($i===0)$change('keep',1,$new);
    if($i>0)verify_revision(denied(fn()=>$change('learn',2,$new),409));
    $owner('delete',$ref);
}
verify_revision(!$list()['active'],'5.07 5.10 6.04');
$expire=$owner('begin',$pair)['id'];$put($expire,0,'a');stem_master_expire($p,time()+3602);
verify_revision(!$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn());
$expire=$owner('begin',$pair)['id'];$put($expire,0,'a');$put($expire,1,'b');$owner('send',['id'=>$expire]);
$p->exec("UPDATE vp3_phone_devices_v1 SET token_hash='".str_repeat('9',64)."' WHERE id='$d'");
verify_revision(!stem_master_available($p,$p->query("SELECT * FROM stem_master_reviews WHERE review_id='$expire'")->fetch(),
    $p->query("SELECT * FROM vp3_phone_devices_v1 WHERE id='$d'")->fetch(),['id'=>11],time()));
stem_master_expire($p,time()+86402);
verify_revision(!$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn(),'5.09');
$owner('delete',['id'=>$parent]);
verify_revision(!$list()['items']&&!$p->query('SELECT COUNT(*) FROM stem_revision_edits')->fetchColumn(),'1.09');
verify_revision(!stem_soundbase_consent($p,11)['enabled']&&!$p->query('SELECT COUNT(*) FROM stem_listening_reviews')->fetchColumn(),'6.08');
echo 'STEM_REVISION_STORAGE=PASS '.$p->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
