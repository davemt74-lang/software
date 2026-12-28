<?php
declare(strict_types=1);

define('MUSIC_PROVIDER_MANAGEMENT_TEST_LIBRARY_ONLY', true);
require_once __DIR__.'/music-provider-management-v1.php';
require_once dirname(__DIR__).'/includes/music-site-connect-v1.php';

function music_site_connect_test_run(): void
{
    $pdo = db();
    $now = 1800000000000;
    $origin = 'https://artist.example.test';
    $query = ['site'=>'artist.example.test', 'request'=>bin2hex(random_bytes(32))];
    $legacyQuery = ['origin'=>$origin, 'request'=>$query['request']];
    $start = static fn(array $q): array => music_site_connect_v1_start($q, intdiv($now, 1000));
    $request = $start($query);
    $equal = 'music_provider_management_test_equal';
    $reject = 'music_provider_management_test_rejects';
    $equal($request['origin'], $origin, 'Site hostname must bind an HTTPS origin');
    $equal($start($legacyQuery), $request, 'Existing Stoneward links must verify the same proof');
    $reject(static fn()=>$start($query+$legacyQuery), 422, 'Conflicting site formats accepted');
    foreach ([null, [], '', 'localhost', '127.0.0.1', 'example.local', $origin, 'artist.example.test:443',
        'artist.example.test/', 'artist.example.test.', 'Artist.EXAMPLE.test', 'visitor@artist.example.test',
        'artist.example.test?next=1', 'artist.example.test#anchor', 'artist..test'] as $invalid) {
        $reject(static fn()=>$start(['site'=>$invalid]+$query), 422, 'Invalid site hostname accepted');
    }
    $equal(str_contains(json_encode($request), $query['request']), false, 'Raw pairing nonce retained');
    $equal($request['request_hash'], hash('sha256', $query['request']), 'Verification code digest');
    $equal($request['popup'], false, 'Ordinary tab requested automatic close');
    $equal($start($query+['popup'=>'1']), ['popup'=>true]+$request, 'Popup changed the proof');
    $reject(static fn()=>$start($query+['popup'=>'other']), 422, 'Unknown launch mode');
    foreach (['http://artist.example.test', $origin.'/', $origin.':443', $origin.'/api/private.php', 'https://127.0.0.1'] as $bad) {
        $reject(static fn()=>$start(['origin'=>$bad]+$legacyQuery), 422, 'Noncanonical origin');
    }
    $reject(static fn()=>$start(['request'=>str_repeat('A',64)]+$query), 422, 'Malformed request');
    $reject(static fn()=>$start(['redirect'=>'https://other.example.test']+$query), 422, 'Untrusted redirect');

    music_listening_test_seed();
    music_song_metadata_v1_install($pdo);
    music_provider_v1_install($pdo);
    $review = static fn(array $request, int $uid=11, int $active=0): array =>
        music_site_connect_v1_review($pdo, ['id'=>$uid, 'role'=>'customer'], $request, $now, $active);
    if (!music_provider_publish_schema_ready($pdo)) $reject(static fn()=>$review($request), 503, 'Unupgraded pairing');
    music_provider_publish_install($pdo);
    $reject(static fn()=>$review(['expires_at'=>1800000000]+$request), 410, 'Expired session');
    $reject(static fn()=>$review($request, 13), 403, 'Producer offered access');
    $form = $review($request);
    $equal(array_keys($form['workspaces']), [1], 'Foreign workspace offered');
    $equal($form['preferred'], 1, 'Only eligible workspace should be automatic');
    $equal($form['workspaces'][1]['name'], 'First Studio', 'Real workspace name unavailable');
    $equal($review($request,11,2)['preferred'], 1, 'Ineligible active workspace selected');
    $pdo->exec("INSERT INTO artist_team_members VALUES(14,11,'manager'),(14,12,'manager')");
    $equal($review($request)['preferred'], 1, 'Single owned workspace did not win over managed');
    $equal($review($request,11,2)['preferred'], 2, 'Eligible active workspace was ignored');
    $equal($review($request,12)['preferred'], null, 'Ambiguous managed workspace silently selected');
    $equal($review($request,12,2)['preferred'], 2, 'Manager active workspace was ignored');
    $pdo->exec("DELETE FROM artist_team_members WHERE artist_user_id=14");
    $credentials = static fn(): string => 'vmp1_'.bin2hex(random_bytes(32));
    $token = $credentials();
    $makeProof = static fn(array $req, string $secret): array => [
        'ok'=>true, 'protocol'=>'vp3_music_pair_v1', 'origin'=>$req['origin'],
        'provider_url'=>music_provider_v1_base_url().'/api/music-provider-v1.php',
        'request_hash'=>$req['request_hash'], 'credential_hash'=>hash('sha256', $secret),
        'expires_at'=>$req['expires_at'],
    ];
    $proof = $makeProof($request, $token);
    $approve = static function (array $form, array|Closure $response, array $changes=[], int $uid=11) use ($pdo, $now): array {
        return music_site_connect_v1_approve($pdo, $uid, $form,
            $changes+['form_id'=>$form['form_id'], 'workspace_id'=>'1', 'action'=>'approve', 'confirm'=>'1'],
            ['now_ms'=>$now, 'verify_request'=>$response instanceof Closure ? $response : static fn()=>$response]);
    };
    $before = music_listening_test_snapshot();
    $reject(static fn()=>$approve($form, $proof, ['workspace_id'=>'2']), 409, 'Foreign workspace submitted');
    $reject(static fn()=>$approve($form, $proof, ['form_id'=>'stale']), 403, 'Stale tab');
    $reject(static fn()=>$approve($form, $proof, ['confirm'=>'0']), 403, 'Missing consent');
    $reject(static fn()=>$approve($form, $proof, ['action'=>'cancel']), 403, 'Cancelled approval');
    $reject(static fn()=>$approve($form, $proof, ['action'=>'reconnect']), 409, 'Reconnect with no matching site');
    $reject(static fn()=>$approve($form, $proof, ['action'=>'']), 403, 'Missing approval action');
    $reject(static fn()=>$approve($form, $proof, [], 12), 403, 'Account changed');
    foreach ([
        ['protocol'=>'other'], ['ok'=>false], ['request_hash'=>str_repeat('a',64)], ['credential_hash'=>'invalid'],
        ['provider_url'=>'https://example.test/api/music-provider-v1.php'], ['origin'=>'https://other.example.test'],
        ['request'=>$query['request']], ['credential'=>$token],
    ] as $bad) $reject(static fn()=>$approve($form, $bad+$proof), 422, 'Mismatched site response');
    foreach ([1800000000,1800000601] as $expiry) {
        $reject(static fn()=>$approve($form, ['expires_at'=>$expiry]+$proof), 410, 'Invalid proof lifetime');
    }
    $equal(music_listening_test_snapshot(), $before, 'Rejected proofs changed the database');

    $manage = $review($request, 12);
    $reject(static fn()=>$approve($manage, static function () use ($pdo, $proof) {
        $pdo->exec("UPDATE artist_team_members SET team_role='producer' WHERE member_user_id=12");
        return $proof;
    }, [], 12), 409, 'Manager removed during verification');
    $pdo->exec("UPDATE artist_team_members SET team_role='manager' WHERE member_user_id=12");

    // Force failure at the last write. The verified site, grant and token must all roll back.
    $pdo->exec("CREATE TRIGGER deny_pair BEFORE INSERT ON music_provider_management_receipts_v1 BEGIN SELECT RAISE(ABORT,'stop'); END");
    try {
        $approve($form, $proof, ['publish'=>'1']);
        throw new RuntimeException('Receipt failure ignored');
    } catch (PDOException $e) {
        if (!str_contains($e->getMessage(),'stop')) throw $e;
    }
    $pdo->exec('DROP TRIGGER deny_pair');
    $equal(music_listening_test_snapshot(), $before, 'Failed approval left partial writes');

    $approveButton = static fn(array $f,array $reply,string $action,array $extras=[]): array =>
        music_site_connect_v1_approve($pdo, 11, $f,
            ['form_id'=>$f['form_id'],'workspace_id'=>'1','action'=>$action]+$extras,
            ['now_ms'=>$now,'verify_request'=>static fn()=>$reply]);
    $result = $approveButton($form, $proof, 'connect');
    $site = music_provider_v1_authenticate($pdo, $token, $now);
    $siteId = $result['site_id'];
    $equal([$site['site_id'],$site['status'],$site['environment']], [$siteId,'active','production'], 'Unverified connection');
    $equal(music_provider_publish_grant($pdo, $site), null, 'Publishing enabled without permission');
    $equal(str_contains(json_encode(music_listening_test_snapshot()), $token), false, 'Raw credential persisted');
    $reject(static fn()=>$review($request,12), 403, 'Another manager offered reconnect');
    $replay = $review($request,14);
    $reject(static fn()=>$approve($replay, $makeProof($request, $credentials()), ['workspace_id'=>'2'], 14),
        409, 'Nonce reused in second workspace', 'request_conflict');

    $recording = $pdo->query('SELECT recording_id FROM music_recordings_v1 WHERE catalog_track_id=10')->fetchColumn();
    music_provider_management_test_owner(['action'=>'selection.update','site_id'=>$siteId,'request_id'=>music_song_metadata_v1_uuid(),
        'expected_selection_revision'=>0,'recording_ids'=>[$recording]]);
    $fresh = static fn()=>$start(['origin'=>$origin, 'request'=>bin2hex(random_bytes(32))]);
    $again = $fresh();
    $rotation = $review($again);
    $pdo->exec("INSERT INTO artist_team_members VALUES(14,11,'manager')");
    $equal($review($again,11,2)['preferred'], 1, 'Exact prior site should win over active workspace');
    $pdo->exec("DELETE FROM artist_team_members WHERE artist_user_id=14");
    $newToken = $credentials();
    $newProof = $makeProof($again, $newToken);
    $prior = music_listening_test_snapshot();
    $reject(static fn()=>$approve($rotation, static fn()=>throw new RuntimeException('private transport details'),
        ['reconnect'=>'1','publish'=>'1']), 502, 'Failed proof accepted', 'verification_unavailable');
    $equal(music_listening_test_snapshot(), $prior, 'Unreachable site mutated the prior connection');
    $equal(music_provider_v1_authenticate($pdo, $token, $now)['site_id'], $siteId, 'Verification failure revoked current credential');
    $equal(music_provider_v1_selection($pdo, $siteId), [$recording], 'Verification failure changed selected recordings');
    $reject(static fn()=>$approve($rotation, $newProof), 422, 'Implicit reconnect');
    $reject(static fn()=>$approveButton($rotation, $newProof, 'connect'), 422, 'Connect action rotated an active site');
    $reject(static fn()=>$approve($rotation, $makeProof($again, $token), ['reconnect'=>'1']), 409, 'Reused token', 'credential_conflict');
    $rotated = $approveButton($rotation, $newProof, 'reconnect', ['publish'=>'1']);
    $equal([$rotated['site_id'],$rotated['revision']], [$siteId,2], 'Rotation did not preserve connection');
    $equal(music_provider_v1_selection($pdo, $siteId), [$recording], 'Rotation lost selection');
    $reject(static fn()=>music_provider_v1_authenticate($pdo, $token, $now), 401, 'Old credential still active');
    $newSite = music_provider_v1_authenticate($pdo, $newToken, $now);
    $equal(music_provider_publish_grant($pdo, $newSite) !== null, true, 'Authorized publishing missing');
    $off = $fresh();
    $offToken = $credentials();
    $approve($review($off), $makeProof($off, $offToken), ['reconnect'=>'1']);
    $equal(music_provider_publish_grant($pdo, music_provider_v1_authenticate($pdo, $offToken, $now)), null, 'Grant survived unchecked reconnect');
    $revoked = $fresh();
    $reviewed = $review($revoked);
    $reject(static fn()=>$approve($reviewed, static function () use ($siteId, $makeProof, $revoked, $credentials) {
        music_provider_management_test_owner(['action'=>'site.revoke','request_id'=>music_song_metadata_v1_uuid(),
            'site_id'=>$siteId, 'expected_revision'=>3]);
        return $makeProof($revoked, $credentials());
    }, ['reconnect'=>'1']), 409, 'Revocation during verification ignored');
    $reject(static fn()=>$review($revoked), 403, 'Revoked reconnect offered');
    $equal(music_provider_v1_site($pdo, $siteId)['status'], 'revoked', 'Revoked site reactivated');
}

try {
    music_site_connect_test_run();
    echo "MUSIC_SITE_CONNECT_V1=PASS proof, workspace, consent, replay, rollback, rotation, revocation, publishing and selection\n";
} finally {
    music_listening_test_clean_files(STONEFELLOW_ROOT);
}
