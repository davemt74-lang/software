<?php
declare(strict_types=1);

/**
 * Project a member's existing site grants and pairings into a single read-only list.
 * No discovery, exchange or external HTTP request occurs while viewing this list.
 */
function vp3_connected_site_directory_v1(PDO $pdo, array $user): array
{
    $owner = (int)$user['id'];
    $apps = vp3_connected_site_registered_apps_v100();
    $annotated = trim((string)($apps['annotated']['base_url'] ?? ''));
    if (!filter_var($annotated, FILTER_VALIDATE_URL) || parse_url($annotated, PHP_URL_SCHEME) !== 'https'
        || parse_url($annotated, PHP_URL_USER) !== null || parse_url($annotated, PHP_URL_PASS) !== null
        || parse_url($annotated, PHP_URL_QUERY) !== null || parse_url($annotated, PHP_URL_FRAGMENT) !== null) {
        $annotated = '';
    }
    $sites = [
        'stoneward' => [
            'name'=>'Stoneward', 'type'=>'Artist site', 'pairing'=>true,
            'description'=>'Connect a Stonefellow artist site to bring its listening history into Agent Chat.',
        ],
        'foodmonster' => [
            'name'=>'Gelato (FoodMonster)', 'type'=>'Restaurant', 'pairing'=>true,
            'description'=>'Pair a FoodMonster site to share the menu, recipes or reports you choose with Agent Chat.',
        ],
        'fitness' => [
            'name'=>'VP3 Fitness', 'type'=>'Fitness', 'url'=>url('/connections.php?app=fitness#connections-app-fitness'),
            'description'=>'Manage your Fitness Specialist in Connections. Sharing workout reports is optional.',
        ],
        'annotated' => [
            'name'=>'Annotated', 'type'=>'Research', 'url'=>$annotated,
            'description'=>'Start in Annotated and choose which VP3 transcripts and summaries to import after authorization.',
        ],
    ];
    foreach (vp3_connected_sites_for_user_v100($pdo, $owner) as $grant) {
        $key = (string)$grant['app_key'];
        // Never confuse a grant identifier with a native pairing identifier.
        if (!in_array($key, ['fitness', 'annotated'], true)) {
            $key = 'grant-'.(int)$grant['id'];
            $sites[$key] = ['name'=>(string)$grant['app_label'], 'type'=>'Other application',
                'description'=>'Review the permissions granted to this site.', 'url'=>''];
        }
        $sites[$key]['records'][] = $grant;
    }

    $chat = has_permission('chat.access', $user)
        && (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1() === null);
    foreach ($sites as $key => &$site) {
        $site += ['records'=>[], 'pairing'=>false, 'url'=>'', 'note'=>''];
        if ($site['pairing']) {
            if (!$chat) {
                $site['note'] = 'Open Agent Chat with your own account to view and manage pairings.';
            } else {
                try {
                    // Use the same owner-scoped projections as api/connected-gelato-v1.php.
                    if ($key === 'stoneward') {
                        require_once __DIR__.'/connected-stoneward-v1.php';
                        $ready = vp3_stoneward_schema_ready_v1($pdo);
                        if ($ready) $site['records'] = vp3_stoneward_connections_v1($pdo, $owner, true);
                    } else {
                        require_once __DIR__.'/connected-gelato-v1.php';
                        $ready = vp3_gelato_schema_ready_v1($pdo);
                        if ($ready) $site['records'] = vp3_gelato_connections_v1($pdo, $owner, true);
                    }
                    if ($ready) {
                        $site['url'] = url('/chat.php?connected_provider='.$key);
                    } else {
                        $site['note'] = 'An administrator needs to run the VP3 database upgrade to enable pairing.';
                    }
                } catch (Throwable $e) {
                    $site['note'] = 'Could not load these pairings. Try again in Agent Chat.';
                    $site['url'] = url('/chat.php?connected_provider='.$key);
                }
            }
        } elseif (in_array($key, ['fitness', 'annotated'], true)) {
            if (strlen((string)($apps[$key]['client_secret'] ?? '')) < 32 || empty($apps[$key]['redirect_uri'])) {
                $site['note'] = 'The administrator needs to configure this connection before a new account can link.';
            } elseif ($site['url'] === '') {
                $site['note'] = 'Open the app directly to start a connection.';
            }
        }
        $count = count(array_filter($site['records'], static fn($record) => $record['status'] === 'active'));
        $site['count'] = $count;
        $site['status'] = $count ? ($count === 1 ? 'Connected' : $count.' connected') :
            ($site['records'] ? 'Revoked' : ($site['note'] === '' ? 'Not connected' : 'Unavailable'));
        $site['action'] = $site['pairing'] ? ($count ? 'Manage in Chat' : 'Pair in Chat') : 'Open '.$site['name'];
        if ($key==='fitness') {
            $site['action']='Manage Fitness Specialist';
            if (!$count && in_array('pending',array_column($site['records'],'status'),true)) $site['status']='Pending';
        }
    }
    unset($site);
    return $sites;
}
