<?php
declare(strict_types=1);

// Reuse real paired uploads, private files, permissions, retries and saved receipts.
require __DIR__.'/phone-media-submission-v1.php';
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
require_once dirname(__DIR__).'/includes/agent-specialist-catalog-v1.php';
function csrf_token(): string { return 'video-specialist-test'; }
function setting(string $key,mixed $fallback=null): mixed { return $fallback; }
function table_exists(string $table): bool { return schema_metadata_table_exists($GLOBALS['pdo'],$table); }
function current_user(): array { return ['id'=>$GLOBALS['videoOwner']??1]; }
function artist_workspace_v181_scope_id(array $user): int { return 0; }

$user=['id'=>1,'is_active'=>1];$principal=vp3_agent_chat_principal_v380($user,null);
$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']=vp3_catch_up_page_binding_v1($user);
$messages=$pdo->query("SELECT * FROM chat_messages WHERE conversation_id=8 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$photoMessage=(int)$messages[0]['id'];
expect_media(count($messages)===2 && $messages[0]['message']==='Private phone tracking update.'
    && $messages[0]['context_json']==='{"source":"private_phone_tracking"}',
    'ordinary stored history contains no private media title or URL');
$private=vp3_phone_chat_history_v1($pdo,$user,0,8,$messages,[]);
$context=json_decode($private[0]['context_json'],true,512,JSON_THROW_ON_ERROR);
expect_media(str_contains($private[0]['message'],'Video Specialist · High priority')
    && $context['video_submission_v1']['priority']==='high'
    && $context['video_submission_v1']['specialist']==='video'
    && $context['video_submission_v1']['coordinator']==='top_of_mind'
    && $context['canvas_media']['asset_ids']===[(int)$asset['id']],
    'private Chat hydrates the specialist receipt, high priority and secure media canvas');
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();$pdo->exec('PRAGMA query_only=ON');
$signals=vp3_top_of_mind_video_signals_v1($pdo,$user,$principal,0,8);
require_once dirname(__DIR__).'/includes/agent-specialist-creative-v5.php';
$review=static fn($cid)=>vp3_creative_video_page_v5($pdo,['user'=>$user,'agent_id'=>0,'conversation_id'=>$cid,'principal'=>$principal],0);
[$coverage,$inbox]=$review(8);
expect_media($coverage==='ready'&&array_column($inbox,'message_id')===[$signals[0]['message_id']]&&!$review(10)[1]
    &&!str_contains(json_encode($inbox),'editor_url'),'the private Video loop discovers an unassigned clip without exposing a title, URL or photo');
expect_media(count($signals)===2 && $signals[0]['media_type']==='video' && $signals[1]['media_type']==='photo'
    && $signals[1]['message_id']===$photoMessage && $signals[1]['saved_in_chat']===true,
    'Top of Mind projects both saved media types without an open editor or an enabled add-on');
expect_media((int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before,'Top of Mind media reads are read only');
$pdo->exec('PRAGMA query_only=OFF');
$pdo->beginTransaction();
$pdo->prepare("UPDATE vp3_phone_media_reviews_v1 SET state='approved' WHERE asset_id=?")->execute([$signals[0]['asset_id']]);
expect_media(!$review(8)[1],'an approved standalone video leaves the queue without reposting its receipt');
$pdo->rollBack();
expect_media(vp3_video_specialist_submissions_v1($pdo,2,0,8)===[]
    && vp3_video_specialist_submissions_v1($pdo,1,7,8)===[]
    && vp3_video_specialist_submissions_v1($pdo,1,0,10)===[],
    'other owners, agents and conversations receive no submission signals');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>1,'agent'=>0,'participant'=>2,'revision'=>1];
expect_media(!$review(8)[1]&&vp3_top_of_mind_video_signals_v1($pdo,$user,$principal,0,8)===[]
    && vp3_phone_chat_history_v1($pdo,$user,0,8,$messages,[])===$messages,
    'participant views retain content-free history and no high-priority media signals');
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']='stale';
expect_media(vp3_phone_chat_history_v1($pdo,$user,0,8,$messages,[])===$messages,'stale private Chat cannot hydrate a preview');
$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']=vp3_catch_up_page_binding_v1($user);
$pending=vp3_phone_media_announcements_v1($pdo,1,0,8,true);
expect_media(count($pending)===1 && $pending[0]['priority']==='high' && $pending[0]['specialist']==='video'
    && $pending[0]['coordinator']==='top_of_mind' && vp3_phone_media_announcements_v1($pdo,1,0,8,true)===[],
    'Top of Mind claims each saved specialist announcement once');
$video=vp3_specialist_catalog_v1()['video'];
expect_media($video['kind']==='extra' && $video['default_enabled']===false && $video['slot_group']==='video'
    && $video['capability_key']==='specialist.video.access','Video Specialist has its own extra-value slot and capability');
expect_media(vp3_specialist_runtime_access_v1($pdo,$user,'video')['allowed']===false
    && $video['default_activity_mode']==='on_request','legacy execution does not auto-enable the new editing add-on');
expect_media(str_contains(agent_brain_soul_default_v1('video'),'Top of Mind')
    && count(vp3_specialist_operating_outline_v1('video')['sequence'])===3,
    'the registered specialist has complete Soul and operating-outline defaults');
// Receipts older than the current Top of Mind window still hydrate from their exact source.
for($i=0;$i<31;$i++){
    $r=vp3_video_specialist_receive_v1($pdo,1,0,8,'Studio phone','photo','Later media',(int)$asset['id']);
    $pdo->prepare('INSERT INTO vp3_phone_media_submissions_v1(id,owner_user_id,device_id,generation,agent_id,conversation_id,signature,total_bytes,hashes,asset_id,receipt_id,expires_at) VALUES(?,1,?,1,0,8,?,1,?, ?,?,?)')
        ->execute([bin2hex(random_bytes(16)),$phone['device']['id'],str_repeat('a',64),'[]',$asset['id'],$r['assistant_message_id'],time()+3600]);
}
expect_media(vp3_video_specialist_receipt_v1($pdo,1,0,8,$photoMessage)['signal']['message_id']===$photoMessage,
    'older Chat receipts remain available beyond the recent signal limit');
$pdo->prepare('UPDATE user_media_assets SET user_id=2 WHERE id=?')->execute([$asset['id']]);
expect_media(vp3_video_specialist_receipt_v1($pdo,1,0,8,$photoMessage)===null,'a changed source owner immediately invalidates its receipt projection');
$pdo->prepare('UPDATE user_media_assets SET user_id=1 WHERE id=?')->execute([$asset['id']]);
unlink(STONEFELLOW_ROOT.'/'.$asset['file_path']);
$deleted=vp3_phone_chat_history_v1($pdo,$user,0,8,$messages,[]);
$deletedContext=json_decode($deleted[0]['context_json'],true,512,JSON_THROW_ON_ERROR);
expect_media(!isset($deletedContext['canvas_media'],$deletedContext['video_submission_v1']) && $deletedContext['actions']===[]
    && $deleted[0]['message']==='The submitted media is no longer available.',
    'deleted media loses its private preview, links and high-priority signal');
expect_media(vp3_phone_media_announcements_v1($pdo,1,0,8,true)===[],
    'deleted media cannot create a stale foreground announcement');
echo "AGENT_VIDEO_SPECIALIST_V1=PASS\n";
