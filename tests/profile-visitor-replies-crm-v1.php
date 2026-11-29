<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-visitor-replies-v1.php';
$checks=0;
function crm_check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function crm_capture(array $case,string $email,string $returnBrowser='c'):array
{
    vr_subscribe($case,'email',$email);vp3_profile_visitor_replies_maintenance_v1(db(),20,'vr_mail');
    $token=vr_token($GLOBALS['vrMail'][array_key_last($GLOBALS['vrMail'])]['body']);
    $ctx=vr_context($case['visitor'],$returnBrowser);$result=vp3_profile_visitor_replies_redeem_v1(db(),$ctx,$token);
    return ['ctx'=>vp3_profile_visitor_replies_return_context_v1(db(),$ctx,$case['cid']),'token'=>$token,'result'=>$result];
}
function crm_link(array $case,int $visitor=0):array
{
    $rows=vp3_profile_visitor_replies_crm_visitors_v1(db(),1,[['contact_id'=>$case['ctx']['session_id'],'visitor_user_id'=>$visitor]]);
    return $rows[0];
}
function crm_seed(int $owner,string $email,string $name='Saved contact'):int
{
    db()->prepare("INSERT INTO crm_contacts(public_id,owner_user_id,vp3_user_id,name,email,email_normalized,phone,company,source,status,lifecycle_stage,marketing_status,created_at,updated_at) VALUES(?,?,NULL,?,?,?,'+16025550123','Saved company','manual','active','customer','unsubscribed','2026-01-01 00:00:00','2026-01-02 00:00:00')")
        ->execute([bin2hex(random_bytes(16)),$owner,$name,$email,$email]);return (int)db()->lastInsertId();
}

vr_reset();$case=vr_new(0,'b');vr_subscribe($case,'email','visitor@example.test');
crm_check(pa3_count('crm_contacts')===0&&pa3_count('profile_visitor_reply_crm_links_v1')===0,'pending email creates no CRM contact or verified link');
$sub=vp3_profile_visitor_replies_subscription_v1($pdo,$case['cid']);$pdo->beginTransaction();
try{vp3_profile_visitor_replies_crm_sync_v1($pdo,$sub);crm_check(false,'unverified sync must fail');}catch(VP3ProfileVisitorRepliesException $error){crm_check(pa3_count('crm_contacts')===0,'unverified direct sync cannot fabricate CRM verification');}finally{$pdo->rollBack();}

vr_reset();$foreign=crm_seed(4,'visitor@example.test','Other owner contact');$case=vr_new(0,'b');$verified=crm_capture($case,'VISITOR@example.test');
$link=crm_link($case);$contact=$pdo->query('SELECT * FROM crm_contacts WHERE owner_user_id=1')->fetch(PDO::FETCH_ASSOC);
crm_check($contact&&$contact['email']==='visitor@example.test'&&(int)$contact['id']!==$foreign,'verification creates an owner-scoped normalized human contact without reusing another owner');
crm_check($contact['marketing_status']==='unknown'&&$contact['source']==='profile_reply'&&$contact['vp3_user_id']===null,'new guest contact retains explicit source and does not infer membership or marketing permission');
crm_check(($link['crm_contact_id']??0)===(int)$contact['id']&&$link['verified_email']==='visitor@example.test'&&$link['reply_conversation_id']===$case['cid'],'existing Profile visitor list receives the exact verified contact and conversation link');
crm_check($link['reply_notifications_enabled']&&str_contains($link['crm_contact_url'],'edit_cloud='.(int)$contact['id']),'existing Contacts editor is the contact destination and reply preference is visible');
$event=$pdo->query('SELECT * FROM crm_contact_events_v1')->fetch(PDO::FETCH_ASSOC);$metadata=json_decode($event['metadata_json'],true);
crm_check((int)$event['owner_user_id']===1&&(int)$event['contact_id']===(int)$contact['id']&&$metadata['conversation_id']===$case['cid']&&$metadata['email_owner_answer']&&$metadata['share_email_with_owner'],'CRM activity records the exact conversation and both visitor choices');
crm_check($pdo->query('SELECT verified_at FROM crm_contact_emails WHERE contact_id='.(int)$contact['id'])->fetchColumn()!==null,'existing CRM email channel stores verification time');
crm_check(!isset(crm_link($case,2)['verified_email']),'a later signed-in identity on the same CRM visit row cannot inherit a guest email label');
$foreignRows=vp3_profile_visitor_replies_crm_visitors_v1($pdo,4,[['contact_id'=>$case['ctx']['session_id'],'visitor_user_id'=>0]]);
crm_check(!isset($foreignRows[0]['verified_email']),'another owner cannot project the visitor verified address or conversation link');
$snapshot=$pdo->query('SELECT * FROM crm_contacts')->fetchAll();$events=pa3_count('crm_contact_events_v1');
$ctx=vr_resume($case,'c');vp3_profile_visitor_replies_redeem_v1($pdo,$ctx,$verified['token']);
crm_check($pdo->query('SELECT * FROM crm_contacts')->fetchAll()===$snapshot&&pa3_count('crm_contact_events_v1')===$events,'verification retry preserves CRM records and does not repeat activity');
vp3_profile_visitor_replies_stop_v1($pdo,$ctx,$case['cid'],['revision'=>1,'request_id'=>str_repeat('d',32)]);
$stopped=crm_link($case);crm_check(isset($stopped['verified_email'])&&!$stopped['reply_notifications_enabled']&&pa3_count('crm_contacts','owner_user_id=1')===1,'Stop records notifications off while preserving the verified saved contact');
$pdo->prepare('UPDATE crm_contacts SET email=?,email_normalized=? WHERE id=? AND owner_user_id=1')->execute(['edited@example.test','edited@example.test',$contact['id']]);
crm_check((crm_link($case)['verified_email']??'')==='visitor@example.test','owner primary-email edits preserve the verified alternate and do not substitute a new visitor destination');
$pdo->prepare('DELETE FROM crm_contact_emails WHERE contact_id=?')->execute([$contact['id']]);
crm_check(!isset(crm_link($case)['verified_email']),'removing the verified CRM email channel makes its contact association unavailable');

vr_reset();$existing=crm_seed(1,'saved@example.test','Owner-curated name');$before=$pdo->query('SELECT * FROM crm_contacts WHERE id='.$existing)->fetch(PDO::FETCH_ASSOC);
$case=vr_new(0,'b');crm_capture($case,'saved@example.test');$after=$pdo->query('SELECT * FROM crm_contacts WHERE id='.$existing)->fetch(PDO::FETCH_ASSOC);
crm_check($before===$after&&pa3_count('crm_contacts')===1,'existing owner contact is reused without overwriting name, company, phone, source, dates, stage or opt-out');
crm_check((crm_link($case)['crm_contact_id']??0)===$existing,'verified visitor links to the saved owner contact');
$second=vr_new(0,'d');crm_capture($second,'saved@example.test','e');
crm_check(pa3_count('crm_contacts')===1&&pa3_count('profile_visitor_reply_crm_links_v1')===2&&pa3_count('crm_contact_emails')===1,'two separately verified conversations reuse one contact and email channel with two exact conversation links');
crm_check(pa3_count('crm_contact_events_v1')===2,'each verified conversation has its own consent evidence once');
$binding=vp3_profile_visitor_replies_source_v1($pdo,1,$case['cid']);$q=$pdo->prepare('SELECT context_json FROM profile_agent_messages WHERE id=?');$q->execute([$binding['binding_message_id']]);$raw=json_decode($q->fetchColumn(),true);$raw['credential_hash']=str_repeat('f',64);
$pdo->prepare('UPDATE profile_agent_messages SET context_json=? WHERE id=?')->execute([json_encode($raw,JSON_THROW_ON_ERROR),$binding['binding_message_id']]);
crm_check(!isset(crm_link($case)['verified_email']),'changed native conversation binding makes its historical CRM association unavailable');
crm_check(isset(crm_link($second)['verified_email']),'another valid conversation sharing the same contact retains its own verified association');

vr_reset();$aliasContact=crm_seed(1,'primary@example.test','Existing alias owner');
$pdo->prepare("INSERT INTO crm_contact_emails(contact_id,email,email_normalized,label,is_primary,created_at,updated_at) VALUES(?,'alternate@example.test','alternate@example.test','Work',0,'2026-01-01 00:00:00','2026-01-01 00:00:00')")->execute([$aliasContact]);
$before=$pdo->query('SELECT * FROM crm_contacts WHERE id='.$aliasContact)->fetch(PDO::FETCH_ASSOC);$case=vr_new(0,'b');crm_capture($case,'alternate@example.test');
crm_check(pa3_count('crm_contacts')===1&&(crm_link($case)['crm_contact_id']??0)===$aliasContact,'a unique existing alternate email reuses the owner CRM contact');
crm_check($before===$pdo->query('SELECT * FROM crm_contacts WHERE id='.$aliasContact)->fetch(PDO::FETCH_ASSOC)&&(int)$pdo->query('SELECT is_primary FROM crm_contact_emails WHERE contact_id='.$aliasContact)->fetchColumn()===0,'alternate verification preserves the primary email, contact details and existing opt-out');
crm_check((crm_link($case)['verified_email']??'')==='alternate@example.test','Profile visitor projection shows the exact verified alternate channel');
$pdo->failSql='FROM profile_visitor_reply_crm_links_v1 l';
try{$original=[['contact_id'=>$case['ctx']['session_id'],'visitor_user_id'=>0,'visitor_label'=>'Existing visitor']];crm_check(vp3_profile_visitor_replies_crm_visitors_v1($pdo,1,$original)===$original,'optional CRM read outage preserves the existing authorized visitor list without stale email extras');}finally{$pdo->failSql='';}
vr_reset();$first=crm_seed(1,'first@example.test');$secondContact=crm_seed(1,'second@example.test');
foreach([$first,$secondContact] as $contactId)$pdo->prepare("INSERT INTO crm_contact_emails(contact_id,email,email_normalized,label,is_primary,created_at,updated_at) VALUES(?,'shared@example.test','shared@example.test','Shared',0,'2026-01-01 00:00:00','2026-01-01 00:00:00')")->execute([$contactId]);
$case=vr_new(0,'b');crm_capture($case,'shared@example.test');$linked=(int)(crm_link($case)['crm_contact_id']??0);
crm_check(pa3_count('crm_contacts')===3&&$linked>0&&!in_array($linked,[$first,$secondContact],true),'ambiguous shared aliases never silently merge or overwrite either saved contact');

vr_reset();$case=vr_new(0,'b');$sub=vr_subscribe($case,'email','rollback@example.test');vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');$token=vr_token($GLOBALS['vrMail'][0]['body']);$ctx=vr_context(0,'c');
$pdo->failSql='INSERT INTO crm_contact_events_v1';
try{vp3_profile_visitor_replies_redeem_v1($pdo,$ctx,$token);crm_check(false,'CRM failure must fail verification');}catch(PDOException $error){crm_check(pa3_count('crm_contacts')===0&&pa3_count('profile_visitor_reply_grants_v1')===0,'CRM failure rolls back contact creation, verification and browser grant atomically');}finally{$pdo->failSql='';}
crm_check(vp3_profile_visitor_replies_subscription_v1($pdo,$case['cid'])['status']==='pending_verification','failed CRM write leaves verification pending for a safe retry');
$ok=vp3_profile_visitor_replies_redeem_v1($pdo,$ctx,$token);crm_check($ok['conversation_id']===$case['cid']&&pa3_count('crm_contacts')===1,'same verification link succeeds once after the CRM failure is repaired');
echo 'PROFILE_VISITOR_REPLIES_CRM_V1=PASS ('.$checks.' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
