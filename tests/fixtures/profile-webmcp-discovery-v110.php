<?php
declare(strict_types=1);

// Explicit isolated authentication and unrelated domain-readiness providers.
// Discovery, catalog, resolver, router, public media and API code remain real.
function db(): PDO{return $GLOBALS['discovery_pdo'];}
function table_exists(string $table): bool{$q=db()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return (bool)$q->fetchColumn();}
function has_permission(string $permission,?array $user=null): bool{return $permission==='users.manage'&&($user['role']??'')==='admin';}
function current_user(): ?array{$id=(int)($_SERVER['HTTP_X_FIXTURE_VIEWER']??0);return $id>0?profile_user_row(db(),$id):null;}
function system_agent_name(): string{return 'Fixture Agent';}
function url(string $path): string{return 'http://'.($_SERVER['HTTP_HOST']??'vp3.example').$path;}
function profile_username_normalize(string $s): string{return strtolower(trim($s));}
function profile_user_row(PDO $pdo,int $owner): ?array{
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function profile_for_user(PDO $pdo,int $owner,bool $create=false): ?array{
    $q=$pdo->prepare('SELECT p.*,u.is_active,u.avatar_path,u.display_name,u.role FROM user_profiles p JOIN users u ON u.id=p.user_id WHERE p.user_id=?');
    $q->execute([$owner]);$row=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if(is_callable($GLOBALS['discovery_profile_race']??null)){$race=$GLOBALS['discovery_profile_race'];unset($GLOBALS['discovery_profile_race']);$race();}
    return $row;
}
function profile_by_username(PDO $pdo,string $username): ?array{
    $q=$pdo->prepare('SELECT user_id FROM user_profiles WHERE username=?');$q->execute([$username]);$id=$q->fetchColumn();return $id?profile_for_user($pdo,(int)$id,false):null;
}
function profile_active_agent(PDO $pdo,array $profile): ?array{
    if(empty($profile['profile_agent_enabled']))return null;
    $q=$pdo->prepare('SELECT * FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1');$q->execute([(int)$profile['profile_agent_id'],(int)$profile['user_id']]);$agent=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if(is_callable($GLOBALS['discovery_agent_race']??null)){$race=$GLOBALS['discovery_agent_race'];unset($GLOBALS['discovery_agent_race']);$race();}
    return $agent;
}
function profile_visitor_discloses_identity(PDO $pdo,?array $viewer): bool{
    $q=$pdo->prepare('SELECT share_visit_identity FROM user_profiles WHERE user_id=?');$q->execute([(int)($viewer['id']??0)]);return (bool)$q->fetchColumn();
}
function profile_agent_schema_ready(PDO $pdo): bool{return true;}
function vp3_radar_schema_ready(?PDO $pdo=null): bool{return true;}
function vp3_radar_external_property_by_key(PDO $pdo,string $key): ?array{
    $q=$pdo->prepare("SELECT * FROM vp3_radar_properties WHERE public_key=? AND is_active=1 AND property_type='external'");$q->execute([$key]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_radar_external_origin_allowed(string $domain,string $host): bool{return $host===$domain||str_ends_with($host,'.'.$domain);}
function vp3_profile_webmcp_actions_schema_ready_v150(?PDO $pdo=null): bool{return false;}
function permissions_schema_ready(): bool{return true;}
function personal_capability_seeded_v242(): bool{return true;}
function user_roles_for_user(array $user): array{return [(string)$user['role']];}
function personal_capability_has_v242(string $permission,?array $user=null): bool{
    $q=db()->prepare('SELECT 1 FROM role_permissions WHERE role=? AND permission_key=?');$q->execute([($user??[])['role']??'',$permission]);return (bool)$q->fetchColumn();
}
function agent_scheduling_public_schedule_v450(PDO $pdo,int $owner): ?array{return $owner===1?['id'=>1]:null;}
function agent_scheduling_public_events_v450(PDO $pdo,int $schedule): array{return [['id'=>1,'title'=>'SECRET_EVENT_DETAILS']];}
function campaigns_rewards_reward_tray_v110(): array{throw new RuntimeException('Discovery must not read a reward wallet.');}
class VP3ProfileAgentPublicException extends RuntimeException{
    public function __construct(public string $publicCode,string $message,public int $httpStatus){parent::__construct($message,$httpStatus);}
}
function discovery_fixture_schema_v110(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER,display_name VARCHAR(100),role VARCHAR(30),email VARCHAR(100),avatar_path VARCHAR(255));
        CREATE TABLE user_profiles(user_id INTEGER PRIMARY KEY,username VARCHAR(80),is_public INTEGER,website_url VARCHAR(255),instagram_url VARCHAR(255),youtube_url VARCHAR(255),cover_path VARCHAR(255),profile_agent_enabled INTEGER,profile_agent_id INTEGER,profile_agent_greeting VARCHAR(255),share_visit_identity INTEGER,profile_agent_instructions TEXT);
        CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,display_name VARCHAR(100),instructions TEXT);
        CREATE TABLE role_permissions(role VARCHAR(30),permission_key VARCHAR(100));
        CREATE TABLE vp3_radar_properties(id INTEGER PRIMARY KEY,owner_user_id INTEGER,property_type VARCHAR(20),public_key VARCHAR(40),domain VARCHAR(100),is_active INTEGER);
        INSERT INTO users VALUES(1,1,'Owner','member','SECRET_OWNER_EMAIL','/uploads/avatars/public.png'),(2,1,'Other','admin','SECRET_OTHER_EMAIL',''),(3,0,'Inactive','member','SECRET_INACTIVE_EMAIL','');
        INSERT INTO user_profiles VALUES(1,'owner',1,'https://public.example','javascript:SECRET_BAD_LINK','https://SECRET_USER:SECRET_PASSWORD@example.com','uploads/profile-covers/public.png',1,11,'Published greeting',0,'SECRET_PRIVATE_INSTRUCTIONS'),
            (2,'other',0,'https://SECRET_PRIVATE.example','','','',1,22,'SECRET_PRIVATE_GREETING',0,'SECRET_OTHER_INSTRUCTIONS'),(3,'inactive',1,'','','','',0,0,'',0,'');
        INSERT INTO user_agents VALUES(11,1,1,'Public Agent','SECRET_AGENT_SOUL'),(22,2,1,'SECRET_OTHER_AGENT','SECRET_OTHER_SOUL');
        INSERT INTO role_permissions VALUES('member','profile_agent.access'),('member','profile_chat.access');
        INSERT INTO vp3_radar_properties VALUES(101,1,'external','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','site.example',1),(102,2,'external','bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb','other.example',1)");
}

function discovery_fixture_media_v110(string $root): void
{
    foreach(['avatars','profile-covers'] as $bucket){
        $dir=$root.'/uploads/'.$bucket;if(!is_dir($dir))mkdir($dir,0700,true);
        file_put_contents($dir.'/public.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
    }
}
