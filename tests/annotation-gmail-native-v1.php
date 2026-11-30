<?php
declare(strict_types=1);
// Existing exact Gmail source, native HTTP session, storage and action regression first.
require __DIR__.'/gmail-email-capture-v1.php';
require_once dirname(__DIR__).'/includes/agent-brain-v82.php';
function subscription_schema_ready(?PDO $pdo=null):bool{return table_exists('subscription_packages');}
function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false):?array{$q=($pdo??db())->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) ORDER BY s.id DESC LIMIT 1".($lock?' FOR UPDATE':''));$q->execute([$owner]);return $q->fetch()?:null;}
// Load the unchanged product-key validator; the shared native fixture owns entitlement transport doubles.
$composition=file_get_contents(dirname(__DIR__).'/includes/subscription-entitlements-v340.php');$a=strpos($composition,'function subscription_entitlement_key_is_product_v340(');$b=strpos($composition,'function subscription_entitlements_v340_schema_ready(',$a);eval(substr($composition,$a,$b-$a));
foreach([['subscription_entitlements_v340_schema_ready','subscription_entitlements_v340_ensure_schema'],['subscription_active_entitlement_grants_v340','subscription_effective_entitlement_v340']] as [$name,$next]){$a=strpos($composition,'function '.$name.'(');$b=strpos($composition,'function '.$next.'(',$a);eval(substr($composition,$a,$b-$a));}
function subscription_current(?array $user=null):?array{return $user?subscription_current_for_user_id((int)$user['id']):null;}
$start=$GLOBALS['gcChecks'];
$pdo->exec("CREATE TABLE subscription_packages(id INT PRIMARY KEY,name VARCHAR(190));INSERT INTO subscription_packages VALUES(1,'Annotation package');
 CREATE TABLE user_subscriptions(id INT PRIMARY KEY,user_id INT,package_id INT,status VARCHAR(20),starts_at DATETIME,ends_at DATETIME);INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL);
 CREATE TABLE package_entitlements(package_id INT,capability_key VARCHAR(80),is_enabled INT,limit_value BIGINT NULL,metadata_json TEXT NULL);
 CREATE TABLE user_entitlement_grants(id INT PRIMARY KEY,user_id INT,capability_key VARCHAR(80),is_enabled INT,limit_value BIGINT NULL,status VARCHAR(20),starts_at DATETIME,ends_at DATETIME)");
foreach(['main_ai.access','specialists.extra_slots','specialist.annotation.access'] as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?1:null]);
vp3_specialist_management_ensure_schema_v1($pdo);
function annotation_gmail_edit(array $changes):void{$u=pec_user_v1();$s=vp3_specialist_management_state_v1(db(),$u);vp3_specialist_management_update_v1(db(),$u,'annotation',$s['revision'],$changes);}
$neverHttp=static function():never{throw new RuntimeException('Disabled Annotation must not even fetch Gmail.');};
$neverModel=static function():never{throw new RuntimeException('Disabled Annotation must not dispatch inference.');};
$input=['request_id'=>str_repeat('c',32),'mode'=>'text','text'=>$GLOBALS['gcText'],'image'=>'','timezone'=>'America/Phoenix'];
gc_reject(static fn()=>gmail_email_capture_analyze_v1($pdo,pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$input,gc_current(),$neverHttp,$neverModel),'Disabled Annotation blocks a new email selection before native Gmail or model traffic');
foreach(vp3_specialist_catalog_v1() as $id=>$definition)if($definition['kind']==='extra'){$u=pec_user_v1();$s=vp3_specialist_management_state_v1($pdo,$u);vp3_specialist_management_update_v1($pdo,$u,$id,$s['revision'],['enabled'=>false]);}
annotation_gmail_edit(['enabled'=>true,'display_name'=>'Email Scout']);$u=pec_user_v1();$soul=agent_brain_soul_profile_v1($u,'annotation');agent_brain_soul_update_v1($u,'annotation',$soul['revision'],'save',"Preserve ANNOTATION_EMAIL_PRIVATE_STYLE.\n");
$model=static function($p,$s,$c,$i):array{gc_check($c['_specialist_runtime']->specialist()==='annotation'&&str_contains($c['_specialist_runtime']->instructions(),'ANNOTATION_EMAIL_PRIVATE_STYLE'),'The actual Gmail capture executor uses its owner’s sealed Annotation identity and Soul');return gc_model($p,$s,$c,$i);};
$ready=gmail_email_capture_analyze_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$input,gc_current(),'gc_http',$model);
gc_check($ready['state']==='ready'&&!vp3_specialist_management_access_v1($pdo,$u,'gmail')['allowed'],'Annotation can interpret an authorized open email independently of Gmail’s AI specialist switch');
annotation_gmail_edit(['enabled'=>false]);$before=$GLOBALS['gcCalls'];$cached=gmail_email_capture_analyze_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$input,gc_current(),'gc_http',$neverModel);
gc_check($cached['id']===$ready['id']&&$cached['state']==='ready'&&$GLOBALS['gcCalls']===$before,'Disabling Annotation preserves the saved email result without a second model charge');
annotation_gmail_edit(['enabled'=>true]);$lateInput=array_replace($input,['request_id'=>str_repeat('d',32)]);
$lateModel=static function($p,$s,$c,$i)use($model):array{$answer=$model($p,$s,$c,$i);annotation_gmail_edit(['enabled'=>false]);return $answer;};
gc_reject(static fn()=>gmail_email_capture_analyze_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$lateInput,gc_current(),'gc_http',$lateModel),'Revoking Annotation during a paid email request blocks committing a stale result');
$id=substr(gmail_email_capture_hash_v1([1,7,11,$lateInput['request_id']]),0,32);$late=gmail_email_capture_get_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$id,gc_current(),'gc_http');
gc_check($late['state']==='failed'&&$late['result']===null&&$late['received_response_retained'],'The received email answer is preserved for inspection after specialist revocation');
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=0 WHERE id=7');gc_reject(static fn()=>gmail_email_capture_get_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$ready['id'],gc_current(),'gc_http'),'Saved Annotation cannot bypass the current native Gmail source permission');
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=1 WHERE id=7');

// Manual annotation uses the same encrypted ledger, without paid Annotation access.
gc_check(!vp3_annotation_access_v1($pdo,$u)['allowed'],'Manual annotation acceptance starts with the paid specialist disabled');
$anchor=['version'=>1,'text'=>['exact'=>$GLOBALS['gcText'],'prefix'=>'','suffix'=>'','start'=>0,'end'=>strlen($GLOBALS['gcText'])]];
$annotationInput=['request_id'=>str_repeat('e',32),'text'=>$GLOBALS['gcText'],'note'=>'Remember this owner note <script>untrusted()</script>.','anchor'=>$anchor];
$annotate=static fn(array $changes=[])=>gmail_email_capture_annotate_v1($pdo,pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],array_replace($annotationInput,$changes),gc_current(),'gc_http');
$models=$GLOBALS['gcCalls'];$beforeRows=(int)$pdo->query('SELECT COUNT(*) FROM agent_gmail_captures_v1')->fetchColumn();
$manual=$annotate();$manualAgain=$annotate();
gc_check($manual['kind']==='annotation'&&$manual['state']==='saved'&&$manual['result']===null&&!$manual['received_response_retained']&&$GLOBALS['gcCalls']===$models,
    'An owner can save a note and highlight with paid Annotation disabled and no model result or charge');
gc_check($manual===$manualAgain&&(int)$pdo->query('SELECT COUNT(*) FROM agent_gmail_captures_v1')->fetchColumn()===$beforeRows+1,
    'A lost manual-save response replays exactly one existing annotation');
$stored=gmail_email_capture_row_v1($pdo,1,7,11,$manual['id']);$rawStored=json_encode($stored);
gc_check($stored['answer_enc']===null&&$stored['result_enc']===null&&!str_contains($rawStored,'Remember this owner note')&&!str_contains($rawStored,'Camera launch'),
    'Manual notes, selected text and source positions are encrypted and have no invented provider answer');
gc_reject(static fn()=>$annotate(['note'=>'Changed note']),'A reused manual request cannot overwrite a different reviewed note',[409]);
gc_reject(static fn()=>gmail_email_capture_analyze_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],array_replace($input,['request_id'=>$annotationInput['request_id']]),gc_current(),'gc_http',$neverModel),
    'A saved note request cannot be reused as an AI analysis request',[409]);
$opened=gmail_email_capture_reopen_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$manual['id'],gc_current(),'gc_http');
gc_check($opened['capture']['kind']==='annotation'&&$opened['capture']['note']===$annotationInput['note']&&$opened['capture']['anchor']===$anchor&&$opened['capture']['result']===null&&$opened['message']['body']===$GLOBALS['gcText'],
    'A saved annotation source reopens the original email with the exact owner note and anchored highlight');
$fetched=gmail_email_capture_get_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$manual['id'],gc_current(),'gc_http');
gc_check($fetched['anchor']===$anchor&&$fetched['note']===$annotationInput['note'],'Exact saved annotation lookup retains its highlight and owner note');
$history=gmail_email_capture_history_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],null,gc_current(),'gc_http');
$historyManual=array_values(array_filter($history['items'],static fn($x)=>$x['id']===$manual['id']))[0];
gc_check($historyManual['kind']==='annotation'&&$historyManual['state']==='saved'&&$historyManual['anchor']===$anchor&&$historyManual['note']===$annotationInput['note'],
    'Existing saved-email history includes notes without fabricating an analysis summary');

$highlights=static fn(?string $cursor=null)=>gmail_email_capture_highlights_v1($pdo,pec_user_v1(),$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$cursor,gc_current());
$httpCalls=$GLOBALS['pecHttpCalls'];$savedExpiry=(int)$pdo->query('SELECT access_expires_at FROM agent_connections_v1 WHERE id=7')->fetchColumn();
$pdo->exec("UPDATE agent_connections_v1 SET access_expires_at=0,refresh_token_enc='' WHERE id=7");
$page=$highlights();
gc_check(count($page['items'])===1&&$page['items'][0]['anchor']===$anchor&&$page['items'][0]['note']===$annotationInput['note']&&$GLOBALS['pecHttpCalls']===$httpCalls,
    'Opening saved highlights does not refresh OAuth, fetch Gmail, or dispatch a model even when its access token expired');
$pdo->prepare('UPDATE agent_connections_v1 SET access_expires_at=? WHERE id=7')->execute([$savedExpiry]);
gc_check(!str_contains(json_encode($page),str_repeat('a',64))&&!str_contains(json_encode($page),'owner@example.test'),
    'Highlight restoration returns no mailbox credentials, source grants or native source token');

$region=['version'=>1,'region'=>['x'=>20,'y'=>30,'width'=>100,'height'=>70,'body_width'=>600,'body_height'=>900,'view'=>'formatted']];
$area=$annotate(['request_id'=>bin2hex(random_bytes(16)),'text'=>'','note'=>'Photo area to review','anchor'=>$region]);
gc_check($area['anchor']===$region&&$area['selected_text']===''&&$area['kind']==='annotation','An image-only region can retain a note and exact layout geometry without storing screenshot pixels');
$noteOnly=$annotate(['request_id'=>bin2hex(random_bytes(16)),'text'=>'','note'=>'A note about this whole email','anchor'=>null]);
gc_check($noteOnly['anchor']===null&&$noteOnly['note']==='A note about this whole email','An owner note can be saved without inventing a highlight position');
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16)),'text'=>'','note'=>'','anchor'=>null]),'An empty annotation creates no blank history record',[422]);
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16)),'note'=>str_repeat('x',4097)]),'Manual annotation notes are bounded before a source fetch',[422]);
$mismatch=$anchor;$mismatch['text']['exact']='Other selection';
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16)),'anchor'=>$mismatch]),'A changed excerpt cannot carry a stale text highlight',[422]);
$badOffset=$anchor;$badOffset['text']['end']++;
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16)),'anchor'=>$badOffset]),'Text anchors require consistent UTF-16 positions',[422]);
$outside=$region;$outside['region']['width']=1000;
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16)),'text'=>'','anchor'=>$outside]),'A region cannot claim pixels outside its original email layout',[422]);
$badView=$region;$badView['region']['view']='other';
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16)),'text'=>'','anchor'=>$badView]),'A region must identify its original formatted or plain-text reader',[422]);
$injected=$anchor;$injected['script']='untrusted()';
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16)),'anchor'=>$injected]),'Anchor metadata cannot introduce script or other undeclared fields',[422]);

// A failed final authority fence rolls back the note and highlight together.
$rollbackRequest=bin2hex(random_bytes(16));$rollbackId=substr(gmail_email_capture_hash_v1([1,7,11,$rollbackRequest]),0,32);$nativeGuard=gc_current();
$rollbackGuard=static function()use($nativeGuard,$pdo,$rollbackId):bool{$nativeGuard();return !$pdo->inTransaction()||gmail_email_capture_row_v1($pdo,1,7,11,$rollbackId)===null;};
gc_reject(static fn()=>gmail_email_capture_annotate_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],array_replace($annotationInput,['request_id'=>$rollbackRequest]),$rollbackGuard,'gc_http'),
    'Changed owner authority during save rejects the entire annotation transaction',[403]);
gc_check(gmail_email_capture_row_v1($pdo,1,7,11,$rollbackId)===null,'A failed final save fence leaves no partial note or highlight');

annotation_gmail_edit(['enabled'=>true]);
$anchoredInput=array_replace($input,['request_id'=>str_repeat('f',32),'anchor'=>$anchor]);
$anchored=gmail_email_capture_analyze_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],$anchoredInput,gc_current(),'gc_http',$model);
gc_check($anchored['kind']==='analysis'&&$anchored['anchor']===$anchor&&$anchored['state']==='ready','Paid analyses also retain the exact selected highlight for reopening');
$changedAnchor=$anchor;$changedAnchor['text']['prefix']='Different preceding context';
gc_reject(static fn()=>gmail_email_capture_analyze_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$GLOBALS['gcSource'],array_replace($anchoredInput,['anchor'=>$changedAnchor]),gc_current(),'gc_http',$neverModel),
    'A repeated analysis identity cannot move its highlight to another repeated occurrence',[409]);
annotation_gmail_edit(['enabled'=>false]);
$ids=[$manual['id'],$area['id'],$noteOnly['id'],$anchored['id']];
for($i=0;$i<52;$i++)$ids[]=$annotate(['request_id'=>bin2hex(random_bytes(16)),'note'=>'Paged owner note '.$i])['id'];
$tie=(int)floor(microtime(true)*1000000);$pdo->prepare('UPDATE agent_gmail_captures_v1 SET created_epoch=?')->execute([$tie]);
$seen=[];$cursor=null;$pageCount=0;$models=$GLOBALS['gcCalls'];$httpCalls=$GLOBALS['pecHttpCalls'];
do{$page=$highlights($cursor);gc_check(count($page['items'])<=50,'Each saved highlight page is bounded');$seen=array_merge($seen,array_column($page['items'],'id'));$cursor=$page['next_cursor'];if(++$pageCount>3)throw new RuntimeException('Highlight cursor failed to progress');}while($cursor!==null);
sort($seen);sort($ids);
gc_check($seen===$ids&&count(array_unique($seen))===count($ids)&&$GLOBALS['gcCalls']===$models&&$GLOBALS['pecHttpCalls']===$httpCalls,
    'Tied-time highlight pagination restores all saved notes and anchored analyses exactly once without network or inference');
$first=$highlights();
gc_reject(static fn()=>gmail_email_capture_highlights_v1($pdo,$u,$GLOBALS['gcPrincipal'],12,$GLOBALS['gcSource'],$first['next_cursor'],static fn()=>true),
    'A highlight cursor cannot move to another owned Chat',[422]);
gc_reject(static fn()=>$highlights('00'.substr($first['next_cursor'],2)),'A modified highlight cursor cannot select another saved range',[422]);
gc_check(gmail_email_capture_highlights_v1($pdo,$u,$GLOBALS['gcPrincipal'],12,$GLOBALS['gcSource'],null,static fn()=>true)['items']===[],
    'Another owned Chat receives no fallback into this Chat’s highlights');
$otherAgent=vp3_agent_chat_principal_v380($u,vp3_agent_chat_resolve_agent_v380($pdo,$u,8));
gc_check(gmail_email_capture_highlights_v1($pdo,$u,$otherAgent,13,$GLOBALS['gcSource'],null,static fn()=>true)['items']===[],
    'Another owned Agent receives no fallback into this Agent’s saved notes');
$changedSource=array_replace($GLOBALS['gcSource'],['revision'=>str_repeat('0',64)]);
gc_check(gmail_email_capture_highlights_v1($pdo,$u,$GLOBALS['gcPrincipal'],11,$changedSource,null,gc_current())['items']===[],
    'A changed email source revision cannot reuse old visual highlights');
$GLOBALS['pecMessages']['capture_one']['payload']['body']['data']=rtrim(strtr(base64_encode('Changed original message'),'+/','-_'),'=');
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16))]),'Manual annotation saving rechecks the live original message content',[409]);
$GLOBALS['pecMessages']['capture_one']=$raw;
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=0 WHERE id=7');
gc_reject(static fn()=>$highlights(),'Revoking Gmail immediately hides saved notes and highlights',[403]);
gc_reject(static fn()=>$annotate(['request_id'=>bin2hex(random_bytes(16))]),'Revoked Gmail authority blocks manual annotation saves',[403]);
gc_check($GLOBALS['gcCalls']===$models,'Saved-note operations never dispatch another paid interpretation');
echo 'ANNOTATION_GMAIL_NATIVE=PASS ('.($GLOBALS['gcChecks']-$start).' checks, mysql)'.PHP_EOL;
