<?php
declare(strict_types=1);
require __DIR__.'/browser-page-reading-v1.php';
require_once dirname(__DIR__).'/includes/browser-page-auto-v1.php';
$autoStart=$checks;$autoCalls=0;
$grantInput=['site'=>'https://example.test','request_id'=>str_repeat('1',32),'daily_limit'=>2,'interval_seconds'=>120];
$beforeChats=(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();
$g=browser_page_auto_enable_v1($pdo,$owner,$session,$agent,0,$grantInput,$live);$cid=$g['conversation_id'];
cc_check($g['enabled']&&$g['remaining']===2&&$cid===$chat,'Explicit site consent binds one canonical Agent Chat and a bounded daily allowance');
$again=browser_page_auto_enable_v1($pdo,$owner,$session,$agent,0,$grantInput,$live);$adopted=browser_page_auto_enable_v1($pdo,$owner,$session,$agent,$cid,$grantInput,$live);
cc_check($again['generation']===$g['generation']&&$adopted['conversation_id']===$cid&&(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn()===$beforeChats,'Lost enable replies and adoption retries reuse the existing Chat and grant generation');
foreach([['daily_limit'=>0],['daily_limit'=>21],['interval_seconds'=>1],['site'=>'https://other.test/path'],['site'=>'https://person:secret@example.test']] as $bad)cc_reject(fn()=>browser_page_auto_enable_v1($pdo,$owner,$session,$agent,$cid,array_replace($grantInput,$bad),$live),'Invalid consent, bounds or origin cannot enable paid reading');
cc_reject(fn()=>browser_page_auto_enable_v1($pdo,$owner,$session,$agent,15,$grantInput,$live),'An enable retry cannot rebind an approved request to a different Chat');
$autoInput=['grant_id'=>$g['id'],'generation'=>$g['generation'],'request_id'=>str_repeat('2',32),'source'=>$readingInput['source']];$autoInput['source']['text']=$readingText;$autoInput['source']['page']['truncated']=false;
$autoPrepare=fn(array $i)=>browser_page_auto_prepare_v1($pdo,$owner,$session,$agent,$cid,$i,$live);
$autoModel=static function($prompt,$service,$control,$images)use(&$autoCalls,$readingAnswer):array{
    ($control['before_browser_capture_dispatch'])();++$autoCalls;
    cc_check($service['service']==='initiative'&&$service['background']===true&&$service['stage']===BROWSER_PAGE_AUTO_READING_V1&&$control['browser_page_automatic']===true,'Automatic inference uses the real background Initiative service and trusted capture claim');
    return ['ok'=>true,'answer'=>json_encode($readingAnswer,JSON_THROW_ON_ERROR)];
};
$autoAnalyze=static function(array $row,?callable $model=null)use($pdo,$owner,$session,$agent,$cid,&$g,$live,$autoModel):array{
    $ctx=BrowserPageAutomaticDispatchV1::resolve($pdo,$owner,$session,$agent,$cid,$row['id'],$g['id'],$g['generation'],$live);
    return browser_page_analyze_v1($pdo,$owner,$session,$agent,$row['id'],['timezone'=>'America/Phoenix'],$live,$model??$autoModel,$ctx);
};
$a=$autoPrepare($autoInput);$a2=$autoPrepare(array_replace($autoInput,['request_id'=>str_repeat('3',32)]));
cc_check($a2['id']===$a['id']&&$a2['cached'],'Two tabs with identical source share one prepared receipt');
cc_reject(fn()=>browser_page_analyze_v1($pdo,$owner,$session,$agent,$a['id'],['timezone'=>'UTC'],$live,$autoModel),'Automatic receipts cannot bypass their grant through foreground analysis');
cc_reject(fn()=>BrowserPageAutomaticDispatchV1::resolve($pdo,$owner,array_replace($session,['device_id'=>'other-device']),$agent,$cid,$a['id'],$g['id'],$g['generation'],$live),'Another paired browser cannot borrow the automatic grant');
$actionsBefore=(int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn();$r=$autoAnalyze($a);$r2=$autoAnalyze($a);
cc_check($r['state']==='ready'&&$autoCalls===1&&$r2['id']===$r['id'],'An automatic paid answer is saved once and reused');
cc_check((int)$pdo->query('SELECT COUNT(*) FROM user_calendar_events')->fetchColumn()===$actionsBefore,'Suggestions do not automatically create native Calendar actions');
$budget=browser_page_auto_list_v1($pdo,$owner,$session)['grants'][0];cc_check($budget['used_reads']===1&&$budget['remaining']===1,'The dispatch claim increments the website budget exactly once');
$queryOnly=$autoInput;$queryOnly['source']['url']='https://example.test/workshop?rotating=OTHER_PRIVATE_TOKEN';$queryOnly['source']['title']='Inbox (99)';cc_check($autoPrepare($queryOnly)['id']===$a['id'],'Query tokens and title counters never cause a second paid reading');
$changed=$autoInput;$changed['request_id']=str_repeat('4',32);$changed['source']['text'].=' New useful page content.';cc_reject(fn()=>$autoPrepare($changed),'A changed page still obeys the native minimum dispatch interval');
$pdo->prepare('UPDATE browser_page_auto_grants_v1 SET last_dispatch_epoch=0 WHERE id=?')->execute([$g['id']]);$b=$autoPrepare($changed);
$pdo->prepare('UPDATE browser_page_auto_reads_v1 SET expires_epoch=? WHERE capture_id=?')->execute([time()-1,$b['id']]);cc_reject(fn()=>$autoAnalyze($b),'An expired prepared lease cannot later spend allowance');
$changed['request_id']=str_repeat('5',32);$b=$autoPrepare($changed);
$badModel=static function($p,$s,$c,$i)use(&$autoCalls):array{($c['before_browser_capture_dispatch'])();++$autoCalls;return ['ok'=>true,'answer'=>'received invalid paid answer'];};
cc_reject(fn()=>$autoAnalyze($b,$badModel),'An invalid received answer does not become actionable suggestions');$bad=browser_page_status_v1($pdo,$owner,$session,$agent,$b['id'],$live);
cc_check($bad['state']==='failed'&&$bad['received_answer']==='received invalid paid answer','Even a failed automatic paid answer is retained for owner review');
$other=$autoInput;$other['request_id']=str_repeat('6',32);$other['source']['text'].=' Another article.';cc_reject(fn()=>$autoPrepare($other),'Two paid attempts exhaust the exact daily site limit');
$old=$g;browser_page_auto_pause_v1($pdo,$owner,$session,$g['id']);cc_reject(fn()=>$autoPrepare($autoInput),'Pause invalidates the old website generation');
$grantInput['request_id']=str_repeat('7',32);$g=browser_page_auto_enable_v1($pdo,$owner,$session,$agent,$cid,$grantInput,$live);
cc_check($g['used_reads']===2&&$g['remaining']===0&&$g['generation']!==$old['generation'],'Pause and resume do not refill a spent allowance');
$autoInput['generation']=$changed['generation']=$g['generation'];cc_check($autoPrepare($autoInput)['id']===$a['id']&&$autoPrepare($changed)['id']===$b['id']&&$autoCalls===2,'Ready and failed results stay cached across pause/resume even when the budget is exhausted');
cc_reject(fn()=>BrowserPageAutomaticDispatchV1::resolve($pdo,$owner,$session,$agent,$cid,$a['id'],$old['id'],$old['generation'],$live),'Old grant generations cannot dispatch after re-enabling');
$pdo->prepare('UPDATE browser_page_auto_grants_v1 SET day_key=?,last_dispatch_epoch=0 WHERE id=?')->execute(['2020-01-01',$g['id']]);$other['generation']=$g['generation'];$c=$autoPrepare($other);$autoAnalyze($c);
$budget=browser_page_auto_list_v1($pdo,$owner,$session)['grants'][0];cc_check($budget['used_reads']===1&&$budget['remaining']===1,'UTC day rollover resets only the daily count at the next atomic dispatch');
$pdo->prepare('UPDATE browser_page_auto_grants_v1 SET last_dispatch_epoch=0 WHERE id=?')->execute([$g['id']]);$more=$other;$more['request_id']=str_repeat('8',32);$more['source']['text'].=' One more page.';$d=$autoPrepare($more);
$pdo->prepare("UPDATE browser_page_captures_v1 SET state='dispatching',lease_epoch=? WHERE id=?")->execute([time()+180,$c['id']]);cc_reject(fn()=>$autoAnalyze($d),'One in-flight automatic dispatch per paired browser is enforced server-side');
$pdo->prepare("UPDATE browser_page_captures_v1 SET state='ready',lease_epoch=0 WHERE id=?")->execute([$c['id']]);browser_page_auto_cancel_v1($pdo,$owner,$session,$agent,$d['id'],$live);
cc_check(browser_page_status_v1($pdo,$owner,$session,$agent,$d['id'],$live)['state']==='cancelled','Navigation cancellation withdraws only a never-dispatched prepared capture');
cc_reject(fn()=>browser_page_auto_cancel_v1($pdo,$owner,$session,$agent,$page['id'],$live),'Automatic cancellation cannot alter a manual page receipt');
browser_page_auto_pause_v1($pdo,$owner,$session,null);cc_check(!browser_page_auto_list_v1($pdo,$owner,$session)['grants'][0]['enabled'],'Pause all disables every site on this paired browser');
$pdo->beginTransaction();try{browser_page_auto_pause_v1($pdo,$owner,$session,null);throw new RuntimeException('Expected owned transaction rejection');}catch(LogicException){cc_check(true,'Automatic grant mutations reject an ambient transaction');}finally{$pdo->rollBack();}
if($mysql){
    $grantInput['request_id']=str_repeat('9',32);$grantInput['daily_limit']=1;$g=browser_page_auto_enable_v1($pdo,$owner,$session,$agent,$cid,$grantInput,$live);
    $pdo->prepare('UPDATE browser_page_auto_grants_v1 SET used_reads=0,last_dispatch_epoch=0 WHERE id=?')->execute([$g['id']]);
    $race=$autoInput;$race['generation']=$g['generation'];$race['request_id']=str_repeat('a',32);$race['source']['text'].=' Competing automatic tab one.';$ra=$autoPrepare($race);$race['request_id']=str_repeat('b',32);$race['source']['text'].=' Second automatic tab.';$rb=$autoPrepare($race);
    $file=tempnam(sys_get_temp_dir(),'auto-native-race-');unlink($file);$database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();$dsn=preg_replace('/;?dbname=[^;]*/','',(string)getenv('VP3_TEST_MYSQL_DSN')).';dbname='.$database;
    $claim=static function(PDO $db,array $row)use($owner,$session,$agent,$cid,$g,$live):bool{
      $ctx=BrowserPageAutomaticDispatchV1::resolve($db,$owner,$session,$agent,$cid,$row['id'],$g['id'],$g['generation'],$live);
      try{$ctx->claim(static function()use($db,$row):void{$q=$db->prepare("UPDATE browser_page_captures_v1 SET state='dispatching',lease_epoch=? WHERE id=? AND state='prepared'");$q->execute([time()+180,$row['id']]);if($q->rowCount()!==1)throw new DomainException('Already claimed.',409);});return true;}catch(DomainException){return false;}
    };
    $pid=pcntl_fork();if($pid===-1)throw new RuntimeException('Could not fork automatic claim fixture.');
    if($pid===0){try{$db=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:null,getenv('VP3_TEST_MYSQL_PASS')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$GLOBALS['pdo']=$db;file_put_contents($file,json_encode(['claimed'=>$claim($db,$rb)]));}catch(Throwable $e){file_put_contents($file,json_encode(['error'=>get_class($e).': '.$e->getMessage()]));}pcntl_exec('/bin/true');posix_kill(getmypid(),9);}
    $parent=$claim($pdo,$ra);pcntl_waitpid($pid,$wait);$child=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);unlink($file);
    cc_check(!isset($child['error'])&&((int)$parent+(int)$child['claimed'])===1,'Competing native MySQL automatic claims consume exactly one remaining allowance');
    $budget=browser_page_auto_list_v1($pdo,$owner,$session)['grants'][0];cc_check($budget['used_reads']===1&&$budget['remaining']===0,'The winning physical claim and daily budget commit atomically');
}
echo 'BROWSER_PAGE_AUTO=PASS ('.($checks-$autoStart).' checks, '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
