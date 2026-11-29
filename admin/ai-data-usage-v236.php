<?php
declare(strict_types=1);
define('VP3_SPECIALIST_USAGE_READ_ONLY', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_permission('ai.manage');
require_once dirname(__DIR__) . '/includes/agent-specialist-management-http-v1.php';

$pdo=db();$usageActor=current_user();
if(!$usageActor||(int)($usageActor['is_active']??0)!==1||!has_permission('account.access',$usageActor,true)
    ||!has_permission('ai.manage',$usageActor,true)){http_response_code(403);exit('AI usage access is required.');}
if(!$pdo){flash('error','Database unavailable.');redirect(url('/admin/index.php'));}
$storageError='';$usage=null;$compute=null;
try{
    if(!user_data_usage_schema_ready_v236($pdo)||!shared_knowledge_index_schema_ready_v236($pdo)
        ||!ai_usage_accounting_v032_schema_ready($pdo))throw new RuntimeException('Usage storage is unavailable.');
    $usage=user_data_usage_admin_state_v236($pdo,200);
    $compute=ai_usage_accounting_v032_admin_state($pdo,200);
}catch(Throwable $e){$usage=null;$compute=null;$storageError='AI usage is unavailable. Check Database Upgrade and stored accounting records.';}

$rawSubject=$_GET['user']??'';
if(!is_string($rawSubject)||($rawSubject!==''&&!preg_match('/\A[1-9][0-9]{0,9}\z/D',$rawSubject))){http_response_code(422);exit('Choose an existing account.');}
$usageSubject=$rawSubject===''?0:(int)$rawSubject;
$usageAccounts=$pdo->query('SELECT id,display_name,email FROM users ORDER BY display_name,email,id')->fetchAll(PDO::FETCH_ASSOC);
if($usageSubject>0&&!in_array($usageSubject,array_map(static fn(array $row):int=>(int)$row['id'],$usageAccounts),true)){http_response_code(422);exit('Choose an existing account.');}
$specialistUsageBuild=substr(hash('sha256',hash_file('sha256',dirname(__DIR__).'/specialist-usage-v1.js').hash_file('sha256',dirname(__DIR__).'/specialist-usage-v1.css')),0,12);

$indexStats=['total'=>0,'active'=>0,'owners'=>0];
if($usage!==null)try{$indexStats=$pdo->query("SELECT COUNT(*) total,SUM(is_indexed=1 AND revoked_at IS NULL) active,COUNT(DISTINCT IF(is_indexed=1 AND revoked_at IS NULL,owner_user_id,NULL)) owners FROM shared_knowledge_index")->fetch()?:$indexStats;}catch(Throwable $e){}
$sourceLabels=['homeserver_local'=>'HomeServer Local','user_provider'=>'Connected Provider','vp3_cloud'=>'VP3 Cloud','vp3_retrieval'=>'VP3 Retrieval','vp3_tool'=>'VP3 Tool'];

$adminTitle='AI Data Usage';$adminActive='ai-data-usage';require __DIR__ . '/_header.php';
?>
<link rel="stylesheet" href="<?= e(url('/specialist-usage-v1.css?v='.$specialistUsageBuild)) ?>">
<style>
.ai-usage-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:18px}.ai-usage-stat{padding:16px;border:1px solid rgba(255,255,255,.08);border-radius:12px;background:rgba(255,255,255,.025)}.ai-usage-stat strong{display:block;font-size:1.35rem}.ai-usage-stat span{display:block;margin-top:4px;color:#8c847d;font-size:.72rem}.ai-usage-table-wrap{overflow:auto}.ai-usage-table{width:100%;min-width:1050px;border-collapse:collapse}.ai-usage-table th,.ai-usage-table td{padding:10px 9px;border-bottom:1px solid rgba(255,255,255,.07);text-align:left;vertical-align:top;font-size:.72rem}.ai-usage-table th{color:#817a74;font-size:.63rem;text-transform:uppercase;letter-spacing:.06em}.ai-usage-table td small{display:block;margin-top:2px;color:#756e68}.ai-usage-note{line-height:1.6}.ai-usage-actions{display:flex;gap:8px;flex-wrap:wrap}.ai-source{display:inline-flex;padding:4px 7px;border-radius:999px;border:1px solid rgba(255,255,255,.09)}@media(max-width:800px){.ai-usage-stats{grid-template-columns:1fr 1fr}}@media(max-width:480px){.ai-usage-stats{grid-template-columns:1fr}}
</style>
<div class="panel"><div style="display:flex;justify-content:space-between;gap:18px;align-items:flex-start;flex-wrap:wrap"><div><span class="status">Transparency + Accounting</span><h2>AI Data Usage</h2><p class="muted ai-usage-note">Two ledgers answer different questions: execution accounting records where AI ran, model/token usage and VP3 cloud charges; the transparency ledger records which authorized data entered AI context. Neither duplicates prompts or response bodies.</p></div><div class="ai-usage-actions"><a class="btn" href="<?= e(url('/admin/ai-usage-export-v032.php')) ?>">Export Compute CSV</a><a class="btn" href="<?= e(url('/admin/ai.php')) ?>">AI Settings</a></div></div></div>

<section class="su-panel su-admin" id="specialist-usage" aria-labelledby="specialistUsageTitle">
  <h2 id="specialistUsageTitle">Specialist usage</h2>
  <form method="get" action="#specialist-usage" class="su-admin-account">
    <label>Account<select name="user" required><option value="">Choose an account</option><?php foreach($usageAccounts as $row):?><option value="<?=(int)$row['id']?>" <?=$usageSubject===(int)$row['id']?'selected':''?>><?=e((string)$row['display_name'].' · '.(string)$row['email'])?></option><?php endforeach;?></select></label>
    <button type="submit">View usage</button>
  </form>
  <div id="specialistUsageAdminReport"><?php if($usageSubject===0):?><p class="su-note">Choose an account to view recorded specialist usage and provider cost estimates.</p><?php endif;?></div>
</section>
<?php if($storageError):?><div class="notice error" role="alert"><?=e($storageError)?></div><?php endif;?>
<?php if($compute!==null):?>
<div class="ai-usage-stats"><article class="ai-usage-stat"><strong><?= number_format((int)$compute['requests']) ?></strong><span>AI executions</span></article><article class="ai-usage-stat"><strong><?= number_format((int)$compute['tokens']) ?></strong><span>Model tokens</span></article><article class="ai-usage-stat"><strong><?= number_format((int)$compute['cloud_tokens']) ?></strong><span>VP3 tokens charged</span></article><article class="ai-usage-stat"><strong><?= e(ai_usage_accounting_v032_format_aggregate_cost((int)$compute['estimated_cost_micros'],(int)$compute['unknown_cost_requests'])) ?></strong><span>Configured-rate provider estimate</span></article></div>

<div class="panel"><h2>Execution Mix</h2><p class="muted ai-usage-note">HomeServer-local, VP3 retrieval and VP3 tools carry $0 VP3 cloud cost. Connected-provider and VP3 cloud cost estimates appear only when a provider/model rate is configured.</p><div class="ai-usage-table-wrap"><table class="ai-usage-table"><thead><tr><th>Execution source</th><th>Requests</th><th>Model tokens</th><th>VP3 tokens charged</th><th>Estimated provider cost</th></tr></thead><tbody><?php foreach($compute['by_source'] as $row):$src=(string)$row['source'];?><tr><td><span class="ai-source"><?= e($sourceLabels[$src]??$src) ?></span></td><td><?= number_format((int)$row['requests']) ?></td><td><?= number_format((int)$row['total_tokens']) ?></td><td><?= number_format((int)$row['cloud_tokens']) ?></td><td><?= e(ai_usage_accounting_v032_format_aggregate_cost((int)$row['estimated_cost_micros'],(int)($row['unknown_cost_requests']??0))) ?></td></tr><?php endforeach;?><?php if(!$compute['by_source']):?><tr><td colspan="5">No AI executions have been recorded yet.</td></tr><?php endif;?></tbody></table></div></div>

<div class="panel"><h2>Recent AI Executions</h2><p class="muted">Newest 200 executions and provider attempts with user, Agent and chat linkage.</p><div class="ai-usage-table-wrap"><table class="ai-usage-table"><thead><tr><th>When</th><th>User</th><th>Agent / chat</th><th>Execution</th><th>Provider / model</th><th>Tokens</th><th>VP3 charged</th><th>Cost / route</th></tr></thead><tbody><?php foreach($compute['recent'] as $row):$src=(string)$row['source'];?><tr><td><?= e((string)$row['created_at']) ?></td><td><strong><?= e((string)$row['user_name']) ?></strong><small><?= e((string)$row['user_email']) ?></small></td><td><?= e((string)($row['agent_name']?:'System Agent')) ?><small><?= (int)($row['conversation_id']??0)>0?'Chat #'.(int)$row['conversation_id']:'—' ?></small></td><td><span class="ai-source"><?= e($sourceLabels[$src]??$src) ?></span><?php if($serviceLabel=ai_usage_accounting_v032_service_label($row)):?><small><?= e($serviceLabel) ?></small><?php endif;?></td><td><?= e(trim((string)$row['provider'].' / '.(string)$row['model'],' /')) ?: '—' ?></td><td><?= e(ai_usage_accounting_v032_token_label($row)) ?><?php if(isset($row['usage_units'])):?><small><?= number_format((int)$row['usage_units']) ?> <?= e((string)$row['usage_unit']) ?></small><?php endif;?></td><td><?= number_format((int)$row['cloud_tokens_charged']) ?></td><td><?= e(ai_usage_accounting_v032_format_cost($row['estimated_cost_micros']===null?null:(int)$row['estimated_cost_micros'])) ?><small><?= !empty($row['fallback_used'])?'fallback · ':'' ?><?= e((string)$row['failure_class']) ?><?= (int)$row['latency_ms']>0?' · '.number_format((int)$row['latency_ms']).' ms':'' ?></small></td></tr><?php endforeach;?><?php if(!$compute['recent']):?><tr><td colspan="8">No AI executions have been recorded yet.</td></tr><?php endif;?></tbody></table></div></div>

<?php endif;?>
<?php if($usage!==null):?>
<div class="ai-usage-stats"><article class="ai-usage-stat"><strong><?= number_format((int)$usage['total']) ?></strong><span>Total data retrievals</span></article><article class="ai-usage-stat"><strong><?= number_format((int)$usage['shared_total']) ?></strong><span>Cross-user/network uses</span></article><article class="ai-usage-stat"><strong><?= number_format((int)$usage['last_30_days']) ?></strong><span>Retrievals in last 30 days</span></article><article class="ai-usage-stat"><strong><?= number_format((int)($indexStats['active']??0)) ?></strong><span>Active shared knowledge pointers</span></article></div>

<div class="panel"><h2>Recent Data Retrievals</h2><p class="muted">Newest 200 authorized retrieval events. Revoking sharing prevents future cross-user retrieval even if an older ledger record remains for accountability.</p><div class="ai-usage-table-wrap"><table class="ai-usage-table"><thead><tr><th>When</th><th>Data owner</th><th>Requester</th><th>Agent</th><th>Resource</th><th>Access</th><th>Source</th></tr></thead><tbody><?php foreach($usage['recent'] as $row): ?><tr><td><?= e((string)$row['created_at']) ?></td><td><strong><?= e((string)$row['owner_name']) ?></strong><small><?= e((string)$row['owner_email']) ?></small></td><td><?php if((int)($row['requester_user_id']??0)>0): ?><strong><?= e((string)($row['requester_name']?:'User #'.$row['requester_user_id'])) ?></strong><small><?= e((string)$row['requester_email']) ?></small><?php else: ?><span>System / anonymous</span><?php endif; ?></td><td><strong><?= e((string)$row['agent_name_snapshot']) ?></strong><small><?= e((string)$row['agent_kind']) ?><?= (int)($row['agent_id']??0)>0?' · #'.(int)$row['agent_id']:'' ?></small></td><td><strong><?= e((string)$row['resource_title_snapshot']) ?></strong><small><?= e((string)$row['resource_label']) ?> · <?= e((string)$row['resource_id']) ?></small></td><td><?= e((string)$row['access_class']) ?></td><td><code><?= e((string)$row['source_key']) ?></code></td></tr><?php endforeach; ?><?php if(!$usage['recent']): ?><tr><td colspan="7">No AI data retrievals have been logged yet.</td></tr><?php endif; ?></tbody></table></div></div>

<div class="panel"><h2>Shared Knowledge Index</h2><p class="muted ai-usage-note"><?= number_format((int)($indexStats['active']??0)) ?> active pointer<?= (int)($indexStats['active']??0)===1?'':'s' ?> from <?= number_format((int)($indexStats['owners']??0)) ?> owner<?= (int)($indexStats['owners']??0)===1?'':'s' ?>. The index stores ownership, knowledge ID, title/search tags, permission snapshot, content hash and future embedding reference—not the original knowledge body or chunks.</p></div>
<?php endif;?>
<?php if($usageSubject>0):?>
<script>window.VP3_SPECIALIST_USAGE_ADMIN=<?=json_encode(['endpoint'=>url('/api/specialist-usage-v1.php'),'view'=>'admin','subjectId'=>$usageSubject,
    'ownerBinding'=>vp3_specialist_management_http_binding_v1($usageActor,session_id(),csrf_token())],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES)?>;</script>
<script src="<?=e(url('/specialist-usage-v1.js?v='.$specialistUsageBuild))?>"></script>
<?php endif;?>
<?php require __DIR__ . '/_footer.php'; ?>
