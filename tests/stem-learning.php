<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/stem-learning.php';

// Both the table upgrade and the underlying inspection/decision lineage are
// exercised by the calling fixture. Do not create a second mock preference store.
function test_stem_learning(PDO $pdo,array $owner,Closure $send,array $target,string $run): void
{
    $page=static fn(string $view,array $opts=[])=>stem_library_page($pdo,$owner,['view'=>$view]+$opts);
    $edit=static fn(array $post)=>stem_learning_change($pdo,$owner,$post);
    $command=static fn(array $row,string $kind='decisions')=>['id'=>(string)$row['id'],'kind'=>$kind,'stamp'=>stem_learning_stamp($row)];
    foreach(['listening','references','inspections','decisions','learning'] as $view){
        foreach([2,3,9] as $uid)inspection_check(!stem_library_page($pdo,['id'=>$uid],['view'=>$view])['items'],'private catalog');
    }
    inspection_denied(fn()=>$page('listening',['item'=>'3']),404);
    inspection_denied(fn()=>$page('inspections',['item'=>$run,'track'=>12]),404);
    inspection_denied(fn()=>$page('references',['source'=>'3']),404);
    inspection_denied(fn()=>$page('invalid'),404);
    $local=$page('inspections',['item'=>$run])['items'][0];
    inspection_check(count($local['sources'])===3&&count($local['receipts'])===2,'full linked inspection and export receipts');
    $history=$page('listening')['items'];
    inspection_check(count($history)===4&&count($page('listening',['track'=>11])['items'])===3,'private cross-song history');
    $list=$page('decisions');
    $master=array_values(array_filter($list['items'],static fn($it)=>$it['decision']['source']==='master'))[0];
    $masterRow=static fn()=>$page('decisions',['item'=>$master['id']])['items'][0];
    inspection_check($master['comparison']['wav']===str_repeat('d',64)&&count($list['parents'])>0,'WAV and historical choice links');
    $proposal=$send($target,1,12);
    inspection_check(count($proposal['reasons'])===1&&!$proposal['reasons'][0]['sameSong']&&$proposal['reasons'][0]['weight']==1
        &&$proposal['reasons'][0]['choice']==='accept'&&$proposal['base']>0,'private explanation of match');
    $pause=$command($master)+['action'=>'pause'];
    $patterns=$page('learning')['items'];
    inspection_check(count($patterns)===1&&$patterns[0]['amounts']===[10]&&$patterns[0]['item']===$master['id'],'history and forgotten choices excluded');
    inspection_denied(fn()=>stem_learning_change($pdo,['id'=>9],$pause),404);
    inspection_denied(fn()=>$edit($pause+['user_id'=>1]),422);
    $pdo->exec('UPDATE tracks SET owner_user_id=3 WHERE id=11');
    inspection_denied(fn()=>$edit($pause),404);
    inspection_check($send($target,1,12)['count']===0,'ownership transfer removes previous influence');
    $pdo->exec('UPDATE tracks SET owner_user_id=1 WHERE id=11');
    $pdo->exec('UPDATE track_stems SET workspace_id=20 WHERE id=111');
    inspection_check(!$page('decisions')['items']&&!$send($target,1,12)['count'],'foreign stems suppress learning');
    $pdo->exec('UPDATE track_stems SET workspace_id=10 WHERE id=111');
    $edit($pause);
    inspection_check(!$page('learning')['items'],'patterns update on pause');
    inspection_check($masterRow()['decision']['paused']&&!$send($target,1,12)['count'],'pause affects suggestions');
    inspection_check(stem_correction_totals($pdo,['id'=>9])['initial']['accept']===0,'paused excluded from statistics');
    inspection_denied(fn()=>$edit($pause),409);
    $edit($command($masterRow())+['action'=>'resume']);
    inspection_check($send($target,1,12)===$proposal,'resuming restores weight');
    $preview=$edit($command($masterRow())+['action'=>'preview']);
    inspection_check($preview['count']===1&&$preview['songs']===1,'reset preview respects scope');
    inspection_denied(fn()=>$edit($command($masterRow())+['action'=>'reset','confirm'=>'stale']),409);
    inspection_check($send($target,1,12)===$proposal,'no partial reset');
    $admin=stem_correction_totals($pdo,['id'=>9]);
    inspection_check($admin['initial']['accept']===1&&$admin['issues']['peak']['accept']===1,'eligible aggregate');
    $pdo->beginTransaction();
    foreach(range(20,34) as $n){
        stem_soundbase_query($pdo,"INSERT INTO stem_listening_reviews
          (id,request_id,user_id,track_id,media_revision,consent_version,input_sha256,from_ms,frames,variant,model,state,created_at)
          VALUES(?,?,1,11,?,1,?,0,24000,'A','local','not_sent',123)",[$n,md5((string)$n),str_repeat('a',64),str_repeat('b',64)]);
    }
    $a=$page('listening');$b=$page('listening',['page'=>2]);
    inspection_check($a['more']&&!$b['more']&&count($b['items'])===7&&!array_intersect(array_column($a['items'],'id'),array_column($b['items'],'id')),'pagination');
    $pdo->rollBack();
    inspection_check(!stem_soundbase_consent($pdo,1)['enabled'],'no consent change');
    echo "STEM_LEARNING=PASS owner isolation, transfers, inspection, lineage, explanations, pause, resume, reset guard, pagination and metrics\n";
}
test_stem_learning($pdo,$owner,$send,$otherTarget,$run);
if(PHP_SAPI==='cli'&&defined('STEM_BROWSER_SNAPSHOT')){
    $pdo->exec('VACUUM INTO '.$pdo->quote(STEM_BROWSER_SNAPSHOT));
}
