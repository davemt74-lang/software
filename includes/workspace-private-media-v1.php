<?php
declare(strict_types=1);

/** A workspace mirror is never an owner export or a player enrollment. */
function workspace_sync_reserved_path_v1(string $path): bool
{
    // Handle an extension hidden by a second extension, URL escaping, NTFS
    // stream syntax, or an older installation's private directory.
    for($i=0;$i<2&&str_contains($path,'%');++$i)$path=rawurldecode($path);
    $path=str_replace('\\','/',$path);
    return (bool)preg_match('~(?:^|/)(?:'
        .'private-r7|music-history-r7|gnm-owner-r7|gnm-packs-r7|worker-r7|vp3-vault|vp3-staging|vp3-owner|vp3-recovery|(?:unit|dispatch)\.private'
        .'|(?:unlock-secret|recovery-secret|test-secret|owner-receipt|vp3-receipt|owner-[a-f0-9]{32}-v[0-9]+)'
        .'(?: ?\([0-9]+\)| [0-9]+)?\.txt'
        .')(?:[. :/?#]|$)|\.vp3[bcutmplr]?(?:[. :/?#]|$)~i',$path);
}

function workspace_sync_private_bytes_v1(string $prefix): bool
{
    // Signed trust records may start directly with a canonical CBOR tuple.
    // Match the encoded array and first item only. Never unlock a package.
    return in_array(substr($prefix,0,4),['VP3M','VP3B','VP3P','VP3L','VP3U','VP3T','VP3R','VP3C'],true)
        ||str_starts_with($prefix,"\x84\x65trust")
        ||str_starts_with($prefix,"\x84\x6erecovery-proof")
        ||str_starts_with($prefix,"\x84\x71recovery-incident")
        ||(bool)preg_match('/^(?:\xEF\xBB\xBF)?[ \r\n\t]*VP3R\//',substr($prefix,0,64));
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
        'vp3retry','ownerretry','vp3listener','vp3unit','vp3secret','vp3owner','vp3recovery'],true);
}

function workspace_sync_private_table_v1(string $table): bool
{
    return (bool)preg_match('/(?:^|_)(?:vp3m|owned_music|vp3_(?:owned|player|album|grant|receipt|unit|dispatch|edition|vault|listener|license|recovery|retry|backup|enrollment|ownership|trust)|music_(?:owner|owned|license|grant|listener|unit|recovery|private|purchase)|private_(?:receipt|license|grant)|listener_(?:backup|secret|grant|receipt)|album_v3)(?:s?_|s?$)/iD',$table);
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
        $key=strtolower(str_replace(['-','_'],'',$field));
        if((in_array($key,['filetype','kind','contenttype','mime','mimetype','mediatype'],true)
            ||($key==='type'&&str_contains($value,'/')))&&
           in_array(strtolower(trim(explode(';',$value,2)[0],' .')),[
               'vp3','vp3b','vp3c','vp3u','vp3t','vp3m','vp3p','vp3l','vp3r','vp3_receipt','vp3_retry','owned_music',
               'application/vnd.vp3.receipt','application/vnd.vp3.retry'],true))return true;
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
