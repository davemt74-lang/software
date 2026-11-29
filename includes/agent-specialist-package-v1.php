<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';

/** The package editor owns its transaction. This helper never edits account selections or usage. */
function vp3_specialist_package_policy_v1(PDO $pdo, int $packageId, bool $lock = false): array
{
    if ($packageId < 0 || ($lock && !$pdo->inTransaction())) throw new InvalidArgumentException('Choose a package.');
    $rows = [];
    if ($packageId > 0) {
        $q = $pdo->prepare('SELECT capability_key,is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? ORDER BY capability_key'
            .($lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $q->execute([$packageId]);
        $catalog = vp3_specialist_management_capability_catalog_v1();
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($catalog[$row['capability_key']])) $rows[$row['capability_key']] = $row;
        }
    }
    $slots = $rows['specialists.extra_slots'] ?? null;
    $allowed = [];
    foreach (vp3_specialist_management_capability_catalog_v1() as $key=>$meta) {
        if ($key !== 'specialists.extra_slots') $allowed[$key] = isset($rows[$key]) && (int)$rows[$key]['is_enabled'] === 1;
    }
    return ['configured'=>$slots !== null, 'slots'=>$slots === null ? null : ((int)$slots['is_enabled'] === 1 ? (int)$slots['limit_value'] : 0),
        'eligible'=>$allowed, 'rows'=>$rows,
        'revision'=>hash('sha256', 'vp3.specialist-package.v1'."\0".$packageId."\0".json_encode($rows, JSON_THROW_ON_ERROR))];
}

function vp3_specialist_package_save_v1(PDO $pdo, array $actor, int $packageId, ?string $revision, mixed $rawSlots, mixed $eligible): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Save specialist package policy inside the package transaction.');
    $owner = $pdo->prepare('SELECT * FROM users WHERE id=?'
        .($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
    $owner->execute([(int)($actor['id'] ?? 0)]);
    $actor = $owner->fetch(PDO::FETCH_ASSOC);
    if (!$actor || !has_permission('users.manage', $actor, true) || (int)($actor['is_active'] ?? 0) !== 1) {
        throw new RuntimeException('Package management access is required.', 403);
    }
    if ($packageId < 1 || !is_string($rawSlots) || !is_array($eligible)) throw new InvalidArgumentException('Choose a specialist allowance.');
    $q = $pdo->prepare('SELECT id FROM subscription_packages WHERE id=?'
        .($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
    $q->execute([$packageId]);
    if ($q->fetchColumn() === false) throw new InvalidArgumentException('Choose an existing package.');
    $current = vp3_specialist_package_policy_v1($pdo, $packageId, true);
    if ($revision !== null && (!preg_match('/\A[a-f0-9]{64}\z/D', $revision) || !hash_equals($current['revision'], $revision))) {
        throw new RuntimeException('The specialist package policy changed. Reload before saving.', 409);
    }
    $rawSlots = trim($rawSlots);
    // Saving an old package for an unrelated reason must not activate a new zero-slot policy.
    if ($rawSlots === '' && !$current['configured']) return $current;
    if (!preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/D', $rawSlots)) {
        throw new InvalidArgumentException('Enter a whole-number specialist allowance from 0 to 9999.');
    }
    $catalog = vp3_specialist_management_capability_catalog_v1();
    unset($catalog['specialists.extra_slots']);
    if (array_diff(array_keys($eligible), array_keys($catalog))) throw new InvalidArgumentException('Choose available extra specialists.');
    foreach ($eligible as $value) if (!in_array($value, [true,1,'1'], true)) throw new InvalidArgumentException('Choose eligible extra specialists.');
    $allowed = [];
    foreach ($catalog as $key=>$meta) $allowed[$key] = array_key_exists($key, $eligible);
    $slots = (int)$rawSlots;
    if ($current['configured'] && $current['slots'] === $slots && $current['eligible'] === $allowed) return $current;
    $metadata = json_encode(['specialist_policy_revision'=>bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR);
    $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'ON CONFLICT(package_id,capability_key) DO UPDATE SET is_enabled=excluded.is_enabled,limit_value=excluded.limit_value,metadata_json=excluded.metadata_json'
        : 'ON DUPLICATE KEY UPDATE is_enabled=VALUES(is_enabled),limit_value=VALUES(limit_value),metadata_json=VALUES(metadata_json),updated_at=NOW()';
    $q = $pdo->prepare("INSERT INTO package_entitlements(package_id,capability_key,is_enabled,limit_value,metadata_json) VALUES(?,?,?,?,?) $upsert");
    $q->execute([$packageId, 'specialists.extra_slots', 1, $slots, $metadata]);
    foreach ($allowed as $key=>$enabled) $q->execute([$packageId, $key, $enabled ? 1 : 0, null, null]);
    return vp3_specialist_package_policy_v1($pdo, $packageId, true);
}
