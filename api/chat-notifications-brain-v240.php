<?php
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-eyes.php';
require_once dirname(__DIR__).'/includes/agent-activity-situations-v1.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function chat_notifications_v240_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function chat_notifications_v240_input(): array
{
    $raw = json_decode((string)file_get_contents('php://input'), true);
    return is_array($raw) ? $raw : $_POST;
}

function chat_notifications_v240_require_csrf(array $input): void
{
    $token = (string)($input['csrf_token'] ?? '');
    if ($token === '' || !hash_equals(csrf_token(), $token)) {
        chat_notifications_v240_json(['ok'=>false,'error'=>'Session expired. Refresh and try again.'], 419);
    }
}

function chat_notifications_v240_activity_events(PDO $pdo, int $userId, int $limit = 40): array
{
    if ($userId < 1 || !table_exists('agent_activity_events')) return [];
    if (function_exists('vp3_agent_memory_scope_current_context_v410')) {
        $scope = vp3_agent_memory_scope_current_context_v410();
        if ((int)($scope['user_id'] ?? 0) === $userId && (int)($scope['user_agent_id'] ?? 0) > 0) return [];
    }
    $limit = max(1, min(80, $limit));
    try {
        $stmt = $pdo->prepare(
            "SELECT id,surface,context_key,task_kind,task_title,previous_state,activity_state,reason,details_json,created_at
             FROM agent_activity_events
             WHERE user_id=? ORDER BY id DESC LIMIT {$limit}"
        );
        $stmt->execute([$userId]);
        return array_map(static function(array $row): array {
            $details = json_decode((string)($row['details_json'] ?? ''), true);
            if(is_array($details))unset($details['live_context'],$details['_vp3_live_binding']);
            return [
                'id'=>(int)$row['id'],
                'surface'=>(string)$row['surface'],
                'context_key'=>(string)$row['context_key'],
                'task_kind'=>(string)$row['task_kind'],
                'task_title'=>(string)$row['task_title'],
                'previous_state'=>(string)$row['previous_state'],
                'activity_state'=>(string)$row['activity_state'],
                'reason'=>(string)$row['reason'],
                'details'=>is_array($details) ? $details : [],
                'created_at'=>(string)$row['created_at'],
            ];
        }, $stmt->fetchAll() ?: []);
    } catch (Throwable $e) {
        return [];
    }
}

function chat_notifications_v240_history(PDO $pdo, int $userId, int $limit = 50): array
{
    if ($userId < 1 || !table_exists('agent_chat_archive')) return [];
    $limit = max(1, min(100, $limit));
    try {
        $stmt = $pdo->prepare(
            "SELECT id,conversation_id,source_message_id,role,input_mode,message_text,created_at,archived_at
             FROM agent_chat_archive
             WHERE user_id=? ORDER BY id DESC LIMIT {$limit}"
        );
        $stmt->execute([$userId]);
        return array_map(static fn(array $row): array => [
            'id'=>(int)$row['id'],
            'conversation_id'=>(int)$row['conversation_id'],
            'source_message_id'=>(int)$row['source_message_id'],
            'role'=>(string)$row['role'],
            'input_mode'=>(string)$row['input_mode'],
            'message'=>(string)$row['message_text'],
            'created_at'=>(string)$row['created_at'],
            'archived_at'=>(string)$row['archived_at'],
        ], $stmt->fetchAll() ?: []);
    } catch (Throwable $e) {
        return [];
    }
}

function chat_notifications_v240_brain_operations(array $user, int $limit = 60): array
{
    $agentId = function_exists('vp3_agent_memory_scope_current_v410') ? vp3_agent_memory_scope_current_v410($user) : 0;
    return array_map(static fn(array $row): array => [
        'id'=>(int)($row['id'] ?? 0),
        'type'=>(string)($row['type'] ?? ''),
        'title'=>(string)($row['title'] ?? ''),
        'body'=>(string)($row['body'] ?? ''),
        'target_url'=>(string)($row['target_url'] ?? ''),
        'source_type'=>(string)($row['source_type'] ?? ''),
        'source_id'=>max(0, (int)($row['source_id'] ?? 0)),
        'created_at'=>(string)($row['created_at'] ?? ''),
    ], notification_agent_brain_activity_after($user, 0, $limit, $agentId));
}

/**
 * Resolve exact hashes for the current v123 proactive candidate set. This is
 * intentionally server-side: Brain display titles are bounded/truncated, so
 * reconstructing identity from presentation text would be unsafe.
 */
function chat_notifications_v313_base_priority_hash_map(array $user): array
{
    if (!function_exists('agent_cognitive_loop_v310_base_candidates')) return [];
    $context = function_exists('agent_brain_v122_activity_context')
        ? agent_brain_v122_activity_context($user)
        : [];
    try {
        $map = [];
        foreach (agent_cognitive_loop_v310_base_candidates($user, $context) as $candidate) {
            if (!is_array($candidate)) continue;
            $key = trim((string)($candidate['key'] ?? $candidate['hash'] ?? ''));
            $hash = strtolower(trim((string)($candidate['hash'] ?? '')));
            if ($key !== '' && preg_match('/^[a-f0-9]{40}$/', $hash)) $map[$key] = $hash;
        }
        return $map;
    } catch (Throwable $e) {
        error_log('Activity Center Brain priority hash map failed: ' . $e->getMessage());
        return [];
    }
}

/**
 * Map the current cognitive priority identity back to the canonical proactive
 * suggestion hash. Proactive priorities come from the exact current candidate
 * map; notification and Analytics identities are deterministic. Unknown or
 * stale future key families are deliberately non-actionable rather than guessed.
 */
function chat_notifications_v313_priority_outcome_hash(array $priority, array $baseHashes = []): string
{
    $key = trim((string)($priority['key'] ?? ''));
    $source = trim((string)($priority['source'] ?? ''));
    $title = trim((string)($priority['title'] ?? ''));
    if ($key === '') return '';

    $mapped = strtolower(trim((string)($baseHashes[$key] ?? '')));
    if (preg_match('/^[a-f0-9]{40}$/', $mapped)) return $mapped;

    if (preg_match('/^notification:(\d+)$/', $key, $match)) {
        return sha1('notification|' . (int)$match[1]);
    }
    if ($source === 'analytics' && $title !== '' && !str_ends_with($title, '…')) {
        return sha1('analytics|' . $key . '|' . $title);
    }
    if (preg_match('/^[a-f0-9]{40}$/', $key)) return $key;
    return '';
}

function chat_notifications_v313_priority_outcome_map(PDO $pdo, int $userId, array $hashes): array
{
    $hashes = array_values(array_unique(array_filter(array_map(
        static fn(mixed $hash): string => preg_match('/^[a-f0-9]{40}$/', (string)$hash) ? (string)$hash : '',
        $hashes
    ))));
    if ($userId < 1 || !$hashes || !table_exists('agent_proactive_events')) return [];

    $placeholders = implode(',', array_fill(0, count($hashes), '?'));
    try {
        $stmt = $pdo->prepare(
            "SELECT suggestion_hash,event_type,context_json,created_at
             FROM agent_proactive_events
             WHERE user_id=? AND suggestion_hash IN ({$placeholders})
               AND event_type IN ('acted','dismissed')
             ORDER BY id DESC LIMIT 300"
        );
        $stmt->execute(array_merge([$userId], $hashes));
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $hash = (string)($row['suggestion_hash'] ?? '');
            if ($hash === '' || isset($out[$hash])) continue;
            $context = function_exists('agent_action_v313_feedback_context')
                ? agent_action_v313_feedback_context((string)($row['context_json'] ?? ''))
                : (json_decode((string)($row['context_json'] ?? ''), true) ?: []);
            $outcome = function_exists('agent_action_v313_normalize_outcome')
                ? agent_action_v313_normalize_outcome((string)($context['outcome'] ?? ''), (string)($row['event_type'] ?? ''))
                : ((string)($row['event_type'] ?? '') === 'dismissed' ? 'ignored' : 'acted');
            $out[$hash] = [
                'outcome'=>$outcome,
                'created_at'=>(string)($row['created_at'] ?? ''),
            ];
        }
        return $out;
    } catch (Throwable $e) {
        error_log('Activity Center Brain outcome lookup failed: ' . $e->getMessage());
        return [];
    }
}

function chat_notifications_v313_brain_priorities(array $user, PDO $pdo): array
{
    if (function_exists('vp3_agent_memory_scope_current_v410') && vp3_agent_memory_scope_current_v410($user) > 0) return [];
    if (!function_exists('agent_cognitive_loop_v310_state') || !function_exists('agent_cognitive_loop_v310_state_fresh')) return [];
    $state = agent_cognitive_loop_v310_state($user);
    if (!agent_cognitive_loop_v310_state_fresh($state)) return [];

    $baseHashes = chat_notifications_v313_base_priority_hash_map($user);
    $rows = [];
    $hashes = [];
    foreach (array_slice((array)($state['priorities'] ?? []), 0, 6) as $priority) {
        if (!is_array($priority)) continue;
        $hash = chat_notifications_v313_priority_outcome_hash($priority, $baseHashes);
        if ($hash !== '') $hashes[] = $hash;
        $rows[] = [
            'key'=>(string)($priority['key'] ?? ''),
            'title'=>(string)($priority['title'] ?? 'Agent Brain priority'),
            'reason'=>(string)($priority['reason'] ?? ''),
            'source'=>(string)($priority['source'] ?? 'agent_brain'),
            'url'=>(string)($priority['url'] ?? ''),
            'rank'=>max(1, (int)($priority['rank'] ?? count($rows) + 1)),
            'score'=>round((float)($priority['score'] ?? 0), 4),
            'score_delta'=>round((float)($priority['score_delta'] ?? 0), 4),
            'movement'=>(string)($priority['movement'] ?? 'same'),
            'outcome_factor'=>round((float)($priority['outcome_factor'] ?? 1), 4),
            'risk_level'=>(string)($priority['risk_level'] ?? 'low'),
            'requires_approval'=>!empty($priority['requires_approval']),
            'outcome_hash'=>$hash,
            'outcome'=>'',
            'outcome_at'=>'',
        ];
    }
    if (!$rows) return [];

    $outcomes = chat_notifications_v313_priority_outcome_map($pdo, (int)($user['id'] ?? 0), $hashes);
    foreach ($rows as &$row) {
        $hash = (string)$row['outcome_hash'];
        if ($hash !== '' && isset($outcomes[$hash])) {
            $row['outcome'] = (string)($outcomes[$hash]['outcome'] ?? '');
            $row['outcome_at'] = (string)($outcomes[$hash]['created_at'] ?? '');
        }
    }
    unset($row);
    return $rows;
}

function chat_notifications_v313_record_brain_outcome(PDO $pdo, array $user, array $input): array
{
    $agentId=max(0,(int)($input['agent_id']??0));
    if($agentId>0)throw new DomainException('Named Agent priorities are not yet produced by the namespace-aware priority engine.');
    if (!personal_capability_has_v242('agent_brain.access', $user)) {
        throw new DomainException('Agent Brain is not enabled for this account type.');
    }
    if (!function_exists('agent_action_v124_record_outcome')) {
        throw new DomainException('Agent Brain outcome learning is unavailable.');
    }

    $hash = strtolower(trim((string)($input['hash'] ?? '')));
    $outcome = strtolower(trim((string)($input['outcome'] ?? '')));
    if (!preg_match('/^[a-f0-9]{40}$/', $hash)) throw new DomainException('Priority identity is invalid.');
    if (!in_array($outcome, ['successful','resolved','unsuccessful','ignored'], true)) {
        throw new DomainException('Outcome is invalid.');
    }

    $priority = null;
    foreach (chat_notifications_v313_brain_priorities($user, $pdo) as $candidate) {
        $candidateHash = (string)($candidate['outcome_hash'] ?? '');
        if ($candidateHash !== '' && hash_equals($candidateHash, $hash)) {
            $priority = $candidate;
            break;
        }
    }
    if (!$priority) throw new DomainException('That priority is no longer active. Refresh Agent Brain and try again.');

    $current = (string)($priority['outcome'] ?? '');
    $final = ['successful','resolved','unsuccessful','ignored'];
    if (in_array($current, $final, true)) {
        if ($current !== $outcome) throw new DomainException('This priority already has a final outcome.');
        $state = chat_notifications_v240_state($user, $pdo, max(0,(int)($input['agent_id']??0)));
        $state['outcome_result'] = ['recorded'=>false,'duplicate'=>true,'outcome'=>$current];
        return $state;
    }

    $result = agent_action_v124_record_outcome($user, $hash, $outcome, 'brain', [
        'outcome'=>$outcome,
        'title'=>(string)($priority['title'] ?? ''),
        'source'=>(string)($priority['source'] ?? ''),
        'context'=>[
            'surface'=>'activity_center',
            'priority_key'=>(string)($priority['key'] ?? ''),
            'rank'=>(int)($priority['rank'] ?? 0),
            'score'=>(float)($priority['score'] ?? 0),
        ],
    ]);
    if (empty($result['recorded']) && empty($result['duplicate'])) {
        throw new DomainException('The outcome could not be recorded.');
    }

    $state = chat_notifications_v240_state($user, $pdo, max(0,(int)($input['agent_id']??0)));
    $state['outcome_result'] = $result;
    return $state;
}

function chat_notifications_v240_state(array $user, PDO $pdo, int $agentId=0, bool $includeYoutubeHistory=false): array
{
    if (function_exists('agent_chat_activity_reconcile')) {
        agent_chat_activity_reconcile($user);
    }

    $userId = (int)($user['id'] ?? 0);
    $namespace = vp3_cognitive_agent_namespace_v500($pdo, $user, max(0, $agentId));
    if (function_exists('vp3_agent_memory_scope_set_current_v410')) {
        vp3_agent_memory_scope_set_current_v410($userId, $agentId > 0 ? $agentId : null);
    }

    $brainAllowed = personal_capability_has_v242('agent_brain.access', $user);
    $readerIssues=[];
    $read=vp3_activity_optional_reader_v1($readerIssues);
    $brain = $brainAllowed ? $read('summary',static fn()=>agent_brain_schema_ready()?agent_brain_summary($user):[]) : [
        'archive_count'=>0,'memory_count'=>0,'themes'=>[],'dates'=>[],'files'=>[],'recent'=>[]
    ];
    $workingContext = $brainAllowed && function_exists('vp3_cognitive_context_activity_projection_v2420')
        ? $read('workingContext',static fn()=>vp3_cognitive_context_activity_projection_v2420($pdo, $user, $namespace))
        : ['build'=>'','agent_namespace'=>$namespace,'mode'=>'unavailable','live_session'=>null,'counts'=>[],'attention'=>['ready'=>false]];
    $turnState = $brainAllowed && function_exists('vp3_cognitive_turn_latest_state_v2430')
        ? $read('turnState',static fn()=>vp3_cognitive_turn_latest_state_v2430($pdo, $user, $namespace))
        : [];
    $continuity = $brainAllowed && function_exists('vp3_cognitive_continuity_activity_projection_v2440')
        ? $read('continuity',static fn()=>vp3_cognitive_continuity_activity_projection_v2440($pdo, $user, $namespace))
        : ['build'=>'','agent_namespace'=>$namespace,'focus'=>null,'items'=>[],'counts'=>[],'waiting_for_user'=>0,'open_count'=>0];
    $followthrough = $brainAllowed && function_exists('vp3_cognitive_followthrough_activity_projection_v2450')
        ? $read('followthrough',static fn()=>vp3_cognitive_followthrough_activity_projection_v2450($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'items'=>[],'counts'=>[],'projection_only'=>true];
    $supervision = $brainAllowed && function_exists('vp3_cognitive_supervision_activity_projection_v2460')
        ? $read('supervision',static fn()=>vp3_cognitive_supervision_activity_projection_v2460($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'issues'=>[],'counts'=>[],'projection_only'=>true];
    $autonomy = $brainAllowed && function_exists('vp3_cognitive_autonomy_activity_projection_v2470')
        ? $read('autonomy',static fn()=>vp3_cognitive_autonomy_activity_projection_v2470($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'items'=>[],'counts'=>[],'projection_only'=>true];
    $portfolio = $brainAllowed && function_exists('vp3_cognitive_portfolio_activity_projection_v2480')
        ? $read('portfolio',static fn()=>vp3_cognitive_portfolio_activity_projection_v2480($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'items'=>[],'counts'=>[],'capacity'=>[],'projection_only'=>true];
    $forecast = $brainAllowed && function_exists('vp3_cognitive_forecast_activity_projection_v2490')
        ? $read('forecast',static fn()=>vp3_cognitive_forecast_activity_projection_v2490($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'items'=>[],'counts'=>[],'conflicts'=>[],'projection_only'=>true];
    $optimization = $brainAllowed && function_exists('vp3_cognitive_optimization_activity_projection_v2510')
        ? $read('optimization',static fn()=>vp3_cognitive_optimization_activity_projection_v2510($pdo, $user, $namespace))
        : ['build'=>'','recommended_strategy'=>'','focus'=>null,'items'=>[],'scenarios'=>[],'counts'=>[],'projection_only'=>true];
    $resourceBudget = $brainAllowed && function_exists('vp3_cognitive_resource_activity_projection_v2520')
        ? $read('resourceBudget',static fn()=>vp3_cognitive_resource_activity_projection_v2520($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'reservations'=>[],'executors'=>[],'counts'=>[],'projection_only'=>true];
    $replanning = $brainAllowed && function_exists('vp3_cognitive_replanning_activity_projection_v2530')
        ? $read('replanning',static fn()=>vp3_cognitive_replanning_activity_projection_v2530($pdo, $user, $namespace))
        : ['build'=>'','health'=>'unavailable','replan_needed'=>false,'focus'=>null,'issues'=>[],'changes'=>[],'counts'=>[],'projection_only'=>true];
    $commitmentProtection = $brainAllowed && function_exists('vp3_cognitive_commitment_activity_projection_v2540')
        ? $read('commitmentProtection',static fn()=>vp3_cognitive_commitment_activity_projection_v2540($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'commitments'=>[],'counts'=>[],'projection_only'=>true];
    $economics = $brainAllowed && function_exists('vp3_cognitive_economics_activity_projection_v2550')
        ? $read('economics',static fn()=>vp3_cognitive_economics_activity_projection_v2550($pdo, $user, $namespace))
        : ['build'=>'','focus'=>null,'goals'=>[],'usage'=>[],'quota'=>[],'counts'=>[],'projection_only'=>true];
    $budgetGovernance = $brainAllowed && function_exists('vp3_cognitive_budget_activity_projection_v2560')
        ? $read('budgetGovernance',static fn()=>vp3_cognitive_budget_activity_projection_v2560($pdo, $user, $namespace))
        : ['build'=>'','configured'=>false,'focus'=>null,'policies'=>[],'held_goals'=>[],'counts'=>[],'manage_url'=>'','projection_only'=>false];
    $valueRoi = $brainAllowed && function_exists('vp3_cognitive_value_activity_projection_v2570')
        ? $read('valueRoi',static fn()=>vp3_cognitive_value_activity_projection_v2570($pdo, $user, $namespace))
        : ['build'=>'','configured'=>false,'focus'=>null,'goals'=>[],'profiles'=>[],'counts'=>[],'calibration'=>[],'manage_url'=>'','projection_only'=>false];
    $decisionCalibration = $brainAllowed && function_exists('vp3_cognitive_decision_activity_projection_v2580')
        ? $read('decisionCalibration',static fn()=>vp3_cognitive_decision_activity_projection_v2580($pdo, $user, $namespace, [
            'portfolio'=>$portfolio,'forecast'=>$forecast,'resource_budget'=>$resourceBudget,
            'replanning'=>$replanning,'value_roi'=>$valueRoi,
        ]))
        : ['build'=>'','ready'=>false,'calibration'=>[],'accuracy'=>[],'recent'=>[],'manage_url'=>''];
    $currentState = $brainAllowed && function_exists('vp3_cognitive_current_state_projection_v2590')
        ? $read('currentState',static fn()=>vp3_cognitive_current_state_projection_v2590($pdo, $user, $namespace))
        : ['build'=>'','ready'=>false,'session'=>[],'activity'=>[],'domains'=>[],'recent'=>[],'attention_candidate'=>null,'counts'=>[]];
    $currentStatePresentation = $brainAllowed && function_exists('vp3_cognitive_presentation_from_current_state_v2590')
        ? $read('currentStatePresentation',static fn()=>vp3_cognitive_presentation_from_current_state_v2590($currentState))
        : [];
    $entityGraph = $brainAllowed && function_exists('vp3_cognitive_entity_graph_projection_v2610')
        ? $read('entityGraph',static fn()=>vp3_cognitive_entity_graph_projection_v2610($pdo, $user, $namespace))
        : ['build'=>'','ready'=>false,'counts'=>[],'domain_counts'=>[],'diagnostics'=>[],'authority'=>[],'privacy'=>[]];
    $entityGraphPresentation = $brainAllowed && function_exists('vp3_cognitive_entity_graph_presentation_v2610')
        ? $read('entityGraphPresentation',static fn()=>vp3_cognitive_entity_graph_presentation_v2610($entityGraph))
        : [];
    $live = is_array($workingContext['live_session'] ?? null) ? $workingContext['live_session'] : null;
    $activity = $live ? [
        'state'=>(string)($live['status'] ?? 'idle'),
        'surface'=>(string)($live['surface'] ?? 'chat'),
        'task_title'=>trim((string)($live['context_key'] ?? '')) ?: 'Agent Chat',
        'context_key'=>(string)($live['context_key'] ?? ''),
        'last_activity_at'=>(string)($live['last_activity_at'] ?? ''),
    ] : ($agentId < 1 && $brainAllowed ? $read('session',static fn()=>agent_activity_v94_snapshot($user, 'chat', []),['state'=>'unavailable']) : [
        'state'=>'idle','surface'=>'chat','task_title'=>'Agent Chat'
    ]);
    $activityStream=vp3_activity_situations_v1($pdo,$user,$namespace);
    $youtubeHistory=null;
    if ($includeYoutubeHistory && $brainAllowed) {
        require_once dirname(__DIR__).'/includes/agent-connection-youtube-activity-v1.php';
        $youtubeHistory=$read('youtube',static fn()=>vp3_youtube_activity_v1($pdo,$user,$agentId));
    }
    $state=[
        'ok'=>true,
        'agent_voice_enabled'=>member_agent_voice_enabled($user),
        'agent_namespace'=>$namespace,
        'activity_stream'=>$activityStream,
        'notifications'=>[
            'unread'=>notification_unread_count($user),
            'items'=>notification_recent($user, 25),
        ],
        'attention_cursor'=>notification_latest_id($user),
        'brain'=>[
            'enabled'=>$brainAllowed,
            'namespace'=>$namespace,
            'archive_count'=>(int)($brain['archive_count'] ?? 0),
            'memory_count'=>(int)($brain['memory_count'] ?? 0),
            'themes'=>array_values(is_array($brain['themes'] ?? null) ? $brain['themes'] : []),
            'dates'=>array_values(is_array($brain['dates'] ?? null) ? $brain['dates'] : []),
            'files'=>array_values(is_array($brain['files'] ?? null) ? $brain['files'] : []),
            'recent'=>array_values(is_array($brain['recent'] ?? null) ? $brain['recent'] : []),
            'activity'=>$activity,
            'working_context'=>$workingContext,
            'turn_state'=>$turnState,
            'continuity'=>$continuity,
            'followthrough'=>$followthrough,
            'supervision'=>$supervision,
            'autonomy'=>$autonomy,
            'portfolio'=>$portfolio,
            'forecast'=>$forecast,
            'optimization'=>$optimization,
            'resource_budget'=>$resourceBudget,
            'replanning'=>$replanning,
            'commitment_protection'=>$commitmentProtection,
            'economics'=>$economics,
            'budget_governance'=>$budgetGovernance,
            'value_roi'=>$valueRoi,
            'decision_calibration'=>$decisionCalibration,
            'current_state'=>$currentState,
            'current_state_presentation'=>$currentStatePresentation,
            'entity_graph'=>[
                'build'=>$entityGraph['build']??'','ready'=>!empty($entityGraph['ready']),
                'counts'=>$entityGraph['counts']??[],'domain_counts'=>$entityGraph['domain_counts']??[],
                'health'=>[
                    'ok'=>empty($entityGraph['diagnostics']['conflicts']),
                    'truncated'=>!empty($entityGraph['diagnostics']['truncated']),
                    'unresolved_count'=>(int)($entityGraph['counts']['unresolved']??0),
                    'conflict_count'=>(int)($entityGraph['counts']['conflicts']??0),
                    'orphaned_seed_count'=>(int)($entityGraph['counts']['orphaned_seeds']??0),
                ],
                'authority'=>$entityGraph['authority']??[],'privacy'=>$entityGraph['privacy']??[],
            ],
            'entity_graph_presentation'=>$entityGraphPresentation,
            'priorities'=>$brainAllowed ? $read('priorities',static fn()=>chat_notifications_v313_brain_priorities($user, $pdo)) : [],
            'operations'=>$brainAllowed ? $read('operations',static fn()=>chat_notifications_v240_brain_operations($user, 60)) : [],
            'events'=>$brainAllowed ? $read('events',static fn()=>chat_notifications_v240_activity_events($pdo, $userId, 50)) : [],
            'eyes_events'=>$brainAllowed && function_exists('vp3_eyes_recent') ? $read('eyes_events',static fn()=>vp3_eyes_recent($pdo,$user,30)) : [],
        ],
        'history'=>$brainAllowed && function_exists('vp3_cognitive_context_history_rows_v2420')
            ? $read('history',static fn()=>vp3_cognitive_context_history_rows_v2420($pdo, $user, $namespace, 60, includeProactive:false))
            : [],
        'youtube_history'=>$youtubeHistory,
    ];
    if($readerIssues)$state['reader_issues']=$readerIssues;
    return $state;
}

function chat_notifications_v240_attention_rows(array $user, int $afterId): array
{
    $rows = notification_attention_after($user, $afterId, 25);
    return array_map(static fn(array $row): array => [
        'id'=>(int)($row['id'] ?? 0),
        'type'=>(string)($row['type'] ?? ''),
        'title'=>(string)($row['title'] ?? ''),
        'body'=>(string)($row['body'] ?? ''),
        'target_url'=>(string)($row['target_url'] ?? ''),
        'created_at'=>(string)($row['created_at'] ?? ''),
        'prompt'=>notification_attention_prompt($row),
    ], $rows);
}

function chat_notifications_v240_agent(PDO $pdo, int $userId, int $agentId): ?array
{
    if ($agentId < 1) return null;
    $agent = user_agent_get_v236($pdo, $userId, $agentId);
    if (!$agent || empty($agent['is_active'])) {
        throw new DomainException('The selected Agent Chat identity is unavailable.');
    }
    return $agent;
}

function chat_notifications_v240_conversation(PDO $pdo, array $user, ?array $agent, int $conversationId): int
{
    $userId = (int)$user['id'];
    if ($conversationId > 0) {
        if ($agent) {
            $check = $pdo->prepare('SELECT id FROM chat_conversations WHERE id=? AND user_id=? AND user_agent_id=? LIMIT 1');
            $check->execute([$conversationId, $userId, (int)$agent['id']]);
        } else {
            $check = $pdo->prepare('SELECT id FROM chat_conversations WHERE id=? AND user_id=? AND user_agent_id IS NULL LIMIT 1');
            $check->execute([$conversationId, $userId]);
        }
        if ($check->fetchColumn()) return $conversationId;
    }

    require_once dirname(__DIR__).'/includes/main-feed-v1.php';
    $chat=vp3_first_chat_v1($pdo,$userId,(int)($agent['id']??0),(int)artist_workspace_v181_scope_id($user));
    if(!$chat)throw new DomainException('Create a chat with + first.');
    return (int)$chat['id'];
}

function chat_notifications_v240_contextual_decision(PDO $pdo, int $userId, array $notification): ?array
{
    if (!function_exists('profile_visitor_attention_decision_v243')) return null;
    try {
        $decision = profile_visitor_attention_decision_v243($pdo, $userId, $notification);
        return is_array($decision) ? $decision : null;
    } catch (Throwable $e) {
        error_log('Profile visitor attention enrichment failed: ' . $e->getMessage());
        return null;
    }
}

function chat_notifications_v240_action_label(array $notification): string
{
    $type = strtolower(trim((string)($notification['type'] ?? '')));
    if (preg_match('/approval|review|request|needs_|required/', $type)) return 'Review';
    return 'Open';
}

function chat_notifications_v240_activity_context(array $notification): array
{
    $type=strtolower(trim((string)($notification['type']??'')));
    $presenceUpdate=$type==='homeserver_connection_update';
    return [
        'kind'=>$presenceUpdate?'agent_status_update':'user_attention',
        'status'=>$presenceUpdate?'informational':'needs_response',
        'source_type'=>(string)($notification['source_type'] ?? ''),
        'source_id'=>max(0, (int)($notification['source_id'] ?? 0)),
        'occurred_at'=>(string)($notification['created_at'] ?? ''),
    ];
}

function chat_notifications_v240_present_attention_locked(PDO $pdo, array $user, array $input): array
{
    $userId = (int)$user['id'];
    $notificationId = max(0, (int)($input['notification_id'] ?? 0));
    if ($notificationId < 1) throw new DomainException('Notification is required.');

    $stmt = $pdo->prepare('SELECT * FROM notifications WHERE id=? AND user_id=? LIMIT 1');
    $stmt->execute([$notificationId, $userId]);
    $notification = $stmt->fetch();
    if (!$notification) throw new DomainException('Notification was not found.');
    if (($notification['source_type'] ?? '') === 'agent_connection_activation') {
        require_once dirname(__DIR__).'/includes/agent-connection-notice-v1.php';
        $agent = chat_notifications_v240_agent($pdo,$userId,max(0,(int)($input['agent_id'] ?? 0)));
        return agent_connection_notice_present_v1($pdo,$user,$notification,max(0,(int)($input['conversation_id'] ?? 0)),(int)($agent['id'] ?? 0));
    }
    if(notification_is_profile_order_pa5($notification)){
        require_once dirname(__DIR__).'/includes/profile-order-announcement-pa5.php';
        $agent=chat_notifications_v240_agent($pdo,$userId,max(0,(int)($input['agent_id']??0)));
        return vp3_profile_order_present_pa5($pdo,$user,$notification,max(0,(int)($input['conversation_id']??0)),(int)($agent['id']??0));
    }
    if(notification_is_profile_attention_v1341($notification)){
        require_once dirname(__DIR__).'/includes/profile-agent-handoff-pa3.php';
        if(vp3_profile_handoff_notification_owned_pa3($pdo,$user,$notification)){
            // Delivery to the canvas is separate from notification read/voice.
            // Only the exact visible card ACK can start the pickup deadline.
            return ['ok'=>true,'handled'=>false,'notification_id'=>$notificationId,
                'presentation_owner'=>'profile_handoff_pa3','voice_allowed'=>false];
        }
        if(function_exists('vp3_profile_speech_notification_owned_pa4a')
            &&vp3_profile_speech_notification_owned_pa4a($pdo,$user,$notification)){
            // The exact saved arrival owns narration. Keep its notification and
            // attention state intact; playback does not acknowledge a visitor.
            return ['ok'=>true,'handled'=>false,'notification_id'=>$notificationId,
                'presentation_owner'=>'profile_speech_pa4a','voice_allowed'=>false];
        }
    }
    if(($notification['source_type']??null)==='profile_event'){
        require_once dirname(__DIR__).'/includes/profile-attention-pa4b.php';
        return vp3_profile_attention_present_pa4b($pdo,$user,$input);
    }
    if(notification_is_profile_source_pa4b($notification)){
        // A display type alone is not an exact source, permission or voice grant.
        return ['ok'=>true,'handled'=>false,'notification_id'=>$notificationId,'presentation_owner'=>'profile_attention_pa4b','voice_allowed'=>false,'source_status'=>'historical_unverified','reason'=>'source_unverified'];
    }
    if(function_exists('vp3_cognitive_presentation_owns_attention_v510')&&vp3_cognitive_presentation_owns_attention_v510()&&!notification_is_profile_attention_v1341($notification)){
        return ['ok'=>true,'handled'=>false,'presentation_owner'=>'cognitive_runtime_v510','notification_id'=>max(0,(int)($input['notification_id']??0))];
    }
    if (!notification_requires_attention($notification)) {
        return ['ok'=>true,'handled'=>false,'notification_id'=>$notificationId];
    }

    $agent = chat_notifications_v240_agent($pdo, $userId, max(0, (int)($input['agent_id'] ?? 0)));
    if ($agent) {
        $existing = $pdo->prepare(
            "SELECT m.id,m.conversation_id,m.message,m.context_json
             FROM chat_messages m
             INNER JOIN chat_conversations c ON c.id=m.conversation_id
             WHERE c.user_id=? AND c.user_agent_id=?
               AND m.role='assistant'
               AND JSON_VALID(m.context_json)=1
               AND CAST(JSON_UNQUOTE(JSON_EXTRACT(m.context_json,'$.attention.notification_id')) AS UNSIGNED)=?
             ORDER BY m.id DESC LIMIT 1"
        );
        $existing->execute([$userId, (int)$agent['id'], $notificationId]);
    } else {
        $existing = $pdo->prepare(
            "SELECT m.id,m.conversation_id,m.message,m.context_json
             FROM chat_messages m
             INNER JOIN chat_conversations c ON c.id=m.conversation_id
             WHERE c.user_id=? AND c.user_agent_id IS NULL
               AND m.role='assistant'
               AND JSON_VALID(m.context_json)=1
               AND CAST(JSON_UNQUOTE(JSON_EXTRACT(m.context_json,'$.attention.notification_id')) AS UNSIGNED)=?
             ORDER BY m.id DESC LIMIT 1"
        );
        $existing->execute([$userId, $notificationId]);
    }

    if ($row = $existing->fetch()) {
        $ctx = json_decode((string)($row['context_json'] ?? ''), true);
        return [
            'ok'=>true,'handled'=>true,'duplicate'=>true,
            'notification_id'=>$notificationId,
            'conversation_id'=>(int)$row['conversation_id'],
            'message_id'=>(int)$row['id'],
            'message'=>(string)$row['message'],
            'actions'=>is_array($ctx['actions'] ?? null) ? $ctx['actions'] : [],
            'activity'=>is_array($ctx['activity'] ?? null) ? $ctx['activity'] : [],
        ];
    }

    $conversationId = chat_notifications_v240_conversation(
        $pdo,
        $user,
        $agent,
        max(0, (int)($input['conversation_id'] ?? 0))
    );
    $decision = chat_notifications_v240_contextual_decision($pdo, $userId, $notification);
    $message = is_array($decision) && trim((string)($decision['message'] ?? '')) !== ''
        ? trim((string)$decision['message'])
        : notification_attention_message($notification);
    $prompt = is_array($decision) && trim((string)($decision['prompt'] ?? '')) !== ''
        ? trim((string)$decision['prompt'])
        : notification_attention_prompt($notification);
    $contact = is_array($decision) && is_array($decision['contact'] ?? null)
        ? $decision['contact']
        : [];

    $target = trim((string)($notification['target_url'] ?? ''));
    $actions = $target !== '' ? [[
        'type'=>'open_url',
        'label'=>chat_notifications_v240_action_label($notification),
        'url'=>$target,
    ]] : [];
    $activity = chat_notifications_v240_activity_context($notification);
    $notificationType=strtolower(trim((string)($notification['type']??'')));
    $presenceUpdate=$notificationType==='homeserver_connection_update';
    $context = [
        'sources'=>[[
            'source'=>'notification:' . $notificationId,
            'title'=>$presenceUpdate?'HomeServer connection status':($contact ? 'Profile visitor attention' : 'User attention notification'),
        ]],
        'media'=>[],
        'stem_media'=>[],
        'playlist_title'=>'',
        'actions'=>$actions,
        'activity'=>$activity,
        'attention'=>[
            'required'=>!$presenceUpdate,
            'priority'=>notification_is_profile_attention_v1341($notification)?'high':'normal',
            'notification_id'=>$notificationId,
            'notification_type'=>(string)($notification['type'] ?? ''),
            'prompt'=>$presenceUpdate?'':$prompt,
            'response_timeout_ms'=>$presenceUpdate?0:10000,
            'target_url'=>$target,
            'profile_contact'=>$contact,
        ],
    ];
    $contextJson = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $attentionCreatedAt = trim((string)($notification['created_at'] ?? ''));
    if ($attentionCreatedAt === '' || strtotime($attentionCreatedAt) === false) {
        $attentionCreatedAt = date('Y-m-d H:i:s');
    }

    $insert = $pdo->prepare("INSERT INTO chat_messages (conversation_id,user_id,role,message,context_json,created_at) VALUES (?,NULL,'assistant',?,?,?)");
    $insert->execute([
        $conversationId,
        $message,
        is_string($contextJson) ? $contextJson : '{}',
        $attentionCreatedAt,
    ]);
    $messageId = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE chat_conversations SET updated_at=NOW() WHERE id=? AND user_id=?')
        ->execute([$conversationId, $userId]);

    return [
        'ok'=>true,'handled'=>true,'duplicate'=>false,
        'notification_id'=>$notificationId,
        'conversation_id'=>$conversationId,
        'message_id'=>$messageId,
        'message'=>$message,
        'prompt'=>$prompt,
        'actions'=>$actions,
        'activity'=>$activity,
        'profile_contact'=>$contact,
        'response_timeout_ms'=>10000,
    ];
}

function chat_notifications_v240_present_attention(PDO $pdo,array $user,array $input): array
{
    // Profile lifecycle takes the public conversation lock before attention.
    // Do not invert that order through the legacy global-owner wrapper.
    $profileNote=$pdo->prepare("SELECT id FROM notifications WHERE id=? AND user_id=? AND source_type='profile_event'");
    $profileNote->execute([max(0,(int)($input['notification_id']??0)),(int)$user['id']]);
    if($profileNote->fetchColumn())return chat_notifications_v240_present_attention_locked($pdo,$user,$input);
    $owned=!$pdo->inTransaction();$savepoint='attention_'.bin2hex(random_bytes(6));
    if($owned)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT '.$savepoint);
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $s=$pdo->prepare('SELECT id FROM users WHERE id=?'.$lock);$s->execute([(int)$user['id']]);
        if(!$s->fetchColumn())throw new DomainException('Notification owner is unavailable.');
        $result=chat_notifications_v240_present_attention_locked($pdo,$user,$input);
        if($owned)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT '.$savepoint);
    }catch(Throwable $e){
        if($owned&&$pdo->inTransaction())$pdo->rollBack();
        elseif(!$owned&&$pdo->inTransaction()){$pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$pdo->exec('RELEASE SAVEPOINT '.$savepoint);}
        throw $e;
    }
    if(!empty($result['preserve_unread']))return $result;
    if(!array_key_exists('voice_allowed',$result))$result['voice_allowed']=empty($result['duplicate']);
    if(!empty($result['handled'])&&empty($result['duplicate'])&&function_exists('vp3_cognitive_attention_arbitrate_v2410')){
        // The canonical attention policy still owns voice, focus and budget.
        $result['voice_allowed']=false;
        try{
            $s=$pdo->prepare('SELECT * FROM notifications WHERE id=? AND user_id=?');
            $s->execute([(int)$result['notification_id'],(int)$user['id']]);$note=$s->fetch();
            $namespace=vp3_cognitive_agent_namespace_v500($pdo,$user,max(0,(int)($input['agent_id']??0)));
            $signal=vp3_cognitive_attention_notification_row_signal_v2410($user,$note);
            $context=vp3_cognitive_presentation_context_v500($pdo,$user,['voice_candidate_allowed'=>true]);
            $decision=vp3_cognitive_attention_arbitrate_v2410($pdo,$user,$namespace,$signal,$context);
            $result['voice_allowed']=!empty($decision['voice']);
            vp3_cognitive_attention_mark_delivered_v2410($pdo,$user,$namespace,(string)$signal['key']);
        }catch(Throwable $e){error_log('Profile attention voice policy unavailable.');}
    }
    if(!empty($result['handled'])&&empty($result['duplicate'])&&personal_capability_has_v242('agent_brain.access',$user)){
        try{agent_brain_archive_and_parse($user,(int)$result['conversation_id'],(int)$result['message_id'],'assistant',(string)$result['message'],'text');}
        catch(Throwable $e){error_log('Profile attention Brain archive unavailable.');}
    }
    return $result;
}

$user = current_user();
if (!$user) chat_notifications_v240_json(['ok'=>false,'error'=>'login_required'], 401);
if (isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])
    && !hash_equals(vp3_catch_up_page_binding_v1($user), (string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])) {
    chat_notifications_v240_json(['ok'=>false,'code'=>'account_changed','error'=>'Your Chat session changed. Refresh to continue.'], 403);
}
$pdo = db();
if (!$pdo) chat_notifications_v240_json(['ok'=>false,'error'=>'database_unavailable'], 503);

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$input = $method === 'POST' ? chat_notifications_v240_input() : $_GET;
$action = trim((string)($input['action'] ?? 'state'));
if (!has_permission('chat.access', $user)&&!in_array($action,['profile_attention_state','profile_attention_item','profile_attention_present','profile_attention_ack','profile_attention_update'],true)) chat_notifications_v240_json(['ok'=>false,'error'=>'forbidden'], 403);

try {
    if(in_array($action,['profile_attention_state','profile_attention_item','profile_attention_present','profile_attention_ack','profile_attention_update'],true)){
        require_once dirname(__DIR__).'/includes/profile-attention-pa4b.php';
        $read=in_array($action,['profile_attention_state','profile_attention_item'],true);
        if($method!==($read?'GET':'POST'))chat_notifications_v240_json(['ok'=>false,'complete'=>false,'counts'=>null,'voice_allowed'=>false,'error'=>'This action uses '.($read?'GET':'POST').'.'],405);
        if(!$read)chat_notifications_v240_require_csrf($input);
        if($read&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $result=match($action){
            'profile_attention_state'=>vp3_profile_attention_state_pa4b($pdo,$user,$input),
            'profile_attention_item'=>vp3_profile_attention_item_pa4b($pdo,$user,$input),
            'profile_attention_present'=>vp3_profile_attention_present_pa4b($pdo,$user,$input),
            'profile_attention_ack'=>vp3_profile_attention_ack_pa4b($pdo,$user,$input),
            'profile_attention_update'=>vp3_profile_attention_update_pa4b($pdo,$user,$input),
        };
        chat_notifications_v240_json($result);
    }
    if ($method === 'GET' && $action === 'state') {
        // The existing large Brain projection must not hold the session ahead
        // of the independent live work feed. Allocate any missing CSRF token
        // before closing; projection below does not write session state.
        csrf_token();
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        chat_notifications_v240_json(chat_notifications_v240_state($user, $pdo, max(0,(int)($input['agent_id']??0)),
            ($input['youtube_history']??null)==='1'));
    }
    if ($method === 'GET' && $action === 'history') {
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $namespace=vp3_cognitive_agent_namespace_v500($pdo,$user,max(0,(int)($input['agent_id']??0)));
        chat_notifications_v240_json(['ok'=>true,'agent_namespace'=>$namespace,
            'history'=>personal_capability_has_v242('agent_brain.access',$user)
                ? vp3_cognitive_context_history_rows_v2420($pdo,$user,$namespace) : []]);
    }
    if ($method === 'GET' && $action === 'attention') {
        // The separate, read-only attention streams can be slow on shared
        // hosting. They must not hold a session lock ahead of Chat or calls.
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        if (($input['scope'] ?? null) === 'connection_activations') {
            require_once dirname(__DIR__).'/includes/agent-connection-notice-v1.php';
            chat_notifications_v240_json(agent_connection_notice_after_v1($pdo,$user,max(0,(int)($input['after_id'] ?? 0))));
        }
        if(($input['scope']??null)==='profile_orders'){
            chat_notifications_v240_json(notification_profile_orders_after_pa5($pdo,(int)$user['id'],max(0,(int)($input['after_id']??0))));
        }
        if((string)($input['scope']??'')==='profile'){
            chat_notifications_v240_json(notification_profile_attention_after_v1341($user,max(0,(int)($input['after_id']??0))));
        }
        $afterId = max(0, (int)($input['after_id'] ?? 0));
        chat_notifications_v240_json([
            'ok'=>true,
            'latest_id'=>notification_latest_id($user),
            'items'=>chat_notifications_v240_attention_rows($user, $afterId),
        ]);
    }
    if ($method !== 'POST') {
        chat_notifications_v240_json(['ok'=>false,'error'=>'POST is required.'], 405);
    }
    chat_notifications_v240_require_csrf($input);

    if(in_array($action,['doorbell_presence','doorbell_list','doorbell_delivery','doorbell_ack'],true)){
        require_once dirname(__DIR__).'/includes/profile-agent-handoff-pa3.php';
        $result=match($action){
            'doorbell_presence'=>vp3_profile_handoff_presence_pa3($pdo,$user,$input),
            'doorbell_list'=>vp3_profile_handoff_owner_list_pa3($pdo,$user,$input),
            'doorbell_delivery'=>vp3_profile_handoff_delivery_pa3($pdo,$user,$input),
            'doorbell_ack'=>vp3_profile_handoff_ack_pa3($pdo,$user,$input),
        };
        chat_notifications_v240_json(['ok'=>true]+$result);
    }

    if ($action === 'present_attention') {
        chat_notifications_v240_json(chat_notifications_v240_present_attention($pdo, $user, $input));
    }
    if ($action === 'brain_outcome') {
        chat_notifications_v240_json(chat_notifications_v313_record_brain_outcome($pdo, $user, $input));
    }
    if ($action === 'mark_read') {
        $id = max(0, (int)($input['notification_id'] ?? 0));
        if ($id < 1) {
            chat_notifications_v240_json(['ok'=>false,'error'=>'notification_required'], 400);
        }
        $note=$pdo->prepare("SELECT id FROM notifications WHERE id=? AND user_id=? AND source_type='profile_event'");$note->execute([$id,(int)$user['id']]);
        if($note->fetchColumn()){
            require_once dirname(__DIR__).'/includes/profile-attention-pa4b.php';
            chat_notifications_v240_json(vp3_profile_attention_update_pa4b($pdo,$user,array_replace($input,['operation'=>'read'])));
        }
        mark_notification_read($id, (int)$user['id']);
        chat_notifications_v240_json(chat_notifications_v240_state($user, $pdo, max(0,(int)($input['agent_id']??0))));
    }
    if ($action === 'mark_all_read') {
        // Bulk drawer input has no captured revision for Profile generations.
        mark_all_notifications_read((int)$user['id']);
        chat_notifications_v240_json(chat_notifications_v240_state($user, $pdo, max(0,(int)($input['agent_id']??0))));
    }

    chat_notifications_v240_json(['ok'=>false,'error'=>'unknown_action'], 400);
} catch (VP3ProfileAttentionException $e) {
    chat_notifications_v240_json(['contract'=>VP3_PROFILE_ATTENTION_PA4B,'ok'=>false,'complete'=>false,'counts'=>null,'voice_allowed'=>false,'code'=>$e->publicCode,'error'=>$e->getMessage()],$e->httpStatus);
} catch (VP3ProfileHandoffException $e) {
    chat_notifications_v240_json(['ok'=>false,'code'=>$e->publicCode,'error'=>$e->getMessage()],$e->httpStatus);
} catch (DomainException $e) {
    chat_notifications_v240_json(['ok'=>false,'error'=>$e->getMessage()], 400);
} catch (Throwable $e) {
    if($action==='state'&&$method==='GET'&&in_array($e->getCode(),[401,403,404,409,419,422],true)){
        chat_notifications_v240_json(['ok'=>false,'error'=>'Your activity context changed. Reload Chat.'],403);
    }
    error_log('Stonefellow notification brain drawer v240 error: ' . $e->getMessage());
    chat_notifications_v240_json(['ok'=>false,'complete'=>false,'counts'=>null,'voice_allowed'=>false,'error'=>'Activity Center is temporarily unavailable.'], 503);
}
