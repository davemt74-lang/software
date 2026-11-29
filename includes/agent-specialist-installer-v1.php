<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-management-v1.php';

/** Upgrade UI must stay available to repair a partial installation. Runtime retains its strict errors. */
function vp3_specialist_install_complete_v1(?PDO $pdo): bool
{
    if (!$pdo) return false;
    try {
        if (!vp3_specialist_management_schema_ready_v1($pdo)) return false;
        $rollout = vp3_specialist_management_rollout_v1($pdo);
        if ($rollout === null) return false;
        $q = $pdo->prepare('SELECT COUNT(*) FROM users u WHERE u.id<=? AND NOT EXISTS (SELECT 1 FROM agent_specialist_management_v1 m WHERE m.owner_user_id=u.id)');
        $q->execute([$rollout['legacy_max_user_id']]);
        return (int)$q->fetchColumn() === 0;
    } catch (Throwable) { return false; }
}
