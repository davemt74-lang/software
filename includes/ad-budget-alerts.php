<?php
declare(strict_types=1);
require_once __DIR__.'/advertising-campaigns-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';

function ad_budget_alerts(PDO $db,array $user,int $agent,int $cid,int $now,bool $pendingOnly=false): array
{
    if(!table_exists('vp3_ad_budget_notices')||!vp3_specialist_runtime_access_v1($db,$user,'advertising')['allowed'])return [];
    try{vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid);}
    catch(Vp3PrivateOwnerChatExceptionV1){return [];}
    $rows=ad_query($db,"SELECT b.*,c.brief,c.ppr,d.period daily_period,d.tier daily_tier,l.tier lifetime_tier
        FROM vp3_ad_budgets b JOIN vp3_ad_campaigns_v1 c ON c.id=b.campaign
        LEFT JOIN vp3_ad_budget_notices d ON d.campaign=c.id AND d.scope_kind='daily'
        LEFT JOIN vp3_ad_budget_notices l ON l.campaign=c.id AND l.scope_kind='lifetime'
        WHERE c.owner_user_id=? AND c.status='active' AND b.paused=0 AND (daily_cap IS NOT NULL OR lifetime_cap IS NOT NULL)
        AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=c.id) ORDER BY b.campaign",[(int)$user['id']]);
    $funds=ad_funds_alert($db,(int)$user['id'],$pendingOnly);
    $alerts=$funds?[$funds['campaign']=>$funds]:[];$day=ad_utc_day($now);
    foreach($rows as $row){
        $alert=ad_budget_alert_item($row,$day);
        if(!$alert)continue;
        if($pendingOnly && ($alert['limits']['daily']['tier']??0)<=((int)$row['daily_period']===$day?(int)$row['daily_tier']:0)
            && ($alert['limits']['lifetime']['tier']??0)<=(int)$row['lifetime_tier'])continue;
        $alerts[$row['campaign']]=$alert;
    }
    return $alerts;
}

function ad_budget_alert_item(array $row,int $day): ?array
{
    $limits=[];
    foreach(['daily','lifetime'] as $kind){
        if($row[$kind.'_cap']===null)continue;
        $cap=(int)$row[$kind.'_cap'];
        $spent=$kind==='daily'?((int)$row['day_start']===$day?(int)$row['day_spent']:0):(int)$row['spent'];
        $remaining=max(0,$cap-$spent);
        if($remaining*5>$cap && $remaining>=(int)$row['ppr'])continue;
        $limits[$kind]=['cap'=>$cap,'remaining'=>$remaining,'tier'=>$remaining===0?2:1];
    }
    if(!$limits)return null;
    $brief=json_decode($row['brief'],true);
    $details=[];
    foreach($limits as $kind=>$limit)$details[]=ucfirst($kind).' budget: $'.number_format($limit['remaining']/100,2).' of $'.number_format($limit['cap']/100,2).' remaining';
    return ['campaign'=>$row['campaign'],'product'=>$brief['product'],'limits'=>$limits,
        'summary'=>implode(' · ',$details),'url'=>url('/advertising.php?id='.$row['campaign'].'#budget')];
}

/** A brand's active private Chat heartbeat owns card delivery, independently of shoppers and their checkouts. */
function ad_budget_announce(PDO $db,array $user,int $agent,int $cid,int $now,array &$messageIds=[],?string $only=null,?callable $recoveryPost=null): int
{
    $alerts=ad_budget_alerts($db,$user,$agent,$cid,$now,true);
    if($only!==null)$alerts=array_intersect_key($alerts,[$only=>true]);
    if(!$alerts)return 0;
    return ad_placement_tx($db,static function()use($db,$user,$agent,$cid,$now,$alerts,&$messageIds,$recoveryPost,$only){
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid,true);
        $posted=0;
        foreach(array_keys($alerts) as $id){
            if($id==='funds-'.$user['id']){
                $fresh=ad_funds_alert($db,(int)$user['id'],true,true);
                if(!$fresh)continue;
                ad_query($db,'UPDATE vp3_ad_wallets SET notice_tier=? WHERE brand=?',[$fresh['tier'],$user['id']]);
            }else{
                $row=ad_row($db,"SELECT b.*,c.brief,c.ppr FROM vp3_ad_budgets b JOIN vp3_ad_campaigns_v1 c ON c.id=b.campaign
                    WHERE b.campaign=? AND c.owner_user_id=? AND c.status='active' AND b.paused=0
                    AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=c.id)".ad_lock($db),[$id,$user['id']]);
                $fresh=$row?ad_budget_alert_item($row,ad_utc_day($now)):null;
                if(!$fresh)continue;
                $notify=false;
                foreach($fresh['limits'] as $kind=>$limit){
                    $period=$kind==='daily'?ad_utc_day($now):0;
                    $params=[$id,$kind];
                    $last=ad_row($db,'SELECT period,tier FROM vp3_ad_budget_notices WHERE campaign=? AND scope_kind=?'.ad_lock($db),$params);
                    if($last&&(int)$last['period']===$period&&(int)$last['tier']>=$limit['tier'])continue;
                    if($last)ad_query($db,'UPDATE vp3_ad_budget_notices SET period=?,tier=? WHERE campaign=? AND scope_kind=?',[$period,$limit['tier'],...$params]);
                    else ad_query($db,'INSERT INTO vp3_ad_budget_notices(campaign,scope_kind,period,tier) VALUES(?,?,?,?)',[...$params,$period,$limit['tier']]);
                    $notify=true;
                }
                if(!$notify)continue;
            }
            if($recoveryPost!==null){
                $messageIds[]=$recoveryPost();++$posted;continue;
            }
            $context=['source'=>'advertising_budget_notice','skip_brain_archive'=>true,'ad_budget_card'=>['campaign'=>$id,'product'=>$fresh['product'],'summary'=>$fresh['summary']]];
            $message=(isset($fresh['action'])?'Low advertising funds':'Campaign budget alert · '.$fresh['product'])."\n".$fresh['summary'];
            ad_query($db,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)",
                [$cid,$message,json_encode($context,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s',$now)]);
            $messageIds[]=$mid=(int)$db->lastInsertId();
            require_once __DIR__.'/cloud-alert-wake-v1.php';
            require_once __DIR__.'/owner-alert-events-v3.php';
            vp3_owner_alert_event_v3($db,(int)$user['id'],'agent_post',(string)$mid);
            vp3_cloud_alert_wake_v1($db);
            if($only===null&&schema_metadata_table_exists($db,'vp3_specialist_events_v1')){
                require_once __DIR__.'/specialist-events-v1.php';
                $binding=vp3_specialist_event_binding_v1($db,(int)$user['id'],$agent,$cid);
                if($binding)ad_query($db,"UPDATE vp3_specialist_events_v1 SET state='posted',message_id=?,checked_epoch=?
                    WHERE owner_id=? AND agent_id=? AND chat_id=? AND policy_revision=? AND kind='budget' AND source_key=? AND state='pending'",
                    [$mid,$now,$user['id'],$agent,$cid,$binding['revision'],$id]);
            }
            if(++$posted>=3)break;
        }
        if($posted)ad_query($db,'UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?',[gmdate('Y-m-d H:i:s',$now),$cid,$user['id']]);
        return $posted;
    });
}

function ad_budget_history_allowed(PDO $db,array $user,int $agent,int $cid,array $ids): bool
{
    try{
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid);
        if(!vp3_specialist_runtime_access_v1($db,$user,'advertising')['allowed'])return false;
        foreach($ids as $id){
            if($id==='funds-'.$user['id'])continue;
            if(!is_string($id)||!ad_row($db,'SELECT id FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?',[$id,$user['id']]))return false;
        }
        return (bool)$ids;
    }catch(Throwable){return false;}
}
