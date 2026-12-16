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

function ad_catalog_requires_checkout(PDO $db,int $product,int $brand): bool
{
    $row=ad_row($db,'SELECT * FROM agent_commerce_products_v800 WHERE id=? AND owner_user_id=?',[$product,$brand]);
    return ($row['payment_mode']??'full')!=='free' || (int)($row['price_cents']??0)>0;
}

function ad_offer_chat_label(PDO $db, ?int $messageId, string $token, string $label): void
{
    if (!$messageId) return;
    $message = ad_row($db, 'SELECT context_json FROM chat_messages WHERE id=?'.ad_lock($db), [$messageId]);
    if (!$message) return;
    $context = json_decode($message['context_json'], true, 32, JSON_THROW_ON_ERROR);
    foreach ($context['actions'] as &$action) {
        if (($action['offer_id'] ?? '') !== $token) continue;
        // Preserve the original action for the phone receipt even after a paid offer enters Inbox.
        $action['initial_offer_label'] ??= match ($action['label'] ?? '') {
            'Save to Considering', 'In Considering' => 'Save to Considering',
            default => 'Save offer to Inbox',
        };
        $action['label'] = $label;
    }
    unset($action);
    ad_query($db, 'UPDATE chat_messages SET context_json=? WHERE id=?', [json_encode($context, JSON_THROW_ON_ERROR),$messageId]);
}

function ad_save_offer(PDO $db, int $shopper, string $token): string
{
    return ad_tx($db, static function () use ($db, $shopper, $token) {
        $placement = ad_row($db, 'SELECT * FROM vp3_ad_placements WHERE id=? AND shopper=?'.ad_lock($db), [$token,$shopper]);
        if (!$placement) throw new DomainException('Offer unavailable.');
        $offer = ad_row($db, 'SELECT * FROM vp3_ad_offers WHERE placement=?'.ad_lock($db), [$token]);
        if (!$offer) throw new DomainException('Offer unavailable.');
        if ($offer['saved_at'] !== null) return 'In Inbox';
        if ($offer['considered_at'] !== null && !ad_offer_archived($db,$shopper,$token)) return 'In Considering';
        if (ad_row($db, 'SELECT campaign FROM vp3_ad_holds WHERE campaign=?'.ad_lock($db), [$placement['campaign']])) throw new DomainException('Offer unavailable.');
        if ($offer['considered_at'] !== null) {
            ad_query($db,'DELETE FROM vp3_ad_considering_archives WHERE placement=? AND shopper=?',[$token,$shopper]);
            ad_offer_chat_label($db,(int)$offer['message_id'],$token,'In Considering');
            return 'In Considering';
        }
        $paid = (bool)$offer['requires_checkout'];
        if (!$paid) {
            if ($placement['product']) {
                $paid=ad_catalog_requires_checkout($db,(int)$placement['product'],(int)$placement['brand']);
            } else {
                $campaign=ad_row($db,'SELECT brief FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?',[$placement['campaign'],$placement['brand']]);
                $paid=(json_decode($campaign['brief']??'{}',true)['offer_cost']??'paid')!=='free';
            }
        }
        $field = $paid ? 'considered_at' : 'saved_at';
        $label = $paid ? 'In Considering' : 'In Inbox';
        ad_query($db, "UPDATE vp3_ad_offers SET $field=?,requires_checkout=? WHERE placement=?", [time(),(int)$paid,$token]);
        ad_event($db, $placement, 'save', $token, 0, 0, $shopper, true);
        ad_offer_chat_label($db, (int)$offer['message_id'], $token, $label);
        return $label;
    });
}

/** The caller holds the placement lock and has verified the order with the relevant store. */
function ad_record_purchase(PDO $db, array $placement, string $reference, int $actor): void
{
    $token = $placement['id'];
    $prior = ad_row($db, "SELECT placement FROM vp3_ad_events WHERE evidence=?".ad_lock($db),
        [hash('sha256',json_encode([$placement['brand'],'purchase',$reference]))]);
    if ($prior) {
        if ($prior['placement'] !== $token) throw new DomainException('That order belongs to a different placement.');
        return;
    }
    ad_event($db,$placement,'purchase',$reference,0,0,$actor,true);
    $offer = ad_row($db,'SELECT * FROM vp3_ad_offers WHERE placement=?'.ad_lock($db),[$token]);
    if (!$offer) return;
    ad_query($db,'UPDATE vp3_ad_offers SET requires_checkout=1,saved_at=COALESCE(saved_at,?) WHERE placement=?',[time(),$token]);
    ad_offer_chat_label($db,(int)$offer['message_id'],$token,'In Inbox');
}

function ad_confirm_external_purchase(PDO $db, int $actor, string $token, string $reference): void
{
    ad_tx($db, static function () use ($db,$actor,$token,$reference) {
        if(table_exists('vp3_aff_clicks')&&ad_row($db,'SELECT placement FROM vp3_aff_clicks WHERE placement=?',[$token]))throw new DomainException('This store reports checkout through VP3.');
        $order = ad_text($reference,125);
        $p = ad_row($db,'SELECT * FROM vp3_ad_placements WHERE id=?'.ad_lock($db),[$token]);
        if ($actor<1 || !$p || $p['product'] || !ad_row($db,"SELECT id FROM vp3_ad_events WHERE placement=? AND kind='click'",[$token])) {
            throw new DomainException('Choose an external checkout with an attributed click.');
        }
        ad_record_purchase($db,$p,$order,$actor);
    });
}

/** Runs from the existing retryable Commerce projection after the payment transaction commits. */
function ad_project_paid_order(PDO $db, array $order): void
{
    $metadata=json_decode((string)($order['metadata_json']??''),true);
    $token=$metadata['ad_placement']??null;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D',$token) || !table_exists('vp3_ad_offers')) return;
    ad_tx($db,static function () use ($db,$order,$token) {
        $p=ad_row($db,'SELECT * FROM vp3_ad_placements WHERE id=?'.ad_lock($db),[$token]);
        if (!$p || !$p['product']) return;
        $paid=ad_row($db,"SELECT o.order_number,o.metadata_json FROM agent_commerce_orders_v800 o
            JOIN agent_commerce_order_items_v800 i ON i.order_id=o.id
            WHERE o.id=? AND o.owner_user_id=? AND i.product_id=? AND o.payment_status='paid'
            AND o.order_status<>'payment_review' AND o.amount_due_cents=0 AND o.amount_paid_cents>o.amount_refunded_cents",
            [(int)$order['id'],$p['brand'],$p['product']]);
        if (!$paid || (json_decode($paid['metadata_json'],true)['ad_placement']??null)!==$token) return;
        ad_record_purchase($db,$p,$paid['order_number'],0);
    });
}

function ad_inbox_offers(PDO $db, int $shopper, string $bucket='inbox'): array
{
    $considering = $bucket==='considering';
    $predicate = $considering ? 'o.considered_at IS NOT NULL AND o.saved_at IS NULL' : 'o.saved_at IS NOT NULL';
    $date = $considering ? 'considered_at' : 'saved_at';
    $refunded=table_exists('vp3_aff_orders')?"(SELECT CASE WHEN COUNT(*)>0 AND SUM(a.eligible-a.returned)=0 THEN 1 ELSE 0 END FROM vp3_aff_orders a WHERE a.placement=o.placement)":"0";
    $rows = ad_query($db, "SELECT $refunded refunded,o.message_id,p.campaign,o.placement,o.product_name,o.brand_name,o.attachment_name,o.attachment_key,o.requires_checkout,h.campaign held
        FROM vp3_ad_offers o JOIN vp3_ad_placements p ON p.id=o.placement
        LEFT JOIN vp3_ad_holds h ON h.campaign=p.campaign
        WHERE o.shopper=? AND $predicate ORDER BY o.$date DESC,o.placement DESC", [$shopper]);
    $offers = [];
    foreach ($rows as $row) {
        $token = $row['placement'];
        $details=[];
        if($considering&&table_exists('vp3_ad_considering_archives')){
            if(ad_offer_archived($db,$shopper,$token))continue;
            $details['remove_url']=url('/ad-offer.php?p='.$token);
            if(table_exists('vp3_ad_muted_campaigns')&&ad_row($db,'SELECT campaign FROM vp3_ad_muted_campaigns WHERE shopper=? AND campaign=?',[$shopper,$row['campaign']]))$row['held']=true;
            if(!$row['held']&&table_exists('vp3_try_on_looks'))$details+=ad_considering_photos($db,$shopper,$row);
        }
        $offers[] = $details+['product'=>$row['product_name'],'brand'=>$row['brand_name'],'attachment'=>$row['attachment_name'],'paid'=>(bool)$row['requires_checkout'],'refunded'=>(bool)$row['refunded'],
            'shop_url'=>$row['held'] ? null : url('/ad-visit.php?p='.$token),
            'promo_url'=>$row['refunded'] || $considering || $row['held'] || !$row['attachment_key'] ? null : url('/ad-offer.php?promo='.$token)];
    }
    if($shopper>0&&(!function_exists('vp3_participant_scope_v1')||vp3_participant_scope_v1()===null)&&table_exists('vp3_ad_tests'))$offers=array_merge($offers,ad_test_offers($db,$shopper,$considering));
    return $offers;
}

function ad_inbox_promotion(PDO $db, int $shopper, string $token): string
{
    $offer = ad_row($db, 'SELECT p.brand,o.attachment_key FROM vp3_ad_offers o JOIN vp3_ad_placements p ON p.id=o.placement
        WHERE o.placement=? AND o.shopper=? AND o.saved_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=p.campaign)', [$token,$shopper]);
    if (!$offer) throw new DomainException('Promotion unavailable.');
    if(table_exists('vp3_aff_orders')&&ad_row($db,'SELECT placement FROM vp3_aff_orders WHERE placement=? GROUP BY placement HAVING SUM(eligible-returned)=0',[$token]))throw new DomainException('This order was refunded.');
    $target = ad_offer_choices($db, (int)$offer['brand'])[$offer['attachment_key']] ?? null;
    if (!$target) throw new DomainException('This promotion has ended or is unavailable.');
    return campaigns_rewards_campaign_url_v100($target['slug']);
}

/** Removing a bookmark hides it without destroying the original save, click or purchase evidence. */
function ad_offer_archived(PDO $db,int $owner,string $token):bool
{
    return table_exists('vp3_ad_considering_archives')&&(bool)ad_row($db,
        'SELECT placement FROM vp3_ad_considering_archives WHERE placement=? AND shopper=?',[$token,$owner]);
}

function ad_remove_considering(PDO $db,int $owner,string $token):void
{
    if(!table_exists('vp3_ad_considering_archives')||!preg_match('/\A[a-f0-9]{32}\z/D',$token))throw new DomainException('Offer unavailable.');
    ad_tx($db,static function()use($db,$owner,$token){
        $row=ad_row($db,'SELECT message_id FROM vp3_ad_offers WHERE placement=? AND shopper=? AND saved_at IS NULL
            AND considered_at IS NOT NULL'.ad_lock($db),[$token,$owner]);
        if(!$row)throw new DomainException('Refresh Considering to see the latest offers.');
        if(ad_offer_archived($db,$owner,$token))return;
        ad_query($db,'INSERT INTO vp3_ad_considering_archives(placement,shopper) VALUES(?,?)',[$token,$owner]);
        ad_offer_chat_label($db,(int)$row['message_id'],$token,'Save to Considering');
    });
}

/** The saved-offer tray is account-wide. Check the original private Chat again before returning any photo. */
function ad_considering_photos(PDO $db,int $owner,array $row):array
{
    if(!$row['message_id']||!table_exists('user_media_assets')||!table_exists('chat_conversations')||!table_exists('chat_messages'))return [];
    require_once __DIR__.'/ad-shopper.php';
    require_once __DIR__.'/media-studio-v86.php';
    $source=ad_row($db,'SELECT c.id,c.user_agent_id FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE m.id=? AND c.user_id=?',[$row['message_id'],$owner]);
    if(!$source)return [];
    $chat=(int)$source['id'];$agent=(int)$source['user_agent_id'];$user=['id'=>$owner];
    try{vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat);}
    catch(Vp3PrivateOwnerChatExceptionV1){return [];}
    $offer=vp3_ad_message_offer($db,$owner,$chat,(int)$row['message_id']);
    if(!$offer||$offer['muted']||$offer['id']!==$row['placement'])return [];
    $ids=ad_query($db,'SELECT asset_id FROM vp3_try_on_looks WHERE owner_user_id=? AND placement=? AND message_id=?
        AND product_asset=? AND agent_id=? AND conversation_id=? AND removed=0 ORDER BY finished_at DESC,asset_id DESC LIMIT 6',
        [$owner,$offer['id'],$row['message_id'],$offer['creative'],$agent,$chat])->fetchAll(PDO::FETCH_COLUMN);
    $fittings=[];
    if($ids)foreach(vp3_look_rows($db,$user,$agent,$chat,$ids) as $r){
        $view=vp3_look_view($user,$r);
        if($view&&$r['placement']===$offer['id'])$fittings[]=$view['url'];
    }
    $details=['thumbnail'=>vp3_look_photo($user,$offer['creative']),'fittings'=>$fittings];
    if(vp3_offer_options($db,$offer))$details['options_url']=url('/chat.php?agent='.($agent?:'system').'&conversation_id='.$chat.'&vp3_offer='.$row['message_id']);
    return $details;
}
