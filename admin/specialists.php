<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_login();
require_permission('users.manage');

$pdo=db();
$actor=current_user();
if(!$pdo || !$actor || !subscription_is_internal_admin($actor)) {
    http_response_code(403);exit('Administrator specialist access is required.');
}
header('Cache-Control: no-store, private');
$rawOwner=$_POST['owner_user_id']??$_GET['user']??'0';
if(!is_string($rawOwner)||!preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D',$rawOwner)) {
    http_response_code(422);exit('Choose an existing account.');
}
$owner=(int)$rawOwner?:null;
$error='';$notice='';$state=null;
try {
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        if(!verify_csrf())throw new RuntimeException('Session expired. Refresh and try again.',419);
        if(!is_string($_POST['specialist']??null)||!is_string($_POST['revision']??null)
            ||!in_array($_POST['enabled']??null,['0','1'],true))throw new InvalidArgumentException('Choose a specialist setting.');
        $state=vp3_specialist_management_admin_update_v1($pdo,$actor,$owner,$_POST['revision'],$_POST['specialist'],$_POST['enabled']==='1');
        $notice='Specialist availability saved.';
    }
    $state??=vp3_specialist_management_admin_state_v1($pdo,$actor,$owner);
}catch(Throwable $failure){
    $error=in_array($failure->getCode(),[403,409,419],true)||$failure instanceof InvalidArgumentException
        ?$failure->getMessage():'Specialist settings are unavailable. Check Database Upgrade and stored settings.';
    try{$state=vp3_specialist_management_admin_state_v1($pdo,$actor,$owner);}catch(Throwable){}
}
$users=$pdo->query('SELECT id,display_name,email FROM users ORDER BY display_name,email,id')->fetchAll(PDO::FETCH_ASSOC);
$adminTitle='Specialists';$adminActive='specialists';require __DIR__.'/_header.php';
?>
<section class="admin-section-heading">
  <div><span class="eyebrow">Agent management</span><h2>Specialists</h2><p>Manage platform availability or restrict specialists for an individual account. Users choose their own active team.</p></div>
  <div class="actions"><a class="button" href="<?=e(url('/admin/packages.php'))?>">Package allowances</a><a class="button" href="<?=e(url('/admin/entitlements.php'))?>">Account grants</a><?php if($owner!==null&&has_permission('ai.manage',$actor,true)):?><a class="button" href="<?=e(url('/admin/ai-data-usage-v236.php?user='.$owner.'#specialist-usage'))?>">Specialist usage</a><?php endif;?></div>
</section>
<?php if($error):?><div class="notice error" role="alert"><?=e($error)?></div><?php endif;?>
<?php if($notice):?><div class="notice" role="status"><?=e($notice)?></div><?php endif;?>
<section class="admin-card">
  <form method="get" class="admin-form"><label>Apply controls to<select name="user"><option value="0" <?=$owner===null?'selected':''?>>All accounts</option>
  <?php foreach($users as $row):?><option value="<?=(int)$row['id']?>" <?=$owner===(int)$row['id']?'selected':''?>><?=e((string)$row['display_name'].' · '.(string)$row['email'])?></option><?php endforeach;?></select></label><button class="button" type="submit">View controls</button></form>
  <p class="muted"><?=$owner===null?'Turning a specialist off here makes it unavailable to every account.':'Account controls can restrict platform availability. Allowing a specialist here still requires platform access, package eligibility and the user’s activation.'?></p>
</section>
<?php if($state):?>
<section class="admin-card" style="margin-top:16px">
  <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Specialist</th><th>Included category</th><th>Availability</th><th>Change</th></tr></thead><tbody>
  <?php foreach($state['specialists'] as $row):?>
    <tr><td><strong><?=e($row['label'])?></strong><br><small><?=e($row['description'])?></small></td><td><?=$row['kind']==='basic'?'Operating':'Extra value'?></td><td><?=$row['enabled']?'Allowed':'Disabled'?></td><td>
      <form method="post"><?=csrf_field()?><input type="hidden" name="owner_user_id" value="<?=(int)$owner?>"><input type="hidden" name="revision" value="<?=e($state['revision'])?>"><input type="hidden" name="specialist" value="<?=e($row['id'])?>"><input type="hidden" name="enabled" value="<?=$row['enabled']?'0':'1'?>"><button class="button button-small" type="submit"><?=$row['enabled']?'Disable':'Allow'?> <?=e($row['label'])?></button></form>
    </td></tr>
  <?php endforeach;?></tbody></table></div>
</section>
<?php endif;?>
<?php require __DIR__.'/_footer.php';?>
