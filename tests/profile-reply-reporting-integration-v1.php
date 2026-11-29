<?php
declare(strict_types=1);

require_once __DIR__.'/fixtures/profile-specialist-workspace-v1.php';
require_once __DIR__.'/fixtures/profile-analytics-period-data-v1.php';
require_once __DIR__.'/fixtures/profile-reply-reporting-data-v1.php';
require_once dirname(__DIR__).'/includes/agent-profile-analytics-summary-v1.php';

pws_reset();$fixture=profile_analytics_period_fixture_v1(db());$rows=profile_reply_reporting_fixture_v1(db(),$fixture);
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$checks=0;
function pryi_ok(bool $ok,string $label): void{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
function pryi_read():array{return vp3_profile_analytics_period_v1(db(),$GLOBALS['fixture']['scope'],['ref'=>$GLOBALS['fixture']['ref']],$GLOBALS['now']);}
function pryi_metric(array $data,string $key):array{foreach($data['reply_delivery_activity']['metrics'] as $row)if($row['key']===$key)return $row['current'];throw new RuntimeException('Metric missing.');}
$queries=0;db()->beforeSql=static function(string $sql)use(&$queries):void{if(!preg_match('/\A\s*(SELECT|SHOW|PRAGMA|SET TRANSACTION)\b/i',$sql))throw new RuntimeException('Unexpected reporting write');$queries++;};
$baseline=pryi_read();db()->beforeSql=null;
pryi_ok($queries>30&&$baseline['reply_delivery_activity']['coverage']==='complete','actual owner-bound reply reporting is read-only');
foreach(['reply_messages_saved'=>3,'reply_notifications_sent'=>1,'reply_notifications_failed'=>1,'reply_messages_viewed'=>1,
    'reply_messages_unviewed_at_period_end'=>2,'median_reply_view_seconds'=>60,'resumed_conversations'=>1] as $key=>$value)
    pryi_ok(pryi_metric($baseline,$key)['value']==$value,'real reply ledger projection contributes '.$key);
pryi_ok($baseline['backlog']['reply_delivery']['unviewed_count']===2&&$baseline['backlog']['reply_delivery']['failed_count']===1,'real current backlog keeps no-view and failed outcomes distinct');
pryi_ok(vp3_profile_visitor_replies_owner_rows_v1(db(),4)['items']===[],'another owner cannot read the reply evidence inventory');
$viewed=$rows['viewed'];$unseen=$rows['unseen'];
$latest=pws_request('conversation',['public_conversation_id'=>$unseen['cid']])['data'];
pryi_ok(count($latest['messages']['items'])===40&&!in_array($unseen['message_id'],array_column($latest['messages']['items'],'message_id'),true),'latest specialist page stays bounded and does not pretend to include an older answer');
$older=pws_request('conversation',['public_conversation_id'=>$unseen['cid'],'before_message_id'=>$unseen['message_id']+1])['data'];
$answer=array_values(array_filter($older['messages']['items'],static fn(array $row):bool=>$row['message_id']===$unseen['message_id']))[0];
pryi_ok($answer['reply_delivery']['available']&&$answer['reply_delivery']['saved_at_ms']===$rows['base_ms'],'bounded exact older page retains owner reply evidence');
$revision=$latest['conversation']['source_revision'];
db()->prepare('UPDATE profile_visitor_reply_events_v1 SET viewed_at_ms=? WHERE reply_message_id=?')->execute([$now->getTimestamp()*1000,$unseen['message_id']]);
$changed=pryi_read();$thread=pws_request('conversation',['public_conversation_id'=>$unseen['cid']])['data'];
pryi_ok($changed['revision']===$baseline['revision']&&$changed['backlog']['revision']!==$baseline['backlog']['revision'],'a view after the completed cutoff changes only the current evidence revision');
pryi_ok($thread['conversation']['source_revision']===$revision,'a viewed acknowledgement does not invalidate a reviewed owner reply draft');
$source=vp3_profile_analytics_source_item_v1($baseline,7,11);$text=json_encode($source['profile_report'],JSON_THROW_ON_ERROR);
pryi_ok(str_contains($text,'Saved reply events')&&str_contains($source['summary'],'tracked owner replies saved'),'existing specialist reports and Top of Mind carry the committed reply findings');
pryi_ok(!str_contains(json_encode($baseline,JSON_THROW_ON_ERROR),'guest@example.test')&&!str_contains($text,'return_token'),'private contact and return-token data never enter reports');
db()->beginTransaction();
try{
    db()->prepare("UPDATE profile_agent_messages SET message='Changed after commit' WHERE id=?")->execute([$viewed['message_id']]);$changed=pryi_read();
    pryi_ok(pryi_metric($changed,'reply_messages_saved')['coverage']==='partial'&&pryi_metric($changed,'reply_messages_saved')['observed_value']===2,'tampered exact owner reply proof creates partial evidence, not fabricated unseen or sent counts');
}finally{db()->rollBack();}
db()->failSql='FROM profile_visitor_reply_events_v1 WHERE';
try{
    $outage=pryi_read();pryi_ok($outage['reply_delivery_activity']['coverage']==='unavailable'&&pryi_metric($outage,'reply_messages_saved')['value']===null,'optional ledger read failure is unavailable while the rest of the report survives');
    $fallback=pws_request('conversation',['public_conversation_id'=>$viewed['cid']])['data'];
    $message=array_values(array_filter($fallback['messages']['items'],static fn(array $row):bool=>$row['message_id']===$viewed['message_id']))[0];
    pryi_ok(!$message['reply_delivery']['available']&&$message['text']==='The saved owner answer for viewed.','optional evidence outage preserves the canonical owner message');
}finally{db()->failSql='';}
pryi_ok($GLOBALS['vrMail']===[],'reporting and account notification fixture make no provider or email calls');
echo json_encode(['ok'=>true,'checks'=>$checks],JSON_THROW_ON_ERROR).PHP_EOL;
