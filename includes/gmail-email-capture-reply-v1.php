<?php
declare(strict_types=1);

require_once __DIR__.'/gmail-email-capture-v1.php';

function gmail_email_capture_reply_owner_surface_v1(): void
{
    if(defined('VP3_PHONE_AGENT_NATIVE_V1')||is_array($GLOBALS['VP3_PHONE_AGENT_NATIVE_EXECUTION_CONTEXT_V1']??null)
        ||vp3_participant_scope_v1()!==null)throw new DomainException('Open your private owner Chat to use a capture reply.',403);
}

/** Only this owned transaction uses READ COMMITTED; the connection's default is unchanged. */
function gmail_email_capture_reply_atomic_v1(PDO $pdo,int $owner,int $connection,string $grant,callable $work): mixed
{
    if(!$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$owner,$connection,$grant,$work):mixed{
        // This must precede session/owner guards, principal resolution and all
        // ordinary reads. A waiter then sees the winner's committed draft/events.
        agent_connections_require_grant_v1($pdo,$owner,$connection,'read',$grant);
        return $work();
    });
}

/** The encrypted native draft points to one reviewed capture, never browser-supplied mail headers. */
function gmail_email_capture_reply_binding_v1(mixed $value): array
{
    if(!is_array($value)||array_keys($value)!==['version','capture_id','source_revision']||$value['version']!==1
        ||!is_string($value['capture_id'])||!preg_match('/\A[a-f0-9]{32}\z/D',$value['capture_id'])
        ||!is_string($value['source_revision'])||!preg_match('/\A[a-f0-9]{64}\z/D',$value['source_revision']))
        throw new DomainException('The saved capture reply source is unavailable.',503);
    return $value;
}

function gmail_email_capture_reply_identity_v1(int $owner,int $agent,int $chat,string $capture,string $revision): array
{
    $action=gmail_email_capture_hash_v1(['capture-reply-v1',$owner,$agent,$chat,$capture,$revision]);
    $request=substr($action,0,32);
    return ['action_id'=>$action,'request_id'=>$request,
        'draft_id'=>substr(hash('sha256',json_encode(['vp3-email-composer-v1',$owner,$agent,$chat,$request],JSON_THROW_ON_ERROR)),0,32)];
}

function gmail_email_capture_reply_input_v1(array $input,bool $prepare): array
{
    if(!is_string($input['capture_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['capture_id'])
        ||!is_string($input['source_revision']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$input['source_revision']))
        throw new DomainException('Choose the current saved capture before replying.',422);
    $binding=gmail_email_capture_reply_binding_v1(['version'=>1,'capture_id'=>$input['capture_id']??null,'source_revision'=>$input['source_revision']??null]);
    if(!$prepare)return $binding;
    $request=$input['request_id']??null;
    if(!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request))throw new DomainException('Choose a valid capture reply request.',422);
    return $binding+['request_id'=>$request,'instruction'=>agent_email_composer_text_v1($input['instruction']??'',600,true)];
}

function gmail_email_capture_reply_packet_v1(PDO $pdo,array $user,int $agent,int $chat,array $binding,?Closure $current=null,?bool $lockCurrent=null): array
{
    gmail_email_capture_reply_owner_surface_v1();
    $packet=gmail_email_capture_chat_resolve_v1($pdo,$user,$agent,$chat,$binding['capture_id'],$current,false,null,false,$lockCurrent??$pdo->inTransaction(),$lockCurrent===false);
    if(!hash_equals($binding['source_revision'],$packet['card']['source_revision']))
        throw new DomainException('This capture changed. Review its current text and note before drafting a reply.',409);
    return $packet;
}

/** Read the exact original for routing and freshness; its whole body never becomes model context. */
function gmail_email_capture_reply_source_v1(PDO $pdo,array $user,array $principal,int $chat,array $source,
    Closure $current,?callable $http=null): array
{
    gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current,false);
    $access=agent_connections_access_v1((int)$user['id'],$source['connection'],'read',$http,$source['grant']);
    $raw=agent_connection_gmail_get_v1($access['access_token'],$source['message'],true,$http,true);
    $mail=agent_connection_gmail_read_message_v1($raw);
    if($mail['thread_id']!==$source['thread']||!hash_equals($source['revision'],gmail_email_capture_mail_hash_v1($mail)))
        throw new DomainException('The original email changed. Open it and review a new capture before replying.',409);
    $reply=agent_connection_gmail_reply_from_message_v1($raw,$source['account']);
    if(agent_connection_gmail_reply_thread_head_v1($access['access_token'],$reply['reply'],$source['account'],$http,true)!==$source['message'])
        throw new DomainException('Newer mail is available in this thread. Open it and review a new capture before replying.',409);
    gmail_email_capture_current_v1($pdo,$user,$principal,$chat,$source,$current,false);
    return $reply;
}

function gmail_email_capture_reply_target_hash_v1(array $draft,array $payload): string
{
    return gmail_email_capture_hash_v1([(int)$draft['connection_id'],$draft['authorization_key'],$draft['account_email'],
        $draft['recipient'],$payload['subject'],$payload['reply']]);
}

/** Reused by native Drafts, queued writing and the final send fence, including outside the capture UI. */
function gmail_email_capture_reply_current_v1(PDO $pdo,array $draft,array $payload,?Closure $current=null,
    bool $verifyMail=false,?callable $http=null,?bool $lockCurrent=null): ?array
{
    if(!array_key_exists('gmail_capture_reply_v1',$payload))return null;
    if($verifyMail&&$pdo->inTransaction())throw new LogicException('Verify the capture email outside database row locks.');
    $binding=gmail_email_capture_reply_binding_v1($payload['gmail_capture_reply_v1']);
    if(!isset($payload['reply'],$payload['composer'])||isset($payload['auto_revision'])||isset($payload['outbound_followup']))
        throw new DomainException('The saved capture reply source is unavailable.',409);
    $owner=(int)$draft['owner_user_id'];$agent=(int)$draft['agent_id'];$chat=(int)$draft['conversation_id'];
    $locking=($lockCurrent??$pdo->inTransaction())&&$pdo->inTransaction();
    $lock=$locking?agent_commerce_lock_pa2($pdo):'';
    if($locking)agent_connections_require_grant_v1($pdo,$owner,(int)$draft['connection_id'],'read',$draft['authorization_key']);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?'.$lock);$q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user||empty($user['is_active']))throw new DomainException('The original Chat owner is unavailable.',403);
    if(function_exists('user_account_types_for_user_id'))$user['roles']=user_account_types_for_user_id($owner,(string)($user['role']??''));
    if(!has_permission('chat.access',$user)||!has_permission('account.access',$user))throw new DomainException('The original Chat owner is unavailable.',403);
    if($locking){
        if($agent>0){
            $q=$pdo->prepare('SELECT owner_user_id,is_active FROM user_agents WHERE id=?'.$lock);$q->execute([$agent]);$selected=$q->fetch(PDO::FETCH_ASSOC);
            if(!$selected||(int)$selected['owner_user_id']!==$owner||(int)$selected['is_active']!==1)throw new DomainException('The original Agent is unavailable.',403);
        }
        $q=$pdo->prepare('SELECT user_id,user_agent_id FROM chat_conversations WHERE id=?'.$lock);$q->execute([$chat]);$conversation=$q->fetch(PDO::FETCH_ASSOC);
        if(!$conversation||(int)$conversation['user_id']!==$owner||($agent>0?(int)$conversation['user_agent_id']!==$agent:$conversation['user_agent_id']!==null))
            throw new DomainException('The original private Chat is unavailable.',403);
    }
    $packet=gmail_email_capture_reply_packet_v1($pdo,$user,$agent,$chat,$binding,$current,$lockCurrent);
    $source=$packet['source'];$identity=gmail_email_capture_reply_identity_v1($owner,$agent,$chat,$binding['capture_id'],$binding['source_revision']);
    if($draft['id']!==$identity['draft_id']||(int)$draft['connection_id']!==$source['connection']
        ||$draft['authorization_key']!==$source['grant']||$draft['account_email']!==$source['account']
        ||$payload['reply']['message_id']!==$source['message']||$payload['reply']['thread_id']!==$source['thread']
        ||(int)$draft['user_message_id']!==$packet['card']['chat_message_id']||$packet['card']['chat_message_id']<1)
        throw new DomainException('This native reply belongs to another capture or email source.',409);
    $q=$pdo->prepare("SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND capture_id=? AND kind='reply'".$lock);
    $q->execute([$identity['action_id'],$owner,$agent,$chat,$binding['capture_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    $principal=gmail_email_capture_chat_principal_v1($pdo,$user,$agent);
    $event=$row?gmail_email_capture_chat_event_read_v1($pdo,$user,$principal,$row,$locking):null;
    if(!$row||(int)$row['record_id']!==$packet['card']['chat_message_id']||($event['kind']??null)!=='reply'
        ||($event['draft_id']??null)!==$draft['id']||($event['source_revision']??null)!==$binding['source_revision']
        ||($draft['status']!=='discarded'&&($event['target_hash']??null)!==gmail_email_capture_reply_target_hash_v1($draft,$payload)))
        throw new DomainException('The saved reply is no longer linked to this capture.',409);
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'".$lock);
    $q->execute([(int)$draft['user_message_id'],$chat,$owner]);$context=json_decode((string)$q->fetchColumn(),true);
    if(!is_array($context)||($context['source']??null)!=='gmail_capture_card_v1'||($context['gmail_capture_id']??null)!==$binding['capture_id'])
        throw new DomainException('The original capture card is unavailable in this Chat.',409);
    if($verifyMail){
        $live=gmail_email_capture_reply_source_v1($pdo,$user,$principal,$chat,$source,$current??static fn():bool=>true,$http);
        if($live['reply']!==$payload['reply']||$live['to']!==$draft['recipient']||$live['subject']!==$payload['subject'])
            throw new DomainException('The original reply recipient or thread changed.',409);
    }
    return $packet;
}

/** A sent label needs the exact native receipt, not just a draft status or a model statement. */
function gmail_email_capture_reply_sent_v1(PDO $pdo,array $draft,array $payload): bool
{
    if($draft['status']!=='sent'||!is_string($draft['sent_message_id']??null)||$draft['sent_message_id']==='')return false;
    $q=$pdo->prepare("SELECT * FROM agent_connection_sends_v1 WHERE owner_user_id=? AND connection_id=? AND operation_key=? AND authorization_key=? AND status='sent'");
    $q->execute([(int)$draft['owner_user_id'],(int)$draft['connection_id'],agent_connection_email_chat_operation_key_v1($draft['id']),$draft['authorization_key']]);
    $receipt=$q->fetch(PDO::FETCH_ASSOC);$snapshot=[$draft['recipient'],$payload['subject'],$payload['body'],$payload['reply']];
    if(!empty($payload['attachments']))$snapshot[]=['attachments'=>$payload['attachments']];
    return $receipt&&$receipt['provider_message_id']===$draft['sent_message_id']&&$receipt['provider_thread_id']===$payload['reply']['thread_id']
        &&hash_equals($receipt['payload_digest'],hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR)));
}

function gmail_email_capture_reply_public_v1(array $draft,array $payload,array $public): array
{
    if(!array_key_exists('gmail_capture_reply_v1',$payload))return $public;
    try{
        $packet=gmail_email_capture_reply_current_v1(db(),$draft,$payload);
        $public['gmail_capture_reply_v1']=gmail_email_capture_chat_identity_v1(['id'=>(int)$draft['owner_user_id']],(int)$draft['agent_id'],
            (int)$draft['conversation_id'],$packet['card']['capture_id'],(int)$draft['user_message_id'])+['source_revision'=>$packet['card']['source_revision']];
        $public['manual_only']=!empty($payload['gmail_capture_reply_manual_v1']);
        if($public['manual_only'])$public['manual_reason']='AI writing is unavailable for this reply. You can write and review the saved draft manually.';
        $public['source']['reason']='Drafted about the selected email capture.';
        unset($public['can_review_latest']);
        if($draft['status']==='sent'&&!gmail_email_capture_reply_sent_v1(db(),$draft,$payload)){
            $public['status']='sending';$public['message_id']=null;$public['can_edit']=false;$public['can_send']=false;
            unset($public['review_token'],$public['watch_review_token']);
        }
    }catch(Throwable $error){
        $public=array_replace($public,['from'=>'','to'=>'','subject'=>'','body'=>'','message_id'=>null,'attachments'=>[],
            'connection_changed'=>true,'can_edit'=>false,'can_send'=>false,'can_open_source'=>false,'capture_source_changed'=>true,
            'source'=>['kind'=>'reply','reason'=>null,'priority'=>null,'deadline'=>null],
            'followthrough'=>['enabled'=>false,'deadline_at'=>null,'time_zone'=>'UTC','prepare_if_overdue'=>false,'priority'=>'normal'],
            'followthrough_record'=>null]);
        unset($public['gmail_capture_reply_v1'],$public['review_token'],$public['watch_review_token'],$public['can_review_latest'],$public['latest_reply']);
    }
    return $public;
}

/** Project only the native deadline registered for this exact confirmed capture reply. */
function gmail_email_capture_reply_followthrough_v1(PDO $pdo,array $draft,array $payload): ?array
{
    if($draft['status']!=='sent'||!isset($payload['gmail_capture_reply_v1']))return null;
    try{
        gmail_email_capture_reply_owner_surface_v1();
        if(!gmail_email_capture_reply_sent_v1($pdo,$draft,$payload))return null;
        // Explicit projection mode also works inside the Annotation workspace's
        // READ ONLY transaction; native send/writer guards keep their lock defaults.
        $packet=gmail_email_capture_reply_current_v1($pdo,$draft,$payload,null,false,null,false);
        if($packet===null)return null;
        require_once __DIR__.'/agent-email-followthrough-v1.php';
        if(!agent_email_followthrough_ready_v1($pdo))return empty($payload['followthrough']['enabled'])?null:['available'=>false];
        $owner=(int)$draft['owner_user_id'];$agent=(int)$draft['agent_id'];$chat=(int)$draft['conversation_id'];
        $q=$pdo->prepare('SELECT * FROM agent_email_followthrough_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND origin_draft_id=? LIMIT 2');
        $q->execute([$owner,$agent,$chat,$draft['id']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$rows)return null;
        if(count($rows)!==1)throw new DomainException('The original Gmail follow-through is ambiguous.',409);
        $row=$rows[0];
        $verify=static function(array $scope)use($draft,$payload,$packet):void{
            $record=$scope['row'];$watch=$scope['watch'];
            if($record['origin_draft_id']!==$draft['id']||$record['operation_key']!==agent_connection_email_chat_operation_key_v1($draft['id'])
                ||(int)$record['connection_id']!==(int)$draft['connection_id']||$record['authorization_key']!==$draft['authorization_key']
                ||$record['account_email']!==$draft['account_email']||$record['client_fingerprint']!==$packet['source']['fingerprint']
                ||$watch['recipient_email']!==$draft['recipient']||$watch['thread_id']!==$payload['reply']['thread_id'])
                throw new DomainException('This Gmail follow-through belongs to another sent reply.',409);
        };
        $scope=agent_email_followthrough_binding_current_v1($pdo,$owner,$agent,$chat,['followthrough_id'=>$row['id']],false,false,true);
        $verify($scope);
        $item=agent_email_followthrough_public_v1($pdo,$scope['row'],true);
        // A historical generated ID alone is not an exact current draft target.
        $saved=agent_email_followthrough_saved_draft_v1($pdo,$scope['row']);
        if(($item['preparation']['state']??null)!=='ready'||$saved===null||($item['draft_target']['draft_id']??null)!==$saved['id'])$item['draft_target']=null;
        $last=agent_email_followthrough_binding_current_v1($pdo,$owner,$agent,$chat,['followthrough_id'=>$row['id']],false,false,true);
        $verify($last);
        if((int)$last['row']['state_version']!==$item['state_version'])throw new DomainException('This Gmail follow-through changed. Refresh the saved status.',409);
        return ['available'=>true,'item'=>$item,'href'=>url('/chat.php?agent='.($agent>0?$agent:'system').'&conversation_id='.$chat.'&gmail_followthrough='.$row['id'])];
    }catch(Throwable $error){
        // Optional tracking cannot downgrade the independently proven sent receipt,
        // and unavailable follow-ups must not retain their old private metadata.
        return ['available'=>false];
    }
}

function gmail_email_capture_reply_receipt_v1(PDO $pdo,array $user,array $principal,array $row): array
{
    $out=['id'=>$row['id'],'kind'=>'reply','record_id'=>(int)$row['record_id'],'available'=>false,'status'=>'unavailable',
        'title'=>'Capture reply needs review','detail'=>'The captured source or saved reply is unavailable.','href'=>null,
        'created_at'=>gmdate('Y-m-d\TH:i:s\Z',(int)$row['created_epoch']),'followthrough'=>null];
    try{
        $event=gmail_email_capture_chat_event_read_v1($pdo,$user,$principal,$row);
        if(($event['kind']??null)!=='reply'||!is_string($event['draft_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$event['draft_id']))return $out;
        $out['draft_id']=$event['draft_id'];$out['capture_id']=$row['capture_id'];$out['source_revision']=$event['source_revision']??'';
        $draft=agent_connection_email_chat_draft_v1($pdo,(int)$user['id'],(int)$principal['agent_id'],(int)$row['conversation_id'],$event['draft_id']);
        $payload=agent_connection_email_chat_payload_v1($draft);
        if(!isset($payload['gmail_capture_reply_v1']))return $out;
        gmail_email_capture_reply_current_v1($pdo,$draft,$payload,null,false,null,false);
        $status=agent_connection_email_chat_draft_status_v1($draft,$payload,time());
        if($status==='sent'&&!gmail_email_capture_reply_sent_v1($pdo,$draft,$payload))$status='sending';
        if(in_array($status,['prepared','write_queued','writing','write_failed'],true)
            &&agent_connection_email_chat_answered_v1($pdo,$user,(int)$draft['connection_id'],$draft['authorization_key'],$payload['reply']['message_id']))$status='answered';
        $title=match($status){'prepared'=>trim($payload['body'])===''?'Write reply manually':'Reply draft ready','write_queued'=>'Reply draft queued','writing'=>'Writing reply draft','write_failed'=>'Reply writing needs review',
            'sent'=>'Reply sent','sending'=>'Reply send not yet confirmed','discarded'=>'Reply draft discarded','answered'=>'Email already answered',default=>'Reply source needs review'};
        $detail=match($status){'prepared'=>!empty($payload['gmail_capture_reply_manual_v1'])?'Write this saved reply manually, then review it before sending.':'Open the saved native draft to review or edit it.',
            'write_queued','writing'=>'The same saved reply will open in the email composer.','write_failed'=>'Open the saved reply to review the interrupted attempt before explicitly retrying.',
            'sent'=>'Confirmed by the native Gmail send receipt.','sending'=>'Check the same saved reply for its native send outcome.',
            'discarded'=>'This reply was discarded. It will not be recreated automatically.',default=>'Open the original email and review the source before continuing.'};
        return array_replace($out,['available'=>true,'status'=>$status,'title'=>$title,'detail'=>$detail,
            'chat_message_id'=>(int)$row['record_id'],'manual_only'=>!empty($payload['gmail_capture_reply_manual_v1']),
            'followthrough'=>$status==='sent'?gmail_email_capture_reply_followthrough_v1($pdo,$draft,$payload):null]);
    }catch(Throwable $error){return $out;}
}

function gmail_email_capture_reply_get_v1(PDO $pdo,array $user,int $agent,int $chat,array $input,string $key,
    ?Closure $current=null,?callable $http=null): array
{
    $binding=gmail_email_capture_reply_input_v1($input,false);
    $packet=gmail_email_capture_reply_packet_v1($pdo,$user,$agent,$chat,$binding,$current);
    $identity=gmail_email_capture_reply_identity_v1((int)$user['id'],$agent,$chat,$binding['capture_id'],$binding['source_revision']);
    $q=$pdo->prepare('SELECT * FROM agent_connection_email_drafts_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?');
    $q->execute([$identity['draft_id'],(int)$user['id'],$agent,$chat]);$draft=$q->fetch(PDO::FETCH_ASSOC);
    if($draft&&gmail_email_capture_reply_current_v1($pdo,$draft,agent_connection_email_chat_payload_v1($draft),$current)===null)
        throw new DomainException('This saved draft is not bound to the reviewed capture.',409);
    $card=gmail_email_capture_chat_resolve_v1($pdo,$user,$agent,$chat,$binding['capture_id'],$current)['card'];
    // The list normally shows the latest forty outcomes. Recovery must still
    // include this exact native draft even after forty newer capture actions.
    if($draft&&!array_filter($card['actions'],static fn(array $action):bool=>($action['draft_id']??null)===$draft['id'])){
        $q=$pdo->prepare("SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=? AND kind='reply'");$q->execute([$identity['action_id']]);
        $action=$q->fetch(PDO::FETCH_ASSOC);
        if($action)$card['actions']=[...array_slice($card['actions'],0,39),gmail_email_capture_reply_receipt_v1($pdo,$user,gmail_email_capture_chat_principal_v1($pdo,$user,$agent),$action)];
    }
    return ['draft'=>$draft?agent_connection_email_chat_public_draft_v1($draft,$key,time()):null,'card'=>$card,'chat_message_id'=>$card['chat_message_id']];
}

/** Card, action link, one native draft and its writing job commit together. Reopens never enqueue. */
function gmail_email_capture_reply_prepare_v1(PDO $pdo,array $user,int $agent,int $chat,array $input,string $key,
    ?Closure $current=null,?callable $http=null): array
{
    if($pdo->inTransaction())throw new LogicException('Prepare capture replies outside a transaction.');
    $data=gmail_email_capture_reply_input_v1($input,true);$binding=array_intersect_key($data,array_flip(['version','capture_id','source_revision']));
    $current??=static fn():bool=>true;$owner=(int)$user['id'];$principal=gmail_email_capture_chat_principal_v1($pdo,$user,$agent);
    $packet=gmail_email_capture_reply_packet_v1($pdo,$user,$agent,$chat,$binding,$current);
    $identity=gmail_email_capture_reply_identity_v1($owner,$agent,$chat,$data['capture_id'],$data['source_revision']);
    $request=gmail_email_capture_hash_v1(['capture-reply-request-v1',$owner,$agent,$chat,$data['request_id']]);
    $fingerprint=gmail_email_capture_hash_v1([$data['capture_id'],$data['source_revision'],$data['instruction']]);
    $q=$pdo->prepare('SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=?');$q->execute([$request]);$prior=$q->fetch(PDO::FETCH_ASSOC);
    if($prior&&($prior['kind']!=='reply_req'||!hash_equals($prior['effect_key'],$fingerprint)))
        throw new DomainException('This reply request already belongs to different capture instructions.',409);
    $existing=gmail_email_capture_reply_get_v1($pdo,$user,$agent,$chat,$binding,$key,$current);
    $reply=null;
    if(!$existing['draft']){
        if($data['instruction']===''&&trim(implode('',array_intersect_key($packet['card'],array_flip(['selected_text','note','summary','extracted_text']))))==='')
            throw new DomainException('Read the selected area or add a note before drafting a reply about it.',422);
        agent_connections_require_grant_v1($pdo,$owner,$packet['source']['connection'],'reply',$packet['source']['grant'],false);
        $reply=gmail_email_capture_reply_source_v1($pdo,$user,$principal,$chat,$packet['source'],$current,$http);
    }
    $result=gmail_email_capture_reply_atomic_v1($pdo,$owner,$packet['source']['connection'],$packet['source']['grant'],static function()use($pdo,$user,$owner,$agent,$chat,$principal,$data,$binding,$current,$identity,$request,$fingerprint,$reply,$key):array{
        $packet=gmail_email_capture_reply_packet_v1($pdo,$user,$agent,$chat,$binding,$current);$source=$packet['source'];
        $q=$pdo->prepare('SELECT * FROM agent_gmail_capture_actions_v1 WHERE id=?');$q->execute([$request]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior&&($prior['kind']!=='reply_req'||!hash_equals($prior['effect_key'],$fingerprint)))
            throw new DomainException('This reply request already belongs to different capture instructions.',409);
        $q=$pdo->prepare('SELECT * FROM agent_connection_email_drafts_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?');
        $q->execute([$identity['draft_id'],$owner,$agent,$chat]);$saved=$q->fetch(PDO::FETCH_ASSOC);$reused=(bool)$saved;
        if(!$saved){
            if($reply===null)throw new DomainException('The saved reply changed. Reopen the capture.',409);
            $card=gmail_email_capture_chat_ensure_card_v1($pdo,$user,$agent,$chat,$data['capture_id']);$message=$card['chat_message_id'];
            $sourceHash=gmail_email_capture_source_hash_v1($source,$agent,$chat);
            $pdo->prepare("INSERT INTO agent_gmail_capture_actions_v1(id,owner_user_id,agent_id,conversation_id,source_hash,effect_key,capture_id,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?,'reply',?,?)")
                ->execute([$identity['action_id'],$owner,$agent,$chat,$sourceHash,$identity['action_id'],$data['capture_id'],$message,time()]);
            $target=['connection_id'=>$source['connection'],'authorization_key'=>$source['grant'],'account_email'=>$source['account'],'recipient'=>$reply['to']];
            gmail_email_capture_chat_event_v1($pdo,$user,$agent,$chat,$data['capture_id'],$identity['action_id'],
                ['kind'=>'reply','draft_id'=>$identity['draft_id'],'source_revision'=>$data['source_revision'],
                    'target_hash'=>gmail_email_capture_reply_target_hash_v1($target,$reply),'instruction_hash'=>hash('sha256',$data['instruction'])]);
            $native=['reply'=>$reply['reply'],'connection_id'=>$source['connection'],'grant'=>$source['grant'],'account'=>$source['account'],
                'gmail_capture_reply_v1'=>$binding];
            agent_email_composer_create_v1($pdo,$user,$principal,$chat,['request_id'=>$identity['request_id'],'to'=>$reply['to'],'subject'=>$reply['subject'],'body'=>''],
                $key,$message,$data['instruction']===''?'Draft a reply focused on the selected email content.':$data['instruction'],$native);
            $saved=agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$chat,$identity['draft_id']);
        }
        gmail_email_capture_reply_current_v1($pdo,$saved,agent_connection_email_chat_payload_v1($saved),$current);
        if(!$prior)$pdo->prepare("INSERT INTO agent_gmail_capture_actions_v1(id,owner_user_id,agent_id,conversation_id,source_hash,effect_key,capture_id,kind,record_id,created_epoch) VALUES(?,?,?,?,?,?,?,'reply_req',?,?)")
            ->execute([$request,$owner,$agent,$chat,gmail_email_capture_source_hash_v1($source,$agent,$chat),$fingerprint,$data['capture_id'],(int)$saved['user_message_id'],time()]);
        return ['reused'=>$reused];
    });
    return gmail_email_capture_reply_get_v1($pdo,$user,$agent,$chat,$binding,$key,$current)+$result
        +($result['reused']?['reused_reason'=>'This capture already has a saved reply. Open it and use the composer to revise it; your saved edits are preserved.']:[]);
}
