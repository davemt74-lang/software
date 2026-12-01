<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/admin-dashboard-ui-v1.php';
$o=$dashboard['options'];$g=$dashboard['groups'];
$periodLabel=match($o['period']){'today'=>'Today','week'=>'This calendar week (Monday to date)','7d'=>'Last 7 calendar days','30d'=>'Last 30 calendar days',default=>'All recorded time'};
$attention=[];
if($g['subscriptions']['state']==='ready'&&$g['subscriptions']['attention']['payment_attention'])$attention[]=['Payment attention',$g['subscriptions']['attention']['payment_attention'].' production subscriptions are past due or unpaid.',url('/admin/billing.php')];
if($g['operations']['state']==='ready'){
    $ops=$g['operations'];
    if($ops['jobs']['state']==='ready'){
        if($ops['jobs']['current']['failed'])$attention[]=['Failed jobs',$ops['jobs']['current']['failed'].' retained workflow runs are currently failed.',vp3_dashboard_link_v1($o,'jobs',['period'=>'all','status'=>'failed'])];
        if($ops['jobs']['current']['expired_leases'])$attention[]=['Worker leases',$ops['jobs']['current']['expired_leases'].' executing jobs have an expired lease. Review before retrying.',url('/admin/runtime-status.php')];
    }
    if($ops['push']['state']==='ready'&&$ops['push']['cohort']['failed'])$attention[]=['Phone notifications',$ops['push']['cohort']['failed'].' queued events from this period are currently failed.',url('/admin/phone.php#phone-push')];
    if(($ops['worker']['state']??'unknown')!=='fresh')$attention[]=['Agent worker','Server observation: '.str_replace('_',' ',$ops['worker']['state']??'unknown').'.',url('/admin/runtime-status.php')];
}
if($g['campaigns']['state']==='ready'&&$g['campaigns']['failures']['current']['failed'])$attention[]=['Campaign delivery',$g['campaigns']['failures']['current']['failed'].' messages recorded a delivery failure in this period.',vp3_dashboard_link_v1($o,'delivery_failures')];
if($g['ai']['state']==='ready')foreach(array_slice(array_values(array_filter($g['ai']['leaders'],static fn(array $row):bool=>$row['token_spike'])),0,3) as $row)$attention[]=['AI usage rise', $row['display_name'].': '.number_format($row['model_tokens']).' reported tokens; at least twice the comparable prior period.',vp3_dashboard_link_v1($o,'usage',['account'=>$row['user_id']])];
if($g['ai']['state']==='ready'&&$g['ai']['activity']['current']['unknown_cost_requests'])$attention[]=['Incomplete AI cost coverage',$g['ai']['activity']['current']['unknown_cost_requests'].' provider executions have no usable USD estimate.',url('/admin/ai-data-usage-v236.php')];
?>
<section class="vd-hero"><div><span class="eyebrow">Operating center</span><h2>VP3 platform overview</h2><p>Business activity, campaign delivery, music listening and operating costs from recorded VP3 data.</p></div><div class="vd-hero-actions"><button class="btn primary" type="button" data-admin-explain hidden data-asof="<?= e(str_replace(' ','T',$o['as_of']).'Z') ?>" data-period="<?= e($o['period']) ?>" data-timezone="<?= e($o['timezone']) ?>" data-rank="<?= e($o['rank']) ?>">Explain this dashboard</button><a class="btn" href="<?= e(url('/admin/runtime-status.php')) ?>">Runtime status</a></div></section>
<form class="vd-filters" method="get" aria-label="Dashboard reporting filters">
  <label>Activity period<select name="period"><?php foreach(['today'=>'Today','week'=>'This week','7d'=>'7 days','30d'=>'30 days','all'=>'All time'] as $key=>$label): ?><option value="<?= e($key) ?>" <?= $o['period']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
  <label>Timezone<input name="timezone" list="dashboardTimezones" maxlength="80" value="<?= e($o['timezone']) ?>" required></label>
  <datalist id="dashboardTimezones"><?php foreach(DateTimeZone::listIdentifiers() as $zone): ?><option value="<?= e($zone) ?>"><?php endforeach; ?></datalist>
  <input type="hidden" name="rank" value="<?= e($o['rank']) ?>"><button class="btn primary" type="submit">Update dashboard</button>
  <span class="vd-freshness">Updated <?= e($o['as_of']) ?> UTC</span>
</form>
<p class="vd-period-note"><?= e($periodLabel) ?> · <?= e($o['timezone']) ?>. Activity totals use this period. Inventory, subscriptions, balances and worker health show current retained state. Music is labelled all-time.</p>

<section class="vd-section" aria-labelledby="vdAttention">
  <?php vp3_dashboard_group_head_v1('vdAttention','Attention needed','Review payment issues, delivery failures, usage changes and platform setup.'); ?>
  <div class="vd-attention"><?php foreach($attention as [$label,$detail,$href]): ?><a href="<?= e($href) ?>"><strong><?= e($label) ?></strong><span><?= e($detail) ?></span><b aria-hidden="true">→</b></a><?php endforeach; ?>
  <?php if(!$attention): ?><p>No exceptions found in the available sources. Review each section for unavailable data.</p><?php endif; ?></div>
</section>

<section class="vd-section" aria-labelledby="vdGrowth">
  <?php vp3_dashboard_group_head_v1('vdGrowth','Business growth','Current platform inventory and new records in the selected activity period.'); ?>
  <div class="vd-kpis">
  <?php if($g['users']['state']==='ready'): $s=$g['users'];
    vp3_dashboard_card_v1('Registered accounts',$s['current']['total'],$s['current']['active'].' currently enabled accounts',url('/admin/users.php'));
    vp3_dashboard_card_v1('New accounts',$s['created']['current']['new_users'],$periodLabel,vp3_dashboard_link_v1($o,'users'),vp3_dashboard_delta_v1($s['created']['current']['new_users'],$s['created']['previous']['new_users']??null));
    vp3_dashboard_card_v1('Accounts signed in',$s['logins']['signed_in'],'Enabled accounts with a recorded login in this period',url('/admin/users.php'));
  endif; ?>
  <?php if($g['merchants']['state']==='ready'): $s=$g['merchants'];
    vp3_dashboard_card_v1('Merchants',$s['current']['total'],$s['current']['active'].' currently active · sandbox excluded',vp3_dashboard_link_v1($o,'merchants',['period'=>'all']));
    vp3_dashboard_card_v1('New merchants',$s['created']['current']['new_merchants'],$periodLabel,vp3_dashboard_link_v1($o,'merchants'),vp3_dashboard_delta_v1($s['created']['current']['new_merchants'],$s['created']['previous']['new_merchants']??null));
    vp3_dashboard_card_v1('Locations',$s['locations']['total'],$s['locations']['active'].' currently active',vp3_dashboard_link_v1($o,'locations',['period'=>'all']));
  endif; ?>
  <?php if($g['products']['state']==='ready'): $s=$g['products'];
    vp3_dashboard_card_v1('Commerce products',$s['current']['total'],$s['current']['active'].' currently active',vp3_dashboard_link_v1($o,'products',['period'=>'all']));
    vp3_dashboard_card_v1('New products',$s['created']['current']['new_products'],$periodLabel,vp3_dashboard_link_v1($o,'products'),vp3_dashboard_delta_v1($s['created']['current']['new_products'],$s['created']['previous']['new_products']??null));
  endif; ?>
  </div>
  <?php foreach(['users','merchants','products'] as $key)if($g[$key]['state']!=='ready'): ?><p class="vd-source-status"><?= e(ucfirst($key).': '.$g[$key]['message']) ?></p><?php endif; ?>
  <?php if($g['users']['state']==='ready'): $trend=$g['users']['trend'];$max=max(1,...array_column($trend,'count')); ?>
    <div class="vd-trend"><h3>New accounts by day<?= $o['period']==='all'?' · last 30 days within retained history':'' ?></h3><div class="vd-bars" aria-label="Daily new account counts"><?php foreach($trend as $day): ?><div title="<?= e($day['date'].': '.$day['count'].' accounts') ?>"><span style="--bar-height:<?= round($day['count']/$max*100,2) ?>%"></span><small><?= e($day['label']) ?></small></div><?php endforeach; ?></div><details><summary>Exact daily account counts</summary><table class="vd-data"><caption>Exact daily account counts</caption><thead><tr><th>Date</th><th>New accounts</th></tr></thead><tbody><?php foreach($trend as $day): ?><tr><td><?= e($day['date']) ?></td><td><?= number_format($day['count']) ?></td></tr><?php endforeach; ?></tbody></table></details></div>
  <?php endif; ?>
</section>

<section class="vd-section" aria-labelledby="vdSales">
  <?php vp3_dashboard_group_head_v1('vdSales','Commerce & sales','Recorded orders, collected payments and completed refunds.',$g['sales']['state']==='ready'?vp3_dashboard_link_v1($o,'orders'):null); ?>
  <?php if(!vp3_dashboard_unavailable_v1($g['sales'])): $s=$g['sales']; ?>
    <div class="vd-kpis"><?php vp3_dashboard_card_v1('Orders placed',$s['orders']['current']['placed'],$periodLabel,vp3_dashboard_link_v1($o,'orders'),vp3_dashboard_delta_v1($s['orders']['current']['placed'],$s['orders']['previous']['placed']??null)); ?></div>
    <table class="vd-data"><caption>Payment movement by currency · test/live classification is unavailable in this ledger</caption><thead><tr><th>Currency</th><th>Collected sales</th><th>Completed refunds</th><th>Net movement</th><th>Orders paid</th><th>Average collected per paid order</th></tr></thead><tbody>
    <?php foreach($s['money']['current'] as $row): ?><tr><th scope="row"><?= e($row['currency']) ?></th><td data-label="Collected sales"><?= e(vp3_dashboard_money_v1($row['gross_cents'],$row['currency'])) ?></td><td data-label="Completed refunds"><?= e(vp3_dashboard_money_v1($row['refund_cents'],$row['currency'])) ?></td><td data-label="Net movement"><?= e(vp3_dashboard_money_v1($row['net_cents'],$row['currency'])) ?></td><td data-label="Orders paid"><?= number_format($row['paid_orders']) ?></td><td data-label="Average collected"><?= $row['average_collected_cents']===null?'Unavailable':e(vp3_dashboard_money_v1((int)$row['average_collected_cents'],$row['currency'])) ?></td></tr><?php endforeach; ?>
    <?php if(!$s['money']['current']): ?><tr><td colspan="6">No completed payment or refund records in this period.</td></tr><?php endif; ?></tbody></table>
    <?php if($s['money']['previous']!==null): $currentMoney=array_column($s['money']['current'],null,'currency');$previousMoney=array_column($s['money']['previous'],null,'currency'); ?>
    <details class="vd-coverage"><summary>Comparable prior payment period</summary><table class="vd-data"><thead><tr><th>Currency</th><th>Prior collected</th><th>Prior refunded</th><th>Prior net</th><th>Net movement change</th></tr></thead><tbody><?php foreach(array_unique(array_merge(array_keys($currentMoney),array_keys($previousMoney))) as $currency): $prior=$previousMoney[$currency]??['gross_cents'=>0,'refund_cents'=>0,'net_cents'=>0];$now=$currentMoney[$currency]??['net_cents'=>0]; ?><tr><th scope="row"><?= e($currency) ?></th><td data-label="Prior collected"><?= e(vp3_dashboard_money_v1($prior['gross_cents'],$currency)) ?></td><td data-label="Prior refunded"><?= e(vp3_dashboard_money_v1($prior['refund_cents'],$currency)) ?></td><td data-label="Prior net"><?= e(vp3_dashboard_money_v1($prior['net_cents'],$currency)) ?></td><td data-label="Net change"><?= e(vp3_dashboard_money_v1($now['net_cents']-$prior['net_cents'],$currency)) ?></td></tr><?php endforeach; ?></tbody></table></details>
    <?php endif; ?>
    <p class="vd-links"><a href="<?= e(vp3_dashboard_link_v1($o,'payments')) ?>">Payment records</a><a href="<?= e(vp3_dashboard_link_v1($o,'refunds')) ?>">Refund records</a></p>
    <?php vp3_dashboard_coverage_v1($s); ?>
  <?php endif; ?>
</section>

<div class="vd-columns">
<section class="vd-section" aria-labelledby="vdCampaigns">
  <?php vp3_dashboard_group_head_v1('vdCampaigns','Campaigns','Production campaigns and observed message delivery.',$g['campaigns']['state']==='ready'?vp3_dashboard_link_v1($o,'campaigns',['period'=>'all']):null); ?>
  <?php if(!vp3_dashboard_unavailable_v1($g['campaigns'])): $s=$g['campaigns']; ?><div class="vd-kpis vd-kpis-two">
    <?php vp3_dashboard_card_v1('Campaigns',$s['current']['total'],$s['current']['active'].' active · '.$s['current']['draft'].' draft · '.$s['current']['completed'].' completed');
    vp3_dashboard_card_v1('New campaigns',$s['created']['current']['new_campaigns'],$periodLabel,vp3_dashboard_link_v1($o,'campaigns'),vp3_dashboard_delta_v1($s['created']['current']['new_campaigns'],$s['created']['previous']['new_campaigns']??null));
    vp3_dashboard_card_v1('Messages sent',$s['deliveries']['current']['sent'],$s['deliveries']['current']['recipients'].' distinct recipient contact records',vp3_dashboard_link_v1($o,'deliveries'),vp3_dashboard_delta_v1($s['deliveries']['current']['sent'],$s['deliveries']['previous']['sent']??null));
    vp3_dashboard_card_v1('Delivery / view reports',$s['cohort']['current']['delivered'].' / '.$s['cohort']['current']['viewed'],'Observed for messages sent in the selected period'); ?></div>
    <?php vp3_dashboard_coverage_v1($s); ?>
  <?php endif; ?>
</section>
<section class="vd-section" aria-labelledby="vdRewards">
  <?php vp3_dashboard_group_head_v1('vdRewards','Rewards','Definitions, issuances, sends and completed redemptions.',$g['rewards']['state']==='ready'?vp3_dashboard_link_v1($o,'rewards'):null); ?>
  <?php if(!vp3_dashboard_unavailable_v1($g['rewards'])): $s=$g['rewards']; ?><div class="vd-kpis vd-kpis-two">
    <?php vp3_dashboard_card_v1('Reward definitions',$s['catalog']['total'],$s['catalog']['active'].' currently active');
    vp3_dashboard_card_v1('Rewards issued',$s['issued']['current']['issued'],$s['issued']['current']['units'].' units',vp3_dashboard_link_v1($o,'rewards'),vp3_dashboard_delta_v1($s['issued']['current']['issued'],$s['issued']['previous']['issued']??null));
    vp3_dashboard_card_v1('Rewards sent',$s['sent']['current']['sent'],$periodLabel,vp3_dashboard_link_v1($o,'reward_sends'),vp3_dashboard_delta_v1($s['sent']['current']['sent'],$s['sent']['previous']['sent']??null));
    vp3_dashboard_card_v1('Rewards redeemed',$s['claimed']['current']['redeemed_rewards'],$s['claimed']['current']['redeemed_units'].' units · '.$s['claimed']['current']['redemptions'].' successful redemption records',vp3_dashboard_link_v1($o,'claims'));
    vp3_dashboard_card_v1('Outstanding reward units',$s['current']['outstanding_units'],'Current valid remaining quantities');
    vp3_dashboard_card_v1('Expired rewards',$s['current']['expired'],'Current retained expiry state'); ?></div>
    <?php vp3_dashboard_coverage_v1($s); ?>
  <?php endif; ?>
</section></div>

<section class="vd-section" aria-labelledby="vdAI">
  <?php vp3_dashboard_group_head_v1('vdAI','AI usage & high-usage accounts','Reported tokens, actual VP3 charges and stored provider cost estimates.',$g['ai']['state']==='ready'?vp3_dashboard_link_v1($o,'usage'):null); ?>
  <?php if(!vp3_dashboard_unavailable_v1($g['ai'])): $s=$g['ai'];$a=$s['activity']['current']; ?>
    <div class="vd-kpis"><?php vp3_dashboard_card_v1('Reported model tokens',$a['model_tokens'],$periodLabel,null,vp3_dashboard_delta_v1($a['model_tokens'],$s['activity']['previous']['model_tokens']??null));
    vp3_dashboard_card_v1('VP3 tokens charged',$s['debits']['current']['charged_tokens'],'Canonical package and credit debits');
    vp3_dashboard_card_v1('Known execution cost',vp3_dashboard_cost_v1($a['known_cost_micros']),$a['unknown_cost_requests'].' provider estimates unavailable · '.$a['historical_debits'].' historical debit-only entries');
    vp3_dashboard_card_v1('Recorded executions',$a['executions'],$a['pending_requests'].' pending · '.$a['unknown_usage_requests'].' with unreported usage'); ?></div>
    <nav class="vd-rank" aria-label="High-usage account ranking"><span>Rank accounts by</span><?php foreach(['cost'=>'Estimated cost','tokens'=>'Model tokens'] as $rank=>$label): ?><a class="btn button-small" <?= $o['rank']===$rank?'aria-current="true"':'' ?> href="<?= e(url('/admin/index.php?'.http_build_query(['period'=>$o['period'],'timezone'=>$o['timezone'],'rank'=>$rank]))) ?>"><?= e($label) ?></a><?php endforeach; ?></nav>
    <table class="vd-data"><caption>Top 10 accounts · current shared allowance is shown separately from the selected history</caption><thead><tr><th>Account</th><th>Model tokens</th><th>Known USD estimate</th><th>Coverage gaps</th><th>Current balance</th></tr></thead><tbody>
    <?php foreach($s['leaders'] as $row): ?><tr><th scope="row"><a href="<?= e(vp3_dashboard_link_v1($o,'usage',['account'=>$row['user_id']])) ?>"><?= e($row['display_name']) ?></a><small>Account #<?= $row['user_id'] ?></small></th><td data-label="Model tokens"><?= number_format($row['model_tokens']) ?><small><?= e(vp3_dashboard_delta_v1($row['model_tokens'],$row['previous']['model_tokens']??null)) ?><?= $row['token_spike']?' · Usage rise':'' ?></small></td><td data-label="Known USD estimate"><?= e(vp3_dashboard_cost_v1($row['known_cost_micros'])) ?></td><td data-label="Coverage gaps"><?= number_format($row['unknown_cost_requests']) ?> unpriced · <?= number_format($row['unknown_usage_requests']) ?> unreported · <?= number_format($row['historical_debits']) ?> historical</td><td data-label="Current balance"><?php $balance=$row['balance'];echo !empty($balance['unlimited'])?'Unlimited':(in_array($balance['status']??'',['available','period_closed','renewal_due'],true)?number_format($balance['remaining']).' VP3 tokens':e(str_replace('_',' ',$balance['status']??'unavailable'))); ?></td></tr><?php endforeach; ?>
    <?php if(!$s['leaders']): ?><tr><td colspan="5">No recorded AI activity in this period.</td></tr><?php endif; ?></tbody></table>
    <div class="vd-columns"><?php foreach(['models'=>'Models','specialists'=>'Specialists','funding'=>'Funding sources'] as $key=>$label): ?><details class="vd-breakdown"><summary><?= e($label) ?> · leading recorded usage</summary><table class="vd-data"><thead><tr><th><?= e($label) ?></th><th>Tokens</th><th>Known USD estimate</th></tr></thead><tbody><?php foreach($s[$key] as $row): ?><tr><th scope="row"><?php $name=match($key){'models'=>trim($row['provider'].' / '.$row['model']),'specialists'=>vp3_specialist_catalog_v1()[$row['specialist_key']]['label']??($row['specialist_key']?:'Unattributed'),default=>vp3_dashboard_funding_label_v1($row['funding'])};echo e($name); ?></th><td data-label="Tokens"><?= number_format($row['model_tokens']) ?></td><td data-label="Known USD estimate"><?= e(vp3_dashboard_cost_v1($row['known_cost_micros'])) ?></td></tr><?php endforeach; ?></tbody></table></details><?php endforeach; ?></div>
    <?php vp3_dashboard_coverage_v1($s); ?>
  <?php endif; ?>
</section>

<div class="vd-columns">
<section class="vd-section" aria-labelledby="vdSubscriptions">
  <?php vp3_dashboard_group_head_v1('vdSubscriptions','Subscriptions','Current accounts, recurring run-rate and payment attention.',$g['subscriptions']['state']==='ready'?url('/admin/billing.php'):null,'Billing'); ?>
  <?php if(!vp3_dashboard_unavailable_v1($g['subscriptions'])): $s=$g['subscriptions']; ?><div class="vd-kpis vd-kpis-two">
    <?php vp3_dashboard_card_v1('Current subscribed accounts',$s['current']['accounts'],$s['current']['active'].' active · '.$s['current']['trialing'].' trialing');
    vp3_dashboard_card_v1('Production paid accounts',$s['paid']['paid_accounts'],$s['paid']['scheduled_cancellations'].' contracts scheduled to cancel');
    vp3_dashboard_card_v1('Payment attention',$s['attention']['payment_attention'],'Production subscriptions currently past due or unpaid',url('/admin/billing.php')); ?></div>
    <table class="vd-data"><caption>Current monthly recurring run-rate</caption><thead><tr><th>Currency</th><th>MRR</th><th>Mapped contracts</th></tr></thead><tbody><?php foreach($s['runRate'] as $row): ?><tr><th scope="row"><?= e($row['currency']) ?></th><td data-label="MRR"><?= e(vp3_dashboard_money_v1($row['mrr_cents'],$row['currency'])) ?></td><td data-label="Mapped contracts"><?= number_format($row['contracts']) ?></td></tr><?php endforeach; ?><?php if(!$s['runRate']): ?><tr><td colspan="3">No verified production price mappings for current paid contracts.</td></tr><?php endif; ?></tbody></table>
    <?php if($s['paid']['unpriced_contracts']): ?><p role="status"><?= number_format($s['paid']['unpriced_contracts']) ?> current production contracts have no usable recurring price mapping.</p><?php endif; ?>
    <?php vp3_dashboard_coverage_v1($s); ?>
  <?php endif; ?>
</section>
<section class="vd-section" aria-labelledby="vdOperations">
  <?php vp3_dashboard_group_head_v1('vdOperations','Operating health','Current durable jobs, server observations and notification receipts.',$g['operations']['state']==='ready'?url('/admin/runtime-status.php'):null,'Runtime status'); ?>
  <?php if(!vp3_dashboard_unavailable_v1($g['operations'])): $s=$g['operations']; ?>
    <p>Agent worker: <strong><?= e(str_replace('_',' ',$s['worker']['state']??'unknown')) ?></strong><?php if(!empty($s['worker']['last_success_at'])): ?> · last success <?= e($s['worker']['last_success_at']) ?><?php endif; ?></p>
    <?php if(!vp3_dashboard_unavailable_v1($s['jobs'])): ?><div class="vd-kpis vd-kpis-two"><?php vp3_dashboard_card_v1('Queued / approved jobs',$s['jobs']['current']['queued'],'Current retained state',vp3_dashboard_link_v1($o,'jobs',['period'=>'all']));vp3_dashboard_card_v1('Failed / expired leases',$s['jobs']['current']['failed'].' / '.$s['jobs']['current']['expired_leases'],'Review before retrying',url('/admin/runtime-status.php')); ?></div><?php endif; ?>
    <?php if(!vp3_dashboard_unavailable_v1($s['push'])): ?><div class="vd-kpis vd-kpis-two"><?php vp3_dashboard_card_v1('Push events queued',$s['push']['cohort']['queued_events'],$s['push']['cohort']['failed'].' currently failed',url('/admin/phone.php#phone-push'));vp3_dashboard_card_v1('Push acceptance / display',$s['push']['cohort']['provider_accepted'].' / '.$s['push']['cohort']['device_reported'],$s['push']['cohort']['opened'].' authenticated opens'); ?></div><?php endif; ?>
    <?php vp3_dashboard_coverage_v1($s); ?>
  <?php endif; ?>
</section></div>

<section class="vd-section" aria-labelledby="vdMusic">
  <?php vp3_dashboard_group_head_v1('vdMusic','Music & listening','All retained audience measurements · independent of the activity period.',$g['music']['state']==='ready'?url('/admin/listening.php#musicListeningTotals'):null,'Listening Analytics'); ?>
  <?php if(!vp3_dashboard_unavailable_v1($g['music'])): $s=$g['music']['report'];$totals=$s['summary']; ?><div class="vd-kpis" aria-label="Music listening totals">
    <?php vp3_dashboard_card_v1('Qualified listens',$totals['qualified_plays'],'At least 10 seconds of accepted playback');vp3_dashboard_card_v1('Listening time',vp3_admin_music_duration_v1($totals['listening_ms']),'VP3 and connected artist sites');vp3_dashboard_card_v1('Playback starts',$totals['starts'],$totals['playback_requests'].' playback requests');vp3_dashboard_card_v1('Completed plays',$totals['completed_plays'],'At least 80% played when duration is known'); ?></div>
    <p>Known previews, private listening and tests are excluded. Removed or untracked history is unknown.</p>
    <?php if($s['coverage']['missing_sources']): ?><p role="status">Unavailable measurements: <?= e(implode(', ',$s['coverage']['missing_sources'])) ?>. Totals cover the available sources.</p><?php endif; ?>
    <details class="vd-coverage"><summary>Listening sources</summary><table class="vd-data"><thead><tr><th>Player</th><th>Qualified listens</th><th>Measured listening</th></tr></thead><tbody><?php foreach(['native'=>'VP3 Player','provider'=>'Connected artist sites'] as $key=>$label): $channel=$s['channels'][$key]; ?><tr><th scope="row"><?= e($label) ?></th><td data-label="Qualified listens"><?= $channel!==null?number_format($channel['qualified_plays']):'Unavailable' ?></td><td data-label="Measured listening"><?= $channel!==null?e(vp3_admin_music_duration_v1($channel['listening_ms'])):'Unavailable' ?></td></tr><?php endforeach; ?></tbody></table></details>
    <table class="vd-data"><caption>Five leading artist workspaces</caption><thead><tr><th>Workspace</th><th>Qualified listens</th><th>Measured listening</th></tr></thead><tbody><?php foreach($s['groups']['rows'] as $row): ?><tr><th scope="row"><?= e($row['workspace_name']) ?></th><td data-label="Qualified listens"><?= number_format($row['metrics']['qualified_plays']) ?></td><td data-label="Measured listening"><?= e(vp3_admin_music_duration_v1($row['metrics']['listening_ms'])) ?></td></tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</section>
