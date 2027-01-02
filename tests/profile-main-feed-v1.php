<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/profile-visitor-speech-pa4a.php';
require_once dirname(__DIR__).'/includes/profile-main-feed-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-engagement-status-v1.php';
function pmf_diagnostics():array{return vp3_initiative_engagement_cards_v1(db(),ps_owner(),7,11);}

$checks=0;
function pmf_check(bool $ok,string $message): void
{
    global $checks;
    if(!$ok)throw new RuntimeException('FAIL '.$message);
    $checks++;
}
function pmf_cards(): array
{
    return db()->query("SELECT id,message,context_json,conversation_id FROM chat_messages WHERE role='assistant' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
}
function pmf_source(int $id): ?array{return vp3_profile_main_feed_source_v1(db(),1,7,11,$id);}
function pmf_presence(bool $open,int $sequence,string $availability='available'): void
{
    vp3_profile_handoff_presence_pa3(db(),ps_owner(),ps_scope(['visible'=>$open,'presence_sequence'=>$sequence,'availability'=>$availability]));
}

ps_reset();
$p=db();
$p->exec('CREATE TABLE agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER NOT NULL UNIQUE)');
$p->exec('INSERT INTO agent_main_feeds_v1 VALUES (1,11)');
$p->exec('ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER NOT NULL DEFAULT 0');

foreach([false,true] as $open){
    ps_reset();
    if(!$open)$p->exec('DELETE FROM profile_agent_handoff_presence_pa3');
    $ctx=ps_context(2);
    $page=ps_page($ctx);
    $reloaded=ps_page($ctx);
    $message=ps_message('Can I schedule a tour?','auto',$ctx);
    $turn=vp3_profile_handoff_row_pa3($p,(int)$message['item']['turn_id']);
    $cards=pmf_cards();
    pmf_check(count($cards)===2&&array_unique(array_map('intval',array_column($cards,'conversation_id')))===[11],'One arrival, one visitor message, only in the private Main Feed');
    [$arrivalId,$chatId]=array_map('intval',array_column($cards,'id'));
    foreach($cards as $card){
        $marker=json_decode($card['context_json'],true,16,JSON_THROW_ON_ERROR);
        pmf_check(($marker['profile_alert_v1']??null)==='queue_unavailable','Missing queue tables are diagnosed on the private card');
    }
    $timezone=date_default_timezone_get();
    $sqlite=$p->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    try{
        date_default_timezone_set('America/Phoenix');
        $p->exec($sqlite?'PRAGMA query_only=ON':'START TRANSACTION READ ONLY');
        $diagnostic=pmf_diagnostics();
        $at=$p->query('SELECT created_at FROM chat_messages WHERE id='.$arrivalId)->fetchColumn();
        pmf_check(array_column($diagnostic,'kind')===['conversation','announcement']
            &&$diagnostic[1]===['specialist'=>'profile','display'=>'saved_marker','kind'=>'announcement',
                'message_id'=>$arrivalId,'at'=>str_replace(' ','T',$at).'+00:00']
            &&$diagnostic[0]['message_id']===$chatId&&!preg_match('/Visitor A|schedule a tour|item_id|token|credential/',json_encode($diagnostic)),
            'Diagnostic cards preserve the exact UTC marker, including before any specialist review, without visitor content');
        pmf_check(!vp3_initiative_engagement_cards_v1($p,ps_owner(),8,11)
            &&!vp3_initiative_engagement_cards_v1($p,['id'=>4],7,11),'No Profile diagnostics across owner or agent boundaries');
    }finally{$p->exec($sqlite?'PRAGMA query_only=OFF':'ROLLBACK');date_default_timezone_set($timezone);}
    pmf_check((int)$page['chat_message_id']===$arrivalId&&(int)$reloaded['chat_message_id']===$arrivalId,'Reloading a profile reuses the saved arrival');
    pmf_check(!str_contains(json_encode($cards),'schedule a tour')&&!str_contains(json_encode($cards),'Visitor A'),'Chat markers contain neither raw visitor text nor names');
    pmf_check($turn['state']===($open?'awaiting_delivery':'agent_ready')&&$turn['acknowledged_at_ms']===null&&$turn['pickup_deadline_ms']===null,'Posting never claims attention or starts a pickup timer');
    pmf_check(pmf_source($arrivalId)['kind']==='arrival'&&pmf_source($chatId)['card']['visitor_message']==='Can I schedule a tour?','Current sources restore the correct arrival and chat text');
    pmf_check(pa3_count('profile_speech_attempts_pa4a')===0&&!$GLOBALS['psProviderCalls'],'No speech provider or automatic playback on publication');
    if(!$open)pmf_presence(true,2);
    $list=vp3_profile_handoff_owner_list_pa3($p,ps_owner(),ps_scope());
    pmf_check(array_column($list['turns'],'visitor_message')===['Can I schedule a tour?'],'The owner can reopen the original visitor conversation');
    $arrival=ps_delivery($page);
    $card=ps_native_card($message['item'],false);
    pmf_check((int)$arrival['chat_message_id']===$arrivalId&&(int)$card['chat_message_id']===$chatId,'Real tab binds to original server message IDs');
    $repeat=ps_native_card($message['item'],false);
    pmf_check($repeat['delivery_id']===$card['delivery_id']&&count(pmf_cards())===2,'Repeat polls do not duplicate cards');
    pmf_check(pmf_source($chatId)['card']['visitor_label']==='Visitor A','A disclosed visitor may be named');
    $p->exec('UPDATE user_profiles SET share_visit_identity=0 WHERE user_id=2');
    pmf_check(pmf_source($arrivalId)['source']['label']==='A visitor'&&pmf_source($chatId)['card']['visitor_label']==='A visitor','Revoking identity disclosure removes the visitor name immediately');
    pmf_check(ps_native_card($message['item'],false)['turn']['visitor_label']==='Visitor','Live Chat also honors revoked visitor identity');
    pmf_presence(true,3,'dnd');
    pmf_check(!vp3_profile_handoff_reachable_pa3($p,1)&&pmf_source($arrivalId)['kind']==='arrival'
        &&pmf_source($chatId)['kind']==='message','Do Not Disturb pauses live pickup without withdrawing authorized alert sources');
    pmf_check(pmf_diagnostics()===$diagnostic,'Do Not Disturb cannot remove authorized saved receipts from DDD');
    pmf_presence(true,4);
    pmf_check(!vp3_profile_main_feed_source_v1($p,1,8,12,$chatId)&&!vp3_profile_main_feed_source_v1($p,4,9,13,$chatId),'Wrong agent and foreign owner cannot resolve a marker');
    $p->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=11');
    pmf_check(!pmf_diagnostics(),'A shared Chat cannot display private diagnostic cards');
    pmf_check(pmf_source($arrivalId)===null&&pmf_source($chatId)===null,'Sharing the original destination invalidates queued alerts');
    $p->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=11');
    $p->exec('UPDATE agent_main_feeds_v1 SET conversation_id=12 WHERE owner_user_id=1');
    pmf_check(!pmf_source($chatId),'Changing the selected destination invalidates queued alerts');
    $p->exec('UPDATE agent_main_feeds_v1 SET conversation_id=11 WHERE owner_user_id=1');
    $p->exec('INSERT INTO user_blocks(blocker_user_id,blocked_user_id) VALUES(1,2)');
    pmf_check(!pmf_source($arrivalId)&&!pmf_source($chatId),'A block suppresses both sources');
    pmf_check(!pmf_diagnostics(),'A current block withholds both visitor receipts from DDD');
    $p->exec('DELETE FROM user_blocks');
    $p->exec("UPDATE profile_agent_messages SET message='Edited after admission' WHERE sender_type='visitor'");
    pmf_check(array_column(pmf_diagnostics(),'kind')===['announcement'],'Tampering hides the affected visitor receipt only');
    pmf_check(!pmf_source($chatId),'Tampering with accepted visitor text invalidates the card source');
}

ps_reset();
$agentOnly=ps_message('What are your hours?','agent',ps_context(2));
$items=ps_state()['items'];
$cards=pmf_cards();
pmf_check(count($cards)===1&&pmf_source((int)$cards[0]['id'])['card']['visitor_message']==='What are your hours?','Explicit Agent chat produces a single readable message');
pmf_check(array_column(pmf_diagnostics(),'kind')===['conversation'],'Agent-only visitor messages are conversations, not arrivals');
pmf_check(!array_filter(array_column($items,'automatic_delivery_allowed'))&&pa3_count('profile_agent_handoff_deliveries_pa3')===0,'Agent-only chat does not ring the owner or duplicate the first message as an arrival');
pmf_check((int)ps_delivery($agentOnly['item'])['chat_message_id']===(int)$cards[0]['id']&&count(pmf_cards())===1,'Manual review reuses the Agent-only message');

ps_reset();
$ctx=ps_context(2);
$first=ps_message('Hi there','auto',$ctx);
pa3_age();
$second=ps_message('My next question','agent',$ctx,(int)$first['item']['public_conversation_id']);
$cards=pmf_cards();
pmf_check(count($cards)===2&&pmf_source((int)$cards[1]['id'])['card']['visitor_message']==='My next question','Switching modes preserves the correct message source');
pmf_check((int)ps_native_card($second['item'],false)['chat_message_id']===(int)$cards[1]['id']&&count(pmf_cards())===2,'A follow-up stays on one card after the visitor switches to Agent mode');

ps_reset();
$p->beginTransaction();
$settings=vp3_profile_response_settings_v1($p,1,true);
vp3_profile_response_settings_save_v1($p,1,'user_responses',(int)$settings['revision']);
$p->commit();
$p->exec('DELETE FROM profile_agent_handoff_presence_pa3');
$requested=ps_message('May I speak to the owner?','agent',ps_context(2));
$cards=pmf_cards();
pmf_check(count($cards)===1&&pmf_source((int)$cards[0]['id'])['turn']['state']==='owner_requested','Owner response mode posts a handoff even with no open Chat');
pmf_presence(true,2);
pmf_check((int)ps_native_card($requested['item'],false)['chat_message_id']===(int)$cards[0]['id'],'Owner request binds to the visible handoff card');

foreach(['audio','video'] as $mode){
    ps_reset();
    $ctx=ps_context(2);
    $call=pa3c_offer('visitor',$ctx,$mode);
    $cards=pmf_cards();$id=(int)$cards[0]['id'];
    pmf_check(count($cards)===1&&pmf_source($id)['call']['mode']===$mode,'Incoming '.$mode.' call posts before any client poll');
    pmf_check(array_column(pmf_diagnostics(),'kind')===['call'],'Call receipts reuse the exact protected Chat destination');
    pmf_check(pmf_source($id)['card']['visitor_label']==='Visitor A','Call identifies current disclosed visitor');
    $p->exec('UPDATE user_profiles SET share_visit_identity=0 WHERE user_id=2');
    pmf_check(pmf_source($id)['card']['visitor_label']==='A visitor','Call identity disclosure is rechecked before push');
    pa3c_owner_input($call,'accept');
    pmf_check(count(pmf_cards())===1&&pa3_count('profile_call_deliveries_pa3c')===1&&!$GLOBALS['pa3cProviderCalls'],'Rendering reuses the existing card and never opens a media room');
    $p->exec('DELETE FROM profile_agent_handoff_presence_pa3');
    pmf_check(pmf_source($id)['kind']==='call','Closing Chat after the offer preserves the call alert');
    $current=vp3_saved_main_feed_v1($p,1);
    pmf_check(str_contains(vp3_profile_main_feed_caption_v1($p,1,$current,$id,true),'Incoming profile '.$mode.' call'),
        'A queued visitor call still resolves when Chat closes');
    pmf_presence(true,2);
    vp3_profile_call_owner_action_pa3c($p,ps_owner(),pa3c_owner_input($call,'accept'));
    pmf_presence(true,3,'dnd');
    pmf_check(vp3_profile_main_feed_caption_v1($p,1,$current,$id,true)===null,'A call already answered cannot ring again after switching availability');
    $p->exec('UPDATE user_profiles SET profile_agent_enabled=0 WHERE user_id=1');
    pmf_check(!pmf_diagnostics(),'Profile revocation hides prior call receipts from DDD');
    pmf_check(!pmf_source($id),'Disabling the profile revokes the queued call');
}
ps_reset();
pa3c_offer('owner',ps_context(2));
pmf_check(count(pmf_cards())===0,'Owner-initiated call never creates an incoming alert');

ps_reset();
$p->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=11');
ps_page(ps_context(2));ps_message('Private request','auto',ps_context(2));
pmf_check(count(pmf_cards())===0,'A shared destination receives no private cards or fallback rerouting');

ps_reset();
$p->beginTransaction();
$page=ps_page(ps_context(2));
pmf_check((int)$page['chat_message_id']>0,'Card and arrival bind atomically');
$p->rollBack();
pmf_check(!pmf_cards()&&pa3_count('profile_speech_items_pa4a')===0,'Rolling back the event leaves no orphaned card');

foreach(['feed_missing','feed_changed'] as $issue){
    ps_reset();
    $p->exec('DELETE FROM agent_main_feeds_v1');
    $page=ps_page(ps_context(2));
    pmf_check(!pmf_cards(),'No saved feed means no automatic destination');
    if($issue==='feed_changed')$p->exec('INSERT INTO agent_main_feeds_v1 VALUES(1,12)');
    $manual=ps_delivery($page);
    $cards=pmf_cards();
    $marker=json_decode($cards[0]['context_json'],true,16,JSON_THROW_ON_ERROR);
    pmf_check(count($cards)===1&&(int)$cards[0]['conversation_id']===11
        &&(int)$cards[0]['id']===(int)$manual['chat_message_id']&&($marker['profile_alert_v1']??null)===$issue,
        'A visible visitor card explains its skipped alert without rerouting to another agent: '.$issue);
}

echo "PROFILE_MAIN_FEED_V1=PASS ($checks checks)\n";
