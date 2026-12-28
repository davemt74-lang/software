<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/annotated-onboarding-v1.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new LogicException($message);
};
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(<<<'SQL'
    PRAGMA foreign_keys=ON;
    CREATE TABLE users(id INTEGER PRIMARY KEY, created_at DATETIME);
    INSERT INTO users VALUES (1,'2021-01-01 00:00:00'), (2,'2021-01-01 00:00:00'),
        (3,'2021-01-01 00:00:00'), (4,'2021-01-01 00:00:00'), (5,'2021-01-01 00:00:00');
    CREATE TABLE browser_shares_v2010(sender_user_id INTEGER,created_at DATETIME,deleted_at DATETIME);
    CREATE TABLE browser_page_captures_v1(owner_user_id INTEGER,created_epoch INTEGER,state TEXT);
    CREATE TABLE agent_gmail_captures_v1(owner_user_id INTEGER,created_epoch INTEGER,state TEXT);
    CREATE TABLE extension_devices_v2000(user_id INTEGER,approved_at DATETIME);
    CREATE TABLE browser_source_follows_v2050(user_id INTEGER,created_at DATETIME);
    CREATE TABLE browser_research_queue_v2050(user_id INTEGER,created_at DATETIME);
    CREATE TABLE research_projects_v2060(owner_user_id INTEGER,created_at DATETIME,deleted_at DATETIME);
    CREATE TABLE search_recent_queries_v2090(user_id INTEGER,created_at DATETIME);
    CREATE TABLE search_saved_queries_v2090(user_id INTEGER,created_at DATETIME);
    CREATE TABLE live_room_members_v2070(user_id INTEGER,joined_at DATETIME);
    INSERT INTO agent_gmail_captures_v1 VALUES (1,1704067200999999,'saved'),(2,1704067200999999,'failed');
    INSERT INTO browser_page_captures_v1 VALUES (3,1704067200,'ready'),(2,1704067200,'prepared');
    INSERT INTO browser_shares_v2010 VALUES (4,'2024-01-01 00:00:00',NULL),(2,'2024-01-01 00:00:00','2024-02-01 00:00:00');
    INSERT INTO extension_devices_v2000 VALUES (4,'2024-02-10 00:00:00');
    INSERT INTO browser_source_follows_v2050 VALUES (4,'2024-02-10 00:00:00');
    INSERT INTO research_projects_v2060 VALUES (4,'2024-02-10 00:00:00',NULL);
    INSERT INTO search_saved_queries_v2090 VALUES (4,'2024-02-10 00:00:00');
    INSERT INTO live_room_members_v2070 VALUES (4,'2024-02-10 00:00:00');
SQL);
$check(!vp3_annotated_onboarding_ready_v1($pdo), 'Missing migration');
vp3_annotated_onboarding_install_v1($pdo);
vp3_annotated_onboarding_install_v1($pdo);
$check(vp3_annotated_onboarding_ready_v1($pdo), 'Idempotent setup');
foreach ([[0,'review'], [1,'first_annotation_created'], [2,'extension_connected']] as [$owner,$action]) {
    try {
        vp3_annotated_onboarding_v1($pdo, $owner, $action);
        throw new LogicException('Manual activity or anonymous request accepted');
    } catch (InvalidArgumentException) {}
}
$empty = vp3_annotated_onboarding_v1($pdo, 2, 'review');
$check(count($empty['milestones']) === 11 && $empty['completion_percent'] === 75, 'Owner-only evidence');
$check($empty['milestones']['first_annotation_created']['complete'] === false, 'Failed, unfinished, or deleted records');
$check($empty['milestones']['extension_connected']['complete'] === false, 'Other browser leaked');
foreach ([1,3,4] as $owner) {
    $state = vp3_annotated_onboarding_v1($pdo, $owner, 'review');
    $check($state['completion_percent'] === 100, 'Optional steps must never block completion');
    $check($state['milestones']['extension_offer_dismissed']['complete'] === false, 'No implicit dismissal');
    $check($state['milestones']['first_annotation_created']['complete'] === true, 'Missing source');
    $check(!str_contains(json_encode($state), '2024-'), 'Raw timestamps leaked');
}
$check(count(array_filter(array_column($state['milestones'], 'complete'))) === 10, 'All optional usage sources');
$check((int)$pdo->query("SELECT COUNT(*) FROM annotated_onboarding_v1 WHERE milestone='first_annotation_created' AND achieved_at='2024-01-01 00:00:00'")->fetchColumn() === 3, 'UTC seconds, microseconds and DATETIME');
$skipped = vp3_annotated_onboarding_v1($pdo, 1, 'dismiss');
$check($skipped['milestones']['extension_offer_dismissed']['complete'] && $skipped['completion_percent'] === 100, 'Dismiss is optional');
$pdo->exec('DROP TABLE agent_gmail_captures_v1');
$check(vp3_annotated_onboarding_v1($pdo, 1, 'review') === $skipped, 'Synced first use survives source removal');
$failed = vp3_annotated_onboarding_v1($pdo, 5, 'review');
$check($failed['completion_percent'] === null && $failed['milestones']['first_annotation_created']['complete'] === null, 'Partial lookup must show unavailable');
$pdo->exec('DELETE FROM users WHERE id=1');
$check(!$pdo->query('SELECT COUNT(*) FROM annotated_onboarding_v1 WHERE user_id=1')->fetchColumn(), 'User deletion cascade');
echo "ANNOTATED_ONBOARDING_V1=PASS\n";
