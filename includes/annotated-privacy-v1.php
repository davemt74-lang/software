<?php
declare(strict_types=1);

/**
 * Count records belonging to the signed-in account, including historical room
 * memberships and inbox references. Never load the referenced content. Each
 * category is independent so a missing table cannot hide the remaining counts.
 *
 * @return array{counts:array<string,?int>,complete:bool}
 */
function vp3_annotated_privacy_inventory_v1(PDO $pdo, int $userId): array
{
    if ($userId < 1) {
        throw new InvalidArgumentException('A signed-in account is required.');
    }

    $queries = [
        'annotations' => 'SELECT COUNT(*) FROM browser_shares_v2010 WHERE sender_user_id=? AND deleted_at IS NULL',
        'followed_sources' => 'SELECT COUNT(*) FROM browser_source_follows_v2050 WHERE user_id=?',
        'research_inbox' => 'SELECT COUNT(*) FROM browser_research_queue_v2050 WHERE user_id=?',
        'saved_searches' => 'SELECT COUNT(*) FROM search_saved_queries_v2090 WHERE user_id=?',
        'recent_searches' => 'SELECT COUNT(*) FROM search_recent_queries_v2090 WHERE user_id=?',
        'live_memberships' => 'SELECT COUNT(*) FROM live_room_members_v2070 WHERE user_id=?',
        'claims' => 'SELECT COUNT(*) FROM browser_claims_v2080 WHERE created_by_user_id=? AND deleted_at IS NULL',
    ];
    $counts = [];
    foreach ($queries as $key => $query) {
        $counts[$key] = null;
        try {
            $stmt = $pdo->prepare($query);
            if ($stmt && $stmt->execute([$userId])) {
                $value = $stmt->fetchColumn();
                if (is_numeric($value)) {
                    $counts[$key] = (int)$value;
                }
            }
        } catch (PDOException) {
            // Unavailable is distinct from a successful query with zero results.
        }
    }

    return ['counts' => $counts, 'complete' => !in_array(null, $counts, true)];
}
