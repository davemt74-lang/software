<?php
declare(strict_types=1);

function vp3_phone_places_schema_v1(PDO $pdo): void
{
    $options = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    // A named place belongs to the account independently of a device or retained trail.
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_places_v1 (
        owner_user_id INT UNSIGNED NOT NULL, id CHAR(32) NOT NULL,
        name VARCHAR(80) NOT NULL, name_hash CHAR(64) NOT NULL,
        latitude DOUBLE NOT NULL, longitude DOUBLE NOT NULL, accuracy DOUBLE NOT NULL,
        created_at BIGINT NOT NULL, favorite SMALLINT NOT NULL DEFAULT 0, PRIMARY KEY (owner_user_id,id),
        UNIQUE (owner_user_id,name_hash), FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    if (!schema_metadata_column_exists($pdo,'vp3_phone_places_v1','favorite')) {
        try {
            $pdo->exec('ALTER TABLE vp3_phone_places_v1 ADD COLUMN favorite SMALLINT NOT NULL DEFAULT 0');
        } catch (PDOException $error) {
            if (!schema_metadata_column_exists($pdo,'vp3_phone_places_v1','favorite')) throw $error;
        }
    }
}

function vp3_phone_places_ready_v1(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT owner_user_id,id,name,name_hash,latitude,longitude,accuracy,created_at FROM vp3_phone_places_v1 WHERE 1=0');
        return true;
    } catch (PDOException) {
        return false;
    }
}

/** Called on the locked device after checking its current holder credential and live generation. */
function vp3_phone_place_permission_v1(array &$row, array $input): void
{
    $allow = $input['allow_saved_places'] ?? null;
    $version = $input['place_permission_version'] ?? null;
    if (!is_bool($allow) || !is_int($version) || $version < 1) throw new RuntimeException('Check the saved places choice.', 422);
    if (!in_array($row['location_state'], ['waiting', 'live'], true)) throw new RuntimeException('Start sharing first.', 409);
    $current = (int)$row['place_permission_version'];
    $granted = (int)$row['places_generation'] === (int)$row['generation'];
    if ($version > $current || ($version !== $current && $granted !== $allow)) {
        throw new RuntimeException('The saved places choice has changed.', 409);
    }
    if ($granted === $allow) return;
    $row['places_generation'] = $allow ? (int)$row['generation'] : null;
    $row['place_permission_version'] = $current + 1;
}

function vp3_phone_place_name_v1(mixed $input): string
{
    if (!is_string($input) || !mb_check_encoding($input, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $input)) {
        throw new RuntimeException('Choose a place name using up to 80 characters.', 422);
    }
    $name = trim(preg_replace('/\s+/u', ' ', $input));
    if ($name === '' || mb_strlen($name, 'UTF-8') > 80) throw new RuntimeException('Choose a place name using up to 80 characters.', 422);
    return $name;
}

function vp3_phone_place_public_v1(array $row): array
{
    return [
        'id'=>$row['id'], 'name'=>$row['name'], 'latitude'=>(float)$row['latitude'],
        'longitude'=>(float)$row['longitude'], 'accuracy'=>(float)$row['accuracy'], 'created_at'=>(int)$row['created_at'],
        'favorite'=>(bool)($row['favorite']??false),
    ];
}

function vp3_phone_create_place_v1(
    PDO $pdo, int $owner, string $deviceId, array $input, string $placeId, string $name, int $now
): void {
    $row = vp3_phone_row_v1($pdo, $owner, $deviceId);
    vp3_phone_generation_v1($row, $input);
    $phone = vp3_phone_public_v1($row, $now);
    if (!$phone['allow_saved_places']) throw new RuntimeException('Enable Allow saved places on this phone while sharing.', 403);
    if ($phone['location_state'] !== 'live' || !isset($row['latitude'], $row['longitude'], $row['accuracy'], $phone['fix_at'])
        || $phone['fix_at'] > $now + 5) {
        throw new RuntimeException('Wait for a fresh location from this phone.', 409);
    }
    vp3_phone_insert_place_v1($pdo,$owner,$placeId,$name,$phone['latitude'],$phone['longitude'],$phone['accuracy'],$now);
}

function vp3_phone_insert_place_v1(
    PDO $pdo,int $owner,string $placeId,string $name,float $latitude,float $longitude,float $accuracy,int $now
): void {
    $nameHash = hash('sha256', mb_strtolower($name, 'UTF-8'));
    if (vp3_phone_sql_v1($pdo, 'SELECT id FROM vp3_phone_places_v1 WHERE owner_user_id=? AND name_hash=?', [$owner, $nameHash])->fetchColumn() !== false) {
        throw new RuntimeException('A saved place already uses that name.', 409);
    }
    vp3_phone_sql_v1($pdo, 'INSERT INTO vp3_phone_places_v1(owner_user_id,id,name,name_hash,latitude,longitude,accuracy,created_at)
        VALUES(?,?,?,?,?,?,?,?)', [$owner, $placeId, $name, $nameHash, $latitude, $longitude, $accuracy, $now]);
}

function vp3_phone_places_owner_v1(PDO $pdo, int $owner, string $action, array $input = []): array
{
    if ($owner < 1) throw new RuntimeException('Sign in to manage saved places.', 401);
    if (function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null) throw new RuntimeException('Account owner access required.',403);
    if (in_array($action,['save_destination','favorite_destination'],true)) {
        return vp3_phone_destination_write_v1($pdo,$owner,$action,$input);
    }
    if ($action === 'places') {
        return vp3_phone_transaction_v1($pdo, static function () use ($pdo, $owner): array {
            vp3_phone_account_v1($pdo, $owner, true);
            $ready=schema_metadata_column_exists($pdo,'vp3_phone_places_v1','favorite')
                &&schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','destination_place_id');
            $order=$ready?'favorite DESC,created_at DESC,id':'created_at DESC,id';
            $rows = vp3_phone_sql_v1($pdo, 'SELECT * FROM vp3_phone_places_v1 WHERE owner_user_id=? ORDER BY '.$order, [$owner]);
            return ['places'=>array_map('vp3_phone_place_public_v1', $rows->fetchAll(PDO::FETCH_ASSOC)), 'server_time'=>time(),
                'destinations_ready'=>$ready,'route_eta_ready'=>$ready&&vp3_phone_trip_route_ready_v1($pdo),
                'shortcuts_ready'=>$ready&&schema_metadata_table_exists($pdo,'vp3_phone_trip_shortcuts_v1'),'trip_shortcuts'=>vp3_phone_trip_shortcuts_v1($pdo,$owner)];
        });
    }
    if (!in_array($action, ['save_place', 'delete_place'], true)) throw new RuntimeException('Unknown saved place action.', 422);
    $request = $input['request_id'] ?? null;
    if (!is_string($request) || !preg_match('/^[a-zA-Z0-9_.:-]{12,100}$/D', $request)) throw new RuntimeException('An operation identifier is required.', 422);
    $save = $action === 'save_place';
    $id = $input[$save ? 'device_id' : 'place_id'] ?? null;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Choose a phone or saved place.', 422);
    $name = $save ? vp3_phone_place_name_v1($input['name'] ?? null) : null;
    $requestHash = hash('sha256', $request);
    $signature = hash('sha256', json_encode([$action, $id, $name, $save ? ($input['generation'] ?? null) : null], JSON_THROW_ON_ERROR));
    // Stable per-account ID associates the creation receipt with this one place, even after deletion.
    $placeId = $save ? substr(hash('sha256', "vp3-place-v1/$owner/$requestHash"), 0, 32) : $id;
    return vp3_phone_transaction_v1($pdo, static function () use ($pdo, $owner, $save, $id, $name, $input, $requestHash, $signature, $placeId): array {
        vp3_phone_account_v1($pdo, $owner, true);
        $now = time();
        $receipt = vp3_phone_sql_v1($pdo, 'SELECT signature FROM vp3_phone_requests_v1 WHERE owner_user_id=? AND request_hash=?'
            .vp3_phone_lock_v1($pdo), [$owner, $requestHash])->fetchColumn();
        if ($receipt !== false && !hash_equals((string)$receipt, $signature)) throw new RuntimeException('This operation identifier has already been used.', 409);
        $duplicate = $receipt !== false;
        if ($save) {
            if (!$duplicate) {
                vp3_phone_create_place_v1($pdo, $owner, $id, $input, $placeId, $name, $now);
            }
            $place = vp3_phone_sql_v1($pdo, 'SELECT * FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=?', [$owner, $placeId])->fetch(PDO::FETCH_ASSOC);
            if (!$place) throw new RuntimeException('This saved place was deleted.', 409);
            $result = ['place'=>vp3_phone_place_public_v1($place),'duplicate'=>$duplicate];
        } else {
            if (!$duplicate && vp3_phone_sql_v1($pdo, 'DELETE FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=?', [$owner, $placeId])->rowCount() !== 1) {
                throw new RuntimeException('Saved place unavailable.', 404);
            }
            if(!$duplicate&&schema_metadata_table_exists($pdo,'vp3_phone_trip_routes_v1')
                &&schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','destination_place_id')){
                $enabledRoute=vp3_phone_trip_route_controls_ready_v1($pdo)?'sharing_enabled=1 AND ':'';
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_routes_v1 WHERE '.$enabledRoute.'trip_ref IN
                    (SELECT trip_ref FROM vp3_phone_owner_trips_v1 WHERE owner_user_id=? AND destination_place_id=?)',[$owner,$placeId]);
                if(vp3_phone_trip_stop_ready_v1($pdo))
                    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_stops_v1 WHERE trip_ref IN
                        (SELECT trip_ref FROM vp3_phone_owner_trips_v1 WHERE owner_user_id=? AND destination_place_id=?)',[$owner,$placeId]);
            }
            $result = ['deleted'=>true,'duplicate'=>$duplicate];
        }
        if (!$duplicate) {
            vp3_phone_sql_v1($pdo, 'INSERT INTO vp3_phone_requests_v1(owner_user_id,request_hash,signature,device_id,expires_at,created_at)
                VALUES(?,?,?,?,?,?)', [$owner, $requestHash, $signature, $save ? $id : null, $now + VP3_PHONE_MAX_DAYS_V1 * 86400, $now]);
        }
        return $result;
    });
}

function vp3_phone_destination_write_v1(PDO $pdo,int $owner,string $action,array $input): array
{
    if (!schema_metadata_column_exists($pdo,'vp3_phone_places_v1','favorite')) {
        throw new RuntimeException('Run Database Upgrade to manage destinations.',503);
    }
    $favorite=$input['favorite']??null;
    $request=$input['request_id']??null;
    $save=$action==='save_destination';
    $fields=$save?['request_id','name','latitude','longitude','favorite']:['request_id','place_id','favorite'];
    if (array_diff(array_keys($input),$fields)||!is_bool($favorite)||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request)) {
        throw new RuntimeException('Check the destination details.',422);
    }
    $hash=hash('sha256',$request);
    $placeId=$save?substr(hash('sha256',"vp3-destination/$owner/$hash"),0,32):($input['place_id']??null);
    if (!is_string($placeId)||!preg_match('/^[a-f0-9]{32}$/D',$placeId)) throw new RuntimeException('Choose a saved destination.',422);
    $name=$save?vp3_phone_place_name_v1($input['name']??null):null;
    $latitude=$save?vp3_phone_number_v1($input['latitude']??null,-90,90):null;
    $longitude=$save?vp3_phone_number_v1($input['longitude']??null,-180,180):null;
    $signature=hash('sha256',json_encode([$action,$placeId,$name,$latitude,$longitude,$favorite],JSON_THROW_ON_ERROR));
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$placeId,$save,$name,$latitude,$longitude,$favorite,$hash,$signature): array {
        vp3_phone_account_v1($pdo,$owner,true);
        $receipt=vp3_phone_sql_v1($pdo,'SELECT signature FROM vp3_phone_requests_v1 WHERE owner_user_id=? AND request_hash=?',[$owner,$hash])->fetchColumn();
        if ($receipt!==false&&!hash_equals((string)$receipt,$signature)) throw new RuntimeException('This operation identifier has already been used.',409);
        if ($receipt===false) {
            $now=time();
            if ($save) vp3_phone_insert_place_v1($pdo,$owner,$placeId,$name,$latitude,$longitude,0,$now);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_places_v1 SET favorite=? WHERE owner_user_id=? AND id=?',[(int)$favorite,$owner,$placeId]);
            vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_requests_v1(owner_user_id,request_hash,signature,device_id,expires_at,created_at) VALUES(?,?,?,?,?,?)',
                [$owner,$hash,$signature,null,$now+86400,$now]);
        }
        $place=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=?',[$owner,$placeId])->fetch(PDO::FETCH_ASSOC);
        if (!$place) throw new RuntimeException('Saved destination unavailable.',404);
        return ['place'=>vp3_phone_place_public_v1($place),'duplicate'=>$receipt!==false];
    });
}

/** One explicit holder submission. Caller has locked the owning account and authenticated device. */
function vp3_phone_holder_save_place_v1(PDO $pdo,array $row,array $input,int $now): array
{
    if ($row['device_status'] !== 'approved' || !(bool)$row['holder_can_save_places']
        || ($input['device_id'] ?? null) !== $row['id']) throw new RuntimeException('This phone cannot add saved locations.',403);
    vp3_phone_generation_v1($row,$input);
    if (($input['holder_place_version'] ?? null) !== (int)$row['holder_place_version']) {
        throw new RuntimeException('Saved location permission changed.',409);
    }
    $name = vp3_phone_place_name_v1($input['name'] ?? null);
    $request = $input['request_id'] ?? null;
    if (!is_string($request) || !preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request)) throw new RuntimeException('Invalid operation identifier.',422);
    $latitude = vp3_phone_number_v1($input['latitude'] ?? null,-90,90);
    $longitude = vp3_phone_number_v1($input['longitude'] ?? null,-180,180);
    $accuracy = vp3_phone_number_v1($input['accuracy'] ?? null,0,40075000);
    $at = $input['fix_at'] ?? null;
    if (!is_int($at)) throw new RuntimeException('Invalid reading time.',422);
    $owner = (int)$row['owner_user_id'];
    $requestHash = hash('sha256',"phone-holder-place/{$row['id']}/$request");
    $placeId = substr(hash('sha256',"phone-holder-place/$owner/$requestHash"),0,32);
    $signature = hash('sha256',json_encode([$input['generation'],$input['holder_place_version'],$name,$latitude,$longitude,$accuracy,$at],JSON_THROW_ON_ERROR));
    $receipt = vp3_phone_sql_v1($pdo,'SELECT signature FROM vp3_phone_requests_v1 WHERE owner_user_id=? AND request_hash=?',
        [$owner,$requestHash])->fetchColumn();
    if ($receipt !== false) {
        if (!hash_equals((string)$receipt,$signature)) throw new RuntimeException('Operation identifier already used.',409);
        if (!vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=?',[$owner,$placeId])->fetchColumn()) {
            throw new RuntimeException('This saved place was deleted.',409);
        }
    } else {
        if ($at <= $now - VP3_PHONE_FRESH_SECONDS_V1 || $at > $now + 5) throw new RuntimeException('Wait for a fresh location from this phone.',422);
        vp3_phone_insert_place_v1($pdo,$owner,$placeId,$name,$latitude,$longitude,$accuracy,$now);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_requests_v1(owner_user_id,request_hash,signature,device_id,expires_at,created_at)
            VALUES(?,?,?,?,?,?)',[$owner,$requestHash,$signature,$row['id'],$row['expires_at'],$now]);
    }
    return ['saved_place'=>['id'=>$placeId,'name'=>$name],'duplicate'=>$receipt !== false];
}
