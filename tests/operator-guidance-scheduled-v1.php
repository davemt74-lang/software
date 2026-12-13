<?php
declare(strict_types=1);

// The schedule fixture already holds a signed, consented call with a confirmed recording.
$usage=static fn()=>action('operator_review',['mode'=>'brief']+$guideTarget)['learning']['guidance'];
$disable=static fn()=>action('operator_review',['mode'=>'guidance','decision'=>'stop','revision'=>$guidePolicy['revision']]+$guideTarget);
$changeMethod=static fn()=>action('operator_review',['mode'=>'strategy','strategy_id'=>$guideStrategy['strategy_id'],'revision'=>1,
    'title'=>'Delivery details','approach'=>'New words.']+$guideTarget);
$guideModel=static function($speech,$history,$current)use($guideStrategy,$plan){
    c($current['approved_approach']===$guideStrategy['approach']&&$current['objectives']===$plan['objectives'],
        'only the saved approach is passed separately from original objectives');
    c(!str_contains(json_encode($current),'delivery fee'),'the private pause phrase does not reach the model');
    return ['ok'=>true,'answer'=>'Which day?'];
};
c($usage()['remaining']===1&&!str_contains($consented,$guideStrategy['approach']),'consent, opening and recording never spend a slot or speak the strategy');
$pdo->beginTransaction();
try{
    $verbatim=['SpeechResult'=>'Hello'];
    $guided=$answer('turn1',$verbatim,null,$guideModel);
    c(str_contains($guided,'Which day?')&&$usage()['state']==='spent','a consented turn claims exactly one conversation');
    c($answer('turn1',$verbatim)===$guided,'signed retry reuses the saved reply');
    $term=['SpeechResult'=>'Does the DELIVERY FEE vary?'];
    c(str_contains($answer('turn2',$term),'event=decision2'),'custom phrase holds for the owner without inference');
    $ownerChoice=vp3_operator_decision_pending_v1($pdo,$scope,$callTime+2);
    c(count($ownerChoice)===1&&$ownerChoice[0]['speech_text']===$term['SpeechResult'],'original private Chat receives the request');
    vp3_operator_decision_choose_v1($pdo,$scope,['decision_id'=>$ownerChoice[0]['public_id'],'choice'=>'discuss'],$callTime+2);
    c(str_contains($answer('decision2',[]),'event=turn3'),'one nonbinding continuation after intervention');
    c(str_contains($answer('turn3',$verbatim,null,$guideModel),'event=turn4'),'later replies use the same grant after the limit is spent');
    $answer('status',['CallStatus'=>'completed']);
    $public7=$pdo->query("SELECT call_public_id FROM phone_operator_carrier_attempts_v1 WHERE state='submitted'")->fetchColumn();
    $insight=action('operator_review',['mode'=>'load','call_id'=>$public7])['learning'];
    $notice7=$insight['guidance']['receipt'];
    c($notice7['replies']===2&&$notice7['pauses']===1&&$notice7['version']===$guideStrategy['version']&&$notice7['kind']==='scheduled',
        'a signed scheduled receipt counts distinct guided replies and interventions');
    c(!$insight['guidance']['stats']&&!$insight['lesson']['used'],'no automatic rating or reported strategy use');
    $feedback7=['mode'=>'learn','call_id'=>$public7,'binding'=>$guideTarget['binding']];
    $rate7=static fn(int $r,string $v)=>action('operator_review',$feedback7+['revision'=>$r,
        'goals'=>[['text'=>'Confirm a delivery day','status'=>$v],['text'=>'Fee','status'=>'unknown']]])['learning']['guidance'];
    c($rate7(0,'achieved')['stats']['scheduled']===['calls'=>1,'assessed'=>1,'achieved'=>1,'pauses'=>1],'only assessed objectives count');
    c($rate7(1,'partial')['stats']['scheduled']['achieved']===0,'corrections replace prior outcomes');
    $board=action('operator_review',['mode'=>'insights','number_id'=>$guideTarget['number_id']]);
    $detail=action('operator_review',['mode'=>'insights','number_id'=>$guideTarget['number_id']]+$feedback7);
    c(in_array($public7,array_column($board['contacts'],'call_id'),true)&&$detail['history'][0]['agent']
        &&$detail['guided']['scheduled']['pauses']===1&&!$detail['strategies'][0]['uses'],'dashboard counts a verified scheduled pause without crediting strategy use');
    $changeMethod();
    c(action('operator_review',['mode'=>'load','call_id'=>$public7])['learning']['guidance']['receipt']['title']==='Earlier approach',
        'a new approach cannot inherit an earlier receipt');
    $erased=action('operator_review',['mode'=>'forget','revision'=>2]+$feedback7)['learning']['guidance'];
    c(!$erased['stats']&&$erased['receipt']['replies']===2,'forget removes feedback without rewriting history');
}finally{$pdo->rollBack();}
foreach(['stop','edit','replace','replay','pending','failed','silent','late','wrong_kind','spent'] as $case7){
    $pdo->beginTransaction();
    try{
        $utterance=['SpeechResult'=>'Tuesday'];
        if(in_array($case7,['stop','edit','replace'],true)){
            $lateModel=static function()use($case7,$changeMethod,$disable,$guidePolicy,$guideTarget){
                if($case7==='stop')$disable();
                elseif($case7==='edit')$changeMethod();
                else action('operator_review',['mode'=>'guidance','decision'=>'approve','revision'=>$guidePolicy['revision'],
                    'method_key'=>$guidePolicy['method_key'],'call_kind'=>'both','call_limit'=>3]+$guideTarget);
                return ['ok'=>true,'answer'=>'Do not release me.'];
            };
            $lateReply=$answer('turn1',$utterance,null,$lateModel);
            $withheld=$pdo->query("SELECT COUNT(*) FROM phone_voice_turns_v140 WHERE state='withheld' AND response_text IS NULL")->fetchColumn();
            c($lateReply===$hangup&&(int)$withheld===1,'withdrawal or replacement during inference withholds the original response');
        }elseif($case7==='replay'){
            $answer('turn1',$utterance,null,$guideModel);$disable();
            c($answer('turn1',$utterance)===$hangup&&$answer('turn2',$utterance)===$hangup,'revocation blocks cached and subsequent turns');
        }elseif($case7==='pending'){
            $answer('turn1',['SpeechResult'=>'delivery fee']);$disable();
            c(!vp3_operator_decision_pending_v1($pdo,$scope,$callTime+2),'revocation closes the pending decision card');
            c($answer('decision1',[])===$hangup,'revocation blocks pending intervention');
        }elseif($case7==='failed'){
            $answer('turn1',$utterance,null,static fn()=>['ok'=>false]);
            c((int)$pdo->query('SELECT replies FROM phone_call_guidance_uses_v1')->fetchColumn()===0,'failure is not a guided reply');
        }elseif($case7==='silent'){
            $answer('turn1',[]);
            c($usage()['remaining']===1,'silence does not use up the grant');
        }else{
            if($case7==='late')action('operator_review',['mode'=>'guidance','decision'=>'approve','revision'=>$guidePolicy['revision'],
                'method_key'=>$guidePolicy['method_key'],'call_kind'=>'scheduled','call_limit'=>1]+$guideTarget);
            elseif($case7==='wrong_kind')$pdo->exec("UPDATE phone_call_guidance_v1 SET call_kind='automatic'");
            else $pdo->exec('UPDATE phone_call_guidance_v1 SET started_count=call_limit');
            $plain=$answer('turn1',$utterance,null,static fn($s,$h,$c)=>['ok'=>!isset($c['approved_approach']),'answer'=>'Ordinary reply.']);
            c(str_contains($plain,'Ordinary reply.')&&!(int)$pdo->query('SELECT count(*) FROM phone_call_guidance_uses_v1')->fetchColumn(),
                'approvals exclude in-flight, out-of-scope and over-limit calls');
        }
    }finally{$pdo->rollBack();}
}
$disable();
action('operator_review',['mode'=>'remove_strategy','strategy_id'=>$guideStrategy['strategy_id'],'revision'=>1]+$guideTarget);
echo "PASS approved guidance, custom pause, bounded use, intervention, replay, revocation, correction and erasure\n";
