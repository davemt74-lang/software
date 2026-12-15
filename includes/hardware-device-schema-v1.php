<?php
declare(strict_types=1);

function vp3_device_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install connected devices outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $options=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $opaque=$mysql?'VARCHAR(80) COLLATE utf8mb4_bin':'VARCHAR(80)';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_connected_devices_v1 (
        id $opaque NOT NULL PRIMARY KEY,installation_id $opaque NOT NULL UNIQUE,owner_user_id INT UNSIGNED NOT NULL,
        owned_unit_id CHAR(36) NULL,active_unit_id CHAR(36) NULL UNIQUE,
        name VARCHAR(80) NOT NULL,profile VARCHAR(40) NOT NULL,kind VARCHAR(16) NOT NULL,
        state VARCHAR(16) NOT NULL,revision BIGINT NOT NULL DEFAULT 1,policy_revision BIGINT NOT NULL DEFAULT 1,
        permissions_json TEXT NOT NULL,credential_generation BIGINT NOT NULL DEFAULT 1,
        credential_hash CHAR(64) NULL UNIQUE,previous_hash CHAR(64) NULL UNIQUE,rotation_id $opaque NULL,rotation_until BIGINT NULL,rotation_fingerprint CHAR(64) NULL,
        session_id $opaque NULL,session_hash CHAR(64) NULL,session_until BIGINT NULL,
        session_request_id $opaque NULL,session_fingerprint CHAR(64) NULL,last_sequence BIGINT NOT NULL DEFAULT 0,
        last_seen_at BIGINT NULL,report_at BIGINT NULL,report_json TEXT NOT NULL,
        created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,
        UNIQUE(id,owner_user_id),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(owned_unit_id,owner_user_id) REFERENCES vp3_hardware_owned_units_v1(id,owner_user_id) ON DELETE RESTRICT
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_device_pairings_v1 (
        id $opaque NOT NULL PRIMARY KEY,code_hash CHAR(64) NOT NULL UNIQUE,verifier_hash CHAR(64) NOT NULL,
        profile VARCHAR(40) NOT NULL,kind VARCHAR(16) NOT NULL,state VARCHAR(16) NOT NULL,
        owner_user_id INT UNSIGNED NULL,device_id $opaque NULL,exchange_id $opaque NULL,
        created_at BIGINT NOT NULL,expires_at BIGINT NOT NULL,
        FOREIGN KEY(device_id) REFERENCES vp3_connected_devices_v1(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_device_limits_v1 (
        bucket CHAR(64) NOT NULL PRIMARY KEY,window_start BIGINT NOT NULL,attempts INT NOT NULL
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_device_events_v1 (
        id $opaque NOT NULL PRIMARY KEY,device_id $opaque NOT NULL,owner_user_id INT UNSIGNED NOT NULL,
        message_id $opaque NOT NULL,session_id $opaque NOT NULL,sequence BIGINT NOT NULL,
        fingerprint CHAR(64) NOT NULL,event_type VARCHAR(48) NOT NULL,summary VARCHAR(200) NOT NULL,
        observed_at BIGINT NOT NULL,received_at BIGINT NOT NULL,receipt_json TEXT NOT NULL,
        UNIQUE(device_id,message_id),UNIQUE(device_id,session_id,sequence),
        FOREIGN KEY(device_id,owner_user_id) REFERENCES vp3_connected_devices_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_device_commands_v1 (
        id $opaque NOT NULL PRIMARY KEY,device_id $opaque NOT NULL,owner_user_id INT UNSIGNED NOT NULL,
        request_id $opaque NOT NULL,fingerprint CHAR(64) NOT NULL,session_id $opaque NOT NULL,
        credential_generation BIGINT NOT NULL,policy_revision BIGINT NOT NULL,
        agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,nonce $opaque NOT NULL,
        text_value VARCHAR(512) NOT NULL,state VARCHAR(24) NOT NULL,
        created_at BIGINT NOT NULL,expires_at BIGINT NOT NULL,acknowledged_at BIGINT NULL,message_id BIGINT NULL,
        UNIQUE(owner_user_id,request_id),
        FOREIGN KEY(device_id,owner_user_id) REFERENCES vp3_connected_devices_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_product_codes_v5 (
        pairing_id $opaque PRIMARY KEY,serial_hash CHAR(64) NOT NULL,
        FOREIGN KEY(pairing_id) REFERENCES vp3_device_pairings_v1(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_product_profiles_v5 (
        label_id CHAR(36) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,unit_id CHAR(36) NOT NULL,
        revision BIGINT NOT NULL,name VARCHAR(64) NOT NULL,parts_json TEXT NOT NULL,alerts SMALLINT NOT NULL,
        phone_binding CHAR(64) NOT NULL,device_id $opaque UNIQUE,firmware VARCHAR(64),signals_json TEXT NOT NULL,
        FOREIGN KEY(unit_id,owner_user_id) REFERENCES vp3_hardware_owned_units_v1(id,owner_user_id) ON DELETE CASCADE,
        FOREIGN KEY(device_id) REFERENCES vp3_connected_devices_v1(id) ON DELETE SET NULL
    )".$options);
    $seq=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_product_history_v5 (
        seq $seq,unit_id CHAR(36) NOT NULL,owner_user_id INT UNSIGNED NOT NULL,serial VARCHAR(64) NOT NULL,
        kind VARCHAR(16) NOT NULL,event_type VARCHAR(32) NOT NULL,summary VARCHAR(320) NOT NULL,created_epoch BIGINT NOT NULL,
        FOREIGN KEY(unit_id,owner_user_id) REFERENCES vp3_hardware_owned_units_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    foreach([['vp3_product_history_v5','idx_product_history_v5','unit_id,seq'],
        ['vp3_connected_devices_v1','idx_device_owner_v1','owner_user_id,created_at'],
        ['vp3_device_events_v1','idx_device_events_v1','owner_user_id,device_id,received_at'],
        ['vp3_device_pairings_v1','idx_device_expiry_v1','expires_at'],
        ['vp3_device_commands_v1','idx_device_commands_v1','device_id,state,expires_at'],
        ['vp3_device_events_v1','idx_device_event_expiry_v1','received_at'],
        ['vp3_device_commands_v1','idx_device_command_expiry_v1','expires_at'],
        ['vp3_device_limits_v1','idx_device_limit_expiry_v1','window_start']] as [$table,$index,$columns]){
        if($mysql){$q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute([$table,$index]);if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$index.' ON '.$table.'('.$columns.')');}
        else $pdo->exec('CREATE INDEX IF NOT EXISTS '.$index.' ON '.$table.'('.$columns.')');
    }
}

function vp3_device_ready_v1(PDO $pdo,bool $coreOnly=false): bool
{
    // Probe every used column without DDL or row reads; partial upgrades fail closed.
    $tables=[
        'vp3_connected_devices_v1'=>'id,installation_id,owner_user_id,owned_unit_id,active_unit_id,name,profile,kind,state,revision,policy_revision,permissions_json,credential_generation,credential_hash,previous_hash,rotation_id,rotation_until,rotation_fingerprint,session_id,session_hash,session_until,session_request_id,session_fingerprint,last_sequence,last_seen_at,report_at,report_json,created_at,updated_at',
        'vp3_device_pairings_v1'=>'id,code_hash,verifier_hash,profile,kind,state,owner_user_id,device_id,exchange_id,created_at,expires_at',
        'vp3_device_limits_v1'=>'bucket,window_start,attempts',
        'vp3_device_events_v1'=>'id,device_id,owner_user_id,message_id,session_id,sequence,fingerprint,event_type,summary,observed_at,received_at,receipt_json',
        'vp3_device_commands_v1'=>'id,device_id,owner_user_id,request_id,fingerprint,session_id,credential_generation,policy_revision,agent_id,conversation_id,nonce,text_value,state,created_at,expires_at,acknowledged_at,message_id',
    ];
    if(!$coreOnly)$tables+=[
        'vp3_product_profiles_v5'=>'label_id,owner_user_id,unit_id,revision,name,parts_json,alerts,phone_binding,device_id,firmware,signals_json',
        'vp3_product_codes_v5'=>'pairing_id,serial_hash',
        'vp3_product_history_v5'=>'seq,unit_id,owner_user_id,serial,kind,event_type,summary,created_epoch'
    ];
    try{foreach($tables as $table=>$columns)if($pdo->query('SELECT '.$columns.' FROM '.$table.' WHERE 1=0')===false)return false;return true;}
    catch(PDOException){return false;}
}
