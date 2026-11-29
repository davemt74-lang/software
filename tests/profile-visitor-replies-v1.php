<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-visitor-replies-v1.php';

$checks=0;
function vrr_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;echo 'PASS '.$label."\n";}
function vrr_reject(callable $run,string $label,?int $status=null):void
{
    try{$run();}catch(VP3ProfileVisitorRepliesException|VP3ProfileAgentPublicException|VP3ProfileHandoffException $e){vrr_check($status===null||($e->status??$e->httpStatus??0)===$status,$label);return;}throw new RuntimeException($label.' unexpectedly succeeded');
}
function vrr_count(string $table):int{return(int)db()->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}
function vrr_account_link():string{return(string)db()->query("SELECT target_url FROM browser_notifications_v2080 WHERE event_key LIKE 'profile-reply:%' ORDER BY id DESC LIMIT 1")->fetchColumn();}
function vrr_stop(array $case,array $ctx=[]):array
{
    $ctx=$ctx?:vr_resume($case);$sub=vp3_profile_visitor_replies_subscription_v1(db(),$case['cid']);return vp3_profile_visitor_replies_stop_v1(db(),$ctx,$case['cid'],['revision'=>(int)$sub['revision'],'request_id'=>bin2hex(random_bytes(16))]);
}
function vrr_verify(array $case,string $browser='c'):array
{
    vp3_profile_visitor_replies_maintenance_v1(db(),20,'vr_mail');$mail=end($GLOBALS['vrMail']);$token=vr_token($mail['body']);$ctx=vr_context($case['visitor'],$browser);
    return vp3_profile_visitor_replies_redeem_v1(db(),$ctx,$token)+['token'=>$token,'ctx'=>vp3_profile_visitor_replies_return_context_v1(db(),$ctx,$case['cid'])];
}

vrr_check(vp3_profile_visitor_replies_ready_v1($pdo)&&vp3_profile_visitor_replies_crm_ready_v1($pdo),'additive reply schema and existing CRM adapter are ready');
vp3_profile_visitor_replies_install_v1($pdo);vp3_profile_visitor_replies_crm_install_v1($pdo);
$pdo->beginTransaction();$failed=false;try{vp3_profile_visitor_replies_install_v1($pdo);}catch(RuntimeException){$failed=true;}finally{$pdo->rollBack();}
vrr_check($failed,'installation cannot implicitly commit application work');

$case=vr_new();$state=vp3_profile_visitor_replies_public_v1($pdo,vr_resume($case),$case['cid']);
vrr_check($state['status']==='off'&&$state['revision']===0&&$state['channels']===['account'=>true,'email'=>true],'notification choice starts off and advertises only available channels');
$reply=vr_reply($case);$evidence=vr_evidence($case,$reply['message_id']);
vrr_check($evidence['available']&&$evidence['notification_status']==='none'&&$evidence['saved_at_ms']>0&&$evidence['viewed_at_ms']===null,'saved reply is distinct from notification or visitor view without opt-in');
vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
vrr_check(vrr_count('browser_notifications_v2080')===0&&!$GLOBALS['vrMail'],'no notification or email is produced without opt-in');
vrr_reject(fn()=>vr_subscribe($case,'email','guest@example.test',['revision'=>0,'request_id'=>bin2hex(random_bytes(16)),'channel'=>'email','email'=>'guest@example.test']),'email consent explicitly covers the answer and owner CRM sharing',422);
foreach(['guest@example.test\r\nBcc: forged@example.test',str_repeat('a',185).'@x.test','invalid'] as $email)vrr_reject(fn()=>vr_subscribe($case,'email',$email),'invalid or oversized destination is rejected',422);
$pdo->exec("INSERT INTO browser_notification_preferences_v2080(user_id,notification_type,enabled) VALUES(2,'replies',0)");
vrr_reject(fn()=>vr_subscribe($case),'existing disabled reply preference is respected',409);
vrr_check((int)$pdo->query("SELECT enabled FROM browser_notification_preferences_v2080 WHERE user_id=2 AND notification_type='replies'")->fetchColumn()===0,'Profile opt-in never changes global reply preferences');
$pdo->exec("UPDATE browser_notification_preferences_v2080 SET enabled=1 WHERE user_id=2 AND notification_type='replies'");
$input=['revision'=>0,'request_id'=>bin2hex(random_bytes(16)),'channel'=>'account'];$sub=vr_subscribe($case,'account','',$input);$duplicate=vr_subscribe($case,'account','',$input);
vrr_check($sub['status']==='enabled'&&$duplicate['revision']===1&&vrr_count('profile_visitor_reply_operations_v1')===1,'uncertain opt-in retry reuses one durable operation');
vrr_reject(fn()=>vr_subscribe($case,'account','',array_replace($input,['revision'=>1])),'a reused request id cannot change its payload',409);
vrr_reject(fn()=>vr_subscribe($case,'account','',array_replace($input,['request_id'=>bin2hex(random_bytes(16))])),'stale subscription revisions cannot overwrite consent',409);
$reply2=vr_reply($case,'A second exact answer');$mid=$reply2['message_id'];
vrr_check(vr_event($mid)['notification_status']==='queued'&&vrr_count('browser_notifications_v2080')===0,'owner save commits a queue record without sending in the transaction');
$pdo->beginTransaction();vp3_profile_visitor_replies_record_owner_v1($pdo,1,$case['cid'],$mid);$pdo->commit();
vrr_check(vrr_count('profile_visitor_reply_events_v1')===2,'recording the same canonical reply again does not duplicate its event');
$result=vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
vrr_check($result['account_sent']===1&&vrr_count('browser_notifications_v2080')===1&&vr_evidence($case,$mid)['notification_status']==='sent','account sent requires both existing durable notification carriers');
$after=vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
vrr_check($after['account_sent']===0&&vrr_count('browser_notifications_v2080')===1,'worker retries never duplicate the account notice');
$raw=vr_token(vrr_account_link());$oldSource=vp3_profile_visitor_replies_source_v1($pdo,1,$case['cid']);$hidden=$pdo->query("SELECT context_json FROM profile_agent_messages WHERE conversation_id=".$case['cid']." AND sender_type='system'")->fetchColumn();
vrr_reject(fn()=>vp3_profile_visitor_replies_redeem_v1($pdo,vr_context(3,'c'),$raw),'another signed-in account cannot use a visitor return ticket',404);
$newContext=vr_context(2,'c');vrr_reject(fn()=>vp3_profile_agent_public_bound_conversation_v1($pdo,$newContext,$case['cid']),'same account in another browser has no implicit conversation access');
$returned=vp3_profile_visitor_replies_redeem_v1($pdo,$newContext,$raw);$resumed=vp3_profile_visitor_replies_return_context_v1($pdo,$newContext,$case['cid']);
vrr_check($returned['conversation_id']===$case['cid']&&$returned['reply_message_id']===$mid&&$resumed['conversation_authority']['credential_hash']===$newContext['conversation_authority']['credential_hash']&&$resumed['session_id']===$oldSource['profile_session_id'],'explicit return grants the exact conversation while retaining current browser authority');
vrr_check($pdo->query("SELECT context_json FROM profile_agent_messages WHERE conversation_id=".$case['cid']." AND sender_type='system'")->fetchColumn()===$hidden,'return never overwrites the original hidden conversation binding');
$again=vp3_profile_visitor_replies_redeem_v1($pdo,$newContext,$raw);
vrr_check($again['duplicate']&&vrr_count('profile_visitor_reply_grants_v1')===1,'retrying token redemption in the same browser is idempotent');
vrr_reject(fn()=>vp3_profile_visitor_replies_redeem_v1($pdo,vr_context(2,'d'),$raw),'used token cannot grant another browser access',404);
$resumed=vr_resume($case,'c');$poll=vp3_profile_agent_public_poll_service_v110($pdo,$resumed,$case['cid']);
vrr_check(count($poll['messages'])>0&&vr_event($mid)['viewed_at_ms']===null,'polling successfully returns history without inventing a visitor view');
$seen=vp3_profile_visitor_replies_viewed_v1($pdo,$resumed,$case['cid'],[$mid,$mid]);$viewed=(int)vr_event($mid)['viewed_at_ms'];
vrr_check($seen['message_ids']===[$mid]&&$viewed>0&&vr_event($reply['message_id'])['viewed_at_ms']===null,'visible acknowledgement marks only the exact listed owner reply');
vp3_profile_visitor_replies_viewed_v1($pdo,$resumed,$case['cid'],[$mid]);
vrr_check((int)vr_event($mid)['viewed_at_ms']===$viewed,'repeated viewing keeps the first verified view time');
vrr_reject(fn()=>vp3_profile_visitor_replies_viewed_v1($pdo,$resumed,$case['cid'],[$case['visitor_message_id']]),'visitor messages cannot masquerade as viewed owner replies',404);
vrr_reject(fn()=>vp3_profile_visitor_replies_viewed_v1($pdo,$resumed,$case['cid'],['3']),'view acknowledgement requires typed exact message ids',422);
$storedAuthority=$resumed['conversation_authority'];$grantMarker=$resumed['visitor_return_grant'];pa3_login(0);$_COOKIE=[];
vrr_check(vp3_profile_visitor_replies_grant_valid_v1($pdo,$oldSource['conversation'],$storedAuthority,$grantMarker),'signed background callers can verify an already proved stored native grant without browser globals');
vrr_reject(fn()=>vp3_profile_agent_public_live_v1($pdo,$resumed),'public ingress still rejects an absent or different live browser principal');
vrr_check(!isset(vp3_profile_visitor_replies_return_context_v1($pdo,$newContext,$case['cid'])['visitor_return_grant']),'context adaptation never grants a stale browser context access');
$resumed=vr_resume($case,'c');$pdo->beginTransaction();$pdo->prepare('UPDATE profile_visitor_reply_tokens_v1 SET visitor_user_id=3 WHERE token_hash=?')->execute([hash('sha256',$raw)]);
vrr_check(!vp3_profile_visitor_replies_grant_valid_v1($pdo,$oldSource['conversation'],$storedAuthority,$grantMarker),'grant source must agree with the exact consumed ticket visitor');$pdo->rollBack();
$changed=vp3_profile_visitor_replies_subscribe_v1($pdo,$resumed,$case['cid'],['revision'=>1,'request_id'=>bin2hex(random_bytes(16)),'channel'=>'email','email'=>'another@example.test','share_email_with_owner'=>true,'email_owner_answer'=>true]);
vrr_check($changed['status']==='pending_verification'&&vp3_profile_visitor_replies_grant_valid_v1($pdo,$oldSource['conversation'],$storedAuthority,$grantMarker),'changing notification destination does not strand an already authorized return browser');
vrr_check(vp3_profile_visitor_replies_redeem_v1($pdo,vr_context(2,'c'),$raw)['duplicate'],'a previously consumed link remains usable only in its already authorized browser after preference changes');
$resumed=vr_resume($case,'c');
$stopped=vrr_stop($case,$resumed);
vrr_check($stopped['status']==='stopped'&&vp3_profile_visitor_replies_grant_valid_v1($pdo,$oldSource['conversation'],$resumed['conversation_authority'],$resumed['visitor_return_grant']),'stopping notifications preserves redeemed conversation access');
vr_resume($case);vrr_check(vp3_profile_agent_public_bound_conversation_v1($pdo,vr_resume($case),$case['cid'])['id']===$case['cid'],'the original browser remains authorized after another browser returns');
$resumed=vr_resume($case,'c');$pdo->beginTransaction();vp3_profile_agent_response_token_v1($pdo,$case['cid'],true);$pdo->commit();
vrr_check(vp3_profile_visitor_replies_grant_valid_v1($pdo,$oldSource['conversation'],$resumed['conversation_authority'],$resumed['visitor_return_grant']),'normal response-token rotation does not revoke the narrow browser grant');
$pdo->exec("UPDATE users SET password_hash='changed-account-password' WHERE id=2");pa3_login(2);
vrr_check(!vp3_profile_visitor_replies_grant_valid_v1($pdo,$oldSource['conversation'],$resumed['conversation_authority'],$resumed['visitor_return_grant']),'account credential changes revoke prior return grants');

// Verification proves address control before any answer or CRM entry is exposed.
vr_reset();$guest=vr_new(0);$pending=vr_subscribe($guest,'email','guest@example.test');$reply=vr_reply($guest,'Exact owner answer with <literal> text and an image in the conversation.');$mid=$reply['message_id'];
vrr_check($pending['status']==='pending_verification'&&vrr_count('crm_contacts')===0&&vrr_count('crm_contact_emails')===0,'unverified email is absent from owner CRM');
$stored=vp3_profile_visitor_replies_subscription_v1($pdo,$guest['cid']);
vrr_check(!str_contains($stored['email_enc'],'guest@example.test')&&$stored['email_answer_consent']==1&&$stored['owner_contact_consent']==1&&$stored['consented_at_ms']>0,'email is encrypted and explicit answer/CRM consent is recorded');
$first=vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');$verificationMail=$GLOBALS['vrMail'][0];
vrr_check($first['verification_sent']===1&&$first['email_sent']===0&&!str_contains($verificationMail['body'],'Exact owner answer'),'verification email contains no private answer or conversation history');
$verifyToken=vr_token($verificationMail['body']);$verificationContext=vr_context(0,'c');$verified=vp3_profile_visitor_replies_redeem_v1($pdo,$verificationContext,$verifyToken);
vrr_check($verified['reply_notifications']['status']==='enabled'&&vrr_count('crm_contacts')===1&&vrr_count('crm_contact_emails')===1&&vrr_count('crm_contact_events_v1')===1,'verified email creates one existing owner CRM contact and evidence event');
$contact=$pdo->query('SELECT * FROM crm_contacts')->fetch(PDO::FETCH_ASSOC);
vrr_check((int)$contact['owner_user_id']===1&&$contact['email']==='guest@example.test'&&$contact['marketing_status']==='unknown'&&$contact['vp3_user_id']===null,'guest contact belongs only to the owner and is not enrolled in marketing or made a member');
vp3_profile_visitor_replies_redeem_v1($pdo,$verificationContext,$verifyToken);
vrr_check(vrr_count('crm_contact_events_v1')===1&&vrr_count('profile_visitor_reply_grants_v1')===1,'verification retry duplicates neither contact history nor browser grant');
$sent=vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');$answerMail=end($GLOBALS['vrMail']);
vrr_check($sent['email_sent']===1&&str_contains($answerMail['body'],'Exact owner answer with <literal> text and an image in the conversation.')&&str_contains($answerMail['body'],'profile-reply-return.php?u=fixture-owner#'),'verified reply email contains the exact saved plain-text answer and secure return link');
vrr_check(vr_evidence($guest,$mid)['sent_at_ms']>0&&vr_evidence($guest,$mid)['viewed_at_ms']===null,'mail acceptance is not a view or delivery-to-inbox claim');
$answerToken=vr_token($answerMail['body']);$anotherBrowser=vr_context(0,'d');$returned=vp3_profile_visitor_replies_redeem_v1($pdo,$anotherBrowser,$answerToken);$resumed=vp3_profile_visitor_replies_return_context_v1($pdo,$anotherBrowser,$guest['cid']);
vrr_check($returned['reply_message_id']===$mid&&vp3_profile_agent_public_bound_conversation_v1($pdo,$resumed,$guest['cid'])['id']===$guest['cid'],'verified guest return opens only the exact answered conversation');
$pdo->beginTransaction();$guestAdmission=vp3_profile_visitor_replies_capture_authority_v1($pdo,$resumed,$guest['cid']);$guestSource=vp3_profile_visitor_replies_source_v1($pdo,1,$guest['cid']);
vrr_check(vp3_profile_visitor_replies_admission_valid_v1($guestAdmission)&&$guestAdmission['visitor_auth_revision']===''&&vp3_profile_visitor_replies_saved_authority_v1($pdo,$guestSource['conversation'],$resumed['conversation_authority'],$guestAdmission['admitted_at_ms'],'',1,$guestAdmission['grant_id']),'guest admission uses the canonical empty member revision while verifying the private guest ticket revision');$pdo->rollBack();
$beforeMail=count($GLOBALS['vrMail']);vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
vrr_check(count($GLOBALS['vrMail'])===$beforeMail,'repeat worker does not resend accepted answer email');
vrr_stop($guest,$resumed);$reply2=vr_reply($guest);vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
vrr_check(vr_event($reply2['message_id'])['notification_status']==='none'&&count($GLOBALS['vrMail'])===$beforeMail,'stopping email prevents notifications for later owner replies');
vrr_check(vrr_count('crm_contacts')===1&&vrr_count('profile_visitor_reply_crm_links_v1')===1,'notification stop does not delete the verified contact or conversation');

// A returning visitor can continue the real native thread and produce exact continuation evidence.
vr_reset();$case=vr_new();vr_subscribe($case);$reply=vr_reply($case);$mid=$reply['message_id'];vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');$token=vr_token(vrr_account_link());
$ctx=vr_context(2,'c');vp3_profile_visitor_replies_redeem_v1($pdo,$ctx,$token);$ctx=vp3_profile_visitor_replies_return_context_v1($pdo,$ctx,$case['cid']);
// Advance only the fixture's initial visitor admission beyond its two-second throttle.
$pdo->prepare("UPDATE profile_agent_messages SET created_at=? WHERE id=? AND sender_type='visitor'")->execute([gmdate('Y-m-d H:i:s',time()-5),$case['visitor_message_id']]);
$continued=vp3_profile_agent_public_message_service_v110($pdo,$ctx,'Thank you. I have a follow-up.',$case['cid'],['async'=>true,'chat_mode'=>'agent','client_request_id'=>bin2hex(random_bytes(16))]);
$turn=vp3_profile_handoff_row_pa3($pdo,(int)$continued['handoff']['turn_id']);$continuedEvidence=vr_evidence($case,$mid);
vrr_check($continued['conversation_id']===$case['cid']&&$turn['credential_hash']===$ctx['conversation_authority']['credential_hash'],'verified returning browser admits a new turn in the same canonical conversation');
vrr_check($continuedEvidence['available']&&$continuedEvidence['replied_at_ms']>0&&$continuedEvidence['visitor_reply_message_id']===(int)$turn['visitor_message_id']&&$continuedEvidence['viewed_at_ms']===null,'later visitor message is proved independently without inferring a view');
$firstContinuation=$continuedEvidence['replied_at_ms'];$pdo->beginTransaction();vp3_profile_visitor_replies_record_visitor_v1($pdo,1,$case['cid'],(int)$turn['visitor_message_id']);$pdo->commit();
vrr_check(vr_evidence($case,$mid)['replied_at_ms']===$firstContinuation,'continuation retries preserve the first visitor reply evidence');

// Immutable admission evidence survives later expiry; it never authorizes fresh work.
$snapshot=json_decode($turn['accepted_json'],true);$admission=$snapshot['visitor_return']??null;
$source=vp3_profile_visitor_replies_source_v1($pdo,1,$case['cid']);$storedAuthority=$ctx['conversation_authority'];
vrr_check(vp3_profile_visitor_replies_admission_valid_v1($admission)&&$admission['visitor_auth_revision']===$snapshot['visitor_auth_revision']&&gmdate('Y-m-d H:i:s',intdiv($admission['admitted_at_ms'],1000))===$turn['created_at'],'actual returned admission freezes an exact grant, member revision, and canonical source clock');
vrr_check(!vp3_profile_visitor_replies_admission_valid_v1($admission+['extra'=>true])&&!vp3_profile_visitor_replies_admission_valid_v1(array_replace($admission,['admitted_at_ms'=>(string)$admission['admitted_at_ms']]))&&!vp3_profile_visitor_replies_admission_valid_v1(array_replace($admission,['grant_id'=>str_repeat('z',32)])),'admission marker rejects extra keys, coercible clocks and malformed grant ids');
$historic=static fn():bool=>vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$storedAuthority,$admission['admitted_at_ms'],$admission['visitor_auth_revision'],1,$admission['grant_id']);
pa3_login(0);$_COOKIE=[];
vrr_check(pa4b_readonly($historic),'historical grant proof is read-only and independent of current browser cookies or login');
$accepted=vp3_profile_agent_accepted_context_pa3($pdo,$turn);
vrr_check($accepted['turn_id']===(int)$turn['id']&&$accepted['conversation_authority']['credential_hash']===$storedAuthority['credential_hash'],'actual returned turn rehydrates its live authority for background execution without globals');
$inferences=0;$generated=vp3_profile_agent_accepted_generate_pa3($pdo,$turn,[],static function(string $query,array $history,array $context,array $user,string $scope,array $control)use(&$inferences):array{
    $inferences++;if($scope!=='profile_agent'||(int)$user['id']!==1)throw new RuntimeException('Returned inference lost owner scope.');
    return ['ok'=>true,'answer'=>json_encode(['disposition'=>'answered','answer'=>'Local fixture answer for this exact returned turn.'])];
});
vrr_check($inferences===1&&$generated['answer']==='Local fixture answer for this exact returned turn.','returned turn generation uses its exact owner Profile scope and only the injected local inference');
$outside=false;try{vp3_profile_visitor_replies_capture_authority_v1($pdo,$ctx,$case['cid']);}catch(RuntimeException){$outside=true;}
vrr_check($outside,'new admission evidence cannot be captured outside its canonical transaction');
$q=$pdo->prepare('SELECT * FROM profile_visitor_reply_grants_v1 WHERE id=?');$q->execute([$admission['grant_id']]);$grant=$q->fetch(PDO::FETCH_ASSOC);
vrr_check(!vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$storedAuthority,(int)$grant['created_at_ms']-1,$admission['visitor_auth_revision'],1,$admission['grant_id']),'historical proof never grants access before verified redemption');
vrr_check(!vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$storedAuthority,$admission['admitted_at_ms'],hash('sha256','wrong member revision'),1,$admission['grant_id'])&&!vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$storedAuthority,$admission['admitted_at_ms'],$admission['visitor_auth_revision'],1,str_repeat('f',32)),'saved proof requires the exact member revision and the exact frozen grant');
$badConversation=$source['conversation'];$badConversation['profile_session_id']++;
vrr_check(!vp3_profile_visitor_replies_saved_authority_v1($pdo,$badConversation,$storedAuthority,$admission['admitted_at_ms'],$admission['visitor_auth_revision'],1,$admission['grant_id']),'saved proof cannot move between original session bindings');
foreach(['source_credential_hash'=>hash('sha256','foreign original browser'),'binding_hash'=>hash('sha256','foreign source'),'visitor_user_id'=>3,'used_at_ms'=>null,'auth_revision'=>hash('sha256','foreign member')] as $field=>$value){
    $pdo->beginTransaction();$pdo->prepare('UPDATE profile_visitor_reply_tokens_v1 SET '.$field.'=? WHERE id=?')->execute([$value,$grant['token_id']]);
    vrr_check(!$historic(),'saved proof rejects altered consumed ticket '.$field);$pdo->rollBack();
}
$pdo->beginTransaction();$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE id=?')->execute([$admission['admitted_at_ms']+1,$admission['grant_id']]);
vrr_check($historic()&&!vp3_profile_visitor_replies_grant_valid_v1($pdo,$source['conversation'],$storedAuthority),'revoking a browser after admission preserves historical proof while denying new work');
vrr_reject(fn()=>vp3_profile_agent_accepted_context_pa3($pdo,$turn),'revoked return authority blocks actual queued generation');
$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE id=?')->execute([$admission['admitted_at_ms'],$admission['grant_id']]);vrr_check(!$historic(),'revocation at the admission time invalidates the historical source');$pdo->rollBack();
$pdo->beginTransaction();$pdo->prepare('UPDATE profile_visitor_reply_tokens_v1 SET revoked_at_ms=? WHERE id=?')->execute([$admission['admitted_at_ms']+1,$grant['token_id']]);vrr_check($historic(),'later consumed-ticket revocation does not erase earlier proved history');
$pdo->prepare('UPDATE profile_visitor_reply_tokens_v1 SET revoked_at_ms=? WHERE id=?')->execute([$admission['admitted_at_ms'],$grant['token_id']]);vrr_check(!$historic(),'a ticket already revoked at admission supplies no historical authority');$pdo->rollBack();
$pdo->beginTransaction();$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET expires_at_ms=? WHERE id=?')->execute([$admission['admitted_at_ms']+1,$admission['grant_id']]);
vrr_check($historic()&&!vp3_profile_visitor_replies_grant_valid_v1($pdo,$source['conversation'],$storedAuthority),'grant expiry preserves earlier source evidence without extending live return access');
vrr_reject(fn()=>vp3_profile_agent_accepted_context_pa3($pdo,$turn),'expired return authority blocks the actual queued turn');$pdo->rollBack();
$pdo->beginTransaction();$pdo->exec("UPDATE users SET password_hash='later-account-revision' WHERE id=2");
vrr_check($historic()&&!vp3_profile_visitor_replies_grant_valid_v1($pdo,$source['conversation'],$storedAuthority),'saved member revision retains past provenance while current password changes revoke live access');
vrr_reject(fn()=>vp3_profile_agent_accepted_context_pa3($pdo,$turn),'current member credential checks remain enforced for queued generation');$pdo->rollBack();
$pdo->beginTransaction();$coarse=intdiv($admission['admitted_at_ms'],1000)*1000;$precise=$coarse+500;
$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET created_at_ms=?,expires_at_ms=? WHERE id=?')->execute([$precise,$precise+60000,$admission['grant_id']]);
$pdo->prepare('UPDATE profile_visitor_reply_tokens_v1 SET created_at_ms=?,used_at_ms=? WHERE id=?')->execute([$coarse,$precise,$grant['token_id']]);
vrr_check(!vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$storedAuthority,$coarse,$admission['visitor_auth_revision'],1000,$admission['grant_id'])&&vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$storedAuthority,$precise+1,$admission['visitor_auth_revision'],1,$admission['grant_id']),'a partial UTC second cannot invent pre-grant access but exact admitted time can prove it');
vrr_check(vp3_profile_visitor_replies_saved_authority_v1($pdo,$source['conversation'],$storedAuthority,$coarse+1000,$admission['visitor_auth_revision'],1000,$admission['grant_id']),'legacy whole-second source works when its entire interval is authorized');$pdo->rollBack();
$pdo->beginTransaction();$inferences=0;$beforeAgents=(int)$pdo->query("SELECT COUNT(*) FROM profile_agent_messages WHERE conversation_id=".$case['cid']." AND sender_type='agent'")->fetchColumn();
$lateInfer=static function()use($pdo,$admission,&$inferences):array{
    $inferences++;$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE id=?')->execute([vp3_profile_visitor_replies_now_v1(),$admission['grant_id']]);return ['ok'=>true,'answer'=>json_encode(['disposition'=>'answered','answer'=>'Must never publish.'])];
};
vrr_reject(fn()=>vp3_profile_agent_accepted_generate_pa3($pdo,$turn,[],$lateInfer),'grant revocation during local inference suppresses the derived answer');
vrr_check($inferences===1&&(int)$pdo->query("SELECT COUNT(*) FROM profile_agent_messages WHERE conversation_id=".$case['cid']." AND sender_type='agent'")->fetchColumn()===$beforeAgents,'failed late return-authority recheck publishes no Agent answer');$pdo->rollBack();

// Current preferences, lost authority, expired tickets and uncertain outcomes fail closed.
vr_reset();$case=vr_new();vr_subscribe($case);$reply=vr_reply($case);$pdo->exec("INSERT INTO browser_notification_preferences_v2080(user_id,notification_type,enabled) VALUES(2,'replies',0)");vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
vrr_check(vr_event($reply['message_id'])['notification_status']==='suppressed'&&vrr_count('browser_notifications_v2080')===0,'current reply preference is rechecked when processing a queued alert');
vr_reset();$case=vr_new();vr_subscribe($case);$reply=vr_reply($case);$pdo->failSql='INSERT INTO notifications';$result=vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');$pdo->failSql='';
vrr_check($result['failed']===1&&vr_event($reply['message_id'])['notification_status']==='failed'&&vrr_count('browser_notifications_v2080')===0,'swallowed canonical notification failure cannot claim sent or leave a partial browser carrier');
vr_reset();$case=vr_new();vr_subscribe($case);$before=vrr_count('profile_agent_messages');$pdo->failSql='INSERT INTO profile_agent_handoff_operations_pa3';$failed=false;try{vr_reply($case);}catch(PDOException){$failed=true;}$pdo->failSql='';
vrr_check($failed&&vrr_count('profile_agent_messages')===$before&&vrr_count('profile_visitor_reply_events_v1')===0,'owner-operation failure rolls the reply and queued notification back together');
vr_reset();$guest=vr_new(0);vr_subscribe($guest,'email');vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');$token=vr_token($GLOBALS['vrMail'][0]['body']);$pdo->exec('UPDATE profile_visitor_reply_tokens_v1 SET expires_at_ms=1');
vrr_reject(fn()=>vp3_profile_visitor_replies_redeem_v1($pdo,vr_context(0,'c'),$token),'expired verification cannot grant history or create a contact',404);
vrr_check(vrr_count('crm_contacts')===0&&vrr_count('profile_visitor_reply_grants_v1')===0,'failed verification leaves no CRM or browser authority');
vrr_check(vp3_profile_visitor_replies_public_v1($pdo,vr_resume($guest),$guest['cid'])['verification_status']==='failed','expired confirmation is displayed as requiring a new verification');
vr_reset();$guest=vr_new(0);vr_subscribe($guest,'email');$verified=vrr_verify($guest);$reply=vr_reply($guest);$attempts=0;
$result=vp3_profile_visitor_replies_maintenance_v1($pdo,20,static function(array $mail)use(&$attempts):bool{$attempts++;throw new RuntimeException('Simulated interrupted mail attempt.');});
vp3_profile_visitor_replies_maintenance_v1($pdo,20,static function()use(&$attempts):bool{$attempts++;return true;});
vrr_check($result['uncertain']===1&&$attempts===1&&vr_event($reply['message_id'])['notification_status']==='uncertain'&&vr_event($reply['message_id'])['sent_at_ms']===null,'uncertain email outcome is never blindly retried or labeled sent');
vr_reset();$guest=vr_new(0);vr_subscribe($guest,'email');vrr_verify($guest);$reply=vr_reply($guest);$result=vp3_profile_visitor_replies_maintenance_v1($pdo,20,static fn(array $mail):bool=>false);
vrr_check($result['failed']===1&&vr_evidence($guest,$reply['message_id'])['failed_at_ms']>0&&vr_event($reply['message_id'])['sent_at_ms']===null,'explicit mail rejection is a failure rather than an invented acceptance');
vr_reset();$guest=vr_new(0);vr_subscribe($guest,'email');vrr_verify($guest);$reply=vr_reply($guest);$mail=vp3_profile_visitor_replies_prepare_event_v1($pdo,$reply['message_id']);
$pdo->exec('UPDATE profile_visitor_reply_events_v1 SET sending_at_ms=1');$pdo->exec("UPDATE profile_visitor_reply_tokens_v1 SET sending_at_ms=1 WHERE status='sending'");$attempts=0;vp3_profile_visitor_replies_maintenance_v1($pdo,20,static function()use(&$attempts):bool{$attempts++;return true;});
vrr_check($mail!==null&&$attempts===0&&vr_event($reply['message_id'])['notification_status']==='uncertain','crash after committed send claim stays uncertain with no automatic second attempt');

vr_reset();$guest=vr_new(0);vr_subscribe($guest,'email');vrr_verify($guest);$reply=vr_reply($guest);$attempts=0;$rechecked=false;
$pdo->beforeSql=static function(string $sql,PA3PDO $connection)use($guest,&$rechecked):void{
    if(!str_starts_with($sql,'SELECT t.* FROM profile_visitor_reply_tokens_v1 t WHERE t.id='))return;
    $connection->beforeSql=null;$rechecked=!$connection->inTransaction();vrr_stop($guest);
};
vp3_profile_visitor_replies_maintenance_v1($pdo,20,static function(array $mail)use(&$attempts):bool{$attempts++;return true;});$pdo->beforeSql=null;
vrr_check($rechecked&&$attempts===0&&vr_event($reply['message_id'])['notification_status']==='suppressed'&&vr_event($reply['message_id'])['sent_at_ms']===null,'stop after committed claim is rechecked before mail and suppresses the unsent answer');
vr_reset();$guest=vr_new(0);vr_subscribe($guest,'email');$attempts=0;
$pdo->beforeSql=static function(string $sql,PA3PDO $connection):void{
    if(!str_starts_with($sql,'SELECT t.* FROM profile_visitor_reply_tokens_v1 t WHERE t.id='))return;
    $connection->beforeSql=null;$connection->exec('UPDATE user_profiles SET profile_agent_enabled=0 WHERE user_id=1');
};
vp3_profile_visitor_replies_maintenance_v1($pdo,20,static function(array $mail)use(&$attempts):bool{$attempts++;return true;});$pdo->beforeSql=null;
vrr_check($attempts===0&&$pdo->query('SELECT status FROM profile_visitor_reply_tokens_v1')->fetchColumn()==='suppressed','Profile permission withdrawal after verification claim prevents the actual email attempt');

// Exact evidence remains private, and corrupted source rows cannot feed reports.
vr_reset();$case=vr_new();vr_subscribe($case);$reply=vr_reply($case);vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');$mid=$reply['message_id'];
$rows=vp3_profile_visitor_replies_owner_rows_v1($pdo,1);$foreign=vp3_profile_visitor_replies_owner_rows_v1($pdo,4);
vrr_check(count($rows['items'])===1&&$rows['items'][0]['available']&&!$foreign['items']&&!str_contains(json_encode($rows),'email_enc')&&!str_contains(json_encode($rows),'token'),'owner report exposes scoped evidence and no private destination or return credential');
$pdo->prepare('UPDATE profile_agent_messages SET message=? WHERE id=?')->execute(['Tampered historical reply',$mid]);
vrr_check(!vr_evidence($case,$mid)['available']&&vr_evidence($case,$mid)['notification_status']==='unknown','changed reply bytes invalidate copied delivery evidence');
$decorated=vp3_profile_visitor_replies_owner_messages_v1($pdo,1,$case['cid'],[['id'=>$mid,'sender_type'=>'owner'],['id'=>$case['visitor_message_id'],'sender_type'=>'visitor']]);
vrr_check(!$decorated[0]['reply_delivery']['available']&&!array_key_exists('reply_delivery',$decorated[1]),'decorator keeps unavailable owner evidence explicit and never annotates visitor text');
$pdo->failSql='SELECT * FROM profile_visitor_reply_events_v1';$preserved=vp3_profile_visitor_replies_owner_messages_v1($pdo,1,$case['cid'],[['id'=>$mid,'sender_type'=>'owner','message'=>'Canonical owner reply remains visible']]);$pdo->failSql='';
vrr_check($preserved[0]['message']==='Canonical owner reply remains visible'&&!$preserved[0]['reply_delivery']['available'],'optional receipt storage failure preserves canonical Chat with unknown evidence');

// Verification mail budgets apply before queueing, even across cookies/owners.
vr_reset();$GLOBALS['vrConfig']['profile_reply_verify_address_hourly_limit']=1;$one=vr_new(0,'b');vr_subscribe($one,'email','shared@example.test');$two=vr_new(0,'c');
vrr_reject(fn()=>vr_subscribe($two,'email','shared@example.test'),'address verification budget survives a new anonymous browser',429);
vrr_check(vrr_count('profile_visitor_reply_tokens_v1')===1&&vp3_profile_visitor_replies_subscription_v1($pdo,$two['cid'])===null,'rejected verification queues no ticket and no partial subscription');
vr_reset();$GLOBALS['vrConfig']['profile_reply_verify_browser_hourly_limit']=1;$one=vr_new(0,'b');vr_subscribe($one,'email','one@example.test');
vrr_reject(fn()=>vr_subscribe($one,'email','two@example.test'),'browser verification budget survives a new destination address',429);
vrr_check((int)vp3_profile_visitor_replies_subscription_v1($pdo,$one['cid'])['revision']===1&&vrr_count('profile_visitor_reply_operations_v1')===1,'rate rejection preserves prior consent and does not consume a successful-operation id');
vr_reset();$GLOBALS['vrConfig']['profile_reply_verify_owner_hourly_limit']=1;$one=vr_new(0,'b');vr_subscribe($one,'email','one@example.test');$two=vr_new(0,'c');
vrr_reject(fn()=>vr_subscribe($two,'email','two@example.test'),'owner verification budget survives rotated cookies and addresses',429);
vr_reset();$GLOBALS['vrConfig']['profile_reply_verify_site_hourly_limit']=1;$one=vr_new(0,'b');vr_subscribe($one,'email','one@example.test');
pa3_login(0);$_COOKIE=['sf_profile_visitor'=>str_repeat('c',64),'sf_profile_conversation'=>str_repeat('d',64)];
$otherCtx=vp3_profile_agent_public_context_v110($pdo,profile_by_username($pdo,'other-owner'),null);$other=vp3_profile_agent_public_start_v1($pdo,$otherCtx);$otherCid=(int)$other['conversation']['conversation_id'];
vrr_reject(fn()=>vp3_profile_visitor_replies_subscribe_v1($pdo,$otherCtx,$otherCid,['revision'=>0,'request_id'=>bin2hex(random_bytes(16)),'channel'=>'email','email'=>'two@example.test','share_email_with_owner'=>true,'email_owner_answer'=>true]),'site verification budget applies across distinct Profile owners',429);
vrr_check(vrr_count('profile_visitor_reply_tokens_v1')===1&&!$GLOBALS['vrMail'],'all budget checks are local and no read or opt-in sends mail');
$pdo->prepare('UPDATE profile_visitor_reply_tokens_v1 SET created_at_ms=?')->execute([vp3_profile_visitor_replies_now_v1()-3600001]);
$fresh=vp3_profile_visitor_replies_subscribe_v1($pdo,$otherCtx,$otherCid,['revision'=>0,'request_id'=>bin2hex(random_bytes(16)),'channel'=>'email','email'=>'two@example.test','share_email_with_owner'=>true,'email_owner_answer'=>true]);
vrr_check($fresh['status']==='pending_verification'&&vrr_count('profile_visitor_reply_tokens_v1')===2,'verification capacity resumes after its rolling hour without deleting evidence');
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
    vr_reset();$GLOBALS['vrConfig']['profile_reply_verify_site_hourly_limit']=1;$one=vr_new(0);$source=vp3_profile_visitor_replies_source_v1($pdo,1,$one['cid']);$cfg=$GLOBALS['pa3Config'];
    $snapshot=new PDO($cfg['dsn'],$cfg['user'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $snapshot->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$attempts=0;
    $admit=static function()use($snapshot,$source,$one,&$attempts):void{
        $attempts++;
        if($attempts===1){$snapshot->query('SELECT COUNT(*) FROM profile_visitor_reply_tokens_v1')->fetchColumn();vr_subscribe($one,'email','one@example.test');}
        vp3_profile_visitor_replies_verification_budget_v1($snapshot,$source,hash('sha256','two@example.test'),vp3_profile_visitor_replies_now_v1());
    };
    vrr_reject(fn()=>vp3_profile_visitor_replies_atomic_v1($snapshot,$admit),'native verification admission enforces the committed site budget despite its earlier snapshot',429);
    vrr_check($attempts>=1&&$attempts<=3&&!$snapshot->inTransaction()&&vrr_count('profile_visitor_reply_tokens_v1')===1&&vrr_count('profile_visitor_reply_operations_v1')===1,'native budget conflict cannot commit an extra ticket, partial consent, or operation');
}
foreach(['https://user@profile.example.test','https://user:password@profile.example.test','https://profile.example.test?redirect=elsewhere','http://profile.example.test'] as $base){$GLOBALS['vrConfig']['base_url']=$base;vrr_check(vp3_profile_visitor_replies_mail_config_v1()===null,'return email rejects credential-bearing or unsafe canonical base URL');}
$GLOBALS['vrConfig']['base_url']='https://profile.example.test/subfolder';$GLOBALS['pa3AppBase']='/subfolder';
$url=vp3_profile_visitor_replies_return_url_v1($pdo,['owner_user_id'=>1],str_repeat('a',64),true);
vrr_check(str_starts_with($url,'https://profile.example.test/subfolder/profile-reply-return.php?u=fixture-owner#')&&!str_contains($url,'subfolder/subfolder'),'configured subfolder return link is composed once with fragment-only bearer');
$GLOBALS['pa3AppBase']='';
vr_reset();$guest=vr_new(0);$GLOBALS['vrConfig']['send_profile_reply_email']=false;
vrr_check(!vp3_profile_visitor_replies_public_v1($pdo,vr_resume($guest),$guest['cid'])['channels']['email'],'unconfigured email transport is not offered');
vrr_reject(fn()=>vr_subscribe($guest,'email'),'unconfigured email cannot silently enqueue a false promise',503);

echo "Profile visitor reply backend: $checks checks passed\n";
