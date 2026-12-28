<?php
declare(strict_types=1);

require_once __DIR__.'/annotated-onboarding-v1.php';
require_once __DIR__.'/annotated-limits-v1.php';
require_once __DIR__.'/annotated-retention-v1.php';
require_once __DIR__.'/client-release-intelligence-v100.php';
require_once __DIR__.'/client-release-rollouts-v110.php';

/** Mirror the download controller's version selection without publishing a release or contacting devices. */
function vp3_annotated_versions_v1(PDO $pdo): array
{
    $raw = @file_get_contents(dirname(__DIR__).'/browser-companion/manifest.json');
    $manifest = is_string($raw) ? json_decode($raw, true) : [];
    $bundled = $manifest['version'] ?? '';
    if (!is_string($bundled) || !chrome_extension_release_version_valid($bundled)) $bundled = '';
    $result = ['bundled'=>$bundled, 'channel'=>'unavailable', 'offered'=>'', 'package'=>'Unavailable'];
    try {
        $controlled = client_release_rollouts_schema_ready_v110($pdo);
        $release = $controlled
            ? client_release_public_release_v110($pdo, 'browser_companion', 'stable')
            : chrome_extension_latest_release('stable');
        if ($release) {
            $version = (string)($release['version'] ?? '');
            if (chrome_extension_release_version_valid($version)) {
                $result['offered'] = $version;
                $result['channel'] = 'managed';
                // The download controller's directory helper can create files. This probe is read-only.
                $base = realpath(dirname(__DIR__).'/private/chrome-extension-releases');
                $file = (string)($release['package_path'] ?? '');
                $real = $file === '' ? false : realpath($file);
                if ($base && $real && str_starts_with($real, $base.DIRECTORY_SEPARATOR)
                    && is_file($real) && is_readable($real) && @filesize($real) > 0) {
                    $result['package'] = 'Managed package present';
                }
            }
        } elseif ($controlled && !client_release_public_fallback_allowed_v110($pdo, 'browser_companion')) {
            $result['channel'] = 'paused or withdrawn';
        } elseif ($bundled !== '') {
            $result['channel'] = 'bundled';
            $result['offered'] = $bundled;
            $result['package'] = !class_exists('ZipArchive') ? 'PHP ZIP support missing'
                : (is_readable(dirname(__DIR__).'/browser-companion/annotated-onboarding-v1.js')
                    ? 'Bundled setup script present' : 'Bundled setup script missing');
        }
    } catch (Throwable) {
        // An inaccessible release catalogue is different from an empty catalogue.
    }
    return $result;
}

/** Read-only admin diagnostics. Return aggregate buckets, never device labels, user IDs, or query text. */
function vp3_annotated_health_v1(PDO $pdo, array $rows): array
{
    $checks = [
        'Onboarding'=>vp3_annotated_onboarding_ready_v1($pdo),
        'Usage controls'=>vp3_annotated_limits_ready_v1($pdo),
    ];
    foreach (['Device login'=>'vp3_extension_device_token_schema_ready_v2100',
              'Research and inbox'=>'vp3_research_schema_ready_v2060', 'Live rooms and search'=>'vp3_search_schema_ready_v2090',
              'Email capture'=>'gmail_email_capture_ready_v1'] as $label=>$check) {
        try {
            $checks[$label] = $check($pdo);
        } catch (Throwable) {
            $checks[$label] = false;
        }
    }
    try {
        $checks['Page capture'] = $pdo->query('SELECT owner_user_id, state, created_epoch FROM browser_page_captures_v1 WHERE 1=0') !== false;
    } catch (PDOException) {
        $checks['Page capture'] = false;
    }
    $versions = vp3_annotated_versions_v1($pdo);
    $devices = null;
    try {
        $q = $pdo->query("SELECT extension_version, COUNT(*) AS total FROM extension_devices_v2000
            WHERE device_status='active' AND revoked_at IS NULL GROUP BY extension_version");
        $counts = ['current'=>0, 'update_available'=>0, 'ahead'=>0, 'unknown'=>0];
        if ($q) {
            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                $version = (string)$row['extension_version'];
                $state = client_release_version_state_v100($version, $versions['offered']);
                $counts[isset($counts[$state]) ? $state : 'unknown'] += (int)$row['total'];
            }
            $devices = $counts;
        }
    } catch (PDOException) {
        // Do not report a read failure as zero installations.
    }
    $observed = $limited = $failed = 0;
    foreach ($rows as $row) {
        if (!Vp3CloudProcessV1::isAnnotationRoute($row['route'])) continue;
        if ($row['route'] === 'api/browser-trust-v2080.php' &&
            !in_array($row['action'] ?? '', ['observe_source','claim_create','report_create'], true)) continue;
        ++$observed;
        if ($row['status'] === 429) ++$limited;
        if ($row['status'] >= 500) ++$failed;
    }
    return compact('checks','versions','devices','observed','limited','failed') +
        ['retention'=>vp3_annotated_retention_policy_v1()];
}
