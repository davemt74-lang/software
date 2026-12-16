<?php
declare(strict_types=1);

/** Options belong to the exact published revision. Store prices in USD cents.
 * Fittings, watches and alert delivery never change ad spend or stock. */
function vp3_shopping_install(PDO $db): void
{
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $idx=$mysql?', INDEX watch_discovery(shopper,agent_id,alert_epoch), INDEX watch_prices(variant_id,active)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_variants (
        id CHAR(32) PRIMARY KEY, campaign CHAR(32) NOT NULL, revision INT NOT NULL, brand BIGINT NOT NULL,
        sku VARCHAR(80) NOT NULL, size_label VARCHAR(40) NOT NULL, color_label VARCHAR(60) NOT NULL,
        style_label VARCHAR(80) NOT NULL, store_variant VARCHAR(100) NOT NULL,
        regular_cents INT NOT NULL, price_cents INT NOT NULL, stock INT NOT NULL, active INT NOT NULL,
        photo MEDIUMBLOB NULL, mime VARCHAR(32) NOT NULL, version INT NOT NULL, changed_epoch BIGINT NOT NULL,
        UNIQUE(campaign,revision,sku))");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_price_history (
        variant_id CHAR(32) NOT NULL, version INT NOT NULL, regular_cents INT NOT NULL, price_cents INT NOT NULL,
        stock INT NOT NULL, changed_epoch BIGINT NOT NULL, PRIMARY KEY(variant_id,version))");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_try_on_options (
        shopper BIGINT NOT NULL, asset_id BIGINT NOT NULL, variant_id CHAR(32) NOT NULL,
        product_asset BIGINT NOT NULL, PRIMARY KEY(shopper,asset_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_shopping_watches (
        watch_ref CHAR(32) PRIMARY KEY, shopper BIGINT NOT NULL, agent_id BIGINT NOT NULL, conversation_id BIGINT NOT NULL,
        message_id BIGINT NOT NULL, asset_id BIGINT NOT NULL, variant_id CHAR(32) NOT NULL, target_cents INT NOT NULL,
        active INT NOT NULL, version CHAR(32) NOT NULL, alert_epoch BIGINT NOT NULL DEFAULT 0,
        alert_revision INT NOT NULL DEFAULT 0, previous_price INT NOT NULL DEFAULT 0, restocked INT NOT NULL DEFAULT 0,
        UNIQUE(shopper,message_id,variant_id) $idx)");
}

function vp3_store_price(string $amount):int
{
    if(!preg_match('/\A(0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?\z/D',$amount)||($cents=vp3_ad_cents($amount))<1)
        throw new InvalidArgumentException('Enter a positive USD price with up to two decimal places.');
    return $cents;
}

function vp3_option_label(array $r):string
{
    return implode(' · ',array_filter([$r['color_label'],$r['style_label'],$r['size_label']],static fn($v)=>$v!==''));
}

function vp3_option_fields():string
{
    return 'id,campaign,revision,brand,sku,size_label,color_label,style_label,regular_cents,price_cents,stock,active,version,changed_epoch,store_variant,mime';
}

function vp3_option_list(PDO $db,string $campaign,int $revision,int $brand):array
{
    if(!table_exists('vp3_ad_variants'))return [];
    return ad_query($db,'SELECT '.vp3_option_fields().' FROM vp3_ad_variants WHERE campaign=? AND revision=? AND brand=?
        ORDER BY color_label,style_label,size_label,sku',[$campaign,$revision,$brand])->fetchAll(PDO::FETCH_ASSOC);
}

/** Notify only on a transition into the requested state. A further drop inside the same
 * window retains one source revision. Losing stock or exceeding the target cancels it. */
function vp3_option_transitions(PDO $db,string $id,array $old,int $price,int $stock,int $version,int $now):void
{
    if(!$stock){
        ad_query($db,'UPDATE vp3_shopping_watches SET alert_epoch=0 WHERE variant_id=? AND active=1',[$id]);
        return;
    }
    ad_query($db,'UPDATE vp3_shopping_watches SET alert_epoch=0 WHERE variant_id=? AND active=1
        AND target_cents>0 AND target_cents<?',[$id,$price]);
    $wasOut=!(int)$old['stock']||!(int)$old['active'];
    ad_query($db,'UPDATE vp3_shopping_watches SET alert_epoch=?,alert_revision=?,previous_price=?,restocked=?
        WHERE variant_id=? AND active=1 AND (target_cents=0 OR target_cents>=?)
        AND (CAST(? AS SIGNED)=1 OR (target_cents>0 AND target_cents<?))',
        [$now,$version,$old['price_cents'],(int)$wasOut,$id,$price,(int)$wasOut,$old['price_cents']]);
}

/** Lock the campaign before its options so competing tabs cannot rebind a SKU to another product. */
function vp3_option_save(PDO $db,int $brand,string $campaign,array $input,?string $photo=null):string
{
    if(!table_exists('vp3_ad_variants'))throw new DomainException('Run Database Upgrade for shopping options.',409);
    return ad_tx($db,static function()use($db,$brand,$campaign,$input,$photo){
        $c=ad_row($db,'SELECT revision,brief FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?'.ad_lock($db),[$campaign,$brand]);
        if(!$c||!hash_equals((string)$c['revision'],(string)($input['revision']??'')))throw new DomainException('Reopen this campaign before changing its options.',409);
        $rev=(int)$c['revision'];$now=time();
        $price=vp3_store_price(vp3_ad_field($input,'regular',12));
        $promo=vp3_ad_field($input,'promo',12,false);
        $sale=$promo===''?$price:vp3_store_price($promo);
        if($promo!==''&&$sale>=$price)throw new InvalidArgumentException('The promotion must be below the regular price.');
        $stock=vp3_ad_field($input,'stock',7);
        if(!preg_match('/\A(0|[1-9][0-9]{0,6})\z/D',$stock))throw new InvalidArgumentException('Enter a whole number for stock.');
        $stock=(int)$stock;
        $id=vp3_ad_field($input,'option_id',32,false);
        $active=($input['availability']??'')==='listed'?1:0;
        if(!in_array($input['availability']??'', ['listed','hidden'],true))throw new InvalidArgumentException('Choose an availability status.');
        if($id===''){
            $sku=strtoupper(vp3_ad_field($input,'sku',80));
            if(!preg_match('/\A[A-Z0-9][A-Z0-9._-]*\z/D',$sku))throw new InvalidArgumentException('Use letters, numbers, periods, underscores or hyphens for the SKU.');
            $size=vp3_ad_field($input,'size_label',40,false);
            $color=vp3_ad_field($input,'color_label',60,false);
            $style=vp3_ad_field($input,'style_label',80,false);
            if($size.$color.$style===''||preg_match('/[\p{C}<>]/u',$size.$color.$style))throw new InvalidArgumentException('Add a size, color or style.');
            $value=vp3_ad_field($input,'store_variant',100,false);
            if($value!==''){
                if(!preg_match('/\A[A-Za-z0-9._-]+\z/D',$value))throw new InvalidArgumentException('Enter the store’s variant ID, without a URL.');
                $brief=json_decode($c['brief'],true,16,JSON_THROW_ON_ERROR);
                $base=ad_affiliate_destination($brief['affiliate_url'],$brief['affiliate_subid']??'','preview');
                ad_affiliate_destination($base,'variant',$value);
            }
            $options=vp3_option_list($db,$campaign,$rev,$brand);
            if(count($options)>=100)throw new DomainException('A revision can list up to 100 options.',409);
            foreach($options as $row){
                if($row['sku']===$sku||($value!==''&&$value===$row['store_variant']))throw new DomainException('This SKU or store variant is already listed.',409);
                if(mb_strtolower(vp3_option_label($row))===mb_strtolower(vp3_option_label(['size_label'=>$size,'color_label'=>$color,'style_label'=>$style])))
                    throw new DomainException('This size, color and style already exist.',409);
            }
            $id=ad_id();$version=1;
            ad_query($db,'INSERT INTO vp3_ad_variants(id,campaign,revision,brand,sku,size_label,color_label,style_label,store_variant,
                regular_cents,price_cents,stock,active,photo,mime,version,changed_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$id,$campaign,$rev,$brand,$sku,$size,$color,$style,$value,$price,$sale,$stock,$active,$photo,
                    $photo!==null?vp3_ad_image_type($photo):'',$version,$now]);
        }else{
            $old=ad_row($db,'SELECT '.vp3_option_fields().' FROM vp3_ad_variants WHERE id=? AND campaign=? AND revision=? AND brand=?'.ad_lock($db),
                [$id,$campaign,$rev,$brand]);
            if(!$old||!hash_equals((string)$old['version'],(string)($input['option_version']??'')))throw new DomainException('This option changed. Refresh the page.',409);
            if($photo!==null)throw new InvalidArgumentException('Add a new SKU for different artwork.');
            if([(int)$old['regular_cents'],(int)$old['price_cents'],(int)$old['stock'],(int)$old['active']]===[$price,$sale,$stock,$active])return $id;
            $version=(int)$old['version']+1;
            ad_query($db,'UPDATE vp3_ad_variants SET regular_cents=?,price_cents=?,stock=?,active=?,version=?,changed_epoch=? WHERE id=?',
                [$price,$sale,$stock,$active,$version,$now,$id]);
            vp3_option_transitions($db,$id,$old,$sale,$active?$stock:0,$version,$now);
        }
        ad_query($db,'INSERT INTO vp3_ad_price_history(variant_id,version,regular_cents,price_cents,stock,changed_epoch) VALUES(?,?,?,?,?,?)',
            [$id,$version,$price,$sale,$active?$stock:0,$now]);
        return $id;
    });
}

/** Public payloads omit private inventory counts, merchant destinations and artwork bytes. */
function vp3_option_public(array $r):array
{
    return ['id'=>$r['id'],'version'=>(int)$r['version'],'label'=>vp3_option_label($r),'size'=>$r['size_label'],
        'color'=>$r['color_label'],'style'=>$r['style_label'],'price'=>(int)$r['price_cents'],'regular'=>(int)$r['regular_cents'],
        'available'=>(int)$r['stock']>0,'photo'=>$r['mime']!=='','updated'=>(int)$r['changed_epoch'],'direct'=>$r['store_variant']!==''];
}

function vp3_offer_options(PDO $db,array $offer):array
{
    if(!table_exists('vp3_ad_variants'))return [];
    $rows=vp3_option_list($db,$offer['campaign'],(int)$offer['revision'],(int)$offer['brand']);
    if(!$rows||!vp3_ad_live($db,'ad-'.$offer['campaign'].'-'.$offer['revision']))return [];
    return array_values(array_map('vp3_option_public',array_filter($rows,static fn($r)=>(bool)$r['active'])));
}

function vp3_option_resolve(PDO $db,array $offer,mixed $id,mixed $version=null,bool $lock=false):array
{
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!$offer||$offer['muted']
        ||!vp3_ad_live($db,'ad-'.$offer['campaign'].'-'.$offer['revision'],false,$lock))
        throw new DomainException('This product option is unavailable.',409);
    $option=ad_row($db,'SELECT '.vp3_option_fields().' FROM vp3_ad_variants WHERE id=? AND campaign=? AND revision=? AND brand=? AND active=1'.($lock?ad_lock($db):''),
        [$id,$offer['campaign'],$offer['revision'],$offer['brand']]);
    if(!$option||($version!==null&&(!is_int($version)||$version!==(int)$option['version'])))
        throw new DomainException('This option or price changed. Reopen the product to review it.',409);
    return $option;
}

function vp3_option_asset(PDO $db,int $owner,array $offer,array $option):int
{
    if($option['mime']==='')return $offer['creative'];
    $art=ad_row($db,'SELECT photo FROM vp3_ad_variants WHERE id=?',[$option['id']]);
    return vp3_sample_ads_asset($db,$owner,'option-'.$option['id'],['mime'=>$option['mime'],'artwork'=>$art['photo'],
        'brand'=>$offer['brand_name'],'product'=>mb_substr($offer['product_name'].' · '.vp3_option_label($option),0,120)]);
}

function vp3_option_history(PDO $db,string $option):array
{
    $rows=ad_query($db,'SELECT price_cents,changed_epoch,stock FROM vp3_ad_price_history WHERE variant_id=? ORDER BY version DESC LIMIT 12',[$option]);
    return array_map(static fn($r)=>['price'=>(int)$r['price_cents'],'updated'=>(int)$r['changed_epoch'],'available'=>(int)$r['stock']>0],
        $rows->fetchAll(PDO::FETCH_ASSOC));
}

function vp3_watch_public(array $w):array
{
    return ['ref'=>$w['watch_ref'],'version'=>$w['version'],'active'=>(bool)$w['active'],'target'=>(int)$w['target_cents'],
        'asset'=>(int)$w['asset_id'],'met'=>(bool)$w['alert_epoch']];
}

function vp3_option_details(PDO $db,int $owner,int $message,array $option):array
{
    $watch=ad_row($db,'SELECT * FROM vp3_shopping_watches WHERE shopper=? AND message_id=? AND variant_id=?',
        [$owner,$message,$option['id']]);
    return vp3_option_public($option)+['history'=>vp3_option_history($db,$option['id']),'watch'=>$watch?vp3_watch_public($watch):null];
}

function vp3_look_option(PDO $db,int $owner,array $row,array $offer):array
{
    if(!table_exists('vp3_try_on_options'))return [];
    $saved=ad_row($db,'SELECT variant_id,product_asset FROM vp3_try_on_options WHERE shopper=? AND asset_id=?',[$owner,$row['asset_id']]);
    if(!$saved)return [];
    try{$option=vp3_option_resolve($db,$offer,$saved['variant_id']);}
    catch(DomainException){return ['unavailable'=>true];}
    return ['option'=>vp3_option_details($db,$owner,(int)$row['message_id'],$option),
        'thumbnail'=>vp3_look_photo(['id'=>$owner],(int)$saved['product_asset'])];
}

function vp3_watch_asset(PDO $db,array $user,int $agent,int $chat,int $asset,string $variant,string $placement):?array
{
    if(!$asset)return null;
    $row=vp3_look_rows($db,$user,$agent,$chat,[$asset])[0]??null;
    if(!$row||$row['placement']!==$placement||!($view=vp3_look_view($user,$row))||
        !ad_row($db,'SELECT variant_id FROM vp3_try_on_options WHERE shopper=? AND asset_id=? AND variant_id=?',[$user['id'],$asset,$variant]))
        throw new DomainException('Reopen the original fitting.',404);
    return $view+['name'=>$row['name'],'favorite'=>(bool)$row['favorite']];
}

/** Chat starts a watch from a product option without an explicit fitting.
 * Prefer a favorite, then the latest usable fitting for this exact card and variant. */
function vp3_watch_saved_asset(PDO $db,array $user,int $agent,int $chat,int $message,string $placement,string $variant):int
{
    $ids=ad_query($db,'SELECT l.asset_id FROM vp3_try_on_looks l
        JOIN vp3_try_on_options o ON o.shopper=l.owner_user_id AND o.asset_id=l.asset_id
        WHERE l.owner_user_id=? AND l.agent_id=? AND l.conversation_id=? AND l.message_id=?
        AND l.placement=? AND l.removed=0 AND o.variant_id=?
        ORDER BY l.favorite DESC,l.finished_at DESC,l.asset_id DESC LIMIT 36',
        [$user['id'],$agent,$chat,$message,$placement,$variant])->fetchAll(PDO::FETCH_COLUMN);
    if(!$ids)return 0;
    // Use the same completion, ownership and file checks as My Looks.
    $rows=array_column(vp3_look_rows($db,$user,$agent,$chat,$ids),null,'asset_id');
    foreach($ids as $id){
        $row=$rows[$id]??null;
        if($row&&$row['placement']===$placement&&vp3_look_view($user,$row))return (int)$id;
    }
    return 0;
}

/** One watch per original card and option across devices. Only the owner can choose a threshold. */
function vp3_watch_save(PDO $db,array $user,int $agent,int $chat,array $in):array
{
    $owner=(int)$user['id'];
    if(!is_int($in['message']??null)||!is_int($in['option_version']??null)||!is_int($in['asset']??null)||$in['asset']<0)
        throw new InvalidArgumentException('Reopen this product.');
    $message=$in['message'];
    $offer=vp3_ad_message_offer($db,$owner,$chat,$message,true);
    $option=vp3_option_resolve($db,$offer,$in['option']??null,$in['option_version'],true);
    if($offer['requires_checkout']&&$offer['saved_at']!==null)throw new DomainException('This item has already been purchased.',409);
    $previous=ad_row($db,'SELECT * FROM vp3_shopping_watches WHERE shopper=? AND message_id=? AND variant_id=?'.ad_lock($db),
        [$owner,$message,$option['id']]);
    vp3_look_version($in,$previous['version']??'');
    $asset=$in['asset']?:((int)($previous['active']??0)?(int)$previous['asset_id']:0);
    if($asset)vp3_watch_asset($db,$user,$agent,$chat,$asset,$option['id'],$offer['id']);
    else $asset=vp3_watch_saved_asset($db,$user,$agent,$chat,$message,$offer['id'],$option['id']);
    $target=vp3_ad_field($in,'target',12,false);
    $cents=$target===''?0:vp3_store_price($target);
    $ref=$previous['watch_ref']??ad_id();
    $version=ad_id();
    if($previous){
        ad_query($db,'UPDATE vp3_shopping_watches SET active=1,version=?,target_cents=?,asset_id=?,alert_epoch=0,alert_revision=0
            WHERE watch_ref=? AND shopper=?',[$version,$cents,$asset,$ref,$owner]);
    }else{
        ad_query($db,'INSERT INTO vp3_shopping_watches(watch_ref,shopper,agent_id,conversation_id,message_id,asset_id,variant_id,target_cents,active,version)
            VALUES(?,?,?,?,?,?,?,?,1,?)',[$ref,$owner,$agent,$chat,$message,$asset,$option['id'],$cents,$version]);
    }
    return ['watch'=>vp3_option_details($db,$owner,$message,$option)['watch']];
}

function vp3_watch_stop(PDO $db,int $owner,int $agent,int $chat,array $in):array
{
    if(!is_string($in['ref']??null)||!is_string($in['version']??null))throw new InvalidArgumentException('Choose a watch.');
    $version=ad_id();
    $q=ad_query($db,'UPDATE vp3_shopping_watches SET active=0,alert_epoch=0,target_cents=0,version=?
        WHERE watch_ref=? AND shopper=? AND agent_id=? AND conversation_id=? AND version=? AND active=1',
        [$version,$in['ref'],$owner,$agent,$chat,$in['version']]);
    if(!$q->rowCount())throw new DomainException('This watch changed. Reopen to refresh.',409);
    return ['watch'=>['active'=>false,'version'=>$version,'target'=>0,'met'=>false]];
}

/** Rehydrate on every read and again before sending or opening a notification. */
function vp3_watch_view(PDO $db,array $user,int $agent,int $chat,array $w):?array
{
    $owner=(int)$user['id'];
    if(!$w['active']||(int)$w['shopper']!==$owner||(int)$w['agent_id']!==$agent||(int)$w['conversation_id']!==$chat)return null;
    $message=(int)$w['message_id'];
    $offer=vp3_ad_message_offer($db,$owner,$chat,$message);
    if(!$offer||$offer['muted']||($offer['requires_checkout']&&$offer['saved_at']!==null))return null;
    try{
        $option=vp3_option_resolve($db,$offer,$w['variant_id']);
        $look=vp3_watch_asset($db,$user,$agent,$chat,(int)$w['asset_id'],$option['id'],$offer['id']);
    }catch(DomainException){return null;}
    return ['watch'=>vp3_watch_public($w),'look'=>$look,'message'=>$message,'product'=>$offer['product_name'],
        'brand'=>$offer['brand_name'],'option'=>vp3_option_details($db,$owner,$message,$option)];
}

function vp3_watch_list(PDO $db,array $user,int $agent,int $chat):array
{
    $rows=ad_query($db,'SELECT * FROM vp3_shopping_watches WHERE shopper=? AND agent_id=? AND conversation_id=? AND active=1
        ORDER BY alert_epoch DESC,watch_ref',[$user['id'],$agent,$chat])->fetchAll(PDO::FETCH_ASSOC);
    $items=[];
    foreach($rows as $row)$items[]=vp3_watch_view($db,$user,$agent,$chat,$row)??['watch'=>vp3_watch_public($row),'unavailable'=>true];
    return ['watches'=>$items];
}

function vp3_watch_phone_source(PDO $db,array $user,int $agent,string $ref,int $now):?array
{
    if(!table_exists('vp3_shopping_watches'))return null;
    $w=ad_row($db,'SELECT * FROM vp3_shopping_watches WHERE shopper=? AND agent_id=? AND watch_ref=? AND active=1 AND alert_epoch>0',
        [$user['id'],$agent,$ref]);
    if(!$w||(int)$w['alert_epoch']>$now)return null;
    $chat=(int)$w['conversation_id'];
    try{vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat);}
    catch(Vp3PrivateOwnerChatExceptionV1){return null;}
    $view=vp3_watch_view($db,$user,$agent,$chat,$w);
    if(!$view||!$view['option']['available']||($w['target_cents']&&$view['option']['price']>(int)$w['target_cents']))return null;
    $scope=vp3_phone_agent_source_scope_v1($db,$user,$agent,$chat);
    $price=$view['option']['price'];
    $money=static fn(int $amount)=>'$'.number_format($amount/100,2);
    $label=$view['product'].' · '.$view['option']['label'];
    $summary=($w['restocked']?'Back in stock':'Target reached').' at '.$money($price).'.';
    if($w['previous_price']>$price)$summary.=' Previously '.$money((int)$w['previous_price']).'.';
    $when=(int)$w['alert_epoch'];
    return vp3_phone_agent_source_item_v1($scope,'shopping_watch',$ref,[$w['version'],(int)$w['alert_revision']],
        $label,$summary,'ready',false,'normal',$when,$when,['kind'=>'shopping_watch','watch_ref'=>$ref]);
}

/** Only an explicit Shop action can create the existing placement's single click. */
function vp3_option_checkout(PDO $db,int $owner,int $chat,int $message,array $offer,array $option):array
{
    if((int)$option['stock']<1)throw new DomainException('This option is out of stock. Set a restock alert instead.',409);
    $result=vp3_ad_offer_action($db,$owner,$chat,$message,'shop',$offer['id']);
    if($option['store_variant']!=='')$result['destination']=ad_affiliate_destination($result['destination'],'variant',$option['store_variant']);
    return $result;
}

/** Local, explainable recommendations among products already delivered to this shopper.
 * No new placements, provider requests, tracking clicks or access to other Chats. */
function vp3_shopping_picks(PDO $db,array $user,int $agent,int $chat,array $in):array
{
    $owner=(int)$user['id'];
    $raw=vp3_ad_field($in,'budget',12,false);
    $budget=$raw===''?null:vp3_store_price($raw);
    $watch=($in['watch']??false)===true;
    $search=vp3_ad_term(vp3_ad_field($in,'query',120,false));
    $prefs=vp3_shopping_preferences($db,$owner)['preferences'];
    $rows=ad_query($db,"SELECT o.message_id,p.id FROM vp3_ad_offers o JOIN vp3_ad_placements p ON p.id=o.placement AND p.shopper=o.shopper
        JOIN chat_messages m ON m.id=o.message_id WHERE o.shopper=? AND m.conversation_id=? AND o.saved_at IS NULL
        ORDER BY o.message_id DESC LIMIT 80",[$owner,$chat])->fetchAll(PDO::FETCH_ASSOC);
    $history=ad_query($db,"SELECT placement,MAX(favorite) favorite FROM vp3_try_on_looks WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
        AND removed=0 AND placement IS NOT NULL GROUP BY placement",[$owner,$agent,$chat])->fetchAll(PDO::FETCH_KEY_PAIR);
    $seen=[];$liked=[];$candidates=[];
    foreach($rows as $row){
        $message=(int)$row['message_id'];
        $offer=vp3_ad_message_offer($db,$owner,$chat,$message);
        if(!$offer||$offer['muted']||!$offer['creative']||$offer['id']!==$row['id'])continue;
        $ad=vp3_ad_live($db,'ad-'.$offer['campaign'].'-'.$offer['revision']);
        if(!$ad)continue;
        $category=$ad['category'];$key=$offer['campaign'];
        if(isset($history[$row['id']])){
            $seen[$category]=true;
            if($history[$row['id']])$liked[$category]=true;
        }
        if(isset($candidates[$key]))continue;
        $image=vp3_look_photo($user,$offer['creative']);
        if(!$image)continue;
        $candidates[$key]=compact('ad','offer','message','image','category');
    }
    $result=[];
    foreach($candidates as $item){
        ['ad'=>$ad,'offer'=>$offer,'message'=>$message,'image'=>$image,'category'=>$category]=$item;
        $brand=vp3_ad_term($ad['brand']);
        foreach(vp3_offer_options($db,$offer) as $variant){
            if(!$watch&&(!$variant['available']||($budget!==null&&$variant['price']>$budget)))continue;
            $sizes=['s'=>'small','m'=>'medium','l'=>'large','xl'=>'extra large'];
            $size=vp3_ad_term($variant['size']);
            $alias=$sizes[$size]??(array_search($size,$sizes,true)?:'');
            $terms=vp3_ad_term(implode(' ',[$brand,$ad['product'],$category,$variant['label'],$alias,...$ad['keywords']]));
            if($search!==''&&array_diff(explode(' ',$search),explode(' ',$terms)))continue;
            $reasons=[];$score=0;
            if(isset($liked[$category])){$score+=8;$reasons[]='Similar to a favorite';}
            elseif(isset($seen[$category])){$score+=3;$reasons[]='A category you tried';}
            if(in_array($brand,$prefs['brands'],true)){$score+=4;$reasons[]='Preferred brand';}
            if(in_array($category,$prefs['categories'],true)){$score+=3;$reasons[]='Preferred category';}
            if(array_intersect($prefs['styles'],[$variant['style']!==''?vp3_ad_term($variant['style']):'',vp3_ad_term($variant['color']),...$ad['keywords']])){
                $score+=4;$reasons[]='Matches your style';
            }
            if($budget!==null)$reasons[]=$variant['price']<=$budget?'Within budget':'Above target';
            $result[]=['message'=>$message,'brand'=>$offer['brand_name'],'product'=>$offer['product_name'],'thumbnail'=>$image,
                'option'=>$variant,'why'=>implode(' · ',$reasons)?:'Available from a product in this Chat','score'=>$score];
        }
    }
    usort($result,static fn($a,$b)=>($b['score']<=>$a['score'])?:($a['option']['price']<=>$b['option']['price'])?:($b['message']<=>$a['message']));
    $picks=[];$included=[];
    foreach($result as $item){
        if(isset($included[$item['message']]))continue;
        $included[$item['message']]=true;unset($item['score']);$picks[]=$item;
        if(count($picks)===8)break;
    }
    return ['picks'=>$picks];
}

function vp3_shopping_action_v2(PDO $db,array $user,int $agent,int $chat,array $in):array
{
    $action=$in['action'];$owner=(int)$user['id'];
    $write=in_array($action,['try_on_watch','try_on_unwatch','try_on_option_shop'],true);
    $work=static function()use($db,$user,$agent,$chat,$in,$action,$owner,$write){
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,$write);
        if(!table_exists('vp3_shopping_watches'))throw new DomainException('Run Database Upgrade for shopping alerts.',409);
        if($action==='try_on_watch')return vp3_watch_save($db,$user,$agent,$chat,$in);
        if($action==='try_on_unwatch')return vp3_watch_stop($db,$owner,$agent,$chat,$in);
        if($action==='try_on_watches')return vp3_watch_list($db,$user,$agent,$chat);
        if($action==='try_on_picks')return vp3_shopping_picks($db,$user,$agent,$chat,$in);
        if(!is_int($in['message']??null)||!is_int($in['option_version']??null))throw new InvalidArgumentException('Reopen the offer.');
        $message=$in['message'];
        $offer=vp3_ad_message_offer($db,$owner,$chat,$message,$write);
        $option=vp3_option_resolve($db,$offer,$in['option']??null,$in['option_version'],$write);
        if($action==='try_on_option_shop')return vp3_option_checkout($db,$owner,$chat,$message,$offer,$option);
        if($action!=='try_on_option')throw new InvalidArgumentException('Unknown shopping action.');
        return ['option'=>vp3_option_details($db,$owner,$message,$option),'product_asset'=>vp3_option_asset($db,$owner,$offer,$option)];
    };
    return $write?ad_tx($db,$work):$work();
}
