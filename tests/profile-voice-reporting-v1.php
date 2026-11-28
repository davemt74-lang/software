<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/profile-specialist-sources-v1.php';
require_once __DIR__.'/fixtures/profile-analytics-period-data-v1.php';
require_once __DIR__.'/fixtures/profile-voice-reporting-data-v1.php';
require_once __DIR__.'/fixtures/profile-image-analytics-data-v1.php';
require_once dirname(__DIR__).'/includes/profile-analytics-period-v1.php';
require_once dirname(__DIR__).'/includes/profile-specialist-workspace-v1.php';
require_once dirname(__DIR__).'/includes/agent-profile-analytics-summary-v1.php';

pfs_reset();$fixture=profile_analytics_period_fixture_v1(db());$now=new DateTimeImmutable('2026-11-18 12:00:00',new DateTimeZone('UTC'));
$seed=profile_voice_reporting_fixture_v1(db(),$fixture,$now);$checks=0;
function pvr_ok(bool $ok,string $label): void{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
function pvr_read(?DateTimeImmutable $now=null): array{return vp3_profile_analytics_period_v1(db(),$GLOBALS['fixture']['scope'],['ref'=>$GLOBALS['fixture']['ref']],$now??$GLOBALS['now']);}
function pvr_metric(array $value,string $section,string $key,string $side='current'): array{foreach($value[$section]['metrics'] as $row)if($row['key']===$key)return $row[$side];throw new RuntimeException('Missing metric '.$key);}
function pvr_live(array $value,string $key): array{foreach($value['backlog']['owner_response_targets']['metrics'] as $row)if($row['key']===$key)return $row;throw new RuntimeException('Missing live metric.');}
function pvr_case(callable $run): void{$pdo=db();$pdo->beginTransaction();try{$run($pdo);}finally{$pdo->beforeSql=$pdo->afterSql=null;$pdo->failSql='';if($pdo->inTransaction())$pdo->rollBack();}}
function pvr_view(array $request): array{
    $q=db()->prepare('SELECT * FROM profile_agent_conversations WHERE id=?');$q->execute([$request['conversation_id']]);$conversation=$q->fetch(PDO::FETCH_ASSOC);
    $q=db()->prepare("SELECT id message_id,sender_type,message text,created_at FROM profile_agent_messages WHERE conversation_id=? AND sender_type IN ('visitor','agent','owner') ORDER BY id");$q->execute([$request['conversation_id']]);
    return vp3_profile_voice_owner_view_v1(db(),$GLOBALS['fixture']['scope']['user'],$conversation,$q->fetchAll(PDO::FETCH_ASSOC),$GLOBALS['now']->getTimestamp()*1000);
}
$reads=0;db()->beforeSql=static function(string $sql)use(&$reads):void{if(!preg_match('/\A\s*(SELECT|SHOW|PRAGMA|SET TRANSACTION)\b/i',$sql))throw new RuntimeException('Reporting mutated storage.');$reads++;};
$baseline=pvr_read();db()->beforeSql=null;
pvr_ok($reads>30&&count($baseline['metrics'])===21&&count($baseline['response_activity']['metrics'])===10,'new reporting is read-only and preserves the existing 21 and 10 metric contracts');
pvr_ok($baseline['browser_voice_activity']['coverage']==='complete'&&$baseline['response_targets']['coverage']==='complete','exact immutable call events and submission targets have complete coverage');
foreach(['browser_calls_requested'=>3,'browser_calls_connected'=>2,'browser_calls_owner_answered'=>1,'browser_calls_agent_routed'=>1,'browser_calls_voicemail_routed'=>1,
    'browser_calls_terminal'=>3,'browser_calls_completed'=>2,'browser_calls_unsuccessful'=>1,'browser_call_seconds'=>70] as $key=>$n)pvr_ok(pvr_metric($baseline,'browser_voice_activity',$key)['value']===$n,'verified browser measure: '.$key);
pvr_ok(pvr_metric($baseline,'browser_voice_activity','browser_calls_requested','previous')['value']===1,'browser event evidence remains in its own previous period');
foreach(['owner_answers_with_target'=>2,'owner_answers_within_target'=>1,'owner_answers_after_target'=>1,'owner_answers_target_off'=>1,'owner_answers_target_unknown'=>0] as $key=>$n)
    pvr_ok(pvr_metric($baseline,'response_targets',$key)['value']===$n,'frozen reply-cycle measure: '.$key);
pvr_ok(pvr_metric($baseline,'response_targets','owner_answers_within_target','previous')['value']===1,'completed target attainment follows the actual owner reply period');
foreach(['waiting_with_target'=>2,'overdue_now'=>2,'waiting_target_off'=>1,'waiting_target_unknown'=>0,'reminders_scheduled'=>2,'reminders_due'=>2] as $key=>$n)
    pvr_ok(pvr_live($baseline,$key)['value']===$n,'current request measure: '.$key);
pvr_ok(!str_contains(json_encode($baseline,JSON_THROW_ON_ERROR),'PRIVATE_PROVIDER_TWIML')&&!str_contains(json_encode($baseline['browser_voice_activity'],JSON_THROW_ON_ERROR),'audio_url'),'aggregate reports expose no provider payloads or private recording links');
$summary=vp3_profile_analytics_source_item_v1($baseline,7,11);
pvr_ok(str_contains(strtolower($summary['summary']),'browser')&&str_contains(json_encode($summary['profile_report'],JSON_THROW_ON_ERROR),'target'),'the specialist briefing includes separate verified browser and frozen target facts');
pvr_case(static function(PDO $pdo)use($fixture,$now):void{
    profile_image_analytics_fixture_v1($pdo,$fixture,$now);$report=vp3_profile_analytics_source_item_v1(pvr_read(),7,11);$facts=$report['profile_report']['key_findings'];
    pvr_ok(count($facts)===count(array_unique($facts))&&str_contains($facts[1],'completed free image creations')
        &&str_contains(implode(' ',$facts),'Browser phone updates')&&str_contains(implode(' ',$facts),'Frozen response targets'),
        'populated image, owner-response, browser-call and target briefing keeps Images first with distinct facts in the bounded report');
    $at=($fixture['cutoff']-86400+3600)*1000;$question='How can I arrange '.str_repeat('a detailed consultation ',6).'for my family?';
    profile_response_analytics_request_fixture_v1($pdo,$fixture,201,$question,'knowledge_gap',$at);
    profile_response_analytics_request_fixture_v1($pdo,$fixture,202,$question,'knowledge_gap',$at+60000);
    profile_response_analytics_request_fixture_v1($pdo,$fixture,203,'A legacy answered question?','user_responses',$at+120000,'answered',$at+420000);
    profile_response_analytics_request_fixture_v1($pdo,$fixture,204,'A question after service failure?','service_unavailable',$at+180000);
    profile_response_analytics_request_fixture_v1($pdo,$fixture,205,'A question after the allowance limit?','quota_exhausted',$at+240000);
    $mixed=pvr_read();$report=vp3_profile_analytics_source_item_v1($mixed,7,11);$facts=$report['profile_report']['key_findings'];$text=implode(' ',$facts);
    pvr_ok(count($facts)===6&&count($facts)===count(array_unique($facts))&&str_contains($facts[1],'completed free image creations')
        &&str_contains($text,'questions submitted after service failure')&&str_contains($text,'questions submitted after an allowance limit')
        &&str_contains($text,'submitted questions answered by the owner')&&str_contains($text,'seconds median owner response time from first submission')
        &&str_contains($text,'Repeated knowledge-gap wording')&&str_contains($text,'Browser phone updates')&&str_contains($text,'Frozen response targets'),
        'a full six-finding briefing retains Images first, submission reasons, owner answers and timing, recurring questions, browser calls and targets');
    pvr_ok(str_contains($report['summary'],'questions with a verified knowledge gap')&&str_contains($report['summary'],'submitted questions answered by the owner')
        &&str_contains($report['summary'],'questions submitted to the owner')&&str_contains($report['summary'],'Browser phone updates')
        &&str_contains($report['summary'],'Frozen response targets')&&str_contains($report['summary'],'target unknown')
        &&str_contains($facts[5],'Observed partial evidence.')&&str_contains($facts[5],'target unknown'),
        'a legacy unknown target preserves all existing Top of Mind response findings alongside the new partial target evidence');
    pvr_ok(max(array_map('mb_strlen',$facts))<=320&&mb_strlen($report['summary'])<=1200
        &&count(array_filter($facts,static fn(string $fact):bool=>str_ends_with($fact,'.')))===6
        &&str_contains($facts[5],'Selected measures.'),
        'combined call and target highlights select whole metric phrases within the existing fact and summary limits');
});
pvr_case(static function(PDO $pdo)use($baseline,$seed):void{
    $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_remind_at_ms=?,response_followthrough_revision=response_followthrough_revision+1 WHERE id=?')->execute([$GLOBALS['now']->getTimestamp()*1000+3600000,$seed['requests']['waiting']['id']]);
    $pdo->exec('UPDATE profile_agent_response_settings_v1 SET target_seconds=600');$value=pvr_read();
    pvr_ok($value['revision']===$baseline['revision']&&pvr_live($value,'reminders_due')['value']===1,'a custom reminder and current default never move frozen target attainment or its completed-period revision');
});
pvr_case(static function(PDO $pdo)use($seed,$baseline):void{
    $request=$seed['requests']['on_time'];$at=$GLOBALS['now']->getTimestamp()*1000-60000;$mid=$request['receipt_message_id']+5;
    profile_analytics_period_fixture_row_v1($pdo,'profile_agent_messages',['id'=>$mid,'conversation_id'=>$request['conversation_id'],'sender_type'=>'receipt','sender_user_id'=>null,'message'=>'Submitted again.',
        'context_json'=>json_encode(['contract'=>VP3_PROFILE_RESPONSE_V1,'request_id'=>$request['id'],'visitor_message_id'=>$request['visitor_message_id'],'revision'=>3,'reason'=>'knowledge_gap','submitted_at_ms'=>$at,
            'response_target'=>['contract'=>'vp3.profile-response-target.v1','seconds'=>7200,'started_at_ms'=>$at,'due_at_ms'=>$at+7200000]],JSON_THROW_ON_ERROR)]);
    $pdo->prepare("UPDATE profile_agent_owner_requests_v1 SET status='waiting',revision=3,receipt_message_id=?,reply_message_id=NULL,updated_at_ms=?,settled_at_ms=NULL,response_target_seconds=7200,response_wait_started_at_ms=?,response_target_due_at_ms=?,response_remind_at_ms=? WHERE id=?")
        ->execute([$mid,$at,$at,$at+7200000,$at+7200000,$request['id']]);$value=pvr_read();
    pvr_ok($value['response_targets']===$baseline['response_targets'],'reopening creates a new waiting cycle while the old exact owner answer retains its original on-time result');
});
foreach(['missing','wrong_time','duplicate','foreign_receipt','wrong_revision','bad_range','bad_contract'] as $corruption)pvr_case(static function(PDO $pdo)use($seed,$corruption):void{
    $request=$seed['requests']['on_time'];
    if($corruption==='bad_range')profile_voice_reporting_context_v1($pdo,$request['receipt_message_id'],static function(array $context):array{$context['response_target']['seconds']=1;$context['response_target']['due_at_ms']=$context['response_target']['started_at_ms']+1000;return $context;});
    else profile_voice_reporting_context_v1($pdo,$request['reply_message_id'],static function(array $context)use($corruption,$seed):array{
        if($corruption==='missing')unset($context['profile_owner_request_resolution']);
        elseif($corruption==='wrong_time')$context['profile_owner_request_resolution']['answered_at_ms']++;
        elseif($corruption==='duplicate')$context['profile_owner_request_resolution']['requests'][]=$context['profile_owner_request_resolution']['requests'][0];
        elseif($corruption==='foreign_receipt')$context['profile_owner_request_resolution']['requests'][0]['receipt_message_id']=$seed['requests']['late']['receipt_message_id'];
        elseif($corruption==='wrong_revision')$context['profile_owner_request_resolution']['requests'][0]['submission_revision']=99;
        elseif($corruption==='bad_contract')$context['profile_owner_request_resolution']['contract']='other';return $context;
    });$value=pvr_read();
    pvr_ok(pvr_metric($value,'response_targets','owner_answers_target_unknown')['observed_value']===1&&$value['response_targets']['current']['answered_cycles']===3
        &&pvr_metric($value,'response_targets','owner_answers_within_target')['observed_value']===0,'malformed cycle evidence is one verified unknown answer, never two: '.$corruption);
});
pvr_case(static function(PDO $pdo)use($seed):void{
    profile_voice_reporting_context_v1($pdo,$seed['requests']['on_time']['reply_message_id'],static function(array $context):array{$context['profile_owner_request_resolution']['requests'][]=['request_id'=>999999,'receipt_message_id'=>999998,'submission_revision'=>1];return $context;});$value=pvr_read();
    pvr_ok($value['response_targets']['current']['answered_cycles']===3&&pvr_metric($value,'response_targets','owner_answers_target_unknown')['observed_value']===0,'an invented request binding marks incomplete proof without inventing an answered cycle');
});
pvr_case(static function(PDO $pdo)use($seed):void{
    $pdo->prepare('DELETE FROM profile_agent_handoff_operations_pa3 WHERE message_id=?')->execute([$seed['requests']['on_time']['reply_message_id']]);$value=pvr_read();
    pvr_ok(pvr_metric($value,'response_targets','owner_answers_with_target')['observed_value']===1&&pvr_metric($value,'response_targets','owner_answers_target_unknown')['observed_value']===0,'a missing real owner operation is incomplete evidence, not a fabricated unknown answer');
});
pvr_case(static function(PDO $pdo)use($seed):void{
    profile_voice_reporting_context_v1($pdo,$seed['requests']['waiting']['receipt_message_id'],static function(array $context):array{unset($context['response_target']);return $context;});$value=pvr_read();
    pvr_ok(pvr_live($value,'waiting_target_unknown')['observed_value']===1&&pvr_live($value,'waiting_target_off')['observed_value']===1,'legacy missing target evidence stays unknown and is distinct from explicit off');
});
pvr_case(static function(PDO $pdo)use($seed,$baseline):void{
    $request=$seed['requests']['waiting'];profile_voice_reporting_context_v1($pdo,$request['receipt_message_id'],static function(array $context):array{unset($context['response_target']);return $context;});
    $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_target_seconds=NULL,response_target_due_at_ms=NULL,response_wait_started_at_ms=NULL,response_remind_at_ms=?,response_followthrough_revision=2 WHERE id=?')
        ->execute([$GLOBALS['now']->getTimestamp()*1000+600000,$request['id']]);$value=pvr_read();
    pvr_ok(pvr_live($value,'waiting_target_unknown')['observed_value']===1&&pvr_live($value,'reminders_scheduled')['observed_value']===2&&pvr_live($value,'reminders_due')['observed_value']===1
        &&$value['response_targets']===$baseline['response_targets'],'a verified new reminder on a legacy target-unknown request remains visible without inventing historical target evidence');
});
pvr_case(static function(PDO $pdo)use($seed):void{
    $due=$GLOBALS['now']->getTimestamp()*1000;$request=$seed['requests']['waiting'];
    profile_voice_reporting_context_v1($pdo,$request['receipt_message_id'],static function(array $context)use($due):array{$context['response_target']['seconds']=7200;$context['response_target']['due_at_ms']=$due;return $context;});
    $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_target_seconds=7200,response_target_due_at_ms=?,response_remind_at_ms=? WHERE id=?')->execute([$due,$due,$request['id']]);
    pvr_ok(pvr_live(pvr_read(),'overdue_now')['value']===2,'a still-waiting question is due at the exact deadline while an owner reply exactly at deadline is on time');
});
foreach(['legacy','owner_route','wrong_owner','wrong_conversation','wrong_credential','receipt_mismatch'] as $corruption)pvr_case(static function(PDO $pdo)use($seed,$corruption):void{
    $call=$seed['calls']['owner'];
    if($corruption==='legacy')$pdo->prepare('DELETE FROM profile_browser_phone_events_v1 WHERE call_id=?')->execute([$call['public_id']]);
    elseif($corruption==='owner_route')$pdo->prepare("DELETE FROM profile_browser_phone_events_v1 WHERE call_id=? AND event_kind='owner_answered'")->execute([$call['public_id']]);
    elseif($corruption==='wrong_owner')$pdo->prepare("UPDATE profile_browser_phone_events_v1 SET owner_user_id=4 WHERE call_id=? AND event_kind='prepared'")->execute([$call['public_id']]);
    elseif($corruption==='wrong_conversation')$pdo->prepare('UPDATE profile_browser_phone_events_v1 SET conversation_id=? WHERE call_id=?')->execute([$seed['requests']['late']['conversation_id'],$call['public_id']]);
    elseif($corruption==='wrong_credential')$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET credential_hash=? WHERE public_id=?')->execute([str_repeat('0',64),$call['public_id']]);
    else profile_voice_reporting_context_v1($pdo,$call['receipt_message_id'],static function(array $context):array{$context['call_id']=str_repeat('0',32);return $context;});
    $value=pvr_read();$point=pvr_metric($value,'browser_voice_activity','browser_calls_owner_answered');
    pvr_ok(($corruption==='owner_route'?$point['value']===0:$point['coverage']==='partial'&&$point['observed_value']===0),'browser outcomes use exact immutable evidence rather than mutable call status: '.$corruption);
});
pvr_case(static function(PDO $pdo)use($baseline,$seed):void{
    $pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET duration_seconds=80000,owner_answered_ms=? WHERE public_id=?')->execute([$GLOBALS['now']->getTimestamp()*1000,$seed['calls']['agent']['public_id']]);
    pvr_ok(pvr_read()['browser_voice_activity']===$baseline['browser_voice_activity'],'mutable duration and answer fields cannot rewrite immutable browser call measures');
});
$view=pvr_view($seed['requests']['spoken_answer']);
pvr_ok($view['voice_timeline']['coverage']==='complete'&&count($view['voice_timeline']['calls'][0]['turns'])===1&&count(array_filter($view['messages'],static fn(array $message):bool=>isset($message['voice'])))===2,'owner conversation decorates the exact spoken question and saved Agent answer without duplicating messages');
$waitingView=pvr_view($seed['requests']['spoken_waiting']);
pvr_ok($waitingView['voice_timeline']['calls'][0]['turns'][0]['owner_request_id']===$seed['requests']['spoken_waiting']['id'],'submitted spoken question points to its exact native owner request');
foreach(['marker','hash','foreign_answer','handoff'] as $corruption)pvr_case(static function(PDO $pdo)use($seed,$corruption):void{
    $request=$seed['requests']['spoken_answer'];$call=$seed['calls']['agent'];
    if($corruption==='marker')profile_voice_reporting_context_v1($pdo,$request['visitor_message_id'],static function(array $context):array{$context['profile_voice']['call_id']=str_repeat('0',32);return $context;});
    elseif($corruption==='hash')$pdo->prepare('UPDATE profile_agent_messages SET message=? WHERE id=?')->execute(['Changed question',$request['visitor_message_id']]);
    elseif($corruption==='foreign_answer')$pdo->prepare('UPDATE profile_browser_voice_turns_v1 SET answer_message_id=? WHERE call_id=?')->execute([$seed['requests']['on_time']['reply_message_id'],$call['public_id']]);
    else $pdo->prepare('UPDATE profile_browser_voice_turns_v1 SET handoff_turn_id=? WHERE call_id=?')->execute([$seed['requests']['late']['turn_id'],$call['public_id']]);
    $view=pvr_view($request);pvr_ok($view['voice_timeline']['coverage']==='partial'&&$view['voice_timeline']['calls'][0]['turns']===[]&&!array_filter($view['messages'],static fn(array $row):bool=>isset($row['voice'])),'owner voice annotations require exact current native message proof: '.$corruption);
});
pvr_case(static function(PDO $pdo)use($seed):void{
    $sample=$seed['calls']['agent'];$sample['receipt_message_id']=null;$columns=array_keys($sample);$q=$pdo->prepare('INSERT INTO profile_browser_phone_calls_v1('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')');
    for($i=0;$i<10001;$i++){$id=substr(hash('sha256','overflow-'.$i),0,32);$row=$sample;$row['public_id']=$row['client_request_id']=$id;$row['identity']='overflow_'.$id;$row['intent_hash']=hash('sha256',$id);$row['provider_call_sid']='CA'.$id;$q->execute(array_values($row));}
    $point=pvr_metric(pvr_read(),'browser_voice_activity','browser_calls_requested');pvr_ok($point['coverage']==='partial'&&$point['value']===null,'a 10001-call bounded read cannot report complete totals or a complete zero');
});
pvr_case(static function(PDO $pdo):void{$pdo->failSql='FROM profile_browser_phone_events_v1';$value=pvr_read();pvr_ok($value['browser_voice_activity']['coverage']==='unavailable'&&pvr_metric($value,'browser_voice_activity','browser_calls_requested')['value']===null,'browser evidence storage failure is unavailable, not zero');});
pvr_ok(pvr_read()['revision']===$baseline['revision'],'restoring exact stored evidence restores the completed-period revision');
echo 'PROFILE_VOICE_REPORTING_V1=PASS ('.$checks.' checks; '.db()->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
