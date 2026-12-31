<?php
declare(strict_types=1);

/** A workspace mirror is never an owner export or a player enrollment. */
function workspace_sync_reserved_path_v1(string $path): bool
{
    // Handle an extension hidden by a second extension, URL escaping, NTFS
    // stream syntax, or an older installation's private directory.
    for($i=0;$i<2&&str_contains($path,'%');++$i)$path=rawurldecode($path);
    $path=str_replace('\\','/',$path);
    return (bool)preg_match('~(?:^|/)(?:private-r7|gnm-owner-r7|gnm-packs-r7|worker-r7|vp3-vault|vp3-staging|vp3-owner|vp3-recovery|(?:unit|dispatch)\.private|(?:unlock-secret|owner-receipt|vp3-receipt)\.txt)[. ]*(?:/|$)|\.vp3[butmpl]?(?:[. :/?#]|$)~i',$path);
}

function workspace_sync_private_bytes_v1(string $prefix): bool
{
    // A signed trust snapshot starts with the canonical CBOR tuple
    // ["trust", ...], not a VP3T header. Never parse or unlock a package.
    return in_array(substr($prefix,0,4),['VP3M','VP3B','VP3P','VP3L','VP3U','VP3T'],true)
        ||str_starts_with($prefix,"\x84\x65trust");
}

function workspace_sync_private_file_prefix_v1(string $prefix,int $size): bool
{
    return strlen($prefix)!==min($size,64)||workspace_sync_private_bytes_v1($prefix)
        || ($size===strlen($prefix)&&preg_match('/^[a-zA-Z0-9_-]{43}\r?\n?$/D',$prefix));
}

function workspace_sync_private_field_v1(string $field): bool
{
    $key=strtolower(str_replace(['-','_'],'',$field));
    return in_array($key,['listenerid','listenerbackup','listenersecret','listenergrant','listenerprivatekey',
        'devicegrant','ownersecret','ownerbackup','ownergrant','unlocksecret','recoverysecret',
        'recoverykey','purchaseproof','ownerreceipt','purchasereceipt','privatereceipt','privategrant','licensekey',
        'licensematerial','wrappedkey','trustsnapshot','vp3receipt','vp3grant','vp3backup','vp3license',
        'vp3listener','vp3unit','vp3secret','vp3owner','vp3recovery'],true);
}

function workspace_sync_private_table_v1(string $table): bool
{
    return (bool)preg_match('/(?:^|_)(?:vp3m|owned_music|vp3_(?:owned|player|album|grant|receipt|unit|dispatch|edition|vault|listener|license|recovery|backup|enrollment|ownership|trust)|music_(?:owner|owned|license|grant|listener|unit|recovery|private|purchase)|private_(?:receipt|license|grant)|listener_(?:backup|secret|grant|receipt)|album_v3)(?:s?_|s?$)/iD',$table);
}

/** Check structured metadata, before converting values into a JSON transport. */
function workspace_sync_private_value_v1(mixed $value,string $field='',int $level=0): bool
{
    if($level>32)return true;
    if($value!==null&&$value!==''&&workspace_sync_private_field_v1($field))return true;
    if(is_array($value)){
        // Feed and action acknowledgements also use receipt hashes. Retain
        // those and reject receipts attached to a private delivery.
        if(isset($value['receipt'])&&array_intersect(['listener','unit','edition','backup','unlock','recipient'],array_keys($value)))return true;
        foreach($value as $name=>$item)
            if(workspace_sync_private_value_v1($item,(string)$name,$level+1))return true;
    }elseif(is_string($value)){
        if(in_array($field,['file_type','kind','content_type'],true)&&
           in_array(strtolower(trim($value,' .')),['vp3','vp3b','vp3u','vp3t','vp3m','vp3p','vp3l','vp3_receipt','owned_music'],true))return true;
        if(workspace_sync_private_bytes_v1($value))return true;
        if((str_ends_with($field,'_json')||$field==='metadata'||str_starts_with($value,'{')||str_starts_with($value,'['))&&$value!==''){
            $nested=json_decode($value,true,32);
            if(is_array($nested)&&workspace_sync_private_value_v1($nested,'',$level+1))return true;
        }
        if(preg_match('/(?:path|filename|file_name|stored_name|original_name|name|title|uri|url|file|attachment|source_id)$/iD',$field)&&workspace_sync_reserved_path_v1($value))return true;
    }
    return false;
}

/** Only inspect local uploads. Do not trust the apparent suffix, an earlier
 * digest, an earlier projection or the calling device's asserted MIME type. */
function workspace_sync_private_upload_v1(string $path): bool
{
    if(workspace_sync_reserved_path_v1($path))return true;
    $absolute=workspace_sync_local_upload_v1($path);
    if($absolute===null)return false;
    if(workspace_sync_reserved_path_v1($absolute))return true;
    $prefix=@file_get_contents($absolute,false,null,0,64);
    $size=@filesize($absolute);
    return $prefix===false||$size===false||workspace_sync_private_file_prefix_v1($prefix,$size);
}

function workspace_sync_asset_path_v1(string $path): ?string
{
    return workspace_sync_private_upload_v1($path)?null:workspace_sync_local_upload_v1($path);
}

function workspace_sync_private_row_v1(array $row): bool
{
    if(workspace_sync_private_value_v1($row))return true;
    foreach($row as $field=>$value)
        if(is_string($value)&&str_ends_with((string)$field,'_path')&&workspace_sync_private_upload_v1($value))return true;
    return false;
}

/** Suppress descendants of excluded documents even if the registry sorted
 * their table before the parent and the descendant has no file path. */
function workspace_sync_public_records_v1(array $records,array $descriptors,array $hidden): array
{
    if(!$hidden)return $records;
    $links=[];
    foreach($descriptors as $d)if(isset($d[3])&&$d[3]==='id')$links[$d[0]]=[$d[1],$d[2]];
    do{
        $changed=false;
        foreach($records as $i=>$record){
            $table=$record['table'];
            if(!isset($links[$table]))continue;
            [$field,$parent]=$links[$table];
            if(isset($hidden[$parent][$record['data'][$field]??''])){
                $hidden[$table][$record['source_id']]=true;
                unset($records[$i]);
                $changed=true;
            }
        }
    }while($changed);
    return array_values($records);
}
