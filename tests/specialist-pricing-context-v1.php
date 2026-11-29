<?php
declare(strict_types=1);

// Execute the real database-context collector with real permission reads. Pricing
// assumptions share the settings table but must never become general Chat facts.
require dirname(__DIR__).'/includes/recommendations.php';
require dirname(__DIR__).'/includes/permissions.php';
require dirname(__DIR__).'/includes/artist-workspace-v181.php';
require dirname(__DIR__).'/includes/chat-engine.php';

function db(): PDO
{
    static $pdo;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER)');
    $pdo->exec("INSERT INTO users VALUES(1,'fan',1),(2,'manager',1),(3,'admin',1)");
    $pdo->exec('CREATE TABLE permissions(permission_key TEXT PRIMARY KEY)');
    $pdo->exec('CREATE TABLE role_permissions(role TEXT,permission_key TEXT)');
    $pdo->exec("INSERT INTO permissions VALUES('account.access'),('users.manage')");
    $pdo->exec("INSERT INTO role_permissions VALUES('fan','account.access'),('manager','account.access'),('manager','users.manage')");
    $pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT NOT NULL)');
    $q = $pdo->prepare('INSERT INTO settings VALUES(?,?)');
    $q->execute(['artist_bio','A public artist biography.']);
    $q->execute(['link_website','https://example.test/public']);
    $q->execute(['specialist_pricing_v1.package.12','{"commercial_mode":"margin","private_planning_marker":"secret-monthly-compute-assumptions"}']);
    return $pdo;
}

$checks = 0;
foreach ([1,2,3] as $id) {
    $q = db()->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$id]); $user = $q->fetch();
    foreach (['Tell me about the artist','What is the website?','specialist_pricing_v1.package.12','commercial margin compute'] as $query) {
        $items = chat_allowed_database_context($query, $user);
        $encoded = json_encode($items, JSON_THROW_ON_ERROR);
        if (str_contains($encoded,'secret-monthly-compute-assumptions') || str_contains($encoded,'specialist_pricing_v1.')) {
            throw new RuntimeException('Private package pricing entered general Chat context for account '.$id.' and query '.$query);
        }
        $checks++;
        if (str_contains($query,'artist') || str_contains($query,'website')) {
            if (!in_array('artist_bio', array_column($items,'title'), true)) throw new RuntimeException('Public artist settings were lost.');
            $checks++;
        }
    }
}
echo 'PASS '.$checks." specialist pricing context privacy checks\n";
