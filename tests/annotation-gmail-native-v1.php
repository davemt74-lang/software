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
echo 'ANNOTATION_GMAIL_NATIVE=PASS ('.($GLOBALS['gcChecks']-$start).' checks, mysql)'.PHP_EOL;
