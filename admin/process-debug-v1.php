<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_permission('admin.access');
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
if(!Vp3CloudProcessV1::canView()){
    http_response_code(403);exit;
}
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$rows=Vp3CloudProcessV1::recent();
$bad=static fn($r)=>$r['status']>=400||$r['issue']!=='';
$failed=count(array_filter($rows,$bad));
$slow=count(array_filter($rows,static fn($r)=>$r['ms']>=2000));
// Keep the history query off Chat and the repeating DDD read. Only known
// categories and counts are returned. No replay, lease changes or payloads.
$workflows=null;$causes=[];
try{
    $pdo=db();$now=time();$utc=gmdate('Y-m-d H:i:s',$now);
    $cutoff=gmdate('Y-m-d H:i:s',$now-86400);
    $q=$pdo->prepare("SELECT
        SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END) AS retained,
        SUM(CASE WHEN status='failed' AND updated_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS recent,
        SUM(CASE WHEN status IN ('queued','approved') THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN status='executing' AND lease_expires_at<? THEN 1 ELSE 0 END) AS expired
        FROM agent_workflow_runs WHERE status IN ('failed','queued','approved','executing')");
    $q->execute([$cutoff,$utc,$utc]);
    $workflows=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if(!empty($workflows['recent'])&&schema_metadata_column_exists($pdo,'agent_workflow_runs','last_error_class')){
        $q=$pdo->prepare("SELECT CASE
          WHEN last_error_class IN ('assessment_sources_changed','invalid_job_sources','sources_changed') THEN 'Source changes or validation'
          WHEN last_error_class IN ('lease_expired','worker_timeout') THEN 'Worker or lease timeout'
          WHEN last_error_class IN ('provider_unavailable','provider_error','model_unavailable','authentication_failed','insufficient_credits') THEN 'Provider or credentials'
          WHEN last_error_class IN ('access_changed','permission_denied','permission_changed') THEN 'Access changed'
          ELSE 'Other or unclassified' END AS reason,COUNT(*) AS amount
          FROM agent_workflow_runs WHERE status='failed' AND updated_at BETWEEN ? AND ? GROUP BY 1 ORDER BY 2 DESC");
        $q->execute([$cutoff,$utc]);$causes=$q->fetchAll(PDO::FETCH_ASSOC);
    }
}catch(Throwable){}
$agentWorker=function_exists('agent_worker_health_read_v1')?agent_worker_health_read_v1():[];
$selected=$_GET['trace']??'';
if(!is_string($selected)||!preg_match('/\A[a-f0-9]{16}\z/D',$selected))$selected='';
$adminTitle='Cloud processes';$adminActive='cloud-processes';
require __DIR__.'/_header.php';
?>
<style>
.vp3-processes{max-width:1320px;margin:1rem auto;padding:1rem;font:15px/1.5 system-ui;color:#142e47;background:#fff}
.vp3-processes h1{font-size:1.65rem}.vp3-processes p{max-width:82ch}
.vp3-processes form,.vp3-processes .totals{display:flex;flex-wrap:wrap;gap:.75rem;margin:1rem 0;align-items:center}
.vp3-processes :is(input,select,button,.totals span){font:inherit;border:1px solid #ccddea;border-radius:8px;padding:.6rem;background:#f3f8fc;color:#173f66;max-width:100%}
.vp3-processes button{cursor:pointer}.vp3-processes table{border-collapse:collapse;width:100%;min-width:0;font-size:14px;text-align:left}
.vp3-processes :is(th,td){padding:.55rem;border-bottom:1px solid #d5e2ef;overflow-wrap:anywhere}
.vp3-processes tr[data-issue="1"]{color:#8b2215;background:#fff7f4}.vp3-processes td small{display:block;color:#576a80}
@media(max-width:980px){
  .vp3-processes :is(table,tbody){display:block;width:100%;min-width:0}
  .vp3-processes thead{display:none}
  .vp3-processes tr:not([hidden]){display:grid;grid-template-columns:repeat(2,minmax(0,1fr));border:1px solid #c8d8ea;margin:.6rem 0;border-radius:8px}
  .vp3-processes td:is(:nth-child(2),:nth-child(4),:last-child){grid-column:1/-1}
  .vp3-processes td:nth-child(2){grid-row:1}
  .vp3-processes td:before{content:attr(data-label);display:block;font-size:11px;color:#486585}
  .vp3-processes :is(input,select,button,.totals span){min-width:0;max-width:100%;overflow-wrap:anywhere}
}
</style>
<section class="vp3-processes" id="processDebug">
<h1>Cloud processes</h1>
<h2>Workflow health</h2>
<?php if($workflows!==null): ?>
<div class="totals">
<span><?= (int)$workflows['pending'] ?> queued or approved</span>
<span><?= (int)$workflows['expired'] ?> expired execution <?= (int)$workflows['expired']===1?'lease':'leases' ?></span>
<span><?= (int)$workflows['recent'] ?> failed <?= (int)$workflows['recent']===1?'run':'runs' ?> updated in 24h</span>
<span><?= (int)$workflows['retained'] ?> retained <?= (int)$workflows['retained']===1?'failure':'failures' ?></span>
</div>
<?php if($causes): ?><p>Failed runs updated in the past 24 hours</p><ul>
<?php foreach($causes as $cause): ?><li><?= e($cause['reason']) ?> · <?= (int)$cause['amount'] ?></li><?php endforeach; ?>
</ul><?php endif; ?>
<p>Retained failures include older attempts. They are outside the queue. Review the latest attempt and any expired lease before retrying a job.</p>
<a class="btn" href="<?= e(url('/admin/platform-records.php?kind=jobs&period=all&status=failed&timezone=UTC')) ?>">Review failed runs</a>
<?php else: ?><p>Workflow totals unavailable.</p><?php endif; ?>
<a class="btn" href="<?= e(url('/admin/runtime-status.php')) ?>">Agent worker · <?= e((string)($agentWorker['state']??'unknown')) ?></a>
<h2 id="annotation-health">Annotated and Browser Companion</h2>
<?php if (($_GET['annotated'] ?? '') === '1'): ?>
<?php require __DIR__.'/_annotated-health-v1.php'; ?>
<?php else: ?>
<a class="btn" href="?annotated=1#annotation-health">Check annotation health</a>
<?php endif; ?>
<h2>Requests and scheduled work</h2>
<p>Recent requests and scheduled work across this installation. Times are UTC. The log keeps a limited window of observations from the last 24 hours. A CLI exit alone cannot verify delivery.</p>
<div class="totals"><span><?= count($rows) ?> observed</span><span><?= $failed ?> flagged</span><span><?= $slow ?> took 2s or more</span></div>
<form><input type="search" name="trace" value="<?= e($selected) ?>" aria-label="Find a process" placeholder="Route, action or trace"><select aria-label="Show records"><option value="all">All records</option><option value="issue">Flagged</option><option value="slow">2 seconds or more</option><option value="cli">Scheduled work</option></select><button type="submit">Refresh</button><output aria-live="polite"></output></form>
<p>Session shows the time to open and hold the PHP session. Overlap identifies the longest measured hold during that wait. A previous trace alone cannot prove blocking. Startup includes session time. Details show elapsed time from the start. Total runs to shutdown.</p>
<table><thead><tr><th>UTC</th><th>Process and action</th><th>Result</th><th>Session</th><th>Startup</th><th>Total</th><th>Trace</th></tr></thead><tbody>
<?php foreach($rows as $r): ?>
<tr data-issue="<?= (int)$bad($r) ?>" data-slow="<?= (int)($r['ms']>=2000) ?>" data-cli="<?= (int)($r['method']==='CLI') ?>" data-related="<?= e($r['overlap']['trace']??'') ?>">
<td data-label="UTC"><?= gmdate('M j H:i:s',$r['at']) ?><small><?= e($r['build']) ?></small></td>
<td data-label="Process"><?= e($r['method'].' '.$r['route']) ?><small><?= e($r['action']) ?></small></td>
<td data-label="Result"><?= e(trim(($r['status']?'HTTP '.$r['status']:'CLI').' '.$r['issue'])) ?><small><?= e($r['phase']) ?></small>
<?php if($r['stages']): ?><details><summary>Details</summary><?php foreach($r['stages'] as $stage): ?><small><?= e($stage) ?></small><?php endforeach; ?></details><?php endif; ?></td>
<td data-label="Session"><?= $r['method']==='CLI'?'—':$r['session'].' ms' ?>
<?php if($r['held']!==null): ?><small>Held <?= $r['minimum']?'at least ':'' ?><?= $r['held'] ?> ms</small><?php endif; ?>
<?php if($r['blocker']!==''): ?><small>Overlap · <?= e($r['blocker']) ?></small>
<?php elseif($r['prior']!==''): ?><small>Previous trace · <?= e($r['prior']) ?></small><?php endif; ?></td>
<td data-label="Startup"><?= $r['setup'] ?> ms</td><td data-label="Total"><?= $r['ms'] ?> ms</td>
<td data-label="Trace"><code><?= e($r['trace']) ?></code></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php if(!$rows): ?><p>No observations available. Check that private runtime storage is writable and process recording is enabled.</p><?php endif; ?>
</section>
<script>
(()=>{
 const root=document.getElementById('processDebug'),query=root.querySelector('input'),scope=root.querySelector('select');
 const rows=[...root.querySelectorAll('tbody tr')].map(row=>[row,row.textContent.toLowerCase()]);
 function filter(){
    let n=0;const value=query.value.toLowerCase().trim();
    const related=/^[a-f0-9]{16}$/.test(value)?rows.find(([r])=>r.querySelector('code').textContent===value)?.[0].dataset.related:'';
    for(const [row,text] of rows){
       row.hidden=(!text.includes(value)&&!(related&&text.includes(related)))||(scope.value!=='all'&&row.dataset[scope.value]!=='1');
       if(!row.hidden)n++;
    }
    root.querySelector('output').textContent=n+' visible';
 }
 root.querySelector('form').onsubmit=()=>{
   if(!/^[a-f0-9]{16}$/.test(query.value))query.removeAttribute('name');
 };
 query.oninput=scope.onchange=filter;filter();
})();
</script>
<?php require __DIR__.'/_footer.php'; ?>
