<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-runtime-v1.php';

require_once __DIR__.'/agent-worker-cloud-v1910.php';
require_once __DIR__.'/agent-event-infrastructure-v1920.php';
require_once __DIR__.'/agent-chat-boundary-v380.php';
require_once __DIR__.'/agent-capability-chat-v1.php';
require_once __DIR__.'/knowledge-retrieval-v162.php';
require_once __DIR__.'/participant-updates-v1.php';
require_once __DIR__.'/coding-canvas-store-v1.php';
require_once __DIR__.'/coding-canvas-source-v1.php';
require_once __DIR__.'/coding-canvas-provider-v1.php';
require_once __DIR__.'/coding-canvas-chat-v1.php';

/** Exact native meter evidence; unknown usage is never presented as zero tokens. */
function vp3_coding_canvas_provider_attempt_v1(PDO $pdo,array $run): ?array
{
    if(!vp3_ai_service_usage_ready_v1($pdo))return null;
    $goal=json_decode($run['goal'],true,16,JSON_THROW_ON_ERROR);
    try{$q=$pdo->prepare("SELECT service_status,usage_known,total_tokens,latency_ms FROM ai_execution_ledger
        WHERE user_id=? AND run_id=? AND service_job_key=? AND COALESCE(agent_id,0)=? AND conversation_id=?
        AND service_key=? ORDER BY id DESC LIMIT 1");
    $params=[(int)$run['owner_user_id'],(int)$run['id'],hash('sha256','run:'.$run['id']),(int)$run['agent_id'],
        (int)$goal['conversation_id'],$run['capability_key']==='coding.repair'?'code_repair':'code_build'];
    foreach($params as $index=>$value)$q->bindValue($index+1,$value,is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR);
    $q->execute();
    $row=$q->fetch(PDO::FETCH_ASSOC);}catch(PDOException){return null;}
    if(!$row)return null;
    $known=(int)$row['usage_known']===1;
    return ['status'=>in_array($row['service_status'],['pending','completed','failed','unknown','rejected','aborted'],true)?$row['service_status']:'unknown',
        'usage_known'=>$known,'tokens'=>$known?max(0,(int)$row['total_tokens']):null,
        'duration_ms'=>max(0,(int)$row['latency_ms'])];
}

function vp3_coding_canvas_scope_v1(PDO $pdo, array $user, int $agentId, int $conversationId): array
{
    if (vp3_participant_scope_v1() !== null || !has_permission('chat.access', $user)) {
        throw new RuntimeException('Private owner Chat is required.', 403);
    }
    try {
        $agent = vp3_agent_chat_resolve_agent_v380($pdo, $user, $agentId);
    } catch (RuntimeException $error) {
        if ($error instanceof PDOException) throw $error;
        throw new RuntimeException('This Agent is unavailable.', 403);
    }
    $principal = vp3_agent_chat_principal_v380($user, $agent);
    if (!knowledge_retrieval_v162_owner_session($user, $principal)) {
        throw new RuntimeException('Private owner Chat is required.', 403);
    }
    $live = vp3_capability_live_user_v1($pdo, $user, $principal, ['conversation_id' => $conversationId], null);
    if (!personal_knowledge_available($live)) {
        throw new RuntimeException('Private Knowledge Base access is required.', 403);
    }
    return $live;
}

function vp3_coding_canvas_job_row_v1(PDO $pdo, array $user, int $runId): array
{
    $row = agent_workflow_row_v1400($pdo, (int)$user['id'], $runId);
    if (($row['source_kind'] ?? '') !== 'coding_canvas'
        || !in_array($row['capability_key'] ?? '', ['coding.build', 'coding.repair'], true)) {
        throw new RuntimeException('Coding job unavailable.', 404);
    }
    return $row;
}

function vp3_coding_canvas_job_view_v1(PDO $pdo, array $row): array
{
    $goal = json_decode((string)$row['goal'], true, 16, JSON_THROW_ON_ERROR);
    $state = match ($row['status']) {
        'approved', 'queued' => 'queued',
        'executing' => 'running',
        'paused' => 'paused',
        'completed' => 'ready',
        'cancelled' => 'stopped',
        default => 'failed',
    };
    $revision = null;
    if ($state === 'ready') {
        $stmt = $pdo->prepare("SELECT result_json FROM agent_workflow_receipts WHERE run_id=? AND owner_user_id=? AND status='completed' ORDER BY id DESC LIMIT 1");
        $stmt->execute([(int)$row['id'], (int)$row['owner_user_id']]);
        $receipt = json_decode((string)$stmt->fetchColumn(), true);
        $revision = ($receipt['canvas_id'] ?? '') === $goal['canvas_id'] ? (int)($receipt['canvas_revision'] ?? 0) : 0;
        if ($revision < 1) {
            $revision = null;
            $state = 'failed';
        }
    }
    $failure = $state === 'failed' ? (string)($row['last_error_class'] ?? '') : '';
    if ($state === 'ready') {
        $saved = $pdo->prepare('SELECT 1 FROM vp3_coding_canvas_versions_v1 v
            JOIN vp3_coding_canvases_v1 c ON c.id=v.canvas_id
            JOIN artist_transcript_folders_v177 f ON f.id=c.folder_id AND f.created_by_user_id=c.owner_user_id
            WHERE c.owner_user_id=? AND c.agent_id=? AND c.id=? AND v.run_id=? AND v.revision=?');
        $saved->execute([(int)$row['owner_user_id'], (int)$row['agent_id'], $goal['canvas_id'], (int)$row['id'], $revision]);
        if (!$saved->fetchColumn()) { $state = 'failed'; $revision = null; $failure = 'coding_result_unavailable'; }
    }
    if ($state === 'failed' && $row['status'] === 'completed') $failure = 'coding_result_unavailable';
    $reason = $state !== 'failed' ? '' : match ($failure) {
        'coding_quota' => 'Your Coding Agent token budget is exhausted.',
        'coding_access_changed' => 'The Canvas, model, or account access changed. Start a new request.',
        'lease_expired' => 'The Coding Agent run expired. You can start a new request.',
        'coding_output_incomplete' => 'The model stopped before finishing the app. Edit the request into a smaller change or retry the saved request.',
        'coding_output_limit' => 'The model stopped before finishing the app because it reached its output limit. Received code was kept. Review Incoming code, then edit or retry the saved request.',
        'coding_invalid_source' => 'The model returned code that Canvas could not use. Edit the request or retry the saved request.',
        'coding_provider_unconfirmed' => 'The provider attempt could not be confirmed. It may have used API tokens. Review received code and usage before starting another run.',
        'coding_provider_timeout' => 'The provider response timed out. It may have used API tokens. Received code was kept when available.',
        'coding_provider_connection' => 'The provider connection ended without a complete response. It may have used API tokens. Received code was kept when available.',
        'coding_provider_server' => 'The provider returned a service error before confirming a complete response. It may have used API tokens.',
        'coding_provider_response' => 'The provider response was interrupted or incomplete. It may have used API tokens. Review received code before retrying.',
        'coding_provider_rejected' => 'The provider rejected this request. Check the selected model and API account before starting another run.',
        'coding_provider_unavailable' => 'The model provider could not complete the request. Check the selected model and retry when available.',
        'coding_provider_rate_limited' => 'The model provider rate-limited this request. Wait briefly before retrying the saved request.',
        'coding_provider_credits' => 'The selected provider reported insufficient API credits. Add credits or choose another model before retrying.',
        'coding_usage_unconfirmed' => 'The provider did not confirm usage, so this draft could not be saved. Check AI usage before retrying.',
        'coding_result_unavailable' => 'This run finished, but its saved draft is no longer available. Open Saved canvases to choose a current version.',
        default => 'The Coding Agent could not save a draft. You can start a new request.',
    };
    return [
        'run_id' => (int)$row['id'],
        'conversation_id' => (int)$goal['conversation_id'],
        'canvas_id' => $goal['canvas_id'],
        'state' => $state,
        'revision' => $revision,
        'reason' => $reason,
        'operation' => $row['capability_key'] === 'coding.repair' ? 'repair' : 'build',
        'can_retry' => in_array($row['status'], ['failed', 'cancelled'], true) && !isset($goal['call_origin']),
        'model' => $goal['model'],
        'provider_attempt' => vp3_coding_canvas_provider_attempt_v1($pdo,$row),
        'live_source_available' => vp3_coding_canvas_response_ready_v1($pdo),
    ];
}

/** Release a run whose origin was deleted or whose sole execution lease expired. */
function vp3_coding_canvas_clear_abandoned_v1(PDO $pdo, array $user): void
{
    $owner = (int)$user['id'];
    $stmt = $pdo->prepare("SELECT id, agent_id, goal, status, lease_expires_at FROM agent_workflow_runs
        WHERE owner_user_id=? AND source_kind='coding_canvas' AND status IN ('queued','approved','executing','paused') LIMIT 1");
    $stmt->execute([$owner]);
    $run = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$run) return;
    $runId = (int)$run['id'];
    $expires = $run['lease_expires_at'];
    if ($run['status'] === 'executing' && $expires && agent_job_utc_timestamp_v1900($expires) < time()) {
        agent_job_recover_expired_v1900($pdo, $user, 1, $runId);
        return;
    }
    $goal = json_decode((string)$run['goal'], true, 16, JSON_THROW_ON_ERROR);
    $agent = $run['agent_id'] !== null ? ['id' => (int)$run['agent_id']] : null;
    if (vp3_agent_chat_conversation_v380($pdo, (int)$goal['conversation_id'], $owner, $agent)) return;
    try {
        agent_job_cancel_v1900($pdo, $user, $runId);
    } catch (RuntimeException $error) {
        $current = vp3_coding_canvas_job_row_v1($pdo, $user, $runId);
        if (!in_array($current['status'], ['cancelled', 'completed', 'failed'], true)) throw $error;
    }
}

function vp3_coding_canvas_queue_v1(
    PDO $pdo, array $user, int $agentId, int $conversationId, string $requestId, string $prompt,
    ?string $canvasId = null, ?int $revision = null, ?string $diagnostic = null, ?array $initiativeOrigin = null,
    ?array $commands = null, ?int $retryOf = null, ?array $editContext = null, ?array $callOrigin = null
): array {
    $specialistState=vp3_specialist_runtime_assert_v1($pdo,$user,'coding');
    if (!agent_job_engine_schema_ready_v1900($pdo) || !agent_job_control_ready_v1900($pdo)
        || !vp3_ai_service_usage_ready_v1($pdo)||!vp3_coding_canvas_response_ready_v1($pdo)||!vp3_coding_canvas_checks_ready_v1($pdo)) {
        throw new RuntimeException('Coding Agent requires Database Upgrade.', 503);
    }
    if ($conversationId < 1) throw new InvalidArgumentException('Choose a current Chat.');
    $owner = (int)$user['id'];
    $repair = $canvasId !== null;
    $editContext = vp3_coding_canvas_edit_context_v1($editContext);
    if ($editContext !== null && !$repair) throw new InvalidArgumentException('Select a saved app before asking for a source edit.',422);
    $capability = $repair ? 'coding.repair' : 'coding.build';
    $dedupe = hash('sha256', 'coding_canvas:'.$requestId);
    $requestFields = [$capability, $agentId, $conversationId, $prompt, $canvasId, $revision, $diagnostic];
    if ($editContext !== null) $requestFields[] = ['edit_context'=>$editContext];
    if ($callOrigin !== null) $requestFields[] = ['call_origin'=>$callOrigin];
    if ($initiativeOrigin !== null) $requestFields[] = ['initiative_origin'=>$initiativeOrigin];
    if ($retryOf !== null) $requestFields[] = ['retry_of'=>$retryOf];
    if ($commands !== null) {
        $commands = vp3_coding_canvas_command_list_v1($commands);
        $requestFields[] = ['commands'=>$commands];
    }
    $requestHash = hash('sha256', json_encode($requestFields, JSON_THROW_ON_ERROR));
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        vp3_coding_canvas_clear_abandoned_v1($pdo, $user);
        $pdo->beginTransaction();
    }
    try {
        vp3_ai_service_usage_lock_owner_v1($pdo, $owner);
        $user = vp3_coding_canvas_scope_v1($pdo, $user, $agentId, $conversationId);
        vp3_coding_canvas_authority_v1($pdo, $user, $agentId, true);
        if($callOrigin!==null){require_once __DIR__.'/call-images-v1.php';if($repair||$initiativeOrigin!==null||$retryOf!==null||($callOrigin['request_id']??null)!==$requestId||($callOrigin['prompt_hash']??null)!==hash('sha256',$prompt)||($callOrigin['agent_id']??null)!==$agentId||($callOrigin['conversation_id']??null)!==$conversationId)throw new RuntimeException('The call app request changed.',409);$user=vp3_call_app_origin_current_v1($pdo,$user,$callOrigin);}
        if ($initiativeOrigin !== null) {
            require_once __DIR__.'/agent-initiative-canvas-v1.php';
            $target = isset($initiativeOrigin['target']) ? vp3_initiative_canvas_target_v1($initiativeOrigin['target']) : null;
            if (($initiativeOrigin['request_id'] ?? null) !== $requestId || $repair !== ($target !== null)
                || ($target !== null && ($target['canvas_id'] !== $canvasId || $target['conversation_id'] !== $conversationId
                    || $target['revision'] !== $revision || $target['commands'] !== $commands))) {
                throw new RuntimeException('Automatic Canvas admission changed.', 409);
            }
            $user = vp3_initiative_canvas_origin_current_v1($pdo, $user, $initiativeOrigin);
        }
        $stmt = $pdo->prepare('SELECT * FROM agent_workflow_runs WHERE owner_user_id=? AND dedupe_key=?');
        $stmt->execute([$owner, $dedupe]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $goal = json_decode((string)$existing['goal'], true, 16, JSON_THROW_ON_ERROR);
            if (($existing['source_kind'] ?? '') !== 'coding_canvas'
                || !hash_equals((string)($goal['request_hash'] ?? ''), $requestHash)) {
                throw new RuntimeException('This request already has a different Canvas instruction.', 409);
            }
            $view = vp3_coding_canvas_job_view_v1($pdo, $existing);
            vp3_coding_canvas_scope_v1($pdo, $user, $agentId, $view['conversation_id']);
            if ($ownsTransaction) $pdo->commit();
            return $view;
        }
        $originalGoal = null;
        if ($retryOf !== null) {
            $original = vp3_coding_canvas_job_row_v1($pdo, $user, $retryOf);
            $originalGoal = json_decode((string)$original['goal'], true, 16, JSON_THROW_ON_ERROR);
            if(isset($originalGoal['call_origin']))throw new RuntimeException('This call has used its app attempt. Start a new explicit request in the owner Chat for further work.',409);
            if ($initiativeOrigin !== null || !in_array($original['status'], ['failed', 'cancelled'], true)
                || (int)$original['agent_id'] !== $agentId || (int)$originalGoal['conversation_id'] !== $conversationId
                || $original['capability_key'] !== $capability || $originalGoal['prompt'] !== $prompt
                || ($originalGoal['source_revision'] ?? null) !== $revision
                || ($repair && $originalGoal['canvas_id'] !== $canvasId)
                || ($originalGoal['diagnostic'] ?? null) !== $diagnostic
                || ($originalGoal['commands'] ?? []) !== ($commands ?? [])
                || ($originalGoal['edit_context'] ?? null) !== $editContext) {
                throw new RuntimeException('Only the exact stopped or failed request in this Chat can be retried.', 409);
            }
            $user = vp3_coding_canvas_sources_current_v1($pdo, $user, $agentId, $originalGoal, $retryOf);
        }
        $stmt = $pdo->prepare("SELECT id FROM agent_workflow_runs
            WHERE owner_user_id=? AND source_kind='coding_canvas' AND status IN ('queued','approved','executing','paused') LIMIT 1");
        $stmt->execute([$owner]);
        if ($stmt->fetchColumn()) {
            throw new RuntimeException('Finish or stop the current Coding Agent request first.', 409);
        }
        if (!subscription_has_entitlement($user, 'main_ai.access')) {
            throw new RuntimeException('The Coding Agent is unavailable on this account.', 403);
        }
        $model = vp3_coding_canvas_model_resolve_v1($pdo, $user);
        vp3_coding_canvas_model_authorized_v1($pdo, $user, $model, $repair ? 'code_repair' : 'code_build', $initiativeOrigin !== null);
        $source = $repair ? vp3_coding_canvas_read_v1($pdo, $user, $agentId, $canvasId, $revision) : null;
        if ($editContext !== null) vp3_coding_canvas_edit_context_v1($editContext,$source['revision']);
        if ($source !== null && $originalGoal !== null
            && ($source['canvas']['draft_revision'] !== $originalGoal['expected_draft']
                || $source['canvas']['active_revision'] !== $originalGoal['expected_active'])) {
            throw new RuntimeException('This Canvas changed since that request. Open its current version and describe the next change.', 409);
        }
        if ($repair && $source['canvas']['conversation_id'] !== $conversationId) {
            require_once __DIR__.'/coding-canvas-email-v1.php';
            if (vp3_coding_canvas_email_binding_v1($pdo,$user,$agentId,$canvasId,$source['revision']['id']) !== null) {
                throw new RuntimeException('Open the original Chat to repair this email-connected Canvas.',409);
            }
        }
        $canvasId ??= agent_event_uuid_v1920();
        $goal = [
            'canvas_id' => $canvasId,
            'conversation_id' => $conversationId,
            'source_revision' => $revision,
            'expected_draft' => $source['canvas']['draft_revision'] ?? null,
            'expected_active' => $source['canvas']['active_revision'] ?? null,
            'request_hash' => $requestHash,
            'prompt' => $prompt,
            'diagnostic' => $diagnostic,
            'model' => $model,
            '_specialist_management' => vp3_specialist_runtime_stamp_v1($specialistState),
        ];
        if($callOrigin!==null)$goal['call_origin']=$callOrigin;
        if ($initiativeOrigin !== null) $goal['initiative_origin'] = $initiativeOrigin;
        if ($retryOf !== null) $goal['retry_of'] = $retryOf;
        if ($editContext !== null) $goal['edit_context'] = $editContext;
        $goal['commands'] = $commands ?? $source['revision']['commands'] ?? [];
        $title = $repair ? 'Repair a private Canvas' : 'Build a private Canvas';
        $pdo->prepare("INSERT INTO agent_workflow_runs
            (owner_user_id,agent_id,workflow_type,origin,source_kind,source_key,dedupe_key,title,goal,
             status,execution_target,capability_key,max_attempts,timeout_seconds)
            VALUES (?,?,'coding_canvas',?,'coding_canvas',?,?,?,?,'approved','cloud',?,1,180)")
            ->execute([$owner, $agentId ?: null, $initiativeOrigin === null ? 'chat' : 'brain', $requestId, $dedupe, $title, json_encode($goal, JSON_THROW_ON_ERROR), $capability]);
        $runId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO agent_workflow_actions
            (run_id,owner_user_id,sequence_no,action_key,action_type,label,status,execution_target,capability_key,max_attempts,timeout_seconds)
            VALUES (?,?,1,?,'execute',?,'queued','cloud',?,1,180)")
            ->execute([$runId, $owner, $requestId, $title, $capability]);
        agent_workflow_event_v1400($pdo, $owner, $runId, 'coding_requested', '', 'approved', $initiativeOrigin === null ? 'user' : 'system', $title.'.');
        $view = vp3_coding_canvas_job_view_v1($pdo, vp3_coding_canvas_job_row_v1($pdo, $user, $runId));
        if ($ownsTransaction) $pdo->commit();
        return $view;
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function vp3_coding_canvas_execute_v1(PDO $pdo, array $user, array $claim, ?callable $generate = null): array
{
    ignore_user_abort(true);
    @set_time_limit(330);
    $run = agent_worker_cloud_active_row_v1910($pdo, $user, $claim);
    if (!$run || $run['source_kind'] !== 'coding_canvas'
        || !in_array($run['capability_key'], ['coding.build', 'coding.repair'], true)
        || $run['action_capability_key'] !== $run['capability_key']
        || $run['action_key'] !== $run['source_key']) {
        return ['ok' => false, 'reason' => 'coding_lease_unavailable'];
    }
    try {
        $goal = json_decode((string)$run['goal'], true, 16, JSON_THROW_ON_ERROR);
        $runId = (int)$run['id'];
        $agentId = (int)$run['agent_id'];
        $cid = (int)$goal['conversation_id'];
        $user = vp3_coding_canvas_scope_v1($pdo, $user, $agentId, $cid);
        $specialistRuntime=Vp3SpecialistRuntimeV1::begin($pdo,$user,'coding',false,$goal['_specialist_management']??null,true);
        vp3_coding_canvas_authority_v1($pdo, $user, $agentId, true);
        $user = vp3_coding_canvas_sources_current_v1($pdo, $user, $agentId, $goal, $runId);
        if (!subscription_has_entitlement($user, 'main_ai.access')) {
            throw new RuntimeException('The Coding Agent is unavailable on this account.', 403);
        }
        $canvasId = $goal['canvas_id'];
        $source = $run['capability_key'] === 'coding.repair'
            ? vp3_coding_canvas_read_v1($pdo, $user, $agentId, $canvasId, $goal['source_revision'])
            : null;
        if ($source !== null && ($source['canvas']['draft_revision'] !== $goal['expected_draft']
            || $source['canvas']['active_revision'] !== $goal['expected_active'])) {
            throw new RuntimeException('This Canvas changed.', 409);
        }
        if (!agent_job_heartbeat_v1900($pdo, $user, $runId, (int)$claim['action']['id'],
            $claim['lease_token'], 25, 'Generating a private Canvas draft', 180)) {
            return ['ok' => false, 'reason' => 'coding_lease_unavailable'];
        }
        $commands = vp3_coding_canvas_command_list_v1($goal['commands'] ?? $source['revision']['commands'] ?? []);
        $attribution = ['agent_id'=>$agentId,'conversation_id'=>$cid];
        if($specialistRuntime->receipt())$attribution['_specialist_runtime']=$specialistRuntime;
        $requireChecks=isset($goal['initiative_origin'])||!empty($source['revision']['requires_checks']);
        // Only a repair of this exact failed report may reuse the same acceptance cases alone.
        $previous=$source['revision']??[];
        $inherited=$previous['workflow_checks']??[];
        $retry=($previous['workflow_result']['repair_run_id']??null)===$runId;
        $change=$previous['change_check']??null;
        $newRequest=$source!==null&&!$retry;
        if($requireChecks||$newRequest)$attribution['require_outcome']=true;
        if($newRequest)$attribution['new_requirement']=true;
        if($source!==null)$attribution['workflow_checks']=$source['revision']['workflow_checks'];
        require_once __DIR__.'/coding-canvas-response-v1.php';
        $lastHeartbeat=microtime(true);
        $attribution['before_dispatch']=static function()use($pdo,$user,$claim,$agentId,$cid,$goal,$runId,$source,$specialistRuntime):bool{
            $specialistRuntime->assertCurrent();
            if(!agent_worker_cloud_active_row_v1910($pdo,$user,$claim))return false;
            $live=vp3_coding_canvas_scope_v1($pdo,$user,$agentId,$cid);
            vp3_coding_canvas_authority_v1($pdo,$live,$agentId,true);
            if(!subscription_has_entitlement($live,'main_ai.access'))return false;
            vp3_coding_canvas_sources_current_v1($pdo,$live,$agentId,$goal,$runId);
            if($source!==null){
                $current=vp3_coding_canvas_read_v1($pdo,$live,$agentId,$goal['canvas_id'],$goal['source_revision']);
                if($current['canvas']['draft_revision']!==$goal['expected_draft']||$current['canvas']['active_revision']!==$goal['expected_active'])return false;
            }
            return true;
        };
        $attribution['provider_checkpoint']=static function(array $snapshot)use($pdo,$user,$claim,$run,$source,$runId,&$lastHeartbeat,$attribution):bool{
            if(microtime(true)-$lastHeartbeat>=10){
                if(!$attribution['before_dispatch']()||!agent_job_heartbeat_v1900($pdo,$user,$runId,(int)$claim['action']['id'],
                    $claim['lease_token'],45,'Receiving new Canvas code',180))return false;
                $lastHeartbeat=microtime(true);
            }
            return vp3_coding_canvas_response_save_v1($pdo,$user,$run,$claim,$source['revision']['source_hash']??null,$snapshot);
        };
        if (isset($goal['edit_context'])) {
            $attribution['edit_context'] = vp3_coding_canvas_edit_context_v1($goal['edit_context'],$source['revision']??null);
        }
        if (isset($goal['initiative_origin'])) $attribution['background']=true;
        if ($commands) $attribution['commands']=$commands;
        $generate ??= 'vp3_coding_canvas_generate_v1';
        $draft = $generate($pdo, $user, $goal['model'], (string)$runId, $run['source_key'],
            $goal['prompt'], $source['revision']['artifact'] ?? null, $goal['diagnostic'],
            $attribution);

        // Refresh source proofs before the save lock and repeat under the lock.
        $user = vp3_coding_canvas_sources_current_v1($pdo, $user, $agentId, $goal, $runId);
        $pdo->beginTransaction();
        vp3_ai_service_usage_lock_owner_v1($pdo, (int)$user['id']);
        $specialistRuntime->assertCurrent();
        if (!agent_worker_cloud_active_row_v1910($pdo, $user, $claim, true)) {
            $pdo->rollBack();
            return ['ok' => false, 'reason' => 'coding_lease_unavailable'];
        }
        $user = vp3_coding_canvas_scope_v1($pdo, $user, $agentId, $cid);
        $user = vp3_coding_canvas_sources_current_v1($pdo, $user, $agentId, $goal, $runId);
        $returned=vp3_coding_canvas_checks_v1($draft['workflow_checks']??[]);
        $checks=$source===null?$returned:$inherited;
        if($newRequest){
            $checks=vp3_canvas_change_cases_v5($inherited,$returned);
            $change=['target'=>$previous['id'],'request'=>hash('sha256',$goal['prompt']),
                'inherited'=>count($inherited),'fixed'=>count($checks)];
        }
        $saved = vp3_coding_canvas_save_draft_v1(
            $pdo, $user, $agentId, $source['canvas']['conversation_id'] ?? $cid, $canvasId,
            $source['canvas']['title'] ?? $draft['title'], $draft['artifact'], [], $runId,
            $goal['expected_draft'], $goal['expected_active'], $commands,
            $checks,$requireChecks,$change
        );
        $result = [
            'canvas_id' => $canvasId, 'canvas_revision' => $saved['revision']['id'],
            'specialist_receipt' => $specialistRuntime->receipt(),
        ];
        if ($run['capability_key'] === 'coding.build' || isset($goal['initiative_origin']['target'])) {
            $messageId = vp3_coding_canvas_chat_save_v1($pdo,$user,$agentId,$cid,$runId);
            if ($messageId !== null) $result['canvas_message_id'] = $messageId;
        }
        $receipt = agent_worker_cloud_result_v1910($pdo, $user, $claim, true, 'Private Canvas draft saved.', $result);
        $pdo->commit();
        return ['ok' => true, 'reason' => 'completed', 'receipt' => $receipt];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $reason = $error instanceof Vp3CodingCanvasFailureV1 ? $error->failureClass : match ((int)$error->getCode()) {
            402 => 'coding_quota',
            403, 404, 409 => 'coding_access_changed',
            default => 'coding_failed',
        };
        if (agent_worker_cloud_active_row_v1910($pdo, $user, $claim)) {
            try {
                agent_worker_cloud_result_v1910($pdo, $user, $claim, false, 'A Canvas draft could not be saved.', [], $reason);
            } catch (Throwable $receiptError) {
                if (agent_worker_cloud_active_row_v1910($pdo, $user, $claim)) throw $receiptError;
            }
        }
        return ['ok' => false, 'reason' => $reason];
    }
}

function vp3_coding_canvas_job_v1(PDO $pdo, array $user, int $agentId, int $cid, int $runId, string $action): array
{
    $row = vp3_coding_canvas_job_row_v1($pdo, $user, $runId);
    $view = vp3_coding_canvas_job_view_v1($pdo, $row);
    if ((int)$row['agent_id'] !== $agentId || $view['conversation_id'] !== $cid) {
        throw new RuntimeException('Coding job unavailable in this conversation.', 404);
    }
    $leaseExpiry = agent_job_utc_timestamp_v1900($row['lease_expires_at'] ?? null);
    if ($view['state'] === 'running' && $leaseExpiry > 0 && $leaseExpiry < time()) {
        agent_job_recover_expired_v1900($pdo, $user, 1, $runId);
        return vp3_coding_canvas_job_view_v1($pdo, vp3_coding_canvas_job_row_v1($pdo, $user, $runId));
    }
    if ($action === 'tick') {
        $claim = agent_job_claim_run_v1900($pdo, $user, $runId, 'cloud',
            agent_worker_cloud_worker_id_v1910((int)$user['id']), 180);
        if ($claim) vp3_coding_canvas_execute_v1($pdo, $user, $claim);
    } elseif ($action === 'stop' && in_array($view['state'], ['queued', 'running', 'paused'], true)) {
        try {
            agent_job_cancel_v1900($pdo, $user, $runId);
        } catch (Throwable $error) {
            $current = vp3_coding_canvas_job_view_v1($pdo, vp3_coding_canvas_job_row_v1($pdo, $user, $runId));
            if (in_array($current['state'], ['queued', 'running', 'paused'], true)) throw $error;
        }
    } else {
        return $view;
    }
    return vp3_coding_canvas_job_view_v1($pdo, vp3_coding_canvas_job_row_v1($pdo, $user, $runId));
}

function vp3_coding_canvas_resume_v1(PDO $pdo, array $user, int $agentId, int $cid): ?array
{
    $agentScope = $agentId > 0 ? 'agent_id=?' : 'agent_id IS NULL';
    $stmt = $pdo->prepare("SELECT * FROM agent_workflow_runs
        WHERE owner_user_id=? AND $agentScope AND source_kind='coding_canvas'
        AND CAST(JSON_EXTRACT(goal,'$.conversation_id') AS CHAR)=?
        ORDER BY CASE WHEN status IN ('queued','approved','executing','paused') THEN 0 ELSE 1 END,id DESC LIMIT 1");
    $stmt->execute($agentId > 0 ? [(int)$user['id'], $agentId, $cid] : [(int)$user['id'], $cid]);
    $run = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$run) return null;
    return vp3_coding_canvas_job_v1($pdo, $user, $agentId, $cid, (int)$run['id'], 'job');
}

/** Recover an uncertain admission by its original id, without starting or replaying it. */
function vp3_coding_canvas_recover_request_v1(PDO $pdo, array $user, int $agentId, int $cid, string $requestId): ?array
{
    $stmt = $pdo->prepare("SELECT id FROM agent_workflow_runs WHERE owner_user_id=? AND source_kind='coding_canvas' AND dedupe_key=?");
    $stmt->execute([(int)$user['id'], hash('sha256', 'coding_canvas:'.vp3_coding_canvas_id_v1($requestId))]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : vp3_coding_canvas_job_v1($pdo, $user, $agentId, $cid, (int)$id, 'job');
}

/** The owner explicitly starts a new metered run from the saved immutable instruction. */
function vp3_coding_canvas_retry_v1(PDO $pdo, array $user, int $agentId, int $cid, int $runId, string $requestId): array
{
    vp3_coding_canvas_job_v1($pdo, $user, $agentId, $cid, $runId, 'job');
    $row = vp3_coding_canvas_job_row_v1($pdo, $user, $runId);
    $goal = json_decode((string)$row['goal'], true, 16, JSON_THROW_ON_ERROR);
    return vp3_coding_canvas_queue_v1($pdo, $user, $agentId, $cid, vp3_coding_canvas_id_v1($requestId), $goal['prompt'],
        $row['capability_key'] === 'coding.repair' ? $goal['canvas_id'] : null, $goal['source_revision'] ?? null,
        $goal['diagnostic'] ?? null, commands:$goal['commands'] ?? [], retryOf:$runId,editContext:$goal['edit_context']??null);
}

/** Private editor detail is requested explicitly rather than copied into progress feeds. */
function vp3_coding_canvas_saved_request_v1(PDO $pdo, array $user, int $agentId, int $cid, int $runId): array
{
    vp3_coding_canvas_job_v1($pdo, $user, $agentId, $cid, $runId, 'job');
    $row = vp3_coding_canvas_job_row_v1($pdo, $user, $runId);
    $goal = json_decode((string)$row['goal'], true, 16, JSON_THROW_ON_ERROR);
    vp3_coding_canvas_sources_current_v1($pdo, $user, $agentId, $goal, $runId);
    return ['prompt'=>$goal['prompt'], 'operation'=>$row['capability_key'] === 'coding.repair' ? 'repair' : 'build',
        'canvas_id'=>$goal['canvas_id'], 'revision'=>$goal['source_revision'] ?? null,'edit_context'=>$goal['edit_context']??null];
}

/** Retrying a private proposal retains its original source/owner-decision proof. */
function vp3_coding_canvas_sources_current_v1(PDO $pdo, array $user, int $agentId, array $goal, int $runId): array
{
    $seen = [$runId=>true];
    for ($depth = 0; $depth < 32; $depth++) {
        if(isset($goal['call_origin'])){require_once __DIR__.'/call-images-v1.php';return vp3_call_app_origin_current_v1($pdo,$user,$goal['call_origin'],$runId,$goal['canvas_id'],$goal['prompt']);}
        if (isset($goal['initiative_origin'])) {
            require_once __DIR__.'/agent-initiative-canvas-v1.php';
            return vp3_initiative_canvas_origin_current_v1($pdo, $user, $goal['initiative_origin'], $runId);
        }
        if (!isset($goal['retry_of'])) return $user;
        $parentId = $goal['retry_of'];
        if (!is_int($parentId) || $parentId < 1 || isset($seen[$parentId])) {
            throw new RuntimeException('The saved Canvas retry source changed.', 409);
        }
        $seen[$parentId] = true;
        $parent = vp3_coding_canvas_job_row_v1($pdo, $user, $parentId);
        $original = json_decode((string)$parent['goal'], true, 16, JSON_THROW_ON_ERROR);
        if ((int)$parent['agent_id'] !== $agentId || !in_array($parent['status'], ['failed','cancelled'], true)
            || ($original['commands'] ?? []) !== ($goal['commands'] ?? [])
            || (($goal['source_revision'] ?? null) !== null && ($original['canvas_id'] ?? null) !== ($goal['canvas_id'] ?? null))) {
            throw new RuntimeException('The saved Canvas retry source changed.', 409);
        }
        foreach (['conversation_id','source_revision','prompt','diagnostic','expected_draft','expected_active','edit_context'] as $field) {
            if (($original[$field] ?? null) !== ($goal[$field] ?? null)) {
                throw new RuntimeException('The saved Canvas retry instruction changed.', 409);
            }
        }
        $goal = $original;
        $runId = $parentId;
    }
    throw new RuntimeException('Open the current Canvas and start a new change request.', 409);
}
