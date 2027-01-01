<?php
declare(strict_types=1);
require_once __DIR__.'/private-alert-policy-r7.php';

require_once __DIR__.'/notification-read-transactions-v1.php';

/**
 * Operational Agent activity uses the existing notifications table as a durable,
 * deduplicated carrier, but it belongs to the Agent Brain tab rather than the
 * user-facing Notifications surface or Agent Chat attention pipeline.
 */
function notification_is_agent_brain_activity(array $notification): bool
{
    $type = strtolower(trim((string)($notification['type'] ?? '')));
    if ($type === 'homeserver_connection_update' || $type === 'homeserver_needs_attention') return true;
    $sourceType = strtolower(trim((string)($notification['source_type'] ?? '')));

    if (str_starts_with($type, 'agent_activity_')) return true;

    return in_array($sourceType, [
        'agent_tool_history',
        'agent_edit_event',
        'agent_memory_item',
        'personal_knowledge_item',
        'transcript_analysis',
        'agent_proactive_event',
        'system_app_event',
    ], true);
}

function notification_agent_brain_sql_predicate(string $alias = ''): string
{
    $prefix = trim($alias);
    if ($prefix !== '' && !str_ends_with($prefix, '.')) $prefix .= '.';

    return "(\n"
        . "  {$prefix}type LIKE 'agent_activity_%'\n"
        . "  OR {$prefix}type IN ('homeserver_connection_update','homeserver_needs_attention')\n"
        . "  OR {$prefix}source_type IN ('agent_tool_history','agent_edit_event','agent_memory_item','personal_knowledge_item','transcript_analysis','agent_proactive_event','system_app_event')\n"
        . ')';
}

function notification_system_sql_predicate(string $alias = ''): string
{
    return 'NOT ' . notification_agent_brain_sql_predicate($alias);
}

function notification_is_gmail_inbox_review_v1(array $row): bool
{
    return ($row['type'] ?? '') === 'agent_email_inbox_review'
        || ($row['source_type'] ?? '') === 'agent_connection_gmail_inbox';
}

function notification_is_gmail_github_actions_v1(array $row): bool
{
    return ($row['type'] ?? '') === 'agent_email_github_actions'
        || ($row['source_type'] ?? '') === 'agent_connection_gmail_github';
}

function notification_gmail_review_generation_v1(PDO $pdo, array $user, bool $github): ?int
{
    $notice = __DIR__.($github ? '/agent-connection-gmail-github-notice-v1.php' : '/agent-connection-gmail-inbox-notice-v1.php');
    if (!is_file($notice)) return null;
    require_once $notice;
    return $github ? agent_connection_gmail_github_actions_notice_current_v1($pdo,$user)
        : agent_connection_gmail_inbox_notice_current_v1($pdo,$user);
}

function notification_gmail_inbox_scope_sql_v1(PDO $pdo, array $user, string $alias = ''): string
{
    $prefix = $alias === '' ? '' : $alias.'.';
    $generation = notification_gmail_review_generation_v1($pdo,$user,false);
    $other = "(COALESCE({$prefix}type,'')<>'agent_email_inbox_review'
        AND COALESCE({$prefix}source_type,'')<>'agent_connection_gmail_inbox')";
    $inbox = $generation === null ? $other : "({$other} OR ({$prefix}type='agent_email_inbox_review'
        AND {$prefix}source_type='agent_connection_gmail_inbox' AND {$prefix}source_id={$generation}))";
    $github = notification_gmail_review_generation_v1($pdo,$user,true);
    $other = "(COALESCE({$prefix}type,'')<>'agent_email_github_actions'
        AND COALESCE({$prefix}source_type,'')<>'agent_connection_gmail_github')";
    $githubScope = $github === null ? $other : "({$other} OR ({$prefix}type='agent_email_github_actions'
        AND {$prefix}source_type='agent_connection_gmail_github' AND {$prefix}source_id={$github}))";
    return $inbox.' AND '.$githubScope;
}

/** Known legacy Profile rows require saved native source proof before display. */
function notification_is_profile_source_pa4b(array $row): bool
{
    if(($row['source_type']??'')==='radar_event')return false;
    return ($row['source_type']??'')==='profile_event'||in_array($row['type']??'',['profile_view','profile_profile_view','profile_conversation_started','profile_message_received','profile_needs_owner','profile_return_visitor'],true);
}
function notification_profile_projection_pa4b(PDO $pdo,array $user,array $row): array
{
    if(!notification_is_profile_source_pa4b($row))return $row;
    $safe=array_replace($row,['title'=>'Profile attention','body'=>'The saved Profile source is unavailable for current presentation.','target_url'=>url('/profile-agent.php?tab=attention'),'attention_prompt'=>'Review the saved Profile activity.','voice_allowed'=>false,'presentation_owner'=>'profile_attention_pa4b','source_status'=>'historical_unverified','source_label'=>'Profile source','source_role'=>'system','source_complete'=>false,'attention_id'=>0,'state_revision'=>0,'wake_generation'=>0,'can_read'=>false,
        'attention_type'=>'','attention_disposition'=>null,'attention_wake_due'=>false]);
    if(!function_exists('vp3_profile_attention_source_pa4b')||($row['source_type']??'')!=='profile_event')return $safe;
    try{
        $source=vp3_profile_attention_source_pa4b($pdo,$user,(int)$row['id']);
        $safe['source_status']=$source['status'];$safe['source_complete']=true;$safe['presentation_owner']=$source['presentation_owner'];
        $safe['attention_id']=(int)$source['attention']['id'];$safe['state_revision']=(int)$source['attention']['state_revision'];$safe['wake_generation']=(int)$source['attention']['wake_generation'];$safe['can_read']=(int)$source['attention']['read_generation']<(int)$source['attention']['wake_generation'];
        // Read receipts and visible presentation do not settle owner work. The
        // canonical attention ledger owns disposition and scheduled wake state.
        $safe['attention_type']=$source['event_type'];
        $safe['attention_disposition']=vp3_profile_attention_disposition_pa4b($source['attention']);
        $safe['attention_wake_due']=vp3_profile_attention_due_pa4b($source['attention']);
        if($source['status']==='verified'){
            $safe['title']=mb_substr($source['projection']['title'],0,240);$safe['body']=$source['projection']['body'];
            $safe['source_label']=$source['projection']['speaker_label'];$safe['source_role']=$source['projection']['actor_role'];
            $safe['target_url']=$source['public_conversation_id']>0?url('/profile-agent.php?tab=inbox&conversation='.$source['public_conversation_id']):url('/profile-agent.php?tab=visitors&session='.$source['profile_session_id']);
        }
    }catch(Throwable $error){$safe['source_status']='unavailable';}
    return $safe;
}

function notification_unread_count(?array $user = null): int
{
    $user ??= current_user();
    $pdo = db();

    if (!$user || !$pdo || !table_exists('notifications')) {
        return 0;
    }

    try {
        // A hidden historical row must not leave a permanent unread badge.
        // Read only the provenance fields, never the caption.
        $stmt = $pdo->prepare(
            'SELECT type,source_type,target_url FROM notifications WHERE user_id=? AND is_read=0 AND ' . notification_system_sql_predicate()
                . ' AND ' . notification_gmail_inbox_scope_sql_v1($pdo,$user)
        );
        $stmt->execute([(int)$user['id']]);
        $count=0;
        while($row=$stmt->fetch(PDO::FETCH_ASSOC))if(vp3_cloud_alert_notice_r7($row))$count++;
        return $count;
    } catch (Throwable $e) {
        return 0;
    }
}

function notification_recent(?array $user = null, int $limit = 8): array
{
    $user ??= current_user();
    $pdo = db();

    if (!$user || !$pdo || !table_exists('notifications')) {
        return [];
    }

    // The reporting page's shared header may read existing notifications, but
    // must not turn an otherwise read-only usage request into maintenance.
    $usageReadOnly = defined('VP3_SPECIALIST_USAGE_READ_ONLY') && VP3_SPECIALIST_USAGE_READ_ONLY === true;
    if (!$usageReadOnly && function_exists('agent_chat_activity_reconcile')) {
        agent_chat_activity_reconcile($user);
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT * FROM notifications
             WHERE user_id=? AND ' . notification_system_sql_predicate() . ' AND ' . notification_gmail_inbox_scope_sql_v1($pdo,$user) . '
             ORDER BY created_at DESC,id DESC
             LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute([(int)$user['id']]);
        return array_map(static fn(array $row):array=>notification_profile_projection_pa4b($pdo,$user,$row),vp3_cloud_alert_rows_r7($stmt->fetchAll()));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Return the durable operational feed for the existing Activity Center Agent
 * Brain tab. Authoritative subsystem ledgers are reconciled first; notification
 * rows are only the existing deduplicated delivery/index carrier.
 */
function notification_agent_brain_activity_after(?array $user, int $afterId = 0, int $limit = 50, int $agentId = 0): array
{
    $user ??= current_user();
    $pdo = db();
    if (!$user || !$pdo || !table_exists('notifications')) return [];

    if ($agentId < 1 && function_exists('agent_chat_activity_reconcile')) {
        agent_chat_activity_reconcile($user);
    }

    // These account-level events also belong in Notifications. Reuse their
    // safe summaries without changing bell read state or creating another row.
    $followupScope = $agentId > 0 ? " AND EXISTS (
        SELECT 1 FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE m.id=n.source_id AND c.user_id=n.user_id AND c.user_agent_id=?
    )" : '';
    $inbox = notification_gmail_review_generation_v1($pdo,$user,false);
    $inboxScope = $inbox === null ? '' : " OR (n.source_type='agent_connection_gmail_inbox'
        AND n.type='agent_email_inbox_review' AND n.source_id={$inbox})";
    $github = notification_gmail_review_generation_v1($pdo,$user,true);
    $githubScope = $github === null ? '' : " OR (n.source_type='agent_connection_gmail_github'
        AND n.type='agent_email_github_actions' AND n.source_id={$github})";
    $connections = "((n.source_type='agent_connection_activation' AND n.type IN ('gmail_connected','youtube_enabled'))
        OR (n.source_type='agent_connection_email_followup' AND n.type='agent_email_followup'{$followupScope}){$inboxScope}{$githubScope})";
    $predicate = $agentId > 0 ? $connections : '(' . notification_agent_brain_sql_predicate('n') . " OR {$connections})";
    $scopeParams = $agentId > 0 ? [$agentId] : [];
    $limit = max(1, min(100, $limit));
    try {
        if ($afterId > 0) {
            $stmt = $pdo->prepare(
                "SELECT n.* FROM notifications n
                 WHERE n.user_id=? AND n.id>? AND {$predicate}
                 ORDER BY n.id ASC LIMIT {$limit}"
            );
            $stmt->execute([(int)$user['id'], $afterId, ...$scopeParams]);
            return vp3_cloud_alert_rows_r7($stmt->fetchAll());
        }

        $stmt = $pdo->prepare(
            "SELECT n.* FROM notifications n
             WHERE n.user_id=?
               AND {$predicate}
               AND n.created_at>=DATE_SUB(NOW(),INTERVAL 14 DAY)
             ORDER BY n.created_at DESC,n.id DESC LIMIT {$limit}"
        );
        $stmt->execute([(int)$user['id'], ...$scopeParams]);
        return vp3_cloud_alert_rows_r7($stmt->fetchAll());
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Deterministic attention gate for Agent Chat. Agent Brain activity is excluded
 * before any explicit or heuristic attention checks; only user-facing events
 * that genuinely need a response may enter the conversation canvas.
 */
function notification_requires_attention(array $notification): bool
{
    if(!vp3_cloud_alert_notice_r7($notification))return false;
    // The dedicated reminder ledger already owns Chat delivery and spoken presentation.
    if (($notification['type'] ?? '') === 'personal_reminder') return false;
    if (notification_is_gmail_inbox_review_v1($notification) || notification_is_gmail_github_actions_v1($notification)) return false;
    if (notification_is_agent_brain_activity($notification)) return false;

    if (array_key_exists('requires_attention', $notification)) {
        $explicit = (int)($notification['requires_attention'] ?? 0);
        if ($explicit === 1) return true;
    }

    $type = strtolower(trim((string)($notification['type'] ?? '')));
    $sourceType = strtolower(trim((string)($notification['source_type'] ?? '')));
    $title = strtolower(trim((string)($notification['title'] ?? '')));
    $body = strtolower(trim((string)($notification['body'] ?? '')));
    $text = trim($title . ' ' . $body);

    // Profile Agent events are owner-facing customer-service activity. Source
    // ownership is more reliable than matching a display type, and it also
    // keeps compatibility with the historical profile_profile_view type.
    if ($sourceType === 'profile_event' && str_starts_with($type, 'profile_')) return true;

    $profileAgentAttention = [
        'profile_view',
        'profile_profile_view',
        'profile_conversation_started',
    ];
    if (in_array($type, $profileAgentAttention, true)) return true;
    if ($type === 'client_release_update') return true;

    $informational = [
        'agent_anthropic_credit_balance',
        'agent_token_balance',
        'gmail_connected',
        'youtube_enabled',
        'agent_email_followup',
        'vrss_new_posts',
        'vrss_new_follower',
        'vrss_new_like',
        'vrss_new_comment',
        'vrss_new_repost',
        'vrss_new_mention',
        'vrss_new_thread',
        'conversation_started',
        'new_track_release',
        'new_album_release',
        'artist_post',
        'show_reminder',
        'team_chat_message',
        'direct_message',
    ];
    if (in_array($type, $informational, true)) return false;

    $typePatterns = [
        'needs_owner', 'needs_input', 'needs_attention', 'action_required',
        'requires_action', 'approval_required', 'approval_request', 'review_request',
        'access_request', 'connection_request', 'collaboration_request',
        'collaborator_request', 'invite_request', 'invitation', 'assignment',
        'release_action', 'security_action', 'response_required',
    ];
    foreach ($typePatterns as $pattern) {
        if ($type === $pattern || str_contains($type, $pattern)) return true;
    }

    return (bool)preg_match(
        '/\b(?:needs? your (?:input|approval|attention|response)|requires? your (?:input|approval|attention|response)|action required|response required|approval (?:needed|required)|please (?:review|approve|respond)|awaiting your response|requested (?:access|approval)|invited you|wants to connect|needs? a decision|choose (?:an option|what to do))\b/u',
        $text
    );
}

function notification_attention_prompt(array $notification): string
{
    $prompt = trim((string)($notification['attention_prompt'] ?? ''));
    if ($prompt !== '') return mb_strimwidth($prompt, 0, 240, '…');
    return 'What do you want to do?';
}

function notification_attention_message(array $notification): string
{
    $parts = [];
    $title = trim((string)($notification['title'] ?? ''));
    $body = trim((string)($notification['body'] ?? ''));
    if ($title !== '') $parts[] = $title;
    if ($body !== '') $parts[] = $body;
    $parts[] = notification_attention_prompt($notification);
    return implode("\n\n", $parts);
}

function notification_attention_after(?array $user, int $afterId = 0, int $limit = 20): array
{
    $user ??= current_user();
    if($user&&function_exists('homeserver_shared_v210_refresh_cognition')){
        homeserver_shared_v210_refresh_cognition((int)($user['id']??0));
    }
    $pdo = db();
    if (!$user || !$pdo || !table_exists('notifications')) return [];

    if (function_exists('agent_chat_activity_reconcile')) {
        agent_chat_activity_reconcile($user);
    }

    $limit = max(1, min(50, $limit));
    try {
        if ($afterId > 0) {
            // Filter Brain rows in SQL, not after LIMIT, so high-volume agent
            // activity can never starve a real user-attention notification.
            $stmt = $pdo->prepare(
                "SELECT n.* FROM notifications n
                 WHERE n.user_id=? AND n.id>? AND " . notification_system_sql_predicate('n') . "
                 ORDER BY n.id ASC LIMIT {$limit}"
            );
            $stmt->execute([(int)$user['id'], $afterId]);
        } else {
            // Bootstrap only recent, unsurfaced user-facing attention. Agent
            // Brain has its own durable 14-day feed and never replays into Chat.
            if (table_exists('chat_messages') && table_exists('chat_conversations')) {
                $stmt = $pdo->prepare(
                    "SELECT n.*
                     FROM notifications n
                     WHERE n.user_id=?
                       AND " . notification_system_sql_predicate('n') . "
                       AND n.created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)
                       AND NOT EXISTS (
                         SELECT 1
                         FROM chat_messages m
                         INNER JOIN chat_conversations c ON c.id=m.conversation_id
                         WHERE c.user_id=n.user_id
                           AND m.role='assistant'
                           AND JSON_VALID(m.context_json)=1
                           AND CAST(JSON_UNQUOTE(JSON_EXTRACT(m.context_json,'$.attention.notification_id')) AS UNSIGNED)=n.id
                       )
                     ORDER BY n.created_at DESC,n.id DESC
                     LIMIT {$limit}"
                );
                $stmt->execute([(int)$user['id']]);
            } else {
                $stmt = $pdo->prepare(
                    "SELECT n.* FROM notifications n
                     WHERE n.user_id=? AND n.is_read=0
                       AND " . notification_system_sql_predicate('n') . "
                       AND n.created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)
                     ORDER BY n.created_at DESC,n.id DESC LIMIT {$limit}"
                );
                $stmt->execute([(int)$user['id']]);
            }
        }
        $rows = array_map(static fn(array $row):array=>notification_profile_projection_pa4b($pdo,$user,$row),vp3_cloud_alert_rows_r7($stmt->fetchAll()));
        if ($afterId < 1) $rows = array_reverse($rows);
        return array_values(array_filter($rows, 'notification_requires_attention'));
    } catch (Throwable $e) {
        return [];
    }
}

function notification_latest_id(?array $user = null): int
{
    $user ??= current_user();
    $pdo = db();
    if (!$user || !$pdo || !table_exists('notifications')) return 0;
    try {
        $stmt = $pdo->prepare('SELECT COALESCE(MAX(id),0) FROM notifications WHERE user_id=?');
        $stmt->execute([(int)$user['id']]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function create_notification(int $userId,string $type,string $title,string $body='',string $targetUrl='',string $sourceType='',?int $sourceId=null,?string $createdAt=null): void
{
    $pdo=db();if(!$pdo||$userId<1||!table_exists('notifications'))return;
    $owned=!$pdo->inTransaction();$savepoint='notification_'.bin2hex(random_bytes(6));
    try{
        if($owned)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT '.$savepoint);
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $owner=$pdo->prepare('SELECT id FROM users WHERE id=?'.$lock);$owner->execute([$userId]);
        if(!$owner->fetchColumn())throw new RuntimeException('Notification owner is unavailable.');
        notification_create_locked($userId,$type,$title,$body,$targetUrl,$sourceType,$sourceId,$createdAt);
        if($owned)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT '.$savepoint);
    }catch(Throwable $e){
        if($owned&&$pdo->inTransaction())$pdo->rollBack();
        elseif(!$owned&&$pdo->inTransaction()){$pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$pdo->exec('RELEASE SAVEPOINT '.$savepoint);}
        error_log('Notification create failed.');
    }
}

function notification_create_locked(
    int $userId,
    string $type,
    string $title,
    string $body = '',
    string $targetUrl = '',
    string $sourceType = '',
    ?int $sourceId = null,
    ?string $createdAt = null
): void {
    $pdo = db();

    if (!$pdo || $userId < 1 || !table_exists('notifications')) {
        return;
    }

    if(!vp3_cloud_alert_notice_r7(['type'=>$type,'source_type'=>$sourceType,'target_url'=>$targetUrl]))return;

    // profile_attention_from_event historically prefixes profile_ onto the
    // already-prefixed profile_view event. Normalize new writes while the read
    // path above remains backward-compatible with existing rows.
    if ($type === 'profile_profile_view') $type = 'profile_view';

    $type=mb_substr($type,0,50);$sourceType=mb_substr($sourceType,0,80);
    if ($sourceType !== '' && $sourceId !== null) {
            $check = $pdo->prepare(
                'SELECT id FROM notifications
                 WHERE user_id=? AND source_type=? AND source_id=? AND type=?
                 LIMIT 1'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'')
            );
            $check->execute([$userId, $sourceType, $sourceId, $type]);
            if ($check->fetch()) {
                return;
            }
        }

        $created = null;
        if ($createdAt !== null && trim($createdAt) !== '') {
            $timestamp = strtotime($createdAt);
            if ($timestamp !== false) $created = date('Y-m-d H:i:s', $timestamp);
        }

        if ($created !== null) {
            $stmt = $pdo->prepare(
                'INSERT INTO notifications
                 (user_id,type,title,body,target_url,source_type,source_id,created_at)
                 VALUES (?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $userId,
                mb_substr($type, 0, 50),
                mb_substr($title, 0, 190),
                mb_substr($body, 0, 500),
                mb_substr($targetUrl, 0, 500),
                mb_substr($sourceType, 0, 80),
                $sourceId,
                $created,
            ]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO notifications
                 (user_id,type,title,body,target_url,source_type,source_id)
                 VALUES (?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $userId,
                mb_substr($type, 0, 50),
                mb_substr($title, 0, 190),
                mb_substr($body, 0, 500),
                mb_substr($targetUrl, 0, 500),
                mb_substr($sourceType, 0, 80),
                $sourceId,
            ]);
        }
        $notificationId=(int)$pdo->lastInsertId();
        if($notificationId>0&&table_exists('vp3_main_pending_v2')){
            require_once __DIR__.'/main-feed-push-sources-v2.php';
            // A response can be projected onto its Chat card before the
            // worker runs. Keep the immutable phone notice as its authority.
            $phone=in_array($type,['phone_response','phone_stream','phone_location','phone_editor'],true);
            if(!$phone||($type===$sourceType&&$sourceId>0)){
                vp3_main_queue_v2($pdo,$userId,$type,(string)($phone?$sourceId:$notificationId),time());
            }
        }
        try{if($notificationId>0&&function_exists('vp3_cognitive_notification_event_v2380'))vp3_cognitive_notification_event_v2380($pdo,$userId,'notification.created',$notificationId,[
            'type'=>mb_substr($type,0,50),'source_type'=>mb_substr($sourceType,0,80),'source_id'=>$sourceId,
        ]);}catch(Throwable $e){error_log('Notification projection failed.');}
}

function create_notification_for_permission(
    string $permission,
    string $type,
    string $title,
    string $body = '',
    string $targetUrl = '',
    string $sourceType = '',
    ?int $sourceId = null
): void {
    $pdo = db();

    if (!$pdo || !table_exists('notifications')) {
        return;
    }

    try {
        $users = $pdo->query(
            'SELECT id,role FROM users WHERE is_active=1 ORDER BY id'
        )->fetchAll();

        foreach ($users as $user) {
            $user['roles'] = user_account_types_for_user_id(
                (int)$user['id'],
                (string)$user['role']
            );

            if (has_permission($permission, $user)) {
                create_notification(
                    (int)$user['id'],
                    $type,
                    $title,
                    $body,
                    $targetUrl,
                    $sourceType,
                    $sourceId
                );
            }
        }
    } catch (Throwable $e) {
        error_log('Notification permission fanout failed ('.get_class($e).', '.(int)$e->getCode().').');
    }
}

function mark_notification_read(int $notificationId, int $userId): void
{
    $pdo = db();
    if (!$pdo || $notificationId < 1 || $userId < 1) {
        return;
    }

    $profileGuard=function_exists('vp3_profile_attention_schema_ready_pa4b')?" AND COALESCE(source_type,'')<>'profile_event'":'';
    $stmt = $pdo->prepare(
        'UPDATE notifications
         SET is_read=1,read_at=COALESCE(read_at,NOW())
         WHERE id=? AND user_id=? AND ' . notification_system_sql_predicate().$profileGuard
    );
    $changed=notification_read_transaction_v1($pdo,static function()use($pdo,$stmt,$notificationId,$userId):int{
        $stmt->execute([$notificationId,$userId]);$changed=$stmt->rowCount();
        notification_sync_browser_reads_v1($pdo,$userId,$notificationId);
        return $changed;
    });
    if($changed>0&&function_exists('vp3_cognitive_notification_event_v2380'))vp3_cognitive_notification_event_v2380($pdo,$userId,'notification.read',$notificationId);
}

function mark_all_notifications_read(int $userId): void
{
    $pdo = db();
    if (!$pdo || $userId < 1) {
        return;
    }

    $profileGuard=function_exists('vp3_profile_attention_schema_ready_pa4b')?" AND COALESCE(source_type,'')<>'profile_event'":'';
    $stmt = $pdo->prepare(
        'UPDATE notifications
         SET is_read=1,read_at=COALESCE(read_at,NOW())
         WHERE user_id=? AND is_read=0 AND ' . notification_system_sql_predicate().$profileGuard
    );
    notification_read_transaction_v1($pdo,static function()use($pdo,$stmt,$userId):void{
        $stmt->execute([$userId]);notification_sync_browser_reads_v1($pdo,$userId);
    });
}

function notification_is_profile_order_pa5(array $row): bool
{
    return ($row['type']??null)==='profile_commerce_order_paid'
        &&($row['source_type']??null)==='profile_commerce_order'&&(int)($row['source_id']??0)>0;
}

/** Profile service, verified orders and actionable Radar updates have an explicit Chat handoff. */
function notification_is_profile_attention_v1341(array $row): bool
{
    if(notification_is_profile_order_pa5($row))return true;
    if(!notification_requires_attention($row))return false;
    $source=strtolower(trim((string)($row['source_type']??'')));
    $type=strtolower(trim((string)($row['type']??'')));
    return in_array($source,['profile_event','radar_event'],true)||in_array($type,['profile_view','profile_profile_view','profile_conversation_started'],true);
}

function notification_profile_attention_after_v1341(array $user,int $afterId=0,int $limit=25): array
{
    $pdo=db();$afterId=max(0,$afterId);$limit=max(1,min(25,$limit));
    $out=['ok'=>true,'complete'=>true,'voice_allowed'=>false,'latest_id'=>$afterId,'items'=>[]];
    if(!$pdo||!table_exists('notifications'))return ['ok'=>false,'complete'=>false,'voice_allowed'=>false,'latest_id'=>$afterId,'items'=>[],'error'=>'Notification state is unavailable.'];
    // The revision-aware controller owns all Profile sources. Legacy polling
    // remains available for its existing non-Profile attention integrations.
    $profileGuard=function_exists('vp3_profile_attention_schema_ready_pa4b')?" AND COALESCE(n.source_type,'')<>'profile_event'":'';
    $predicate=notification_system_sql_predicate('n');
    $hasAttention=table_exists('agent_attention_items');
    $active=$hasAttention?"NOT EXISTS (SELECT 1 FROM agent_attention_items a WHERE n.source_type='profile_event' AND a.source_event_id=n.source_id AND a.owner_user_id=n.user_id AND (a.status IN ('handled','ignored') OR (a.status='snoozed' AND a.snoozed_until>UTC_TIMESTAMP())))":'1=1';
    $wake=$hasAttention?" OR (n.source_type='profile_event' AND EXISTS (SELECT 1 FROM agent_attention_items a WHERE a.source_event_id=n.source_id AND a.owner_user_id=n.user_id AND a.status='snoozed' AND a.snoozed_until<=UTC_TIMESTAMP()))":'';
    $s=$pdo->prepare("SELECT n.* FROM notifications n WHERE n.user_id=? AND (n.id>? {$wake}) AND n.is_read=0 AND {$active}
      AND n.created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY) AND {$predicate}
      AND (n.source_type IN ('profile_event','radar_event') OR n.type IN ('profile_view','profile_profile_view','profile_conversation_started')) {$profileGuard}
      ORDER BY n.id ASC LIMIT 50");
    $s->execute([(int)$user['id'],$afterId]);
    foreach(vp3_cloud_alert_rows_r7($s->fetchAll()) as $row){
        $row=notification_profile_projection_pa4b($pdo,$user,$row);
        $out['latest_id']=max($out['latest_id'],(int)$row['id']);
        if(notification_is_profile_attention_v1341($row)){
            $out['items'][]=['id'=>(int)$row['id'],'type'=>(string)$row['type'],'title'=>(string)$row['title'],'body'=>(string)$row['body'],'target_url'=>(string)$row['target_url'],'prompt'=>notification_attention_prompt($row)];
            if(count($out['items'])>=$limit)break;
        }
    }
    return $out;
}

/** Canvas delivery has its own cursor and is independent of bell read state. */
function notification_profile_orders_after_pa5(PDO $pdo,int $owner,int $afterId): array
{
    $since=gmdate('Y-m-d H:i:s',time()-7*86400);
    $q=$pdo->prepare("SELECT id,type FROM notifications WHERE user_id=? AND id>? AND created_at>=?
        AND type='profile_commerce_order_paid' AND source_type='profile_commerce_order' AND source_id>0
        ORDER BY id ASC LIMIT 25");
    $q->execute([$owner,$afterId,$since]);
    $items=$q->fetchAll(PDO::FETCH_ASSOC);
    return ['ok'=>true,'latest_id'=>$items?(int)$items[count($items)-1]['id']:$afterId,'items'=>$items];
}
