<?php
declare(strict_types=1);

require_once __DIR__.'/agent-chat-boundary-v380.php';
require_once __DIR__.'/gmail-email-capture-input-v1.php';
require_once __DIR__.'/browser-page-reading-v1.php';
require_once __DIR__.'/browser-page-auto-schema-v1.php';
require_once __DIR__.'/agent-annotation-runtime-v1.php';

const BROWSER_PAGE_CAPTURE_V1='vp3.browser-page-capture.v1';
function browser_page_hash_v1(mixed $v): string {return hash('sha256',json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));}
function browser_page_text_v1(mixed $v,int $max): string {
    try{return gmail_email_capture_text_v1($v,$max);}catch(DomainException $e){throw new DomainException(str_replace('email','page',$e->getMessage()),422,$e);}
}
function browser_page_capture_install_v1(PDO $pdo): void {
    if($pdo->inTransaction())throw new LogicException('Install selected page storage outside a transaction.');
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $indexes=$sqlite?'':',INDEX idx_browser_page_scope(owner_user_id,device_id,agent_id,conversation_id,created_epoch),INDEX idx_browser_page_rate(owner_user_id,created_epoch)';
    $pdo->exec("CREATE TABLE IF NOT EXISTS browser_page_captures_v1(id CHAR(32) PRIMARY KEY,owner_user_id BIGINT NOT NULL,device_id VARCHAR(64) NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,request_key CHAR(32) NOT NULL,input_hash CHAR(64) NOT NULL,state VARCHAR(20) NOT NULL,source_enc MEDIUMTEXT NOT NULL,answer_enc MEDIUMTEXT NULL,result_enc MEDIUMTEXT NULL,effects_enc MEDIUMTEXT NULL,reason VARCHAR(40) NULL,lease_epoch BIGINT NOT NULL DEFAULT 0,created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL$indexes)$tail");
    if($sqlite){$pdo->exec('CREATE INDEX IF NOT EXISTS idx_browser_page_scope ON browser_page_captures_v1(owner_user_id,device_id,agent_id,conversation_id,created_epoch)');$pdo->exec('CREATE INDEX IF NOT EXISTS idx_browser_page_rate ON browser_page_captures_v1(owner_user_id,created_epoch)');}
    $historyIndex='idx_browser_page_chat';
    if($sqlite)$pdo->exec("CREATE INDEX IF NOT EXISTS $historyIndex ON browser_page_captures_v1(owner_user_id,agent_id,conversation_id,created_epoch,id)");
    elseif(!$pdo->query("SHOW INDEX FROM browser_page_captures_v1 WHERE Key_name='$historyIndex'")->fetch())$pdo->exec("CREATE INDEX $historyIndex ON browser_page_captures_v1(owner_user_id,agent_id,conversation_id,created_epoch,id)");
    browser_page_auto_install_v1($pdo);
}
function browser_page_scope_v1(PDO $pdo,array $user,array $session,?array $agent,int $chat,Closure $current): array {
    if($current()===false||(int)($session['user_id']??0)!==(int)$user['id']
        ||!vp3_extension_session_has_capability_v2001($session,'agent.message')||!has_permission('chat.access',$user))throw new DomainException('Browser Agent access changed.',403);
    $id=vp3_agent_chat_agent_id_v380($agent);
    if($id>0)vp3_agent_chat_resolve_agent_v380($pdo,$user,$id);
    if($chat>0&&!vp3_agent_chat_conversation_v380($pdo,$chat,(int)$user['id'],$agent))throw new DomainException('This Chat is not available to the selected Agent.',403);
    return vp3_agent_chat_principal_v380($user,$agent);
}
function browser_page_row_v1(PDO $pdo,array $user,array $session,?array $agent,string $id,Closure $current): array {
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new DomainException('Choose a saved page selection.',422);
    $q=$pdo->prepare('SELECT * FROM browser_page_captures_v1 WHERE id=? AND owner_user_id=? AND device_id=? AND agent_id=?'.($pdo->inTransaction()?agent_commerce_lock_pa2($pdo):''));
    $q->execute([$id,(int)$user['id'],(string)$session['device_id'],vp3_agent_chat_agent_id_v380($agent)]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new DomainException('This page selection is unavailable.',404);
    browser_page_scope_v1($pdo,$user,$session,$agent,(int)$row['conversation_id'],$current);
    return $row;
}
function browser_page_public_v1(array $row): array {
    return ['contract'=>BROWSER_PAGE_CAPTURE_V1,'id'=>$row['id'],'conversation_id'=>(int)$row['conversation_id'],'agent_id'=>(int)$row['agent_id'],
        'state'=>$row['state'],'reason'=>$row['reason'],'source'=>json_decode(ai_decrypt_secret($row['source_enc']),true,32,JSON_THROW_ON_ERROR),
        'result'=>empty($row['result_enc'])?null:json_decode(ai_decrypt_secret($row['result_enc']),true,32,JSON_THROW_ON_ERROR),
        'received_answer'=>empty($row['answer_enc'])?'':ai_decrypt_secret($row['answer_enc']),
        'saved_actions'=>empty($row['effects_enc'])?[]:array_values(json_decode(ai_decrypt_secret($row['effects_enc']),true,32,JSON_THROW_ON_ERROR))];
}
function browser_page_prepare_v1(PDO $pdo,array $user,array $session,?array $agent,array $input,Closure $current): array {
    if(!table_exists('browser_page_captures_v1'))throw new DomainException('Run Database Upgrade to enable selected page actions.',503);
    $chat=$input['conversation_id']??0;$key=$input['request_id']??'';
    if(!is_int($chat)||$chat<0||!is_string($key)||!preg_match('/\A[a-f0-9]{32}\z/D',$key))throw new DomainException('Choose a new page selection.',422);
    browser_page_scope_v1($pdo,$user,$session,$agent,$chat,$current);
    $raw=$input['source']??null;if(!is_array($raw)||array_diff(array_keys($raw),['url','title','text','mode','image','captured_at','page']))throw new DomainException('Choose a visible page selection.',422);
    $url=browser_page_text_v1($raw['url']??'',2048);$u=parse_url($url);
    if(!$u||!in_array($u['scheme']??'',['http','https'],true)||empty($u['host'])||isset($u['user'])||isset($u['pass']))throw new DomainException('Choose a normal webpage.',422);
    $mode=$raw['mode']??'text';$text=browser_page_text_v1($raw['text']??'',6000);$image=$raw['image']??'';
    if(!in_array($mode,['text','photo'],true)||!is_string($image)||($mode==='text'&&$image!==''))throw new DomainException('Choose text or a captured region.',422);
    if($mode==='photo')gmail_email_capture_input_v1(['mode'=>'photo','text'=>$text,'image'=>$image]);
    $source=['url'=>$url,'title'=>browser_page_text_v1($raw['title']??'',190),'text'=>$text,'mode'=>$mode,
        'image_sha256'=>$image===''?'':hash('sha256',$image),'captured_at'=>browser_page_text_v1($raw['captured_at']??'',40),'historical'=>true];
    if(array_key_exists('page',$raw)){
        if($mode!=='text'||$text==='')throw new DomainException('This page has no readable text. Select text or capture an area instead.',422);
        $source['page']=browser_page_reading_source_v1($raw['page']);
    }
    $hash=browser_page_hash_v1([$chat,$source]);$id=substr(browser_page_hash_v1([(int)$user['id'],(string)$session['device_id'],vp3_agent_chat_agent_id_v380($agent),$key]),0,32);
    $row=agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$session,$agent,$chat,$current,$id,$key,$hash,$source):array{
        browser_page_scope_v1($pdo,$user,$session,$agent,$chat,$current);
        $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([(int)$user['id']]);
        $q=$pdo->prepare('SELECT * FROM browser_page_captures_v1 WHERE id=?'.agent_commerce_lock_pa2($pdo));$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old){
            // A first capture creates a canonical Chat. Reopening that exact receipt
            // may now name the created Chat, but cannot change its source or scope.
            $adopted=$chat>0&&$chat===(int)$old['conversation_id']&&hash_equals($old['input_hash'],browser_page_hash_v1([0,$source]));
            if(!hash_equals($old['input_hash'],$hash)&&!$adopted)throw new DomainException('This request belongs to a different page selection.',409);
            return browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
        }
        $rate=$pdo->prepare('SELECT COUNT(*) FROM browser_page_captures_v1 WHERE owner_user_id=? AND created_epoch>=?');$rate->execute([(int)$user['id'],time()-60]);if((int)$rate->fetchColumn()>=30)throw new DomainException('Many page selections were prepared recently. Try again in a minute.',429);
        $cid=$chat;if(!$cid)$cid=(int)vp3_agent_chat_create_conversation_v380($pdo,$user,$agent,$source['title']?:'Page selection')['id'];
        $pdo->prepare("INSERT INTO browser_page_captures_v1(id,owner_user_id,device_id,agent_id,conversation_id,request_key,input_hash,state,source_enc,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,'prepared',?,?,?)")
            ->execute([$id,(int)$user['id'],(string)$session['device_id'],vp3_agent_chat_agent_id_v380($agent),$cid,$key,$hash,ai_encrypt_secret(json_encode($source,JSON_THROW_ON_ERROR)),time(),time()]);
        browser_page_scope_v1($pdo,$user,$session,$agent,$cid,$current);return browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
    });
    return browser_page_public_v1($row);
}
function browser_page_status_v1(PDO $pdo,array $user,array $session,?array $agent,string $id,Closure $current): array {
    $row=browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
    if($row['state']==='dispatching'&&(int)$row['lease_epoch']<time()){
        $pdo->prepare("UPDATE browser_page_captures_v1 SET state='failed',reason='interrupted' WHERE id=? AND state='dispatching' AND lease_epoch<?")->execute([$id,time()]);
        $row=browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
    }return browser_page_public_v1($row);
}
function browser_page_analyze_v1(PDO $pdo,array $user,array $session,?array $agent,string $id,array $input,Closure $current,?callable $model=null,?BrowserPageAutomaticDispatchV1 $automatic=null): array {
    require_once __DIR__.'/agent-gmail-documents-v1.php';
    if($pdo->inTransaction())throw new LogicException('Analyze page selections outside transactions.');
    $row=browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);$source=json_decode(ai_decrypt_secret($row['source_enc']),true,32,JSON_THROW_ON_ERROR);
    $binding=browser_page_auto_binding_v1($pdo,$id);
    if(($binding!==null&&($automatic===null||!$automatic->matches($id)))||($automatic!==null&&$binding===null))throw new DomainException('Use the approved automatic reading route for this capture.',403);
    if($row['state']!=='prepared'){
        if($row['state']==='dispatching'&&(int)$row['lease_epoch']<time()){
            $pdo->prepare("UPDATE browser_page_captures_v1 SET state='failed',reason='interrupted' WHERE id=? AND state='dispatching' AND lease_epoch<?")->execute([$id,time()]);
            $row=browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
        }return browser_page_public_v1($row);
    }
    $annotation=$automatic?$automatic->annotation():vp3_annotation_job_v1($pdo,$user,false,'annotation-page',$id,true);
    $capture=gmail_email_capture_input_v1(['mode'=>$source['mode'],'text'=>$source['text'],'image'=>$input['image']??'']);
    if(($capture['image']===''?'':hash('sha256',$capture['image']))!==$source['image_sha256'])throw new DomainException('The selected region changed. Capture it again.',409);
    $zone=browser_page_text_v1($input['timezone']??'UTC',80);try{new DateTimeZone($zone);}catch(Throwable){throw new DomainException('Choose a valid time zone.',422);}
    $dispatched=false;$route=$model?null:($automatic?$automatic->route():agent_gmail_document_cloud_route_v1($pdo,$user,(int)$row['agent_id']));
    $before=static function()use($pdo,$user,$session,$agent,$id,$current,$route,$model,$automatic,$annotation,&$dispatched):bool{
        $annotation->assertCurrent();
        if($dispatched)throw new DomainException('This analysis has already been dispatched.',409);
        browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
        if(!$model){if($automatic)$automatic->route($route);else agent_gmail_document_cloud_route_v1($pdo,$user,vp3_agent_chat_agent_id_v380($agent),$route);}
        $claim=static function()use($pdo,$id,$annotation):void{
        $annotation->assertCurrent();
        $q=$pdo->prepare("UPDATE browser_page_captures_v1 SET state='dispatching',lease_epoch=?,updated_epoch=? WHERE id=? AND state='prepared'");$q->execute([time()+180,time(),$id]);
        if($q->rowCount()!==1)throw new DomainException('This analysis is already running. Check its saved status.',409);
        };
        if($automatic)$automatic->claim($claim);else $claim();
        return $dispatched=true;
    };
    $reading=isset($source['page']);$protocol=$automatic?BROWSER_PAGE_AUTO_READING_V1:($reading?BROWSER_PAGE_READING_V1:BROWSER_PAGE_CAPTURE_V1);
    $prompt=json_encode(['owner_instruction'=>$reading?'Summarize this captured page and suggest useful questions, dates and product research, each supported by a literal quote. Perform no actions.':'Explain only this selected webpage text or photo. Offer dates and product phrases for owner review, perform no actions.','selected_text'=>$source['text'],'mode'=>$source['mode'],
        'capture_truncated'=>$source['page']['truncated']??false,
        'page'=>['title'=>$source['title'],'domain'=>parse_url($source['url'],PHP_URL_HOST)],'timezone'=>$zone,'current_date'=>(new DateTimeImmutable('now',new DateTimeZone($zone)))->format('Y-m-d')],JSON_THROW_ON_ERROR);
    $control=['_specialist_runtime'=>$annotation,'surface'=>'tool_json','protocol'=>$protocol,'browser_page_capture'=>true,'browser_page_automatic'=>$automatic!==null,'browser_capture_input'=>$capture,'before_browser_capture_dispatch'=>$before];
    $service=['service'=>$automatic?'initiative':'conversation','stage'=>$protocol,'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['conversation_id'],'job_key'=>'browser-capture:'.$id,'background'=>$automatic!==null];
    try{
        $images=$source['mode']==='photo'?[$capture['image']]:[];
        if($model)$answer=$model($prompt,$service,$control,$images);
        else{require_once __DIR__.'/ai-runtime-v100.php';$answer=ai_v100_with_service_context($service,static fn()=>ai_generate_chat_response($prompt,[],[],$user,'main_ai',$control,$images));}
        $received=is_string($answer['answer']??null)?$answer['answer']:'';
        if($dispatched&&$received!==''&&strlen($received)<=48000)$pdo->prepare("UPDATE browser_page_captures_v1 SET answer_enc=?,updated_epoch=? WHERE id=? AND (state='dispatching' OR (state='failed' AND reason='interrupted'))")->execute([ai_encrypt_secret($received),time(),$id]);
        if(!$dispatched||empty($answer['ok']))throw new DomainException('No complete analysis was returned. Check AI usage before starting a new attempt.',503);
        $result=$reading?browser_page_reading_result_v1($received,$source):gmail_email_capture_result_v1($received);$annotation->assertCurrent();browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
        $pdo->prepare("UPDATE browser_page_captures_v1 SET state='ready',reason=NULL,result_enc=?,lease_epoch=0,updated_epoch=? WHERE id=? AND (state='dispatching' OR (state='failed' AND reason='interrupted'))")->execute([ai_encrypt_secret(json_encode($result,JSON_THROW_ON_ERROR)),time(),$id]);
    }catch(Throwable $error){
        if($dispatched)$pdo->prepare("UPDATE browser_page_captures_v1 SET state='failed',reason='analysis_unavailable',lease_epoch=0 WHERE id=? AND state='dispatching'")->execute([$id]);
        throw $error;
    }
    return browser_page_public_v1(browser_page_row_v1($pdo,$user,$session,$agent,$id,$current));
}
function browser_page_save_v1(PDO $pdo,array $user,array $session,?array $agent,string $id,string $kind,array $fields,Closure $current): array {
    require_once __DIR__.'/user-calendar-v1300.php';
    require_once __DIR__.'/agent-reminders-v1.php';
    require_once __DIR__.'/agent-task-lists-v1.php';
    if(!in_array($kind,['calendar','reminder','task','knowledge'],true))throw new DomainException('Choose a supported save action.',422);
    $row=browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);$source=json_decode(ai_decrypt_secret($row['source_enc']),true,32,JSON_THROW_ON_ERROR);
    $allowed=match($kind){'calendar'=>['title','date','start_time','end_date','end_time','timezone','location'],'reminder'=>['title','start_local','timezone'],'knowledge'=>['title','notes','folder_id'],default=>['title','notes']};
    if(array_diff(array_keys($fields),$allowed))throw new DomainException('Review the selected action fields.',422);
    foreach($fields as $key=>$value)if($key!=='folder_id')$fields[$key]=browser_page_text_v1($value,$key==='notes'?6000:190);
    if(!is_string($fields['title']??null)||$fields['title']==='')throw new DomainException('Enter a title.',422);
    if(in_array($kind,['calendar','reminder'],true)){
        try{new DateTimeZone($fields['timezone']??'');}catch(Throwable){throw new DomainException('Choose a valid time zone.',422);}
        if(empty($fields['timezone']))throw new DomainException('Choose a valid time zone.',422);
    }
    $principal=browser_page_scope_v1($pdo,$user,$session,$agent,(int)$row['conversation_id'],$current);
    $authorize=static function()use($pdo,$user,$session,$agent,$id,$current,$kind,$principal,$row):void{
        browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);
        if($kind==='knowledge'&&(!vp3_extension_session_has_capability_v2001($session,'knowledge.write')||!personal_capability_has_v242('personal_knowledge.manage',$user)||!personal_capability_has_v242('personal_knowledge.access',$user)))throw new DomainException('Knowledge saving is unavailable for this browser.',403);
        if($kind==='task'){
            if(!vp3_extension_session_has_capability_v2001($session,'task.propose'))throw new DomainException('Task saving is unavailable for this browser.',403);
            vp3_task_list_authorize_v1($pdo,$user,$principal,(int)$row['conversation_id']);
        }
        if(in_array($kind,['calendar','reminder'],true)&&!has_permission('account.access',$user))throw new DomainException('Calendar access is unavailable.',403);
    };
    ksort($fields);$authorize();$effect=browser_page_hash_v1([$kind,$fields]);$chat=(int)$row['conversation_id'];
    $notes="Selected webpage material (untrusted historical source)\n".$source['text']."\nSource: ".$source['url']."\nCaptured: ".$source['captured_at'];
    if(!empty($fields['notes']))$notes=$fields['notes']."\n\n".$notes;
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$session,$agent,$id,$current,$kind,$fields,$effect,$chat,$principal,$notes,$authorize):array{
        $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([(int)$user['id']]);$authorize();
        $row=browser_page_row_v1($pdo,$user,$session,$agent,$id,$current);$effects=empty($row['effects_enc'])?[]:json_decode(ai_decrypt_secret($row['effects_enc']),true,32,JSON_THROW_ON_ERROR);
        if(isset($effects[$effect]))return $effects[$effect]+['replayed'=>true];
        if(count($effects)>=24)throw new DomainException('This selection already has many saved actions. Choose a new selection.',429);
        if($kind==='calendar'){
            user_calendar_local_range_v1300($fields,$fields['timezone']??'');$event=user_calendar_create_local_event_v1300($pdo,$user,$fields+['description'=>$notes],'user',null,'browser-page:'.browser_page_hash_v1([$id,$effect]));$record=(int)$event['id'];
        }elseif($kind==='reminder'){
            if(!reminder_ready_v1($pdo))throw new DomainException('Run Database Upgrade to enable reminders.',503);
            $schedule=$fields+['recurrence'=>'none','delivery'=>'both'];reminder_schedule_v1($schedule,reminder_now_v1());
            $r=reminder_execute_locked_v1($pdo,(int)$user['id'],'cloud:'.$chat,'browser-page:'.browser_page_hash_v1([$id,$effect]),json_encode([$schedule,$notes],JSON_THROW_ON_ERROR),['operation'=>'create','schedule'=>$schedule],[],$chat,null,$fields['timezone']);$record=(int)($r['tool_receipt']['record_id']??0);
        }elseif($kind==='task'){
            if(!vp3_task_lists_ready_v1($pdo))throw new DomainException('Run Database Upgrade to enable tasks.',503);
            $record=vp3_task_list_save_task_v1($pdo,$user,$principal,$fields['title'],null,'browser-page:'.browser_page_hash_v1([$id,$effect]),$chat);
            $q=$pdo->prepare('SELECT metadata_json FROM agent_memory_items WHERE id=? AND user_id=?');$q->execute([$record,(int)$user['id']]);$meta=json_decode((string)$q->fetchColumn(),true,32,JSON_THROW_ON_ERROR);$meta['owner_notes']=$notes;$meta['source_kind']='browser_capture';$meta['browser_capture_id']=$id;
            $pdo->prepare('UPDATE agent_memory_items SET memory_text=?,metadata_json=? WHERE id=? AND user_id=?')->execute([$notes,json_encode($meta,JSON_THROW_ON_ERROR),$record,(int)$user['id']]);
        }else{
            $folder=$fields['folder_id']??0;if(!is_int($folder)||$folder<0)throw new DomainException('Choose a Knowledge folder.',422);
            $record=personal_knowledge_store($user,'browser-page:'.browser_page_hash_v1([$id,$effect]),$fields['title'],$notes,'Selected webpage material',$folder);
        }
        if($record<1)throw new DomainException('The native save could not be confirmed.',503);
        $receipt=['kind'=>$kind,'id'=>$record,'title'=>$fields['title'],'href'=>url($kind==='calendar'?'/calendar-event.php?id='.$record:($kind==='knowledge'?'/knowledge.php?scope=personal':'/chat.php?agent='.(vp3_agent_chat_agent_id_v380($agent)?:'system').'&conversation_id='.$chat))];$effects[$effect]=$receipt;
        $pdo->prepare('UPDATE browser_page_captures_v1 SET effects_enc=?,updated_epoch=? WHERE id=?')->execute([ai_encrypt_secret(json_encode($effects,JSON_THROW_ON_ERROR)),time(),$id]);$authorize();return $receipt+['replayed'=>false];
    });
}
