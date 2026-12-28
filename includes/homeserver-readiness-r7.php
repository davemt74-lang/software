<?php
declare(strict_types=1);

/**
 * Fixed identifiers only. No row values, DDL, repair, pairing or remote requests.
 * A read-only feature report does not grant authority to run the feature.
 */
function homeserver_readiness_contract_r7(): array
{
    // '=' denotes an exact unique key. Index names vary across legacy installs.
    $tokens = ['user_id,token_hash,token_enc,token_prefix,status,provisioned_at,last_used_at,created_at,updated_at',
        '=user_id','=token_hash'];
    $receipts = ['id,user_id,operation,idempotency_key,response_json,created_at,updated_at',
        '=id','=user_id,operation,idempotency_key'];
    $grants = ['user_id,connector,revision,binding,state,updated_at','=user_id,connector'];
    return [
        'connection'=>[
            'homeserver_connections'=>[
                'user_id,device_id,relay_token_enc,homeserver_token_enc,pending_request_id,pending_claim_token_enc,pending_code,status,installed_version,last_seen_at,last_checked_at,last_error,capabilities_json,created_at,updated_at',
                '=user_id','status,last_seen_at'],
        ],
        'updates'=>[
            'homeserver_releases'=>[
                'id,version,channel,release_notes,portable_name,portable_path,portable_sha256,portable_size,installer_name,installer_path,installer_sha256,installer_size,is_published,is_latest,created_by_user_id,published_at,created_at,updated_at',
                '=id','=version,channel','channel,is_published,is_latest,id'],
        ],
        'https'=>[
            'homeserver_https_sessions'=>[
                'user_id,device_id,session_token_hash,status,installed_version,capabilities_json,last_seen_at,created_at,updated_at',
                '=user_id','=device_id','=session_token_hash','status,last_seen_at'],
            'homeserver_https_requests'=>[
                'id,public_id,user_id,device_id,operation,payload_json,status,response_status,response_json,expires_at,delivered_at,completed_at,created_at,updated_at',
                '=id','=public_id','user_id,device_id,status,expires_at,id','status,updated_at,id'],
        ],
        'private_inference'=>[
            'homeserver_https_requests'=>['transient_context','transient_context,expires_at,id'],
        ],
        'sync'=>[
            'homeserver_workspace_snapshots_v1'=>['user_id,source,dataset,revision,body_json,byte_count,record_count,synced_at','=user_id,source,dataset'],
            'homeserver_workspace_assets_v1'=>['user_id,dataset,asset_id,revision,path,name,sha256,size_bytes,modified_at,record_key,field','=user_id,dataset,asset_id'],
            'homeserver_workspace_chunks_v1'=>['user_id,dataset,revision,byte_offset,chunk_base64,total_bytes,session_hash,updated_at','=user_id,dataset,byte_offset'],
        ],
        'scheduling'=>[
            'homeserver_connector_grants'=>$grants,
            'homeserver_scheduling_tokens'=>$tokens,
            'homeserver_scheduling_idempotency'=>[...$receipts,'created_at'],
        ],
        'commerce'=>[
            'homeserver_connector_grants'=>$grants,
            'homeserver_commerce_agent_tokens'=>$tokens,
            'homeserver_commerce_agent_idempotency'=>$receipts,
        ],
    ];
}

function homeserver_readiness_r7(PDO $pdo, ?string $onlyFeature=null): array
{
    $contract = homeserver_readiness_contract_r7();
    if ($onlyFeature !== null) {
        if (!isset($contract[$onlyFeature])) throw new InvalidArgumentException('Unknown HomeServer capability.');
        $contract = $onlyFeature === 'private_inference'
            ? ['https'=>$contract['https'],'private_inference'=>$contract['private_inference']]
            : [$onlyFeature=>$contract[$onlyFeature]];
    }
    $probes = $indexes = $features = $blocked = [];
    foreach ($contract as $feature=>$tables) {
        foreach ($tables as $table=>[$columns]) {
            // Zero-row reads also exercise SELECT privileges. Use a single
            // statement in the common case to limit status polling overhead.
            $probes[$table][$columns] = "SELECT 1 FROM (SELECT $columns FROM $table LIMIT 0) AS probe";
        }
    }
    $names = implode("','",array_keys($probes));
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new RuntimeException();
        $metadata = $pdo->query("SELECT s.TABLE_NAME,s.INDEX_NAME,s.NON_UNIQUE,s.COLUMN_NAME,s.SUB_PART,t.ENGINE
            FROM information_schema.STATISTICS s JOIN information_schema.TABLES t
              ON s.TABLE_SCHEMA=t.TABLE_SCHEMA AND s.TABLE_NAME=t.TABLE_NAME
            WHERE s.TABLE_SCHEMA=DATABASE() AND s.TABLE_NAME IN ('$names')
            ORDER BY s.TABLE_NAME,s.INDEX_NAME,s.SEQ_IN_INDEX");
        if (!$metadata) throw new RuntimeException();
        foreach ($metadata->fetchAll(PDO::FETCH_NUM) as [$table,$key,$multi,$column,$prefix,$engine]) {
            if ($engine !== 'InnoDB') continue;
            $indexes[$table][$key] ??= (int)$multi ? '' : '=';
            $indexes[$table][$key] .= ($prefix === null ? $column : '#').',';
        }
        $statements = [];
        foreach ($probes as $reads) foreach ($reads as $read) $statements[] = $read;
        $sql = implode(' UNION ALL ',$statements);
        try {
            if (!$pdo->query($sql)) throw new RuntimeException();
            $allReadable = true;
        } catch (Throwable) {
            $allReadable = false;
        }
        foreach ($contract as $feature=>$tables) {
            $reasons = [];
            foreach ($tables as $table=>$shape) {
                $columns = array_shift($shape);
                if (!$allReadable) {
                    try {
                        if (!$pdo->query($probes[$table][$columns])) throw new RuntimeException();
                    } catch (Throwable) {
                        $reasons[] = 'columns_or_read_access';
                    }
                }
                foreach ($shape as $required) {
                    if (!in_array($required.',',$indexes[$table] ?? [],true)) {
                        $reasons[] = 'index_or_engine';
                    }
                }
            }
            if ($feature === 'private_inference' && !$features['https']['ready']) $reasons[] = 'https_schema';
            if ($reasons) $blocked[] = $feature;
            $features[$feature] = ['ready'=>!$reasons,'blockers'=>array_values(array_unique($reasons))];
        }
    } catch (Throwable) {
        return homeserver_readiness_unavailable_r7();
    }
    return ['ready'=>!$blocked,'features'=>$features,'blockers'=>$blocked];
}

function homeserver_readiness_unavailable_r7(): array
{
    $names = array_keys(homeserver_readiness_contract_r7());
    return ['ready'=>false,'features'=>array_fill_keys($names,['ready'=>false,'blockers'=>['database_unavailable']]),
            'blockers'=>$names];
}

// Only safe feature identifiers and booleans leave the status endpoint.
function homeserver_readiness_public_r7(?PDO $pdo): array
{
    $report = $pdo ? homeserver_readiness_r7($pdo) : homeserver_readiness_unavailable_r7();
    return ['ready'=>$report['ready'],'features'=>array_map(static fn(array $item):bool=>$item['ready'],$report['features']),
            'blockers'=>$report['blockers']];
}
