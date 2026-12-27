<?php
declare(strict_types=1);

if(!defined('MUSIC_PROVIDER_MANAGEMENT_TEST_LIBRARY_ONLY'))define('MUSIC_PROVIDER_MANAGEMENT_TEST_LIBRARY_ONLY',true);
require_once __DIR__.'/music-provider-management-v1.php';

function music_provider_publish_grant_test_run(): void
{
    $pdo=db();$clock=1800000000000;
    music_listening_test_seed();music_song_metadata_v1_install($pdo);music_provider_v1_install($pdo);
    $check='music_provider_management_test_equal';$reject='music_provider_management_test_rejects';$owner='music_provider_management_test_owner';
    $verify=static fn(array $site)=>music_provider_management_test_owner(['action'=>'site.verify','site_id'=>$site['site_id'],
        'expected_revision'=>$site['revision'],'request_id'=>music_song_metadata_v1_uuid()],11,['verify_request'=>static fn()=>$site['verification']['response']])['site'];
    $change=static fn(array $site,int $revision,bool $enabled=true)=>['action'=>'publishing.update','site_id'=>$site['site_id'],
        'request_id'=>music_song_metadata_v1_uuid(),'expected_revision'=>$site['revision'],'expected_publishing_revision'=>$revision,'enabled'=>$enabled];
    $create=music_provider_management_test_create();
    $pending=$owner($create)['site'];
    $reject(static fn()=>$owner($change($pending,0)),403,'Pending site received publishing access');
    $verified=$verify($pending);
    $read=['action'=>'publishing.status','site_id'=>$verified['site_id']];
    $auth=music_provider_v1_authenticate($pdo,$create['credential'],$clock);
    $enable=$change($verified,0);
    $pdo->exec('DROP TABLE music_provider_publish_grants_v1');
    $pdo->exec('DROP TABLE music_provider_publications_v1');
    $check(music_provider_v1_schema_ready($pdo),true,'Publishing schema became a streaming dependency');
    $check(count(music_provider_management_test_backend($auth,['action'=>'catalog.read'])['items']),2,'Legacy import stopped working');
    $reject(static fn()=>music_provider_publish_grant($pdo,$auth),503,'Publishing before upgrading','schema_unavailable');
    $reject(static fn()=>$owner($enable),503,'Owner action installed missing tables','schema_unavailable');
    music_provider_v1_install($pdo);
    $check(music_provider_publish_grant($pdo,$auth),null,'An existing credential gained publishing on upgrade');
    $check($owner($read)['publishing']['enabled'],false,'Unexpected default publishing setting');
    $reject(static fn()=>music_provider_management_test_backend($auth,$enable),403,'Backend credential changed its own privileges');
    $reject(static fn()=>$owner($enable,13),403,'Producer changed publishing');
    $reject(static fn()=>$owner($enable,14),403,'Another workspace changed publishing');
    $reject(static fn()=>$owner(array_replace($enable,['enabled'=>'false'])),422,'Non-boolean accepted');
    $saved=$owner($enable,12);
    $check($saved,['ok'=>true,'publishing'=>['site_id'=>$verified['site_id'],'site_revision'=>2,'revision'=>1,
        'available'=>true,'configured'=>true,'enabled'=>true]],'Unexpected manager response or private grant leak');
    $check($owner($enable,12),$saved,'Exact retry changed authorization');
    $reject(static fn()=>$owner(array_replace($enable,['enabled'=>false]),12),409,'Reused request ID changed authorization');
    $reject(static fn()=>$owner($change($verified,0,false)),409,'Stale settings revoked a newer grant');
    $grant=music_provider_publish_grant($pdo,$auth);
    $check((int)$grant['user']['id'],12,'Published using the wrong approving manager');
    music_provider_v1_uuid($grant['grant_id']);
    $check(music_provider_v1_selection($pdo,$verified['site_id']),[],'Publishing implicitly selected songs');
    $check(music_provider_publish_grant($pdo,array_replace($auth,['_authorized_at_ms'=>$clock+MUSIC_PROVIDER_V1_CREDENTIAL_TTL_MS])),null,'Expired site retained access');
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=12');
    $check(music_provider_publish_grant($pdo,$auth),null,'Inactive approving manager retained access');
    $pdo->exec('UPDATE users SET is_active=1 WHERE id=12');
    $pdo->exec('DELETE FROM artist_team_members WHERE member_user_id=12');
    $check(music_provider_publish_grant($pdo,$auth),null,'Removed approving manager retained access');
    $check($owner($read)['publishing']['enabled'],false,'Suspended permission reported on');
    $owner($change($verified,1,false));
    $pdo->exec("INSERT INTO artist_team_members VALUES(11,12,'manager')");
    $check($owner($enable,12)['publishing']['enabled'],false,'Retry reported a revoked permission as enabled');
    $check(music_provider_publish_grant($pdo,$auth),null,'Retry restored a revoked permission');
    $pdo->beginTransaction();
    $owner($change($verified,2));
    $check(music_provider_publish_grant($pdo,$auth,true)['grant_id']!==$grant['grant_id'],true,'Renewal reused previous grant ID');
    $pdo->rollBack();
    $check(music_provider_publish_grant($pdo,$auth),null,'Caller rollback did not restore disabled grant');
    $owner($change($verified,2));
    $rotate=['action'=>'site.rotate','site_id'=>$verified['site_id'],'expected_revision'=>2,
        'request_id'=>music_song_metadata_v1_uuid(),'credential'=>'vmp1_'.bin2hex(random_bytes(32))];
    $fresh=$verify($owner($rotate)['site']);
    $check(music_provider_publish_grant($pdo,$auth),null,'Old credential bypassed rotation');
    $newAuth=music_provider_v1_authenticate($pdo,$rotate['credential'],$clock);
    $check(music_provider_publish_grant($pdo,$newAuth),null,'Reverified credential inherited previous approval');
    $reject(static fn()=>$owner($change($verified,0)),409,'Approval from old connection succeeded');
    $owner($change($fresh,0));
    $check(music_provider_publish_grant($pdo,$newAuth)!==null,true,'New explicit approval failed');
    $check(music_provider_publish_grant($pdo,$auth),null,'Old credential used new grant');
    $staging=$verify($owner(music_provider_management_test_create(['origin'=>'https://stage.example.test','environment'=>'staging']))['site']);
    $reject(static fn()=>$owner($change($staging,0)),403,'Staging site received publishing access');
    $owner(['action'=>'site.revoke','site_id'=>$fresh['site_id'],'expected_revision'=>4,'request_id'=>music_song_metadata_v1_uuid()]);
    $check(music_provider_publish_grant($pdo,$newAuth),null,'Revoked connection retained publishing access');
}

if(!defined('MUSIC_PROVIDER_PUBLISH_GRANT_TEST_LIBRARY_ONLY')){
    try{music_provider_publish_grant_test_run();echo "MUSIC_PROVIDER_PUBLISH_GRANT_V1=PASS legacy upgrade, site-bound consent, manager authority, retries, rollback, renewal, expiry, revocation and staging\n";}
    finally{music_listening_test_clean_files(STONEFELLOW_ROOT);}
}
