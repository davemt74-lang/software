<?php
declare(strict_types=1);

require_once __DIR__.'/agent-top-of-mind-v1.php';
require_once __DIR__.'/agent-coordination-schedule-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/specialist-events-v1.php';

function vp3_finding_report_reason_v1(?string $reason): string
{
    return match($reason){
        'already_handled','already_offered'=>'The scan found prior handling and skipped another handoff.',
        'shared_question'=>'Grouped with the same owner decision from another specialist.',
        'queued'=>'Queued a handoff.',
        'existing_handoff','handoff_pending'=>'Left the existing handoff in progress.',
        'quiet_chat_required','owner_turn_pending','recent_proactive_post','playing','cooldown','transcript_pacing'=>'Deferred this handoff for Chat timing.',
        'new_activity_required','next_scan'=>'Left this finding for a later scan.',
        'dedupe_conflicts'=>'Skipped a conflicting handoff.',
        'handoff_failed'=>'The handoff failed.',
        'handoff_cancelled'=>'The handoff was cancelled.',
        'handoff_paused'=>'The handoff was paused.',
        'route_unavailable'=>'The delivery route was unavailable.',
        'transcript_history'=>'Kept the finding in transcript history.',
        'native_presentation'=>'Left presentation to the specialist.',
        'observe_only'=>'Checked the source during an observation-only scan.',
        default=>'',
    };
}

function vp3_finding_report_v1(PDO $pdo,array $user,int $agent,int $cid,string $family): array
{
    if($cid<1||$agent<0||!in_array($family,VP3_COORDINATION_REPORT_FAMILIES_V1,true)
        ||vp3_participant_scope_v1()!==null)throw new RuntimeException('Report unavailable.',403);
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$cid,$family):array{
        $scope=vp3_agent_activity_scope_v1($pdo,$user,$agent,$cid);
        $live=$scope['user'];
        $binding=vp3_initiative_policy_v1($live,$agent);
        $authorize=static function()use($pdo,$live,$binding,$agent,$cid,$scope):void{
            $owner=vp3_initiative_access_v1($pdo,$live,$binding);
            if($binding['conversation_id']!==$cid||!has_permission('chat.access',$owner)
                ||!vp3_agent_chat_conversation_v380($pdo,$cid,(int)$owner['id'],$scope['agent'])){
                throw new RuntimeException('Report unavailable.',403);
            }
        };
        $authorize();
        $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_assert_v1($pdo,$live,$family));
        $scan=vp3_coordination_scan_checkpoint_v1($live,$binding,$family);
        $snapshot=vp3_coordination_sources_v1($pdo,$live,$binding,specialistOnly:$family,officeBefore:$scan['office_before']??0,findingReport:true);
        $items=vp3_coordination_scan_items_v1($snapshot,[$family]);
        $holds=vp3_finding_holds_v1($pdo,$live,$binding);
        $rules=vp3_coordination_rules_v1($pdo,$live,$agent);
        $receipts=[];
        foreach(array_chunk(array_column($items,'revision','ref'),32,true) as $versions){
            foreach(vp3_coordination_visible_v1($pdo,$live,$agent,$cid,$versions) as $receipt){
                foreach($receipt['shared_revisions']??[] as $shared=>$revision){
                    if(($versions[$shared]??null)===$revision)$receipts[$shared]??=$receipt;
                }
                $ref=$receipt['source_ref'];
                if(isset($versions[$ref])&&$receipt['source_revision']===$versions[$ref]){
                    $receipts[$ref]??=$receipt;
                }
            }
        }
        $rows=[];
        $labels=array_column(vp3_specialist_catalog_v1(),'label','id');
        foreach($items as $ref=>$item){
            $token=hash('sha256',$ref."\0".$item['revision']);
            $decision=$scan['findings'][$token]??[];
            $receipt=$receipts[$ref]??[];
            $message=(int)($receipt['message_id']??$item['legacy_message_id']??0);
            $action=VP3_COORDINATION_RULE_ACTIONS_V1[$decision[0]??'']??'';
            $outcome=vp3_finding_report_reason_v1($decision[1]??null);
            if($outcome==='')$outcome=match($decision[0]??null){
                'watch'=>'Kept this finding in Top of Mind.',
                'prepare'=>'Selected private preparation.',
                default=>'No scan decision is recorded for this version.',
            };
            $delivery=$message?'Posted in Chat.':match($receipt['delivery']??null){
                'private'=>'Prepared a private result.', 'pending'=>'Chat delivery is pending.',
                'withheld'=>'Chat delivery was withheld.', default=>'No exact Chat post could be verified.',
            };
            $route=vp3_coordination_item_route_v1($rules,$item);
            $timeline=$item['timeline']??[];
            if($decision)$timeline['Last scan of this version']=$scan['at'];
            if($message){
                $q=$pdo->prepare('SELECT created_at FROM chat_messages WHERE id=? AND conversation_id=?');
                $q->execute([$message,$cid]);$at=$q->fetchColumn();
                if($at)$timeline['Posted in Chat']=$at.' UTC';
            }
            $hash=hash('sha256',$ref);
            $hold=$holds[$hash]??null;
            $rows[]=['source_hash'=>$hash,'revision'=>$item['revision'],'trigger'=>$route['trigger'],
                'source_at'=>$item['created_at']??null,'scan_disposition'=>$decision[1]??null,'proposed_action'=>$route['action'],'timeline'=>array_filter($timeline),
                'held'=>($hold['revision']??null)===$item['revision']?$hold:null,'token'=>$token,'title'=>$item['title'],'summary'=>$item['summary'],'next'=>$item['next_step'],
                'question'=>$item['question'],'action'=>$action,'outcome'=>$outcome,'delivery'=>$delivery,
                'contributors'=>array_values(array_intersect_key($labels,array_flip(array_column($receipt['sources']??[],'specialist')))),
                'result'=>$receipt['summary']??'','state'=>$receipt['state']??$item['status'],'url'=>$message?vp3_top_of_mind_media_href_v1($agent,$cid,$message):null];
        }
        vp3_specialist_runtime_assert_v1($pdo,$live,$family,false,$stamp);
        $authorize();
        $gmail=$family==='gmail'?vp3_top_of_mind_gmail_v1($pdo,$live,$agent,new DateTimeImmutable('now'),false):null;
        require_once __DIR__.'/agent-worker-health-v1.php';
        return ['pending_trace'=>$snapshot['pending_trace']??[],'worker'=>agent_worker_health_read_v1(),'gmail'=>$gmail,'binding'=>$binding,'name'=>vp3_specialist_catalog_v1()[$family]['label'],'coverage'=>$snapshot['coverage'][$family]??'unavailable',
            'at'=>$scan['at']??null,'visit'=>hash('sha256',implode('|',[$live['id'],$agent,$cid,$family,$binding['revision']])),'rows'=>$rows];
    });
}
