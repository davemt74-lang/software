<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-runtime-v1.php';

/** One in-process, server-created preference snapshot across a native multi-call analysis. */
final class Vp3SpecialistNativeScopeV1
{
    private static array $frames = [];

    public static function current(int $owner, string $id): ?Vp3SpecialistRuntimeV1
    {
        return self::$frames[$owner][$id] ?? null;
    }

    public static function run(PDO $pdo, array $user, string $id, bool $background, callable $work): mixed
    {
        $id = vp3_specialist_management_id_v1($id);
        $owner = (int)($user['id'] ?? 0);
        $previous = self::current($owner, $id);
        $runtime = $previous ?? Vp3SpecialistRuntimeV1::begin($pdo, $user, $id, $background);
        if ($background && $previous !== null) vp3_specialist_runtime_assert_v1($pdo,$user,$id,true,$previous->stamp());
        return self::using($runtime,$work);
    }

    public static function using(Vp3SpecialistRuntimeV1 $runtime, callable $work): mixed
    {
        $owner=$runtime->owner();$id=$runtime->specialist();$previous=self::current($owner,$id);
        $runtime->assertCurrent();
        self::$frames[$owner][$id] = $runtime;
        try {
            $result = $work($runtime);
            $runtime->assertCurrent();
            return $result;
        } finally {
            if ($previous === null) unset(self::$frames[$owner][$id]);
            else self::$frames[$owner][$id] = $previous;
        }
    }
}

function vp3_specialist_native_current_v1(PDO $pdo, array $user, string $id, bool $background = false): Vp3SpecialistRuntimeV1
{
    $id = vp3_specialist_management_id_v1($id);
    $runtime = Vp3SpecialistNativeScopeV1::current((int)($user['id'] ?? 0), $id)
        ?? Vp3SpecialistRuntimeV1::begin($pdo, $user, $id, $background);
    $runtime->assertCurrent();
    if ($background) vp3_specialist_runtime_assert_v1($pdo,$user,$id,true,$runtime->stamp());
    return $runtime;
}

/** Sidecars identify the native job, never an arbitrary client-supplied scope or authority. */
function vp3_specialist_native_job_key_v1(string $kind, string $key): void
{
    if (!in_array($kind, ['annotation-page','annotation-email','annotation-auto','development','operator-occurrence','distributed','phone-recording','gmail-write','gmail-followthrough'], true)
        || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9:._-]{0,127}\z/D', $key)) {
        throw new InvalidArgumentException('Choose an exact native specialist job.');
    }
}

function vp3_specialist_native_job_v1(PDO $pdo, array $user, string $id, bool $background,
    string $kind, string $key, bool $admit = false): Vp3SpecialistRuntimeV1
{
    $id = vp3_specialist_management_id_v1($id);
    vp3_specialist_native_job_key_v1($kind, $key);
    if (vp3_specialist_management_rollout_v1($pdo) === null) {
        return Vp3SpecialistRuntimeV1::begin($pdo, $user, $id, $background);
    }
    $owner = (int)($user['id'] ?? 0);
    $q = $pdo->prepare('SELECT specialist_id,stamp_json FROM agent_specialist_management_jobs_v1 WHERE owner_user_id=? AND source_kind=? AND source_key=?'.vp3_specialist_management_lock_v1($pdo));
    $q->execute([$owner, $kind, $key]); $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row && !$admit) throw new Vp3SpecialistUnavailableV1('assignment_not_admitted', $id);
    if ($row && $row['specialist_id'] !== $id) throw new Vp3SpecialistUnavailableV1('assignment_identity_changed', $id);
    $stamp = $row ? vp3_specialist_management_json_v1((string)$row['stamp_json']) : null;
    $runtime = Vp3SpecialistRuntimeV1::begin($pdo, $user, $id, $background, $stamp, !$admit);
    if ($admit && !$row) {
        $insert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'ON CONFLICT(owner_user_id,source_kind,source_key) DO NOTHING'
            : 'ON DUPLICATE KEY UPDATE source_key=VALUES(source_key)';
        $pdo->prepare("INSERT INTO agent_specialist_management_jobs_v1(owner_user_id,source_kind,source_key,specialist_id,stamp_json,receipt_json,created_epoch) VALUES(?,?,?,?,?,?,?) $insert")
            ->execute([$owner, $kind, $key, $id, json_encode($runtime->stamp(), JSON_THROW_ON_ERROR),
                json_encode($runtime->receipt(), JSON_THROW_ON_ERROR), time()]);
        $q->execute([$owner, $kind, $key]); $stored = $q->fetch(PDO::FETCH_ASSOC);
        if (!$stored || $stored['specialist_id'] !== $id
            || vp3_specialist_management_json_v1((string)$stored['stamp_json']) !== $runtime->stamp()) {
            throw new Vp3SpecialistUnavailableV1('superseded_assignment', $id);
        }
    }
    return $runtime;
}

function vp3_specialist_native_capability_v1(string $capability): ?string
{
    return match ($capability) {
        'calendar.review_conflict', 'calendar.prepare_commitment', 'scheduling.prepare_followup'=>'planning',
        'commerce.review_next_action'=>'commerce', default=>null,
    };
}
