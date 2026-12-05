<?php
declare(strict_types=1);

require_once __DIR__.'/phone-past-stop-v1.php';

function vp3_phone_trip_stop_history_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_stop_history_v1 (
        stop_ref CHAR(32) NOT NULL PRIMARY KEY, trip_ref CHAR(32) NOT NULL, owner_user_id INT UNSIGNED NOT NULL,
        device_id CHAR(32) NOT NULL, credential_hash CHAR(64) NOT NULL, source_ref VARCHAR(40) NOT NULL,
        name VARCHAR(100) NOT NULL, latitude DOUBLE NULL, longitude DOUBLE NULL,
        added_epoch BIGINT NOT NULL, parked_epoch BIGINT NOT NULL DEFAULT 0, finished_epoch BIGINT NOT NULL DEFAULT 0,
        outcome VARCHAR(16) NOT NULL, favorite_id CHAR(32) NULL,
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    vp3_past_stop_install_v1($pdo,$options);
}

function vp3_phone_trip_stop_history_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_trip_stop_history_v1');
}

function vp3_phone_trip_stop_history_add_v1(PDO $pdo,array $d,string $ref,array $stop,string $source,int $now):array
{
    $category=$stop['history_category']??null;
    unset($stop['history_category']);
    if(!vp3_phone_trip_stop_history_ready_v1($pdo))return $stop;
    $id=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_trip_stop_history_v1(stop_ref,trip_ref,owner_user_id,device_id,credential_hash,source_ref,name,latitude,longitude,added_epoch,outcome) VALUES(?,?,?,?,?,?,?,?,?,?,'planned')",
        [$id,$ref,(int)$d['owner_user_id'],$d['id'],$d['token_hash'],$source,$stop['name'],$stop['latitude'],$stop['longitude'],$now]);
    if($category!==null&&isset(VP3_DRIVE_AMENITIES_V1[$category])&&vp3_past_stop_ready_v1($pdo))
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_trip_stop_categories_v1(stop_ref,category) VALUES(?,?)',[$id,$category]);
    return $stop+['record_ref'=>$id];
}

function vp3_phone_trip_stop_history_park_v1(PDO $pdo,?string $id,int $now):void
{
    if($id&&vp3_phone_trip_stop_history_ready_v1($pdo))
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stop_history_v1 SET parked_epoch=? WHERE stop_ref=? AND parked_epoch=0 AND finished_epoch=0',[$now,$id]);
}

function vp3_phone_trip_stop_history_finish_v1(PDO $pdo,?string $id,int $now,bool $departed):void
{
    if($id&&vp3_phone_trip_stop_history_ready_v1($pdo))
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_trip_stop_history_v1 SET finished_epoch=?,outcome=CASE WHEN parked_epoch>0 THEN ? ELSE 'skipped' END,
            latitude=CASE WHEN parked_epoch>0 THEN latitude ELSE NULL END,longitude=CASE WHEN parked_epoch>0 THEN longitude ELSE NULL END WHERE stop_ref=? AND finished_epoch=0",
            [$now,$departed?'visited':'stopped',$id]);
}

function vp3_phone_trip_stop_history_close_v1(PDO $pdo,string $ref,int $now):void
{
    if(vp3_phone_trip_stop_history_ready_v1($pdo))
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_trip_stop_history_v1 SET finished_epoch=?,outcome=CASE WHEN parked_epoch>0 THEN 'stopped' ELSE 'unfinished' END,
            latitude=CASE WHEN parked_epoch>0 THEN latitude ELSE NULL END,longitude=CASE WHEN parked_epoch>0 THEN longitude ELSE NULL END WHERE trip_ref=? AND finished_epoch=0",[$now,$ref]);
}

function vp3_phone_trip_stop_history_view_v1(PDO $pdo,array $d,string $ref,bool $owner):array
{
    if(!vp3_phone_trip_stop_history_ready_v1($pdo))return [];
    $rows=vp3_phone_sql_v1($pdo,'SELECT stop_ref,name,added_epoch,parked_epoch,finished_epoch,outcome,favorite_id FROM vp3_phone_trip_stop_history_v1
        WHERE trip_ref=? AND owner_user_id=? AND device_id=? AND credential_hash=? AND finished_epoch>0 ORDER BY added_epoch,stop_ref',
        [$ref,(int)$d['owner_user_id'],$d['id'],$d['token_hash']])->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn(array $r):array=>['name'=>$r['name'],'outcome'=>$r['outcome'],'epoch'=>(int)$r['finished_epoch'],
        'parked_seconds'=>$r['outcome']==='visited'?max(0,(int)$r['finished_epoch']-(int)$r['parked_epoch']):null]
        +($owner&&in_array($r['outcome'],['stopped','visited'],true)?['ref'=>$r['stop_ref']]:[]),$rows);
}

function vp3_phone_trip_stop_history_prune_v1(PDO $pdo,array $d,bool $clear=false):void
{
    if(!vp3_phone_trip_stop_history_ready_v1($pdo))return;
    $owner=(int)$d['owner_user_id'];$id=$d['id'];
    $sql='DELETE FROM vp3_phone_trip_stop_history_v1 WHERE owner_user_id=? AND device_id=?';$args=[$owner,$id];
    if(!$clear){
        $sql.=' AND trip_ref NOT IN (SELECT trip_ref FROM vp3_phone_trip_history_v1 WHERE owner_user_id=? AND device_id=?)
            AND trip_ref NOT IN (SELECT trip_ref FROM vp3_phone_owner_trips_v1 WHERE owner_user_id=? AND device_id=?)';
        array_push($args,$owner,$id,$owner,$id);
    }
    vp3_phone_sql_v1($pdo,$sql,$args);
}

function vp3_phone_trip_stop_history_owner_v1(PDO $pdo,int $owner,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Account owner access required.',403);
    $device=$input['device_id']??null;$trip=$input['trip_ref']??null;$id=$input['stop_ref']??null;$choice=$input['choice']??null;
    if(count($input)!==5||!vp3_phone_trip_controls_ref_v1($device)||!vp3_phone_trip_controls_ref_v1($trip)||!vp3_phone_trip_controls_ref_v1($id)
        ||!in_array($choice,['favorite','remember_visit'],true))throw new RuntimeException('Choose a saved trip and stop.',422);
    if(!vp3_phone_trip_stop_history_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to save trip stops.',503);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$device,$trip,$id,$choice):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$device);$now=time();
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('Phone connection unavailable.',403);
        $q=vp3_phone_sql_v1($pdo,"SELECT s.* FROM vp3_phone_trip_stop_history_v1 s JOIN vp3_phone_trip_history_v1 h ON h.trip_ref=s.trip_ref
            AND h.owner_user_id=s.owner_user_id AND h.device_id=s.device_id AND h.credential_hash=s.credential_hash
            WHERE s.stop_ref=? AND s.trip_ref=? AND s.owner_user_id=? AND s.device_id=? AND s.credential_hash=? AND h.ended_epoch>? AND s.outcome IN ('stopped','visited')",
            [$id,$trip,$owner,$device,$d['token_hash'],$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400]);
        $stop=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$stop)throw new RuntimeException('Choose a confirmed stop from a recent trip.',409);
        if($choice==='remember_visit'){
            if(!vp3_location_memory_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to use Location memory.',503);
            vp3_location_memory_store_v1($pdo,$owner,$d,'visit',$trip,$stop['source_ref']?:$id,$stop['name'],[],$now);
            return ['saved'=>true];
        }
        if(!schema_metadata_column_exists($pdo,'vp3_phone_places_v1','favorite'))throw new RuntimeException('Run Database Upgrade to manage destinations.',503);
        $name=vp3_phone_place_name_v1(mb_substr($stop['name'],0,80));
        $existing=vp3_phone_sql_v1($pdo,'SELECT id,latitude,longitude,accuracy FROM vp3_phone_places_v1 WHERE owner_user_id=? AND name_hash=?',
            [$owner,hash('sha256',mb_strtolower($name,'UTF-8'))])->fetch(PDO::FETCH_ASSOC);
        $place=$existing&&vp3_phone_drive_distance_v1($existing,$stop)<=25&&(float)$existing['accuracy']<=50?$existing['id']:null;
        if(!$place&&$stop['favorite_id']){
            $place=vp3_phone_sql_v1($pdo,'SELECT id FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=?',[$owner,$stop['favorite_id']])->fetchColumn()?:null;
        }
        if(!$place){
            $place=bin2hex(random_bytes(16));
            if($existing)$name=mb_substr($name,0,65).' · '.substr($id,0,8);
            vp3_phone_insert_place_v1($pdo,$owner,$place,$name,(float)$stop['latitude'],(float)$stop['longitude'],0,$now);
        }
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_places_v1 SET favorite=1 WHERE owner_user_id=? AND id=?',[$owner,$place]);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stop_history_v1 SET favorite_id=? WHERE stop_ref=?',[$place,$id]);
        return ['saved'=>true];
    });
}
