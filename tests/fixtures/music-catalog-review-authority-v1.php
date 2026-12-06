<?php
declare(strict_types=1);

/** Isolated host with production permissions, plugin/entitlement resolution,
 * metadata writers and catalog review. SQL observers change real rows; they do
 * not replace authorization results or service responses. */
final class MusicCatalogAuthorityPDO extends PDO
{
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if($this->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$query=str_replace(' FOR UPDATE','',$query);
        return parent::prepare($query,$options);
    }
}

final class MusicCatalogAuthorityStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        if(($observe=$GLOBALS['catalogAuthorityObserver']??null) instanceof Closure)$observe('before',$this->queryString,$params??[]);
        $result=parent::execute($params);
        if(($observe=$GLOBALS['catalogAuthorityObserver']??null) instanceof Closure)$observe('after',$this->queryString,$params??[]);
        return $result;
    }
}

function db(): PDO{return $GLOBALS['catalogAuthorityPDO'];}
function current_user(): ?array
{
    $q=db()->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)($GLOBALS['catalogAuthorityActor']??11)]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function is_logged_in(): bool{return current_user()!==null;}
function artist_workspace_v181_schema_ready(?PDO $pdo=null): bool{return true;}

require_once dirname(__DIR__,2).'/includes/functions.php';
require_once dirname(__DIR__,2).'/includes/permissions.php';
require_once dirname(__DIR__,2).'/includes/subscription-schema.php';
require_once dirname(__DIR__,2).'/includes/subscription-access.php';
require_once dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__,2).'/includes/plugin-registry-v320.php';
require_once dirname(__DIR__,2).'/includes/plugin-lifecycle-v360.php';
require_once dirname(__DIR__,2).'/includes/music-workspace-plugin-v320.php';
require_once dirname(__DIR__,2).'/includes/music-catalog-review-v1.php';
require_once __DIR__.'/music-catalog-review-v1.php';

function catalog_authority_connection(?string $dsn=null): PDO
{
    $dsn??='sqlite::memory:';
    $pdo=new MusicCatalogAuthorityPDO($dsn,getenv('MUSIC_TEST_MYSQL_USER')?:null,getenv('MUSIC_TEST_MYSQL_PASSWORD')?:null,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('Use exactly the isolated vp3_music_test database.');
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);$pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=3');
    }else{$pdo->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));$pdo->exec('PRAGMA busy_timeout=2000');}
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogAuthorityStatement::class,[]]);return $pdo;
}

function catalog_authority_reset(PDO $pdo): void
{
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return;
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test'||getenv('MUSIC_CATALOG_REVIEW_RESET_TEST_DB')!=='1')throw new RuntimeException('Authorize resetting only the isolated vp3_music_test database.');
    if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row){
        if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$row['TABLE_NAME']))throw new RuntimeException('Invalid fixture table.');
        $pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}

function catalog_authority_isolation(PDO $pdo): string
{
    try{return (string)$pdo->query('SELECT @@SESSION.transaction_isolation')->fetchColumn();}
    catch(PDOException){return (string)$pdo->query('SELECT @@SESSION.tx_isolation')->fetchColumn();}
}

function catalog_authority_seed(PDO $pdo): array
{
    $GLOBALS['catalogAuthorityPDO']=$pdo;$GLOBALS['catalogAuthorityActor']=11;
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$id=$mysql?'BIGINT AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $tables=[
        'users'=>'id BIGINT PRIMARY KEY,role VARCHAR(32),is_active INT,display_name VARCHAR(190)',
        'permissions'=>'permission_key VARCHAR(120) PRIMARY KEY',
        'role_permissions'=>'role VARCHAR(32),permission_key VARCHAR(120),PRIMARY KEY(role,permission_key)',
        'user_account_types'=>'user_id BIGINT,role VARCHAR(32),assigned_explicitly_at DATETIME NULL,PRIMARY KEY(user_id,role)',
        'artist_workspaces_v181'=>'id BIGINT PRIMARY KEY,artist_user_id BIGINT,workspace_name VARCHAR(190)',
        'artist_team_members'=>'artist_user_id BIGINT,member_user_id BIGINT,team_role VARCHAR(32),PRIMARY KEY(artist_user_id,member_user_id)',
        'user_plugin_installations'=>'user_id BIGINT,plugin_key VARCHAR(80),status VARCHAR(32),PRIMARY KEY(user_id,plugin_key)',
        'subscription_packages'=>"id BIGINT PRIMARY KEY,slug VARCHAR(80),name VARCHAR(120),description TEXT,ai_tokens_monthly BIGINT,trial_tokens BIGINT,trial_days INT,is_trial INT,is_public INT",
        'package_entitlements'=>'package_id BIGINT,capability_key VARCHAR(120),is_enabled INT,limit_value BIGINT NULL,metadata_json TEXT,PRIMARY KEY(package_id,capability_key)',
        'user_subscriptions'=>'id BIGINT PRIMARY KEY,user_id BIGINT,package_id BIGINT,status VARCHAR(32),starts_at DATETIME,ends_at DATETIME NULL',
        'user_entitlement_grants'=>'id BIGINT PRIMARY KEY,user_id BIGINT,capability_key VARCHAR(120),status VARCHAR(32),is_enabled INT,starts_at DATETIME,ends_at DATETIME NULL,limit_value BIGINT NULL',
        'albums'=>"id $id,workspace_id BIGINT,title VARCHAR(190),release_date DATE,description TEXT,cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',sort_order INT DEFAULT 0,is_published INT DEFAULT 0",
        'artist_catalog_albums_v181'=>"id $id,workspace_id BIGINT,source_album_id BIGINT,title VARCHAR(190),release_date DATE,description TEXT,cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,sort_order INT DEFAULT 0,visibility VARCHAR(32) DEFAULT 'public',is_published INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_photos_v181'=>"id $id,workspace_id BIGINT,image_path VARCHAR(500),title VARCHAR(190),caption TEXT,alt_text VARCHAR(190),visibility VARCHAR(32) DEFAULT 'public',is_published INT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'tracks'=>"id $id,workspace_id BIGINT,owner_user_id BIGINT,producer_user_id BIGINT,album_id BIGINT,title VARCHAR(190),album VARCHAR(190) DEFAULT '',duration VARCHAR(32) DEFAULT '',lyrics TEXT NOT NULL,description TEXT,credits TEXT,genre VARCHAR(120) DEFAULT '',mood VARCHAR(255) DEFAULT '',energy VARCHAR(20) DEFAULT '',tempo_bpm DECIMAL(8,2),keywords VARCHAR(500) DEFAULT '',audio_path VARCHAR(500) DEFAULT '',cover_path VARCHAR(500) DEFAULT '',visibility VARCHAR(32) DEFAULT 'public',is_published INT DEFAULT 0,sort_order INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
        'artist_catalog_tracks_v181'=>"id $id,workspace_id BIGINT,source_track_id BIGINT,title VARCHAR(190),album VARCHAR(190) DEFAULT '',album_id BIGINT,description TEXT,genre VARCHAR(120) DEFAULT '',duration_seconds INT,track_number INT DEFAULT 0,audio_path VARCHAR(500) DEFAULT '',cover_path VARCHAR(500) DEFAULT '',cover_photo_id BIGINT,visibility VARCHAR(32) DEFAULT 'public',is_published INT DEFAULT 0,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP",
    ];
    foreach(['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table)$tables[$table]='id BIGINT PRIMARY KEY';
    foreach($tables as $table=>$columns)$pdo->exec('CREATE TABLE `'.$table.'` ('.$columns.')'.($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':''));
    $pdo->exec("INSERT INTO users VALUES(11,'artist',1,'Artist One'),(12,'manager',1,'Manager'),(13,'producer',1,'Producer'),(14,'artist',1,'Artist Two'),(15,'admin',1,'Administrator')");
    $pdo->exec("INSERT INTO permissions VALUES('account.access'),('chat.access')");
    $pdo->exec("INSERT INTO role_permissions VALUES('artist','account.access'),('manager','account.access'),('producer','account.access')");
    $pdo->exec("INSERT INTO artist_workspaces_v181 VALUES(1,11,'First Studio'),(2,14,'Second Studio')");
    $pdo->exec("INSERT INTO artist_team_members VALUES(11,12,'manager'),(11,13,'producer')");
    $pdo->exec("INSERT INTO user_plugin_installations VALUES(11,'music_workspace','enabled'),(14,'music_workspace','enabled')");
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'catalog-test','Music','',0,0,0,0,0)");
    $pdo->exec("INSERT INTO package_entitlements VALUES(1,'music_workspace.access',1,NULL,'{}')");
    $pdo->exec("INSERT INTO user_subscriptions VALUES(1,11,1,'active','2020-01-01 00:00:00',NULL),(2,14,1,'active','2020-01-01 00:00:00',NULL)");
    $pdo->exec("INSERT INTO artist_catalog_albums_v181(id,workspace_id,title,description) VALUES(1,1,'First album',''),(2,2,'Foreign album','')");
    $pdo->exec("INSERT INTO artist_catalog_photos_v181(id,workspace_id,image_path) VALUES(1,1,'/uploads/artist-media/1/photos/cover.png'),(2,2,'/uploads/artist-media/2/photos/cover.png')");
    $pdo->exec("INSERT INTO tracks(id,workspace_id,owner_user_id,title,lyrics,description,audio_path,visibility,is_published) VALUES(42,1,11,'Legacy recording','','','/uploads/artist-music/1/legacy.wav','public',1),(84,2,14,'Foreign secret','','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $pdo->exec("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,source_track_id,title,description,audio_path,visibility,is_published) VALUES(10,1,42,'Legacy recording','','/uploads/artist-music/1/legacy.wav','public',1),(20,2,84,'Foreign secret','','/uploads/artist-music/2/foreign.wav','admin',0)");
    $folder=STONEFELLOW_ROOT.'/uploads/artist-music/1';if(!is_dir($folder))mkdir($folder,0700,true);
    file_put_contents($folder.'/legacy.wav',pack('a4Va4a4VvvVVvva4V','RIFF',38,'WAVE','fmt ',16,1,1,8000,16000,2,16,'data',2)."\0\0");
    music_song_metadata_v1_install($pdo);music_catalog_review_schema_v1($pdo);
    return music_catalog_review_fixture_v1($pdo);
}

function catalog_authority_snapshot(PDO $pdo): array
{
    $out=[];foreach(['artist_catalog_tracks_v181','tracks','music_parties_v1','music_works_v1','music_work_revisions_v1','music_recordings_v1','music_metadata_revisions_v1','music_assets_v1','music_catalog_review_plans_v1'] as $table){
        $rows=$pdo->query('SELECT * FROM '.$table)->fetchAll();usort($rows,static fn(array $a,array $b):int=>strcmp(music_catalog_review_encode_v1($a),music_catalog_review_encode_v1($b)));$out[$table]=$rows;
    }return $out;
}

function catalog_authority_request(array $seed,string $name): array
{
    return ['request_id'=>music_song_metadata_v1_uuid(),'catalog_track_ids'=>$seed['shared_catalog_ids'],'change'=>[
        'kind'=>'replace_party','group'=>'writers','source'=>array_intersect_key($seed['source_credit'],array_flip(['party_id','role'])),
        'target'=>['kind'=>'new','name'=>$name,'ipi'=>'00888888888','pro'=>'BMI'],
    ]];
}

function catalog_authority_check(bool $condition,string $label): void
{
    $GLOBALS['catalogAuthorityChecks']=($GLOBALS['catalogAuthorityChecks']??0)+1;
    if(!$condition){$GLOBALS['catalogAuthorityFailures'][]=$label;if(getenv('MUSIC_CATALOG_AUTHORITY_PROBE')!=='1')throw new RuntimeException('FAIL '.$label);}
    echo ($condition?'PASS ':'FAIL ').$label.PHP_EOL;
}

function catalog_authority_status(callable $call): int
{
    try{$call();return 200;}catch(RuntimeException $error){if($error instanceof PDOException)throw $error;return (int)$error->getCode();}
}

function catalog_authority_cleanup(): void
{
    unset($GLOBALS['catalogAuthorityObserver']);
    if(is_dir(STONEFELLOW_ROOT)){
        $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($entries as $entry){if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());}rmdir(STONEFELLOW_ROOT);
    }
}
