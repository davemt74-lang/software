<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-config-v1.php';
require_once __DIR__.'/hardware-builds-versions-v6.php';
require_once __DIR__.'/hardware-builds-production-schema-v3.php';
require_once __DIR__.'/hardware-builds-lab-v1.php';

/** Shared HTTP boundary used by the real endpoint and end-to-end fixtures. */
function vp3_hardware_http_request_v1(?PDO $pdo,?array $user,string $method,string $raw,string $expectedCsrf,bool $pageBound=true): array
{
    if ($method!=='POST') throw new RuntimeException('Use POST.',405);
    if (!$user) throw new RuntimeException('Sign in to manage your hardware builds.',401);
    if (strlen($raw)>65536) throw new RuntimeException('This build request is too large.',413);
    $object=json_decode($raw,false,24,JSON_THROW_ON_ERROR);
    if (!$object instanceof stdClass) throw new InvalidArgumentException('Enter a hardware build request.');
    $input=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
    if (!is_string($input['csrf_token']??null) || $expectedCsrf==='' || !hash_equals($expectedCsrf,$input['csrf_token'])) throw new RuntimeException('Refresh the page to restore this session.',419);
    unset($input['csrf_token']);
    if (!$pageBound) throw new RuntimeException('The workspace account changed. Refresh the page.',403);
    if (!$pdo) throw new RuntimeException('Hardware build storage is unavailable.',503);
    return vp3_hardware_request_v1($pdo,$user,$input);
}

function vp3_hardware_builds_install_v1(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Install Hardware Builds outside a transaction.');
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_builds_v1 (
        id CHAR(36) NOT NULL PRIMARY KEY,
        owner_user_id INT UNSIGNED NOT NULL,
        title VARCHAR(80) NOT NULL,
        data_json LONGTEXT NOT NULL,
        data_sha256 CHAR(64) NOT NULL,
        revision BIGINT NOT NULL DEFAULT 1,
        archived SMALLINT NOT NULL DEFAULT 0,
        reported_sdk_version VARCHAR(64) NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL,
        UNIQUE (id,owner_user_id),
        FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_sdk_events_v1 (
        id CHAR(36) NOT NULL PRIMARY KEY,
        build_id CHAR(36) NOT NULL,
        owner_user_id INT UNSIGNED NOT NULL,
        build_revision BIGINT NOT NULL,
        event_json TEXT NOT NULL,
        event_sha256 CHAR(64) NOT NULL,
        created_at BIGINT NOT NULL,
        FOREIGN KEY (build_id,owner_user_id) REFERENCES vp3_hardware_builds_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_plans_v2 (
        build_id CHAR(36) NOT NULL PRIMARY KEY,
        owner_user_id INT UNSIGNED NOT NULL,
        build_revision BIGINT NOT NULL,
        revision BIGINT NOT NULL,
        assumptions_json LONGTEXT NOT NULL,
        review_hash CHAR(64) NOT NULL,
        product_id CHAR(36) NULL UNIQUE,
        updated_at BIGINT NOT NULL,
        FOREIGN KEY (build_id,owner_user_id) REFERENCES vp3_hardware_builds_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_versions_v6 (
        build_id CHAR(36) NOT NULL,owner_user_id INT UNSIGNED NOT NULL,revision BIGINT NOT NULL,
        draft_json LONGTEXT NOT NULL,saved_at BIGINT NOT NULL,unit_cents BIGINT NULL,lot_size INT NULL,
        PRIMARY KEY(build_id,revision),FOREIGN KEY(build_id,owner_user_id) REFERENCES vp3_hardware_builds_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    vp3_production_schema_v3($pdo,$options);
    vp3_lab_install_v1($pdo,$options);
    if (!$mysql) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hardware_owner_v1 ON vp3_hardware_builds_v1(owner_user_id,archived,updated_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hardware_events_v1 ON vp3_hardware_sdk_events_v1(build_id,owner_user_id,build_revision)');
    } else {
        // CREATE TABLE already installed the owner-bound keys; indexes are explicit and repeatable.
        foreach (['vp3_hardware_builds_v1'=>['idx_hardware_owner_v1','owner_user_id,archived,updated_at'],
                  'vp3_hardware_sdk_events_v1'=>['idx_hardware_events_v1','build_id,owner_user_id,build_revision']] as $table=>[$name,$columns]) {
            $q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
            $q->execute([$table,$name]);
            if (!$q->fetchColumn()) $pdo->exec('CREATE INDEX '.$name.' ON '.$table.'('.$columns.')');
        }
    }
}

function vp3_hardware_builds_ready_v1(PDO $pdo,bool $estimates=true,bool $production=true): bool
{
    try {
        if ($pdo->query('SELECT id,owner_user_id,title,data_json,data_sha256,revision,archived,reported_sdk_version,created_at,updated_at FROM vp3_hardware_builds_v1 WHERE 1=0')===false) return false;
        if ($pdo->query('SELECT id,build_id,owner_user_id,build_revision,event_json,event_sha256,created_at FROM vp3_hardware_sdk_events_v1 WHERE 1=0')===false) return false;
        if ($pdo->query('SELECT build_id,owner_user_id,revision,draft_json,saved_at,unit_cents,lot_size FROM vp3_hardware_versions_v6 WHERE 1=0')===false)return false;
        if ($estimates && $pdo->query('SELECT build_id,owner_user_id,build_revision,revision,assumptions_json,review_hash,product_id,updated_at FROM vp3_hardware_plans_v2 WHERE 1=0')===false) return false;
        if ($estimates && $production && !vp3_production_ready_v3($pdo)) return false;
        if ($estimates && $production && !vp3_lab_ready_v1($pdo)) return false;
        return true;
    } catch (PDOException) { return false; }
}

function vp3_hardware_scope_v1(PDO $pdo, array $user): array
{
    if (!vp3_hardware_builds_enabled_v1()) throw new RuntimeException('Hardware Builds is disabled.',403);
    $owner=(int)($user['id']??0);
    if ($owner<1) throw new RuntimeException('Sign in to manage your hardware builds.',401);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);$live=$q->fetch(PDO::FETCH_ASSOC);
    if (!$live || empty($live['is_active'])) throw new RuntimeException('This account is unavailable.',403);
    $user=array_replace($user,$live);
    if (!has_permission('account.access',$user) || !has_permission('chat.access',$user)
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)) {
        throw new RuntimeException('Use your owner workspace to manage hardware builds.',403);
    }
    if (!vp3_hardware_builds_ready_v1($pdo,false)) throw new RuntimeException('Run Database Upgrade to enable Hardware Builds.',503);
    return $user;
}

function vp3_hardware_fields_v1(array $input, array $allowed): void
{
    if (array_diff(array_keys($input),$allowed)) throw new InvalidArgumentException('Unsupported hardware build fields.');
}

function vp3_hardware_text_v1(mixed $value, int $max, bool $required=false): string
{
    if (!is_string($value) || strlen($value)>$max*4 || preg_match('//u',$value)!==1
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)) throw new InvalidArgumentException('Enter valid hardware build text.');
    $value=trim($value);
    if (preg_match_all('/./us',$value)>$max || ($required && $value==='')) throw new InvalidArgumentException('Hardware build text is missing or too long.');
    return $value;
}

function vp3_hardware_id_v1(mixed $value): string
{
    if (!is_string($value) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD',$value)!==1) throw new InvalidArgumentException('Choose a valid build reference.');
    return strtolower($value);
}

function vp3_hardware_revision_v1(mixed $value): int
{
    if (!is_int($value) || $value<0 || $value>=9007199254740991) throw new InvalidArgumentException('Reload the current build revision.');
    return $value;
}

function vp3_hardware_dimension_v1(mixed $value): ?float
{
    if ($value===null) return null;
    if ((!is_int($value)&&!is_float($value)) || !is_finite((float)$value) || $value<.1 || $value>500) throw new InvalidArgumentException('Dimensions must be between 0.1 and 500 millimeters.');
    return round((float)$value,2);
}

/** Accept planning data only. Credentials, capabilities, verified state and firmware URLs are never writable here. */
function vp3_hardware_draft_v1(array $input): array
{
    vp3_hardware_fields_v1($input,['name','configuration','service_mode','custom_sdk_request','homeserver_required','homeserver_notes']);
    $name=vp3_hardware_text_v1($input['name']??null,80,true);
    $c=$input['configuration']??null;
    if (!is_array($c)) throw new InvalidArgumentException('Choose a hardware configuration.');
    vp3_hardware_fields_v1($c,['board','battery','speaker','lcd','camera','custom_name','custom_width_mm','custom_depth_mm','component_records','custom_components']);
    $catalog=vp3_hardware_catalog_v1();
    if (!is_string($c['board']??null) || !isset($catalog['boards'][$c['board']])
        || !is_string($c['battery']??null) || !isset($catalog['batteries'][$c['battery']])) throw new InvalidArgumentException('Choose a catalog board and battery.');
    foreach (['speaker','lcd','camera'] as $key) if (!is_bool($c[$key]??null)) throw new InvalidArgumentException('Choose the included hardware components.');
    if ($c['board']!=='s31' && ($c['lcd']||$c['camera'])) throw new InvalidArgumentException('This board has no reviewed LCD or camera profile.');
    $records=$c['component_records']??[];
    if (!is_array($records) || count($records)>200) throw new InvalidArgumentException('Keep at most 200 component and connection notes.');
    $cleanRecords=[];
    foreach ($records as $key=>$value) {
        if (!is_string($key) || strlen($key)>600 || preg_match('/\A(?:part|connection):[^\p{C}]{1,590}\z/uD',$key)!==1
            || !in_array($value,['unverified','received','installed','connected','tested','adapter'],true)) throw new InvalidArgumentException('Invalid manual build status.');
        $cleanRecords[$key]=$value;
    }
    ksort($cleanRecords,SORT_STRING);
    $parts=$c['custom_components']??[];
    if (!is_array($parts) || !array_is_list($parts) || count($parts)>12) throw new InvalidArgumentException('A build supports up to twelve additional components.');
    $custom=[];$seen=[];
    foreach ($parts as $part) {
        if (!is_array($part)) throw new InvalidArgumentException('Invalid additional component.');
        vp3_hardware_fields_v1($part,['id','name','category','width_mm','depth_mm','height_mm','connector','notes','sdk_change_required']);
        $id=vp3_hardware_id_v1($part['id']??null);
        if (isset($seen[$id]) || !in_array($part['category']??null,['board','battery','speaker','camera','sensor','power','other'],true)
            || !is_bool($part['sdk_change_required']??null)) throw new InvalidArgumentException('Invalid or duplicate additional component.');
        $seen[$id]=true;
        $custom[]=['id'=>$id,'name'=>vp3_hardware_text_v1($part['name']??null,80,true),'category'=>$part['category'],
            'width_mm'=>vp3_hardware_dimension_v1($part['width_mm']??null),'depth_mm'=>vp3_hardware_dimension_v1($part['depth_mm']??null),
            'height_mm'=>vp3_hardware_dimension_v1($part['height_mm']??null),'connector'=>vp3_hardware_text_v1($part['connector']??'',160),
            'notes'=>vp3_hardware_text_v1($part['notes']??'',600),'sdk_change_required'=>$part['sdk_change_required']];
    }
    $service=$input['service_mode']??null;
    if (!in_array($service,array_column($catalog['services'],'id'),true) || !is_bool($input['homeserver_required']??null)) throw new InvalidArgumentException('Choose an SDK service and HomeServer requirement.');
    $result=['name'=>$name,'configuration'=>['board'=>$c['board'],'battery'=>$c['battery'],'speaker'=>$c['speaker'],'lcd'=>$c['lcd'],'camera'=>$c['camera'],
        'custom_name'=>vp3_hardware_text_v1($c['custom_name']??'My board',70,true),
        'custom_width_mm'=>vp3_hardware_dimension_v1($c['custom_width_mm']??null),'custom_depth_mm'=>vp3_hardware_dimension_v1($c['custom_depth_mm']??null),
        'component_records'=>$cleanRecords,'custom_components'=>$custom],
        'service_mode'=>$service,'custom_sdk_request'=>vp3_hardware_text_v1($input['custom_sdk_request']??'',2000),
        'homeserver_required'=>$input['homeserver_required'],'homeserver_notes'=>vp3_hardware_text_v1($input['homeserver_notes']??'',1200)];
    if (strlen(json_encode($result,JSON_THROW_ON_ERROR))>49152) throw new InvalidArgumentException('This build record is too large.');
    return $result;
}

function vp3_hardware_row_v1(PDO $pdo,int $owner,string $id,bool $lock=false): array
{
    $suffix=$lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_builds_v1 WHERE id=? AND owner_user_id=?'.$suffix);$q->execute([$id,$owner]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('Hardware build not found.',404);
    return $row;
}

function vp3_hardware_fingerprint_v1(array $draft): string
{
    $configuration=$draft['configuration'];unset($configuration['component_records']);
    return hash('sha256',json_encode($configuration,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}

function vp3_hardware_atomic_v1(PDO $pdo,array $user,callable $operation): mixed
{
    $own=!$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {$q=$pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([(int)$user['id']]);}
        $live=vp3_hardware_scope_v1($pdo,$user);
        $result=$operation($live);
        if ($own) $pdo->commit();
        return $result;
    } catch (Throwable $error) {if ($own && $pdo->inTransaction()) $pdo->rollBack();throw $error;}
}

function vp3_hardware_view_v1(PDO $pdo,array $row): array
{
    $data=json_decode($row['data_json'],true,24,JSON_THROW_ON_ERROR);$catalog=vp3_hardware_catalog_v1();$config=$data['configuration'];
    $kit=null;$profile=null;
    foreach ($catalog['kits'] as $item) {
        if ($item['board']===$config['board']) $profile=$catalog['sdk_profiles'][$item['sdk_profile']];
        if (!array_filter(['board','battery','speaker','lcd','camera'],static fn($k)=>$item[$k]!==$config[$k]) && !$config['custom_components']) $kit=$item['id'];
    }
    $q=$pdo->prepare('SELECT id,build_revision,event_json,created_at FROM vp3_hardware_sdk_events_v1 WHERE build_id=? AND owner_user_id=? ORDER BY build_revision DESC LIMIT 30');
    $q->execute([$row['id'],(int)$row['owner_user_id']]);$events=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $event) $events[]=['id'=>$event['id'],'build_revision'=>(int)$event['build_revision'],
        'report'=>json_decode($event['event_json'],true,8,JSON_THROW_ON_ERROR),'recorded_at'=>gmdate('c',(int)$event['created_at']),'source'=>'user_report','verified'=>false];
    return ['id'=>$row['id'],'revision'=>(int)$row['revision'],'archived'=>(bool)$row['archived'],'draft'=>$data,'kit_id'=>$kit,'catalog_version'=>$catalog['version'],
        'sdk'=>['profile'=>$profile,'reported_version'=>$row['reported_sdk_version'],'reported_for_current_configuration'=>$row['reported_sdk_version']!==null,'verified_version'=>null,'latest_version'=>$profile['version']??null,
            'update_status'=>empty($profile['version'])?'release_unavailable':'review_required','events'=>$events,'installation_execution_available'=>false],
        'homeserver'=>['required'=>$data['homeserver_required'],'adapter_status'=>'requirements_only','execution_available'=>false],
        'binding'=>['device_id'=>null,'installation_id'=>null,'paired'=>false],
        'updated_at'=>gmdate('c',(int)$row['updated_at']),'created_at'=>gmdate('c',(int)$row['created_at'])];
}

function vp3_hardware_save_v1(PDO $pdo,array $user,string $id,int $expected,array $draft): array
{
    $id=vp3_hardware_id_v1($id);$expected=vp3_hardware_revision_v1($expected);$draft=vp3_hardware_draft_v1($draft);
    $json=json_encode($draft,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$hash=hash('sha256',$json);
    return vp3_hardware_atomic_v1($pdo,$user,static function(array $live)use($pdo,$id,$expected,$draft,$json,$hash):array{
        $owner=(int)$live['id'];
        $q=$pdo->prepare('SELECT * FROM vp3_hardware_builds_v1 WHERE id=? AND owner_user_id=?');$q->execute([$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($expected!==0) throw new RuntimeException('Hardware build not found.',404);
            $q=$pdo->prepare('SELECT COUNT(*) FROM vp3_hardware_builds_v1 WHERE owner_user_id=?');$q->execute([$owner]);
            if ((int)$q->fetchColumn()>=100) throw new RuntimeException('This account already has 100 build records.',409);
            try {$q=$pdo->prepare('INSERT INTO vp3_hardware_builds_v1(id,owner_user_id,title,data_json,data_sha256,revision,created_at,updated_at) VALUES(?,?,?,?,?,1,?,?)');$q->execute([$id,$owner,$draft['name'],$json,$hash,time(),time()]);}
            catch (PDOException $error) {if ((string)$error->getCode()==='23000') throw new RuntimeException('Choose a new build reference.',409);throw $error;}
        } else {
            if ((bool)$row['archived']) throw new RuntimeException('Restore this archived build before editing it.',409);
            $revision=(int)$row['revision'];
            if (hash_equals($row['data_sha256'],$hash) && in_array($expected,[$revision,$revision-1],true)) return vp3_hardware_view_v1($pdo,$row);
            if ($expected!==$revision) throw new RuntimeException('This build changed. Reload it before saving your edits.',409);
            vp3_version_record_v6($pdo,$row);
            $previous=json_decode($row['data_json'],true,24,JSON_THROW_ON_ERROR);
            $reported=hash_equals(vp3_hardware_fingerprint_v1($previous),vp3_hardware_fingerprint_v1($draft))?$row['reported_sdk_version']:null;
            $q=$pdo->prepare('UPDATE vp3_hardware_builds_v1 SET title=?,data_json=?,data_sha256=?,reported_sdk_version=?,revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');
            $q->execute([$draft['name'],$json,$hash,$reported,time(),$id,$owner,$expected]);
            if ($q->rowCount()!==1) throw new RuntimeException('This build changed. Reload it before saving your edits.',409);
        }
        $savedRow=vp3_hardware_row_v1($pdo,$owner,$id);
        vp3_version_record_v6($pdo,$savedRow);
        $view=vp3_hardware_view_v1($pdo,$savedRow);
        // Preserve the configuration history of a purchased unit when its
        // existing Builder is edited. Unlinked planning builds stay independent.
        require_once __DIR__.'/hardware-owned-v1.php';
        vp3_hardware_owned_build_updated_v1($pdo,$live,$view);
        return $view;
    });
}

function vp3_hardware_sdk_event_v1(PDO $pdo,array $user,string $buildId,int $expected,array $event): array
{
    $buildId=vp3_hardware_id_v1($buildId);$expected=vp3_hardware_revision_v1($expected);
    vp3_hardware_fields_v1($event,['id','operation','version','outcome','note']);$id=vp3_hardware_id_v1($event['id']??null);
    if (!in_array($event['operation']??null,['install','update','rollback'],true) || !in_array($event['outcome']??null,['planned','started','succeeded','failed','unknown'],true)
        || !is_string($event['version']??null) || preg_match('/\A[0-9A-Za-z][0-9A-Za-z._+\-]{0,63}\z/D',$event['version'])!==1) throw new InvalidArgumentException('Enter the SDK version, operation and reported outcome.');
    $event=['id'=>$id,'operation'=>$event['operation'],'version'=>$event['version'],'outcome'=>$event['outcome'],'note'=>vp3_hardware_text_v1($event['note']??'',1000)];
    $json=json_encode($event,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$hash=hash('sha256',$buildId.'|'.$json);
    return vp3_hardware_atomic_v1($pdo,$user,static function(array $live)use($pdo,$buildId,$expected,$event,$id,$json,$hash):array{
        $owner=(int)$live['id'];$row=vp3_hardware_row_v1($pdo,$owner,$buildId,true);
        if ($row['archived']) throw new RuntimeException('Restore this build before adding SDK reports.',409);
        $q=$pdo->prepare('SELECT event_sha256 FROM vp3_hardware_sdk_events_v1 WHERE id=? AND build_id=? AND owner_user_id=?');$q->execute([$id,$buildId,$owner]);$prior=$q->fetchColumn();
        if ($prior!==false) {if (!hash_equals((string)$prior,$hash)) throw new RuntimeException('This report reference has different contents.',409);return vp3_hardware_view_v1($pdo,$row);}
        if ($expected!==(int)$row['revision']) throw new RuntimeException('This build changed. Reload its current SDK history first.',409);
        $q=$pdo->prepare('SELECT COUNT(*) FROM vp3_hardware_sdk_events_v1 WHERE build_id=? AND owner_user_id=?');$q->execute([$buildId,$owner]);
        if ((int)$q->fetchColumn()>=200) throw new RuntimeException('This build has reached 200 SDK history entries.',409);
        $version=$event['outcome']==='succeeded'?$event['version']:$row['reported_sdk_version'];
        $q=$pdo->prepare('UPDATE vp3_hardware_builds_v1 SET reported_sdk_version=?,revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');$q->execute([$version,time(),$buildId,$owner,$expected]);
        if ($q->rowCount()!==1) throw new RuntimeException('This build changed. Reload it before recording the result.',409);
        $stored=$event+['hardware_sha256'=>vp3_hardware_fingerprint_v1(json_decode($row['data_json'],true,24,JSON_THROW_ON_ERROR))];
        try {$q=$pdo->prepare('INSERT INTO vp3_hardware_sdk_events_v1(id,build_id,owner_user_id,build_revision,event_json,event_sha256,created_at) VALUES(?,?,?,?,?,?,?)');$q->execute([$id,$buildId,$owner,$expected+1,json_encode($stored,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$hash,time()]);}
        catch (PDOException $error) {if ((string)$error->getCode()==='23000') throw new RuntimeException('Choose a new SDK report reference.',409);throw $error;}
        return vp3_hardware_view_v1($pdo,vp3_hardware_row_v1($pdo,$owner,$buildId));
    });
}

function vp3_hardware_request_v1(PDO $pdo,array $user,array $input): array
{
    $live=vp3_hardware_scope_v1($pdo,$user);$owner=(int)$live['id'];$action=$input['action']??null;
    if(is_string($action)&&str_starts_with($action,'lab_'))return vp3_lab_request_v1($pdo,$live,$input);
    if(in_array($action,['versions','version_copy','version_restore'],true))return vp3_versions_v6($pdo,$live,$input);
    if(is_string($action)&&str_starts_with($action,'prod_')){
        require_once __DIR__.'/hardware-builds-production-v3.php';
        return vp3_production_request_v3($pdo,$live,$input);
    }
    if(in_array($action,['cost_load','cost_review','cost_save','cost_draft'],true)){
        require_once __DIR__.'/hardware-builds-cost-v2.php';
        return ['plan'=>vp3_cost_request_v2($pdo,$live,$input)];
    }
    $allowed=match($action){'list'=>['action','include_archived'],'get'=>['action','id'],'save'=>['action','id','expected_revision','draft'],
        'sdk_report'=>['action','id','expected_revision','event'],'archive'=>['action','id','expected_revision','archived'],default=>throw new InvalidArgumentException('Unknown hardware build operation.')};
    vp3_hardware_fields_v1($input,$allowed);
    if ($action==='list') {
        $archived=$input['include_archived']??false;if (!is_bool($archived)) throw new InvalidArgumentException('Choose whether to show archived builds.');
        $q=$pdo->prepare('SELECT id,title,revision,archived,reported_sdk_version,updated_at FROM vp3_hardware_builds_v1 WHERE owner_user_id=?'.($archived?'':' AND archived=0').' ORDER BY updated_at DESC,id LIMIT 100');$q->execute([$owner]);
        $builds=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$builds[]=['id'=>$row['id'],'name'=>$row['title'],'revision'=>(int)$row['revision'],'archived'=>(bool)$row['archived'],'reported_sdk_version'=>$row['reported_sdk_version'],'updated_at'=>gmdate('c',(int)$row['updated_at'])];
        return ['catalog'=>vp3_hardware_catalog_v1(),'builds'=>$builds];
    }
    $id=vp3_hardware_id_v1($input['id']??null);
    if ($action==='get') return ['build'=>vp3_hardware_view_v1($pdo,vp3_hardware_row_v1($pdo,$owner,$id))];
    $expected=vp3_hardware_revision_v1($input['expected_revision']??null);
    if ($action==='save') {if (!is_array($input['draft']??null)) throw new InvalidArgumentException('Review the build before saving.');return ['build'=>vp3_hardware_save_v1($pdo,$live,$id,$expected,$input['draft'])];}
    if ($action==='sdk_report') {if (!is_array($input['event']??null)) throw new InvalidArgumentException('Enter an SDK report.');return ['build'=>vp3_hardware_sdk_event_v1($pdo,$live,$id,$expected,$input['event'])];}
    if (!is_bool($input['archived']??null)) throw new InvalidArgumentException('Choose archive or restore.');
    return vp3_hardware_atomic_v1($pdo,$live,static function(array $current)use($pdo,$id,$expected,$input):array{
        $owner=(int)$current['id'];$row=vp3_hardware_row_v1($pdo,$owner,$id,true);$archived=$input['archived'];$revision=(int)$row['revision'];
        if ($archived===(bool)$row['archived'] && in_array($expected,[$revision,$revision-1],true)) return ['build'=>vp3_hardware_view_v1($pdo,$row)];
        if ($expected!==$revision) throw new RuntimeException('This build changed. Reload it before changing its archive status.',409);
        $q=$pdo->prepare('UPDATE vp3_hardware_builds_v1 SET archived=?,revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');$q->execute([(int)$archived,time(),$id,$owner,$expected]);
        if ($q->rowCount()!==1) throw new RuntimeException('This build changed. Reload it first.',409);
        return ['build'=>vp3_hardware_view_v1($pdo,vp3_hardware_row_v1($pdo,$owner,$id))];
    });
}
