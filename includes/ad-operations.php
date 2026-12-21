<?php
declare(strict_types=1);

require_once __DIR__.'/ad-saved-offers.php';
require_once __DIR__.'/affiliate-network.php';
require_once __DIR__.'/ad-campaign-test.php';
require_once __DIR__.'/ad-art-draft.php';
require_once __DIR__.'/ad-performance.php';
require_once __DIR__.'/ad-budgets.php';
require_once __DIR__.'/ad-funds.php';
require_once __DIR__.'/ad-recovery.php';

function ad_ops_install(PDO $db): void
{
    aff_install($db);
    ad_test_install($db);
    ad_art_install($db);
    $tables = [
        'recoveries' => 'deposit CHAR(32) PRIMARY KEY, brand BIGINT NOT NULL, amount BIGINT NOT NULL, balance BIGINT NOT NULL,
            snapshot MEDIUMTEXT NOT NULL, created_at BIGINT NOT NULL, placement CHAR(32) NULL, delivery_product VARCHAR(190) NULL,
            charge BIGINT NULL, delivery_balance BIGINT NULL, conversation_id BIGINT NULL, message_id BIGINT NULL UNIQUE',
        'holds' => 'campaign CHAR(32) PRIMARY KEY, actor BIGINT NOT NULL, reason VARCHAR(250) NOT NULL',
        'audit' => 'id CHAR(32) PRIMARY KEY, campaign CHAR(32) NOT NULL, actor BIGINT NOT NULL, action VARCHAR(24) NOT NULL, note VARCHAR(250) NOT NULL, created_at BIGINT NOT NULL',
        'rates' => 'track BIGINT PRIMARY KEY, artist BIGINT NOT NULL, render_bp INT NOT NULL, affiliate_bp INT NOT NULL',
        'deals' => 'id CHAR(32) PRIMARY KEY, campaign CHAR(32) NOT NULL, brand BIGINT NOT NULL, artist BIGINT NOT NULL, track BIGINT NOT NULL, title VARCHAR(190) NOT NULL, start_sec INT NOT NULL, seconds INT NOT NULL, render_bp INT NOT NULL, affiliate_bp INT NOT NULL, turn BIGINT NOT NULL, status VARCHAR(16) NOT NULL, version INT NOT NULL, clip MEDIUMBLOB NULL, created_at BIGINT NOT NULL',
        'placements' => 'id CHAR(32) PRIMARY KEY, parent_key VARCHAR(80) NOT NULL UNIQUE, campaign CHAR(32) NOT NULL, revision INT NOT NULL, shopper BIGINT NOT NULL, brand BIGINT NOT NULL, product BIGINT NULL, artist BIGINT NOT NULL, deal CHAR(32) NOT NULL, render_bp INT NOT NULL, affiliate_bp INT NOT NULL, ppr INT NOT NULL, ppc INT NOT NULL, destination TEXT NOT NULL, matched TEXT NOT NULL, decision TEXT NOT NULL, personalized INT NOT NULL, created_at BIGINT NOT NULL',
        'offers' => 'placement CHAR(32) PRIMARY KEY, shopper BIGINT NOT NULL, product_name VARCHAR(190) NOT NULL, brand_name VARCHAR(120) NOT NULL, attachment_key VARCHAR(80) NOT NULL, attachment_name TEXT NOT NULL, message_id BIGINT NULL, requires_checkout INT NOT NULL, considered_at BIGINT NULL, saved_at BIGINT NULL',
        'events' => 'id CHAR(64) PRIMARY KEY, placement CHAR(32) NOT NULL, campaign CHAR(32) NOT NULL, artist BIGINT NOT NULL, kind VARCHAR(16) NOT NULL, reference VARCHAR(130) NOT NULL, origin_ref VARCHAR(130) NOT NULL, evidence CHAR(64) UNIQUE, gross BIGINT NOT NULL, share BIGINT NOT NULL, cleared INT NOT NULL, receipt VARCHAR(150) NOT NULL, actor BIGINT NOT NULL, created_at BIGINT NOT NULL',
        'accounts' => "artist BIGINT PRIMARY KEY, test_account VARCHAR(100) NOT NULL DEFAULT '', live_account VARCHAR(100) NOT NULL DEFAULT ''",
        'payouts' => "id CHAR(32) PRIMARY KEY, artist BIGINT NOT NULL, amount BIGINT NOT NULL, returned BIGINT NOT NULL DEFAULT 0, attempted_at BIGINT NOT NULL DEFAULT 0, mode VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, destination VARCHAR(100) NOT NULL, reference VARCHAR(150) NULL, actor BIGINT NOT NULL, created_at BIGINT NOT NULL, UNIQUE(mode,reference)",
    ];
    $indexes=['recoveries'=>'brand,placement','offers'=>'shopper,saved_at','deals'=>'campaign,status','placements'=>'campaign,created_at','events'=>'artist,cleared','payouts'=>'artist,status','audit'=>'campaign,created_at'];
    foreach($tables as $name=>$columns){
        $index=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'&&isset($indexes[$name])?', INDEX lookup_'.$name.'('.$indexes[$name].')':'';
        if($name==='events'&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$index.=', INDEX by_placement(placement,kind), INDEX by_campaign(campaign,created_at), INDEX by_reference(campaign,kind,reference)';
        $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_$name ($columns$index)");
    }
    ad_performance_install($db);
    ad_budget_install($db);
    ad_funds_install($db);
}
function ad_query(PDO $db,string $sql,array $args=[]): PDOStatement
{
    $q=$db->prepare($sql);$q->execute($args);return $q;
}
function ad_row(PDO $db,string $sql,array $args=[]): array
{
    return ad_query($db,$sql,$args)->fetch(PDO::FETCH_ASSOC)?:[];
}
function ad_lock(PDO $db): string {return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';}
/** Older SQLite drivers only expose BEGIN IMMEDIATE through the phone transaction coordinator. */
function ad_tx_active(PDO $db): bool
{
    return $db->inTransaction()||(function_exists('vp3_phone_transaction_active_v1')&&vp3_phone_transaction_active_v1($db));
}
function ad_tx(PDO $db,callable $action): mixed
{
    if(ad_tx_active($db))return $action();
    $db->beginTransaction();
    try{$result=$action();$db->commit();return $result;}
    catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function ad_id(): string {return bin2hex(random_bytes(16));}
function ad_share(int $gross,int $bp): int {return intdiv($gross*$bp+5000,10000);}
function ad_percent(string $raw): int
{
    $v=vp3_ad_cents($raw);if($v>10000)throw new InvalidArgumentException('Use a percentage between 0 and 100.');return $v;
}
function ad_text(string $s,int $max): string
{
    $s=trim($s);if($s===''||mb_strlen($s)>$max)throw new InvalidArgumentException('Enter a valid reference or reason.');return $s;
}
function ad_moderate(PDO $db,int $actor,string $id,int $version,bool $hold,string $reason): void
{
    ad_tx($db,static function()use($db,$actor,$id,$version,$hold,$reason){
        $reason=ad_text($reason,250);
        $c=ad_row($db,'SELECT revision FROM vp3_ad_campaigns_v1 WHERE id=?'.ad_lock($db),[$id]);
        if((int)($c['revision']??0)!==$version||!$c)throw new DomainException('The campaign changed. Refresh and review it again.');
        if($hold)ad_query($db,'INSERT INTO vp3_ad_holds(campaign,actor,reason) VALUES(?,?,?)',[$id,$actor,$reason]);
        else if(ad_query($db,'DELETE FROM vp3_ad_holds WHERE campaign=?',[$id])->rowCount()!==1)throw new DomainException('No active hold.');
        ad_query($db,'UPDATE vp3_ad_campaigns_v1 SET revision=revision+1 WHERE id=?',[$id]);
        ad_archive_published($db,$id);
        ad_query($db,'INSERT INTO vp3_ad_audit VALUES(?,?,?,?,?,?)',[ad_id(),$id,$actor,$hold?'suspend':'reinstate',$reason,time()]);
    });
}
function ad_event(PDO $db,array $p,string $kind,string $ref,int $gross,int $share,int $actor=0,bool $cleared=false,string $origin='',?int $createdAt=null): void
{
    $id=hash('sha256',json_encode([$p['campaign'],$kind,$ref],JSON_THROW_ON_ERROR));
    ad_query($db,'INSERT INTO vp3_ad_events(id,placement,campaign,artist,kind,reference,origin_ref,evidence,gross,share,cleared,receipt,actor,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$id,$p['id'],$p['campaign'],$p['artist'],$kind,$ref,$origin,in_array($kind,['sale','refund','purchase'],true)?hash('sha256',json_encode([$p['brand'],$kind,$ref])):null,$gross,$share,(int)$cleared,'',$actor,$createdAt??time()]);
}
function ad_affiliate_destination(string $url,string $parameter,string $token): string
{
    if($parameter==='')return $url;
    if(!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,39}$/D',$parameter))throw new InvalidArgumentException('Enter the affiliate network’s tracking parameter name.');
    foreach(explode('&',(string)parse_url($url,PHP_URL_QUERY)) as $pair){
        if(rawurldecode(explode('=',$pair,2)[0])===$parameter)throw new InvalidArgumentException('The tracking parameter already exists in the affiliate URL.');
    }
    $parts=explode('#',$url,2);
    return $parts[0].(str_contains($parts[0],'?')?'&':'?').$parameter.'='.$token.(isset($parts[1])?'#'.$parts[1]:'');
}
/** Called inside the same transaction as the newly delivered chat card. */
/** Only configured options on this exact campaign revision constrain new placements.
 * Saved watches still need to open a sold-out option for restock tracking.
 */
function ad_revision_stock_v5(PDO $db,int $brand,string $id,int $revision,bool $lock=false):array
{
    if(!table_exists('vp3_ad_variants'))return ['state'=>'untracked','options'=>[]];
    $rows=ad_query($db,'SELECT id,version,price_cents,active,stock FROM vp3_ad_variants
        WHERE campaign=? AND revision=? AND brand=? ORDER BY id LIMIT 101'.($lock?ad_lock($db):''),[$id,$revision,$brand])->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)>100)return ['state'=>'unavailable','options'=>[]];
    $state=$rows?'unavailable':'untracked';
    foreach($rows as $row)if((int)$row['active']===1&&(int)$row['stock']>0)$state='listed';
    return ['state'=>$state,'options'=>$rows];
}

function ad_record_delivery(PDO $db,array $campaign,array $row,array $match,bool $personal,bool $publicLink=false,bool $prepareOnly=false): array
{
    $cid=$campaign['id'];$brand=(int)$campaign['owner_user_id'];$owner=(int)$row['owner_user_id'];
    // Reacquire the same campaign lock used by option edits before any budget or wallet write.
    $current=vp3_ad_live($db,vp3_ad_key($campaign),false,true);
    if(!$current||(int)$current['owner_user_id']!==$brand||
        ad_revision_stock_v5($db,$brand,$cid,(int)$campaign['revision'],true)['state']==='unavailable'){
        throw new AdRenderBudgetUnavailable('Campaign or stock changed before delivery.');
    }
    $deal=ad_row($db,"SELECT id,artist,render_bp,affiliate_bp,title FROM vp3_ad_deals WHERE campaign=? AND status='accepted'".ad_lock($db),[$cid]);
    $token=ad_id();$p=['id'=>$token,'campaign'=>$cid,'artist'=>(int)($deal['artist']??0)];
    $charge=$owner!==$brand&&$owner!==$p['artist'];
    $ppr=$charge&&!$publicLink&&empty($match['free_fallback'])?(int)$campaign['ppr']:0;$ppc=$charge&&!$publicLink?(int)$campaign['ppc']:0;
    $now=time();
    // A PPC-only placement needs enough funds for a click before it can enter Chat.
    $required=!empty($match['free_fallback'])?0:ad_delivery_cost($ppr,$ppc);
    if(!$publicLink&&!ad_budget_authorize($db,$cid,$required,!$prepareOnly&&$ppr>0,$now,$brand,'render',$token))throw new AdRenderBudgetUnavailable('Campaign delivery is paused or the render exceeds available funds or the campaign budget.');
    if($prepareOnly)return [];
    ad_query($db,'INSERT INTO vp3_ad_placements VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[
        $token,$row['generation_id'],$cid,$campaign['revision'],$owner,$brand,$campaign['product_id']??null,$p['artist'],$deal['id']??'',$deal['render_bp']??0,$deal['affiliate_bp']??0,
        $ppr,$ppc,ad_affiliate_destination($campaign['affiliate_url'],$campaign['affiliate_subid']??'',$token),json_encode(array_values($match['advertising_keywords']??[]),JSON_THROW_ON_ERROR),(string)($match['reason']??''),(int)$personal,time()]);
    if(($campaign['affiliate_mode']??'outside')==='vp3'){
        ad_query($db,'INSERT INTO vp3_aff_clicks VALUES(?,?,?,?)',[$token,$campaign['store'],$campaign['store_item'],($owner===$brand||($owner>0&&$owner===$p['artist']))?0:$campaign['commission_bp']]);
    }
    if($charge && !$publicLink)ad_recovery_delivered($db,$brand,$token,$campaign['product'],$ppr);
    if(!$publicLink)ad_event($db,$p,'render',$token,$ppr,ad_share($ppr,(int)($deal['render_bp']??0)),0,false,'',$now);
    $supportsOffers=table_exists('vp3_ad_offers');
    $paid=($campaign['offer_cost']??'paid')!=='free';
    if($supportsOffers&&!empty($campaign['product_id'])){
        $paid=ad_catalog_requires_checkout($db,(int)$campaign['product_id'],$brand);
    }
    if($supportsOffers)ad_query($db,'INSERT INTO vp3_ad_offers(placement,shopper,product_name,brand_name,attachment_key,attachment_name,requires_checkout) VALUES(?,?,?,?,?,?,?)',
        [$token,$owner,$campaign['product'],$campaign['brand'],$campaign['attachment_key']??'',$campaign['attachment_name']??'',(int)$paid]);
    return ['requires_checkout'=>$paid,'id'=>$supportsOffers?$token:null,'url'=>url('/ad-visit.php?p='.$token),'audio'=>$deal?url('/ad-clip.php?p='.$token):null,'title'=>$deal['title']??''];
}
function ad_visit(PDO $db,int $shopper,string $token,bool $click): string
{
    return ad_placement_tx($db,static function()use($db,$shopper,$token,$click){
        $p=ad_row($db,'SELECT * FROM vp3_ad_placements WHERE id=? AND shopper=?'.ad_lock($db),[$token,$shopper]);
        if(!$p||ad_row($db,'SELECT campaign FROM vp3_ad_holds WHERE campaign=?'.ad_lock($db),[$p['campaign']]))throw new DomainException('Placement unavailable.');
        if($click && (int)$p['ppc']>0)ad_budget_read($db,$p['campaign'],true);
        $id=hash('sha256',json_encode([$p['campaign'],'click',$token]));
        if($click&&!ad_row($db,'SELECT id FROM vp3_ad_events WHERE id=?'.ad_lock($db),[$id])){
            $charge=(int)$p['ppc'];$now=time();
            if($charge && (!table_exists('vp3_ad_wallets')||!ad_budget_authorize($db,$p['campaign'],$charge,true,$now,(int)$p['brand'],'click',$token)))$charge=0;
            ad_event($db,$p,'click',$token,$charge,0,0,false,'',$now);
        }
        return $p['destination'];
    });
}
/** A settlement reference identifies one statement line per campaign. A refund reverses that exact line. */
function ad_conversion(PDO $db,int $actor,string $token,string $reference,int $commission,bool $refund,string $adjustment=''): void
{
    ad_tx($db,static function()use($db,$actor,$token,$reference,$commission,$refund,$adjustment){
        if(table_exists('vp3_aff_clicks')&&ad_row($db,'SELECT placement FROM vp3_aff_clicks WHERE placement=?',[$token]))throw new DomainException('Use the VP3 affiliate order to reconcile this placement.');
        $ref=ad_text($reference,125);
        $p=ad_row($db,'SELECT * FROM vp3_ad_placements WHERE id=?'.ad_lock($db),[$token]);
        if(!$p||!ad_row($db,"SELECT id FROM vp3_ad_events WHERE placement=? AND kind='click'",[$token]))throw new DomainException('Choose a placement with a recorded click.');
        if((int)$p['artist']>0)ad_query($db,'SELECT id FROM users WHERE id=?'.ad_lock($db),[$p['artist']])->fetchColumn();
        $old=ad_row($db,"SELECT * FROM vp3_ad_events WHERE campaign=? AND kind='sale' AND reference=?",[$p['campaign'],$ref]);
        if(!$refund){
            if($commission<1||$old)throw new DomainException('Enter a new order reference and a positive commission.');
            if(!empty($p['product'])){
                $order=ad_row($db,"SELECT o.metadata_json,o.amount_paid_cents,o.amount_refunded_cents FROM agent_commerce_orders_v800 o JOIN agent_commerce_order_items_v800 i ON i.order_id=o.id WHERE o.order_number=? AND o.owner_user_id=? AND i.product_id=? AND o.currency='usd' AND o.payment_status='paid'",[$ref,$p['brand'],$p['product']]);
                if(!$order||(json_decode((string)$order['metadata_json'],true)['ad_placement']??null)!==$token||$commission>(int)$order['amount_paid_cents']-(int)$order['amount_refunded_cents'])throw new DomainException('Enter the paid VP3 order number attributed to this click.');
            }
            ad_event($db,$p,'sale',$ref,$commission,ad_share($commission,(int)$p['affiliate_bp']),$actor,true);
            return;
        }
        if(!$old||$old['placement']!==$token)throw new DomainException('Choose the original confirmed commission.');
        $prior=ad_row($db,"SELECT COALESCE(SUM(gross),0) gross,COALESCE(SUM(share),0) share FROM vp3_ad_events WHERE placement=? AND kind='refund' AND origin_ref=?",[$token,$ref]);
        $remaining=(int)$old['gross']+(int)$prior['gross'];
        $amount=$commission?:$remaining;$adjustment=ad_text($adjustment?:$ref,125);
        if($amount<1||$amount>$remaining||ad_row($db,"SELECT id FROM vp3_ad_events WHERE campaign=? AND kind='refund' AND reference=?",[$p['campaign'],$adjustment]))throw new DomainException('This reversal exceeds the remaining commission or has already been recorded.');
        $artist=(int)$old['share']+(int)$prior['share']-ad_share($remaining-$amount,(int)$p['affiliate_bp']);
        ad_event($db,$p,'refund',$adjustment,-$amount,-$artist,$actor,true,$ref);
    });
}
function ad_checkout_attribution(PDO $db,int $shopper,int $brand,int $product,string $token): ?string
{
    $r=ad_row($db,"SELECT p.id FROM vp3_ad_placements p JOIN vp3_ad_events e ON e.placement=p.id AND e.kind='click' WHERE p.id=? AND p.shopper=? AND p.brand=? AND p.product=? AND e.created_at>=?",[$token,$shopper,$brand,$product,time()-7*86400]);
    return $r?$token:null;
}
