<?php
declare(strict_types=1);

require_once __DIR__.'/vp3-ownership-policy.php';

/**
 * Read the exact site authorized by the bearer. A changed registration must
 * never acquire a preceding workspace's rehearsal, even if the UUID survived.
 * Caller supplies the authenticated site row, never client fields.
 */
function music_edition_context_v1(PDO $pdo, array $site, bool $lock=false): array
{
    $now=music_provider_v1_now();
    $current=music_provider_v1_authorize_site($pdo,$site['site_id'],$now,$lock);
    foreach (['workspace_id','origin','environment','revision','token_hash'] as $key) {
        if (!isset($site[$key]) || !hash_equals((string)$current[$key],(string)$site[$key])) {
            music_provider_v1_error('connection_inactive',403,'The site changed. Refresh its connection.');
        }
    }
    $grant=music_provider_publish_state($pdo,$current,$now,$lock)['grant'];
    $production=$current['environment']==='production';
    $verified=(int)($current['verified_ms']??0)>0;
    // This is a private status report only. It never becomes a seller grant.
    $policy=\VP3\Ownership\Policy::availability()+[
        'draft_enabled'=>$production,
        'domain_verified'=>$verified,
        'publishing_enabled'=>$grant!==null,
        'rehearsal_enabled'=>$production && $verified && $grant!==null && music_connect_ready($pdo),
    ];
    return ['site'=>$current,'grant'=>$grant,'policy'=>$policy];
}

function music_edition_policy_v1(PDO $pdo, array $site): array
{
    return music_edition_context_v1($pdo,$site)['policy'];
}
