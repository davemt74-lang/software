<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/stem-learning.php';
function check_reference_learning(PDO $pdo,array $owner,array $admin,int $first,int $second,string $asset,string $next,string $bytes): void
{
    $refs=static fn(array $query=[])=>stem_library_page($pdo,$owner,['view'=>'references']+$query);
    $row=static fn(int $id)=>$refs(['item'=>(string)$id])['items'][0];
    $request=static fn(int $id,string $action)=>['action'=>$action,'id'=>(string)$id,'kind'=>'references','stamp'=>stem_learning_stamp($row($id))];
    $apply=static fn(array $input)=>stem_learning_change($pdo,$owner,$input);
    $plan=static fn()=>stem_soundbase_history($pdo,1,11)['reviews'][0];
    $review=stem_soundbase_query($pdo,'SELECT * FROM stem_listening_reviews WHERE id=?',[$second])->fetch(PDO::FETCH_ASSOC);
    $p=static fn()=>stem_soundbase_plan($pdo,$review);
    $items=$refs(['source'=>$first]);
    check_sound(count($items['items'])===1&&(int)$items['items'][0]['id']===$second&&$items['parents'][$first]['recipe']==='center','two-way lineage');
    check_sound(!str_contains(json_encode($items),'Secret filename')&&!isset($items['items'][0]['content']),'no path or audio in projection');
    $pause=$request($first,'pause');
    foreach([2,3,9] as $uid)sound_denied(fn()=>stem_learning_change($pdo,['id'=>$uid],$pause),404);
    $apply($pause);
    check_sound(!stem_learning_patterns($pdo,$owner),'paused vote omitted');
    check_sound($p()['learned_from']===null&&$row($first)['paused_at']&&stem_soundbase_report($pdo,$admin)['summary']['preferred']===0,'paused vote stops learning and admin counts');
    sound_denied(fn()=>$apply($pause),409);
    $apply($request($first,'resume'));
    check_sound(stem_learning_patterns($pdo,$owner)[0]['recipe']==='center','restored vote in private patterns');
    check_sound($p()['learned_from']===$first,'vote restored');
    stem_soundbase_asset($pdo,1,11,$next,'vote',-1);
    $outcomes=array_column(stem_soundbase_report($pdo,$admin)['outcomes'],null,'basis');
    check_sound((int)$outcomes['initial']['preferred']===1&&(int)$outcomes['learned']['avoided']===1,'grouped feedback per basis');
    $before=$apply($request($first,'preview'));
    check_sound($before['count']===2&&$before['songs']===1,'matching choices');
    $apply($request($second,'forget'));
    sound_denied(fn()=>$apply($request($first,'reset')+['confirm'=>$before['confirm']]),409);
    check_sound($p()['learned_from']===$first,'stale group reset is atomic');
    stem_soundbase_asset($pdo,1,11,$next,'vote',-1);
    $fresh=$apply($request($first,'preview'));
    $reset=$request($first,'reset')+['confirm'=>$fresh['confirm']];
    check_sound($apply($reset)['changed']===2&&!$p()['learned_from'],'reset clears older preferences as well');
    sound_denied(fn()=>$apply($reset),404);
    check_sound(stem_soundbase_asset($pdo,1,11,$next,'download')===$bytes&&(int)$plan()['learned_from']===$first,'reset preserves asset and original lineage');
    stem_soundbase_asset($pdo,1,11,$asset,'vote',1);
    $pdo->exec('UPDATE tracks SET owner_user_id=2 WHERE id=11');
    check_sound(!$p()['learned_from']&&!$refs()['items'],'transferred song hidden and ineligible');
    $pdo->exec('UPDATE tracks SET owner_user_id=1 WHERE id=11');
    check_sound(stem_soundbase_consent($pdo,1)['version']===3,'learning never changes consent');
    echo "STEM_LEARNING_REFERENCES=PASS real WAV, feedback lineage, pause, forget, reset, concurrent changes and consent\n";
}
check_reference_learning($pdo,$owner,$admin,$id,$id2,$asset,$second,$bytes);
