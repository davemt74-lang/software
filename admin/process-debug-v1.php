<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_permission('admin.access');
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
if(!user_has_role('admin',current_user())||!has_permission('account.access',current_user())||vp3_participant_scope_v1()!==null){
    http_response_code(403);exit;
}
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$rows=Vp3CloudProcessV1::recent();
$bad=static fn($r)=>$r['status']>=400||$r['issue']!=='';
$failed=count(array_filter($rows,$bad));
$slow=count(array_filter($rows,static fn($r)=>$r['ms']>=2000));
$pageTitle='Cloud processes';$adminActive='dashboard';
require __DIR__.'/_header.php';
?>
<style>
.vp3-processes{max-width:1320px;margin:1rem auto;padding:1rem;font:15px/1.5 system-ui;color:#142e47;background:#fff}
.vp3-processes h1{font-size:1.65rem}.vp3-processes p{max-width:82ch}
.vp3-processes form,.vp3-processes .totals{display:flex;flex-wrap:wrap;gap:.75rem;margin:1rem 0;align-items:center}
.vp3-processes :is(input,select,button,.totals span){font:inherit;border:1px solid #ccddea;border-radius:8px;padding:.6rem;background:#f3f8fc;color:#173f66;max-width:100%}
.vp3-processes button{cursor:pointer}.vp3-processes table{border-collapse:collapse;width:100%;font-size:14px;text-align:left}
.vp3-processes :is(th,td){padding:.55rem;border-bottom:1px solid #d5e2ef;overflow-wrap:anywhere}
.vp3-processes tr[data-issue="1"]{color:#8b2215;background:#fff7f4}.vp3-processes td small{display:block;color:#576a80}
@media(max-width:850px){.vp3-processes thead{display:none}.vp3-processes tr:not([hidden]){display:grid;grid-template-columns:1fr 1fr;border:1px solid #c8d8ea;margin:.6rem 0}.vp3-processes td:nth-child(2){grid-column:1/-1;grid-row:1}.vp3-processes td:before{content:attr(data-label);display:block;font-size:11px;color:#486585}}
</style>
<section class="vp3-processes" id="processDebug">
<h1>Cloud processes</h1>
<p>Recent requests and scheduled work across this installation. Times are UTC. The log keeps a limited window of observations from the last 24 hours. A CLI exit alone cannot verify delivery.</p>
<div class="totals"><span><?= count($rows) ?> observed</span><span><?= $failed ?> flagged</span><span><?= $slow ?> took 2s or more</span></div>
<form><input type="search" aria-label="Find a process" placeholder="Route, action or trace"><select aria-label="Show records"><option value="all">All records</option><option value="issue">Flagged</option><option value="slow">2 seconds or more</option><option value="cli">Scheduled work</option></select><button type="submit">Refresh</button><output aria-live="polite"></output></form>
<p>Session shows time to open the PHP session and how long the request kept it open. Overlap identifies the longest measured hold during the wait. Previous trace alone does not prove blocking. Startup includes session time. Total runs to shutdown.</p>
<table><thead><tr><th>UTC</th><th>Process and action</th><th>Result</th><th>Session</th><th>Startup</th><th>Total</th><th>Trace</th></tr></thead><tbody>
<?php foreach($rows as $r): ?>
<tr data-issue="<?= (int)$bad($r) ?>" data-slow="<?= (int)($r['ms']>=2000) ?>" data-cli="<?= (int)($r['method']==='CLI') ?>">
<td data-label="UTC"><?= gmdate('M j H:i:s',$r['at']) ?></td>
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
    for(const [row,text] of rows){
       row.hidden=!text.includes(value)||(scope.value!=='all'&&row.dataset[scope.value]!=='1');
       if(!row.hidden)n++;
    }
    root.querySelector('output').textContent=n+' visible';
 }
 query.oninput=scope.onchange=filter;filter();
})();
</script>
<?php require __DIR__.'/_footer.php'; ?>
