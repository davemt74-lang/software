<?php
declare(strict_types=1);

/** Explicit account-owned preferences and credential-bound confirmations. */
function vp3_location_memory_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_location_memory_v1 (
        memory_ref CHAR(32) NOT NULL PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, kind VARCHAR(12) NOT NULL,
        device_id CHAR(32) NULL, credential_hash CHAR(64) NULL, trip_ref CHAR(32) NOT NULL DEFAULT '',
        source_ref VARCHAR(40) NOT NULL DEFAULT '', label VARCHAR(100) NOT NULL DEFAULT '',
        cuisines_json VARCHAR(500) NOT NULL DEFAULT '[]', created_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,kind,trip_ref,source_ref),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
}

function vp3_location_memory_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_location_memory_v1');
}

function vp3_location_memory_cuisines_v1(mixed $raw):array
{
    $values=is_string($raw)?explode(';',strtolower($raw)):(is_array($raw)?$raw:[]);
    $out=[];
    foreach($values as $value){
        if(!is_string($value))continue;
        $value=trim($value);
        if(preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/D',$value))$out[$value]=true;
        if(count($out)>=6)break;
    }
    return array_keys($out);
}

function vp3_location_memory_clear_v1(PDO $pdo,array $d):void
{
    if(vp3_location_memory_ready_v1($pdo))vp3_phone_sql_v1($pdo,'DELETE FROM vp3_location_memory_v1 WHERE owner_user_id=? AND device_id=?',
        [(int)$d['owner_user_id'],$d['id']]);
}

function vp3_location_memory_prune_v1(PDO $pdo,array $d):void
{
    if(!vp3_location_memory_ready_v1($pdo))return;
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_location_memory_v1 WHERE owner_user_id=? AND device_id=?
        AND trip_ref NOT IN (SELECT trip_ref FROM vp3_phone_trip_history_v1 WHERE owner_user_id=? AND device_id=?)
        AND trip_ref NOT IN (SELECT trip_ref FROM vp3_phone_owner_trips_v1 WHERE owner_user_id=? AND device_id=?)',
        [(int)$d['owner_user_id'],$d['id'],(int)$d['owner_user_id'],$d['id'],(int)$d['owner_user_id'],$d['id']]);
}

/** Read the current source, so expired, forgotten, and rotated memories also disappear from Chat. */
function vp3_location_memory_rows_v1(PDO $pdo,int $owner,string $kind,int $now,array $refs=[]):array
{
    if(!vp3_location_memory_ready_v1($pdo))return [];
    $fields='m.memory_ref,m.kind,m.trip_ref,m.source_ref,m.label,m.created_epoch';
    $args=[];$order='m.created_epoch DESC,m.memory_ref DESC';
    if(in_array($kind,['visit','summary'],true)){
        $order='COALESCE(h.ended_epoch,m.created_epoch) DESC,m.created_epoch DESC,m.memory_ref DESC';
        if(!vp3_phone_trip_history_ready_v1($pdo)||!vp3_phone_owner_trip_ready_v1($pdo))return [];
        $sql="SELECT $fields,h.destination_label,h.started_epoch,h.ended_epoch
            FROM vp3_location_memory_v1 m JOIN vp3_phone_devices_v1 d ON d.owner_user_id=m.owner_user_id AND d.id=m.device_id
                AND d.token_hash=m.credential_hash AND d.device_status='approved' AND d.expires_at>?
            LEFT JOIN vp3_phone_trip_history_v1 h ON h.trip_ref=m.trip_ref AND h.owner_user_id=m.owner_user_id AND h.device_id=m.device_id
                AND h.credential_hash=m.credential_hash
            LEFT JOIN vp3_phone_owner_trips_v1 t ON t.trip_ref=m.trip_ref AND t.owner_user_id=m.owner_user_id AND t.device_id=m.device_id
                AND t.credential_hash=m.credential_hash AND t.state IN ('on_my_way','nearby','arrived')
            WHERE (h.ended_epoch>? OR (h.trip_ref IS NULL AND t.trip_ref IS NOT NULL AND m.kind='visit'))";
        $args=[$now,$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400];
    }else{
        $sql="SELECT $fields,NULL destination_label,NULL started_epoch,NULL ended_epoch
            FROM vp3_location_memory_v1 m WHERE m.device_id IS NULL";
    }
    $sql.=' AND m.owner_user_id=? AND m.kind=?';
    array_push($args,$owner,$kind);
    if($refs){
        $sql.=' AND m.memory_ref IN ('.implode(',',array_fill(0,count($refs),'?')).')';
        array_push($args,...$refs);
    }
    return vp3_phone_sql_v1($pdo,$sql.' ORDER BY '.$order.' LIMIT 100',$args)->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_location_memory_view_v1(PDO $pdo,int $owner,int $now):array
{
    return ['ready'=>vp3_location_memory_ready_v1($pdo),
        'saved'=>vp3_location_memory_rows_v1($pdo,$owner,'saved',$now),
        'preferences'=>vp3_location_memory_rows_v1($pdo,$owner,'preference',$now),
        'visits'=>vp3_location_memory_rows_v1($pdo,$owner,'visit',$now),
        'summaries'=>vp3_location_memory_rows_v1($pdo,$owner,'summary',$now)];
}

function vp3_location_memory_hints_v1(PDO $pdo,int $owner):array
{
    if(!vp3_location_memory_ready_v1($pdo))return [];
    $rows=vp3_phone_sql_v1($pdo,"SELECT kind,source_ref,cuisines_json FROM vp3_location_memory_v1
        WHERE owner_user_id=? AND device_id IS NULL AND kind IN ('saved','preference') ORDER BY created_epoch DESC LIMIT 100",[$owner])->fetchAll(PDO::FETCH_ASSOC);
    $out=['places'=>[],'cuisines'=>[]];
    foreach($rows as $row){
        $out['places'][$row['source_ref']]=true;
        if($row['kind']==='preference'){
            foreach(vp3_location_memory_cuisines_v1(json_decode($row['cuisines_json'],true)) as $cuisine)$out['cuisines'][$cuisine]=true;
        }
    }
    return $out;
}

/** Reorder eligible results without changing the route and detour gates. */
function vp3_location_memory_rank_v1(array $places,array $hints):array
{
    if(!$hints)return $places;
    $weight=static function(array $place)use($hints):int{
        if(isset($hints['places'][$place['id']]))return 2;
        return (int)(bool)array_intersect_key($hints['cuisines'],array_fill_keys($place['cuisines']??[],true));
    };
    usort($places,static fn(array $a,array $b):int=>$weight($b)<=>$weight($a));
    return $places;
}

function vp3_location_memory_write_v1(PDO $pdo,int $owner,array $input,int $now):void
{
    $action=$input['choice']??null;
    $id=$input['device_id']??null;$ref=$input['trip_ref']??null;
    $stop=$input['stop_id']??null;$saved=$input['saved_ref']??null;
    unset($input['request_id']);
    if($action==='forget'){
        if(count($input)!==2||!vp3_phone_trip_controls_ref_v1($input['memory_ref']??null))throw new RuntimeException('Choose a memory to forget.',422);
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_location_memory_v1 WHERE owner_user_id=? AND memory_ref=?',[$owner,$input['memory_ref']]);
        return;
    }
    $kind=match($action){'save'=>'saved','prefer'=>'preference','visit'=>'visit','remember'=>'summary',default=>null};
    $summary=$kind==='summary';
    if(!$kind||count($input)!==($summary?3:4)||!vp3_phone_trip_controls_ref_v1($id)||!vp3_phone_trip_controls_ref_v1($ref)
        ||(!$summary&&!($saved===null&&is_string($stop)&&preg_match('/^(?:node|way|relation):[1-9][0-9]{0,18}$/D',$stop))
            &&!($kind==='visit'&&$stop===null&&vp3_phone_trip_controls_ref_v1($saved))))
        throw new RuntimeException('Choose the trip or stop to remember.',422);
    $d=vp3_phone_row_v1($pdo,$owner,$id);
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('Phone connection unavailable.',403);
    $label='';$cuisines=[];$source='';
    if($summary){
        $archive=vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_trip_history_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND trip_ref=? AND ended_epoch>?',
            [$owner,$id,$d['token_hash'],$ref,$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400])->fetchColumn();
        if(!$archive)throw new RuntimeException('This completed trip is no longer available.',409);
    }else{
        $trip=vp3_phone_owner_trip_row_v1($pdo,$d);$point=vp3_phone_owner_location_row_v1($pdo,$d);
        if(!$trip||$trip['trip_ref']!==$ref||!in_array($trip['state'],['on_my_way','nearby','arrived'],true)
            ||!hash_equals($trip['credential_hash'],$d['token_hash'])||!$point||$point['share_ref']!==$trip['share_ref']
            ||!vp3_phone_owner_trip_current_share_v1($point,$d,$now,true))throw new RuntimeException('This trip changed.',409);
        if($saved!==null){
            $listed=vp3_phone_sql_v1($pdo,"SELECT source_ref,label FROM vp3_location_memory_v1
                WHERE owner_user_id=? AND kind='saved' AND device_id IS NULL AND memory_ref=?",[$owner,$saved])->fetch(PDO::FETCH_ASSOC);
            if(!$listed)throw new RuntimeException('This saved stop changed.',409);
            $source=$listed['source_ref'];$label=$listed['label'];
        }else{
            $controls=vp3_phone_trip_controls_row_v1($pdo,$ref);
            $current=$trip+['destination'=>vp3_phone_trip_target_v1($pdo,$d,$trip,$controls)];
            $view=vp3_phone_drive_view_v1($pdo,$d,$current,$point,$now);
            $listed=null;
            foreach($view['stops']??[] as $candidate)if(($candidate['id']??null)===$stop){$listed=$candidate;break;}
            if(!$listed)throw new RuntimeException('This suggested stop changed. Review the current options.',409);
            $source=$stop;$label=$listed['name'];
            if($kind==='preference')$cuisines=vp3_location_memory_cuisines_v1($listed['cuisines']??[]);
        }
    }
    vp3_location_memory_store_v1($pdo,$owner,$d,$kind,$ref,$source,$label,$cuisines,$now);
}

function vp3_location_memory_store_v1(PDO $pdo,int $owner,array $d,string $kind,string $ref,string $source,string $label,array $cuisines,int $now):void
{
    $tripBound=in_array($kind,['visit','summary'],true);
    $key=[$owner,$kind,$tripBound?$ref:'',$source];
    $exists=vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_location_memory_v1 WHERE owner_user_id=? AND kind=? AND trip_ref=? AND source_ref=?',$key)->fetchColumn();
    if($exists)return;
    $count=(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_location_memory_v1 WHERE owner_user_id=? AND kind=? AND trip_ref=?',
        array_slice($key,0,3))->fetchColumn();
    if($count>=($kind==='visit'?10:100))throw new RuntimeException('Forget an older memory before adding another.',409);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_location_memory_v1 (memory_ref,owner_user_id,kind,trip_ref,source_ref,device_id,credential_hash,label,cuisines_json,created_epoch)
        VALUES (?,?,?,?,?,?,?,?,?,?)',[bin2hex(random_bytes(16)),...$key,$tripBound?$d['id']:null,$tripBound?$d['token_hash']:null,$label,json_encode($cuisines,JSON_THROW_ON_ERROR),$now]);
}

function vp3_location_memory_owner_v1(PDO $pdo,int $owner,string $action,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$action,$input):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $now=time();
        if($action==='location_memory_write'){
            if(!vp3_location_memory_ready_v1($pdo)||!vp3_phone_trip_history_ready_v1($pdo))
                throw new RuntimeException('Run Database Upgrade to use Location memory.',503);
            vp3_location_memory_write_v1($pdo,$owner,$input,$now);
        }
        return ['location_memory'=>vp3_location_memory_view_v1($pdo,$owner,$now)];
    });
}
