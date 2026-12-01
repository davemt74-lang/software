<?php
declare(strict_types=1);

/** Minimal existing native mirrors for browser/HTTP acceptance, never a production installer. */
function vp3_hardware_tracky_fixture_install_v1(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS tracky_cloud_sites(user_id INT NOT NULL,site_id VARCHAR(100) NOT NULL,device_id VARCHAR(100) NOT NULL,label VARCHAR(160),protocol_version VARCHAR(40),status VARCHAR(30),last_seen_at VARCHAR(80),PRIMARY KEY(user_id,site_id))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS homeserver_https_sessions(user_id INT PRIMARY KEY,device_id VARCHAR(100),status VARCHAR(20),session_token_hash CHAR(64))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS homeserver_reconciliation_state_v246(user_id INT PRIMARY KEY,needs_reconciliation SMALLINT,last_reconciled_at VARCHAR(80),last_disconnect_at VARCHAR(80))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS tracky_cloud_events(id BIGINT PRIMARY KEY,user_id INT,site_id VARCHAR(100),event_id VARCHAR(128),event_type VARCHAR(100),severity VARCHAR(30),confidence REAL,privacy_class VARCHAR(40),occurred_at VARCHAR(80),received_at VARCHAR(80),event_json LONGTEXT)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS tracky_cloud_federation_fleet_health(user_id INT,reporting_site_id VARCHAR(100),local_site_uuid CHAR(36),generated_at_ms BIGINT,semantic_hash CHAR(64),snapshot_json LONGTEXT,received_at VARCHAR(80),updated_at VARCHAR(80),PRIMARY KEY(user_id,reporting_site_id))');
}

/** Caller creates users and defines permission/plugin functions; use the real bridge service. */
function vp3_hardware_tracky_fixture_seed_v1(PDO $pdo,int $owner=1,string $reporter='hs-owner-one',string $nativeId='native-controller-001'): array
{
    $nativeSite=sprintf('00000000-0000-4000-8000-%012d',$owner);$seen=gmdate('Y-m-d H:i:s',time()-1);$observed=gmdate('Y-m-d\TH:i:s\Z',time()-2);
    $pdo->prepare('INSERT INTO tracky_cloud_sites VALUES(?,?,?,?,?,?,?)')->execute([$owner,$reporter,$reporter,'Owner HomeServer','physical_context.v1','healthy',$seen]);
    $pdo->prepare('INSERT INTO homeserver_https_sessions VALUES(?,?,?,?)')->execute([$owner,$reporter,'active',hash('sha256','fixture-native-session-'.$owner)]);
    $pdo->prepare('INSERT INTO homeserver_reconciliation_state_v246 VALUES(?,?,?,?)')->execute([$owner,0,gmdate('Y-m-d H:i:s',time()-5),null]);
    $snapshot=tracky_v280_ffh_normalize(['protocol'=>'physical_federation_fleet_health.v1','local_site_id'=>$nativeSite,'generated_at'=>(time()-1)*1000,'overall_state'=>'healthy',
        'sites'=>[['site_id'=>$nativeSite,'label'=>'Home','state'=>'healthy','diagnostics_allowed'=>true,'diagnostics_current'=>true,
            'federation_state'=>'current','federation_recovery_complete'=>true,'agent_visible'=>true,'current_claims_allowed'=>true,
            'devices'=>[['device_id'=>$nativeId,'label'=>'Local native controller','runtime_status'=>'online','runtime_version'=>'fixture-runtime-1',
                'last_seen_at'=>$observed,'state'=>'healthy','stale_age_ms'=>2000]]]]]);
    $json=tracky_cloud_v270_json($snapshot);
    $pdo->prepare('INSERT INTO tracky_cloud_federation_fleet_health VALUES(?,?,?,?,?,?,?,?)')->execute([$owner,$reporter,$nativeSite,$snapshot['generated_at'],hash('sha256',$json),$json,$seen,$seen]);
    foreach([1=>$nativeId,2=>'unrelated-native-device'] as $ordinal=>$entity){
        $id=$owner*1000+$ordinal;$event=['event_id'=>'fixture-hardware-event-'.$id,'event_type'=>'sensor.state_changed','severity'=>'informational','confidence'=>0.9,'privacy_class'=>'system_health',
            'occurred_at'=>$observed,'summary'=>$ordinal===1?'Selected native source reported a state change.':'Unrelated native source activity.',
            'subject'=>['entity_id'=>$entity,'type'=>'device']];
        $pdo->prepare('INSERT INTO tracky_cloud_events VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$owner,$reporter,$event['event_id'],$event['event_type'],$event['severity'],0.9,$event['privacy_class'],gmdate('Y-m-d H:i:s',time()-2),$seen,json_encode($event,JSON_THROW_ON_ERROR)]);
    }
    return ['site_id'=>$reporter,'source_id'=>vp3_hardware_tracky_source_id_v1($nativeSite,$nativeId),'native_site_id'=>$nativeSite,'native_device_id'=>$nativeId];
}
