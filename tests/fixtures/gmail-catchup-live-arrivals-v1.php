<?php
declare(strict_types=1);

// Start at an existing historical page with an independent live history cursor.
$sync = agent_connection_gmail_inbox_sync_start_v1($priorityPolicy,'catchup','800',(int)$priorityArrived+10000);
$sync['page_token'] = 'saved-page-16';
$sync['pages'] = 15;
$sync['checked'] = 150;
agent_commerce_atomic_pa2($pdo,static fn()=>agent_connection_gmail_inbox_sync_save_v1($pdo,$priorityPolicy,$sync));
$pdo->exec("UPDATE agent_connection_gmail_inbox_v1 SET history_id='800',history_page_token=NULL,
    pending_event_id='',pending_fingerprint='',pending_offset=0 WHERE owner_user_id=1");
// Database Upgrade must keep an already-paused page from the previous release.
$pdo->exec('ALTER TABLE agent_connection_gmail_inbox_sync_v1 DROP COLUMN retry_at, DROP COLUMN failed_request');
inbox_check(agent_connection_gmail_inbox_sync_ready_v1($pdo) && !agent_connection_gmail_inbox_sync_ready_v1($pdo,true),
    'the previous schema keeps its checkpoint readable and Database Upgrade detects the missing columns');
agent_connection_gmail_inbox_sync_install_v1($pdo);
agent_connection_gmail_inbox_sync_install_v1($pdo);
inbox_check(agent_connection_gmail_inbox_sync_ready_v1($pdo,true),'Database Upgrade recognizes the migrated checkpoint schema');
$pageReads = 0;
$historyReads = 0;
$priorityId = 'live-during-catchup';
$liveHttp = static function(string $method,string $url) use (&$pageReads,&$historyReads,$history,$priorityId,$priorityArrived): array {
    $path = (string)parse_url($url,PHP_URL_PATH);
    parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
    if (str_ends_with($path,'/messages')) {
        inbox_check(($query['pageToken'] ?? '') === 'saved-page-16','retry resumes the exact historical page');
        ++$pageReads;
        inbox_check(isset($query['fields']) === ($pageReads !== 2),'only a no-content list retry requests the standard page');
        if ($pageReads === 1) return ['status'=>204,'bytes'=>0,'json'=>[]];
        return ['status'=>200,'json'=>['messages'=>[['id'=>'historical-during-retry'],['id'=>$priorityId]]]];
    }
    if (str_ends_with($path,'/history')) {
        ++$historyReads;
        $new = $historyReads === 2;
        return $history($new ? [inbox_event('801',[$priorityId])] : [],$historyReads < 2 ? '800' : '801');
    }
    if (str_ends_with($path,'/historical-during-retry')) {
        if ($pageReads === 2) return ['status'=>502,'json'=>[]];
        return ['status'=>200,'json'=>inbox_message('historical-during-retry',(int)$priorityArrived,'news@other.test','Old newsletter')];
    }
    if (str_ends_with($path,'/'.$priorityId) && str_contains($path,'/messages/')) {
        return ['status'=>200,'json'=>inbox_message($priorityId,(int)$priorityArrived+500,'vip@example.test','Specific live arrival')];
    }
    if (str_contains($path,'/threads/')) return ['status'=>404,'json'=>[]];
    throw new LogicException('Unexpected provider call during catch-up retry fixture');
};
$run = static function() use ($due,$liveHttp,$pdo): void {
    $due();
    agent_connection_gmail_inbox_sweep_v1($pdo,1,$liveHttp);
};
$duePage = static fn() => $pdo->exec("UPDATE agent_connection_gmail_inbox_sync_v1 SET retry_at='2000-01-01 00:00:00' WHERE owner_user_id=1");
$run();
$paused = agent_connection_gmail_inbox_sync_view_v1($pdo,$priorityPolicy);
inbox_check($paused['checked'] === 150 && $paused['failed_request'] === 'list:204' && $paused['retry_at'] > gmdate('Y-m-d H:i:s')
    && $reviewRow()['last_status'] === 'checked','a historical list failure preserves progress and a live scan still finishes');
$duePage();
$run();
$paused = agent_connection_gmail_inbox_sync_view_v1($pdo,$priorityPolicy);
inbox_check($paused['checked'] === 150 && $paused['failed_request'] === 'metadata:502'
    && str_contains(agent_connection_gmail_catchup_failure_text_v1($paused),'historical message headers (HTTP 502)')
    && $reviewRow()['history_id'] === '801' && $priorityCount() === $afterPriorityPosts+1,
    'a second historical failure records the exact operation and the new priority arrival posts once in Chat');
$latestPost = $pdo->query("SELECT id,conversation_id,role,message,context_json FROM chat_messages
    WHERE context_json LIKE '%gmail_inbox_priority_v1%' ORDER BY id DESC LIMIT 1")->fetch();
$rendered = agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,0,11,[$latestPost]);
inbox_check(str_contains($rendered[0]['message'] ?? '','Specific live arrival'),'the posted card opens the intended live email in its private Chat');
$run();
inbox_check($historyReads === 3 && $pageReads === 2,'a recurring check during backoff reads only live history');
$duePage();
$run();
$done = agent_connection_gmail_inbox_sync_view_v1($pdo,$priorityPolicy);
inbox_check($done['status'] === 'complete' && $done['checked'] === 152 && $done['failed_request'] === null && $done['retry_at'] === null
    && $reviewRow()['history_id'] === '801' && $priorityCount() === $afterPriorityPosts+1,
    'successful historical replay clears the failure and keeps the advanced live cursor and single priority post');

// A mailbox-wide limit should not trigger an immediate second provider request.
agent_commerce_atomic_pa2($pdo,static fn()=>agent_connection_gmail_inbox_sync_save_v1($pdo,$priorityPolicy,$sync));
$limitedCalls = [];
$limitedHttp = static function(string $method,string $url) use (&$limitedCalls,$history): array {
    $path = (string)parse_url($url,PHP_URL_PATH);
    if (str_contains($path,'/threads/')) return ['status'=>404,'json'=>[]];
    $endpoint = basename($path);
    $limitedCalls[] = $endpoint;
    return $endpoint === 'history' ? $history([],'801') : ['status'=>429,'json'=>[]];
};
$due();
agent_connection_gmail_inbox_sweep_v1($pdo,1,$limitedHttp);
inbox_check($limitedCalls === ['messages'] && $reviewRow()['scan_failure'] === 'provider_throttled'
    && $reviewRow()['next_check_at'] > agent_commerce_time_pa2(),'mailbox rate limiting backs off both reads');
$duePage();
$due();
agent_connection_gmail_inbox_sweep_v1($pdo,1,$limitedHttp);
inbox_check($limitedCalls === ['messages','history'] && $reviewRow()['last_status'] === 'checked'
    && $priorityCount() === $afterPriorityPosts+1,'the first check after a mailbox rate limit gives live arrivals a turn');
