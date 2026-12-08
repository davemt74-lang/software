<?php
declare(strict_types=1);

/** A live placement already carries an immutable campaign, owner and revision. */
function ad_performance_install(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_published_revisions (
        campaign CHAR(32) NOT NULL, revision INT NOT NULL, brand BIGINT NOT NULL, product_id BIGINT NULL,
        brief TEXT NOT NULL, artwork MEDIUMBLOB NOT NULL, mime VARCHAR(32) NOT NULL,
        PRIMARY KEY(campaign,revision))");
    ad_archive_published($db);
}

function ad_archive_published(PDO $db, ?string $campaign=null): void
{
    $sql="INSERT INTO vp3_ad_published_revisions(campaign,revision,brand,product_id,brief,artwork,mime)
        SELECT c.id,c.revision,c.owner_user_id,c.product_id,c.brief,c.artwork,c.mime FROM vp3_ad_campaigns_v1 c
        LEFT JOIN vp3_ad_published_revisions r ON r.campaign=c.id AND r.revision=c.revision
        WHERE c.status='active' AND NOT EXISTS (SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=c.id)
        AND r.campaign IS NULL";
    ad_query($db,$sql.($campaign===null?'':' AND c.id=?'),$campaign===null?[]:[$campaign]);
}

function ad_performance_revisions(PDO $db,int $owner,string $campaign): array
{
    if(!ad_row($db,'SELECT id FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?',[$campaign,$owner]))
        throw new DomainException('Campaign unavailable.',404);
    // Pre-upgrade placements retain their real attribution even if their historical image was overwritten.
    $rows=ad_query($db,'SELECT revision FROM vp3_ad_published_revisions WHERE campaign=? AND brand=?
        UNION SELECT revision FROM vp3_ad_placements WHERE campaign=? AND brand=? ORDER BY revision DESC',
        [$campaign,$owner,$campaign,$owner]);
    return array_map('intval',$rows->fetchAll(PDO::FETCH_COLUMN));
}

function ad_revision_performance(PDO $db,int $owner,string $campaign,int $revision,?string $placement=null): array
{
    $args=[$owner,$campaign,$revision];
    $filter='p.brand=? AND p.campaign=? AND p.revision=?';
    if($placement!==null){$filter.=' AND p.id=?';$args[]=$placement;}
    // Aggregate each source independently. Joining order snapshots directly to individual events multiplies spend and refunds.
    $events=ad_row($db,"SELECT
        COUNT(CASE WHEN e.kind='render' THEN 1 END) renders,
        COUNT(CASE WHEN e.kind='click' THEN 1 END) clicks,
        COUNT(CASE WHEN e.kind='click' AND EXISTS (SELECT 1 FROM vp3_ad_events v WHERE v.placement=p.id AND v.kind='render') THEN 1 END) ad_clicks,
        COUNT(CASE WHEN e.kind='purchase' OR (e.kind='sale' AND NOT EXISTS (SELECT 1 FROM vp3_ad_events v
            WHERE v.placement=p.id AND v.kind='purchase' AND v.reference=e.reference)) THEN 1 END) orders,
        COUNT(DISTINCT CASE WHEN e.kind IN ('purchase','sale') AND EXISTS (SELECT 1 FROM vp3_ad_events v WHERE v.placement=p.id AND v.kind='click') THEN p.id END) converted,
        SUM(CASE WHEN e.kind='click' THEN e.gross ELSE 0 END) click_spend,
        SUM(CASE WHEN e.kind IN ('render','click') THEN e.gross ELSE 0 END) spend,
        SUM(CASE WHEN e.kind IN ('sale','refund') THEN e.gross ELSE 0 END) outside_commission
        FROM vp3_ad_placements p JOIN vp3_ad_events e ON e.placement=p.id WHERE $filter",$args);
    $saves=ad_row($db,"SELECT COUNT(*) saves FROM vp3_ad_placements p JOIN vp3_ad_offers o ON o.placement=p.id
        WHERE $filter AND o.considered_at IS NOT NULL",$args);
    $orders=ad_row($db,"SELECT COUNT(CASE WHEN o.returned>0 THEN 1 END) refunded_orders,
        SUM(o.returned) returned, SUM(o.commission) network_commission
        FROM vp3_ad_placements p JOIN vp3_aff_orders o ON o.placement=p.id WHERE $filter",$args);
    $m=array_map('intval',$events+$saves+$orders);
    $m['commission']=$m['outside_commission']+$m['network_commission'];
    $m['ctr']=$m['renders'] ? 100*$m['ad_clicks']/$m['renders'] : null;
    $m['purchase_rate']=$m['clicks'] ? 100*$m['converted']/$m['clicks'] : null;
    return $m;
}

function ad_performance_display(array $m): array
{
    $money=static fn(int $cents):string=>'$'.number_format($cents/100,2);
    $rate=static fn(?float $pct):string=>$pct===null?'—':number_format($pct,1).'%';
    return ['Ad renders'=>$m['renders'],'Clicks'=>$m['clicks'],'Saved to Considering'=>$m['saves'],
        'Paid orders'=>$m['orders'],'Orders with a reported refund'=>$m['refunded_orders'],
        'Merchandise refunded (USD)'=>$money($m['returned']),'Ad spend (USD)'=>$money($m['spend']),
        'Net affiliate commission (USD)'=>$money($m['commission']),'Ad click-through rate'=>$rate($m['ctr']),
        'Purchase rate per click'=>$rate($m['purchase_rate'])];
}
