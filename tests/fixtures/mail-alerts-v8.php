<?php
declare(strict_types=1);

// The same device, selected agent, mailbox, Main Feed and subscription as
// the live arrival test above. Do not contact a provider.
(static function()use($pdo,$owner,$feed,$clock,$deviceId,$token,$arrival,$exchange,&$wires,$mainSub,$subscription):void{
    $pdo->exec("UPDATE agent_connection_gmail_inbox_v1 SET rules_json='{\"triage_enabled\":true,\"senders\":[\"vip@example.test\"]}' WHERE owner_user_id=1");
    $mailbox=agent_connection_gmail_inbox_bound_scope_v1($pdo,$owner);
    $policy=$mailbox['policy'];
    $device=vp3_phone_row_v1($pdo,1,$deviceId);
    $scans=[];
    $outbox=static fn()=> $pdo->query("SELECT o.*,i.source_id AS chat_id FROM vp3_phone_push_outbox_v1 o
        JOIN vp3_phone_agent_items_v1 i ON i.item_ref=o.source_id WHERE i.source_kind='gmail_arrival'")->fetchAll();
    $before=count($outbox());
    foreach([1,2] as $scan){
        if($scan===2){
            $pdo->exec("UPDATE agent_connection_gmail_inbox_v1 SET rules_json='{\"triage_enabled\":true,\"content_analysis\":true,\"senders\":[\"vip@example.test\"]}' WHERE owner_user_id=1");
            $mailbox=agent_connection_gmail_inbox_bound_scope_v1($pdo,$owner);
            $policy=$mailbox['policy'];
        }
        $at=$clock+34+$scan;
        $start=(int)$pdo->query('SELECT MAX(id) FROM chat_messages')->fetchColumn();
        $messages=[];
        foreach([1,2,3] as $index){
            $message=['message_id'=>'mail_'.$scan.'_'.$index,'subject'=>'Private arrival '.$index,
                'from'=>$index===1?'vip@example.test':'ordinary@example.test']+$arrival;
            $message['priority_matches']=agent_connection_gmail_inbox_priority_matches_v1($message,$policy['rules']);
            $messages[]=$message;
        }
        $report=['at'=>gmdate('Y-m-d H:i:s',$at),'total'=>3,'priority_count'=>1,'arrival_list'=>true,
            'items'=>array_map('agent_connection_gmail_inbox_saved_item_v1',$messages)];
        $report['items'][0]['preview_enc']=ai_encrypt_secret('The studio is booked for Friday.');
        $digest=null;
        vp3_gmail_scan_bind_v8($policy,$report,$digest);
        $retry=$report;
        $retry['items']=array_map('agent_connection_gmail_inbox_saved_item_v1',array_reverse($messages));
        vp3_gmail_scan_bind_v8($policy,$retry,$digest);
        pas_check($report['scan_v8']===$retry['scan_v8'],'Membership is independent of encryption randomness and ordering');
        agent_commerce_atomic_pa2($pdo,static function()use($pdo,$mailbox,$policy,$report):void{
            agent_connection_gmail_inbox_batch_save_v1($pdo,$policy,json_encode($report,JSON_THROW_ON_ERROR));
            agent_connection_gmail_inbox_update_post_v1($pdo,$mailbox,7,11);
        });
        $pdo->prepare('UPDATE chat_messages SET created_at=? WHERE id>?')->execute([gmdate('Y-m-d H:i:s',$at),$start]);
        $posts=$pdo->query("SELECT * FROM chat_messages WHERE id>$start AND conversation_id=11 ORDER BY id")->fetchAll();
        $ids=array_column($posts,'id');
        $captions=[];
        foreach($posts as $post){
            $context=json_decode($post['context_json'],true);
            $meta=$context['gmail_scan_v8'];
            pas_check($meta['id']===$report['scan_v8']['id']&&$meta['count']===3,'Each card carries the same authorized scan and count');
            $body=vp3_main_push_caption_v1($pdo,$owner,$feed,$post,$at+1);
            $detail=vp3_main_push_caption_v1($pdo,$owner,$feed,$post,$at+1,true);
            pas_check($body===null?$detail===null:(str_contains($detail,'3 new emails')&&str_contains($detail,'Private arrival')
                &&str_contains($detail,'@example.test')&&mb_strlen($detail)<=160),
                'Detail changes the same authorized scan alert without promoting a second Gmail card');
            if($body!==null)pas_check(str_contains($detail,'vip@example.test')&&str_contains($detail,'+2 more')
                &&str_contains($detail,'The studio is booked for Friday.')===($scan===2),
                'Only the current content analysis setting authorizes a saved priority excerpt');
            if($body!==null)$captions[$post['id']]=$body;
        }
        pas_check(count($ids)===2&&array_values($captions)===['3 new emails in Gmail.'],'One Main Feed alert covers three messages in two separate cards');
        $scans[]=$report['scan_v8']['id'];
        vp3_phone_gmail_alerts_v1($pdo,1,7,array_reverse($ids),$at+1);
        vp3_phone_gmail_alerts_v1($pdo,1,7,$ids,$at+1);
        vp3_phone_agent_workspace_sweep_v1($pdo,$at+2,1);
        $alerts=$outbox();
        $current=array_values(array_filter($alerts,static fn($row)=>in_array($row['chat_id'],$ids)));
        pas_check(count($alerts)===$before+$scan&&count($current)===1&&isset($captions[$current[0]['chat_id']]),
            'Direct delivery and repeat sweep select the same single phone alert and thread link');
        $prior=count($wires);
        $session=$_SESSION;
        unset($_SESSION);
        $deliver=static fn(array $sub,array $vapid,string $payload,array $options):array=>
            vp3_phone_push_worker_send_v1($pdo,$sub,$vapid,$payload,$options,$exchange,static fn()=>$at+2);
        $result=vp3_phone_push_delivery_run_v1($pdo,1,'vp3_phone_push_source_current_v1',$deliver,$at+2,null,null,$current[0]['event_ref']);
        pas_check(($result['states']['accepted']??0)===1&&vp3_main_push_tick_v1($pdo,$at+2,$exchange)==='accepted'
            &&vp3_main_push_tick_v1($pdo,$at+3,$exchange)==='idle'&&count($wires)===$prior+2
            &&$wires[$prior]['endpoint']===$subscription['endpoint']&&$wires[$prior+1]['endpoint']===$mainSub['endpoint'],
            'One encrypted request per entitled destination with no Chat session');
        $_SESSION=$session;
        $preview=agent_commerce_atomic_pa2($pdo,static fn()=>vp3_phone_push_activity_preview_v1($pdo,$device,['event_ref'=>$current[0]['event_ref']],$at+2,$token,true));
        pas_check(($preview['activity_preview']??null)===['title'=>'Main personal Agent','body'=>'3 new emails in Gmail.'],
            'The named agent and count appear once without a private subject');
    }
    pas_check(count(array_unique($scans))===2,'Two new scans have two different identities');
})();
