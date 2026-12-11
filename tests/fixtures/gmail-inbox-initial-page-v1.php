<?php
declare(strict_types=1);

// Render the shipped Connections page with an isolated account and review view.
// The browser fixture supplies the separate review API responses.
function db(): PDO { return $GLOBALS['fixtureDb']; }
function current_user(): array { return ['id'=>1,'display_name'=>'Fixture owner']; }
function require_permission(string $permission): void {}
function has_permission(string $permission, array $user): bool { return $user['id'] === 1 && ($permission !== 'chat.access' || empty($GLOBALS['fixtureReview']['chat_denied'])); }
function vp3_participant_scope_v1(): ?array { return empty($GLOBALS['fixtureReview']['participant_scope']) ? null : ['participant_id'=>2]; }
function system_agent_name(): string { return 'Longfellow'; }
function e(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function url(string $path): string { return $path; }
function csrf_token(): string { return 'fixture'; }
function csrf_field(): string { return '<input type="hidden" name="csrf_token" value="fixture">'; }
function verify_csrf(): bool { return ($_POST['csrf_token'] ?? '') === csrf_token(); }
function redirect(string $path): never { echo $path; exit; }

function agent_connections_summary_v1(int $owner, string $provider): array
{
    return ['schema_ready'=>true,'provider_ready'=>true,'connection'=>[
        'id'=>9,'status'=>'connected','account_email'=>'owner@example.test',
        'revision'=>hash('sha256', str_repeat('a',64)),
        'permissions'=>['read'=>true,'send'=>true,'followups'=>false],
    ]];
}

function agent_connection_gmail_inbox_storage_ready_v1(PDO $pdo): bool { return true; }
function agent_email_running_report_ready_v1(PDO $pdo): bool { return true; }
function agent_connection_gmail_inbox_authority_v1(array $user, array $connection): bool { return true; }
function agent_connection_gmail_autosend_settings_v1(PDO $pdo, array $user, int $connection): array
{
    return ['ready'=>true,'available'=>true,'enabled'=>false,'addresses'=>[],'revision'=>''];
}
function agent_connection_gmail_inbox_policy_v1(PDO $pdo, int $owner): array
{
    return ['connection_id'=>9,'authorization_key'=>str_repeat('a',64),'revision'=>str_repeat('b',32),
        'enabled'=>true,'rules'=>[],'last_status'=>'waiting',
        'last_review_json'=>isset($GLOBALS['fixtureReview']['chat_result']['latest'])?'{}':''];
}

function agent_connection_gmail_inbox_bound_scope_v1(PDO $pdo,array $user): array
{
    return ['state'=>'ready','generation'=>'fixture','provider_ready'=>true,
        'policy'=>agent_connection_gmail_inbox_policy_v1($pdo,$user['id'])];
}
function agent_connection_gmail_inbox_batches_ready_v1(PDO $pdo): bool { return true; }
function agent_connection_gmail_inbox_manual_ref_v1(array $policy): string { return str_repeat('c',64); }
function agent_connection_gmail_inbox_latest_post_url_v1(PDO $pdo,array $scope): ?string
{
    return $GLOBALS['fixtureReview']['latest_post_url'] ?? null;
}

function agent_connection_gmail_inbox_background_view_v1(PDO $pdo, array $scope, bool $includeResults = true): ?array
{
    if ($includeResults) throw new RuntimeException('Connections only needs check status here.');
    return $GLOBALS['fixtureReview']['inbox_background'] ?? null;
}

function agent_connection_gmail_catchup_failure_text_v1(array $sync): ?string
{
    return empty($sync['retry_at']) ? null : 'Catch-up paused while listing the historical inbox page (HTTP 204).';
}

function agent_connection_gmail_inbox_sync_view_v1(PDO $pdo, array $policy): ?array
{
    return $GLOBALS['fixtureReview']['inbox_sync'] ?? null;
}

function agent_connection_gmail_inbox_latest_view_v1(PDO $pdo, array $user, string $revision): ?array
{
    if ($revision !== str_repeat('b',32)) throw new RuntimeException('Latest review requires the rendered grant.');
    $latest = $GLOBALS['fixtureReview']['chat_result']['latest'] ?? null;
    if ($latest !== null) $latest['at'] = rtrim(str_replace('T',' ',$latest['at']),'Z');
    return $latest;
}

function agent_connection_gmail_inbox_initial_view_v1(PDO $pdo, array $user, bool $includeReport = false, ?string $expectedRevision = null): array
{
    if ($includeReport && $expectedRevision !== str_repeat('b',32)) {
        throw new RuntimeException('Connections must bind the report view to the rendered Inbox review settings.');
    }
    $review = $GLOBALS['fixtureReview'];
    unset($review['chat_result']);
    if (!$includeReport) unset($review['report'], $review['start_token']);
    return $review;
}

function agent_connection_youtube_ready_v1(): bool { return !empty($GLOBALS['fixtureReview']['youtube_enabled']); }
function agent_connection_youtube_consent_ready_v1(PDO $pdo): bool { return agent_connection_youtube_ready_v1(); }
function agent_connection_youtube_consent_v1(PDO $pdo, int $owner): bool { return agent_connection_youtube_ready_v1(); }
function vp3_youtube_playback_ready_v1(PDO $pdo): bool { return agent_connection_youtube_ready_v1(); }
function vp3_youtube_capture_key_v1(PDO $pdo, int $owner): string { return 'fixture'; }
function vp3_youtube_watch_ready_v1(PDO $pdo): bool { return true; }
function vp3_youtube_picks_ready_v1(PDO $pdo): bool { return agent_connection_youtube_ready_v1(); }
function vp3_youtube_picks_settings_v1(PDO $pdo, int $owner): array { return ['taste'=>'', 'proactive'=>false]; }
function vp3_youtube_artist_research_enabled_v1(PDO $pdo, int $owner): bool { return false; }
function vp3_youtube_research_enabled_v1(PDO $pdo, int $owner, string $kind): bool { return false; }
function vp3_youtube_watch_research_enabled_v1(PDO $pdo, int $owner): bool { return false; }
function agent_connection_health_member_v1(PDO $pdo, int $owner, int $connection): ?array
{
    return $GLOBALS['fixtureReview']['gmail_health'] ?? null;
}
function agent_connection_health_platform_v1(PDO $pdo, string $provider): ?array { return null; }

$settingsDb = getenv('VP3_CONNECTION_SETTINGS_FIXTURE_DB') ?: ':memory:';
$GLOBALS['fixtureDb'] = new PDO('sqlite:'.$settingsDb);
$GLOBALS['fixtureDb']->exec('CREATE TABLE IF NOT EXISTS settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, is_active INTEGER NOT NULL);
    INSERT OR IGNORE INTO users VALUES (1, 1)');
$GLOBALS['fixtureReview'] = json_decode($argv[2], true, 16, JSON_THROW_ON_ERROR);
parse_str($argv[1] ?? '', $_GET);
if (isset($argv[3])) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    parse_str($argv[3], $_POST);
}
$root = dirname(__DIR__,2);
if (($argv[1]??'') === '--chat-review-runtime') {
    // Keep the PHP-rendered Chat configuration in the browser test too.
    $chat = file_get_contents($root.'/chat.php');
    $start = strpos($chat, '$initiativeWorkbenchRuntime .= \'<script>window.VP3_GMAIL_INBOX_INITIAL_V1=');
    $end = $start === false ? false : strpos($chat, "\n}",$start);
    if ($start === false || $end === false) throw new RuntimeException('The Gmail Chat runtime is missing.');
    $initiativeWorkbenchRuntime = '';
    $user = current_user();
    $activeUserAgent = ['id'=>7];
    eval(str_replace('__DIR__',var_export($root,true),substr($chat,$start,$end-$start)));
    echo $initiativeWorkbenchRuntime;
    return;
}
require_once $root.'/includes/agent-initiative-native-music-v1.php';
require_once $root.'/includes/agent-media-entertainment-v1.php';
require_once $root.'/includes/agent-casual-checkin-settings-v1.php';
require_once $root.'/includes/agent-transcript-research-policy-v1.php';
require_once $root.'/includes/agent-connection-settings-view-v1.php';
$source = file_get_contents($root.'/connections.php');
$source = preg_replace('/^declare\(strict_types=1\);\R|^require(?:_once)? __DIR__ \. \'\/includes\/[^\']+\';\R/m', '', $source);
$source = str_replace(
    ["require __DIR__ . '/includes/main-sidebar.php';", "require __DIR__ . '/includes/member-header.php';", '__DIR__'],
    ["echo '<aside class=\"chat-sidebar\">VP3</aside>';", "echo '<header class=\"chat-topbar\">Connections</header>';", var_export($root, true)],
    $source
);
eval('?>'.$source);
