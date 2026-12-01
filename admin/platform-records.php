<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/admin-platform-records-v1.php';
require_once dirname(__DIR__).'/includes/admin-dashboard-ui-v1.php';
require_permission('admin.access');$records=null;$error='';
try{if(!db())throw new RuntimeException('Database unavailable.',503);$records=vp3_dashboard_records_v1(db(),current_user(),$_GET);}
catch(Throwable $failure){$code=in_array((int)$failure->getCode(),[403,409,422],true)?(int)$failure->getCode():503;http_response_code($code);$error=$code===503?'These source records are unavailable or need an upgrade.':$failure->getMessage();}
$adminTitle=$records['label']??'Platform records';$adminActive='dashboard';require __DIR__.'/_header.php';
?>
<link rel="stylesheet" href="<?= e(url('/admin/dashboard-v1.css?v='.substr(hash_file('sha256',__DIR__.'/dashboard-v1.css'),0,12))) ?>">
<div class="vp3-admin-dashboard"><section class="vd-section">
  <a class="btn" href="<?= e(url('/admin/index.php'.($records?'?'.http_build_query(['period'=>$records['options']['period'],'timezone'=>$records['options']['timezone']]):''))) ?>">← Dashboard</a>
  <h2><?= e($adminTitle) ?></h2>
  <?php if(!$records): ?><p role="alert"><?= e($error) ?></p><?php else: $r=$records;$options=$r['options'];$recordFilters=['account'=>$r['account'],'origin'=>$r['origin']]; ?>
  <p><?= number_format($r['total']) ?> matching records · <?= e($options['timezone']) ?> · refreshed <?= e($options['as_of']) ?> UTC. These views are read-only.</p>
  <form class="vd-filters" method="get"><input type="hidden" name="kind" value="<?= e($r['kind']) ?>"><input type="hidden" name="timezone" value="<?= e($options['timezone']) ?>">
    <input type="hidden" name="as_of" value="<?= e(str_replace(' ','T',$options['as_of']).'Z') ?>">
    <?php if($r['kind']==='usage'): ?><input type="hidden" name="account" value="<?= $r['account'] ?>"><?php endif; ?>
    <?php foreach($recordFilters as $key=>$value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>"><?php endforeach; ?><label>Activity period<select name="period"><?php foreach(['today'=>'Today','week'=>'This week','7d'=>'7 days','30d'=>'30 days','all'=>'All recorded time'] as $key=>$label): ?><option value="<?= e($key) ?>" <?= $options['period']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
    <label>Current status<input name="status" value="<?= e($r['status']) ?>" maxlength="32" pattern="[a-z_]*" placeholder="All statuses"></label><button class="btn primary" type="submit">Update records</button>
  </form>
  <table class="vd-data"><caption><?= e($r['label']) ?> · page <?= $r['page'] ?> of <?= $r['pages'] ?></caption><thead><tr><th>Record</th><th>Current status</th><th>Source timestamp (UTC)</th><th>Value / quantity</th><th>Owner account</th></tr></thead><tbody>
  <?php foreach($r['rows'] as $row): ?><tr><th scope="row"><?= e($row['name']) ?><small>#<?= $row['id'] ?> · <a href="<?= e(vp3_dashboard_link_v1($options,$r['kind'],array_replace($recordFilters,['period'=>'all','record'=>$row['id'],'origin'=>$row['origin']??'']))) ?>">Exact record</a></small></th><td data-label="Current status"><?= e(str_replace('_',' ',$row['status'])) ?></td><td data-label="Timestamp UTC"><?= e($row['occurred_at']) ?></td><td data-label="Value / quantity"><?php if(isset($row['amount_cents'],$row['currency'])): ?><?= e(vp3_dashboard_money_v1($row['amount_cents'],strtoupper($row['currency']))) ?><?php elseif(isset($row['quantity'])): ?><?= number_format($row['quantity']) ?> units<?= isset($row['remaining_quantity'])?' · '.number_format($row['remaining_quantity']).' remaining':'' ?><?php elseif($r['kind']==='usage'): ?><?= isset($row['model_tokens'])?number_format($row['model_tokens']).' reported tokens':'Usage unreported' ?><small><?= isset($row['known_cost_micros'])?e(vp3_dashboard_cost_v1($row['known_cost_micros'])):'No known USD estimate' ?> · <?= e($row['source']) ?></small><?php else: ?>—<?php endif; ?></td><td data-label="Owner account"><?php if(isset($row['owner_user_id'])&&$r['manage_accounts']): ?><a href="<?= e(url('/admin/users.php?edit='.$row['owner_user_id'])) ?>">Account #<?= $row['owner_user_id'] ?></a><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
  <?php if(!$r['rows']): ?><tr><td colspan="5">No matching records. Change the period or status to broaden the view.</td></tr><?php endif; ?></tbody></table>
  <nav class="vd-links" aria-label="Record pages"><?php if($r['page']>1): ?><a href="<?= e(vp3_dashboard_link_v1($options,$r['kind'],array_replace($recordFilters,['account'=>$r['account'],'origin'=>$r['origin'],'status'=>$r['status'],'page'=>$r['page']-1]))) ?>">← Previous 25</a><?php endif; ?><?php if($r['page']<$r['pages']): ?><a href="<?= e(vp3_dashboard_link_v1($options,$r['kind'],array_replace($recordFilters,['account'=>$r['account'],'origin'=>$r['origin'],'status'=>$r['status'],'page'=>$r['page']+1]))) ?>">Next 25 →</a><?php endif; ?></nav>
  <?php endif; ?>
</section></div>
<?php require __DIR__.'/_footer.php'; ?>
