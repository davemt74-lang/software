<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/admin-dashboard-v1.php';
require_permission('admin.access');
$pdo=db();$dashboard=null;$dashboardError='';
try{
    if(!$pdo)throw new RuntimeException('Database unavailable.',503);
    $timezone='UTC';
    if(!array_key_exists('timezone',$_GET)&&function_exists('user_calendar_default_timezone_v1300')){
        try{$timezone=user_calendar_default_timezone_v1300($pdo,current_user());}catch(Throwable){}
    }
    $dashboard=vp3_dashboard_report_v1($pdo,current_user(),[
        'period'=>$_GET['period']??'30d','timezone'=>$_GET['timezone']??$timezone,'rank'=>$_GET['rank']??'cost',
    ]+(array_key_exists('as_of',$_GET)?['as_of'=>$_GET['as_of']]:[]));
}catch(Throwable $error){
    $status=in_array((int)$error->getCode(),[403,409,422,503],true)?(int)$error->getCode():503;http_response_code($status);
    $dashboardError=$error instanceof InvalidArgumentException||$status===403?$error->getMessage():'Dashboard data is temporarily unavailable. Refresh to try again.';
}
$adminTitle='Dashboard';$adminActive='dashboard';
require __DIR__.'/_header.php';
?>
<link rel="stylesheet" href="<?= e(url('/admin/dashboard-v1.css?v='.substr(hash_file('sha256',__DIR__.'/dashboard-v1.css'),0,12))) ?>">
<div class="vp3-admin-dashboard">
<?php if(user_has_role('admin',current_user())&&has_permission('account.access',current_user())&&(!function_exists('vp3_participant_scope_v1')||vp3_participant_scope_v1()===null)): ?>
<a class="btn" href="<?= e(url('/admin/process-debug-v1.php')) ?>">Cloud processes</a>
<?php endif; ?>
<?php if($dashboard===null): ?><section class="vd-section"><h2>Platform overview</h2><p role="alert"><?= e($dashboardError) ?></p><a class="btn" href="<?= e(url('/admin/index.php')) ?>">Reset filters and retry</a></section><?php else: require __DIR__.'/_dashboard-v1.php';endif; ?>
</div>
<?php if(user_has_role('admin',current_user())&&has_permission('admin.access',current_user())&&has_permission('account.access',current_user()))require __DIR__.'/_agent-development-prs-summary-v1.php'; ?>
<?php require __DIR__.'/_footer.php'; ?>
