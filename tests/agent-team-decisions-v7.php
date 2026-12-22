<?php
declare(strict_types=1);

// Exercise the production decision functions using only controlled source envelopes.
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
foreach(['agent-ob1-commitments-v4','agent-coordination-work-v1','agent-coordination-rules-v1',
    'agent-evidence-review-v5'] as $file)require_once dirname(__DIR__).'/includes/'.$file.'.php';

$passed=[];
$check=static function(string $name,bool $ok)use(&$passed):void{
    if(!$ok)throw new RuntimeException($name);
    $passed[]=$name;
};
$now=time();
$topic='Orchard vendor rehearsal';
$task='office:task:701';
$mail='gmail:'.hash('sha256','mail');
$event='planning:calendar:event:702@'.gmdate('Ymd\THis\Z',$now+2400);
$items=[];
foreach([$task=>'tasks',$event=>'planning',$mail=>'gmail'] as $ref=>$role){
    $items[$ref]=['ref'=>$ref,'revision'=>hash('sha256',$ref),'specialist'=>$role,
        'status'=>'ready','title'=>$topic,'summary'=>'','next_step'=>''];
}
$items[$task]['owner_setup']=true;
$items[$event]+=['start_at'=>gmdate(DATE_ATOM,$now+2400),'end_at'=>gmdate(DATE_ATOM,$now+6000),
    'timezone'=>'America/Phoenix','preparation_minutes'=>['travel'=>20,'setup'=>30]];
$items[$mail]['status']='open';
$items[$mail]['summary']='The venue moved to a new location.';
$items[$mail]['source_action']=['generation'=>1];
$routes=array_map(static fn($item)=>['specialist'=>$item['specialist'],'action'=>'ask'],$items);
$decide=static fn($set,$access=null)=>vp3_ob1_adjustments_v4($set,$access??$routes,$now);
$base=$decide($items);
$check('decision',count($base)===1&&$base[$event]['can_alert']&&$base[$event]['window']['late']===10
    &&count($base[$event]['sources'])===3);
$orders=0;
foreach($items as $a=>$first)foreach($items as $b=>$second)if($a!==$b){
    $permutation=[$a=>$first,$b=>$second]+$items;
    if($decide($permutation)===$base)$orders++;
}
$check('order',$orders===6);
$without=0;$private=0;
foreach($items as $ref=>$row){
    if(!$decide(array_diff_key($items,[$ref=>1])))$without++;
    $muted=$routes;$muted[$ref]['action']='watch';
    if(($decide($items,$muted)[$event]['can_alert']??null)===false)$private++;
}
$check('missing',$without===3);
$check('consent',$private===3);
$copy=$items;$copy[$task]['canonical_ref']=$mail;
$check('independence',!$decide($copy));
$second='gmail:'.hash('sha256','other');
$other=array_replace($items[$mail],['ref'=>$second,'revision'=>hash('sha256',$second),
    'summary'=>'The vendor relocated to a different venue.']);
$disputed=$items+[$second=>$other];
$allowed=$routes+[$second=>$routes[$mail]];
$check('dispute',!$decide($disputed,$allowed)&&!$decide(array_reverse($disputed,true),$allowed));
$disputed[$second]['history_only']=true;
$check('resolved',$decide($disputed,$allowed)===$base);
$copy=$items;$copy[$mail]['summary']='Correction. The venue has not moved.';
$check('correction',!$decide($copy));

$slot=static fn($title,$start,$end)=>['kind'=>'calendar','title'=>$title,'review_window'=>[
    'start_at_utc'=>gmdate('Y-m-d H:i:s',$now+$start),'end_at_utc'=>gmdate('Y-m-d H:i:s',$now+$end)]];
$slots=['early'=>$slot($topic,1200,4800),'priority'=>$slot('Medical appointment',1500,2400),
    'short'=>$slot($topic,5400,8999),'clear'=>$slot($topic,9000,12600)];
$plan=static fn($set)=>vp3_review_windows_v5($set,vp3_review_subject_v5($topic),$now);
$check('priority',($plan($slots)['candidate']??null)==='clear'&&$plan($slots)===$plan(array_reverse($slots,true))
    &&($plan(array_diff_key($slots,['priority'=>1]))['candidate']??null)==='early');
$slots['urgent']=$slot('New urgent hold',12599,13100);
$check('replan',$plan($slots)['status']==='gap');
echo 'TEAM7 '.json_encode(['checks'=>$passed,'orders'=>$orders],JSON_THROW_ON_ERROR).PHP_EOL;
