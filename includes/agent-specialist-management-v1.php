<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';
require_once __DIR__.'/agent-specialist-management-schema-v1.php';

/** Management is an additional ceiling. Native scope, tool, consent and usage checks remain mandatory. */
function vp3_specialist_management_lock_v1(PDO $pdo): string
{
    return $pdo->inTransaction() && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/** MariaDB may reject a current locking read instead of returning a changed row. */
final class Vp3SpecialistPolicyConflictV1 extends RuntimeException {}

function vp3_specialist_snapshot_conflict_v1(PDO $pdo, PDOException $error): bool
{
    return (int)($error->errorInfo[1] ?? 0) === 1020 && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

/** Owner locks serialize edits; current reads avoid cross-owner missing-row gap locks. */
function vp3_specialist_management_begin_v1(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Begin specialist changes outside an existing transaction.');
    // This applies only to our next transaction, never the session or a native
    // worker's existing REPEATABLE READ transaction. Its own guards stay intact.
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
}

/** Callers supply the authenticated/verified owner, never a request-supplied user ID. */
function vp3_specialist_management_owner_v1(PDO $pdo, array $user, bool $lock = false): array
{
    $id = $user['id'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]{0,15}\z/D', (string)$id)
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1() !== null)) {
        throw new RuntimeException('Open your private account to manage specialists.', 403);
    }
    if ($lock && !$pdo->inTransaction()) throw new LogicException('Lock specialist owners inside a transaction.');
    if (!function_exists('has_permission')) throw new RuntimeException('Specialist authorization is unavailable.', 503);
    $q = $pdo->prepare('SELECT * FROM users WHERE id=?'.($lock ? vp3_specialist_management_lock_v1($pdo) : ''));
    try {
        $q->execute([(int)$id]);
        $live = $q->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $error) {
        if (!$lock || !vp3_specialist_snapshot_conflict_v1($pdo, $error)) throw $error;
        throw new RuntimeException('Specialist account access changed.', 403, $error);
    }
    if (!$live || (int)($live['is_active'] ?? 0) !== 1 || !has_permission('account.access', $live, true)
        || !has_permission('chat.access', $live, true)) throw new RuntimeException('Specialist account access changed.', 403);
    return $live;
}

function vp3_specialist_management_internal_admin_v1(array $user): bool
{
    return function_exists('user_has_role') ? user_has_role('admin', $user, true)
        : (function_exists('subscription_is_internal_admin') ? subscription_is_internal_admin($user) : ($user['role'] ?? '') === 'admin');
}

function vp3_specialist_management_json_v1(string $raw): array
{
    try {
        $value = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($value)) throw new UnexpectedValueException('Expected a saved object.');
        return $value;
    } catch (JsonException | UnexpectedValueException $error) {
        throw new RuntimeException('Saved specialist settings are unavailable.', 503, $error);
    }
}

/** Existing subscription composition remains the commercial authority. No schema writes or grants here. */
function vp3_specialist_management_product_v1(array $user, string $key): bool
{
    if (!function_exists('subscription_has_entitlement')) throw new RuntimeException('Subscription access is unavailable.', 503);
    return subscription_has_entitlement($user, $key);
}

/**
 * Read the existing subscription/grant records as one current policy. Locking
 * reads deliberately avoid an older REPEATABLE READ snapshot during native
 * dispatch/commit transactions. Composition matches v3.40: a null enabled base
 * is unlimited; finite active grants add capacity and never grant permissions.
 */
function vp3_specialist_management_policy_v1(PDO $pdo, array $user): array
{
    if (!function_exists('subscription_schema_ready') || !subscription_schema_ready($pdo)) {
        throw new RuntimeException('Subscription storage is unavailable.', 503);
    }
    $lock = vp3_specialist_management_lock_v1($pdo);
    $sub = subscription_current_for_user_id((int)$user['id'], $pdo, $lock !== '');
    $base = [];
    if ($sub) {
        $q = $pdo->prepare('SELECT capability_key,is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? ORDER BY capability_key'.$lock);
        $q->execute([(int)$sub['package_id']]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $base[$row['capability_key']] = $row;
    }
    $grants = []; $historicalSlots = false;
    try {
        $q = $pdo->prepare("SELECT *,CASE WHEN status='active' AND is_enabled=1 AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) THEN 1 ELSE 0 END AS sm_active,
            CASE WHEN starts_at<=CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS sm_started FROM user_entitlement_grants WHERE user_id=? ORDER BY id".$lock);
        $q->execute([(int)$user['id']]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['capability_key'] === 'specialists.extra_slots' && (int)$row['sm_started'] === 1) $historicalSlots = true;
            if ((int)$row['sm_active'] === 1) $grants[$row['capability_key']][] = $row;
        }
    } catch (PDOException $error) {
        if (!vp3_specialist_management_missing_table_v1($pdo, $error)) throw $error;
        // An installed management deployment requires the existing grant schema.
        if (vp3_specialist_management_rollout_v1($pdo) !== null) throw new RuntimeException('Subscription grant storage is unavailable.',503,$error);
    }
    return ['subscription'=>$sub, 'base'=>$base, 'grants'=>$grants, 'historical_slots'=>$historicalSlots];
}

function vp3_specialist_management_effective_v1(array $policy, string $key): array
{
    if (!subscription_entitlement_key_is_product_v340($key)) return ['key'=>$key,'enabled'=>false,'limit'=>0,
        'unlimited'=>false,'base_enabled'=>false,'base_limit'=>null,'grant_count'=>0,'grant_limit'=>0];
    $row = $policy['base'][$key] ?? null;
    $enabled = $row && (int)$row['is_enabled'] === 1;
    $state = ['key'=>$key,'enabled'=>(bool)$enabled,'limit'=>$enabled && $row['limit_value'] !== null ? max(0,(int)$row['limit_value']) : 0,
        'unlimited'=>$enabled && $row['limit_value'] === null,'base_enabled'=>(bool)$enabled,
        'base_limit'=>$enabled && $row['limit_value'] !== null ? max(0,(int)$row['limit_value']) : null,'grant_count'=>0,'grant_limit'=>0];
    foreach ($policy['grants'][$key] ?? [] as $grant) {
        $state['enabled'] = true; $state['grant_count']++;
        if ($grant['limit_value'] !== null) {
            $delta=max(0,(int)$grant['limit_value']); $state['grant_limit'] += $delta;
            if (!$state['unlimited']) $state['limit'] += $delta;
        }
    }
    return $state;
}

/** Limit the role decision to one roster projection. The reusable policy
 * reader, stored settings, worker claims and responses never carry it. */
function vp3_specialist_management_projection_policy_v1(PDO $pdo,array $user): array
{
    $policy=vp3_specialist_management_policy_v1($pdo,$user);
    $policy['role_owner']=(int)$user['id'];
    $policy['internal_admin']=vp3_specialist_management_internal_admin_v1($user);
    return $policy;
}

function vp3_specialist_management_policy_admin_v1(array $user, ?array $policy): bool
{
    if (($policy['role_owner'] ?? null) !== (int)$user['id'] || !is_bool($policy['internal_admin'] ?? null))
        return vp3_specialist_management_internal_admin_v1($user);
    return $policy['internal_admin'];
}

function vp3_specialist_management_policy_product_v1(array $user, string $key, ?array $policy): bool
{
    if ($policy === null) return vp3_specialist_management_product_v1($user,$key);
    return vp3_specialist_management_policy_admin_v1($user, $policy) || vp3_specialist_management_effective_v1($policy,$key)['enabled'];
}

function vp3_specialist_management_native_reason_v1(array $user, array $definition, ?array &$products = null, ?array $policy = null): string
{
    if (!empty($definition['admin_only']) && !vp3_specialist_management_policy_admin_v1($user, $policy)) return 'permission_unavailable';
    $products ??= [];
    foreach ($definition['required_capabilities'] as $key) {
        $products[$key] ??= vp3_specialist_management_policy_product_v1($user, $key, $policy);
        if (!$products[$key]) return 'capability_unavailable';
    }
    foreach ($definition['required_permissions'] as $key) {
        $personal = $key === 'profile_agent.access' && function_exists('personal_capability_has_v242');
        if (!($personal ? personal_capability_has_v242($key, $user, true) : has_permission($key, $user, true))) return 'permission_unavailable';
    }
    return '';
}

/** A current package or active add-on must explicitly configure optional capacity. */
function vp3_specialist_management_package_v1(PDO $pdo, array $user, ?array $policy = null): array
{
    if (!function_exists('subscription_current') || !function_exists('subscription_effective_entitlement_v340')) {
        throw new RuntimeException('Subscription access is unavailable.', 503);
    }
    $policy ??= vp3_specialist_management_policy_v1($pdo,$user);
    $sub = $policy['subscription'];
    $row = $policy['base']['specialists.extra_slots'] ?? null;
    $effective = vp3_specialist_management_effective_v1($policy, 'specialists.extra_slots');
    $configured = $row !== null || (int)($effective['grant_count'] ?? 0) > 0;
    $configured = $configured || $policy['historical_slots'];
    $admin = vp3_specialist_management_policy_admin_v1($user, $policy);
    // Optional specialist slots are an explicit finite allowance for members.
    // Blank/null is not interpreted as a new unlimited product tier.
    $limit = $admin ? null : (!empty($effective['enabled']) && empty($effective['unlimited'])
        ? max(0, (int)($effective['limit'] ?? 0)) : 0);
    return ['name'=>(string)($sub['package_name'] ?? ($admin ? 'Internal administration' : 'No active package')),
        'id'=>(int)($sub['package_id'] ?? 0), 'configured'=>$configured || $admin, 'limit'=>$limit,
        'configuration_reason'=>!$admin && !empty($effective['unlimited']) ? 'slot_limit_required' : '',
        'entitlement_revision'=>hash('sha256', json_encode([array_intersect_key($sub ?? [], array_flip(
            ['id','package_id','status','starts_at','ends_at','current_period_start','current_period_end'])),
            $row, $effective, vp3_specialist_management_grant_identity_v1($pdo, $user, 'specialists.extra_slots', $policy)], JSON_THROW_ON_ERROR))];
}

/** A revoked grant followed by a new grant is a new authorization period, even at the same amount. */
function vp3_specialist_management_grant_identity_v1(PDO $pdo, array $user, string $key, ?array $policy = null): array
{
    if (!function_exists('subscription_active_entitlement_grants_v340')) throw new RuntimeException('Subscription grants are unavailable.', 503);
    return array_map(static fn(array $row): array=>array_intersect_key($row, array_flip(
        ['id','user_id','capability_key','is_enabled','limit_value','source_kind','source_ref','status','starts_at','ends_at'])),
        $policy !== null ? ($policy['grants'][$key] ?? []) : subscription_active_entitlement_grants_v340((int)$user['id'], $key, $pdo));
}

function vp3_specialist_management_capability_revision_v1(PDO $pdo, array $user, int $package, string $key, array $policy): array
{
    return [$key, $policy['base'][$key] ?? null,
        vp3_specialist_management_effective_v1($policy, $key), vp3_specialist_management_grant_identity_v1($pdo, $user, $key, $policy)];
}

/** Native off flags stay owned by their native systems and are never changed by migration. */
function vp3_specialist_management_legacy_record_v1(PDO $pdo, array $user): array
{
    $preferences = []; $access = []; $products = [];
    $policy = vp3_specialist_management_projection_policy_v1($pdo,$user);
    foreach (vp3_specialist_catalog_v1() as $id=>$definition) {
        $enabled = !in_array($id,['annotation','video','production','advertising','education','hardware','fitness'],true) && vp3_specialist_management_native_reason_v1($user, $definition, $products, $policy) === '';
        $preferences[$id] = ['enabled'=>$enabled, 'display_name'=>'', 'activity_mode'=>in_array($id,['annotation','video','production','advertising','education','hardware','fitness'],true)?'on_request':'proactive', 'generation'=>0];
        if ($definition['kind'] === 'extra' && $enabled) $access[$id] = true;
    }
    // An explicit old Media invitation opt-out is not turned back on by migration.
    try {
        $q = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
        $q->execute(['casual_checkin_owner_'.(int)$user['id']]);
        if ($q->fetchColumn() === '0') $preferences['media']['activity_mode'] = 'on_request';
    } catch (PDOException $error) {
        if (!vp3_specialist_management_missing_table_v1($pdo, $error)) throw $error;
    }
    // Agent Development already has a whole-specialist automation switch.
    // Unlike public profile or screen sharing controls, it is safe to carry
    // this exact off state into the account's private specialist selection.
    try {
        $q = $pdo->prepare('SELECT mode FROM agent_development_controls_v1 WHERE owner_user_id=?');
        $q->execute([(int)$user['id']]); $mode = $q->fetchColumn();
        if ($mode === false || $mode === 'off') {
            $preferences['development']['enabled'] = false;
            unset($access['development']);
        }
    } catch (PDOException $error) {
        if (!vp3_specialist_management_missing_table_v1($pdo, $error)) throw $error;
    }
    // This account-level ceiling must not reactivate background work that was
    // explicitly off in every saved Agent scope. A scope that is still on
    // retains its native guard; no control record is changed here.
    try {
        $q = $pdo->prepare("SELECT metadata_json FROM agent_memory_items WHERE user_id=? AND memory_type='initiative_policy' AND subject='owner-opt-in' AND is_active=1");
        $q->execute([(int)$user['id']]); $policies = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($policies !== []) {
            $enabled = false; $valid = true;
            foreach ($policies as $raw) {
                $policy = json_decode((string)$raw, true);
                if (!is_array($policy) || !is_bool($policy['enabled'] ?? null)) { $valid = false; break; }
                if ($policy['enabled']) $enabled = true;
            }
            if ($valid && !$enabled) foreach ($preferences as &$preference) $preference['activity_mode'] = 'on_request';
            unset($preference);
        }
    } catch (PDOException $error) {
        if (!vp3_specialist_management_missing_table_v1($pdo, $error)) throw $error;
    }
    return ['origin'=>'legacy', 'preferences'=>$preferences, 'legacy_access'=>$access];
}

function vp3_specialist_management_default_record_v1(): array
{
    $preferences = [];
    foreach (vp3_specialist_catalog_v1() as $id=>$definition) {
        $preferences[$id] = ['enabled'=>$definition['default_enabled'], 'display_name'=>'',
            'activity_mode'=>$definition['default_activity_mode'], 'generation'=>0];
    }
    return ['origin'=>'new', 'preferences'=>$preferences, 'legacy_access'=>[]];
}

function vp3_specialist_management_validate_record_v1(array $record): array
{
    if (!in_array($record['origin'] ?? null, ['legacy','new'], true)
        || !is_array($record['preferences'] ?? null) || !is_array($record['legacy_access'] ?? null)
        || !is_string($record['revision'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $record['revision'])) {
        throw new RuntimeException('Saved specialist settings are unavailable.', 503);
    }
    $catalog = vp3_specialist_definitions_v1();
    if (array_diff(array_keys($record['preferences']), array_keys($catalog))
        || array_diff(array_keys($record['legacy_access']), array_keys($catalog))) {
        throw new RuntimeException('Saved specialist settings are unavailable.', 503);
    }
    foreach ($record['preferences'] as $preference) {
        if (!is_array($preference) || !is_bool($preference['enabled'] ?? null)
            || !is_string($preference['display_name'] ?? null)
            || !in_array($preference['activity_mode'] ?? null, ['on_request','proactive'], true)
            || !is_int($preference['generation'] ?? null) || $preference['generation'] < 0) {
            throw new RuntimeException('Saved specialist settings are unavailable.', 503);
        }
        try { vp3_specialist_management_name_v1($preference['display_name']); }
        catch (InvalidArgumentException $error) { throw new RuntimeException('Saved specialist settings are unavailable.', 503, $error); }
    }
    foreach ($record['legacy_access'] as $id=>$allowed) {
        if ($allowed !== true || $catalog[$id]['kind'] !== 'extra') throw new RuntimeException('Saved specialist settings are unavailable.', 503);
    }
    // New catalog entries never inherit old access simply because an account predates the feature.
    foreach ($catalog as $id=>$definition) {
        $record['preferences'][$id] ??= ['enabled'=>false, 'display_name'=>'', 'activity_mode'=>'on_request', 'generation'=>0];
    }
    return $record;
}

/** Independent save witnesses distinguish a first visit from a lost saved denial. */
function vp3_specialist_management_saved_v1(PDO $pdo, string $scope): bool
{
    $q = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?'.vp3_specialist_management_lock_v1($pdo));
    $q->execute(['vp3_specialist_saved_v1_'.$scope]);
    return $q->fetchColumn() !== false;
}

function vp3_specialist_management_mark_saved_v1(PDO $pdo, string $scope): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Save specialist records and their witness in one transaction.');
    $insert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'ON CONFLICT(setting_key) DO NOTHING' : 'ON DUPLICATE KEY UPDATE setting_key=VALUES(setting_key)';
    $pdo->prepare("INSERT INTO settings(setting_key,setting_value) VALUES(?,?) $insert")
        ->execute(['vp3_specialist_saved_v1_'.$scope, VP3_SPECIALIST_MANAGEMENT_V1]);
}

function vp3_specialist_management_record_v1(PDO $pdo, array $user, ?array $rollout, bool $lock = false): array
{
    $row = false;
    if ($rollout !== null) {
        $q = $pdo->prepare('SELECT * FROM agent_specialist_management_v1 WHERE owner_user_id=?'.($lock ? vp3_specialist_management_lock_v1($pdo) : ''));
        $q->execute([(int)$user['id']]); $row = $q->fetch(PDO::FETCH_ASSOC);
    }
    if ($row) {
        $record = ['origin'=>$row['origin'], 'preferences'=>vp3_specialist_management_json_v1((string)$row['preferences_json']),
            'legacy_access'=>vp3_specialist_management_json_v1((string)$row['legacy_access_json']),
            'revision'=>$row['revision'], 'persisted'=>true, 'created_epoch'=>(int)$row['created_epoch']];
    } else {
        if ($rollout !== null && vp3_specialist_management_saved_v1($pdo, 'owner:'.(int)$user['id'])) {
            throw new RuntimeException('Saved specialist settings are missing. Restore them from a consistent database backup.', 503);
        }
        $legacy = $rollout === null || (int)$user['id'] <= $rollout['legacy_max_user_id'];
        $record = $legacy ? vp3_specialist_management_legacy_record_v1($pdo, $user) : vp3_specialist_management_default_record_v1();
        $record['revision'] = hash('sha256', VP3_SPECIALIST_MANAGEMENT_V1.'|'.(int)$user['id'].'|'.json_encode($record, JSON_THROW_ON_ERROR));
        $record['persisted'] = false; $record['created_epoch'] = time();
    }
    $record=vp3_specialist_management_validate_record_v1($record);
    if ($record['preferences']['production']['generation']===0) {
        try {
            $q=$pdo->prepare("SELECT 1 FROM vp3_productions_v1 p JOIN users u ON u.id=p.owner_user_id AND u.is_active=1
                WHERE p.owner_user_id=? OR EXISTS(SELECT 1 FROM vp3_production_members_v1 m WHERE m.production_id=p.id AND m.user_id=? AND m.role<>'removed') LIMIT 1");
            $q->execute([(int)$user['id'],(int)$user['id']]);
            $record['preferences']['production']['enabled']=(bool)$q->fetchColumn();
        } catch (PDOException $error) {
            if (!vp3_specialist_management_missing_table_v1($pdo,$error)) throw $error;
        }
    }
    return $record;
}

function vp3_specialist_management_admin_record_v1(PDO $pdo, string $scope, bool $lock = false): array
{
    $q = $pdo->prepare('SELECT revision,rules_json FROM agent_specialist_management_admin_v1 WHERE scope_key=?'
        .($lock ? vp3_specialist_management_lock_v1($pdo) : ''));
    $q->execute([$scope]); $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row && vp3_specialist_management_saved_v1($pdo, 'admin:'.$scope)) {
        throw new RuntimeException('Saved administrator specialist settings are missing. Restore them from a consistent database backup.', 503);
    }
    $record = $row ? ['revision'=>$row['revision'], 'rules'=>vp3_specialist_management_json_v1((string)$row['rules_json'])]
        : ['revision'=>hash('sha256', VP3_SPECIALIST_MANAGEMENT_V1.'|admin|'.$scope), 'rules'=>[]];
    if (!is_string($record['revision']) || !preg_match('/\A[a-f0-9]{64}\z/D', $record['revision'])) {
        throw new RuntimeException('Administrator specialist settings are unavailable.', 503);
    }
    foreach ($record['rules'] as $id=>$rule) {
        if (!isset(vp3_specialist_definitions_v1()[$id]) || !is_array($rule)
            || !is_bool($rule['enabled'] ?? null) || !is_int($rule['generation'] ?? null) || $rule['generation'] < 0) {
            throw new RuntimeException('Administrator specialist settings are unavailable.', 503);
        }
    }
    return $record;
}

/** Compose a private projection; this does not claim a connection, model or approved job is ready. */
function vp3_specialist_management_project_v1(PDO $pdo, array $user, ?array $rollout, array $record): array
{
    $locking = $pdo->inTransaction();
    try {
        $policy = vp3_specialist_management_projection_policy_v1($pdo,$user);
    } catch (PDOException $error) {
        if (!$locking || !vp3_specialist_snapshot_conflict_v1($pdo, $error)) throw $error;
        throw new Vp3SpecialistPolicyConflictV1('Specialist eligibility changed during this transaction.', 409, $error);
    }
    $package = vp3_specialist_management_package_v1($pdo, $user, $policy);
    $legacy = $record['origin'] === 'legacy' && !$package['configured'];
    $global = $rollout === null ? ['rules'=>[]] : vp3_specialist_management_admin_record_v1($pdo, 'global', $pdo->inTransaction());
    $owner = $rollout === null ? ['rules'=>[]] : vp3_specialist_management_admin_record_v1($pdo, 'owner:'.(int)$user['id'], $pdo->inTransaction());
    $rows = []; $groups = []; $selectedGroups = []; $products = []; $capabilityRevisions = [];
    foreach (vp3_specialist_catalog_v1() as $id=>$definition) {
        $preference = $record['preferences'][$id];
        $g = $global['rules'][$id] ?? ['enabled'=>true, 'generation'=>0];
        $o = $owner['rules'][$id] ?? ['enabled'=>true, 'generation'=>0];
        $reason = vp3_specialist_management_native_reason_v1($user, $definition, $products, $policy);
        if (!$g['enabled']) $reason = 'platform_disabled';
        elseif (!$o['enabled']) $reason = 'account_disabled';
        elseif ($reason === '' && $definition['kind'] === 'extra') {
            $products[$definition['capability_key']] ??= vp3_specialist_management_policy_product_v1($user, $definition['capability_key'], $policy);
            $eligible = $legacy ? isset($record['legacy_access'][$id]) : $products[$definition['capability_key']];
            if (!$eligible) $reason = 'package_unavailable';
            elseif (!$legacy && $package['limit'] === 0) $reason = $package['configuration_reason'] ?: 'no_extra_slots';
        }
        $available = $reason === '';
        $active = $available && $preference['enabled'];
        if ($active && $definition['kind'] === 'extra') {
            $group = $definition['slot_group'];
            $selectedGroups[$group] = true;
            if (!isset($groups[$group])) {
                if (!$legacy && $package['limit'] !== null && count($groups) >= $package['limit']) {
                    $active = false; $reason = 'slots_exceeded';
                } else $groups[$group] = true;
            }
        }
        if ($reason === '' && !$preference['enabled']) $reason = 'user_disabled';
        $keys = $definition['required_capabilities'];
        if ($definition['kind'] === 'extra') $keys[] = $definition['capability_key'];
        $itemPolicy = [];
        foreach ($keys as $key) {
            $capabilityRevisions[$key] ??= vp3_specialist_management_capability_revision_v1($pdo, $user, $package['id'], $key, $policy);
            $itemPolicy[] = $capabilityRevisions[$key];
        }
        $entitlementRevision = hash('sha256', json_encode([$package['entitlement_revision'], $legacy, $itemPolicy], JSON_THROW_ON_ERROR));
        $rows[] = $definition + ['display_name'=>$preference['display_name'] !== '' ? $preference['display_name'] : $definition['label'],
            'photo_asset_id'=>(int)($preference['photo_asset_id'] ?? 0), 'custom_name'=>$preference['display_name'], 'enabled'=>$preference['enabled'], 'available'=>$available,
            'active'=>$active, 'allowed'=>$active, 'rail_visible'=>$active, 'reason'=>$reason,
            'activity_mode'=>$preference['activity_mode'], 'revision'=>$record['revision'],
            'generation'=>$preference['generation'], 'global_generation'=>$g['generation'], 'account_generation'=>$o['generation'],
            'management_mode'=>$legacy || $rollout === null ? 'legacy' : 'managed',
            'entitlement_revision'=>$entitlementRevision,
            'policy_revision'=>hash('sha256', json_encode([$entitlementRevision, $preference['generation'],
                $g['generation'], $o['generation']], JSON_THROW_ON_ERROR)), 'native_checks_required'=>true];
    }
    return ['contract'=>VP3_SPECIALIST_MANAGEMENT_V1, 'version'=>VP3_SPECIALIST_MANAGEMENT_V1,
        'ready'=>$rollout !== null, 'revision'=>$record['revision'], 'origin'=>$record['origin'],
        'migration'=>$record['origin'] === 'legacy' ? ($record['persisted'] ? 'preserved' : 'pending') : 'new_account',
        'reason'=>$rollout === null ? 'upgrade_required' : ($legacy ? 'legacy_access_preserved' : ''),
        'specialists'=>$rows, 'slots'=>['limit'=>$legacy ? count(array_unique(array_map(
            static fn(string $id): string=>vp3_specialist_definitions_v1()[$id]['slot_group'], array_keys($record['legacy_access'])))) : $package['limit'],
            'used'=>count($groups), 'selected'=>count($selectedGroups), 'legacy'=>$legacy],
        'package'=>['name'=>$package['name'], 'id'=>$package['id'], 'configured'=>$package['configured']]];
}

function vp3_specialist_management_state_v1(PDO $pdo, array $user): array
{
    $live = vp3_specialist_management_owner_v1($pdo, $user, $pdo->inTransaction());
    $rollout = vp3_specialist_management_rollout_v1($pdo);
    $record = vp3_specialist_management_record_v1($pdo, $live, $rollout, $pdo->inTransaction());
    return vp3_specialist_management_project_v1($pdo, $live, $rollout, $record);
}

/** A false result blocks work. A true result still requires every native execution guard. */
function vp3_specialist_management_access_v1(PDO $pdo, array $user, string $specialist, bool $background = false): array
{
    $id = vp3_specialist_management_id_v1($specialist);
    try {
        $state = vp3_specialist_management_state_v1($pdo, $user);
    } catch (Vp3SpecialistPolicyConflictV1 $error) {
        // No consistent current permission. Do not retry on an old snapshot, change
        // isolation, write a decision or take ownership of the caller's transaction.
        $definition = vp3_specialist_catalog_v1()[$id];
        return $definition + ['allowed'=>false, 'active'=>false, 'enabled'=>false, 'available'=>false,
            'ready'=>false, 'reason'=>'package_unavailable', 'policy_conflict'=>true, 'display_name'=>$definition['label'],
            'activity_mode'=>'on_request', 'generation'=>0, 'global_generation'=>0, 'account_generation'=>0,
            'entitlement_revision'=>'', 'management_mode'=>'managed'];
    }
    foreach ($state['specialists'] as $row) {
        if ($row['id'] !== $id) continue;
        if ($row['allowed'] && $background && $row['activity_mode'] !== 'proactive') {
            $row['allowed'] = false; $row['reason'] = 'on_request_only';
        }
        $row['ready'] = $state['ready'];
        return $row;
    }
    throw new InvalidArgumentException('Choose an available specialist.');
}

function vp3_specialist_management_name_v1(mixed $value): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 60
        || preg_match('/[\x00-\x1f\x7f<>\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $value)) {
        throw new InvalidArgumentException('Use a specialist name of 60 characters or fewer, without markup or control characters.');
    }
    return trim($value);
}

function vp3_specialist_management_write_record_v1(PDO $pdo, int $owner, array $record): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Save specialist records inside a transaction.');
    $values = [$owner, $record['revision'], $record['origin'],
        json_encode($record['preferences'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        json_encode($record['legacy_access'], JSON_THROW_ON_ERROR), $record['created_epoch'], time()];
    $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'ON CONFLICT(owner_user_id) DO UPDATE SET revision=excluded.revision,preferences_json=excluded.preferences_json,updated_epoch=excluded.updated_epoch'
        : 'ON DUPLICATE KEY UPDATE revision=VALUES(revision),preferences_json=VALUES(preferences_json),updated_epoch=VALUES(updated_epoch)';
    $pdo->prepare("INSERT INTO agent_specialist_management_v1(owner_user_id,revision,origin,preferences_json,legacy_access_json,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?) $upsert")
        ->execute($values);
    vp3_specialist_management_mark_saved_v1($pdo, 'owner:'.$owner);
}

/** Account-wide optimistic revision + owner row lock serializes competing slot activations. */
function vp3_specialist_management_update_v1(PDO $pdo, array $user, string $specialist, string $revision, array $changes): array
{
    $id = vp3_specialist_management_id_v1($specialist);
    if ($pdo->inTransaction()) throw new LogicException('Save specialist preferences outside an existing transaction.');
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $revision) || !$changes
        || array_diff(array_keys($changes), ['enabled','display_name','activity_mode','photo_asset_id'])) {
        throw new InvalidArgumentException('Open the current specialist settings before editing.');
    }
    if (array_key_exists('enabled', $changes) && !is_bool($changes['enabled'])) throw new InvalidArgumentException('Choose whether the specialist is enabled.');
    if (array_key_exists('display_name', $changes)) $changes['display_name'] = vp3_specialist_management_name_v1($changes['display_name']);
    if (array_key_exists('activity_mode', $changes) && !in_array($changes['activity_mode'], ['on_request','proactive'], true)) {
        throw new InvalidArgumentException('Choose on request or proactive activity.');
    }
    $rollout = vp3_specialist_management_rollout_v1($pdo);
    if ($rollout === null) throw new RuntimeException('Run Database Upgrade before changing specialists.', 503);
    vp3_specialist_management_begin_v1($pdo);
    try {
        $live = vp3_specialist_management_owner_v1($pdo, $user, true);
        $record = vp3_specialist_management_record_v1($pdo, $live, $rollout, true);
        if (!hash_equals($record['revision'], $revision)) throw new RuntimeException('Specialist settings changed in another tab. Reload before saving.', 409);
        if (array_key_exists('photo_asset_id', $changes)) {
            $photo = $changes['photo_asset_id'];
            if (!is_int($photo) || $photo < 0) throw new InvalidArgumentException('Choose a photo from your Media Library.');
            if ($photo > 0) {
                $asset = media_studio_asset($photo, $live);
                if (!$asset || $asset['media_type'] !== 'photo' || !in_array($asset['mime_type'], ['image/jpeg','image/png','image/webp'], true)) {
                    throw new InvalidArgumentException('Choose an available JPEG, PNG or WebP from your Media Library.');
                }
            }
        }
        $old = $record['preferences'][$id];
        $next = array_replace($old, $changes);
        if ($id==='fitness' && $old['enabled']!==$next['enabled']) {
            require_once __DIR__.'/fitness-connection-v2.php';
            if ($next['enabled'] && (!schema_metadata_table_exists($pdo,'user_connected_sites')
                || empty(vp3_fitness_grant_v2($pdo,(int)$live['id'],true)['linked']))) {
                throw new RuntimeException('Connect VP3 Fitness in Connections before activating this specialist.',409);
            }
            if (!$next['enabled']) {
                require_once __DIR__.'/fitness-report-nutrition-v29.php';
                vp3_nutrition_clear_v29($pdo,(int)$live['id']);
            }
            if (!$next['enabled'] && schema_metadata_table_exists($pdo,'vp3_fit_consent_v1')) {
                $pdo->prepare('DELETE FROM vp3_fit_consent_v1 WHERE owner_id=?')->execute([(int)$live['id']]);
            }
        }
        $record['preferences'][$id] = $next;
        $projection = vp3_specialist_management_project_v1($pdo, $live, $rollout, $record);
        if (!$old['enabled'] && $next['enabled'] && vp3_specialist_catalog_v1()[$id]['kind'] === 'extra'
            && !$projection['slots']['legacy'] && $projection['slots']['limit'] !== null
            && $projection['slots']['selected'] > $projection['slots']['limit']) {
            throw new RuntimeException('Disable an extra-value specialist or choose a package with more slots.', 409);
        }
        if ((!$old['enabled'] && $next['enabled']) || ($next['enabled'] && $old['activity_mode'] !== $next['activity_mode'] && $next['activity_mode'] === 'proactive')) {
            foreach ($projection['specialists'] as $item) {
                if ($item['id'] === $id && !$item['active']) {
                    throw new RuntimeException(in_array($item['reason'], ['slots_exceeded','no_extra_slots'], true)
                        ? 'Disable an extra-value specialist or choose a package with more slots.'
                        : 'This specialist is not available under the current account and package settings.', 409);
                }
            }
        }
        $explicitProductionChoice=$id==='production'&&array_key_exists('enabled',$changes)&&$old['generation']===0;
        if ($old !== $next || $explicitProductionChoice) {
            if ($old['enabled'] !== $next['enabled'] || $old['activity_mode'] !== $next['activity_mode'] || $explicitProductionChoice) {
                if ($old['generation'] >= PHP_INT_MAX - 1) throw new RuntimeException('Specialist preference history reached its limit.', 503);
                $record['preferences'][$id]['generation']++;
            }
            $record['revision'] = bin2hex(random_bytes(32));
        }
        vp3_specialist_management_write_record_v1($pdo, (int)$live['id'], $record);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    if(($old['enabled']!==$next['enabled']||$old['activity_mode']!==$next['activity_mode'])
        &&defined('STONEFELLOW_ROOT')&&is_file(__DIR__.'/ddd-windows-v10.php')){
        require_once __DIR__.'/ddd-windows-v10.php';
        vp3_ddd_observe_v10((int)$live['id'],'grant_change');
    }
    return vp3_specialist_management_state_v1($pdo, $live);
}

/** Explicit, idempotent upgrade migration. Never changes packages or native opt-ins. */
function vp3_specialist_management_migrate_existing_accounts_v1(PDO $pdo, int $batch = 250): array
{
    if ($pdo->inTransaction()) throw new LogicException('Migrate specialists outside an existing transaction.');
    $rollout = vp3_specialist_management_rollout_v1($pdo);
    if ($rollout === null) throw new RuntimeException('Install specialist storage before migration.', 503);
    $batch = max(1, min(1000, $batch));
    $q = $pdo->prepare('SELECT u.id FROM users u WHERE u.id<=? AND NOT EXISTS (SELECT 1 FROM agent_specialist_management_v1 m WHERE m.owner_user_id=u.id) ORDER BY u.id LIMIT '.$batch);
    $q->execute([$rollout['legacy_max_user_id']]); $ids = $q->fetchAll(PDO::FETCH_COLUMN); $migrated = 0;
    foreach ($ids as $id) {
        vp3_specialist_management_begin_v1($pdo);
        try {
            $q = $pdo->prepare('SELECT * FROM users WHERE id=?'.vp3_specialist_management_lock_v1($pdo));
            $q->execute([(int)$id]); $user = $q->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                $record = vp3_specialist_management_record_v1($pdo, $user, $rollout, true);
                if (!$record['persisted']) { vp3_specialist_management_write_record_v1($pdo, (int)$id, $record); $migrated++; }
            }
            $pdo->commit();
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    }
    $q = $pdo->prepare('SELECT COUNT(*) FROM users u WHERE u.id<=? AND NOT EXISTS (SELECT 1 FROM agent_specialist_management_v1 m WHERE m.owner_user_id=u.id)');
    $q->execute([$rollout['legacy_max_user_id']]);
    return ['migrated'=>$migrated, 'remaining'=>(int)$q->fetchColumn(), 'legacy_max_user_id'=>$rollout['legacy_max_user_id']];
}

function vp3_specialist_management_admin_actor_v1(PDO $pdo, array $actor, bool $lock = false): array
{
    $live = vp3_specialist_management_owner_v1($pdo, $actor, $lock);
    if (!vp3_specialist_management_internal_admin_v1($live) || !has_permission('users.manage', $live, true)) {
        throw new RuntimeException('Administrator specialist access is required.', 403);
    }
    return $live;
}

function vp3_specialist_management_admin_scope_v1(PDO $pdo, ?int $owner): string
{
    if ($owner === null) return 'global';
    if ($owner < 1) throw new InvalidArgumentException('Choose an existing account.');
    $q = $pdo->prepare('SELECT id FROM users WHERE id=?'); $q->execute([$owner]);
    if ($q->fetchColumn() === false) throw new InvalidArgumentException('Choose an existing account.');
    return 'owner:'.$owner;
}

function vp3_specialist_management_admin_state_v1(PDO $pdo, array $actor, ?int $ownerUserId = null): array
{
    vp3_specialist_management_admin_actor_v1($pdo, $actor);
    if (vp3_specialist_management_rollout_v1($pdo) === null) throw new RuntimeException('Run Database Upgrade before managing specialists.', 503);
    $scope = vp3_specialist_management_admin_scope_v1($pdo, $ownerUserId);
    $record = vp3_specialist_management_admin_record_v1($pdo, $scope);
    $rows = [];
    foreach (vp3_specialist_catalog_v1() as $id=>$definition) {
        $rows[] = $definition + ($record['rules'][$id] ?? ['enabled'=>true, 'generation'=>0]);
    }
    return ['contract'=>VP3_SPECIALIST_MANAGEMENT_V1, 'revision'=>$record['revision'], 'scope'=>$scope,
        'rules'=>$record['rules'], 'specialists'=>$rows];
}

/** Deny overlays never grant subscription access, consent or an owner opt-in. */
function vp3_specialist_management_admin_update_v1(PDO $pdo, array $actor, ?int $ownerUserId, string $revision, string $specialist, bool $enabled): array
{
    $id = vp3_specialist_management_id_v1($specialist);
    if ($pdo->inTransaction()) throw new LogicException('Save administrator specialist settings outside an existing transaction.');
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $revision)) throw new InvalidArgumentException('Open the current administrator settings.');
    if (vp3_specialist_management_rollout_v1($pdo) === null) throw new RuntimeException('Run Database Upgrade before managing specialists.', 503);
    vp3_specialist_management_begin_v1($pdo);
    try {
        $live = vp3_specialist_management_admin_actor_v1($pdo, $actor, true);
        $scope = vp3_specialist_management_admin_scope_v1($pdo, $ownerUserId);
        // Validate absence before the initial insert can conceal a lost record.
        vp3_specialist_management_admin_record_v1($pdo, $scope, true);
        $insert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'ON CONFLICT(scope_key) DO NOTHING'
            : 'ON DUPLICATE KEY UPDATE scope_key=VALUES(scope_key)';
        $pdo->prepare("INSERT INTO agent_specialist_management_admin_v1(scope_key,revision,rules_json,updated_epoch,updated_by) VALUES(?,?,?,?,?) $insert")
            ->execute([$scope, hash('sha256', VP3_SPECIALIST_MANAGEMENT_V1.'|admin|'.$scope), '{}', time(), (int)$live['id']]);
        $record = vp3_specialist_management_admin_record_v1($pdo, $scope, true);
        if (!hash_equals($record['revision'], $revision)) throw new RuntimeException('Administrator specialist settings changed. Reload before saving.', 409);
        $old = $record['rules'][$id] ?? ['enabled'=>true, 'generation'=>0];
        if ($old['enabled'] !== $enabled) {
            if ($old['generation'] >= PHP_INT_MAX - 1) throw new RuntimeException('Specialist policy history reached its limit.', 503);
            $record['rules'][$id] = ['enabled'=>$enabled, 'generation'=>$old['generation'] + 1];
            $record['revision'] = bin2hex(random_bytes(32));
            $pdo->prepare('UPDATE agent_specialist_management_admin_v1 SET revision=?,rules_json=?,updated_epoch=?,updated_by=? WHERE scope_key=?')
                ->execute([$record['revision'], json_encode($record['rules'], JSON_THROW_ON_ERROR), time(), (int)$live['id'], $scope]);
        }
        vp3_specialist_management_mark_saved_v1($pdo, 'admin:'.$scope);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    return vp3_specialist_management_admin_state_v1($pdo, $live, $ownerUserId);
}
