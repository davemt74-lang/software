<?php
declare(strict_types=1);

require_once __DIR__.'/profile-reply-followthrough-schema-v1.php';
require_once __DIR__.'/profile-visitor-replies-v1.php';

/** Private owner review only. This module never queues, sends or retries a message. */
function vp3_profile_reply_followthrough_now_v1(): int{return (int)floor(microtime(true)*1000);}

function vp3_profile_reply_followthrough_owner_v1(PDO $pdo,int $owner,bool $lock=false): array
{
    require_once __DIR__.'/profile-agent-handoff-pa3.php';
    require_once __DIR__.'/profile-owner-reply-v1.php';
    if($owner<1)throw new RuntimeException('Profile owner access is required.',403);
    if($lock)vp3_profile_owner_reply_lock_v1($pdo,['id'=>$owner]);
    $user=vp3_profile_handoff_owner_pa3($pdo,['id'=>$owner]);
    if(!has_permission('account.access',$user))throw new RuntimeException('Profile owner access changed.',403);
    return $user;
}

function vp3_profile_reply_followthrough_envelope_v1(bool $ready,int $now,array $items=[],bool $truncated=false): array
{
    return ['contract'=>VP3_PROFILE_REPLY_FOLLOWTHROUGH_V1,'ready'=>$ready,'server_now_ms'=>$now,'items'=>$items,'truncated'=>$truncated];
}

/** A contact association is navigation, never conversation or notification authority. */
function vp3_profile_reply_followthrough_contact_v1(PDO $pdo,array $source,?array $subscription): ?array
{
    if(!$subscription||$subscription['channel']!=='email'||empty($subscription['owner_contact_consent'])
        ||$subscription['verified_at_ms']===null||!vp3_profile_visitor_replies_subscription_matches_v1($subscription,$source))return null;
    try{
        if(!vp3_profile_visitor_replies_crm_ready_v1($pdo))return null;
        $owner=profile_user_row($pdo,$source['owner_user_id']);
        if(!$owner||!has_permission('account.access',$owner))return null;
        $q=$pdo->prepare("SELECT l.contact_id,l.email_hash,l.binding_hash,l.verified_at_ms,l.consent_version,e.email_normalized FROM profile_visitor_reply_crm_links_v1 l INNER JOIN crm_contacts c ON c.id=l.contact_id AND c.owner_user_id=l.owner_user_id AND c.status<>'archived' INNER JOIN crm_contact_emails e ON e.contact_id=c.id AND e.verified_at IS NOT NULL WHERE l.owner_user_id=? AND l.conversation_id=? AND l.profile_session_id=?");
        $q->execute([$source['owner_user_id'],$source['conversation_id'],$source['profile_session_id']]);
        $contacts=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            if((int)$row['contact_id']<1||$row['consent_version']!=='vp3.profile-email-consent.v1'
                ||(int)$row['verified_at_ms']!==(int)$subscription['verified_at_ms']
                ||!hash_equals((string)$row['binding_hash'],$source['binding_hash'])
                ||!hash_equals((string)$row['email_hash'],(string)$subscription['email_hash'])
                ||!hash_equals((string)$row['email_hash'],hash('sha256',strtolower(trim((string)$row['email_normalized'])))))continue;
            $contacts[(int)$row['contact_id']]=true;
        }
        if(count($contacts)!==1)return null;$id=(int)array_key_first($contacts);
        return ['id'=>$id,'label'=>'Open CRM contact','url'=>url('/contacts.php?edit_cloud='.$id)];
    }catch(PDOException){return null;}
}

/** Current recipient consent is needed for automatic attention, not a private reminder. */
function vp3_profile_reply_followthrough_consent_v1(PDO $pdo,array $source,array $event,?array $sub,bool $lock=false,?int $now=null): array
{
    $now??=vp3_profile_reply_followthrough_now_v1();
    $proof=['subscription'=>null,'policy'=>false,'preference'=>false,'ticket'=>null];
    if($sub)$proof['subscription']=array_intersect_key($sub,array_flip(['channel','status','revision','identity_revision','email_hash','verified_at_ms','consent_version','email_answer_consent','owner_contact_consent']));
    $proof['policy']=vp3_profile_visitor_replies_policy_v1($pdo,$source);
    $eligible=$proof['policy']&&$sub&&vp3_profile_visitor_replies_subscription_matches_v1($sub,$source)
        &&$sub['status']==='enabled'&&$sub['verified_at_ms']!==null&&ctype_digit((string)$sub['verified_at_ms'])
        &&(int)$sub['verified_at_ms']>0&&(int)$sub['verified_at_ms']<=$now
        &&(int)$sub['revision']===(int)$event['subscription_revision']&&$sub['channel']===$event['channel'];
    if($eligible&&$sub['channel']==='account'){
        $proof['preference']=vp3_profile_visitor_replies_preference_v1($pdo,$source['visitor_user_id']);
        $eligible=$proof['preference'];
    }elseif($eligible&&$sub['channel']==='email'){
        $eligible=$sub['consent_version']==='vp3.profile-email-consent.v1'&&!empty($sub['email_answer_consent'])&&!empty($sub['owner_contact_consent'])
            &&is_string($sub['email_hash'])&&(bool)preg_match('/\A[a-f0-9]{64}\z/D',$sub['email_hash']);
    }else $eligible=false;
    // A saved notification ticket may be expired without invalidating its
    // historical evidence. Explicit revocation or a changed principal cannot
    // become a fresh automatic suggestion.
    $q=$pdo->prepare("SELECT auth_revision,identity_revision,email_hash,revoked_at_ms,binding_hash,subscription_revision,visitor_user_id FROM profile_visitor_reply_tokens_v1 WHERE kind='return' AND reply_message_id=? AND owner_user_id=? AND conversation_id=?".($lock?vp3_profile_visitor_replies_lock_v1($pdo):''));
    $q->execute([(int)$event['reply_message_id'],$source['owner_user_id'],$source['conversation_id']]);$ticket=$q->fetch(PDO::FETCH_ASSOC);
    if($ticket){
        $proof['ticket']=$ticket;
        $eligible=$eligible&&$ticket['revoked_at_ms']===null&&(int)$ticket['visitor_user_id']===$source['visitor_user_id']
            &&hash_equals((string)$ticket['binding_hash'],$source['binding_hash'])
            &&(int)$ticket['subscription_revision']===(int)($sub['revision']??0)
            &&(int)$ticket['identity_revision']===(int)($sub['identity_revision']??0)
            &&$ticket['email_hash']===($sub['email_hash']??null)
            &&vp3_profile_visitor_replies_member_revision_v1($pdo,$source['visitor_user_id'])===$ticket['auth_revision'];
    }
    return ['eligible'=>(bool)$eligible,'revision'=>hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR))];
}

/** Exact current native source; no CRM identity, email token or UI text grants access. */
function vp3_profile_reply_followthrough_source_v1(PDO $pdo,int $owner,int $messageId,?int $cid,int $now,bool $lock=false): ?array
{
    if($messageId<1||($cid!==null&&$cid<1))return null;
    $suffix=$lock?vp3_profile_visitor_replies_lock_v1($pdo):'';
    // The action caller already holds owner then conversation locks. A direct
    // reader is a projection and must never install rows or change attention.
    $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE owner_user_id=? AND reply_message_id=?'.($cid!==null?' AND conversation_id=?':'').$suffix);
    $q->execute($cid!==null?[$owner,$messageId,$cid]:[$owner,$messageId]);$event=$q->fetch(PDO::FETCH_ASSOC);
    if(!$event)return null;$cid=(int)$event['conversation_id'];
    $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid,$lock);
    if(!$source||$source['conversation']['status']==='resolved')return null;
    $evidence=vp3_profile_visitor_replies_evidence_v1($pdo,$owner,$event,$source);
    if(!$evidence['available']||$evidence['saved_at_ms']>$now||$evidence['replied_at_ms']!==null)return null;
    foreach(['queued_at_ms','sent_at_ms','failed_at_ms','viewed_at_ms','replied_at_ms'] as $clock)if($evidence[$clock]!==null&&$evidence[$clock]>$now)return null;
    if(($event['notification_status']==='uncertain'&&$event['sending_at_ms']===null)
        ||($event['sending_at_ms']!==null&&(!ctype_digit((string)$event['sending_at_ms'])||(int)$event['sending_at_ms']<(int)$event['saved_at_ms']||(int)$event['sending_at_ms']>$now)))return null;
    $q=$pdo->prepare("SELECT id FROM profile_agent_messages WHERE conversation_id=? AND id>? AND sender_type IN ('visitor','owner') ORDER BY id LIMIT 1".$suffix);
    $q->execute([$cid,$messageId]);if($q->fetchColumn())return null;
    $principal=vp3_profile_visitor_replies_member_revision_v1($pdo,$source['visitor_user_id']);if($principal===null)return null;
    $message=vp3_profile_visitor_replies_owner_message_v1($pdo,$source,$messageId);if(!$message)return null;
    $marker=vp3_profile_visitor_replies_json_v1($message['context_json']);$turnId=(int)($marker['profile_handoff']['turn_id']??0);
    if($turnId>0){
        $q=$pdo->prepare('SELECT accepted_json FROM profile_agent_handoff_turns_pa3 WHERE id=? AND owner_user_id=? AND conversation_id=?'.$suffix);$q->execute([$turnId,$owner,$cid]);
        $accepted=vp3_profile_visitor_replies_json_v1($q->fetchColumn());
        $expected=$source['visitor_user_id']===0?'':$principal;
        if(!is_array($accepted)||($accepted['contract']??null)!=='vp3.profile-accepted-turn.pa3'||($accepted['visitor_auth_revision']??null)!==$expected)return null;
    }
    $identity=hash('sha256',json_encode([$owner,$cid,$messageId,$source['binding_hash'],$event['message_hash'],$source['visitor_user_id'],$principal],JSON_THROW_ON_ERROR));
    $sub=vp3_profile_visitor_replies_subscription_v1($pdo,$cid,$lock);
    $consent=vp3_profile_reply_followthrough_consent_v1($pdo,$source,$event,$sub,$lock,$now);
    $q=$pdo->prepare('SELECT * FROM profile_reply_followthrough_v1 WHERE owner_user_id=? AND reply_message_id=?'.$suffix);$q->execute([$owner,$messageId]);$state=$q->fetch(PDO::FETCH_ASSOC);
    if($state&&((int)$state['conversation_id']!==$cid||!hash_equals((string)$state['source_identity'],$identity)
        ||!in_array($state['state'],['pending','later','reviewed'],true)||(int)$state['revision']<1
        ||($state['state']==='later')!==($state['review_at_ms']!==null)))return null;
    $disposition=$state['state']??'pending';$revision=(int)($state['revision']??0);$reviewAt=$state&&$state['review_at_ms']!==null?(int)$state['review_at_ms']:null;
    $due=$disposition==='later'&&$reviewAt!==null&&$reviewAt<=$now;
    $automatic=$consent['eligible']&&$evidence['viewed_at_ms']===null
        &&in_array($evidence['notification_status'],['failed','uncertain'],true);
    $reason=$due?'owner_review_due':($automatic?($evidence['notification_status']==='failed'?'notification_failed':'notification_unconfirmed'):null);
    $eligible=$disposition!=='reviewed'&&($due||($disposition==='pending'&&$automatic));
    $contact=vp3_profile_reply_followthrough_contact_v1($pdo,$source,$sub);
    $factsRevision=hash('sha256',json_encode([$identity,$evidence,$consent['revision'],$contact],JSON_THROW_ON_ERROR));
    $sourceRevision=hash('sha256',json_encode([VP3_PROFILE_REPLY_FOLLOWTHROUGH_V1,$factsRevision,$disposition,$revision,$reviewAt,$due],JSON_THROW_ON_ERROR));
    $item=['ref'=>'profile:reply:'.$messageId,'conversation_id'=>$cid,'message_id'=>$messageId,'evidence'=>$evidence,
        'reason'=>$reason,'state'=>$disposition,'revision'=>$revision,'source_revision'=>$sourceRevision,
        'review_at_ms'=>$reviewAt,'eligible'=>$eligible,'can_review'=>true,'crm_contact'=>$contact];
    return ['item'=>$item,'source_identity'=>$identity,'facts_revision'=>$factsRevision];
}

function vp3_profile_reply_followthrough_item_v1(PDO $pdo,int $owner,int $messageId,?int $cid=null,?int $now=null): ?array
{
    vp3_profile_reply_followthrough_owner_v1($pdo,$owner);
    if(!vp3_profile_reply_followthrough_ready_v1($pdo)||!vp3_profile_visitor_replies_ready_v1($pdo))return null;
    $source=vp3_profile_reply_followthrough_source_v1($pdo,$owner,$messageId,$cid,$now??vp3_profile_reply_followthrough_now_v1());
    return $source['item']??null;
}

/** Global discovery is bounded and eligible-only; exact conversation reads retain saved disposition. */
function vp3_profile_reply_followthrough_list_v1(PDO $pdo,int $owner,int $cid=0,?int $now=null,int $limit=25): array
{
    $now??=vp3_profile_reply_followthrough_now_v1();$limit=max(1,min(100,$limit));
    vp3_profile_reply_followthrough_owner_v1($pdo,$owner);
    if(!vp3_profile_reply_followthrough_ready_v1($pdo)||!vp3_profile_visitor_replies_ready_v1($pdo))return vp3_profile_reply_followthrough_envelope_v1(false,$now);
    $args=[$owner];$filter='';
    if($cid>0){$filter=' AND e.conversation_id=?';$args[]=$cid;}
    else{
        $filter=" AND ((e.notification_status IN ('failed','uncertain') AND e.viewed_at_ms IS NULL AND (r.state IS NULL OR r.state='pending')
            AND EXISTS (SELECT 1 FROM profile_visitor_reply_subscriptions_v1 s WHERE s.conversation_id=e.conversation_id AND s.owner_user_id=e.owner_user_id AND s.binding_hash=e.binding_hash AND s.visitor_user_id=e.visitor_user_id AND s.profile_agent_id=e.profile_agent_id AND s.status='enabled' AND s.verified_at_ms IS NOT NULL AND s.revision=e.subscription_revision AND s.channel=e.channel))
            OR (r.state='later' AND r.review_at_ms<=?))";$args[]=$now;
    }
    // Overscan is bounded; obsolete events cannot starve current findings just
    // because they remain in the historical delivery ledger.
    $scan=$cid>0?1:501;
    $sql='SELECT e.reply_message_id FROM profile_visitor_reply_events_v1 e LEFT JOIN profile_reply_followthrough_v1 r ON r.owner_user_id=e.owner_user_id AND r.reply_message_id=e.reply_message_id INNER JOIN profile_agent_conversations c ON c.id=e.conversation_id AND c.owner_user_id=e.owner_user_id WHERE e.owner_user_id=?'.$filter
        ." AND c.status<>'resolved' AND e.replied_at_ms IS NULL AND NOT EXISTS (SELECT 1 FROM profile_agent_messages m WHERE m.conversation_id=e.conversation_id AND m.id>e.reply_message_id AND m.sender_type IN ('visitor','owner')) ORDER BY CASE WHEN r.state='later' AND r.review_at_ms<=".$now.' THEN 0 ELSE 1 END,COALESCE(r.review_at_ms,e.saved_at_ms),e.reply_message_id LIMIT '.$scan;
    $q=$pdo->prepare($sql);$q->execute($args);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$items=[];$truncated=$cid===0&&count($ids)>500;
    foreach(array_slice($ids,0,$cid>0?1:500) as $id){
        $source=vp3_profile_reply_followthrough_source_v1($pdo,$owner,(int)$id,$cid>0?$cid:null,$now);$item=$source['item']??null;
        if($item===null||($cid===0&&!$item['eligible']))continue;
        if(count($items)>=$limit){$truncated=true;break;}$items[]=$item;
    }
    return vp3_profile_reply_followthrough_envelope_v1(true,$now,$items,$truncated);
}

/** Optional review availability must not erase the conversation or manual controls. */
function vp3_profile_reply_followthrough_conversation_v1(PDO $pdo,int $owner,int $cid): array
{
    try{return vp3_profile_reply_followthrough_list_v1($pdo,$owner,$cid);}
    catch(PDOException){return vp3_profile_reply_followthrough_envelope_v1(false,vp3_profile_reply_followthrough_now_v1());}
}

function vp3_profile_reply_followthrough_read_v1(PDO $pdo,array $scope,int $cid,int $messageId=0): array
{
    if(!vp3_profile_agent_owner_conversation_v390($pdo,$cid,(int)$scope['user']['id']))throw new RuntimeException('Profile conversation not found.',404);
    $envelope=vp3_profile_reply_followthrough_conversation_v1($pdo,(int)$scope['user']['id'],$cid);
    $item=null;foreach($envelope['items'] as $candidate)if($messageId===0||$candidate['message_id']===$messageId){$item=$candidate;break;}
    return ['public_conversation_id'=>$cid,'reply_followthrough'=>$envelope,'item'=>$item];
}

function vp3_profile_reply_followthrough_action_v1(PDO $pdo,array $scope,array $input,?callable $sessionGuard=null): array
{
    $cid=vp3_profile_workspace_id_v1($input['public_conversation_id']??null);$mid=vp3_profile_workspace_id_v1($input['reply_message_id']??null);
    $revision=vp3_profile_workspace_id_v1($input['revision']??null,true);$sourceRevision=$input['source_revision']??null;$request=$input['request_id']??null;$operation=$input['operation']??null;
    if(!is_string($sourceRevision)||!preg_match('/\A[a-f0-9]{64}\z/D',$sourceRevision)
        ||!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request)||!in_array($operation,['reviewed','review_later','reopen'],true))throw new RuntimeException('Choose an exact saved reply review.',422);
    $at=$input['review_at_ms']??null;
    if(($operation==='review_later'&&(!is_int($at)||$at<1||$at>9007199254740991))
        ||($operation!=='review_later'&&array_key_exists('review_at_ms',$input)))throw new RuntimeException('Choose a valid later review time.',422);
    if($pdo->inTransaction())throw new RuntimeException('Reply review requires a fresh application transaction.',409);
    if(!vp3_profile_reply_followthrough_ready_v1($pdo)||!vp3_profile_visitor_replies_ready_v1($pdo))throw new RuntimeException('Reply reviews require the current database upgrade.',503);
    $scope=vp3_profile_workspace_fresh_v1($pdo,$scope,$sessionGuard);$owner=(int)$scope['user']['id'];
    $hash=hash('sha256',json_encode([$owner,$scope['agent_id'],$scope['conversation_id'],$cid,$mid,$revision,$sourceRevision,$operation,$at],JSON_THROW_ON_ERROR));
    $result=vp3_profile_visitor_replies_atomic_v1($pdo,function()use($pdo,$scope,$sessionGuard,$owner,$cid,$mid,$revision,$sourceRevision,$request,$operation,$at,$hash):array{
        vp3_profile_reply_followthrough_owner_v1($pdo,$owner,true);
        $fresh=vp3_profile_workspace_fresh_v1($pdo,$scope,$sessionGuard);
        if(!vp3_profile_agent_owner_conversation_v390($pdo,$cid,$owner,true))throw new RuntimeException('Profile conversation not found.',404);
        $suffix=vp3_profile_visitor_replies_lock_v1($pdo);
        $q=$pdo->prepare('SELECT * FROM profile_reply_followthrough_operations_v1 WHERE owner_user_id=? AND request_id=?'.$suffix);$q->execute([$owner,$request]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){
            if((int)$prior['conversation_id']!==$cid||(int)$prior['reply_message_id']!==$mid||$prior['operation']!==$operation||!hash_equals($prior['request_hash'],$hash))throw new RuntimeException('This saved review request has a different payload.',409);
            return ['duplicate'=>true];
        }
        $now=vp3_profile_reply_followthrough_now_v1();
        $source=vp3_profile_reply_followthrough_source_v1($pdo,$owner,$mid,$cid,$now,true);$item=$source['item']??null;
        if(!$item||$item['revision']!==$revision||!hash_equals($item['source_revision'],$sourceRevision))throw new RuntimeException('The saved reply or review changed. Refresh it before continuing.',409);
        if($operation==='review_later'&&($at<$now+60000||$at>$now+30*86400000))throw new RuntimeException('Choose a review at least one minute ahead and within thirty days.',422);
        $state=match($operation){'reviewed'=>'reviewed','review_later'=>'later','reopen'=>'pending'};$next=$revision+1;
        if($revision===0){
            $pdo->prepare('INSERT INTO profile_reply_followthrough_v1(owner_user_id,reply_message_id,conversation_id,source_identity,state,revision,review_at_ms,changed_at_ms) VALUES(?,?,?,?,?,?,?,?)')->execute([$owner,$mid,$cid,$source['source_identity'],$state,$next,$at,$now]);
        }else{
            $q=$pdo->prepare('UPDATE profile_reply_followthrough_v1 SET state=?,revision=?,review_at_ms=?,changed_at_ms=? WHERE owner_user_id=? AND reply_message_id=? AND revision=? AND source_identity=?');
            $q->execute([$state,$next,$at,$now,$owner,$mid,$revision,$source['source_identity']]);if($q->rowCount()!==1)throw new RuntimeException('The saved reply review changed.',409);
        }
        $pdo->prepare('INSERT INTO profile_reply_followthrough_operations_v1(owner_user_id,request_id,reply_message_id,conversation_id,request_hash,operation,result_revision,created_at_ms) VALUES(?,?,?,?,?,?,?,?)')->execute([$owner,$request,$mid,$cid,$hash,$operation,$next,$now]);
        vp3_profile_workspace_fresh_v1($pdo,$fresh,$sessionGuard);
        $final=vp3_profile_reply_followthrough_source_v1($pdo,$owner,$mid,$cid,$now,true);
        if(!$final||!hash_equals($source['facts_revision'],$final['facts_revision']))throw new RuntimeException('The saved reply changed before review was committed.',409);
        require_once __DIR__.'/agent-coordination-source-change-v1.php';
        if(function_exists('vp3_coordination_source_changed_v1'))vp3_coordination_source_changed_v1($pdo,$owner,null);
        return ['duplicate'=>false];
    },true);
    // Receipt recovery stays exact even if newer visitor/owner work retired the
    // old finding. It never replays a stale mutation or exposes the old source.
    $scope=vp3_profile_workspace_fresh_v1($pdo,$scope,$sessionGuard);
    $envelope=vp3_profile_reply_followthrough_list_v1($pdo,$owner,$cid);
    $item=null;foreach($envelope['items'] as $candidate)if($candidate['message_id']===$mid)$item=$candidate;
    return ['public_conversation_id'=>$cid,'reply_followthrough'=>$envelope,'item'=>$item,'request_id'=>$request,'operation'=>$operation]+$result;
}
