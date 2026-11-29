<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-management-http-v1.php';
require_once __DIR__.'/agent-specialist-usage-v1.php';

/** Resolve current account authority; a report never accepts an actor from query data. */
function vp3_specialist_usage_http_actor_v1(PDO $pdo, array $actor, array $context): array
{
    $id = $actor['id'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]{0,15}\z/D', (string)$id)
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1() !== null)) {
        throw new RuntimeException('Open your private account to view specialist usage.', 403);
    }
    if (!function_exists('has_permission')) throw new RuntimeException('Usage authorization is unavailable.', 503);
    $q = $pdo->prepare('SELECT * FROM users WHERE id=?'.vp3_specialist_management_lock_v1($pdo));
    $q->execute([(int)$id]);
    $live = $q->fetch(PDO::FETCH_ASSOC);
    if (!$live || (int)($live['is_active'] ?? 0) !== 1 || !has_permission('account.access', $live, true)) {
        throw new RuntimeException('Your account access changed. Sign in again.', 403);
    }
    if (array_key_exists('auth_fingerprint', $context) && function_exists('auth_password_fingerprint')) {
        $fingerprint = $context['auth_fingerprint'];
        if (!is_string($fingerprint) || $fingerprint === '' || !isset($live['password_hash'])
            || !hash_equals(auth_password_fingerprint((int)$live['id'], (string)$live['password_hash']), $fingerprint)) {
            throw new RuntimeException('Your account session changed. Sign in again.', 401);
        }
    }
    return $live;
}

/** Read-only owner reporting or an explicitly authorized administrator subject. */
function vp3_specialist_usage_http_v1(PDO $pdo, array $actor, string $method, array $input, array $context): array
{
    if ($method !== 'GET') throw new RuntimeException('Use GET to view specialist usage.', 405);
    if (array_is_list($input) && $input !== []) throw new InvalidArgumentException('Choose usage report options.');
    $live = vp3_specialist_usage_http_actor_v1($pdo, $actor, $context);
    $binding = $context['binding'] ?? null;
    $provided = $context['request_binding'] ?? $input['ownerBinding'] ?? null;
    if (!is_string($binding) || !preg_match('/\A[a-f0-9]{64}\z/D', $binding)
        || !is_string($provided) || !hash_equals($binding, $provided)) {
        throw new RuntimeException('Your account session changed. Refresh before viewing usage.', 409);
    }
    $view = $input['view'] ?? 'owner';
    if (!is_string($view) || !in_array($view, ['owner','admin'], true)) throw new InvalidArgumentException('Choose a usage report view.');
    $allowed = ['view','ownerBinding','period','specialist','page','per_page'];
    if ($view === 'admin') $allowed[] = 'user';
    if (array_diff(array_keys($input), $allowed)) throw new InvalidArgumentException('Choose available usage report options.');
    $owner = $live;
    if ($view === 'admin') {
        if (!has_permission('ai.manage', $live, true)) throw new RuntimeException('AI usage administration access is required.', 403);
        $id = $input['user'] ?? null;
        if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', (string)$id)) {
            throw new InvalidArgumentException('Choose an existing account.');
        }
        $q = $pdo->prepare('SELECT * FROM users WHERE id=?'.vp3_specialist_management_lock_v1($pdo));
        $q->execute([(int)$id]);
        $owner = $q->fetch(PDO::FETCH_ASSOC);
        if (!$owner) throw new RuntimeException('That account is unavailable.', 404);
    }
    $options = array_intersect_key($input, array_flip(['period','specialist','page','per_page']));
    if (isset($options['period']) && (!is_string($options['period']) || !in_array($options['period'], ['subscription','today','month','all'], true))) {
        throw new InvalidArgumentException('Choose an available usage period.');
    }
    if (isset($options['specialist']) && (!is_string($options['specialist'])
        || !in_array($options['specialist'], array_merge(['all','unattributed'], array_keys(vp3_specialist_catalog_v1())), true))) {
        throw new InvalidArgumentException('Choose an available specialist.');
    }
    foreach (['page','per_page'] as $key) {
        if (array_key_exists($key, $options)
            && ((!is_int($options[$key]) && !is_string($options[$key])) || !preg_match('/\A[1-9][0-9]{0,5}\z/D', (string)$options[$key]))) {
            throw new InvalidArgumentException('Choose an available usage page.');
        }
    }
    if (isset($options['per_page']) && (int)$options['per_page'] > 50) throw new InvalidArgumentException('Choose up to 50 usage records per page.');
    $report = vp3_specialist_usage_report_v1($pdo, $owner, $options);
    // The projection may take a consistent read snapshot. Recheck current
    // account/administrator authority before any private data leaves the API.
    $fresh = vp3_specialist_usage_http_actor_v1($pdo, $live, $context);
    if ($view === 'admin' && !has_permission('ai.manage', $fresh, true)) {
        throw new RuntimeException('AI usage administration access changed.', 403);
    }
    $q = $pdo->prepare('SELECT id,display_name FROM users WHERE id=?'.vp3_specialist_management_lock_v1($pdo));
    $q->execute([(int)$owner['id']]);
    $subject = $q->fetch(PDO::FETCH_ASSOC);
    if (!$subject) throw new RuntimeException('That account is unavailable.', 404);
    return ['ok'=>true, 'protocol'=>'specialist_usage_v1', 'ownerBinding'=>$binding,
        'subject'=>['id'=>(int)$subject['id'], 'display_name'=>(string)$subject['display_name']], 'report'=>$report];
}
