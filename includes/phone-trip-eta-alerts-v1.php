<?php
declare(strict_types=1);

const VP3_PHONE_ETA_ALERT_SHIFT_V1 = 300;
const VP3_PHONE_ETA_ALERT_GAP_V1 = 600;

function vp3_phone_trip_eta_alert_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_eta_alerts_v1 (
        alert_ref CHAR(32) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,
        credential_hash CHAR(64) NOT NULL,trip_ref CHAR(32) NOT NULL,arrival_epoch BIGINT NOT NULL,
        created_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_trip_eta_alert_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_trip_eta_alerts_v1')
        &&schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','eta_alert_ref');
}

/** Two distinct estimates must cross the same threshold relative to the last baseline. */
function vp3_phone_trip_eta_alert_observe_v1(PDO $pdo,array $d,array $context,int $arrival,int $now):void
{
    $route=$context['route'];
    if(empty($route['eta_alert_enabled'])||!vp3_phone_trip_eta_alert_ready_v1($pdo))return;
    $tripRef=$context['trip']['trip_ref'];
    $baseline=(int)$route['eta_alert_baseline'];
    $shift=$baseline>0?$arrival-$baseline:0;
    $direction=abs($shift)>=VP3_PHONE_ETA_ALERT_SHIFT_V1?$shift<=>0:0;
    $checked=(int)$route['checked_epoch'];
    $continuous=$checked>0&&$checked<$now&&$now-$checked<=VP3_PHONE_ROUTE_FRESH_V1;
    $confirmed=$direction!==0&&$continuous&&(int)$route['eta_alert_candidate']===$direction;
    $last=(int)$route['eta_alert_last_epoch'];
    if(!$confirmed||$now-$last<VP3_PHONE_ETA_ALERT_GAP_V1){
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET eta_alert_baseline=?,eta_alert_candidate=? WHERE trip_ref=?',
            [$baseline?:$arrival,$direction,$tripRef]);
        return;
    }
    $ref=bin2hex(random_bytes(16));
    $expires=min($now+300,$arrival,(int)$context['point']['ends_epoch']?:PHP_INT_MAX);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_eta_alerts_v1(alert_ref,owner_user_id,device_id,credential_hash,trip_ref,arrival_epoch,created_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?)',
        [$ref,(int)$d['owner_user_id'],$d['id'],$d['token_hash'],$tripRef,$arrival,$now,$expires]);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET eta_alert_baseline=?,eta_alert_candidate=0,eta_alert_last_epoch=?,eta_alert_ref=? WHERE trip_ref=?',
        [$arrival,$now,$ref,$tripRef]);
    vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'owner_trip_eta','id'=>$ref,'revision'=>1,'expires_epoch'=>$expires],$now);
}

/** Check the active route again before dispatch, authenticated preview, or tap. */
function vp3_phone_trip_eta_alert_source_v1(PDO $pdo,array $d,array $source,int $now):?int
{
    $id=$source['id']??null;
    if(($source['type']??null)!=='owner_trip_eta'||($source['revision']??null)!==1||!vp3_phone_trip_controls_ref_v1($id)
        ||!vp3_phone_trip_eta_alert_ready_v1($pdo))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_eta_alerts_v1 WHERE alert_ref=? AND owner_user_id=? AND device_id=? AND credential_hash=?',
        [$id,(int)$d['owner_user_id'],$d['id'],$d['token_hash']]);
    $alert=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$alert||(int)$alert['expires_epoch']!==($source['expires_epoch']??null)||(int)$alert['expires_epoch']<=$now)return null;
    $base=vp3_phone_trip_route_base_v1();
    $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$alert['trip_ref'],$base,$now):null;
    $route=$context['route']??[];
    if(empty($route['eta_alert_enabled'])||$route['eta_alert_ref']!==$id||(int)$route['checked_epoch']+VP3_PHONE_ROUTE_FRESH_V1<=$now)return null;
    $arrival=(int)$alert['arrival_epoch'];
    return (int)$route['arrival_epoch']>$now&&abs((int)$route['arrival_epoch']-$arrival)<VP3_PHONE_ETA_ALERT_SHIFT_V1?$arrival:null;
}

function vp3_phone_trip_eta_alert_clear_history_v1(PDO $pdo,array $d):void
{
    if(schema_metadata_table_exists($pdo,'vp3_phone_trip_eta_alerts_v1'))
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_eta_alerts_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
}

function vp3_phone_trip_eta_alert_prune_v1(PDO $pdo,int $now):void
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_eta_alerts_v1'))return;
    $refs=vp3_phone_sql_v1($pdo,'SELECT alert_ref FROM vp3_phone_trip_eta_alerts_v1 WHERE created_epoch<? ORDER BY created_epoch,alert_ref LIMIT 100',
        [$now-30*86400])->fetchAll(PDO::FETCH_COLUMN);
    if(!$refs)return;
    $marks=implode(',',array_fill(0,count($refs),'?'));
    vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_trip_eta_alerts_v1 WHERE alert_ref IN ($marks)",$refs);
}
