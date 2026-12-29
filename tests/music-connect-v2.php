<?php
declare(strict_types=1);

/** Run against SQLite by default. --mysql requires an empty, disposable native fixture. */
if (PHP_SAPI !== 'cli') exit;
$mysql = in_array('--mysql', $argv, true);
if ($mysql) {
    $dsn = getenv('MUSIC_TEST_MYSQL_DSN') ?: '';
    if (!str_starts_with($dsn, 'mysql:')) throw new RuntimeException('Set MUSIC_TEST_MYSQL_DSN for --mysql.');
    $pdo = new PDO($dsn, getenv('MUSIC_TEST_MYSQL_USER') ?: '', getenv('MUSIC_TEST_MYSQL_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    if (!preg_match('/\Avp3_music_test[a-zA-Z0-9_]*\z/', (string)$pdo->query('SELECT DATABASE()')->fetchColumn())
        || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() !== 0) {
        throw new RuntimeException('Refusing fixture. Use an empty disposable vp3_music_test database.');
    }
    $GLOBALS['musicSongTestConnection'] = $pdo;
} else {
    putenv('MUSIC_LISTENING_TEST_DB=:memory:');
}
define('MUSIC_PROVIDER_MANAGEMENT_TEST_LIBRARY_ONLY', true);
require_once __DIR__.'/music-provider-management-v1.php';
require_once dirname(__DIR__).'/includes/music-site-connect-v1.php';
require_once dirname(__DIR__).'/includes/music-connected-artist.php';
require_once dirname(__DIR__).'/includes/music-provider-publish-v1.php';

function music_connect_v2_test(PDO $pdo, bool $mysql): int
{
    music_listening_test_seed();
    music_song_metadata_v1_install($pdo);
    music_provider_v1_install($pdo);
    // Keep both the original 90-day grant and the later 30-day reconnect valid for real-clock APIs.
    $day = MUSIC_CONNECT_V2_DAY;
    $now = music_provider_v1_now()-84*$day;
    $clock = (object)['ms'=>$now];
    $checks = 0;
    $check = static function (bool $pass, string $label) use (&$checks): void {
        if (!$pass) throw new RuntimeException($label);
        ++$checks;
    };
    $reject = static function (callable $work, int $status, string $code, string $label) use (&$checks): void {
        music_provider_management_test_rejects($work, $status, $label, $code);
        ++$checks;
    };
    $random = static fn(): string => bin2hex(random_bytes(32));
    $credential = static fn(): string => 'vmp1_'.$random();
    $noNetwork = static fn(): never => throw new LogicException('Unexpected domain callback');
    $context = ['verify_request'=>$noNetwork, 'domain_https'=>$noNetwork, 'domain_txt'=>$noNetwork];
    $host = 'artist.example.test';
    $origin = 'https://'.$host;
    $installation = music_provider_v1_installation($pdo)['installation_id'];
    $base = ['protocol'=>MUSIC_PROVIDER_V1_PROTOCOL, 'installation_id'=>$installation, 'origin'=>$origin, 'control'=>$random()];
    $call = static fn(array $input, string $token='', array $overrides=[]): array =>
        music_connect_v2_action($pdo, $token, $input+$base, $overrides+$context+['now_ms'=>$clock->ms]);
    $prepare = static fn(string $nonce, string $token, array $extra=[]): array => $call($extra+[
        'action'=>'connect.prepare', 'request_hash'=>hash('sha256',$nonce), 'credential_hash'=>hash('sha256',$token),
        'security'=>'standard', 'ttl_days'=>90,
    ]);
    $launch = static fn(string $nonce, array $extra=[]): array =>
        music_site_connect_v1_start($extra+['site'=>$host, 'request'=>$nonce, 'v'=>'2'], intdiv($clock->ms,1000));
    $review = static fn(array $request, int $uid=11): array =>
        music_site_connect_v1_review($pdo, ['id'=>$uid, 'role'=>'customer'], $request, $clock->ms);
    $approve = static fn(array $form, array $post=[], array $overrides=[]): array =>
        music_site_connect_v1_approve($pdo, 11, $form, $post+[
            'form_id'=>$form['form_id'], 'workspace_id'=>'1','action'=>'connect','confirm'=>'1',
        ], $overrides+$context+['now_ms'=>$clock->ms]);
    $auth = static fn(string $token, int $at=0): array => music_provider_v1_authenticate($pdo, $token, $at ?: $clock->ms);
    $nonce = $random();
    $token = $credential();
    $request = $launch($nonce);
    $reject(fn()=>$review($request), 409, 'request_conflict', 'Unprepared launch');
    $reject(fn()=>$launch($nonce,['v'=>'3']), 422, 'invalid_request', 'Unsupported version');
    $reject(fn()=>$launch($nonce,['control'=>$base['control']]), 422, 'invalid_request', 'Secret in URL');
    $reject(fn()=>$prepare($nonce,$token,['installation_id'=>music_song_metadata_v1_uuid()]), 409, 'connection_conflict', 'Wrong provider');
    foreach ([['ttl_days'=>30],['security'=>'other'],['credential_hash'=>hash('sha256',$nonce)],['return_url'=>$origin]] as $bad) {
        $reject(fn()=>$prepare($nonce,$token,$bad), 422, 'invalid_request', 'Invalid enrollment');
    }
    $oldNonce=$random();
    $prepare($oldNonce,$credential());
    $oldForm=$review($launch($oldNonce));
    $prepared = $prepare($nonce,$token);
    $reject(fn()=>$approve($oldForm,[]), 409, 'request_conflict', 'Old approval tab superseded');
    $check($prepared['expires_at']===intdiv($now,1000)+600 && $prepared['request_hash']===$request['request_hash'], 'Launch binding or expiry');
    $reject(fn()=>$prepare($nonce,$credential()), 409, 'request_conflict', 'Prepared credential overwritten');
    $reject(fn()=>$review($launch($nonce,['site'=>'other.example.test'])), 409, 'request_conflict', 'Origin substituted');
    $reject(fn()=>$review($request,13), 403, 'unavailable', 'Producer access');
    $form = $review($request);
    $reject(fn()=>$approve($form,['confirm'=>'0']), 403, 'forbidden', 'No code confirmation');
    $reject(fn()=>$approve($form,['action'=>'approve']), 403, 'forbidden', 'Legacy consent');
    $reject(fn()=>$approve($form,['workspace_id'=>'2']), 409, 'site_conflict', 'Unrelated workspace');
    $reject(fn()=>$approve($form,[],['now_ms'=>$now+600000]), 410, 'expired', 'Expired approval');
    $substitution = $form;
    $substitution['request']['prepared']['credential_hash'] = hash('sha256',$credential());
    $reject(fn()=>$approve($substitution), 409, 'connection_conflict', 'Stale form credential');

    // A rejected final receipt must leave the claim pending and no site, token, binding or grant.
    $before = music_listening_test_snapshot();
    $pdo->exec('CREATE TRIGGER deny_pair BEFORE INSERT ON music_provider_management_receipts_v1 '.($mysql
        ? "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='stop_pair'"
        : "BEGIN SELECT RAISE(ABORT,'stop_pair'); END"));
    try {
        $approve($form,['publish'=>'1']);
        throw new RuntimeException('Receipt trigger did not fire');
    } catch (PDOException $e) {
        if (!str_contains($e->getMessage(),'stop_pair')) throw $e;
    } finally {
        $pdo->exec('DROP TRIGGER deny_pair');
    }
    $check(!$pdo->inTransaction() && music_listening_test_snapshot()===$before, 'Partial grant survived rollback');
    $result = $approve($form,['publish'=>'1']);
    $site = $auth($token);
    $id = $site['site_id'];
    $check($id===$result['site_id'] && (int)$site['credential_expires_ms']===$now+90*$day, 'Standard grant');
    $check(!music_provider_v1_site_projection($site)['domain_verified'] && $site['verified_ms']===null, 'False domain claim');
    $grant = music_provider_publish_grant($pdo,$site);
    $check($grant!==null, 'Explicit publishing consent ignored');
    $status = static fn(string $bearer): array => music_provider_publish_action($pdo,$bearer,[
        'action'=>'connect.status','protocol'=>MUSIC_PROVIDER_V1_PROTOCOL,'installation_id'=>$installation,'origin'=>$origin,
    ],[]);
    $report = $status($token);
    $check($report['security']==='standard' && $report['ttl_days']===90 && $report['enabled']
        && !$report['site']['domain_verified'], 'Standard status projection');
    $check($report['edition_policy']===\VP3\Ownership\Policy::availability()+[
        'draft_enabled'=>true,'domain_verified'=>false,'publishing_enabled'=>true,'rehearsal_enabled'=>false,
    ],'Standard publishing is distinct from verified rehearsal or a sale');
    $storage = serialize([$prepared,$form,$result,music_listening_test_snapshot()]);
    foreach ([$nonce,$token,$base['control']] as $secret) $check(!str_contains($storage,$secret), 'Plaintext secret retained');
    $reject(fn()=>$review($request), 409, 'request_conflict', 'Repeated launch');
    $reject(fn()=>$approve($form), 409, 'site_conflict', 'Double approval');
    $source = music_provider_v1_playback_source($site,['source_url'=>$origin.'/music']);
    $check($source['verified_origin']===null && $source['url']===null && $source['reason']==='unverified_domain', 'Unverified attribution');
    $campaign = ['action'=>'campaign.rehearse','case'=>'ready','site_id'=>$id,'installation_id'=>$installation,'origin'=>$origin];
    $reject(fn()=>music_provider_campaign_action($pdo,$token,$campaign), 403, 'domain_required', 'Standard campaign');
    $reject(fn()=>music_connected_artist_action($pdo,$site,['site_id'=>$id,'action'=>'artist.submit','version'=>0,'snapshot'=>['bio'=>'Hello']]),
        403, 'domain_required', 'Standard artist submission');
    $reject(fn()=>music_edition_pilot($pdo,$site,['site_id'=>$id,'action'=>'edition.pilot','edition'=>$random(),'request_id'=>music_song_metadata_v1_uuid()]),
        403, 'domain_required', 'Standard edition pilot');
    $other = $random();
    $prepare($other,$credential(),['control'=>$random()]);
    $reject(fn()=>$approve($review($launch($other)),['action'=>'reconnect']), 403, 'domain_required', 'Different installation');

    // Interrupt a reconnect between proof and claim. The prior connection must remain usable.
    $pending = $random();
    $https = ['security'=>'https','ttl_days'=>30];
    $proof = $prepare($pending,$credential(),$https);
    $check($proof['challenge']!==$prepared['challenge'], 'Mode-independent proof');
    $cancel = ['action'=>'connect.cancel','request_hash'=>$proof['request_hash']];
    $reject(fn()=>$call(['control'=>$random()]+$cancel), 409, 'connection_conflict', 'Foreign cancellation');
    $pendingForm = $review($launch($pending));
    $blocked = ['domain_https'=>static function (string $url, callable $observe): array {
        $observe(403,'text/html',['cf-mitigated'=>'challenge','cf-ray'=>'a7121c09ef29265a-LAX'],'192.0.2.1',0);
        return [];
    }];
    $reconnect = ['action'=>'reconnect'];
    $before = music_listening_test_snapshot();
    $reject(fn()=>$approve($pendingForm,$reconnect,$blocked), 502, 'verification_unavailable', 'Challenged reconnect');
    $check(music_listening_test_snapshot()===$before, 'Challenge changed a connection');
    $response = ['ok'=>true,'protocol'=>'vp3_domain_v2','origin'=>$origin,'challenges'=>[$proof['challenge']]];
    $interrupt = ['domain_https'=>static function () use ($pdo,$call,$cancel,$response,$check): array {
        $check(!$pdo->inTransaction() && $call($cancel)['cancelled'], 'Cancellation blocked by proof lock');
        return $response;
    }];
    $reject(fn()=>$approve($pendingForm,$reconnect,$interrupt), 409, 'request_conflict', 'Approval after cancellation');
    $reject(fn()=>$call($cancel), 409, 'connection_conflict', 'Repeated cancellation');
    $check($auth($token)===$site, 'Interrupted reconnect replaced active site');

    $next = $credential();
    $renew = ['action'=>'connect.renew','site_id'=>$id,'credential_hash'=>hash('sha256',$next)];
    $window = ['now_ms'=>$now+83*$day];
    $reject(fn()=>$call($renew,$token,['now_ms'=>$window['now_ms']-1]), 409, 'renewal_early', 'Early renewal');
    $reject(fn()=>$call($renew,$token,['now_ms'=>$now+90*$day]), 403, 'connection_inactive', 'Expired renewal');
    foreach ([['control'=>$random()],['origin'=>'https://other.example.test']] as $bad) {
        $reject(fn()=>$call($bad+$renew,$token,$window), 401, 'invalid_credential', 'Installation mismatch');
    }
    $reject(fn()=>$call(['credential_hash'=>hash('sha256',$token)]+$renew,$token,$window), 409, 'credential_conflict', 'Token reuse');
    $rotated = $call($renew,$token,$window);
    $check($rotated['credential_expires_ms']===$window['now_ms']+90*$day, 'Wrong renewal period');
    $before = music_listening_test_snapshot();
    $check($rotated===$call($renew,$token,['now_ms'=>$window['now_ms']+1]) && music_listening_test_snapshot()===$before, 'Lost renewal reply');
    $reject(fn()=>$auth($token,$window['now_ms']), 401, 'invalid_credential', 'Prior bearer');
    $reject(fn()=>$call(['credential_hash'=>$random()]+$renew,$token,$window), 401, 'invalid_credential', 'Different renewal replay');
    $active = $auth($next,$window['now_ms']);
    $check($active['revision']===$site['revision'] && music_provider_publish_grant($pdo,$active)===$grant
        && music_provider_publish_grant($pdo,$site)===null, 'Rotation did not preserve the grant only for the new token');
    $revoke = ['action'=>'connect.revoke','site_id'=>$id];
    $reject(fn()=>$call(['control'=>$random()]+$revoke,$next,$window), 401, 'invalid_credential', 'Foreign revoke');
    $check($call($revoke,$next,$window)['revoked'] && music_provider_publish_grant($pdo,$active)===null, 'Revoke retained grant');
    $reject(fn()=>$auth($next,$window['now_ms']), 403, 'connection_inactive', 'Revoked bearer');
    $reject(fn()=>$call($renew,$token,$window), 403, 'connection_inactive', 'Renewal replay after revocation');

    // Reconnect without publishing consent, then require proof again for each new access period.
    $now = $clock->ms = $window['now_ms']+1000;
    $enhanced = $random();
    $verified = $credential();
    $fresh = $prepare($enhanced,$verified,$https);
    $check($fresh['challenge']===$proof['challenge'], 'Stable proof lost between requests');
    $verifiedForm = $review($launch($enhanced));
    $pass = ['domain_https'=>static fn()=>$response];
    $reject(fn()=>$approve($verifiedForm,[],$pass), 422, 'reconnect_required', 'Silent replacement');
    $approve($verifiedForm,$reconnect,$pass);
    $current = $auth($verified);
    $check($current['site_id']===$id && (int)$current['verified_ms']===$now && !music_provider_publish_grant($pdo,$current), 'Reconnect scope');
    $report = $status($verified);
    $check($report['security']==='https' && $report['ttl_days']===30 && !$report['enabled']
        && $report['site']['domain_verified'], 'Enhanced status projection');
    $check($report['edition_policy']===\VP3\Ownership\Policy::availability()+[
        'draft_enabled'=>true,'domain_verified'=>true,'publishing_enabled'=>false,'rehearsal_enabled'=>false,
    ],'Reconnected artist inherited a grant');
    $reject(fn()=>music_edition_policy_v1($pdo,$site),403,'connection_inactive','Former registration retained access');
    $check(music_provider_campaign_action($pdo,$verified,$campaign)['ok'], 'Enhanced campaign unavailable');
    $check(music_provider_v1_playback_source($current,['source_url'=>$origin.'/music'])['verified_origin']===$origin, 'Verified attribution');
    $downgrade = $random();
    $prepare($downgrade,$credential());
    $reject(fn()=>$approve($review($launch($downgrade)),$reconnect), 403, 'domain_required', 'Verified site downgraded');
    $replace = ['credential_hash'=>hash('sha256',$credential())]+$renew;
    $window = ['now_ms'=>$now+23*$day];
    $before = music_listening_test_snapshot();
    $reject(fn()=>$call($replace,$verified,$window+$blocked), 502, 'verification_unavailable', 'Challenged renewal');
    $check(music_listening_test_snapshot()===$before, 'Failed proof rotated credential');
    $renewed = $call($replace,$verified,$window+$pass);
    $check($renewed['credential_expires_ms']===$window['now_ms']+30*$day
        && $renewed===$call($replace,$verified,$window), 'Enhanced retry repeated proof or changed expiry');
    return $checks;
}

try {
    $checks = music_connect_v2_test(db(),$mysql);
    echo 'MUSIC_CONNECT_V2=PASS '.db()->getAttribute(PDO::ATTR_DRIVER_NAME)." {$checks} checks\n";
} finally {
    if (db()->inTransaction()) db()->rollBack();
    if ($mysql) {
        db()->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            $tables = db()->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $table)) throw new RuntimeException('Unexpected fixture table.');
                db()->exec('DROP TABLE `'.$table.'`');
            }
        } finally {
            db()->exec('SET FOREIGN_KEY_CHECKS=1');
        }
    }
    music_listening_test_clean_files(STONEFELLOW_ROOT);
}
