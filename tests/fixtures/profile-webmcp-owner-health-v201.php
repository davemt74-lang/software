<?php
declare(strict_types=1);

// Isolated authentication/business-readiness providers; real owner service, SQL,
// public projection, telemetry codec and HTTP endpoint are exercised by callers.
function db(): PDO{return $GLOBALS['health_pdo'];}
function current_user(): ?array{
    $id=(int)($_SERVER['HTTP_X_FIXTURE_VIEWER']??1);if($id<1)return null;
    $q=db()->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function has_permission(string $key,?array $user=null): bool{return !empty(($user??current_user())['account_allowed']);}
function personal_capability_has_v242(string $key,?array $user=null): bool{return !empty(($user??current_user())['profile_allowed']);}
function permissions_schema_ready(): bool{return !empty($GLOBALS['health_seeded_grants']);}
function personal_capability_seeded_v242(): bool{return !empty($GLOBALS['health_seeded_grants']);}
function user_roles_for_user(array $user): array{return [(string)$user['role']];}
function vp3_participant_scope_v1(): ?array{return !empty($GLOBALS['health_participant'])||!empty($_SERVER['HTTP_X_FIXTURE_PARTICIPANT'])?['visitor'=>true]:null;}
function profile_for_user(PDO $pdo,int $owner,bool $create=true): ?array{
    $q=$pdo->prepare('SELECT * FROM user_profiles WHERE user_id=?');$q->execute([$owner]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_radar_schema_ready(?PDO $pdo=null): bool{return empty($GLOBALS['health_schema_missing']);}
function vp3_profile_webmcp_release_audit_v196(): array{return ['ok'=>true];}
function vp3_profile_webmcp_resolve_capabilities_v190(PDO $pdo,array $profile,?array $viewer,array $context=[]): array{
    return ['allowed_tools'=>$GLOBALS['health_allowed_tools']??(($context['surface']??'')==='external_site'?['vp3.profile.get']:['vp3.profile.get','vp3.profile.capabilities.get']),
        'resolver_version'=>'fixture-current-resolver'];
}
function vp3_profile_webmcp_tool_catalog_v100(): array{return ['vp3.profile.get'=>[],'vp3.profile.capabilities.get'=>[]];}
function vp3_profile_webmcp_protocol_descriptor_v200(string $surface): array{
    return ['contract'=>'fixture-negotiation','supported_manifest_versions'=>['fixture-manifest'],
        'supported_release_versions'=>['fixture-release'],'current_runtime_build'=>'fixture-current-runtime'];
}
function vp3_profile_webmcp_negotiate_v200(string $surface,array $versions): array{return ['compatible'=>($versions['negotiation_contract']??'')==='fixture-negotiation'];}
if(!defined('OWNER_HEALTH_REAL_ROUTER')){function vp3_profile_webmcp_dispatch_v191(): void{}}
function vp3_profile_webmcp_actions_schema_ready_v150(PDO $pdo): bool{return true;}
function vp3_profile_webmcp_resume_issue_v194(): void{}
function vp3_profile_webmcp_return_consume_v195(): void{}

function owner_health_fixture_schema_v201(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER,role VARCHAR(30),account_allowed INTEGER,profile_allowed INTEGER);
        CREATE TABLE role_permissions(role VARCHAR(30),permission_key VARCHAR(100));
        CREATE TABLE user_profiles(user_id INTEGER PRIMARY KEY,username VARCHAR(100),is_public INTEGER);
        CREATE TABLE vp3_radar_properties(id INTEGER PRIMARY KEY,owner_user_id INTEGER,property_type VARCHAR(20),is_active INTEGER,verified_at VARCHAR(30),public_key VARCHAR(100));
        CREATE TABLE vp3_radar_events(id INTEGER PRIMARY KEY,owner_user_id INTEGER,property_id INTEGER,event_type VARCHAR(80),details_json TEXT,occurred_at VARCHAR(30));
        INSERT INTO users VALUES(1,1,\'member\',1,1),(2,1,\'admin\',1,1),(3,0,\'member\',1,1);
        INSERT INTO role_permissions VALUES(\'member\',\'profile_agent.access\'),(\'admin\',\'profile_agent.access\');
        INSERT INTO user_profiles VALUES(1,\'owner-one\',1),(2,\'owner-two\',1),(3,\'inactive\',1);
        INSERT INTO vp3_radar_properties VALUES(11,1,\'native\',1,\'2026-11-01 00:00:00\',\'SECRET_NATIVE_KEY\'),
            (12,1,\'external\',1,\'2026-11-01 00:00:00\',\'SECRET_EXTERNAL_KEY\'),
            (21,2,\'native\',1,\'2026-11-01 00:00:00\',\'SECRET_OTHER_KEY\')');
}

function owner_health_fixture_event_v201(PDO $pdo,int $id,int $owner=1,int $property=11,string $surface='native_profile',array $extra=[],?string $at=null,string $event='webmcp_tool_completed'): void
{
    $details=$extra+['surface'=>$surface,'tool'=>'vp3.profile.get','status'=>'completed','result_code'=>'OK','duration_ms'=>15,
        'client_registered_tool_count'=>2,'client_expected_tool_count'=>2,'server_expected_tool_count'=>2,
        'client_runtime_build'=>'fixture-runtime','client_release_version'=>'fixture-release',
        'confirmation_token'=>'SECRET_CONFIRMATION','input'=>['message'=>'SECRET_PRIVATE_MESSAGE'],'payer_email'=>'SECRET_EMAIL'];
    $q=$pdo->prepare('INSERT INTO vp3_radar_events VALUES(?,?,?,?,?,?)');$q->execute([$id,$owner,$property,$event,json_encode($details,JSON_THROW_ON_ERROR),$at??gmdate('Y-m-d H:i:s')]);
}
