<?php
declare(strict_types=1);
(static function()use($pdo,$production,$reviewReplacement,$reviewOther,$otherReview,$callProduction,$card):void{
    $r=['id'=>$reviewReplacement,'operation_id'=>bin2hex(random_bytes(16)),'expected_revision'=>$card(2,$reviewReplacement)['revision'],
        'destination'=>'Client portal','receipt_url'=>'https://example.test/receipt','delivered_epoch'=>time()-60,'confirmed'=>true];
    $read=static fn(int $who,string $action,array $f)=>vp3_desk_call_v1($pdo,$who,$action,$f,static fn()=>true);
    $signals=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM vp3_desk_video_review_signals_v1')->fetchColumn();
    $before=$signals();
    video_export_reject(fn()=>$callProduction(1,'video_record_delivery',$r),403,'only the production owner records a delivery');
    video_export_reject(fn()=>$callProduction(2,'video_record_delivery',array_replace($r,['confirmed'=>false])),422,'recording a delivery requires actual delivery confirmation');
    video_export_reject(fn()=>$callProduction(2,'video_record_delivery',array_replace($r,['receipt_url'=>'ftp://example.test/receipt'])),422,'delivery links use HTTP or HTTPS');
    $first=$callProduction(2,'video_record_delivery',$r);
    video_export_check($callProduction(2,'video_record_delivery',$r)['replayed'],'retrying a delivery does not append another receipt');
    $second=$callProduction(2,'video_record_delivery',array_replace($r,['operation_id'=>bin2hex(random_bytes(16)),'destination'=>'Customer archive','receipt_url'=>'']));
    $items=$read(2,'delivery_history',['production_id'=>$production,'id'=>$reviewReplacement])['items'];
    video_export_check(count($items)===2&&$first['receipt_id']!==$second['receipt_id']&&array_sum(array_column($items,'actor_id'))===4&&$signals()===$before,'two actual destinations retain independent, attributed receipts without a duplicate Chat event');
    $scoped=$read(2,'video_review_queue',['production_id'=>$reviewOther,'filter'=>'pending','delivery_id'=>$otherReview])['items'];
    video_export_check(count($scoped)===1&&$scoped[0]['id']===$otherReview&&!$read(2,'video_review_queue',['production_id'=>$production,'filter'=>'pending','delivery_id'=>$otherReview])['items'],'Review Inbox enforces both the selected production and exact cut');
    $other=$r;$other['id']=$otherReview;$other['production_id']=$reviewOther;$other['expected_revision']=$scoped[0]['revision'];$other['operation_id']=bin2hex(random_bytes(16));
    video_export_reject(fn()=>$callProduction(2,'video_record_delivery',$other),409,'a pending replacement cannot be recorded as delivered');
    vp3_desk_q_v1($pdo,"UPDATE vp3_desk_video_deliveries_v1 SET review_state='previously_approved' WHERE node_id=?",[$reviewReplacement]);
    video_export_check(count($read(2,'delivery_history',['production_id'=>$production,'id'=>$reviewReplacement])['items'])===2,'delivery history stays with the exact superseded version');
    video_export_reject(fn()=>$callProduction(2,'video_record_delivery',array_replace($r,['operation_id'=>bin2hex(random_bytes(16))])),409,'a superseded cut cannot receive a new delivery record');
    vp3_desk_q_v1($pdo,"UPDATE vp3_desk_video_deliveries_v1 SET review_state='approved' WHERE node_id=?",[$reviewReplacement]);
})();
