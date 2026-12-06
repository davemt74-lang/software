<?php
declare(strict_types=1);
if(session_status()!==PHP_SESSION_ACTIVE)session_start();
function vp3_profile_webmcp_transport_id_v130(string $v): string{return trim($v);}
require dirname(__DIR__).'/includes/profile-webmcp-rewards-v180.php';
function t(bool $v,string $m): void{if(!$v){fwrite(STDERR,"FAIL: {$m}\n");exit(1);}}
$c=vp3_profile_webmcp_rewards_tool_catalog_v180();
foreach(['vp3.rewards.transfer.contacts.list','vp3.rewards.transfer.prepare','vp3.rewards.transfer.confirm'] as $name)t(isset($c[$name]),$name.' exists');
t(($c['vp3.rewards.transfer.contacts.list']['annotations']['readOnlyHint']??false)===true,'recipient list read-only');
t(($c['vp3.rewards.transfer.prepare']['annotations']['consequentialHint']??true)===false,'transfer prepare non-consequential');
t(($c['vp3.rewards.transfer.confirm']['annotations']['consequentialHint']??false)===true,'transfer confirm consequential');
$schema=$c['vp3.rewards.transfer.prepare']['input_schema']??[];
t(in_array('reward_public_id',$schema['required']??[],true),'reward public ID required');
t(in_array('recipient_public_id',$schema['required']??[],true),'recipient public ID required');
t(!isset($schema['properties']['contact_id']),'raw contact ID must not be accepted');
t(!isset($schema['properties']['recipient_email']),'free-form recipient email must not be accepted');
$profile=['user_id'=>10,'username'=>'artist'];
$viewer=['id'=>20];
$original=vp3_profile_webmcp_reward_claim_context_v182($profile,$viewer,['webmcp_session_id'=>str_repeat('a',32)],str_repeat('b',64));
$personal=vp3_profile_webmcp_reward_transfer_context_v183($original,20);
t($personal['owner_user_id']===20 && $original['owner_user_id']===10,'new transfer ledger follows the viewer and preserves the legacy context');
t($personal['profile_username']==='artist' && $personal['session_hash']===$original['session_hash'],'the visited Profile and session remain bound');
t(!hash_equals($personal['secret'],$original['secret']),'visitor and Profile owner use distinct signing keys');
$pdo=new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE reward_issuances (id INTEGER PRIMARY KEY,public_id TEXT)');
$pdo->exec('CREATE TABLE reward_transfers (id INTEGER PRIMARY KEY,public_id TEXT,reward_issuance_id INTEGER,sent_by_user_id INTEGER,status TEXT,delivery_mode TEXT)');
$pdo->exec("INSERT INTO reward_issuances VALUES(1,'reward-1')");
$pdo->exec("INSERT INTO reward_transfers VALUES(3,'receipt-3',1,20,'sent','vp3_inbox')");
$action=['result_id'=>3,'result_type'=>'reward_transfer'];
$intent=['reward_public_id'=>'reward-1'];
$receipt=vp3_profile_webmcp_reward_transfer_replay_v183($pdo,20,$action,$intent);
t($receipt===['transfer_public_id'=>'receipt-3','delivery_mode'=>'vp3_inbox','status'=>'sent','reward_public_id'=>'reward-1','idempotent_replay'=>true],'repeat confirmation reads the original sender receipt without recipient details');
try{vp3_profile_webmcp_reward_transfer_replay_v183($pdo,10,$action,$intent);t(false,'receiver of replay must be the sender');}catch(RuntimeException){}
echo "PROFILE_WEBMCP_REWARDS_V183_PHP=PASS\n";
