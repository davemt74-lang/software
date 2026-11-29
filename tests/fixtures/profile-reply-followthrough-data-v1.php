<?php
declare(strict_types=1);

if(!defined('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY'))define('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY',true);
require_once __DIR__.'/profile-visitor-replies-v1.php';
require_once dirname(__DIR__,2).'/includes/profile-reply-followthrough-v1.php';

/** Real native admissions, consent, verification and worker outcomes; local mail callbacks only. */
function profile_reply_followthrough_fixture_v1(PDO $pdo,?array $period=null): array
{
    vr_fixture_schema($pdo);vp3_profile_reply_followthrough_install_v1($pdo);
    foreach(['profile_reply_followthrough_operations_v1','profile_reply_followthrough_v1','profile_visitor_reply_grants_v1','profile_visitor_reply_tokens_v1',
        'profile_visitor_reply_events_v1','profile_visitor_reply_operations_v1','profile_visitor_reply_subscriptions_v1','profile_visitor_reply_crm_links_v1'] as $table)$pdo->exec('DELETE FROM '.$table);
    $GLOBALS['vrConfig']=['send_profile_reply_email'=>true,'email'=>'fixture-sender@example.test','base_url'=>'https://profile.example.test'];
    $GLOBALS['vrMail']=[];$out=[];
    foreach(['failed'=>['4',0],'uncertain'=>['5',2],'sent'=>['6',0],'viewed'=>['7',0],'no_consent'=>['8',2],'obsolete'=>['9',0]] as $name=>[$browser,$visitor]){
        pa3_age();$case=vr_new($visitor,$browser,'Please review the exact '.$name.' Profile question.');
        if($name!=='no_consent'){
            vr_subscribe($case,'email',$name.'-review@example.test');
            vp3_profile_visitor_replies_maintenance_v1($pdo,100,'vr_mail');$mail=end($GLOBALS['vrMail']);
            vp3_profile_visitor_replies_redeem_v1($pdo,vr_context($visitor,$browser),vr_token($mail['body']));
        }
        $reply=vr_reply($case,'The saved owner answer for '.$name.' review.');$mid=(int)$reply['message_id'];
        if($name!=='no_consent'){
            vp3_profile_visitor_replies_maintenance_v1($pdo,100,static function(array $mail)use($name):bool{
                if(db()->inTransaction())throw new RuntimeException('Fixture mail callback must remain outside transactions.');
                $GLOBALS['vrMail'][]=$mail;
                if($name==='uncertain')throw new RuntimeException('Local simulated interrupted sending outcome.');
                return !in_array($name,['failed','obsolete'],true);
            });
        }
        $out[$name]=$case+['message_id'=>$mid,'reply_message_id'=>$mid];
        if($name==='viewed')vp3_profile_visitor_replies_viewed_v1($pdo,vr_resume($case),$case['cid'],[$mid]);
        $q=$pdo->prepare('SELECT contact_id FROM profile_visitor_reply_crm_links_v1 WHERE owner_user_id=1 AND conversation_id=?');$q->execute([$case['cid']]);
        $out[$name]['crm_contact_id']=(int)$q->fetchColumn();
    }
    profile_reply_followthrough_fixture_control_v1($pdo,$out,'rpf_new_visitor','obsolete');
    pa3_login(1);return $out;
}

function profile_reply_followthrough_fixture_control_v1(PDO $pdo,array $seed,string $action,string $case='failed'): array
{
    if(!isset($seed[$case])||!is_array($seed[$case]))throw new RuntimeException('Unknown reply review fixture case.');
    $row=$seed[$case];$cid=(int)$row['cid'];$mid=(int)$row['message_id'];
    switch($action){
        case 'rpf_viewed':vp3_profile_visitor_replies_viewed_v1($pdo,vr_resume($row),$cid,[$mid]);break;
        case 'rpf_new_visitor':
            pa3_age();$ctx=vr_resume($row);
            vp3_profile_agent_public_message_service_v110($pdo,$ctx,'I returned with a newer visitor response.',$cid,['async'=>true,'chat_mode'=>'agent','client_request_id'=>bin2hex(random_bytes(16))]);break;
        case 'rpf_new_owner':vr_reply($row,'A newer saved owner answer supersedes the earlier review.');break;
        case 'rpf_opt_out':
            $ctx=vr_resume($row);$sub=vp3_profile_visitor_replies_subscription_v1($pdo,$cid);
            if($sub)vp3_profile_visitor_replies_stop_v1($pdo,$ctx,$cid,['revision'=>(int)$sub['revision'],'request_id'=>bin2hex(random_bytes(16))]);break;
        case 'rpf_resolve':
            pa3_login(1);$turn=vp3_profile_handoff_row_pa3($pdo,(int)$row['turn_id']);
            vp3_profile_handoff_owner_action_pa3($pdo,pa4b_owner(),['operation'=>'resolve','turn_id'=>(int)$turn['id'],'revision'=>(int)$turn['version'],'conversation_id'=>$cid,'chat_conversation_id'=>11,'chat_agent_id'=>7,'request_id'=>bin2hex(random_bytes(16))]);break;
        case 'rpf_due':
            $pdo->prepare("UPDATE profile_reply_followthrough_v1 SET review_at_ms=? WHERE owner_user_id=1 AND reply_message_id=? AND state='later'")->execute([vp3_profile_reply_followthrough_now_v1()-1,$mid]);break;
        default:throw new RuntimeException('Unknown reply review fixture control.');
    }
    pa3_login(1);return ['public_conversation_id'=>$cid,'reply_message_id'=>$mid];
}
