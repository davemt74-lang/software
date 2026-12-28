<?php
declare(strict_types=1);
require_once __DIR__.'/annotated-schema-v1.php';

/** Run only from install/upgrade. No onboarding work runs during Chat startup. */
function vp3_annotated_onboarding_install_v1(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Install annotation progress outside a transaction.');
    $engine = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS annotated_onboarding_v1 (
        user_id INT UNSIGNED NOT NULL,
        milestone VARCHAR(48) NOT NULL,
        achieved_at DATETIME NOT NULL,
        PRIMARY KEY (user_id, milestone),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )'.$engine);
    if (!vp3_annotated_onboarding_ready_v1($pdo)) {
        throw new RuntimeException('Annotation progress is unavailable. Check the database upgrade.');
    }
}

function vp3_annotated_onboarding_ready_v1(PDO $pdo): bool
{
    try {
        return $pdo->query('SELECT user_id, milestone, achieved_at FROM annotated_onboarding_v1 WHERE 1=0') !== false
            && vp3_annotated_key_ready_v1($pdo, 'annotated_onboarding_v1', ['user_id','milestone']);
    } catch (PDOException) {
        return false;
    }
}

/** Account-level evidence only. No mailbox access, decrypted content or Chat identifiers. */
function vp3_annotated_onboarding_sources_v1(): array
{
    // The scale is units per second. Zero denotes a UTC DATETIME.
    return [
        'account_created' => [['SELECT created_at FROM users WHERE id=?', 0]],
        'first_annotation_created' => [
            ['SELECT MIN(created_at) FROM browser_shares_v2010 WHERE sender_user_id=? AND deleted_at IS NULL', 0],
            ["SELECT MIN(created_epoch) FROM browser_page_captures_v1 WHERE owner_user_id=? AND state='ready'", 1],
            ["SELECT MIN(created_epoch) FROM agent_gmail_captures_v1 WHERE owner_user_id=? AND state IN ('saved','ready')", 1000000],
        ],
        'extension_connected' => [['SELECT MIN(approved_at) FROM extension_devices_v2000 WHERE user_id=?', 0]],
        'source_followed' => [['SELECT MIN(created_at) FROM browser_source_follows_v2050 WHERE user_id=?', 0]],
        'research_used' => [
            ['SELECT MIN(created_at) FROM browser_research_queue_v2050 WHERE user_id=?', 0],
            ['SELECT MIN(created_at) FROM research_projects_v2060 WHERE owner_user_id=? AND deleted_at IS NULL', 0],
        ],
        'search_used' => [
            ['SELECT MIN(created_at) FROM search_recent_queries_v2090 WHERE user_id=?', 0],
            ['SELECT MIN(created_at) FROM search_saved_queries_v2090 WHERE user_id=?', 0],
        ],
        'live_used' => [['SELECT MIN(joined_at) FROM live_room_members_v2070 WHERE user_id=?', 0]],
    ];
}

/**
 * The two buttons appear beside the welcome, introduction and optional offer.
 * Every other event requires server evidence. Once seen, a milestone survives
 * clearing source history. It neither grants permissions nor changes Chat setup.
 */
function vp3_annotated_onboarding_v1(PDO $pdo, int $userId, string $action): array
{
    if ($userId < 1 || !in_array($action, ['review','dismiss'], true)) {
        throw new InvalidArgumentException('Choose an annotation setup action.');
    }
    $labels = [
        'account_created' => 'Account created',
        'welcome_seen' => 'Welcome reviewed',
        'annotated_introduced' => 'Annotation guide reviewed',
        'first_annotation_created' => 'First annotation or reading saved',
        'extension_offer_seen' => 'Browser Companion offer reviewed',
        'extension_offer_dismissed' => 'Browser Companion skipped',
        'extension_connected' => 'First browser connected',
        'source_followed' => 'Source followed',
        'research_used' => 'Research inbox or project used',
        'search_used' => 'Search used',
        'live_used' => 'Live room joined',
    ];
    $core = ['account_created','welcome_seen','annotated_introduced','first_annotation_created'];
    $read = $pdo->prepare('SELECT milestone, achieved_at FROM annotated_onboarding_v1 WHERE user_id=?');
    $read->execute([$userId]);
    $saved = $read->fetchAll(PDO::FETCH_KEY_PAIR);
    $now = gmdate('Y-m-d H:i:s');
    $new = ['welcome_seen'=>$now, 'annotated_introduced'=>$now, 'extension_offer_seen'=>$now];
    if ($action === 'dismiss') $new['extension_offer_dismissed'] = $now;
    $new = array_diff_key($new, $saved);
    $unknown = [];
    foreach (vp3_annotated_onboarding_sources_v1() as $key => $queries) {
        if (isset($saved[$key])) continue;
        foreach ($queries as [$sql, $scale]) {
            try {
                $q = $pdo->prepare($sql);
                if (!$q || !$q->execute([$userId])) {
                    $unknown[$key] = true;
                    continue;
                }
                $value = $q->fetchColumn();
                if ($value === null) continue;
                if ($scale) {
                    $epoch = intdiv((int)$value, $scale);
                    $value = $epoch > 0 ? gmdate('Y-m-d H:i:s', $epoch) : '';
                }
                $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$value, new DateTimeZone('UTC'));
                if (!$date || $date->format('Y-m-d H:i:s') !== $value || $value > $now) {
                    $unknown[$key] = true;
                    continue;
                }
                if (!isset($new[$key]) || $value < $new[$key]) $new[$key] = $value;
            } catch (PDOException) {
                $unknown[$key] = true;
            }
        }
    }
    if ($new) {
        $values = implode(',', array_fill(0, count($new), '(?,?,?)'));
        $conflict = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE achieved_at=LEAST(achieved_at,VALUES(achieved_at))'
            : ' ON CONFLICT(user_id,milestone) DO UPDATE SET achieved_at=MIN(achieved_at,excluded.achieved_at)';
        $args = [];
        foreach ($new as $key => $date) array_push($args, $userId, $key, $date);
        $pdo->prepare("INSERT INTO annotated_onboarding_v1(user_id,milestone,achieved_at) VALUES $values".$conflict)->execute($args);
        $read->execute([$userId]);
        $saved = $read->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $milestones = [];
    foreach ($labels as $key => $label) {
        $milestones[$key] = [
            'label'=>$label,
            'optional'=>!in_array($key, $core, true),
            'complete'=>isset($saved[$key]) ? true : (isset($unknown[$key]) ? null : false),
        ];
    }
    $done = count(array_intersect($core, array_keys($saved)));
    $verified = !in_array(null, array_column(array_intersect_key($milestones, array_flip($core)), 'complete'), true);
    return ['milestones'=>$milestones, 'completion_percent'=>$verified ? (int)round(100*$done/count($core)) : null];
}
