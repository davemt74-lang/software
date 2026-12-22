<?php
declare(strict_types=1);
// Prepare and authorize an actual weekly call, reserve it, then lose the carrier reply.
$argv[1]='timeout';
require __DIR__.'/operator-schedule-calendar-v1.php';
require_once dirname(__DIR__).'/includes/agent-ob1-commitments-v4.php';
require_once dirname(__DIR__).'/includes/agent-coordination-work-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-source-registry-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
$binding=['agent_id'=>0,'conversation_id'=>11,'revision'=>str_repeat('4',32),'enabled'=>true];
$native=user();
$start=$callTime+2400;
$calendar='planning:calendar:event:962@'.gmdate('Ymd\THis\Z',$start);
$mail='gmail:'.hash('sha256','venue-change');
$task='office:task:976';
$source=static fn($id,$ref)=>['specialist'=>$id,'ref'=>$ref,'title'=>'Mercury Ensemble rehearsal',
    'revision'=>hash('sha256','native-'.$ref),'status'=>'ready','summary'=>'','next_step'=>'','priority'=>'normal'];
$items=[
    $task=>$source('tasks',$task)+['owner_setup'=>true],
    $calendar=>$source('planning',$calendar)+['start_at'=>gmdate(DATE_ATOM,$start),'end_at'=>gmdate(DATE_ATOM,$start+3600),
        'timezone'=>'America/Phoenix','preparation_minutes'=>vp3_ob1_preparation_v4('Travel 20 min, Setup 30 minutes')],
    $mail=>['status'=>'open','source_action'=>['generation'=>1],'summary'=>'The venue changed.']+$source('gmail',$mail)
];
$routes=array_map(static fn(array $item)=>['specialist'=>$item['specialist'],'action'=>'ask'],$items);
$proposal=vp3_ob1_adjustments_v4($items,$routes,$callTime)[$calendar];
$inspect=static fn()=>vp3_ob1_callback_v4($pdo,$native,$binding,$proposal['window']);
$stale=$inspect();
c($stale['state']==='unconfirmed'&&strlen($stale['proof'])===64,'the original uncertain carrier receipt follows the changed appointment');
$access=vp3_specialist_cycle_access_v1($pdo,$native);
$decision=vp3_ob1_judge_v4($pdo,$native,$binding,$proposal,$access,$callTime);
c($decision['callback']==='unconfirmed'&&count($decision['sources'])===3&&$decision['window']['late']===10,
    'OB1 combines the open owner task, new venue, moved occurrence and actual Operator outcome');
$before=$pdo->query("SELECT * FROM phone_operator_carrier_attempts_v1")->fetchAll();
$redial=static function()use(&$sent){++$sent;throw new RuntimeException('A second submission is unsafe.');};
vp3_operator_dispatch_tick_v1($pdo,$redial,$callTime+3600);
c(vp3_operator_carrier_attempt_v1($pdo,1,$eventId,$callTime,$redial,$callTime+3600)==='uncertain'&&$sent===1
    &&$inspect()===$stale&&$pdo->query("SELECT * FROM phone_operator_carrier_attempts_v1")->fetchAll()===$before,
    'a later worker and direct retry cannot bypass the carrier claim on window or lease expiry');
$pdo->beginTransaction();
$pdo->exec("UPDATE phone_operator_scheduled_assignments_v1 SET revision=revision+1,next_due_epoch=0");
c($inspect()['state']==='none','a different assignment cannot claim the old callback');
$pdo->rollBack();
$pdo->beginTransaction();
$pdo->prepare("UPDATE user_calendar_events SET description='Different purpose' WHERE id=?")->execute([$eventId]);
c($inspect()['state']==='none','an edited purpose invalidates callback context');
$pdo->rollBack();
$pdo->beginTransaction();
$pdo->exec("UPDATE phone_operator_carrier_attempts_v1 SET state='submitting'");
c($inspect()['state']==='unconfirmed','an interrupted carrier request stays unconfirmed');
$pdo->rollBack();
$window=$proposal['window'];
$window['depart']=$window['start']=$callTime+604800;
$window['end']=$window['start']+3600;
$future=vp3_ob1_callback_v4($pdo,$native,$binding,$window);
c($future['state']==='choose_time'&&str_contains(vp3_ob1_advice_v4(10,$future['state']),'Choose a new call time'),
    'the next approved occurrence offers an owner choice without a replacement call');
echo "OB1_CALLBACK_V4=PASS\n";
