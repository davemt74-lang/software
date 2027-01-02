<?php
declare(strict_types=1);

/**
 * Automatic text inference is the Cloud portion of the Agent runtime plan.
 * The runtime decides whether data may leave HomeServer. The service policy
 * decides which models may receive it. Never change who pays on fallback.
 */
function vp3_auto_cloud_plan_v1(PDO $pdo, array $user, array $policy, array $context, string $complexity='routine'): ?array
{
    $owner = (int)($user['id'] ?? 0);
    $service = $policy['service'] ?? '';
    if ($owner < 1 || !in_array($service, ['conversation','initiative'], true)
        || ($context['stage'] ?? '') === 'connection_test'
        || isset($context['chat_target_v1']) || isset($context['chat_local_v1'])
        || ($context['chat_route_v1'] ?? '') === 'homeserver_only'
        || !function_exists('ai_provider_api_key') || !function_exists('ai_v100_service_targets')) return null;

    $explicit = !empty($policy['configured']);
    $account = ai_cloud_account_route($pdo, $user, $explicit);
    $funding = $account['route'];
    $targets = $held = $candidates = [];
    $diagnostic = 'cloud_service_route_unavailable';
    if (!empty($policy['enabled']) && in_array($funding, ['system','own_key'], true)) {
        if ($explicit) {
            // Includes an intentional single-provider route with fallback off.
            $candidates = ai_v100_service_targets($policy, $funding, '', []);
        } elseif ($funding === 'own_key') {
            // Inherit the owner's selected personal model, never an unused saved key.
            $candidates = ai_v100_service_targets($policy, $funding, $account['provider'], [$account['model']]);
        } else {
            $first = ai_active_provider();
            if (!in_array($first, ['openai','anthropic'], true)) return null; // local retrieval
            $catalog = vp3_ai_service_models_v1($pdo, $service);
            foreach ([$first, $first === 'openai' ? 'anthropic' : 'openai'] as $provider) {
                $models = ai_v100_model_candidates($provider, $complexity);
                foreach (ai_v100_service_targets($policy, $funding, $provider, $models) as $target) {
                    if (isset($catalog[$provider][$target['model']])) $candidates[] = $target;
                }
            }
        }
    }

    $availability = [];
    foreach ($candidates as $candidate) {
        $provider = $candidate['provider'];
        if (!isset($availability[$provider])) {
            $credential = ai_v100_service_target_credential($candidate, $user, $pdo);
            $key = isset($credential['failure']) ? '' : ($credential['own']['api_key'] ?? ai_provider_api_key($provider));
            $availability[$provider] = $key !== '';
            if ($key !== '') {
                $health = vp3_auto_cloud_read_v1($pdo, "vp3_route_health_{$owner}_{$funding}_{$provider}");
                if ((int)($health['until'] ?? 0) > time()
                    && hash_equals(hash('sha256', $key), (string)($health['fingerprint'] ?? ''))) {
                    $availability[$provider] = false;
                    $held[] = $provider;
                    if (($health['result'] ?? '') === 'auth') $diagnostic = 'provider_authentication';
                }
            }
        }
        if ($availability[$provider]) $targets[] = $candidate;
    }
    if ($targets) $diagnostic = '';
    $preferred = $candidates[0]['provider'] ?? '';
    return compact('funding','targets','held','diagnostic','preferred');
}

/** Account, Agent and provider privileges may change in another tab. */
function vp3_auto_cloud_can_switch_v1(PDO $pdo, array $user, array $context, array $target, string $complexity): bool
{
    try {
        if (function_exists('subscription_has_entitlement') && !subscription_has_entitlement($user, 'main_ai.access')) return false;
        if (function_exists('vp3_agent_runtime_preference_readonly_v420')) {
            $owner = (int)$user['id'];
            $preference = vp3_agent_runtime_preference_readonly_v420($pdo, $owner, (int)($context['agent_id'] ?? 0));
            $mode = $preference['effective_preference'] ?? '';
            if (!in_array($mode, ['auto','vp3_cloud'], true)) return false;
            if ($mode === 'auto' && function_exists('homeserver_scope_v026_fetch')
                && homeserver_scope_v026_blocks_cloud(homeserver_scope_v026_fetch($owner, true, true, $pdo))) return false;
        }
        $policy = ai_v100_service_policy($pdo, $user, $context);
        if (empty($policy['enabled'])) return false;
        $plan = vp3_auto_cloud_plan_v1($pdo, $user, $policy, $context, $complexity);
        return in_array($target, $plan['targets'] ?? [], true);
    } catch (Throwable) { return false; }
}

/** Only a definite, uncharged rejection permits another dispatch. */
function vp3_auto_cloud_retry_v1(array $result): bool
{
    if (!empty($result['ok']) || !empty($result['stop_service_fallback']) || !empty($result['partial'])
        || !empty($result['usage']) || ($result['answer'] ?? '') !== '' || connection_aborted()) return false;
    return in_array((int)($result['status'] ?? 0), [401,404,429], true)
        || (($result['status'] ?? 0) === 400 && ($result['failure_code'] ?? '') === 'anthropic_credit_balance_low');
}

function vp3_auto_cloud_failure_v1(array $plan): array
{
    if ($plan['funding'] === 'own_key' && !$plan['held']) {
        return ai_v100_service_failure('A personal key for the configured provider is unavailable. Check your AI provider settings.', 'personal_route_unavailable');
    }
    if ($plan['diagnostic'] === 'provider_authentication') {
        return ai_v100_service_failure('A provider rejected its key. Check the saved credential or select an available route.', 'provider_authentication');
    }
    return ai_v100_service_failure('No permitted provider is available for this service. Check AI service routes and credentials.');
}

/** Advisory state only. A stale tab must not overwrite a more recent attempt. */
function vp3_auto_cloud_read_v1(PDO $pdo, string $name): array
{
    try { return vp3_ai_service_read_setting_v1($pdo, $name) ?? []; }
    catch (Throwable) { return []; }
}

function vp3_auto_cloud_write_v1(PDO $pdo, string $name, int $startedMicros, array $value): void
{
    // The first field is a fixed-width start time. Compare atomically, without
    // acquiring a lock around inference or requiring a JSON-capable DB version.
    $encoded = json_encode(['started'=>sprintf('%020d', $startedMicros)] + $value, JSON_THROW_ON_ERROR);
    $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value
           WHERE substr(setting_value,1,32) <= substr(excluded.setting_value,1,32)'
        : 'ON DUPLICATE KEY UPDATE setting_value=IF(LEFT(setting_value,32) <= LEFT(VALUES(setting_value),32),
           VALUES(setting_value),setting_value)';
    $pdo->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?) $upsert")->execute([$name, $encoded]);
}

function vp3_auto_cloud_observe_v1(PDO $pdo, array $user, array $target, string $service, string $key,
    array $result, int $startedMicros, bool $switched=false): void
{
    $owner = (int)($user['id'] ?? 0);
    $provider = $target['provider'] ?? '';
    $funding = $target['funding'] ?? '';
    if ((function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1() !== null)
        || $owner < 1 || $key === '' || !in_array($service, ['conversation','initiative'], true)
        || !in_array($provider, ['openai','anthropic'], true) || !in_array($funding, ['system','own_key'], true)
        || (!isset($result['status']) && empty($result['ok']))) return;

    $state = !empty($result['ok']) ? 'success' : 'unavailable';
    if (vp3_auto_cloud_retry_v1($result)) {
        $state = match ((int)$result['status']) {
            401 => 'auth', 429 => 'rate', 400 => 'credit', default => 'unavailable',
        };
    }
    $delay = match ($state) { 'auth','credit'=>300, 'rate'=>60, default=>0 };
    $at = time();
    $until = $delay > 0 ? $at + $delay : 0;
    $record = ['provider'=>$provider,'result'=>$state,'at'=>$at,'until'=>$until,'switched'=>$switched];
    try {
        if ($pdo->inTransaction()) return;
        if ($delay > 0 || $state === 'success') {
            vp3_auto_cloud_write_v1($pdo, "vp3_route_health_{$owner}_{$funding}_{$provider}", $startedMicros,
                ['fingerprint'=>hash('sha256', $key),'result'=>$state,'until'=>$until]);
        }
        vp3_auto_cloud_write_v1($pdo, "vp3_route_last_{$owner}_{$service}", $startedMicros, $record);
    } catch (Throwable) {
        // A diagnostics write must never discard an answer or cause a retry.
    }
}

/** Account-specific history for DDD. No credentials, message text or raw errors. */
function vp3_auto_cloud_status_v1(PDO $pdo, int $owner, string $service): array
{
    if ($owner < 1 || !in_array($service, ['conversation','initiative'], true)) return [];
    $row = vp3_auto_cloud_read_v1($pdo, "vp3_route_last_{$owner}_{$service}");
    if (!in_array($row['provider'] ?? '', ['openai','anthropic'], true)
        || !in_array($row['result'] ?? '', ['success','auth','rate','credit','unavailable'], true)) return [];
    return ['provider'=>$row['provider'],'result'=>$row['result'],'at'=>(int)($row['at'] ?? 0),
        'until'=>(int)($row['until'] ?? 0),'switched'=>!empty($row['switched'])];
}
