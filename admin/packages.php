<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_login();
require_permission('users.manage');
require_once dirname(__DIR__).'/includes/ai-service-policy-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-package-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-management-http-v1.php';

$pdo=db();
if(!$pdo)throw new RuntimeException('Database connection is unavailable.');
if(!subscription_schema_ready($pdo))subscription_ensure_schema($pdo);
if(function_exists('subscription_entitlements_v340_ensure_schema'))subscription_entitlements_v340_ensure_schema($pdo);

function admin_package_slug(string $value): string
{
    $value=strtolower(trim($value));
    $value=preg_replace('/[^a-z0-9]+/','-',$value)??'';
    return trim(substr($value,0,80),'-');
}
function admin_package_entitlement_catalog(): array
{
    // Commercial packages expose product capabilities and limits only. Security
    // permissions are managed by Roles/Permissions and workspace membership.
    $catalog=array_filter(subscription_capability_catalog(),static fn(array $meta,string $key): bool=>
        function_exists('subscription_entitlement_key_is_product_v340')
            ? subscription_entitlement_key_is_product_v340($key)
            : !str_starts_with($key,'permission.'),
        ARRAY_FILTER_USE_BOTH
    );
    uasort($catalog,static fn(array $a,array $b): int=>[(string)($a['category']??''),(string)($a['label']??'')]<=>[(string)($b['category']??''),(string)($b['label']??'')]);
    return $catalog;
}

$error='';
$editId=max(0,(int)($_GET['edit']??$_POST['package_id']??0));
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!verify_csrf())$error='Session expired. Please try again.';
    else{
        try{
            $action=(string)($_POST['action']??'save');
            if($action==='save'){
                $name=trim((string)($_POST['name']??''));
                $slug=admin_package_slug((string)($_POST['slug']??$name));
                if($name===''||mb_strlen($name)>120)throw new RuntimeException('Enter a package name using 120 characters or fewer.');
                if($slug==='')throw new RuntimeException('Enter a valid package slug.');
                $values=[$slug,$name,trim((string)($_POST['description']??'')),max(0,(int)($_POST['monthly_price_cents']??0)),max(0,(int)($_POST['annual_price_cents']??0)),max(0,(int)($_POST['ai_tokens_monthly']??0)),max(0,min(3650,(int)($_POST['trial_days']??0))),max(0,(int)($_POST['trial_tokens']??0)),!empty($_POST['is_trial'])?1:0,!empty($_POST['is_default'])?1:0,!empty($_POST['is_public'])?1:0,!empty($_POST['is_active'])?1:0,(int)($_POST['sort_order']??100)];
                $pdo->beginTransaction();
                if($editId>0){$stmt=$pdo->prepare('UPDATE subscription_packages SET slug=?,name=?,description=?,monthly_price_cents=?,annual_price_cents=?,ai_tokens_monthly=?,trial_days=?,trial_tokens=?,is_trial=?,is_default=?,is_public=?,is_active=?,sort_order=? WHERE id=?');$stmt->execute([...$values,$editId]);$packageId=$editId;}
                else{$stmt=$pdo->prepare('INSERT INTO subscription_packages (slug,name,description,monthly_price_cents,annual_price_cents,ai_tokens_monthly,trial_days,trial_tokens,is_trial,is_default,is_public,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');$stmt->execute($values);$packageId=(int)$pdo->lastInsertId();}
                if(!empty($_POST['is_default'])){$pdo->prepare('UPDATE subscription_packages SET is_default=0 WHERE id<>?')->execute([$packageId]);$pdo->prepare('UPDATE subscription_packages SET is_default=1 WHERE id=?')->execute([$packageId]);}
                $enabled=is_array($_POST['entitlement_enabled']??null)?$_POST['entitlement_enabled']:[];
                $limits=is_array($_POST['entitlement_limit']??null)?$_POST['entitlement_limit']:[];
                $upsert=$pdo->prepare('INSERT INTO package_entitlements (package_id,capability_key,is_enabled,limit_value) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE is_enabled=VALUES(is_enabled),limit_value=VALUES(limit_value),updated_at=NOW()');
                foreach(admin_package_entitlement_catalog() as $key=>$meta){
                    if(isset(vp3_specialist_management_capability_catalog_v1()[$key]))continue;
                    if(function_exists('subscription_entitlement_key_is_product_v340')&&!subscription_entitlement_key_is_product_v340($key))continue;
                    $limit=null;
                    if(($meta['type']??'boolean')==='limit'){$raw=trim((string)($limits[$key]??''));$limit=$raw===''?null:max(0,(int)$raw);}
                    // Each carrier number is a recurring billable resource.
                    // A blank phone limit must not silently grant unlimited numbers.
                    if($key==='phone.numbers'&&array_key_exists($key,$enabled)&&($limit===null||$limit<1))
                        throw new RuntimeException('Set an explicit included phone-number quantity (at least 1).');
                    if($key==='phone.sms.monthly'&&array_key_exists('phone.sms',$enabled)
                        &&(!array_key_exists($key,$enabled)||$limit===null||$limit<1))
                        throw new RuntimeException('SMS packages require an explicit monthly outgoing-text allowance (at least 1).');
                    $upsert->execute([$packageId,$key,array_key_exists($key,$enabled)?1:0,$limit]);
                }
                vp3_specialist_package_save_v1($pdo,current_user(),$packageId,
                    $editId>0?(string)($_POST['specialist_policy_revision']??''):null,
                    $_POST['specialist_slots']??'',$_POST['specialist_eligible']??[]);
                // Defensive cleanup for rows from pre-v3.40 package editors.
                $pdo->prepare("DELETE FROM package_entitlements WHERE package_id=? AND (capability_key LIKE 'permission.%' OR capability_key='legacy.permissions')")->execute([$packageId]);
                $pdo->commit();flash('notice','Package saved.');redirect(url('/admin/packages.php'));
            }
            if($action==='duplicate'){
                $source=subscription_package($editId);if(!$source)throw new RuntimeException('Package not found.');
                $slug=admin_package_slug((string)$source['slug'].'-copy-'.date('His'));
                $pdo->beginTransaction();
                $stmt=$pdo->prepare('INSERT INTO subscription_packages (slug,name,description,monthly_price_cents,annual_price_cents,ai_tokens_monthly,trial_days,trial_tokens,is_trial,is_default,is_public,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,0,0,1,?)');
                $stmt->execute([$slug,(string)$source['name'].' Copy',(string)$source['description'],(int)$source['monthly_price_cents'],(int)$source['annual_price_cents'],(int)$source['ai_tokens_monthly'],(int)$source['trial_days'],(int)$source['trial_tokens'],(int)$source['is_trial'],(int)$source['sort_order']+1]);
                $newId=(int)$pdo->lastInsertId();
                $pdo->prepare("INSERT INTO package_entitlements (package_id,capability_key,is_enabled,limit_value,metadata_json)
                    SELECT ?,capability_key,is_enabled,limit_value,metadata_json FROM package_entitlements
                    WHERE package_id=? AND capability_key NOT LIKE 'permission.%' AND capability_key<>'legacy.permissions'")->execute([$newId,$editId]);
                foreach (array_keys(vp3_ai_service_catalog_v1()) as $service) {
                    $rule = vp3_ai_service_read_rule_v1($pdo, 'package', $editId, $service);
                    if ($rule !== []) vp3_ai_service_save_rule_v1($pdo, 'package', $newId, $service, $rule, (int)current_user()['id']);
                }
                $pdo->commit();
                flash('notice','Package duplicated.');redirect(url('/admin/packages.php?edit='.$newId));
            }
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e->getMessage();}
    }
}

$packages=subscription_packages(false);$package=$editId>0?subscription_package($editId):null;
if($editId>0&&!$package){$error=$error?:'Package not found.';$editId=0;}
$entitlementMap=[];foreach(($package['entitlements']??[]) as $row)$entitlementMap[(string)$row['capability_key']]=$row;
$catalog=admin_package_entitlement_catalog();
$specialistPolicy=vp3_specialist_package_policy_v1($pdo,$editId);
$specialistCatalog=vp3_specialist_management_capability_catalog_v1();
$specialistSlotsInput=is_string($_POST['specialist_slots']??null)?$_POST['specialist_slots']
    :($specialistPolicy['configured']?(string)$specialistPolicy['slots']:($editId>0?'':'0'));
$specialistEligibleInput=$_SERVER['REQUEST_METHOD']==='POST'
    ?(is_array($_POST['specialist_eligible']??null)?array_fill_keys(array_keys($_POST['specialist_eligible']),true):[])
    :$specialistPolicy['eligible'];
// A conflicted draft must not silently receive a new revision token. Reloading
// shows the current package policy before a subsequent write can replace it.
$specialistRevisionInput=$_SERVER['REQUEST_METHOD']==='POST'&&is_string($_POST['specialist_policy_revision']??null)
    ?$_POST['specialist_policy_revision']:$specialistPolicy['revision'];
$showModal=isset($_GET['new'])||$editId>0||$error!=='';
$pricingActor=current_user();
$pricingAllowed=$pricingActor&&(int)($pricingActor['is_active']??0)===1
    &&has_permission('account.access',$pricingActor,true)&&has_permission('users.manage',$pricingActor,true);
$pricingBuild=substr(hash('sha256',hash_file('sha256',dirname(__DIR__).'/specialist-pricing-v1.js')
    .hash_file('sha256',dirname(__DIR__).'/specialist-pricing-v1.css')),0,12);
$adminTitle='Packages';$adminActive='packages';require __DIR__.'/_header.php';
?>
<link rel="stylesheet" href="<?=e(url('/specialist-pricing-v1.css?v='.$pricingBuild))?>">
<section class="admin-section-heading">
  <div><span class="eyebrow">Monetization</span><h2>Packages &amp; subscriptions</h2><p>Manage reusable account packages, AI allowances, product capabilities, limits and public availability. Security authority is managed separately through roles and workspace membership.</p></div>
  <div class="actions"><a class="button" href="<?= e(url('/admin/specialists.php')) ?>">Specialists</a><a class="button" href="<?= e(url('/admin/entitlements.php')) ?>">Manage add-ons</a><a class="button primary" href="<?= e(url('/admin/packages.php?new=1')) ?>" data-admin-modal-open="packageModal">+ Create package</a></div>
</section>
<?php if($error): ?><div class="notice error"><?= e($error) ?></div><?php endif; ?>

<section class="admin-card">
  <div class="admin-card-head"><div><h3>Package catalog</h3><p><?= count($packages) ?> configured package<?= count($packages)===1?'':'s' ?></p></div></div>
  <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Package</th><th>Pricing</th><th>AI allowance</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach($packages as $row): ?><tr>
      <td><strong><?= e((string)$row['name']) ?></strong><br><small><?= e((string)$row['slug']) ?><?= (int)$row['is_default']===1?' · default':'' ?><?= (int)$row['is_trial']===1?' · trial':'' ?></small></td>
      <td><?php if((int)$row['monthly_price_cents']>0): ?>$<?= number_format((int)$row['monthly_price_cents']/100,2) ?>/mo<?php else: ?>Free<?php endif; ?><br><small><?php if((int)$row['annual_price_cents']>0): ?>$<?= number_format((int)$row['annual_price_cents']/100,2) ?>/yr<?php else: ?>No annual price<?php endif; ?></small></td>
      <td><?= (int)$row['is_trial']===1?number_format((int)$row['trial_tokens']).' trial':number_format((int)$row['ai_tokens_monthly']).' / month' ?></td>
      <td><?= (int)$row['is_active']===1?'Active':'Inactive' ?><?= (int)$row['is_public']===1?' · Public':' · Hidden' ?></td>
      <td>
        <a class="button button-small" href="<?= e(url('/admin/packages.php?edit='.(int)$row['id'])) ?>">Edit</a>
        <?php if (has_permission('ai.manage')): ?><a class="button button-small" href="<?= e(url('/admin/ai-service-rules.php?scope=package&id='.(int)$row['id'])) ?>">AI service rules</a><?php endif; ?>
      </td>
    </tr><?php endforeach; ?>
    <?php if(!$packages): ?><tr><td colspan="5">No packages configured.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>

<?php if($package): ?>
<section class="admin-card" style="margin-top:14px">
  <div class="admin-card-head"><div><h3><?= e((string)$package['name']) ?> product access summary</h3><p>Base-package capabilities before independent add-on grants. Roles and Team permissions are not commercial entitlements.</p></div></div>
  <div class="admin-table-wrap"><table class="admin-table"><tbody><tr><td>AI allowance</td><td><?= (int)$package['is_trial']===1?number_format((int)$package['trial_tokens']).' total trial tokens':number_format((int)$package['ai_tokens_monthly']).' tokens/month' ?></td></tr><?php foreach($catalog as $key=>$meta):$state=$entitlementMap[$key]??null;if(!$state||(int)$state['is_enabled']!==1)continue;?><tr><td><?= e((string)$meta['label']) ?></td><td><?= ($meta['type']??'boolean')==='limit'?(($state['limit_value']===null)?'Enabled':number_format((int)$state['limit_value'])):'Enabled' ?></td></tr><?php endforeach; ?></tbody></table></div>
</section>
<?php endif; ?>

<div class="admin-modal" id="packageModal" data-admin-modal aria-hidden="<?= $showModal?'false':'true' ?>" <?= $showModal?'data-admin-modal-auto-open="1"':'hidden' ?>>
  <div class="admin-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="packageModalTitle">
    <div class="admin-modal-head"><div><span class="eyebrow"><?= $package?'Edit package':'New package' ?></span><h2 id="packageModalTitle"><?= $package?'Edit '.e((string)$package['name']):'Create package' ?></h2><p><?= $package?'Changes affect product access immediately.':'Create a reusable VP3 base subscription package.' ?></p></div><a class="admin-modal-close" href="<?= e(url('/admin/packages.php')) ?>" data-admin-modal-close aria-label="Close">×</a></div>
    <div class="admin-modal-body">
      <form method="post" class="admin-form" id="packageForm"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="package_id" value="<?= (int)$editId ?>">
        <div class="form-row"><label>Name<input name="name" maxlength="120" required value="<?= e((string)($package['name']??'')) ?>" autofocus></label><label>Slug<input name="slug" maxlength="80" value="<?= e((string)($package['slug']??'')) ?>" placeholder="auto-from-name"></label></div>
        <label>Description<textarea name="description" rows="3"><?= e((string)($package['description']??'')) ?></textarea></label>
        <div class="form-row"><label>Monthly price (cents)<input type="number" min="0" name="monthly_price_cents" value="<?= (int)($package['monthly_price_cents']??0) ?>"></label><label>Annual price (cents)<input type="number" min="0" name="annual_price_cents" value="<?= (int)($package['annual_price_cents']??0) ?>"></label></div>
        <div class="form-row"><label>Monthly AI tokens<input type="number" min="0" name="ai_tokens_monthly" value="<?= (int)($package['ai_tokens_monthly']??0) ?>"></label><label>Sort order<input type="number" name="sort_order" value="<?= (int)($package['sort_order']??100) ?>"></label></div>
        <div class="form-row"><label>Trial days<input type="number" min="0" max="3650" name="trial_days" value="<?= (int)($package['trial_days']??0) ?>"></label><label>Trial AI tokens<input type="number" min="0" name="trial_tokens" value="<?= (int)($package['trial_tokens']??0) ?>"></label></div>
        <div class="admin-check-grid"><label><input type="checkbox" name="is_trial" value="1" <?= (int)($package['is_trial']??0)===1?'checked':'' ?>> Trial package</label><label><input type="checkbox" name="is_default" value="1" <?= (int)($package['is_default']??0)===1?'checked':'' ?>> Default signup package</label><label><input type="checkbox" name="is_public" value="1" <?= !$package||(int)$package['is_public']===1?'checked':'' ?>> Public</label><label><input type="checkbox" name="is_active" value="1" <?= !$package||(int)$package['is_active']===1?'checked':'' ?>> Active</label></div>
        <fieldset class="admin-form"><legend>Extra-value specialists</legend>
          <input type="hidden" name="specialist_policy_revision" value="<?=e($specialistRevisionInput)?>">
          <label>Extra specialist slots<input type="number" min="0" max="9999" name="specialist_slots" value="<?=e($specialistSlotsInput)?>" placeholder="Preserve existing access" <?= $specialistPolicy['configured']?'required':'' ?>></label>
          <p class="muted">Included operating specialists use no extra slots. Zero allows no extras. <?=!$specialistPolicy['configured']&&$editId>0?'Leave the allowance blank to preserve existing access until you configure this package. ':''?>AI usage remains separately metered. Lowering the allowance pauses surplus selections and preserves their saved choices and work.</p>
          <div class="admin-check-grid">
          <?php foreach($specialistCatalog as $key=>$meta):if($key==='specialists.extra_slots')continue;
            $selected=$_SERVER['REQUEST_METHOD']==='POST'?!empty($specialistEligibleInput[$key])
                :(!$specialistPolicy['configured']||!empty($specialistEligibleInput[$key]));?>
            <label><input type="checkbox" name="specialist_eligible[<?=e($key)?>]" value="1" <?=$selected?'checked':''?>><?=e($meta['label'])?></label>
          <?php endforeach;?>
          </div>
        </fieldset>
        <details class="sp-pricing" id="specialistPricingPreview">
          <summary>Specialist pricing preview</summary>
          <div data-pricing-content><p class="sp-note"><?= $pricingAllowed?'Open to load saved planning assumptions.':'Package pricing access is unavailable for this account.' ?></p></div>
        </details>
        <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Product capability</th><th>Enabled</th><th>Limit</th></tr></thead><tbody>
        <?php $lastCategory='';foreach($catalog as $key=>$meta):if(isset($specialistCatalog[$key]))continue;$category=(string)($meta['category']??'Other');$state=$entitlementMap[$key]??null;if($category!==$lastCategory):$lastCategory=$category;?><tr><th colspan="3"><?= e($category) ?></th></tr><?php endif; ?><tr><td><strong><?= e((string)$meta['label']) ?></strong><br><small><?= e($key) ?></small></td><td><input type="checkbox" name="entitlement_enabled[<?= e($key) ?>]" value="1" <?= $state&&(int)$state['is_enabled']===1?'checked':'' ?>></td><td><?php if(($meta['type']??'boolean')==='limit'): ?><input type="number" min="0" name="entitlement_limit[<?= e($key) ?>]" value="<?= e($state&&$state['limit_value']!==null?(string)$state['limit_value']:'') ?>"><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
      </form>
    </div>
    <div class="admin-modal-foot">
      <?php if($package): ?><form method="post" style="margin-right:auto"><?= csrf_field() ?><input type="hidden" name="action" value="duplicate"><input type="hidden" name="package_id" value="<?= (int)$editId ?>"><button class="button" type="submit">Duplicate</button></form><?php endif; ?>
      <?php if ($package && has_permission('ai.manage')): ?><a class="button" href="<?= e(url('/admin/ai-service-rules.php?scope=package&id='.(int)$editId)) ?>">AI service rules</a><?php endif; ?>
      <a class="button" href="<?= e(url('/admin/packages.php')) ?>" data-admin-modal-close>Cancel</a><button class="button primary" type="submit" form="packageForm">Save package</button>
    </div>
  </div>
</div>

<?php if($pricingAllowed):?>
<script>window.VP3_SPECIALIST_PRICING=<?=json_encode([
    'endpoint'=>url('/api/specialist-pricing-v1.php'),'packageId'=>(int)$editId,'csrf'=>csrf_token(),
    'ownerBinding'=>vp3_specialist_management_http_binding_v1($pricingActor,session_id(),csrf_token()),
],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES)?>;</script>
<script src="<?=e(url('/specialist-pricing-v1.js?v='.$pricingBuild))?>"></script>
<?php endif;?>
<?php require __DIR__.'/_footer.php'; ?>
