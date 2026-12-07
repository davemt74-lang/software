<?php
declare(strict_types=1);

final class AffiliateUnmatchedClick extends DomainException {}

function aff_issue(PDO $db,string $store,string $order,string $reason,string $click=''): void
{
    // A signed report may refer to a different merchant's click. Only retain a verified local click.
    $local=ad_row($db,'SELECT placement FROM vp3_aff_clicks WHERE store=? AND placement=?',[$store,$click]);
    $id=hash('sha256',json_encode([$store,$order,$reason,$local['placement']??'']));
    if(!ad_row($db,'SELECT id FROM vp3_aff_issues WHERE id=?',[$id])){
        ad_query($db,'INSERT INTO vp3_aff_issues VALUES(?,?,?,?,?,?)',[$id,$store,$order,$local['placement']??'',$reason,time()]);
    }
}

function aff_probe(PDO $db,array $store,array $report,int $sent): string
{
    $id=$report['probe']??null;
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Invalid test receipt.');
    if(!is_string($report['host']??null)||strtolower($report['host'])!==$store['host'])throw new DomainException('The storefront hostname does not match the connection.');
    $prior=ad_row($db,'SELECT * FROM vp3_aff_probes WHERE store=?',[$store['id']]);
    if(!$prior){
        ad_query($db,'INSERT INTO vp3_aff_probes VALUES(?,?,?,?)',[$store['id'],$id,$sent,time()]);
    }elseif($prior['probe']!==$id && (int)$prior['sent']<=$sent){
        ad_query($db,'UPDATE vp3_aff_probes SET probe=?,sent=?,received=? WHERE store=?',[$id,$sent,time(),$store['id']]);
    }
    return $id;
}

/** Resolve an order or placement only inside the brand's own store. */
function aff_trace_matches(PDO $db,int $brand,string $store,string $query): array
{
    return ad_query($db,'SELECT DISTINCT c.placement,f.product_name FROM vp3_aff_clicks c
        JOIN vp3_ad_placements p ON p.id=c.placement
        LEFT JOIN vp3_ad_offers f ON f.placement=p.id
        LEFT JOIN vp3_aff_orders o ON o.placement=c.placement AND o.store=c.store
        WHERE p.brand=? AND c.store=? AND (c.placement=? OR o.order_ref=?)',[$brand,$store,$query,$query])->fetchAll();
}

function aff_trace(PDO $db,int $brand,string $store,string $click): array
{
    $p=ad_row($db,'SELECT c.item,c.rate,p.id,p.campaign,p.revision,f.product_name,f.considered_at,f.saved_at,p.shopper
        FROM vp3_aff_clicks c JOIN vp3_ad_placements p ON p.id=c.placement
        LEFT JOIN vp3_ad_offers f ON f.placement=p.id
        WHERE p.brand=? AND c.store=? AND c.placement=?',[$brand,$store,$click]);
    if(!$p)return [];
    $steps=[];
    $add=static function(int $when,int $rank,string $label)use(&$steps){$steps[]=['time'=>$when,'rank'=>$rank,'label'=>$label];};
    foreach(ad_query($db,"SELECT kind,created_at FROM vp3_ad_events WHERE placement=? AND kind IN ('render','click')",[$click]) as $evt){
        $render=$evt['kind']==='render';
        $add((int)$evt['created_at'],$render?0:2,$render?'Sponsored ad rendered':'Shopper followed the affiliate link');
    }
    if($p['considered_at'])$add((int)$p['considered_at'],1,'Saved to Considering');
    if($p['saved_at']&&(int)$p['shopper']>0)$add((int)$p['saved_at'],4,'Added to Inbox');
    $orders=ad_query($db,'SELECT id,order_ref,eligible,returned,commission,updated FROM vp3_aff_orders WHERE placement=? AND store=? ORDER BY updated DESC,id',[$click,$store])->fetchAll();
    foreach($orders as $o){
        $history=ad_query($db,'SELECT returned,commission,received FROM vp3_aff_order_steps WHERE order_id=? ORDER BY returned',[$o['id']])->fetchAll();
        foreach($history as $h){
            $r=(int)$h['returned'];
            $stage=$r===0?'Payment confirmed':($r===(int)$o['eligible']?'Full refund':'Partial refund');
            $add((int)$h['received'],$r===0?3:5,$stage.' · Order '.$o['order_ref'].' · Refunded $'.number_format($r/100,2).' · Commission $'.number_format($h['commission']/100,2));
        }
    }
    usort($steps,static fn($a,$b)=>[$a['time'],$a['rank']]<=>[$b['time'],$b['rank']]);
    unset($p['shopper']);
    return ['placement'=>$p,'steps'=>$steps,'orders'=>$orders];
}
