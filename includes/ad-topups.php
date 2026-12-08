<?php
declare(strict_types=1);
require_once __DIR__.'/ad-payouts.php';

function ad_topup_checkout(PDO $db,int $brand,string $id,int $amount,callable $request): string
{
    if(!billing_stripe_configured()||billing_stripe_webhook_secret()==='')throw new DomainException('Configure Stripe Checkout and the billing webhook to add funds.');
    if(!preg_match('/^[a-f0-9]{32}$/D',$id)||$amount<50||$amount>99999999)throw new InvalidArgumentException('Enter a USD amount from $0.50 to $999,999.99.');
    $live=(int)(ad_mode()==='live');
    $row=ad_tx($db,static function()use($db,$brand,$id,$amount,$live){
        ad_funds_ensure($db,$brand);
        $r=ad_row($db,'SELECT * FROM vp3_ad_deposits WHERE id=?'.ad_lock($db),[$id]);
        if(!$r){
            ad_query($db,'INSERT INTO vp3_ad_deposits(id,brand,amount,live,created_at) VALUES(?,?,?,?,?)',[$id,$brand,$amount,$live,time()]);
            return [];
        }
        if((int)$r['brand']!==$brand||(int)$r['amount']!==$amount||(int)$r['live']!==$live||(int)$r['paid']||time()-(int)$r['created_at']>=86400)
            throw new DomainException('Reopen the funding form for a new checkout.');
        return $r;
    });
    $metadata=['vp3_kind'=>'advertising_funds','vp3_deposit'=>$id,'vp3_brand'=>(string)$brand];
    $params=['mode'=>'payment','payment_method_types'=>['card'],'client_reference_id'=>$id,'metadata'=>$metadata,
        'payment_intent_data'=>['metadata'=>$metadata],
        'line_items'=>[['price_data'=>['currency'=>'usd','unit_amount'=>$amount,'product_data'=>['name'=>'VP3 prepaid advertising funds']],'quantity'=>1]],
        'success_url'=>billing_absolute_url('/advertising.php?funding=returned#funds'),'cancel_url'=>billing_absolute_url('/advertising.php?funding=canceled#funds')];
    $session=!empty($row['session_id'])?$request('GET','checkout/sessions/'.rawurlencode($row['session_id'])):
        $request('POST','checkout/sessions',$params,'vp3-ad-deposit-'.$id);
    $sid=$session['id']??'';$url=$session['url']??'';
    if(!is_string($sid)||!preg_match('/^cs_[a-zA-Z0-9_]+$/D',$sid)||!is_string($url)||parse_url($url,PHP_URL_SCHEME)!=='https'
        ||parse_url($url,PHP_URL_HOST)!=='checkout.stripe.com'||($session['status']??'')!=='open')
        throw new DomainException('Checkout is no longer open. Check your balance before starting another.');
    ad_query($db,'UPDATE vp3_ad_deposits SET session_id=? WHERE id=? AND (session_id IS NULL OR session_id=?)',[$sid,$id,$sid]);
    if(ad_row($db,'SELECT session_id FROM vp3_ad_deposits WHERE id=?',[$id])['session_id']!==$sid)throw new RuntimeException('Checkout session changed.');
    return $url;
}

/** The billing endpoint verifies Stripe's signature before dispatch. */
function ad_topup_event(PDO $db,array $event): void
{
    $type=$event['type']??'';
    if(!in_array($type,['checkout.session.completed','checkout.session.async_payment_succeeded','charge.refunded'],true))return;
    $o=$event['data']['object']??[];$meta=$o['metadata']??[];$id=$meta['vp3_deposit']??'';
    if(($meta['vp3_kind']??'')!=='advertising_funds'||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))return;
    $refund=$type==='charge.refunded';
    if(!$refund&&($o['payment_status']??'')!=='paid')return;
    ad_placement_tx($db,static function()use($db,$event,$o,$meta,$id,$refund){
        $r=ad_row($db,'SELECT * FROM vp3_ad_deposits WHERE id=?'.ad_lock($db),[$id]);
        if(!$r)throw new DomainException('Funding request unavailable.');
        $intent=$o['payment_intent']??null;$amount=$o[$refund?'amount':'amount_total']??null;
        if(!is_bool($event['livemode']??null)||(int)$event['livemode']!==(int)$r['live']||($o['livemode']??null)!==$event['livemode']
            ||($o['currency']??'')!=='usd'||(string)$r['brand']!==($meta['vp3_brand']??'')||$amount!==(int)$r['amount']
            ||!is_string($intent)||!preg_match('/^pi_[A-Za-z0-9_]+$/D',$intent)||($r['intent']!==null&&$r['intent']!==$intent))
            throw new DomainException('Payment does not match the funding request.');
        $brand=(int)$r['brand'];$returned=(int)$r['refunded'];
        if($refund){
            $total=$o['amount_refunded']??null;
            if(!is_int($total)||$total<0||$total>$amount)throw new DomainException('Invalid refund amount.');
            if($total<=$returned)return;
            ad_query($db,'UPDATE vp3_ad_deposits SET refunded=?,intent=? WHERE id=?',[$total,$intent,$id]);
            if($r['paid']&&$r['live']&&!ad_funds_entry($db,$brand,'refund',$returned-$total,$id.':'.$total))throw new RuntimeException('Wallet unavailable.');
            return;
        }
        $sid=$o['id']??'';
        if(($o['mode']??'')!=='payment'||($o['client_reference_id']??'')!==$id||!is_string($sid)||!preg_match('/^cs_[a-zA-Z0-9_]+$/D',$sid)
            ||($r['session_id']!==null&&$sid!==$r['session_id']))throw new DomainException('Checkout session mismatch.');
        if($r['paid'])return;
        ad_query($db,'UPDATE vp3_ad_deposits SET paid=1,session_id=?,intent=?,paid_at=? WHERE id=?',[$sid,$intent,time(),$id]);
        if($r['live']){
            if(!ad_funds_entry($db,$brand,'deposit',$amount,$id))throw new RuntimeException('Wallet unavailable.');
            if($returned&&!ad_funds_entry($db,$brand,'refund',-$returned,$id.':'.$returned))throw new RuntimeException('Wallet unavailable.');
            ad_recovery_funded($db,$brand,$id,$amount);
        }
    });
}
