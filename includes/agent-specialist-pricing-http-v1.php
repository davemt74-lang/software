<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-management-http-v1.php';
require_once __DIR__.'/agent-specialist-pricing-storage-v1.php';

/** Match package-management authority, including delegated package managers. */
function vp3_specialist_pricing_actor_v1(PDO $pdo, array $actor, array $context, bool $lock = false): array
{
    $id = $actor['id'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', (string)$id)
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1() !== null)) {
        throw new RuntimeException('Open your private account to manage package pricing assumptions.', 403);
    }
    if (!function_exists('has_permission') || !function_exists('auth_password_fingerprint')) {
        throw new RuntimeException('Package pricing authorization is unavailable.', 503);
    }
    if ($lock && !$pdo->inTransaction()) throw new LogicException('Lock authority inside the package transaction.');
    $q = $pdo->prepare('SELECT * FROM users WHERE id=?'
        .($lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
    $q->execute([(int)$id]);
    $live = $q->fetch(PDO::FETCH_ASSOC);
    if (!$live || (int)($live['is_active'] ?? 0) !== 1 || !has_permission('account.access', $live, true)
        || !has_permission('users.manage', $live, true)) {
        throw new RuntimeException('Current package management access is required.', 403);
    }
    $fingerprint = $context['auth_fingerprint'] ?? null;
    if (!is_string($fingerprint) || $fingerprint === '' || !isset($live['password_hash'])
        || !hash_equals(auth_password_fingerprint((int)$live['id'], (string)$live['password_hash']), $fingerprint)) {
        throw new RuntimeException('Your account session changed. Sign in again.', 401);
    }
    return $live;
}

function vp3_specialist_pricing_binding_v1(array $input, array $context, bool $post): string
{
    $binding = $context['binding'] ?? null;
    $provided = $context['request_binding'] ?? $input['ownerBinding'] ?? null;
    if (!is_string($binding) || !preg_match('/\A[a-f0-9]{64}\z/D', $binding) || !is_string($provided)
        || !hash_equals($binding, $provided)
        || (array_key_exists('ownerBinding', $input) && (!is_string($input['ownerBinding']) || !hash_equals($binding, $input['ownerBinding'])))) {
        throw new RuntimeException('Your account session changed. Refresh before opening pricing assumptions.', 409);
    }
    if ($post) {
        $csrf = $context['csrf'] ?? null;
        $given = $context['request_csrf'] ?? $input['csrf_token'] ?? null;
        if (!is_string($csrf) || $csrf === '' || !is_string($given) || !hash_equals($csrf, $given)
            || (array_key_exists('csrf_token', $input) && (!is_string($input['csrf_token']) || !hash_equals($csrf, $input['csrf_token'])))) {
            throw new RuntimeException('Session expired. Refresh and try again.', 419);
        }
    }
    return $binding;
}

function vp3_specialist_pricing_response_v1(string $binding, array $package, array $plan, array $normalized, array $previewContext): array
{
    return ['ok'=>true, 'protocol'=>'specialist_pricing_v1', 'ownerBinding'=>$binding,
        'package'=>$package, 'plan'=>$plan, 'catalog'=>vp3_specialist_pricing_catalog_v1(),
        'preview'=>vp3_specialist_pricing_calculate_v1($normalized, $previewContext),
        'preview_context'=>$previewContext,
        'uses_package_draft'=>$previewContext !== vp3_specialist_pricing_context_fields_v1($package)];
}

/** The only mutation is an explicitly requested, revision-checked planning-setting save. */
function vp3_specialist_pricing_http_v1(PDO $pdo, array $actor, string $method, array $input, array $context): array
{
    if (!in_array($method, ['GET','POST'], true)) throw new RuntimeException('Use GET or POST for package pricing assumptions.', 405);
    if ($input === [] || array_is_list($input)) throw new InvalidArgumentException('Choose package pricing options.');
    if ($pdo->inTransaction()) throw new LogicException('The package pricing controller owns its transaction.');
    $live = vp3_specialist_pricing_actor_v1($pdo, $actor, $context);
    $binding = vp3_specialist_pricing_binding_v1($input, $context, $method === 'POST');
    $action = $method === 'GET' ? 'state' : ($input['action'] ?? null);
    if (!is_string($action)) throw new InvalidArgumentException('Choose a pricing preview action.');
    $allowed = match ($action) {
        'state' => $method === 'GET' ? ['package_id'] : [],
        'preview' => $method === 'POST' ? ['action','package_id','assumptions','draft','ownerBinding','csrf_token'] : [],
        'save' => $method === 'POST' ? ['action','package_id','assumptions','revision','package_revision','ownerBinding','csrf_token'] : [],
        default => [],
    };
    if ($allowed === [] || array_diff(array_keys($input), $allowed)) throw new InvalidArgumentException('Choose available pricing preview options.');
    $packageId = vp3_specialist_pricing_unsigned_v1($input['package_id'] ?? null, 4294967295, 'Choose an existing package or a new-package preview.');
    $normalized = null;
    if ($action !== 'state') {
        if (!is_array($input['assumptions'] ?? null)) throw new InvalidArgumentException('Enter pricing assumptions.');
        $normalized = vp3_specialist_pricing_normalize_assumptions_v1($input['assumptions']);
    }
    if ($action === 'save') {
        if ($packageId === 0) throw new InvalidArgumentException('Save the package before saving its pricing assumptions.');
        foreach (['revision','package_revision'] as $key) {
            if (!is_string($input[$key] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $input[$key])) {
                throw new InvalidArgumentException('Open the current package pricing assumptions before saving.');
            }
        }
        try {
            // Different packages must not contend on a shared missing-settings-key gap.
            // The package row serializes every save for its own planning key.
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            // Package first, then actor: the existing package editor uses this order.
            $package = vp3_specialist_pricing_package_v1($pdo, $packageId, true);
            $live = vp3_specialist_pricing_actor_v1($pdo, $live, $context, true);
            $plan = vp3_specialist_pricing_plan_v1($pdo, $packageId, true);
            if (!hash_equals($package['revision'], $input['package_revision'])) {
                throw new RuntimeException('This package changed. Reload its current pricing context before saving assumptions.', 409);
            }
            if (!hash_equals($plan['revision'], $input['revision'])) {
                throw new RuntimeException('These pricing assumptions changed. Review the saved version before saving your draft.', 409);
            }
            if ($package['currency'] !== 'USD') throw new InvalidArgumentException('Pricing assumptions currently support monthly USD packages only.');
            // Build/validate the calculation before the narrow write; no error response can leave a partial save.
            $previewContext = vp3_specialist_pricing_context_fields_v1($package);
            $response = vp3_specialist_pricing_response_v1($binding, $package, $plan, $normalized, $previewContext);
            vp3_specialist_pricing_actor_v1($pdo, $live, $context, true);
            $response['plan'] = vp3_specialist_pricing_write_plan_v1($pdo, $packageId, (int)$live['id'], $normalized, $plan);
            $pdo->commit();
            return $response;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('SET TRANSACTION READ ONLY');
        }
        $pdo->beginTransaction();
        $package = vp3_specialist_pricing_package_v1($pdo, $packageId);
        $plan = vp3_specialist_pricing_plan_v1($pdo, $packageId);
        $normalized ??= vp3_specialist_pricing_normalize_assumptions_v1($plan['assumptions']);
        $previewContext = vp3_specialist_pricing_draft_context_v1($package, $input['draft'] ?? null);
        $response = vp3_specialist_pricing_response_v1($binding, $package, $plan, $normalized, $previewContext);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    // Leave the read snapshot before checking current authority and source identity.
    vp3_specialist_pricing_actor_v1($pdo, $live, $context);
    $currentPackage = vp3_specialist_pricing_package_v1($pdo, $packageId);
    if (!hash_equals($package['revision'], $currentPackage['revision'])) {
        throw new RuntimeException('This package changed while the preview was loading. Refresh its pricing context.', 409);
    }
    return $response;
}
