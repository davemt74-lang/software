<?php
declare(strict_types=1);
// Start with a real Cloud consent exchange and private Chat fixture. The gateway is local to this test.
require __DIR__.'/fourbag-connect-v33.php';
require_once dirname(__DIR__).'/includes/fourbag-player-v1.php';

$revision=bin2hex(random_bytes(12));
$base=['id'=>$id,'as'=>'Westside Ace','active'=>true,'paused'=>false,'until'=>time()+3600,
    'rights'=>['results'=>'read'],'revision'=>$revision];
$lines=['19 games · 11 wins · 1 ties · 325 points','80.5% hits across 100 throws','35 High rank #2',
    '35 High · 31 points · win · 8/10 hits','Ten Frame · 32 points · solo · 9/12 hits','Do not display'];
$events=['2027-01-02 04:44 UTC · invite · pending','2027-01-02 03:05 UTC · message · completed',
    '2027-01-02 03:05 UTC · message · private preview','not a receipt'];
$kit=['build'=>'lean','wear'=>'jersey','color'=>'aqua','look'=>['shirt'=>'#111fff','mass'=>'78','label'=>'private'],
    'show'=>['signature'=>['private']]];
$character=['sex'=>'female','hand'=>'left','kit'=>$kit,'id'=>'private'];
$card=['receipts'=>$events,'character'=>$character,'results'=>$lines];
$status=$base+['player_card_v1'=>$card];
$sync=static fn(callable $send)=>vp3_fourbag_player_sync_v1($pdo,$one,17,170,$send);
$answer=$sync(static function($p)use($approved,$status,$pdo){
    scope_check(!$pdo->inTransaction()&&$p===['action'=>'status','token'=>$approved['token'],'player_card_v1'=>true],
        'One verified read and no open transaction on the extended gateway');
    return $status;
});
scope_check($answer['feed']['created']&&$answer['feed']['conversation_id']===142&&$answer['conversation_id']===170,
    'Existing connection announced in the private Main Feed from another private chat');
scope_check($answer['player']['character']['kit']['look']===['shirt'=>'#111fff']&&$answer['player']['name']==='Westside Ace'
    &&$answer['stats']['hits_pct']===80.5&&$answer['stats']['ranks'][0]['rank']===2&&count($answer['stats']['recent'])===2
    &&$answer['activity']===[['at'=>strtotime('2027-01-02 04:44 UTC'),'action'=>'invite','status'=>'pending'],
        ['at'=>strtotime('2027-01-02 03:05 UTC'),'action'=>'message','status'=>'completed']], 'Allowed fields and real receipt format');
foreach([$approved['token'],$id,$revision,'private','Do not display','signature','mass'] as $forbidden)
    if(str_contains(json_encode($answer),$forbidden))throw new RuntimeException('Non-public field left the endpoint');
$main=vp3_fourbag_player_sync_v1($pdo,$one,0,142,fn()=>$status);
scope_check($main['feed']['message_id']===$answer['feed']['message_id']&&!$main['feed']['created'],'Reload does not duplicate the post');
$actions=[];
$old=$sync(static function($p)use(&$actions,$base,$revision,$events,$lines){
    $actions[]=$p['action'];
    if($p['action']==='status')return $base;
    if($p['revision']!==$revision)throw new RuntimeException('Missing grant revision');
    return ['as'=>$base['as'],'lines'=>match($p['action']){'receipts'=>$events,'results'=>$lines}];
});
scope_check($actions===['status','receipts','results']&&$old['player']['character']===null&&$old['stats']===$answer['stats']
    &&$old['activity']===$answer['activity'],'Stock Fourbag supports stats and receipts without an invented character');
$off=$sync(fn()=>array_replace($status,['rights'=>['results'=>'off']]));
scope_check(!$off['results_allowed']&&!$off['player']['character']&&!$off['stats']&&$off['activity']===$old['activity'],
    'No appearance or scores without the results grant');
$partial=$sync(fn($p)=>$p['action']==='status'?$base:throw new VP3FourbagException33('private',503));
scope_check($partial['partial']&&!$partial['activity']&&!$partial['stats']&&$partial['linked'],'No invented stats on temporary failure');
$stale=$sync(fn($p)=>$p['action']==='status'?$base:throw new VP3FourbagException33('private',409));
scope_check(!$stale['linked']&&!$stale['player']&&!$stale['feed'],'Grant changed during a legacy read');
foreach([['id'=>'wrong'],['paused'=>true],['active'=>false],['until'=>time()-1]] as $change){
    $denied=$sync(fn()=>array_replace($status,$change));
    scope_check(!$denied['linked']&&!$denied['feed']&&!$denied['player']&&!$denied['activity'],'Inactive or mismatched link refused');
}
foreach([401=>'expired',403=>'paused',503=>'unavailable'] as $code=>$state){
    $failure=$sync(fn()=>throw new VP3FourbagException33('private',$code));
    scope_check($failure['state']===$state&&!$failure['linked']&&!$failure['feed']&&!$failure['stats'],'Safe gateway state '.$state);
}
$unexpected=static fn()=>throw new RuntimeException('Should not contact Fourbag');
foreach([[$one,17,171],[$one,0,170],[$one,17,9999],[$one+['participant_id'=>7],17,170],[$one,9999,0]] as [$user,$agent,$cid]){
    try{vp3_fourbag_player_sync_v1($pdo,$user,$agent,$cid,$unexpected);throw new RuntimeException('Invalid scope accepted');}
    catch(Vp3PrivateOwnerChatExceptionV1){}
}
scope_check(true,'Shared, mismatched, participant and unknown Chat or agent refused before remote access');
$disabled=$sync(static function()use($status){
    si_edit('connected-sites',['enabled'=>false]);
    return $status;
});
scope_check(!$disabled['enabled']&&$disabled['feed']&&!$disabled['player']&&!$disabled['stats']&&!$disabled['activity'],
    'Specialist disabled during request clears the private projection');
$minimal=$sync(static function($p)use($base){
    if(isset($p['player_card_v1'])||$p['action']!=='status')throw new RuntimeException('Disabled specialist read too much');
    return $base;
});
scope_check(!$minimal['enabled']&&!$minimal['player']&&$minimal['linked'],'Disabled specialist only checks account status');
si_edit('connected-sites',['enabled'=>true]);
$paused=$sync(static function()use($pdo,$status){
    $pdo->exec("UPDATE vp3_fourbag_v33 SET link_state='paused'");
    return $status;
});
scope_check($paused['state']==='paused'&&!$paused['player']&&!$paused['feed']&&$sync($unexpected)['state']==='paused',
    'Local pause during sync clears stale details');
$pdo->exec('DELETE FROM vp3_fourbag_v33');
scope_check($sync($unexpected)['state']==='off','No network request for disconnected player');
