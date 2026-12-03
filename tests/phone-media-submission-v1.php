<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';
require_once dirname(__DIR__).'/includes/notifications.php';
if(!function_exists('db')){function db():PDO{return $GLOBALS['pdo'];}}
if(!function_exists('table_exists')){function table_exists(string $name):bool{return schema_metadata_table_exists(db(),$name);}}
function has_permission(string $permission,array $user): bool { return true; }
function url(string $path): string { return '/vp3'.$path; }
function expect_media(bool $ok,string $label): void { if (!$ok) throw new LogicException($label); echo "PASS $label\n"; }
function reject_media(callable $run,int $status): void {
    try { $run(); } catch (RuntimeException $error) { if ($error->getCode()===$status) return; throw $error; }
    throw new LogicException('Expected rejection '.$status);
}
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/phone-media-'.bin2hex(random_bytes(8)));
register_shutdown_function(static function() {
    if (!is_dir(STONEFELLOW_ROOT)) return;
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
    rmdir(STONEFELLOW_ROOT);
});
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("PRAGMA foreign_keys=ON;
 CREATE TABLE users(id INTEGER PRIMARY KEY,display_name TEXT,is_active INTEGER);
 INSERT INTO users VALUES(1,'Owner',1),(2,'Other owner',1);
 CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,updated_at TEXT);
 INSERT INTO chat_conversations VALUES(8,1,NULL,NULL),(9,2,NULL,NULL),(10,1,NULL,NULL);
 CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,user_id INTEGER,conversation_id INTEGER,role TEXT,message TEXT,context_json TEXT);
 CREATE TABLE user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type TEXT,mime_type TEXT,title TEXT,file_path TEXT,file_size INTEGER,duration_seconds REAL,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT)");
$pdo->exec('CREATE TABLE notifications(id INTEGER PRIMARY KEY,user_id INTEGER,type TEXT,title TEXT,body TEXT,target_url TEXT,source_type TEXT,source_id INTEGER,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
vp3_phone_schema_v1($pdo);vp3_phone_chat_schema_v1($pdo);
$pair=static function(int $owner,int $cid)use($pdo):array {
    $invite=vp3_phone_owner_v1($pdo,$owner,'invite',['request_id'=>bin2hex(random_bytes(16))]);
    $phone=vp3_phone_device_v1($pdo,'','claim',['invite'=>$invite['invite'],'name'=>'Studio phone']);
    vp3_phone_owner_v1($pdo,$owner,'approve',['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation'],'request_id'=>bin2hex(random_bytes(16)),'allow_location'=>false]);
    vp3_paired_phone_bind_v1($pdo,$phone['device']['id'],$owner,0,$cid);
    $phone['device']=vp3_phone_device_v1($pdo,$phone['token'],'status',[])['device'];return $phone;
};
$phone=$pair(1,8);expect_media((bool)preg_match('/^[a-f0-9]{64}$/D',$phone['device']['local_media_scope']),'holder receives a non-authenticating credential-bound local media namespace');$other=$pair(1,10);$foreign=$pair(2,9);
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=');
$fields=fn(string $mime,string $bytes):array=>['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation'],
    'submission_id'=>bin2hex(random_bytes(16)),'index'=>0,'total_bytes'=>strlen($bytes),'mime_type'=>$mime,'title'=>'Studio media','editor_revision'=>1];
$send=fn(array $input,string $bytes):array=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$input,$bytes);
$photo=$fields('image/png',$png);
expect_media($phone['device']['editor_access']['enabled']===false,'Editor uploads default off for a new pairing');
reject_media(fn()=>$send($photo,$png),403);
$permission=['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation'],'expected_revision'=>0,'enabled'=>true];
reject_media(fn()=>vp3_phone_editor_owner_v1($pdo,2,$permission),404);
expect_media(vp3_phone_editor_owner_v1($pdo,1,$permission)['editor_access']['enabled']===true,'only the owner enables Editor uploads for the selected phone');
reject_media(fn()=>vp3_phone_editor_owner_v1($pdo,1,$permission),409);
expect_media(vp3_phone_device_v1($pdo,$phone['token'],'status',[])['device']['editor_access']['enabled']===true,'the paired phone status exposes its current Editor permission');
expect_media((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_camera_sessions_v1')->fetchColumn()===0,'no live camera session is required');
$resume=static fn(array $f):array=>array_intersect_key($f,array_fill_keys(['device_id','generation','submission_id','editor_revision','route_revision','total_bytes','mime_type','title','duration_seconds'],true))+['route_revision'=>0,'duration_seconds'=>0];
expect_media(vp3_phone_media_status_v1($pdo,$phone['token'],$resume($photo))['stage']==='not_started','read-only recovery reports an unstarted native submission without inserting one');
reject_media(fn()=>vp3_phone_media_status_v1($pdo,$other['token'],$resume($photo)),403);
reject_media(fn()=>vp3_phone_media_status_v1($pdo,$phone['token'],$resume($photo)+['owner_user_id'=>2]),422);
$result=$send($photo,$png);
expect_media($result===['next_index'=>1,'submitted'=>true],'a paired phone can explicitly submit a photo');
$asset=$pdo->query('SELECT * FROM user_media_assets')->fetch(PDO::FETCH_ASSOC);
expect_media($asset['source']==='phone_companion' && $asset['media_type']==='photo' && $asset['user_id']===1,'the photo belongs to the paired owner');
expect_media(file_get_contents(STONEFELLOW_ROOT.'/'.$asset['file_path'])===$png,'the original photo bytes remain intact in private storage');
$status=vp3_phone_media_status_v1($pdo,$phone['token'],$resume($photo));
expect_media($status['submitted']&&$status['chunk_hashes']===[hash('sha256',$png)]&&!isset($status['asset_id'],$status['receipt_id'],$status['file_url']), 'recovery returns the exact accepted byte proof without an owner media address');
reject_media(fn()=>vp3_phone_media_status_v1($pdo,$phone['token'],array_replace($resume($photo),['title'=>'Different file'])),409);
expect_media($send($photo,$png)===$result && (int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===1,'retry after a lost success response does not duplicate the asset');
expect_media((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_media_chunks_v1')->fetchColumn()===0,'completed uploads release staged chunks');
$updates=vp3_phone_media_announcements_v1($pdo,1,0,8,true);
expect_media(count($updates)===1 && count($updates[0]['actions'])===2 && str_contains($updates[0]['actions'][1]['url'],'video-editor.php?asset='),'private Chat receives media and editor links');
expect_media(vp3_phone_media_announcements_v1($pdo,1,0,8,true)===[] && vp3_phone_media_announcements_v1($pdo,2,0,9,true)===[],'announcement claims are scoped and idempotent');
reject_media(fn()=>$send($photo+['owner_user_id'=>2],$png),422);
reject_media(fn()=>vp3_phone_media_chunk_v1($pdo,$other['token'],$photo,$png),403);
reject_media(fn()=>vp3_phone_media_chunk_v1($pdo,$foreign['token'],$photo,$png),403);
reject_media(fn()=>$send(array_replace($photo,['generation'=>$photo['generation']+1]),$png),409);
reject_media(fn()=>$send(array_replace($photo,['title'=>'Changed']),$png),409);
reject_media(fn()=>$send($fields('image/heic',$png),$png),415);
reject_media(fn()=>$send($fields('video/mp4',$png),$png),422);
reject_media(fn()=>$send($fields('image/png','not an image'),'not an image'),422);
expect_media((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===1,'malformed or foreign submissions never create media');
$video=file_get_contents(__DIR__.'/fixtures/phone-camera-recording-vp8.webm')."\xec\x28\x00\x00".str_repeat("\0",524288);
$input=$fields('video/webm',$video);$input['index']=0;
$first=substr($video,0,VP3_PHONE_RECORD_CHUNK_V1);$last=substr($video,VP3_PHONE_RECORD_CHUNK_V1);
expect_media($send($input,$first)===['next_index'=>1,'submitted'=>false],'a partial video stays unpublished');
$partialStatus=vp3_phone_media_status_v1($pdo,$phone['token'],$resume($input));
expect_media(!$partialStatus['submitted']&&$partialStatus['next_index']===1&&$partialStatus['chunk_hashes']===[hash('sha256',$first)],'recovery identifies the committed prefix after reopening');
expect_media($send($input,$first)===['next_index'=>1,'submitted'=>false],'replayed chunks are acknowledged without duplication');
reject_media(fn()=>$send($input,str_repeat('x',strlen($first))),409);
vp3_phone_sql_v1($pdo,'UPDATE vp3_paired_phone_threads_v1 SET conversation_id=10 WHERE device_id=?',[$phone['device']['id']]);
reject_media(fn()=>$send(array_replace($input,['index'=>1]),$last),409);
reject_media(fn()=>vp3_phone_media_status_v1($pdo,$phone['token'],$resume($input)),409);
vp3_phone_sql_v1($pdo,'UPDATE vp3_paired_phone_threads_v1 SET conversation_id=8 WHERE device_id=?',[$phone['device']['id']]);
expect_media($send(array_replace($input,['index'=>1]),$last)===['next_index'=>2,'submitted'=>true],'reviewed video chunks publish one complete video');
$partial=$fields('video/webm',$video);$send($partial,$first);
$discard=['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation'],'submission_id'=>$partial['submission_id']];
reject_media(fn()=>vp3_phone_media_discard_v1($pdo,$other['token'],$discard),403);
vp3_phone_media_discard_v1($pdo,$phone['token'],$discard);
expect_media((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_media_chunks_v1')->fetchColumn()===0,'discard removes partial staging without deleting submitted assets');
expect_media((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===2,'discard cannot remove published owner media');
$interrupted=$fields('video/webm',$video);$send($interrupted,$first);
$off=vp3_phone_editor_owner_v1($pdo,1,array_replace($permission,['expected_revision'=>1,'enabled'=>false]));
expect_media($off['editor_access']['enabled']===false && (int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_media_chunks_v1')->fetchColumn()===0,'revoking Editor access clears partial uploads');
reject_media(fn()=>$send(array_replace($interrupted,['index'=>1]),$last),403);
reject_media(fn()=>vp3_phone_media_status_v1($pdo,$phone['token'],$resume($interrupted)),403);
vp3_phone_editor_owner_v1($pdo,1,array_replace($permission,['expected_revision'=>2]));
reject_media(fn()=>$send($interrupted,$first),409);
expect_media((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===2,'re-enabling Editor access does not revive an earlier upload');
$next=array_replace($fields('video/webm',$video),['editor_revision'=>3]);$send($next,$first);
vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_devices_v1 SET device_status='revoked' WHERE id=?",[$phone['device']['id']]);
reject_media(fn()=>$send(array_replace($next,['index'=>1]),$last),403);
expect_media((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===2,'revocation stops finalization of an in-flight upload');
expect_media((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE type='phone_editor'")->fetchColumn()===(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn(),'Each committed companion asset has one native owner notification across upload replay');
echo "PHONE_MEDIA_SUBMISSION_V1=PASS\n";
