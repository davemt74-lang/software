<?php
declare(strict_types=1);

const VP3_PHONE_OWNER_ARRIVAL_ENTER_V1 = 100;
const VP3_PHONE_OWNER_ARRIVAL_EXIT_V1 = 200;
const VP3_PHONE_OWNER_ARRIVAL_FRESH_V1 = 30;
const VP3_PHONE_OWNER_ARRIVAL_DWELL_V1 = 10;

function vp3_phone_owner_arrival_install_v1(PDO $pdo,string $options):void
{
    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Install owner arrivals outside transactions.');
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_owner_arrival_state_v1 (
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,share_ref CHAR(32) NOT NULL,
        credential_hash CHAR(64) NOT NULL,generation BIGINT NOT NULL,zone_state VARCHAR(12) NOT NULL,
        target_latitude DOUBLE NOT NULL,target_longitude DOUBLE NOT NULL,target_accuracy DOUBLE NOT NULL,
        outside_latitude DOUBLE NULL,outside_longitude DOUBLE NULL,outside_accuracy DOUBLE NULL,
        last_owner_fix_at BIGINT NOT NULL,candidate_epoch BIGINT NULL,candidate_count SMALLINT NOT NULL DEFAULT 0,
        visit_number BIGINT NOT NULL DEFAULT 0,PRIMARY KEY(owner_user_id,device_id),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_owner_arrival_events_v1 (
        arrival_ref CHAR(32) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,
        share_ref CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,generation BIGINT NOT NULL,
        visit_number BIGINT NOT NULL,arrived_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,device_id,share_ref,generation,visit_number),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_owner_arrival_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT owner_user_id,device_id,share_ref,credential_hash,generation,zone_state,target_latitude,target_longitude,target_accuracy,outside_latitude,outside_longitude,outside_accuracy,last_owner_fix_at,candidate_epoch,candidate_count,visit_number FROM vp3_phone_owner_arrival_state_v1 WHERE 1=0');
        $pdo->query('SELECT arrival_ref,owner_user_id,device_id,share_ref,credential_hash,generation,visit_number,arrived_epoch,expires_epoch FROM vp3_phone_owner_arrival_events_v1 WHERE 1=0');return true;
    }catch(PDOException){return false;}
}

function vp3_phone_owner_arrival_distance_v1(float $a,float $b,float $c,float $d):float
{
    $x=sin(deg2rad($a-$c)/2)**2+cos(deg2rad($a))*cos(deg2rad($c))*sin(deg2rad($b-$d)/2)**2;
    return 12742000*asin(sqrt(max(0.0,min(1.0,$x))));
}

function vp3_phone_owner_arrival_clear_v1(PDO $pdo,array $d,bool $events=false,?string $share=null,bool $holderOnly=false):void
{
    if(!vp3_phone_owner_arrival_ready_v1($pdo))return;
    $where='owner_user_id=? AND device_id=?';$args=[(int)$d['owner_user_id'],$d['id']];
    if($share!==null){$where.=' AND share_ref=?';$args[]=$share;}
    if($holderOnly)$where.=' AND generation<>0';
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_arrival_state_v1 WHERE '.$where,$args);
    if($events)vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_arrival_events_v1 WHERE '.$where,$args);
}

function vp3_phone_owner_arrival_state_v1(PDO $pdo,array $d):?array
{
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_arrival_state_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}

function vp3_phone_owner_arrival_inputs_v1(array $d,array $owner,int $now,?array $destination=null):bool
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now||($destination===null&&(!$d['allow_location']||$d['location_state']!=='live'))
        ||$owner['state']!=='active'||(int)$owner['expires_epoch']<=$now||((int)($owner['ends_epoch']??0)>0&&(int)$owner['ends_epoch']<=$now)||!hash_equals($d['token_hash'],$owner['credential_hash']))return false;
    // A saved place is a fixed target. Only the moving readings require a fresh fix.
    if($destination!==null)$destination['fix_at']=$now;
    foreach([$destination??$d,$owner] as $point){
        if($point['fix_at']===null||(int)$point['fix_at']<=$now-VP3_PHONE_OWNER_ARRIVAL_FRESH_V1||(int)$point['fix_at']>$now+5)return false;
        foreach(['latitude'=>[-90,90],'longitude'=>[-180,180],'accuracy'=>[0,50]] as $key=>$range){
            if(!is_numeric($point[$key]??null)||!is_finite((float)$point[$key])||(float)$point[$key]<$range[0]||(float)$point[$key]>$range[1])return false;
        }
    }
    return true;
}

/** Only a newly accepted OWNER reading may advance this detector. Holder fixes
 * and ordinary polls cannot manufacture an owner arrival. The caller owns the
 * existing account/device transaction, including the notification source write.
 */
function vp3_phone_owner_arrival_observe_v1(PDO $pdo,array $d,array $owner,int $now):void
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Owner arrivals require the device transaction.');
    if(!vp3_phone_owner_arrival_ready_v1($pdo))return;
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_arrival_events_v1 WHERE owner_user_id=? AND device_id=? AND expires_epoch<=?',[(int)$d['owner_user_id'],$d['id'],$now]);
    $trip=vp3_phone_owner_trip_ready_v1($pdo)?vp3_phone_owner_trip_row_v1($pdo,$d):null;
    if(($trip['share_ref']??null)===$owner['share_ref']&&vp3_phone_trip_stop_active_v1($pdo,$trip['trip_ref']))return;
    $destination=($trip['share_ref']??null)===$owner['share_ref']?vp3_phone_trip_target_v1($pdo,$d,$trip,vp3_phone_trip_controls_row_v1($pdo,$trip['trip_ref'])):null;
    if(($destination!==null&&!isset($destination['latitude']))||!vp3_phone_owner_arrival_inputs_v1($d,$owner,$now,$destination)){
        vp3_phone_owner_arrival_clear_v1($pdo,$d);return;
    }
    $target=$destination??$d;
    // Zero reserves evidence for a fixed destination, independent of holder GPS consent.
    $generation=$destination!==null?0:(int)$d['generation'];
    $s=vp3_phone_owner_arrival_state_v1($pdo,$d);$at=(int)$owner['fix_at'];
    if($s&&($s['share_ref']!==$owner['share_ref']||(int)$s['generation']!==$generation||!hash_equals($s['credential_hash'],$d['token_hash']))){
        vp3_phone_owner_arrival_clear_v1($pdo,$d);$s=null;
    }
    if($s&&$at<=(int)$s['last_owner_fix_at'])return;
    if($s&&($at-(int)$s['last_owner_fix_at']>VP3_PHONE_OWNER_ARRIVAL_FRESH_V1
        ||vp3_phone_owner_arrival_distance_v1((float)$target['latitude'],(float)$target['longitude'],(float)$s['target_latitude'],(float)$s['target_longitude'])>max(50.0,(float)$target['accuracy']+(float)$s['target_accuracy']+25))){
        // A changed destination or interrupted observation needs a new baseline.
        vp3_phone_owner_arrival_clear_v1($pdo,$d);$s=null;
    }
    if(!$s)$s=['owner_user_id'=>(int)$d['owner_user_id'],'device_id'=>$d['id'],'share_ref'=>$owner['share_ref'],'credential_hash'=>$d['token_hash'],
        'generation'=>$generation,'zone_state'=>'unknown','target_latitude'=>$target['latitude'],'target_longitude'=>$target['longitude'],'target_accuracy'=>$target['accuracy'],
        'outside_latitude'=>null,'outside_longitude'=>null,'outside_accuracy'=>null,'last_owner_fix_at'=>0,'candidate_epoch'=>null,'candidate_count'=>0,
        'visit_number'=>(int)vp3_phone_sql_v1($pdo,'SELECT COALESCE(MAX(visit_number),0) FROM vp3_phone_owner_arrival_events_v1 WHERE owner_user_id=? AND device_id=? AND share_ref=? AND generation=?',[(int)$d['owner_user_id'],$d['id'],$owner['share_ref'],$generation])->fetchColumn()];
    $distance=vp3_phone_owner_arrival_distance_v1((float)$target['latitude'],(float)$target['longitude'],(float)$owner['latitude'],(float)$owner['longitude']);
    $margin=(float)$target['accuracy']+(float)$owner['accuracy'];
    $zone=$distance+$margin<=VP3_PHONE_OWNER_ARRIVAL_ENTER_V1?'inside':($distance-$margin>=VP3_PHONE_OWNER_ARRIVAL_EXIT_V1?'outside':'unknown');
    $arrived=false;
    if($zone==='outside'){
        $s['zone_state']='outside';$s['outside_latitude']=$owner['latitude'];$s['outside_longitude']=$owner['longitude'];$s['outside_accuracy']=$owner['accuracy'];$s['candidate_epoch']=null;$s['candidate_count']=0;
    }elseif($zone==='inside'&&$s['zone_state']==='outside'){
        $movement=vp3_phone_owner_arrival_distance_v1((float)$s['outside_latitude'],(float)$s['outside_longitude'],(float)$owner['latitude'],(float)$owner['longitude']);
        if($movement>(float)$s['outside_accuracy']+(float)$owner['accuracy']+25){
            if($s['candidate_epoch']===null||$at-(int)$s['last_owner_fix_at']>20){$s['candidate_epoch']=$at;$s['candidate_count']=1;}
            else $s['candidate_count']++;
            if($s['candidate_count']>=2&&$at-(int)$s['candidate_epoch']>=VP3_PHONE_OWNER_ARRIVAL_DWELL_V1){
                $s['zone_state']='inside';$s['visit_number']++;$s['candidate_epoch']=null;$s['candidate_count']=0;$arrived=true;
            }
        }else{$s['candidate_epoch']=null;$s['candidate_count']=0;}
    }else{
        $s['candidate_epoch']=null;$s['candidate_count']=0;
        if($zone==='inside'&&$s['zone_state']==='unknown')$s['zone_state']='inside';
    }
    $s['last_owner_fix_at']=$at;
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_arrival_state_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
    $columns=implode(',',array_keys($s));
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_owner_arrival_state_v1('.$columns.') VALUES('.implode(',',array_fill(0,count($s),'?')).')',array_values($s));
    if(!$arrived)return;
    $ref=bin2hex(random_bytes(16));$expiry=$now+600;
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_owner_arrival_events_v1(arrival_ref,owner_user_id,device_id,share_ref,credential_hash,generation,visit_number,arrived_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?,?)',
        [$ref,(int)$d['owner_user_id'],$d['id'],$owner['share_ref'],$d['token_hash'],$generation,$s['visit_number'],$now,$expiry]);
    if(!function_exists('vp3_phone_owner_trip_arrived_v1')||!vp3_phone_owner_trip_arrived_v1($pdo,$d,$owner,$ref,$now))vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'owner_arrival','id'=>$ref,'revision'=>1,'expires_epoch'=>$expiry],$now);
}

/** A confirmed arrival is a short-lived receipt, not ongoing GPS access. It can
 * finish delivery after the sender closes their page. Holder withdrawal, device
 * revocation, expiry and installation changes still fence the exact receipt.
 */
function vp3_phone_owner_arrival_source_v1(PDO $pdo,array $d,array $source,int $now,?string $destinationShare=null):bool
{
    if(!vp3_phone_owner_arrival_ready_v1($pdo)||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now||($destinationShare===null&&(!$d['allow_location']||$d['location_state']!=='live'))
        ||($source['revision']??null)!==1||!is_string($source['id']??null)||preg_match('/^[a-f0-9]{32}$/D',$source['id'])!==1)return false;
    $sql='SELECT 1 FROM vp3_phone_owner_arrival_events_v1 WHERE owner_user_id=? AND device_id=? AND arrival_ref=? AND credential_hash=? AND generation=? AND expires_epoch=? AND expires_epoch>?';
    $args=[(int)$d['owner_user_id'],$d['id'],$source['id'],$d['token_hash'],$destinationShare!==null?0:(int)$d['generation'],$source['expires_epoch']??0,$now];
    if($destinationShare!==null){$sql.=' AND share_ref=?';$args[]=$destinationShare;}
    return (bool)vp3_phone_sql_v1($pdo,$sql,$args)->fetchColumn();
}

function vp3_phone_owner_arrival_view_v1(PDO $pdo,array $d,int $now):array
{
    $out=['ready'=>vp3_phone_owner_arrival_ready_v1($pdo),'state'=>'waiting_owner','arrived_epoch'=>0,'radius_metres'=>VP3_PHONE_OWNER_ARRIVAL_ENTER_V1];
    if(!$out['ready']||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now)return $out;
    if(!$d['allow_location']||$d['location_state']!=='live'){$out['state']='phone_location_off';return $out;}
    $owner=vp3_phone_owner_location_row_v1($pdo,$d);$where='';$args=[(int)$d['owner_user_id'],$d['id'],$d['token_hash'],(int)$d['generation'],$now];
    if($owner&&$owner['state']==='active'){$where=' AND share_ref=?';$args[]=$owner['share_ref'];}
    $q=vp3_phone_sql_v1($pdo,'SELECT arrived_epoch FROM vp3_phone_owner_arrival_events_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND generation=? AND expires_epoch>?'.$where.' ORDER BY arrived_epoch DESC,arrival_ref DESC LIMIT 1',$args);
    $out['arrived_epoch']=(int)$q->fetchColumn();$q->closeCursor();
    if($out['arrived_epoch']>0)$out['state']='arrived';
    if(!$owner||$owner['state']!=='active'||(int)$owner['expires_epoch']<=$now)return $out;
    if(!vp3_phone_owner_arrival_inputs_v1($d,$owner,$now)){if(!$out['arrived_epoch'])$out['state']='waiting_accuracy';return $out;}
    $s=vp3_phone_owner_arrival_state_v1($pdo,$d);
    if(!$out['arrived_epoch'])$out['state']=$s&&$s['share_ref']===$owner['share_ref']&&$s['zone_state']==='inside'?'already_nearby':($s&&$s['candidate_epoch']!==null?'confirming':'watching');
    return $out;
}
