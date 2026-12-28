<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/includes/agent-specialist-starters-v1.php';
(static function():void{
    $roles=[];
    foreach(VP3_SPECIALIST_STARTERS_V1 as $ref=>$starter){
        $role=$starter['specialist'];
        $roles[$role]=true;
        $question=$starter['question'];
        $label=vp3_specialist_catalog_v1()[$role]['label'];
        $read=['goal'=>['tool'=>'coordination.review','primary'=>'casual:'.$ref],
            'message'=>['message'=>$question],
            'context'=>['initiative_output'=>['type'=>'initiative_coordination','question'=>$question]]];
        foreach([true,false] as $preview){
            $text=vp3_alert_initiative_v1($read,$role,$preview);
            scope_check($text===$label.' · '.$question&&mb_strlen($text)<=160,
                $label.' uses the saved public starter in '.($preview?'preview':'action').' mode.');
        }
        $read['context']['initiative_output']['question']=$read['message']['message']='Private change for tomorrow?';
        scope_check(!str_contains(vp3_alert_initiative_v1($read,$role,false),'Private change')
            &&vp3_alert_initiative_v1($read,$role,true)===$label.' · Private change for tomorrow?',
            $label.' honors the preview setting for a personalized question.');
    }
    scope_check(count($roles)===28,'All 28 starter specialists are covered.');
    $read=['goal'=>['tool'=>'coordination.review','primary'=>'annotation:note:72'],
        'message'=>['message'=>'Open the report.'],
        'context'=>['initiative_output'=>['type'=>'initiative_coordination','title'=>'Studio equipment quote',
            'summary'=>'Check delivery by Friday','next_step'=>'Review the order']]];
    scope_check(vp3_alert_initiative_v1($read,'annotation',true)==='Annotation · Studio equipment quote · Check delivery by Friday · Review the order'
        &&!str_contains(vp3_alert_initiative_v1($read,'annotation',false),'Friday'),
        'Annotation includes the actual finding and next step only with permission.');
    $read['context']['initiative_output']=['type'=>'initiative_brainstorm_report',
        'ideas'=>[['objective'=>'Compare microphone stands','rationale'=>'Free up desk space']]];
    scope_check(vp3_alert_initiative_v1($read,'brainstorm',true)==='Brainstorm · Compare microphone stands · Free up desk space',
        'An actual Brainstorm idea leads with its objective and rationale.');
    $read['context']['initiative_output']=['type'=>'initiative_image_concept','prompt'=>'A desert observatory at dusk'];
    scope_check(str_contains(vp3_alert_initiative_v1($read,'image-generator',true),'A desert observatory at dusk'),
        'Image concepts show the current prompt.');
    $mail=['category'=>'reply','from'=>'Ava <ava@example.test>','subject'=>'Friday rehearsal',
        'preview'=>'<b>Bring the piano.</b> https://example.test/?token=hidden','triage'=>['due_date'=>'Friday']];
    $text=vp3_alert_mail_preview_v1([$mail],1,true);
    scope_check(str_contains($text,'Priority · Reply')&&str_contains($text,'Ava ava@example.test — Friday rehearsal')
        &&str_contains($text,'Due Friday · Bring the piano.')&&!str_contains($text,'token')&&!str_contains($text,'<'),
        'Gmail includes the authorized sender, subject, priority, reply, due date and excerpt.');
    $mail['subject']='One-time login code';
    $mail['preview']='Enter 872 394 to continue.';
    scope_check(!str_contains(vp3_alert_mail_preview_v1([$mail],1,false),'872'),'Login codes in a separate snippet are withheld.');
    $mail['subject']=str_repeat('🎵',170);
    $text=vp3_alert_mail_preview_v1([$mail,$mail,$mail],7,false);
    scope_check(mb_check_encoding($text,'UTF-8')&&mb_strlen($text)<=160&&str_contains($text,'7 new emails')
        &&str_ends_with($text,'+4 more'),'Unicode digests preserve the scan count and remaining message count.');
})();
