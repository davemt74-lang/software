<?php
declare(strict_types=1);
require_once __DIR__.'/ad-operations.php';
require_once __DIR__.'/ad-shopper.php';

/** Brand-submitted creatives live separately from private shopper portraits. */
function vp3_ad_install(PDO $db): void
{
    $index=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?', INDEX ad_match(status,category), INDEX ad_owner(owner_user_id)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_campaigns_v1 (
        id CHAR(32) PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, revision INT NOT NULL,
        status VARCHAR(12) NOT NULL, category VARCHAR(80) NOT NULL, product_id BIGINT NULL,
        brief TEXT NOT NULL, ppr INT NOT NULL, ppc INT NOT NULL, mime VARCHAR(32) NOT NULL,
        artwork MEDIUMBLOB NOT NULL, updated_at DATETIME NOT NULL $index)");
    vp3_ad_shopper_install($db);
    ad_ops_install($db);
}

function vp3_ad_field(array $input,string $key,int $max,bool $required=true): string
{
    $value=$input[$key]??'';
    if(!is_string($value)||mb_strlen($value)>$max||($required&&trim($value)===''))throw new InvalidArgumentException('Review the '.str_replace('_',' ',$key).' field.');
    return trim($value);
}

function vp3_ad_url(array $input,string $key): string
{
    $url=vp3_ad_field($input,$key,2000);
    $parts=parse_url($url);
    if(!filter_var($url,FILTER_VALIDATE_URL)||!is_array($parts)||!in_array(strtolower($parts['scheme']??''),['https','http'],true)
        ||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||str_contains($url,'\\')||preg_match('/[\x00-\x20\x7f]/',$url))
        throw new InvalidArgumentException('Enter a full web address for '.str_replace('_',' ',$key).'.');
    return $url;
}

function vp3_ad_cents(string $value): int
{
    if(!preg_match('/\A(0|[1-9][0-9]{0,5})(?:\.([0-9]{1,2}))?\z/D',$value,$parts))
        throw new InvalidArgumentException('Enter bids in USD with up to two decimal places.');
    return (int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
}

function vp3_ad_term(string $word): string
{
    return trim(preg_replace('/[^\pL\pN]+/u',' ',mb_strtolower($word)));
}

function vp3_ad_image_type(string $bytes): string
{
    $im=strlen($bytes)<=2097152?@getimagesizefromstring($bytes):false;
    if(!$im||!in_array($im['mime'],['image/jpeg','image/png','image/webp'],true)||max($im[0],$im[1])>4096||min($im[0],$im[1])<1)
        throw new InvalidArgumentException('Choose a JPEG, PNG or WebP ad image up to 2 MB and 4096 pixels per side.');
    $complete=match($im['mime']){
        'image/jpeg'=>str_ends_with($bytes,"\xff\xd9"),
        'image/png'=>str_ends_with($bytes,hex2bin('0000000049454e44ae426082')),
        'image/webp'=>strlen($bytes)>12&&unpack('V',substr($bytes,4,4))[1]===strlen($bytes)-8
    };
    if(!$complete)throw new InvalidArgumentException('The ad image is incomplete.');
    return $im['mime'];
}

function vp3_ad_save(PDO $db,int $owner,array $input,?string $image): string
{
    $id=$input['id']??'';$rev=filter_var($input['revision']??null,FILTER_VALIDATE_INT);
    $status=$input['status']??'';
    if($owner<1||!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||$rev===false||$rev<0||!in_array($status,['draft','active','paused'],true))
        throw new InvalidArgumentException('Reopen the campaign editor.');
    $mime=$image===null?null:vp3_ad_image_type($image);
    if(!$rev&&$image===null)throw new InvalidArgumentException('Supply the brand image for this ad.');
    $brand=vp3_ad_field($input,'brand',120);$category=vp3_ad_term(vp3_ad_field($input,'category',80));
    $terms=array_map('vp3_ad_term',explode(',',vp3_ad_field($input,'keywords',600,false)));
    $terms=array_values(array_unique(array_filter(array_merge([$category],$terms),'strlen')));
    if($category===''||count($terms)>24||max(array_map('mb_strlen',$terms))>80)throw new InvalidArgumentException('Choose a product keyword and up to 23 related terms.');
    $ppr=vp3_ad_cents(vp3_ad_field($input,'ppr',10));$ppc=vp3_ad_cents(vp3_ad_field($input,'ppc',10));
    $product=null;
    $instructions=vp3_ad_field($input,'likeness_instructions',1000,false);
    $productId=null;$productUrl='';
    if(($input['source']??'')==='vp3'){
        $productId=(int)($input['product_id']??0);
        $product=agent_commerce_product_v800($db,$productId,$owner);
        if(!$product||empty($product['is_active']))throw new DomainException('Choose an active VP3 product you own.',403);
        $name=$product['title'];$description=$product['description'];
    }elseif(($input['source']??'')==='external'){
        $name=vp3_ad_field($input,'product',190);$description=vp3_ad_field($input,'description',1000,false);
        $productUrl=vp3_ad_url($input,'product_url');
    }else throw new InvalidArgumentException('Choose VP3 or external product.');
    $offerCost=$input['offer_cost']??null;
    if($offerCost!==null&&!in_array($offerCost,['free','paid'],true))throw new InvalidArgumentException('Choose free or paid.');
    $attachmentKey=vp3_ad_field($input,'attachment_key',80,false);
    $attachmentName='';
    if($rev&&(!array_key_exists('attachment_key',$input)||$offerCost===null)){
        $existing=ad_row($db,'SELECT brief FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=? AND revision=?',[$id,$owner,$rev]);
        $prior=json_decode($existing['brief']??'{}',true);
        $offerCost??=$prior['offer_cost']??'paid';
        if(!array_key_exists('attachment_key',$input)){
            $attachmentKey=$prior['attachment_key']??'';
            $attachmentName=$prior['attachment_name']??'';
        }
    }
    if($attachmentKey!==''&&array_key_exists('attachment_key',$input)){
        $choice=ad_offer_choices($db,$owner)[$attachmentKey]??null;
        if(!$choice)throw new InvalidArgumentException('Choose a published promotion or reward you own.');
        $attachmentName=$choice['label'];
    }
    $previous=$rev?ad_row($db,'SELECT brief FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=? AND revision=?',[$id,$owner,$rev]):[];
    $termsOfSale=aff_campaign_terms($db,$owner,$input,json_decode($previous['brief']??'{}',true),$product,$productUrl);
    ad_affiliate_destination($termsOfSale['affiliate_url'],$termsOfSale['affiliate_subid'],'preview');
    $brief=json_encode($termsOfSale+['offer_cost'=>$offerCost??'paid','attachment_key'=>$attachmentKey,'attachment_name'=>$attachmentName,'brand'=>$brand,'product'=>$name,'description'=>$description,'product_url'=>$productUrl,
        'keywords'=>$terms,'instructions'=>$instructions],JSON_THROW_ON_ERROR);
    ad_tx($db,static function()use($db,$owner,$id,$rev,$input,$status,$category,$productId,$brief,$ppr,$ppc,$mime,$image){
        $now=gmdate('Y-m-d H:i:s');
        if(!$rev){
            $q=$db->prepare('INSERT INTO vp3_ad_campaigns_v1(id,owner_user_id,revision,status,category,product_id,brief,ppr,ppc,mime,artwork,updated_at) VALUES(?,?,1,?,?,?,?,?,?,?,?,?)');
            $q->execute([$id,$owner,$status,$category,$productId,$brief,$ppr,$ppc,$mime,$image,$now]);
            ad_funds_ensure($db,$owner);
            ad_query($db,'INSERT INTO vp3_ad_budgets(campaign) VALUES(?)',[$id]);
            if(array_key_exists('daily_cap',$input)||array_key_exists('lifetime_cap',$input))
                ad_budget_save($db,$owner,$id,$input);
        }else{
            $args=[$status,$category,$productId,$brief,$ppr,$ppc,$now];
            $sql='UPDATE vp3_ad_campaigns_v1 SET revision=revision+1,status=?,category=?,product_id=?,brief=?,ppr=?,ppc=?,updated_at=?';
            if($image!==null){$sql.=',mime=?,artwork=?';array_push($args,$mime,$image);}
            $q=$db->prepare($sql.' WHERE id=? AND owner_user_id=? AND revision=?');$q->execute([...$args,$id,$owner,$rev]);
            if($q->rowCount()!==1)throw new DomainException('Campaign changed. Reopen it before saving.',409);
        }
        ad_archive_published($db,$id);
    });
    return $id;
}

/** Preserve complete phrase matches, and recognize an individual noun inside a phrase. */
function vp3_ad_observed_terms(array $keywords): array
{
    $terms=[];
    foreach($keywords as $phrase){
        $words=explode(' ',vp3_ad_term($phrase));
        foreach($words as $i=>$word){
            if($word==='')continue;
            for($n=1;$n<=count($words)-$i;$n++){
                $term=implode(' ',array_slice($words,$i,$n));$terms[$term]=true;
                if(strlen($term)>3&&str_ends_with($term,'s')&&!str_ends_with($term,'ss'))$terms[substr($term,0,-1)]=true;
            }
        }
    }
    return $terms;
}

function vp3_ad_live_sql(string $joins=''): string
{
    return " FROM vp3_ad_campaigns_v1 c JOIN users u ON u.id=c.owner_user_id AND u.is_active=1
        LEFT JOIN agent_commerce_products_v800 p ON p.id=c.product_id AND p.owner_user_id=c.owner_user_id $joins
        WHERE c.status='active' AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=c.id) AND (c.product_id IS NULL OR p.is_active=1)";
}

// Keep option tracking optional for campaigns with no configured variants.
// Filter before choosing a winner. Restock watches and owner previews can still open.
function vp3_ad_stock_blocked_sql_v5():string
{
    if(!table_exists('vp3_ad_variants'))return '0';
    $same='v.campaign=c.id AND v.revision=c.revision AND v.brand=c.owner_user_id';
    return "(EXISTS(SELECT 1 FROM vp3_ad_variants v WHERE $same)
        AND NOT EXISTS(SELECT 1 FROM vp3_ad_variants v WHERE $same AND v.active=1 AND v.stock>0))";
}

const AD_DELIVERY_BLOCKERS = [
    'account'=>'Brand account inactive','draft'=>'Unpublished draft','paused'=>'Campaign paused',
    'hold'=>'Admin hold','stock'=>'No listed option in stock','product'=>'Catalog product unavailable','funds'=>'Insufficient brand balance',
    'budget_pause'=>'Budget delivery paused','daily'=>'Daily limit','lifetime'=>'Lifetime limit',
];

/** Owner's view of ordinary billable delivery. No shopper, test placement or charge is created. */
function ad_owner_delivery_status(PDO $db, int $owner, int $now): array
{
    $rows = ad_query($db, 'SELECT c.id,c.revision,c.brief,c.status,c.product_id,c.ppr,c.ppc,
        u.is_active AS owner_active,p.is_active AS product_active,h.reason AS hold_reason,w.balance,
        '.vp3_ad_stock_blocked_sql_v5().' AS stock_blocked,
        b.paused,b.daily_cap,b.lifetime_cap,b.spent,b.day_start,b.day_spent
        FROM vp3_ad_campaigns_v1 c JOIN users u ON u.id=c.owner_user_id
        LEFT JOIN agent_commerce_products_v800 p ON p.id=c.product_id AND p.owner_user_id=c.owner_user_id
        LEFT JOIN vp3_ad_holds h ON h.campaign=c.id
        LEFT JOIN vp3_ad_wallets w ON w.brand=c.owner_user_id
        LEFT JOIN vp3_ad_budgets b ON b.campaign=c.id
        WHERE c.owner_user_id=? ORDER BY c.updated_at DESC,c.id', [$owner]);
    $day = ad_utc_day($now);
    $campaigns = [];
    foreach ($rows as $row) {
        $cost = ad_delivery_cost((int)$row['ppr'], (int)$row['ppc']);
        $blocked = [];
        if (!(int)$row['owner_active']) $blocked[] = 'account';
        if ($row['status'] !== 'active') $blocked[] = $row['status'] === 'paused' ? 'paused' : 'draft';
        if ($row['hold_reason'] !== null) $blocked[] = 'hold';
        if ($row['product_id'] !== null && !(int)$row['product_active']) $blocked[] = 'product';
        if (!empty($row['stock_blocked'])) $blocked[]='stock';
        if ($cost > 0 && $cost > (int)$row['balance']) $blocked[] = 'funds';
        $row['blockers'] = array_merge($blocked, ad_budget_blockers($row, $cost, $day));
        $row['cost'] = $cost;
        $campaigns[$row['id']] = $row;
    }
    return $campaigns;
}

function vp3_ad_key(array $row): string{return 'ad-'.$row['id'].'-'.$row['revision'];}

function vp3_ad_live(PDO $db,string $key,bool $pixels=false,bool $lock=false): ?array
{
    if(!preg_match('/\Aad-([a-f0-9]{32})-([1-9][0-9]*)\z/D',$key,$parts)||!table_exists('vp3_ad_holds'))return null;
    $q=$db->prepare('SELECT c.id,c.owner_user_id,c.product_id,c.revision,c.ppr,c.ppc,c.category,c.brief,c.mime'.($pixels?',c.artwork':'').vp3_ad_live_sql() .' AND c.id=? AND c.revision=?'.($lock&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$parts[1],$parts[2]]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return $row?json_decode($row['brief'],true,16,JSON_THROW_ON_ERROR)+$row:null;
}

function vp3_ad_rank(PDO $db,array $match,?array $testCampaign=null,bool $replaceCandidate=false,int $shopper=0,bool $all=false,?string $automaticParent=null): array
{
    if(!$testCampaign){
        // Never let a demonstration winner escape the live category and budget filter.
        unset($match['campaign'],$match['creative']);
        $match['winner']=null;$match['eligible']=[];
        if(($match['analysis']??'')==='complete')$match['reason']='No available campaign matches this product.';
    }
    if(($match['analysis']??'')!=='complete'||!table_exists('vp3_ad_campaigns_v1'))return $match;
    if(!table_exists('vp3_ad_holds')||(!$testCampaign&&!table_exists('vp3_ad_wallets')))return array_replace($match,['winner'=>null,'eligible'=>[],'reason'=>'Advertising is awaiting Database Upgrade.']);
    $terms=vp3_ad_observed_terms($match['advertising_keywords']??[]);
    if(!$terms)return $match;
    $budgetJoin=$testCampaign?'':' LEFT JOIN vp3_ad_budgets b ON b.campaign=c.id LEFT JOIN vp3_ad_wallets w ON w.brand=c.owner_user_id';
    $fields=$testCampaign?'':',w.balance,b.paused,b.daily_cap,b.lifetime_cap,b.spent,b.day_start,b.day_spent,
        EXISTS(SELECT 1 FROM vp3_ad_deals d WHERE d.campaign=c.id AND d.status=\'accepted\' AND d.artist=?) artist_view';
    $exclude=!$testCampaign&&$shopper>0&&table_exists('vp3_ad_muted_campaigns');
    $q=$db->prepare('SELECT c.id,c.owner_user_id,c.revision,c.brief,c.category,c.ppr,c.ppc'.$fields.vp3_ad_live_sql($budgetJoin).' AND c.category IN ('.implode(',',array_fill(0,count($terms),'?')).')'
        .($testCampaign?'':' AND NOT '.vp3_ad_stock_blocked_sql_v5())
        .($exclude?' AND NOT EXISTS (SELECT 1 FROM vp3_ad_muted_campaigns muted WHERE muted.campaign=c.id AND muted.shopper=?)':''));
    $q->execute($testCampaign?array_keys($terms):[$shopper,...array_keys($terms),...($exclude?[$shopper]:[])]);$eligible=[];
    $day=ad_utc_day(time());$brand=vp3_ad_term($match['observed_brand']??'');
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $recent=!$testCampaign&&$shopper>0&&$automaticParent!==null
        ?vp3_ad_recent_campaigns($db,$shopper,$automaticParent,time()):[];
    $preferences=$exclude&&table_exists('vp3_shopping_preferences')&&vp3_ad_shopper_setting($db,$shopper)['enabled']
        ?vp3_shopping_preferences($db,$shopper)['preferences']:[];
    $limited=false;
    if($testCampaign&&$replaceCandidate){
        $rows=array_filter($rows,static fn($row)=>$row['id']!==$testCampaign['id']);
    }
    if($testCampaign&&($replaceCandidate||$testCampaign['status']!=='active')&&isset($terms[$testCampaign['category']]))$rows[]=$testCampaign;
    foreach($rows as $row){
        if(!$testCampaign){
            if(isset($recent[$row['id']])){$limited=true;continue;}
            $billable=$shopper!==(int)$row['owner_user_id'] && !$row['artist_view'];
            $cost=$billable?ad_delivery_cost((int)$row['ppr'],(int)$row['ppc']):0;
            if(!ad_budget_fits($row,$cost,$day)||($cost>0 && $cost>(int)$row['balance']))continue;
        }
        $ad=json_decode($row['brief'],true,16,JSON_THROW_ON_ERROR);
        $hits=array_values(array_filter($ad['keywords'],static fn($term)=>isset($terms[$term])));
        $eligible[]=['id'=>vp3_ad_key($row),'label'=>$ad['brand'].' · '.$ad['product'],'hits'=>$hits,
            'preference'=>vp3_shopping_score($preferences,$ad,$row['category']),
            'priority'=>$brand!==''&&$brand===vp3_ad_term($ad['brand']),'ppr'=>(int)$row['ppr'],'ppc'=>(int)$row['ppc'],'ad'=>$ad];
    }
    if(!$eligible){
        if(!$testCampaign&&!$db->query('SELECT 1 FROM vp3_ad_campaigns_v1 LIMIT 1')->fetchColumn())return $match;
        unset($match['campaign'],$match['creative']);$match['winner']=null;$match['eligible']=[];$match['reason']=$limited?'Recently shown campaigns were skipped for 24 hours. No other campaign matched.':'No available campaign matches this product within its delivery limits.';
        return $match;
    }
    usort($eligible,static fn($a,$b)=>($b['priority']<=>$a['priority'])?:(count($b['hits'])<=>count($a['hits']))?:($b['preference']<=>$a['preference'])?:($b['ppr']<=>$a['ppr'])?:($b['ppc']<=>$a['ppc'])?:strcmp($a['id'],$b['id']));
    $top=$eligible[0];$ad=$top['ad'];
    $match['winner']=$top['id'];$match['reason']=($top['priority']?'Product brand matched. ':'').'Matched '.implode(', ',$top['hits']).'. Relevance ranks first. Equal matches use shopping preferences, then render and click bids.';
    $match['eligible']=array_map(static fn($item)=>array_intersect_key($item,array_flip(['id','label','hits'])),$all?$eligible:array_slice($eligible,0,15));
    $match['campaign']=array_intersect_key($ad,array_flip(['brand','product','affiliate_url']));
    $match['creative']=url('/advertising-image.php?creative='.rawurlencode($top['id']));
    return $match;
}
