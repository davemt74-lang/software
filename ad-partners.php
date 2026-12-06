<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/ad-partnerships.php';
require_once __DIR__.'/includes/ad-payouts.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit('Open music partnerships from your own account.');}
header('Cache-Control: private, no-store');
$db=db();$me=(int)current_user()['id'];$error='';
if(!table_exists('vp3_ad_deals')){http_response_code(503);exit('Run Database Upgrade to enable advertising partnerships.');}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!verify_csrf()){http_response_code(403);exit('Refresh the page and try again.');}
    try{
        $action=(string)($_POST['action']??'');
        $render=ad_percent((string)($_POST['render']??'0'));$affiliate=ad_percent((string)($_POST['affiliate']??'0'));
        if($action==='rate'||$action==='unlist')ad_rate($db,$me,(int)$_POST['track'],$render,$affiliate,$action==='rate');
        elseif($action==='offer')ad_offer($db,$me,(string)$_POST['campaign'],(int)$_POST['track'],(int)$_POST['start'],(int)$_POST['seconds'],$render,$affiliate,isset($_POST['listed']));
        elseif($action==='connect'){
            $origin=rtrim((string)site_config('base_url',''),'/');
            if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?$~i',$origin))throw new DomainException('Set the HTTPS site base URL before connecting Stripe.');
            $link=ad_connect($db,$me,ad_mode(),$origin.url('/ad-partners.php'),'billing_stripe_request');
            header('Location: '.$link,true,303);exit;
        }else ad_deal_action($db,$me,(string)$_POST['deal'],(int)$_POST['version'],$action,$render,$affiliate);
        redirect(url('/ad-partners.php?saved=1'));
    }catch(Throwable $e){http_response_code(422);$error=$e instanceof PDOException?'Could not save. Reopen the current offer.':$e->getMessage();}
}
$mine=ad_query($db,'SELECT id,brief FROM vp3_ad_campaigns_v1 WHERE owner_user_id=? ORDER BY updated_at DESC',[$me])->fetchAll();
$tracks=ad_query($db,'SELECT t.id,t.title'.ad_track_sql().' AND w.artist_user_id=? ORDER BY t.title',[$me])->fetchAll();
$listed=ad_query($db,'SELECT t.id,t.title,w.workspace_name,r.render_bp,r.affiliate_bp FROM vp3_ad_rates r JOIN artist_catalog_tracks_v181 t ON t.id=r.track JOIN artist_workspaces_v181 w ON w.id=t.workspace_id AND w.artist_user_id=r.artist WHERE t.is_published=1 AND t.visibility=? AND r.artist<>? ORDER BY w.workspace_name,t.title',['public',$me])->fetchAll();
$deals=ad_query($db,'SELECT d.id,d.title,d.start_sec,d.seconds,d.status,d.version,d.turn,d.artist,d.brand,d.render_bp,d.affiliate_bp,c.brief,
    (SELECT COALESCE(SUM(e.share),0) FROM vp3_ad_events e JOIN vp3_ad_placements p ON p.id=e.placement WHERE p.deal=d.id) earnings
    FROM vp3_ad_deals d JOIN vp3_ad_campaigns_v1 c ON c.id=d.campaign WHERE d.artist=? OR d.brand=? ORDER BY d.created_at DESC',[$me,$me])->fetchAll();
function ad_rate_inputs(int $render=0,int $affiliate=0):void{?>
<div class="pair"><label>Artist share of render (%)<input type="number" name="render" min="0" max="100" step=".01" required value="<?=number_format($render/100,2,'.','')?>"></label>
<label>Artist share of affiliate commission (%)<input type="number" name="affiliate" min="0" max="100" step=".01" required value="<?=number_format($affiliate/100,2,'.','')?>"></label></div><?php }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Advertising music partnerships · VP3</title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"></head><body>
<header><a href="<?=e(url('/advertising.php'))?>">Advertising Specialist</a><a href="<?=e(url('/feed.php'))?>">My feed</a></header><main><h1>Music partnerships</h1>
<?php if($error):?><p role="alert"><?=e($error)?></p><?php elseif(isset($_GET['saved'])):?><p role="status">Saved.</p><?php endif;?>
<?php if($mine):?><section class="editor"><h2>Offer a partnership</h2>
<?php if($listed):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="offer"><label>Campaign<select name="campaign"><?php foreach($mine as $c):?><option value="<?=e($c['id'])?>" <?=($c['id']===($_GET['campaign']??''))?'selected':''?>><?=e(json_decode($c['brief'],true)['product'])?></option><?php endforeach;?></select></label>
<label>Recording and artist’s listed rates<select name="track"><?php foreach($listed as $t):?><option value="<?=(int)$t['id']?>"><?=e($t['workspace_name'].' · '.$t['title'].' · render '.($t['render_bp']/100).'% / affiliate '.($t['affiliate_bp']/100).'%')?></option><?php endforeach;?></select></label>
<div class="pair"><label>Start (seconds)<input type="number" name="start" min="0" max="43200" required value="0"></label><label>Duration (seconds)<input type="number" name="seconds" min="1" max="90" required value="15"></label></div>
<label><span><input type="checkbox" name="listed" checked> Offer the artist’s listed rates</span></label><details><summary>Custom offer</summary><p>Clear the listed-rates checkbox to use these percentages.</p><?php ad_rate_inputs();?></details><button>Send offer to artist feed</button></form>
<?php else:?><p>No artists have listed a published recording yet.</p><?php endif;?></section><?php endif;?>
<section class="editor"><h2>Offers and agreements</h2><?php if(!$deals):?><p>No offers yet.</p><?php endif;?>
<?php foreach($deals as $d):?><article><h3><?=e($d['title'].' · '.json_decode($d['brief'],true)['brand'])?></h3><p><?=e($d['status'])?> · <?=(int)$d['start_sec']?>s start · <?=(int)$d['seconds']?>s duration · Render <?=($d['render_bp']/100)?>% · Affiliate <?=($d['affiliate_bp']/100)?>% · Artist earnings $<?=number_format($d['earnings']/100,2)?></p>
<audio controls preload="none" aria-label="Review offered excerpt" src="<?=e(url('/ad-clip.php?deal='.$d['id']))?>"></audio>
<?php if(in_array($d['status'],['offered','countered','accepted'],true)):?><form method="post"><?=csrf_field()?><input type="hidden" name="deal" value="<?=e($d['id'])?>"><input type="hidden" name="version" value="<?=(int)$d['version']?>">
<?php if($d['status']!=='accepted'&&(int)$d['turn']===$me):?><button name="action" value="accept">Accept agreed terms</button> <button name="action" value="decline">Decline</button><details><summary>Counteroffer</summary><?php ad_rate_inputs((int)$d['render_bp'],(int)$d['affiliate_bp']);?><button name="action" value="counter">Send counteroffer</button></details>
<?php else:?><button name="action" value="end"><?=$d['status']==='accepted'?'End partnership':'Withdraw offer'?></button><?php endif;?></form><?php endif;?></article><?php endforeach;?></section>
<section class="editor"><h2>Artist rates</h2><?php if($tracks):?><?php foreach($tracks as $t):$rate=ad_row($db,'SELECT * FROM vp3_ad_rates WHERE track=? AND artist=?',[$t['id'],$me]);?><form method="post"><?=csrf_field()?><input type="hidden" name="track" value="<?=(int)$t['id']?>"><h3><?=e($t['title'])?></h3><?php ad_rate_inputs((int)($rate['render_bp']??0),(int)($rate['affiliate_bp']??0));?><button name="action" value="rate">Save listed rates</button> <?php if($rate):?><button name="action" value="unlist">Remove listing</button><?php endif;?></form><?php endforeach;?>
<?php else:?><p>Publish a public MP3 in your Music Workspace to list it for campaigns.</p><?php endif;?></section>
<section class="editor"><h2>Artist payouts</h2><p>Cleared balance $<?=number_format(ad_balance($db,$me)/100,2)?></p><form method="post"><?=csrf_field()?><button name="action" value="connect">Set up Stripe Connect</button></form>
<?php foreach(ad_query($db,'SELECT amount,returned,mode,status,reference FROM vp3_ad_payouts WHERE artist=? ORDER BY created_at DESC',[$me]) as $p):?><p>$<?=number_format($p['amount']/100,2)?> · <?=e($p['mode'].' · '.$p['status'].' · '.$p['reference'])?> · Returned $<?=number_format($p['returned']/100,2)?></p><?php endforeach;?></section></main></body></html>
