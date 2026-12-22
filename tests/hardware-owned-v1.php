<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/hardware-owned-v1.php';
require_once dirname(__DIR__).'/includes/ddd-connections-v1.php';
function url(string $path):string{return '/test'.$path;}

$checks=0;$participant=null;$enabled=true;$sequence=1;
function setting(string $key,mixed $default=null):mixed{return $key==='vp3_hardware_builds_enabled_v1'?($GLOBALS['enabled']?'1':'0'):$default;}
function has_permission(string $key,array $user,bool $fresh=false):bool{return ($user['allow']??true)&&in_array($key,['account.access','chat.access'],true);}
function vp3_participant_scope_v1():?array{return $GLOBALS['participant'];}
function ho_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;}
function ho_reject(int $code,callable $work,string $label):void{try{$work();}catch(Throwable $error){ho_check($error->getCode()===$code,$label.' ('.get_class($error).': '.$error->getMessage().')');return;}throw new RuntimeException($label.' was allowed');}
function ho_id():string{return 'd1000000-0000-4000-8000-'.str_pad((string)$GLOBALS['sequence']++,12,'0',STR_PAD_LEFT);}
function ho_call(PDO $pdo,array $user,string $action,array $args=[]):array{return vp3_hardware_owned_request_v1($pdo,$user,['owner_id'=>(int)$user['id'],'action'=>$action]+$args);}
function ho_draft():array{return ['name'=>'Purchased audio configuration','configuration'=>['board'=>'lyrat','battery'=>'lipo','speaker'=>true,'lcd'=>false,'camera'=>false,'custom_name'=>'My board','custom_width_mm'=>null,'custom_depth_mm'=>null,'component_records'=>[],'custom_components'=>[]],'service_mode'=>'self_install','custom_sdk_request'=>'','homeserver_required'=>false,'homeserver_notes'=>''];}
function ho_line(string $kind,int $quantity):array{return ['product_id'=>ho_id(),'product_revision'=>7,'sku'=>'FIXTURE-'.$kind,'title'=>'Purchased '.$kind,'kind'=>$kind,'hardware_revision'=>'Purchased revision A','quantity'=>$quantity,'unit_price_cents'=>1999,'line_total_cents'=>1999*$quantity,'image_url'=>'','bom'=>[],
    'details'=>['manufacturer'=>'Original maker','specs'=>[['name'=>'Supply','value'=>'5 V']]],'kit_id'=>$kind==='kit'?'audio-starter-v1':'','purchased_builder_draft'=>$kind==='kit'?ho_draft():null,
    'kit_contents'=>$kind==='kit'?[['product_id'=>ho_id(),'product_revision'=>3,'sku'=>'PART-A','title'=>'Original component','quantity_per_kit'=>2,'quantity_total'=>2*$quantity,'included_with_product_id'=>null,'hardware_revision'=>'Component A']]:[],
    'build'=>null];}
function ho_order(PDO $pdo,int $owner,array $lines,string $status='paid',?string $event='payment_verified',string $kind='purchase'):array
{
    $id=ho_id();foreach($lines as $index=>&$line)$line['order_line_id']=vp3_hardware_store_order_line_id_v2($id,$index);unset($line);
    $snapshot=vp3_hardware_store_json_v1(['items'=>$lines]);$now=time();
    $pdo->prepare("INSERT INTO vp3_hardware_store_orders_v1(id,owner_user_id,kind,revision,request_id,request_sha256,payment_status,fulfillment_status,currency,subtotal_cents,shipping_cents,tax_cents,total_cents,snapshot_json,shipping_json,email,stripe_session_id,stripe_payment_id,hold_expires_at,paid_at,created_at,updated_at) VALUES(?,?,?,1,?,?,?,?, 'usd',1999,0,0,1999,?,'{}','fixture@example.test',?,?,0,?,?,?)")
        ->execute([$id,$owner,$kind,ho_id(),hash('sha256',$snapshot),$status,$status==='paid'?'processing':'awaiting_payment',$snapshot,'cs_fixture_'.$id,$status==='unpaid'?null:'pi_fixture_'.$id,$status==='unpaid'?null:$now,$now,$now]);
    if($event)vp3_hardware_store_event_v1($pdo,$id,0,$event,['test_fixture'=>true]);
    return vp3_hardware_store_order_row_v1($pdo,$id);
}
function ho_setup(array $item,array $changes=[]):array{return array_replace(['name'=>$item['name'],'location'=>$item['location'],'receipt_status'=>$item['setup']['receipt_status'],'installation_status'=>$item['setup']['installation_status'],'notes'=>$item['setup']['notes'],'substitutions'=>$item['setup']['substitutions']],$changes);}

$dsn=getenv('VP3_TEST_MYSQL_DSN');
$pdo=$dsn?new PDO($dsn,getenv('VP3_TEST_MYSQL_USER'),getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]):new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
if($dsn){$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);$database='hardware_owned_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$pdo->exec('DROP DATABASE '.$database));$pdo->exec('USE '.$database);}else $pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL)');$pdo->exec('INSERT INTO users VALUES(1,1),(2,1)');$a=['id'=>1,'is_active'=>1];$b=['id'=>2,'is_active'=>1];
vp3_hardware_builds_install_v1($pdo);vp3_hardware_store_install_v1($pdo);
ho_check(!vp3_hardware_owned_ready_v1($pdo),'Missing owned-hardware schema is detected');
ho_reject(503,fn()=>ho_call($pdo,$a,'list'),'Ordinary list never installs missing tables');
vp3_hardware_owned_install_v1($pdo);vp3_hardware_owned_install_v1($pdo);ho_check(vp3_hardware_owned_ready_v1($pdo),'Repeated additive upgrade installs My hardware');
ho_check(ho_call($pdo,$a,'list')['items']===[],'An empty account does not manufacture hardware');
ho_check(vp3_ddd_hardware_v1($pdo,$a,true)['state']==='None owned','DDD checks an empty registry without registering devices');

$unpaid=ho_order($pdo,1,[ho_line('kit',1)],'unpaid',null);$fakePaid=ho_order($pdo,1,[ho_line('kit',1)],'paid',null);
$late=ho_order($pdo,1,[ho_line('kit',1)],'review_required','late_payment_review');$initialRefund=ho_order($pdo,1,[ho_line('kit',1)],'refunded','payment_refunded');
$quote=ho_order($pdo,1,[ho_line('kit',1)],'paid','payment_verified','quote');
foreach([$unpaid,$fakePaid,$late,$initialRefund,$quote] as $invalid)ho_check(vp3_hardware_owned_register_order_v1($pdo,$invalid['id'])===0,'Unpaid, unverified, late, initially reversed and quote records do not become owned hardware');
$order=ho_order($pdo,1,[ho_line('kit',2),ho_line('accessory',7),ho_line('manufactured',2)]);
ho_check(vp3_ddd_hardware_v1($pdo,$a,true)['state']==='Registering','Verified purchases awaiting registration suppress store offers');
$frozen=$order['snapshot_json'];ho_check(vp3_hardware_owned_register_order_v1($pdo,$order['id'])===5,'Two kits, two manufactured units and seven grouped loose parts create five records');
ho_check(vp3_hardware_owned_register_order_v1($pdo,$order['id'])===0,'Registration retry is idempotent');
$details=vp3_ddd_hardware_v1($pdo,$a,true);
ho_check(count($details['devices'])===5&&$details['products']===[]&&$details['devices'][0]['revision']==='Purchased revision A','DDD shows owned hardware and purchased revisions');
ho_check(!isset(vp3_ddd_hardware_v1($pdo,$a)['devices'][0]['name']),'Report omits private unit names');
ho_check(vp3_ddd_hardware_v1($pdo,$b,true)['devices']===[],'Another account cannot see owned units');
$participant=['owner_user_id'=>1];ho_reject(403,fn()=>vp3_ddd_hardware_v1($pdo,$a,true),'DDD denies participant access');$participant=null;
$items=ho_call($pdo,$a,'list')['items'];ho_check(count($items)===5,'Refresh returns the five records exactly once');
$kits=array_values(array_filter($items,static fn($item)=>$item['purchase']['kind']==='kit'));usort($kits,static fn($x,$y)=>$x['purchase']['unit_ordinal']<=>$y['purchase']['unit_ordinal']);[$first,$second]=$kits;
ho_check($first['id']!==$second['id']&&$first['purchase']['unit_ordinal']===1&&$second['purchase']['unit_ordinal']===2,'Identical purchased kits retain independent unit identities');
ho_check($first['id']===vp3_hardware_owned_instance_id_v1($order['id'],$first['purchase']['order_line_id'],1),'Unit identity is stable for the exact purchase line and ordinal');
$parts=array_values(array_filter($items,static fn($item)=>$item['purchase']['kind']==='accessory'))[0];
ho_check($parts['purchase']['quantity']===7&&$parts['purchase']['unit_ordinal']===0,'Loose components retain purchased quantity without pretending to be seven configured devices');
ho_check(count($first['purchase']['line']['kit_contents'])===1&&$first['purchase']['line']['kit_contents'][0]['quantity_per_kit']===2,'Kit components remain itemized without duplicating loose-stock records');
ho_check($first['commercial']['purchase_verified']&&$first['setup']['receipt_status']==='awaiting_delivery'&&$first['setup']['installation_status']==='not_started','Verified payment does not report receipt or installation');
ho_check($first['build_id']===null&&$first['can_create_build'],'A purchased configuration can create a build without claiming an existing installation');
ho_check(ho_call($pdo,$b,'list')['items']===[],'Another owner cannot list these purchases');
ho_reject(404,fn()=>ho_call($pdo,$b,'get',['id'=>$first['id']]),'Cross-owner hardware lookup is denied');
ho_reject(403,fn()=>vp3_hardware_owned_request_v1($pdo,$a,['owner_id'=>2,'action'=>'list']),'Stale workspace owner ID is rejected');
ho_reject(403,fn()=>vp3_hardware_owned_request_v1($pdo,$a,['action'=>'list']),'Owner page binding is required');
ho_reject(403,fn()=>ho_call($pdo,$a+['allow'=>false],'list'),'Account permissions are enforced');
$participant=['owner_user_id'=>1];ho_reject(403,fn()=>ho_call($pdo,$a,'list'),'Participant access to owner hardware is denied');$participant=null;
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');ho_reject(403,fn()=>ho_call($pdo,$a,'get',['id'=>$first['id']]),'Live account deactivation is enforced');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$enabled=false;ho_reject(403,fn()=>ho_call($pdo,$a,'list'),'Hardware feature disable is enforced');$enabled=true;

$installed=ho_setup($first,['name'=>'Office assistant','location'=>'Office','receipt_status'=>'received','installation_status'=>'installed','notes'=>'Owner bench report <script>literal</script>','substitutions'=>'Replaced cable with a reviewed USB lead.']);
$first=ho_call($pdo,$a,'save',['id'=>$first['id'],'expected_revision'=>1,'draft'=>$installed])['item'];
ho_check($first['revision']===2&&$first['setup']['installation_status']==='installed'&&$first['setup']['source']==='user_report','Installation details are stored as an owner report');
ho_check($first['name']==='Office assistant'&&$first['location']==='Office'&&$first['setup']['substitutions']===$installed['substitutions'],'Name, location and substitutions persist');
ho_check(count($first['timeline'])===2&&$first['timeline'][0]['source']==='user_report'&&$first['timeline'][1]['source']==='purchase_record','Setup and verified-purchase history have explicit sources');
$retry=ho_call($pdo,$a,'save',['id'=>$first['id'],'expected_revision'=>1,'draft'=>$installed])['item'];ho_check($retry['revision']===2&&count($retry['timeline'])===2,'Recovered save response does not duplicate history');
ho_reject(409,fn()=>ho_call($pdo,$a,'save',['id'=>$first['id'],'expected_revision'=>1,'draft'=>array_replace($installed,['name'=>'Stale edit'])]),'A stale editor cannot overwrite a new installation');
ho_reject(404,fn()=>ho_call($pdo,$b,'save',['id'=>$first['id'],'expected_revision'=>2,'draft'=>$installed]),'Cross-owner save is denied');
ho_check(ho_call($pdo,$a,'get',['id'=>$second['id']])['item']['setup']['installation_status']==='not_started','Configuring one kit leaves the second unit independent');
ho_reject(0,fn()=>ho_call($pdo,$a,'save',['id'=>$second['id'],'expected_revision'=>1,'draft'=>ho_setup($second,['installation_status'=>'installed'])]),'Reported installation requires reported receipt');
ho_reject(0,fn()=>ho_call($pdo,$a,'save',['id'=>$first['id'],'expected_revision'=>2,'draft'=>$installed+['verified_version'=>'99']]),'Manual setup cannot forge runtime fields');
ho_reject(0,fn()=>ho_call($pdo,$a,'save',['id'=>$first['id'],'expected_revision'=>2,'draft'=>array_replace($installed,['notes'=>str_repeat('a',2001)])]),'Installation text is bounded');
ho_reject(0,fn()=>ho_call($pdo,$a,'save',['id'=>$first['id'],'expected_revision'=>2,'draft'=>array_replace($installed,['name'=>"bad\0name"])]),'Control characters are rejected');

$firstOpened=ho_call($pdo,$a,'open_build',['id'=>$first['id'],'expected_revision'=>2]);$first=$firstOpened['item'];$firstBuild=$firstOpened['build'];
ho_check($firstBuild['draft']['configuration']===ho_draft()['configuration']&&$firstBuild['draft']['name']==='Office assistant','A unit build is created from the frozen purchase configuration');
ho_check($first['revision']===3&&$first['build_id']===$firstBuild['id'],'Build link is durable and revisioned');
ho_check($firstBuild['binding']['paired']===false&&$firstBuild['sdk']['verified_version']===null,'Creating a build never invents device pairing or firmware verification');
$again=ho_call($pdo,$a,'open_build',['id'=>$first['id'],'expected_revision'=>2]);ho_check($again['build']['id']===$firstBuild['id']&&$again['item']['revision']===3,'Lost open-build response resumes the same saved configuration');
$secondOpened=ho_call($pdo,$a,'open_build',['id'=>$second['id'],'expected_revision'=>1]);$second=$secondOpened['item'];$secondBuild=$secondOpened['build'];
ho_check($firstBuild['id']!==$secondBuild['id'],'Two purchased kits never silently share a mutable build');
$changed=$firstBuild['draft'];$changed['configuration']['speaker']=false;$newBuild=vp3_hardware_save_v1($pdo,$a,$firstBuild['id'],$firstBuild['revision'],$changed);
vp3_hardware_owned_build_updated_v1($pdo,$a,$newBuild);
$first=ho_call($pdo,$a,'get',['id'=>$first['id']])['item'];
ho_check($first['build']['draft']['configuration']['speaker']===false&&$first['purchase']['line']['purchased_builder_draft']['configuration']['speaker']===true,'Actual build changes do not rewrite purchased configuration');
ho_check($first['timeline'][0]['type']==='configuration_reported'&&$first['timeline'][0]['detail']['configuration']['configuration']['speaker']===false,'Linked configuration edits preserve their exact reported revision in installation history');
$historyRevision=$first['revision'];vp3_hardware_owned_build_updated_v1($pdo,$a,$newBuild);
ho_check(ho_call($pdo,$a,'get',['id'=>$first['id']])['item']['revision']===$historyRevision,'Repeated linked-configuration callbacks do not duplicate history');
ho_check(ho_call($pdo,$a,'get',['id'=>$second['id']])['item']['build']['draft']['configuration']['speaker']===true,'Editing one linked configuration preserves the other unit');
$report=['id'=>ho_id(),'operation'=>'install','version'=>'1.2.3','outcome'=>'succeeded','note'=>'Manually reported fixture'];
vp3_hardware_sdk_event_v1($pdo,$a,$firstBuild['id'],$newBuild['revision'],$report);$first=ho_call($pdo,$a,'get',['id'=>$first['id']])['item'];
ho_check($first['build']['sdk']['reported_version']==='1.2.3'&&$first['build']['sdk']['verified_version']===null,'My hardware exposes existing manual SDK history without upgrading its authority');

$legacyLine=ho_line('kit',1);unset($legacyLine['purchased_builder_draft'],$legacyLine['kit_id']);$legacy=ho_order($pdo,1,[$legacyLine]);
ho_call($pdo,$a,'list');$legacyId=vp3_hardware_owned_instance_id_v1($legacy['id'],vp3_hardware_store_order_line_id_v2($legacy['id'],0),1);$legacyItem=ho_call($pdo,$a,'get',['id'=>$legacyId])['item'];
ho_check(!$legacyItem['can_create_build']&&str_contains($legacyItem['build_unavailable_reason'],'reviewed Builder configuration'),'Legacy purchase without frozen configuration requests a reviewed build');
ho_check(vp3_hardware_owned_purchase_draft_v1(['purchased_builder_draft'=>null,'build'=>['draft'=>ho_draft()]])===null,'An explicit review-required snapshot cannot fall back to its attached requested build');
ho_check(vp3_hardware_owned_purchase_draft_v1(['build'=>['draft'=>ho_draft()]])===vp3_hardware_draft_v1(ho_draft()),'A legacy snapshot lacking the purchased draft field retains its frozen attached build');
ho_reject(409,fn()=>ho_call($pdo,$a,'open_build',['id'=>$legacyId,'expected_revision'=>1]),'Legacy configuration is never guessed from the current catalog');
ho_reject(409,fn()=>ho_call($pdo,$a,'link_build',['id'=>$legacyId,'expected_revision'=>1,'build_id'=>$secondBuild['id'],'build_revision'=>$secondBuild['revision']]),'A build linked to another physical unit cannot be reused');
$otherBuild=vp3_hardware_save_v1($pdo,$b,ho_id(),0,ho_draft());ho_reject(404,fn()=>ho_call($pdo,$a,'link_build',['id'=>$legacyId,'expected_revision'=>1,'build_id'=>$otherBuild['id'],'build_revision'=>1]),'Another account build cannot be linked');
$reviewed=vp3_hardware_save_v1($pdo,$a,ho_id(),0,ho_draft());
ho_reject(409,fn()=>ho_call($pdo,$a,'link_build',['id'=>$legacyId,'expected_revision'=>1,'build_id'=>$reviewed['id'],'build_revision'=>0]),'Stale saved-build revision cannot be linked');
$linked=ho_call($pdo,$a,'link_build',['id'=>$legacyId,'expected_revision'=>1,'build_id'=>$reviewed['id'],'build_revision'=>1])['item'];ho_check($linked['build_id']===$reviewed['id'],'A reviewed owner build explicitly links to a legacy purchase');
ho_check(ho_call($pdo,$a,'link_build',['id'=>$legacyId,'expected_revision'=>1,'build_id'=>$reviewed['id'],'build_revision'=>1])['item']['revision']===2,'Repeated explicit link is idempotent');

$pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET payment_status='refunded',fulfillment_status='shipped',tracking_number='TRACK-REFUND',tracking_url='https://carrier.example.test/track' WHERE id=?")->execute([$order['id']]);
$refunded=ho_call($pdo,$a,'get',['id'=>$first['id']])['item'];ho_check($refunded['commercial']['payment_status']==='refunded'&&$refunded['setup']['installation_status']==='installed'&&$refunded['build_id']===$firstBuild['id'],'Refund status does not erase ownership and installation history');
ho_check($refunded['commercial']['fulfillment_status']==='shipped'&&$refunded['commercial']['tracking_number']==='TRACK-REFUND','Delivery remains distinct from payment reversal and reported setup');
ho_check(vp3_hardware_store_order_row_v1($pdo,$order['id'])['snapshot_json']===$frozen,'All setup and build edits preserve the immutable purchase');
vp3_hardware_owned_install_v1($pdo);ho_check(ho_call($pdo,$a,'get',['id'=>$first['id']])['item']['build_id']===$firstBuild['id'],'Repeat upgrade preserves populated installations');

// Pagination and bounded catch-up must advance beyond the first backfill batch.
for($i=0;$i<12;$i++)ho_order($pdo,1,[ho_line('manufactured',1)]);
$batch=ho_call($pdo,$a,'list',['limit'=>2]);ho_check($batch['reconciliation_pending']&&count($batch['items'])===2&&$batch['next_cursor']!==null,'Large historic purchase batches expose a continuation instead of silently stopping');
$registeredBefore=(int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_owned_units_v1')->fetchColumn();
$nextBatch=ho_call($pdo,$a,'list',['limit'=>2,'cursor'=>$batch['next_cursor']]);
ho_check($nextBatch['reconciliation_pending']&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_owned_units_v1')->fetchColumn()===$registeredBefore,'A cursor page does not backfill new records ahead of its cursor or erase the refresh-needed notice');
ho_check(array_intersect(array_column($batch['items'],'id'),array_column($nextBatch['items'],'id'))===[],'Cursor traversal remains stable while historic purchases await registration');
$batch=ho_call($pdo,$a,'list',['limit'=>2]);ho_check(!$batch['reconciliation_pending'],'A second refresh advances durable backfill markers');
$seen=[];$cursor=null;do{$page=ho_call($pdo,$a,'list',['limit'=>3]+($cursor?['cursor'=>$cursor]:[]));foreach($page['items'] as $item){ho_check(!isset($seen[$item['id']]),'Pagination has no duplicate records');$seen[$item['id']]=true;}$cursor=$page['next_cursor'];}while($cursor!==null);
ho_check(count($seen)===18,'Pagination reaches all purchased units, including older records');
ho_reject(0,fn()=>ho_call($pdo,$a,'list',['cursor'=>'invalid']),'Invalid page cursor is rejected');

$raw=vp3_hardware_store_json_v1(['owner_id'=>1,'action'=>'get','id'=>$first['id'],'csrf_token'=>'fixture']);
ho_check(vp3_hardware_owned_http_request_v1($pdo,$a,'POST',$raw,'fixture')['item']['id']===$first['id'],'Real HTTP boundary dispatches a bound owner request');
ho_reject(405,fn()=>vp3_hardware_owned_http_request_v1($pdo,$a,'GET',$raw,'fixture'),'GET cannot register or mutate owned hardware');
ho_reject(401,fn()=>vp3_hardware_owned_http_request_v1($pdo,null,'POST',$raw,'fixture'),'Anonymous hardware HTTP access is denied');
ho_reject(419,fn()=>vp3_hardware_owned_http_request_v1($pdo,$a,'POST',$raw,'wrong'),'Invalid CSRF is rejected');
ho_reject(403,fn()=>vp3_hardware_owned_http_request_v1($pdo,$a,'POST',$raw,'fixture',false),'Invalid working-attention binding is rejected');
ho_reject(413,fn()=>vp3_hardware_owned_http_request_v1($pdo,$a,'POST',str_repeat('x',32769),'fixture'),'Oversized hardware requests are rejected');
ho_reject(0,fn()=>vp3_hardware_owned_http_request_v1($pdo,$a,'POST','[]','fixture'),'HTTP boundary requires an object');
ho_reject(0,fn()=>ho_call($pdo,$a,'get',['id'=>$first['id'],'device_id'=>'forged']),'Unexpected device authority fields are rejected');
ho_reject(0,fn()=>ho_call($pdo,$a,'device_report',['id'=>$first['id']]),'Owner setup endpoint cannot accept forged device reports');
ho_reject(404,fn()=>ho_call($pdo,$b,'tracky_log',['id'=>$first['id']]),'Cross-owner Tracky log lookup is denied before projection');
ho_reject(404,fn()=>ho_call($pdo,$b,'history',['id'=>$first['id']]),'Cross-owner setup history is denied');
ho_check(ho_call($pdo,$a,'history',['id'=>$first['id']])['timeline'][0]['type']==='configuration_reported','Manual installation history is separately retrievable');

require_once dirname(__DIR__).'/includes/hardware-specialist-v1.php';
$unit=ho_call($pdo,$a,'get',['id'=>$first['id']])['item'];
$report=['id'=>$unit['id'],'expected_revision'=>$unit['revision'],'test'=>'audio','result'=>'failed','board'=>'Rev 2','sdk'=>'v0.7','observation'=>'No output on the first check'];
ho_reject(404,fn()=>ho_call($pdo,$b,'bench_report',$report),'No foreign test record');
$failed=ho_call($pdo,$a,'bench_report',$report)['item'];
ho_check($failed['timeline'][0]['source']==='user_report'&&$failed['timeline'][0]['detail']['result']==='failed','Manual physical check has its own evidence source');
ho_check(ho_call($pdo,$a,'bench_report',$report)['item']['revision']===$failed['revision'],'Lost bench receipt does not duplicate a test');
$signal=vp3_hardware_attention_v1($pdo,$a);
ho_check($signal['kind']==='bench'&&!str_contains($signal['text'],$report['observation']),'Failed test asks for follow-up without private notes');
$nextSignal=vp3_hardware_attention_v1($pdo,$a,['bench'=>$signal['sequence']]);
ho_check($nextSignal['kind']==='order'&&str_contains($nextSignal['text'],'Order '),'After a bench check the next alert is a separate customer order');
$ordersSeen=['order'=>(int)$pdo->query('SELECT MAX(event_sequence) FROM vp3_hardware_store_events_v1')->fetchColumn()];
ho_check(vp3_hardware_attention_v1($pdo,$a,$ordersSeen+['bench'=>$signal['sequence']])===null,'Do not ask twice about the same check');
ho_reject(409,fn()=>ho_call($pdo,$a,'bench_report',['result'=>'passed']+$report),'Stale tab cannot change the result');
$otherCheck=ho_call($pdo,$a,'bench_report',['expected_revision'=>$failed['revision'],'test'=>'power','result'=>'passed']+$report)['item'];
ho_check(vp3_hardware_attention_v1($pdo,$a)['sequence']===$signal['sequence'],'A passing power check does not resolve an audio failure');
$recovered=ho_call($pdo,$a,'bench_report',['expected_revision'=>$otherCheck['revision'],'result'=>'passed','observation'=>'Sound returned']+$report)['item'];
ho_check(vp3_hardware_attention_v1($pdo,$a,$ordersSeen)===null&&$recovered['setup']===$unit['setup'],'Retest clears the alert without changing the installation');
// A malformed commercial source must roll back every unit and registration marker.
$invalidLine=ho_line('manufactured',1);$broken=ho_order($pdo,1,[$invalidLine,ho_line('manufactured',1)]);$brokenSnapshot=json_decode($broken['snapshot_json'],true);$brokenSnapshot['items'][1]['quantity']=0;
$pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET snapshot_json=? WHERE id=?')->execute([vp3_hardware_store_json_v1($brokenSnapshot),$broken['id']]);
ho_reject(0,fn()=>vp3_hardware_owned_register_order_v1($pdo,$broken['id']),'Malformed purchase cannot partially register hardware');
$q=$pdo->prepare('SELECT COUNT(*) FROM vp3_hardware_owned_units_v1 WHERE order_id=?');$q->execute([$broken['id']]);ho_check((int)$q->fetchColumn()===0,'Failed registration rolls back the first unit too');
$q=$pdo->prepare('SELECT COUNT(*) FROM vp3_hardware_owned_orders_v1 WHERE order_id=?');$q->execute([$broken['id']]);ho_check((int)$q->fetchColumn()===0,'Failed registration leaves no success marker');
echo 'HARDWARE_OWNED_V1=PASS checks='.$checks.' driver='.($dsn?'mysql':'sqlite').PHP_EOL;
