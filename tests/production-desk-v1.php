<?php
declare(strict_types=1);
require __DIR__.'/fixtures/production-desk-native-v1.php';
$config=['connections'=>['gmail'=>['client_id'=>'desk-fixture-client','client_secret'=>'desk-fixture-secret']]];
function desk_connect_v1(string $dsn): PDO {
    $p=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($p->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {$p->exec('PRAGMA foreign_keys=ON');$p->exec('PRAGMA busy_timeout=10000');}
    else {$p->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$p->exec('SET SESSION innodb_lock_wait_timeout=10');}return $p;
}
if (($argv[1]??'')==='--worker') {
    $j=json_decode((string)fgets(STDIN),true,512,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$j['root']);$pdo=desk_connect_v1($j['dsn']);
    echo "READY\n";fflush(STDOUT);if(trim((string)fgets(STDIN))!=='GO')exit(2);
    $authority=static function()use($pdo,$j):bool{
        if (!empty($j['notify'])) {$pdo->query('SELECT id FROM users LIMIT 1')->fetchColumn();echo "ENTERED\n";fflush(STDOUT);}return true;
    };
    try {$r=vp3_desk_call_v1($pdo,$j['actor'],$j['action'],$j['input'],$authority);echo json_encode(['ok'=>true,'result'=>$r],JSON_THROW_ON_ERROR)."\n";}
    catch(Throwable $e){echo json_encode(['ok'=>false,'code'=>$e->getCode(),'error'=>$e->getMessage()],JSON_THROW_ON_ERROR)."\n";}exit;
}
$root=sys_get_temp_dir().'/vp3-desk-'.bin2hex(random_bytes(6));mkdir($root,0700,true);mkdir($root.'/private',0700);
define('STONEFELLOW_ROOT',$root);file_put_contents($root.'/private/ai-key.php',"<?php return '".base64_encode(random_bytes(32))."';");
register_shutdown_function(static function()use($root){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($root);});
$mysql=($argv[1]??'')==='--mysql';$dsn='sqlite:'.$root.'/data.sqlite';
if($mysql){$serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');if(!str_starts_with($serverDsn,'mysql:'))throw new RuntimeException('MySQL DSN is required for this gate.');
    $server=desk_connect_v1($serverDsn);$database='vp3_desk_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));$dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',$serverDsn),';').';dbname='.$database;}
$pdo=desk_connect_v1($dsn);desk_fixture_v1($pdo);$checks=0;
function ok(bool $v,string $label):void {if(!$v)throw new LogicException($label);$GLOBALS['checks']++;echo 'PASS '.$label."\n";}
function reject(callable $run,int $code,string $label):void {try{$run();}catch(RuntimeException $e){if($e->getCode()===$code){ok(true,$label);return;}throw $e;}throw new LogicException($label.' accepted');}
ok(vp3_desk_mailboxes_v1('"vendor@example.test" <impostor@example.test>')===['impostor@example.test'],'quoted display-name addresses cannot impersonate the sender mailbox');
ok(vp3_desk_mailboxes_v1('impostor@example.test (vendor@example.test)')===['impostor@example.test'],'comment addresses cannot become sender or recipient matches');
ok(vp3_desk_mailboxes_v1('Team: "Camera, One" <one@example.test>, Two <two@example.test>;')===['one@example.test','two@example.test'],'recipient groups and quoted commas preserve their exact mailboxes');
ok(vp3_desk_mailboxes_v1('"Display <vendor@example.test>" <impostor@example.test>')===['impostor@example.test'],'angle brackets inside display names are excluded');
ok(vp3_desk_mailboxes_v1('"unterminated <vendor@example.test>')===[],'malformed address headers fail closed');
$pid=str_repeat('a',32);$other=str_repeat('b',32);$id=static fn()=>bin2hex(random_bytes(16));$read=static fn(int $u)=>vp3_desk_call_v1($pdo,$u,'read',['production_id'=>$pid],static fn()=>true);
$call=static function(int $u,string $a,array $f=[])use($pdo,$pid):array{return vp3_desk_call_v1($pdo,$u,$a,['production_id'=>$pid]+$f+(in_array($a,['read','list','choices','node_read'],true)?[]:['operation_id'=>bin2hex(random_bytes(16))]),static fn()=>true);};
$node=static function(int $u,string $kind,string $source='',bool $shared=true,string $title='')use($call,$id):string{$ref=$id();$call($u,'node_add',['id'=>$ref,'kind'=>$kind,'source_id'=>$source,'shared'=>$shared,'title'=>$title,'note'=>'','folder_id'=>null]);return $ref;};
ok(vp3_desk_ready_v1($pdo),'explicit upgrade is repeatable and creates the complete desk schema');
$before=$pdo->query('SELECT COUNT(*) FROM vp3_desk_nodes_v1')->fetchColumn();$read(1);
ok($pdo->query('SELECT COUNT(*) FROM vp3_desk_nodes_v1')->fetchColumn()===$before,'reading does not create nodes, folders or assignments');
reject(fn()=>$read(4),404,'a different owner cannot read an unshared production');
reject(fn()=>$call(1,'read',['owner_user_id'=>4]),422,'ownership fields cannot be supplied by the client');
reject(fn()=>vp3_desk_call_v1($pdo,1,'read',['production_id'=>$pid],static function(){throw new RuntimeException('Denied',403);}),403,'authority is checked inside the service boundary');
$call(1,'member_save',['email'=>'member@example.test','role'=>'contributor','expected_revision'=>0]);
$call(1,'member_save',['email'=>'viewer@example.test','role'=>'viewer','expected_revision'=>0]);
ok($read(2)['role']==='contributor'&&$read(3)['role']==='viewer','team roles grant access to the same canonical production');
ok(count(vp3_desk_call_v1($pdo,2,'list',[],static fn()=>true)['productions'])===1,'Production Home includes productions shared with the account');
reject(fn()=>$call(2,'member_save',['email'=>'outside@example.test','role'=>'editor','expected_revision'=>0]),403,'contributors cannot grant team access');
reject(fn()=>$call(1,'member_save',['email'=>'owner@example.test','role'=>'viewer','expected_revision'=>0]),403,'the owner cannot be downgraded through team membership');
$folder=$id();$call(1,'folder_create',['id'=>$folder,'title'=>'Production research','note'=>'References','shared'=>true,'folder_id'=>null]);
$folderRow=vp3_desk_q_v1($pdo,'SELECT source_id FROM vp3_desk_nodes_v1 WHERE id=?',[$folder])->fetchColumn();
ok((int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM artist_transcript_folders_v177 WHERE id=? AND created_by_user_id=1',[$folderRow])->fetchColumn()===1,'creating a desk folder creates one canonical Knowledge folder');
vp3_desk_q_v1($pdo,'UPDATE knowledge_items SET folder_id=? WHERE id=1',[$folderRow]);
$detail=$call(2,'node_read',['id'=>$folder]);
ok($detail['detail']['items'][0]['text']==='Private research text','explicit folder sharing reads canonical Knowledge contents');
$pdo->exec("UPDATE knowledge_items SET content_text='Updated canonical text' WHERE id=1");
ok($call(2,'node_read',['id'=>$folder])['detail']['items'][0]['text']==='Updated canonical text','the desk does not duplicate Knowledge text');
$GLOBALS['desk_knowledge_denied']=[1];ok(!$read(2)['nodes'][0]['source']['available'],'Knowledge capability revocation fences already shared folders');$GLOBALS['desk_knowledge_denied']=[];
$private=$node(1,'knowledge_item','1',false);
$privateView=$read(2)['nodes'][array_search($private,array_column($read(2)['nodes'],'id'),true)];
ok($privateView['restricted']&&$privateView['title']==='Private contribution','private titles, notes and source data are absent from other members responses');
reject(fn()=>$call(2,'node_read',['id'=>$private]),404,'a guessed private source cannot be opened');
$pdo->exec('UPDATE knowledge_items SET folder_id=NULL WHERE id=1');
$call(1,'node_group',['id'=>$private,'expected_revision'=>1,'folder_id'=>$folder]);
ok((int)$pdo->query('SELECT folder_id FROM knowledge_items WHERE id=1')->fetchColumn()===(int)$folderRow,'explicitly filing owned Knowledge updates the main Knowledge folder');
$memberNode=$node(2,'knowledge_item','2',true);
reject(fn()=>$call(1,'node_delete',['id'=>$memberNode,'expected_revision'=>1]),403,'the production owner cannot delete another contributor item');
reject(fn()=>$call(3,'node_delete',['id'=>$folder,'expected_revision'=>1]),403,'a viewer cannot delete another contributor item');
reject(fn()=>$node(3,'knowledge_item','1'),403,'viewers cannot create shared content');
reject(fn()=>$node(2,'knowledge_item','1'),404,'a member cannot attach another users private source');
$series=$id();$call(2,'series_create',['id'=>$series,'title'=>'Series A','note'=>'Episodes','shared'=>true,'folder_id'=>null]);
$story=$id();$call(2,'story_create',['id'=>$story,'title'=>'Opening story','note'=>'Opening sequence','shared'=>true,'folder_id'=>$series]);
ok(vp3_desk_q_v1($pdo,'SELECT owner_user_id FROM vp3_production_stories_v1 WHERE id=?',[$story])->fetchColumn()==1,'desk stories use the existing canonical production story model');
ok($call(1,'node_read',['id'=>$story])['node']['source']['progress']['percent']===0,'an empty story reports no fabricated approved progress');
$call(2,'node_group',['id'=>$memberNode,'expected_revision'=>1,'folder_id'=>$folder]);
ok($call(1,'node_read',['id'=>$memberNode])['node']['folder_id']===$folder,'explicit Add to folder changes shared membership');
reject(fn()=>$call(2,'node_group',['id'=>$series,'expected_revision'=>1,'folder_id'=>$story]),422,'series and folder ancestry cannot become cyclic');
$foreign=$id();vp3_desk_q_v1($pdo,"INSERT INTO vp3_desk_nodes_v1(id,production_id,contributor_id,kind,source_id,source_owner_id,source_grant,title,note,payload_json,shared,folder_id,revision,deleted,created_epoch,updated_epoch) VALUES(?,?,4,'series',?,4,'','Other','','{}',1,NULL,1,0,?,?)",[$foreign,$other,$foreign,time(),time()]);
reject(fn()=>$call(2,'node_group',['id'=>$memberNode,'expected_revision'=>2,'folder_id'=>$foreign]),404,'folder assignments cannot cross a production boundary');
$layout=[$folder=>['x'=>40,'y'=>24,'w'=>300],$memberNode=>['x'=>380,'y'=>44,'w'=>300]];
$first=['production_id'=>$pid,'positions'=>$layout,'expected_revision'=>0,'operation_id'=>$id()];
$r=vp3_desk_call_v1($pdo,3,'layout_save',$first,static fn()=>true);$again=vp3_desk_call_v1($pdo,3,'layout_save',$first,static fn()=>true);
ok($r['revision']===1&&$again['replayed'],'a lost layout response replays one durable save');
ok($read(3)['layout']['positions']===$layout&&$read(1)['layout']['revision']===0,'each members arrangement is independent and durable');
$largePosition=[$folder=>['x'=>12,'y'=>12+499*314,'w'=>300]];
$call(1,'layout_save',['positions'=>$largePosition,'expected_revision'=>0]);
ok($read(1)['layout']['positions']===$largePosition,'the final card of a 500-card single-column layout can be saved and reopened');
reject(fn()=>$call(1,'layout_save',['positions'=>[$folder=>['x'=>12,'y'=>200001,'w'=>300]],'expected_revision'=>1]),422,'layout coordinates remain bounded beyond the supported desk capacity');
ok($call(1,'node_read',['id'=>$memberNode])['node']['folder_id']===$folder,'drag saves cannot change shared folder assignments');
reject(fn()=>$call(3,'layout_save',['positions'=>$layout,'expected_revision'=>0]),409,'an older device cannot overwrite a newer personal layout');
reject(fn()=>$call(3,'layout_save',['positions'=>[$folder=>['x'=>4,'y'=>8,'w'=>300,'delete'=>true]],'expected_revision'=>1]),422,'layout payloads cannot delete or edit content');
reject(fn()=>vp3_desk_call_v1($pdo,3,'layout_save',array_replace($first,['positions'=>[]]),static fn()=>true),409,'one operation nonce cannot change meaning');
$edge=$id();$call(2,'edge_add',['id'=>$edge,'from_id'=>$story,'to_id'=>$memberNode,'label'=>'Uses footage from']);
ok(count($read(1)['edges'])===1,'relationships are shared production data');
reject(fn()=>$call(1,'edge_delete',['id'=>$edge,'expected_revision'=>1]),403,'only the relationship contributor can remove it');
reject(fn()=>$call(2,'edge_add',['id'=>$id(),'from_id'=>$story,'to_id'=>$private,'label'=>'Private link']),404,'relationships cannot disclose another members private item');
$call(2,'node_delete',['id'=>$memberNode,'expected_revision'=>2]);
ok(count($read(1)['edges'])===0&&count($read(2)['removed'])===1,'removal keeps history and hides relationships with unavailable endpoints');
ok((int)$pdo->query('SELECT COUNT(*) FROM knowledge_items WHERE id=2')->fetchColumn()===1,'removing a contribution preserves the canonical source');
$call(2,'node_restore',['id'=>$memberNode,'expected_revision'=>3]);
ok(count($read(1)['edges'])===1,'Undo restores the same contribution and its available relationships');
$call(1,'member_save',['email'=>'member@example.test','role'=>'editor','expected_revision'=>1]);
$call(2,'node_edit',['id'=>$folder,'expected_revision'=>1,'title'=>'Research sources','note'=>'Organized by editor','shared'=>true]);
reject(fn()=>$call(2,'node_edit',['id'=>$folder,'expected_revision'=>2,'title'=>'Research sources','note'=>'','shared'=>false]),403,'editors cannot change another contributors source sharing');
$publicTrack=$node(1,'music','1');$privateTrack=$node(1,'music','2');$playlist=$node(1,'playlist','1');$media=$node(1,'media','1');
$canvas=$node(1,'canvas','11111111-1111-1111-1111-111111111111');$task=$node(1,'task','1');$list=$node(1,'task_list','1');$contact=$node(1,'contact','1');$callNode=$node(1,'scheduled_call','1');
ok($call(2,'node_read',['id'=>$publicTrack])['node']['source']['available'],'published music references keep the native player link');
ok(!$read(2)['nodes'][array_search($privateTrack,array_column($read(2)['nodes'],'id'),true)]['source']['available'],'desk sharing does not bypass private music visibility');
$p=$call(2,'node_read',['id'=>$playlist])['detail']['items'];
ok(count($p)===1&&$p[0]['title']==='Public track','playlist previews reuse the native catalog and reauthorize every track for the viewing member');
ok($call(2,'node_read',['id'=>$media])['node']['source']['preview_url']==='/vp3/production-desk-media-v1.php?production='.$pid.'&node='.$media,'media previews use the protected production endpoint');
ok($call(2,'node_read',['id'=>$task])['detail']['items'][0]['text']==='Bring two lamps','tasks read the existing native task');
ok($call(2,'node_read',['id'=>$list])['detail']['items'][0]['title']==='Prepare lights','task lists keep their canonical task membership');
ok($call(2,'node_read',['id'=>$contact])['node']['source']['summary']==='+15555550100','only the explicitly attached contact is shared');
ok(str_contains($call(2,'node_read',['id'=>$callNode])['node']['source']['summary'],'Dec 3, 2026 11:30 PM MST'),'scheduled call previews keep native timezone and calendar date');
ok($call(2,'node_read',['id'=>$callNode])['node']['source']['execution_enabled']===false,'adding a scheduled call reference does not dispatch or reassign it');
$yt=$id();$call(1,'node_add',['id'=>$yt,'kind'=>'youtube','source_id'=>'','title'=>'Reference video','note'=>'','shared'=>true,'folder_id'=>null,'url'=>'https://www.youtube.com/watch?v=abcdefghijk&list=PL1234567890']);
ok($call(2,'node_read',['id'=>$yt])['node']['source']['url']==='https://www.youtube.com/watch?v=abcdefghijk&list=PL1234567890','YouTube video and playlist identities are canonicalized');
foreach(['javascript:alert(1)','https://youtube.com.evil.test/watch?v=abcdefghijk','https://user:pass@youtube.com/watch?v=abcdefghijk','https://youtube.com/watch?v[]=abcdefghijk'] as $url)reject(fn()=>vp3_desk_youtube_v1($url),422,'unsafe YouTube URL is rejected');
$pdo->exec("UPDATE vp3_coding_canvases_v1 SET chat_hidden=1");
ok(!$read(2)['nodes'][array_search($canvas,array_column($read(2)['nodes'],'id'),true)]['source']['available'],'hidden canvases withdraw their desk preview');
$pdo->exec("UPDATE crm_contacts SET owner_user_id=4 WHERE id=1");
ok(!$read(2)['nodes'][array_search($contact,array_column($read(2)['nodes'],'id'),true)]['source']['available'],'changed canonical source ownership withdraws access');
$filter=$id();$fields=['id'=>$filter,'expected_revision'=>0,'title'=>'Location emails','connection_id'=>1,'addresses'=>['Vendor@example.test'],'direction'=>'from','subject'=>'Shoot','label'=>'','after_date'=>'','before_date'=>'','watch'=>false,'share_matches'=>false];
$call(1,'filter_save',$fields);
ok(!str_contains((string)vp3_desk_q_v1($pdo,'SELECT payload_json FROM vp3_desk_nodes_v1 WHERE id=?',[$filter])->fetchColumn(),'vendor@example.test'),'saved filter addresses are encrypted');
ok((int)vp3_desk_q_v1($pdo,'SELECT enabled FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$filter])->fetchColumn()===0,'automatic email checks default off');
ok($read(2)['nodes'][array_search($filter,array_column($read(2)['nodes'],'id'),true)]['restricted'],'another member cannot see filter addresses or private results');
$calls=0;$provider=static function($method,$url,$headers,$body,$form)use(&$calls):array{
    $calls++;if(str_contains($url,'/messages?'))return ['status'=>200,'json'=>['messages'=>[['id'=>'mail1'],['id'=>'mail2'],['id'=>'mail3']],'nextPageToken'=>'page-two']];
    if(str_contains($url,'/messages/mail3'))return ['status'=>404,'json'=>[]];
    $mid=str_contains($url,'/messages/mail2')?'mail2':'mail1';$from=$mid==='mail1'?'Vendor <vendor@example.test>':'Impostor <notvendor@example.test>';
    return ['status'=>200,'json'=>['id'=>$mid,'threadId'=>'thread1','internalDate'=>'1796364000000','snippet'=>'Location details','payload'=>['headers'=>[['name'=>'From','value'=>$from],['name'=>'To','value'=>'owner@example.test'],['name'=>'Cc','value'=>'second@example.test'],['name'=>'Subject','value'=>'Shoot location']],
        'mimeType'=>'text/plain','body'=>['data'=>rtrim(strtr(base64_encode('Private email body <b>literal</b>'),'+/','-_'),'=')],'parts'=>[['filename'=>'storyboard.pdf','mimeType'=>'application/pdf']]]]];
};
$check=$id();$input=['production_id'=>$pid,'id'=>$filter,'check_id'=>$check];
$result=vp3_desk_email_check_v1($pdo,1,$input,static fn()=>true,$provider);
ok($result['state']==='complete'&&$result['count']===1,'native Gmail metadata is filtered by exact addresses after provider search');
ok($calls===4,'deleted messages are handled without turning a partial read into a provider failure');
$call(1,'read');ok($calls===4,'ordinary desk reads never contact Gmail');
$checkAgain=vp3_desk_email_check_v1($pdo,1,$input,static fn()=>true,$provider);ok($checkAgain['replayed']&&$calls===4,'lost check responses replay history without a second provider search');
reject(fn()=>vp3_desk_email_check_v1($pdo,1,$input+['previous_check'=>$check],static fn()=>true,$provider),409,'a reused email check ID cannot select a different result page');
$f=$call(1,'node_read',['id'=>$filter])['node']['filter'];
ok(count($f['history'])===1&&count($f['results'])===1&&$f['more'],'filter history records matches and preserves a provider continuation');
ok((int)$pdo->query("SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE kind='email'")->fetchColumn()===0,'private filter checks do not publish email cards');
reject(fn()=>vp3_desk_email_check_v1($pdo,2,$input,static fn()=>true,$provider),403,'other members cannot execute the owners filter');
$fields['expected_revision']=1;$fields['share_matches']=true;$call(1,'filter_save',$fields);
$check=$id();$input['check_id']=$check;vp3_desk_email_check_v1($pdo,1,$input,static fn()=>true,$provider);
$email=vp3_desk_q_v1($pdo,"SELECT id FROM vp3_desk_nodes_v1 WHERE kind='email'")->fetchColumn();
ok($call(2,'node_read',['id'=>$email])['node']['title']==='Shoot location','only explicit sharing creates team-readable email references');
vp3_desk_email_check_v1($pdo,1,array_replace($input,['check_id'=>$id()]),static fn()=>true,$provider);
ok((int)$pdo->query("SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE kind='email'")->fetchColumn()===1,'repeated filter checks preserve one per-message reference');
$preview=vp3_desk_email_read_v1($pdo,2,['production_id'=>$pid,'id'=>$email],static fn()=>true,$provider);
ok($preview['message']['body']==='Private email body <b>literal</b>'&&$preview['attachments']===['storyboard.pdf'],'explicit shared email reading returns text and attachment references without sending messages');
ok(!str_contains(json_encode($preview),'fixture-access-token')&&!str_contains(json_encode($read(2)),'authorization_key'),'provider credentials and grant keys never reach team responses');
$call(1,'node_delete',['id'=>$email,'expected_revision'=>1]);
vp3_desk_email_check_v1($pdo,1,array_replace($input,['check_id'=>$id()]),static fn()=>true,$provider);
ok((int)$pdo->query("SELECT deleted FROM vp3_desk_nodes_v1 WHERE kind='email'")->fetchColumn()===1,'a watch never recreates an email the contributor removed');
$failed=vp3_desk_email_check_v1($pdo,1,array_replace($input,['check_id'=>$id()]),static fn()=>true,static fn()=>['status'=>503,'json'=>['error'=>'SECRET provider detail']]);
ok($failed['state']==='failed'&&$failed['reason']==='gmail_provider_unavailable','provider failure is saved as an exact safe status rather than a successful empty result');
ok(!str_contains(json_encode($call(1,'node_read',['id'=>$filter])),'SECRET'),'raw provider failure text cannot leak into result history');
$raceProvider=static function(...$args)use($provider,$call,$fields):array{$r=$provider(...$args);if(str_contains($args[1],'/messages?'))$call(1,'filter_save',array_replace($fields,['expected_revision'=>2,'share_matches'=>false]));return $r;};
$raced=vp3_desk_email_check_v1($pdo,1,array_replace($input,['check_id'=>$id()]),static fn()=>true,$raceProvider);
ok($raced['state']==='failed'&&$raced['reason']==='filter_or_permission_changed','a filter edited during provider I/O cannot publish stale results');
$call(1,'node_restore',['id'=>$email,'expected_revision'=>3]); // Restoring does not re-enable sharing withdrawn by the filter.
ok($call(1,'node_read',['id'=>$email])['node']['shared']===false,'withdrawing filter sharing also fences its retained references');
$pdo->exec("UPDATE agent_connections_v1 SET authorization_key='".str_repeat('d',64)."' WHERE id=1");
ok(!$read(1)['nodes'][array_search($filter,array_column($read(1)['nodes'],'id'),true)]['source']['available'],'a replaced native Gmail grant fences saved filters and references');
reject(fn()=>vp3_desk_email_read_v1($pdo,1,['production_id'=>$pid,'id'=>$email],static fn()=>true,$provider),409,'reconnect never silently reauthorizes old email references');
ok(count($call(1,'node_read',['id'=>$filter])['node']['filter']['history'])>=4,'the filter owner can still read saved status history after grant replacement');
$call(1,'filter_pause',['id'=>$filter,'expected_revision'=>3]);
ok(!$call(1,'node_read',['id'=>$filter])['node']['filter']['config']['watch'],'a disconnected filter can be stopped without renewing provider access');
$pdo->exec("UPDATE agent_connections_v1 SET authorization_key='".str_repeat('c',64)."' WHERE id=1");
$fields['expected_revision']=4;$fields['watch']=true;$fields['share_matches']=false;$call(1,'filter_save',$fields);
$beforeCalls=$calls;ok(vp3_desk_email_sweep_v1($pdo,3,$provider)['checked']===0&&$calls===$beforeCalls,'saved watches do not scan before their next scheduled check');
$pdo->exec('UPDATE vp3_desk_email_watch_v1 SET next_epoch=0');
$swept=vp3_desk_email_sweep_v1($pdo,3,$provider);
ok($swept['checked']===1&&$calls>$beforeCalls,'an explicitly enabled filter runs through the existing native Cloud worker adapter');
$pdo->exec("INSERT INTO settings VALUES('connections_gmail_enabled','0')");
$beforeCalls=$calls;ok(vp3_desk_email_sweep_v1($pdo,3,$provider)['checked']===0&&$calls===$beforeCalls,'the installation Gmail pause blocks all automatic filter reads');
$call(1,'filter_pause',['id'=>$filter,'expected_revision'=>5]);
ok((int)vp3_desk_q_v1($pdo,'SELECT enabled FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$filter])->fetchColumn()===0,'stopping a watch remains available during the installation pause');
$pdo->exec("DELETE FROM settings WHERE setting_key='connections_gmail_enabled'");
for($i=0;$i<45;$i++)vp3_desk_q_v1($pdo,"INSERT INTO knowledge_items(created_by_user_id,folder_id,knowledge_scope,title,description,content_text,file_type) VALUES(1,NULL,'personal',?,'','Page content','personal_note')",['Paged note '.$i]);
$page=$call(1,'choices',['kind'=>'knowledge_item','search'=>'Paged note']);$page2=$call(1,'choices',['kind'=>'knowledge_item','search'=>'Paged note','after'=>$page['next']]);
ok(count($page['items'])===30&&count($page2['items'])===15&&!$page2['next'],'source pickers page through owned records beyond the first 30');
ok($call(2,'choices',['kind'=>'knowledge_item','search'=>'Paged note'])['items']===[],'source picker search cannot expose another accounts private records');
$longFilter=$id();$call(1,'filter_save',array_replace($fields,['id'=>$longFilter,'expected_revision'=>0,'direction'=>'from','watch'=>false]));
$longRecipients='"'.str_repeat('Long sender display name ',60).'" <vendor@example.test>';
$longProvider=static function($method,$url)use($longRecipients):array{
    if(str_contains($url,'/messages?'))return ['status'=>200,'json'=>['messages'=>[['id'=>'longmail']]]];
    return ['status'=>200,'json'=>['id'=>'longmail','threadId'=>'longthread','internalDate'=>'1796364000000','snippet'=>'Bounded preview','payload'=>['headers'=>[['name'=>'From','value'=>$longRecipients],['name'=>'To','value'=>'owner@example.test'],['name'=>'Subject','value'=>'Shoot location']]]]];
};
$longResult=vp3_desk_email_check_v1($pdo,1,['production_id'=>$pid,'id'=>$longFilter,'check_id'=>$id()],static fn()=>true,$longProvider);
ok($longResult['state']==='complete'&&$longResult['count']===1,'sender matching uses the complete From header beyond the native 500-character presentation preview');
$call(1,'member_remove',['user_id'=>2,'expected_revision'=>2]);
reject(fn()=>$read(2),404,'member removal immediately withdraws production access');
ok(vp3_desk_call_v1($pdo,2,'list',[],static fn()=>true)['productions']===[],'removed productions disappear from the former members home');
$call(1,'member_save',['email'=>'member@example.test','role'=>'contributor','expected_revision'=>0]);
reject(fn()=>$call(1,'member_remove',['user_id'=>2,'expected_revision'=>2]),409,'an old removal cannot revoke a newly granted membership');
ok(!$call(2,'node_read',['id'=>$memberNode])['node']['shared'],'rejoining does not silently restore withdrawn source sharing');
$pdo->exec("UPDATE vp3_productions_v1 SET state='archived' WHERE id='".$pid."'");
reject(fn()=>$call(1,'series_create',['id'=>$id(),'title'=>'Late series','note'=>'','shared'=>true,'folder_id'=>null]),409,'archived productions fence content writes');
ok($read(1)['production']['state']==='archived','archiving preserves the shared desk and its history');
$pdo->exec("UPDATE vp3_productions_v1 SET state='active' WHERE id='".$pid."'");
// Real concurrent connections verify serialization under the server default REPEATABLE READ.
$current=$read(1)['layout']['revision'];$workers=[];$same=['production_id'=>$pid,'positions'=>[$folder=>['x'=>100,'y'=>60,'w'=>300]],'expected_revision'=>$current,'operation_id'=>$id()];
for($i=0;$i<2;$i++){$pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,'--worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);fwrite($pipes[0],json_encode(['root'=>$root,'dsn'=>$dsn,'actor'=>1,'action'=>'layout_save','input'=>$same])."\n");if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('Worker did not become ready.');$workers[]=[$proc,$pipes];}
foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"GO\n");fclose($pipes[0]);}
$results=[];foreach($workers as [$proc,$pipes]){$results[]=json_decode((string)fgets($pipes[1]),true,512,JSON_THROW_ON_ERROR);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);ok(proc_close($proc)===0&&$err==='','concurrent native worker exits without runtime errors');}
ok($results[0]['ok']&&$results[1]['ok']&&count(array_filter($results,static fn($r)=>!empty($r['result']['replayed'])))===1,'concurrent identical layout saves create one result and one verified replay');
ok($read(1)['layout']['revision']===$current+1,'a concurrent lost-response retry advances the layout only once');
$workers=[];$revision=$current+1;
for($i=0;$i<2;$i++) {
    $pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,'--worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    $input=['production_id'=>$pid,'positions'=>[$folder=>['x'=>100+$i*40,'y'=>60,'w'=>300]],'expected_revision'=>$revision,'operation_id'=>$id()];
    fwrite($pipes[0],json_encode(['root'=>$root,'dsn'=>$dsn,'actor'=>1,'action'=>'layout_save','input'=>$input])."\n");
    if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('Writer did not become ready.');$workers[]=[$proc,$pipes];
}
foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"GO\n");fclose($pipes[0]);}
$results=[];foreach($workers as [$proc,$pipes]){$results[]=json_decode((string)fgets($pipes[1]),true,512,JSON_THROW_ON_ERROR);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0||$err!=='')throw new RuntimeException('Conflicting writer failed: '.$err);}
ok(count(array_filter($results,static fn($r)=>$r['ok']))===1&&count(array_filter($results,static fn($r)=>($r['code']??0)===409))===1,'two different concurrent saves cannot both overwrite the same layout revision');
if($mysql) {
    $pdo->beginTransaction();vp3_desk_q_v1($pdo,'SELECT id FROM vp3_productions_v1 WHERE id=? FOR UPDATE',[$pid])->fetchColumn();
    $pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,'--worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);$late=$id();
    fwrite($pipes[0],json_encode(['root'=>$root,'dsn'=>$dsn,'actor'=>2,'action'=>'series_create','notify'=>true,'input'=>['production_id'=>$pid,'id'=>$late,'title'=>'Revoked work','note'=>'','shared'=>true,'folder_id'=>null,'operation_id'=>$id()]])."\n");
    if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('Membership writer did not become ready.');
    fwrite($pipes[0],"GO\n");if(trim((string)fgets($pipes[1]))!=='ENTERED')throw new RuntimeException('Membership writer did not reach its authority read.');
    vp3_desk_q_v1($pdo,"UPDATE vp3_production_members_v1 SET role='removed',revision=revision+1 WHERE production_id=? AND user_id=2",[$pid]);$pdo->commit();fclose($pipes[0]);
    $result=json_decode((string)fgets($pipes[1]),true,512,JSON_THROW_ON_ERROR);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);proc_close($proc);
    ok(!$result['ok']&&$result['code']===404&&$err==='','a writer waiting behind membership removal sees the new grant state despite an earlier account read');
    ok(!vp3_desk_q_v1($pdo,'SELECT 1 FROM vp3_desk_nodes_v1 WHERE id=?',[$late])->fetchColumn(),'a revoked concurrent contributor cannot create a late shared node');
}
$pdo->beginTransaction();$rejected=false;
try {$read(1);}catch(LogicException){$rejected=true;}finally{$pdo->rollBack();}
ok($rejected,'desk entrypoints reject a caller-owned unknown transaction snapshot');
ok((int)$pdo->query("SELECT COUNT(*) FROM vp3_desk_activity_v1 WHERE label='contribution_removed'")->fetchColumn()>0,'contribution history remains durable after deletion, restoration and team changes');
require __DIR__.'/fixtures/production-refresh-cases-v1.php';
echo 'PRODUCTION_DESK_V1=PASS '.$checks.' checks'.($mysql?' MySQL':' SQLite')."\n";
