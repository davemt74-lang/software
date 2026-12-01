<?php
declare(strict_types=1);

/** Gmail source cards reuse the encrypted capture and native action ledgers. Loading performs no DDL. */
function gmail_email_capture_chat_principal_v1(PDO $pdo,array $user,int $agent): array
{
    return vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($pdo,$user,$agent));
}

function gmail_email_capture_chat_identity_v1(array $user,int $agent,int $chat,string $capture,int $message=0): array
{
    return ['capture_id'=>$capture,'chat_message_id'=>$message,'owner_user_id'=>(int)$user['id'],'agent_id'=>$agent,'conversation_id'=>$chat];
}

function gmail_email_capture_chat_card_row_v1(PDO $pdo,array $user,int $agent,int $chat,string $capture,bool $lock=false): ?array
{
    $q=$pdo->prepare("SELECT * FROM agent_gmail_capture_actions_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND capture_id=? AND kind='card' LIMIT 1".($lock&&$pdo->inTransaction()?agent_commerce_lock_pa2($pdo):''));
    $q->execute([(int)$user['id'],$agent,$chat,$capture]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** IDs are useful only after scope, source-hash and current native grant checks. */
function gmail_email_capture_chat_resolve_v1(PDO $pdo,array $user,int $agent,int $chat,string $capture,
    ?Closure $current=null,bool $verifyMail=false,?callable $http=null,bool $withActions=true,bool $lock=false,bool $readOnly=false): array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$capture))throw new DomainException('Choose a saved email capture.',422);
    $principal=gmail_email_capture_chat_principal_v1($pdo,$user,$agent);$current??=static fn():bool=>true;
    if($current()===false)throw new DomainException('Private email access changed.',403);
    agent_connection_email_chat_authority_v1($pdo,$user,$principal,$chat);
    if(!gmail_email_capture_ready_v1($pdo))throw new DomainException('Run Database Upgrade to use email capture cards.',503);
    $row=gmail_email_capture_row_v1($pdo,(int)$user['id'],$agent,$chat,$capture,$lock);
    $origin=$row===null?null:gmail_email_capture_origin_v1($pdo,$user,$principal,$chat,$row,$lock||!$readOnly);
    if($origin===null)throw new DomainException('This email capture is unavailable in this Chat.',404);
    if($verifyMail)gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$origin['source'],$current,$http);
    $saved=json_decode(ai_decrypt_secret($row['capture_enc']),true,24,JSON_THROW_ON_ERROR);
    $reading=$row;
    if(isset($saved['chat_reading_id'])){
        $reading=gmail_email_capture_chat_reading_v1($pdo,$user,$principal,$chat,$row,$saved['chat_reading_id'],$lock);
    }
    $value=gmail_email_capture_public_v1($row);$result=($reading['state']??null)==='ready'
        ?gmail_email_capture_result_v1(ai_decrypt_secret((string)$reading['result_enc'])):null;
    $readable=is_array($result)&&$result['coverage']!=='unreadable';
    $mapping=gmail_email_capture_chat_card_row_v1($pdo,$user,$agent,$chat,$capture,$lock);$message=0;
    if($mapping&&hash_equals($row['source_hash'],$mapping['source_hash'])){
        $q=$pdo->prepare("SELECT id,context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'"
            .($lock&&$pdo->inTransaction()?agent_commerce_lock_pa2($pdo):''));
        $q->execute([(int)$mapping['record_id'],$chat,(int)$user['id']]);$native=$q->fetch(PDO::FETCH_ASSOC);
        $context=$native?json_decode((string)$native['context_json'],true):null;
        if(is_array($context)&&($context['source']??null)==='gmail_capture_card_v1'&&($context['gmail_capture_id']??null)===$capture)$message=(int)$native['id'];
    }
    $card=gmail_email_capture_chat_identity_v1($user,$agent,$chat,$capture,$message)+[
        'id'=>$capture,'available'=>true,'historical'=>true,'subject'=>gmail_email_capture_text_v1($saved['subject']??'',1000),
        'from'=>gmail_email_capture_text_v1($saved['from']??'',1000),'selected_text'=>$value['selected_text'],
        'note'=>gmail_email_capture_text_v1($saved['chat_note']??($saved['note']??''),4096),
        'mode'=>$result===null?$value['mode']:json_decode(ai_decrypt_secret($reading['capture_enc']),true,24,JSON_THROW_ON_ERROR)['mode'],
        'summary'=>$readable?$result['summary']:'','extracted_text'=>$readable?$result['extracted_text']:'',
        'coverage'=>$result['coverage']??null,'created_at'=>$value['created_at'],
        'actions'=>$withActions?gmail_email_capture_actions_v1($pdo,$user,$principal,$chat,$origin['source'],$capture):[]];
    $card['source_revision']=gmail_email_capture_hash_v1(array_intersect_key($card,array_flip(['subject','from','selected_text','note','mode','summary','extracted_text','coverage'])));
    $parts=['Source email: '.$card['subject'],'From: '.$card['from']];
    foreach(['selected_text'=>'Selected email text','note'=>'Owner annotation','summary'=>'Saved interpretation','extracted_text'=>'Text read from the captured area'] as $key=>$label)
        if($card[$key]!=='')$parts[]=$label.":\n".$card[$key];
    gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$origin['source'],$current,false);
    return ['card'=>$card,'context'=>implode("\n\n",$parts),'source'=>$origin['source']];
}

/** A later paid reading can enrich one existing selection, never another area or source. */
function gmail_email_capture_chat_reading_v1(PDO $pdo,array $user,array $principal,int $chat,array $base,mixed $id,bool $lock=false): array
{
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new DomainException('Choose the saved reading for this selection.',422);
    $reading=gmail_email_capture_row_v1($pdo,(int)$user['id'],(int)$principal['agent_id'],$chat,$id,$lock);
    if(!$reading||$reading['state']!=='ready'||!hash_equals($base['source_hash'],$reading['source_hash']))
        throw new DomainException('This reading belongs to another email selection.',409);
    $a=json_decode(ai_decrypt_secret($base['capture_enc']),true,24,JSON_THROW_ON_ERROR);
    $b=json_decode(ai_decrypt_secret($reading['capture_enc']),true,24,JSON_THROW_ON_ERROR);
    if(($a['selected_text']??null)!==($b['selected_text']??null)||(($a['anchor']??null)!==null&&($a['anchor']??null)!==($b['anchor']??null))
        ||(($a['selected_text']??'')===''&&($a['anchor']??null)===null&&$base['id']!==$id))
        throw new DomainException('This reading belongs to another selected area.',409);
    return $reading;
}

function gmail_email_capture_chat_capture_v1(PDO $pdo,array $user,array $principal,int $chat,array $row): array
{
    $capture=gmail_email_capture_public_v1($row);$saved=json_decode(ai_decrypt_secret($row['capture_enc']),true,24,JSON_THROW_ON_ERROR);
    if(isset($saved['chat_reading_id']))$capture['reading']=gmail_email_capture_public_v1(gmail_email_capture_chat_reading_v1($pdo,$user,$principal,$chat,$row,$saved['chat_reading_id']));
    return $capture;
}

/** Preparing is private draft state: save an unsaved selection but post no Chat message. */
function gmail_email_capture_chat_prepare_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,array $input,
    Closure $current,?callable $http=null): array
{
    $request=$input['request_id']??null;
    if(!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request))throw new DomainException('Choose a new capture handoff request.',422);
    $text=gmail_email_capture_text_v1($input['text']??'',6000);$note=gmail_email_capture_text_v1($input['note']??'',4096);
    $anchor=gmail_email_capture_anchor_v1($input['anchor']??null,$text);
    $capture=gmail_email_capture_action_capture_v1($pdo,$user,$principal,$chat,$source,$input);
    if($capture===''){
        $created=gmail_email_capture_annotate_v1($pdo,$user,$principal,$chat,$source,
            ['request_id'=>$request,'text'=>$text,'note'=>$note,'anchor'=>$anchor],$current,$http);$capture=$created['id'];
    }else{
        gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
    }
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$principal,$chat,$source,$input,$current,$capture,$text,$note,$anchor):array{
        gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
        $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([(int)$user['id']]);
        $row=gmail_email_capture_row_v1($pdo,(int)$user['id'],(int)$principal['agent_id'],$chat,$capture);
        $saved=json_decode(ai_decrypt_secret($row['capture_enc']),true,24,JSON_THROW_ON_ERROR);
        if($saved['selected_text']!==$text||($saved['anchor']??null)!==$anchor)throw new DomainException('The selected email area changed. Prepare it again.',409);
        if(!in_array($row['state'],['ready','saved'],true))throw new DomainException('Wait for this capture to finish, or choose a readable selection.',409);
        $saved['chat_note']=$note;
        if(isset($input['reading_id'])){
            gmail_email_capture_chat_reading_v1($pdo,$user,$principal,$chat,$row,$input['reading_id']);$saved['chat_reading_id']=$input['reading_id'];
        }
        $pdo->prepare('UPDATE agent_gmail_captures_v1 SET capture_enc=?,updated_epoch=? WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?')
            ->execute([ai_encrypt_secret(json_encode($saved,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),time(),$capture,(int)$user['id'],(int)$principal['agent_id'],$chat]);
        $out=gmail_email_capture_chat_resolve_v1($pdo,$user,(int)$principal['agent_id'],$chat,$capture,$current);
        return ['capture'=>gmail_email_capture_chat_capture_v1($pdo,$user,$principal,$chat,gmail_email_capture_row_v1($pdo,(int)$user['id'],(int)$principal['agent_id'],$chat,$capture)),
            'card'=>$out['card'],'chat_message_id'=>$out['card']['chat_message_id']];
    });
}

/** One neutral Chat row points to the encrypted source and current native receipts. */
function gmail_email_capture_chat_ensure_card_v1(PDO $pdo,array $user,int $agent,int $chat,string $capture): array
{
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$chat,$capture):array{
        $resolved=gmail_email_capture_chat_resolve_v1($pdo,$user,$agent,$chat,$capture);
        $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([(int)$user['id']]);
        $mapping=gmail_email_capture_chat_card_row_v1($pdo,$user,$agent,$chat,$capture);
        if($mapping){
            $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND user_id=? AND conversation_id=? AND role='user'");
            $q->execute([(int)$mapping['record_id'],(int)$user['id'],$chat]);$context=json_decode((string)$q->fetchColumn(),true);
            if(!is_array($context)||($context['source']??null)!=='gmail_capture_card_v1'||($context['gmail_capture_id']??null)!==$capture)
                throw new DomainException('The saved capture card is no longer available in this Chat.',409);
        }else{
            $context=json_encode(['source'=>'gmail_capture_card_v1','gmail_capture_id'=>$capture],JSON_THROW_ON_ERROR);
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,?,'user','Email capture',?,CURRENT_TIMESTAMP)")
                ->execute([$chat,(int)$user['id'],$context]);$message=(int)$pdo->lastInsertId();
            $hash=gmail_email_capture_source_hash_v1($resolved['source'],$agent,$chat);$key=gmail_email_capture_hash_v1(['card',$hash,$capture]);
            $pdo->prepare("INSERT INTO agent_gmail_capture_actions_v1(id,owner_user_id,agent_id,conversation_id,source_hash,effect_key,capture_id,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?,'card',?,?)")
                ->execute([$key,(int)$user['id'],$agent,$chat,$hash,$key,$capture,$message,time()]);
            $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$chat,(int)$user['id']]);
        }
        $card=gmail_email_capture_chat_resolve_v1($pdo,$user,$agent,$chat,$capture)['card'];
        return ['card'=>$card,'chat_message_id'=>$card['chat_message_id']];
    });
}

/** Events remain encrypted alongside their source. Display limits never discard saved results. */
function gmail_email_capture_chat_event_v1(PDO $pdo,array $user,int $agent,int $chat,string $capture,string $id,array $event): void
{
    if(!$pdo->inTransaction())throw new LogicException('Save a capture event inside the owner transaction.');
    $row=gmail_email_capture_row_v1($pdo,(int)$user['id'],$agent,$chat,$capture);
    $saved=json_decode(ai_decrypt_secret($row['capture_enc']),true,24,JSON_THROW_ON_ERROR);$events=$saved['chat_events']??[];
    if(!is_array($events))throw new DomainException('The saved capture actions could not be read.',409);
    $events[$id]=$event;$saved['chat_events']=$events;
    $encoded=json_encode($saved,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    // Stay well below MEDIUMTEXT even after authenticated encryption/base64 expansion.
    // The caller's transaction rolls back both the append and any corresponding native effect.
    if(strlen($encoded)>2000000)throw new DomainException('This capture has reached its saved-results limit. Make a new capture to continue; existing results are preserved.',422);
    $pdo->prepare('UPDATE agent_gmail_captures_v1 SET capture_enc=?,updated_epoch=? WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?')
        ->execute([ai_encrypt_secret($encoded),time(),$capture,(int)$user['id'],$agent,$chat]);
}

function gmail_email_capture_chat_event_read_v1(PDO $pdo,array $user,array $principal,array $action,bool $lock=false): ?array
{
    if((int)($action['owner_user_id']??0)!==(int)$user['id']||(int)($action['agent_id']??-1)!==(int)$principal['agent_id'])return null;
    $row=gmail_email_capture_row_v1($pdo,(int)$user['id'],(int)$principal['agent_id'],(int)$action['conversation_id'],(string)$action['capture_id'],$lock);
    if(!$row||!hash_equals($row['source_hash'],$action['source_hash']))return null;
    $saved=json_decode(ai_decrypt_secret($row['capture_enc']),true,24,JSON_THROW_ON_ERROR);
    $event=$saved['chat_events'][$action['id']]??null;
    return is_array($event)?$event:null;
}

/** Map the browser attempt to the native effect in the same transaction, including lost responses. */
function gmail_email_capture_chat_finish_action_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,string $capture,
    mixed $request,array $receipt): array
{
    if($capture==='')return [];
    if(!$pdo->inTransaction())throw new LogicException('Confirm the capture attempt inside its native transaction.');
    $agent=(int)$principal['agent_id'];$owner=(int)$user['id'];
    if($request!==null){
        if(!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request))throw new DomainException('Choose a new capture action request.',422);
        $id=gmail_email_capture_hash_v1([$owner,$agent,$chat,'attempt',$request]);
        $q=$pdo->prepare('SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=?');$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old){if($old['capture_id']!==$capture||!hash_equals($old['effect_key'],$receipt['id']))throw new DomainException('This capture request already belongs to another action.',409);}
        else $pdo->prepare("INSERT INTO agent_gmail_capture_actions_v1(id,owner_user_id,agent_id,conversation_id,source_hash,effect_key,capture_id,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?,'attempt',?,?)")
            ->execute([$id,$owner,$agent,$chat,gmail_email_capture_source_hash_v1($source,$agent,$chat),$receipt['id'],$capture,(int)$receipt['record_id'],time()]);
        $issue=gmail_email_capture_hash_v1([$owner,$agent,$chat,'issue',$request]);
        $q->execute([$issue]);if($q->fetch(PDO::FETCH_ASSOC))gmail_email_capture_chat_event_v1($pdo,$user,$agent,$chat,$capture,$issue,
            ['kind'=>'issue','action_kind'=>$receipt['kind'],'status'=>'resolved']);
    }
    return gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$capture);
}

/** Unknown transport outcomes are not failures. A committed native attempt always wins. */
function gmail_email_capture_chat_issue_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,array $input,Closure $current): array
{
    $request=$input['request_id']??null;$kind=$input['kind']??null;$status=$input['status']??'unconfirmed';
    if(!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request)||!in_array($kind,['calendar','reminder','task','chat'],true)
        ||!in_array($status,['unconfirmed','failed'],true))throw new DomainException('Choose a valid capture action attempt.',422);
    $capture=gmail_email_capture_action_capture_v1($pdo,$user,$principal,$chat,$source,$input);
    if($capture==='')throw new DomainException('Choose the capture for this action.',422);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$principal,$chat,$source,$current,$request,$kind,$status,$capture):array{
        gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
        $agent=(int)$principal['agent_id'];$owner=(int)$user['id'];$card=gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$capture);
        $q=$pdo->prepare('SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=?');
        $q->execute([gmail_email_capture_hash_v1([$owner,$agent,$chat,'attempt',$request])]);$done=$q->fetch(PDO::FETCH_ASSOC);
        if($done){
            if($done['capture_id']!==$capture)throw new DomainException('This attempt belongs to another capture.',409);
            return $card;
        }
        $id=gmail_email_capture_hash_v1([$owner,$agent,$chat,'issue',$request]);$hash=gmail_email_capture_source_hash_v1($source,$agent,$chat);
        $effect=gmail_email_capture_hash_v1([$hash,$capture,$kind,$request]);$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old&&!hash_equals($old['effect_key'],$effect))throw new DomainException('This attempt belongs to another action.',409);
        gmail_email_capture_chat_event_v1($pdo,$user,$agent,$chat,$capture,$id,['kind'=>'issue','action_kind'=>$kind,'status'=>$status]);
        if(!$old)$pdo->prepare("INSERT INTO agent_gmail_capture_actions_v1(id,owner_user_id,agent_id,conversation_id,source_hash,effect_key,capture_id,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?,'issue',?,?)")
            ->execute([$id,$owner,$agent,$chat,$hash,$effect,$capture,$card['chat_message_id'],time()]);
        gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
        return gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$capture);
    });
}

/** An event can point only to the current scoped native Chat row; no stored URL is trusted. */
function gmail_email_capture_chat_action_receipt_v1(PDO $pdo,array $user,array $principal,array $row): array
{
    $event=gmail_email_capture_chat_event_read_v1($pdo,$user,$principal,$row);$kind=$row['kind'];
    $out=['id'=>$row['id'],'kind'=>$kind,'record_id'=>(int)$row['record_id'],'available'=>false,'status'=>'unavailable',
        'title'=>'Saved action unavailable','detail'=>'','href'=>null,'created_at'=>gmdate('Y-m-d\TH:i:s\Z',(int)$row['created_epoch'])];
    if(($event['kind']??null)!==$kind)return $out;
    $q=$pdo->prepare("SELECT role,message,context_json FROM chat_messages WHERE id=? AND conversation_id=? AND (user_id=? OR (role='assistant' AND user_id IS NULL))");
    $q->execute([(int)$row['record_id'],(int)$row['conversation_id'],(int)$user['id']]);$message=$q->fetch(PDO::FETCH_ASSOC);
    $context=$message?json_decode((string)$message['context_json'],true):null;
    if(!$message||($context['gmail_capture_id']??null)!==$row['capture_id'])return $out;
    if(($event['status']??null)==='resolved')return array_replace($out,['status'=>'resolved']);
    if($kind==='issue'){
        if(!in_array($event['action_kind']??null,['calendar','reminder','task','chat'],true)||!in_array($event['status']??null,['failed','unconfirmed'],true))return $out;
        $label=['calendar'=>'Calendar event','reminder'=>'Reminder','task'=>'Task','chat'=>'Finding'][$event['action_kind']];
        return array_replace($out,['available'=>true,'kind'=>$event['action_kind'],'status'=>$event['status'],
            'title'=>$label.($event['status']==='failed'?' could not be saved':' not confirmed'),
            'detail'=>$event['status']==='failed'?'Review the action details and try again.':'The response was interrupted. Reopen the capture to check its saved actions before retrying.',
            'capture_id'=>$row['capture_id'],'retry'=>true]);
    }
    if($kind==='amazon'&&($event['status']??null)==='opened'&&is_string($event['query']??null)){
        return array_replace($out,['available'=>true,'status'=>'opened','title'=>'Amazon search opened','detail'=>$event['query'],
            'href'=>'https://www.amazon.com/s?k='.rawurlencode($event['query'])]);
    }
    if($kind==='research'&&($event['status']??null)==='prepared'&&is_string($event['query']??null))
        return array_replace($out,['available'=>true,'status'=>'prepared','title'=>'Research request prepared','detail'=>$event['query']]);
    if(!in_array($kind,['agent','research'],true)||!in_array($event['status']??null,['answered','pending','unconfirmed'],true))return $out;
    $answer=(int)($event['assistant_message_id']??0);$request=(int)($event['user_message_id']??0);
    if(($answer>0&&($message['role']!=='assistant'||$answer!==(int)$row['record_id']))
        ||($answer<1&&($message['role']!=='user'||$request!==(int)$row['record_id'])))return $out;
    $status=$event['status'];$title=$kind==='research'?'Research response':'Agent response';
    if($kind==='research'&&$answer>0){
        $receipt=vp3_tool_receipt_normalize_v1($context['tool_receipt']??null);
        if(($receipt['capability']??null)==='topic.research'&&($receipt['operation']??null)==='search'){
            $status=match($receipt['status']){'read_complete'=>'completed','clarification_required'=>'needs_review',default=>$receipt['status']};
            $title=match($status){'completed'=>'Research report ready','no_matches'=>'Research found no matches','needs_review'=>'Research needs your review',
                'blocked'=>'Research unavailable','failed'=>'Research could not finish',default=>'Research response'};
        }
    }
    return array_replace($out,['available'=>true,'status'=>$status,'title'=>$title,
        'detail'=>$answer>0?mb_substr($message['message'],0,1800):'','chat_message_id'=>(int)$row['record_id'],
        'user_message_id'=>$request,'assistant_message_id'=>$answer,
        'href'=>url('/chat.php?agent_id='.(int)$row['agent_id'].'&conversation_id='.(int)$row['conversation_id']).'#chat-message-'.(int)$row['record_id']]);
}

/** Public-topic handoffs record what the owner actually opened/prepared, never an inferred result. */
function gmail_email_capture_chat_handoff_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,array $input,
    Closure $current,?callable $http=null): array
{
    $route=$input['route']??null;$status=$input['status']??null;$request=$input['request_id']??null;
    if(!in_array($route,['amazon','research'],true)||$status!==($route==='amazon'?'opened':'prepared')
        ||!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request))throw new DomainException('Choose a valid capture handoff.',422);
    $query=gmail_email_capture_text_v1($input['query']??'',$route==='amazon'?160:120);
    if($query===''||preg_match('~https?://|www\.|[<>]|[\w.+-]+@[\w.-]+\.[a-z]{2,}|(?:\+?\d[\d ().-]{6,}\d)|(?:token|password|secret|authorization)\s*[:=]~iu',$query))
        throw new DomainException('Use a public product name or topic without links or contact details.',422);
    $capture=gmail_email_capture_action_capture_v1($pdo,$user,$principal,$chat,$source,$input);
    if($capture==='')throw new DomainException('Prepare this capture before opening its action.',422);
    gmail_email_capture_read_v1($pdo,$user,$principal,$chat,$source,$current,$http);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$principal,$chat,$source,$current,$capture,$route,$status,$query,$request):array{
        gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
        $agent=(int)$principal['agent_id'];$owner=(int)$user['id'];$card=gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$capture);
        $id=gmail_email_capture_hash_v1([$owner,$agent,$chat,'handoff',$request]);$hash=gmail_email_capture_source_hash_v1($source,$agent,$chat);
        $effect=gmail_email_capture_hash_v1([$hash,$capture,$route,$status,$query]);
        $q=$pdo->prepare('SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=?');$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old){if(!hash_equals($old['effect_key'],$effect))throw new DomainException('This handoff request already belongs to another action.',409);}
        else{
            gmail_email_capture_chat_event_v1($pdo,$user,$agent,$chat,$capture,$id,['kind'=>$route,'status'=>$status,'query'=>$query]);
            $pdo->prepare('INSERT INTO agent_gmail_capture_actions_v1(id,owner_user_id,agent_id,conversation_id,source_hash,effect_key,capture_id,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id,$owner,$agent,$chat,$hash,$effect,$capture,$route,$card['chat_message_id'],time()]);
        }
        gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current);
        return gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$capture);
    });
}

/** Connect existing native request/answer rows; this helper never executes an Agent turn. */
function gmail_email_capture_chat_link_turn_v1(PDO $pdo,array $user,int $agent,int $chat,string $capture,string $request,
    string $route,int $userMessage,int $assistantMessage,string $status='completed'): array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$request)||!in_array($route,['agent','research'],true)||!in_array($status,['completed','failed','pending'],true))
        throw new DomainException('Choose a valid capture request.',422);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$chat,$capture,$request,$route,$userMessage,$assistantMessage,$status):array{
        $resolved=gmail_email_capture_chat_resolve_v1($pdo,$user,$agent,$chat,$capture);$card=gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$capture);
        $messages=[];
        foreach(['user'=>$userMessage,'assistant'=>$assistantMessage] as $role=>$id){
            if($id<1){if($role==='assistant'&&$status!=='completed')continue;throw new DomainException('The capture request has no saved Chat message.',409);}
            $q=$pdo->prepare("SELECT * FROM chat_messages WHERE id=? AND conversation_id=? AND role=? AND (user_id=?".($role==='assistant'?' OR user_id IS NULL':'').')');
            $q->execute([$id,$chat,$role,(int)$user['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new DomainException('This capture response belongs to another Chat.',409);
            $context=json_decode((string)($row['context_json']??''),true)?:[];
            if($role==='assistant'&&($context['chat_user_message_id']??null)!==$userMessage)
                throw new DomainException('This response belongs to another Agent request.',409);
            if(isset($context['gmail_capture_id'])&&$context['gmail_capture_id']!==$capture)throw new DomainException('This Chat message already belongs to another capture.',409);
            $context['gmail_capture_id']=$capture;unset($context['gmail_capture_ref_v1'],$context['gmail_capture_card_v1']);
            $pdo->prepare("UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=? AND role=? AND (user_id=?".($role==='assistant'?' OR user_id IS NULL':'').')')
                ->execute([json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$id,$chat,$role,(int)$user['id']]);$messages[$role]=$row;
        }
        $id=gmail_email_capture_hash_v1([(int)$user['id'],$agent,$chat,'turn',$request]);$hash=gmail_email_capture_source_hash_v1($resolved['source'],$agent,$chat);
        $effect=gmail_email_capture_hash_v1([$hash,$capture,$route,$request,$userMessage]);
        $q=$pdo->prepare('SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=?');$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old&&!hash_equals($old['effect_key'],$effect))throw new DomainException('This capture request already belongs to another response.',409);
        if($old){
            $previous=gmail_email_capture_chat_event_read_v1($pdo,$user,gmail_email_capture_chat_principal_v1($pdo,$user,$agent),$old);
            if(($previous['status']??null)==='answered'&&(($previous['assistant_message_id']??null)!==$assistantMessage||$status!=='completed'))
                throw new DomainException('This capture request already has a confirmed response.',409);
        }
        $event=['kind'=>$route,'status'=>$status==='completed'?'answered':($status==='failed'?'unconfirmed':$status),'user_message_id'=>$userMessage,'assistant_message_id'=>$assistantMessage];
        gmail_email_capture_chat_event_v1($pdo,$user,$agent,$chat,$capture,$id,$event);
        if($old)$pdo->prepare('UPDATE agent_gmail_capture_actions_v1 SET record_id=? WHERE id=?')->execute([$assistantMessage?:$userMessage,$id]);
        else $pdo->prepare('INSERT INTO agent_gmail_capture_actions_v1(id,owner_user_id,agent_id,conversation_id,source_hash,effect_key,capture_id,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id,(int)$user['id'],$agent,$chat,$hash,$effect,$capture,$route,$assistantMessage?:$userMessage,time()]);
        if($route==='research'&&$status==='completed'&&preg_match('/\A\/research\s+(.+)\z/s',trim($messages['user']['message']),$topic)){
            $q=$pdo->prepare("SELECT * FROM agent_gmail_capture_actions_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND capture_id=? AND kind='research'");
            $q->execute([(int)$user['id'],$agent,$chat,$capture]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $prepared){
                $oldEvent=gmail_email_capture_chat_event_read_v1($pdo,$user,gmail_email_capture_chat_principal_v1($pdo,$user,$agent),$prepared);
                if(($oldEvent['status']??null)==='prepared'&&($oldEvent['query']??null)===trim($topic[1])){
                    $oldEvent['status']='resolved';gmail_email_capture_chat_event_v1($pdo,$user,$agent,$chat,$capture,$prepared['id'],$oldEvent);
                }
            }
        }
        return gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$capture);
    });
}

function gmail_email_capture_chat_ref_v1(array $card): array
{
    return array_intersect_key($card,array_flip(['capture_id','chat_message_id','owner_user_id','agent_id','conversation_id','available','subject','source_revision']));
}

/** Always replace stored projections. A removed grant must not revive cached private content. */
function gmail_email_capture_chat_project_message_v1(PDO $pdo,array $user,int $agent,int $chat,array $context): array
{
    $capture=$context['gmail_capture_id']??null;
    unset($context['gmail_capture_card_v1'],$context['gmail_capture_ref_v1']);
    if(!is_string($capture)||!preg_match('/\A[a-f0-9]{32}\z/D',$capture))return $context;
    try{$card=gmail_email_capture_chat_resolve_v1($pdo,$user,$agent,$chat,$capture,null,false,null,true,false,true)['card'];}
    catch(DomainException|RuntimeException|JsonException|InvalidArgumentException $e){
        if($e instanceof PDOException)throw $e;
        $card=gmail_email_capture_chat_identity_v1($user,$agent,$chat,$capture)+['id'=>$capture,'available'=>false,'subject'=>'Email capture unavailable','actions'=>[]];
    }
    $context[($context['source']??null)==='gmail_capture_card_v1'?'gmail_capture_card_v1':'gmail_capture_ref_v1']
        =($context['source']??null)==='gmail_capture_card_v1'?$card:gmail_email_capture_chat_ref_v1($card);
    return $context;
}
