<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-management-v1.php';
require_once __DIR__.'/agent-brain-v82.php';

function vp3_specialist_management_http_binding_v1(array $user, string $session, string $csrf): string
{
    return hash('sha256', 'vp3.specialist-management.v1'."\0".(int)($user['id'] ?? 0)."\0".$session."\0".$csrf);
}

function vp3_specialist_management_http_state_v1(PDO $pdo, array $user): array
{
    $state = vp3_specialist_management_state_v1($pdo, $user);
    $state['usage'] = null;
    if (function_exists('subscription_ai_balance') && function_exists('subscription_schema_ready')
        && subscription_schema_ready($pdo)) {
        $balance = subscription_ai_balance($user, $pdo);
        $subscription = subscription_current($user);
        $state['usage'] = ['unit'=>'tokens', 'allowance'=>(int)($balance['package_allowance'] ?? 0),
            'used'=>(int)($balance['used'] ?? 0), 'remaining'=>(int)($balance['remaining'] ?? 0),
            'unlimited'=>!empty($balance['unlimited']),
            'reset_at'=>$subscription['current_period_end'] ?? $subscription['ends_at'] ?? null];
    }
    return $state;
}

/** The owner is authenticated by the caller; requests never choose an owner or a filesystem role. */
function vp3_specialist_management_http_v1(PDO $pdo, array $user, string $method, array $input, array $context): array
{
    if (!in_array($method, ['GET','POST'], true)) throw new RuntimeException('Use GET or POST.', 405);
    $live = vp3_specialist_management_owner_v1($pdo, $user);
    $binding = $context['binding'] ?? null;
    $requestBinding = $context['request_binding'] ?? $input['ownerBinding'] ?? null;
    if (!is_string($binding) || !preg_match('/\A[a-f0-9]{64}\z/D', $binding)
        || !is_string($requestBinding) || !hash_equals($binding, $requestBinding)) {
        throw new RuntimeException('Your account session changed. Refresh before opening specialist settings.', 409);
    }
    if (array_is_list($input) && $input !== []) throw new InvalidArgumentException('Choose specialist settings.');
    if ($method === 'POST') {
        $csrf = $context['csrf'] ?? '';
        $provided = $context['request_csrf'] ?? $input['csrf_token'] ?? $input['csrf'] ?? null;
        if (!is_string($csrf) || $csrf === '' || !is_string($provided) || !hash_equals($csrf, $provided)) {
            throw new RuntimeException('Session expired. Refresh and try again.', 419);
        }
    }
    $common = ['ownerBinding','csrf_token','csrf'];
    $action = $method === 'GET' ? ($input['view'] ?? 'state') : ($input['action'] ?? null);
    if (!is_string($action)) throw new InvalidArgumentException('Choose a specialist settings action.');
    $allowed = match ($action) {
        'state' => $method === 'GET' ? ['view'] : [],
        'soul' => $method === 'GET' ? ['view','specialist','version'] : [],
        'update' => $method === 'POST' ? ['action','specialist','revision','changes'] : [],
        'soul_save' => $method === 'POST' ? ['action','specialist','revision','content'] : [],
        'soul_reset' => $method === 'POST' ? ['action','specialist','revision'] : [],
        'soul_restore' => $method === 'POST' ? ['action','specialist','revision','version'] : [],
        default => [],
    };
    if ($allowed === [] || array_diff(array_keys($input), array_merge($allowed, $common))) {
        throw new InvalidArgumentException('Choose an available specialist settings action.');
    }
    if ($action === 'state') return ['ok'=>true, 'ownerBinding'=>$binding,
        'state'=>vp3_specialist_management_http_state_v1($pdo, $live)];
    if (!is_string($input['specialist'] ?? null)) throw new InvalidArgumentException('Choose an available specialist.');
    $id = vp3_specialist_management_id_v1($input['specialist']);
    $definition = vp3_specialist_catalog_v1()[$id];
    if ($action === 'update') {
        if (!is_string($input['revision'] ?? null) || !is_array($input['changes'] ?? null)
            || array_is_list($input['changes'])) throw new InvalidArgumentException('Open the current specialist settings.');
        vp3_specialist_management_update_v1($pdo, $live, $id, $input['revision'], $input['changes']);
        return ['ok'=>true, 'ownerBinding'=>$binding, 'state'=>vp3_specialist_management_http_state_v1($pdo, $live)];
    }
    $role = $definition['soul_role'];
    if ($method === 'POST') {
        if (!is_string($input['revision'] ?? null)) throw new InvalidArgumentException('Open the current Soul before saving.');
        $current = agent_brain_soul_profile_v1($live, $role);
        if (!hash_equals($current['revision'], $input['revision'])) throw new RuntimeException('This Soul changed. Reload it before saving.', 409);
        $value = null;
        if ($action === 'soul_save') {
            if (!is_string($input['content'] ?? null)) throw new InvalidArgumentException('Enter Soul text.');
            $value = $input['content'];
        } elseif ($action === 'soul_restore') {
            $value = vp3_specialist_management_http_version_v1($input['version'] ?? null);
        }
        agent_brain_soul_update_v1($live, $role, $input['revision'], substr($action, 5), $value,
            static function () use ($pdo, $live): void { vp3_specialist_management_owner_v1($pdo, $live); });
    }
    $response = ['ok'=>true, 'ownerBinding'=>$binding, 'specialist'=>$id,
        'soul'=>agent_brain_soul_profile_v1($live, $role), 'history'=>agent_brain_soul_history_v1($live, $role)];
    if ($method === 'GET' && array_key_exists('version', $input)) {
        $version = vp3_specialist_management_http_version_v1($input['version']);
        $response['preview'] = ['version'=>$version, 'content'=>agent_brain_soul_saved_version_v1($live, $role, $version)];
    }
    if ($method === 'POST') $response['state'] = vp3_specialist_management_http_state_v1($pdo, $live);
    return $response;
}

function vp3_specialist_management_http_version_v1(mixed $value): int
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', (string)$value)) {
        throw new InvalidArgumentException('Choose a saved Soul version.');
    }
    return (int)$value;
}
