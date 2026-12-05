<?php
declare(strict_types=1);
require __DIR__.'/fixtures/production-desk-native-v1.php';
$config=['connections'=>['gmail'=>['client_id'=>'desk-fixture-client','client_secret'=>'desk-fixture-secret']]];
function email_test_db(string $dsn): PDO {
    $p=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    if($p->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$p->exec('PRAGMA busy_timeout=10000');else{$p->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$p->exec('SET SESSION innodb_lock_wait_timeout=10');}return $p;
}
function email_test_mail(string $id,array $labels=['INBOX'],string $body='Production email <b>literal</b>'): array {
    return ['id'=>$id,'threadId'=>'thread_'.$id,'labelIds'=>$labels,'internalDate'=>'1796364000000','snippet'=>'Location details <img src=x onerror=alert(1)>',
        'payload'=>['headers'=>[['name'=>'From','value'=>'Vendor <vendor@example.test>'],['name'=>'To','value'=>'owner@example.test'],['name'=>'Subject','value'=>'Shoot '.$id.' <script>literal</script>']],
        'mimeType'=>'text/plain','body'=>['data'=>rtrim(strtr(base64_encode($body),'+/','-_'),'=')]]];
}
function email_test_http($method,$url): array {
    if($method!=='GET')throw new LogicException('Production routing never sends mail or writes provider state.');
    if(isset($GLOBALS['pdo'])&&vp3_phone_transaction_active_v1($GLOBALS['pdo']))throw new LogicException('Message I/O must be outside the desk transaction.');
    $GLOBALS['email_http_calls']=1+($GLOBALS['email_http_calls']??0);
    if(isset($GLOBALS['email_during_http'])){$f=$GLOBALS['email_during_http'];unset($GLOBALS['email_during_http']);$f($url);}
    if(!empty($GLOBALS['email_fail_http']))return ['status'=>503,'json'=>['error'=>'SECRET provider internals']];
    parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
    if(str_contains($url,'/messages?')){
        $GLOBALS['email_last_query']=$query;
        if(($query['pageToken']??'')==='page-two')return ['status'=>200,'json'=>['messages'=>[['id'=>'beta']]]];
        return ['status'=>200,'json'=>['messages'=>array_map(static fn($id)=>['id'=>$id],['alpha','sent','draft','spam','trash','gone']),'nextPageToken'=>'page-two']];
    }
    if(!preg_match('~/messages/([^?]+)~',$url,$match))throw new LogicException('Only the fixed native Gmail message endpoint is used.');$id=$match[1];
    if($id==='gone')return ['status'=>404,'json'=>[]];
    $labels=match($id){'sent'=>['SENT'],'draft'=>['DRAFT'],'spam'=>['SPAM'],'trash'=>['TRASH'],default=>['INBOX']};
    if(isset($GLOBALS['email_override_labels']))$labels=$GLOBALS['email_override_labels'];
    $m=email_test_mail($id,$labels,$GLOBALS['email_override_body']??'Production email <b>literal</b>');
    if(($query['format']??'')!=='full'){unset($m['payload']['body']);$GLOBALS['email_metadata_calls']=1+($GLOBALS['email_metadata_calls']??0);}
    else $GLOBALS['email_full_calls']=1+($GLOBALS['email_full_calls']??0);
    return ['status'=>200,'json'=>$m];
}
if(($argv[1]??'')==='--worker'){
    $job=json_decode((string)fgets(STDIN),true,32,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$job['root']);$pdo=email_test_db($job['dsn']);
    echo "READY\n";fflush(STDOUT);if(trim((string)fgets(STDIN))!=='GO')exit(2);
    if(isset($job['reminder_at'])){
        echo json_encode(['delivered'=>vp3_desk_task_reminders_v1($pdo,null,$job['reminder_at'],20)],JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    $authority=static function()use($pdo,$job):bool{if(!empty($job['notify'])){$pdo->query('SELECT id FROM users WHERE id=1')->fetchColumn();echo "ENTERED\n";fflush(STDOUT);}return true;};
    try{$result=vp3_desk_email_attach_v1($pdo,1,$job['input'],$authority,'email_test_http');echo json_encode(['ok'=>true,'result'=>$result])."\n";}
    catch(Throwable $e){echo json_encode(['ok'=>false,'code'=>$e->getCode(),'error'=>$e->getMessage()])."\n";}exit;
}
$root=sys_get_temp_dir().'/vp3-production-email-'.bin2hex(random_bytes(6));mkdir($root,0700,true);mkdir($root.'/private',0700);define('STONEFELLOW_ROOT',$root);
file_put_contents($root.'/private/ai-key.php',"<?php return '".base64_encode(random_bytes(32))."';");
register_shutdown_function(static function()use($root){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($root);});
$mysql=($argv[1]??'')==='--mysql';$dsn='sqlite:'.$root.'/data.sqlite';
if($mysql){$serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');if(!str_starts_with($serverDsn,'mysql:'))throw new LogicException('Real MySQL is required.');$server=email_test_db($serverDsn);$database='vp3_email_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));$dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',$serverDsn),';').';dbname='.$database;}
$pdo=email_test_db($dsn);desk_fixture_v1($pdo);$checks=0;$pid=str_repeat('a',32);$other=str_repeat('b',32);$authorityAllowed=true;
$authority=static function()use(&$authorityAllowed):bool{if(!$authorityAllowed)throw new RuntimeException('Account access changed.',403);return true;};
function yes(bool $v,string $label):void {if(!$v)throw new LogicException($label);$GLOBALS['checks']++;echo 'PASS '.$label."\n";}
function no(callable $run,int $code,string $label):void {try{$run();}catch(RuntimeException $e){if($e->getCode()===$code){yes(true,$label);return;}throw $e;}throw new LogicException($label.' accepted');}
$call=static fn(int $u,string $a,array $f=[])=>vp3_desk_call_v1($pdo,$u,$a,['production_id'=>$pid]+$f+(in_array($a,['read','choices','node_read','list'],true)?[]:['operation_id'=>bin2hex(random_bytes(16))]),$authority);
$call(1,'member_save',['email'=>'member@example.test','role'=>'editor','expected_revision'=>0]);
$pick=static fn(array $f=[])=>vp3_desk_email_picker_v1($pdo,1,['production_id'=>$pid,'connection_id'=>1,'query'=>'']+$f,$authority,'email_test_http');
$preview=static fn(string $ref)=>vp3_desk_email_preview_v1($pdo,1,['production_id'=>$pid,'ref'=>$ref],$authority,'email_test_http');
$reader=static function(string $id='reader')use($pdo):string{return gmail_email_capture_source_v1($pdo,['id'=>1],1,str_repeat('c',64),agent_connection_gmail_read_message_v1(email_test_mail($id)));};
$input=static fn(string $source,array $f=[])=>array_replace(['production_id'=>$pid,'reader_source'=>$source,'operation_id'=>bin2hex(random_bytes(16)),'shared'=>false,'story_id'=>null],$f);
$attach=static fn(array $in)=>vp3_desk_email_attach_v1($pdo,1,$in,$authority,'email_test_http');
$count=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE kind='email'")->fetchColumn();
$before=$GLOBALS['email_http_calls']??0;$dest=vp3_desk_email_destinations_v1($pdo,1,[],$authority);$call(1,'read');
yes(count($dest['productions'])===1&&$dest['productions'][0]['id']===$pid&&($GLOBALS['email_http_calls']??0)===$before,'ordinary desk reads and owned destination lists never access Gmail');
yes(vp3_desk_email_destinations_v1($pdo,2,[],$authority)['productions']===[],'sharing a production never makes it an email-routing destination for its members');
$fields=['id'=>bin2hex(random_bytes(16)),'expected_revision'=>0,'title'=>'Owner sender rule','connection_id'=>1,'addresses'=>['vendor@example.test'],'direction'=>'from','subject'=>'','label'=>'','after_date'=>'','before_date'=>'','watch'=>false,'share_matches'=>false];
foreach(['producer','editor','contributor','viewer']as$role){
    vp3_desk_q_v1($pdo,'UPDATE vp3_production_members_v1 SET role=? WHERE production_id=? AND user_id=2',[$role,$pid]);$n=$GLOBALS['email_http_calls']??0;
    no(fn()=>vp3_desk_email_picker_v1($pdo,2,['production_id'=>$pid,'connection_id'=>1],$authority,'email_test_http'),403,$role.' cannot search the production owner inbox');
    no(fn()=>$call(2,'choices',['kind'=>'email']),403,$role.' cannot list the owner inbox connections');
    no(fn()=>$call(2,'filter_save',$fields),403,$role.' cannot create sender rules');
    no(fn()=>vp3_desk_email_attach_v1($pdo,2,$input($reader()),$authority,'email_test_http'),403,$role.' cannot route an owner email');
    yes(($GLOBALS['email_http_calls']??0)===$n,$role.' denial happens before any provider request');
}
vp3_desk_q_v1($pdo,"UPDATE vp3_production_members_v1 SET role='editor' WHERE production_id=? AND user_id=2",[$pid]);
$call(1,'filter_save',$fields);no(fn()=>$call(1,'filter_save',array_replace($fields,['expected_revision'=>1,'direction'=>'to_cc'])),422,'new sender rules accept From addresses only');
vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET shared=1 WHERE id=?',[$fields['id']]);
no(fn()=>$call(2,'node_edit',['id'=>$fields['id'],'expected_revision'=>1,'title'=>'Changed','note'=>'','shared'=>true]),403,'generic editor mutations cannot bypass owner control of sender rules');
vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET shared=0 WHERE id=?',[$fields['id']]);
no(fn()=>$call(1,'node_add',['id'=>bin2hex(random_bytes(16)),'kind'=>'email','source_id'=>'1:alpha','title'=>'','note'=>'','shared'=>true,'folder_id'=>null]),422,'raw message IDs cannot bypass preview and explicit assignment');
$page=$pick();yes(count($page['items'])===1&&$page['items'][0]['subject']==='Shoot alpha <script>literal</script>'&&$page['partial'],'the picker verifies incoming labels and skips sent, draft, spam, trash and deleted messages');
yes(($GLOBALS['email_full_calls']??0)===0&&$GLOBALS['email_metadata_calls']===5,'search reads metadata only, with no email body or attachment fetch');
yes(!str_contains(json_encode($page),'fixture-access-token')&&!str_contains(json_encode($page),str_repeat('c',64)),'private native credentials and grant identifiers never leave the picker');
yes(str_contains($GLOBALS['email_last_query']['q'],'-in:sent')&&$GLOBALS['email_last_query']['maxResults']==10,'provider searches are bounded and exclude outgoing and unsafe mailbox labels');
$second=vp3_desk_email_picker_v1($pdo,1,['production_id'=>$pid,'connection_id'=>1,'query'=>'','cursor'=>$page['next']],$authority,'email_test_http');
yes(count($second['items'])===1&&$second['items'][0]['message_id']==='beta'&&$second['next']==='','opaque continuation visits the exact next provider page');
$before=$GLOBALS['email_http_calls'];no(fn()=>vp3_desk_email_picker_v1($pdo,1,['production_id'=>$pid,'connection_id'=>1,'query'=>'different','cursor'=>$page['next']],$authority,'email_test_http'),409,'changing a query invalidates its continuation');yes($GLOBALS['email_http_calls']===$before,'invalid continuations never reach Gmail');
$candidate=$page['items'][0]['ref'];no(fn()=>$attach(['production_id'=>$pid,'selection_ref'=>$candidate,'operation_id'=>bin2hex(random_bytes(16)),'shared'=>true]),409,'an unpreviewed metadata selection cannot be attached');
$selected=$preview($candidate);yes($selected['message']['body']==='Production email <b>literal</b>'&&$count()===0,'Preview fetches only the selected email and creates no contribution');
$chosen=['production_id'=>$pid,'selection_ref'=>$selected['ref'],'operation_id'=>bin2hex(random_bytes(16)),'shared'=>false,'story_id'=>null];$saved=$attach($chosen);
yes(!$saved['shared']&&$count()===1,'an explicit private assignment creates one durable email reference');
no(fn()=>$call(2,'node_read',['id'=>$saved['id']]),404,'a private production email is unavailable to teammates');
$n=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_nodes_v1 WHERE id=?',[$saved['id']])->fetch(PDO::FETCH_ASSOC);
yes(!str_contains($n['payload_json'],'vendor@example.test')&&!str_contains($n['payload_json'],'Production email'),'saved manual metadata is encrypted and email bodies are not copied to the desk');
$before=$GLOBALS['email_http_calls'];yes($attach($chosen)['replayed']&&$GLOBALS['email_http_calls']===$before,'retrying a saved assignment returns its receipt without a second provider read');
no(fn()=>$attach(array_replace($chosen,['shared'=>true])),409,'a nonce cannot be reused to change sharing');
$duplicate=$attach($input($reader('alpha'),['shared'=>true]));yes($duplicate['already_added']&&!$duplicate['shared']&&$count()===1,'another assignment of the same email preserves its existing private visibility');
$sharedInput=$input($reader('team'),['shared'=>true]);$shared=$attach($sharedInput);yes($shared['shared']&&$count()===2,'the owner can explicitly share one selected incoming email');
$opened=vp3_desk_email_read_v1($pdo,2,['production_id'=>$pid,'id'=>$shared['id']],$authority,'email_test_http');yes($opened['message']['body']==='Production email <b>literal</b>','a teammate can open the explicitly shared email without mailbox search access');
no(fn()=>$call(2,'node_delete',['id'=>$shared['id'],'expected_revision'=>1]),403,'teammates cannot remove the owner email contribution');
$call(1,'node_edit',['id'=>$shared['id'],'expected_revision'=>1,'title'=>'','note'=>'','shared'=>false]);$changedReplay=$attach($sharedInput);
yes($changedReplay['replayed']&&$changedReplay['already_added']&&!$changedReplay['shared'],'retrying an earlier assignment reports current withdrawn sharing instead of the historical receipt visibility');
$call(1,'node_delete',['id'=>$shared['id'],'expected_revision'=>2]);no(fn()=>$attach($input($reader('team'),['shared'=>true])),409,'assigning an email again never recreates a removed contribution');
$story=bin2hex(random_bytes(16));vp3_desk_q_v1($pdo,'INSERT INTO vp3_production_stories_v1(id,owner_user_id,production_id,title,brief,project_id,revision,created_epoch,updated_epoch) VALUES(?,1,?,?,?,NULL,1,?,?)',[$story,$pid,'Native story','',time(),time()]);
yes(vp3_desk_email_destinations_v1($pdo,1,['production_id'=>$pid],$authority)['stories'][0]['id']===$story,'the destination picker uses canonical production stories');
$storyInput=$input($reader('story'),['story_id'=>$story,'shared'=>true]);$storySaved=$attach($storyInput);$parent=$call(1,'node_read',['id'=>$storySaved['folder_id']]);
yes($parent['node']['kind']==='story'&&$parent['node']['title']==='Native story','assigning to a native story creates its missing desk reference atomically');
yes(!$parent['node']['shared'],'sharing an email never implicitly publishes a previously private native story');
no(fn()=>$call(2,'node_read',['id'=>$storySaved['folder_id']]),404,'the newly linked private story is unavailable to teammates even when its selected email is shared');
$call(1,'node_group',['id'=>$storySaved['id'],'expected_revision'=>1,'folder_id'=>null]);$movedReplay=$attach($storyInput);
yes($movedReplay['replayed']&&$movedReplay['already_added']&&$movedReplay['folder_id']===null,'retrying an earlier assignment reports the current story without undoing later organization');
no(fn()=>$attach($input($reader('wrong-story'),['story_id'=>str_repeat('f',32)])),409,'a missing or foreign story cannot be used as a destination');
no(fn()=>$attach($input($reader('bad-story'),['story_id'=>42])),422,'malformed story inputs are rejected as client errors');
$token=$reader('changed');$GLOBALS['email_override_body']='Different original email';no(fn()=>$attach($input($token)),409,'an email changed since it was opened must be reviewed again');unset($GLOBALS['email_override_body']);
$GLOBALS['email_override_labels']=['SENT'];no(fn()=>$preview($candidate),409,'a selected message that became outgoing is rejected before preview publication');no(fn()=>$attach($input($reader('not-incoming'))),409,'a reader proof does not allow routing outgoing messages');unset($GLOBALS['email_override_labels']);
$before=$count();$GLOBALS['email_during_http']=static function()use(&$authorityAllowed){$authorityAllowed=false;};no(fn()=>$attach($input($reader('account-race'))),403,'account authority is checked again after provider work');$authorityAllowed=true;yes($count()===$before,'revocation during a read creates no contribution');
$GLOBALS['email_during_http']=static function()use($pdo,$pid){vp3_desk_q_v1($pdo,'UPDATE vp3_productions_v1 SET revision=revision+1 WHERE id=?',[$pid]);};no(fn()=>$attach($input($reader('production-race'))),409,'production revision changes fence an in-flight reader assignment');
$fresh=$pick();$GLOBALS['email_during_http']=static function()use($pdo){$pdo->exec("UPDATE agent_connections_v1 SET authorization_key='".str_repeat('d',64)."' WHERE id=1");};no(fn()=>$preview($fresh['items'][0]['ref']),409,'reconnecting Gmail during Preview cannot publish a stale email');
$pdo->exec("UPDATE agent_connections_v1 SET authorization_key='".str_repeat('c',64)."' WHERE id=1");
$GLOBALS['email_during_http']=static function()use($pdo,$pid){vp3_desk_q_v1($pdo,"UPDATE vp3_productions_v1 SET state='archived' WHERE id=?",[$pid]);};no(fn()=>$attach($input($reader('archive-race'))),409,'archiving a production during provider work fences assignment');vp3_desk_q_v1($pdo,"UPDATE vp3_productions_v1 SET state='active' WHERE id=?",[$pid]);
$GLOBALS['email_fail_http']=true;$before=$count();no(fn()=>$pick(),503,'a provider failure is an error rather than a successful empty search');yes($count()===$before,'a failed provider request does not add an email');unset($GLOBALS['email_fail_http']);
$token=$reader('expired');$t=json_decode(ai_decrypt_secret(hex2bin($token)),true);$t['expires']=time()-1;$expired=bin2hex(ai_encrypt_secret(json_encode($t)));no(fn()=>$attach($input($expired)),409,'expired reader selections require reopening the email');
$t=json_decode(ai_decrypt_secret(hex2bin($token)),true);$t['owner']=2;$foreign=bin2hex(ai_encrypt_secret(json_encode($t)));no(fn()=>$attach($input($foreign)),409,'another account reader proof cannot route email into this production');
// Simulate the earlier contributor-owned rule without using a now-forbidden create action.
$legacy=bin2hex(random_bytes(16));$scope=vp3_desk_scope_v1($pdo,2,$pid);$cfg=vp3_desk_filter_input_v1($fields);$cfg['watch']=true;
vp3_desk_transaction_v1($pdo,static function()use($pdo,$scope,$legacy,$cfg){vp3_desk_insert_node_v1($pdo,$scope,['id'=>$legacy,'kind'=>'email_filter','source_id'=>$legacy,'source_owner_id'=>2,'source_grant'=>str_repeat('c',64),'title'=>'Earlier contributor rule','note'=>'','payload'=>['connection_id'=>1,'config_enc'=>ai_encrypt_secret(json_encode($cfg))],'shared'=>false,'folder_id'=>null]);vp3_desk_q_v1($pdo,"INSERT INTO vp3_desk_email_watch_v1 VALUES(?,1,0,'',0)",[$legacy]);return [];});
$before=$GLOBALS['email_http_calls'];$sweep=vp3_desk_email_sweep_v1($pdo,3,'email_test_http');yes($sweep===['checked'=>0,'failed'=>0]&&$GLOBALS['email_http_calls']===$before,'the worker never runs earlier contributor-owned sender rules');
$legacyView=$call(2,'node_read',['id'=>$legacy])['node'];yes(!$legacyView['filter']['config']['watch']&&!$legacyView['email_owner_control']&&!$legacyView['can_edit'],'legacy contributor history stays readable with effective automatic routing stopped');
no(fn()=>vp3_desk_email_check_v1($pdo,2,['production_id'=>$pid,'id'=>$legacy,'check_id'=>bin2hex(random_bytes(16))],$authority,'email_test_http'),403,'a direct manual request cannot execute a legacy contributor rule');
$call(2,'filter_pause',['id'=>$legacy,'expected_revision'=>1]);yes((int)vp3_desk_q_v1($pdo,'SELECT enabled FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$legacy])->fetchColumn()===0,'the original contributor can still stop an earlier rule');
// An explicit sender-sharing rule must preserve an earlier individual private assignment.
$call(1,'filter_save',array_replace($fields,['expected_revision'=>1,'share_matches'=>true]));
$r=vp3_desk_email_check_v1($pdo,1,['production_id'=>$pid,'id'=>$fields['id'],'check_id'=>bin2hex(random_bytes(16))],$authority,'email_test_http');
yes($r['state']==='complete'&&$r['count']===1&&!$call(1,'node_read',['id'=>$saved['id']])['node']['shared'],'sender sharing preserves an earlier private individual email instead of exposing it');
$legacyCfg=vp3_desk_filter_input_v1(array_replace($fields,['direction'=>'to_cc','watch'=>true]));
vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET payload_json=?,revision=revision+1 WHERE id=?',[json_encode(['connection_id'=>1,'config_enc'=>ai_encrypt_secret(json_encode($legacyCfg))]),$fields['id']]);
vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET enabled=1,next_epoch=0 WHERE node_id=?',[$fields['id']]);
$n=$GLOBALS['email_http_calls'];$oldSweep=vp3_desk_email_sweep_v1($pdo,3,'email_test_http');
yes($oldSweep===['checked'=>0,'failed'=>0]&&$GLOBALS['email_http_calls']===$n&&(int)vp3_desk_q_v1($pdo,'SELECT enabled FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$fields['id']])->fetchColumn()===0,'earlier recipient rules stop without provider work and await explicit owner review');
yes($call(1,'node_read',['id'=>$fields['id']])['node']['filter']['review_required'],'an earlier owner recipient rule displays its required review state');
no(fn()=>vp3_desk_email_check_v1($pdo,1,['production_id'=>$pid,'id'=>$fields['id'],'check_id'=>bin2hex(random_bytes(16))],$authority,'email_test_http'),409,'a direct request cannot execute a recipient rule before owner review');
vp3_desk_q_v1($pdo,"INSERT INTO agent_connections_v1 SELECT 2,2,provider,status,read_enabled,send_enabled,followups_enabled,?,client_fingerprint,?,access_token_enc,refresh_token_enc,access_expires_at FROM agent_connections_v1 WHERE id=1",[str_repeat('e',64),'member@example.test']);
yes(agent_connections_require_grant_v1($pdo,2,2,'read',str_repeat('e',64),false)['account_email']==='member@example.test','the earlier contributor inbox has its own valid native grant');
$oldMail=bin2hex(random_bytes(16));vp3_desk_transaction_v1($pdo,static function()use($pdo,$scope,$oldMail){vp3_desk_insert_node_v1($pdo,$scope,['id'=>$oldMail,'kind'=>'email','source_id'=>'member-mail','source_owner_id'=>2,'source_grant'=>str_repeat('e',64),'title'=>'Earlier member mail','note'=>'private member details','payload'=>['connection_id'=>2],'shared'=>true,'folder_id'=>null]);return [];});
$desk=$call(1,'read');$oldProjection=$desk['nodes'][array_search($oldMail,array_column($desk['nodes'],'id'),true)];yes(!$oldProjection['source']['available'],'an earlier contributor inbox is never transferred into owner-controlled production mail');
$n=$GLOBALS['email_http_calls'];no(fn()=>vp3_desk_email_read_v1($pdo,1,['production_id'=>$pid,'id'=>$oldMail],$authority,'email_test_http'),404,'a legacy contributor email is fenced by the same native read route');yes($GLOBALS['email_http_calls']===$n,'legacy contribution denial happens before provider access');
require __DIR__.'/fixtures/production-email-task-cases-v1.php';
if($mysql){
    $start=static function(array $in,bool $notify=false,?int $reminderAt=null)use($dsn,$root):array{$proc=proc_open([PHP_BINARY,__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new LogicException('No concurrent worker.');stream_set_timeout($pipes[1],12);fwrite($pipes[0],json_encode(['dsn'=>$dsn,'root'=>$root,'input'=>$in,'notify'=>$notify,'reminder_at'=>$reminderAt])."\n");fflush($pipes[0]);if(trim((string)fgets($pipes[1]))!=='READY')throw new LogicException('Worker failed to start.');return [$proc,$pipes];};
    $finish=static function(array $worker):array{[$proc,$pipes]=$worker;$line=fgets($pipes[1]);$error=stream_get_contents($pipes[2]);foreach($pipes as$p)fclose($p);if(proc_close($proc)!==0||!is_string($line))throw new LogicException('Worker failed: '.$error);return json_decode($line,true,32,JSON_THROW_ON_ERROR);};
    $source=$reader('concurrent');$w1=$start($input($source,['shared'=>true]));$w2=$start($input($source,['shared'=>true]));foreach([$w1,$w2]as$w){fwrite($w[1][0],"GO\n");fflush($w[1][0]);}$r1=$finish($w1);$r2=$finish($w2);
    yes($r1['ok']&&$r2['ok']&&$r1['result']['id']===$r2['result']['id'],'concurrent distinct assignment attempts create one canonical email reference');
    $source=$reader('wait-owner');$pdo->beginTransaction();vp3_desk_q_v1($pdo,'SELECT id FROM vp3_productions_v1 WHERE id=? FOR UPDATE',[$pid]);$w=$start($input($source),true);fwrite($w[1][0],"GO\n");fflush($w[1][0]);if(trim((string)fgets($w[1][1]))!=='ENTERED')throw new LogicException('Missing pre-lock read.');vp3_desk_q_v1($pdo,'UPDATE vp3_productions_v1 SET owner_user_id=4,revision=revision+1 WHERE id=?',[$pid]);$pdo->commit();$r=$finish($w);
    yes(!$r['ok']&&$r['code']===404,'an early snapshot cannot route mail after ownership changes while a writer waits');vp3_desk_q_v1($pdo,'UPDATE vp3_productions_v1 SET owner_user_id=1,revision=revision+1 WHERE id=?',[$pid]);
    $call(1,'task_create_from_email',$newTask($sharedTaskArgs));$before=$noticeCount();
    $w1=$start([],false,$taskWhen);$w2=$start([],false,$taskWhen);
    foreach([$w1,$w2] as $w){fwrite($w[1][0],"GO\n");fflush($w[1][0]);}
    $r1=$finish($w1);$r2=$finish($w2);
    yes($r1['delivered']+$r2['delivered']===1&&$noticeCount()===$before+1,'concurrent real-SQL reminder ticks commit one assignee notification');
}
require __DIR__.'/fixtures/production-task-queue-cases-v1.php';
require __DIR__.'/fixtures/production-task-handoffs-cases-v1.php';
require __DIR__.'/fixtures/production-blocker-resolution-cases-v1.php';
require __DIR__.'/fixtures/production-story-readiness-cases-v1.php';
require __DIR__.'/fixtures/production-specialist-cases-v1.php';
echo 'PRODUCTION_EMAIL_V1=PASS '.$checks.' checks '.($mysql?'MySQL':'SQLite')."\n";
