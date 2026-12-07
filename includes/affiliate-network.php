<?php
declare(strict_types=1);
require_once __DIR__.'/affiliate-trace.php';

/** A store owns its reporting credential. Each click freezes its store, product and commission. */
function aff_install(PDO $db): void
{
    foreach ([
        'order_steps'=>"order_id CHAR(64) NOT NULL, returned BIGINT NOT NULL, commission BIGINT NOT NULL, received BIGINT NOT NULL, PRIMARY KEY(order_id,returned)",
        'probes'=>"store CHAR(32) PRIMARY KEY, probe CHAR(32) NOT NULL, sent BIGINT NOT NULL, received BIGINT NOT NULL",
        'issues'=>"id CHAR(64) PRIMARY KEY, store CHAR(32) NOT NULL, order_ref VARCHAR(100) NOT NULL, placement CHAR(32) NOT NULL, reason VARCHAR(32) NOT NULL, received BIGINT NOT NULL",
        'shop_bindings'=>"shop VARCHAR(100) PRIMARY KEY, store CHAR(32) NOT NULL UNIQUE",
        'stores'=>"id CHAR(32) PRIMARY KEY, brand BIGINT NOT NULL, platform VARCHAR(12) NOT NULL, host VARCHAR(190) NOT NULL, shop VARCHAR(190) NOT NULL, client VARCHAR(100) NOT NULL, secret TEXT NOT NULL, active INT NOT NULL, UNIQUE(brand,platform,host)",
        'clicks'=>"placement CHAR(32) PRIMARY KEY, store CHAR(32) NOT NULL, item VARCHAR(100) NOT NULL, rate INT NOT NULL",
        'orders'=>"id CHAR(64) PRIMARY KEY, placement CHAR(32) NOT NULL, store CHAR(32) NOT NULL, order_ref VARCHAR(100) NOT NULL, eligible BIGINT NOT NULL, returned BIGINT NOT NULL, commission BIGINT NOT NULL, funded BIGINT NOT NULL, artist_funded BIGINT NOT NULL, receipt VARCHAR(150) NOT NULL, updated BIGINT NOT NULL",
    ] as $name=>$schema) {
        $index=$name==='orders' && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?', INDEX by_click(placement), INDEX by_store(store,updated)':'';
        if($name==='issues' && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$index=', INDEX by_store(store,received), INDEX by_order(store,order_ref)';
        $db->exec("CREATE TABLE IF NOT EXISTS vp3_aff_$name ($schema$index)");
    }
}

function aff_id(mixed $value): string
{
    if(!is_string($value)&&!is_int($value))throw new InvalidArgumentException('A store product or order ID is required.');
    $value=(string)$value;
    if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,99}$/D',$value))throw new InvalidArgumentException('Invalid store product or order ID.');
    return $value;
}

function aff_campaign_terms(PDO $db,int $brand,array $input,array $prior,?array $product,string $destination): array
{
    // Old clients already supply the outside affiliate URL; preserve their contract.
    $mode=$input['affiliate_mode']??$prior['affiliate_mode']??(empty($input['affiliate_url'])?'vp3':'outside');
    if($mode==='outside')return ['affiliate_mode'=>'outside','affiliate_url'=>vp3_ad_url($input,'affiliate_url'),'affiliate_subid'=>vp3_ad_field($input,'affiliate_subid',40,false)];
    if($mode!=='vp3')throw new InvalidArgumentException('Choose an affiliate link type.');
    $rate=array_key_exists('commission_rate',$input)?ad_percent((string)$input['commission_rate']):(int)($prior['commission_bp']??0);
    $store='native';$item=(string)($product['id']??'');
    if($product){
        if(strtoupper((string)($product['currency']??'USD'))!=='USD')throw new DomainException('Choose a USD product for this affiliate program.');
        $profile=ad_row($db,'SELECT username FROM user_profiles WHERE user_id=? AND is_public=1',[$brand]);
        if(!$profile)throw new DomainException('Publish the merchant profile to link this VP3 product.');
        require_once __DIR__.'/profile-commerce-v900.php';
        if(profile_commerce_visibility_v900($product)!=='public')throw new DomainException('Publish the VP3 product before creating an affiliate link.');
        $destination=agent_commerce_absolute_url_v800('/'.rawurlencode($profile['username']).'/product/'.rawurlencode(profile_commerce_public_slug_v900($product)));
    }else{
        $store=(string)($input['store']??$prior['store']??'');
        $item=aff_id($input['store_item']??$prior['store_item']??'');
        $connection=ad_row($db,'SELECT host FROM vp3_aff_stores WHERE id=? AND brand=? AND active=1',[$store,$brand]);
        if(!$connection||parse_url($destination,PHP_URL_SCHEME)!=='https'||strtolower((string)parse_url($destination,PHP_URL_HOST))!==$connection['host'])throw new DomainException('Connect the store for this product URL in Commerce.');
    }
    return ['affiliate_mode'=>'vp3','affiliate_url'=>$destination,'affiliate_subid'=>'vp3_click','commission_bp'=>$rate,'store'=>$store,'store_item'=>$item];
}

function aff_minor(mixed $amount): int
{
    if(!is_int($amount)||$amount<0||$amount>99999999999)throw new InvalidArgumentException('Expected a nonnegative USD amount in cents.');
    return $amount;
}

function aff_decimal(mixed $value): int
{
    if(!is_string($value)||!preg_match('/^([0-9]{1,9})(?:\.([0-9]{1,2}))?$/D',$value,$m))throw new InvalidArgumentException('Invalid USD amount.');
    return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
}

/** Report cumulative, completed merchandise refunds; a stale delivery cannot undo a refund. */
function aff_report(PDO $db,string $store,string $click,string $order,string $currency,array $lines): void
{
    $order=aff_id($order);
    if(!preg_match('/^[a-f0-9]{32}$/D',$click))throw new InvalidArgumentException('Invalid click ID.');
    if(strtoupper($currency)!=='USD')throw new DomainException('This affiliate program settles USD orders only.');
    ad_tx($db,static function()use($db,$store,$click,$order,$lines){
        $p=ad_row($db,'SELECT * FROM vp3_ad_placements WHERE id=?'.ad_lock($db),[$click]);
        $c=ad_row($db,'SELECT * FROM vp3_aff_clicks WHERE placement=? AND store=?',[$click,$store]);
        if(!$p||!$c||!ad_row($db,"SELECT id FROM vp3_ad_events WHERE placement=? AND kind='click'",[$click]))throw new AffiliateUnmatchedClick('No matching clicked placement for this store.');
        $gross=0;$refund=0;
        foreach($lines as $line){
            if(!is_array($line))throw new InvalidArgumentException('Invalid product line.');
            $amount=aff_minor($line['eligible']??null);$returned=aff_minor($line['refunded']??null);
            if($returned>$amount)throw new InvalidArgumentException('Refund exceeds merchandise amount.');
            if(aff_id($line['product']??null)!==$c['item'])continue;
            $gross+=$amount;$refund+=$returned;
        }
        if(!$gross){
            aff_issue($db,$store,$order,'unmatched_product',$click);
            return;
        }
        aff_minor($gross);
        $id=hash('sha256',json_encode([$p['brand'],$store,$order],JSON_THROW_ON_ERROR));
        $o=ad_row($db,'SELECT * FROM vp3_aff_orders WHERE id=?'.ad_lock($db),[$id]);
        if($o&&($o['placement']!==$click||(int)$o['eligible']!==$gross))throw new DomainException('Conflicting order attribution or amount.');
        if($o&&(int)$o['returned']>=$refund)return;
        $commission=ad_share($gross-$refund,(int)$c['rate']);
        if(!$o){
            ad_query($db,'INSERT INTO vp3_aff_orders VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,$click,$store,$order,$gross,$refund,$commission,0,0,'',time()]);
            ad_record_purchase($db,$p,$store==='native'?$order:'vp3-'.$id,0);
        }else{
            $funded=min($commission,(int)$o['funded']);
            $artist=ad_share($funded,(int)$p['affiliate_bp']);
            if($funded<(int)$o['funded'])ad_event($db,$p,'affiliate_refund',$id.'-'.$refund,$funded-(int)$o['funded'],$artist-(int)$o['artist_funded'],0,true,$id);
            ad_query($db,'UPDATE vp3_aff_orders SET returned=?,commission=?,funded=?,artist_funded=?,updated=? WHERE id=?',[$refund,$commission,$funded,$artist,time(),$id]);
        }
        ad_query($db,'INSERT INTO vp3_aff_order_steps VALUES(?,?,?,?)',[$id,$refund,$commission,time()]);
        if(!$o||$refund===$gross){
            $hasMessage=ad_row($db,'SELECT message_id FROM vp3_ad_offers WHERE placement=? AND message_id IS NOT NULL',[$click]);
            $origin=$hasMessage?ad_row($db,'SELECT m.conversation_id FROM vp3_ad_offers o JOIN chat_messages m ON m.id=o.message_id JOIN chat_conversations c ON c.id=m.conversation_id AND c.user_id=o.shopper WHERE o.placement=?',[$click]):[];
            if($origin){
                $notice=$refund===$gross?'Refund confirmed':'Purchase confirmed';
                $context=['source'=>'vp3_affiliate_order','actions'=>[['type'=>'open_url','label'=>'Open in Inbox','url'=>url('/reward-inbox.php')]]];
                $now=gmdate('Y-m-d H:i:s');
                ad_query($db,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)",[$origin['conversation_id'],$notice.' · '.$order,json_encode($context,JSON_THROW_ON_ERROR),$now]);
                ad_query($db,'UPDATE chat_conversations SET updated_at=? WHERE id=?',[$now,$origin['conversation_id']]);
            }
        }
    });
}

function aff_settle(PDO $db,int $admin,string $id,string $receipt,int $expected): void
{
    ad_tx($db,static function()use($db,$admin,$id,$receipt,$expected){
        $receipt=ad_text($receipt,125);
        $o=ad_row($db,'SELECT * FROM vp3_aff_orders WHERE id=?'.ad_lock($db),[$id]);
        if(!$o)throw new DomainException('Unknown order.');
        if($o['receipt']===$receipt)return;
        $due=(int)$o['commission']-(int)$o['funded'];
        if($due<1||$due!==$expected)throw new DomainException('The balance changed. Refresh before confirming funds.');
        $p=ad_row($db,'SELECT * FROM vp3_ad_placements WHERE id=?',[$o['placement']]);
        $artist=ad_share((int)$o['commission'],(int)$p['affiliate_bp']);
        ad_event($db,$p,'affiliate_paid',$id,$due,$artist-(int)$o['artist_funded'],$admin,true,$receipt);
        ad_query($db,'UPDATE vp3_aff_orders SET funded=commission,artist_funded=?,receipt=?,updated=? WHERE id=?',[$artist,$receipt,time(),$id]);
    });
}

function aff_native_order(PDO $db,array $order): void
{
    $token=json_decode((string)($order['metadata_json']??''),true)['ad_placement']??null;
    if(!is_string($token)||!table_exists('vp3_aff_clicks')||!ad_row($db,"SELECT placement FROM vp3_aff_clicks WHERE store='native' AND placement=?",[$token]))return;
    if(!in_array($order['payment_status'],['paid','partially_refunded','refunded'],true)||$order['order_status']==='payment_review'||(int)$order['amount_due_cents']!==0)return;
    $p=ad_row($db,'SELECT product,brand FROM vp3_ad_placements WHERE id=?',[$token]);
    if((int)$p['brand']!==(int)$order['owner_user_id'])return;
    // Native Commerce checkout creates a single product line (quantity may exceed one).
    $items=ad_query($db,'SELECT product_id,total_cents FROM agent_commerce_order_items_v800 WHERE order_id=?',[$order['id']])->fetchAll(PDO::FETCH_ASSOC);
    if(count($items)!==1||(int)$items[0]['product_id']!==(int)$p['product'])return;
    $amount=min((int)$items[0]['total_cents'],(int)$order['amount_paid_cents']);
    aff_report($db,'native',$token,$order['order_number'],$order['currency'],[['product'=>$p['product'],'eligible'=>$amount,'refunded'=>min($amount,(int)$order['amount_refunded_cents'])]]);
}
