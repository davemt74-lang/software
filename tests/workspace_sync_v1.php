<?php
declare(strict_types=1);
$dsn=getenv('VP3_WORKSPACE_MYSQL_DSN')?:'sqlite::memory:';
$pdo=new PDO($dsn,'root',getenv('VP3_WORKSPACE_MYSQL_PASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
function db():PDO{return $GLOBALS['pdo'];}
function table_exists(string $table):bool{
 $pdo=db();if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){$s=$pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$s->execute([$table]);return (bool)$s->fetchColumn();}
 $s=$pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$s->execute([$table]);return (bool)$s->fetchColumn();
}
function column_exists(string $table,string $column):bool{
 $pdo=db();if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')return in_array($column,array_column($pdo->query('PRAGMA table_info(`'.$table.'`)')->fetchAll(),'name'),true);
 $s=$pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');$s->execute([$table,$column]);return (bool)$s->fetchColumn();
}
class HomeServerHttpsSessionError extends RuntimeException{}
require __DIR__.'/../includes/homeserver-workspace-sync-v1.php';
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function rejected(callable $call,string $message):void{try{$call();}catch(Throwable $e){return;}throw new RuntimeException($message);}
foreach(['a.vp3','copy.VP3B','album.vp3b.mp3','a.vp3b?d=1','private-r7/kit/reader.exe','uploads/private-r7/backup.sqlite3'] as $reserved){
    check(workspace_sync_reserved_path_v1($reserved),'Owner material is private');
    check(!isset(workspace_sync_project_v1('knowledge','knowledge_items',['file_path'=>$reserved])['file_path']),'Owner material cannot sync');
}
check(!workspace_sync_reserved_path_v1('uploads/public.vp3bass.wav'),'Ordinary media remains eligible');
if(in_array('--blocked-sync',$argv,true)){
    $snapshot=json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR);
    file_put_contents($argv[3],'ready');
    try{workspace_sync_exchange_v1($snapshot,['action'=>'prepare','dataset'=>'profile']);exit(1);}
    catch(HomeServerHttpsSessionError $e){check($e->getCode()===410,'Concurrent revoke must win');echo 'revoked-after-lock';exit;}
}
$tail=$mysql?' ENGINE=InnoDB':'';
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,email VARCHAR(190),display_name VARCHAR(120),password_hash VARCHAR(255),is_active INTEGER)'.$tail);
$pdo->exec("INSERT INTO users VALUES(1,'one@example.invalid','Owner one','NEVER_EXPORT',1),(2,'two@example.invalid','Owner two','NEVER_EXPORT',1)");
$pdo->exec('CREATE TABLE homeserver_https_sessions(user_id INTEGER PRIMARY KEY,device_id VARCHAR(50),session_token_hash CHAR(64),status VARCHAR(20))'.$tail);
$session=['user_id'=>1,'device_id'=>'hs-'.str_repeat('a',24),'session_token_hash'=>str_repeat('b',64),'status'=>'active'];
$pdo->prepare('INSERT INTO homeserver_https_sessions VALUES(?,?,?,?)')->execute(array_values($session));
$pdo->exec('CREATE TABLE crm_contacts(id INTEGER PRIMARY KEY,owner_user_id INTEGER,name VARCHAR(100),notes TEXT)'.$tail);
$pdo->exec("INSERT INTO crm_contacts VALUES(1,1,'My contact','owned'),(2,2,'OTHER CONTACT','never')");
$pdo->exec('CREATE TABLE crm_leads(id INTEGER PRIMARY KEY,contact_id INTEGER,title VARCHAR(100))'.$tail);
$pdo->exec("INSERT INTO crm_leads VALUES(1,1,'My lead'),(2,2,'OTHER LEAD')");
$pdo->exec('CREATE TABLE crm_tasks(id INTEGER PRIMARY KEY,lead_id INTEGER,title VARCHAR(100))'.$tail);
$pdo->exec("INSERT INTO crm_tasks VALUES(1,1,'My task'),(2,2,'OTHER TASK')");
$pdo->exec('CREATE TABLE agent_commerce_products_v800(id INTEGER PRIMARY KEY,owner_user_id INTEGER,title VARCHAR(100),metadata_json TEXT)'.$tail);
$metadata=json_encode(['sku'=>'MY-SKU','access_token'=>'NEVER_EXPORT','options'=>['api_key'=>'NEVER_EXPORT','future'=>'NEVER_EXPORT','color'=>'blue']],JSON_THROW_ON_ERROR);
$pdo->prepare('INSERT INTO agent_commerce_products_v800 VALUES(1,1,?,?)')->execute(['My product',$metadata]);
$pdo->exec("INSERT INTO agent_commerce_products_v800 VALUES(2,2,'OTHER PRODUCT','{}')");
$pdo->exec('CREATE TABLE personal_workspace_notes(id INTEGER PRIMARY KEY,owner_user_id INTEGER,content TEXT)'.$tail);
$pdo->exec("INSERT INTO personal_workspace_notes VALUES(1,1,'My full note'),(2,2,'OTHER NOTE')");
$pdo->exec('CREATE TABLE personal_workspace_note_parts(id INTEGER PRIMARY KEY,note_id INTEGER,content TEXT,FOREIGN KEY(note_id) REFERENCES personal_workspace_notes(id))'.$tail);
$pdo->exec("INSERT INTO personal_workspace_note_parts VALUES(1,1,'My child'),(2,2,'OTHER CHILD')");
$pdo->exec('CREATE TABLE provider_credentials(id INTEGER PRIMARY KEY,owner_user_id INTEGER,content TEXT)'.$tail);
$pdo->exec("INSERT INTO provider_credentials VALUES(1,1,'NEVER_EXPORT')");
$pdo->exec('CREATE TABLE track_favorites(user_id INTEGER,track_id INTEGER,PRIMARY KEY(user_id,track_id))'.$tail);
$pdo->exec('INSERT INTO track_favorites VALUES(1,7),(2,9)');
$pdo->exec('CREATE TABLE search_saved_queries_v2090(id INTEGER PRIMARY KEY,user_id INTEGER,title VARCHAR(100))'.$tail);
$pdo->exec("INSERT INTO search_saved_queries_v2090 VALUES(1,1,'My saved search'),(2,2,'OTHER SEARCH')");
$pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,content TEXT)'.$tail);
$pdo->exec("INSERT INTO user_entitlement_grants VALUES(1,1,'NEVER_EXPORT')");
$pdo->exec('CREATE TABLE future_notes(id INTEGER PRIMARY KEY,owner_user_id INTEGER,title TEXT)'.$tail);
$pdo->exec("INSERT INTO future_notes VALUES(1,1,'NEVER_EXPORT')");
$pdo->exec('CREATE TABLE future_children(id INTEGER PRIMARY KEY,note_id INTEGER,title TEXT,FOREIGN KEY(note_id) REFERENCES personal_workspace_notes(id))'.$tail);
$pdo->exec("INSERT INTO future_children VALUES(1,1,'NEVER_EXPORT')");
$pdo->exec('ALTER TABLE crm_contacts ADD COLUMN future_value TEXT');
$pdo->exec("UPDATE crm_contacts SET future_value='NEVER_EXPORT'");
$pdo->exec('ALTER TABLE personal_workspace_notes ADD COLUMN local_only INTEGER DEFAULT 0');
$pdo->exec("INSERT INTO personal_workspace_notes VALUES(3,1,'NEVER_EXPORT',1)");
$pdo->exec("INSERT INTO personal_workspace_note_parts VALUES(3,3,'NEVER_EXPORT')");
// Present even on hosts where user flags and sign-in data live alongside the catalog.
foreach(['user_account_types','web_logins_v1','usage_intervals_v1'] as $excluded){
    $pdo->exec("CREATE TABLE $excluded(id INTEGER PRIMARY KEY,user_id INTEGER,content TEXT)".$tail);
    $pdo->exec("INSERT INTO $excluded VALUES(1,1,'NEVER_EXPORT')");
}
$catalog=workspace_sync_exchange_v1($session,['action'=>'catalog']);
check($catalog['account_id']==='1'&&count($catalog['datasets'])===16,'Complete owned-workspace catalog');
check($catalog['datasets']===array_keys(VP3_SYNC_CLOUD_FIELDS)&&$catalog['push_format']===VP3_SYNC_PUSH_V2,'Ordered workspace and protected upload capability');
foreach(workspace_sync_registry_v1() as $name=>$rows)
    check(array_column($rows,0)===array_keys(VP3_SYNC_CLOUD_FIELDS[$name]),'Every source has an explicit projection');
foreach($catalog['datasets'] as $dataset){
 $manifest=workspace_sync_exchange_v1($session,['action'=>'prepare','dataset'=>$dataset]);
 $pulled=workspace_sync_exchange_v1($session,['action'=>'pull','dataset'=>$dataset,'revision'=>$manifest['revision'],'offset'=>0]);
 $raw=base64_decode($pulled['chunk'],true);
 foreach(['user_account_types','web_logins_v1','usage_intervals_v1'] as $excluded)
    check(!str_contains($raw,$excluded),'Unlisted source in snapshot or unavailable_tables');
 check(str_starts_with($raw,VP3_WORKSPACE_SYNC_CLOUD_PREFIX_V1),'Projection header drift');
 check(!str_contains($raw,'future_')&&!str_contains($raw,'OTHER ')&&!str_contains($raw,'two@example')&&!str_contains($raw,'NEVER_EXPORT'),'Account/secret isolation '.$dataset);
 if($dataset==='crm')check(str_contains($raw,'My task')&&str_contains($raw,'My lead'),'Nested ownership chain');
 if($dataset==='workspace_other')check(str_contains($raw,'My full note')&&str_contains($raw,'My child'),'Explicitly approved notes and their children');
 if($dataset==='workspace_other')check(str_contains($raw,'My saved search'),'Personal saved search preserved');
 if($dataset==='music'){ $rows=json_decode($raw,true,512,JSON_THROW_ON_ERROR)['records'];check(count($rows)===1&&$rows[0]['data']['track_id']==7,'Own composite-key favorite preserved');}
 if($dataset==='products')check(str_contains($raw,'MY-SKU')&&str_contains($raw,'blue'),'Product fields preserved');
}
// Source links re-check live ownership rather than trusting a cached replica.
$pdo->exec('CREATE TABLE agent_scheduling_schedules(id INTEGER PRIMARY KEY,owner_user_id INTEGER)'.$tail);
$pdo->exec('INSERT INTO agent_scheduling_schedules VALUES(7,1),(8,2)');
$pdo->exec('CREATE TABLE agent_scheduling_event_types(id INTEGER PRIMARY KEY,schedule_id INTEGER)'.$tail);
$pdo->exec('INSERT INTO agent_scheduling_event_types VALUES(9,7),(10,8)');
$pdo->exec('CREATE TABLE agent_scheduling_bookings(id INTEGER PRIMARY KEY,owner_user_id INTEGER,schedule_id INTEGER)'.$tail);
$pdo->exec('INSERT INTO agent_scheduling_bookings VALUES(11,1,7),(12,2,8)');
check(workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'schedules','key'=>'agent_scheduling_schedules:7'])['source_path']==='scheduling.php?schedule=7&tab=settings','Owned schedule settings selected');
check(workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'schedules','key'=>'agent_scheduling_event_types:9'])['source_path']==='scheduling.php?event=9&schedule=7','Event type selects its owning schedule');
check(workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'schedules','key'=>'agent_scheduling_bookings:11'])['source_path']==='scheduling.php?workspace_booking=11&schedule=7&tab=bookings','Booking selects native schedule and tab');
rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'schedules','key'=>'agent_scheduling_event_types:10']),'Another owner schedule source exposed');
$source=workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'contacts','key'=>'crm_contacts:1']);
check($source['source_path']==='contacts.php?edit_cloud=1','Exact native contact editor');
check(workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'products','key'=>'agent_commerce_products_v800:1'])['source_path']==='profile-commerce-products.php?workspace_product=1','Exact owned product');
rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'contacts','key'=>'crm_contacts:2']),'Other account source link allowed');
rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'knowledge','key'=>'crm_contacts:1']),'Cross dataset source link allowed');
rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'contacts','key'=>'crm_contacts:1 OR 1=1']),'Unvalidated source identifier');
$pdo->exec('UPDATE crm_contacts SET owner_user_id=2 WHERE id=1');
rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'contacts','key'=>'crm_contacts:1']),'Stale replica ownership trusted');
$pdo->exec('UPDATE crm_contacts SET owner_user_id=1 WHERE id=1');
// Original uploads are scoped through their owned record, never a client path.
$uploads=dirname(__DIR__).'/uploads';if(!is_dir($uploads))mkdir($uploads,0700,true);
$file=$uploads.'/workspace-test-'.bin2hex(random_bytes(6)).'.bin';
$assetBytes=str_repeat("%PDF fixture\n",100000);file_put_contents($file,$assetBytes);
try{
    $pdo->exec('CREATE TABLE knowledge_items(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,title VARCHAR(100),content_text '.($mysql?'LONGTEXT':'TEXT').',file_path TEXT)'.$tail);
    $relative='uploads/'.basename($file);
    $pdo->prepare('INSERT INTO knowledge_items VALUES(1,1,?,?,?)')->execute(['Original file',str_repeat('完整 💡 ',17000),$relative]);
    $manifest=workspace_sync_exchange_v1($session,['action'=>'prepare','dataset'=>'knowledge']);
    $snapshot=workspace_sync_read_v1($pdo,1,'cloud','knowledge');$data=json_decode($snapshot['body_json'],true,512,JSON_THROW_ON_ERROR);
    check(count($data['files'])===1,'Owned uploaded file exported');$asset=$data['files'][0];$copied='';
    for($offset=0;$offset<strlen($assetBytes);$offset+=VP3_WORKSPACE_ASSET_CHUNK){
        $part=workspace_sync_exchange_v1($session,['action'=>'asset','dataset'=>'knowledge','revision'=>$manifest['revision'],'asset_id'=>$asset['asset_id'],'offset'=>$offset]);
        $copied.=base64_decode($part['chunk'],true);
    }
    check($copied===$assetBytes&&$asset['sha256']===hash('sha256',$copied),'Full original file and checksum');
    rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'asset','dataset'=>'products','revision'=>$manifest['revision'],'asset_id'=>$asset['asset_id'],'offset'=>0]),'Cross-dataset file leak');
    check(workspace_sync_asset_path_v1('../includes/bootstrap.php')===null&&workspace_sync_asset_path_v1('https://outside.invalid/file')===null,'File path scope');

    // Recreate old manifests with valid checksums and a matching asset revision.
    // Both discovery and direct retries must wait for a fresh, filtered export.
    foreach([1,2] as $version){
        $legacy=['contract'=>VP3_WORKSPACE_SYNC_V1,'projection_version'=>$version,'source'=>'cloud']+$data;
        $legacy['records'][0]['data']['title']='owner-'.str_repeat('e',32).'-v1.txt';
        $bytes=json_encode($legacy,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $old=hash('sha256',$bytes);
        workspace_sync_store_v1($pdo,1,'cloud','knowledge',['body'=>$bytes,'byte_count'=>strlen($bytes),'record_count'=>1,'revision'=>$old]);
        $pdo->prepare("UPDATE homeserver_workspace_assets_v1 SET revision=? WHERE user_id=1 AND dataset='knowledge'")->execute([$old]);
        $retry=['dataset'=>'knowledge','revision'=>$old,'offset'=>0];
        check(workspace_sync_read_v1($pdo,1,'cloud','knowledge')===null,'Legacy cache still readable');
        rejected(fn()=>workspace_sync_exchange_v1($session,$retry+['action'=>'pull']),'Stale cache downloaded');
        rejected(fn()=>workspace_sync_exchange_v1($session,$retry+['action'=>'asset','asset_id'=>$asset['asset_id']]),'Legacy attachment resumed');
        $fresh=workspace_sync_exchange_v1($session,['action'=>'prepare','dataset'=>'knowledge']);
        check($fresh['revision']===$manifest['revision'],'Fresh projection failed to replace legacy cache');
    }

    // A stale digest or a later chunk may not bypass a changed, renamed file.
    $stamp=filemtime($file);
    foreach(['VP3M','VP3B','VP3U','VP3P','VP3L','VP3T',"\x84\x65trust"] as $magic){
        file_put_contents($file,substr_replace($assetBytes,$magic,0,strlen($magic)));
        touch($file,$stamp);clearstatcache(true,$file);
        check(workspace_sync_asset_path_v1($relative)===null,'Renamed package offered');
        rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'source','dataset'=>'knowledge','key'=>'knowledge_items:1']),'Private source link exposed');
        rejected(fn()=>workspace_native_owned_row_v1($pdo,1,'knowledge','knowledge_items:1'),'Private row still editable via replica');
        foreach([0,VP3_WORKSPACE_ASSET_CHUNK] as $offset)
            rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'asset','dataset'=>'knowledge','revision'=>$manifest['revision'],'asset_id'=>$asset['asset_id'],'offset'=>$offset]),'Private retry leaked');
        $body=workspace_sync_export_v1($pdo,1,'knowledge')['body'];
        check(!str_contains($body,'Original file')&&!str_contains($body,basename($file)),'Private metadata leaked');
    }
    file_put_contents($file,str_repeat('a',43));clearstatcache(true,$file);
    check(workspace_sync_asset_path_v1($relative)===null,'Renamed owner credential offered');
    file_put_contents($file,$assetBytes);touch($file,$stamp);clearstatcache(true,$file);
    check(workspace_sync_asset_path_v1($relative)===realpath($file),'Public document suppressed');
    foreach(['album.VP3','backup.vp3b','trust.vp3t','card.Vp3U.mp3','copy%252Evp3b','vp3-vault/original.wav','private-r7/receipt.txt','dispatch.private','owner-receipt.txt'] as $id=>$name)
        $pdo->prepare('INSERT INTO knowledge_items VALUES(?,1,?,?,?)')->execute([$id+2,'PRIVATE_OMIT',$name,'uploads/'.$name]);
    $pdo->exec("CREATE TABLE knowledge_chunks(id INTEGER PRIMARY KEY,knowledge_id INTEGER,chunk_text TEXT)".$tail);
    $pdo->exec("INSERT INTO knowledge_chunks VALUES(1,1,'Ordinary text'),(2,2,'PRIVATE_OMIT')");
    $body=workspace_sync_export_v1($pdo,1,'knowledge')['body'];
    check(!str_contains($body,'PRIVATE_OMIT')&&str_contains($body,'Ordinary text')&&str_contains($body,'Original file'),'Owner metadata exclusion');
    check(workspace_sync_private_value_v1(['metadata_json'=>'{"nested":{"listenerBackup":"value"}}']),'Structured credential retained');
    check(workspace_sync_private_value_v1(['metadata'=>['unit'=>'demo','receipt'=>str_repeat('a',64)]]),'Private receipt retained');
    check(!workspace_sync_private_value_v1(['content'=>'Notes about .vp3 files']),'Unrelated note excluded');
}finally{unlink($file);}
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'catalog']),'Inactive owner allowed');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$payload=['contract'=>VP3_WORKSPACE_SYNC_V1,'source'=>'homeserver','dataset'=>'knowledge','records'=>[['table'=>'knowledge_items','source_id'=>'1','data'=>['title'=>'Complete document','content'=>str_repeat('完整 💡 ',17000)]]]];
// A restored HomeServer must not republish an owner record.
foreach(['owner.vp3u','private-r7/receipt.dat','VP3B_recovery'] as $name){
    $private=$payload;$private['records'][0]['data']=['title'=>$name];
    $hidden=json_encode($private,JSON_THROW_ON_ERROR);
    rejected(fn()=>workspace_sync_exchange_v1($session,sealed_packets($hidden)[0]),'HomeServer owner document accepted');
}
$raw=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$revision=hash('sha256',$raw);
function sealed_packets(string $raw,string $expected='',?string $revision=null): array{
    $revision??=hash('sha256',$raw);
    $key=random_bytes(32);$nonce=random_bytes(12);
    $aad=implode('|',[VP3_SYNC_PUSH_V2,1,'knowledge',$expected,$revision,strlen($raw)]);
    $sealed=openssl_encrypt($raw,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,$aad);
    $chunks=[];
    for($offset=0;$offset<strlen($raw);$offset+=VP3_WORKSPACE_SYNC_CHUNK)$chunks[]=[
        'action'=>'push','dataset'=>'knowledge','revision'=>$revision,'expected_revision'=>$expected,
        'push_format'=>VP3_SYNC_PUSH_V2,'offset'=>$offset,'total_bytes'=>strlen($raw),
        'chunk'=>base64_encode(substr($sealed,$offset,VP3_WORKSPACE_SYNC_CHUNK))];
    $chunks[count($chunks)-1]['seal']=base64_encode($key.$nonce.$tag);
    return $chunks;
}
$chunks=sealed_packets($raw);
$legacy=['action'=>'push','dataset'=>'knowledge','revision'=>$revision,'offset'=>0,'total_bytes'=>strlen($raw),'chunk'=>base64_encode(substr($raw,0,VP3_WORKSPACE_SYNC_CHUNK))];
rejected(fn()=>workspace_sync_exchange_v1($session,$legacy),'Unprotected multipart input was staged');
check(!(int)$pdo->query('SELECT count(*) FROM homeserver_workspace_chunks_v1')->fetchColumn(),'No legacy fragment');
check(count($chunks)>3,'Full documents span multiple packets');
$first=workspace_sync_exchange_v1($session,$chunks[0]);check(!$first['committed'],'Incomplete transfer never becomes a replica');
check(workspace_sync_read_v1($pdo,1,'homeserver','knowledge')===null,'No partial document visibility');
workspace_sync_exchange_v1($session,$chunks[0]); // lost receipt retry
$stage=$pdo->query('SELECT chunk_base64 FROM homeserver_workspace_chunks_v1')->fetchColumn();
check(str_starts_with($stage,'v2:')&&!str_contains(base64_decode(substr($stage,3)),'Complete document'),'No plaintext in interrupted upload');
foreach(array_reverse(array_slice($chunks,1,-1)) as $chunk)workspace_sync_exchange_v1($session,$chunk);
$receipt=workspace_sync_exchange_v1($session,$chunks[count($chunks)-1]);
check($receipt['committed']&&$receipt['revision']===$revision,'Out-of-order/replayed packet receipt');
check(workspace_sync_read_v1($pdo,1,'homeserver','knowledge')['body_json']===$raw,'Exact UTF-8 full document');
check(workspace_sync_exchange_v1($session,$chunks[count($chunks)-1])['committed'],'Lost final receipt replay');
$empty=json_encode(['contract'=>VP3_WORKSPACE_SYNC_V1,'source'=>'homeserver','dataset'=>'knowledge','records'=>[]],JSON_THROW_ON_ERROR);
$receipt=workspace_sync_exchange_v1($session,['action'=>'push','dataset'=>'knowledge','expected_revision'=>$revision,'revision'=>hash('sha256',$empty),'offset'=>0,'total_bytes'=>strlen($empty),'chunk'=>base64_encode($empty)]);
check($receipt['committed']&&workspace_sync_read_v1($pdo,1,'homeserver','knowledge')['record_count']==0,'Authoritative delete replaces replica');
$before=workspace_sync_read_v1($pdo,1,'homeserver','knowledge');
rejected(fn()=>workspace_sync_exchange_v1($session,$chunks[0]),'A stale upload resurrected deleted data');
foreach(sealed_packets($raw,$before['revision'],str_repeat('c',64)) as $bad){
    if(!isset($bad['seal']))workspace_sync_exchange_v1($session,$bad);
    else rejected(fn()=>workspace_sync_exchange_v1($session,$bad),'Corrupt checksum accepted');
}
foreach(['unlisted_field','unlisted_table','wrong_dataset','nested_field','extra_envelope'] as $case){
    $bad=$payload;
    switch($case){
        case 'unlisted_field':$bad['records'][0]['data']['future_field']='NEVER_EXPORT';break;
        case 'unlisted_table':$bad['records'][0]['table']='home_receipts';break;
        case 'wrong_dataset':$bad['records'][0]['table']='contacts';break;
        case 'nested_field':$bad['records'][0]['data']['title']=['grant'=>'NEVER_EXPORT'];break;
        case 'extra_envelope':$bad['extra']='NEVER_EXPORT';break;
    }
    foreach(sealed_packets(json_encode($bad,JSON_THROW_ON_ERROR),$before['revision']) as $packet){
        if(!isset($packet['seal']))workspace_sync_exchange_v1($session,$packet);
        else rejected(fn()=>workspace_sync_exchange_v1($session,$packet),'Unapproved payload '.$case);
    }
    check(!(int)$pdo->query('SELECT count(*) FROM homeserver_workspace_chunks_v1')->fetchColumn(),'No fragments after rejection');
}
check(workspace_sync_read_v1($pdo,1,'homeserver','knowledge')===$before,'Checksum failure preserves previous dataset');
$duplicate=str_replace('"records":[]','"records":[{"private":"NEVER_EXPORT"}],"records":[]',$empty);
rejected(fn()=>workspace_sync_validate_home_v1($duplicate,'knowledge'),'Duplicate JSON properties concealed data');
rejected(fn()=>workspace_sync_exchange_v1($session,['action'=>'prepare','dataset'=>'users; DROP TABLE users']),'Client SQL allowed');
if($mysql){
    $snapshotFile=tempnam(sys_get_temp_dir(),'ws-snapshot-');$ready=tempnam(sys_get_temp_dir(),'ws-ready-');unlink($ready);
    file_put_contents($snapshotFile,json_encode($session,JSON_THROW_ON_ERROR));
    $pdo->beginTransaction();$pdo->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchAll();
    $pipes=[];$process=proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --blocked-sync '.escapeshellarg($snapshotFile).' '.escapeshellarg($ready),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $deadline=microtime(true)+5;while(!is_file($ready)&&microtime(true)<$deadline)usleep(20000);
    check(is_file($ready),'Concurrent poll fixture started');
    $pdo->exec("UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=1");$pdo->commit();
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    check(proc_close($process)===0&&$output==='revoked-after-lock','Concurrent revoke blocked late workspace writes: '.$errors);
    unlink($snapshotFile);unlink($ready);
}
$pdo->exec("UPDATE homeserver_https_sessions SET status='active' WHERE user_id=1");
require __DIR__.'/../includes/notifications.php';
function url(string $value=''):string{return $value;}
$pdo->exec('CREATE TABLE notifications (id '.($mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT').',user_id INTEGER,type VARCHAR(50),title VARCHAR(190),body TEXT,target_url VARCHAR(500),source_type VARCHAR(80),source_id BIGINT,is_read INTEGER DEFAULT 0,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)'.$tail);
$notice=['table'=>'notifications','source_id'=>'7','data'=>[
 'id'=>7,'source_key'=>'vp3.feed','event_key'=>'vrss.new_posts','dedupe_key'=>'vrss:12345678-1234-4234-8234-123456789abc:3',
 'body'=>'2 new posts from a followed feed. Open VRSS to read them.','created_at'=>'2026-10-19 12:00:00',
]];
$pushNotice=static function(array $records)use($session):array{
 $raw=json_encode(['contract'=>VP3_WORKSPACE_SYNC_V1,'source'=>'homeserver','dataset'=>'notifications','records'=>$records],JSON_THROW_ON_ERROR);
 return workspace_sync_exchange_v1($session,['action'=>'push','dataset'=>'notifications','expected_revision'=>workspace_sync_current_revision_v1(db(),1,'homeserver','notifications'),'revision'=>hash('sha256',$raw),'offset'=>0,'total_bytes'=>strlen($raw),'chunk'=>base64_encode($raw)]);
};
check($pushNotice([$notice])['committed'],'VRSS notice snapshot committed');
$pushNotice([$notice]);
$rows=$pdo->query("SELECT * FROM notifications WHERE type='vrss_new_posts'")->fetchAll();
check(count($rows)===1&&(int)$rows[0]['user_id']===1,'VRSS Cloud notification is account-bound and replay safe');
check(!notification_requires_attention($rows[0])&&!notification_is_agent_brain_activity($rows[0]),'Posts use existing informational Chat delivery, not a forced decision');
check(str_contains($rows[0]['body'],'2 new posts'),'Bounded new-post summary');
$notice['data']['read_at']='2026-10-19 12:05:00';$pushNotice([$notice]);
check((int)$pdo->query('SELECT is_read FROM notifications LIMIT 1')->fetchColumn()===1,'HomeServer read receipt marks Cloud notification read');
$fake=$notice;$fake['source_id']='8';$fake['data']['dedupe_key']='vrss:12345678-1234-4234-8234-123456789abc:4';$fake['data']['event_key']='vrss.new_follower';unset($fake['data']['read_at']);
$pushNotice([$fake]);check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===1,'Unauthenticated follower events are never projected');
$verified=$fake;$digest=hash('sha256','verified-inbox-activity');
$verified['data']['dedupe_key']='vrss-follower:'.$digest;
$verified['data']['action_json']=json_encode(['type'=>'open_app','app_key'=>'vp3.feed','verified_follow'=>true,'actor'=>'https://alice.example/vrss/v1/actor','receipt'=>$digest]);
$pushNotice([$verified]);$pushNotice([$verified]);
$followRows=$pdo->query("SELECT * FROM notifications WHERE type='vrss_new_follower'")->fetchAll();
check(count($followRows)===1&&!notification_requires_attention($followRows[0]),'Authenticated follower notices reach the informational Chat pipeline once');
$verified['data']['dismissed_at']='2026-10-19 12:09:00';$pushNotice([$verified]);
check((int)$pdo->query("SELECT is_read FROM notifications WHERE type='vrss_new_follower'")->fetchColumn()===1,'Follower dismissal receipt reaches Cloud');
$like=$verified;$like['source_id']='9';$like['data']['id']=9;unset($like['data']['dismissed_at']);
$like['data']['event_key']='vrss.new_like';$likeDigest=hash('sha256','verified-like');
$like['data']['dedupe_key']='vrss-like:'.$likeDigest;
$likeMeta=['type'=>'open_app','app_key'=>'vp3.feed','verified_interaction'=>true,'actor'=>'https://alice.example/vrss/v1/actor','post'=>'https://bob.example/vrss/v1/posts/11111111-1111-4111-8111-111111111111','receipt'=>$likeDigest];
$like['data']['action_json']=json_encode($likeMeta);
$badLike=$like;$badLike['data']['action_json']=json_encode(array_replace($likeMeta,['verified_interaction'=>false]));
$pushNotice([$badLike]);check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===2,'Unverified reactions are not projected');
$badLike['data']['action_json']=json_encode(array_replace($likeMeta,['post'=>'https://bob.example/private']));
$pushNotice([$badLike]);check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===2,'Noncanonical reaction posts are not projected');
$badLike['data']['action_json']=json_encode(array_replace($likeMeta,['receipt'=>str_repeat('a',64)]));
$pushNotice([$badLike]);check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===2,'Mismatched reaction receipts are not projected');
$pushNotice([$like]);$pushNotice([$like]);
$likeRows=$pdo->query("SELECT * FROM notifications WHERE type='vrss_new_like'")->fetchAll();
check(count($likeRows)===1&&(int)$likeRows[0]['user_id']===1&&!notification_requires_attention($likeRows[0])&&strlen($likeRows[0]['source_type'])<=80,'Verified likes reach informational Chat once within schema limits');
$like['data']['read_at']='2026-10-20 01:00:00';$pushNotice([$like]);
check((int)$pdo->query("SELECT is_read FROM notifications WHERE type='vrss_new_like'")->fetchColumn()===1,'Like read receipt reaches Cloud');
$comment=$like;unset($comment['data']['read_at']);$comment['source_id']='10';$comment['data']['id']=10;
$commentId='https://alice.example/vrss/v1/comments/22222222-2222-4222-8222-222222222222';$commentDigest=hash('sha256',$commentId);
$comment['data']['event_key']='vrss.new_comment';$comment['data']['dedupe_key']='vrss-comment:'.$commentDigest;
$commentMeta=['type'=>'open_app','app_key'=>'vp3.feed','verified_comment'=>true,'actor'=>$likeMeta['actor'],'post'=>$likeMeta['post'],'comment'=>$commentId,'receipt'=>$commentDigest];
$comment['data']['action_json']=json_encode($commentMeta);
foreach([['verified_comment'=>false],['actor'=>'https://forged.example/vrss/v1/actor'],['post'=>'https://bob.example/private'],['receipt'=>str_repeat('a',64)]] as $change){
 $bad=$comment;$bad['data']['action_json']=json_encode(array_replace($commentMeta,$change));$pushNotice([$bad]);
 check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===3,'Forged comment metadata was not projected');
}
$pushNotice([$comment]);$pushNotice([$comment]);
$commentRows=$pdo->query("SELECT * FROM notifications WHERE type='vrss_new_comment'")->fetchAll();
check(count($commentRows)===1&&(int)$commentRows[0]['user_id']===1&&!notification_requires_attention($commentRows[0])&&strlen($commentRows[0]['source_type'])<=80,'Verified comment review notice is informational, scoped and deduplicated');
$comment['data']['dismissed_at']='2026-10-20 02:00:00';$pushNotice([$comment]);
check((int)$pdo->query("SELECT is_read FROM notifications WHERE type='vrss_new_comment'")->fetchColumn()===1,'Moderation dismissal reaches Cloud once');
$repost=$comment;unset($repost['data']['dismissed_at']);$repost['source_id']='11';$repost['data']['id']=11;
$repostId='https://alice.example/vrss/v1/reposts/33333333-3333-4333-8333-333333333333';$repostDigest=hash('sha256',$repostId);
$repost['data']['event_key']='vrss.new_repost';$repost['data']['dedupe_key']='vrss-repost:'.$repostDigest;
$repostMeta=['type'=>'open_app','app_key'=>'vp3.feed','verified_repost'=>true,'actor'=>$likeMeta['actor'],'post'=>$likeMeta['post'],'repost'=>$repostId,'receipt'=>$repostDigest];
$repost['data']['action_json']=json_encode($repostMeta);
foreach([['verified_repost'=>false],['actor'=>'https://forged.example/vrss/v1/actor'],['post'=>'https://bob.example/private'],['receipt'=>str_repeat('a',64)],['repost'=>'https://alice.example/vrss/v1/reposts/44444444-4444-4444-8444-444444444444']] as $change){
 $bad=$repost;$bad['data']['action_json']=json_encode(array_replace($repostMeta,$change));$pushNotice([$bad]);
 check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===4,'Forged repost metadata was not projected');
}
$pushNotice([$repost]);$pushNotice([$repost]);
$repostRows=$pdo->query("SELECT * FROM notifications WHERE type='vrss_new_repost'")->fetchAll();
check(count($repostRows)===1&&(int)$repostRows[0]['user_id']===1&&!notification_requires_attention($repostRows[0]),'Verified repost notices reach informational Chat once in the correct account');
$repost['data']['dismissed_at']='2026-10-20 03:00:00';$pushNotice([$repost]);
check((int)$pdo->query("SELECT is_read FROM notifications WHERE type='vrss_new_repost'")->fetchColumn()===1,'Undo repost dismissal reaches Cloud');
foreach(['mention'=>'vrss.mention','thread'=>'vrss.thread_reply'] as $kind=>$event){
 $item=$repost;unset($item['data']['dismissed_at']);$item['source_id']=$kind==='mention'?'12':'13';$item['data']['id']=(int)$item['source_id'];$item['data']['event_key']=$event;$receipt=hash('sha256','verified-conversation-'.$kind);$item['data']['dedupe_key']='vrss-'.$kind.':'.$receipt;
 $meta=['app_key'=>'vp3.feed','verified_conversation'=>true,'actor'=>'https://bob.example/vrss/v1/actor','post'=>'https://bob.example/vrss/v1/posts/11111111-1111-4111-8111-111111111111','comment'=>$kind==='mention'?'':$commentId,'receipt'=>$receipt];
 $before=(int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn();
 foreach([['verified_conversation'=>false],['actor'=>'https://foreign.example/vrss/v1/actor'],['post'=>'https://bob.example/private'],['receipt'=>str_repeat('0',64)]] as $change){$bad=$item;$bad['data']['action_json']=json_encode(array_replace($meta,$change));$pushNotice([$bad]);check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===$before,'Conversation metadata must match verified public source and receipt');}
 $item['data']['action_json']=json_encode($meta);$pushNotice([$item]);$pushNotice([$item]);$rows=$pdo->query("SELECT * FROM notifications WHERE type='vrss_new_".$kind."'")->fetchAll();check(count($rows)===1&&(int)$rows[0]['user_id']===1&&!notification_requires_attention($rows[0]),'Conversation notices are informational, account-scoped and deduplicated');
 $item['data']['dismissed_at']='2026-10-20 03:30:00';$pushNotice([$item]);check((int)$pdo->query("SELECT is_read FROM notifications WHERE type='vrss_new_".$kind."'")->fetchColumn()===1,'Conversation mute/read dismissal reaches Cloud');
}
$pushNotice([]);
$pdo->exec("UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=1");
try{workspace_sync_exchange_v1($session,['action'=>'prepare','dataset'=>'profile']);throw new LogicException('Stale session allowed');}catch(HomeServerHttpsSessionError $e){check($e->getCode()===410,'Fresh authority revocation');}
rejected(fn()=>$pushNotice([$fake]),'Revoked session imported VRSS notifications');
check((int)$pdo->query('SELECT count(*) FROM notifications')->fetchColumn()===7,'Revocation preserved the notification boundary');
check(!$pdo->inTransaction(),'Failure always rolls back');
echo "Workspace approved sources, nested ownership, products, cache upgrades, private files, chunk recovery, deletes, hashes and revoked sessions PASS\n";
