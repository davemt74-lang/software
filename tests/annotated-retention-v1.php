<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/includes/annotated-limits-v1.php';
require_once dirname(__DIR__).'/includes/annotated-retention-v1.php';

function check_retention_v1(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
}

// Emulate a search refreshed after candidate selection and before removal.
final class RetentionFixtureV1 extends PDO
{
    public bool $refresh = false;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if ($this->refresh && str_starts_with($query, 'DELETE FROM search_recent_queries_v2090 ')) {
            $this->refresh = false;
            $this->exec("UPDATE search_recent_queries_v2090 SET last_used_at='2099-01-01 00:00:00' WHERE id=4");
        }
        return parent::prepare($query, $options);
    }
}

$dsn = getenv('VP3_LIMITS_MARIADB_DSN');
$mysql = (bool)$dsn;
$pdo = new RetentionFixtureV1($dsn ?: 'sqlite::memory:', getenv('VP3_LIMITS_DB_USER') ?: 'root', getenv('VP3_LIMITS_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
]);
if ($mysql) {
    $database = 'vp3_limits_test_'.bin2hex(random_bytes(8));
    $pdo->exec("CREATE DATABASE `{$database}`");
    $pdo->exec("USE `{$database}`");
    $pdo->exec("SET time_zone='-07:00'");
} else {
    $pdo->exec('PRAGMA foreign_keys = ON');
}

try {
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY)');
    $pdo->exec('INSERT INTO users VALUES(1),(2)');
    vp3_annotated_limits_install_v1($pdo);
    $pdo->exec('CREATE TABLE extension_devices_v2000(id INTEGER PRIMARY KEY,credential_hash VARCHAR(64))');
    $pdo->exec("INSERT INTO extension_devices_v2000 VALUES(1,'private-token')");
    $pdo->exec('CREATE TABLE extension_sessions_v2000(id INTEGER PRIMARY KEY,device_id INTEGER,expires_at DATETIME,last_used_at DATETIME,
        FOREIGN KEY(device_id) REFERENCES extension_devices_v2000(id) ON DELETE CASCADE)');
    $pdo->exec('CREATE INDEX idx_extension_session_expiry ON extension_sessions_v2000(expires_at)');
    $pdo->exec('CREATE TABLE extension_connection_requests_v2000(id INTEGER PRIMARY KEY,request_status VARCHAR(20),expires_at DATETIME,
        device_id INTEGER,approved_at DATETIME,credential_delivered_at DATETIME)');
    $pdo->exec('CREATE INDEX idx_extension_connection_expiry ON extension_connection_requests_v2000(request_status,expires_at)');
    $pdo->exec('CREATE TABLE search_recent_queries_v2090(id INTEGER PRIMARY KEY,user_id INTEGER,last_used_at DATETIME,query_text VARCHAR(80))');
    $pdo->exec('CREATE INDEX idx_search_recent_user ON search_recent_queries_v2090(user_id,last_used_at,id)');
    $pdo->exec('CREATE TABLE search_saved_queries_v2090(id INTEGER PRIMARY KEY,query_text VARCHAR(80))');
    $pdo->exec("INSERT INTO search_saved_queries_v2090 VALUES(1,'private-query')");
    $past = '2001-01-01 00:00:00';
    $future = '2099-01-01 00:00:00';
    $sixDays = gmdate('Y-m-d H:i:s',time()-6*86400);
    $activeSearch = gmdate('Y-m-d H:i:s',time()-179*86400);
    $pdo->exec("INSERT INTO extension_sessions_v2000 VALUES (1,1,'$past',NULL),(2,1,'$past',NULL),
        (3,1,'$sixDays',NULL),(4,1,'$future',NULL),(5,1,'$past','$sixDays')");
    $pdo->exec("INSERT INTO extension_connection_requests_v2000 VALUES (1,'pending','$past',NULL,NULL,NULL),
        (2,'expired','$past',NULL,NULL,NULL),(3,'denied','$past',NULL,NULL,NULL),(4,'approved','$past',NULL,NULL,NULL),
        (5,'expired','$past',1,NULL,NULL),(6,'expired','$past',NULL,'$past',NULL),(7,'pending','$past',NULL,NULL,'$past'),
        (8,'pending','$sixDays',NULL,NULL,NULL),(9,'pending','$future',NULL,NULL,NULL)");
    $pdo->exec("INSERT INTO search_recent_queries_v2090 VALUES (1,1,'$past','private-query'),(2,2,'$past','private-query'),
        (3,1,'$activeSearch','private-query')");
    vp3_annotated_limit_retry_v1($pdo, 1, 'live_read', time()-49*3600);
    vp3_annotated_limit_retry_v1($pdo, 2, 'live_read', time()-47*3600);
    vp3_annotated_limit_retry_v1($pdo, 0, 'search_read', time()-49*3600);

    $dry = vp3_annotated_retention_v1($pdo);
    check_retention_v1($dry['ok'] && $dry['mode']==='dry-run', 'Default is a successful dry run');
    check_retention_v1(array_sum(array_column($dry['categories'],'deleted'))===0, 'Dry run cannot delete');
    check_retention_v1(!str_contains(json_encode($dry), 'private-'), 'No content or credentials in summary');
    $first = vp3_annotated_retention_v1($pdo, true, 1);
    foreach (['usage','sessions','connections'] as $category) {
        check_retention_v1($first['categories'][$category]['deleted']===1 && $first['categories'][$category]['more'], 'Batch bound '.$category);
    }
    check_retention_v1((int)$pdo->query('SELECT COUNT(*) FROM search_recent_queries_v2090')->fetchColumn()===3, 'Search cleanup requires explicit account');
    $next = vp3_annotated_retention_v1($pdo, true, 50, 1);
    check_retention_v1($next['ok'] && $next['categories']['recent_searches']['deleted']===1, 'One opted-in account');
    $ids = static fn(string $table):array=>array_map('intval',$pdo->query("SELECT id FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    check_retention_v1($ids('search_recent_queries_v2090')===[2,3] && $ids('search_saved_queries_v2090')===[1], 'Other account, recent activity and saved searches preserved');
    check_retention_v1($ids('extension_connection_requests_v2000')===[4,5,6,7,8,9], 'Approval, delivery, device linkage and fresh requests preserved');
    check_retention_v1($ids('extension_sessions_v2000')===[3,4,5] && $ids('extension_devices_v2000')===[1], 'Active credentials and recently used sessions preserved');
    check_retention_v1((int)$pdo->query('SELECT user_id FROM annotated_limits_v1')->fetchColumn()===2, 'Active counter preserved');
    $again = vp3_annotated_retention_v1($pdo, true, 50, 1);
    check_retention_v1($again['ok'] && array_sum(array_column($again['categories'],'deleted'))===0, 'Replay is safe');

    $pdo->exec("INSERT INTO search_recent_queries_v2090 VALUES (4,1,'$past','private-query')");
    $pdo->refresh = true;
    $race = vp3_annotated_retention_v1($pdo, true, 50, 1)['categories']['recent_searches'];
    check_retention_v1($race['selected']===1 && $race['deleted']===0 && $ids('search_recent_queries_v2090')===[2,3,4], 'A new use between selection and deletion preserves the row');

    $pdo->exec('CREATE TABLE dependent(id INTEGER PRIMARY KEY,session_id INTEGER,FOREIGN KEY(session_id) REFERENCES extension_sessions_v2000(id) ON DELETE CASCADE)');
    $pdo->exec("INSERT INTO extension_sessions_v2000 VALUES(6,1,'$past',NULL)");
    $pdo->exec('INSERT INTO dependent VALUES(1,6)');
    $pdo->exec('DROP INDEX idx_extension_connection_expiry'.($mysql?' ON extension_connection_requests_v2000':''));
    $unsafe = vp3_annotated_retention_v1($pdo, true);
    check_retention_v1(!$unsafe['ok'] && $unsafe['categories']['sessions']['status']==='skipped_dependencies' && $ids('dependent')===[1], 'No cascade through an unknown relationship');
    check_retention_v1($unsafe['categories']['connections']['status']==='unavailable', 'Skip a missing expiry index');
    foreach ([0,201] as $batch) {
        try {
            vp3_annotated_retention_v1($pdo, true, $batch);
            throw new RuntimeException('Invalid batch allowed');
        } catch (InvalidArgumentException) {}
    }
    echo 'Annotated retention safeguards passed on '.($mysql?'MariaDB':'SQLite').PHP_EOL;
} finally {
    if ($mysql) $pdo->exec("DROP DATABASE `{$database}`");
}
