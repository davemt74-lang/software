<?php
declare(strict_types=1);

/**
 * Owner CLI only. Supply VP3_R7_INVENTORY_DSN, VP3_R7_INVENTORY_USER and
 * VP3_R7_INVENTORY_PASSWORD for a disposable MariaDB copy, and optionally
 * VP3_R7_SOURCE_COMMIT for comparison with the package marker. No bootstrap.
 * Exit 0 covers the release schema checks only. Missing proof exits 2.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/music-provider-v1.php';
require_once __DIR__.'/agent-role-journal-v3.php';
require_once __DIR__.'/agent-owner-evidence-v8.php';
require_once __DIR__.'/agent-report-attention-v8.php';
require_once __DIR__.'/annotated-onboarding-v1.php';
require_once __DIR__.'/annotated-limits-v1.php';

function homeserver_release_checks_r7(?PDO $pdo): array
{
    // Reuse the predicates in upgrade.php. Probe SELECT separately because
    // visible metadata alone does not prove access to restored tables.
    $checks = [
        '1355.connection_ready'=>fn()=>music_provider_publish_schema_ready($pdo)
            && $pdo->query('SELECT * FROM music_provider_publish_grants_v1, music_provider_publications_v1 WHERE 1=0'),
        '1355.connect_tools_ready'=>fn()=>music_connect_ready($pdo)
            && $pdo->query('SELECT * FROM music_provider_progress_v1, music_provider_artist_v1,
                music_provider_units_v1, music_film_grants_v1, music_film_receipts_v1 WHERE 1=0'),
        '1355.phone'=>fn()=>$pdo->query('SELECT owner_user_id,device_id,checked_epoch,scan_positions FROM vp3_phone_agent_ingestion_v1 WHERE 1=0'),
        '1355.alerts'=>fn()=>$pdo->query('SELECT owner_user_id,channel,destination,grant_ref,kind,source_ref,created_epoch,checked_epoch,next_epoch,reason
            FROM vp3_alert_targets_v4 WHERE 1=0')
            && schema_metadata_index_exists($pdo,'vp3_alert_targets_v4','alert_due'),
        '1355.delivery'=>fn()=>vp3_role_delivery_schema_ready_v8($pdo)
            && $pdo->query('SELECT source_ref,delivery_code FROM vp3_main_receipts_v2 WHERE 1=0')
            && $pdo->query('SELECT owner_id,agent_id,chat_id,policy_revision,kind,evidence,status,run_id FROM vp3_role_journal_v3 WHERE 1=0'),
        '1355.evidence'=>fn()=>vp3_owner_evidence_ready_v8($pdo)
            && $pdo->query('SELECT decision_id,fact,primary_fact FROM vp3_owner_evidence_v8 WHERE 1=0')
            && schema_metadata_index_exists($pdo,'vp3_owner_evidence_v8','owner_evidence_lookup_v8'),
        '1355.attention'=>fn()=>vp3_attention_ready_v8($pdo)
            && $pdo->query('SELECT decision_id,disposition,basis,reviewed_epoch,eligible_epoch,due_epoch,deadline_epoch,earlier_message FROM vp3_report_attention_v8 WHERE 1=0')
            && schema_metadata_index_exists($pdo,'vp3_report_attention_v8','attention_due_v8'),
        '1357.onboarding'=>fn()=>vp3_annotated_onboarding_ready_v1($pdo),
        '1357.limits'=>fn()=>vp3_annotated_limits_ready_v1($pdo)
            && schema_metadata_index_exists($pdo,'annotated_limits_v1','idx_annotated_limits_expiry_v1'),
    ];
    $result = [];
    foreach ($checks as $name=>$check) {
        try { $result[$name] = $pdo ? (bool)$check() : null; }
        catch (Throwable) { $result[$name] = false; }
    }
    return $result;
}

function homeserver_release_inventory_r7(?PDO $pdo, ?string $sourceCommit=null): array
{
    $root=dirname(__DIR__);
    $read=static function(string $name)use($root):array {
        $value=json_decode((string)@file_get_contents($root.'/'.$name),true,24);
        return is_array($value)?$value:[];
    };
    $sha=static fn($v)=>is_string($v)&&preg_match('/^[a-f0-9]{40}$/D',$v)?$v:null;
    $source=$sha($sourceCommit);
    $marker=$read('VP3_RELEASE.json');
    $commit=($marker['repository']??'')==='davemt74-lang/software'?$sha($marker['commit']??null):null;
    $assets=[];
    foreach (['phone-service-worker-v1.js','phone-pwa-v1.js','phone-location-v1.js','phone-location.php'] as $file) {
        $assets[$file]=@hash_file('sha256',$root.'/'.$file)?:null;
    }
    $worker=(string)@file_get_contents($root.'/phone-service-worker-v1.js');
    preg_match("/const shellCache='(vp3-shopping-v[0-9]+:)'/",$worker,$cache);
    $browser=$read('browser-companion/manifest.json');
    $catalog=$read('assets/hardware-builds/catalog-v1.json');
    $profiles=[];
    foreach (($catalog['sdk_profiles']??[]) as $key=>$profile) {
        $profiles[$key]=['version'=>$profile['version']??null,'status'=>$profile['release_status']??null];
    }
    $checks=homeserver_release_checks_r7($pdo);
    return [
        'source_commit_declared'=>$source,'package_marker'=>$commit,
        'marker_matches_source'=>$source&&$commit?$source===$commit:null,
        'engine'=>$pdo?->getAttribute(PDO::ATTR_DRIVER_NAME),
        'server_version'=>$pdo?->getAttribute(PDO::ATTR_SERVER_VERSION),
        'release_schema_checks'=>$checks,'release_schema_ready'=>!in_array(false,$checks,true)&&$pdo!==null,
        'phone'=>['asset_sha256'=>$assets,'shopping_cache_prefix'=>$cache[1]??null],
        'sdk_profiles'=>$profiles,'bundled_browser'=>$browser['version']??null,
        'unverified'=>['deployed_cloud','deployed_database','installed_windows','phone_cache','installed_sdk',
            'installed_browser','sync','physical_storage','last_verified_restore','old_and_new_clients'],
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    $pdo=null;
    $dsn=(string)getenv('VP3_R7_INVENTORY_DSN');
    if (str_starts_with($dsn,'mysql:')) {
        try {
            $pdo=new PDO($dsn,(string)getenv('VP3_R7_INVENTORY_USER'),(string)getenv('VP3_R7_INVENTORY_PASSWORD'),
                [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
            $pdo->exec('START TRANSACTION READ ONLY');
        } catch (Throwable) { $pdo=null; }
    }
    try {
        $report=homeserver_release_inventory_r7($pdo,(string)getenv('VP3_R7_SOURCE_COMMIT'));
        echo json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),"\n";
        $exit=$report['release_schema_ready']?0:2;
    } catch (Throwable) {
        fwrite(STDERR,"Release inventory unavailable.\n");
        $exit=2;
    } finally {
        if ($pdo?->inTransaction()) $pdo->rollBack();
    }
    exit($exit);
}
