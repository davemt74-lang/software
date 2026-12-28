<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/ob1-management-history-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-catalog-v1.php';

$check=static function(bool $pass,string $label):void{
    if(!$pass)throw new RuntimeException($label);
    echo 'PASS '.$label.PHP_EOL;
};
$key=static fn(string $id)=>substr(hash('sha256',$id),0,24);
$now=1750100000;
$epochs=array_map($key,['ob1'=>'ob1']+array_column(vp3_specialist_catalog_v1(),'id','id'));
$state=['at'=>$now,'epochs'=>$epochs,'reviews'=>[],'partial'=>false];
foreach($epochs as $role=>$epoch)$state['reviews'][$role]=[
    'role'=>$role,'at'=>$now,'peer'=>null,'summary'=>'Current facts reviewed.','ids'=>[$key('evidence')],'token'=>'API SECRET'];
$make=static fn(string $name,string $action,array $extra=[])=>$extra+[
    'id'=>$key($name),'role'=>'gmail','code'=>'stalled','action'=>$action,'peer'=>null,'target'=>$key('task'),
    'at'=>$now-100,'until'=>$now+100,'status'=>'active','source'=>$key('revision'),'ids'=>['API SECRET'],
    'run'=>101,'handle'=>$key('approval'),'raw'=>'API SECRET','contributors'=>['gmail']];
$event=static fn(string $name,string $kind,string $status,int $delay,array $extra=[])=>$extra+[
    'id'=>$key($name),'at'=>$now-100+$delay,'kind'=>$kind,'role'=>'gmail','status'=>$status];
$summary=static fn(array $s)=>vp3_mgmt_report_v1($s,$now-3600,$now);
$r=$summary([]);
$check($r['partial']&&$r['stats']['cost_saved_micros']===null&&$r['stats']['median_seconds']===null,'Empty and missing cost evidence is unmeasured');
$entry=$make('fix','recover');
$one=vp3_mgmt_record_v1($state,$entry);
$check(vp3_mgmt_record_v1($one,['role'=>'tasks']+$entry)===$one&&count($one['records'])===1,'Intervention append is idempotent');
$assignment=['parent'=>$key('task'),'run'=>101];
$noise=[
    $event('wrong','outcome','draft',1,['parent'=>$key('other'),'run'=>101]),
    $event('wrong-role','outcome','draft',2,['role'=>'tasks']+$assignment),
    $event('wrong-run','outcome','draft',3,['run'=>102]+$assignment),
    $event('wrong-source','outcome','draft',4,['source'=>$key('changed')]+$assignment),
    $event('prior','outcome','draft',0,$assignment),
    $event('future','outcome','draft',120,$assignment),
    $event('task','assignment','completed',10),
    $event('attempt','review','queued',10,$assignment),
    $event('other','assignment','failed',10),
];
$pending=vp3_mgmt_reconcile_v1($one,$noise,$now,true);
$check($summary($pending)['stats']['active']===1&&!$pending['learning'],'Prior, unrelated, pending and unverified evidence cannot settle work');
$expired=vp3_mgmt_reconcile_v1($pending,[],$now+110,false);
$check($expired['records'][$entry['id']]['status']==='expired'&&!$expired['learning'],'A missing result never counts as failure or success');
$failed=vp3_mgmt_reconcile_v1($one,[$event('task','assignment','failed',70,['run'=>101])],$now,true);
$check($summary($failed)['stats']['failed']===1&&$failed['learning'][0]['score']===33,'Failed assignment has a linked negative signal');
$success=$event('out','outcome','draft',20,['contributors'=>['research']]+$assignment);
$done=vp3_mgmt_reconcile_v1($one,[$success,$success],$now,true);
$check($summary($done)['stats']['recovered']===1&&$summary($done)['stats']['median_seconds']===20
    &&vp3_mgmt_reconcile_v1($done,[$success],$now,true)===$done,'Exact assignment recovered once across duplicate receipts and polls');
$two=vp3_mgmt_record_v1($one,$make('inspect','inspect'));
$dupe=$summary(vp3_mgmt_reconcile_v1($two,[$success],$now,true));
$check($dupe['stats']['verified']===1&&$dupe['stats']['active']===1,'A single outcome cannot resolve two interventions');

$offer=vp3_mgmt_record_v1($state,$make('assign','assign',['role'=>'media','target'=>$key('opportunity')]));
$revision=['role'=>'media','source'=>$key('revision')];
$tooEarly=$event('existing','assignment','completed',1,['start'=>$now-500]+$revision);
$future=$event('new','assignment','queued',60,['start'=>$now-41]+$revision);
$a=$summary(vp3_mgmt_reconcile_v1($offer,[$tooEarly,$event('bad','assignment','paused',30,$revision)],$now,true));
$b=$summary(vp3_mgmt_reconcile_v1($offer,[$tooEarly,$future],$now,true));
$check(!$a['stats']['verified']&&$b['stats']['assigned']===1&&$b['stats']['median_seconds']===59
    &&$b['timeline'][0]['proof']===[$key('new')],'An actual follow-up starts later on the same revision, distinct from a completed job');
$consult=vp3_mgmt_record_v1($state,$make('ask','consult',['peer'=>'tasks','link'=>$key('request')]));
$who=['from'=>'gmail','role'=>'tasks','link'=>$key('request')];
$nothing=[$event('request','handoff','changed',60,$who),$event('noop','comparison','changed',61,['original'=>'hold','next'=>'hold']+$who),
    $event('wrong-request','comparison','qualified',62,['link'=>$key('unrelated')]+$who)];
$peer=$event('qualified','comparison','qualified',80,$who);
$check(!$summary(vp3_mgmt_reconcile_v1($consult,$nothing,$now,true))['stats']['verified'],'A read or unchanged recommendation never claims a peer effect');
$confirmed=vp3_mgmt_reconcile_v1($consult,[...$nothing,$peer],$now,true);
$r=$summary($confirmed);
$attached=array_values(array_filter($r['learning'],static fn($e)=>$e['action']==='consult'));
$check($r['stats']['collaborations']===1&&$attached[0]['successes']===1&&$attached[0]['score']===67,
    'A validated comparison of this exact request confirms specialist collaboration');

$state2=vp3_mgmt_record_v1($one,$make('hold','observe',['status'=>'held']));
$state2=vp3_mgmt_record_v1($state2,$make('limit','limit_retry'));
$state2=vp3_mgmt_record_v1($state2,$make('cycle','break_cycle',['peer'=>'tasks']));
$p=$event('denied','prevented','',40,['link'=>$key('cycle')]);
$state2['prevented']=[$p,$p,['id'=>$key('foreign'),'role'=>'profile']+$p,['id'=>$key('late'),'at'=>$now+101]+$p];
$report=$summary(vp3_mgmt_reconcile_v1($state2,[$success],$now,true));
$check($report['stats']['interventions']===3&&$report['stats']['held']===1&&$report['stats']['verified']===2
    &&$report['stats']['median_seconds']===30&&$report['stats']['prevented']===1&&$report['stats']['cost_saved_micros']===null,
    'Only measured duplicate vetoes counted, guards and held proposals do not claim savings');
$check(count($report['reviews'])===29&&!str_contains(json_encode($report),'API SECRET')
    &&!str_contains(json_encode($report),$key('approval'))&&!str_contains(json_encode($report),$key('revision')),
    'All 29 role reports omit approval keys, private source identity and unexpected contents');

$decision=$event('judgment','decision','private',50,$assignment);
$feedback=$event('vote','feedback','unhelpful',80,['parent'=>$decision['id']]);
$latest=vp3_mgmt_reconcile_v1($done,[$success,$decision,$feedback],$now,true);
$check(count($latest['learning'])===2&&array_column($latest['learning'],'score')===[33,33]&&$summary($latest)['stats']['verified']===1,
    'Exact negative feedback affects pairing preferences while retaining the verified fact of completion');
$recheck=vp3_mgmt_reconcile_v1($latest,[$success,$decision],$now,true);
$check(array_column($recheck['learning'],'score')===[67,67],'Withdrawn feedback stops affecting recommendations on the next pass');
$revoke=['research'=>$key('revoked')]+$epochs;
$restricted=vp3_mgmt_filter_v1($latest,$revoke);
$check(!$restricted['records']&&!$restricted['learning']&&!$restricted['reviews']&&vp3_mgmt_filter_v1($done,[])===[],
    'Revoked contributor or OB1 authority invalidates dependent history and preferences');
$b=vp3_mgmt_report_v1($done,$now-50,$now);
$c=vp3_mgmt_report_v1($pending,$now-50,$now);
$check(!$b['timeline']&&!$b['stats']['interventions']&&$c['timeline'][0]['backlog'],'In-window actions and unresolved carry-over are distinguished');
$cap=$pending;
for($i=0;$i<260;$i++)$cap=vp3_mgmt_record_v1($cap,$make('held'.$i,'observe',['status'=>'held']));
$check(count($cap['records'])===VP3_MGMT_HISTORY_LIMIT_V1&&isset($cap['records'][$key('fix')])&&$summary($cap)['partial'],
    'History bounds protect pending requests and reveal truncation');
$check(!vp3_mgmt_reconcile_v1($cap,[],$now+31*86400,true)['records'],'Records age out after the retention period');

$wrong=$event('request','handoff','changed',35,['source'=>$key('other-revision')]+$who);
$proof=$event('comparison','comparison','qualified',90,$who);
$check(!$summary(vp3_mgmt_reconcile_v1($consult,[$wrong,$proof],$now,true))['stats']['verified'],
    'A comparison cannot acknowledge a request for an unrelated source revision');
$bad=$event('new','assignment','queued',65,['role'=>'media','parent'=>$key('opportunity'),'source'=>$key('changed')]);
$check(!$summary(vp3_mgmt_reconcile_v1($offer,[$bad],$now,true))['stats']['assigned'],
    'Changed revisions cannot receive follow-up credit using only the old opportunity link');
$invalid=vp3_mgmt_filter_v1($confirmed,array_diff_key($epochs,['tasks'=>true]));
$check($summary($invalid)['partial']&&!$invalid['records']&&!$invalid['learning'],
    'Changing a peer grant removes decisions, scores and stale recommendations');
$off=vp3_mgmt_reconcile_v1($one,[['contributors'=>['removed']]+$success],$now,true);
$check(!$summary($off)['stats']['verified']&&!$off['learning'],'A result from an unauthorized contributor earns no credit');
$held=vp3_mgmt_record_v1($state,$make('hold','observe',['status'=>'held']));
$check(vp3_mgmt_filter_v1($held,$epochs)['records']===$held['records']&&!vp3_mgmt_report_v1($held,0,$now)['partial'],
    'Rechecking the same grant scope preserves the authorized history');
