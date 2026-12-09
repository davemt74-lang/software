<?php
declare(strict_types=1);

require_once __DIR__.'/ad-budget-alerts.php';

function ad_daily_brief_allowed(PDO $db, array $user, int $agent, int $conversation): bool
{
    if (!table_exists('vp3_ad_campaigns_v1') || !vp3_specialist_runtime_access_v1($db,$user,'advertising')['allowed']) return false;
    try {
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$conversation,false,true);
        return true;
    } catch (Vp3PrivateOwnerChatExceptionV1) {
        return false;
    }
}

/** Attribute activity to the day it happened, including outcomes on older placements. */
function ad_daily_brief(PDO $db, array $user, int $agent, int $conversation, DateTimeImmutable $local): ?array
{
    if (!table_exists('vp3_ad_events') || !table_exists('vp3_ad_placements')
        || !ad_daily_brief_allowed($db,$user,$agent,$conversation)) return null;

    $end=$local->setTime(0,0);
    $start=$local->modify('-1 day')->setTime(0,0);
    // A purchase and its commission can arrive on different days. Only the first confirmation counts.
    $rows=ad_query($db,"SELECT c.id,c.brief,
            SUM(CASE WHEN e.kind IN ('render','click') THEN e.gross ELSE 0 END) AS spend,
            COUNT(CASE WHEN e.kind='render' THEN 1 END) AS renders,
            COUNT(CASE WHEN e.kind='click' THEN 1 END) AS clicks,
            COUNT(CASE WHEN e.kind='save' THEN 1 END) AS saves,
            COUNT(CASE WHEN e.kind IN ('purchase','sale') THEN 1 END) AS orders
        FROM vp3_ad_campaigns_v1 c
        JOIN vp3_ad_events e ON e.campaign=c.id
        JOIN vp3_ad_placements p ON p.id=e.placement AND p.campaign=c.id AND p.brand=c.owner_user_id
        WHERE c.owner_user_id=? AND c.status='active' AND e.created_at>=? AND e.created_at<?
          AND e.kind IN ('render','click','save','purchase','sale')
          AND (e.kind NOT IN ('purchase','sale') OR NOT EXISTS (
              SELECT 1 FROM vp3_ad_events prior WHERE prior.placement=e.placement AND prior.reference=e.reference
                AND prior.kind IN ('purchase','sale') AND (prior.created_at<e.created_at
                  OR (prior.created_at=e.created_at AND prior.id<e.id))))
        GROUP BY c.id,c.brief ORDER BY spend DESC,c.id",
        [(int)$user['id'],$start->getTimestamp(),$end->getTimestamp()]);
    $campaigns=[];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $brief=json_decode($row['brief'],true,16,JSON_THROW_ON_ERROR);
        $campaigns[]=['id'=>$row['id'],'product'=>$brief['product'],'spend'=>(int)$row['spend'],
            'renders'=>(int)$row['renders'],'clicks'=>(int)$row['clicks'],'saves'=>(int)$row['saves'],'orders'=>(int)$row['orders']];
    }
    return $campaigns ? ['date'=>$start->format('Y-m-d'),'campaigns'=>$campaigns] : null;
}

/** Keep the assessed numbers stable while rechecking access to each campaign on history reads. */
function ad_daily_brief_visible(PDO $db, array $user, int $agent, int $conversation, array $snapshot): ?array
{
    if (!ad_daily_brief_allowed($db,$user,$agent,$conversation)) return null;
    $owned=ad_query($db,'SELECT id FROM vp3_ad_campaigns_v1 WHERE owner_user_id=?',[(int)$user['id']])->fetchAll(PDO::FETCH_COLUMN);
    $owned=array_fill_keys($owned,true);
    $snapshot['campaigns']=array_values(array_filter($snapshot['campaigns'],static fn(array $campaign):bool=>isset($owned[$campaign['id']])));
    return $snapshot['campaigns'] ? $snapshot : null;
}
