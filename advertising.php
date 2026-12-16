<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-workspace.php';
require_once __DIR__.'/includes/agent-try-on-v1.php';
require_once __DIR__.'/includes/agent-specialist-runtime-v1.php';
require_once __DIR__.'/includes/ad-topups.php';
require_permission('chat.access');
$db=db();$user=current_user();$owner=(int)$user['id'];
header('Cache-Control: private, no-store');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit('Open Advertising from your own account.');}
if(!table_exists('vp3_aff_stores')||!table_exists('vp3_ad_published_revisions')||!table_exists('vp3_ad_wallet_entries')||!table_exists('vp3_ad_recoveries'))redirect(url('/upgrade.php'));
$access=vp3_specialist_runtime_access_v1($db,$user,'advertising');
if(!$access['allowed']){
    if($access['reason']!=='user_disabled'){
        http_response_code(403);
        exit('Advertising Specialist is unavailable for this account.');
    }
    $enableError='';
    if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='enable'){
        if(!verify_csrf()){http_response_code(403);exit('Refresh the page and try again.');}
        try{
            vp3_specialist_management_update_v1($db,$user,'advertising',(string)($_POST['revision']??''),['enabled'=>true,'activity_mode'=>'on_request']);
            redirect(url('/advertising.php'));
        }catch(Throwable){http_response_code(409);$enableError='Specialist settings changed. Reopen Advertising Specialist and try again.';}
    }
    ad_workspace_open('Advertising Specialist',['Agent Chat'=>'/chat.php']);
    ?><section class="editor">
    <p>Create product campaigns and test which ads match a shopper’s photo.</p><?php if($enableError):?><p role="alert"><?=e($enableError)?></p><?php endif;?>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="enable"><input type="hidden" name="revision" value="<?=e($access['revision'])?>">
    <button>Enable Advertising Specialist</button></form></section><?php ad_workspace_close(); exit;
}

$id=(string)($_GET['id']??$_POST['id']??'');$row=null;$error='';$test=null;
if($id!==''){
    $q=$db->prepare('SELECT id,revision,status,category,product_id,brief,ppr,ppc FROM vp3_ad_campaigns_v1 WHERE owner_user_id=? AND id=?');
    $q->execute([$owner,$id]);$row=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if(!$row&&isset($_GET['id'])){http_response_code(404);exit('Campaign unavailable.');}
}
function vp3_ad_upload(string $key): ?string
{
    $file=$_FILES[$key]??[];
    if(($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return null;
    if($file['error']!==UPLOAD_ERR_OK||$file['size']>2097152||!is_uploaded_file($file['tmp_name']))throw new InvalidArgumentException('Choose an image up to 2 MB.');
    $bytes=file_get_contents($file['tmp_name']);if(!is_string($bytes))throw new RuntimeException('Could not read the upload.');
    return $bytes;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!verify_csrf())throw new DomainException('Refresh the page and try again.',403);
        if(($_POST['action']??'')==='funds'){
            redirect(ad_topup_checkout($db,$owner,(string)($_POST['request']??''),vp3_ad_cents((string)($_POST['amount']??'')),'billing_stripe_request'));
        }elseif(($_POST['action']??'')==='test'&&$row){
            $guard=static function()use($db,$user):bool{
                vp3_specialist_runtime_assert_v1($db,$user,'advertising');
                vp3_image_reference_cloud_v1($db,$user,0);
                return vp3_participant_scope_v1()===null;
            };
            if(!$guard())throw new DomainException('Open your own account.',403);
            $photo=vp3_ad_upload('test_photo')??throw new InvalidArgumentException('Choose a test photograph.');
            $image='data:'.vp3_ad_image_type($photo).';base64,'.base64_encode($photo);
            $test=vp3_ad_rank($db,vp3_ad_analyze_image($user,0,0,$image,$guard),$row);
        }elseif(($_POST['action']??'')==='option'&&$row){
            vp3_option_save($db,$owner,$id,$_POST,vp3_ad_upload('option_photo'));
            redirect(url('/advertising.php?id='.$id.'&option_saved=1#options'));
        }elseif(($_POST['action']??'')==='budget'&&$row){
            ad_budget_save($db,$owner,$id,$_POST);
            redirect(url('/advertising.php?id='.$id.'&budget_saved=1#budget'));
        }elseif(($_POST['action']??'')==='save'){
            $id=vp3_ad_save($db,$owner,$_POST,vp3_ad_upload('artwork'));
            redirect(url('/advertising.php?id='.$id.'&saved=1'));
        }else throw new InvalidArgumentException('Choose a saved campaign.');
    }catch(DomainException|InvalidArgumentException $e){$error=$e->getMessage();http_response_code(in_array($e->getCode(),[403,404,409],true)?$e->getCode():422);}
    catch(Throwable $e){$error='The request could not be completed. Reopen the saved campaign before retrying.';http_response_code(409);}
}
$statusTime=time();
$campaigns=ad_owner_delivery_status($db,$owner,$statusTime);
$delivery=$campaigns[$id]??null;

$q=$db->prepare('SELECT id,title,description,is_active FROM agent_commerce_products_v800 WHERE owner_user_id=? AND (is_active=1 OR id=?) ORDER BY title,id');
$q->execute([$owner,(int)($row['product_id']??0)]);$products=$q->fetchAll(PDO::FETCH_ASSOC);
$brief=$row?json_decode($row['brief'],true):[];$source=empty($row['product_id'])?'external':'vp3';
$form=['id'=>$row['id']??bin2hex(random_bytes(16)),'revision'=>$row['revision']??0,'source'=>$source,
    'affiliate_mode'=>$brief['affiliate_mode']??($row?'outside':'vp3'),'commission_rate'=>number_format(($brief['commission_bp']??0)/100,2,'.',''),
    'store'=>$brief['store']??'','store_item'=>$brief['store_item']??'','category'=>$row['category']??'','keywords'=>implode(', ',array_slice($brief['keywords']??[],1)),
    'ppr'=>number_format(($row['ppr']??0)/100,2,'.',''),'ppc'=>number_format(($row['ppc']??0)/100,2,'.',''),
    'status'=>$row['status']??'draft','product_id'=>$row['product_id']??'','likeness_instructions'=>$brief['instructions']??'']+$brief;
if($error!==''&&($_POST['action']??'')==='save')foreach($form+array_fill_keys(['brand','product','description','product_url','affiliate_url','affiliate_subid','attachment_key','offer_cost'],'') as $k=>$_)
    if(isset($_POST[$k])&&is_string($_POST[$k]))$form[$k]=$_POST[$k];
$budget=$row?ad_budget_read($db,$id):[];
$retryFunding=($_POST['action']??'')==='funds'&&preg_match('/^[a-f0-9]{32}$/D',(string)($_POST['request']??''));
$fundingRequest=$retryFunding?(string)$_POST['request']:ad_id();
$fundingAmount=$retryFunding?(string)($_POST['amount']??''):'';
$budgetForm=$row?'budget-settings':'campaign';
$budgetValues=$error!==''&&isset($_POST['budget_version'])?$_POST:[];
$money=static fn(int $cents):string=>'$'.number_format($cents/100,2);
$v=static fn($k)=>e((string)($form[$k]??''));
ad_workspace_open('Advertising Specialist',['Music partnerships'=>'/ad-partners.php','VP3 Commerce'=>'/commerce.php','Agent Chat'=>'/chat.php']);
?><div class="layout"><nav aria-label="Your campaigns"><a class="new" href="<?=e(url('/advertising.php'))?>">+ New campaign</a>
<?php foreach($campaigns as $item): $info=json_decode($item['brief'],true);?><a href="?id=<?=e($item['id'])?>#delivery" <?=$row&&$row['id']===$item['id']?'aria-current="page"':''?>><?=e($info['product'])?><small><?=e($info['brand'])?></small><small><?=e($item['blockers']?implode(' · ',array_map(static fn($key)=>AD_DELIVERY_BLOCKERS[$key],$item['blockers'])):'Ready to show')?></small></a><?php endforeach;?><details><summary>Sample PPR ads</summary>
<?php foreach(vp3_sample_ppr_catalog() as $key=>$sample):?><p><?=e($sample['brand'].' · '.$sample['product'])?></p><?php endforeach;?><a href="<?=e(url('/chat.php?vp3_ppr_test=1'))?>">Test product activity in Chat</a></details></nav>
<div class="editor"><h2><?=$row?'Edit campaign':'New campaign'?></h2>
<?php if($error!==''):?><p role="alert"><?=e($error)?></p><?php elseif(isset($_GET['saved'])):?><p role="status">Campaign saved.</p><?php endif;?>
<?php if($delivery):?><section id="delivery" aria-labelledby="delivery-title">
<h3 id="delivery-title">Campaign delivery status</h3>
<?php if(!$delivery['blockers']):?><p>Ready to show on a matching try-on.</p>
<a href="<?=e(url('/chat.php?vp3_campaign_test='.vp3_ad_key($delivery)))?>">Test this campaign</a>
<?php else:?>
<ul><?php foreach($delivery['blockers'] as $blocker):?><li><strong><?=e(AD_DELIVERY_BLOCKERS[$blocker])?></strong>
<?php switch($blocker): case 'funds':?>
<p><?=e($money((int)$delivery['balance']))?> available. This <?=((int)$delivery['ppr']>0?'render':'click-only campaign')?> needs <?=e($money($delivery['cost']))?>.</p>
<a href="#funding-amount">Add funds</a>
<?php break; case 'daily': $today=(int)$delivery['day_start']===ad_utc_day($statusTime)?(int)$delivery['day_spent']:0;?>
<p><?=e($money(max(0,(int)$delivery['daily_cap']-$today)))?> remaining. Daily spend resets <?=e(gmdate('M j, Y',ad_utc_day($statusTime)+86400))?> at 00:00 UTC.
<?php if((int)$delivery['daily_cap']<$delivery['cost']):?>The daily limit itself is below the required <?=e($money($delivery['cost']))?>.<?php endif;?></p>
<a href="#daily_cap">Edit daily limit</a>
<?php break; case 'lifetime':?>
<p><?=e($money(max(0,(int)$delivery['lifetime_cap']-(int)$delivery['spent'])))?> remaining. Delivery requires <?=e($money($delivery['cost']))?>.</p>
<a href="#lifetime_cap">Edit lifetime limit</a>
<?php break; case 'hold':?>
<details><summary>View hold details</summary><p><?=e($delivery['hold_reason'])?></p><p>Address the reason above and ask your administrator to reinstate this campaign.</p></details>
<?php break; case 'product':?>
<p>Select an active product you own and save the campaign.</p><a href="#catalog-product">Choose product</a>
<?php break; case 'budget_pause':?>
<p>Clear “Pause ad delivery” and save the budget settings.</p><a href="#delivery-pause">Edit delivery pause</a>
<?php break; case 'paused': case 'draft':?>
<p>Select Published and save the campaign.</p><a href="#publication-status"><?=$blocker==='paused'?'Resume campaign':'Publish campaign'?></a>
<?php break; case 'account':?>
<p>Ask your administrator to reactivate the brand account.</p>
<?php endswitch;?></li><?php endforeach;?></ul>
<?php endif;?></section><?php endif;?>
<?php if($row):?><p><a href="<?=e(url('/ad-performance.php?id='.$row['id']))?>">Compare campaign performance</a> · <a href="<?=e(url('/ad-history.php?id='.$row['id']))?>">Delivery history</a></p><?php endif;?>
<?php if($row && $row['status']==='active' && ($brief['affiliate_mode']??'')==='vp3'):?><label>Shareable VP3 affiliate link<input readonly onclick="this.select()" value="<?=e(agent_commerce_absolute_url_v800('/affiliate.php?c='.$row['id']))?>"></label><?php endif;?>
<section id="funds"><h3>Advertising balance</h3>
<?php $wallet=ad_row($db,'SELECT balance FROM vp3_ad_wallets WHERE brand=?',[$owner]); ?>
<p><strong><?=e($money((int)($wallet['balance']??0)))?></strong> available across your campaigns.</p>
<?php if(($_GET['funding']??'')==='returned'):?><p role="status">Checkout returned. Refresh to see confirmed funds.</p><?php elseif(($_GET['funding']??'')==='canceled'):?><p role="status">Checkout canceled.</p><?php endif;?>
<form method="post"><?=csrf_field()?><input type="hidden" name="action" value="funds"><input type="hidden" name="request" value="<?=e($fundingRequest)?>">
<label>Top-up amount (USD)<input id="funding-amount" name="amount" type="number" min=".50" max="999999.99" step=".01" value="<?=e($fundingAmount)?>" required></label><button>Add funds</button></form>
<?php if(preg_match('/^(sk|rk)_test_/',billing_stripe_secret_key())):?><p>Stripe test mode. Test payments appear in payment history and cannot fund live ads.</p><?php endif;?>
<details><summary>Payment history</summary>
<?php $deposits=ad_query($db,'SELECT * FROM vp3_ad_deposits WHERE brand=? ORDER BY created_at DESC,id LIMIT 30',[$owner])->fetchAll();
if(!$deposits):?><p>No top-ups yet.</p><?php endif; foreach($deposits as $d):?>
<p><?=e(gmdate('Y-m-d H:i',(int)$d['created_at']).' UTC · '.($d['live']?'':'Test · ').$money((int)$d['amount']).' · '.($d['paid']?'Paid':'Unconfirmed').($d['refunded']?' · Refunded '.$money((int)$d['refunded']):''))?></p><?php endforeach;?></details>
<details><summary>Balance activity</summary>
<?php $entries=ad_funds_history($db,$owner);if(!$entries):?><p>No balance activity yet.</p><?php endif; foreach($entries as $entry):?>
<p><?=e(gmdate('Y-m-d H:i',(int)$entry['created_at']).' UTC · '.ucfirst($entry['kind']).' '.$money((int)$entry['delta']).' · Balance '.$money((int)$entry['balance_after']))?>
<?php if($entry['campaign']):?><a href="<?=e(url('/ad-performance.php?id='.$entry['campaign']))?>">Campaign revision <?=(int)$entry['revision']?></a><?php endif;?></p>
<?php endforeach;?></details></section>
<section id="budget"><h3>Campaign budget</h3>
<?php if(isset($_GET['budget_saved'])):?><p role="status">Budget settings saved.</p><?php endif;?>
<?php if($row):?><form id="budget-settings" method="post"><?=csrf_field()?><input type="hidden" name="action" value="budget"><input type="hidden" name="id" value="<?=e($id)?>"></form><?php endif;?>
<input type="hidden" form="<?=$budgetForm?>" name="budget_version" value="<?=(int)($budget['version']??0)?>">
<div class="pair"><?php foreach(['daily_cap'=>'Daily','lifetime_cap'=>'Lifetime'] as $field=>$label):
$cap=$budget[$field]??null;$spent=$field==='daily_cap'?((int)($budget['day_start']??0)===ad_utc_day(time())?(int)$budget['day_spent']:0):(int)($budget['spent']??0);
$value=$budgetValues[$field]??($cap===null?'':number_format($cap/100,2,'.',''));?>
<label><?=e($label)?> limit (USD)<input form="<?=$budgetForm?>" type="number" id="<?=$field?>" name="<?=$field?>" min="0" max="999999.99" step=".01" placeholder="Unlimited" value="<?=e(is_string($value)?$value:'')?>">
<?php if($row):?><small><?=e($money($spent))?> spent · <?=e($cap===null?'Unlimited remaining':$money(max(0,(int)$cap-$spent)).' remaining')?></small><?php endif;?></label>
<?php endforeach;?></div>
<p>Leave a limit blank for unlimited spend. Daily spend resets at midnight UTC. Both limits apply across all published revisions.</p>
<p>Agent Chat and the daily briefing flag a budget at 20% remaining or when it can no longer cover one render.</p>
<label><span><input form="<?=$budgetForm?>" type="checkbox" id="delivery-pause" name="budget_paused" value="1" <?=(!empty($budgetValues)?isset($budgetValues['budget_paused']):!empty($budget['paused']))?'checked':''?>> Pause ad delivery</span></label>
<?php if($row):?><button form="<?=$budgetForm?>">Save budget settings</button><?php endif;?></section>
<form method="post" enctype="multipart/form-data" id="campaign"><?=csrf_field()?>
<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=$v('id')?>"><input type="hidden" name="revision" value="<?=$v('revision')?>">
<fieldset><legend>Product</legend><label>Brand<input name="brand" maxlength="120" required value="<?=$v('brand')?>"></label>
<label>Product source<select name="source"><option value="external">External store</option><option value="vp3" <?=$form['source']==='vp3'?'selected':''?>>VP3 catalog</option></select></label>
<section id="catalog"><label>VP3 product<select id="catalog-product" name="product_id"><option value="">Select a product</option><?php foreach($products as $p):?><option data-description="<?=e($p['description'])?>" value="<?=(int)$p['id']?>" <?=(int)$form['product_id']===(int)$p['id']?'selected':''?>><?=e($p['title'])?></option><?php endforeach;?></select></label><p id="catalog-description"></p></section>
<section id="external"><label>Product name<input name="product" maxlength="190" value="<?=$v('product')?>"></label>
<label>External product checkout<select name="offer_cost"><option value="paid">Payment required</option><option value="free" <?=($form['offer_cost']??'paid')==='free'?'selected':''?>>Free item</option></select></label>
<label>Store product URL<input name="product_url" type="url" value="<?=$v('product_url')?>"></label><label>Product description<textarea name="description" maxlength="1000"><?=$v('description')?></textarea></label></section>
<label>Affiliate tracking<select name="affiliate_mode"><option value="vp3">VP3 affiliate link</option><option value="outside" <?=$form['affiliate_mode']==='outside'?'selected':''?>>Use an existing affiliate link</option></select></label>
<div id="vp3-program"><label>Commission on eligible merchandise (%)<input type="number" name="commission_rate" min="0" max="100" step=".01" value="<?=$v('commission_rate')?>"></label>
<div id="affiliate-store"><label>Connected store<select name="store"><option value="">Choose a store</option><?php foreach(ad_query($db,'SELECT id,host FROM vp3_aff_stores WHERE brand=? AND active=1 ORDER BY host',[$owner]) as $s):?><option value="<?=e($s['id'])?>" <?=$form['store']===$s['id']?'selected':''?>><?=e($s['host'])?></option><?php endforeach;?></select></label><label>Store product ID<input name="store_item" maxlength="100" value="<?=$v('store_item')?>"></label><a href="<?=e(url('/affiliate-stores.php'))?>">Connect a store in Commerce</a></div></div>
<div id="outside-program"><label>Affiliate link<input name="affiliate_url" type="url" maxlength="2000" required value="<?=$v('affiliate_url')?>"></label>
<label>Affiliate network click-ID parameter (optional)<input name="affiliate_subid" maxlength="40" placeholder="subid" value="<?=$v('affiliate_subid')?>"></label><small>Use the parameter your network returns on commission statements.</small></div></fieldset>
<fieldset><legend>Inbox offer</legend><label>Attach a promotion or reward<select name="attachment_key"><option value="">Product offer only</option>
<?php foreach(ad_offer_choices($db,$owner) as $key=>$choice):?><option value="<?=e($key)?>" <?=($form['attachment_key']??'')===$key?'selected':''?>><?=e($choice['label'])?></option><?php endforeach;?></select></label>
<small>Free items go to Inbox. Paid items can be saved to Considering until checkout is confirmed. VP3 catalog items use their catalog payment terms.</small></fieldset>
<fieldset><legend>Ad creative</legend><?php if($row):?><img id="current-image" src="<?=e(url('/advertising-image.php?creative='.vp3_ad_key($row)))?>" alt="Saved brand artwork"><?php endif;?>
<label><?=$row?'Replace brand image':'Brand image'?><input name="artwork" type="file" accept="image/jpeg,image/webp,image/png" <?=$row?'':'required'?>></label><small>JPEG, PNG or WebP, up to 2 MB.</small>
<label>Likeness instructions<textarea name="likeness_instructions" maxlength="1000" placeholder="Describe the scene, styling and lighting for a personalized ad."><?=$v('likeness_instructions')?></textarea></label></fieldset>
<fieldset><legend>Matching and bids</legend><label>Primary product keyword<input name="category" required maxlength="80" placeholder="espresso cup" value="<?=$v('category')?>"></label>
<label>Additional keywords<input name="keywords" maxlength="600" placeholder="ceramic, saucer, espresso" value="<?=$v('keywords')?>"></label>
<div class="pair"><label>Pay per render bid (USD)<input name="ppr" type="number" min="0" max="999999.99" step=".01" required value="<?=$v('ppr')?>"></label>
<label>Pay per click bid (USD)<input name="ppc" type="number" min="0" max="999999.99" step=".01" required value="<?=$v('ppc')?>"></label></div>
<small>Each delivered ad normally costs your render bid, including standard brand artwork. If personalization fails or likeness permission is withdrawn, the replacement artwork has a $0 render charge. A shopping click still uses your click bid.</small>
<small>Matching the product category qualifies a campaign. A visible brand match gets first opportunity within budget, then keyword relevance, PPR and PPC determine placement.</small></fieldset>
<div class="save"><label>Campaign status<select id="publication-status" name="status"><?php foreach(['draft'=>'Draft','active'=>'Published','paused'=>'Paused'] as $k=>$name):?><option value="<?=$k?>" <?=$k===$form['status']?'selected':''?>><?=$name?></option><?php endforeach;?></select></label>
<button>Save campaign</button></div></form>
<?php if($row)require __DIR__.'/includes/ad-shopping-editor.php'; ?>
<?php if($row):?><section class="test"><a href="<?=e(url('/ad-partners.php?campaign='.$id))?>">Choose a music partner</a><h2>Campaign testing</h2><?php if(!empty($delivery['blockers']) && $delivery['hold_reason']===null):?><p><a href="<?=e(url('/chat.php?vp3_campaign_test='.vp3_ad_key($row)))?>">Test this campaign</a> in your private Try this on workspace. Follow a test order in Considering and Inbox.</p><?php endif; if(table_exists('vp3_ad_art_drafts')): $drafts=ad_query($db,'SELECT d.test_id,d.version,d.published_revision,t.revision FROM vp3_ad_art_drafts d JOIN vp3_ad_tests t ON t.id=d.test_id WHERE t.campaign=? AND t.owner=? ORDER BY t.created_at DESC LIMIT 20',[$id,$owner])->fetchAll(PDO::FETCH_ASSOC);if($drafts):?><h3>Private artwork revisions</h3><ul><?php foreach($drafts as $d):?><li><a href="<?=e(url('/ad-art-draft.php?t='.$d['test_id']))?>"><?=e($d['published_revision']?'Published version '.$d['published_revision']:($d['version']?'Resume artwork draft '.$d['version']:'Design campaign artwork'))?></a> · From campaign version <?=(int)$d['revision']?></li><?php endforeach;?></ul><?php endif;endif;?><h3>Quick photo match</h3><p>Compare this saved campaign with published campaigns. The photo goes to your configured vision service.</p>
<form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="test"><input type="hidden" name="id" value="<?=e($id)?>">
<label>Product photograph<input type="file" accept="image/jpeg,image/png,image/webp" name="test_photo" required></label><button>Test match</button></form>
<?php if($test):?><div role="status"><p><?=e($test['description']??$test['reason'])?></p><p>Advertising keywords · <?=e(implode(', ',$test['advertising_keywords']??[]))?></p>
<?php if($test['analysis']==='complete'):?><strong><?=$test['winner']===vp3_ad_key($row)?'This campaign won.':'This campaign did not win.'?></strong>
<p><?=e($test['reason'])?></p><?php if(!isset(vp3_ad_observed_terms($test['advertising_keywords'])[$row['category']])):?><p>Required keyword missing · <?=e($row['category'])?></p><?php endif;?>
<ol><?php foreach($test['eligible'] as $candidate):?><li><?=e($candidate['label']??$candidate['id'])?> · <?=e(implode(', ',$candidate['hits']))?></li><?php endforeach;?></ol><?php endif;?></div><?php endif;?></section><?php endif;?>
</div></div><script src="<?=e(url('/advertising.js'))?>"></script><?php ad_workspace_close(); ?>
