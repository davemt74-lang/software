<?php
declare(strict_types=1);
require __DIR__.'/agent-initiative-voice-v1.php';
require_once dirname(__DIR__).'/includes/agent-page-engagement-v1.php';
$pageChecks=0;
function page_check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException($label);$GLOBALS['pageChecks']++;echo 'PASS '.$label.PHP_EOL;}
function page_scope(): array{return vp3_initiative_in_scope_v1(['id'=>1,'is_active'=>1],17,
    static fn()=>vp3_agent_page_scope_v1(db(),['id'=>1,'is_active'=>1],17));}
function page_presence(array $patch=[]): void{
    $scope=page_scope();$marker=['owner_user_id'=>1,'agent_id'=>17,'conversation_id'=>170,'policy_revision'=>$scope['policy']['revision']];
    $details=array_replace(['visible'=>true,'focused'=>true,'conversation_id'=>170,'page_busy'=>false,
        'activity_tab'=>str_repeat('a',32),'member_page'=>$marker],$patch);
    db()->prepare("UPDATE agent_activity_state SET surface='agent_page',context_key='agent_page:170',activity_state='idle',last_heartbeat_at=NOW(),details_json=? WHERE user_id=1")
        ->execute([json_encode($details,JSON_THROW_ON_ERROR)]);
}
function page_quiet(): bool{return vp3_initiative_in_scope_v1(['id'=>1,'is_active'=>1],17,
    static fn()=>vp3_initiative_owner_present_v1(db(),['id'=>1,'is_active'=>1],170,true));}
checkin_reset();$scope=page_scope();$changes=(int)db()->query('SELECT total_changes()')->fetchColumn();$calls=count($GLOBALS['scopeInference']);
$state=vp3_agent_page_state_v1(db(),$scope);
page_check($state['enabled']&&$state['conversation_id']===170&&$state['agent_id']===17
    &&(int)db()->query('SELECT total_changes()')->fetchColumn()===$changes&&count($GLOBALS['scopeInference'])===$calls,
    'page bootstrap reads the existing opted-in destination without new Chat, inference, activity or read-receipt writes');
page_presence();page_check(page_quiet(),'a current exact member-page heartbeat admits canonical selective delivery');
foreach([['visible'=>false],['focused'=>false],['page_busy'=>true],['member_page'=>[]],['member_page'=>['owner_user_id'=>2]],
    ['member_page'=>['owner_user_id'=>1,'agent_id'=>18,'conversation_id'=>170,'policy_revision'=>$scope['policy']['revision']]]] as $patch){
    page_presence($patch);page_check(!page_quiet(),'hidden busy foreign or malformed page presence cannot admit delivery: '.array_key_first($patch));
}
page_presence();db()->exec("UPDATE agent_activity_state SET last_heartbeat_at='2000-01-01' WHERE user_id=1");
page_check(!page_quiet(),'a stale member page does not keep the Agent available');
checkin_reset();$prepared=checkin_execute(null,false);page_presence();
$delivered=vp3_initiative_in_scope_v1(['id'=>1,'is_active'=>1],17,static fn()=>vp3_initiative_deliver_pending_v1(db(),['id'=>1,'is_active'=>1],17));
page_check($delivered&&checkin_result($prepared['run'])['initiative_delivery']==='delivered',
    'the native pending-delivery path commits its verified result while the owner is on a member page');
$scope=page_scope();$updates=vp3_agent_page_updates_v1(db(),$scope,0);
page_check(count($updates)===1&&$updates[0]['run_id']===$prepared['run']&&str_contains($updates[0]['url'],'conversation_id=170'),
    'the member-page card comes from the real execution receipt and exact saved Chat message');
$message=$updates[0]['message_id'];
page_check(vp3_agent_page_updates_v1(db(),$scope,$message)===[],'an exact cursor prevents replaying the delivered update');
db()->exec("INSERT INTO chat_messages(conversation_id,role,message,context_json) VALUES(170,'assistant','Routine email digest','{\"source\":\"gmail_inbox_update\"}')");
page_check(vp3_agent_page_updates_v1(db(),$scope,$message)===[],'routine Gmail digests never become cross-page spoken engagement');
db()->prepare("UPDATE chat_messages SET created_at='2000-01-01' WHERE id=?")->execute([$message]);
page_check(vp3_agent_page_updates_v1(db(),$scope,0)===[],'opening a page cannot announce an expired historical post');
$policy=$scope['policy'];scope_command(['id'=>1,'is_active'=>1],17,170,'off');
page_check(page_scope()['conversation_id']===0&&!page_quiet(),'turning Initiative off invalidates member-page presence and destination');
$voice=voice_seed();page_presence();$voice['live_post']=true;$voice['member_page']=true;
if(!column_exists('team_user_presence','auto_greet_enabled'))db()->exec('ALTER TABLE team_user_presence ADD COLUMN auto_greet_enabled INTEGER DEFAULT 0');
db()->exec('UPDATE team_user_presence SET auto_greet_enabled=1 WHERE user_id=1');
$claim=vp3_initiative_in_scope_v1(['id'=>1,'is_active'=>1],17,static fn()=>voice_call('voice_claim',$voice));
page_check($claim['claim']['message_id']===$voice['message_id'],'the exact native voice receipt can be claimed on the member page');
$other=$voice;$other['request_id']='22222222-2222-4222-8222-222222222222';
voice_reject(fn()=>vp3_initiative_in_scope_v1(['id'=>1,'is_active'=>1],17,static fn()=>voice_call('voice_claim',$other)),409,
    'another page cannot replay the same native announcement');
$finish=$voice+['token'=>$claim['claim']['token'],'outcome'=>'spoken'];
page_check(vp3_initiative_in_scope_v1(['id'=>1,'is_active'=>1],17,static fn()=>voice_call('voice_finish',$finish))['status']==='spoken',
    'a member page completes its native voice receipt without opening a microphone or adding a Chat turn');
echo 'Member page engagement: '.$pageChecks.' checks passed.'.PHP_EOL;
