<?php
declare(strict_types=1);

/** Rewards are offered through the public promotion that defines their eligibility. */
function ad_offer_choices(PDO $db, int $brand): array
{
    if (!table_exists('campaign_landing_pages')) return [];
    if (function_exists('campaigns_rewards_owner_plugin_enabled_v100') && !campaigns_rewards_owner_plugin_enabled_v100($db, $brand)) return [];
    $now = gmdate('Y-m-d H:i:s');
    $rows = ad_query($db, "SELECT DISTINCT c.id,c.name,c.slug,r.id reward_id,r.name reward_name
        FROM campaigns c JOIN merchant_accounts m ON m.id=c.merchant_id
        JOIN campaign_types t ON t.id=c.campaign_type_id AND t.is_active=1
        JOIN campaign_landing_pages l ON l.campaign_id=c.id
        LEFT JOIN campaign_reward_sets s ON s.campaign_id=c.id
        LEFT JOIN campaign_reward_set_items i ON i.reward_set_id=s.id
        LEFT JOIN reward_products r ON r.id=i.reward_product_id AND r.merchant_id=m.id AND r.is_active=1
        WHERE m.owner_user_id=? AND m.status='active' AND c.status='active' AND c.environment='production'
        AND l.visibility<>'private' AND l.is_published=1
        AND (c.starts_at IS NULL OR c.starts_at<=?) AND (c.ends_at IS NULL OR c.ends_at>?)
        ORDER BY c.name,c.id,r.name,r.id", [$brand,$now,$now]);
    $choices = [];
    foreach ($rows as $row) {
        $key = 'campaign-'.$row['id'];
        $choices[$key] = ['label'=>$row['name'], 'slug'=>$row['slug']];
        if ($row['reward_id']) {
            $choices[$key.'-reward-'.$row['reward_id']] = ['label'=>$row['reward_name'].' · '.$row['name'], 'slug'=>$row['slug']];
        }
    }
    return $choices;
}

function ad_save_offer(PDO $db, int $shopper, string $token): void
{
    ad_tx($db, static function () use ($db, $shopper, $token) {
        $placement = ad_row($db, 'SELECT * FROM vp3_ad_placements WHERE id=? AND shopper=?'.ad_lock($db), [$token,$shopper]);
        if (!$placement) throw new DomainException('Offer unavailable.');
        $offer = ad_row($db, 'SELECT saved_at,message_id FROM vp3_ad_offers WHERE placement=?'.ad_lock($db), [$token]);
        if (!$offer) throw new DomainException('Offer unavailable.');
        if ($offer['saved_at'] !== null) return;
        if (ad_row($db, 'SELECT campaign FROM vp3_ad_holds WHERE campaign=?'.ad_lock($db), [$placement['campaign']])) throw new DomainException('Offer unavailable.');
        ad_query($db, 'UPDATE vp3_ad_offers SET saved_at=? WHERE placement=?', [time(),$token]);
        ad_event($db, $placement, 'save', $token, 0, 0, $shopper, true);
        if (!$offer['message_id']) return;
        $message = ad_row($db, 'SELECT context_json FROM chat_messages WHERE id=?'.ad_lock($db), [$offer['message_id']]);
        if (!$message) return;
        $context = json_decode($message['context_json'], true, 32, JSON_THROW_ON_ERROR);
        foreach ($context['actions'] as &$action) {
            if (($action['offer_id'] ?? '') === $token) $action['label'] = 'Saved';
        }
        unset($action);
        ad_query($db, 'UPDATE chat_messages SET context_json=? WHERE id=?', [json_encode($context, JSON_THROW_ON_ERROR),$offer['message_id']]);
    });
}

function ad_inbox_offers(PDO $db, int $shopper): array
{
    $rows = ad_query($db, "SELECT o.placement,o.product_name,o.brand_name,o.attachment_name,o.attachment_key,h.campaign held
        FROM vp3_ad_offers o JOIN vp3_ad_placements p ON p.id=o.placement
        LEFT JOIN vp3_ad_holds h ON h.campaign=p.campaign
        WHERE o.shopper=? AND o.saved_at IS NOT NULL ORDER BY o.saved_at DESC,o.placement DESC", [$shopper]);
    $offers = [];
    foreach ($rows as $row) {
        $token = $row['placement'];
        $offers[] = ['product'=>$row['product_name'],'brand'=>$row['brand_name'],'attachment'=>$row['attachment_name'],
            'shop_url'=>$row['held'] ? null : url('/ad-visit.php?p='.$token),
            'promo_url'=>$row['held'] || !$row['attachment_key'] ? null : url('/ad-offer.php?promo='.$token)];
    }
    return $offers;
}

function ad_inbox_promotion(PDO $db, int $shopper, string $token): string
{
    $offer = ad_row($db, 'SELECT p.brand,o.attachment_key FROM vp3_ad_offers o JOIN vp3_ad_placements p ON p.id=o.placement
        WHERE o.placement=? AND o.shopper=? AND o.saved_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=p.campaign)', [$token,$shopper]);
    if (!$offer) throw new DomainException('Promotion unavailable.');
    $target = ad_offer_choices($db, (int)$offer['brand'])[$offer['attachment_key']] ?? null;
    if (!$target) throw new DomainException('This promotion has ended or is unavailable.');
    return campaigns_rewards_campaign_url_v100($target['slug']);
}
