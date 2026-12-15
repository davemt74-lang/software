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
    // Compare converted offers once per placement. Repeat fittings never multiply click or order revenue.
    // Keep all fitting metrics out of individual delivery reports.
    if($placement===null&&table_exists('vp3_try_on_looks')){
        $key=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'CAST(l.placement AS BINARY)':'l.placement';
        $funnel=ad_row($db,"SELECT COUNT(*) fittings, COUNT(DISTINCT p.id) tried,
            COUNT(DISTINCT CASE WHEN EXISTS(SELECT 1 FROM vp3_ad_events e WHERE e.placement=p.id AND e.kind='save') THEN p.id END) tried_saved,
            COUNT(DISTINCT CASE WHEN EXISTS(SELECT 1 FROM vp3_ad_events e WHERE e.placement=p.id AND e.kind IN ('purchase','sale')) THEN p.id END) tried_purchased
            FROM vp3_ad_placements p JOIN vp3_try_on_looks l ON $key=p.id AND l.owner_user_id=p.shopper
            WHERE $filter AND l.finished_at>0",$args);
        $m+=array_map('intval',$funnel);
        $m['fitting_rate']=$m['tried']?100*$m['tried_purchased']/$m['tried']:null;
    }
    $m['commission']=$m['outside_commission']+$m['network_commission'];
    $m['ctr']=$m['renders'] ? 100*$m['ad_clicks']/$m['renders'] : null;
    $m['purchase_rate']=$m['clicks'] ? 100*$m['converted']/$m['clicks'] : null;
    return $m;
}

function ad_performance_display(array $m): array
{
    $money=static fn(int $cents):string=>'$'.number_format($cents/100,2);
    $rate=static fn(?float $pct):string=>$pct===null?'—':number_format($pct,1).'%';
    $funnel=isset($m['fittings'])?['Completed try-ons'=>$m['fittings'],'Distinct offers tried'=>$m['tried'],
        'Tried and saved'=>$m['tried_saved'],'Tried and purchased'=>$m['tried_purchased'],
        'Purchase rate per tried offer'=>$rate($m['fitting_rate'])]:[];
    return $funnel+['Ad renders'=>$m['renders'],'Clicks'=>$m['clicks'],'Saved to Considering'=>$m['saves'],
        'Paid orders'=>$m['orders'],'Orders with a reported refund'=>$m['refunded_orders'],
        'Merchandise refunded (USD)'=>$money($m['returned']),'Ad spend (USD)'=>$money($m['spend']),
        'Net affiliate commission (USD)'=>$money($m['commission']),'Ad click-through rate'=>$rate($m['ctr']),
        'Purchase rate per click'=>$rate($m['purchase_rate'])];
}

function ad_delivery_report(PDO $db,int $brand,array $row): array
{
    $brief=json_decode($row['brief']??'{}',true);
    $observed=vp3_ad_observed_terms(json_decode($row['matched'],true)?:[]);
    $keywords=array_values(array_filter($brief['keywords']??[],static fn($term)=>isset($observed[$term])));
    $reason=match(true){
        str_starts_with($row['decision'],'Brand fallback')=>'Personalized image unavailable. Brand artwork delivered at no render charge. Click billing still applies.',
        str_starts_with($row['decision'],'Product brand matched.')=>'The photographed brand matched this campaign.',
        str_starts_with($row['decision'],'Next eligible campaign')=>'This campaign was the next eligible match within budget.',
        (bool)$keywords || str_starts_with($row['decision'],'Matched ')=>'The product photo matched this revision’s campaign keywords.',
        default=>'No matching explanation was recorded for this delivery.'
    };
    $metrics=ad_revision_performance($db,$brand,$row['campaign'],(int)$row['revision'],$row['id']);
    return ['product'=>$row['delivery_product']??$brief['product']??'Delivered ad','campaign'=>$row['campaign'],'revision'=>(int)$row['revision'],
        'archived'=>$row['brief']!==null,'personalized'=>(bool)$row['personalized'],'delivered_at'=>(int)$row['created_at'],
        'reason'=>$reason,'keywords'=>$keywords,'charge'=>(int)$row['charge'],
        'clicks'=>$metrics['clicks'],'click_spend'=>$metrics['click_spend'],'saves'=>$metrics['saves'],'orders'=>$metrics['orders']];
}

/** Only a recorded render is a delivery. Public affiliate visits can also have placements. */
function ad_campaign_deliveries(PDO $db,int $owner,string $campaign,string $before=''): array
{
    $brandCampaign=ad_row($db,'SELECT brief FROM vp3_ad_campaigns_v1 WHERE owner_user_id=? AND id=?',[$owner,$campaign]);
    if(!$brandCampaign)throw new DomainException('Campaign unavailable.',404);
    $args=[$campaign,$owner];
    $boundary='';
    if($before!==''){
        $anchor=ad_row($db,"SELECT r.created_at FROM vp3_ad_events r JOIN vp3_ad_placements p ON p.id=r.placement
            WHERE r.id=? AND r.kind='render' AND p.campaign=? AND p.brand=?",[$before,$campaign,$owner]);
        if(!$anchor)throw new DomainException('History page unavailable.',404);
        $boundary=' AND (r.created_at<? OR (r.created_at=? AND r.id<?))';
        array_push($args,$anchor['created_at'],$anchor['created_at'],$before);
    }
    $rows=ad_query($db,"SELECT r.id,r.created_at,r.gross,p.revision,p.id placement,o.considered_at
        FROM vp3_ad_events r JOIN vp3_ad_placements p ON p.id=r.placement AND p.campaign=r.campaign
        LEFT JOIN vp3_ad_offers o ON o.placement=p.id
        WHERE r.campaign=? AND p.brand=? AND r.kind='render' $boundary
        ORDER BY r.created_at DESC,r.id DESC LIMIT 26",$args)->fetchAll(PDO::FETCH_ASSOC);
    $next=null;
    if(count($rows)>25){
        array_pop($rows);
        $next=end($rows)['id'];
    }
    if($rows){
        $placements=array_column($rows,'placement');
        $slots=implode(',',array_fill(0,count($placements),'?'));
        $activity=ad_query($db,"SELECT e.placement,
            COUNT(CASE WHEN e.kind='click' THEN 1 END) clicks,
            COUNT(DISTINCT CASE WHEN e.kind IN ('purchase','sale') THEN e.reference END) orders
            FROM vp3_ad_events e WHERE e.campaign=? AND e.placement IN ($slots) GROUP BY e.placement",
            array_merge([$campaign],$placements))->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        foreach($rows as &$row){
            $row+=$activity[$row['placement']];
            unset($row['placement']);
        }
        unset($row);
    }
    return ['product'=>json_decode($brandCampaign['brief'],true)['product'],'rows'=>$rows,'next'=>$next];
}

function ad_render_details(PDO $db,int $owner,string $render): array
{
    $row=ad_row($db,"SELECT p.id,p.campaign,p.revision,p.created_at,p.personalized,p.matched,p.decision,
        r.gross AS charge,v.brief,o.product_name AS delivery_product
        FROM vp3_ad_events r JOIN vp3_ad_placements p ON p.id=r.placement AND p.campaign=r.campaign
        LEFT JOIN vp3_ad_published_revisions v ON v.campaign=p.campaign AND v.revision=p.revision AND v.brand=p.brand
        LEFT JOIN vp3_ad_offers o ON o.placement=p.id
        WHERE r.id=? AND r.kind='render' AND p.brand=?",[$render,$owner]);
    if(!$row)throw new DomainException('Delivery unavailable.',404);
    return ad_delivery_report($db,$owner,$row);
}
