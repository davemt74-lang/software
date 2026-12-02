<?php
declare(strict_types=1);
require __DIR__.'/fixtures/agent-development-github-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-webhooks-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-watches-v1.php';
$pdo=pr_fixture_connect();pr_fixture_seed($pdo);$actor=['id'=>1];$checks=0;$now=time();
function wh_check(bool $value,string $message):void{global $checks;if(!$value)throw new RuntimeException($message);$checks++;}
function wh_reject(callable $run,int $status,string $message):void{try{$run();}catch(Vp3DevelopmentGitHubErrorV1 $e){wh_check($e->getCode()===$status,$message.' ('.$e->getCode().')');return;}throw new RuntimeException($message.' was accepted.');}
function wh_uuid():string{$id=bin2hex(random_bytes(16));return substr($id,0,8).'-'.substr($id,8,4).'-'.substr($id,12,4).'-'.substr($id,16,4).'-'.substr($id,20);}
$policy=pr_fixture_github_grant($pdo,$actor);
$policy=vp3_github_policy_save_v1($pdo,$actor,['revision'=>$policy['revision'],'repositories'=>[1357596172],'updates'=>true,'agent_read'=>false,'code_read'=>false],'vp3_dev_pr_http_v1');
$appRevision=vp3_github_app_state_v1()['revision'];$empty=hash('sha256','');$secret=str_repeat('x',40);
wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,'{}',[]),503,'Unconfigured receiver cannot accept unsigned input');
wh_reject(fn()=>vp3_github_webhook_save_v1($pdo,['id'=>3],$secret,$empty,$appRevision),403,'Member cannot configure platform webhook secret');
foreach(['short',str_repeat('x',501),str_repeat('x',39).' ',str_repeat('x',39)."\n"] as $bad)
    wh_reject(fn()=>vp3_github_webhook_save_v1($pdo,$actor,$bad,$empty,$appRevision),422,'Malformed secret is refused');
vp3_github_webhook_save_v1($pdo,$actor,$secret,$empty,$appRevision);
$state=vp3_github_webhook_state_v1($pdo);wh_check($state['ready']&&!$state['storage_ready'],'Secret setup does not install request-time tables');
wh_check(!str_contains(json_encode($state),$secret),'Public webhook state never contains the secret');
wh_check(!str_contains((string)setting('connections_github_webhook_v1'),$secret),'Secret is encrypted at rest');
wh_reject(fn()=>vp3_github_webhook_save_v1($pdo,$actor,str_repeat('y',40),$empty,$appRevision),409,'Stale secret settings cannot replace a newer save');
$raw=json_encode(['installation'=>['id'=>5],'repository'=>['id'=>1357596172],'pull_request'=>['number'=>1008,'title'=>'Private résumé — do not persist'] ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$makeHeaders=static fn(string $body,string $event='pull_request',?string $delivery=null):array=>['signature'=>'sha256='.hash_hmac('sha256',$body,$secret),'event'=>$event,'delivery'=>$delivery??wh_uuid()];
$headers=$makeHeaders($raw);
wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$raw,$headers),503,'Signed webhook reports required Database Upgrade');
vp3_github_webhooks_install_v1($pdo);vp3_github_watches_install_v1($pdo);vp3_github_webhooks_install_v1($pdo);
wh_check(vp3_github_webhook_state_v1($pdo)['storage_ready'],'Migration is idempotent and receiver storage is ready');
$watch=vp3_github_watch_create_v1($pdo,$actor,1357596172,1008,'vp3_dev_pr_http_v1',$now,$policy['revision']);
$pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=? WHERE id=?')->execute([$now+120,$watch['id']]);
$watchRow=static fn()=>vp3_github_watch_row_v1($pdo,1,$watch['id']);
$reads=count($GLOBALS['pr_fixture_reads']??[]);
$result=vp3_github_webhook_receive_v1($pdo,$raw,$headers,$now);
wh_check($result===['accepted'=>true,'duplicate'=>false]&&(int)$watchRow()['next_due_epoch']===$now,'Signed UTF-8 webhook wakes the correct existing watch');
wh_check(count($GLOBALS['pr_fixture_reads']??[])===$reads,'Webhook receiver performs no provider HTTP reads');
$generation=(int)$watchRow()['wake_generation'];
wh_check(vp3_github_webhook_receive_v1($pdo,$raw,$headers,$now)['duplicate'],'Duplicate delivery is acknowledged');
wh_check((int)$watchRow()['wake_generation']===$generation,'Duplicate delivery cannot repeatedly wake or create work');
$stored=json_encode($pdo->query('SELECT * FROM agent_github_webhook_deliveries_v1')->fetchAll());
wh_check(!str_contains($stored,'Private')&&!str_contains($stored,'résumé')&&!str_contains($stored,$secret),'Receipt stores no private payload or secret');
wh_check(count($pdo->query('SELECT id FROM agent_github_watches_v1')->fetchAll())===1,'A webhook never creates an owner watch');
$changed=$raw.' ';wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$changed,$headers),403,'Exact raw-byte signature detects body modification');
$reused=$makeHeaders($changed,'pull_request',$headers['delivery']);wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$changed,$reused),409,'Delivery identity cannot be reused for different signed bytes');
wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$raw,array_replace($headers,['event'=>'status'])),409,'Delivery identity cannot be reused for another event');
foreach(['', 'sha1='.str_repeat('a',40),'sha256='.str_repeat('a',64),str_repeat('a',64)] as $bad)
    wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$raw,array_replace($headers,['signature'=>$bad])),403,'Missing or invalid signature is refused');
wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$raw,array_replace($headers,['delivery'=>'../bad'])),422,'Invalid delivery identity is refused');
$invalid='{broken';wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$invalid,$makeHeaders($invalid)),422,'Signed invalid JSON is refused');
wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,'[]',$makeHeaders('[]')),422,'Signed JSON list is refused');
wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,str_repeat('x',1048577),[]),413,'Oversized body is bounded before authentication');
foreach([['installation'=>['id'=>'5'],'repository'=>['id'=>1357596172],'number'=>1008],['installation'=>['id'=>5],'repository'=>['id'=>1357596172],'number'=>'1008']] as $bad){
    $body=json_encode($bad,JSON_THROW_ON_ERROR);wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$body,$makeHeaders($body)),422,'Signed payload requires exact numeric source identity');
}
$body=json_encode(['zen'=>'fixture ping'],JSON_THROW_ON_ERROR);wh_check(vp3_github_webhook_receive_v1($pdo,$body,$makeHeaders($body,'ping'),$now)['accepted'],'Signed GitHub setup ping is acknowledged without work');
foreach([[6,1357596172],[5,77]] as [$installation,$repository]){
    $body=json_encode(['installation'=>['id'=>$installation],'repository'=>['id'=>$repository]],JSON_THROW_ON_ERROR);
    vp3_github_webhook_receive_v1($pdo,$body,$makeHeaders($body,'check_run'),$now);
    wh_check((int)$watchRow()['wake_generation']===$generation,'Other installation or repository cannot wake this watch');
}
$pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=?,retry_until=? WHERE id=?')->execute([$now+600,$now+600,$watch['id']]);
vp3_github_webhook_receive_v1($pdo,$raw,$makeHeaders($raw),$now);
wh_check((int)$watchRow()['next_due_epoch']===$now+600,'Webhook respects current rate-limit backoff');
$paused=vp3_github_watch_control_v1($pdo,$actor,$watch['id'],$watch['revision'],'pause',$now);
$generation=(int)$watchRow()['wake_generation'];vp3_github_webhook_receive_v1($pdo,$raw,$makeHeaders($raw),$now);
wh_check((int)$watchRow()['wake_generation']===$generation,'Paused watch does not receive wake work');
$newSecret=str_repeat('y',40);vp3_github_webhook_save_v1($pdo,$actor,$newSecret,vp3_github_webhook_state_v1($pdo)['revision'],$appRevision);
wh_reject(fn()=>vp3_github_webhook_receive_v1($pdo,$raw,$makeHeaders($raw)),403,'Secret rotation rejects old signed deliveries');
wh_check(vp3_github_state_v1($pdo,$actor)['revision']===$policy['revision'],'Webhook rotation does not invalidate owner GitHub grants');
$oldConfig=vp3_github_webhook_state_v1($pdo);$oldApp=vp3_github_app_state_v1();
wh_reject(fn()=>vp3_github_app_save_v1($pdo,$actor,['client_id'=>'Iv1.fixture987654321','client_secret'=>str_repeat('z',40),'slug'=>'fixture-replacement','webhook_secret'=>'bad'],$oldApp['revision']),422,'Invalid manifest secret prevents partial App replacement');
wh_check(vp3_github_app_state_v1()['revision']===$oldApp['revision']&&vp3_github_webhook_state_v1($pdo)['revision']===$oldConfig['revision'],'Failed registration preserves App and webhook settings together');
vp3_github_app_save_v1($pdo,$actor,['client_id'=>'Iv1.fixture987654321','client_secret'=>str_repeat('z',40),'slug'=>'fixture-replacement','webhook_secret'=>str_repeat('w',40)],$oldApp['revision']);
wh_check(vp3_github_webhook_state_v1($pdo)['ready'],'Manifest registration stores its generated webhook secret with the App');
$pdo->exec('UPDATE agent_github_webhook_deliveries_v1 SET received_epoch=1');
wh_check(vp3_github_webhook_prune_v1($pdo,$now)>0&&(int)$pdo->query('SELECT COUNT(*) FROM agent_github_webhook_deliveries_v1')->fetchColumn()===0,'Worker prunes expired delivery identities');
echo 'AGENT_GITHUB_WEBHOOKS_V1=PASS ('.$checks.' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
