<?php
declare(strict_types=1);

// Real Profile authority, reply operations, notification carriers, SQL and CRM.
// Configuration/secret storage and the injected mail callback are local fixtures.
require_once __DIR__.'/profile-attention-pa4b.php';
require_once dirname(__DIR__,2).'/includes/browser-trust-v2080.php';
require_once dirname(__DIR__,2).'/includes/profile-visitor-replies-v1.php';

function site_config(string $key,mixed $fallback=null):mixed{return $GLOBALS['vrConfig'][$key]??$fallback;}
function ai_encrypt_secret(string $plain):string
{
    $key=hash('sha256','profile-visitor-replies-test-key',true);$iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
    if(!is_string($cipher))throw new RuntimeException('Fixture encryption unavailable.');return 'test-gcm:'.base64_encode($iv.$tag.$cipher);
}
function ai_decrypt_secret(string $encrypted):string
{
    if(!str_starts_with($encrypted,'test-gcm:'))return '';$raw=base64_decode(substr($encrypted,9),true);if(!is_string($raw)||strlen($raw)<29)return '';
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',hash('sha256','profile-visitor-replies-test-key',true),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));return is_string($plain)?$plain:'';
}
function vr_fixture_schema(PDO $pdo):void
{
    $auto=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INTEGER PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
    foreach([
        'browser_notification_preferences_v2080'=>"user_id INTEGER NOT NULL,notification_type VARCHAR(40) NOT NULL,enabled INTEGER NOT NULL,created_at DATETIME,updated_at DATETIME,PRIMARY KEY(user_id,notification_type)",
        'browser_notifications_v2080'=>"id $auto,user_id INTEGER NOT NULL,event_key VARCHAR(190) NOT NULL,notification_type VARCHAR(40) NOT NULL,source_id INTEGER,claim_id INTEGER,report_id INTEGER,title VARCHAR(190),body TEXT,target_url VARCHAR(500),is_read INTEGER DEFAULT 0,created_at DATETIME,read_at DATETIME,dismissed_at DATETIME,UNIQUE(user_id,event_key)",
        'crm_contacts'=>"id $auto,public_id VARCHAR(36) NOT NULL UNIQUE,owner_user_id INTEGER NOT NULL,vp3_user_id INTEGER,name VARCHAR(190),email VARCHAR(190),email_normalized VARCHAR(190),phone VARCHAR(60),company VARCHAR(190),source VARCHAR(60),status VARCHAR(40),lifecycle_stage VARCHAR(40),marketing_status VARCHAR(40),created_at DATETIME,updated_at DATETIME,UNIQUE(owner_user_id,email_normalized)",
        'crm_contact_emails'=>"id $auto,contact_id INTEGER NOT NULL,email VARCHAR(190),email_normalized VARCHAR(190),label VARCHAR(40),is_primary INTEGER,verified_at DATETIME,created_at DATETIME,updated_at DATETIME,UNIQUE(contact_id,email_normalized)",
        'crm_contact_events_v1'=>"id $auto,owner_user_id INTEGER,contact_id INTEGER,event_type VARCHAR(80),summary TEXT,source_kind VARCHAR(60),source_id VARCHAR(190),actor_type VARCHAR(30),actor_user_id INTEGER,occurred_at DATETIME,metadata_json TEXT",
    ] as $table=>$columns)$pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.' ('.$columns.')');
    vp3_profile_visitor_replies_install_v1($pdo);vp3_profile_visitor_replies_crm_install_v1($pdo);
}
function vr_reset():void
{
    $pdo=db();if($pdo->inTransaction())$pdo->rollBack();$pdo->beforeSql=null;$pdo->afterSql=null;$pdo->failSql='';
    foreach(['profile_visitor_reply_grants_v1','profile_visitor_reply_tokens_v1','profile_visitor_reply_events_v1','profile_visitor_reply_operations_v1','profile_visitor_reply_subscriptions_v1','profile_visitor_reply_crm_links_v1','crm_contact_events_v1','crm_contact_emails','crm_contacts','browser_notifications_v2080','browser_notification_preferences_v2080'] as $table)if(table_exists($table))$pdo->exec('DELETE FROM '.$table);
    pa4b_reset();vr_fixture_schema($pdo);
    $GLOBALS['vrConfig']=['send_profile_reply_email'=>true,'email'=>'fixture-sender@example.test','base_url'=>'https://profile.example.test'];$GLOBALS['vrMail']=[];
}
function vr_mail(array $mail):bool
{
    if(db()->inTransaction())throw new RuntimeException('Mail must be outside the database transaction.');$GLOBALS['vrMail'][]=$mail;return true;
}
function vr_context(int $visitor=2,string $browser='b',?string $crmBrowser=null):array
{
    pa3_login($visitor);$_COOKIE=['sf_profile_visitor'=>str_repeat($crmBrowser??$browser,64),'sf_profile_conversation'=>str_repeat($browser,64)];
    return vp3_profile_agent_public_context_v110(db(),profile_by_username(db(),'fixture-owner'),current_user());
}
function vr_new(int $visitor=2,string $browser='b',string $text='Please answer my Profile question.'):array
{
    $ctx=vr_context($visitor,$browser);$sent=vp3_profile_agent_public_message_service_v110(db(),$ctx,$text,0,['async'=>true,'chat_mode'=>'agent','client_request_id'=>bin2hex(random_bytes(16))]);
    $turn=vp3_profile_handoff_row_pa3(db(),(int)$sent['handoff']['turn_id']);
    return ['ctx'=>$ctx,'cid'=>(int)$sent['conversation_id'],'turn_id'=>(int)$turn['id'],'visitor'=>$visitor,'browser'=>$browser,'visitor_message_id'=>(int)$turn['visitor_message_id']];
}
function vr_resume(array $case,string $browser=''):array
{
    $ctx=vr_context($case['visitor'],$browser?:$case['browser']);return vp3_profile_visitor_replies_return_context_v1(db(),$ctx,$case['cid']);
}
function vr_subscribe(array $case,string $channel='account',string $email='guest@example.test',?array $input=null):array
{
    $ctx=vr_resume($case);$row=vp3_profile_visitor_replies_subscription_v1(db(),$case['cid']);
    $input??=['revision'=>(int)($row['revision']??0),'request_id'=>bin2hex(random_bytes(16)),'channel'=>$channel]+($channel==='email'?['email'=>$email,'share_email_with_owner'=>true,'email_owner_answer'=>true]:[]);
    return vp3_profile_visitor_replies_subscribe_v1(db(),$ctx,$case['cid'],$input);
}
function vr_reply(array $case,string $message='The owner has answered your exact question.'):array
{
    $pdo=db();pa3_login(1);$turn=vp3_profile_handoff_row_pa3($pdo,$case['turn_id']);
    return vp3_profile_handoff_owner_action_pa3($pdo,pa4b_owner(),['operation'=>'reply','turn_id'=>(int)$turn['id'],'revision'=>(int)$turn['version'],'conversation_id'=>$case['cid'],'chat_conversation_id'=>11,'chat_agent_id'=>7,'request_id'=>bin2hex(random_bytes(16)),'message'=>$message]);
}
function vr_event(int $id):array
{
    $q=db()->prepare('SELECT * FROM profile_visitor_reply_events_v1 WHERE reply_message_id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:throw new RuntimeException('Reply event missing.');
}
function vr_token(string $mailBody):string
{
    if(!preg_match('/profile-reply-return\.php\?u=fixture-owner#([a-f0-9]{64})\b/',$mailBody,$match))throw new RuntimeException('Fixture return URL missing.');return $match[1];
}
function vr_evidence(array $case,int $mid):array{return vp3_profile_visitor_replies_evidence_v1(db(),1,vr_event($mid));}

if(!defined('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY'))vr_reset();
