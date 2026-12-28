<?php
declare(strict_types=1);
// Real owner/Agent/Chat policy, encrypted native receipts and readonly SQLite/MySQL.
$annotationRoot=sys_get_temp_dir().'/vp3-annotation-workspace-'.bin2hex(random_bytes(6));
mkdir($annotationRoot.'/private',0700,true);define('STONEFELLOW_ROOT',$annotationRoot);
file_put_contents($annotationRoot.'/private/ai-key.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
register_shutdown_function(static function()use($annotationRoot):void{unlink($annotationRoot.'/private/ai-key.php');rmdir($annotationRoot.'/private');rmdir($annotationRoot);});
require __DIR__.'/agent-activity-hub-v1.php';
require_once dirname(__DIR__).'/includes/browser-page-capture-v1.php';
require_once dirname(__DIR__).'/includes/gmail-email-capture-v1.php';
require_once dirname(__DIR__).'/includes/agent-annotation-workspace-v1.php';
$start=$GLOBALS['activity_checks'];
function annotation_writable(bool $write):void{global $pdo,$mysql;$pdo->readOnly=false;if($mysql){if($pdo->inTransaction())$pdo->rollBack();if(!$write)$pdo->exec('START TRANSACTION READ ONLY');}else $pdo->exec('PRAGMA query_only='.($write?'OFF':'ON'));$pdo->readOnly=!$write;}
annotation_writable(true);$GLOBALS['activity_denied']=[];
$pdo->exec('UPDATE user_agents SET is_active=1');
$pdo->exec('UPDATE users SET is_active=1');
$pdo->exec("UPDATE agent_connections_v1 SET status='connected',read_enabled=1");
browser_page_capture_install_v1($pdo);gmail_email_capture_install_v1($pdo);
$pdo->exec('CREATE TABLE browser_shares_v2010(id INTEGER PRIMARY KEY,sender_user_id INTEGER,public_id VARCHAR(36),source_title TEXT,source_url TEXT,selected_text TEXT,user_note TEXT,deleted_at DATETIME NULL)');
$pdo->exec('CREATE TABLE browser_capture_deliveries_r4(id INTEGER PRIMARY KEY,owner_user_id INTEGER,browser_share_id INTEGER,conversation_id INTEGER,chat_message_id INTEGER,created_at DATETIME)');
$at=time()-60;$all=[];$browserIds=[];
$insert=$pdo->prepare('INSERT INTO browser_page_captures_v1(id,owner_user_id,device_id,agent_id,conversation_id,request_key,input_hash,state,source_enc,result_enc,answer_enc,created_epoch,updated_epoch) VALUES(?,?,?, ?,?,?,?, ?,?,?,?,?,?)');
for($i=1;$i<=19;$i++){
    $id=str_pad(dechex($i),32,'0',STR_PAD_LEFT);$owner=$i===17?2:1;$agent=$i===18?12:11;$cid=$i===17?20:($i===18?12:($i===19?11:13));$state=$i===4?'failed':'ready';
    $text='Source evidence '.$i.' with a literal quote and <img src=x onerror=window.injected=true>.';
    $s=['title'=>'Saved page '.$i,'text'=>$text,'url'=>$i===2?'javascript:alert(1)':'https://example.test/article/'.$i,'mode'=>'text','historical'=>true];
    $r=['summary'=>'Historical interpretation '.$i,'highlights'=>[['quote'=>'literal quote'],['quote'=>'fabricated quote']]];
    $insert->execute([$id,$owner,'fixture-device',$agent,$cid,$id,str_repeat('a',64),$state,ai_encrypt_secret(json_encode($s)),ai_encrypt_secret(json_encode($r)),$state==='failed'?ai_encrypt_secret('Received response from the paid attempt'):null,$at-$i,$at]);
    if($cid===13){$browserIds[]=$id;$all[]='browser:'.$id;}
}
$share=$pdo->prepare('INSERT INTO browser_shares_v2010 VALUES(?,?,?,?,?,?,?,?)');$delivery=$pdo->prepare('INSERT INTO browser_capture_deliveries_r4 VALUES(?,?,?,?,?,?)');
$deliverMessage=$pdo->prepare("INSERT INTO chat_messages(id,conversation_id,role,user_id,context_json) VALUES(?,?,'user',1,?)");
foreach([1,2,3] as $id){
    $conversation=$id===3?12:13;
    $share->execute([$id,1,'share-'.$id,'Manual note '.$id,'https://example.test/note','Selected manual text','Remember this note '.$id,null]);
    $deliverMessage->execute([600+$id,$conversation,json_encode(['browser_capture'=>['id'=>'share-'.$id]])]);
    $delivery->execute([$id,1,$id,$conversation,600+$id,gmdate('Y-m-d H:i:s',$at-2)]);
    if($id!==3)$all[]='note:'.$id;
}
$ownerUser=$user;$scope=vp3_annotation_scope_v1($pdo,['user'=>$user,'agent_id'=>11,'conversation_id'=>13]);
$mail=['message_id'=>'annotation_message','thread_id'=>'annotation_thread','subject'=>'Saved email','from'=>'writer@example.test','body'=>'Historical email evidence','labels'=>['INBOX']];
if($mysql)$proof=gmail_email_capture_source_open_v1($user,gmail_email_capture_source_v1($pdo,$user,1,$gmailGrant,$mail));
else{$grant=agent_connections_require_grant_v1($pdo,1,1,'read',$gmailGrant,false);$proof=['contract'=>'gmail-capture-source-v1','owner'=>1,'connection'=>1,'grant'=>$gmailGrant,'fingerprint'=>$grant['client_fingerprint'],'account'=>$grant['account_email'],'message'=>$mail['message_id'],'thread'=>$mail['thread_id'],'revision'=>gmail_email_capture_mail_hash_v1($mail)];}
unset($proof['expires']);
$email=$pdo->prepare("INSERT INTO agent_gmail_captures_v1(id,owner_user_id,agent_id,conversation_id,request_key,source_hash,input_hash,state,capture_enc,result_enc,lease_epoch,created_epoch,updated_epoch) VALUES(?,1,11,13,?,?,?,'ready',?,?,0,?,?)");
for($i=1;$i<=3;$i++){$id=str_repeat((string)($i+6),32);$s=['source'=>$proof,'subject'=>'Saved email '.$i,'mode'=>'text','selected_text'=>'Historical email selection '.$i];$email->execute([$id,$id,gmail_email_capture_source_hash_v1($proof,11,13),str_repeat('b',64),ai_encrypt_secret(json_encode($s)),ai_encrypt_secret(json_encode(['coverage'=>'readable','summary'=>'Historical email interpretation '.$i,'extracted_text'=>'','product_query'=>'','dates'=>[]])),($at-1)*1000000+$i,$at]);$all[]='email:'.$id;}
$manualId=str_repeat('a',32);$manualText='Historical email evidence';
$manualAnchor=['version'=>1,'text'=>['exact'=>$manualText,'prefix'=>'','suffix'=>'','start'=>0,'end'=>strlen($manualText)]];
$manual=['source'=>$proof,'subject'=>'Owner email annotation','mode'=>'text','kind'=>'annotation','selected_text'=>$manualText,'note'=>'Keep this owner note <script>untrusted()</script>.','anchor'=>$manualAnchor];
$pdo->prepare("INSERT INTO agent_gmail_captures_v1(id,owner_user_id,agent_id,conversation_id,request_key,source_hash,input_hash,state,capture_enc,lease_epoch,created_epoch,updated_epoch) VALUES(?,1,11,13,?,?,?,'saved',?,0,?,?)")
    ->execute([$manualId,$manualId,gmail_email_capture_source_hash_v1($proof,11,13),str_repeat('c',64),ai_encrypt_secret(json_encode($manual)),$at*1000000,$at]);$all[]='email:'.$manualId;
annotation_writable(false);$before=$mysql?0:(int)$pdo->query('SELECT total_changes()')->fetchColumn();$seen=[];$cursor=null;$pageCount=0;
do{$page=vp3_annotation_page_v1($pdo,$scope,$cursor);activity_check(count($page['items'])<=8,'Each merged page is bounded');activity_check($page['coverage']==='ready','Native local Gmail proof is readable without fetching or locks');foreach($page['items'] as $item){activity_check(!in_array($item['id'],$seen,true),'Pagination has no duplicate saved capture');$seen[]=$item['id'];} $cursor=$page['next_cursor'];activity_check(++$pageCount<=10,'Pagination progresses');}while($cursor!==null);
sort($seen);sort($all);activity_check($seen===$all,'Browser readings, email selections and manual notes appear exactly once across tied pages');
require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';
$inspect=static function()use($pdo,$scope){
    $offset=0;$observations=[];
    do{
        [,$reports,$next]=vp3_delivery_annotation_v5($pdo,$scope,$offset);
        activity_check(count($reports)<=12&&(!$next||$next>$offset),'the specialist advances a bounded page of each approved source');
        $observations+=$reports;
        $offset=$next;
    }while($offset);
    return $observations;
};
$observations=$inspect();
activity_check(count($observations)===count($all)&&in_array('quotation_matches_capture',array_column($observations,'observed'),true)
    &&in_array('reading_failed',array_column($observations,'observed'),true)
    &&!str_contains(json_encode($observations),$gmailGrant)&&!str_contains(json_encode($observations),'literal quote')
    &&!str_contains(json_encode($observations),'Historical email'),'OB1 separates matched quotations and failed readings without exposing selected text');
$first=vp3_annotation_page_v1($pdo,$scope);$emailCard=array_values(array_filter($first['items'],static fn($x)=>$x['annotation']['source_kind']==='email'))[0];
activity_check($emailCard['annotation']['historical']===true&&!str_contains(json_encode($emailCard),$gmailGrant),'Saved email is explicitly historical and carries no source grant or mailbox token');
$manualCard=vp3_annotation_exact_v1($pdo,$scope,'email:'.$manualId);
activity_check($manualCard['annotation']['manual']===true&&$manualCard['annotation']['state']==='saved'&&$manualCard['annotation']['note']===$manual['note']
    &&str_starts_with($manualCard['detail'],'Owner annotation:')&&$manualCard['annotation']['received_answer']==='','Manual email notes remain exact owner text and never become a generated interpretation');
$manualStatus=vp3_annotation_status_v1($pdo,$scope,['items'=>[$manualCard]]);
activity_check($manualStatus['annotation_counts']['notes']===1&&$manualStatus['annotation_counts']['ready']===0,'An email note counts as a note instead of a paid reading');
$manualSource=$proof+['expires'=>time()+900];$highlightGuard=static fn()=>vp3_annotation_scope_v1($pdo,$scope)!==[];
$highlights=gmail_email_capture_highlights_v1($pdo,$user,$scope['principal'],13,$manualSource,null,$highlightGuard);
activity_check(count($highlights['items'])===1&&$highlights['items'][0]['id']===$manualId&&$highlights['items'][0]['anchor']===$manualAnchor&&$highlights['items'][0]['note']===$manual['note'],
    'Reopening an exact email restores its persisted note and highlight without fetching Gmail or any SQL write');
$changedSource=array_replace($manualSource,['revision'=>str_repeat('d',64)]);
activity_check(gmail_email_capture_highlights_v1($pdo,$user,$scope['principal'],13,$changedSource,null,$highlightGuard)['items']===[],
    'A different current email revision does not inherit the old visual highlight');
$manualFinding=vp3_coordination_annotation_sources_v1($pdo,$scope,['email:'.$manualId]);
activity_check(count($manualFinding['items'])===1&&str_contains(json_encode($manualFinding),'Owner annotation')&&!str_contains(json_encode($manualFinding),$gmailGrant),
    'OB1 receives the explicitly labeled owner note without inventing an AI reading or copying its Gmail grant');
$card=vp3_annotation_exact_v1($pdo,$scope,'browser:'.$browserIds[1]);activity_check($card['annotation']['source_url']===''&&$card['annotation']['quotes']===['literal quote'],'Unsafe source URLs and invented quotes are excluded');
$bad=vp3_annotation_exact_v1($pdo,$scope,'browser:'.$browserIds[3]);activity_check($bad['annotation']['received_answer']==='Received response from the paid attempt','Failed paid answers remain inspectable');
foreach(['browser:1','note:'.str_repeat('a',32),'note:0','email:'.str_repeat('a',32).':private'] as $invalid)activity_check(vp3_annotation_exact_v1($pdo,$scope,$invalid)===null,'Exact native references reject malformed selectors');
foreach(['-1','99999999999999999:note:1','1:note:'.str_repeat('a',32),'1:browser:1','1:note:0'] as $invalid)activity_rejects(422,static fn()=>vp3_annotation_page_v1($pdo,$scope,$invalid));
$hub=vp3_agent_activity_hub_request_v1($pdo,$user,'GET','11','13',vp3_catch_up_page_binding_v1($user),'annotation');activity_check(count($hub['sections'])===1&&$hub['sections'][0]['id']==='annotations'&&isset($hub['pages']['annotations'])&&$hub['annotation_targets']['research'],'The existing authenticated activity controller serves one Annotation workspace with current reviewed targets');
$inventory=static fn()=>vp3_agent_activity_hub_request_v1($pdo,$user,'GET','11','13',vp3_catch_up_page_binding_v1($user),'annotation','inventory');
activity_check(!array_key_exists('annotation_inventory',$hub),'The full inventory runs only on explicit request');
$report=$inventory();$counts=$report['annotation_inventory']['sources'];
activity_check($report['sections']===[]&&array_column($counts,'count')===[15,4,2]&&
    $counts['browser']['first_at']===gmdate('c',$at-16)&&$counts['email']['first_at']===gmdate('c',$at-1)&&
    $counts['note']['first_at']===gmdate('c',$at-2),'First verified saved sources use their native timestamp units and exclude other Chats and failed work');
activity_check($report['annotation_inventory']['browser_companion']===null&&
    !preg_match('/example.test|Saved email|Historical|Remember this|share-|Source evidence/',json_encode($report))&&
    !str_contains(json_encode($report),$gmailGrant),'Missing client storage remains unknown and no source, grant or device identity is exposed');
activity_rejects(403,static fn()=>vp3_agent_activity_hub_request_v1($pdo,$user,'GET','11','12',vp3_catch_up_page_binding_v1($user),'annotation','inventory'));
activity_rejects(422,static fn()=>vp3_agent_activity_hub_request_v1($pdo,$user,'GET','11','13',vp3_catch_up_page_binding_v1($user),'annotation','inventory','bad'));
$oldRef='browser:'.$browserIds[15];$native=vp3_coordination_annotation_sources_v1($pdo,$scope,[$oldRef]);activity_check(count($native['items'])===1,'OB1 can reread an exact older Annotation reference beyond the newest page');
$encoded=json_encode($native);activity_check(!str_contains($encoded,'https://example.test')&&!str_contains($encoded,$gmailGrant),'OB1 receives bounded saved findings without the private target URL or connection grant');
$rev=$native['items']['annotation:'.$oldRef]['revision'];activity_check($rev===vp3_coordination_annotation_sources_v1($pdo,$scope,[$oldRef])['items']['annotation:'.$oldRef]['revision'],'OB1 revisions are stable without rereading or paying for a source');
activity_check(vp3_annotation_exact_v1($pdo,$scope,'browser:'.str_pad(dechex(17),32,'0',STR_PAD_LEFT))===null&&vp3_annotation_exact_v1($pdo,$scope,'browser:'.str_pad(dechex(18),32,'0',STR_PAD_LEFT))===null,'Other owners and Agents cannot leak into Annotation history');
activity_rejects(403,static fn()=>vp3_annotation_page_v1($pdo,['user'=>$user,'agent_id'=>11,'conversation_id'=>12]));
activity_check($pdo->writeAttempts===0&&($mysql||(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before),'History and OB1 reads make zero attempted or successful writes');
annotation_writable(true);$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=0');annotation_writable(false);
$withdrawn=$inventory()['annotation_inventory']['sources'];
activity_check($withdrawn['email']===['count'=>null,'verified'=>0,'first_at'=>null]&&$withdrawn['browser']===$counts['browser']&&
    $withdrawn['note']===$counts['note'],'A revoked Gmail grant removes its total and first capture without changing other milestones');
$withoutEmail=array_filter($observations,static fn($row)=>$row['source_kind']!=='saved_email');
activity_check(count($withoutEmail)<count($observations)&&$inspect()===$withoutEmail,
    'revoking Gmail withdraws exactly the dependent evidence and keeps the same browser and note revisions');
$revoked=vp3_annotation_page_v1($pdo,$scope);activity_check($revoked['coverage']==='limited'&&count(array_filter($revoked['items'],static fn($x)=>$x['annotation']['source_kind']==='email'))===0,'Revoking Gmail hides saved email selections while preserving permitted browser and manual history');
$revokedHub=vp3_agent_activity_hub_request_v1($pdo,$user,'GET','11','13',vp3_catch_up_page_binding_v1($user),'annotation');activity_check($revokedHub['coverage']['annotations']==='limited','Partial source coverage is carried through to the native workspace');
activity_check(vp3_annotation_exact_v1($pdo,$scope,$emailCard['id'])===null,'An exact old email reference cannot bypass source revocation');
activity_rejects(403,static fn()=>gmail_email_capture_highlights_v1($pdo,$user,$scope['principal'],13,$manualSource,null,$highlightGuard));
$cursor=$revoked['next_cursor'];$older=vp3_annotation_page_v1($pdo,$scope,$cursor);activity_check($older['items']!==[],'Older permitted work remains reachable across revoked source gaps');
annotation_writable(true);$pdo->exec('UPDATE browser_shares_v2010 SET deleted_at=CURRENT_TIMESTAMP WHERE id=1');annotation_writable(false);
$afterRemoval=$inspect();
activity_check(count($afterRemoval)===count($withoutEmail)-1&&!array_diff_key($afterRemoval,$withoutEmail)
    &&$pdo->writeAttempts===0,'withdrawal removes just the deleted note across every page without writing to any source');
activity_check(vp3_annotation_exact_v1($pdo,$scope,'note:1')===null&&vp3_coordination_annotation_sources_v1($pdo,$scope,['note:1'])['items']===[],'Deleted manual annotations are withdrawn from exact history and OB1 rereads');
activity_check(!in_array('note:1',array_column(vp3_annotation_page_v1($pdo,$scope)['items'],'id'),true),'Deleted manual annotations cannot reappear in the merged workspace');
activity_check($inventory()['annotation_inventory']['sources']['note']['count']===1,'Deleted notes no longer count');
annotation_writable(true);
$pdo->exec('UPDATE browser_capture_deliveries_r4 SET created_at=NULL WHERE id=2');
annotation_writable(false);
activity_check($inventory()['annotation_inventory']['sources']['note']===['count'=>null,'verified'=>0,'first_at'=>null],
    'An undated delivery cannot become a current milestone');
annotation_writable(true);
$pdo->prepare('UPDATE browser_capture_deliveries_r4 SET created_at=? WHERE id=2')->execute([gmdate('Y-m-d H:i:s',$at-2)]);
$pdo->exec("UPDATE chat_messages SET conversation_id=11 WHERE id=602");
$pdo->exec("CREATE TABLE extension_devices_v2000(user_id INTEGER,extension_version VARCHAR(40),device_status VARCHAR(20),revoked_at DATETIME NULL);
    INSERT INTO extension_devices_v2000 VALUES(1,'22.25.0','active',NULL),(1,'22.26.0','active',NULL),(1,'23.0.0','active',NULL),
        (1,'bad','active',NULL),(2,'18.0.0','active',NULL),(1,'16.0.0','inactive',NULL),(1,'17.0.0','active',CURRENT_TIMESTAMP)");
annotation_writable(false);
$beforeStable=$inventory()['annotation_inventory'];
activity_check($beforeStable['sources']['note']===['count'=>0,'verified'=>0,'first_at'=>null]&&
    $beforeStable['browser_companion']['unknown']===4&&$beforeStable['browser_companion']['stable']===null,
    'A missing same-Chat message is not a delivery, and missing release data cannot create an update recommendation');
annotation_writable(true);
if(!$mysql)$pdo->exec("CREATE TABLE information_schema.tables(table_schema TEXT,table_name TEXT);
    INSERT INTO information_schema.tables VALUES('main','chrome_extension_releases')");
$pdo->exec("CREATE TABLE chrome_extension_releases(id INTEGER PRIMARY KEY,channel VARCHAR(20),version VARCHAR(40),is_latest INTEGER,is_published INTEGER,published_at DATETIME);
    INSERT INTO chrome_extension_releases VALUES(1,'stable','22.26.0',1,1,CURRENT_TIMESTAMP),(2,'stable','40.0.0',1,0,CURRENT_TIMESTAMP)");
$pdo->exec("UPDATE chat_messages SET conversation_id=13,context_json='{}' WHERE id=602");
$pdo->prepare('UPDATE browser_page_captures_v1 SET result_enc=? WHERE id=?')->execute([ai_encrypt_secret('{}'),$browserIds[15]]);
annotation_writable(false);
$verified=$inventory()['annotation_inventory'];
activity_check($verified['browser_companion']===['active'=>4,'stable'=>'22.26.0','current'=>1,'ahead'=>1,'update_available'=>1,'unknown'=>1],
    'Current published stable versions separate newer clients from upgrades, revoked and unrelated devices');
activity_check($verified['sources']['note']['count']===null&&$verified['sources']['note']['first_at']===null&&
    $verified['sources']['browser']===['count'=>null,'verified'=>14,'first_at'=>gmdate('c',$at-15)],
    'Unverified delivery metadata and incomplete page results do not create false milestones or exact counts');
annotation_writable(true);
for($i=31;$i<=61;$i++){
    $id=str_pad(dechex($i),32,'0',STR_PAD_LEFT);
    $insert->execute([$id,1,'fixture-device',11,13,$id,str_repeat('a',64),'ready',ai_encrypt_secret('{"mode":"text","text":"page"}'),
        ai_encrypt_secret('{"summary":"Reading"}'),null,$at-100-$i,$at]);
}
annotation_writable(false);
$bounded=$inventory()['annotation_inventory']['sources']['browser'];
activity_check($bounded['count']===null&&$bounded['verified']===31&&$bounded['first_at']===gmdate('c',$at-161)&&
    $pdo->writeAttempts===0,'Large histories use a bounded scan, honest lower bounds and no attempted writes');
$GLOBALS['activity_denied'][1]=['chat.access'];activity_rejects(403,static fn()=>vp3_annotation_page_v1($pdo,$scope));$GLOBALS['activity_denied']=[];
annotation_writable(true);$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');annotation_writable(false);activity_rejects(403,static fn()=>vp3_annotation_page_v1($pdo,$scope));
echo 'ANNOTATION_WORKSPACE=PASS ('.($GLOBALS['activity_checks']-$start).' checks, '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
