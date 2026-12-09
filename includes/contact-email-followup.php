<?php
declare(strict_types=1);

require_once __DIR__.'/companion-contact-card.php';
require_once __DIR__.'/agent-email-composer-v1.php';
require_once __DIR__.'/agent-connection-gmail-inbox-v1.php';
require_once __DIR__.'/phone-trip-pickup-replies-v1.php';
require_once __DIR__.'/phone-tracking-v1.php';
require_once __DIR__.'/user-agent-system-v236.php';

function vp3_contact_followup_source(PDO $db,int $owner,int $contact,?int $scan): array
{
    $q=$db->prepare("SELECT id,name,email FROM crm_contacts WHERE owner_user_id=? AND id=? AND status<>'archived'");
    $q->execute([$owner,$contact]);
    if(!$person=$q->fetch(PDO::FETCH_ASSOC))throw new DomainException('Contact unavailable.',404);
    $q=$db->prepare('SELECT s.id,s.created_epoch,a.email,v.name AS event FROM vp3_contact_cards s
        LEFT JOIN vp3_card_scan_emails a ON a.scan_id=s.id LEFT JOIN vp3_event_card_scans e ON e.scan_id=s.id
        LEFT JOIN vp3_card_events v ON v.id=e.event_id AND v.owner_id=s.owner_id
        WHERE s.owner_id=? AND s.contact_id=?'.($scan!==null?' AND s.id=?':'').' ORDER BY s.id DESC LIMIT 1');
    $q->execute($scan===null?[$owner,$contact]:[$owner,$contact,$scan]);
    $meeting=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if($scan && !$meeting)throw new DomainException('Meeting unavailable.',404);
    $notes=[];
    if($meeting){
        $q=$db->prepare('SELECT note FROM vp3_contact_meeting_notes WHERE owner_id=? AND contact_id=? AND scan_id=? ORDER BY id');
        $q->execute([$owner,$contact,$meeting['id']]);$notes=$q->fetchAll(PDO::FETCH_COLUMN);
    }
    return ['person'=>$person,'meeting'=>$meeting,'scan'=>(int)($meeting['id']??0),'notes'=>$notes,
        'recipient'=>($meeting['email']??'')!==''?$meeting['email']:(string)$person['email']];
}

function vp3_contact_followup_link(PDO $db,int $owner,int $contact,int $scan): ?array
{
    $q=$db->prepare('SELECT * FROM vp3_contact_followup_drafts WHERE owner_id=? AND contact_id=? AND scan_key=?');
    $q->execute([$owner,$contact,$scan]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_contact_followup_create(PDO $db,array $user,int $contact,int $scan,string $kind,string $key): array
{
    if(!in_array($kind,['introduction','followup'],true))throw new DomainException('Choose an email type.',422);
    $owner=(int)$user['id'];
    return section12_owner_transaction($db,$owner,function()use($db,$user,$owner,$contact,$scan,$kind,$key){
        $source=vp3_contact_followup_source($db,$owner,$contact,$scan);
        if($existing=vp3_contact_followup_link($db,$owner,$contact,$scan))return $existing;
        $chat=vp3_phone_main_chat_v1($db,$owner,'Contact email');
        $principal=vp3_agent_chat_principal_v380($user,null);
        $event=$source['meeting']['event']??'';
        $at=$event?' at '.$event:'';
        $sender=trim((string)($user['display_name']??$user['username']??''));
        $intro=$kind==='introduction';
        $subject=$intro?'An introduction'.($sender?' from '.$sender:''):'Following up'.($event?' after '.$event:'');
        $body='Hi '.$source['person']['name'].",\n\n".($intro?($sender?'My name is '.$sender.'. ':'').'I wanted to introduce myself and open a conversation.':
            ($scan?'It was good meeting you'.$at.'. ':'').'I wanted to follow up and stay in touch.')."\n\nBest,".($sender?"\n".$sender:'');
        $draft=agent_email_composer_create_v1($db,$user,$principal,$chat,['request_id'=>bin2hex(random_bytes(16)),
            'to'=>$source['recipient'],'subject'=>mb_substr($subject,0,200),'body'=>$body],$key);
        $db->prepare('INSERT INTO vp3_contact_followup_drafts(owner_id,contact_id,scan_key,draft_id,conversation_id,kind) VALUES(?,?,?,?,?,?)')
            ->execute([$owner,$contact,$scan,$draft['id'],$chat,$kind]);
        return vp3_contact_followup_link($db,$owner,$contact,$scan);
    });
}

function vp3_contact_followup_priority(PDO $db,array $user,string $email): array
{
    $owner=(int)$user['id'];
    $connection=table_exists('agent_connections_v1')?agent_connections_find_v1($db,$owner,'gmail'):null;
    $policy=$connection && table_exists('agent_connection_gmail_inbox_v1')?agent_connection_gmail_inbox_bound_policy_v1(agent_connection_gmail_inbox_policy_v1($db,$owner),$connection):null;
    $added=in_array(strtolower($email),array_map('strtolower',$policy['rules']['senders']??[]),true);
    return ['listed'=>$added,'active'=>(bool)($policy['enabled']??false),'available'=>$email!=='' && agent_connection_gmail_inbox_authority_v1($user,$connection),
        'connection'=>$connection,'policy'=>$policy,'binding'=>$connection?hash('sha256',$connection['authorization_key']):''];
}

function vp3_contact_followup_set_priority(PDO $db,array $user,int $contact,array $input): void
{
    $source=vp3_contact_followup_source($db,(int)$user['id'],$contact,0);
    $email=(string)$source['person']['email'];
    $model=vp3_contact_followup_priority($db,$user,$email);
    if(!$model['available'] || ($input['address']??null)!==$email || !hash_equals($model['binding'],(string)($input['binding']??'')))throw new DomainException('The contact address or Gmail connection changed. Refresh to review it.',409);
    $add=($input['action']??'')==='priority_add';
    if($model['listed']===$add)return;
    $rules=$model['policy']['rules']??[];
    $senders=array_values(array_filter($rules['senders']??[],static fn($s)=>strcasecmp($email,$s)!==0));
    if($add)$senders[]=$email;
    $form=['action'=>'save','connection_id'=>$model['connection']['id'],'connection_revision'=>$model['binding'],'inbox_revision'=>$model['policy']['revision']??'',
        'priority_senders'=>implode("\n",$senders),'priority_domains'=>implode("\n",$rules['domains']??[]),'priority_subjects'=>implode("\n",$rules['subjects']??[])];
    if($model['active'])$form['enabled']='1';
    foreach(['github_actions'=>'ignore_github_actions','triage_enabled'=>'triage_enabled','content_analysis'=>'content_analysis'] as $rule=>$field)if(!empty($rules[$rule]))$form[$field]='1';
    agent_connection_gmail_inbox_save_v1($db,$user,$form);
}

function vp3_contact_followup_draft(PDO $db,array $user,array $link,array $input,string $key,?callable $http=null): array
{
    $owner=(int)$user['id'];$chat=(int)$link['conversation_id'];
    vp3_contact_followup_source($db,$owner,(int)$link['contact_id'],(int)$link['scan_key']);
    vp3_trip_pickup_private_chat_v1($db,$owner,$chat,false);
    $principal=vp3_agent_chat_principal_v380($user,null);
    $draft=agent_connection_email_chat_action_v1($db,$user,$principal,$chat,['draft_id'=>$link['draft_id']]+$input,$key,$http);
    if($draft['status']==='sent'){
        $q=$db->prepare("SELECT sent_at FROM agent_connection_sends_v1 WHERE owner_user_id=? AND operation_key=? AND status='sent' AND provider_message_id=?");
        $q->execute([$owner,agent_connection_email_chat_operation_key_v1($link['draft_id']),$draft['message_id']]);
        $draft['sent_at']=(int)$q->fetchColumn();
    }
    return $draft;
}
