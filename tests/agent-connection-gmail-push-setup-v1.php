<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/agent-connection-gmail-push-v1.php';
$pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$admin=true;$participant=null;$saved=[];$checks=0;
$callback='https://vp3.example.test/app/connection-oauth.php';
function agent_connections_callback_v1():string{return $GLOBALS['callback'];}
function user_has_role(string $role):bool{return $GLOBALS['admin']&&$role==='admin';}
function vp3_participant_scope_v1():?array{return $GLOBALS['participant'];}
function setting(string $key,mixed $default=''):mixed{return $GLOBALS['saved'][$key]??$default;}
function save_setting(string $key,string $value):void{$GLOBALS['saved'][$key]=$value;}
function verifyPush(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    ++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;
}
function refusePush(array $input):bool{
    try{vp3_gmail_push_admin_v1($GLOBALS['pdo'],$input,false);}
    catch(DomainException){return true;}
    return false;
}
$data=['topic'=>'projects/vp3-demo/topics/mail','subscription'=>'projects/vp3-demo/subscriptions/inbox',
    'service_account'=>'mail@vp3-demo.iam.gserviceaccount.com'];
foreach([...array_keys($data),'audience'] as $field)putenv('VP3_GMAIL_PUSH_'.strtoupper($field));
verifyPush(refusePush($data)&&!$saved,'upgrade required before setup');
$pdo->exec('CREATE TABLE vp3_gmail_watches_v1(owner_user_id,watch_key,renew_at,expires_at,last_signal_at,watch_error);
    CREATE TABLE agent_connection_gmail_inbox_receipts_v1(phone_arrival_agent_id);
    CREATE TABLE agent_connection_gmail_inbox_v1(scan_failure,last_scan_attempt_at,last_scan_trigger)');
$admin=false;verifyPush(refusePush($data),'unauthorized changes rejected');$admin=true;
$participant=['id'=>7];verifyPush(refusePush($data),'participant context rejected');$participant=null;
foreach([['subscription','projects/elsewhere/subscriptions/inbox'],['subscription','projects/vp3-demo/subscriptions/'],
    ['service_account','user@example.test'],['topic','invalid'],['topic',['topic']]] as [$field,$bad]){
    verifyPush(refusePush([$field=>$bad]+$data)&&!$saved,'invalid '.$field.' cannot change settings');
}
vp3_gmail_push_admin_v1($pdo,$data+['audience'=>'https://other.example.test/','private_key'=>'never save this'],false);
$expected=$data+['audience'=>'https://vp3.example.test/app/api/gmail-push-v1.php'];
verifyPush(vp3_gmail_push_config_v1()==$expected,'endpoint derived from validated callback including installation subpath');
verifyPush(!str_contains(json_encode($saved),'never save this'),'unrelated fields and keys are discarded');
$callback='https://changed.example.test/connection-oauth.php';
verifyPush(vp3_gmail_push_config_v1()===null,'changed origin fails closed');
$config=['connections'=>['gmail'=>['push'=>['topic'=>$data['topic']]]]];
verifyPush(vp3_gmail_push_config_v1()===null && refusePush($data),'partial server configuration never mixes with saved data');
$config['connections']['gmail']['push']=$expected;
verifyPush(vp3_gmail_push_config_v1()==$expected,'server configuration wins');
$config=[];vp3_gmail_push_admin_v1($pdo,[],true);
verifyPush(vp3_gmail_push_config_v1()===null,'turning off local watch restores scheduled-only mode');
echo 'GMAIL_PUSH_SETUP=PASS ('.$checks.' checks)'.PHP_EOL;
