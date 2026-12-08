<?php
declare(strict_types=1);

function ad_funds_install(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS vp3_ad_wallets (
        brand BIGINT PRIMARY KEY, balance BIGINT NOT NULL DEFAULT 0, after_deposit BIGINT NOT NULL DEFAULT 0,
        notice_tier INT NOT NULL DEFAULT 0, entries BIGINT NOT NULL DEFAULT 0)');
    $db->exec('CREATE TABLE IF NOT EXISTS vp3_ad_deposits (
        id CHAR(32) PRIMARY KEY, brand BIGINT NOT NULL, amount INT NOT NULL, live INT NOT NULL,
        session_id VARCHAR(191) NULL UNIQUE, intent VARCHAR(191) NULL UNIQUE, paid INT NOT NULL DEFAULT 0,
        refunded INT NOT NULL DEFAULT 0, created_at BIGINT NOT NULL, paid_at BIGINT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS vp3_ad_wallet_entries (
        id VARCHAR(110) PRIMARY KEY, sequence_no BIGINT NOT NULL, brand BIGINT NOT NULL, kind VARCHAR(16) NOT NULL, delta BIGINT NOT NULL,
        balance_after BIGINT NOT NULL, placement CHAR(32) NULL, deposit CHAR(32) NULL, created_at BIGINT NOT NULL'
        .($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?', INDEX by_brand(brand,created_at)':'').')');
    $db->exec('INSERT INTO vp3_ad_wallets(brand) SELECT DISTINCT c.owner_user_id FROM vp3_ad_campaigns_v1 c
        LEFT JOIN vp3_ad_wallets w ON w.brand=c.owner_user_id WHERE w.brand IS NULL');
}

function ad_funds_ensure(PDO $db,int $brand): void
{
    $suffix=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ON DUPLICATE KEY UPDATE brand=VALUES(brand)':' ON CONFLICT(brand) DO NOTHING';
    ad_query($db,'INSERT INTO vp3_ad_wallets(brand) VALUES(?)'.$suffix,[$brand]);
}

/** Call inside the same transaction as the funded delivery or Stripe receipt. */
function ad_funds_entry(PDO $db,int $brand,string $kind,int $delta,string $reference,bool $post=true): bool
{
    if(!$db->inTransaction())throw new LogicException('Advertising funds require a transaction.');
    $wallet=ad_row($db,'SELECT balance,entries FROM vp3_ad_wallets WHERE brand=?'.ad_lock($db),[$brand]);
    if(!$wallet)return false;
    $next=(int)$wallet['balance']+$delta;
    $spend=in_array($kind,['render','click'],true);
    if($spend&&$next<0)return false;
    if(!$post)return true;
    ad_query($db,'UPDATE vp3_ad_wallets SET balance=?,entries=entries+1'.($kind==='deposit'?', after_deposit=?, notice_tier=0':'').' WHERE brand=?',
        $kind==='deposit'?[$next,max(0,$next),$brand]:[$next,$brand]);
    $key=$kind.':'.$reference;
    ad_query($db,'INSERT INTO vp3_ad_wallet_entries(id,sequence_no,brand,kind,delta,balance_after,placement,deposit,created_at) VALUES(?,?,?,?,?,?,?,?,?)',
        [$key,1+(int)$wallet['entries'],$brand,$kind,$delta,$next,$spend?$reference:null,$spend?null:substr($reference,0,32),time()]);
    return true;
}

function ad_funds_history(PDO $db,int $brand,int $limit=30): array
{
    return ad_query($db,'SELECT w.*,p.campaign,p.revision,e.share,e.artist FROM vp3_ad_wallet_entries w
        LEFT JOIN vp3_ad_placements p ON p.id=w.placement LEFT JOIN vp3_ad_events e ON e.placement=p.id AND e.kind=w.kind
        WHERE w.brand=? ORDER BY w.sequence_no DESC LIMIT '.max(1,min(100,$limit)),[$brand])->fetchAll(PDO::FETCH_ASSOC);
}

function ad_funds_alert(PDO $db,int $brand,bool $pending,bool $lock=false): ?array
{
    if(!table_exists('vp3_ad_wallets'))return null;
    $wallet=ad_row($db,'SELECT balance,after_deposit,notice_tier FROM vp3_ad_wallets WHERE brand=?'.($lock?ad_lock($db):''),[$brand]);
    if(!$wallet)return null;
    $bids=ad_row($db,"SELECT MAX(c.ppr) ppr,MAX(c.ppc) ppc FROM vp3_ad_campaigns_v1 c
        JOIN vp3_ad_budgets b ON b.campaign=c.id WHERE c.owner_user_id=? AND c.status='active' AND b.paused=0
        AND NOT EXISTS(SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=c.id)",[$brand]);
    $bid=max((int)$bids['ppr'],(int)$bids['ppc']);
    $funds=(int)$wallet['balance'];
    if(!$bid||($funds>=$bid&&$funds*5>(int)$wallet['after_deposit']))return null;
    $tier=$funds<=0?2:1;
    if($pending&&$tier<=(int)$wallet['notice_tier'])return null;
    return ['campaign'=>'funds-'.$brand,'product'=>'Advertising balance','tier'=>$tier,'action'=>'Add funds',
        'summary'=>'Shared advertising balance: $'.number_format($funds/100,2).'.','url'=>url('/advertising.php#funds')];
}
