<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/annotated-privacy-v1.php';

$check = static function (bool $ok, string $what): void {
    if (!$ok) {
        throw new LogicException($what);
    }
};
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(<<<'SQL'
    CREATE TABLE browser_shares_v2010 (sender_user_id INTEGER, deleted_at TEXT, selected_text TEXT);
    CREATE TABLE browser_source_follows_v2050 (user_id INTEGER);
    CREATE TABLE browser_research_queue_v2050 (user_id INTEGER);
    CREATE TABLE search_saved_queries_v2090 (user_id INTEGER, query_text TEXT);
    CREATE TABLE search_recent_queries_v2090 (user_id INTEGER);
    CREATE TABLE live_room_members_v2070 (user_id INTEGER, left_at TEXT);
    CREATE TABLE browser_claims_v2080 (created_by_user_id INTEGER, team_owner_user_id INTEGER, deleted_at TEXT);
    INSERT INTO browser_shares_v2010 VALUES (7,NULL,'private'),(7,'yesterday','deleted'),(8,NULL,'other');
    INSERT INTO browser_source_follows_v2050 VALUES (8);
    INSERT INTO browser_research_queue_v2050 VALUES (7),(8);
    INSERT INTO search_saved_queries_v2090 VALUES (7,'secret'),(8,'other');
    INSERT INTO search_recent_queries_v2090 VALUES (7),(7),(8);
    INSERT INTO live_room_members_v2070 VALUES (7,NULL),(7,'yesterday'),(8,NULL);
    INSERT INTO browser_claims_v2080 VALUES (7,8,NULL),(7,7,'yesterday'),(8,7,NULL);
SQL);
$expected = [
    'annotations'=>1, 'followed_sources'=>0, 'research_inbox'=>1, 'saved_searches'=>1,
    'recent_searches'=>2, 'live_memberships'=>2, 'claims'=>1,
];
$inventory = vp3_annotated_privacy_inventory_v1($pdo, 7);
$check($inventory === ['counts'=>$expected, 'complete'=>true], 'Only owner counts may be returned');
$other = vp3_annotated_privacy_inventory_v1($pdo, 8);
$check($other['counts'] === array_fill_keys(array_keys($expected), 1), 'Changing user must change scope');
$empty = vp3_annotated_privacy_inventory_v1($pdo, 9);
$check($empty['complete'] && $empty['counts'] === array_fill_keys(array_keys($expected), 0), 'An empty account has seven verified zeros');
try {
    vp3_annotated_privacy_inventory_v1($pdo, 0);
    throw new LogicException('Anonymous account accepted');
} catch (InvalidArgumentException) {
}

$pdo->exec('DROP TABLE search_recent_queries_v2090');
$pdo->exec('ALTER TABLE browser_claims_v2080 RENAME COLUMN deleted_at TO missing');
$expected['recent_searches'] = $expected['claims'] = null;
foreach ([PDO::ERRMODE_EXCEPTION, PDO::ERRMODE_SILENT] as $mode) {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
    $partial = vp3_annotated_privacy_inventory_v1($pdo, 7);
    $check($partial === ['counts'=>$expected,'complete'=>false], 'Missing data must not be reported as zero');
}
echo "ANNOTATED_PRIVACY_V1=PASS\n";
