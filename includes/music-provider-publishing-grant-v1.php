<?php
declare(strict_types=1);

/** Additive upgrade. Streaming and selection do not depend on the publishing tables. */
function music_provider_publish_install(PDO $pdo): void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_provider_publish_grants_v1 (
        site_id CHAR(36) NOT NULL PRIMARY KEY, site_revision INTEGER NOT NULL, revision INTEGER NOT NULL,
        enabled INTEGER NOT NULL, grant_id CHAR(36) NOT NULL, authorized_by BIGINT NOT NULL, updated_ms BIGINT NOT NULL
    ){$tail}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_provider_publications_v1 (
        workspace_id BIGINT NOT NULL, site_id CHAR(36) NOT NULL, source_key CHAR(64) NOT NULL,
        source_revision CHAR(64) NOT NULL, audio_sha256 CHAR(64) NOT NULL, catalog_track_id BIGINT NOT NULL,
        recording_id CHAR(36) NOT NULL, asset_id CHAR(36) NOT NULL, grant_id CHAR(36) NOT NULL, created_ms BIGINT NOT NULL,
        PRIMARY KEY(site_id,source_key), UNIQUE(workspace_id,audio_sha256)
    ){$tail}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_provider_catalog_map_v1 (
        workspace_id BIGINT NOT NULL, site_id CHAR(36) NOT NULL, kind VARCHAR(8) NOT NULL,
        source_key CHAR(64) NOT NULL, catalog_id BIGINT NOT NULL, managed INTEGER NOT NULL,
        native_revision CHAR(64) NOT NULL, payload_hash CHAR(64) NOT NULL, cover_sha256 CHAR(64) NOT NULL,
        PRIMARY KEY(site_id,kind,source_key), UNIQUE(workspace_id,kind,catalog_id)
    ){$tail}");
    // Older releases have no album classification. Leave every existing value
    // and revision untouched until that release is deliberately synchronized.
    $columns=music_provider_v1_columns($pdo,'artist_catalog_albums_v181');
    foreach(['genre'=>120,'release_type'=>60] as $name=>$width){
        if(!in_array($name,$columns,true))$pdo->exec("ALTER TABLE artist_catalog_albums_v181 ADD COLUMN $name VARCHAR($width) NULL");
    }
    music_provider_publish_require_schema($pdo);
    if(!music_provider_catalog_sync_ready($pdo))music_provider_v1_error('schema_unavailable',503,'Check the catalog mapping upgrade.');
}

/** An older provider may still stream or accept the original upload format. */
function music_provider_catalog_sync_ready(PDO $pdo): bool
{
    $table='music_provider_catalog_map_v1';
    try{
        if(array_diff(['genre','release_type'],music_provider_v1_columns($pdo,'artist_catalog_albums_v181')))return false;
        if(array_diff(['workspace_id','site_id','kind','source_key','catalog_id','managed','native_revision','payload_hash','cover_sha256'],
            music_provider_v1_columns($pdo,$table)))return false;
        $keys=music_provider_v1_unique_keys($pdo,$table);
        return in_array(['site_id','kind','source_key'],$keys,true)&&in_array(['workspace_id','kind','catalog_id'],$keys,true);
    }catch(Throwable){return false;}
}

function music_provider_publish_schema_ready(PDO $pdo): bool
{
    try{
        $grants='music_provider_publish_grants_v1';
        $publications='music_provider_publications_v1';
        if(array_diff(['site_id','site_revision','revision','enabled','grant_id','authorized_by','updated_ms'],music_provider_v1_columns($pdo,$grants))
            ||array_diff(['workspace_id','site_id','source_key','source_revision','audio_sha256','catalog_track_id','recording_id','asset_id','grant_id','created_ms'],music_provider_v1_columns($pdo,$publications)))return false;
        $keys=music_provider_v1_unique_keys($pdo,$publications);
        return in_array(['site_id'],music_provider_v1_unique_keys($pdo,$grants),true)
            &&in_array(['site_id','source_key'],$keys,true)&&in_array(['workspace_id','audio_sha256'],$keys,true);
    }catch(Throwable){return false;}
}

function music_provider_publish_require_schema(PDO $pdo): void
{
    if(!music_provider_publish_schema_ready($pdo))music_provider_v1_error('schema_unavailable',503,
        'Run Database Upgrade in VP3 to enable song publishing. Streaming is unchanged.',['retryable'=>false]);
}

/** Only 'status' is safe to expose in a management response. Caller supplies the current site row. */
function music_provider_publish_state(PDO $pdo,array $site,int $now,bool $lock): array
{
    music_provider_publish_require_schema($pdo);
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM music_provider_publish_grants_v1 WHERE site_id=?'.$suffix);
    $q->execute([$site['site_id']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    // Reconnecting, moving, revoking or re-verifying a site changes this revision.
    $bound=$row&&(int)$row['site_revision']===(int)$site['revision'];
    $configured=$bound&&(int)$row['enabled']===1;
    $workspaceId=(int)$site['workspace_id'];
    $available=$site['environment']==='production'&&$site['status']==='active'&&music_connect_v2_active($pdo,$site,$lock)
        &&$now>=(int)$site['created_ms']&&$now<(int)$site['credential_expires_ms']
        &&music_provider_v1_manager($pdo,$workspaceId,(int)$site['creator_user_id'])!==null;
    $user=$configured&&$available?music_provider_v1_manager($pdo,$workspaceId,(int)$row['authorized_by']):null;
    return [
        'status'=>['site_id'=>$site['site_id'],'site_revision'=>(int)$site['revision'],'revision'=>$bound?(int)$row['revision']:0,
            'available'=>$available,'configured'=>$configured,'enabled'=>$user!==null],
        'grant'=>$user?['grant_id'=>$row['grant_id'],'user'=>$user]:null,
    ];
}

function music_provider_publish_status(PDO $pdo,array $site,int $now): array
{
    return music_provider_publish_state($pdo,$site,$now,false)['status'];
}

/** Call with an authenticated site. For a write, first lock the workspace in the same transaction. */
function music_provider_publish_grant(PDO $pdo,array $site,bool $lock=false): ?array
{
    if($lock&&!$pdo->inTransaction())throw new LogicException('Lock publishing access inside a workspace transaction.');
    $current=music_provider_v1_site($pdo,$site['site_id'],$lock);
    if(!$current||(int)$current['workspace_id']!==(int)$site['workspace_id']||(int)$current['revision']!==(int)$site['revision']
        ||!hash_equals($current['token_hash'],$site['token_hash']??''))return null;
    return music_provider_publish_state($pdo,$current,$site['_authorized_at_ms']??music_provider_v1_now(),$lock)['grant'];
}

/** Shared by explicit manager consent on connection and the signed-in site settings form. */
function music_provider_publish_set(PDO $pdo,array $site,int $userId,bool $enabled,int $now,?int $expectedRevision=null): array
{
    if(!$pdo->inTransaction())throw new LogicException('Manage publishing inside a workspace transaction.');
    $current=music_provider_v1_site($pdo,$site['site_id'],true);
    if(!$current||(int)$current['workspace_id']!==(int)$site['workspace_id']||(int)$current['revision']!==(int)$site['revision'])
        music_provider_v1_error('site_conflict',409,'This connection changed. Refresh the site before saving.');
    if(!music_provider_v1_manager($pdo,(int)$current['workspace_id'],$userId))
        music_provider_v1_error('forbidden',403,'Only a current workspace manager can change publishing.');
    $status=music_provider_publish_state($pdo,$current,$now,true)['status'];
    if($expectedRevision!==null&&$status['revision']!==$expectedRevision)
        music_provider_v1_error('site_conflict',409,'Publishing access changed. Refresh the site before saving.');
    if($enabled&&!$status['available'])
        music_provider_v1_error('connection_inactive',403,'Verify an active production site before enabling publishing.');
    if(!$enabled&&!$status['configured'])return $status;
    $pdo->prepare('DELETE FROM music_provider_publish_grants_v1 WHERE site_id=?')->execute([$status['site_id']]);
    $pdo->prepare('INSERT INTO music_provider_publish_grants_v1(site_id,site_revision,revision,enabled,grant_id,authorized_by,updated_ms) VALUES(?,?,?,?,?,?,?)')
        ->execute([$status['site_id'],$status['site_revision'],++$status['revision'],(int)$enabled,music_song_metadata_v1_uuid(),$userId,$now]);
    $status['enabled']=$status['configured']=$enabled;
    return $status;
}
