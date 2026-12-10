<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/ad-payouts.php';
require_once dirname(__DIR__).'/includes/try-on-sample-ads-v1.php';
require_once dirname(__DIR__).'/includes/ad-partnerships.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_login();require_permission('users.manage');
$user=current_user();$db=db();
if(!subscription_is_internal_admin($user)||vp3_participant_scope_v1()!==null){http_response_code(403);exit('Platform administrator required.');}
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
if(!table_exists('vp3_ad_wallet_entries')){http_response_code(503);exit('Run Database Upgrade to install Advertising oversight.');}
$actor=(int)$user['id'];$error='';
$tabs=['campaigns'=>'Campaigns','samples'=>'Sample PPR ads','events'=>'Activity','funds'=>'Brand balances','affiliate'=>'Affiliate orders','deals'=>'Music partnerships','payouts'=>'Payouts'];
$tab=(string)($_GET['tab']??'campaigns');if(!isset($tabs[$tab]))$tab='campaigns';
$campaign=(string)($_GET['campaign']??'');$search=trim((string)($_GET['q']??''));$page=max(1,min(100000,(int)($_GET['page']??1)));$offset=($page-1)*40;
function ad_admin_url(array $params): string {return url('/admin/advertising.php?'.http_build_query($params));}
function ad_money(int $c):string{return '$'.number_format($c/100,2);}
if(isset($_GET['art'])){
    $image=ad_row($db,'SELECT mime,artwork FROM vp3_ad_campaigns_v1 WHERE id=?',[(string)$_GET['art']]);
    if(!$image){http_response_code(404);exit;}
    header('Content-Type: '.$image['mime']);echo $image['artwork'];exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!verify_csrf()){http_response_code(403);exit('Refresh the page and try again.');}
    try{
        switch($_POST['action']??''){
            case 'suspend':case 'reinstate':
                ad_moderate($db,$actor,(string)$_POST['campaign'],(int)$_POST['revision'],$_POST['action']==='suspend',(string)$_POST['reason']);break;
            case 'withdraw_music':ad_admin_end_deal($db,$actor,(string)$_POST['deal'],(int)$_POST['version'],(string)$_POST['reason']);break;
            case 'clear':
                $receipt=ad_text((string)$_POST['receipt'],150);
                $n=ad_query($db,"UPDATE vp3_ad_events SET cleared=1,receipt=?,actor=? WHERE id=? AND cleared=0 AND kind IN ('render','click')",[$receipt,$actor,(string)$_POST['event']])->rowCount();
                if(!$n)throw new DomainException('This event has already been cleared or is unavailable.');break;
            case 'confirm_purchase':
                ad_confirm_external_purchase($db,$actor,(string)$_POST['placement'],(string)$_POST['reference']);break;
            case 'affiliate_funds':
                aff_settle($db,$actor,(string)$_POST['order_id'],(string)$_POST['receipt'],(int)$_POST['expected']);break;
            case 'sale':case 'refund':
                ad_conversion($db,$actor,(string)$_POST['placement'],(string)$_POST['reference'],vp3_ad_cents((string)($_POST['commission']??'0')),$_POST['action']==='refund',(string)($_POST['adjustment']??''));break;
            case 'payout':
                $mode=(string)$_POST['method'];
                if($mode!=='manual'&&$mode!==ad_mode())throw new DomainException('Stripe mode changed. Review the payment again.');
                $id=ad_reserve($db,$actor,(int)$_POST['artist'],(string)$_POST['request'],$mode,vp3_ad_cents((string)$_POST['amount']),(string)($_POST['reference']??''));
                if($mode!=='manual')ad_send($db,$id,$mode,'billing_stripe_request');break;
            case 'release':ad_release($db,(string)$_POST['payout'],ad_mode(),'billing_stripe_request');break;
            case 'sync':ad_send($db,(string)$_POST['payout'],ad_mode(),'billing_stripe_request');break;
            default:throw new DomainException('Choose an advertising control.');
        }
        redirect(ad_admin_url(['tab'=>$tab,'campaign'=>$campaign,'q'=>$search,'page'=>$page,'saved'=>1]));
    }catch(Throwable $e){http_response_code(422);$error=$e instanceof PDOException?'This record may already exist. Refresh and check its history.':$e->getMessage();}
}
$adminTitle='Advertising';$adminActive='advertising';require __DIR__.'/_header.php';
?>
<section class="admin-section-heading"><h2>Advertising</h2><nav class="actions" aria-label="Advertising"><?php foreach($tabs as $key=>$label):?><a class="button" <?=($tab===$key?'aria-current="page"':'')?> href="<?=e(ad_admin_url(['tab'=>$key]))?>"><?=e($label)?></a><?php endforeach;?></nav></section>
<?php if($error):?><p class="notice error" role="alert"><?=e($error)?></p><?php elseif(isset($_GET['saved'])):?><p class="notice" role="status">Saved.</p><?php endif;?>
<?php if($tab==='samples'):?>
<section aria-label="Sample pay-per-render ads"><p>These campaigns are available to your Agent. Upload a product or try-on photo in Chat. One matching keyword qualifies a sample for rendering. Each completed render shows its simulated PPR.</p>
<?php foreach(vp3_sample_ppr_catalog() as $sampleKey=>$sample):?>
<article class="admin-card"><h3><?=e($sample['brand'].' · '.$sample['product'])?></h3>
<img width="180" height="180" src="<?=e(url('/assets/try-on-samples/'.$sampleKey.'.jpg'))?>" alt="<?=e($sample['product'])?>">
<p><?=e(implode(', ',$sample['keywords']))?> · Simulated PPR <?=ad_money($sample['bid'])?></p>
</article>
<?php endforeach;?><a class="button" href="<?=e(url('/chat.php?vp3_ppr_test=1'))?>">Test product activity in Agent Chat</a></section>
<?php elseif($tab==='campaigns'):
$items=ad_query($db,"SELECT c.id,c.owner_user_id,c.status,c.revision,c.category,c.ppr,c.ppc,c.brief,h.reason,u.display_name FROM vp3_ad_campaigns_v1 c JOIN users u ON u.id=c.owner_user_id LEFT JOIN vp3_ad_holds h ON h.campaign=c.id
 WHERE (?='' OR c.id=?) AND (?='' OR c.brief LIKE ? OR u.display_name LIKE ?) ORDER BY c.updated_at DESC,c.id LIMIT 41 OFFSET $offset",[$campaign,$campaign,$search,'%'.$search.'%','%'.$search.'%'])->fetchAll();
?><form class="admin-card" method="get"><label>Find brand, owner, product or keyword <input name="q" value="<?=e($search)?>"></label> <button class="button">Search campaigns</button></form>
<?php foreach(array_slice($items,0,40) as $c):$b=json_decode($c['brief'],true);?><article class="admin-card"><h3><?=e($b['brand'].' · '.$b['product'])?></h3>
<img loading="lazy" width="128" alt="Brand advertising image" src="<?=e(ad_admin_url(['art'=>$c['id']]))?>"><p><?=e($c['display_name'].' · '.$c['status'])?> <?=!empty($c['reason'])?' · Suspended · '.e($c['reason']):''?></p>
<p>Keywords · <?=e(implode(', ',$b['keywords']))?> · PPR <?=ad_money((int)$c['ppr'])?> · PPC <?=ad_money((int)$c['ppc'])?></p>
<p>Affiliate destination · <a rel="noreferrer" href="<?=e($b['affiliate_url'])?>"><?=e($b['affiliate_url'])?></a></p><p>Likeness instructions · <?=e($b['instructions']?:'None supplied')?></p>
<a href="<?=e(ad_admin_url(['tab'=>'events','campaign'=>$c['id']]))?>">View renders, saves, clicks and conversions</a>
<form method="post"><?=csrf_field()?><input type="hidden" name="campaign" value="<?=e($c['id'])?>"><input type="hidden" name="revision" value="<?=(int)$c['revision']?>"><label>Moderation reason <input name="reason" required maxlength="250"></label> <button class="button" name="action" value="<?=$c['reason']?'reinstate':'suspend'?>"><?=$c['reason']?'Reinstate campaign':'Suspend campaign'?></button></form>
<?php foreach(ad_query($db,'SELECT action,note,created_at,actor FROM vp3_ad_audit WHERE campaign=? ORDER BY created_at DESC LIMIT 5',[$c['id']]) as $a):?><small><?=e(gmdate('Y-m-d H:i',$a['created_at']).' UTC · Admin #'.$a['actor'].' · '.$a['action'].' · '.$a['note'])?></small><br><?php endforeach;?></article><?php endforeach;?>
<?php elseif($tab==='funds'):
$items=ad_query($db,"SELECT w.brand,w.balance,u.display_name FROM vp3_ad_wallets w JOIN users u ON u.id=w.brand
    WHERE (?='' OR w.brand=? OR u.display_name LIKE ?) ORDER BY w.brand LIMIT 41 OFFSET $offset",[$search,(int)$search,'%'.$search.'%'])->fetchAll();
?><form method="get"><input type="hidden" name="tab" value="funds"><label>Brand name or account ID <input name="q" value="<?=e($search)?>"></label><button>Find balance</button></form>
<?php foreach(array_slice($items,0,40) as $wallet): $brand=(int)$wallet['brand'];?><article class="admin-card"><h3><?=e($wallet['display_name'])?> · <?=ad_money((int)$wallet['balance'])?></h3>
<?php foreach(ad_funds_history($db,$brand) as $entry):?><p><?=e(gmdate('Y-m-d H:i',(int)$entry['created_at']).' UTC · '.ucfirst($entry['kind']).' '.ad_money((int)$entry['delta']).' · Balance '.ad_money((int)$entry['balance_after']))?>
<?php if($entry['placement']):?><a href="<?=e(ad_admin_url(['tab'=>'events','campaign'=>$entry['campaign'],'q'=>$entry['placement']]))?>">Revision <?=(int)$entry['revision']?> · Artist share <?=ad_money((int)$entry['share'])?></a><?php else:?> · Deposit <?=e($entry['deposit'])?><?php endif;?></p><?php endforeach;?>
<?php foreach(ad_query($db,'SELECT id,session_id,amount,live,paid,refunded FROM vp3_ad_deposits WHERE brand=? ORDER BY created_at DESC,id LIMIT 30',[$brand]) as $deposit):?>
<p><?=e(($deposit['live']?'Live':'Test').' · '.($deposit['paid']?'Paid':'Unconfirmed').' '.ad_money((int)$deposit['amount']).' · Refunded '.ad_money((int)$deposit['refunded']).' · '.$deposit['id'].' · '.$deposit['session_id'])?></p><?php endforeach;?></article><?php endforeach;?>
<?php elseif($tab==='events'):
$args=[$campaign,$campaign,$search,$search,$search];$where=" WHERE (?='' OR e.campaign=?) AND (?='' OR e.placement=? OR e.reference=?)";
$items=ad_query($db,"SELECT e.*,p.matched,p.decision,p.ppr,p.ppc,p.shopper,p.brand,p.product,p.personalized,c.brief,ac.placement network_click FROM vp3_ad_events e JOIN vp3_ad_placements p ON p.id=e.placement JOIN vp3_ad_campaigns_v1 c ON c.id=e.campaign LEFT JOIN vp3_aff_clicks ac ON ac.placement=p.id $where ORDER BY e.created_at DESC,e.id LIMIT 41 OFFSET $offset",$args)->fetchAll();
?><section class="admin-card"><h3>Campaign activity</h3><form method="get"><input type="hidden" name="tab" value="events"><input type="hidden" name="campaign" value="<?=e($campaign)?>"><label>Click ID or statement reference <input name="q" value="<?=e($search)?>"></label> <button>Find activity</button></form><?php $totals=ad_query($db,"SELECT kind,COUNT(*) n,SUM(gross) gross,SUM(share) artist FROM vp3_ad_events e $where GROUP BY kind",$args)->fetchAll(PDO::FETCH_ASSOC);
$counts=array_column($totals,'n','kind');?><p>Renders <?=intval($counts['render']??0)?> · Saves <?=intval($counts['save']??0)?> · Clicks <?=intval($counts['click']??0)?> · Purchases <?=intval($counts['purchase']??0)?></p><?php foreach($totals as $s):?><p><?=e($s['kind']==='sale'?'Affiliate commission':ucfirst($s['kind']))?> · <?=(int)$s['n']?> · <?=ad_money((int)$s['gross'])?> gross · <?=ad_money((int)$s['artist'])?> artist · <?=ad_money((int)$s['gross']-(int)$s['artist'])?> VP3</p><?php endforeach;?></section>
<?php foreach(array_slice($items,0,40) as $r):$b=json_decode($r['brief'],true);?><article class="admin-card"><h3><?=e($b['brand'].' · '.$b['product'].' · '.$r['kind'])?></h3><p><?=e(gmdate('Y-m-d H:i',$r['created_at']).' UTC')?> · <?=ad_money((int)$r['gross'])?> gross · <?=ad_money((int)$r['share'])?> artist · <?=e($r['personalized']?'Personalized image':'Brand image')?></p>
<p><?=e($r['decision'])?></p><p>Render <?=ad_money((int)$r['ppr'])?> · Click <?=ad_money((int)$r['ppc'])?> <?=in_array((int)$r['shopper'],[(int)$r['brand'],(int)$r['artist']],true)?' · Owner preview':''?></p><p>Observed keywords · <?=e(implode(', ',json_decode($r['matched'],true)?:[]))?></p><p>Reference · <?=e($r['reference'])?> · <?=$r['cleared']?'Cleared':'Uncleared'?> <?=e($r['receipt'])?></p>
<?php if(!$r['cleared']&&$r['gross']>0):?><form method="post"><?=csrf_field()?><input type="hidden" name="event" value="<?=e($r['id'])?>"><label>Payment received reference <input name="receipt" required maxlength="150"></label> <button class="button" name="action" value="clear">Confirm funds received</button></form><?php endif;?>
<?php if($r['kind']==='click'&&!$r['network_click']&&empty($r['product'])):?><details><summary>Confirm external checkout</summary><form method="post"><?=csrf_field()?><input type="hidden" name="placement" value="<?=e($r['placement'])?>"><label>Verified paid order or merchant receipt <input name="reference" required maxlength="125"></label><button name="action" value="confirm_purchase">Confirm payment received</button></form></details><?php endif;?>
<?php if($r['kind']==='click'&&!$r['network_click']):?><details><summary>Record confirmed affiliate commission</summary><form method="post"><?=csrf_field()?><input type="hidden" name="placement" value="<?=e($r['placement'])?>"><label>Order or affiliate statement reference <input name="reference" required maxlength="125"></label><label>Commission received (USD) <input type="number" min=".01" step=".01" name="commission" required></label><button class="button" name="action" value="sale">Record received commission</button></form></details>
<?php elseif($r['kind']==='sale'):?><form method="post"><?=csrf_field()?><input type="hidden" name="placement" value="<?=e($r['placement'])?>"><input type="hidden" name="reference" value="<?=e($r['reference'])?>"><label>Refund statement reference <input name="adjustment" maxlength="125" required></label><label>Commission reversed (USD) <input name="commission" type="number" min=".01" step=".01" required></label><button class="button" name="action" value="refund">Record reversal</button></form><?php endif;?></article><?php endforeach;?>
<?php elseif($tab==='affiliate'):
$items=ad_query($db,"SELECT o.*,p.brand,p.affiliate_bp FROM vp3_aff_orders o JOIN vp3_ad_placements p ON p.id=o.placement ORDER BY updated DESC,o.id LIMIT 41 OFFSET $offset")->fetchAll();
foreach(array_slice($items,0,40) as $o):$due=(int)$o['commission']-(int)$o['funded'];?><article class="admin-card"><h3><?=e($o['order_ref'])?></h3><p>Brand #<?=(int)$o['brand']?> · Merchandise <?=ad_money((int)$o['eligible'])?> · Refunded <?=ad_money((int)$o['returned'])?> · Net commission <?=ad_money((int)$o['commission'])?> · Artist share <?=ad_money(ad_share((int)$o['commission'],(int)$o['affiliate_bp']))?></p>
<?php if($due>0):?><form method="post"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=e($o['id'])?>"><input type="hidden" name="expected" value="<?=$due?>"><label>Merchant payment receipt <input required name="receipt" maxlength="125"></label><button name="action" value="affiliate_funds">Confirm <?=ad_money($due)?> received</button></form><?php else:?><p>Balance due $0.00</p><?php endif;?></article><?php endforeach;?>
<?php elseif($tab==='deals'):
$items=ad_query($db,"SELECT d.id,d.version,d.title,d.status,d.seconds,d.start_sec,d.render_bp,d.affiliate_bp,c.brief,u.display_name FROM vp3_ad_deals d JOIN vp3_ad_campaigns_v1 c ON c.id=d.campaign JOIN users u ON u.id=d.artist ORDER BY d.created_at DESC,d.id LIMIT 41 OFFSET $offset")->fetchAll();
foreach(array_slice($items,0,40) as $d):?><article class="admin-card"><h3><?=e($d['display_name'].' · '.$d['title'])?></h3><p><?=e(json_decode($d['brief'],true)['brand'].' · '.$d['status'])?> · Start <?=(int)$d['start_sec']?>s · Duration <?=(int)$d['seconds']?>s · Artist share of PPR <?=($d['render_bp']/100)?>% · Artist share of commissions <?=($d['affiliate_bp']/100)?>%</p>
<?php if(in_array($d['status'],['offered','countered','accepted'],true)):?><form method="post"><?=csrf_field()?><input type="hidden" name="deal" value="<?=e($d['id'])?>"><input type="hidden" name="version" value="<?=(int)$d['version']?>"><label>Withdrawal reason <input name="reason" required maxlength="250"></label> <button class="button" name="action" value="withdraw_music">Withdraw music from campaign</button></form><?php endif;?></article><?php endforeach;?>
<?php else:
$items=ad_query($db,"SELECT u.id,u.display_name,SUM(e.share) earned FROM users u JOIN vp3_ad_events e ON e.artist=u.id GROUP BY u.id,u.display_name ORDER BY u.id LIMIT 41 OFFSET $offset")->fetchAll();
try{$stripeMode=ad_mode();}catch(DomainException){$stripeMode=null;}
foreach(array_slice($items,0,40) as $artist):$artistId=(int)$artist['id'];$balance=ad_balance($db,$artistId);?><article class="admin-card"><h3><?=e($artist['display_name'])?></h3><p>Earned <?=ad_money((int)$artist['earned'])?> · Available for payout <?=ad_money($balance)?></p>
<?php if($balance>0):?><form method="post"><?=csrf_field()?><input type="hidden" name="artist" value="<?=$artistId?>"><input type="hidden" name="request" value="<?=ad_id()?>"><label>Amount (USD) <input name="amount" type="number" min=".01" step=".01" max="<?=number_format($balance/100,2,'.','')?>" required></label><label>Method <select name="method"><option value="manual">Record external payment</option><?php if($stripeMode):?><option value="<?=e($stripeMode)?>">Send Stripe Connect transfer (<?=e($stripeMode)?>)</option><?php endif;?></select></label><label>External payment reference <input name="reference" maxlength="150"></label><button class="button" name="action" value="payout">Submit artist payment</button></form><?php endif;?>
<?php foreach(ad_query($db,'SELECT * FROM vp3_ad_payouts WHERE artist=? ORDER BY created_at DESC',[$artistId]) as $p):?><p><?=e(gmdate('Y-m-d H:i',$p['created_at']).' UTC · '.$p['mode'].' · '.$p['status'].' · '.$p['reference'])?> · <?=ad_money((int)$p['amount'])?> · Reversed <?=ad_money((int)$p['returned'])?></p><?php if($p['mode']!=='manual'):?><form method="post"><?=csrf_field()?><input type="hidden" name="payout" value="<?=e($p['id'])?>"><button class="button" name="action" value="sync">Reconcile Stripe transfer</button> <?php if($p['status']==='reserved'):?><button class="button" name="action" value="release">Release unsent reservation</button><?php endif;?></form><?php endif;endforeach;?></article><?php endforeach;endif;?>
<?php if($tab!=='samples'&&!$items):?><p>No records for this view.</p><?php endif;?>
<?php if($tab!=='samples'):?><nav class="actions" aria-label="Advertising pages"><?php foreach([$page-1=>'Previous',$page+1=>'Next'] as $n=>$label):if($n<1||($n>$page&&count($items)<=40))continue;?><a href="<?=e(ad_admin_url(['tab'=>$tab,'q'=>$search,'campaign'=>$campaign,'page'=>$n]))?>"><?=e($label)?></a><?php endforeach;?></nav>
<?php endif;require __DIR__.'/_footer.php';?>
