<?php
declare(strict_types=1);

require_once __DIR__.'/profile-visitor-replies-schema-v1.php';
require_once __DIR__.'/profile-visitor-replies-crm-v1.php';

final class VP3ProfileVisitorRepliesException extends RuntimeException
{
    public function __construct(public readonly string $errorCode,string $message,public readonly int $status=400){parent::__construct($message);}
}
function vp3_profile_visitor_replies_error_v1(string $code='PROFILE_REPLY_UNAVAILABLE',int $status=404): never
{
    $text=match($code){
        'PROFILE_REPLY_INVALID'=>'Choose a valid reply notification option.',
        'PROFILE_REPLY_CHANGED'=>'Reply notification settings changed. Refresh the conversation and try again.',
        'PROFILE_REPLY_RATE_LIMITED'=>'Please wait before requesting another verification email.',
        'PROFILE_REPLY_EMAIL_UNAVAILABLE'=>'Email notifications are not available on this installation.',
        'PROFILE_REPLY_PREFERENCE_DISABLED'=>'Enable replies in your notification settings before choosing VP3 notifications.',
        'PROFILE_REPLY_RETURN_UNAVAILABLE'=>'This return link is unavailable or has expired. Use your original conversation or request a new notification.',
        default=>'This conversation is not available for reply notifications.',
    };
    throw new VP3ProfileVisitorRepliesException($code,$text,$status);
}
function vp3_profile_visitor_replies_now_v1(): int{return (int)floor(microtime(true)*1000);}
function vp3_profile_visitor_replies_lock_v1(PDO $pdo): string{return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';}
function vp3_profile_visitor_replies_atomic_v1(PDO $pdo,callable $run,bool $readCommitted=false): mixed
{
    // Only database work belongs in this callback. Mail is attempted after its
    // claim commits, so an isolated, rolled-back admission can safely retry a
    // native snapshot/deadlock conflict without repeating an external send.
    $own=!$pdo->inTransaction();$attempt=0;
    if($readCommitted&&!$own)throw new RuntimeException('Current reply review needs a fresh transaction.',409);
    while(true){
        $attempt++;$savepoint='profile_reply_'.bin2hex(random_bytes(6));$finished=false;
        if($own){
            // Apply before every attempt: MySQL consumes this setting for one
            // transaction, including a rolled-back deadlock attempt. Private
            // review needs fresh permission/evidence reads before its commit.
            if($readCommitted&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }else $pdo->exec('SAVEPOINT '.$savepoint);
        try{$result=$run();$finished=true;if($own)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT '.$savepoint);return $result;}
        catch(Throwable $error){
            if($pdo->inTransaction()){if($own)$pdo->rollBack();else{$pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$pdo->exec('RELEASE SAVEPOINT '.$savepoint);}}
            $retryable=$error instanceof PDOException&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
                &&(in_array((int)($error->errorInfo[1]??0),[1020,1205,1213],true)||(string)$error->getCode()==='40001');
            // Never replay a caller-owned transaction or an uncertain commit.
            if(!$own||$finished||!$retryable||$attempt>=3)throw $error;
        }
    }
}
function vp3_profile_visitor_replies_json_v1(mixed $value): ?array
{
    if(!is_string($value)||strlen($value)>65536)return null;$out=json_decode($value,true);return is_array($out)?$out:null;
}
function vp3_profile_visitor_replies_hash_v1(string $text): string{return hash('sha256',$text);}
function vp3_profile_visitor_replies_member_revision_v1(PDO $pdo,int $visitor): ?string
{
    if($visitor===0)return hash('sha256','profile-guest-v1');
    $q=$pdo->prepare('SELECT id,is_active,password_hash FROM users WHERE id=?');$q->execute([$visitor]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return $row&&!empty($row['is_active'])?hash('sha256',$visitor.'|'.(string)$row['password_hash']):null;
}

/** Immutable source identity. Ordinary response-token rotation is not an identity change. */
function vp3_profile_visitor_replies_source_v1(PDO $pdo,int $owner,int $cid,bool $lock=false): ?array
{
    if($owner<1||$cid<1)return null;
    $q=$pdo->prepare('SELECT * FROM profile_agent_conversations WHERE id=? AND owner_user_id=?'.($lock?vp3_profile_visitor_replies_lock_v1($pdo):''));$q->execute([$cid,$owner]);$conversation=$q->fetch(PDO::FETCH_ASSOC);
    if(!$conversation||!in_array($conversation['status'],['open','owner_joined','resolved'],true))return null;
    $q=$pdo->prepare("SELECT id,context_json FROM profile_agent_messages WHERE conversation_id=? AND sender_type='system' ORDER BY id LIMIT 2");$q->execute([$cid]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==1)return null;$binding=vp3_profile_visitor_replies_json_v1($rows[0]['context_json']);
    if(!vp3_profile_agent_conversation_authority_valid_v1($binding,$owner)||$binding['transport']!=='native'
        ||($binding['profile_agent_id']??null)!==(int)$conversation['profile_agent_id']
        ||($binding['profile_session_id']??null)!==(int)$conversation['profile_session_id']
        ||$binding['visitor_user_id']!==(int)($conversation['visitor_user_id']??0))return null;
    $identity=['binding_message_id'=>(int)$rows[0]['id'],'owner_user_id'=>$owner,'conversation_id'=>$cid,
        'profile_agent_id'=>(int)$conversation['profile_agent_id'],'profile_session_id'=>(int)$conversation['profile_session_id'],
        'visitor_user_id'=>(int)($conversation['visitor_user_id']??0),'transport'=>'native','credential_hash'=>$binding['credential_hash']];
    return ['conversation'=>$conversation,'binding'=>$binding,'binding_hash'=>hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR))]+$identity;
}
function vp3_profile_visitor_replies_policy_v1(PDO $pdo,array $source): bool
{
    $q=$pdo->prepare('SELECT p.*,u.is_active AS owner_active FROM user_profiles p INNER JOIN users u ON u.id=p.user_id WHERE p.user_id=?');$q->execute([$source['owner_user_id']]);$profile=$q->fetch(PDO::FETCH_ASSOC);
    if(!$profile||empty($profile['owner_active'])||empty($profile['is_public'])||empty($profile['profile_agent_enabled'])||(int)$profile['profile_agent_id']!==$source['profile_agent_id'])return false;
    $q=$pdo->prepare('SELECT is_active FROM user_agents WHERE id=? AND owner_user_id=?');$q->execute([$source['profile_agent_id'],$source['owner_user_id']]);if(!$q->fetchColumn())return false;
    $owner=profile_user_row($pdo,$source['owner_user_id']);if(!$owner)return false;
    if(!function_exists('vp3_observation_personal_permission_v1'))require_once __DIR__.'/agent-observation-authority-v1.php';
    return vp3_observation_personal_permission_v1($pdo,$owner,'profile_agent.access')&&vp3_observation_personal_permission_v1($pdo,$owner,'profile_chat.access');
}
function vp3_profile_visitor_replies_current_authority_v1(PDO $pdo,array $authority): bool
{
    $owner=(int)($authority['owner_user_id']??0);
    if(!vp3_profile_agent_conversation_authority_valid_v1($authority,$owner)||$authority['transport']!=='native')return false;
    if(function_exists('reset_current_user_cache'))reset_current_user_cache();$visitor=(int)(current_user()['id']??0);
    if($visitor!==$authority['visitor_user_id']||$visitor===$owner||vp3_profile_visitor_replies_member_revision_v1($pdo,$visitor)===null)return false;
    return hash_equals($authority['credential_hash'],profile_conversation_native_authority_v1($owner,$visitor)['credential_hash']);
}
function vp3_profile_visitor_replies_subscription_v1(PDO $pdo,int $cid,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_subscriptions_v1 WHERE conversation_id=?'.($lock?vp3_profile_visitor_replies_lock_v1($pdo):''));$q->execute([$cid]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_profile_visitor_replies_subscription_matches_v1(array $subscription,array $source): bool
{
    foreach(['owner_user_id','conversation_id','profile_agent_id','profile_session_id','visitor_user_id'] as $key)if((int)$subscription[$key]!==$source[$key])return false;
    return hash_equals((string)$subscription['binding_hash'],$source['binding_hash']);
}
function vp3_profile_visitor_replies_bound_v1(PDO $pdo,array $ctx,int $cid,bool $lock=false): array
{
    if(!vp3_profile_visitor_replies_ready_v1($pdo))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_UNAVAILABLE',503);
    $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx,$lock);
    vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid);
    $source=vp3_profile_visitor_replies_source_v1($pdo,(int)$ctx['owner_user_id'],$cid,$lock);
    if(!$source||($ctx['conversation_authority']['transport']??null)!=='native')vp3_profile_visitor_replies_error_v1();
    return $source;
}

function vp3_profile_visitor_replies_account_ready_v1(PDO $pdo): bool
{
    if(!function_exists('vp3_browser_trust_notify_v2080')||!function_exists('create_notification'))return false;
    try{$pdo->query('SELECT user_id,notification_type,enabled FROM browser_notification_preferences_v2080 WHERE 1=0');$pdo->query('SELECT id,user_id,event_key,target_url FROM browser_notifications_v2080 WHERE 1=0');$pdo->query('SELECT id,user_id,source_type,source_id,type,target_url FROM notifications WHERE 1=0');return true;}
    catch(PDOException $error){if(in_array((string)$error->getCode(),['42S02','42S22'],true)||($error->errorInfo[1]??0)===1)return false;throw $error;}
}
function vp3_profile_visitor_replies_preference_v1(PDO $pdo,int $visitor): bool
{
    if($visitor<1||!vp3_profile_visitor_replies_account_ready_v1($pdo))return false;
    if($pdo->inTransaction()){
        // Current locking read also serializes an existing preference change
        // with the atomic account notification carrier write.
        $q=$pdo->prepare("SELECT enabled FROM browser_notification_preferences_v2080 WHERE user_id=? AND notification_type='replies'".vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([$visitor]);$value=$q->fetchColumn();return $value===false?true:(bool)$value;
    }
    return vp3_browser_trust_pref_v2080($pdo,$visitor,'replies');
}
function vp3_profile_visitor_replies_mail_config_v1(): ?array
{
    if(!function_exists('site_config')||!function_exists('ai_encrypt_secret')||!function_exists('ai_decrypt_secret'))return null;
    if(!(bool)site_config('send_profile_reply_email',(bool)site_config('send_contact_email',false)))return null;
    $sender=trim((string)setting('contact_email',(string)site_config('email','')));
    $base=rtrim(trim((string)site_config('base_url','')),'/');$parts=parse_url($base);
    if(!filter_var($sender,FILTER_VALIDATE_EMAIL)||strpbrk($sender,"\r\n")!==false||!is_array($parts)||!filter_var($base,FILTER_VALIDATE_URL)
        ||!in_array($parts['scheme']??'',['https','http'],true)||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])
        ||(($parts['scheme']??'')==='http'&&!in_array($parts['host']??'',['localhost','127.0.0.1','[::1]'],true)))return null;
    return ['sender'=>$sender,'base_url'=>$base];
}
function vp3_profile_visitor_replies_email_v1(mixed $value): string
{
    if(!is_string($value)||strlen($value)>190||strpbrk($value,"\r\n")!==false)vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);
    $email=strtolower(trim($value));if(!filter_var($email,FILTER_VALIDATE_EMAIL))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);return $email;
}
function vp3_profile_visitor_replies_mask_v1(?array $row): ?string
{
    if(!$row||$row['channel']!=='email'||!function_exists('ai_decrypt_secret'))return null;
    $email=ai_decrypt_secret((string)$row['email_enc']);if(!filter_var($email,FILTER_VALIDATE_EMAIL))return null;
    [$name,$domain]=explode('@',$email,2);return mb_substr($name,0,1).'***@'.$domain;
}
function vp3_profile_visitor_replies_public_v1(PDO $pdo,array $ctx,int $cid): array
{
    $ready=vp3_profile_visitor_replies_ready_v1($pdo)&&($ctx['conversation_authority']['transport']??null)==='native';
    $visitor=(int)($ctx['visitor']['id']??0);$crypto=function_exists('ai_encrypt_secret')&&function_exists('ai_decrypt_secret');
    $out=['contract'=>VP3_PROFILE_VISITOR_REPLIES_V1,'ready'=>$ready,'conversation_id'=>$cid,'revision'=>0,'status'=>'off','channel'=>null,'destination_label'=>null,
        'channels'=>['account'=>$crypto&&$visitor>0&&vp3_profile_visitor_replies_account_ready_v1($pdo),'email'=>vp3_profile_visitor_replies_mail_config_v1()!==null&&vp3_profile_visitor_replies_crm_ready_v1($pdo)],
        'account_preference_enabled'=>vp3_profile_visitor_replies_preference_v1($pdo,$visitor),'verification_status'=>null,'server_now_ms'=>vp3_profile_visitor_replies_now_v1()];
    if(!$ready||$cid<1)return $out;
    $source=vp3_profile_visitor_replies_bound_v1($pdo,$ctx,$cid);$row=vp3_profile_visitor_replies_subscription_v1($pdo,$cid);
    if(!$row)return $out;if(!vp3_profile_visitor_replies_subscription_matches_v1($row,$source))vp3_profile_visitor_replies_error_v1();
    $out['revision']=(int)$row['revision'];$out['status']=$row['status'];$out['channel']=$row['channel'];$out['destination_label']=$row['channel']==='account'?'Your VP3 notifications':vp3_profile_visitor_replies_mask_v1($row);
    if($row['status']==='pending_verification'){
        $q=$pdo->prepare("SELECT status,expires_at_ms FROM profile_visitor_reply_tokens_v1 WHERE conversation_id=? AND kind='verify' AND subscription_revision=? ORDER BY created_at_ms DESC,id DESC LIMIT 1");$q->execute([$cid,(int)$row['revision']]);$token=$q->fetch(PDO::FETCH_ASSOC);
        $out['verification_status']=$token&&$out['server_now_ms']<(int)$token['expires_at_ms']&&in_array($token['status'],['queued','sending','sent','failed','uncertain'],true)?$token['status']:'failed';
    }
    return $out;
}

function vp3_profile_visitor_replies_request_v1(array $input): array
{
    $id=$input['request_id']??null;$revision=$input['revision']??null;
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_int($revision)||$revision<0)vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);
    return [$id,$revision];
}
function vp3_profile_visitor_replies_operation_v1(PDO $pdo,array $source,string $id,string $operation,string $hash): bool
{
    $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_operations_v1 WHERE owner_user_id=? AND request_id=?');$q->execute([$source['owner_user_id'],$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return false;
    if((int)$row['conversation_id']!==$source['conversation_id']||$row['operation']!==$operation||!hash_equals($row['request_hash'],$hash))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_CHANGED',409);return true;
}
function vp3_profile_visitor_replies_remember_v1(PDO $pdo,array $source,string $id,string $operation,string $hash,int $now): void
{
    $pdo->prepare('INSERT INTO profile_visitor_reply_operations_v1(owner_user_id,request_id,conversation_id,operation,request_hash,created_at_ms) VALUES(?,?,?,?,?,?)')->execute([$source['owner_user_id'],$id,$source['conversation_id'],$operation,$hash,$now]);
}
function vp3_profile_visitor_replies_cancel_pending_v1(PDO $pdo,int $cid,int $now): void
{
    $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='suppressed',failure_code='subscription_stopped' WHERE conversation_id=? AND notification_status='queued'")->execute([$cid]);
    $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET revoked_at_ms=COALESCE(revoked_at_ms,?),token_enc='',status=CASE WHEN status='queued' THEN 'suppressed' ELSE status END WHERE conversation_id=? AND used_at_ms IS NULL")->execute([$now,$cid]);
}
function vp3_profile_visitor_replies_token_v1(PDO $pdo,array $source,array $subscription,string $kind,?int $messageId,int $now): array
{
    $raw=bin2hex(random_bytes(32));$id=bin2hex(random_bytes(16));$revision=vp3_profile_visitor_replies_member_revision_v1($pdo,$source['visitor_user_id']);
    if($revision===null)vp3_profile_visitor_replies_error_v1();
    $enc=ai_encrypt_secret($raw);if($enc===''||$enc===$raw)throw new RuntimeException('Reply return encryption is unavailable.');
    $pdo->prepare('INSERT INTO profile_visitor_reply_tokens_v1(id,token_hash,token_enc,kind,conversation_id,owner_user_id,reply_message_id,subscription_revision,identity_revision,visitor_user_id,auth_revision,binding_hash,source_credential_hash,email_hash,status,created_at_ms,expires_at_ms) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id,hash('sha256',$raw),$enc,$kind,$source['conversation_id'],$source['owner_user_id'],$messageId,(int)$subscription['revision'],(int)$subscription['identity_revision'],$source['visitor_user_id'],$revision,$source['binding_hash'],$source['credential_hash'],$subscription['email_hash'],$kind==='verify'?'queued':'prepared',$now,$now+($kind==='verify'?1800000:604800000)]);
    return ['id'=>$id,'raw'=>$raw];
}

/** Serialize the outbound verification budget before any contact or ticket write. */
function vp3_profile_visitor_replies_verification_budget_v1(PDO $pdo,array $source,string $emailHash,int $now): void
{
    if(!$pdo->inTransaction())throw new RuntimeException('Verification budget requires the consent transaction.');
    $limits=[];foreach(['address'=>5,'browser'=>10,'owner'=>100,'site'=>1000] as $scope=>$default){$value=site_config('profile_reply_verify_'.$scope.'_hourly_limit',$default);$limits[$scope]=is_int($value)?max(1,min(10000,$value)):$default;}
    // The lock row makes budgets across different owners atomic. The following
    // locking read is current even under MariaDB repeatable-read isolation.
    $pdo->exec('UPDATE profile_visitor_reply_limits_v1 SET id=id WHERE id=1');
    $q=$pdo->query('SELECT id FROM profile_visitor_reply_limits_v1 WHERE id=1'.vp3_profile_visitor_replies_lock_v1($pdo));if(!$q->fetchColumn())vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_UNAVAILABLE',503);
    $q=$pdo->prepare("SELECT owner_user_id,source_credential_hash,email_hash FROM profile_visitor_reply_tokens_v1 WHERE kind='verify' AND created_at_ms>? ORDER BY created_at_ms,id LIMIT ".($limits['site']+1).vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([$now-3600000]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $counts=['address'=>0,'browser'=>0,'owner'=>0,'site'=>count($rows)];
    foreach($rows as $row){if((int)$row['owner_user_id']===$source['owner_user_id'])$counts['owner']++;if(hash_equals((string)$row['source_credential_hash'],$source['credential_hash']))$counts['browser']++;if(hash_equals((string)$row['email_hash'],$emailHash))$counts['address']++;}
    foreach($limits as $scope=>$limit)if($counts[$scope]>=$limit)vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RATE_LIMITED',429);
}

function vp3_profile_visitor_replies_subscribe_v1(PDO $pdo,array $ctx,int $cid,array $input): array
{
    [$request,$expected]=vp3_profile_visitor_replies_request_v1($input);$channel=$input['channel']??null;
    if(!in_array($channel,['account','email'],true))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);
    $email=$channel==='email'?vp3_profile_visitor_replies_email_v1($input['email']??null):null;
    if($channel==='account'&&array_key_exists('email',$input))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);
    if($channel==='email'&&(($input['share_email_with_owner']??null)!==true||($input['email_owner_answer']??null)!==true))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);
    $hash=hash('sha256',json_encode([$cid,$expected,$channel,$email,$channel==='email'?'vp3.profile-email-consent.v1':null],JSON_THROW_ON_ERROR));
    vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$ctx,$cid,$request,$expected,$channel,$email,$hash):void{
        $source=vp3_profile_visitor_replies_bound_v1($pdo,$ctx,$cid,true);$now=vp3_profile_visitor_replies_now_v1();
        if(vp3_profile_visitor_replies_operation_v1($pdo,$source,$request,'subscribe',$hash))return;
        $row=vp3_profile_visitor_replies_subscription_v1($pdo,$cid,true);if($row&&!vp3_profile_visitor_replies_subscription_matches_v1($row,$source))vp3_profile_visitor_replies_error_v1();
        if((int)($row['revision']??0)!==$expected)vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_CHANGED',409);
        if(!function_exists('ai_encrypt_secret')||!function_exists('ai_decrypt_secret'))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_UNAVAILABLE',503);
        if($channel==='account'&&!vp3_profile_visitor_replies_preference_v1($pdo,$source['visitor_user_id']))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_PREFERENCE_DISABLED',409);
        if($channel==='email'&&(!vp3_profile_visitor_replies_mail_config_v1()||!vp3_profile_visitor_replies_crm_ready_v1($pdo)))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_EMAIL_UNAVAILABLE',503);
        $emailHash=$email===null?null:hash('sha256',$email);$sameIdentity=$row&&$row['channel']===$channel&&$row['email_hash']===$emailHash&&$row['verified_at_ms']!==null;
        if($channel==='email'&&!$sameIdentity){
            vp3_profile_visitor_replies_verification_budget_v1($pdo,$source,$emailHash,$now);
        }
        vp3_profile_visitor_replies_cancel_pending_v1($pdo,$cid,$now);
        $revision=$expected+1;$identity=$sameIdentity?(int)$row['identity_revision']:(int)($row['identity_revision']??0)+1;
        $verified=$channel==='account'||$sameIdentity;$status=$verified?'enabled':'pending_verification';$verifiedAt=$sameIdentity?(int)$row['verified_at_ms']:($verified?$now:null);
        $emailEnc=$email===null?null:($sameIdentity?$row['email_enc']:ai_encrypt_secret($email));
        $consent=$channel==='email'?1:0;$consentVersion=$consent?'vp3.profile-email-consent.v1':'vp3.profile-account-consent.v1';
        if($row)$pdo->prepare('UPDATE profile_visitor_reply_subscriptions_v1 SET channel=?,email_enc=?,email_hash=?,status=?,revision=?,identity_revision=?,verified_at_ms=?,consent_version=?,email_answer_consent=?,owner_contact_consent=?,consented_at_ms=?,updated_at_ms=? WHERE conversation_id=?')->execute([$channel,$emailEnc,$emailHash,$status,$revision,$identity,$verifiedAt,$consentVersion,$consent,$consent,$now,$now,$cid]);
        else $pdo->prepare('INSERT INTO profile_visitor_reply_subscriptions_v1(conversation_id,owner_user_id,profile_agent_id,profile_session_id,visitor_user_id,binding_hash,channel,email_enc,email_hash,status,revision,identity_revision,verified_at_ms,consent_version,email_answer_consent,owner_contact_consent,consented_at_ms,created_at_ms,updated_at_ms) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$cid,$source['owner_user_id'],$source['profile_agent_id'],$source['profile_session_id'],$source['visitor_user_id'],$source['binding_hash'],$channel,$emailEnc,$emailHash,$status,$revision,$identity,$verifiedAt,$consentVersion,$consent,$consent,$now,$now,$now]);
        $saved=vp3_profile_visitor_replies_subscription_v1($pdo,$cid,true);
        if(!$verified)vp3_profile_visitor_replies_token_v1($pdo,$source,$saved,'verify',null,$now);
        elseif($channel==='email')vp3_profile_visitor_replies_crm_sync_v1($pdo,$saved);
        vp3_profile_visitor_replies_remember_v1($pdo,$source,$request,'subscribe',$hash,$now);
    });
    return vp3_profile_visitor_replies_public_v1($pdo,$ctx,$cid);
}
function vp3_profile_visitor_replies_stop_v1(PDO $pdo,array $ctx,int $cid,array $input): array
{
    [$request,$expected]=vp3_profile_visitor_replies_request_v1($input);$hash=hash('sha256',json_encode([$cid,$expected],JSON_THROW_ON_ERROR));
    vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$ctx,$cid,$request,$expected,$hash):void{
        $source=vp3_profile_visitor_replies_bound_v1($pdo,$ctx,$cid,true);$now=vp3_profile_visitor_replies_now_v1();
        if(vp3_profile_visitor_replies_operation_v1($pdo,$source,$request,'stop',$hash))return;
        $row=vp3_profile_visitor_replies_subscription_v1($pdo,$cid,true);if(!$row||(int)$row['revision']!==$expected||!vp3_profile_visitor_replies_subscription_matches_v1($row,$source))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_CHANGED',409);
        vp3_profile_visitor_replies_cancel_pending_v1($pdo,$cid,$now);
        $pdo->prepare("UPDATE profile_visitor_reply_subscriptions_v1 SET status='stopped',revision=revision+1,updated_at_ms=? WHERE conversation_id=?")->execute([$now,$cid]);
        vp3_profile_visitor_replies_remember_v1($pdo,$source,$request,'stop',$hash,$now);
    });
    return vp3_profile_visitor_replies_public_v1($pdo,$ctx,$cid);
}

function vp3_profile_visitor_replies_message_hash_v1(array $message): string
{
    return hash('sha256',json_encode([(int)$message['id'],(int)$message['conversation_id'],(string)$message['sender_type'],(int)($message['sender_user_id']??0),(string)$message['message']],JSON_THROW_ON_ERROR));
}
function vp3_profile_visitor_replies_owner_message_v1(PDO $pdo,array $source,int $messageId,bool $committed=true): ?array
{
    $q=$pdo->prepare("SELECT * FROM profile_agent_messages WHERE id=? AND conversation_id=? AND sender_type='owner' AND sender_user_id=?");$q->execute([$messageId,$source['conversation_id'],$source['owner_user_id']]);$message=$q->fetch(PDO::FETCH_ASSOC);
    if(!$message)return null;$context=vp3_profile_visitor_replies_json_v1($message['context_json']);if(!$context)return null;
    if(isset($context['profile_handoff'])){
        $marker=$context['profile_handoff'];
        if(!is_array($marker)||($marker['contract']??null)!==VP3_PROFILE_HANDOFF_PA3||!is_int($marker['turn_id']??null)||$marker['turn_id']<1||!is_string($marker['owner_request_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$marker['owner_request_id']))return null;
        $q=$pdo->prepare('SELECT id FROM profile_agent_handoff_turns_pa3 WHERE id=? AND owner_user_id=? AND conversation_id=? AND profile_agent_id=? AND profile_session_id=? AND visitor_user_id=?');$q->execute([$marker['turn_id'],$source['owner_user_id'],$source['conversation_id'],$source['profile_agent_id'],$source['profile_session_id'],$source['visitor_user_id']]);if(!$q->fetchColumn())return null;
        if($committed){$q=$pdo->prepare("SELECT message_id FROM profile_agent_handoff_operations_pa3 WHERE owner_user_id=? AND request_id=? AND turn_id=? AND operation='reply'");$q->execute([$source['owner_user_id'],$marker['owner_request_id'],$marker['turn_id']]);if((int)$q->fetchColumn()!==$messageId)return null;}
    }elseif(isset($context['profile_owner_reply_v1'])){
        if(!function_exists('vp3_profile_owner_reply_marker_v1'))require_once __DIR__.'/profile-owner-reply-v1.php';
        $marker=$context['profile_owner_reply_v1'];$request=is_array($marker)?($marker['request_id']??null):null;
        if(!is_string($request)||!preg_match('/^[a-f0-9]{32}$/D',$request))return null;
        if($marker!==vp3_profile_owner_reply_marker_v1($source['owner_user_id'],$source['conversation_id'],$request,(string)$message['message']))return null;
    }else return null;
    return $message;
}

/** Shared owner evidence wakes the private Agent, independent of the public responder. */
function vp3_profile_visitor_replies_wake_v1(PDO $pdo,int $owner): void
{
    require_once __DIR__.'/agent-coordination-source-change-v1.php';
    vp3_coordination_source_changed_v1($pdo,$owner,null);
}

/** Called in the same transaction as the exact canonical owner message. No provider work. */
function vp3_profile_visitor_replies_record_owner_v1(PDO $pdo,int $owner,int $cid,int $messageId): void
{
    if(!vp3_profile_visitor_replies_ready_v1($pdo))return;
    if(!$pdo->inTransaction())throw new RuntimeException('Reply evidence requires the owner message transaction.');
    $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid,true);if(!$source)return;
    $message=vp3_profile_visitor_replies_owner_message_v1($pdo,$source,$messageId,false);if(!$message)vp3_profile_visitor_replies_error_v1();
    $hash=vp3_profile_visitor_replies_message_hash_v1($message);$q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE reply_message_id=?');$q->execute([$messageId]);$prior=$q->fetch(PDO::FETCH_ASSOC);
    if($prior){if((int)$prior['owner_user_id']!==$owner||(int)$prior['conversation_id']!==$cid||!hash_equals($prior['message_hash'],$hash)||!hash_equals($prior['binding_hash'],$source['binding_hash']))vp3_profile_visitor_replies_error_v1();return;}
    $sub=vp3_profile_visitor_replies_subscription_v1($pdo,$cid,true);$eligible=$sub&&vp3_profile_visitor_replies_subscription_matches_v1($sub,$source)&&in_array($sub['status'],['enabled','pending_verification'],true);
    $state=$eligible?'queued':'none';$reason='';
    if($eligible&&$sub['channel']==='account'&&!vp3_profile_visitor_replies_preference_v1($pdo,$source['visitor_user_id'])){$state='suppressed';$reason='reply_preference_disabled';}
    elseif($eligible&&$sub['status']==='pending_verification')$reason='awaiting_verification';
    $now=vp3_profile_visitor_replies_now_v1();
    $pdo->prepare('INSERT INTO profile_visitor_reply_events_v1(reply_message_id,conversation_id,owner_user_id,profile_agent_id,visitor_user_id,binding_hash,message_hash,saved_at_ms,channel,subscription_revision,notification_status,queued_at_ms,failure_code) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$messageId,$cid,$owner,$source['profile_agent_id'],$source['visitor_user_id'],$source['binding_hash'],$hash,$now,$eligible?$sub['channel']:null,$eligible?(int)$sub['revision']:null,$state,$state==='queued'?$now:null,$reason]);
    vp3_profile_visitor_replies_wake_v1($pdo,$owner);
}
/** A later committed visitor message proves continuation, independently of viewing. */
function vp3_profile_visitor_replies_record_visitor_v1(PDO $pdo,int $owner,int $cid,int $messageId): void
{
    if(!vp3_profile_visitor_replies_ready_v1($pdo))return;
    if(!$pdo->inTransaction())throw new RuntimeException('Visitor reply evidence requires the visitor message transaction.');
    $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid,true);if(!$source)return;
    $q=$pdo->prepare("SELECT sender_user_id FROM profile_agent_messages WHERE id=? AND conversation_id=? AND sender_type='visitor'");$q->execute([$messageId,$cid]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)($row['sender_user_id']??0)!==$source['visitor_user_id'])vp3_profile_visitor_replies_error_v1();
    $now=vp3_profile_visitor_replies_now_v1();
    $pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET replied_at_ms=?,visitor_reply_message_id=? WHERE owner_user_id=? AND conversation_id=? AND reply_message_id<? AND replied_at_ms IS NULL AND saved_at_ms<=? AND binding_hash=?')->execute([$now,$messageId,$owner,$cid,$messageId,$now,$source['binding_hash']]);
    vp3_profile_visitor_replies_wake_v1($pdo,$owner);
}
function vp3_profile_visitor_replies_unknown_v1(int $cid,int $mid): array
{
    return ['contract'=>VP3_PROFILE_REPLY_EVIDENCE_V1,'message_id'=>$mid,'conversation_id'=>$cid,'available'=>false,'saved_at_ms'=>null,'channel'=>null,'notification_status'=>'unknown',
        'queued_at_ms'=>null,'sent_at_ms'=>null,'failed_at_ms'=>null,'viewed_at_ms'=>null,'replied_at_ms'=>null,'visitor_reply_message_id'=>null];
}
function vp3_profile_visitor_replies_evidence_v1(PDO $pdo,int $owner,array $row,?array $source=null): array
{
    $cid=(int)$row['conversation_id'];$mid=(int)$row['reply_message_id'];$unknown=vp3_profile_visitor_replies_unknown_v1($cid,$mid);
    if((int)$row['owner_user_id']!==$owner)return $unknown;
    $source??=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid);if(!$source||(int)$row['profile_agent_id']!==$source['profile_agent_id']||(int)$row['visitor_user_id']!==$source['visitor_user_id']||!hash_equals((string)$row['binding_hash'],$source['binding_hash']))return $unknown;
    $message=vp3_profile_visitor_replies_owner_message_v1($pdo,$source,$mid);
    if(!$message||!hash_equals((string)$row['message_hash'],vp3_profile_visitor_replies_message_hash_v1($message)))return $unknown;
    $state=$row['notification_status'];if(!in_array($state,['none','queued','sending','sent','failed','suppressed','uncertain'],true)||!in_array($row['channel'],[null,'account','email'],true))return $unknown;
    $out=$unknown;$out['available']=true;$out['notification_status']=$state;$out['channel']=$row['channel'];
    foreach(['saved_at_ms','queued_at_ms','sent_at_ms','failed_at_ms','viewed_at_ms','replied_at_ms'] as $key){
        if($row[$key]===null)continue;
        if(!ctype_digit((string)$row[$key])||(int)$row[$key]<1||($key!=='saved_at_ms'&&(int)$row[$key]<(int)$row['saved_at_ms']))return $unknown;
        $out[$key]=(int)$row[$key];
    }
    if($out['saved_at_ms']===null||($state==='sent'&&$out['sent_at_ms']===null)||($state==='failed'&&$out['failed_at_ms']===null))return $unknown;
    if($out['sent_at_ms']!==null&&$row['channel']==='account'){
        $q=$pdo->prepare("SELECT n.id FROM notifications n INNER JOIN browser_notifications_v2080 b ON b.id=n.source_id AND n.source_type='browser_phase9' AND n.user_id=b.user_id WHERE n.id=? AND n.type='browser_replies' AND b.id=? AND b.user_id=? AND b.event_key=?");
        $q->execute([(int)$row['notification_id'],(int)$row['browser_notification_id'],$source['visitor_user_id'],'profile-reply:'.$owner.':'.$mid]);if(!$q->fetchColumn())return $unknown;
    }
    if($out['sent_at_ms']!==null&&$row['channel']==='email'){
        $q=$pdo->prepare("SELECT id FROM profile_visitor_reply_tokens_v1 WHERE kind='return' AND owner_user_id=? AND conversation_id=? AND reply_message_id=? AND binding_hash=? AND subscription_revision=? AND status='sent' AND sent_at_ms=?");
        $q->execute([$owner,$cid,$mid,$source['binding_hash'],(int)$row['subscription_revision'],$out['sent_at_ms']]);if(!$q->fetchColumn())return $unknown;
    }
    if($row['visitor_reply_message_id']!==null){
        $reply=(int)$row['visitor_reply_message_id'];$q=$pdo->prepare("SELECT id FROM profile_agent_messages WHERE id=? AND conversation_id=? AND sender_type='visitor' AND COALESCE(sender_user_id,0)=?");
        foreach([$reply,$cid,$source['visitor_user_id']] as $index=>$value)$q->bindValue($index+1,$value,PDO::PARAM_INT);$q->execute();
        if($reply<=$mid||!$q->fetchColumn()||$out['replied_at_ms']===null)return $unknown;$out['visitor_reply_message_id']=$reply;
    }elseif($out['replied_at_ms']!==null)return $unknown;
    return $out;
}
function vp3_profile_visitor_replies_owner_messages_read_v1(PDO $pdo,int $owner,int $cid,array $messages): array
{
    $ready=vp3_profile_visitor_replies_ready_v1($pdo);$source=$ready?vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid):null;
    $ids=[];foreach($messages as $message)if(($message['sender_type']??null)==='owner')$ids[]=(int)($message['id']??$message['message_id']??0);$ids=array_values(array_unique(array_filter($ids,static fn(int $id):bool=>$id>0)));$rows=[];
    if($ready&&$source&&$ids){$q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE owner_user_id=? AND conversation_id=? AND reply_message_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute([$owner,$cid,...$ids]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$rows[(int)$row['reply_message_id']]=$row;}
    foreach($messages as &$message){
        unset($message['reply_delivery']);if(($message['sender_type']??null)!=='owner')continue;$mid=(int)($message['id']??$message['message_id']??0);if($mid<1)continue;
        $message['reply_delivery']=isset($rows[$mid])?vp3_profile_visitor_replies_evidence_v1($pdo,$owner,$rows[$mid],$source):vp3_profile_visitor_replies_unknown_v1($cid,$mid);
    }unset($message);return $messages;
}
/** A failed optional receipt read must not erase an already-authorized conversation. */
function vp3_profile_visitor_replies_owner_messages_v1(PDO $pdo,int $owner,int $cid,array $messages): array
{
    try{return vp3_profile_visitor_replies_owner_messages_read_v1($pdo,$owner,$cid,$messages);}
    catch(PDOException $error){
        foreach($messages as &$message){unset($message['reply_delivery']);$mid=(int)($message['id']??$message['message_id']??0);if(($message['sender_type']??null)==='owner'&&$mid>0)$message['reply_delivery']=vp3_profile_visitor_replies_unknown_v1($cid,$mid);}unset($message);return $messages;
    }
}
function vp3_profile_visitor_replies_owner_rows_v1(PDO $pdo,int $owner,int $limit=10001): array
{
    $ready=vp3_profile_visitor_replies_ready_v1($pdo);$out=['contract'=>VP3_PROFILE_REPLY_EVIDENCE_V1,'ready'=>$ready,'items'=>[],'truncated'=>false];if(!$ready||$owner<1)return $out;
    $limit=max(1,min(10001,$limit));$q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE owner_user_id=? ORDER BY saved_at_ms DESC,reply_message_id DESC LIMIT '.($limit+1));$q->execute([$owner]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$out['truncated']=count($rows)>$limit;$sources=[];
    foreach(array_slice($rows,0,$limit) as $row){$cid=(int)$row['conversation_id'];if(!array_key_exists($cid,$sources))$sources[$cid]=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid);$out['items'][]=vp3_profile_visitor_replies_evidence_v1($pdo,$owner,$row,$sources[$cid]);}
    return $out;
}
function vp3_profile_visitor_replies_viewed_v1(PDO $pdo,array $ctx,int $cid,array $messageIds): array
{
    if(!array_is_list($messageIds)||!$messageIds||count($messageIds)>50)vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);
    foreach($messageIds as $id)if(!is_int($id)||$id<1)vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_INVALID',422);
    $messageIds=array_values(array_unique($messageIds));$marked=vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$ctx,$cid,$messageIds):array{
        $source=vp3_profile_visitor_replies_bound_v1($pdo,$ctx,$cid,true);$now=vp3_profile_visitor_replies_now_v1();$marked=[];$changed=false;
        foreach($messageIds as $id){
            if(!vp3_profile_visitor_replies_owner_message_v1($pdo,$source,$id))vp3_profile_visitor_replies_error_v1();
            $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE reply_message_id=? AND owner_user_id=? AND conversation_id=?'.vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([$id,$source['owner_user_id'],$cid]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)continue;$evidence=vp3_profile_visitor_replies_evidence_v1($pdo,$source['owner_user_id'],$row,$source);if(!$evidence['available'])continue;
            if($now<(int)$row['saved_at_ms'])continue;
            $pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET viewed_at_ms=COALESCE(viewed_at_ms,?) WHERE reply_message_id=?')->execute([$now,$id]);$marked[]=$id;
            $changed=$changed||$row['viewed_at_ms']===null;
        }
        if($changed)vp3_profile_visitor_replies_wake_v1($pdo,$source['owner_user_id']);
        return $marked;
    });
    return ['contract'=>'vp3.profile-visitor-reply-viewed.v1','conversation_id'=>$cid,'message_ids'=>$marked];
}

/** Narrow additional browser authority; neither a CRM row nor member id is sufficient. */
function vp3_profile_visitor_replies_grant_valid_v1(PDO $pdo,array $conversation,array $authority,?array $marker=null,bool $lock=false): bool
{
    $owner=(int)($conversation['owner_user_id']??0);$cid=(int)($conversation['id']??0);
    // The canonical boundary is also used by signed callbacks carrying a saved
    // native credential. Browser ingress separately checks the current cookie.
    if(!vp3_profile_visitor_replies_ready_v1($pdo)||!vp3_profile_agent_conversation_authority_valid_v1($authority,$owner)||$authority['transport']!=='native')return false;
    if($authority['owner_user_id']!==$owner||$authority['visitor_user_id']!==(int)($conversation['visitor_user_id']??0))return false;
    if($marker!==null&&(($marker['conversation_id']??null)!==$cid||!is_string($marker['grant_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$marker['grant_id'])))return false;
    $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid,$lock);if(!$source||!vp3_profile_visitor_replies_policy_v1($pdo,$source))return false;
    $now=vp3_profile_visitor_replies_now_v1();$sql='SELECT g.*,t.owner_user_id AS ticket_owner,t.conversation_id AS ticket_conversation,t.visitor_user_id AS ticket_visitor,t.auth_revision AS ticket_auth_revision,t.identity_revision AS ticket_identity_revision,t.binding_hash AS ticket_binding_hash,t.source_credential_hash AS ticket_source_credential_hash,t.created_at_ms AS ticket_created_at_ms,t.kind AS ticket_kind,t.used_at_ms AS ticket_used_at_ms,t.expires_at_ms AS ticket_expires_at_ms,t.revoked_at_ms AS ticket_revoked_at_ms FROM profile_visitor_reply_grants_v1 g INNER JOIN profile_visitor_reply_tokens_v1 t ON t.id=g.token_id AND t.used_at_ms IS NOT NULL WHERE g.conversation_id=? AND g.owner_user_id=? AND g.credential_hash=? AND g.revoked_at_ms IS NULL AND g.expires_at_ms>?';$params=[$cid,$owner,$authority['credential_hash'],$now];
    if($marker!==null){$sql.=' AND g.id=?';$params[]=$marker['grant_id'];}$sql.=' ORDER BY g.created_at_ms DESC,g.id DESC LIMIT 1'.($lock?vp3_profile_visitor_replies_lock_v1($pdo):'');
    $q=$pdo->prepare($sql);$q->execute($params);$grant=$q->fetch(PDO::FETCH_ASSOC);if(!$grant)return false;
    foreach(['owner_user_id','conversation_id','profile_agent_id','profile_session_id','visitor_user_id'] as $key)if((int)$grant[$key]!==$source[$key])return false;
    if(!hash_equals((string)$grant['binding_hash'],$source['binding_hash'])
        ||(int)$grant['ticket_owner']!==$owner||(int)$grant['ticket_conversation']!==$cid||(int)$grant['ticket_visitor']!==$source['visitor_user_id']
        ||!hash_equals((string)$grant['ticket_binding_hash'],$source['binding_hash'])||!hash_equals((string)$grant['ticket_source_credential_hash'],$source['credential_hash'])
        ||!hash_equals((string)$grant['ticket_auth_revision'],(string)$grant['auth_revision'])
        ||(int)$grant['ticket_identity_revision']!==(int)$grant['identity_revision']||!in_array($grant['ticket_kind'],['verify','return'],true)
        ||$grant['ticket_revoked_at_ms']!==null||(int)$grant['created_at_ms']<1||(int)$grant['created_at_ms']>$now
        ||(int)$grant['ticket_created_at_ms']>(int)$grant['created_at_ms']||(int)$grant['ticket_used_at_ms']!==(int)$grant['created_at_ms']||(int)$grant['ticket_used_at_ms']>=(int)$grant['ticket_expires_at_ms']
        ||(int)$grant['expires_at_ms']>(int)$grant['created_at_ms']+2592000000)return false;
    $revision=vp3_profile_visitor_replies_member_revision_v1($pdo,$source['visitor_user_id']);return $revision!==null&&hash_equals((string)$grant['auth_revision'],$revision);
}

function vp3_profile_visitor_replies_admission_valid_v1(mixed $marker): bool
{
    if(!is_array($marker))return false;$keys=array_keys($marker);sort($keys);
    return $keys===['admitted_at_ms','contract','grant_id','visitor_auth_revision']
        &&$marker['contract']==='vp3.profile-visitor-return-admission.v1'
        &&is_string($marker['grant_id'])&&(bool)preg_match('/^[a-f0-9]{32}$/D',$marker['grant_id'])
        &&is_int($marker['admitted_at_ms'])&&$marker['admitted_at_ms']>0&&$marker['admitted_at_ms']<=9007199254740991
        &&is_string($marker['visitor_auth_revision'])&&($marker['visitor_auth_revision']===''||(bool)preg_match('/^[a-f0-9]{64}$/D',$marker['visitor_auth_revision']));
}

/** Freeze this only while saving an already-authorized native admission. */
function vp3_profile_visitor_replies_capture_authority_v1(PDO $pdo,array $ctx,int $cid): ?array
{
    $owner=(int)($ctx['owner_user_id']??0);$authority=$ctx['conversation_authority']??null;
    if(!vp3_profile_agent_conversation_authority_valid_v1(is_array($authority)?$authority:null,$owner)||$authority['transport']!=='native')return null;
    $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid);
    if(!$source||hash_equals($source['credential_hash'],$authority['credential_hash']))return null;
    if(!$pdo->inTransaction())throw new RuntimeException('Return admission evidence requires its canonical admission transaction.');
    if(!vp3_profile_visitor_replies_grant_valid_v1($pdo,$source['conversation'],$authority,$ctx['visitor_return_grant']??null))vp3_profile_visitor_replies_error_v1();
    $now=vp3_profile_visitor_replies_now_v1();$sql='SELECT id,auth_revision FROM profile_visitor_reply_grants_v1 WHERE owner_user_id=? AND conversation_id=? AND credential_hash=? AND revoked_at_ms IS NULL AND created_at_ms<=? AND expires_at_ms>?';$params=[$owner,$cid,$authority['credential_hash'],$now,$now];
    if(isset($ctx['visitor_return_grant'])){$sql.=' AND id=?';$params[]=$ctx['visitor_return_grant']['grant_id'];}
    $q=$pdo->prepare($sql.' ORDER BY created_at_ms DESC,id DESC LIMIT 1');$q->execute($params);$grant=$q->fetch(PDO::FETCH_ASSOC);
    if(!$grant)vp3_profile_visitor_replies_error_v1();
    $marker=['contract'=>'vp3.profile-visitor-return-admission.v1','grant_id'=>$grant['id'],'admitted_at_ms'=>$now,'visitor_auth_revision'=>$source['visitor_user_id']>0?$grant['auth_revision']:''];
    if(!vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$authority,$now,$marker['visitor_auth_revision'],1,$grant['id']))vp3_profile_visitor_replies_error_v1();
    return $marker;
}

/**
 * Historical provenance only: callers retain their existing owner authorization
 * and exact message/call/event lineage checks. $atMs comes from the canonical
 * saved source, never a query parameter. A coarse source interval must be wholly
 * authorized; a new admission marker supplies exact time for same-second work.
 */
function vp3_profile_visitor_replies_saved_authority_v1(PDO $pdo,array $conversation,array $authority,int $atMs,string $memberRevision='',int $precisionMs=1,?string $grantId=null): bool
{
    $owner=(int)($conversation['owner_user_id']??0);$cid=(int)($conversation['id']??0);
    if(!vp3_profile_agent_conversation_authority_valid_v1($authority,$owner)||$authority['transport']!=='native'||$authority['visitor_user_id']!==(int)($conversation['visitor_user_id']??0))return false;
    $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid);if(!$source)return false;
    foreach(['profile_agent_id','profile_session_id'] as $key)if((int)($conversation[$key]??0)!==$source[$key])return false;
    if(hash_equals($source['credential_hash'],$authority['credential_hash']))return true;
    if(!vp3_profile_visitor_replies_ready_v1($pdo)||$atMs<1||$atMs>9007199254740000||!in_array($precisionMs,[1,1000],true)
        ||($precisionMs===1000&&$atMs%1000!==0)||($grantId!==null&&!preg_match('/^[a-f0-9]{32}$/D',$grantId)))return false;
    if($source['visitor_user_id']===0){if($memberRevision!=='')return false;$revision=hash('sha256','profile-guest-v1');}
    else{if(!preg_match('/^[a-f0-9]{64}$/D',$memberRevision))return false;$revision=$memberRevision;}
    $end=$atMs+$precisionMs-1;
    $sql='SELECT g.*,t.owner_user_id AS ticket_owner,t.conversation_id AS ticket_conversation,t.visitor_user_id AS ticket_visitor,t.auth_revision AS ticket_auth_revision,t.identity_revision AS ticket_identity_revision,t.binding_hash AS ticket_binding_hash,t.source_credential_hash AS ticket_source_credential_hash,t.created_at_ms AS ticket_created_at_ms,t.kind AS ticket_kind,t.used_at_ms AS ticket_used_at_ms,t.expires_at_ms AS ticket_expires_at_ms,t.revoked_at_ms AS ticket_revoked_at_ms FROM profile_visitor_reply_grants_v1 g INNER JOIN profile_visitor_reply_tokens_v1 t ON t.id=g.token_id WHERE g.owner_user_id=? AND g.conversation_id=? AND g.credential_hash=? AND g.created_at_ms<=? AND g.expires_at_ms>? AND (g.revoked_at_ms IS NULL OR g.revoked_at_ms>?)';
    $params=[$owner,$cid,$authority['credential_hash'],$atMs,$end,$end];if($grantId!==null){$sql.=' AND g.id=?';$params[]=$grantId;}$sql.=' ORDER BY g.created_at_ms DESC,g.id DESC LIMIT 20';
    $q=$pdo->prepare($sql);$q->execute($params);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $grant){
        $valid=true;foreach(['owner_user_id','conversation_id','profile_agent_id','profile_session_id','visitor_user_id'] as $key)if((int)$grant[$key]!==$source[$key]){$valid=false;break;}if(!$valid)continue;
        if(!hash_equals($grant['binding_hash'],$source['binding_hash'])||!hash_equals($grant['auth_revision'],$revision)
            ||(int)$grant['ticket_owner']!==$owner||(int)$grant['ticket_conversation']!==$cid||(int)$grant['ticket_visitor']!==$source['visitor_user_id']
            ||!hash_equals((string)$grant['ticket_binding_hash'],$source['binding_hash'])||!hash_equals((string)$grant['ticket_source_credential_hash'],$source['credential_hash'])
            ||!hash_equals((string)$grant['ticket_auth_revision'],$revision)
            ||(int)$grant['ticket_identity_revision']!==(int)$grant['identity_revision']||!in_array($grant['ticket_kind'],['verify','return'],true)
            ||(int)$grant['ticket_created_at_ms']>(int)$grant['created_at_ms']||(int)$grant['ticket_used_at_ms']!==(int)$grant['created_at_ms']||(int)$grant['ticket_used_at_ms']<1||(int)$grant['ticket_used_at_ms']>=(int)$grant['ticket_expires_at_ms']
            ||($grant['ticket_revoked_at_ms']!==null&&(int)$grant['ticket_revoked_at_ms']<=$end)
            ||(int)$grant['expires_at_ms']>(int)$grant['created_at_ms']+2592000000)continue;
        return true;
    }
    return false;
}

/** Adapt only the requested conversation. The current browser credential remains current. */
function vp3_profile_visitor_replies_return_context_v1(PDO $pdo,array $ctx,int $cid): array
{
    if($cid<1||!vp3_profile_visitor_replies_ready_v1($pdo)||($ctx['conversation_authority']['transport']??null)!=='native')return $ctx;
    if(!vp3_profile_visitor_replies_current_authority_v1($pdo,$ctx['conversation_authority']))return $ctx;
    $owner=(int)($ctx['owner_user_id']??0);$source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid);if(!$source)return $ctx;
    $authority=$ctx['conversation_authority'];
    // The original browser needs no new authority and retains its canonical path.
    if($source['profile_session_id']===(int)($ctx['session_id']??0)&&hash_equals($source['credential_hash'],(string)$authority['credential_hash']))return $ctx;
    $q=$pdo->prepare('SELECT id FROM profile_visitor_reply_grants_v1 WHERE owner_user_id=? AND conversation_id=? AND credential_hash=? AND revoked_at_ms IS NULL AND expires_at_ms>? ORDER BY created_at_ms DESC,id DESC LIMIT 1');$q->execute([$owner,$cid,$authority['credential_hash'],vp3_profile_visitor_replies_now_v1()]);$id=$q->fetchColumn();if(!$id)return $ctx;
    $marker=['grant_id'=>(string)$id,'conversation_id'=>$cid];if(!vp3_profile_visitor_replies_grant_valid_v1($pdo,$source['conversation'],$authority,$marker))return $ctx;
    $q=$pdo->prepare('SELECT * FROM profile_visit_sessions WHERE id=? AND owner_user_id=?');$q->execute([$source['profile_session_id'],$owner]);$session=$q->fetch(PDO::FETCH_ASSOC);if(!$session)return $ctx;
    $ctx['session']=$session;$ctx['session_id']=$source['profile_session_id'];$ctx['visitor_return_grant']=$marker;return $ctx;
}

/** Tokens are consumed by explicit POST only; link previews must never call this. */
function vp3_profile_visitor_replies_redeem_v1(PDO $pdo,array $ctx,string $token): array
{
    if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!vp3_profile_visitor_replies_ready_v1($pdo))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
    $result=vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$ctx,$token):array{
        $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx,true);$authority=$ctx['conversation_authority'];
        if(!vp3_profile_visitor_replies_current_authority_v1($pdo,$authority))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
        $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_tokens_v1 WHERE token_hash=?'.vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([hash('sha256',$token)]);$ticket=$q->fetch(PDO::FETCH_ASSOC);$now=vp3_profile_visitor_replies_now_v1();
        if(!$ticket||(int)$ticket['owner_user_id']!==(int)$ctx['owner_user_id']||(int)$ticket['visitor_user_id']!==$authority['visitor_user_id'])vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
        $cid=(int)$ticket['conversation_id'];$source=vp3_profile_visitor_replies_source_v1($pdo,(int)$ticket['owner_user_id'],$cid,true);
        $sub=vp3_profile_visitor_replies_subscription_v1($pdo,$cid,true);$revision=vp3_profile_visitor_replies_member_revision_v1($pdo,(int)$ticket['visitor_user_id']);
        if(!$source||!$sub||!vp3_profile_visitor_replies_subscription_matches_v1($sub,$source)||!vp3_profile_visitor_replies_policy_v1($pdo,$source)
            ||!hash_equals((string)$ticket['binding_hash'],$source['binding_hash'])
            ||$revision===null||!hash_equals((string)$ticket['auth_revision'],$revision))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
        if($ticket['used_at_ms']!==null){
            $q=$pdo->prepare('SELECT id,credential_hash FROM profile_visitor_reply_grants_v1 WHERE token_id=?');$q->execute([$ticket['id']]);$prior=$q->fetch(PDO::FETCH_ASSOC);
            $marker=$prior?['grant_id'=>$prior['id'],'conversation_id'=>$cid]:null;
            if(!$prior||!hash_equals($prior['credential_hash'],$authority['credential_hash'])||!vp3_profile_visitor_replies_grant_valid_v1($pdo,$source['conversation'],$authority,$marker,true))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
            return ['conversation_id'=>$cid,'reply_message_id'=>(int)($ticket['reply_message_id']??0),'duplicate'=>true];
        }
        if($ticket['revoked_at_ms']!==null||(int)$ticket['expires_at_ms']<=$now||(int)$ticket['subscription_revision']!==(int)$sub['revision']||(int)$ticket['identity_revision']!==(int)$sub['identity_revision']||!in_array($sub['status'],['enabled','pending_verification'],true)||!in_array($ticket['status'],['sent','sending','uncertain'],true))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
        if($ticket['kind']==='verify'){
            if($sub['channel']!=='email'||$sub['status']!=='pending_verification'||$sub['email_hash']!==$ticket['email_hash']||$sub['consent_version']!=='vp3.profile-email-consent.v1'||!(bool)$sub['email_answer_consent']||!(bool)$sub['owner_contact_consent'])vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
            $pdo->prepare("UPDATE profile_visitor_reply_subscriptions_v1 SET status='enabled',verified_at_ms=?,updated_at_ms=? WHERE conversation_id=?")->execute([$now,$now,$cid]);
            $sub=vp3_profile_visitor_replies_subscription_v1($pdo,$cid,true);
            vp3_profile_visitor_replies_crm_sync_v1($pdo,$sub);
        }elseif($ticket['kind']==='return'){
            if($sub['verified_at_ms']===null||!vp3_profile_visitor_replies_owner_message_v1($pdo,$source,(int)$ticket['reply_message_id']))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
            $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE reply_message_id=? AND owner_user_id=? AND conversation_id=?');$q->execute([(int)$ticket['reply_message_id'],$source['owner_user_id'],$cid]);$event=$q->fetch(PDO::FETCH_ASSOC);
            if(!$event||!vp3_profile_visitor_replies_evidence_v1($pdo,$source['owner_user_id'],$event,$source)['available'])vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
        }else vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_RETURN_UNAVAILABLE',404);
        $grantId=bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO profile_visitor_reply_grants_v1(id,token_id,conversation_id,owner_user_id,profile_agent_id,profile_session_id,visitor_user_id,binding_hash,credential_hash,auth_revision,identity_revision,created_at_ms,expires_at_ms) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$grantId,$ticket['id'],$cid,$source['owner_user_id'],$source['profile_agent_id'],$source['profile_session_id'],$source['visitor_user_id'],$source['binding_hash'],$authority['credential_hash'],$revision,(int)$sub['identity_revision'],$now,$now+2592000000]);
        $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET used_at_ms=?,token_enc='' WHERE id=? AND used_at_ms IS NULL")->execute([$now,$ticket['id']]);
        return ['conversation_id'=>$cid,'reply_message_id'=>(int)($ticket['reply_message_id']??0),'duplicate'=>false];
    });
    $resolved=vp3_profile_visitor_replies_return_context_v1($pdo,$ctx,$result['conversation_id']);
    return ['contract'=>VP3_PROFILE_VISITOR_REPLIES_V1]+$result+['reply_notifications'=>vp3_profile_visitor_replies_public_v1($pdo,$resolved,$result['conversation_id'])];
}

function vp3_profile_visitor_replies_return_url_v1(PDO $pdo,array $source,string $token,bool $absolute): string
{
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new RuntimeException('Reply return ticket is unavailable.');
    $q=$pdo->prepare('SELECT username FROM user_profiles WHERE user_id=?');$q->execute([$source['owner_user_id']]);$username=$q->fetchColumn();if(!is_string($username)||$username==='')throw new RuntimeException('Reply Profile is unavailable.');
    $path=url('/profile-reply-return.php?u='.rawurlencode($username)).'#'.$token;
    if(!$absolute)return $path;
    $config=vp3_profile_visitor_replies_mail_config_v1();if(!$config)throw new RuntimeException('Reply email is unavailable.');
    $base=$config['base_url'];$parts=parse_url($base);$prefix=rtrim((string)($parts['path']??''),'/');
    if($prefix!==''&&($path===$prefix||str_starts_with($path,$prefix.'/')))$path=substr($path,strlen($prefix));
    return $base.$path;
}
function vp3_profile_visitor_replies_worker_source_v1(PDO $pdo,int $owner,int $cid): ?array
{
    // All writers take the Profile owner before its conversation.
    $q=$pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([$owner]);if(!$q->fetchColumn())return null;
    return vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid,true);
}
function vp3_profile_visitor_replies_suppress_event_v1(PDO $pdo,int $mid,string $code): void
{
    $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='suppressed',failure_code=? WHERE reply_message_id=? AND notification_status='queued'")->execute([$code,$mid]);
}
function vp3_profile_visitor_replies_email_dispatch_v1(array $mail): bool
{
    $config=vp3_profile_visitor_replies_mail_config_v1();if(!$config||!function_exists('mail'))return false;
    if(!filter_var($mail['to']??'',FILTER_VALIDATE_EMAIL)||strpbrk((string)$mail['to'],"\r\n")!==false)return false;
    $headers=['From: '.$config['sender'],'Reply-To: '.$config['sender'],'MIME-Version: 1.0','Content-Type: text/plain; charset=UTF-8'];
    return @mail($mail['to'],$mail['subject'],$mail['body'],implode("\r\n",$headers));
}
function vp3_profile_visitor_replies_prepare_verification_v1(PDO $pdo,string $id): ?array
{
    return vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$id):?array{
        $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_tokens_v1 WHERE id=?');$q->execute([$id]);$ticket=$q->fetch(PDO::FETCH_ASSOC);if(!$ticket)return null;
        $source=vp3_profile_visitor_replies_worker_source_v1($pdo,(int)$ticket['owner_user_id'],(int)$ticket['conversation_id']);
        $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_tokens_v1 WHERE id=?'.vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([$id]);$ticket=$q->fetch(PDO::FETCH_ASSOC);if(!$ticket||$ticket['kind']!=='verify'||$ticket['status']!=='queued')return null;
        $now=vp3_profile_visitor_replies_now_v1();$sub=vp3_profile_visitor_replies_subscription_v1($pdo,(int)$ticket['conversation_id'],true);
        if(!$source||!$sub||!vp3_profile_visitor_replies_policy_v1($pdo,$source)||!vp3_profile_visitor_replies_subscription_matches_v1($sub,$source)||$sub['status']!=='pending_verification'||$sub['channel']!=='email'
            ||(int)$sub['revision']!==(int)$ticket['subscription_revision']||(int)$sub['identity_revision']!==(int)$ticket['identity_revision']||$sub['email_hash']!==$ticket['email_hash']
            ||!hash_equals($ticket['binding_hash'],$source['binding_hash'])||$ticket['revoked_at_ms']!==null||(int)$ticket['expires_at_ms']<=$now
            ||vp3_profile_visitor_replies_member_revision_v1($pdo,$source['visitor_user_id'])!==$ticket['auth_revision']){
            $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='suppressed',token_enc='',revoked_at_ms=COALESCE(revoked_at_ms,?),failure_code='verification_unavailable' WHERE id=?")->execute([$now,$id]);return null;
        }
        if(!vp3_profile_visitor_replies_mail_config_v1()||!vp3_profile_visitor_replies_crm_ready_v1($pdo)){
            $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='failed',token_enc='',failure_code='email_unavailable' WHERE id=?")->execute([$id]);return null;
        }
        $email=ai_decrypt_secret((string)$sub['email_enc']);$raw=ai_decrypt_secret((string)$ticket['token_enc']);
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!hash_equals((string)$sub['email_hash'],hash('sha256',$email))||!preg_match('/^[a-f0-9]{64}$/D',$raw)||!hash_equals($ticket['token_hash'],hash('sha256',$raw)))throw new RuntimeException('Verification material is unavailable.');
        $link=vp3_profile_visitor_replies_return_url_v1($pdo,$source,$raw,true);
        $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='sending',sending_at_ms=? WHERE id=? AND status='queued'")->execute([$now,$id]);
        return ['token_id'=>$id,'reply_message_id'=>null,'to'=>$email,'subject'=>'Confirm your Profile reply emails',
            'body'=>"You asked to receive the owner's answers by email and share this email address with the Profile owner in their contacts.\n\nConfirm this choice and return to your conversation within 30 minutes:\n".$link."\n\nIf you did not request this, ignore this message. No conversation content is included before verification."];
    });
}
function vp3_profile_visitor_replies_prepare_event_v1(PDO $pdo,int $mid): ?array
{
    return vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$mid):?array{
        $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE reply_message_id=?');$q->execute([$mid]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)return null;
        $source=vp3_profile_visitor_replies_worker_source_v1($pdo,(int)$row['owner_user_id'],(int)$row['conversation_id']);
        $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE reply_message_id=?'.vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([$mid]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row||$row['notification_status']!=='queued')return null;
        $now=vp3_profile_visitor_replies_now_v1();$sub=vp3_profile_visitor_replies_subscription_v1($pdo,(int)$row['conversation_id'],true);
        if(!$source||!$sub||!vp3_profile_visitor_replies_policy_v1($pdo,$source)||!vp3_profile_visitor_replies_subscription_matches_v1($sub,$source)||!hash_equals($row['binding_hash'],$source['binding_hash'])
            ||(int)$row['subscription_revision']!==(int)$sub['revision']||$row['channel']!==$sub['channel']||!in_array($sub['status'],['enabled','pending_verification'],true)){
            vp3_profile_visitor_replies_suppress_event_v1($pdo,$mid,'subscription_unavailable');return null;
        }
        $evidence=vp3_profile_visitor_replies_evidence_v1($pdo,$source['owner_user_id'],$row,$source);$message=vp3_profile_visitor_replies_owner_message_v1($pdo,$source,$mid);
        if(!$message||!$evidence['available']){vp3_profile_visitor_replies_suppress_event_v1($pdo,$mid,'source_unavailable');return null;}
        if($sub['status']==='pending_verification')return null;
        if($sub['verified_at_ms']===null){vp3_profile_visitor_replies_suppress_event_v1($pdo,$mid,'verification_unavailable');return null;}
        if($sub['channel']==='account'&&!vp3_profile_visitor_replies_preference_v1($pdo,$source['visitor_user_id'])){vp3_profile_visitor_replies_suppress_event_v1($pdo,$mid,'reply_preference_disabled');return null;}
        if($sub['channel']==='email'&&(!vp3_profile_visitor_replies_mail_config_v1()||!vp3_profile_visitor_replies_crm_ready_v1($pdo)||$sub['consent_version']!=='vp3.profile-email-consent.v1'||!(bool)$sub['email_answer_consent']||!(bool)$sub['owner_contact_consent'])){
            $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='failed',failed_at_ms=COALESCE(failed_at_ms,?),failure_code='email_unavailable' WHERE reply_message_id=?")->execute([$now,$mid]);return null;
        }
        $ticket=vp3_profile_visitor_replies_token_v1($pdo,$source,$sub,'return',$mid,$now);$link=vp3_profile_visitor_replies_return_url_v1($pdo,$source,$ticket['raw'],$sub['channel']==='email');
        if($sub['channel']==='account'){
            $key='profile-reply:'.$source['owner_user_id'].':'.$mid;$title='New Profile reply';$body='The Profile owner has replied. Open your conversation to read the answer.';
            vp3_browser_trust_notify_v2080($pdo,$source['visitor_user_id'],'replies',$key,$title,$body,$link);
            $q=$pdo->prepare("SELECT b.id AS browser_id,n.id AS notification_id,b.target_url AS browser_url,n.target_url AS notification_url FROM browser_notifications_v2080 b INNER JOIN notifications n ON n.user_id=b.user_id AND n.source_type='browser_phase9' AND n.source_id=b.id AND n.type='browser_replies' WHERE b.user_id=? AND b.event_key=?");$q->execute([$source['visitor_user_id'],$key]);$carriers=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($carriers)!==1||$carriers[0]['browser_url']!==$link||$carriers[0]['notification_url']!==$link)throw new RuntimeException('Reply notification persistence could not be confirmed.');
            $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='sent',sending_at_ms=?,sent_at_ms=COALESCE(sent_at_ms,?),notification_id=?,browser_notification_id=?,failure_code='' WHERE reply_message_id=? AND notification_status='queued'")->execute([$now,$now,(int)$carriers[0]['notification_id'],(int)$carriers[0]['browser_id'],$mid]);
            $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='sent',sent_at_ms=?,token_enc='' WHERE id=?")->execute([$now,$ticket['id']]);
            return ['account_sent'=>true,'reply_message_id'=>$mid];
        }
        $email=ai_decrypt_secret((string)$sub['email_enc']);if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!hash_equals((string)$sub['email_hash'],hash('sha256',$email)))throw new RuntimeException('Reply destination could not be verified.');
        $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='sending',sending_at_ms=?,failure_code='' WHERE reply_message_id=? AND notification_status='queued'")->execute([$now,$mid]);
        $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='sending',sending_at_ms=? WHERE id=?")->execute([$now,$ticket['id']]);
        return ['token_id'=>$ticket['id'],'reply_message_id'=>$mid,'to'=>$email,'subject'=>'The Profile owner replied to you',
            'body'=>"The Profile owner answered your conversation:\n\n".(string)$message['message']."\n\nOpen the same conversation to view images, respond, or stop reply emails:\n".$link."\n\nThis return link expires in seven days."];
    });
}

/** Fresh reads immediately before mail: a committed claim is not irrevocable consent. */
function vp3_profile_visitor_replies_mail_current_v1(PDO $pdo,array $mail): bool
{
    if($pdo->inTransaction())throw new RuntimeException('Mail permission recheck requires fresh committed reads.');
    if(!vp3_profile_visitor_replies_mail_config_v1()||!vp3_profile_visitor_replies_crm_ready_v1($pdo))return false;
    $q=$pdo->prepare('SELECT t.* FROM profile_visitor_reply_tokens_v1 t WHERE t.id=?');$q->execute([$mail['token_id']]);$ticket=$q->fetch(PDO::FETCH_ASSOC);
    $now=vp3_profile_visitor_replies_now_v1();if(!$ticket||$ticket['status']!=='sending'||$ticket['revoked_at_ms']!==null||(int)$ticket['expires_at_ms']<=$now)return false;
    $source=vp3_profile_visitor_replies_source_v1($pdo,(int)$ticket['owner_user_id'],(int)$ticket['conversation_id']);
    $sub=vp3_profile_visitor_replies_subscription_v1($pdo,(int)$ticket['conversation_id']);
    if(!$source||!$sub||!vp3_profile_visitor_replies_policy_v1($pdo,$source)||!vp3_profile_visitor_replies_subscription_matches_v1($sub,$source)
        ||$sub['channel']!=='email'||(int)$sub['revision']!==(int)$ticket['subscription_revision']||(int)$sub['identity_revision']!==(int)$ticket['identity_revision']
        ||$sub['email_hash']!==$ticket['email_hash']||!hash_equals($ticket['binding_hash'],$source['binding_hash'])
        ||$sub['consent_version']!=='vp3.profile-email-consent.v1'||!(bool)$sub['email_answer_consent']||!(bool)$sub['owner_contact_consent']
        ||vp3_profile_visitor_replies_member_revision_v1($pdo,$source['visitor_user_id'])!==$ticket['auth_revision'])return false;
    $email=ai_decrypt_secret((string)$sub['email_enc']);if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!hash_equals(hash('sha256',$email),(string)$sub['email_hash'])||!hash_equals($email,(string)$mail['to']))return false;
    if($ticket['kind']==='verify'){
        if($sub['status']!=='pending_verification'||$ticket['reply_message_id']!==null||$mail['reply_message_id']!==null)return false;
    }elseif($ticket['kind']==='return'){
        if($sub['status']!=='enabled'||$sub['verified_at_ms']===null||(int)$ticket['reply_message_id']!==(int)$mail['reply_message_id'])return false;
        $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE reply_message_id=? AND owner_user_id=? AND conversation_id=?');$q->execute([(int)$ticket['reply_message_id'],$source['owner_user_id'],$source['conversation_id']]);$event=$q->fetch(PDO::FETCH_ASSOC);
        if(!$event||$event['notification_status']!=='sending'||!vp3_profile_visitor_replies_evidence_v1($pdo,$source['owner_user_id'],$event,$source)['available'])return false;
    }else return false;
    // A stop or destination change during the source reads revokes this ticket.
    $q=$pdo->prepare('SELECT t.id FROM profile_visitor_reply_tokens_v1 t INNER JOIN profile_visitor_reply_subscriptions_v1 s ON s.conversation_id=t.conversation_id AND s.owner_user_id=t.owner_user_id WHERE t.id=? AND t.status=\'sending\' AND t.revoked_at_ms IS NULL AND t.subscription_revision=s.revision AND t.identity_revision=s.identity_revision AND s.status IN (\'enabled\',\'pending_verification\')');$q->execute([$ticket['id']]);return(bool)$q->fetchColumn();
}
function vp3_profile_visitor_replies_suppress_mail_v1(PDO $pdo,array $mail): void
{
    vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$mail):void{
        $now=vp3_profile_visitor_replies_now_v1();
        $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='suppressed',token_enc='',revoked_at_ms=COALESCE(revoked_at_ms,?),failure_code='delivery_revoked' WHERE id=? AND status='sending'")->execute([$now,$mail['token_id']]);
        if($mail['reply_message_id']!==null)$pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='suppressed',failure_code='delivery_revoked' WHERE reply_message_id=? AND notification_status='sending'")->execute([$mail['reply_message_id']]);
    });
}

/** Mail has no idempotency key: a claimed attempt is never automatically replayed. */
function vp3_profile_visitor_replies_finish_mail_v1(PDO $pdo,array $mail,string $outcome): void
{
    if(!in_array($outcome,['sent','failed','uncertain'],true))throw new InvalidArgumentException('Invalid reply mail outcome.');
    vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$mail,$outcome):void{
        $now=vp3_profile_visitor_replies_now_v1();$code=$outcome==='failed'?'mail_rejected':($outcome==='uncertain'?'mail_outcome_unknown':'');
        $q=$pdo->prepare('SELECT status,owner_user_id FROM profile_visitor_reply_tokens_v1 WHERE id=?'.vp3_profile_visitor_replies_lock_v1($pdo));$q->execute([$mail['token_id']]);$ticket=$q->fetch(PDO::FETCH_ASSOC);if(!$ticket||$ticket['status']!=='sending')return;
        $pdo->prepare('UPDATE profile_visitor_reply_tokens_v1 SET status=?,sent_at_ms=CASE WHEN ?=\'sent\' THEN COALESCE(sent_at_ms,?) ELSE sent_at_ms END,token_enc=\'\',failure_code=? WHERE id=? AND status=\'sending\'')->execute([$outcome,$outcome,$now,$code,$mail['token_id']]);
        if($mail['reply_message_id']!==null)$pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET notification_status=?,sent_at_ms=CASE WHEN ?=\'sent\' THEN COALESCE(sent_at_ms,?) ELSE sent_at_ms END,failed_at_ms=CASE WHEN ?=\'failed\' THEN COALESCE(failed_at_ms,?) ELSE failed_at_ms END,failure_code=? WHERE reply_message_id=? AND notification_status=\'sending\'')->execute([$outcome,$outcome,$now,$outcome,$now,$code,$mail['reply_message_id']]);
        if($mail['reply_message_id']!==null)vp3_profile_visitor_replies_wake_v1($pdo,(int)$ticket['owner_user_id']);
    });
}
function vp3_profile_visitor_replies_maintenance_v1(PDO $pdo,int $limit=20,?callable $mailSender=null): array
{
    $out=['ready'=>vp3_profile_visitor_replies_ready_v1($pdo),'account_sent'=>0,'email_sent'=>0,'verification_sent'=>0,'failed'=>0,'uncertain'=>0];if(!$out['ready'])return $out;
    if($pdo->inTransaction())throw new RuntimeException('Reply delivery runs only after application transactions commit.');
    $limit=max(1,min(100,$limit));$now=vp3_profile_visitor_replies_now_v1();$sender=$mailSender??'vp3_profile_visitor_replies_email_dispatch_v1';
    // An interrupted PHP mail call may have reached the MTA. Retain unknown, never retry.
    $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='uncertain',failure_code='interrupted_delivery' WHERE notification_status='sending' AND sending_at_ms<?")->execute([$now-300000]);
    $pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='uncertain',token_enc='',failure_code='interrupted_delivery' WHERE status='sending' AND sending_at_ms<?")->execute([$now-300000]);
    $q=$pdo->query("SELECT id FROM profile_visitor_reply_tokens_v1 WHERE kind='verify' AND status='queued' ORDER BY created_at_ms,id LIMIT ".$limit);$verification=$q->fetchAll(PDO::FETCH_COLUMN);
    // A pending email confirmation must not consume every delivery slot.
    $q=$pdo->query("SELECT e.reply_message_id FROM profile_visitor_reply_events_v1 e LEFT JOIN profile_visitor_reply_subscriptions_v1 s ON s.conversation_id=e.conversation_id WHERE e.notification_status='queued' AND (s.status IS NULL OR s.status<>'pending_verification' OR s.revision<>e.subscription_revision) ORDER BY e.queued_at_ms,e.reply_message_id LIMIT ".$limit);$replies=$q->fetchAll(PDO::FETCH_COLUMN);
    foreach([['verify',$verification],['reply',$replies]] as [$kind,$ids])foreach($ids as $id){
        $mail=null;
        try{
            $mail=$kind==='verify'?vp3_profile_visitor_replies_prepare_verification_v1($pdo,(string)$id):vp3_profile_visitor_replies_prepare_event_v1($pdo,(int)$id);
            if(!$mail)continue;if(!empty($mail['account_sent'])){$out['account_sent']++;continue;}
            if(!vp3_profile_visitor_replies_mail_current_v1($pdo,$mail)){vp3_profile_visitor_replies_suppress_mail_v1($pdo,$mail);continue;}
            try{$accepted=$sender($mail);$outcome=$accepted===true?'sent':'failed';}catch(Throwable $error){$outcome='uncertain';}
            vp3_profile_visitor_replies_finish_mail_v1($pdo,$mail,$outcome);
            if($outcome==='sent')$out[$kind==='verify'?'verification_sent':'email_sent']++;else $out[$outcome]++;
        }catch(Throwable $error){
            // A result-write failure after dispatch retains sending/unknown. No replay.
            if($mail!==null){$out['uncertain']++;continue;}
            $out['failed']++;
            if($kind==='verify')$pdo->prepare("UPDATE profile_visitor_reply_tokens_v1 SET status='failed',token_enc='',failure_code='preparation_failed' WHERE id=? AND status='queued'")->execute([$id]);
            else $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET notification_status='failed',failed_at_ms=COALESCE(failed_at_ms,?),failure_code='preparation_failed' WHERE reply_message_id=? AND notification_status='queued'")->execute([vp3_profile_visitor_replies_now_v1(),$id]);
        }
    }
    return $out;
}
