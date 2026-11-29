<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/profile-analytics-period-v1.php';
require_once dirname(__DIR__).'/includes/agent-profile-analytics-summary-v1.php';

$checks=0;
function pry_ok(bool $ok,string $label): void{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
function pry_row(int $mid,int $cid,int $saved,array $changes=[]): array{return array_replace([
    'contract'=>'vp3.profile-reply-evidence.v1','message_id'=>$mid,'conversation_id'=>$cid,'available'=>true,'saved_at_ms'=>$saved,
    'channel'=>null,'notification_status'=>'none','queued_at_ms'=>null,'sent_at_ms'=>null,'failed_at_ms'=>null,
    'viewed_at_ms'=>null,'replied_at_ms'=>null,'visitor_reply_message_id'=>null],$changes);}
function pry_metric(array $data,string $key,string $side='current'): array{foreach($data['activity']['metrics'] as $metric)if($metric['key']===$key)return $metric[$side];throw new RuntimeException('Missing reply metric.');}
function pry_read(array $rows,array $extra=[]): array{return vp3_profile_reply_analytics_rows_v1(array_replace([
    'contract'=>'vp3.profile-reply-evidence.v1','ready'=>true,'items'=>$rows,'truncated'=>false],$extra),$GLOBALS['window'],$GLOBALS['observed']);}

$from=(new DateTimeImmutable('2026-11-17T00:00:00Z'))->getTimestamp()*1000;$to=$from+86400000;$observed=$to+43200000;
$window=['from_utc_ms'=>$from,'to_utc_ms'=>$to,'previous'=>['from_utc_ms'=>$from-86400000,'to_utc_ms'=>$from]];
$rows=[
    pry_row(100,1,$from-10000,['channel'=>'email','notification_status'=>'sent','queued_at_ms'=>$from+1000,'sent_at_ms'=>$from+2000,'viewed_at_ms'=>$from+30000,'replied_at_ms'=>$from+90000,'visitor_reply_message_id'=>450]),
    pry_row(200,2,$from,['channel'=>'email','notification_status'=>'failed','queued_at_ms'=>$from+1000,'failed_at_ms'=>$from+10000]),
    pry_row(300,3,$from+10000,['channel'=>'account','notification_status'=>'sent','sent_at_ms'=>$from+15000,'viewed_at_ms'=>$to+1000]),
    pry_row(400,1,$from+20000,['viewed_at_ms'=>$from+70000,'replied_at_ms'=>$from+90000,'visitor_reply_message_id'=>450]),
    pry_row(500,4,$from-86400001,['viewed_at_ms'=>$from+80000]),
    pry_row(600,5,$from+30000,['channel'=>'email','notification_status'=>'uncertain','queued_at_ms'=>$from+31000]),
    pry_row(700,6,$to),pry_row(800,7,$from-5000),
    pry_row(900,8,$from+40000,['replied_at_ms'=>$from+100000,'visitor_reply_message_id'=>901]),
];
$report=pry_read($rows);
foreach(['reply_messages_saved'=>5,'reply_notifications_queued'=>3,'reply_notifications_sent'=>2,'reply_notifications_failed'=>1,
    'reply_messages_viewed'=>3,'reply_messages_unviewed_at_period_end'=>4,'median_reply_view_seconds'=>50.0,'resumed_conversations'=>2] as $key=>$expected)
    pry_ok(pry_metric($report,$key)['value']==$expected,'event-period metric '.$key.' uses its own verified clock');
pry_ok(pry_metric($report,'reply_messages_saved','previous')['value']===2&&pry_metric($report,'reply_messages_unviewed_at_period_end','previous')['value']===2,'previous saved replies retain their period while their later outcomes count in the next period');
pry_ok($report['activity']['current']['view_sample_size']===3&&count($report['activity']['current']['resumed'])===2,'viewing samples exclude unseen replies and resumed conversations deduplicate several answers followed by one visitor message');
pry_ok($report['activity']['current']['resumed'][1]['message_id']===400&&$report['activity']['current']['resumed'][1]['visitor_reply_message_id']===450,'resumed source links select the exact latest owner reply and committed later visitor message');
pry_ok($report['backlog']['unviewed_count']===5&&$report['backlog']['failed_count']===1,'live no-view and failed counts are independent of the completed periods');
pry_ok(in_array(900,array_column($report['backlog']['oldest_unviewed'],'message_id'),true),'a visitor reply does not fabricate a viewed acknowledgement');
pry_ok(!in_array(300,array_column($report['backlog']['oldest_unviewed'],'message_id'),true),'a view after the fixed cutoff leaves the historical no-view measure but clears the live backlog');
pry_ok(count($report['backlog']['failed'])===1&&$report['backlog']['failed'][0]['message_id']===200,'an uncertain sending outcome never becomes a failed notification');
$late=$rows;$late[1]['viewed_at_ms']=$to+2000;$late[1]['replied_at_ms']=$to+3000;$late[1]['visitor_reply_message_id']=210;
$later=pry_read($late);
pry_ok($later['activity']===$report['activity']&&$later['evidence']===$report['evidence']&&$later['backlog']!==$report['backlog'],'late viewing and return update current evidence without rewriting the fixed period');
$modified=$rows;$modified[0]['notification_status']='suppressed';
pry_ok(pry_read($modified)['activity']===$report['activity'],'later current notification state does not rewrite a saved sending or visitor-return event');
$empty=pry_read([]);
pry_ok(pry_metric($empty,'reply_messages_saved')['value']===0&&pry_metric($empty,'median_reply_view_seconds')['value']===null&&pry_metric($empty,'median_reply_view_seconds')['reason']==='no_observations','verified zero activity is distinct from an absent timing sample');
$missing=pry_read([],['ready'=>false]);
pry_ok($missing['activity']['coverage']==='unavailable'&&pry_metric($missing,'reply_messages_saved')['value']===null&&$missing['backlog']['unviewed_count']===null,'missing optional reply storage is unavailable, never zero or unseen');
$unknown=pry_row(1000,9,$from);$unknown=array_replace($unknown,['available'=>false,'saved_at_ms'=>null,'notification_status'=>'unknown']);
$partial=pry_read([...$rows,$unknown]);
pry_ok($partial['activity']['coverage']==='partial'&&pry_metric($partial,'reply_messages_saved')['value']===null&&pry_metric($partial,'reply_messages_saved')['observed_value']===5,'unverifiable immutable proof produces an observed subset, not a complete total');
pry_ok($partial['backlog']['unknown_count']===1&&$partial['backlog']['unviewed_count']===null&&$partial['backlog']['observed_unviewed_count']===5,'a failed proof is unknown and is not fabricated as one more unseen reply');
pry_ok(pry_read([...$rows,$rows[0]])['backlog']['unknown_count']===1&&pry_metric(pry_read([...$rows,$rows[0]]),'reply_notifications_sent')['observed_value']===2,'duplicate reply IDs cannot double count events');
foreach([
    ['message_id'=>0],['conversation_id'=>0],['saved_at_ms'=>null],['notification_status'=>'sent'],['notification_status'=>'failed'],
    ['saved_at_ms'=>(string)$from],['viewed_at_ms'=>$observed+1],['viewed_at_ms'=>$from-1],['replied_at_ms'=>$from+1],
    ['replied_at_ms'=>$from+1,'visitor_reply_message_id'=>900],['channel'=>'sms'],['contract'=>'foreign'],
] as $index=>$change)pry_ok(pry_metric(pry_read([pry_row(900,8,$from,$change)]),'reply_messages_saved')['coverage']==='partial','malformed reply evidence cannot authorize a complete measure '.$index);
$bounded=pry_read($rows,['truncated'=>true]);
pry_ok($bounded['backlog']['source_truncated']&&pry_metric($bounded,'reply_messages_saved')['observed_value']===5,'bounded source inventory exposes partial coverage');
$many=[];for($i=1;$i<=10002;$i++)$many[]=pry_row($i,$i,$from);
$limit=pry_read($many);
pry_ok($limit['backlog']['source_truncated']&&$limit['backlog']['observed_unviewed_count']===10000&&count($limit['backlog']['oldest_unviewed'])===10&&$limit['backlog']['unviewed_truncated'],'aggregate and visible backlog remain bounded with explicit truncation');
$returning=[];for($i=1;$i<=11;$i++)$returning[]=pry_row($i*10,$i,$from,['replied_at_ms'=>$from+1000,'visitor_reply_message_id'=>$i*10+1]);
$returns=pry_read($returning);
pry_ok(pry_metric($returns,'resumed_conversations')['value']===11&&count($returns['activity']['current']['resumed'])===10&&$returns['activity']['current']['resumed_truncated'],'resumed counts retain all verified conversations while source links remain bounded');
pry_ok(!str_contains(json_encode($report,JSON_THROW_ON_ERROR),'email_address')&&!str_contains(json_encode($report['activity'],JSON_THROW_ON_ERROR),'notification_status'),'reports expose no contact data or mutable current-state fields in historical links');
foreach($report['activity']['metrics'] as $metric)pry_ok(vp3_profile_analytics_metric_text_v1($metric)!==null,'specialist summary understands reply metric '.$metric['key']);
echo json_encode(['ok'=>true,'checks'=>$checks],JSON_THROW_ON_ERROR).PHP_EOL;
