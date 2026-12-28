<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-image-owner-notice-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-profile-v1.php';

$checks=0;
function image_handoff_check(bool $ok,string $label): void
{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
function image_handoff_denied(callable $work,string $label): void
{try{$work();}catch(VP3ProfileHandoffException|VP3ProfileAgentPublicException){image_handoff_check(true,$label);return;}throw new RuntimeException('Unexpected success: '.$label);}
function image_handoff_presence(string $tab='c'): void
{vp3_profile_handoff_presence_pa3(db(),pa3_owner(),['tab_id'=>str_repeat($tab,32),'chat_conversation_id'=>11,'chat_agent_id'=>7,'visible'=>true,'presence_sequence'=>1]);}
function image_handoff_list(): array
{return vp3_profile_handoff_owner_list_pa3(db(),pa3_owner(),['chat_conversation_id'=>11,'chat_agent_id'=>7])['turns'];}
function image_handoff_deliver(array $turn,string $tab='c'): array
{return vp3_profile_handoff_delivery_pa3(db(),pa3_owner(),['turn_id'=>(int)$turn['id'],'revision'=>(int)$turn['version'],'tab_id'=>str_repeat($tab,32),'chat_conversation_id'=>11,'chat_agent_id'=>7]);}
function image_handoff_shown(array $items): array
{return array_map(static fn(array $item):array=>array_intersect_key($item,array_flip(['request_id','source_hash','attention_id','wake_generation'])),$items);}
function image_handoff_ack_input(array $delivery,?array $items=null,string $tab='c'): array
{return ['turn_id'=>$delivery['turn']['turn_id'],'revision'=>$delivery['turn']['revision'],'delivery_id'=>$delivery['delivery_id'],'tab_id'=>str_repeat($tab,32),'chat_conversation_id'=>11,'chat_agent_id'=>7,'chat_message_id'=>$delivery['chat_message_id'],'image_uses'=>image_handoff_shown($items??$delivery['turn']['image_uses']['items'])];}
function image_handoff_row(array $f): array
{return vp3_profile_handoff_row_pa3(db(),(int)$f['row']['turn_id']);}
function image_handoff_coordination(int $cid): ?array
{return vp3_coordination_profile_conversation_v1(db(),['user'=>pa3_owner(),'agent_id'=>7,'conversation_id'=>11],$cid,new DateTimeImmutable('now',new DateTimeZone('UTC')));}
function image_handoff_age_visitors(): void
{db()->exec("UPDATE profile_agent_messages SET created_at='2001-01-01 00:00:00' WHERE sender_type='visitor'");}
function image_handoff_historical_complete(int $cid): array
{
    image_handoff_age_visitors();$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);$receipt=edit_admit($cid);
    // Seed a prior-day queued request before publication freezes its proof.
    // Never change a completed image or its immutable attention source hash.
    db()->prepare("UPDATE profile_image_edits_v1 SET created_at='2001-01-01 00:00:00' WHERE visitor_message_id=? AND state='queued'")->execute([(int)$receipt['visitor_message_id']]);
    $result=edit_dispatch($receipt);if(($result['reason']??'')!=='completed')throw new RuntimeException('Historical fixture failed to publish.');
    return ['receipt'=>$receipt,'row'=>edit_row($receipt)];
}

try{
    image_notice_setup_v1();$f=image_notice_complete_v1();$cid=(int)$f['row']['conversation_id'];$turn=image_handoff_row($f);image_handoff_presence();
    $cards=image_handoff_list();
    image_handoff_check(count($cards)===1&&$cards[0]['turn_id']===(int)$turn['id']&&count($cards[0]['image_uses']['items'])===1,'a completed Agent-mode image enters the existing native card without an owner question');
    image_handoff_check($cards[0]['responder']==='agent'&&$cards[0]['state']==='replied'&&pa3_count('profile_agent_owner_requests_v1')===0,'image discovery preserves responder choice and does not create an owner request');
    $coord=image_handoff_coordination($cid);
    image_handoff_check($coord!==null&&$coord['presentation_owner']==='profile_handoff_pa3','completed image reserves native presentation before delivery instead of a competing coordination notice');
    $delivery=image_handoff_deliver($turn);$item=$delivery['turn']['image_uses']['items'][0];$saved=image_notice_read_v1($f);
    image_handoff_check(!$item['delivery_needed']&&$item['presentation_needed']&&!$item['read']&&!$saved['read'],'persisting the native card leaves the image unread until visible acknowledgment');
    image_handoff_check($saved['presentation_needed']&&count(vp3_profile_image_owner_notice_pending_turns_v1($pdo,1))===1,'lost delivery response remains discoverable through pending completion attention');
    $marker=json_decode((string)$pdo->query('SELECT context_json FROM chat_messages WHERE id='.(int)$delivery['chat_message_id'])->fetchColumn(),true);
    // No Main Feed is configured in this fixture. Only the neutral card
    // identity and its closed delivery diagnostic may persist in Chat.
    image_handoff_check($marker===[
        'sources'=>[],
        'profile_handoff'=>['contract'=>'vp3.profile-handoff.v1','turn_id'=>(int)$turn['id'],'revision'=>(int)$turn['version'],'conversation_id'=>$cid],
        'profile_alert_v1'=>'feed_missing',
    ],'durable Chat message stores only the native card identity and missing-feed diagnostic');
    $again=image_handoff_deliver($turn);image_handoff_presence('d');$other=image_handoff_deliver($turn,'d');
    image_handoff_check($again['delivery_id']===$delivery['delivery_id']&&$other['chat_message_id']===$delivery['chat_message_id']&&pa3_count('chat_messages',"role='assistant'")===1,'retries and another owner tab reuse the single native conversation card');
    vp3_profile_handoff_presence_pa3($pdo,pa3_owner(),['tab_id'=>str_repeat('e',32),'chat_conversation_id'=>12,'chat_agent_id'=>8,'visible'=>true,'presence_sequence'=>1]);
    $otherChat=vp3_profile_handoff_delivery_pa3($pdo,pa3_owner(),['turn_id'=>(int)$turn['id'],'revision'=>(int)$turn['version'],'tab_id'=>str_repeat('e',32),'chat_conversation_id'=>12,'chat_agent_id'=>8]);
    image_handoff_check($otherChat['chat_message_id']!==$delivery['chat_message_id']&&pa3_count('chat_messages',"role='assistant'")===2,'a different private Chat has its own exact native card without duplicating either context');
    // Tab A may be visible while the newer deliveries in tab B or another
    // private Chat remain offscreen. Its exact shown receipt still applies.
    $ack=image_handoff_ack_input($delivery);
    foreach(['request_id'=>str_repeat('f',32),'source_hash'=>str_repeat('e',64),'attention_id'=>$item['attention_id']+1000,'wake_generation'=>$item['wake_generation']+1] as $key=>$value){$bad=$ack;$bad['image_uses'][0][$key]=$value;image_handoff_denied(fn()=>vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),$bad),'visible ACK rejects altered '.$key);}
    foreach(['chat_message_id'=>$ack['chat_message_id']+1000,'chat_conversation_id'=>12,'chat_agent_id'=>8,'revision'=>$ack['revision']+1,'delivery_id'=>str_repeat('a',32)] as $key=>$value){$bad=$ack;$bad[$key]=$value;image_handoff_denied(fn()=>vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),$bad),'visible ACK rejects mismatched native '.$key);}
    image_handoff_denied(fn()=>vp3_profile_handoff_ack_pa3($pdo,pa3_owner(4),$ack),'a foreign owner cannot consume the image notice');
    image_handoff_check(!image_notice_read_v1($f)['read'],'rejected acknowledgments do not consume pending image evidence');
    $before=$turn;$acked=vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),$ack);$fresh=image_handoff_row($f);$saved=image_notice_read_v1($f);
    image_handoff_check($saved['read']&&!$saved['presentation_needed']&&!$saved['delivery_needed']&&$pdo->query('SELECT status FROM agent_attention_items WHERE id='.$saved['attention_id'])->fetchColumn()==='seen','visible exact-image ACK marks only the presented completion read');
    image_handoff_check($before===$fresh&&$fresh['pickup_deadline_ms']===null&&vp3_profile_handoff_thread_pa3($pdo,1,$cid)['mode']==='agent','seeing an image neither claims the visitor nor starts a pickup deadline');
    $writes=0;$pdo->beforeSql=static function(string $sql)use(&$writes):void{if(preg_match('/^\s*(UPDATE|INSERT|DELETE|REPLACE)/i',$sql))$writes++;};
    vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),$ack);$pdo->beforeSql=null;
    image_handoff_check($writes===0,'retrying the same visible image ACK performs no extra write');
    vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),image_handoff_ack_input($other,null,'d'));
    $otherAck=array_replace(image_handoff_ack_input($otherChat,null,'e'),['chat_conversation_id'=>12,'chat_agent_id'=>8]);vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),$otherAck);
    image_handoff_check(image_notice_read_v1($f)['read']&&pa3_count('notifications',"type='profile_image_completed'")===1,'all exact visible Chat copies acknowledge the same completion without a second owner notification');
    $coord=image_handoff_coordination($cid);
    image_handoff_check($coord!==null&&$coord['presentation_owner']==='profile_handoff_pa3'&&$coord['legacy_delivered'],'seen image retains native ownership and saved delivery instead of becoming a generic report');
    image_handoff_check(count(image_handoff_list()[0]['image_uses']['items'])===1,'read completion remains available in the saved conversation history');
    $reply=['operation'=>'reply','turn_id'=>(int)$fresh['id'],'revision'=>(int)$fresh['version'],'conversation_id'=>$cid,'chat_conversation_id'=>11,'chat_agent_id'=>7,'request_id'=>str_repeat('9',32),'message'=>'Thanks for using my reference images.'];
    $replyResult=vp3_profile_handoff_owner_action_pa3($pdo,pa3_owner(),$reply);$retry=vp3_profile_handoff_owner_action_pa3($pdo,pa3_owner(),$reply);
    image_handoff_check($retry['duplicate']&&pa3_count('profile_agent_messages',"sender_type='owner'")===1&&$replyResult['turn']['image_uses']['items'][0]['source_hash']===$item['source_hash'],'owner replies through the existing reviewed action once and keeps the render receipt');
    image_handoff_check(image_notice_read_v1($f)['result_message_id']===(int)$f['row']['result_message_id']&&image_notice_read_v1($f)['result']['available'],'owner follow-up cannot overwrite historical result authority');

    image_notice_setup_v1();$f=image_notice_complete_v1();$cid=(int)$f['row']['conversation_id'];$old=image_handoff_row($f);image_handoff_presence();$oldDelivery=image_handoff_deliver($old);
    image_handoff_age_visitors();$newReceipt=vp3_profile_agent_public_message_service_v110($pdo,pa3_context(),'A later live visitor question',$cid,['async'=>true,'chat_mode'=>'live','client_request_id'=>bin2hex(random_bytes(16))]);$latest=vp3_profile_handoff_row_pa3($pdo,(int)$newReceipt['handoff']['turn_id']);$cards=image_handoff_list();
    image_handoff_check(count($cards)===1&&$cards[0]['turn_id']===(int)$latest['id']&&$cards[0]['image_uses']['items'][0]['turn_id']===(int)$old['id'],'an older image projects on the latest conversation card without reviving its old turn');
    image_handoff_denied(fn()=>image_handoff_deliver($old),'old completed turn cannot acquire a new native image delivery');
    image_handoff_denied(fn()=>vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),image_handoff_ack_input($oldDelivery)),'a stale-turn image ACK cannot consume current conversation attention');
    $currentDelivery=image_handoff_deliver($latest);
    vp3_profile_handoff_presence_pa3($pdo,pa3_owner(),['tab_id'=>str_repeat('c',32),'chat_conversation_id'=>11,'chat_agent_id'=>7,'visible'=>true,'presence_sequence'=>2,'availability'=>'away']);
    image_handoff_check($latest['state']==='awaiting_delivery'&&!vp3_profile_handoff_reachable_pa3($pdo,1),'Away blocks live visitor pickup while private Chat stays visible');
    vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),image_handoff_ack_input($currentDelivery));
    image_handoff_check(image_notice_read_v1($f)['read']&&vp3_profile_handoff_row_pa3($pdo,(int)$latest['id'])['state']===$latest['state'],'the latest exact turn can show the historical result without settling its newer visitor question');

    image_notice_setup_v1();edit_settings(['daily_limit'=>100,'visitor_daily_limit'=>20]);$renders=[];$cid=0;
    for($i=0;$i<23;$i++){
        $renders[]=image_handoff_historical_complete($cid);$cid=(int)$renders[$i]['row']['conversation_id'];
    }
    image_handoff_presence();$turn=image_handoff_row($renders[22]);$delivery=image_handoff_deliver($turn);$items=$delivery['turn']['image_uses']['items'];
    image_handoff_check(count($items)===20&&$delivery['turn']['image_uses']['truncated']&&!in_array((int)$renders[0]['row']['result_message_id'],array_column($delivery['turn']['history'],'id'),true)&&array_column($items,'request_id')===array_column(array_column(array_slice($renders,0,20),'row'),'request_id'),'more than twenty pending renders return the oldest exact batch independent of bounded message history');
    $firstAck=image_handoff_ack_input($delivery,array_slice($items,0,1));vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),$firstAck);
    image_handoff_check(image_notice_read_v1($renders[0])['read']&&!image_notice_read_v1($renders[1])['read'],'visible ACK consumes only the displayed image group, not its below-fold siblings');
    $second=image_handoff_deliver($turn);$secondItems=$second['turn']['image_uses']['items'];
    image_handoff_check($secondItems[0]['request_id']===$renders[1]['row']['request_id']&&$secondItems[19]['request_id']===$renders[20]['row']['request_id']&&$second['chat_message_id']===$delivery['chat_message_id'],'next pending image batch reuses the same native card and advances past the shown record');
    vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),$firstAck);
    image_handoff_check(!image_notice_read_v1($renders[20])['read'],'a delayed ACK for the old batch cannot consume newly projected images');
    vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),image_handoff_ack_input($second));$last=image_handoff_deliver($turn);$pending=array_values(array_filter($last['turn']['image_uses']['items'],static fn(array $item):bool=>$item['presentation_needed']));
    image_handoff_check(array_column($pending,'request_id')===[$renders[21]['row']['request_id'],$renders[22]['row']['request_id']],'all remaining older renders stay discoverable after the first twenty are seen');
    vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),image_handoff_ack_input($last,$pending));
    image_handoff_check(count(vp3_profile_image_owner_notice_pending_turns_v1($pdo,1))===0&&pa3_count('chat_messages',"role='assistant'")===1,'all batches settle without extra generic or native Chat messages');

    image_notice_setup_v1();edit_settings(['daily_limit'=>100,'visitor_daily_limit'=>20]);$oldImages=[];
    for($i=0;$i<12;$i++){image_handoff_age_visitors();$oldImages[]=image_notice_complete_v1();}
    image_handoff_presence();foreach($oldImages as $oldImage)image_handoff_deliver(image_handoff_row($oldImage));
    for($i=0;$i<24;$i++){image_handoff_age_visitors();pa3_admit('New visitor question '.$i);}
    $list=image_handoff_list();$firstTen=array_column(array_slice($list,0,10),'conversation_id');
    image_handoff_check($firstTen===array_map(static fn(array $f):int=>(int)$f['row']['conversation_id'],array_slice($oldImages,0,10)),'unseen saved image cards remain discoverable ahead of more than twenty newer conversations');
    foreach(array_slice($oldImages,0,10) as $oldImage){$d=image_handoff_deliver(image_handoff_row($oldImage));vp3_profile_handoff_ack_pa3($pdo,pa3_owner(),image_handoff_ack_input($d));}
    $list=image_handoff_list();
    image_handoff_check(array_column(array_slice($list,0,2),'conversation_id')===[(int)$oldImages[10]['row']['conversation_id'],(int)$oldImages[11]['row']['conversation_id']],'successive polls advance to older image conversation eleven and twelve after visible acknowledgment');
    image_handoff_check(pa3_count('profile_agent_handoff_turns_pa3',"state='awaiting_delivery'")===24,'image delivery and ACK do not consume the newer visitor pickup requests');
    echo 'PROFILE_IMAGE_OWNER_HANDOFF_V1=PASS ('.$checks.' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
}finally{image_notice_cleanup_v1();}
