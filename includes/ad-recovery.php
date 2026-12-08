<?php
declare(strict_types=1);

/** The wallet lock orders confirmed funds and first deliveries, even within the same second. */
function ad_recovery_funded(PDO $db, int $brand, string $deposit, int $amount): void
{
    $wallet = ad_row($db, 'SELECT balance FROM vp3_ad_wallets WHERE brand=?'.ad_lock($db), [$brand]);
    $snapshot = [];
    if (ad_row($db, 'SELECT id FROM vp3_ad_campaigns_v1 WHERE owner_user_id=? LIMIT 1', [$brand])) {
        foreach (ad_owner_delivery_status($db, $brand, time()) as $id => $row) {
            $brief = json_decode($row['brief'], true, 16, JSON_THROW_ON_ERROR);
            $snapshot[] = ['id'=>$id, 'product'=>$brief['product'], 'blockers'=>$row['blockers']];
        }
    }
    ad_query($db, 'INSERT INTO vp3_ad_recoveries(deposit,brand,amount,balance,snapshot,created_at) VALUES(?,?,?,?,?,?)',
        [$deposit, $brand, $amount, $wallet['balance'], json_encode($snapshot, JSON_THROW_ON_ERROR), time()]);
}

function ad_recovery_delivered(PDO $db, int $brand, string $placement, string $product, int $charge): void
{
    // Older installations continue delivering during the interval before Database Upgrade.
    if (!table_exists('vp3_ad_recoveries')) return;
    $wallet = ad_row($db, 'SELECT balance FROM vp3_ad_wallets WHERE brand=?'.ad_lock($db), [$brand]);
    // Overlapping top-ups can share the same first subsequent shopper placement.
    ad_query($db, 'UPDATE vp3_ad_recoveries SET placement=?,delivery_product=?,charge=?,delivery_balance=?
        WHERE brand=? AND placement IS NULL', [$placement, $product, $charge, $wallet['balance']??0, $brand]);
}

/** Bind a deposit to one message in the first eligible private Chat, including after an offline top-up. */
function ad_recovery_announce(PDO $db, array $user, int $agent, int $cid, int $now): int
{
    $brand = (int)$user['id'];
    $pending = 'SELECT deposit FROM vp3_ad_recoveries WHERE brand=? AND message_id IS NULL ORDER BY created_at,deposit LIMIT 3';
    if (!table_exists('vp3_ad_recoveries') || !ad_row($db, $pending, [$brand])) return 0;
    if (!vp3_specialist_runtime_access_v1($db, $user, 'advertising')['allowed']) return 0;
    return ad_placement_tx($db, static function() use ($db,$user,$agent,$cid,$now,$brand,$pending) {
        try { vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid,true,true); }
        catch (Vp3PrivateOwnerChatExceptionV1) { return 0; }
        $deposits = ad_query($db,$pending.ad_lock($db),[$brand])->fetchAll(PDO::FETCH_COLUMN);
        $date = gmdate('Y-m-d H:i:s',$now);
        foreach ($deposits as $deposit) {
            $context = ['source'=>'advertising_recovery','skip_brain_archive'=>true,'ad_deposit'=>$deposit];
            ad_query($db,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
                VALUES(?,NULL,'assistant',?,?,?)",[$cid,'Advertising top-up confirmed.',json_encode($context,JSON_THROW_ON_ERROR),$date]);
            $message = (int)$db->lastInsertId();
            ad_query($db,'UPDATE vp3_ad_recoveries SET message_id=?,conversation_id=? WHERE deposit=?',[$message,$cid,$deposit]);
        }
        if ($deposits) ad_query($db,'UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?',[$date,$cid,$brand]);
        return count($deposits);
    });
}

/** Resolve saved or incrementally refreshed Chat messages from their owner-bound funding receipt. */
function ad_recovery_history(PDO $db, array $user, int $agent, int $cid, array $row, array $context): array
{
    $unavailable = array_replace($row,['message'=>'Advertising update unavailable.','context_json'=>'{}']);
    try {
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid,false,true);
        if (!vp3_specialist_runtime_access_v1($db,$user,'advertising')['allowed']) return $unavailable;
        $brand = (int)$user['id'];
        $receipt = ad_row($db,'SELECT * FROM vp3_ad_recoveries WHERE deposit=? AND brand=? AND conversation_id=? AND message_id=?',
            [$context['ad_deposit']??'', $brand, $cid, $row['id']??0]);
        if (!$receipt) return $unavailable;
        $campaigns = json_decode($receipt['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $current = $campaigns ? ad_owner_delivery_status($db,$brand,time()) : [];
        $money = static fn($cents)=>'$'.number_format((int)$cents/100,2);
        $card = ['title'=>$money($receipt['amount']).' added to advertising balance',
            'balance'=>'Balance after top-up: '.$money($receipt['balance']), 'campaigns'=>[], 'delivery'=>null];
        $lines = [$card['title'], $card['balance']];
        foreach ($campaigns as $campaign) {
            $id = $campaign['id'];
            $blockers = $current[$id]['blockers']??['removed'];
            $atFunding = array_map(static fn($key)=>AD_DELIVERY_BLOCKERS[$key],$campaign['blockers']);
            $status = $blockers ? implode(' · ',array_map(static fn($key)=>AD_DELIVERY_BLOCKERS[$key]??'Campaign unavailable',$blockers)) : 'Ready for a matching try-on';
            $item = ['id'=>$id,'product'=>$campaign['product'],'status'=>$status,'actions'=>[]];
            if ($blockers !== $campaign['blockers']) $item['at_funding']=$atFunding?implode(' · ',$atFunding):'Ready';
            foreach ($blockers as $key) {
                if ($key === 'removed') continue;
                [$label,$anchor] = match ($key) {
                    'daily'=>['Edit daily limit','daily_cap'], 'lifetime'=>['Edit lifetime limit','lifetime_cap'],
                    'funds'=>['Add funds','funding-amount'], 'budget_pause'=>['Edit delivery pause','delivery-pause'],
                    'draft'=>['Publish campaign','publication-status'], 'paused'=>['Resume campaign','publication-status'],
                    'product'=>['Choose product','catalog-product'], 'hold'=>['View hold details','delivery'],
                    default=>['Review account blocker','delivery']
                };
                $item['actions'][] = ['label'=>$label,'anchor'=>$anchor];
            }
            $card['campaigns'][]=$item;
            $lines[]=$item['product'].' · '.$status;
        }
        if ($receipt['placement'] !== null) {
            $card['delivery_deposit']=$receipt['deposit'];
            $card['delivery']='First ad delivered after funding · '.$receipt['delivery_product'].' · '.$money($receipt['charge'])
                .' charged · Balance after delivery: '.$money($receipt['delivery_balance']);
            $lines[]=$card['delivery'];
        }
        $context['ad_recovery_card']=$card;
        return array_replace($row,['message'=>implode("\n",$lines),'context_json'=>json_encode($context,JSON_THROW_ON_ERROR)]);
    } catch (Throwable) { return $unavailable; }
}

/** Read the first recorded shopper placement through its private, owner-bound recovery receipt. */
function ad_recovery_delivery_details(PDO $db, array $user, string $deposit): array
{
    $brand=(int)$user['id'];
    $row=ad_row($db,'SELECT r.delivery_product,r.charge,r.delivery_balance,r.conversation_id,r.message_id,
        c.user_agent_id,p.id,p.campaign,p.revision,p.personalized,p.created_at,p.matched,p.decision,v.brief
        FROM vp3_ad_recoveries r JOIN vp3_ad_placements p ON p.id=r.placement AND p.brand=r.brand
        JOIN chat_conversations c ON c.id=r.conversation_id AND c.user_id=r.brand
        JOIN chat_messages m ON m.id=r.message_id AND m.conversation_id=c.id
        LEFT JOIN vp3_ad_published_revisions v ON v.campaign=p.campaign AND v.revision=p.revision AND v.brand=p.brand
        WHERE r.deposit=? AND r.brand=?',[$deposit,$brand]);
    if (!$row) throw new DomainException('Delivery unavailable.',404);
    $agent=(int)$row['user_agent_id']; $cid=(int)$row['conversation_id'];
    vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid,false,true);
    $brief=json_decode($row['brief']??'{}',true);
    $observed=vp3_ad_observed_terms(json_decode($row['matched'],true)?:[]);
    $keywords=array_values(array_filter($brief['keywords']??[],static fn($term)=>isset($observed[$term])));
    $reason=match(true){
        str_starts_with($row['decision'],'Product brand matched.')=>'The photographed brand matched this campaign.',
        str_starts_with($row['decision'],'Next eligible campaign')=>'This campaign was the next eligible match within budget.',
        (bool)$keywords || str_starts_with($row['decision'],'Matched ')=>'The product photo matched this revision’s campaign keywords.',
        default=>'No matching explanation was recorded for this delivery.'
    };
    $metrics=ad_revision_performance($db,$brand,$row['campaign'],(int)$row['revision'],$row['id']);
    return ['product'=>$row['delivery_product'],'campaign'=>$row['campaign'],'revision'=>(int)$row['revision'],
        'archived'=>$row['brief']!==null,'personalized'=>(bool)$row['personalized'],'delivered_at'=>(int)$row['created_at'],
        'reason'=>$reason,'keywords'=>$keywords,'charge'=>(int)$row['charge'],'balance'=>(int)$row['delivery_balance'],
        'clicks'=>$metrics['clicks'],'click_spend'=>$metrics['click_spend'],'saves'=>$metrics['saves'],'orders'=>$metrics['orders'],
        'agent'=>$agent,'conversation'=>$cid,'message'=>(int)$row['message_id']];
}
