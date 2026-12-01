<?php
declare(strict_types=1);

require_once __DIR__.'/gmail-email-capture-schema-v1.php';
require_once __DIR__.'/agent-annotation-runtime-v1.php';
require_once __DIR__.'/gmail-email-capture-source-v1.php';
require_once __DIR__.'/gmail-email-capture-input-v1.php';
require_once __DIR__.'/agent-gmail-document-input-v1.php';
require_once __DIR__.'/user-calendar-v1300.php';
require_once __DIR__.'/agent-reminders-v1.php';
require_once __DIR__.'/gmail-email-capture-history-v1.php';
require_once __DIR__.'/gmail-email-capture-chat-v1.php';
require_once __DIR__.'/gmail-email-capture-reply-v1.php';

function gmail_email_capture_row_v1(PDO $pdo,int $owner,int $agent,int $chat,string $id,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM agent_gmail_captures_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?'.($lock&&$pdo->inTransaction()?agent_commerce_lock_pa2($pdo):''));
    $q->execute([$id,$owner,$agent,$chat]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function gmail_email_capture_public_v1(array $row,bool $withResult=true): array
{
    $capture=json_decode(ai_decrypt_secret($row['capture_enc']),true,16,JSON_THROW_ON_ERROR);
    $kind=($capture['kind']??'analysis')==='annotation'?'annotation':'analysis';
    return ['id'=>$row['id'],'kind'=>$kind,'state'=>$row['state'],'reason'=>$row['reason'],
        'mode'=>$capture['mode'],'selected_text'=>$capture['selected_text'],'created_at'=>gmdate('Y-m-d\TH:i:s\Z',intdiv((int)$row['created_epoch'],1000000)),'actions'=>[],
        'note'=>(string)($capture['chat_note']??($kind==='annotation'?($capture['note']??''):'')),'anchor'=>$capture['anchor']??null,
        'result'=>$withResult&&$kind==='analysis'&&$row['state']==='ready'?json_decode(ai_decrypt_secret($row['result_enc']),true,16,JSON_THROW_ON_ERROR):null,
        'received_text'=>$withResult&&$row['state']==='failed'&&$row['answer_enc']!==null?mb_substr(ai_decrypt_secret($row['answer_enc']),0,12000):'',
        'received_response_retained'=>$row['answer_enc']!==null];
}

/** Save an owner's note/highlight in the existing encrypted capture ledger, without inference. */
function gmail_email_capture_annotate_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,array $input,
    Closure $current,?callable $http=null): array
{
    if ($pdo->inTransaction()) throw new LogicException('Save email annotations outside a transaction.');
    $request=$input['request_id']??null;
    if (!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request)) throw new DomainException('Choose a new email annotation request.',422);
    $text=gmail_email_capture_text_v1($input['text']??'',6000);$note=gmail_email_capture_text_v1($input['note']??'',4096);
    $anchor=gmail_email_capture_anchor_v1($input['anchor']??null,$text);
    if ($text===''&&$note===''&&$anchor===null) throw new DomainException('Select an email area or write an annotation note.',422);
    if (!gmail_email_capture_ready_v1($pdo)) throw new DomainException('Run Database Upgrade to save email annotations.',503);
    $mail=gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
    $owner=(int)$user['id'];$agent=(int)($principal['agent_id']??0);$sourceHash=gmail_email_capture_source_hash_v1($source,$agent,$chat);
    $hash=gmail_email_capture_hash_v1([$sourceHash,'annotation',$text,$note,$anchor]);
    $id=substr(gmail_email_capture_hash_v1([$owner,$agent,$chat,$request]),0,32);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$principal,$chat,$source,$current,$mail,$owner,$agent,$sourceHash,$hash,$id,$request,$text,$note,$anchor):array{
        gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
        $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([$owner]);
        $old=gmail_email_capture_row_v1($pdo,$owner,$agent,$chat,$id);
        if ($old) {
            if (!hash_equals($old['source_hash'],$sourceHash)||!hash_equals($old['input_hash'],$hash)) throw new DomainException('This annotation request belongs to a different selection or note.',409);
        } else {
            $origin=$source;unset($origin['expires']);
            $record=['source'=>$origin,'subject'=>$mail['subject'],'from'=>$mail['from'],'kind'=>'annotation','mode'=>'text',
                'selected_text'=>$text,'note'=>$note,'anchor'=>$anchor,'image_sha256'=>null];
            $pdo->prepare("INSERT INTO agent_gmail_captures_v1(id,owner_user_id,agent_id,conversation_id,request_key,source_hash,input_hash,state,capture_enc,lease_epoch,created_epoch,updated_epoch)
                VALUES(?,?,?,?,?,?,?,'saved',?,0,?,?)")
                ->execute([$id,$owner,$agent,$chat,$request,$sourceHash,$hash,ai_encrypt_secret(json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),(int)floor(microtime(true)*1000000),time()]);
            $old=gmail_email_capture_row_v1($pdo,$owner,$agent,$chat,$id);
        }
        gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
        return gmail_email_capture_public_v1($old);
    });
}

/** A bounded foreground analysis, with exactly one consumed physical dispatch claim. */
function gmail_email_capture_analyze_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,array $input,
    Closure $current,?callable $http=null,?callable $model=null): array
{
    if ($pdo->inTransaction()) throw new LogicException('Analyze email outside a transaction.');
    $earlyRequest=$input['request_id']??'';
    $earlyId=is_string($earlyRequest)?substr(gmail_email_capture_hash_v1([(int)$user['id'],(int)($principal['agent_id']??0),$chat,$earlyRequest]),0,32):'';
    if(!gmail_email_capture_ready_v1($pdo)||!gmail_email_capture_row_v1($pdo,(int)$user['id'],(int)($principal['agent_id']??0),$chat,$earlyId))vp3_annotation_require_v1($pdo,$user);
    $mail=gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
    if (!gmail_email_capture_ready_v1($pdo)) throw new DomainException('Run Database Upgrade to enable email area analysis.',503);
    $owner=(int)$user['id'];$agent=(int)($principal['agent_id']??0);
    $sourceHash=gmail_email_capture_source_hash_v1($source,$agent,$chat);
    $request=$input['request_id']??null;
    if (!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request)) throw new DomainException('Choose a new email analysis request.',422);
    $capture=gmail_email_capture_input_v1($input);
    $anchor=gmail_email_capture_anchor_v1($input['anchor']??null,$capture['text']);
    $hashInput=[$sourceHash,$capture['mode'],$capture['text'],hash('sha256',$capture['image'])];
    if ($anchor!==null) $hashInput[]=$anchor; // Preserve exact replay identities of older unanchored analyses.
    $hash=gmail_email_capture_hash_v1($hashInput);
    $id=substr(gmail_email_capture_hash_v1([$owner,$agent,$chat,$request]),0,32);
    $claim=agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$principal,$chat,$current,$owner,$agent,$id,$request,$sourceHash,$hash,$capture,$anchor,$source,$mail):bool{
        $current();agent_connection_email_chat_authority_v1($pdo,$user,$principal,$chat);
        agent_connections_require_grant_v1($pdo,$owner,$source['connection'],'read',$source['grant']);
        $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([$owner]);
        $old=gmail_email_capture_row_v1($pdo,$owner,$agent,$chat,$id);
        if ($old) {
            if (!hash_equals($old['source_hash'],$sourceHash)||!hash_equals($old['input_hash'],$hash)) throw new DomainException('This analysis request belongs to a different selection.',409);
            return false;
        }
        $origin=$source;unset($origin['expires']);
        $record=['source'=>$origin,'subject'=>$mail['subject'],'from'=>$mail['from'],'kind'=>'analysis','mode'=>$capture['mode'],
            'selected_text'=>$capture['text'],'anchor'=>$anchor,'image_sha256'=>$capture['image']===''?null:hash('sha256',$capture['image'])];
        $pdo->prepare("INSERT INTO agent_gmail_captures_v1(id,owner_user_id,agent_id,conversation_id,request_key,source_hash,input_hash,state,capture_enc,lease_epoch,created_epoch,updated_epoch)
            VALUES(?,?,?,?,?,?,?,'preparing',?,?,?,?)")
            ->execute([$id,$owner,$agent,$chat,$request,$sourceHash,$hash,ai_encrypt_secret(json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),time()+180,(int)floor(microtime(true)*1000000),time()]);
        return true;
    });
    if (!$claim) {
        $row=gmail_email_capture_row_v1($pdo,$owner,$agent,$chat,$id);
        return gmail_email_capture_public_v1(gmail_email_capture_expire_v1($pdo,$row));
    }
    $dispatched=false;
    try {
        $annotation=vp3_annotation_job_v1($pdo,$user,false,'annotation-email',$id,true);
        $route=$model===null?agent_gmail_document_cloud_route_v1($pdo,$user,$agent):null;
        $before=static function()use($pdo,$user,$principal,$chat,$source,$current,$http,$model,$route,$id,$owner,$agent,$annotation,&$dispatched):bool{
            $annotation->assertCurrent();
            if ($dispatched) throw new DomainException('This analysis has already been dispatched.',409);
            if ($model===null) agent_gmail_document_cloud_route_v1($pdo,$user,$agent,$route);
            gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
            $q=$pdo->prepare("UPDATE agent_gmail_captures_v1 SET state='dispatched',updated_epoch=? WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND state='preparing' AND lease_epoch>?");
            $q->execute([time(),$id,$owner,$agent,$chat,time()]);
            if ($q->rowCount()!==1) throw new DomainException('The analysis attempt is no longer current.',409);
            return $dispatched=true;
        };
        $zone=is_string($input['timezone']??null)?$input['timezone']:user_calendar_default_timezone_v1300($pdo,$user);
        try {new DateTimeZone($zone);} catch (Throwable) {throw new DomainException('Choose a valid time zone.',422);}
        $prompt=json_encode(['owner_instruction'=>'Analyze only this selected email area. Suggest dates or a product search phrase for review; perform no actions.',
            'selected_text'=>$capture['text'],'mode'=>$capture['mode'],'email'=>['subject'=>$mail['subject'],'from'=>$mail['from'],'received_at_ms'=>$mail['received_at_ms']],
            'current_date'=>(new DateTimeImmutable('now',new DateTimeZone($zone)))->format('Y-m-d'),'timezone'=>$zone],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $control=['_specialist_runtime'=>$annotation,'surface'=>'tool_json','protocol'=>GMAIL_EMAIL_CAPTURE_PROTOCOL_V1,'gmail_email_capture'=>true,'gmail_capture_input'=>$capture,'before_gmail_capture_dispatch'=>$before];
        $service=['service'=>'conversation','stage'=>GMAIL_EMAIL_CAPTURE_PROTOCOL_V1,'agent_id'=>$agent,'conversation_id'=>$chat,'job_key'=>'gmail-capture:'.$id,'background'=>false];
        $images=$capture['mode']==='photo'?[$capture['image']]:[];
        if ($model) $answer=$model($prompt,$service,$control,$images);
        else {
            require_once __DIR__.'/ai-runtime-v100.php';
            $answer=ai_v100_with_service_context($service,static fn()=>ai_generate_chat_response($prompt,[],[],$user,'main_ai',$control,$images));
        }
        $received=is_string($answer['answer']??null)?$answer['answer']:'';
        // Preserve the response before validation and before any source recheck can fail.
        if ($dispatched&&$received!==''&&strlen($received)<=48000) {
            $pdo->prepare("UPDATE agent_gmail_captures_v1 SET answer_enc=?,updated_epoch=? WHERE id=? AND (state='dispatched' OR (state='failed' AND reason='interrupted'))")->execute([ai_encrypt_secret($received),time(),$id]);
        }
        if (!$dispatched||empty($answer['ok'])) throw new DomainException('The model did not return a complete analysis. Check AI usage before starting a new attempt.',503);
        $result=gmail_email_capture_result_v1($received);$annotation->assertCurrent();
        gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
        $pdo->prepare("UPDATE agent_gmail_captures_v1 SET state='ready',reason=NULL,result_enc=?,lease_epoch=0,updated_epoch=? WHERE id=? AND (state='dispatched' OR (state='failed' AND reason='interrupted'))")
            ->execute([ai_encrypt_secret(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),time(),$id]);
    } catch (Throwable $e) {
        $reason=in_array((int)$e->getCode(),[401,403,404,409,419],true)?'source_changed':(!$dispatched?'not_dispatched':($e->getCode()===502?'invalid_response':'analysis_unavailable'));
        $pdo->prepare("UPDATE agent_gmail_captures_v1 SET state='failed',reason=?,lease_epoch=0,updated_epoch=? WHERE id=? AND (state IN ('preparing','dispatched') OR (state='failed' AND reason='interrupted'))")->execute([$reason,time(),$id]);
        throw $e;
    }
    return gmail_email_capture_public_v1(gmail_email_capture_row_v1($pdo,$owner,$agent,$chat,$id));
}

function gmail_email_capture_get_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,string $id,Closure $current,?callable $http=null): array
{
    if (!preg_match('/\A[a-f0-9]{32}\z/D',$id)) throw new DomainException('Choose a saved email analysis.',422);
    gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
    if (!gmail_email_capture_ready_v1($pdo)) throw new DomainException('Run Database Upgrade to enable email area analysis.',503);
    $row=gmail_email_capture_row_v1($pdo,(int)$user['id'],(int)($principal['agent_id']??0),$chat,$id);
    if (!$row||!hash_equals($row['source_hash'],gmail_email_capture_source_hash_v1($source,(int)($principal['agent_id']??0),$chat))) throw new DomainException('This analysis belongs to another email selection.',404);
    return array_replace(gmail_email_capture_chat_capture_v1($pdo,$user,$principal,$chat,gmail_email_capture_expire_v1($pdo,$row)),
        ['actions'=>gmail_email_capture_actions_v1($pdo,$user,$principal,$chat,$source,$id)]);
}

/** An explicit private source-link click rechecks the current native email before returning presentation data. */
function gmail_email_capture_reopen_v1(PDO $pdo,array $user,array $principal,int $chat,string $id,Closure $current,?callable $http=null): array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new DomainException('Choose a saved email analysis.',422);
    if($current()===false)throw new DomainException('Private email access changed.',403);
    agent_connection_email_chat_authority_v1($pdo,$user,$principal,$chat);
    if(!gmail_email_capture_ready_v1($pdo))throw new DomainException('Run Database Upgrade to reopen saved email analyses.',503);
    $row=gmail_email_capture_row_v1($pdo,(int)$user['id'],(int)($principal['agent_id']??0),$chat,$id);
    $origin=$row===null?null:gmail_email_capture_origin_v1($pdo,$user,$principal,$chat,$row);
    if($origin===null)throw new DomainException('This saved email analysis is unavailable in this Chat.',404);
    $source=$origin['source'];$mail=gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http,true);
    $token=gmail_email_capture_source_v1($pdo,$user,$source['connection'],$source['grant'],$mail);
    if($token===null)throw new DomainException('Reopen the original email to view this analysis.',409);
    $result=($origin['kind']??'analysis')==='annotation'?null:gmail_email_capture_result_v1(ai_decrypt_secret((string)$row['result_enc']));
    $capture=array_replace(gmail_email_capture_chat_capture_v1($pdo,$user,$principal,$chat,$row),['result'=>$result,'actions'=>gmail_email_capture_actions_v1($pdo,$user,$principal,$chat,$source,$id)]);
    gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
    return ['message'=>array_intersect_key($mail,array_flip(['subject','from','body','display']))+['capture_source'=>$token], 'capture'=>$capture];
}

/** Explicit reviewed fields use the existing native mutation kernels, with no inference. */
function gmail_email_capture_save_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,string $action,array $input,Closure $current,?callable $http=null): array
{
    if (!in_array($action,['calendar','reminder'],true)) throw new DomainException('Choose a calendar event or reminder.',422);
    $mail=gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
    if (!gmail_email_capture_ready_v1($pdo)) throw new DomainException('Run Database Upgrade to save email actions.',503);
    $capture=gmail_email_capture_action_capture_v1($pdo,$user,$principal,$chat,$source,$input);
    $text=gmail_email_capture_text_v1($input['text']??'',6000);
    $fields=$input['fields']??null;
    if (!is_array($fields)||array_is_list($fields)) throw new DomainException('Review the event or reminder details.',422);
    $title=gmail_email_capture_text_v1($fields['title']??'',190);
    if ($title==='') throw new DomainException('Enter an event or reminder title.',422);
    try {$ownerNotes=gmail_email_capture_text_v1(array_key_exists('notes',$fields)?$fields['notes']:'',4000);}
    catch (DomainException $e) {throw new DomainException('Enter plain-text notes up to 4,000 characters.',422,$e);}
    // An omitted or blank note must replay the legacy native effect, not create another one.
    if ($ownerNotes==='') unset($fields['notes']);else $fields['notes']=$ownerNotes;
    foreach ($fields as $field=>$value) if (!is_string($value)||mb_strlen($value)>($field==='notes'?4000:1000)) throw new DomainException('Enter plain-text event or reminder details.',422);
    $zone=gmail_email_capture_text_v1($fields['timezone']??'',80);
    try {new DateTimeZone($zone);} catch (Throwable) {throw new DomainException('Choose a valid time zone.',422);}
    $sourceKey=gmail_email_capture_source_hash_v1($source,(int)($principal['agent_id']??0),$chat);
    $notes='Source email: '.$mail['subject']."\nFrom: ".$mail['from']."\nGmail message: ".$mail['message_id']."\nSelected email text:\n".$text;
    if ($ownerNotes!=='') $notes.="\n\nOwner notes:\n".$ownerNotes;
    $key=gmail_email_capture_hash_v1([$sourceKey,$action,$title,$zone,$fields,$text]);
    $request=$input['request_id']??null;
    $guard=static function()use($pdo,$user,$principal,$chat,$source,$current):void{
        if ($current()===false) throw new DomainException('Private email access changed.',403);
        agent_connection_email_chat_authority_v1($pdo,$user,$principal,$chat);
        $c=agent_connections_require_grant_v1($pdo,(int)$user['id'],$source['connection'],'read',$source['grant']);
        if ($c['client_fingerprint']!==$source['fingerprint']||$c['account_email']!==$source['account']) throw new DomainException('The email account changed.',409);
    };
    if ($action==='calendar') {
        if (!has_permission('account.access',$user)) throw new DomainException('Calendar access is unavailable.',403);
        if (array_diff(array_keys($fields),['title','timezone','date','start_time','end_date','end_time','location','notes'])) throw new DomainException('Review the calendar fields.',422);
        if (mb_strlen($notes)>10000) throw new DomainException('Shorten the selected email text or notes to keep the calendar description within 10,000 characters.',422);
        try {user_calendar_local_range_v1300($fields,$zone);} catch (RuntimeException $e) {throw new DomainException($e->getMessage(),422,$e);}
        $saved=section12_owner_transaction($pdo,(int)$user['id'],static function()use($pdo,$user,$principal,$chat,$source,$capture,$fields,$title,$zone,$notes,$key,$guard,$request):array{
            $guard();unset($fields['notes']);$event=user_calendar_create_local_event_v1300($pdo,$user,array_replace($fields,['title'=>$title,'timezone'=>$zone,'description'=>$notes]),'user',null,'gmail-capture:'.$key);
            $receipt=gmail_email_capture_record_action_v1($pdo,$user,$principal,$chat,$source,$capture,$key,'calendar',(int)$event['id']);
            $card=gmail_email_capture_chat_finish_action_v1($pdo,$user,$principal,$chat,$source,$capture,$request,$receipt);
            $guard();return ['id'=>(int)$event['id'],'action'=>$receipt]+$card;
        });
        return ['kind'=>'calendar']+$saved+['message'=>'Calendar event saved.','source'=>['subject'=>$mail['subject'],'from'=>$mail['from']]];
    }
    if (array_diff(array_keys($fields),['title','timezone','start_local','notes'])) throw new DomainException('Review the reminder fields.',422);
    if (!reminder_ready_v1($pdo)) throw new DomainException('Run Database Upgrade to enable reminders.',503);
    $schedule=['title'=>$title,'timezone'=>$zone,'start_local'=>$fields['start_local']??'','recurrence'=>'none','delivery'=>'both'];
    reminder_schedule_v1($schedule,reminder_now_v1());
    $origin=['connection'=>$source['connection'],'message'=>$source['message'],'thread'=>$source['thread'],'revision'=>$source['revision'],
        'subject'=>$mail['subject'],'from'=>$mail['from'],'selected_text'=>$text];
    if ($ownerNotes!=='') $origin+=['notes'=>$ownerNotes,'source_hash'=>$sourceKey];
    $result=agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$principal,$chat,$source,$capture,$key,$schedule,$notes,$guard,$origin,$request):array{
        $guard();$r=reminder_execute_locked_v1($pdo,(int)$user['id'],'cloud:'.$chat,'gmail-capture:'.$key,json_encode([$schedule,$notes],JSON_THROW_ON_ERROR),['operation'=>'create','schedule'=>$schedule],[],$chat,null,$schedule['timezone']);
        // Keep provenance in the canonical receipt, without adding a second reminder ledger.
        if (!isset($r['email_capture_source_enc'])) {
            $r['email_capture_source_enc']=ai_encrypt_secret(json_encode($origin,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            $pdo->prepare('UPDATE agent_reminder_turns_v1 SET result_json=? WHERE owner_user_id=? AND thread_key=? AND request_key=?')
                ->execute([json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(int)$user['id'],'cloud:'.$chat,'gmail-capture:'.$key]);
        }
        $id=(int)($r['tool_receipt']['record_id']??0);
        $receipt=gmail_email_capture_record_action_v1($pdo,$user,$principal,$chat,$source,$capture,$key,'reminder',$id);
        $card=gmail_email_capture_chat_finish_action_v1($pdo,$user,$principal,$chat,$source,$capture,$request,$receipt);
        $guard();return ['id'=>$id,'message'=>$r['answer'],'action'=>$receipt]+$card;
    });
    return ['kind'=>'reminder']+$result+['source'=>['subject'=>$mail['subject'],'from'=>$mail['from']]];
}
