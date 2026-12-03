<?php
declare(strict_types=1);

const VP3_PHONE_PICKUP_REQUEST_SECONDS_V1=900;

function vp3_phone_trip_meetup_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_pickup_requests_v1 (
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,
        pickup_ref CHAR(32) NOT NULL,latitude DOUBLE NOT NULL,longitude DOUBLE NOT NULL,accuracy DOUBLE NOT NULL,
        created_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,device_id),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_here_v1 (
        trip_ref CHAR(32) NOT NULL,destination_revision BIGINT NOT NULL,event_ref CHAR(32) NOT NULL,
        created_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,coming_out_epoch BIGINT NULL,
        PRIMARY KEY(trip_ref,destination_revision),UNIQUE(event_ref),
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
    if(!schema_metadata_column_exists($pdo,'vp3_phone_trip_here_v1','coming_out_epoch')){
        try{$pdo->exec('ALTER TABLE vp3_phone_trip_here_v1 ADD COLUMN coming_out_epoch BIGINT NULL');}
        catch(PDOException $error){if(!schema_metadata_column_exists($pdo,'vp3_phone_trip_here_v1','coming_out_epoch'))throw $error;}
    }
}

function vp3_phone_pickup_request_ready_v1(PDO $pdo):bool
{
    return vp3_phone_trip_controls_ready_v1($pdo)&&schema_metadata_table_exists($pdo,'vp3_phone_pickup_requests_v1');
}

function vp3_phone_pickup_request_active_trip_v1(?array $trip,?array $share,array $d,int $now):bool
{
    return $trip&&$trip['state']!=='ended'&&hash_equals($d['token_hash'],$trip['credential_hash'])
        &&vp3_phone_owner_trip_current_share_v1($share,$d,$now,true)&&$trip['share_ref']===$share['share_ref'];
}

function vp3_phone_pickup_request_row_v1(PDO $pdo,array $d,int $now):?array
{
    $args=[(int)$d['owner_user_id'],$d['id'],$d['token_hash']];
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_pickup_requests_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=?',$args);
    $pin=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$pin)return null;
    if((int)$pin['expires_epoch']>$now)return $pin;
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_pickup_requests_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND expires_epoch<=?',[...$args,$now]);
    return null;
}

function vp3_phone_pickup_request_clear_v1(PDO $pdo,array $d,?string $ref=null):void
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_pickup_requests_v1'))return;
    $args=[(int)$d['owner_user_id'],$d['id']];
    $sql='DELETE FROM vp3_phone_pickup_requests_v1 WHERE owner_user_id=? AND device_id=?';
    if($ref!==null){$sql.=' AND credential_hash=? AND pickup_ref=?';array_push($args,$d['token_hash'],$ref);}
    vp3_phone_sql_v1($pdo,$sql,$args);
}

function vp3_phone_pickup_request_view_v1(PDO $pdo,array $d,int $now):?array
{
    $pin=vp3_phone_pickup_request_row_v1($pdo,$d,$now);
    return $pin?vp3_phone_trip_pickup_location_v1($pin)+['pickup_ref'=>$pin['pickup_ref'],
        'created_epoch'=>(int)$pin['created_epoch'],'expires_epoch'=>(int)$pin['expires_epoch']]:null;
}

/** A holder can send a pin or withdraw it without starting owner or holder GPS sharing. */
function vp3_phone_pickup_request_holder_v1(PDO $pdo,array $d,string $action,array $input,int $now):array
{
    if($d['device_status']!=='approved')throw new RuntimeException('Phone connection unavailable.',403);
    if(!vp3_phone_pickup_request_ready_v1($pdo)||!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo))
        throw new RuntimeException('Run Database Upgrade to use pickup requests.',503);
    $ref=$input['pickup_ref']??null;$withdraw=$action==='pickup_request_withdraw';
    if(!vp3_phone_trip_controls_ref_v1($ref)||count($input)!==($withdraw?1:4))throw new RuntimeException('Choose a pickup pin.',422);
    if($withdraw){
        vp3_phone_pickup_request_clear_v1($pdo,$d,$ref);
    }else{
        $point=[];
        foreach(['latitude'=>[-90,90],'longitude'=>[-180,180],'accuracy'=>[0,50]] as $key=>$range)$point[$key]=vp3_phone_number_v1($input[$key]??null,...$range);
        $owner=(int)$d['owner_user_id'];
        $hash=hash('sha256','pickup-request/'.$d['id'].'/'.$d['token_hash'].'/'.$ref);
        $signature=hash('sha256',json_encode($point,JSON_THROW_ON_ERROR));
        if(!vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature)){
            $trip=vp3_phone_owner_trip_row_v1($pdo,$d);$share=vp3_phone_owner_location_row_v1($pdo,$d);
            if(vp3_phone_pickup_request_active_trip_v1($trip,$share,$d,$now))throw new RuntimeException('Use Meet me here for the active trip.',409);
            vp3_phone_pickup_request_clear_v1($pdo,$d);
            vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_pickup_requests_v1(owner_user_id,device_id,credential_hash,pickup_ref,latitude,longitude,accuracy,created_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?,?)',
                [$owner,$d['id'],$d['token_hash'],$ref,$point['latitude'],$point['longitude'],$point['accuracy'],$now,$now+VP3_PHONE_PICKUP_REQUEST_SECONDS_V1]);
            vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
        }
    }
    return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now)];
}

function vp3_phone_pickup_request_for_start_v1(PDO $pdo,array $d,string $ref,?array $share,int $now):array
{
    if(!vp3_phone_pickup_request_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to use pickup requests.',503);
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(vp3_phone_pickup_request_active_trip_v1($trip,$share,$d,$now))throw new RuntimeException('End the current trip before starting a pickup.',409);
    $pin=vp3_phone_pickup_request_row_v1($pdo,$d,$now);
    if(!$pin||$pin['pickup_ref']!==$ref)throw new RuntimeException('This pickup request expired or changed.',409);
    return $pin;
}

function vp3_phone_trip_here_row_v1(PDO $pdo,string $ref,int $revision):?array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_here_v1'))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_here_v1 WHERE trip_ref=? AND destination_revision=?',[$ref,$revision]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}

function vp3_phone_trip_coming_out_holder_v1(PDO $pdo,array $d,array $input,int $now):bool
{
    if($d['device_status']!=='approved')throw new RuntimeException('Phone connection unavailable.',403);
    $ref=$input['trip_ref']??null;$hereRef=$input['here_ref']??null;
    if(count($input)!==2||!vp3_phone_trip_controls_ref_v1($ref)||!vp3_phone_trip_controls_ref_v1($hereRef))
        throw new RuntimeException('Choose the current I’m here alert.',422);
    if(!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo)
        ||!schema_metadata_column_exists($pdo,'vp3_phone_trip_here_v1','coming_out_epoch'))
        throw new RuntimeException('Run Database Upgrade to reply.',503);
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['trip_ref']!==$ref||!hash_equals($d['token_hash'],$trip['credential_hash']))
        throw new RuntimeException('This trip changed.',409);
    $revision=(int)(vp3_phone_trip_controls_row_v1($pdo,$ref)['destination_revision']??0);
    $here=vp3_phone_trip_here_row_v1($pdo,$ref,$revision);
    if(!$here||$here['event_ref']!==$hereRef)throw new RuntimeException('This I’m here alert changed.',409);
    if($here['coming_out_epoch']!==null)return false;
    $share=vp3_phone_owner_location_row_v1($pdo,$d);
    if(!vp3_phone_pickup_request_active_trip_v1($trip,$share,$d,$now))throw new RuntimeException('This trip has ended.',409);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_here_v1 SET coming_out_epoch=? WHERE trip_ref=? AND destination_revision=? AND event_ref=?',
        [$now,$ref,$revision,$hereRef]);
    return true;
}

function vp3_phone_trip_here_source_v1(PDO $pdo,array $d,array $source,int $now):bool
{
    if(!vp3_phone_owner_trip_ready_v1($pdo))return false;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||!hash_equals($d['token_hash'],$trip['credential_hash']))return false;
    $revision=(int)(vp3_phone_trip_controls_row_v1($pdo,$trip['trip_ref'])['destination_revision']??0);
    $event=vp3_phone_trip_here_row_v1($pdo,$trip['trip_ref'],$revision);
    return $event&&$event['event_ref']===($source['id']??null)&&$revision+1===($source['revision']??null)
        &&(int)$event['expires_epoch']===($source['expires_epoch']??null)&&(int)$event['expires_epoch']>$now;
}

function vp3_phone_trip_meetup_owner_v1(PDO $pdo,int $owner,string $action,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Account owner access required.',403);
    $id=$input['device_id']??null;$dismiss=$action==='owner_pickup_request_dismiss';
    $ref=$input[$dismiss?'pickup_ref':'trip_ref']??null;$revision=$input['destination_revision']??null;
    unset($input['request_id']);
    if(count($input)!==($dismiss?2:3)||!vp3_phone_trip_controls_ref_v1($id)||!vp3_phone_trip_controls_ref_v1($ref)
        ||(!$dismiss&&(!is_int($revision)||$revision<0)))throw new RuntimeException('Choose the current trip or pickup request.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$revision,$dismiss):array{
        vp3_phone_account_v1($pdo,$owner,true);$d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('Phone connection unavailable.',403);
        if($dismiss){
            vp3_phone_pickup_request_clear_v1($pdo,$d,$ref);
            return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now)];
        }
        if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_here_v1')||!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo))
            throw new RuntimeException('Run Database Upgrade to send I’m here.',503);
        $trip=vp3_phone_owner_trip_row_v1($pdo,$d);$share=vp3_phone_owner_location_row_v1($pdo,$d);
        if(!$trip||$trip['trip_ref']!==$ref||!hash_equals($d['token_hash'],$trip['credential_hash'])
            ||(int)(vp3_phone_trip_controls_row_v1($pdo,$ref)['destination_revision']??0)!==$revision)
            throw new RuntimeException('This trip or destination changed.',409);
        $old=vp3_phone_trip_here_row_v1($pdo,$ref,$revision);
        if($old)return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
        if(!vp3_phone_pickup_request_active_trip_v1($trip,$share,$d,$now))throw new RuntimeException('This trip has ended.',409);
        $event=bin2hex(random_bytes(16));$expires=$now+600;
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_here_v1(trip_ref,destination_revision,event_ref,created_epoch,expires_epoch) VALUES(?,?,?,?,?)',
            [$ref,$revision,$event,$now,$expires]);
        $notice=vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'owner_trip_here','id'=>$event,'revision'=>$revision+1,'expires_epoch'=>$expires],$now);
        return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false,'notification'=>$notice];
    });
}
