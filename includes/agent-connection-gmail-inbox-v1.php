<?php
declare(strict_types=1);

require_once __DIR__.'/agent-connection-gmail-inbox-settings-v1.php';
require_once __DIR__.'/agent-connection-gmail-inbox-notice-v1.php';
require_once __DIR__.'/agent-email-matters-v1.php';
require_once __DIR__.'/agent-commerce-recovery-pa2.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';

function agent_connection_gmail_inbox_receipts_install_v1(PDO $pdo): void
{
    $sqlite = agent_commerce_sqlite_pa2($pdo);
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_connection_gmail_inbox_receipts_v1 (
        owner_user_id INT UNSIGNED NOT NULL,
        message_key CHAR(64) NOT NULL,
        phone_arrival_agent_id BIGINT UNSIGNED NULL,
        PRIMARY KEY (owner_user_id,message_key),
        FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )'.($sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'));
    if (!agent_commerce_recovery_column_pa2($pdo,'agent_connection_gmail_inbox_receipts_v1','phone_arrival_agent_id')) {
        $pdo->exec('ALTER TABLE agent_connection_gmail_inbox_receipts_v1 ADD COLUMN phone_arrival_agent_id BIGINT UNSIGNED NULL');
    }
}

function agent_connection_gmail_inbox_receipts_ready_v1(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT message_key FROM agent_connection_gmail_inbox_receipts_v1 WHERE 1=0');
        return true;
    } catch (PDOException) {
        return false;
    }
}

/** Receipts are retained for one active consent window and removed when that window ends. */
function agent_connection_gmail_inbox_receipts_clear_v1(PDO $pdo, int $owner): void
{
    if (!agent_connection_gmail_inbox_receipts_ready_v1($pdo)) return;
    $pdo->prepare('DELETE FROM agent_connection_gmail_inbox_receipts_v1 WHERE owner_user_id=?')->execute([$owner]);
}

function agent_connection_gmail_inbox_compare_cursor_v1(string $left, string $right): int
{
    return (strlen($left) <=> strlen($right)) ?: strcmp($left,$right);
}

function agent_connection_gmail_inbox_history_v1(string $access, string $cursor, string $page, ?callable $http, bool $inboxTransitions=false): array
{
    $parameters = [
        'startHistoryId'=>$cursor, 'historyTypes'=>'messageAdded', 'labelId'=>'INBOX', 'maxResults'=>5,
        'fields'=>'history(id,messagesAdded(message(id))),nextPageToken,historyId',
    ];
    if ($page !== '') $parameters['pageToken'] = $page;
    // Gmail can label a message INBOX in a later record. The historyTypes
    // parameter is repeated, never comma-joined. Other consumers (GitHub) keep their old feed.
    if ($inboxTransitions) {
        $parameters['fields']='history(id,messagesAdded(message(id)),labelsAdded(message(id),labelIds)),nextPageToken,historyId';
    }
    $query=($inboxTransitions?'historyTypes=labelAdded&':'').http_build_query($parameters,'','&',PHP_QUERY_RFC3986);
    $data = agent_connection_gmail_api_v1($access,'/history?'.$query,null,$http);
    $latest = agent_connection_gmail_inbox_history_id_v1($data['historyId']??null);
    $next = $data['nextPageToken']??'';
    $records = $data['history']??[];
    if ($latest === '' || agent_connection_gmail_inbox_compare_cursor_v1($latest,$cursor)<0
        || !is_string($next) || strlen($next)>4096 || !is_array($records) || !array_is_list($records) || count($records)>5) {
        throw new AgentConnectionGmailExceptionV1('Gmail returned invalid inbox history.');
    }
    $events = [];
    foreach ($records as $record) {
        $event = agent_connection_gmail_inbox_history_id_v1($record['id']??null);
        $added = $record['messagesAdded']??[];
        if ($event === '' || agent_connection_gmail_inbox_compare_cursor_v1($event,$cursor)<=0
            || agent_connection_gmail_inbox_compare_cursor_v1($latest,$event)<0 || !is_array($added) || !array_is_list($added)) {
            throw new AgentConnectionGmailExceptionV1('Gmail returned an invalid inbox history event.');
        }
        $ids = [];
        foreach ($added as $message) {
            $id = agent_connection_gmail_id_v1($message['message']['id']??null);
            if ($id === '') throw new AgentConnectionGmailExceptionV1('Gmail returned an invalid inbox message reference.');
            $ids[] = $id;
        }
        $inbox=[];
        if ($inboxTransitions) {
            $labels=$record['labelsAdded']??[];
            if (!is_array($labels)||!array_is_list($labels)) throw new AgentConnectionGmailExceptionV1('Invalid Gmail label history.');
            foreach ($labels as $change) {
                if (!is_array($change['labelIds']??null)||!array_is_list($change['labelIds']))
                    throw new AgentConnectionGmailExceptionV1('Invalid Gmail label record.');
                if (!in_array('INBOX',$change['labelIds'],true)) continue;
                $id=agent_connection_gmail_id_v1($change['message']['id']??null);
                if ($id==='') throw new AgentConnectionGmailExceptionV1('Invalid Gmail label message.');
                $inbox[$id]=true;
                if (!in_array($id,$ids,true)) $ids[]=$id;
            }
        }
        $events[] = ['id'=>$event,'messages'=>$ids,'inbox'=>$inbox];
        $cursor = $event;
    }
    return ['events'=>$events,'latest'=>$latest,'next'=>$next];
}

/** Live arrivals can request a bounded Gmail snippet under the existing content opt-in. */
function agent_connection_gmail_inbox_message_v1(string $access, string $id, int $enabledAt, ?callable $http, bool $includePreview=false): ?array
{
    $metadata = agent_connection_gmail_inbox_metadata_v1($access,$id,$enabledAt,['From','Cc','Subject','In-Reply-To'],$http,null,true,$includePreview);
    return $metadata === null ? null : agent_connection_gmail_inbox_review_message_v1($metadata);
}

function agent_connection_gmail_inbox_review_message_v1(array $metadata): ?array
{
    $headers = [];
    foreach ($metadata['headers'] as $header) {
        if (!is_array($header) || !is_string($header['name']??null) || !is_string($header['value']??null)) continue;
        $name = strtolower($header['name']);
        if (!in_array($name,['from','cc','subject','in-reply-to'],true)) continue;
        $headers[$name] ??= $header['value'];
    }
    $from = agent_connection_gmail_inbox_mailboxes_v1($headers['from']??null);
    if (count($from) !== 1) return null;
    $review = [
        'message_id'=>agent_connection_gmail_id_v1($metadata['message_id']??null),
        'from'=>$from[0],
        'cc'=>$headers['cc']??'',
        'subject'=>trim(preg_replace('/[\x00-\x1f\x7f]+/',' ',$headers['subject']??'')??''),
        'labels'=>$metadata['labels'],
        'important'=>in_array('IMPORTANT',$metadata['labels'],true),
        'reply'=>preg_match('/(?:^|\s)<[^<>\s@]+@[^<>\s@]+>(?:\s|$)/',$headers['in-reply-to']??'')===1,
    ];
    $threadId = agent_connection_gmail_id_v1($metadata['thread_id']??null);
    $review['received_at_ms'] = $metadata['received_at_ms'];
    if ($threadId !== '') $review['thread_id'] = $threadId;
    if (isset($metadata['preview'])) $review['preview'] = $metadata['preview'];
    return $review;
}

/** Return the first complete sentence actually present in a bounded provider snippet. */
function agent_connection_gmail_inbox_preview_v1(mixed $snippet): ?string
{
    if (!is_string($snippet) || !mb_check_encoding($snippet,'UTF-8')) return null;
    $text = html_entity_decode(mb_substr($snippet,0,800,'UTF-8'),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $text = trim(preg_replace('/[\s\p{C}]+/u',' ',$text) ?? '');
    // Ignore common sentence-internal abbreviations and incomplete clipped text.
    if (!preg_match_all('/[.!?。！？]+(?:["”’)]*)(?= |\z)/u',$text,$matches,PREG_OFFSET_CAPTURE)) return null;
    foreach ($matches[0] as [$ending,$offset]) {
        if (str_starts_with($ending,'...')) return null;
        if ($ending === '.' && preg_match('/\b(?:Mr|Mrs|Ms|Dr|Prof|Sr|Jr|St|Inc|Ltd|e\.g|i\.e|[A-Z])\z/',substr($text,0,$offset))) {
            continue;
        }
        $sentence = substr($text,0,$offset+strlen($ending));
        return mb_strlen($sentence,'UTF-8') <= 280 && preg_match('/[\p{L}\p{N}]/u',$sentence) ? $sentence : null;
    }
    return null;
}

function agent_connection_gmail_inbox_metadata_v1(
    string $access, string $id, int $enabledAt, array $names, ?callable $http, ?int $upperMs = null, bool $withThread = false,
    bool $includePreview=false
): ?array
{
    $fields = $withThread ? 'id,threadId,internalDate,labelIds,payload(headers)' : 'id,internalDate,labelIds,payload(headers)';
    $base = '/messages/'.$id.'?format=';
    $metadataPath = $base.'metadata&metadataHeaders='.implode('&metadataHeaders=',array_map('rawurlencode',$names)).'&fields='.rawurlencode($fields);
    $path = $includePreview ? $base.'full&fields='.rawurlencode($fields.',snippet') : $metadataPath;
    try {
        try {
            $message = agent_connection_gmail_api_v1($access,$path,null,$http);
        } catch (AgentConnectionGmailExceptionV1 $error) {
            if (!$includePreview || !in_array($error->getCode(),[400,403],true)) throw $error;
            // Older grants or field handling can reject the optional preview while regular inbox reads still work.
            $includePreview = false;
            $message = agent_connection_gmail_api_v1($access,$metadataPath,null,$http);
        }
    } catch (AgentConnectionGmailExceptionV1 $error) {
        if ($error->getCode() === 404) return null;
        throw $error;
    }
    if (($message['id']??null) !== $id) throw new AgentConnectionGmailExceptionV1('Gmail returned a different inbox message.');
    $receivedAt = $message['internalDate']??null;
    $labels = $message['labelIds']??[];
    if (!is_string($receivedAt) || !preg_match('/\A(?:0|-?[1-9][0-9]{0,18})\z/D',$receivedAt)
        || !is_array($labels) || array_filter($labels,static fn(mixed $label): bool => !is_string($label))) {
        throw new AgentConnectionGmailExceptionV1('Gmail returned invalid inbox message metadata.');
    }
    if (str_starts_with($receivedAt,'-') || agent_connection_gmail_inbox_compare_cursor_v1($receivedAt,(string)$enabledAt)<=0
        || ($upperMs !== null && agent_connection_gmail_inbox_compare_cursor_v1($receivedAt,(string)$upperMs)>=0)
        || !in_array('INBOX',$labels,true) || array_intersect(['SENT','DRAFT','TRASH','SPAM'],$labels)) return null;
    $metadata = ['message_id'=>$id,'received_at_ms'=>$receivedAt,'labels'=>$labels,'headers'=>(array)($message['payload']['headers']??[])];
    if ($withThread) $metadata['thread_id'] = agent_connection_gmail_id_v1($message['threadId']??null);
    if ($includePreview && ($preview = agent_connection_gmail_inbox_preview_v1($message['snippet'] ?? null)) !== null) {
        $metadata['preview'] = $preview;
    }
    return $metadata;
}

function agent_connection_gmail_inbox_saved_item_v1(array $message): array
{
    $id = agent_connection_gmail_id_v1($message['message_id']??null);
    if ($id === '') throw new UnexpectedValueException('Gmail review message ID is missing or invalid.');
    $item = ['from'=>$message['from'],'subject'=>mb_substr($message['subject'],0,240,'UTF-8'),
        'category'=>$message['reply']?'reply':($message['important']?'important':'new'),
        'important'=>$message['important'],
        'message_id_enc'=>ai_encrypt_secret($id)];
    $received = agent_email_matters_received_ms_v1($message['received_at_ms'] ?? null);
    if ($received) $item['received_at_ms'] = $received;
    $signals = agent_connection_gmail_subject_priority_signals_v1($message['subject']);
    if ($signals) $item['priority_signals'] = $signals;
    if (!empty($message['priority_matches'])) $item['priority_matches'] = array_slice($message['priority_matches'],0,3);
    return $item;
}

function agent_connection_gmail_inbox_key_v1(array $policy, string $value): string
{
    return hash_hmac('sha256',$policy['enabled_at_ms'].':'.$value,(string)$policy['authorization_key']);
}

/** A stale worker stops making provider calls as soon as it observes a revoked claim. */
function agent_connection_gmail_inbox_claim_current_v1(PDO $pdo, array $policy, string $claim, bool $github=false): bool
{
    try{
        vp3_specialist_runtime_assert_v1($pdo,['id'=>$policy['owner_user_id']],'gmail',
            ($policy['_specialist_background']??true)!==false,$policy['_specialist_management']??null);
    }catch(Vp3SpecialistUnavailableV1){return false;}
    $table = $github ? 'agent_connection_gmail_github_v1' : 'agent_connection_gmail_inbox_v1';
    $query = $pdo->prepare("SELECT 1 FROM {$table} p
        INNER JOIN agent_connections_v1 c ON c.id=p.connection_id AND c.owner_user_id=p.owner_user_id
            AND c.authorization_key=p.authorization_key AND c.provider='gmail' AND c.status='connected' AND c.read_enabled=1
        INNER JOIN users u ON u.id=p.owner_user_id AND u.is_active=1
        WHERE p.owner_user_id=? AND p.connection_id=? AND p.authorization_key=? AND p.revision=?
          AND p.enabled=1 AND p.claim_key=? AND p.next_check_at>?");
    $query->execute([$policy['owner_user_id'],$policy['connection_id'],$policy['authorization_key'],$policy['revision'],$claim,agent_commerce_time_pa2()]);
    return $query->fetchColumn() !== false;
}

function agent_connection_gmail_inbox_scan_v1(
    PDO $pdo,array $policy,string $claim,string $access,?callable $http,string $mailbox='',?array &$catchupRetry=null
): array
{
    $seen = $pdo->prepare('SELECT 1 FROM agent_connection_gmail_inbox_receipts_v1 WHERE owner_user_id=? AND message_key IN (?,?)');
    $claimCurrent = static fn(): bool => agent_connection_gmail_inbox_claim_current_v1($pdo,$policy,$claim);
    $alreadySeen = static function(string $key,bool $label=false) use ($seen,$policy): bool {
        // A null metadata read proves only that the message was ineligible at
        // that instant. Keep replay protection without claiming it was posted.
        $seen->execute([$policy['owner_user_id'],$key,$label?$key:agent_connection_gmail_inbox_key_v1($policy,'unavailable:'.$key)]);
        return $seen->fetchColumn() !== false;
    };
    $sync = agent_connection_gmail_inbox_sync_row_v1($pdo,$policy);
    $pendingCatchup = ($sync['status'] ?? '') === 'pending' && $sync['mode'] === 'catchup';
    // After a mailbox-wide denial, use the first permitted retry to check live history.
    $retryLiveFirst = !empty($sync['retry_at']) && $policy['last_status'] === 'retrying'
        && in_array($policy['scan_failure'] ?? '', ['provider_access','provider_throttled'],true);
    // A healthy but long historical import also yields to an overdue live check.
    $lastSuccess=agent_commerce_date_pa2($policy['last_checked_at']);
    $lastLive=$lastSuccess ?: intdiv((int)$policy['enabled_at_ms'],1000);
    $liveDueDuringCatchup=$pendingCatchup && $lastLive>0 && $lastLive<=time()-300
        && ($policy['scan_failure']??'')!=='history_expired';
    if (($sync['status'] ?? null) === 'pending' && !$liveDueDuringCatchup && !$retryLiveFirst && !($pendingCatchup && !empty($policy['_check_arrivals_now']))
        && (empty($sync['retry_at']) || $sync['retry_at'] <= agent_commerce_time_pa2())) {
        $scope = agent_email_matters_policy_scope_v1($policy);
        $reportLookup = agent_email_running_report_enabled_v1($policy) && agent_email_running_report_ready_v1($pdo)
            ? $pdo->prepare('SELECT received_ms,source_triage_id FROM agent_email_running_report_v1
                WHERE owner_user_id=? AND connection_id=? AND grant_key=? AND thread_key=?') : null;
        $alreadyClassified = static function (string $id) use ($pdo,$scope,$policy,$reportLookup): bool {
            if ($scope === null) return false;
            $triageId = agent_email_matters_source_key_v1($policy,'triage',$id);
            $triage = agent_email_triage_find_v1($pdo,$scope,$triageId);
            if ($triage === null) return false;
            if ($reportLookup === null || empty($triage['thread_id_enc'])) return true;
            $thread = agent_connection_gmail_id_v1(ai_decrypt_secret($triage['thread_id_enc']));
            if ($thread === '') return true;
            $reportLookup->execute([...$scope,agent_email_matters_source_key_v1($policy,'thread',$thread)]);
            $existing = $reportLookup->fetch(PDO::FETCH_ASSOC);
            if (!$existing) return !in_array($triage['attention_key'],['act_soon','review','unknown'],true);
            return (int)$existing['received_ms'] > (int)$triage['received_ms']
                || ((int)$existing['received_ms'] === (int)$triage['received_ms'] && strcmp($existing['source_triage_id'],$triageId) >= 0);
        };
        if (!$pendingCatchup || !array_key_exists('failed_request',$sync)) {
            return agent_connection_gmail_inbox_sync_page_v1($policy,$sync,$access,$claimCurrent,$alreadyClassified,$http);
        }
        $request = 'list:0';
        $transport = $http ?? 'agent_connection_gmail_http_v1';
        $bytes = null;
        $observe = static function ($method,$url,$headers,$body,$form) use ($transport,&$request,&$bytes): array {
            $operation = str_ends_with((string)parse_url($url,PHP_URL_PATH),'/messages') ? 'list' : 'metadata';
            $request = $operation.':0';
            $bytes = null;
            $response = $transport($method,$url,$headers,$body,$form);
            $request = $operation.':'.(int)($response['status'] ?? 0);
            $bytes = $response['bytes'] ?? null;
            // No content is not a verified empty Gmail page, even if an adapter supplies [].
            if ((int)($response['status'] ?? 0) === 204) $response['json'] = null;
            return $response;
        };
        try {
            return agent_connection_gmail_inbox_sync_page_v1($policy,$sync,$access,$claimCurrent,$alreadyClassified,$observe);
        } catch (AgentConnectionGmailExceptionV1 $error) {
            $catchupRetry = ['failed_request'=>$request,'retry_at'=>gmdate('Y-m-d H:i:s',time()+900)];
            if (function_exists('agent_runtime_v125_trace')) {
                agent_runtime_v125_trace('worker.gmail_inbox.catchup_retry',[
                    'operation'=>explode(':',$request)[0],'http_status'=>(int)explode(':',$request)[1],
                    'response_bytes'=>is_int($bytes)?$bytes:null,'retry_at'=>$catchupRetry['retry_at'],
                ]);
            }
            // Honor mailbox-wide authorization and rate-limit responses on both paths.
            if (in_array($error->getCode(),[401,403,429],true)) throw $error;
        }
    }
    $preview = agent_email_running_report_enabled_v1($policy);
    $result = agent_connection_gmail_inbox_scan_checkpoint_v1($policy,$access,$http,$claimCurrent,$alreadySeen,
        static fn(string $id): ?array => agent_connection_gmail_inbox_message_v1($access,$id,(int)$policy['enabled_at_ms'],$http,$preview),10,true);
    if ($liveDueDuringCatchup && empty($policy['_check_arrivals_now']) && $result['status']==='checked' && (empty($sync['retry_at']) || $sync['retry_at']<=agent_commerce_time_pa2())
        && $catchupRetry===null) $result['resume_catchup']=true;
    if ($result['status'] === 'restart_required' && $pendingCatchup) {
        // Finish the frozen historical interval before opening an expired-history recovery window.
        return ['status'=>'retrying','failure'=>'history_expired'];
    }
    if ($result['status'] === 'restart_required' && $mailbox !== ''
        && agent_connection_gmail_inbox_triage_enabled_v1($pdo,$policy)
        && agent_connection_gmail_inbox_sync_ready_v1($pdo)) {
        if (!$claimCurrent()) return ['status'=>'retrying'];
        $profile = agent_connection_gmail_inbox_profile_v1($access,$http);
        if ($profile['account_email'] !== agent_connection_gmail_sender_v1($mailbox)
            || agent_connection_gmail_inbox_compare_cursor_v1($profile['history_id'],(string)$policy['history_id']) < 0) {
            throw new AgentConnectionExceptionV1('Gmail did not verify the Inbox Review recovery cursor.',409);
        }
        if (!$claimCurrent()) return ['status'=>'retrying'];
        $sync = agent_connection_gmail_inbox_sync_start_v1($policy,'recovery',$profile['history_id'],(int)floor(microtime(true)*1000)+1);
        return agent_connection_gmail_inbox_sync_result_v1($sync,[]);
    }
    return $result;
}

function agent_connection_gmail_inbox_scan_checkpoint_v1(
    array $policy, string $access, ?callable $http, callable $claimCurrent, callable $alreadySeen, callable $read, int $budget, bool $inboxTransitions=false
): array
{
    $cursor = (string)$policy['history_id'];
    $page = (string)($policy['history_page_token']??'');
    $pending = (string)$policy['pending_event_id'];
    $fingerprint = (string)$policy['pending_fingerprint'];
    $offset = (int)$policy['pending_offset'];
    $out = ['cursor'=>$cursor,'page'=>$page,'pending'=>$pending,'fingerprint'=>$fingerprint,'offset'=>$offset,'messages'=>[],'more'=>false];
    if ($cursor === '') return $out + ['status'=>'restart_required'];
    if (!$claimCurrent()) return $out + ['status'=>'retrying'];
    try {
        $history = agent_connection_gmail_inbox_history_v1($access,$cursor,$page,$http,$inboxTransitions);
    } catch (AgentConnectionGmailExceptionV1 $error) {
        if ($error->getCode() === 404) return $out + ['status'=>'restart_required'];
        if ($error->getCode() === 400 && $page !== '') {
            $out['page'] = '';
            return $out + ['status'=>'retrying','failure'=>'page_expired'];
        }
        throw $error;
    }
    if (!$history['events'] && $history['next'] !== '') {
        if ($history['next'] === $page) throw new AgentConnectionGmailExceptionV1('Gmail returned a repeated inbox history page.');
        $out['page'] = $history['next'];
        $out['more'] = true;
        return $out + ['status'=>'checked'];
    }
    $out['page'] = '';
    $out['pending'] = '';
    $out['fingerprint'] = '';
    $out['offset'] = 0;
    $remaining = $budget;
    foreach ($history['events'] as $event) {
        $ids = $event['messages'];
        $signature = agent_connection_gmail_inbox_key_v1($policy,'event:'.implode(',', $ids));
        // Gmail label filtering may change a replayed event's membership or order.
        // Restart the slice on a changed fingerprint and skip already committed receipts.
        $position = $event['id'] === $pending && hash_equals($fingerprint,$signature) ? $offset : 0;
        for (; $position<count($ids) && $remaining>0; $position++, $remaining--) {
            $id = $ids[$position];
            $key = agent_connection_gmail_inbox_key_v1($policy,'message:'.$id);
            $label=isset($event['inbox'][$id]);
            if (isset($out['messages'][$key]) || (!$label && array_key_exists($key,$out['messages']))
                || ($inboxTransitions ? $alreadySeen($key,$label) : $alreadySeen($key))) continue;
            if (!$claimCurrent()) return ['status'=>'retrying'];
            $out['messages'][$key] = $read($id);
        }
        if ($position<count($ids)) {
            $out['pending'] = $event['id'];
            $out['fingerprint'] = $signature;
            $out['offset'] = $position;
            $out['more'] = true;
            return $out + ['status'=>'checked'];
        }
        $out['cursor'] = $event['id'];
    }
    $out['more'] = $history['next'] !== '';
    if (!$out['more']) $out['cursor'] = $history['latest'];
    return $out + ['status'=>'checked'];
}

function agent_connection_gmail_inbox_user_v1(PDO $pdo, int $owner, bool $lock=false): array
{
    $query = $pdo->prepare('SELECT * FROM users WHERE id=?'.($lock ? agent_commerce_lock_pa2($pdo) : ''));
    $query->execute([$owner]);
    $user = $query->fetch(PDO::FETCH_ASSOC);
    return is_array($user) ? $user : [];
}

function agent_connection_gmail_inbox_grant_v1(array $user, ?array $connection, array $policy): bool
{
    return agent_connection_gmail_inbox_authority_v1($user,$connection)
        && (int)$connection['id'] === (int)$policy['connection_id']
        && (int)$connection['owner_user_id'] === (int)$policy['owner_user_id']
        && hash_equals((string)$connection['authorization_key'],(string)$policy['authorization_key']);
}

/** Lock in the same order as Inbox Review settings and normal cursor commits. */
function agent_connection_gmail_inbox_bound_scope_v1(PDO $pdo, array $user, bool $lock=false): array
{
    $owner = (int)($user['id']??0);
    if ($owner<1 || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)) return ['state'=>'disabled'];
    $live = agent_connection_gmail_inbox_user_v1($pdo,$owner,$lock);
    if (!$live || empty($live['is_active']) || !has_permission('account.access',$live) || !has_permission('chat.access',$live)) return ['state'=>'disabled'];
    if (!agent_connection_gmail_inbox_ready_v1($pdo)) return ['state'=>'disabled'];
    $policy = agent_connection_gmail_inbox_policy_v1($pdo,$owner);
    if (empty($policy['enabled'])) return ['state'=>'disabled'];
    $connection = agent_connections_find_v1($pdo,$owner,(int)$policy['connection_id'],$lock && !agent_commerce_sqlite_pa2($pdo));
    if ($lock) $policy = agent_connection_gmail_inbox_policy_v1($pdo,$owner,true);
    if (empty($policy['enabled'])) return ['state'=>'disabled'];
    if (!agent_connection_gmail_inbox_grant_v1($live,$connection,$policy)) return ['state'=>'unavailable'];
    return ['state'=>'ready','owner'=>$owner,'user'=>$live,'policy'=>$policy,
        'generation'=>agent_connection_gmail_inbox_notice_generation_v1($policy),
        'provider_ready'=>agent_connection_gmail_ready_v1()
            && hash_equals((string)$connection['client_fingerprint'],agent_connections_client_fingerprint_v1())];
}

function agent_connection_gmail_inbox_review_v1(PDO $pdo,array $policy,array $messages,string $now,bool $historical=false,?int $recoverySinceMs=null,bool $explicitCatchup=false): array
{
    $owner = (int)$policy['owner_user_id'];
    $insert = $pdo->prepare(agent_commerce_insert_ignore_pa2($pdo)
        .' INTO agent_connection_gmail_inbox_receipts_v1 (owner_user_id,message_key) VALUES (?,?)');
    $review = ['at'=>$now,'total'=>0,'important'=>0,'replies'=>0,'filtered'=>0,'priority_count'=>0,'items'=>[]];
    $trackMatters = agent_email_matters_ready_v1($pdo);
    $triage = agent_connection_gmail_inbox_triage_enabled_v1($pdo,$policy);
    if ($triage) $review['triage_enabled'] = true;
    $analyze = $triage && agent_email_running_report_enabled_v1($policy) && agent_email_running_report_ready_v1($pdo);
    if ($historical) $review['historical'] = true;
    $scope = $trackMatters && $triage ? agent_email_matters_policy_scope_v1($policy) : null;
    foreach ($messages as $key=>$message) {
        // A manual history import may overlap unprocessed live history. Only a live
        // read should consume the live receipt for ordinary mail in that interval.
        if ($explicitCatchup && $message!==null
            && agent_email_matters_received_ms_v1($message['received_at_ms']??null)>=(int)$policy['enabled_at_ms']
            && !agent_connection_gmail_inbox_priority_matches_v1($message,$policy['rules'])) {
            $key=agent_connection_gmail_inbox_key_v1($policy,'catchup:'.$key);
        }
        if (!$historical && $message===null) $key=agent_connection_gmail_inbox_key_v1($policy,'unavailable:'.$key);
        $insert->execute([$owner,$key]);
        $fresh = $insert->rowCount() === 1;
        if ($message === null || (!$historical && !$fresh)) continue;
        if (agent_connection_gmail_inbox_ignored_v1($message,$policy['rules'])) {
            $review['filtered']++;
            continue;
        }
        $message['priority_matches'] = agent_connection_gmail_inbox_priority_matches_v1($message,$policy['rules']);
        $received = agent_email_matters_received_ms_v1($message['received_at_ms'] ?? null);
        if ($fresh && $recoverySinceMs !== null && $received >= $recoverySinceMs) {
            $review['recovered'][] = ['item'=>agent_connection_gmail_inbox_saved_item_v1($message),'received'=>$received];
        }
        $thread = $message['thread_id'] ?? '';
        $matter = $scope !== null && $thread !== ''
            ? agent_email_matters_find_v1($pdo,$scope,agent_email_matters_source_key_v1($policy,'thread',$thread),true)
            : null;
        $classified = null;
        if ($triage) {
            if ($matter !== null) {
                $message['active_followup'] = !in_array($matter['stage'],['dismissed','resolved','actioned'],true);
            }
            $classified = agent_email_triage_record_v1($pdo,$policy,$message,$now,$historical);
            if ($analyze) {
                $candidate = $classified;
                if ($candidate === null && $historical && $scope !== null) {
                    $id = agent_email_matters_source_key_v1($policy,'triage',$message['message_id']);
                    $saved = agent_email_triage_find_v1($pdo,$scope,$id);
                    if ($saved !== null) $candidate = agent_email_triage_view_v1($saved);
                }
                if ($candidate !== null) agent_email_running_report_enqueue_v1($pdo,$policy,$message,$candidate,$now);
            }
        }
        // A prior header-only receipt can still be classified with the owner's explicit catch-up.
        if ($historical && $classified === null) continue;
        $review['total']++;
        $review['important'] += (int)$message['important'];
        $review['replies'] += (int)$message['reply'];
        // Quiet catch-up stays quiet for routine mail. A priority match found
        // in an *explicitly scanned, previously unseen* historical message
        // gets its own alert without replaying old ignored receipts en masse.
        if (!$historical || ($fresh && !empty($message['priority_matches']))) {
            $item = agent_connection_gmail_inbox_saved_item_v1($message);
            if ($classified !== null) {
                $item['triage'] = array_intersect_key($classified,array_flip(['id','attention','reason','due_date','due_at','alert']));
                if ($historical && !empty($message['priority_matches'])) $item['triage']['alert'] = true;
                if ($analyze
                    && ($preview = agent_connection_gmail_inbox_preview_v1($message['preview'] ?? null)) !== null) {
                    $item['preview_enc'] = ai_encrypt_secret($preview);
                }
            }
            if (!empty($message['priority_matches'])) $review['priority_count']++;
            $review['items'][] = $item;
        }
        if ($trackMatters && $thread !== '' && (!$triage || $matter !== null
            || in_array($classified['attention'] ?? null,['act_soon','review'],true))) {
            agent_email_matters_observe_inbox_v1($pdo,$policy,$message,$now,false,$historical);
        }
    }
    return $review;
}

/** Both receipts belong to this mailbox generation. A foreground check updates only its own result. */
function agent_connection_gmail_scan_result_write_v1(array $policy,string $trigger,array $result): array
{
    if (!array_key_exists('scheduled_scan_result_json',$policy) || !array_key_exists('scan_result_json',$policy)) return ['',[]];
    $raw = json_encode($result+['trigger'=>$trigger,'generation'=>agent_connection_gmail_inbox_notice_generation_v1($policy)],JSON_THROW_ON_ERROR);
    return $trigger === 'scheduled'
        ? ['scan_result_json=?,scheduled_scan_result_json=?,',[$raw,$raw]]
        : ['scan_result_json=?,',[$raw]];
}

/** Finalize the claimed cursor and private review atomically with its notification. */
function agent_connection_gmail_inbox_finish_v1(PDO $pdo, array $policy, string $claim, array $scan, ?array &$outcome=null): bool
{
    if (!agent_commerce_sqlite_pa2($pdo)) $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $postedIds=[];$target=null;
    $accepted=agent_commerce_atomic_pa2($pdo,static function() use ($pdo,$policy,$claim,$scan,&$outcome,&$postedIds,&$target): bool {
        vp3_specialist_runtime_assert_v1($pdo,['id'=>$policy['owner_user_id']],'gmail',
            ($policy['_specialist_background']??true)!==false,$policy['_specialist_management']??null);
        $owner = (int)$policy['owner_user_id'];
        $user = agent_connection_gmail_inbox_user_v1($pdo,$owner,true);
        $connection = agent_connections_find_v1($pdo,$owner,(int)$policy['connection_id'],!agent_commerce_sqlite_pa2($pdo));
        $live = agent_connection_gmail_inbox_policy_v1($pdo,$owner,true);
        $live['_specialist_background']=($policy['_specialist_background']??true)!==false;
        if(isset($policy['_specialist_management']))$live['_specialist_management']=$policy['_specialist_management'];
        $now = agent_commerce_time_pa2();
        if (!$live || empty($live['enabled']) || (int)$live['connection_id'] !== (int)$policy['connection_id']
            || !hash_equals((string)$live['authorization_key'],(string)$policy['authorization_key'])
            || !hash_equals((string)$live['revision'],(string)$policy['revision'])
            || !hash_equals((string)$live['claim_key'],$claim) || (string)$live['next_check_at']<=$now) return false;
        if (!agent_connection_gmail_inbox_grant_v1($user,$connection,$live)) {
            agent_connection_gmail_inbox_revoke_v1($pdo,$owner,(int)$live['connection_id'],(string)$live['authorization_key']);
            return false;
        }
        $status = $scan['status'];
        if (!agent_connection_gmail_ready_v1()
            || !hash_equals((string)$connection['client_fingerprint'],agent_connections_client_fingerprint_v1())) {
            $scan = ['failure'=>'provider_setup'];
            $status = 'retrying';
        }
        $historical = ($scan['historical'] ?? false) === true;
        $recovering = $historical && ($scan['sync']['mode'] ?? null) === 'recovery';
        $lastChecked = $recovering ? agent_commerce_date_pa2($live['last_checked_at']) : 0;
        $review = agent_connection_gmail_inbox_review_v1($pdo,$live,$scan['messages']??[],$now,$historical,
            $recovering ? max((int)$live['enabled_at_ms']+1,$lastChecked*1000) : null,
            $historical && ($scan['sync']['mode'] ?? null)==='catchup');
        if ($historical && isset($scan['sync'])) {
            $sync = $scan['sync'];
            $sync['reviewed'] = (int)$sync['reviewed']+$review['total'];
            agent_connection_gmail_inbox_sync_save_v1($pdo,$live,$sync);
            if ($sync['mode'] === 'recovery' && (int)$sync['pages'] === 0) {
                agent_email_matters_reset_scan_v1($pdo,$live);
            }
        }
        if (!empty($scan['activity'])) {
            agent_connection_gmail_inbox_activity_commit_v1($pdo,$live,$scan['activity'],$now);
        }
        if (!$historical && $status === 'checked' && agent_email_matters_ready_v1($pdo)) {
            agent_email_matters_record_scan_v1($pdo,$live,$review,!empty($scan['more']));
        }
        $reviewed = $review['total']>0 || $review['filtered']>0;
        $digest = null;
        if (!$historical && $review['total'] > 0) {
            if (agent_email_running_report_enabled_v1($live)) {
                $digest = agent_connection_gmail_inbox_routine_digest_v1($review,true);
            } else {
                $review['arrival_list'] = true;
            }
            vp3_gmail_scan_bind_v8($live,$review,$digest);
        }
        if ($digest !== null) {
            foreach ($review['items'] as &$item) {
                if (empty($item['priority_matches'])) unset($item['preview_enc']);
            }
            unset($item);
        }
        $reviewJson = $reviewed && !$historical ? json_encode($review,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE) : null;
        $routineRaw = null;
        $priorityRaw = !$historical && $review['priority_count'] > 0 ? $reviewJson : null;
        $routineCount = $historical ? 0 : $review['total'] - $review['priority_count'];
        if (!$historical && $routineCount > 0 && $digest === null) $routineRaw = $reviewJson;
        $recovered = $review['recovered'] ?? [];
        if ($recovered) {
            // These fresh receipts fall inside the missed live interval. Older
            // imported mail stays private; each recovered ordinary slice gets a quiet Chat post.
            $items = array_column($recovered,'item');
            $recoveredDigest = agent_connection_gmail_inbox_routine_digest_v1(['at'=>$now,'items'=>$items],true);
            if ($recoveredDigest) {
                $recoveredDigest['history_only_v8']=true;
                $routineCount = $recoveredDigest['total'];
                $routineRaw = json_encode($recoveredDigest,JSON_THROW_ON_ERROR);
                agent_connection_gmail_inbox_batch_save_v1($pdo,$live,$routineRaw);
            }
            $latestMs = max(array_column($recovered,'received'));
            $prior = agent_connection_gmail_inbox_batch_report_v1((string)($live['last_review_json'] ?? ''));
            // Gmail can return older arrivals on subsequent recovery pages.
            // Preserve the newest proven slice rather than replacing it with those.
            if ($latestMs > (int)($prior['latest_recovered_ms'] ?? 0)) {
                $recoveryReport = ['at'=>$now,'total'=>count($items),
                    'important'=>count(array_filter($items,static fn(array $item):bool=>$item['important'])),
                    'replies'=>count(array_filter($items,static fn(array $item):bool=>$item['category']==='reply')),
                    'filtered'=>0,'triage_enabled'=>true,'latest_recovered_ms'=>$latestMs,'items'=>$items];
                $reviewJson = json_encode($recoveryReport,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }
        if ($reviewJson !== null) {
            // Preserve a pre-upgrade latest review before the cursor replaces it.
            agent_connection_gmail_inbox_batch_save_v1($pdo,$live,(string)($live['last_review_json'] ?? ''),retainArrivals:true);
        }
        $next = match ($status) {
            'restart_required'=>null,
            'retrying'=>match($scan['failure']??''){
                'page_expired'=>$now,
                // A single lock conflict used to cost an entire 15-minute
                // provider cooldown. Keep repeated failures on bounded backoff.
                'storage_busy','storage_connection','storage'=>gmdate('Y-m-d H:i:s',time()+
                    (($live['scan_failure']??null)===$scan['failure']?300:30)),
                default=>gmdate('Y-m-d H:i:s',time()+900),
            },
            default=>gmdate('Y-m-d H:i:s',time()+(!empty($scan['more']) || !empty($scan['resume_catchup']) ? 0 : 300)),
        };
        // A signal can arrive while the timer owns the claim, after its
        // provider snapshot. Keep the real cursor and pick it up next tick.
        if($next!==null && $next>$now && $status!=='retrying' && isset($policy['_started_epoch'])
            && ($policy['_scan_trigger']??'')!=='google_push'){
            try{
                $config=vp3_gmail_push_config_v1();
                if($config && vp3_gmail_push_storage_ready_v1($pdo)){
                    $watch=vp3_gmail_watch_row_v1($pdo,$live,$config);
                    $signal=(int)($watch['last_signal_at']??0);
                    if($signal>=$policy['_started_epoch'] && $signal<=time()){
                        $next=min($next,gmdate('Y-m-d H:i:s',time()+15));
                    }
                }
            }catch(Throwable){/* An optional watch must never block polling. */}
        }
        if (isset($scan['catchup_retry'])) {
            $retry = $scan['catchup_retry'];
            $pdo->prepare("UPDATE agent_connection_gmail_inbox_sync_v1 SET retry_at=?,failed_request=?
                WHERE owner_user_id=? AND connection_id=? AND grant_key=? AND mode='catchup' AND status='pending'")
                ->execute([$retry['retry_at'],$retry['failed_request'],...agent_connection_gmail_inbox_sync_scope_v1($live)]);
        }
        // Older installations can continue scanning until Database Upgrade adds scan_failure.
        $failureSet = array_key_exists('scan_failure',$live) ? 'scan_failure=?,' : '';
        $failureValues = $failureSet === '' ? [] : [$status === 'retrying' ? ($scan['failure'] ?? 'scan_interrupted') : null];
        $pdo->prepare('UPDATE agent_connection_gmail_inbox_v1 SET '.$failureSet.'history_id=?,history_page_token=?,pending_event_id=?,
            pending_fingerprint=?,pending_offset=?,claim_key=NULL,next_check_at=?,last_checked_at=?,last_status=?,
            last_review_json=COALESCE(?,last_review_json) WHERE owner_user_id=?')
            ->execute([...$failureValues,$scan['cursor']??$live['history_id'],($scan['page']??$live['history_page_token'])?:null,
                $scan['pending']??$live['pending_event_id'],$scan['fingerprint']??$live['pending_fingerprint'],
                $scan['offset']??$live['pending_offset'],$next,$status === 'checked' ? $now : $live['last_checked_at'],$status,
                $reviewJson,$owner]);
        if (!$historical && $review['total']>0) {
            // One bell event per committed, nonempty live scan. Link it to the
            // actual Chat carrier. The analysis record may never become a post.
            $notice = agent_connection_gmail_inbox_notify_v1($pdo,$owner,$review,$live,true);
            if ($digest !== null) {
                $routineRaw = json_encode($digest,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
                agent_connection_gmail_inbox_batch_save_v1($pdo,$live,$routineRaw,$priorityRaw===null?$notice:null);
                if ($priorityRaw===null) $notice = null;
            }
            agent_connection_gmail_inbox_batch_save_v1($pdo,$live,$reviewJson,$notice,retainArrivals:true);
        }
        if ($historical && $review['priority_count']>0) {
            $priorityItems = $review['items'];
            $priorityReview = ['at'=>$now,'total'=>count($priorityItems),'important'=>count(array_filter($priorityItems,
                static fn(array $item):bool=>!empty($item['important']))),
                'replies'=>count(array_filter($priorityItems,static fn(array $item):bool=>$item['category']==='reply')),
                'triage_enabled'=>true,'priority_count'=>count($priorityItems),'items'=>$priorityItems];
            $priorityReview['history_only_v8']=true;
            $priorityRaw = json_encode($priorityReview,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
            $notice = agent_connection_gmail_inbox_notify_v1($pdo,$owner,$priorityReview,$live);
            agent_connection_gmail_inbox_batch_save_v1($pdo,$live,$priorityRaw,$notice);
        }
        if ($historical && $reviewJson !== null) {
            agent_connection_gmail_inbox_batch_save_v1($pdo,$live,$reviewJson,retainArrivals:true);
        }
        $delivered = [];
        if ($status === 'checked' || $review['priority_count'] > 0 || !empty($recoveredDigest)) {
            require_once __DIR__.'/agent-connection-gmail-inbox-initial-v1.php';
            $scope = agent_connection_gmail_inbox_bound_scope_v1($pdo,$user);
            if ($scope['state'] === 'ready' && $scope['provider_ready'] && $scope['generation'] !== null
                && agent_connection_gmail_inbox_batches_ready_v1($pdo) && agent_connection_gmail_inbox_update_has_pending_v1($pdo,$scope)) {
                $target = agent_connection_gmail_inbox_arrival_destination_v1($pdo,$scope);
                if ($target) agent_connection_gmail_inbox_update_post_v1($pdo,$scope,$target['agent_id'],$target['conversation_id'],$delivered,$postedIds);
            }
        }
        $trigger = $policy['_scan_trigger'] ?? null;
        if ($trigger !== null && array_key_exists('scheduled_scan_result_json',$live)) {
            $receipt = ['at'=>$now,'state'=>$status];
            if(isset($review['scan_v8']))$receipt['arrival_ref']=$review['scan_v8']['id'];
            if ($historical || $status === 'checked') {
                $routineBatch = $routineRaw === null ? null : agent_connection_gmail_inbox_batch_id_v1($live,$routineRaw);
                $priorityBatch = $priorityRaw === null ? null : agent_connection_gmail_inbox_batch_id_v1($live,$priorityRaw);
                $posts = 0;
                foreach (array_unique(array_filter([$routineBatch,$priorityBatch])) as $id) {
                    $posts += $delivered[$id]['posts'] ?? 0;
                }
                $receipt += ['mode'=>$historical ? $scan['sync']['mode'] : 'arrivals','routine'=>$routineCount,
                    'priority'=>$review['priority_count'],'filtered'=>$review['filtered'],'posts'=>$posts,
                    'more'=>!empty($scan['more']),'routine_delivery'=>match (true) {
                        $routineCount === 0 => 'none',
                        !isset($delivered[$routineBatch]) => 'pending',
                        $delivered[$routineBatch]['routine'] => 'posted',
                        default => 'no_separate_post',
                    }];
            } elseif ($status === 'retrying') {
                $receipt['failure'] = $scan['failure'] ?? 'scan_interrupted';
            }
            [$fields,$values] = agent_connection_gmail_scan_result_write_v1($live,$trigger,$receipt);
            if ($fields !== '') {
                $pdo->prepare('UPDATE agent_connection_gmail_inbox_v1 SET '.rtrim($fields,',').' WHERE owner_user_id=?')
                    ->execute([...$values,$owner]);
            }
        }
        $outcome = ['status'=>$status,'historical'=>$historical,'total'=>$review['total']];
        return $reviewed || $reviewJson !== null;
    });
    // Prepare device events before the existing shutdown wake checks the outbox.
    // A phone-only subscription has no Main Feed cursor to wake a sender.
    if ($postedIds && $target && !$pdo->inTransaction()) {
        try {
            if (table_exists('vp3_phone_agent_enrollments_v1')) {
                require_once __DIR__.'/phone-agent-workspace-worker-v1.php';
                vp3_phone_gmail_alerts_v1($pdo,(int)$policy['owner_user_id'],(int)$target['agent_id'],$postedIds,time());
            }
        } catch (Throwable) {
            error_log('VP3 saved the Gmail posts. Phone alerts will retry on the next sweep.');
        }
    }
    return $accepted;
}

// Only classify driver codes. SQL text, account identifiers and message content
// must never enter DDD or the scheduled scan receipt.
function vp3_gmail_storage_failure_v1(PDOException $error):string
{
    $state=(string)($error->errorInfo[0]??$error->getCode());
    $number=(int)($error->errorInfo[1]??0);
    return match(true){
        $state==='40001',in_array($number,[5,6,1205,1213,3572],true)=>'storage_busy',
        in_array($state,['42S02','42S22'],true),in_array($number,[1054,1146],true)=>'storage_schema',
        str_starts_with($state,'08'),in_array($number,[2002,2006,2013],true)=>'storage_connection',
        default=>'storage',
    };
}

/** The only replayable stages are read-only scans and a rolled-back receipt
 * transaction. Keep the original claim, cursor, grant and expiry throughout. */
function vp3_gmail_claimed_step_v1(PDO $pdo,array $policy,string $claim,callable $step):mixed
{
    try{return $step();}
    catch(PDOException $error){
        if($pdo->inTransaction()||vp3_gmail_storage_failure_v1($error)!=='storage_busy')throw $error;
        usleep(50000);
        if(!agent_connection_gmail_inbox_claim_current_v1($pdo,$policy,$claim))throw $error;
        return $step();
    }
}

/** Process one exact due checkpoint outside inbox state locks. Null means the claim changed. */
function agent_connection_gmail_inbox_run_due_v1(PDO $pdo, array $policy, ?callable $http=null, bool $background=true,
    bool $checkArrivalsNow=false, ?array &$outcome=null): ?bool
{
    if ($pdo->inTransaction()) return null;
    try{$specialistState=vp3_specialist_runtime_assert_v1($pdo,['id'=>$policy['owner_user_id']],'gmail',$background);}
    catch(Vp3SpecialistUnavailableV1){return null;}
    $policy['_specialist_management']=vp3_specialist_runtime_stamp_v1($specialistState);
    $policy['_specialist_background']=$background;
    $now = agent_commerce_time_pa2();
    $claim = bin2hex(random_bytes(16));
    $early = $checkArrivalsNow && empty($policy['claim_key']) && $policy['last_status'] !== 'retrying';
    $policy['_check_arrivals_now'] = $checkArrivalsNow;
    $policy['_started_epoch'] = time();
    $recordAttempt = array_key_exists('last_scan_trigger',$policy);
    $attemptSet = $recordAttempt ? 'last_scan_attempt_at=?,last_scan_trigger=?,' : '';
    $trigger = $policy['_scan_trigger'] ?? ($background ? 'scheduled' : 'user');
    $policy['_scan_trigger'] = $trigger;
    [$resultFields,$resultValues] = agent_connection_gmail_scan_result_write_v1($policy,$trigger,
        ['at'=>$now,'state'=>'working','claim'=>$claim]);
    $reserve = $pdo->prepare("UPDATE agent_connection_gmail_inbox_v1 SET {$resultFields}{$attemptSet}claim_key=?,next_check_at=?
        WHERE owner_user_id=? AND connection_id=? AND authorization_key=? AND revision=? AND enabled=1
          AND next_check_at=? AND COALESCE(claim_key,'')=?".($early ? '' : ' AND next_check_at<=?'));
    $reserve->execute([...$resultValues,...($recordAttempt ? [$now,$trigger] : []),$claim,gmdate('Y-m-d H:i:s',time()+180),$policy['owner_user_id'],$policy['connection_id'],
        $policy['authorization_key'],$policy['revision'],$policy['next_check_at'],(string)$policy['claim_key'],...($early ? [] : [$now])]);
    if ($reserve->rowCount() !== 1) return null;

    $policy['rules'] = agent_connection_gmail_inbox_policy_rules_v1($policy);
    $owner = (int)$policy['owner_user_id'];
    $connectionId = (int)$policy['connection_id'];
    $scan = ['status'=>'retrying'];
    $catchupRetry = null;
    try {
        $connection = agent_connections_find_v1($pdo,$owner,$connectionId);
        if (agent_connection_gmail_inbox_grant_v1(agent_connection_gmail_inbox_user_v1($pdo,$owner),$connection,$policy)
            && agent_connection_gmail_ready_v1()
            && hash_equals((string)$connection['client_fingerprint'],agent_connections_client_fingerprint_v1())
            && agent_connection_gmail_inbox_claim_current_v1($pdo,$policy,$claim)) {
            $access = agent_connections_access_v1($owner,$connectionId,'read',$http,(string)$policy['authorization_key']);
            if (hash_equals((string)$access['authorization_key'],(string)$policy['authorization_key'])) {
                try {
                    vp3_gmail_watch_renew_v1($pdo,$policy,$access['access_token'],$http);
                } catch (Throwable $error) {
                    // A pending Database Upgrade or watch outage must leave polling operational.
                    error_log('VP3 Gmail watch renewal unavailable ('.get_class($error).')');
                }
                $scan=vp3_gmail_claimed_step_v1($pdo,$policy,$claim,
                    static function()use($pdo,$policy,$claim,$access,$http,$connection,&$catchupRetry):array{
                        $catchupRetry=null;
                        return agent_connection_gmail_inbox_scan_v1($pdo,$policy,$claim,$access['access_token'],$http,
                            $connection['account_email'],$catchupRetry);
                    });
                if (agent_connection_gmail_inbox_triage_enabled_v1($pdo,$policy)) {
                    require_once __DIR__.'/agent-email-triage-inbox-v1.php';
                    $scan=vp3_gmail_claimed_step_v1($pdo,$policy,$claim,
                        static fn()=>agent_email_triage_enrich_inbox_v1($pdo,$policy,$scan,$access['access_token'],$http,$claim));
                    if (($scan['status'] ?? null) === 'checked' && empty($scan['more']) && empty($scan['activity_deferred'])) {
                        require_once __DIR__.'/agent-connection-gmail-inbox-activity-v1.php';
                        $scan['activity']=vp3_gmail_claimed_step_v1($pdo,$policy,$claim,
                            static fn()=>agent_connection_gmail_inbox_activity_scan_v1($pdo,$policy,$access['access_token'],
                                $connection['account_email'],
                                static fn():bool=>agent_connection_gmail_inbox_claim_current_v1($pdo,$policy,$claim),$http));
                    }
                }
            }
        }
    } catch (Throwable $error) {
        $failure = match (true) {
            $error instanceof PDOException => vp3_gmail_storage_failure_v1($error),
            $error instanceof AgentConnectionGmailExceptionV1 => match ($error->getCode()) {
                429 => 'provider_throttled', 401,403 => 'provider_access',
                500,502,503,504 => $error->providerError === 'upstream_server' ? 'provider_unavailable' : 'provider_read',
                default => in_array($error->providerError,['transport_timeout','transport_failure'],true)
                    ? $error->providerError : 'provider_read',
            },
            $error instanceof AgentConnectionExceptionV1 => 'connection',
            default => 'scan_processing',
        };
        $scan = ['status'=>'retrying','failure'=>$failure];
        if (function_exists('agent_runtime_v125_trace')) {
            agent_runtime_v125_trace('worker.gmail_inbox.poll_failed',['error_class'=>get_class($error)]);
        }
    }
    try {
        if ($catchupRetry !== null) $scan['catchup_retry'] = $catchupRetry;
        return vp3_gmail_claimed_step_v1($pdo,$policy,$claim,
            static function()use($pdo,$policy,$claim,$scan,&$outcome):bool{
                return agent_connection_gmail_inbox_finish_v1($pdo,$policy,$claim,$scan,$outcome);
            });
    } catch (Throwable $error) {
        // Finalization rolled back. Only the still-current lease may record this outcome.
        [$fields,$values] = agent_connection_gmail_scan_result_write_v1($policy,$trigger,
            ['at'=>agent_commerce_time_pa2(),'state'=>'retrying','failure'=>'scan_commit_failed']);
        if ($fields !== '') {
            try {
                $pdo->prepare('UPDATE agent_connection_gmail_inbox_v1 SET '.rtrim($fields,',').'
                    WHERE owner_user_id=? AND connection_id=? AND revision=? AND claim_key=?')
                    ->execute([...$values,$owner,$connectionId,$policy['revision'],$claim]);
            } catch (PDOException) {
                // If storage is unavailable the recorded attempt expires with its original lease.
            }
        }
        if (function_exists('agent_runtime_v125_trace')) {
            agent_runtime_v125_trace('worker.gmail_inbox.commit_failed',['error_class'=>get_class($error)]);
        }
        return false;
    }
}

/** Older opted-in accounts can start one catch-up when they have eligible saved classifications. */
function agent_connection_gmail_inbox_content_unseeded_v1(PDO $pdo,array $policy,?array $sync,DateTimeImmutable $now): bool
{
    if ($sync !== null || $policy['last_status'] === 'restart_required'
        || (!empty($policy['claim_key']) && (string)$policy['next_check_at'] > $now->format('Y-m-d H:i:s'))
        || !agent_connection_gmail_inbox_sync_ready_v1($pdo)
        || !agent_connection_gmail_inbox_triage_enabled_v1($pdo,$policy)
        || !agent_connection_gmail_inbox_receipts_ready_v1($pdo) || !agent_connection_gmail_inbox_batches_ready_v1($pdo)) return false;
    $bound = agent_email_matters_policy_scope_v1($policy);
    if ($bound === null) return false;
    $query = $pdo->prepare("SELECT 1 FROM agent_email_triage_v1 t
        WHERE t.owner_user_id=? AND t.connection_id=? AND t.grant_key=?
          AND t.received_ms>=? AND t.received_ms<=? AND t.thread_id_enc IS NOT NULL
          AND t.attention_key IN ('act_soon','review','unknown')
          AND NOT EXISTS (SELECT 1 FROM agent_email_running_report_v1 r
            WHERE r.owner_user_id=t.owner_user_id AND r.connection_id=t.connection_id AND r.grant_key=t.grant_key)
        LIMIT 1");
    $nowMs = $now->getTimestamp()*1000+999;
    $query->execute([...$bound,$nowMs-VP3_GMAIL_INBOX_SYNC_WINDOW_MS_V1,$nowMs]);
    return $query->fetchColumn() !== false;
}

/** Advance one recent-mail page and one thread through the existing owner-scoped worker leases. */
function agent_connection_gmail_inbox_analyze_recent_v1(PDO $pdo,array $user,int $agentId,int $conversationId,
    ?callable $http=null,?callable $model=null,?string $unseededRevision=null): void
{
    vp3_specialist_runtime_assert_v1($pdo,$user,'gmail');
    if ($pdo->inTransaction()) throw new LogicException('Inbox analysis cannot start inside a transaction.');
    require_once __DIR__.'/agent-connection-gmail-inbox-chat-delivery-v1.php';
    $scheduled = agent_commerce_atomic_pa2($pdo,static function () use ($pdo,$user,$agentId,$conversationId,$unseededRevision): ?array {
        $scope = agent_connection_gmail_inbox_bound_scope_v1($pdo,$user,true);
        if (($scope['state'] ?? '') !== 'ready' || empty($scope['provider_ready']) || $scope['generation'] === null
            || !agent_email_running_report_enabled_v1($scope['policy'])
            || $conversationId < 1 || !agent_connection_gmail_inbox_chat_target_v1($pdo,$scope,$agentId,$conversationId,true)) {
            throw new RuntimeException('Open a private Agent Chat with Gmail content analysis enabled.',403);
        }
        $policy = $scope['policy'];
        if (!agent_email_running_report_ready_v1($pdo) || !agent_connection_gmail_inbox_sync_ready_v1($pdo)
            || !agent_connection_gmail_inbox_triage_enabled_v1($pdo,$policy)
            || !agent_connection_gmail_inbox_receipts_ready_v1($pdo) || !agent_connection_gmail_inbox_batches_ready_v1($pdo)) {
            throw new RuntimeException('Gmail content analysis storage is unavailable.',503);
        }
        $now = agent_commerce_time_pa2();
        $sync = agent_connection_gmail_inbox_sync_row_v1($pdo,$policy);
        if ($unseededRevision !== null && (!hash_equals($policy['revision'],$unseededRevision)
            || !agent_connection_gmail_inbox_content_unseeded_v1($pdo,$policy,$sync,new DateTimeImmutable($now,new DateTimeZone('UTC'))))) {
            return null;
        }
        if (($sync['status'] ?? '') === 'pending') {
            return [$policy,is_string($policy['next_check_at']) && $policy['next_check_at'] <= $now];
        }
        if ($policy['last_status'] === 'restart_required') {
            throw new RuntimeException('Gmail Inbox Review needs to be restarted in Connections.',409);
        }
        if (!empty($policy['claim_key']) && (string)$policy['next_check_at'] > $now) return [$policy,false];
        if ($sync !== null) {
            $bound = agent_email_matters_policy_scope_v1($policy);
            $pending = $pdo->prepare('SELECT 1 FROM agent_email_running_report_v1
                WHERE owner_user_id=? AND connection_id=? AND grant_key=? AND due_at IS NOT NULL LIMIT 1');
            $pending->execute($bound);
            if ($pending->fetchColumn() !== false) return [$policy,false];
        }
        $sync = agent_connection_gmail_inbox_sync_start_v1($policy,'catchup',(string)$policy['history_id'],
            (int)floor(microtime(true)*1000)+1);
        agent_connection_gmail_inbox_sync_save_v1($pdo,$policy,$sync);
        $pdo->prepare("UPDATE agent_connection_gmail_inbox_v1 SET next_check_at=?,claim_key=NULL,last_status='waiting'
            WHERE owner_user_id=?")->execute([$now,$scope['owner']]);
        $policy['next_check_at'] = $now;
        $policy['claim_key'] = null;
        return [$policy,true];
    });
    if ($scheduled === null) return;
    [$policy,$runScan] = $scheduled;
    if ($runScan) agent_connection_gmail_inbox_run_due_v1($pdo,$policy,$http,false);
    agent_email_running_report_sweep_v1($pdo,$http,$model,(int)$policy['owner_user_id'],$policy['revision'],false);
}

/** Find due reviews on the Cloud worker. */
function agent_connection_gmail_inbox_sweep_v1(PDO $pdo, int $limit=5, ?callable $http=null): array
{
    $counts = ['processed'=>0,'reviewed'=>0];
    if ($limit<1 || $pdo->inTransaction() || !agent_connection_gmail_inbox_ready_v1($pdo)
        || !agent_connection_gmail_inbox_receipts_ready_v1($pdo)
        || !agent_connection_gmail_inbox_batches_ready_v1($pdo)) return $counts;
    // Look past disabled accounts and changed claims without increasing
    // the number of mailboxes allowed to perform provider work.
    $limit=min($limit,5);
    $due = $pdo->prepare('SELECT p.* FROM agent_connection_gmail_inbox_v1 p
        JOIN users u ON u.id=p.owner_user_id AND u.is_active=1
        WHERE p.enabled=1 AND p.next_check_at<=?
        ORDER BY p.next_check_at,p.owner_user_id LIMIT '.($limit*4));
    $due->execute([agent_commerce_time_pa2()]);
    foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $policy) {
        if ($counts['processed']+($counts['failed']??0)>=$limit) break;
        try{
            $reviewed = agent_connection_gmail_inbox_run_due_v1($pdo,$policy,$http);
        }catch(Throwable $error){
            if($pdo->inTransaction())throw $error;
            $counts['failed']=1+($counts['failed']??0);
            error_log('Gmail scheduled claim failed ('.get_class($error).')');
            continue;
        }
        if ($reviewed === null) continue;
        $counts['processed']++;
        if ($reviewed) $counts['reviewed']++;
    }
    return $counts;
}
