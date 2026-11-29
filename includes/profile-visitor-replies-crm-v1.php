<?php
declare(strict_types=1);

/** Verified Profile email is saved in the existing owner-scoped human CRM. */
function vp3_profile_visitor_replies_crm_ready_v1(PDO $pdo): bool
{
    try{
        foreach([
            'crm_contacts'=>'id,public_id,owner_user_id,vp3_user_id,name,email,email_normalized,phone,company,source,status,lifecycle_stage,marketing_status,created_at,updated_at',
            'crm_contact_emails'=>'id,contact_id,email,email_normalized,is_primary,verified_at,created_at,updated_at',
            'crm_contact_events_v1'=>'id,owner_user_id,contact_id,event_type,summary,source_kind,source_id,actor_type,actor_user_id,occurred_at,metadata_json',
            'profile_visitor_reply_crm_links_v1'=>'conversation_id,owner_user_id,profile_session_id,contact_id,email_hash,binding_hash,verified_at_ms,consented_at_ms,consent_version,crm_event_id',
        ] as $table=>$columns)$pdo->query('SELECT '.$columns.' FROM '.$table.' WHERE 1=0');
        return true;
    }catch(PDOException $error){
        if(in_array((string)$error->getCode(),['42S02','42S22'],true)||($error->errorInfo[1]??0)===1)return false;
        throw $error;
    }
}

function vp3_profile_visitor_replies_crm_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Profile CRM installation requires the database upgrade.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $pdo->exec('CREATE TABLE IF NOT EXISTS profile_visitor_reply_crm_links_v1 (
        conversation_id BIGINT PRIMARY KEY,owner_user_id BIGINT NOT NULL,profile_session_id BIGINT NOT NULL,
        contact_id BIGINT NOT NULL,email_hash CHAR(64) NOT NULL,binding_hash CHAR(64) NOT NULL,
        verified_at_ms BIGINT NOT NULL,consented_at_ms BIGINT NOT NULL,consent_version VARCHAR(40) NOT NULL,
        crm_event_id BIGINT NOT NULL
    )'.($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':''));
    $name='idx_profile_reply_crm_owner_session_v1';
    if($mysql){
        $q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1');
        $q->execute(['profile_visitor_reply_crm_links_v1',$name]);
        if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$name.' ON profile_visitor_reply_crm_links_v1(owner_user_id,profile_session_id,conversation_id)');
    }else $pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON profile_visitor_reply_crm_links_v1(owner_user_id,profile_session_id,conversation_id)');
}

/** Called in the verification transaction, never while an address is unverified. */
function vp3_profile_visitor_replies_crm_sync_v1(PDO $pdo,array $subscription): int
{
    if(!$pdo->inTransaction())throw new RuntimeException('Verified CRM capture requires its verification transaction.');
    if(!vp3_profile_visitor_replies_crm_ready_v1($pdo))vp3_profile_visitor_replies_error_v1('PROFILE_REPLY_NOT_READY',503);
    $cid=(int)($subscription['conversation_id']??0);$owner=(int)($subscription['owner_user_id']??0);
    $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_subscriptions_v1 WHERE conversation_id=? AND owner_user_id=?');
    $q->execute([$cid,$owner]);$saved=$q->fetch(PDO::FETCH_ASSOC);
    if(!$saved||$saved['channel']!=='email'||$saved['status']!=='enabled'||(int)$saved['verified_at_ms']<1
        ||empty($saved['email_answer_consent'])||empty($saved['owner_contact_consent'])
        ||(int)$saved['consented_at_ms']<1||$saved['consent_version']!=='vp3.profile-email-consent.v1'
        ||!hash_equals((string)$saved['email_hash'],(string)($subscription['email_hash']??'')))vp3_profile_visitor_replies_error_v1();
    $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,$cid,true);
    if(!$source||!vp3_profile_visitor_replies_subscription_matches_v1($saved,$source))vp3_profile_visitor_replies_error_v1();
    $email=vp3_profile_visitor_replies_email_v1(ai_decrypt_secret((string)$saved['email_enc']));
    if(strlen($email)>190||!hash_equals((string)$saved['email_hash'],hash('sha256',$email)))vp3_profile_visitor_replies_error_v1();

    $lock=vp3_profile_visitor_replies_lock_v1($pdo);
    $q=$pdo->prepare('SELECT * FROM crm_contacts WHERE owner_user_id=? AND email_normalized=? LIMIT 1'.$lock);
    $q->execute([$owner,$email]);$contact=$q->fetch(PDO::FETCH_ASSOC);
    if(!$contact){
        $alias=$pdo->prepare('SELECT c.* FROM crm_contacts c INNER JOIN crm_contact_emails e ON e.contact_id=c.id WHERE c.owner_user_id=? AND e.email_normalized=? ORDER BY c.id LIMIT 2'.$lock);
        $alias->execute([$owner,$email]);$matches=$alias->fetchAll(PDO::FETCH_ASSOC);
        // An existing alternate is the same contact only when the owner's
        // address book makes that association unambiguous. Shared addresses
        // retain a separate Profile contact instead of merging two identities.
        if(count($matches)===1)$contact=$matches[0];
    }
    $date=gmdate('Y-m-d H:i:s',intdiv((int)$saved['verified_at_ms'],1000));
    if(!$contact){
        // Owner/email uniqueness converges simultaneous verified conversations.
        // INSERT IGNORE does not overwrite a pre-existing contact's decisions.
        $insert=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
        $uuid=bin2hex(random_bytes(16));$uuid=substr($uuid,0,8).'-'.substr($uuid,8,4).'-'.substr($uuid,12,4).'-'.substr($uuid,16,4).'-'.substr($uuid,20);
        $pdo->prepare($insert." INTO crm_contacts(public_id,owner_user_id,vp3_user_id,name,email,email_normalized,phone,company,source,status,lifecycle_stage,marketing_status,created_at,updated_at)
            VALUES(?,?,NULL,'Profile visitor',?,?,'','','profile_reply','active','','unknown',?,?)")
            ->execute([$uuid,$owner,$email,$email,$date,$date]);
        $q->execute([$owner,$email]);$contact=$q->fetch(PDO::FETCH_ASSOC);
        if(!$contact)throw new RuntimeException('The verified visitor contact could not be saved.');
    }
    $contactId=(int)$contact['id'];
    $q=$pdo->prepare('SELECT id FROM crm_contact_emails WHERE contact_id=? AND email_normalized=? LIMIT 1'.$lock);
    $q->execute([$contactId,$email]);$channelId=(int)$q->fetchColumn();
    if($channelId>0){
        $pdo->prepare('UPDATE crm_contact_emails SET verified_at=COALESCE(verified_at,?) WHERE id=? AND contact_id=?')->execute([$date,$channelId,$contactId]);
    }else{
        $insert=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
        $primary=strtolower(trim((string)$contact['email_normalized']))===$email?1:0;
        $pdo->prepare($insert." INTO crm_contact_emails(contact_id,email,email_normalized,label,is_primary,verified_at,created_at,updated_at) VALUES(?,?,?,'Profile replies',?,?,?,?)")
            ->execute([$contactId,$email,$email,$primary,$date,$date,$date]);
    }
    $q=$pdo->prepare('SELECT * FROM profile_visitor_reply_crm_links_v1 WHERE conversation_id=? AND owner_user_id=?'.$lock);
    $q->execute([$cid,$owner]);$existing=$q->fetch(PDO::FETCH_ASSOC);
    if($existing&&(int)$existing['contact_id']===$contactId&&hash_equals($existing['email_hash'],$saved['email_hash'])
        &&hash_equals($existing['binding_hash'],$saved['binding_hash'])&&(int)$existing['verified_at_ms']===(int)$saved['verified_at_ms'])return $contactId;
    $details=['contract'=>'vp3.profile-visitor-crm.v1','conversation_id'=>$cid,'profile_session_id'=>$source['profile_session_id'],
        'verified_at_ms'=>(int)$saved['verified_at_ms'],'consented_at_ms'=>(int)$saved['consented_at_ms'],
        'consent_version'=>$saved['consent_version'],'email_owner_answer'=>true,'share_email_with_owner'=>true,
        'notification_subscription_conversation_id'=>$cid];
    $pdo->prepare("INSERT INTO crm_contact_events_v1(owner_user_id,contact_id,event_type,summary,source_kind,source_id,actor_type,actor_user_id,occurred_at,metadata_json)
        VALUES(?,?,'profile_reply_email_verified','Visitor verified email for Profile replies and shared it with the owner.','profile_conversation',?,'visitor',NULL,?,?)")
        ->execute([$owner,$contactId,(string)$cid,$date,json_encode($details,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
    $eventId=(int)$pdo->lastInsertId();
    $values=[$source['profile_session_id'],$contactId,$saved['email_hash'],$saved['binding_hash'],(int)$saved['verified_at_ms'],(int)$saved['consented_at_ms'],$saved['consent_version'],$eventId,$cid,$owner];
    if($existing){
        $pdo->prepare('UPDATE profile_visitor_reply_crm_links_v1 SET profile_session_id=?,contact_id=?,email_hash=?,binding_hash=?,verified_at_ms=?,consented_at_ms=?,consent_version=?,crm_event_id=? WHERE conversation_id=? AND owner_user_id=?')->execute($values);
    }else{
        $pdo->prepare('INSERT INTO profile_visitor_reply_crm_links_v1(profile_session_id,contact_id,email_hash,binding_hash,verified_at_ms,consented_at_ms,consent_version,crm_event_id,conversation_id,owner_user_id) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute($values);
    }
    return $contactId;
}

/** Add only the owner's verified contact link to the existing Profile visitor list. */
function vp3_profile_visitor_replies_crm_visitors_v1(PDO $pdo,int $owner,array $visitors): array
{
    try{return vp3_profile_visitor_replies_crm_visitors_read_v1($pdo,$owner,$visitors);}
    catch(PDOException $error){
        // Optional contact evidence must not make the existing visitor list
        // unavailable. Verification writes still fail atomically on errors.
        error_log('Profile visitor CRM projection is temporarily unavailable.');
        return $visitors;
    }
}

function vp3_profile_visitor_replies_crm_visitors_read_v1(PDO $pdo,int $owner,array $visitors): array
{
    if($owner<1||!$visitors||!vp3_profile_visitor_replies_crm_ready_v1($pdo)||!vp3_profile_visitor_replies_ready_v1($pdo))return $visitors;
    $ids=array_values(array_unique(array_filter(array_map(static fn(array $v):int=>(int)($v['contact_id']??0),$visitors))));
    if(!$ids)return $visitors;
    $principals=[];foreach($visitors as $visitor)$principals[(int)($visitor['contact_id']??0)]=(int)($visitor['visitor_user_id']??-1);
    $q=$pdo->prepare('SELECT l.*,e.email,e.email_normalized,c.status contact_status,s.status notification_status,s.email_hash current_email_hash,s.binding_hash current_binding_hash,
        s.verified_at_ms current_verified_at_ms,s.owner_contact_consent FROM profile_visitor_reply_crm_links_v1 l
        INNER JOIN crm_contacts c ON c.id=l.contact_id AND c.owner_user_id=l.owner_user_id
        INNER JOIN crm_contact_emails e ON e.contact_id=c.id AND e.verified_at IS NOT NULL
        INNER JOIN profile_visitor_reply_subscriptions_v1 s ON s.conversation_id=l.conversation_id AND s.owner_user_id=l.owner_user_id
        WHERE l.owner_user_id=? AND l.profile_session_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY l.verified_at_ms DESC,l.conversation_id DESC');
    $q->execute([$owner,...$ids]);$bySession=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $link){
        $session=(int)$link['profile_session_id'];
        if(isset($bySession[$session])||empty($link['owner_contact_consent'])||(int)$link['current_verified_at_ms']<1
            ||!hash_equals($link['email_hash'],(string)$link['current_email_hash'])
            ||!hash_equals($link['binding_hash'],(string)$link['current_binding_hash'])
            ||!hash_equals($link['email_hash'],hash('sha256',strtolower(trim((string)$link['email_normalized'])))))continue;
        $source=vp3_profile_visitor_replies_source_v1($pdo,$owner,(int)$link['conversation_id']);
        if(!$source||!hash_equals($source['binding_hash'],$link['binding_hash'])||$source['visitor_user_id']!==($principals[$session]??-1))continue;
        $bySession[$session]=['crm_contact_id'=>(int)$link['contact_id'],'verified_email'=>$link['email'],
            'email_verified_at_ms'=>(int)$link['verified_at_ms'],'reply_notifications_enabled'=>$link['notification_status']==='enabled',
            'reply_conversation_id'=>(int)$link['conversation_id'],'crm_contact_url'=>url('/contacts.php?edit_cloud='.(int)$link['contact_id'])];
    }
    foreach($visitors as &$visitor)if(isset($bySession[(int)($visitor['contact_id']??0)]))$visitor+=$bySession[(int)$visitor['contact_id']];
    unset($visitor);return $visitors;
}
