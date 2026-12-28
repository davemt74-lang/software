<?php
declare(strict_types=1);

// Drive one mixed live scan and a subsequent priority-only scan through the worker commit.
$prioritySettings['content_analysis']='1';
$prioritySettings['inbox_revision']=$reviewRow()['revision'];
agent_connection_gmail_inbox_save_v1($pdo,$owner,$prioritySettings,$http);
$commitArrivals=static function(array $messages,int $chat=11) use ($pdo,$reviewRow,$owner): array {
    $claim=bin2hex(random_bytes(16));
    $pdo->prepare('UPDATE agent_connection_gmail_inbox_v1 SET claim_key=?,next_check_at=? WHERE owner_user_id=1')
        ->execute([$claim,gmdate('Y-m-d H:i:s',time()+90)]);
    $before=(int)$pdo->query('SELECT MAX(id) FROM chat_messages')->fetchColumn();
    agent_connection_gmail_inbox_finish_v1($pdo,$reviewRow()+['_scan_trigger'=>'scheduled'],$claim,['status'=>'checked','messages'=>$messages]);
    inbox_check($reviewRow()['claim_key']===null && $reviewRow()['last_status']==='checked','the worker commits a live arrival scan');
    $q=$pdo->prepare("SELECT * FROM chat_messages WHERE conversation_id=? AND id>? ORDER BY id");
    $q->execute([$chat,$before]);
    return agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,0,$chat,$q->fetchAll());
};
$ordinary=$mailMeta('ordinary-needs-action','billing@other.test','Action required: Please pay the invoice');
$ordinary['important']=true;
$ordinary['labels'][]='IMPORTANT';
$watched=$mailMeta('watched-chat-test','vip@example.test','Dispatch date');
$watched['preview']='The dispatch date has moved to Friday.';
$messages=['ordinary-needs-action'=>$ordinary,'watched-chat-test'=>$watched];
$byType=[];
foreach ($commitArrivals($messages) as $post) {
    $view=json_decode($post['context_json'],true)['gmail_inbox_review_v1']??[];
    $byType[!empty($view['priority_item'])?'priority':'ordinary']=[$post,$view];
}
inbox_check(count($byType)===2 && ($byType['ordinary'][1]['routine_digest']??false)===true
    && array_column($byType['ordinary'][1]['review']['items'],'subject')===[$ordinary['subject']]
    && ($byType['priority'][1]['review']['items'][0]['summary']??null)===$watched['preview'],
    'an important untagged request posts silently and the watched email gets its own exact summary');
inbox_check($monitor()['scheduled_scan']['summary']==='1 routine · 1 priority · 2 Chat posts · Routine update posted',
    'mixed mail counts one quiet post and one priority post from the same scan');
$bindingForPost=static function(array $post)use($pdo):array{
    $raw=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=?');
    $raw->execute([$post['id']]);
    return json_decode($raw->fetchColumn(),true,32,JSON_THROW_ON_ERROR)['gmail_scan_v8'];
};
$routineBinding=$bindingForPost($byType['ordinary'][0]);
$priorityBinding=$bindingForPost($byType['priority'][0]);
inbox_check($routineBinding['count']===2&&$priorityBinding['count']===2
    &&$routineBinding['id']===$priorityBinding['id']&&!$routineBinding['notify']&&$priorityBinding['notify'],
    'One alert identity covers priority and digest cards from a committed scan');
inbox_check($commitArrivals($messages)===[],'replaying the live scan creates no additional Chat post');
$priorityOnly=$mailMeta('priority-only-marker','vip@example.test','Second dispatch');
$posts=$commitArrivals(['priority-only-marker'=>$priorityOnly]);
$nextBinding=$bindingForPost($posts[0]);
inbox_check($nextBinding['notify']&&$nextBinding['count']===1&&$nextBinding['id']!==$priorityBinding['id'],
    'A second live scan has an independent identity and count');
$inbox=agent_connection_gmail_inbox_bound_scope_v1($pdo,$owner);
$latest=agent_connection_gmail_inbox_update_latest_v1($pdo,$inbox);
inbox_check(count($posts)===1 && $latest['message_id']===(int)$posts[0]['id']
    && $latest['report_ref']===json_decode($posts[0]['context_json'],true)['gmail_inbox_review_v1']['report_ref'],
    'a priority-only scan publishes the exact Chat marker consumed by the browser');
require_once dirname(__DIR__,2).'/includes/agent-initiative-followthrough-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-initiative-voice-v1.php';
$voiceContext=['scope'=>['user'=>$owner,'agent_id'=>0,'conversation_id'=>11],'policy'=>[]];
$claimNotice=static fn(int $id):array=>vp3_initiative_voice_notice_record_v1($pdo,$voiceContext,$id,$id,true);
$voice=$claimNotice((int)$posts[0]['id']);
inbox_check($voice['text']==='A high-priority Gmail message needs your attention.' && $voice['reply']===null,
    'the verified priority notice can speak without reading private email content aloud');
try {
    $claimNotice((int)$byType['ordinary'][0]['id']);
    throw new LogicException('Routine digest accepted a voice claim');
} catch (Vp3InitiativeVoiceRefusalV1 $error) {
    inbox_check($error->reason==='post_unverified','routine Gmail never qualifies for a voice claim');
}


$pdo->exec("ALTER TABLE chat_conversations ADD COLUMN is_shared TINYINT DEFAULT 0");
$pdo->exec("UPDATE chat_conversations SET updated_at='2090-01-01' WHERE id IN (12,13,21)");
$pdo->exec("UPDATE chat_conversations SET is_shared=1 WHERE id=13");
$pdo->exec("CREATE TABLE IF NOT EXISTS agent_activity_state (user_id INT PRIMARY KEY,surface VARCHAR(20),details_json TEXT)");
$pdo->prepare("INSERT INTO agent_activity_state (user_id,surface,details_json) VALUES (1,'chat',?)")
    ->execute([json_encode(['chat_focused'=>true,'visible'=>true,'activity_observed_at'=>(int)(microtime(true)*1000),'conversation_id'=>12])]);
$pdo->exec("UPDATE chat_conversations SET updated_at='2092-01-01' WHERE id=11");
$next = $mailMeta('new-main-chat','news@other.test','New in the main Chat');
$more = $mailMeta('second-in-scan','other@other.test','Second in the same scan');
$beforeDigestNotices=count($notices());
$group = $commitArrivals(['new-main-chat'=>$next,'second-in-scan'=>$more],11);
$digestNotices=$notices();
$lastDigestNotice=end($digestNotices);
inbox_check(count($digestNotices)===$beforeDigestNotices+1
    &&str_ends_with($lastDigestNotice['target_url'],'&message_id='.$group[0]['id'])
    &&!str_contains($lastDigestNotice['body'],'news@other.test'),
    'a grouped live digest makes one owner alert linked to its exact Main Feed post without mailbox details');
$list = json_decode($group[0]['context_json'] ?? '{}',true)['gmail_inbox_review_v1'] ?? [];
inbox_check(count($group)===1 && array_column($list['review']['items'] ?? [],'subject')===[$next['subject'],$more['subject']]
    && agent_connection_gmail_inbox_item_v1($pdo,$owner,$list['review']['items'][1]['item_ref'])['message_id']===$more['message_id'],
    'the scheduled worker groups both messages in Main Feed while a different Chat is focused');

require_once dirname(__DIR__,2).'/includes/agent-connection-gmail-link-source-v1.php';
$priorityRef = $byType['priority'][1]['review']['items'][0]['item_ref'];
$prioritySource = vp3_gmail_chat_link_source_v1($pdo,$owner,0,11,(int)$byType['priority'][0]['id'],$priorityRef);
$ordinaryRef = $list['review']['items'][1]['item_ref'];
$listSource = vp3_gmail_chat_link_source_v1($pdo,$owner,0,11,(int)$group[0]['id'],$ordinaryRef);
inbox_check($prioritySource['item_ref']===$priorityRef && $listSource['item_ref']===$ordinaryRef,
    'the exact priority post and second list entry resolve the original email for the inline reader');

$pdo->exec("CREATE TABLE user_agents (id INT PRIMARY KEY, owner_user_id INT, agent_key VARCHAR(32), display_name VARCHAR(32),
    agent_role VARCHAR(20), engine_key VARCHAR(32), instructions TEXT, is_default INT, is_profile_agent INT, is_active INT,
    voice_enabled INT, created_at DATETIME, updated_at DATETIME)");
$pdo->exec("INSERT INTO user_agents (id,owner_user_id,display_name,agent_role,is_default,is_profile_agent,is_active)
    VALUES (70,1,'Personal','personal',1,0,1),(71,1,'Public','profile',0,1,1)");
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,updated_at) VALUES
    (56,1,70,'2020-01-01'),(57,1,71,'2099-01-01')");
// If the established conversation becomes shared, bootstrap a new private destination.
$pdo->exec("UPDATE chat_conversations SET is_shared=1 WHERE id IN (11,12)");
$pdo->exec("UPDATE agent_activity_state SET details_json='{}' WHERE user_id=1");
vp3_main_feed_install_v1($pdo);
$named = $mailMeta('default-private-agent','news@other.test','New mail for the personal agent');
$commitArrivals(['default-private-agent'=>$named],56);
$latestNamed = agent_connection_gmail_inbox_update_latest_v1($pdo,agent_connection_gmail_inbox_bound_scope_v1($pdo,$owner));
inbox_check($latestNamed['agent_id']===70 && $latestNamed['conversation_id']===56,
    'a named default agent receives mail in its own private conversation despite newer system and profile conversations');

$pdo->exec("UPDATE agent_connection_gmail_inbox_v1 SET history_id='900', history_page_token=NULL,
    pending_event_id='',pending_fingerprint='',pending_offset=0,last_status='checked' WHERE owner_user_id=1");
$ref = agent_connection_gmail_inbox_manual_ref_v1($reviewRow());
$countMessages = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
$beforeManual = $countMessages();
$manualReads = 0;
$manualHttp = static function(string $method,string $url) use ($pdo,$owner,$ref,$history,$priorityArrived,&$manualReads): array {
    $path = (string)parse_url($url,PHP_URL_PATH);
    if (str_ends_with($path,'/history')) {
        ++$manualReads;
        if ($manualReads === 1) {
            inbox_check(agent_connection_gmail_inbox_check_now_v1($pdo,$owner,$ref)==='inbox_check_changed',
                'a simultaneous second click cannot acquire the running manual scan');
        }
        return $history([inbox_event('901',['manual-mail-1','manual-mail-2'])],'901');
    }
    $id = basename($path);
    if (str_contains($path,'/messages/') && in_array($id,['manual-mail-1','manual-mail-2'],true)) {
        return ['status'=>200,'json'=>inbox_message($id,(int)$priorityArrived,'routine@other.test','Manual check '.$id)];
    }
    return ['status'=>404,'json'=>[]];
};
$manualResult = agent_connection_gmail_inbox_check_now_v1($pdo,$owner,$ref,$manualHttp);
inbox_check($manualResult === 'inbox_check_posted_2','Check Gmail now runs before the scheduled time and reports two arrivals: '.$manualResult);
inbox_check(agent_connection_gmail_inbox_check_now_v1($pdo,$owner,$ref,$manualHttp)==='inbox_check_changed'
    && $manualReads===1 && $countMessages()===$beforeManual+1,'an identical form submitted twice posts exactly one grouped update');
$scope = agent_connection_gmail_inbox_bound_scope_v1($pdo,$owner);
$exactMessage = (int)$pdo->query('SELECT MAX(id) FROM chat_messages WHERE conversation_id=56')->fetchColumn();
$latestUrl = agent_connection_gmail_inbox_latest_post_url_v1($pdo,$scope);
inbox_check($latestUrl==='/chat.php?agent=70&conversation_id=56&message_id='.$exactMessage,
    'Connections links to the exact saved update for this named agent and conversation');
$manualPosts=$pdo->query('SELECT * FROM chat_messages WHERE id='.$exactMessage)->fetchAll();
$manualCard=agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,70,56,$manualPosts);
$manualView=json_decode($manualCard[0]['context_json'],true)['gmail_inbox_review_v1']['review'];
inbox_check(array_column($manualView['items'],'subject')===['Manual check manual-mail-1','Manual check manual-mail-2'],
    'following the stored message binding resolves both original emails');
$emptyHttp = static fn()=> $history([],'901');
inbox_check(agent_connection_gmail_inbox_check_now_v1($pdo,$owner,agent_connection_gmail_inbox_manual_ref_v1($reviewRow()),$emptyHttp)
    ==='inbox_check_empty' && $countMessages()===$beforeManual+1 && agent_connection_gmail_inbox_latest_post_url_v1($pdo,$scope)===$latestUrl,
    'a fresh check without arrivals preserves the existing post and exact link');
$pdo->exec("UPDATE agent_connection_gmail_inbox_v1 SET last_status='retrying' WHERE owner_user_id=1");
inbox_check(agent_connection_gmail_inbox_check_now_v1($pdo,$owner,agent_connection_gmail_inbox_manual_ref_v1($reviewRow()),$manualHttp)
    ==='inbox_check_retry' && $manualReads===1,'a manual request respects the active provider retry window');

$pdo->exec("INSERT INTO user_agents (id,owner_user_id,display_name,agent_role,is_default,is_profile_agent,is_active)
    VALUES (72,1,'Other default','personal',1,0,1)");
$pdo->exec("UPDATE user_agents SET is_default=0 WHERE id=70");
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,updated_at) VALUES (58,1,72,'2099-01-01')");
$focus = static function(int $conversation,int $ageMs=0) use($pdo): void {
    $pdo->prepare("UPDATE agent_activity_state SET details_json=? WHERE user_id=1")->execute([json_encode([
        'chat_focused'=>true,'visible'=>true,'activity_observed_at'=>(int)(microtime(true)*1000)-$ageMs,
        'conversation_id'=>$conversation],JSON_THROW_ON_ERROR)]);
};
foreach ([[13,0],[21,0],[57,0],[56,120000]] as [$ineligible,$age]) {
    $focus($ineligible,$age);
    inbox_check(agent_connection_gmail_inbox_arrival_destination_v1($pdo,$scope)['conversation_id']===56,
        'shared, foreign, profile and stale activity cannot redirect inbox delivery: '.$ineligible);
}
$pdo->exec("UPDATE chat_conversations SET is_shared=0 WHERE id=12");
$focus(12);
inbox_check(agent_connection_gmail_inbox_arrival_destination_v1($pdo,$scope)===['agent_id'=>70,'conversation_id'=>56],
    'the saved Main Feed remains the destination after changing the default agent or focused Chat');
try {
    vp3_main_feed_guard_v1($pdo,1,56);
    throw new LogicException('Main Feed accepted deletion');
} catch (RuntimeException $error) {
    inbox_check($error->getCode()===409,'Main Feed is protected after changing default agents');
}
vp3_main_feed_guard_v1($pdo,1,58);
$closedFixture=in_array('--emit-closed-chat',$argv,true);
$focus($closedFixture ? 0 : 56,$closedFixture ? 3600000 : 0);
$pdo->exec("UPDATE agent_connection_gmail_inbox_v1 SET last_status='checked' WHERE owner_user_id=1");
$scheduledHttp = static function(string $method,string $url) use($history,$priorityArrived): array {
    $path = (string)parse_url($url,PHP_URL_PATH);
    if (str_ends_with($path,'/history')) return $history([inbox_event('902',['scheduled-arrival'])],'902');
    if (str_ends_with($path,'/messages/scheduled-arrival')) {
        return ['status'=>200,'json'=>inbox_message('scheduled-arrival',(int)$priorityArrived,'news@other.test','Scheduled arrival for the open Chat')];
    }
    return ['status'=>404,'json'=>[]];
};
$beforeScheduled=$countMessages();
$due();
agent_connection_gmail_inbox_sweep_v1($pdo,1,$scheduledHttp);
$latest=agent_connection_gmail_inbox_update_latest_v1($pdo,$scope);
inbox_check($latest['agent_id']===70 && $latest['conversation_id']===56 && $countMessages()===$beforeScheduled+1,
    'the scheduled worker creates exactly one post in Main Feed 56');
$readPost=$pdo->prepare('SELECT * FROM chat_messages WHERE id=? AND conversation_id=56');
$readPost->execute([$latest['message_id']]);
$projected=agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,70,56,$readPost->fetchAll());
$marker=json_decode($projected[0]['context_json'],true)['gmail_inbox_review_v1'];
inbox_check(array_column($marker['review']['items'],'subject')===['Scheduled arrival for the open Chat'],
    'the stored Chat 56 update opens the scheduled email');
$workerResult = $monitor()['scheduled_scan'];
inbox_check($workerResult['summary']==='1 routine · 0 priority · 1 Chat post' && $workerResult['trigger']==='scheduled',
    'a worker result identifies the exact posted routine batch');
if ($closedFixture) {
    require_once dirname(__DIR__,2).'/includes/agent-reminders-v1.php';
    $pdo->exec('ALTER TABLE chat_messages MODIFY created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    reminder_schema_v1($pdo);
    $alarm=new DateTimeImmutable('2026-12-11T15:00:00Z');
    $schedule=['title'=>'Check the greenhouse','timezone'=>'America/Phoenix','start_local'=>'2026-12-11T08:00','delivery'=>'chat'];
    reminder_execute_v1($pdo,1,'cloud:56','closed-check','Check the greenhouse',['operation'=>'create','schedule'=>$schedule],[],56,$alarm->modify('-1 hour'));
    inbox_check(reminder_tick_v1($pdo,null,$alarm->modify('-1 minute'))===0 && reminder_tick_v1($pdo,null,$alarm)===1
        && reminder_tick_v1($pdo,null,$alarm)===0,'a due reminder survives a closed browser and two worker passes');
    $savedReminder=$pdo->query('SELECT * FROM chat_messages WHERE conversation_id=56 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    inbox_check((int)$savedReminder['id']>(int)$projected[0]['id'] && str_contains($savedReminder['message'],'Check the greenhouse'),
        'both saved messages have distinct ids in the bound feed before the first open-Chat fallback');
    echo 'CLOSED_CHAT='.json_encode([$projected[0],$savedReminder],JSON_THROW_ON_ERROR)."\n";
    ++$beforeScheduled;
}
$due();
$overdue = agent_connection_gmail_inbox_overdue_ref_v1($reviewRow(),agent_connection_gmail_inbox_sync_row_v1($pdo,$reviewRow()));
agent_connection_gmail_inbox_check_overdue_v1($pdo,$owner,$overdue,static fn():array=>$history([],"902"));
$afterOpen = $monitor();
inbox_check($afterOpen['scan_result']['trigger']==='open_chat' && $afterOpen['scan_result']['summary']==='0 routine · 0 priority · No new Chat post'
    && $afterOpen['scheduled_scan']===$workerResult && $afterOpen['latest_arrivals']['total']===1,
    'an empty open-Chat fallback preserves the previous scheduled result and last nonempty arrival separately');
$due();
agent_connection_gmail_inbox_sweep_v1($pdo,1,$scheduledHttp);
inbox_check($countMessages()===$beforeScheduled+1 && agent_connection_gmail_inbox_update_latest_v1($pdo,$scope)===$latest,
    'the next scheduled pass with the same provider event keeps the exact post without a duplicate');
if (in_array('--emit-scheduled-chat', $argv, true)) {
    echo 'SCHEDULED_CHAT='.json_encode(['message'=>$projected[0],'updates'=>agent_connection_gmail_inbox_update_state_v1($pdo,$scope)['inbox_updates']],JSON_THROW_ON_ERROR)."\n";
}

foreach ([['903',13],['904',0]] as [$event,$focusedChat]) {
    $focus($focusedChat);
    $mailId = 'later-mail-'.$event;
    $nextHttp = static function(string $method,string $url) use($history,$priorityArrived,$event,$mailId): array {
        $path = parse_url($url,PHP_URL_PATH);
        if (str_ends_with($path,'/history')) return $history([inbox_event($event,[$mailId])],$event);
        if (str_ends_with($path,'/messages/'.$mailId)) {
            return ['status'=>200,'json'=>inbox_message($mailId,(int)$priorityArrived,'news@other.test','Later arrival '.$event)];
        }
        return ['status'=>404,'json'=>[]];
    };
    $before = $countMessages();
    $due();
    agent_connection_gmail_inbox_sweep_v1($pdo,1,$nextHttp);
    $binding = agent_connection_gmail_inbox_update_latest_v1($pdo,$scope);
    inbox_check($binding['conversation_id']===56 && $binding['message_id']>$latest['message_id'] && $countMessages()===$before+1,
        'new scheduled mail stays in Chat 56 '.($focusedChat ? 'while a shared Chat is focused' : 'with no focused Chat'));
    $due();
    agent_connection_gmail_inbox_sweep_v1($pdo,1,$nextHttp);
    inbox_check($countMessages()===$before+1 && agent_connection_gmail_inbox_update_latest_v1($pdo,$scope)===$binding,
        'replaying scheduled event '.$event.' preserves its exact message');
    $latest = $binding;
}

$due();
agent_connection_gmail_inbox_sweep_v1($pdo,1,static fn():array=>$history([],'904'));
// The webhook and timer contend for the same checkpoint. A watch receipt is ahead of that checkpoint.
$pushSettings=['topic'=>'projects/vp3-test/topics/vp3-gmail','subscription'=>'projects/vp3-test/subscriptions/gmail-inbox',
    'service_account'=>'push@vp3-test.iam.gserviceaccount.com','audience'=>'https://vp3.example.test/api/gmail-push-v1.php'];
foreach ($pushSettings as $k=>$v) putenv('VP3_GMAIL_PUSH_'.strtoupper($k).'='.$v);
inbox_check(vp3_gmail_push_config_v1()==$pushSettings,'Gmail watch configuration is accepted');
require __DIR__.'/gmail-push-auth-v1.php';
$watchCalls=0;
$pushReads=[];
$pushHttp=static function(string $method,string $url,array $headers,?array $body) use (&$watchCalls,&$pushReads,$history,$priorityArrived,$pushSettings): array {
    $path=parse_url($url,PHP_URL_PATH);
    if ($path && str_ends_with($path,'/watch') && $body===['topicName'=>$pushSettings['topic'],'labelIds'=>['INBOX'],'labelFilterBehavior'=>'INCLUDE']) {
        $watchCalls++;
        return ['status'=>200,'json'=>['historyId'=>'9999','expiration'=>(string)((time()+604800)*1000)]];
    }
    if (str_ends_with($path,'/history')) {
        parse_str(parse_url($url,PHP_URL_QUERY),$params); $pushReads[]=$params['startHistoryId'];
        return $history($params['startHistoryId']==='904' ? [inbox_event('905',['push-mail'])] : [],'905');
    }
    if (str_ends_with($path,'/messages/push-mail')) return ['status'=>200,'json'=>inbox_message('push-mail',(int)$priorityArrived,'arrival@example.test','New delivery')];
    return ['status'=>404,'json'=>[]];
};
$envelope=['subscription'=>$pushSettings['subscription'],'message'=>['data'=>base64_encode(json_encode(['emailAddress'=>$mailbox,'historyId'=>905]))]];
$before=$countMessages();
inbox_check($reviewRow()['next_check_at']>gmdate('Y-m-d H:i:s') && vp3_gmail_push_receive_v1($pdo,$envelope,$pushSettings,$pushHttp)===204
    && $watchCalls===1 && $pushReads===['904'] && $countMessages()===$before+1 && $reviewRow()['history_id']==='905',
    'Google wakes the closed-Chat worker before the timer and reads from the last committed cursor');
inbox_check($monitor()['scan_result']['trigger']==='google_push' && $monitor()['scheduled_scan']['summary']==='0 routine · 0 priority · No new Chat post',
    'a Google-triggered scan cannot impersonate the timer');
inbox_check(vp3_gmail_push_receive_v1($pdo,$envelope,$pushSettings,$pushHttp)===204 && $pushReads===['904'],
    'Google redelivery is acknowledged without another provider scan');
$due();
agent_connection_gmail_inbox_sweep_v1($pdo,1,$pushHttp);
inbox_check($countMessages()===$before+1 && $pushReads===['904','905'] && $watchCalls===1,
    'the backup scan adds no duplicate and watch registration is reused');
$actual=agent_connection_gmail_inbox_latest_arrivals_v1($pdo,$matterScope());
inbox_check(($actual['items'][0]['received_at']??null)===gmdate('Y-m-d\TH:i:s\Z',intdiv((int)$priorityArrived,1000)),
    'the latest mail retains its provider receipt time after an empty backup scan');
$watch=vp3_gmail_watch_row_v1($pdo,$reviewRow(),$pushSettings);
inbox_check((int)$watch['last_signal_at']>0 && (int)$watch['expires_at']>time(),'specialist watch health uses an observed signal and provider expiration');
$watchStatus=$monitor();
inbox_check(!empty($watchStatus['watch_expires_at'])&&!empty($watchStatus['watch_renew_at'])
    &&strtotime($watchStatus['watch_renew_at'])<strtotime($watchStatus['watch_expires_at']),'debug reports an upcoming renewal before watch expiration');
if (in_array('--emit-push-chat',$argv,true)) {
    $latest=agent_connection_gmail_inbox_update_latest_v1($pdo,$scope);
    $readPost->execute([$latest['message_id']]);
    $projected=agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,70,56,$readPost->fetchAll());
    echo 'SCHEDULED_CHAT='.json_encode(['message'=>$projected[0],'updates'=>agent_connection_gmail_inbox_update_state_v1($pdo,$scope)['inbox_updates']],JSON_THROW_ON_ERROR)."\n";
}
$later=['subscription'=>$pushSettings['subscription'],'message'=>['data'=>base64_encode(json_encode(['emailAddress'=>$mailbox,'historyId'=>906]))]];
$due();
$busyResult=null;
$busyScan=static function(...$args)use($pdo,$pushSettings,$later,$pushHttp,&$busyResult):array{
    if(str_ends_with((string)parse_url($args[1],PHP_URL_PATH),'/history')){
        $busyResult=vp3_gmail_push_receive_v1($pdo,$later,$pushSettings,$pushHttp);
    }
    return $pushHttp(...$args);
};
$reads=count($pushReads);
agent_connection_gmail_inbox_sweep_v1($pdo,1,$busyScan);
inbox_check($busyResult===503&&count($pushReads)===$reads+1&&$reviewRow()['history_id']==='905'
    && $reviewRow()['next_check_at']<=gmdate('Y-m-d H:i:s',time()+16),'overlapping hint preserves one active claim and schedules an early catch-up');
inbox_check(vp3_gmail_push_receive_v1($pdo,$later,$pushSettings,$pushHttp)===503
    && $reviewRow()['history_id']==='905' && $reviewRow()['next_check_at']<=gmdate('Y-m-d H:i:s',time()+16),
    'provider lag leaves cursor unchanged with local retry and Google redelivery');
foreach ($pushSettings as $k=>$v) putenv('VP3_GMAIL_PUSH_'.strtoupper($k));

// A message can reach INBOX in a later history record. An incomplete
// observation must not consume its actual arrival. Exercise the real sweep.
$beforeLate=$countMessages();
$lateHistory=static function(int $sequence)use($history,$priorityArrived):callable{
    return static function(string $method,string $url)use($sequence,$history,$priorityArrived):array{
        $path=parse_url($url,PHP_URL_PATH);
        if(str_ends_with($path,'/history')){
            $change=['id'=>(string)$sequence];
            if($sequence===906)$change=inbox_event('906',['delayed-label']);
            elseif($sequence<=909&&str_contains($url,'historyTypes=labelAdded')){
                $change['labelsAdded']=[['message'=>['id'=>'delayed-label'],'labelIds'=>[$sequence===907?'STARRED':'INBOX']]];
            }else return $history([],(string)$sequence);
            return $history([$change],(string)$sequence);
        }
        if($sequence===907&&str_ends_with($path,'/messages/delayed-label'))throw new LogicException('Unrelated labels must not fetch a message.');
        if(str_ends_with($path,'/messages/delayed-label'))
            return ['status'=>200,'json'=>inbox_message('delayed-label',(int)$priorityArrived,'news@other.test',
                'Arrived with delayed label',$sequence===906?[]:['INBOX'])];
        return ['status'=>404,'json'=>[]];
    };
};
foreach([906,907,908,909,910] as $sequence){
    $due();
    agent_connection_gmail_inbox_sweep_v1($pdo,1,$lateHistory($sequence));
    inbox_check($reviewRow()['history_id']===(string)$sequence&&$countMessages()===$beforeLate+(int)($sequence>=908),
        'confirmed Inbox transition creates exactly one Main Feed post, pass '.$sequence);
}
$latePost=agent_connection_gmail_inbox_update_latest_v1($pdo,$scope);
$readPost->execute([$latePost['message_id']]);
$lateView=agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,70,56,$readPost->fetchAll());
inbox_check((json_decode($lateView[0]['context_json'],true)['gmail_inbox_review_v1']['review']['items'][0]['subject']??'')==='Arrived with delayed label',
    'saved Gmail card survives an empty scheduled scan');
