<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-package-v1.php';
require_once __DIR__.'/agent-specialist-pricing-v1.php';
require_once __DIR__.'/billing-stripe.php';

/** Planning records are private settings, never commercial entitlements. */
function vp3_specialist_pricing_setting_key_v1(int $packageId): string
{
    if ($packageId < 1 || $packageId > 4294967295) throw new InvalidArgumentException('Choose an existing package.');
    return 'specialist_pricing_v1.package.'.$packageId;
}

function vp3_specialist_pricing_catalog_v1(): array
{
    $groups = [];
    foreach (vp3_specialist_catalog_v1() as $id=>$row) {
        if ($row['kind'] !== 'extra' || $row['slot_group'] !== $id) continue;
        $groups[] = ['id'=>$id, 'label'=>$row['label'], 'admin_only'=>$row['admin_only']];
    }
    return $groups;
}

function vp3_specialist_pricing_unsigned_v1(mixed $value, int $maximum, string $message): int
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', (string)$value)
        || (int)$value > $maximum) throw new InvalidArgumentException($message);
    return (int)$value;
}

function vp3_specialist_pricing_context_fields_v1(array $package): array
{
    return array_intersect_key($package, array_flip(['currency','slots_configured','extra_slot_limit','eligible_groups',
        'monthly_price_cents','annual_price_cents','is_trial']));
}

/** Reads only the supplied connection; no schema repair, provider calls or quota maintenance. */
function vp3_specialist_pricing_package_v1(PDO $pdo, int $packageId, bool $lock = false): array
{
    if ($packageId < 0 || $packageId > 4294967295 || ($lock && !$pdo->inTransaction())) {
        throw new InvalidArgumentException('Choose a package.');
    }
    $currency = strtoupper(billing_currency());
    $groups = array_column(vp3_specialist_pricing_catalog_v1(), 'id');
    if ($packageId === 0) {
        $result = ['id'=>0, 'name'=>'New package', 'currency'=>$currency, 'slots_configured'=>true,
            'extra_slot_limit'=>0, 'eligible_groups'=>$groups, 'monthly_price_cents'=>0, 'annual_price_cents'=>0, 'is_trial'=>false];
        $policyRevision = 'new';
    } else {
        $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $q = $pdo->prepare('SELECT id,name,monthly_price_cents,annual_price_cents,is_trial FROM subscription_packages WHERE id=?'.$suffix);
        $q->execute([$packageId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('That package is unavailable.', 404);
        $policy = vp3_specialist_package_policy_v1($pdo, $packageId, $lock);
        $slotRow = $policy['rows']['specialists.extra_slots'] ?? null;
        $configured = false;
        $limit = null;
        if ($slotRow !== null && (string)$slotRow['is_enabled'] === '0') {
            $configured = true;
            $limit = 0;
        } elseif ($slotRow !== null && (string)$slotRow['is_enabled'] === '1'
            && (is_int($slotRow['limit_value']) || is_string($slotRow['limit_value']))
            && preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/D', (string)$slotRow['limit_value'])) {
            $configured = true;
            $limit = (int)$slotRow['limit_value'];
        }
        $eligible = [];
        foreach ($groups as $id) {
            if (!$policy['configured'] || !empty($policy['eligible']['specialist.'.$id.'.access'])) $eligible[] = $id;
        }
        $result = ['id'=>$packageId, 'name'=>(string)$row['name'], 'currency'=>$currency,
            'slots_configured'=>$configured, 'extra_slot_limit'=>$limit, 'eligible_groups'=>$eligible,
            'monthly_price_cents'=>vp3_specialist_pricing_unsigned_v1($row['monthly_price_cents'], 4294967295, 'The package monthly price is unavailable.'),
            'annual_price_cents'=>vp3_specialist_pricing_unsigned_v1($row['annual_price_cents'], 4294967295, 'The package annual price is unavailable.'),
            'is_trial'=>(int)$row['is_trial'] === 1];
        $policyRevision = $policy['revision'];
    }
    $result['revision'] = hash('sha256', "vp3.specialist-pricing-package.v1\0".json_encode([$result,$policyRevision], JSON_THROW_ON_ERROR));
    return $result;
}

function vp3_specialist_pricing_plan_revision_v1(int $packageId, ?string $raw): string
{
    return hash('sha256', "vp3.specialist-pricing-plan.v1\0".$packageId."\0".($raw === null ? 'absent' : 'saved:'.$raw));
}

/** Missing, malformed and unavailable storage are intentionally different states. */
function vp3_specialist_pricing_plan_v1(PDO $pdo, int $packageId, bool $lock = false): array
{
    if ($packageId < 0 || ($lock && !$pdo->inTransaction())) throw new InvalidArgumentException('Choose a package.');
    $raw = null;
    if ($packageId > 0) {
        $q = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?'
            .($lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $q->execute([vp3_specialist_pricing_setting_key_v1($packageId)]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            if (!is_string($row['setting_value'] ?? null)) throw new RuntimeException('Saved pricing assumptions are unavailable.', 503);
            $raw = $row['setting_value'];
        }
    }
    $normalized = vp3_specialist_pricing_normalize_assumptions_v1([]);
    $savedAt = null;
    if ($raw !== null) {
        try {
            $value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($value) || ($value['version'] ?? null) !== 1 || ($value['currency'] ?? null) !== 'USD'
                || !is_array($value['assumptions'] ?? null) || !is_string($value['nonce'] ?? null)
                || !preg_match('/\A[a-f0-9]{64}\z/D', $value['nonce']) || !is_int($value['saved_by'] ?? null)
                || $value['saved_by'] < 1 || !is_string($value['saved_at'] ?? null)
                || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $value['saved_at'])
                || array_diff(array_keys($value), ['version','currency','assumptions','nonce','saved_by','saved_at'])) {
                throw new UnexpectedValueException('Invalid planning record.');
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value['saved_at'], new DateTimeZone('UTC'));
            if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $value['saved_at']) {
                throw new UnexpectedValueException('Invalid planning timestamp.');
            }
            $normalized = vp3_specialist_pricing_normalize_assumptions_v1($value['assumptions']);
            $savedAt = $value['saved_at'];
        } catch (Throwable $error) {
            throw new RuntimeException('Saved pricing assumptions are unavailable. Ask an administrator to check planning storage.', 503, $error);
        }
    }
    return ['saved'=>$raw !== null, 'revision'=>vp3_specialist_pricing_plan_revision_v1($packageId, $raw),
        'currency'=>'USD', 'saved_at'=>$savedAt, 'assumptions'=>vp3_specialist_pricing_export_assumptions_v1($normalized)];
}

/** Caller already holds the real package lock and has checked fresh authority and both revisions. */
function vp3_specialist_pricing_write_plan_v1(PDO $pdo, int $packageId, int $actorId, array $normalized, array $current): array
{
    if (!$pdo->inTransaction() || $packageId < 1 || $actorId < 1) throw new LogicException('Save planning assumptions in the package transaction.');
    $assumptions = vp3_specialist_pricing_export_assumptions_v1($normalized);
    if ($current['saved'] && $current['assumptions'] === $assumptions) return $current;
    $raw = json_encode(['version'=>1, 'currency'=>'USD', 'assumptions'=>$assumptions,
        'nonce'=>bin2hex(random_bytes(32)), 'saved_by'=>$actorId, 'saved_at'=>gmdate('Y-m-d\TH:i:s\Z')],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value'
        : 'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)';
    $q = $pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) '.$upsert);
    $q->execute([vp3_specialist_pricing_setting_key_v1($packageId), $raw]);
    return vp3_specialist_pricing_plan_v1($pdo, $packageId, true);
}

/** Unsaved package fields are a bounded calculation scenario, never a persistence payload. */
function vp3_specialist_pricing_draft_context_v1(array $package, mixed $draft): array
{
    $context = vp3_specialist_pricing_context_fields_v1($package);
    if ($draft === null) return $context;
    if (!is_array($draft) || ($draft !== [] && array_is_list($draft))
        || array_diff(array_keys($draft), ['extra_slot_limit','eligible_groups','monthly_price_cents','annual_price_cents','is_trial'])) {
        throw new InvalidArgumentException('Choose available package preview fields.');
    }
    if (array_key_exists('extra_slot_limit', $draft)) {
        $raw = $draft['extra_slot_limit'];
        if ($raw === null || $raw === '') {
            $context['slots_configured'] = false;
            $context['extra_slot_limit'] = null;
        } else {
            $context['extra_slot_limit'] = vp3_specialist_pricing_unsigned_v1($raw, 9999, 'Enter a whole-number specialist allowance from 0 to 9999.');
            $context['slots_configured'] = true;
        }
    }
    if (array_key_exists('eligible_groups', $draft)) {
        $ids = $draft['eligible_groups'];
        $groups = array_column(vp3_specialist_pricing_catalog_v1(), 'id');
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > count($groups)) throw new InvalidArgumentException('Choose available extra specialist groups.');
        foreach ($ids as $id) if (!is_string($id) || !in_array($id, $groups, true)) throw new InvalidArgumentException('Choose available extra specialist groups.');
        if (count(array_unique($ids)) !== count($ids)) throw new InvalidArgumentException('Choose each specialist group once.');
        $context['eligible_groups'] = array_values(array_filter($groups, static fn(string $id): bool=>in_array($id, $ids, true)));
    }
    foreach (['monthly_price_cents','annual_price_cents'] as $key) {
        if (array_key_exists($key, $draft)) $context[$key] = vp3_specialist_pricing_unsigned_v1($draft[$key], 4294967295, 'Enter a whole-number package price in cents.');
    }
    if (array_key_exists('is_trial', $draft)) {
        if (!is_bool($draft['is_trial'])) throw new InvalidArgumentException('Choose whether this is a trial package.');
        $context['is_trial'] = $draft['is_trial'];
    }
    return $context;
}
