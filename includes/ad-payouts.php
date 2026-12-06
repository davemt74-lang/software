<?php
declare(strict_types=1);
require_once __DIR__.'/advertising-campaigns-v1.php';
require_once __DIR__.'/billing-stripe.php';

function ad_mode(): string
{
    $key=billing_stripe_secret_key();
    if(preg_match('/^(sk|rk)_(test|live)_/',$key,$m))return $m[2];
    throw new DomainException('Configure the platform Stripe secret key first.');
}
function ad_account_lock(PDO $db,int $artist): array
{
    if(!ad_row($db,'SELECT id FROM users WHERE id=? AND is_active=1'.ad_lock($db),[$artist]))throw new DomainException('Active artist account required.');
    $r=ad_row($db,'SELECT * FROM vp3_ad_accounts WHERE artist=?'.ad_lock($db),[$artist]);
    if(!$r){ad_query($db,'INSERT INTO vp3_ad_accounts(artist) VALUES(?)',[$artist]);$r=['artist'=>$artist,'test_account'=>'','live_account'=>''];}
    return $r;
}
function ad_connect(PDO $db,int $artist,string $mode,string $return,callable $api): string
{
    if(!in_array($mode,['test','live'],true)||parse_url($return,PHP_URL_SCHEME)!=='https')throw new DomainException('Configure the HTTPS VP3 site URL first.');
    $account=ad_tx($db,static function()use($db,$artist,$mode,$api){
        $field=$mode.'_account';$owner=ad_account_lock($db,$artist);
        if($owner[$field]!=='')return $owner[$field];
        $created=$api('POST','accounts',['type'=>'express','capabilities'=>['transfers'=>['requested'=>'true']],'metadata'=>['vp3_artist'=>(string)$artist]],'vp3-ad-account-'.$mode.'-'.$artist);
        if(!preg_match('/^acct_[a-zA-Z0-9]+$/',$created['id']??''))throw new DomainException('Stripe account creation was not confirmed.');
        ad_query($db,"UPDATE vp3_ad_accounts SET $field=? WHERE artist=?",[$created['id'],$artist]);return $created['id'];
    });
    $link=$api('POST','account_links',['account'=>$account,'type'=>'account_onboarding','return_url'=>$return,'refresh_url'=>$return]);
    if(parse_url($link['url']??'',PHP_URL_HOST)!=='connect.stripe.com'||parse_url($link['url'],PHP_URL_SCHEME)!=='https')throw new DomainException('Stripe onboarding link unavailable.');
    return $link['url'];
}
function ad_balance(PDO $db,int $artist): int
{
    $earn=(int)ad_query($db,'SELECT COALESCE(SUM(share),0) FROM vp3_ad_events WHERE artist=? AND cleared=1',[$artist])->fetchColumn();
    $paid=(int)ad_query($db,"SELECT COALESCE(SUM(amount-returned),0) FROM vp3_ad_payouts WHERE artist=? AND status IN ('reserved','transferred','paid')",[$artist])->fetchColumn();
    return $earn-$paid;
}
function ad_reserve(PDO $db,int $admin,int $artist,string $request,string $mode,int $amount,string $reference=''): string
{
    if(!preg_match('/^[a-f0-9]{32}$/D',$request)||!in_array($mode,['test','live','manual'],true)||$amount<1)throw new DomainException('Choose a positive payout amount.');
    return ad_tx($db,static function()use($db,$admin,$artist,$request,$mode,$amount,$reference){
        $account=ad_account_lock($db,$artist);
        $existing=ad_row($db,'SELECT * FROM vp3_ad_payouts WHERE id=?'.ad_lock($db),[$request]);
        if($existing){
            if((int)$existing['artist']!==$artist||$existing['mode']!==$mode||(int)$existing['amount']!==$amount)throw new DomainException('Payout request changed.');
            return $request;
        }
        if($amount>ad_balance($db,$artist))throw new DomainException('Amount exceeds cleared artist earnings.');
        $dest=$mode==='manual'?'':$account[$mode.'_account'];
        if($mode!=='manual'&&!preg_match('/^acct_[a-zA-Z0-9]+$/',$dest))throw new DomainException('Artist must complete Stripe Connect onboarding first.');
        ad_query($db,'INSERT INTO vp3_ad_payouts(id,artist,amount,mode,status,destination,reference,actor,created_at) VALUES(?,?,?,?,?,?,?,?,?)',[
            $request,$artist,$amount,$mode,$mode==='manual'?'paid':'reserved',$dest,$mode==='manual'?ad_text($reference,150):null,$admin,time()]);
        return $request;
    });
}
function ad_confirm_transfer(PDO $db,array $p,array $t): void
{
    if(!preg_match('/^tr_[a-zA-Z0-9]+$/',$t['id']??'')||($t['currency']??'')!=='usd'||(int)($t['amount']??0)!==(int)$p['amount']||
        ($t['destination']??'')!==$p['destination']||($t['transfer_group']??'')!=='vp3ad_'.$p['id']||($t['metadata']['vp3_payout']??'')!==$p['id']||
        ($t['livemode']??null)!==($p['mode']==='live')||($p['reference']!==null&&$p['reference']!==$t['id']))
        throw new DomainException('Stripe transfer could not be reconciled.');
    $back=(int)($t['amount_reversed']??0);
    if($back<0||$back>(int)$p['amount'])throw new DomainException('Invalid transfer reversal.');
    ad_query($db,'UPDATE vp3_ad_payouts SET status=?,reference=?,returned=CASE WHEN returned>? THEN returned ELSE ? END WHERE id=?',
        [$p['mode']==='test'?'simulated':'transferred',$t['id'],$back,$back,$p['id']]);
}
function ad_send(PDO $db,string $id,string $mode,callable $api): void
{
    $p=ad_row($db,'SELECT * FROM vp3_ad_payouts WHERE id=?',[$id]);
    if(!$p||$mode!==$p['mode']||!in_array($mode,['test','live'],true))throw new DomainException('Use the same Stripe mode as the original payout.');
    if($p['status']==='cancelled')throw new DomainException('This reservation was released.');
    if($p['reference']!==null){ad_confirm_transfer($db,$p,$api('GET','transfers/'.$p['reference']));return;}
    $group='vp3ad_'.$id;
    $list=$api('GET','transfers',['transfer_group'=>$group,'limit'=>2]);
    if(!isset($list['data'])||!is_array($list['data'])||count($list['data'])>1||!empty($list['has_more']))throw new DomainException('Transfer search needs reconciliation.');
    if($list['data']){ad_confirm_transfer($db,$p,$list['data'][0]);return;}
    if($p['attempted_at']&&time()-(int)$p['attempted_at']>=20*3600)throw new DomainException('Past the retry window. Reconcile this reservation against Stripe before issuing funds.');
    $a=$api('GET','accounts/'.$p['destination']);
    if(($a['id']??'')!==$p['destination']||($a['metadata']['vp3_artist']??'')!==(string)$p['artist']||($a['capabilities']['transfers']??'')!=='active'||empty($a['payouts_enabled']))throw new DomainException('The artist must finish Stripe onboarding. The payout remains reserved.');
    ad_tx($db,static function()use($db,$id){
        $current=ad_row($db,'SELECT status,attempted_at FROM vp3_ad_payouts WHERE id=?'.ad_lock($db),[$id]);
        if($current['status']!=='reserved'||($current['attempted_at']&&time()-(int)$current['attempted_at']>=20*3600))throw new DomainException('Reopen this payout before sending.');
        if(!$current['attempted_at'])ad_query($db,'UPDATE vp3_ad_payouts SET attempted_at=? WHERE id=?',[time(),$id]);
    });
    $t=$api('POST','transfers',['amount'=>(int)$p['amount'],'currency'=>'usd','destination'=>$p['destination'],'transfer_group'=>$group,'metadata'=>['vp3_payout'=>$id]],'vp3-ad-transfer-'.$id);
    ad_confirm_transfer($db,$p,$t);
}

function ad_release(PDO $db,string $id,string $mode,callable $api): void
{
    ad_tx($db,static function()use($db,$id,$mode,$api){
        $p=ad_row($db,'SELECT * FROM vp3_ad_payouts WHERE id=?'.ad_lock($db),[$id]);
        if(!$p||$p['mode']!==$mode||$p['status']!=='reserved'||$p['reference']!==null)throw new DomainException('Only an outstanding reservation can be released.');
        if($p['attempted_at']){
            if(time()-(int)$p['attempted_at']<26*3600)throw new DomainException('Reconcile with Stripe first. A submitted transfer requires 26 hours before an empty Stripe search can release its funds.');
            $list=$api('GET','transfers',['transfer_group'=>'vp3ad_'.$id,'limit'=>2]);
            if(($list['data']??null)!==[]||!array_key_exists('has_more',$list)||$list['has_more']!==false)throw new DomainException('A transfer may exist. Reconcile it with Stripe.');
        }
        ad_query($db,"UPDATE vp3_ad_payouts SET status='cancelled' WHERE id=?",[$id]);
    });
}
