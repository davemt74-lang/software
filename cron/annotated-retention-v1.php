<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require_once dirname(__DIR__).'/includes/annotated-retention-v1.php';
$usage = "php cron/annotated-retention-v1.php [--dry-run|--apply] [--batch=1..200] [--recent-searches-user=ID]\n"
    ."Dry run is the default. Each category checks at most one batch of eligible rows.\n"
    ."Recent search history requires an explicit account. Saved searches are never included.\n";
if (array_slice($argv,1) === ['--help']) {
    fwrite(STDOUT, $usage);
    exit;
}
$mode = null;
$batch = null;
$recentUser = null;
foreach (array_slice($argv,1) as $option) {
    if ($mode === null && in_array($option,['--dry-run','--apply'],true)) {
        $mode = $option;
    } elseif ($batch === null && preg_match('/^--batch=([1-9][0-9]{0,2})$/D',$option,$m)
        && (int)$m[1] <= vp3_annotated_retention_policy_v1()['batch_max']) {
        $batch = (int)$m[1];
    } elseif ($recentUser === null && preg_match('/^--recent-searches-user=([1-9][0-9]{0,9})$/D',$option,$m)
        && (int)$m[1] <= 4294967295) {
        $recentUser = (int)$m[1];
    } else {
        fwrite(STDERR, $usage);
        exit(2);
    }
}
try {
    // Avoid general bootstrap, which may perform unrelated request maintenance.
    $root = dirname(__DIR__);
    if (!is_file($root.'/config.php')) throw new RuntimeException();
    define('STONEFELLOW_ROOT', $root);
    $config = require $root.'/config.php';
    $dsn = trim((string)($config['db']['dsn'] ?? ''));
    if (str_starts_with($dsn, 'sqlite:') && !is_file(substr($dsn, 7))) throw new RuntimeException();
    require_once $root.'/includes/db.php';
    $pdo = db();
    if (!$pdo) throw new RuntimeException();
    $result = vp3_annotated_retention_v1($pdo, $mode === '--apply', $batch ?? 50, $recentUser);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL);
    exit($result['ok'] ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, "Retention unavailable. Check the database connection and upgrade status.\n");
    exit(1);
}
