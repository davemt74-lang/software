<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit;
define('MUSIC_PROVIDER_PUBLISH_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-provider-publish-v1.php';

$server=null;
try {
    $fx=provider_publish_test_fixture();
    $pdo=db();
    $fx['base_url']=provider_publish_test_server($server);
    $id=$fx['site']['site_id'];
    $status=['action'=>'connect.status','origin'=>$fx['site']['origin'],'installation_id'=>$fx['installation_id']];
    $preflight=static fn(): array=>provider_publish_test_post($fx,$status)['edition_policy'];
    $expected=['item_type'=>'vp3_edition','issuer'=>'vp3','sales_enabled'=>false,'manufacturing_enabled'=>false,
        'issuance_enabled'=>false,'requires'=>['verified_site','seller','edition','operation'],
        'draft_enabled'=>true,'domain_verified'=>true,'publishing_enabled'=>true,'rehearsal_enabled'=>true];
    $snapshot=static fn(): array=>$pdo->query('SELECT * FROM music_provider_units_v1 ORDER BY unit_id')->fetchAll(PDO::FETCH_ASSOC);
    $before=$snapshot();
    provider_playback_test_equal($preflight(),$expected,'Private role snapshot');
    provider_publish_test_post($fx,$status,null,401,'missing_authorization',false,'');
    provider_publish_test_post($fx,$status,null,403,'invalid_request',false,null,true);
    foreach (['site_id'=>music_song_metadata_v1_uuid(),'installation_id'=>music_song_metadata_v1_uuid(),
              'origin'=>'https://wrong.example.test'] as $key=>$other) {
        provider_publish_test_post($fx,[$key=>$other]+$status,null,403,'connection_inactive');
    }
    foreach (['seller_approved','sales_enabled','role','workspace_id','edition_policy'] as $key) {
        provider_publish_test_post($fx,[$key=>true]+$status,null,422,'invalid_request');
    }
    $pilot=['action'=>'edition.pilot','site_id'=>$id,'request_id'=>music_song_metadata_v1_uuid(),'edition'=>hash('sha256','rehearsal')];
    provider_publish_test_post($fx,['item_type'=>'vp3_edition']+$pilot,null,422,'invalid_request',true);
    provider_publish_test_post($fx,['action'=>'edition.issue']+$pilot,null,422,'unsupported_action',true);
    $site=music_provider_v1_authenticate($pdo,$fx['credential'],music_provider_v1_now());
    foreach (['workspace_id'=>2,'revision'=>0,'origin'=>'https://other.example.test','environment'=>'sandbox','token_hash'=>''] as $key=>$other) {
        provider_playback_test_reject(fn()=>music_edition_pilot($pdo,[$key=>$other]+$site,$pilot),403,'Changed '.$key,'connection_inactive');
    }
    provider_playback_test_reject(fn()=>music_edition_unit($pdo,['item_type'=>'vp3_edition'],'reserve'),403,'Protected unit','unsupported_action');
    provider_playback_test_equal($snapshot(),$before,'Preflight or denied request mutated rehearsal state');
    $reply=provider_publish_test_post($fx,$pilot,null,200,null,true);
    provider_playback_test_equal($reply['simulation']&&$reply['charged_cents']===0,true,'No-charge pilot');
    $saved=$snapshot();
    provider_playback_test_equal(count($saved),count($before)+1,'Rehearsal receipt');
    provider_publish_test_post($fx,$pilot,null,200,null,true);
    provider_playback_test_equal($snapshot(),$saved,'Rehearsal retry');
    provider_playback_test_owner('publishing.update',['site_id'=>$id,'expected_revision'=>$fx['site']['revision'],
        'expected_publishing_revision'=>1,'enabled'=>false,'request_id'=>music_song_metadata_v1_uuid()],music_provider_v1_now());
    provider_playback_test_equal($preflight(),['publishing_enabled'=>false,'rehearsal_enabled'=>false]+$expected,'Grant revoked');
    provider_publish_test_post($fx,$pilot,null,403,'forbidden',true);
    $pdo->prepare("UPDATE music_provider_sites_v1 SET status='revoked' WHERE site_id=?")->execute([$id]);
    provider_publish_test_post($fx,$status,null,403,'connection_inactive');
    provider_playback_test_equal($snapshot(),$saved,'Stored receipt after disconnect');
    echo "MUSIC_EDITION_POLICY_V1=PASS authenticated HTTP status, role isolation, no-charge rehearsal, revocation and retry\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    music_listening_test_clean_files(STONEFELLOW_ROOT);
}
