<?php
declare(strict_types=1);

require_once __DIR__.'/agent-connections-v1.php';
require_once __DIR__.'/agent-connection-email-followup-v1.php';
require_once __DIR__.'/agent-worker-health-v1.php';
require_once __DIR__.'/agent-tool-receipts-v1.php';
require_once __DIR__.'/initiative-workbench-v1.php';
require_once __DIR__.'/agent-connection-email-conversation-v1.php';
require_once __DIR__.'/agent-email-composer-v1.php';
require_once __DIR__.'/agent-specialist-native-v1.php';

function agent_connection_email_draft_schema_v1(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_connection_email_drafts_v1 (
        id CHAR(32) NOT NULL PRIMARY KEY,
        owner_user_id INT UNSIGNED NOT NULL,
        agent_id BIGINT NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL,
        user_message_id BIGINT NOT NULL,
        connection_id BIGINT NOT NULL,
        authorization_key VARCHAR(128) NOT NULL,
        account_email VARCHAR(254) NOT NULL,
        recipient VARCHAR(254) NOT NULL,
        message_enc TEXT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'prepared',
        expires_at BIGINT NOT NULL,
        watch_replies SMALLINT NOT NULL DEFAULT 0,
        watch_registered SMALLINT NOT NULL DEFAULT 0,
        sent_message_id VARCHAR(128) NULL,
        UNIQUE (owner_user_id, user_message_id)"
        .($mysql ? ', INDEX idx_connection_email_draft_chat (owner_user_id, conversation_id),
            FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
}

function agent_connection_email_chat_sender_v1(string $input, bool $spoken): string
{
    if ($spoken && !str_contains($input,'@') && preg_match('/\A(.+) at (.+)\z/iu',$input,$parts)) {
        $input = preg_replace('/\s+dot\s+/iu','.',$parts[1].'@'.$parts[2]) ?? $input;
    }
    return agent_connection_gmail_sender_v1($input);
}

function agent_connection_email_chat_plan_v1(string $query, bool $spoken=false): ?array
{
    $query = trim($query);
    $query = preg_replace('/\A(?:please\s+|(?:can|could|would) you\s+)+/iu', '', $query) ?? $query;
    $command = rtrim($query,'.?!');
    if (preg_match('/\Anew(?: gmail)? e-?mail\z/iu',$command)) return ['operation'=>'draft','to'=>'','instruction'=>''];
    $exactReplySuffix = '(?:[.?!]*|: ([^\p{Cc}\p{Zl}\p{Zp}]{1,600}))';
    if (preg_match('/\A(?:(draft) )?reply to gmail follow-up ([1-9][0-9]{0,14})'.$exactReplySuffix.'\z/iu', $query, $match)) {
        $instruction = trim($match[3] ?? '');
        if ($match[1] === '' && $instruction !== '') return null;
        return ['operation'=>'reply','mode'=>$match[1] === '' ? 'manual' : 'draft','instruction'=>$instruction,'followup_id'=>(int)$match[2]];
    }
    if (preg_match('/\A(?:(draft) )?reply to gmail search item ((?-i:[a-f0-9]{2,1500}))'.$exactReplySuffix.'\z/iu', $query, $match)) {
        $instruction = trim($match[3] ?? '');
        if ($match[1] === '' && $instruction !== '') return null;
        return ['operation'=>'reply','mode'=>$match[1] === '' ? 'manual' : 'draft','instruction'=>$instruction,'search_ref'=>$match[2]];
    }
    if (preg_match('/\A(?:(draft) )?reply to gmail matched item ((?-i:[a-f0-9]{64})) ([a-z0-9_-]{1,190}) ((?-i:[a-f0-9]{64}))\z/iu', $command, $match)) {
        return ['operation'=>'reply','mode'=>$match[1] === '' ? 'manual' : 'draft','instruction'=>'',
            'legacy_ref'=>$match[2],'message_id'=>$match[3],'match_token'=>$match[4]];
    }
    if (preg_match('/\A(?:(draft|auto) )?reply to gmail (message|review item) ([a-z0-9_-]{1,190})(?:(?:\s*:\s*| saying )([^\r\n]{1,600}))?\z/iu', $command, $match)) {
        $mode = strtolower($match[1]);
        $reviewItem = strcasecmp($match[2], 'review item') === 0;
        $instruction = trim($match[4] ?? '');
        if (($reviewItem && !preg_match('/\A[a-f0-9]{64}\z/D', $match[3]))
            || ($mode === 'auto' && !$reviewItem) || ($mode !== 'draft' && $instruction !== '')) return null;
        return ['operation'=>'reply', 'mode'=>$mode === '' ? 'manual' : $mode, 'instruction'=>$instruction,
            $reviewItem ? 'item_ref' : 'message_id'=>$match[3]];
    }
    if (preg_match('/\A(?:stop (?:watching|tracking)(?: (?:my )?gmail)?(?: for)?|cancel (?:my )?gmail (?:sender )?watch(?: for)?) (?:e-?mails? )?from\s+(.+)\z/iu',$command,$match)) {
        return ['operation'=>'stop_sender_watch','sender'=>agent_connection_email_chat_sender_v1($match[1],$spoken)];
    }
    if (preg_match('/\A(?:(?:notify|alert|tell) me|let me know) (?:when|if) (?:i (?:get|receive)|there(?: is|\x{2019}s|\x27s))\s+(?:(?:a|an|the) )?(?:new )?(?:(?:gmail )?e-?mail|gmail message) from\s+(.+)\z/iu',$command,$match)
        || preg_match('/\A(?:(?:notify|alert|tell) me|let me know) (?:when|if) (?:a |an |the next )?(?:new )?(?:(?:gmail )?e-?mail|gmail message) arrives from\s+(.+)\z/iu',$command,$match)
        || preg_match('/\A(?:watch|monitor) (?:my )?gmail for\s+(?:(?:the next|a|an) )?(?:new )?(?:e-?mail|message)s? from\s+(.+)\z/iu',$command,$match)) {
        return ['operation'=>'watch_sender','sender'=>agent_connection_email_chat_sender_v1($match[1],$spoken)];
    }
    if (preg_match('/\A(?:find|show|search|filter)\s+(?:(?:me|my)\s+)?(?:gmail(?: inbox)?(?:\s+for)?(?:\s+(?:e-?mails?|messages?))?|(?:inbound )?e-?mails?)\s+from\s+(.+)\z/iu',$command,$match)) {
        return ['operation'=>'search','sender'=>agent_connection_email_chat_sender_v1($match[1],$spoken)];
    }
    if (preg_match('/\A(?:(?:show|find|check)(?: me)? |do i have |are there |what are )?(?:my |any |the )?(unread )?(urgent|important|priority)( unread)? (?:gmail(?: messages?| e-?mails?)?|e-?mails?)( today)?\z/iu', $command, $match)) {
        return ['operation'=>'search','priority'=>strtolower($match[2]),'unread'=>$match[1] !== '' || !empty($match[3]),
            'today'=>!empty($match[4])];
    }
    if (preg_match('/\A(?:gmail search\s*:\s*|search (?:my )?gmail(?: inbox)?(?: for)?\s+)(.{1,500})\z/isu', $query, $match)) {
        return ['operation'=>'search','query'=>trim($match[1])];
    }
    if (preg_match('/\A(?:(?:show|check|read) (?:my )?gmail(?: inbox)?|open (?:my )?gmail inbox)[.?!]?\z/iu', $query)) {
        return ['operation'=>'search','query'=>'in:inbox'];
    }
    if (preg_match('/\A(?:read|show|open) (?:my )?gmail message\s+([a-z0-9_-]{1,128})[.?!]?\z/iu', $query, $match)) {
        return ['operation'=>'read','message_id'=>$match[1]];
    }
    if (!preg_match('/\A(?:(?:draft|write|compose|prepare|send)\s+(?:me\s+)?(?:(?:an?|the)\s+)?(?:new\s+)?(?:gmail\s+)?e-?mail\b|e-?mail(?=\s+[^\s]+@))(?=\s|\z)(.*)\z/isu', $query, $match)) {
        if (preg_match('/\b(?:first|initial)\s+(?:gmail(?:\s+inbox)?|inbox|e-?mail)\s+(?:review|reveiw|scan)\b/iu',$command)) {
            return ['operation'=>'review_status','first_review'=>true];
        }
        if (strcasecmp($command, '/gmail review') === 0
            || preg_match('/\A(?:(?:show|open|read|find)(?: me)? |where (?:is|are) )?(?:my |the )?(?:latest |last )?(?:gmail(?: inbox)?|inbox|e-?mail) (?:review|scan|updates?)(?: results?| report)?\z/iu',$command)) {
            return ['operation'=>'review_status'];
        }
        return null;
    }
    $request = trim($match[1]);
    if ($request !== '' && !preg_match('/\A(?:to\s+|[^\s]+@|(?:about|for|saying|with|asking|telling)\b)/iu', $request)) return null;
    if (!preg_match('/\A(?:to\s+)?([^\s,;<>]+@[^\s,;<>]+?)(?=[\s,;]|\z)(.*)\z/su', $request, $target)
        || !filter_var($target[1], FILTER_VALIDATE_EMAIL) || strlen($target[1]) > 254) {
        return ['operation'=>'draft','to'=>'','instruction'=>preg_match('/\A(?:about|for|saying|with|asking|telling)\b/iu',$request) ? $request : ''];
    }
    $instruction = ltrim($target[2], " \t\n\r,;");
    if (preg_match('/\A(?:(?:and|or)\s+)?(?:(?:cc|bcc|copy)\b\s*:?\s*(?:to\s+)?)?<?([^\s,;<>]+@[^\s,;<>]+)(?=[\s,;>]|\z)/iu', $instruction, $extra)
        && filter_var(rtrim($extra[1], '.?!'), FILTER_VALIDATE_EMAIL)) {
        return ['operation'=>'draft','to'=>'','instruction'=>''];
    }
    if (preg_match('/\A(?:subject|subject line):[\t ]*([^\r\n]+)\R(?:body|message):[\t ]*(.*)\z/isu', $instruction, $exact)) {
        return ['operation'=>'draft','to'=>$target[1],'subject'=>trim($exact[1]),'body'=>trim($exact[2]),'instruction'=>''];
    }
    return ['operation'=>'draft','to'=>$target[1],'instruction'=>$instruction];
}

function agent_connection_email_chat_text_v1(mixed $value, int $limit, bool $multiline=false): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Enter a valid subject and message.');
    }
    $value = str_replace(["\r\n","\r"], "\n", trim($value));
    $invalid = $multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
    if ($value === '' || mb_strlen($value) > $limit || preg_match($invalid, $value)) {
        throw new InvalidArgumentException('Use a subject of up to 200 characters and a message of up to 6,000 characters.');
    }
    return $value;
}

function agent_connection_email_chat_priority_v1(PDO $pdo, array $user, array $plan, string $accessToken, ?callable $http, ?string $timezone): array
{
    if ($timezone === null || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
        $timezone = function_exists('user_calendar_default_timezone_v1300') ? user_calendar_default_timezone_v1300($pdo, $user) : 'UTC';
    }
    $zone = new DateTimeZone($timezone);
    $today = $plan['today'] ? new DateTimeImmutable('today', $zone) : null;
    $start = $today?->getTimestamp() ?? 0;
    $end = $today?->modify('+1 day')->getTimestamp() ?? PHP_INT_MAX;
    $query = 'in:inbox'.($plan['unread'] ? ' is:unread' : '');
    if ($today) $query .= ' after:'.($start - 1).' before:'.$end;
    $subjectSignals = $plan['priority'] === 'important' ? ['important'] : AGENT_CONNECTION_GMAIL_PRIORITY_PHRASES_V1;
    $terms = ['is:important'];
    foreach ($subjectSignals as $phrase) $terms[] = 'subject:"'.$phrase.'"';
    $query .= ' {'.implode(' ', $terms).'}';
    $scope = ($plan['unread'] ? 'Unread Gmail inbox' : 'Gmail inbox').($today ? ' today ('.$zone->getName().')' : '');
    $messages = [];
    foreach (agent_connection_gmail_search_v1($accessToken, $query, 5, $http) as $mail) {
        $received = intdiv($mail['received_at_ms'], 1000);
        if (!in_array('INBOX', $mail['labels'], true) || ($plan['unread'] && !in_array('UNREAD', $mail['labels'], true))
            || ($today && ($received < $start || $received >= $end))) continue;
        $signals = in_array('IMPORTANT', $mail['labels'], true) ? ['Gmail marked this Important'] : [];
        foreach (array_intersect(agent_connection_gmail_subject_priority_signals_v1($mail['subject']), $subjectSignals) as $phrase) {
            $signals[] = 'Subject says “'.$phrase.'”';
        }
        if (!$signals) continue;
        $messages[] = ['mail'=>$mail, 'signals'=>implode(' · ', $signals), 'received'=>$received > 0
            ? (new DateTimeImmutable('@'.$received))->setTimezone($zone)->format('M j, Y g:i A T') : ''];
    }
    return ['scope'=>$scope, 'matches'=>$messages];
}

function agent_connection_email_chat_compose_v1(PDO $pdo, array $user, int $agentId, array $plan): array
{
    // AI composition now runs only from a persisted owner-authorized writing
    // lease. This compatibility helper validates exact user-supplied wording.
    if (!isset($plan['subject'])) {
        throw new DomainException('Save an email draft before asking the Email Specialist to write it.',409);
    }
    return [
        'subject'=>agent_connection_email_chat_text_v1($plan['subject'],200),
        'body'=>agent_connection_email_chat_text_v1($plan['body'] ?? null,6000,true),
    ];
}

function agent_connection_email_chat_authority_v1(PDO $pdo, array $user, array $principal, int $conversationId, ?callable $authority=null): array
{
    if ($conversationId < 1 || !knowledge_retrieval_v162_owner_session($user, $principal)
        || vp3_participant_scope_v1() !== null) {
        throw new DomainException('Use your private Agent Chat to access Gmail.', 403);
    }
    $live = vp3_capability_live_user_v1($pdo, $user, $principal, ['conversation_id'=>$conversationId], $authority);
    if (!has_permission('account.access', $live)) throw new DomainException('Account access changed. Reopen Chat.', 403);
    return $live;
}

function agent_connection_email_chat_record_v1(int $owner, int $connectionId, string $capability, ?string $expectedGrant=null): array
{
    $connection = agent_connections_record_v1($owner, $connectionId);
    if (!$connection || ($connection['status']??'') !== 'connected' || empty($connection['permissions'][$capability])
        || !is_string($connection['authorization_key']??null) || $connection['authorization_key'] === ''
        || ($expectedGrant !== null && !hash_equals($connection['authorization_key'], $expectedGrant))) {
        throw new DomainException('Gmail permissions changed. Check the account in Connections.', 409);
    }
    return $connection;
}

/** Bind a private Gmail result to its exact live mailbox and Chat without exposing the provider ID. */
function agent_connection_email_chat_search_ref_v1(int $owner, int $agent, int $conversation, int $connection, string $grant, string $id): string
{
    if (agent_connection_gmail_id_v1($id) !== $id || $id === '') throw new DomainException('Gmail returned an unavailable message.',502);
    $ref = bin2hex(ai_encrypt_secret(json_encode(['gmail-search-v1',$owner,$agent,$conversation,$connection,$grant,$id,time()+900],JSON_THROW_ON_ERROR)));
    if (strlen($ref)>1500) throw new DomainException('Gmail returned an unavailable message reference.',502);
    return $ref;
}

function agent_connection_email_chat_search_item_v1(PDO $pdo, int $owner, int $agent, int $conversation, string $ref): array
{
    if (strlen($ref)%2 !== 0 || !preg_match('/\A[a-f0-9]{2,1500}\z/D',$ref)) throw new DomainException('Choose a Gmail search result.',422);
    $item = json_decode(ai_decrypt_secret(hex2bin($ref)),true);
    if (!is_array($item) || !array_is_list($item) || count($item)!==8) throw new DomainException('This Gmail result is unavailable. Search again.',404);
    [$version,$userId,$agentId,$chatId,$connection,$grant,$id,$expires] = $item;
    if ($version !== 'gmail-search-v1' || $userId !== $owner || $agentId !== $agent || $chatId !== $conversation
        || !is_int($connection) || $connection < 1 || !is_string($grant) || $grant === '' || agent_connection_gmail_id_v1($id) === ''
        || !is_int($expires) || $expires <= time()) {
        throw new DomainException('This Gmail result is unavailable. Search again.',404);
    }
    agent_connections_require_grant_v1($pdo,$owner,$connection,'read',$grant);
    return ['message_id'=>$id,'connection_id'=>$connection,'authorization_key'=>$grant];
}

function agent_connection_email_chat_open_search_v1(PDO $pdo, array $user, array $principal, int $conversation, string $ref, ?callable $http=null): array
{
    $live = agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversation);
    $owner = (int)$live['id'];
    $agent = (int)($principal['agent_id']??0);
    $item = agent_connection_email_chat_search_item_v1($pdo,$owner,$agent,$conversation,$ref);
    $access = agent_connections_access_v1($owner,$item['connection_id'],'read',$http,$item['authorization_key']);
    $raw = agent_connection_gmail_get_v1($access['access_token'],$item['message_id'],true,$http);
    $message = agent_connection_gmail_read_message_v1($raw,true);
    require_once __DIR__.'/agent-gmail-documents-v1.php';
    $documents=agent_gmail_document_source_v1($pdo,$live,$item['connection_id'],$item['authorization_key'],$raw);
    agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversation);
    $current = agent_connection_email_chat_record_v1($owner,$item['connection_id'],'read',$item['authorization_key']);
    return ['subject'=>$message['subject'],'from'=>$message['from'],'body'=>mb_substr($message['body'],0,6000),
        'can_reply'=>!empty($current['permissions']['send']) && !array_intersect($message['labels'],['SENT','DRAFT','SPAM','TRASH'])]
        + (isset($message['display']) ? ['display'=>$message['display']] : []) + $documents;
}

function agent_connection_email_chat_view_v1(array $result, string $answer, array $context): array
{
    if (empty($result['email_private_read_v1'])) return [$answer, $context];
    $context['skip_brain_archive'] = true;
    $context['sources'] = [];
    if (!empty($result['gmail_reply_offer_v1'])) {
        $context['gmail_reply_offer_v1'] = $result['gmail_reply_offer_v1'];
        $context['gmail_conversation_offer'] = true;
        return ['I opened the email privately. Want me to draft a reply?', $context];
    }
    return ['A private Gmail result was displayed for this turn.', $context];
}

function agent_connection_email_inbox_review_chat_v1(PDO $pdo, array $user, bool $firstReview): array
{
    require_once __DIR__.'/agent-connection-gmail-inbox-initial-v1.php';
    $view = agent_connection_gmail_inbox_initial_view_v1($pdo, $user, includeChatResult: true);
    $latestDelivery = $firstReview ? null : ($view['inbox_updates']['latest'] ?? null);
    if ($latestDelivery !== null) {
        return [
            'handled'=>true,
            'answer'=>'Your latest Gmail inbox update is ready in Chat.',
            'actions'=>[['type'=>'open_url','label'=>'View latest Gmail update in Chat',
                'url'=>url('/chat.php?agent='.($latestDelivery['agent_id'] ?: 'system').'&conversation_id='.$latestDelivery['conversation_id'].'&message_id='.$latestDelivery['message_id'])]],
            'sources'=>[],
            'email_private_read_v1'=>true,
            'tool_receipt'=>vp3_tool_receipt_v1('email.read','review_status','read_complete'),
        ];
    }
    $state = $view['state'];
    $answer = match ($state) {
        'ready' => 'Your '.$view['days'].'-day first Gmail review is ready.',
        'queued' => 'Your first Gmail review is queued.',
        'working' => 'Your first Gmail review is running.',
        'failed' => 'Your first Gmail review did not complete. Open Inbox Review to retry.',
        'needs_start' => 'There is no saved first Gmail review. Choose a date range and select Start first review in Connections.',
        'disabled' => 'Inbox Review is off or Gmail access is unavailable. Check your Gmail settings in Connections.',
        default => 'I couldn’t verify your first Gmail review. Check the Gmail connection in Connections.',
    };
    $private = $state === 'ready';
    if ($private) {
        $count = $view['total'];
        $answer .= $count === 0 ? ' No inbox messages matched your settings.'
            : ' It found '.$count.' matching inbox '.($count === 1 ? 'message.' : 'messages.');
        if ($view['truncated']) $answer .= ' The review reached its scan limit.';
        $result = $view['chat_result'];
        if ($result['summary'] !== '') $answer .= "\n\n".$result['summary'];
        if (isset($result['latest'])) {
            $latest = $result['latest'];
            $answer .= "\n\n".'Your latest saved inbox update reviewed '.$latest['total'].' messages, with '
                .$latest['important'].' marked important and '.$latest['replies'].' replies.';
        }
    }
    [$status, $reason] = match ($state) {
        'ready', 'queued', 'working' => ['read_complete',''],
        'needs_start' => ['no_matches',''],
        'disabled' => ['blocked','setup_required'],
        default => ['failed','check_failed'],
    };
    $delivery = $private ? agent_connection_gmail_inbox_chat_delivery_current_v1($pdo,$user) : null;
    $action = $delivery ? ['type'=>'open_url','label'=>'View Gmail review in Chat',
        'url'=>url('/chat.php?agent='.($delivery['agent_id'] ?: 'system').'&conversation_id='.$delivery['conversation_id'].'&message_id='.$delivery['message_id'])]
        : ['type'=>'open_url','url'=>url('/connections.php?app=gmail#gmail-inbox-review'),
            'label'=>$private ? 'Open saved Gmail report' : 'Open Inbox Review'];
    return [
        'handled'=>true,
        'answer'=>$answer,
        'actions'=>[$action],
        'sources'=>[],
        'email_private_read_v1'=>$private,
        'tool_receipt'=>vp3_tool_receipt_v1('email.read','review_status',$status,$reason),
    ];
}

function agent_connection_email_chat_v1(PDO $pdo, array $user, array $principal, string $query, int $conversationId, int $userMessageId,
    ?callable $authority=null, bool $voice=false, ?callable $http=null, ?callable $replyModel=null, bool $privateVoiceSurface=false,
    ?string $timezone=null, ?array $offer=null): ?array
{
    $plan = agent_connection_email_chat_plan_v1($query,$voice);
    if (($plan === null && $offer === null) || !knowledge_retrieval_v162_owner_session($user, $principal) || vp3_participant_scope_v1() !== null) return null;
    $result = ['handled'=>true,'actions'=>[],'sources'=>[]];
    if ($plan === null) {
        try {
            if ($voice && !$privateVoiceSurface) throw new DomainException('Open the private Agent Chat to use this email offer.',403);
            $live = agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversationId,$authority);
            $plan = agent_connection_email_offer_resolve_v1($pdo,$live,$principal,$conversationId,$userMessageId,$offer);
        } catch (Throwable $error) {
            return $result + [
                'answer'=>$error instanceof DomainException ? $error->getMessage() : 'I couldn’t verify the email offer. Open the exact Gmail item to continue.',
                'tool_receipt'=>vp3_tool_receipt_v1('email.read','read','blocked','scope_restricted'),
            ];
        }
    }
    $operation = $plan['operation'];
    $senderWatch = in_array($operation,['watch_sender','stop_sender_watch'],true);
    $preparing = in_array($operation, ['draft','reply'], true);
    $auto = $operation === 'reply' && $plan['mode'] === 'auto';
    $capability = $senderWatch ? 'email.followups' : ($preparing ? 'email.send' : 'email.read');
    $receiptOperation = $auto ? 'send' : ($preparing ? 'prepare' : ($operation === 'read_offer' ? 'read' : $operation));
    $receipt = static fn(string $status, string $reason='', int $count=0): array =>
        vp3_tool_receipt_v1($capability, $receiptOperation, $status, $reason, 0, $count);
    try {
        $live = agent_connection_email_chat_authority_v1($pdo, $user, $principal, $conversationId, $authority);
        if ($operation === 'review_status') {
            return agent_connection_email_inbox_review_chat_v1($pdo, $live, !empty($plan['first_review']));
        }
        $owner = (int)$live['id'];
        $agent = (int)($principal['agent_id']??0);
        if ($voice && !$privateVoiceSurface && $capability === 'email.read') {
            return $result + ['answer'=>'Enter that Gmail read in typed Chat to display the private result.',
                'tool_receipt'=>$receipt('blocked','scope_restricted')];
        }
        if (isset($plan['sender']) && $plan['sender'] === '') {
            return $result + ['answer'=>'Give me one exact sender email address, such as sender@example.com.','tool_receipt'=>$receipt('clarification_required')];
        }
        if ($senderWatch && !agent_connection_email_sender_watch_ready_v1($pdo)) {
            return $result + ['answer'=>'Run Database Upgrade to manage Gmail sender watches.','tool_receipt'=>$receipt('blocked','upgrade_required')];
        }
        if ($operation === 'stop_sender_watch') {
            $stopped = agent_connection_email_sender_watch_stop_v1($pdo,$owner,$agent,$conversationId,$userMessageId,$plan['sender']);
            return $result + ['answer'=>$stopped ? 'I stopped the Gmail sender watch in this Chat.' : 'There is no active Gmail watch for that sender in this Chat.',
                'tool_receipt'=>$receipt($stopped ? 'completed' : 'no_matches','',$stopped)];
        }
        $summary = agent_connections_summary_v1($owner);
        if (empty($summary['schema_ready'])) {
            return $result + ['answer'=>'Run Database Upgrade to use Gmail in Chat.','tool_receipt'=>$receipt('blocked','upgrade_required')];
        }
        if (empty($summary['provider_ready'])) {
            return $result + ['answer'=>'Gmail is unavailable on this site. Check Connections for its current status.','tool_receipt'=>$receipt('blocked','provider_unavailable')];
        }
        $connection = $summary['connection']??null;
        $permission = $senderWatch ? 'followups' : ($preparing ? 'send' : 'read');
        if (!$connection || empty($connection['permissions'][$permission]) || ($connection['status']??'') !== 'connected') {
            $needed = match ($permission) {'send'=>'reviewed send','followups'=>'mail reading and background watches',default=>'mail reading'};
            return array_replace($result, [
                'answer'=>'Open Connections and connect Gmail with '.$needed.' enabled.',
                'actions'=>[['type'=>'open_url','url'=>url('/connections.php'),'label'=>'Open Connections']],
                'tool_receipt'=>$receipt('blocked', 'setup_required'),
            ]);
        }
        $connectionId = (int)$connection['id'];
        $connection = agent_connection_email_chat_record_v1($owner, $connectionId, $permission);
        $grant = $connection['authorization_key'];
        if ($senderWatch) {
            $active = agent_connection_email_sender_watch_register_v1($pdo,$owner,$agent,$conversationId,$userMessageId,$connectionId,$grant,$plan['sender']);
            $answer = 'This Gmail sender watch already ended. Ask again to start a new watch.';
            if ($active) {
                $answer = 'I saved a 30-day watch for the next new Gmail message from that sender. The VP3 Cloud worker checks for a match and alerts you here and in Notifications.';
                if ((agent_worker_health_read_v1()['state']??'') !== 'fresh') $answer .= ' This site hasn’t reported a recent worker run.';
                $answer .= ' To cancel, say “Stop watching Gmail for emails from” followed by the address.';
            }
            return $result + ['answer'=>$answer,
                'tool_receipt'=>$receipt($active ? 'completed' : 'no_matches','',$active ? 1 : 0)];
        }
        if ($operation === 'read_offer') {
            $mail = agent_connection_gmail_inbox_open_item_v1($pdo,$live,$plan['item_ref'],$http);
            agent_connection_email_chat_authority_v1($pdo,$live,$principal,$conversationId,$authority);
            $current = agent_connection_email_chat_record_v1($owner,$connectionId,'read',$grant);
            $answer = trim(($mail['subject'] ?: '(No subject)')."\nFrom: ".$mail['from']."\n\n".$mail['body']);
            $replyOffer = !empty($current['permissions']['send']) && empty($mail['answered_in_gmail'])
                ? ['gmail_reply_offer_v1'=>['offer_message_id'=>$plan['offer_message_id']]] : [];
            if ($replyOffer) $answer .= "\n\nWant me to draft a reply?";
            if (!empty($mail['answered_in_gmail'])) $answer .= "\n\nYou already replied to this message in Gmail.";
            $presentation = isset($mail['display']) ? ['gmail_message_display_v1'=>[
                'subject'=>$mail['subject'],'from'=>$mail['from'],'body'=>$mail['body'],'display'=>$mail['display'],'capture_source'=>$mail['capture_source']??null,
                'answered_in_gmail'=>!empty($mail['answered_in_gmail'])]] : [];
            return $result + $replyOffer + $presentation + ['answer'=>$answer,'email_private_read_v1'=>true,
                'gmail_local_read_aloud'=>$voice && !empty($plan['read_aloud']),
                'tool_receipt'=>$receipt('read_complete','',1)];
        }
        if (!$preparing) {
            $access = agent_connections_access_v1($owner, $connectionId, 'read', $http, $grant);
            $presentation = [];
            $actions = [];
            $refs = [];
            $addAction = static function (array $mail, string $label) use (&$actions,&$refs,$owner,$agent,$conversationId,$connectionId,$grant): void {
                $ref = agent_connection_email_chat_search_ref_v1($owner,$agent,$conversationId,$connectionId,$grant,$mail['message_id']);
                $refs[$ref] = $label;
                $actions[] = ['type'=>'gmail_message','item_ref'=>$ref,'label'=>$label,'conversation_id'=>$conversationId];
            };
            if (isset($plan['priority'])) {
                $priority = agent_connection_email_chat_priority_v1($pdo, $live, $plan, $access['access_token'], $http, $timezone);
                $lines = [];
                foreach ($priority['matches'] as $match) {
                    $mail = $match['mail'];
                    $lines[] = ($mail['subject'] ?: '(No subject)')."\nFrom: ".$mail['from']
                        .($match['received'] ? "\nReceived: ".$match['received'] : '')."\n".$match['signals'];
                    $addAction($mail, 'Open result '.count($lines));
                }
                $count = count($lines);
                $answer = $priority['scope'].($lines
                    ? "\nPossible priorities from labels and subject lines\n\n".implode("\n\n", $lines)
                        ."\n\nOpen a result to read the exact email or start a reply."
                    : "\nI found no matches among the latest Gmail search results.");
            } elseif ($operation === 'search') {
                $messages = isset($plan['sender'])
                    ? agent_connection_gmail_search_sender_v1($access['access_token'],$plan['sender'],5,$http)
                    : agent_connection_gmail_search_v1($access['access_token'],$plan['query'],5,$http);
                $lines = [];
                foreach ($messages as $mail) {
                    $lines[] = trim(($mail['subject']?:'(No subject)')."\n".'From: '.$mail['from']."\n".'Gmail message ID: '.$mail['message_id']);
                    $addAction($mail,'Open result '.count($lines));
                }
                $answer = $lines ? implode("\n\n", $lines)."\n\nSelect a result to open the exact email." : 'Gmail returned no messages for that search.';
                $count = count($lines);
            } else {
                $mail = agent_connection_gmail_read_v1($access['access_token'], $plan['message_id'], $http, true);
                require_once __DIR__.'/gmail-email-capture-source-v1.php';
                $capture=gmail_email_capture_source_v1($pdo,$live,$connectionId,$grant,$mail);
                if (isset($mail['display'])) $presentation = ['gmail_message_display_v1'=>[
                    'subject'=>$mail['subject'],'from'=>$mail['from'],'body'=>mb_substr($mail['body'],0,6000),'display'=>$mail['display'],'capture_source'=>$capture]];
                $answer = trim(($mail['subject']?:'(No subject)')."\n".'From: '.$mail['from']."\n\n".mb_substr($mail['body'], 0, 6000));
                $addAction($mail,'Open email');
                $count = 1;
            }
            agent_connection_email_chat_authority_v1($pdo, $live, $principal, $conversationId, $authority);
            agent_connection_email_chat_record_v1($owner, $connectionId, 'read', $grant);
            if (!agent_connection_gmail_ready_v1()) {
                throw new DomainException('Gmail became unavailable while loading the private result.',403);
            }
            $GLOBALS['vp3_gmail_message_refs_v1'] = ['owner'=>$owner,'agent'=>$agent,'conversation'=>$conversationId,'refs'=>$refs];
            return array_replace($result,$presentation,['answer'=>$answer,'actions'=>$actions,'email_private_read_v1'=>true,
                'tool_receipt'=>$receipt($count ? 'read_complete' : 'no_matches', '', $count)]);
        }
        if (!table_exists('agent_connection_email_drafts_v1')) {
            return $result + ['answer'=>'Run Database Upgrade to prepare Gmail drafts in Chat.','tool_receipt'=>$receipt('blocked','upgrade_required')];
        }
        if ($operation === 'reply') {
            return agent_connection_email_chat_reply_v1($pdo,$live,$principal,$conversationId,$userMessageId,$plan,$connection,$authority,$http,$replyModel);
        }
        if ($userMessageId < 1) throw new DomainException('Use a saved Agent Chat to review an email.', 422);
        if (!isset($plan['subject'])) {
            $prepared = agent_email_composer_create_v1($pdo,$live,$principal,$conversationId,[
                'request_id'=>substr(hash('sha256','chat-email:'.$owner.':'.$userMessageId),0,32),'to'=>$plan['to'],
            ],bin2hex(random_bytes(32)),$userMessageId,$plan['instruction']);
            $writing = $prepared['status'] === 'write_queued';
            $GLOBALS['vp3_chat_email_review_v1'] = ['owner'=>$owner,'id'=>$prepared['id'],'conversation_id'=>$conversationId,'writing'=>$writing];
            return array_replace($result,[
                'answer'=>$writing ? 'I opened a saved email draft. The Email Specialist will prepare the wording for your review.'
                    : 'I opened a saved email draft. Add the recipient, subject, and message in the composer.',
                'actions'=>[['type'=>'email_review','id'=>$prepared['id'],'conversation_id'=>$conversationId,'writing'=>$writing]],
                'tool_receipt'=>$receipt('clarification_required','confirmation_required'),
            ]);
        }
        $draft = agent_connection_email_chat_compose_v1($pdo, $live, $agent, $plan);
        agent_connection_email_chat_authority_v1($pdo, $live, $principal, $conversationId, $authority);
        $connection = agent_connection_email_chat_record_v1($owner, $connectionId, 'send', $grant);
        $id = bin2hex(random_bytes(16));
        $message = ai_encrypt_secret(json_encode($draft, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $stmt = $pdo->prepare('INSERT INTO agent_connection_email_drafts_v1
            (id,owner_user_id,agent_id,conversation_id,user_message_id,connection_id,authorization_key,account_email,recipient,message_enc,expires_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$id,$owner,$agent,$conversationId,$userMessageId,$connectionId,$grant,$connection['account_email'],$plan['to'],$message,time()+86400]);
        $GLOBALS['vp3_chat_email_review_v1'] = ['owner'=>$owner,'id'=>$id,'conversation_id'=>$conversationId];
        return array_replace($result, [
            'answer'=>'I drafted the email. Review the sender, recipient, subject, and message before approving the send.',
            'actions'=>[['type'=>'email_review','id'=>$id]],
            'tool_receipt'=>$receipt('clarification_required','confirmation_required'),
        ]);
    } catch (Throwable $error) {
        $status = in_array((int)$error->getCode(), [403,404,409], true) ? 'blocked' : 'failed';
        return $result + [
            'answer'=>($error instanceof DomainException || $error instanceof AgentConnectionExceptionV1) ? $error->getMessage() : 'I couldn’t verify the Gmail request. Check the connection or try again.',
            'tool_receipt'=>$receipt($status, $status === 'blocked' ? 'permission_denied' : 'check_failed'),
        ];
    }
}

function agent_connection_email_chat_answered_v1(PDO $pdo,array $user,int $connectionId,string $grant,string $message): bool
{
    require_once __DIR__.'/agent-connection-gmail-inbox-initial-v1.php';
    $scope = agent_connection_gmail_inbox_initial_scope_v1($pdo,$user);
    return $scope['state'] === 'ready' && (int)$scope['policy']['connection_id'] === $connectionId
        && hash_equals($scope['policy']['authorization_key'],$grant)
        && isset(agent_connection_gmail_inbox_answered_messages_v1($pdo,$scope,[$message])[$message]);
}

function agent_connection_email_chat_reply_v1(PDO $pdo, array $user, array $principal, int $conversation,
    int $userMessage, array $plan, array $connection, ?callable $authority, ?callable $http, ?callable $replyModel): array
{
    if ($userMessage < 1) throw new DomainException('Use a saved Agent Chat to prepare a Gmail reply.', 422);
    $owner = (int)$user['id'];
    $agent = (int)($principal['agent_id'] ?? 0);
    $connectionId = (int)$connection['id'];
    $grant = $connection['authorization_key'];
    $auto = $plan['mode'] === 'auto';
    $compose = $plan['mode'] !== 'manual';
    if (isset($plan['followup_id']) || isset($plan['search_ref'])) {
        $item = isset($plan['followup_id']) ? agent_connection_email_followup_message_v1($pdo,$owner,$agent,$conversation,$plan['followup_id'])
            : agent_connection_email_chat_search_item_v1($pdo,$owner,$agent,$conversation,$plan['search_ref']);
        if ($auto || $item['connection_id'] !== $connectionId || !hash_equals($grant,$item['authorization_key'])) {
            throw new DomainException('That Gmail message belongs to a different connection.',409);
        }
        $message = $item['message_id'];
    } elseif (isset($plan['legacy_ref'])) {
        require_once __DIR__.'/agent-connection-gmail-inbox-initial-v1.php';
        $match = agent_connection_gmail_inbox_match_item_v1($pdo,$user,$plan['legacy_ref'],$plan['message_id'],$plan['match_token']);
        if ($auto || (int)$match['policy']['connection_id'] !== $connectionId || !hash_equals($grant,$match['policy']['authorization_key'])) {
            throw new DomainException('That Gmail match belongs to a different connection.',409);
        }
        $message = $plan['message_id'];
    } elseif (isset($plan['item_ref'])) {
        require_once __DIR__.'/agent-connection-gmail-inbox-initial-v1.php';
        $item = agent_connection_gmail_inbox_item_v1($pdo,$user,$plan['item_ref']);
        if ($item['connection_id'] !== $connectionId || !hash_equals($grant,$item['authorization_key'])) {
            throw new DomainException('That saved review item belongs to a different Gmail connection.', 409);
        }
        $message = $item['message_id'];
    } else {
        $message = $plan['message_id'];
    }
    $mailbox = agent_connections_require_grant_v1($pdo,$owner,$connectionId,'reply',$grant);
    if ($mailbox['external_account_id'] === '') throw new DomainException('Gmail mailbox identity could not be verified.',409);
    // An OAuth reconnect to the same mailbox must not duplicate a possibly
    // dispatched reply. Drafts for manual review stay tied to the saved turn.
    $identity = $auto ? ['auto',$owner,$mailbox['external_account_id'],$message] : ['review',$owner,$userMessage];
    $id = substr(hash('sha256', 'vp3-gmail-reply-v1:'.json_encode($identity,JSON_THROW_ON_ERROR)),0,32);
    $lookup = $pdo->prepare('SELECT * FROM agent_connection_email_drafts_v1 WHERE id=? AND owner_user_id=?');
    $readDraft = static function () use ($lookup,$id,$owner): ?array {
        $lookup->execute([$id,$owner]);
        return $lookup->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $existing = $readDraft();
    $answered = static fn(): bool => agent_connection_email_chat_answered_v1($pdo,$user,$connectionId,$grant,$message);
    $alreadyReplied = static fn(): array => ['handled'=>true,'actions'=>[],'sources'=>[],
        'answer'=>'You already replied to this message in Gmail. You can still open the original or ask me to write a new email.',
        'tool_receipt'=>vp3_tool_receipt_v1('email.send','prepare','blocked')];
    // A receipt may already exist for an automatic dispatch. Its normal replay must still reconcile.
    if (!($auto && in_array($existing['status']??null,['sending','sent'],true)) && $answered()) return $alreadyReplied();
    if ($existing !== null) {
        return agent_connection_email_chat_reply_result_v1($pdo,$existing,$conversation,$auto,$grant,$http);
    }
    $access = agent_connections_access_v1($owner,$connectionId,'read',$http,$grant);
    $source = agent_connection_gmail_reply_source_v1($access['access_token'],$message,$connection['account_email'],false,$http);
    $live = agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversation,$authority);
    agent_connections_require_grant_v1($pdo,$owner,$connectionId,'reply',$grant);
    if ($answered()) return $alreadyReplied();
    $payload = ['subject'=>$source['subject'],'body'=>'','reply'=>$source['reply']];
    if ($auto) {
        require_once __DIR__.'/agent-connection-gmail-autosend-v1.php';
        $payload['auto_revision'] = agent_connection_gmail_autosend_authorize_v1($pdo,$live,$connectionId,$grant,$source['to']);
    }
    if ($compose && !$auto) $payload['write'] = agent_connection_email_chat_write_request_v1('compose',$plan['instruction'],$pdo,$live);
    $encoded = ai_encrypt_secret(json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $insert = $pdo->prepare('INSERT INTO agent_connection_email_drafts_v1
        (id,owner_user_id,agent_id,conversation_id,user_message_id,connection_id,authorization_key,account_email,recipient,message_enc,status,expires_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    try {
        $insert->execute([$id,$owner,$agent,$conversation,$userMessage,$connectionId,$grant,$connection['account_email'],
            $source['to'],$encoded,$auto ? 'drafting' : ($compose ? 'write_queued' : 'prepared'),time()+86400]);
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000' || ($existing = $readDraft()) === null) throw $e;
        return agent_connection_email_chat_reply_result_v1($pdo,$existing,$conversation,$auto,$grant,$http);
    }
    if (!$compose) return agent_connection_email_chat_reply_result_v1($pdo,$readDraft(),$conversation,false,$grant,$http);
    if (!$auto) {
        $draft = $readDraft();
        if ($replyModel !== null) $draft = agent_connection_email_chat_advance_write_v1($pdo,$live,$principal,$conversation,$draft,$authority,$http,$replyModel);
        return agent_connection_email_chat_reply_result_v1($pdo,$draft,$conversation,false,$grant,$http);
    }

    $current = static function () use ($pdo,$user,$principal,$conversation,$authority,$owner,$connectionId,$grant,$source,$payload,$readDraft): bool {
        $draft = $readDraft();
        if (($draft['status'] ?? '') !== 'drafting' || (int)$draft['expires_at'] <= time()) return false;
        $live = agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversation,$authority);
        agent_connections_require_grant_v1($pdo,$owner,$connectionId,'reply',$grant);
        if (isset($payload['auto_revision'])) {
            agent_connection_gmail_autosend_authorize_v1($pdo,$live,$connectionId,$grant,$source['to'],$payload['auto_revision']);
        }
        return true;
    };
    try {
        if (!$current()) throw new DomainException('The Gmail reply request is no longer current.',409);
        $full = agent_connection_gmail_reply_source_v1($access['access_token'],$message,$connection['account_email'],true,$http);
        if (array_diff_key($full,['body'=>true]) !== $source) {
            throw new DomainException('The original Gmail reply address or thread changed. Open the message again.',409);
        }
        if (!$current()) throw new DomainException('The Gmail reply request is no longer current.',409);
        $soulUsed = [];
        $payload['body'] = agent_connection_email_chat_reply_body_v1($pdo,$live,$agent,$conversation,$id,$plan,$full,$current,$replyModel,$soulUsed);
        $payload = $soulUsed + $payload;
        if (!$current()) throw new DomainException('The Gmail reply request is no longer current.',409);
        $status = $auto ? ($payload['body'] === '' ? 'failed' : 'sending') : 'prepared';
        $watch = $auto && $status === 'sending' && agent_connection_email_chat_watch_allowed_v1(
            agent_connection_email_chat_record_v1($owner,$connectionId,'send',$grant));
        $finish = $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET message_enc=?,status=?,watch_replies=?
            WHERE id=? AND owner_user_id=? AND status='drafting' AND message_enc=?");
        $finish->execute([ai_encrypt_secret(json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),
            $status,(int)$watch,$id,$owner,$encoded]);
        if ($finish->rowCount() !== 1) throw new DomainException('The Gmail reply draft changed.',409);
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='failed' WHERE id=? AND owner_user_id=? AND status='drafting'")
            ->execute([$id,$owner]);
        throw $e;
    }
    return agent_connection_email_chat_reply_result_v1($pdo,$readDraft(),$conversation,$auto,$grant,$http,false);
}

/** One isolated, metered draft. Neither the source text nor the result enters Chat history. */
function agent_connection_email_chat_reply_body_v1(PDO $pdo, array $user, int $agent, int $conversation, string $id,
    array $plan, array $source, Closure $current, ?callable $model, ?array &$soulUsed = null,
    ?Vp3SpecialistRuntimeV1 $specialistRuntime = null): string
{
    try {
        $specialistRuntime ??= Vp3SpecialistRuntimeV1::begin($pdo,$user,'gmail',($plan['mode']??null)==='auto');
        $specialistRuntime->assertCurrent();
        if ($model === null) {
            $route = vp3_agent_runtime_plan_v420($pdo,$user,$agent,'chat');
            if (($route['route'] ?? '') !== 'vp3_cloud' || empty($route['cloud']['ready'])) return '';
            $model = static fn(string $data,array $service,array $control): array => ai_v100_with_service_context($service,
                static fn() => ai_generate_chat_response($data,[],[],$user,'main_ai',$control));
        }
        $protocol = 'vp3.gmail-reply-draft.v1';
        require_once __DIR__.'/agent-brain-v82.php';
        $soul = $specialistRuntime->soulProfile() ?: agent_brain_soul_profile_v1($user,'email');
        $soulUsed = ['soul_version'=>$soul['version'],'soul_revision'=>$soul['revision']];
        $data = json_encode([
            'owner_instruction'=>$plan['instruction'], 'mode'=>$plan['mode'], 'email_soul'=>$soul['content'],
        ] + (isset($source['capture_context']) ? ['capture_context'=>$source['capture_context']] : [])
          + ($plan['mode'] === 'revise' ? ['current_draft'=>['subject'=>$source['subject'],'body'=>$source['body']]]
            : ['original_message'=>['subject'=>$source['subject'],'excerpt'=>$source['body']]]), JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $dispatched = false;
        $beforeDispatch = static function () use ($current,&$dispatched,$specialistRuntime): bool {
            $specialistRuntime->assertCurrent();
            if ($dispatched || !$current()) return false;
            $specialistRuntime->assertCurrent();
            $dispatched = true;
            return true;
        };
        $result = $model($data,[
            'service'=>'conversation','stage'=>$protocol,'agent_id'=>$agent,'conversation_id'=>$conversation,'job_key'=>'gmail-reply:'.$id,
        ],[
            'surface'=>'tool_json','protocol'=>$protocol,'before_gmail_reply_dispatch'=>$beforeDispatch,
        ] + ($specialistRuntime->receipt() ? ['_specialist_runtime'=>$specialistRuntime] : []));
        $specialistRuntime->assertCurrent();
        if (empty($result['ok'])) return '';
        $draft = vp3_tool_json_object_v1((string)($result['answer'] ?? ''),['body'],25000);
        $auto = $plan['mode'] === 'auto';
        $body = agent_connection_email_chat_text_v1($draft['body'] ?? null,$auto ? 1200 : 6000,true);
        // An automatic reply is a plain acknowledgment or clarification.
        if ($auto && preg_match('~(?:https?://|www\.|\b[^\s@]+@[^\s@]+\.[a-z]{2,})~iu',$body)) return '';
        return $body;
    } catch (Throwable $error) {
        return '';
    }
}

function agent_connection_email_chat_write_request_v1(string $kind, string $instruction, ?PDO $pdo=null, ?array $user=null): array
{
    $request=['kind'=>$kind,'instruction'=>$instruction,'attempt'=>bin2hex(random_bytes(16)),'lease_until'=>0];
    if($pdo!==null&&$user!==null)vp3_specialist_native_job_v1($pdo,$user,'gmail',false,'gmail-write',$request['attempt'],true);
    return $request;
}

function agent_connection_email_chat_write_replace_v1(PDO $pdo, array $draft, array $payload, string $status): ?string
{
    $encoded = ai_encrypt_secret(json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $update = $pdo->prepare('UPDATE agent_connection_email_drafts_v1 SET message_enc=?,status=?
        WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND status=? AND message_enc=? AND (expires_at=0 OR expires_at>?)');
    $update->execute([$encoded,$status,$draft['id'],$draft['owner_user_id'],$draft['agent_id'],$draft['conversation_id'],
        $draft['status'],$draft['message_enc'],time()]);
    return $update->rowCount() === 1 ? $encoded : null;
}

/** Advance a requested draft in a separate owner-authorized request. Never repeat a claimed provider attempt. */
function agent_connection_email_chat_advance_write_v1(PDO $pdo, array $user, array $principal, int $conversation, array $draft,
    ?callable $authority=null, ?callable $http=null, ?callable $model=null): array
{
    $owner = (int)$user['id'];
    $agent = (int)($principal['agent_id']??0);
    $read = static fn(): array => agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$conversation,$draft['id']);
    if ($draft['status'] !== 'write_queued' || !agent_email_composer_live_v1($draft,time())) return $read();
    $payload = agent_connection_email_chat_payload_v1($draft);
    if (!isset($payload['write']) || isset($payload['auto_revision'])) throw new DomainException('The Gmail writing request is unavailable.',409);
    $kind = $payload['write']['kind'];
    $connectionId = (int)$draft['connection_id'];
    $grant = $draft['authorization_key'];
    $authorize = static function () use ($pdo,$user,$principal,$conversation,$authority,$owner,$connectionId,$grant,$draft,$payload): array {
        $live = agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversation,$authority);
        $connection = agent_connections_require_grant_v1($pdo,$owner,$connectionId,
            isset($payload['reply']) || isset($payload['outbound_followup']) ? 'reply' : 'send',$grant);
        if ($connection['account_email'] !== $draft['account_email'] || !agent_connection_gmail_ready_v1()) {
            throw new DomainException('Gmail access changed. Open the draft again.',409);
        }
        if (isset($payload['gmail_capture_reply_v1'])) gmail_email_capture_reply_current_v1($pdo,$draft,$payload);
        return $live;
    };
    $live = $authorize();
    try{
        $specialistRuntime=vp3_specialist_native_job_v1($pdo,$live,'gmail',false,'gmail-write',$payload['write']['attempt']);
    }catch(Vp3SpecialistUnavailableV1){
        $payload['write']['lease_until']=0;
        agent_connection_email_chat_write_replace_v1($pdo,$draft,$payload,'write_failed');
        return $read();
    }
    $payload['write']['lease_until'] = time()+120;
    $claimed = agent_connection_email_chat_write_replace_v1($pdo,$draft,$payload,'writing');
    if ($claimed === null) return $read();
    $active = array_replace($draft,['status'=>'writing','message_enc'=>$claimed]);
    $current = static function () use ($pdo,$draft,$http,$read,$authorize,$claimed,$payload,$specialistRuntime): bool {
        $specialistRuntime->assertCurrent();
        $row = $read();
        if ($row['status'] !== 'writing' || $payload['write']['lease_until'] <= time()
            || !hash_equals($claimed,$row['message_enc'])) return false;
        $authorize();
        if (isset($payload['gmail_capture_reply_v1'])) gmail_email_capture_reply_current_v1($pdo,$draft,$payload,null,true,$http);
        return true;
    };
    try {
        if (!$current()) throw new DomainException('The Gmail writing request is no longer current.',409);
        if (isset($payload['gmail_capture_reply_v1'])) {
            $packet=gmail_email_capture_reply_current_v1($pdo,$draft,$payload);
            $card=$packet['card'];
            $source=['subject'=>$payload['subject'],'body'=>$kind==='revise'?$payload['body']:'',
                'capture_context'=>['mode'=>$card['mode'],'coverage'=>$card['coverage'],'source_headers'=>['subject'=>$card['subject'],'from'=>$card['from']],
                    'selected_text'=>$card['selected_text'],'saved_ocr'=>$card['extracted_text'],'saved_interpretation'=>$card['summary'],
                    'private_owner_guidance'=>$card['note']]];
        } elseif ($kind === 'compose') {
            $access = agent_connections_access_v1($owner,$connectionId,'read',$http,$grant);
            $source = agent_connection_gmail_reply_source_v1($access['access_token'],$payload['reply']['message_id'],$draft['account_email'],true,$http);
            if ($source['reply'] !== $payload['reply'] || $source['to'] !== $draft['recipient'] || $source['subject'] !== $payload['subject']) {
                throw new DomainException('The original Gmail reply address or thread changed. Open the message again.',409);
            }
        } else $source = ['subject'=>$payload['subject'],'body'=>$payload['body']];
        if (!$current()) throw new DomainException('The Gmail writing request is no longer current.',409);
        $soulUsed = [];
        $finished = $payload;
        if ($kind === 'compose_new') {
            $written = agent_email_composer_write_v1($pdo,$live,$agent,$conversation,$payload['write']['attempt'],$payload,$current,$model,$soulUsed,$specialistRuntime);
            if (!$written || !$current()) throw new DomainException('AI could not finish this Gmail draft.',503);
            $finished['subject'] = $written['subject'];
            $finished['body'] = $written['body'];
        } else {
            $body = agent_connection_email_chat_reply_body_v1($pdo,$live,$agent,$conversation,$payload['write']['attempt'],[
                'mode'=>$kind === 'compose' ? 'draft' : 'revise','instruction'=>$payload['write']['instruction'],
            ],$source,$current,$model,$soulUsed,$specialistRuntime);
            if ($body === '' || !$current()) throw new DomainException('AI could not finish this Gmail draft.',503);
            $finished['body'] = $body;
        }
        $finished = $soulUsed + $finished;
        if (isset($finished['composer'])) $finished['composer']['saved_at'] = time();
        unset($finished['write']);
        $publish=static function() use($pdo,$active,$finished,$payload,$read,$specialistRuntime,$authorize): void {
            $specialistRuntime->assertCurrent();
            if (isset($payload['gmail_capture_reply_v1'])) {
                $authorize();
                $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([(int)$active['owner_user_id']]);
                gmail_email_capture_reply_current_v1($pdo,$active,$payload);
            }
            if (agent_connection_email_chat_write_replace_v1($pdo,$active,$finished,'prepared')!==null) {
                require_once __DIR__.'/agent-email-preferences-v1.php';
                agent_email_preferences_capture_generated_v1($pdo,$read(),$payload['write']['attempt']);
            }
        };
        if(isset($payload['gmail_capture_reply_v1']))gmail_email_capture_reply_atomic_v1($pdo,(int)$active['owner_user_id'],(int)$active['connection_id'],$active['authorization_key'],$publish);
        else agent_commerce_atomic_pa2($pdo,$publish);
    } catch (Throwable $error) {
        $payload['write']['lease_until'] = 0;
        agent_connection_email_chat_write_replace_v1($pdo,$active,$payload,'write_failed');
    }
    return $read();
}

function agent_connection_email_chat_writing_status_v1(PDO $pdo, array $user, array $principal, int $conversation): ?array
{
    agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversation);
    if (!table_exists('agent_connection_email_drafts_v1')) return null;
    $owner = (int)$user['id'];
    $query = $pdo->prepare("SELECT * FROM agent_connection_email_drafts_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
        AND status='writing' AND (expires_at=0 OR expires_at>?) ORDER BY user_message_id DESC LIMIT 8");
    $query->execute([$owner,(int)($principal['agent_id']??0),$conversation,time()]);
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $draft) {
        try {
            $payload = agent_connection_email_chat_payload_v1($draft);
            if (isset($payload['gmail_capture_reply_v1'])) gmail_email_capture_reply_current_v1($pdo,$draft,$payload);
            $write = $payload['write']??null;
            if ($write === null || $write['lease_until'] <= time()) continue;
            $connection = agent_connections_require_grant_v1($pdo,$owner,(int)$draft['connection_id'],
                isset($payload['reply'])?'reply':'send',$draft['authorization_key']);
            if ($connection['account_email'] !== $draft['account_email'] || !agent_connection_gmail_ready_v1()) continue;
            return ['state'=>'working','work'=>$write['kind'],'working_until'=>gmdate(DATE_ATOM,$write['lease_until'])];
        } catch (DomainException|AgentConnectionExceptionV1 $error) { continue; }
    }
    return null;
}

function agent_connection_email_chat_reply_result_v1(PDO $pdo, ?array $draft, int $conversation, bool $auto,
    string $grant, ?callable $http, bool $reconcileOnly = true): array
{
    if ($draft === null) throw new DomainException('The Gmail reply draft is unavailable.',503);
    $payload = agent_connection_email_chat_payload_v1($draft);
    if ($auto !== isset($payload['auto_revision'])) throw new DomainException('The Gmail reply draft is unavailable.',409);
    $result = ['handled'=>true,'actions'=>[],'sources'=>[]];
    $sameGrant = hash_equals($draft['authorization_key'],$grant);
    if (!$sameGrant && !$auto) throw new DomainException('Gmail access changed. Open the message again.',409);
    if ($draft['status'] === 'drafting' && $sameGrant && agent_email_composer_live_v1($draft,time())) {
        return $result + ['answer'=>'I’m already preparing this Gmail reply.'];
    }
    if (!$auto) {
        if (!in_array($draft['status'],['prepared','write_queued','writing','write_failed','stale','source_check'],true)
            || !agent_email_composer_live_v1($draft,time()) || (int)$draft['conversation_id'] !== $conversation) {
            throw new DomainException('This Gmail reply draft is no longer available for review.',409);
        }
        $action = ['type'=>'email_review','id'=>$draft['id']];
        $GLOBALS['vp3_chat_email_review_v1'] = ['owner'=>(int)$draft['owner_user_id'],'id'=>$draft['id'],'conversation_id'=>$conversation,'is_reply'=>true];
        if ($draft['status'] === 'write_queued') {
            $action['writing'] = true;
            $GLOBALS['vp3_chat_email_review_v1']['writing'] = true;
        }
        return array_replace($result,[
            'answer'=>match ($draft['status']) {
                'write_queued','writing'=>'The Email Specialist will draft a reply in the original Gmail thread. Open the reply to follow progress.',
                'write_failed'=>'AI could not draft this reply. Open it to retry or write it manually.',
                'stale','source_check'=>'Open the Gmail reply to review the current thread before sending.',
                default=>$payload['body'] === '' ? 'Open the reply editor to write and review your Gmail reply.'
                    : 'I drafted a reply in the original Gmail thread. Review it before sending.',
            },
            'actions'=>[$action],
            'tool_receipt'=>vp3_tool_receipt_v1('email.send','prepare','clarification_required','confirmation_required'),
        ]);
    }
    if ($draft['status'] === 'sending' && !$sameGrant) {
        return $result + ['answer'=>'Gmail access changed after this automatic reply was attempted. Check Sent in Gmail before replying again.',
            'tool_receipt'=>vp3_tool_receipt_v1('email.send','send','failed','outcome_unverified')];
    }
    if ($draft['status'] === 'sending') {
        try {
            $draft = agent_connection_email_chat_send_saved_v1($pdo,$draft,$http,$reconcileOnly);
        } catch (AgentConnectionExceptionV1 $error) {
            if ($error->getCode() !== 502) throw $error;
            return $result + ['answer'=>'Gmail hasn’t verified the automatic reply yet. Check its status again before sending another reply.',
                'tool_receipt'=>vp3_tool_receipt_v1('email.send','send','failed','outcome_unverified')];
        }
    }
    if ($draft['status'] === 'answered') {
        return $result + ['answer'=>'You already replied to this message in Gmail.',
            'tool_receipt'=>vp3_tool_receipt_v1('email.send','send','blocked')];
    }
    if (in_array($draft['status'],['stale','source_check'],true)) {
        return $result + ['answer'=>'The automatic reply stopped before sending. Open the latest Gmail message to prepare a reviewed reply.',
            'tool_receipt'=>vp3_tool_receipt_v1('email.send','send','blocked','check_failed')];
    }
    if ($draft['status'] !== 'sent') {
        return $result + ['answer'=>'The automatic reply did not complete. Use Reply to write and review it yourself.',
            'tool_receipt'=>vp3_tool_receipt_v1('email.send','send','failed','check_failed')];
    }
    $messageId = (int)($draft['outcome_chat_message_id'] ?? 0);
    if (!$sameGrant || (int)$draft['conversation_id'] !== $conversation) $messageId = 0;
    elseif ($messageId < 1) $messageId = agent_connection_email_chat_auto_notice_v1($pdo,$draft);
    if ($messageId > 0) {
        $GLOBALS['vp3_chat_email_review_v1'] = ['owner'=>(int)$draft['owner_user_id'],'id'=>$draft['id'],
            'conversation_id'=>$conversation,'is_reply'=>true,'sent'=>true];
        $result['actions'][] = agent_connection_email_chat_auto_review_action_v1($draft);
        $result['email_outcome_chat_message_id'] = $messageId;
    }
    return $result + ['answer'=>'Gmail confirmed the automatic reply was sent.'
        .(!empty($draft['watch_registered']) ? ' A 30-day reply watch was registered.' : ''),
        'tool_receipt'=>vp3_tool_receipt_v1('email.send','send',$messageId > 0 ? 'completed' : 'read_complete','',0,1)];
}

function agent_connection_email_chat_auto_review_action_v1(array $draft): array
{
    return ['type'=>'email_review','id'=>$draft['id'],'conversation_id'=>(int)$draft['conversation_id'],
        'label'=>'View sent reply','is_reply'=>true,'sent'=>true,'auto'=>false,
        'policy'=>['version'=>'v4.00','domain'=>'connections_email','risk'=>'low','requires_approval'=>false,'authorized'=>true]];
}

/** Resolve the single durable send notice only within its original Chat. */
function agent_connection_email_chat_auto_notice_v1(PDO $pdo, array $draft): int
{
    $query = $pdo->prepare("SELECT id FROM chat_messages WHERE conversation_id=? AND role='assistant' AND id>?
        AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(context_json),context_json,'{}'),'$.email_outcome.draft_id'))=?
        AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(context_json),context_json,'{}'),'$.email_outcome.mode'))='auto_reply'
        ORDER BY id DESC LIMIT 1");
    $query->execute([(int)$draft['conversation_id'],(int)$draft['user_message_id'],$draft['id']]);
    return (int)$query->fetchColumn();
}

function agent_connection_email_chat_draft_v1(PDO $pdo, int $owner, int $agent, int $conversation, string $id, bool $lock=false): array
{
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)) throw new DomainException('Choose a saved email draft.', 422);
    $sql = 'SELECT * FROM agent_connection_email_drafts_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?';
    if ($lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id,$owner,$agent,$conversation]);
    $draft = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$draft) throw new DomainException('This email draft is unavailable in this Chat.', 404);
    return $draft;
}

function agent_connection_email_chat_review_hash_v1(array $draft, bool $watch): string
{
    return initiative_workbench_request_v1((int)$draft['owner_user_id'],
        ['agent_id'=>(int)$draft['agent_id'],'conversation_id'=>(int)$draft['conversation_id']],
        'email.send',
        [$draft['id'], (int)$draft['connection_id'], $draft['authorization_key'], $draft['account_email'],
            $draft['recipient'], $draft['message_enc'], $watch],
        ['revision'=>(int)$draft['expires_at']]);
}

function agent_connection_email_chat_payload_v1(array $draft): array
{
    if ($draft['status'] === 'discarded' && $draft['message_enc']==='') return ['subject'=>'','body'=>''];
    $decoded = json_decode(ai_decrypt_secret($draft['message_enc']), true);
    if (!is_array($decoded) || !is_string($decoded['subject']??null) || !is_string($decoded['body']??null)) {
        throw new DomainException('The saved email text is unavailable. Prepare a new draft.',503);
    }
    if ((array_key_exists('soul_version',$decoded) || array_key_exists('soul_revision',$decoded))
        && (!is_int($decoded['soul_version'] ?? null) || $decoded['soul_version'] < 0
            || !is_string($decoded['soul_revision'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D',$decoded['soul_revision']))) {
        throw new DomainException('The saved email writing preferences are unavailable.',503);
    }
    if (array_key_exists('reply', $decoded)) {
        if (!is_array($decoded['reply'])) throw new DomainException('The saved Gmail thread is unavailable.', 503);
        $decoded['reply'] = agent_connection_gmail_reply_binding_v1($decoded['reply']);
    }
    if (array_key_exists('auto_revision', $decoded) && (!isset($decoded['reply'])
        || !is_string($decoded['auto_revision']) || !preg_match('/\A[a-f0-9]{32,64}\z/D', $decoded['auto_revision']))) {
        throw new DomainException('The saved Gmail Auto Send approval is unavailable.', 503);
    }
    if (array_key_exists('write',$decoded)) {
        $write = $decoded['write'];
        if (!is_array($write) || count($write) !== 4 || !in_array($write['kind']??null,['compose','compose_new','revise'],true)
            || ($write['kind'] === 'compose' && !isset($decoded['reply'])) || isset($decoded['auto_revision'])
            || ($write['kind'] === 'compose_new' && (isset($decoded['reply']) || isset($decoded['outbound_followup'])))
            || ($write['kind'] === 'compose' && isset($decoded['outbound_followup']))
            || !is_string($write['instruction']??null) || mb_strlen($write['instruction']) > 600
            || !is_string($write['attempt']??null) || !preg_match('/\A[a-f0-9]{32}\z/D',$write['attempt'])
            || !is_int($write['lease_until']??null) || $write['lease_until'] < 0) {
            throw new DomainException('The saved Gmail writing request is unavailable.',503);
        }
    }
    agent_email_composer_validate_v1($draft,$decoded);
    return $decoded;
}

function agent_connection_email_chat_watch_allowed_v1(array $connection): bool
{
    return !empty($connection['permissions']['read']) && !empty($connection['permissions']['followups']);
}

function agent_connection_email_chat_draft_status_v1(array $draft, array $payload, int $now): string
{
    $status = $draft['status'];
    if (in_array($status,['prepared','write_queued','writing','write_failed','stale','source_check','answered'],true) && !agent_email_composer_live_v1($draft,$now)) return 'expired';
    if ($status === 'writing' && ($payload['write']['lease_until']??0) <= $now) return 'write_failed';
    return $status;
}

function agent_connection_email_chat_public_draft_v1(array $draft, string $key, int $now): array
{
    $payload = agent_connection_email_chat_payload_v1($draft);
    return agent_email_composer_public_v1($draft,$payload,agent_connection_email_chat_public_draft_base_v1($draft,$key,$now));
}

function agent_connection_email_chat_public_draft_base_v1(array $draft, string $key, int $now): array
{
    $payload = agent_connection_email_chat_payload_v1($draft);
    $status = agent_connection_email_chat_draft_status_v1($draft,$payload,$now);
    if (isset($payload['auto_revision']) && $status !== 'sent') throw new DomainException('This email draft is unavailable for manual review.', 404);
    $isReply = isset($payload['reply']) || isset($payload['outbound_followup']);
    $public = [
        'id'=>$draft['id'],'status'=>$status,'from'=>$draft['account_email'],'to'=>$draft['recipient'],
        'message_id'=>$draft['sent_message_id'], 'is_reply'=>$isReply,
        'watch_requested'=>(bool)$draft['watch_replies'],'watch_registered'=>(bool)$draft['watch_registered'],
        'subject'=>$payload['subject'], 'body'=>$payload['body'],
    ];
    if (!$isReply && !in_array($status, ['prepared','sending','write_queued','writing','write_failed'], true)) return $public;

    $connection = agent_connections_record_v1((int)$draft['owner_user_id'], (int)$draft['connection_id']);
    if ($isReply) {
        try {
            $live = agent_connections_require_grant_v1(db(),(int)$draft['owner_user_id'],(int)$draft['connection_id'],'read',$draft['authorization_key']);
            if ($live['account_email'] !== $draft['account_email'] || !agent_connection_gmail_ready_v1()) {
                throw new DomainException('Gmail access changed.',409);
            }
        } catch (Throwable $e) {
            return array_replace($public, ['from'=>'','to'=>'','subject'=>'','body'=>'','message_id'=>null,'connection_changed'=>true]);
        }
    }
    if (!in_array($status, ['prepared','sending','write_queued','writing','write_failed','stale','source_check'], true)) return $public;
    $sameGrant = $connection && ($connection['status']??'') === 'connected'
        && !empty($connection['permissions']['send']) && ($connection['account_email']??null) === $draft['account_email']
        && ($connection['authorization_key']??null) === $draft['authorization_key']
        && agent_connection_gmail_ready_v1();
    if (!$sameGrant) {
        $public['connection_changed'] = true;
        return $public;
    }
    if (isset($payload['reply']) && in_array($status,['prepared','write_queued','writing','write_failed'],true)
        && agent_connection_email_chat_answered_v1(db(),['id'=>(int)$draft['owner_user_id']],
        (int)$draft['connection_id'],$draft['authorization_key'],$payload['reply']['message_id'])) {
        return array_replace($public,['status'=>'answered']);
    }
    if (in_array($status,['stale','source_check'],true)) return $public + [
        'can_review_latest'=>isset($payload['reply']) || (isset($payload['outbound_followup']) && $status==='source_check')];
    if (isset($payload['write'])) $public['write_kind'] = $payload['write']['kind'];
    $expires = $now + 600;
    if (in_array($status,['prepared','write_failed'],true) || ($status === 'sending' && !$draft['watch_replies'])) {
        $public['review_token'] = initiative_workbench_review_token_v1($key, agent_connection_email_chat_review_hash_v1($draft, false), $expires);
    }
    if (($status === 'prepared' && agent_connection_email_chat_watch_allowed_v1($connection))
        || ($status === 'sending' && $draft['watch_replies'])) {
        $public['watch_review_token'] = initiative_workbench_review_token_v1($key, agent_connection_email_chat_review_hash_v1($draft, true), $expires);
    }
    return $public;
}

function agent_connection_email_chat_operation_key_v1(string $id): string
{
    return hash('sha256', 'vp3-chat-email-v1:'.$id);
}

/** The connection is already locked by the send ledger. Lock the source before dispatch. */
function agent_connection_email_chat_dispatch_v1(PDO $pdo, array $draft, array $connection): ?string
{
    $owner = (int)$draft['owner_user_id'];
    $agent = (int)$draft['agent_id'];
    $conversation = (int)$draft['conversation_id'];
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id=?'.$lock);
    $stmt->execute([$owner]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user && function_exists('user_account_types_for_user_id')) {
        $user['roles'] = user_account_types_for_user_id($owner,(string)($user['role']??''));
    }
    if (!$user || empty($user['is_active']) || !has_permission('account.access',$user) || !has_permission('chat.access',$user)
        || vp3_participant_scope_v1() !== null || (int)$connection['id'] !== (int)$draft['connection_id']
        || $connection['account_email'] !== $draft['account_email']) {
        throw new DomainException('The owner or Gmail connection changed. Review a new draft.',403);
    }
    if ($agent > 0) {
        $stmt = $pdo->prepare('SELECT id FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1'.$lock);
        $stmt->execute([$agent,$owner]);
        if (!$stmt->fetchColumn()) throw new DomainException('The original Agent is unavailable.',403);
    }
    if (!vp3_agent_chat_conversation_v380($pdo,$conversation,$owner,$agent > 0 ? ['id'=>$agent] : null,$lock !== '')) {
        throw new DomainException('The original Chat is unavailable.',403);
    }
    $stmt = $pdo->prepare("SELECT id FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'".$lock);
    $stmt->execute([(int)$draft['user_message_id'],$conversation,$owner]);
    if (!$stmt->fetchColumn()) throw new DomainException('The original request is unavailable.',403);
    $current = agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$conversation,$draft['id'],true);
    if ($current['status'] !== 'sending'
        || !hash_equals(agent_connection_email_chat_review_hash_v1($draft,(bool)$draft['watch_replies']),
            agent_connection_email_chat_review_hash_v1($current,(bool)$current['watch_replies']))) {
        throw new DomainException('The approved email changed. Review the draft again.',409);
    }
    $payload = agent_connection_email_chat_payload_v1($current);
    if (isset($payload['gmail_capture_reply_v1'])) gmail_email_capture_reply_current_v1($pdo,$current,$payload);
    if (isset($payload['outbound_followup'])) {
        require_once __DIR__.'/agent-email-followthrough-v1.php';
        $bound=agent_email_followthrough_binding_current_v1($pdo,$owner,$agent,$conversation,$payload['outbound_followup'],true);
        if ($bound['record']['generated_draft_id'] !== $current['id']
            || (int)$bound['record']['user_message_id'] !== (int)$current['user_message_id']) {
            throw new DomainException('This follow-up is no longer the current review draft.',409);
        }
    }
    if (isset($payload['reply']) && agent_connection_email_chat_answered_v1($pdo,$user,(int)$current['connection_id'],
        $current['authorization_key'],$payload['reply']['message_id'])) return 'answered';
    if (isset($payload['auto_revision'])) {
        require_once __DIR__.'/agent-connection-gmail-autosend-v1.php';
        agent_connection_gmail_autosend_authorize_v1($pdo,$user,(int)$current['connection_id'],$current['authorization_key'],
            $current['recipient'],$payload['auto_revision']);
    }
    if (defined('VP3_PHONE_AGENT_NATIVE_V1')) vp3_phone_agent_native_execution_current_v1($pdo);
    return null;
}

function agent_connection_email_chat_finish_v1(PDO $pdo, array $draft, array $receipt): array
{
    $owner = (int)$draft['owner_user_id'];
    $agent = (int)$draft['agent_id'];
    $conversation = (int)$draft['conversation_id'];
    $id = (string)$draft['id'];
    $payload = agent_connection_email_chat_payload_v1($draft);
    $auto = isset($payload['auto_revision']);
    $sourceThread=$payload['reply']['thread_id'] ?? $payload['outbound_followup']['thread_id'] ?? null;
    if (($sourceThread !== null && ($receipt['thread_id'] ?? null) !== $sourceThread)
        || ($receipt['operation_key']??null) !== agent_connection_email_chat_operation_key_v1($id)
        || ($receipt['authorization_key']??null) !== $draft['authorization_key']
        || (int)($receipt['connection_id']??0) !== (int)$draft['connection_id']
        || ($receipt['from']??null) !== $draft['account_email'] || ($receipt['to']??null) !== $draft['recipient']
        || !is_string($receipt['message_id']??null) || !preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/D', $receipt['message_id'])) {
        throw new DomainException('The Gmail send outcome could not be verified. Check Sent in Gmail.', 503);
    }

    require_once __DIR__.'/agent-connection-email-followup-v1.php';
    if (!$pdo->inTransaction()) throw new LogicException('Complete the email with its verified send receipt.');
    require_once __DIR__.'/agent-email-matters-v1.php';
    // Acquire the Inbox Review policy before the destination Chat, as the scan does.
    $matterPolicy = agent_email_matters_ready_v1($pdo) && table_exists('agent_connection_gmail_inbox_v1')
        ? agent_connection_gmail_inbox_policy_v1($pdo,$owner,true) : null;
    // Same lock order as the background email follow-up's verified delivery.
    if (!vp3_agent_chat_conversation_v380($pdo, $conversation, $owner, $agent > 0 ? ['id'=>$agent] : null, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql')) {
        throw new DomainException('The original Chat changed. Check Sent in Gmail.', 409);
    }
    $row = agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$conversation,$id,true);
    if ($row['status'] === 'sent') {
        return $row;
    }
    if ($row['status'] !== 'sending') throw new DomainException('The email review changed. Check Sent in Gmail.', 409);

    $watch=false;
    if (!empty($row['watch_replies'])) {
        $pdo->exec('SAVEPOINT vp3_email_watch_receipt');
        try {
            $watch=agent_connection_email_followup_register_v1($pdo,$owner,$agent,$conversation,$receipt,
                ['draft_id'=>$id,'user_message_id'=>(int)$row['user_message_id']]);
        } catch (Throwable $error) {
            $pdo->exec('ROLLBACK TO SAVEPOINT vp3_email_watch_receipt');
            if (function_exists('agent_runtime_v125_trace')) agent_runtime_v125_trace('gmail_watch.receipt_unavailable',['error_class'=>get_class($error)]);
        } finally {$pdo->exec('RELEASE SAVEPOINT vp3_email_watch_receipt');}
    }
    // Canonical follow-up admission requires these sent fields and the verified receipt.
    // Keep both within this transaction, before the optional registration savepoint.
    $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='sent',sent_message_id=?,watch_registered=? WHERE id=?")
        ->execute([$receipt['message_id'], (int)$watch, $id]);
    $row['status'] = 'sent';
    $row['sent_message_id'] = $receipt['message_id'];
    $row['watch_registered'] = (int)$watch;
    $deadlineRegistered = false;
    if (isset($payload['followthrough']) || isset($payload['outbound_followup'])) {
        require_once __DIR__.'/agent-email-followthrough-v1.php';
        // Follow-through is a local projection of an immutable verified send.
        // A failed optional registration must not roll that receipt back.
        $pdo->exec('SAVEPOINT vp3_email_followthrough_receipt');
        try {
            if ($watch && isset($payload['followthrough'])) {
                $deadlineRegistered=agent_email_followthrough_register_v1($pdo,$row,$receipt,$payload['followthrough'])!==null;
            }
            if (isset($payload['outbound_followup']) && function_exists('agent_email_followthrough_note_sent_v1')) {
                agent_email_followthrough_note_sent_v1($pdo,$row,$receipt);
            }
        } catch (Throwable $error) {
            $pdo->exec('ROLLBACK TO SAVEPOINT vp3_email_followthrough_receipt');
            $deadlineRegistered=false;
            if (function_exists('agent_runtime_v125_trace')) agent_runtime_v125_trace('gmail_followthrough.receipt_unavailable',['error_class'=>get_class($error)]);
        } finally {$pdo->exec('RELEASE SAVEPOINT vp3_email_followthrough_receipt');}
    }
    if ($matterPolicy !== null) {
        agent_connection_gmail_inbox_project_matter_receipt_v1($pdo,static fn() =>
            agent_email_matters_note_send_v1($pdo,$matterPolicy,$receipt,$payload['reply']['message_id'] ?? null,$payload['subject']));
    }
    $context = json_encode([
        'source'=>'agent_connection_email','skip_brain_archive'=>!$auto,
        'tool_receipt'=>vp3_tool_receipt_v1('email.send','send','completed','',0,1),
        'email_outcome'=>['draft_id'=>$id,'message_id'=>$receipt['message_id'],'watch_registered'=>$watch,'response_deadline_registered'=>$deadlineRegistered]
            + ($auto ? ['mode'=>'auto_reply'] : []),
        'actions'=>$auto ? [agent_connection_email_chat_auto_review_action_v1($row)] : [],
    ], JSON_THROW_ON_ERROR);
    $message = $auto ? 'Gmail confirmed the automatic reply was sent.' : 'Gmail confirmed the email was sent.';
    if ($deadlineRegistered) $message .= ' I’ll check this thread against your saved response deadline.';
    elseif ($watch) $message .= ' I’ll watch this thread for the first reply for 30 days.';
    elseif ($row['watch_replies']) $message .= ' Reply watching is unavailable for this send.';
    if (isset($payload['followthrough']) && !$deadlineRegistered) $message .= ' The response deadline could not be registered; check follow-ups in Sent.';
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO chat_messages (conversation_id,user_id,role,message,context_json,created_at)
        VALUES (?,NULL,'assistant',?,?,?)")->execute([$conversation,$message,$context,$now]);
    $messageId = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now,$conversation,$owner]);
    $row['outcome_chat_message_id'] = $messageId;
    return $row;
}

function agent_connection_email_chat_review_latest_v1(PDO $pdo,array $user,array $principal,int $conversationId,array $draft,array $payload,
    string $key,?callable $http): array
{
    if (isset($payload['gmail_capture_reply_v1'])) {
        throw new DomainException('This reply belongs to one captured email. Open the latest message and review a new capture instead of changing its reply thread.',409);
    }
    if (isset($payload['outbound_followup']) && $draft['status']==='source_check') {
        require_once __DIR__.'/agent-email-followthrough-v1.php';
        $bound=agent_email_followthrough_binding_current_v1($pdo,(int)$draft['owner_user_id'],(int)$draft['agent_id'],
            $conversationId,$payload['outbound_followup']);
        $source=agent_email_followthrough_source_v1($pdo,$bound['record'],$bound['watch'],$http,false);
        if ($source['outbound_followup']!==$payload['outbound_followup'] || $source['subject']!==$payload['subject']
            || $source['to']!==$draft['recipient']) throw new DomainException('The original follow-up changed. Check its deadline.',409);
        agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversationId);
        $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='prepared' WHERE id=? AND owner_user_id=? AND status='source_check' AND message_enc=?")
            ->execute([$draft['id'],$draft['owner_user_id'],$draft['message_enc']]);
        return agent_connection_email_chat_public_draft_v1(agent_connection_email_chat_draft_v1($pdo,(int)$draft['owner_user_id'],
            (int)$draft['agent_id'],$conversationId,$draft['id']),$key,time());
    }
    if (!isset($payload['reply']) || !in_array(agent_connection_email_chat_draft_status_v1($draft,$payload,time()),['stale','source_check'],true)) {
        throw new DomainException('Open a current Gmail reply that needs a new review.',409);
    }
    $owner = (int)$user['id'];
    $connectionId = (int)$draft['connection_id'];
    $grant = $draft['authorization_key'];
    $access = agent_connections_access_v1($owner,$connectionId,'reply',$http,$grant);
    if ($access['account_email'] !== $draft['account_email']) throw new DomainException('The original Gmail account changed.',409);
    try {
        $messageId = agent_connection_gmail_reply_thread_head_v1($access['access_token'],$payload['reply'],$draft['account_email'],$http);
        $source = agent_connection_gmail_reply_source_v1($access['access_token'],$messageId,$draft['account_email'],true,$http);
    } catch (AgentConnectionGmailExceptionV1 $e) {
        throw new DomainException('The latest Gmail message could not be verified. Open the thread in Gmail.',409,$e);
    }
    if ($source['reply']['thread_id'] !== $payload['reply']['thread_id']) throw new DomainException('The Gmail thread changed.',409);
    $payload['reply'] = $source['reply'];
    $payload['subject'] = $source['subject'];
    $encoded = ai_encrypt_secret(json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $public = agent_commerce_atomic_pa2($pdo,static function () use ($pdo,$user,$principal,$owner,$conversationId,$connectionId,$grant,$draft,$source,$encoded,$key): array {
        agent_connection_email_chat_authority_v1($pdo,$user,$principal,$conversationId);
        $live = agent_connections_require_grant_v1($pdo,$owner,$connectionId,'reply',$grant);
        if ($live['account_email'] !== $draft['account_email']) throw new DomainException('The original Gmail account changed.',409);
        $replace = $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET message_enc=?,recipient=?,status='prepared',watch_replies=0
            WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND authorization_key=?
            AND status=? AND message_enc=? AND (expires_at=0 OR expires_at>?)");
        $replace->execute([$encoded,$source['to'],$draft['id'],$owner,(int)$draft['agent_id'],$conversationId,$grant,
            $draft['status'],$draft['message_enc'],time()]);
        if ($replace->rowCount() !== 1) throw new DomainException('The Gmail review changed. Refresh the draft.',409);
        $updated = agent_connection_email_chat_draft_v1($pdo,$owner,(int)$draft['agent_id'],$conversationId,$draft['id']);
        return agent_connection_email_chat_public_draft_v1($updated,$key,time());
    });
    if (isset($public['review_token'])) $public['latest_reply'] = ['subject'=>$source['subject'],'excerpt'=>$source['body']];
    return $public;
}

function agent_connection_email_chat_action_v1(PDO $pdo, array $user, array $principal, int $conversationId, array $input, string $key,
    ?callable $http=null, ?callable $model=null): array
{
    $user = agent_connection_email_chat_authority_v1($pdo, $user, $principal, $conversationId);
    if (!table_exists('agent_connection_email_drafts_v1')) throw new DomainException('Run Database Upgrade to review Gmail drafts.', 503);
    if (($input['action'] ?? null) === 'compose_create') return agent_email_composer_create_v1($pdo,$user,$principal,$conversationId,$input,$key);
    if (in_array($input['action'] ?? null,['compose_save','compose_generate'],true)) {
        return agent_email_composer_change_v1($pdo,$user,$principal,$conversationId,$input,$key,$http);
    }
    $owner = (int)$user['id'];
    $agent = (int)($principal['agent_id']??0);
    $id = $input['draft_id']??null;
    $action = $input['action']??null;
    if (!is_string($id) || !in_array($action,['review','review_latest','discard','revise','revise_ai','retry_write','advance_write','confirm'],true)) {
        throw new DomainException('Choose a saved email draft action.', 422);
    }
    $draft = agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$conversationId,$id);
    $payload = agent_connection_email_chat_payload_v1($draft);
    if (isset($payload['gmail_capture_reply_v1'])) gmail_email_capture_reply_owner_surface_v1();
    if (isset($payload['auto_revision']) && ($action !== 'review' || $draft['status'] !== 'sent')) {
        throw new DomainException('This email draft is unavailable for manual review.', 404);
    }
    $now = time();
    $status = agent_connection_email_chat_draft_status_v1($draft,$payload,$now);
    if ($action === 'review') return agent_connection_email_chat_public_draft_v1($draft,$key,$now);
    if ($action === 'review_latest') return agent_connection_email_chat_review_latest_v1($pdo,$user,$principal,$conversationId,$draft,$payload,$key,$http);
    if (isset($payload['gmail_capture_reply_v1']) && $action!=='discard') {
        gmail_email_capture_reply_current_v1($pdo,$draft,$payload,null,in_array($action,['revise_ai','retry_write'],true),$http);
    }
    if (in_array($action,['advance_write','revise','revise_ai','retry_write'],true) && isset($payload['reply'])
        && agent_connection_email_chat_answered_v1($pdo,$user,(int)$draft['connection_id'],$draft['authorization_key'],$payload['reply']['message_id'])) {
        return agent_connection_email_chat_public_draft_v1(array_replace($draft,['status'=>'answered']),$key,$now);
    }
    if ($action === 'advance_write') {
        return agent_connection_email_chat_public_draft_v1(agent_connection_email_chat_advance_write_v1(
            $pdo,$user,$principal,$conversationId,$draft,null,$http,$model),$key,time());
    }
    if ($action === 'discard') {
        $hasRevision = array_key_exists('edit_revision',$input);
        if ($hasRevision && (!is_string($input['edit_revision']) || !preg_match('/\A[a-f0-9]{64}\z/D',$input['edit_revision']))) {
            throw new DomainException('Choose the current email draft before discarding it.',422);
        }
        if ($hasRevision && !hash_equals(agent_connection_email_chat_review_hash_v1($draft,false),$input['edit_revision'])) {
            throw new DomainException('This email draft changed. Review the latest version before discarding it.',409);
        }
        if (in_array($status,['prepared','write_failed','write_queued','stale','source_check','answered','failed','expired'],true)) {
            // Keep only the source fence after erasing a capture reply's body, so
            // general Drafts reads cannot lose its capture authority requirement.
            $empty='';
            if (isset($payload['gmail_capture_reply_v1'])) {
                $empty=ai_encrypt_secret(json_encode(['subject'=>'','body'=>'','reply'=>$payload['reply'],
                    'composer'=>$payload['composer'],'gmail_capture_reply_v1'=>$payload['gmail_capture_reply_v1']],JSON_THROW_ON_ERROR));
            }
            $discard = $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='discarded',message_enc=?
                WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND status=? AND message_enc=?
                    AND recipient=? AND authorization_key=? AND expires_at=?");
            $discard->execute([$empty,$id,$owner,$agent,$conversationId,$draft['status'],$draft['message_enc'],
                $draft['recipient'],$draft['authorization_key'],$draft['expires_at']]);
            if ($hasRevision && $discard->rowCount() !== 1) {
                throw new DomainException('This email draft changed. Review the latest version before discarding it.',409);
            }
        }
        return agent_connection_email_chat_public_draft_v1(agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$conversationId,$id),$key,$now);
    }
    if (in_array($action,['revise','revise_ai','retry_write'],true)) {
        initiative_workbench_confirm_v1($input + ['confirmed'=>true], $key, agent_connection_email_chat_review_hash_v1($draft,false), $now);
        if (!in_array($status,['prepared','write_failed'],true)) {
            throw new DomainException('This email draft can no longer be edited.',409);
        }
        agent_connection_email_chat_record_v1($owner, (int)$draft['connection_id'], 'send', $draft['authorization_key']);
        if (isset($payload['reply']) || isset($payload['outbound_followup'])) {
            agent_connections_require_grant_v1($pdo,$owner,(int)$draft['connection_id'],'reply',$draft['authorization_key']);
            if ($action === 'revise' && ($input['subject'] ?? null) !== $payload['subject']) {
                throw new DomainException('The subject must match the original Gmail thread.', 422);
            }
        }
        $next = 'prepared';
        if ($action === 'revise') {
            if (!isset($payload['reply']) && !isset($payload['outbound_followup'])) $payload['subject'] = agent_connection_email_chat_text_v1($input['subject']??null,200);
            $payload['body'] = agent_connection_email_chat_text_v1($input['body']??null,6000,true);
            unset($payload['write']);
        } else {
            if ($action === 'retry_write') {
                if ($status !== 'write_failed' || !isset($payload['write'])) throw new DomainException('There is no failed Gmail draft to retry.',409);
                $kind = $payload['write']['kind'];
                $instruction = $payload['write']['instruction'];
            } else {
                if (trim($payload['body']) === '') throw new DomainException('Write a draft before asking AI to revise it.',422);
                $kind = 'revise';
                $instruction = $input['instruction']??null;
                if (!is_string($instruction) || trim($instruction) === '' || !mb_check_encoding($instruction,'UTF-8')
                    || mb_strlen($instruction) > 600 || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/',$instruction)) {
                    throw new DomainException('Enter up to 600 characters of directions for the revision.',422);
                }
            }
            $payload['write'] = agent_connection_email_chat_write_request_v1($kind,trim($instruction),$pdo,$user);
            unset($payload['gmail_capture_reply_manual_v1']);
            $next = 'write_queued';
        }
        $replace=static function()use($pdo,$draft,$payload,$next):?string{
            if (isset($payload['gmail_capture_reply_v1'])) {
                gmail_email_capture_reply_current_v1($pdo,$draft,$payload);
                $pdo->prepare('SELECT id FROM users WHERE id=?'.agent_commerce_lock_pa2($pdo))->execute([(int)$draft['owner_user_id']]);
                gmail_email_capture_reply_current_v1($pdo,$draft,$payload);
            }
            return agent_connection_email_chat_write_replace_v1($pdo,$draft,$payload,$next);
        };
        if ((isset($payload['gmail_capture_reply_v1'])
            ?gmail_email_capture_reply_atomic_v1($pdo,(int)$draft['owner_user_id'],(int)$draft['connection_id'],$draft['authorization_key'],$replace):$replace()) === null) {
            throw new DomainException('This email draft changed. Review the latest version.',409);
        }
        return agent_connection_email_chat_public_draft_v1(agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$conversationId,$id),$key,$now);
    }
    $watch = $input['watch_replies']??null;
    if (!is_bool($watch)) throw new DomainException('Choose whether to watch for the first reply.', 422);
    if ($draft['status'] === 'sent') return agent_connection_email_chat_public_draft_v1($draft,$key,$now);
    if ($draft['status'] === 'answered') return agent_connection_email_chat_public_draft_v1($draft,$key,$now);
    if (in_array($draft['status'],['stale','source_check'],true)) {
        throw new DomainException('Review the latest Gmail message before approving this draft.',409);
    }
    initiative_workbench_confirm_v1($input, $key, agent_connection_email_chat_review_hash_v1($draft,$watch), $now);
    if (!agent_email_composer_complete_v1($draft,$payload)) {
        throw new DomainException('Add a valid recipient, subject, and message before sending.', 422);
    }
    if ($draft['status'] === 'prepared') {
        if (isset($payload['followthrough'])) {
            require_once __DIR__.'/agent-email-followthrough-v1.php';
            agent_email_followthrough_settings_v1(array_diff_key($payload['followthrough'],array_flip(['version','user_message_id'])),true);
            if (!$watch) throw new DomainException('Keep reply watching on for the saved response deadline.',422);
        }
        if (!agent_email_composer_live_v1($draft,$now)) throw new DomainException('This email review expired. Prepare a new draft.', 409);
        $connection = agent_connection_email_chat_record_v1($owner, (int)$draft['connection_id'], 'send', $draft['authorization_key']);
        if ($watch && !agent_connection_email_chat_watch_allowed_v1($connection)) {
            throw new DomainException('Reply watching permissions changed. Reopen the email review.', 409);
        }
        $claim = $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='sending',watch_replies=?
            WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND status='prepared' AND message_enc=? AND (expires_at=0 OR expires_at>?)");
        $claim->execute([(int)$watch,$id,$owner,$agent,$conversationId,$draft['message_enc'],$now]);
        $approved = $draft['message_enc'];
        $draft = agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$conversationId,$id);
        if (!hash_equals($approved,$draft['message_enc'])) {
            throw new DomainException('The email draft changed. Review the latest version.',409);
        }
    }
    if ($draft['status'] === 'sent') return agent_connection_email_chat_public_draft_v1($draft,$key,$now);
    if ($draft['status'] !== 'sending' || (bool)$draft['watch_replies'] !== $watch) {
        throw new DomainException('The email review changed. Reopen it before confirming.', 409);
    }
    agent_connection_email_chat_authority_v1($pdo, $user, $principal, $conversationId);
    return agent_connection_email_chat_public_draft_v1(agent_connection_email_chat_send_saved_v1($pdo,$draft,$http),$key,$now);
}

function agent_connection_email_chat_send_saved_v1(PDO $pdo, array $draft, ?callable $http, bool $reconcileOnly = false): array
{
    $payload = agent_connection_email_chat_payload_v1($draft);
    $owner = (int)$draft['owner_user_id'];
    $id = $draft['id'];
    $row = null;
    try {
        // A prior claim can only reconcile its exact receipt. It never sends a
        // second message or requires an already-answered thread to remain newest.
        if (isset($payload['gmail_capture_reply_v1'])) {
            gmail_email_capture_reply_current_v1($pdo,$draft,$payload);
            $sent=$pdo->prepare('SELECT id FROM agent_connection_sends_v1 WHERE owner_user_id=? AND connection_id=? AND operation_key=?');
            $sent->execute([$owner,(int)$draft['connection_id'],agent_connection_email_chat_operation_key_v1($id)]);
            if (!$sent->fetchColumn() && !$reconcileOnly) gmail_email_capture_reply_current_v1($pdo,$draft,$payload,null,true,$http);
        }
        if (defined('VP3_PHONE_AGENT_NATIVE_V1')) vp3_phone_agent_native_execution_current_v1($pdo);
        agent_connections_send_v1($owner,(int)$draft['connection_id'],$draft['recipient'],$payload['subject'],$payload['body'],
            agent_connection_email_chat_operation_key_v1($id),$draft['authorization_key'],
            static function(PDO $db,array $receipt) use ($draft,&$row): void {
                $row = agent_connection_email_chat_finish_v1($db,$draft,$receipt);
            }, $http, static fn(PDO $db,array $connection) => agent_connection_email_chat_dispatch_v1($db,$draft,$connection),
            $payload['reply'] ?? null, $reconcileOnly, static function(PDO $db,string $status) use ($draft,$owner,&$row): void {
                $change = $db->prepare("UPDATE agent_connection_email_drafts_v1 SET status=?
                    WHERE id=? AND owner_user_id=? AND status='sending' AND message_enc=?");
                $change->execute([$status,$draft['id'],$owner,$draft['message_enc']]);
                if ($change->rowCount() !== 1) throw new DomainException('The approved email changed. Review the draft again.',409);
                $row = array_replace($draft,['status'=>$status]);
            },$payload['attachments'] ?? [],$payload['outbound_followup'] ?? null);
    } catch (Throwable $error) {
        if ($error instanceof AgentConnectionExceptionV1 && $error->getCode() === 409
            && in_array($row['status']??null,['stale','source_check','answered'],true)) return $row;
        if ($error instanceof AgentConnectionExceptionV1 && (int)$error->getCode() === 422) {
            $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='failed' WHERE id=? AND status='sending'")->execute([$id]);
        } else {
            // A pre-dispatch rejection releases its send claim. Only that absence
            // permits editing again; a pending/failed/sent receipt is immutable.
            $restore = $pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='prepared'
                WHERE id=? AND owner_user_id=? AND status='sending' AND message_enc=? AND NOT EXISTS
                (SELECT 1 FROM agent_connection_sends_v1 WHERE owner_user_id=? AND connection_id=? AND operation_key=?)");
            $restore->execute([$id,$owner,$draft['message_enc'],$owner,(int)$draft['connection_id'],agent_connection_email_chat_operation_key_v1($id)]);
        }
        throw $error;
    }
    if ($row === null) throw new DomainException('The Gmail send outcome could not be verified. Check Sent in Gmail.', 503);
    return $row;
}
