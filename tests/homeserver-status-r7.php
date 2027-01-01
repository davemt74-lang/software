<?php
declare(strict_types=1);

// No bootstrap or relay. Exercise both display surfaces with SQLite rejecting writes.
require_once __DIR__.'/../includes/homeserver-https-relay-v1300.php';
require_once __DIR__.'/../includes/homeserver-vp3.php';
require_once __DIR__.'/../includes/ddd-connections-v1.php';

function url(string $path): string { return '/demo'.$path; }
function check_status_r7(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function check_surfaces_r7(PDO $pdo,int $owner,int $now,bool $saved,bool $online,string $state): array {
    $health=homeserver_health_snapshot_r7($pdo,$owner,$now);
    $ddd=vp3_ddd_home_v1($pdo,$owner,$now);
    check_status_r7($health['paired']===$saved && $ddd['saved']===$saved && $ddd['state']===$state
        && $health['connected']===$online && $ddd['connected']===$online,"Unexpected contact for $owner ($state)");
    check_status_r7($health['last_seen_at']===$ddd['seen'] && $health['installed_version']===$ddd['installed']
        && $health['agent_brain_ready']===$ddd['brain'] && $health['inventory']===$ddd['inventory']
        && $health['gnm']===$ddd['gnm'] && (($online && $ddd['transport']==='VP3 HTTPS') || $ddd['gnm']==='')
        && ($online || (!$ddd['brain'] && !$ddd['inventory'])),'Inconsistent versions, contact or capabilities');
    foreach (['readiness','diagnostics','reconciliation'] as $key) {
        check_status_r7(($health[$key]??null)===($ddd[$key]??null),"Inconsistent $key");
    }
    check_status_r7(!preg_match('/PRIVATE_|Protected|backup|zero_loss|protection|capabilities_json/',json_encode([$health,$ddd])),
        'Exposed private identity, credential or device details');
    return [$health,$ddd];
}

$at=strtotime('2026-12-29 10:30:00 UTC');
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec(<<<'SQL'
CREATE TABLE homeserver_connections (user_id INTEGER,status TEXT,device_id TEXT,
    homeserver_token_enc TEXT,relay_token_enc TEXT,last_seen_at TEXT,installed_version TEXT);
CREATE TABLE homeserver_https_sessions (user_id INTEGER,status TEXT,device_id TEXT,
    last_seen_at TEXT,installed_version TEXT,capabilities_json TEXT);
INSERT INTO homeserver_connections VALUES
    (1,'paired','PRIVATE_A','PRIVATE_TOKEN',NULL,'2026-12-29 10:29:59','2.3.0'),
    (2,'revoked','PRIVATE_B','PRIVATE_TOKEN',NULL,'2026-12-29 10:29:59','2.4'),
    (3,'paired','PRIVATE_C','PRIVATE_TOKEN',NULL,'2026-12-29 10:29:59','2.4'),
    (4,'paired','PRIVATE_D','PRIVATE_TOKEN',NULL,'2026-12-29 10:29:59','2.4'),
    (5,'disconnected','PRIVATE_E','PRIVATE_TOKEN',NULL,'2026-12-29 10:29:59','2.4'),
    (6,'paired','PRIVATE_F',NULL,NULL,'2026-12-29 10:29:59','2.4'),
    (7,'awaiting_approval','PRIVATE_G',NULL,'PRIVATE_RELAY','2026-12-29 10:29:59','2.4'),
    (8,'paired','PRIVATE_H','PRIVATE_TOKEN','PRIVATE_RELAY','2026-12-29 10:29:59','2.4');
INSERT INTO homeserver_https_sessions VALUES
    (1,'active','PRIVATE_A','2026-12-29 10:29:59','2.4.1',
       '{"inference":{"available":true},"features":["agent.chat","agent.delegation.v1","PRIVATE_CAP"],"protection":"Protected"}'),
    (2,'active','PRIVATE_B','2026-12-29 10:29:59','2.4',NULL),
    (3,'active','PRIVATE_C','2026-12-29 10:29:20','2.4',NULL),
    (5,'active','PRIVATE_E','2026-12-29 10:29:59','2.4',NULL),
    (6,'active','PRIVATE_F','2026-12-29 10:29:59','2.4',NULL),
    (8,'active','PRIVATE_H','2026-12-29 10:29:59','1.0.0','{"inference":{"available":true},"features":["agent.chat"]}'),
    (9,'active','PRIVATE_D','2026-12-29 10:29:59','2.4',NULL);
PRAGMA query_only=ON;
SQL);

[$missing]=check_surfaces_r7($pdo,1,$at,true,true,'Connected');
check_status_r7(!$missing['diagnostics']['round_trip_verified'] && $missing['reconciliation']['needs_reconciliation']
    && !isset($missing['latest_release']),'Missing evidence tables should not establish proof');
check_surfaces_r7($pdo,2,$at,false,false,'Revoked');
[, $stale]=check_surfaces_r7($pdo,3,$at,true,false,'Offline');
check_status_r7($stale['installed']==='2.4' && $stale['update']==='Not verified','A product version does not qualify an update');
[$lost]=check_surfaces_r7($pdo,4,$at,true,false,'Offline');
check_status_r7(!isset($lost['diagnostics']),'A different owner cannot supply a missing session');
check_surfaces_r7($pdo,5,$at,false,false,'Revoked');
check_surfaces_r7($pdo,6,$at,false,false,'Not paired');
check_surfaces_r7($pdo,7,$at,false,false,'Pairing');
[, $custom]=check_surfaces_r7($pdo,8,$at,true,true,'Connected');
check_status_r7($custom['transport']==='Custom relay' && !$custom['brain'] && $custom['installed']==='2.4',
    'Custom relay must not inherit HTTPS capabilities or version');
check_surfaces_r7($pdo,9,$at,false,false,'Not paired');
check_surfaces_r7($pdo,10,$at,false,false,'Not paired');
echo "PASS saved identity, revocation, pairing, owner boundaries and transport isolation\n";

$pdo->exec(<<<'SQL'
PRAGMA query_only=OFF;
CREATE TABLE homeserver_agent_state(user_id INTEGER,last_roundtrip_ok INTEGER,last_roundtrip_at TEXT,last_roundtrip_request_id TEXT);
CREATE TABLE homeserver_reconciliation_state_v246(user_id INTEGER,needs_reconciliation INTEGER);
INSERT INTO homeserver_agent_state VALUES
    (1,1,'2026-12-28 10:29:55','PRIVATE_REQUEST'),(3,0,'2026-12-28 10:29:55','PRIVATE_REQUEST'),
    (8,1,'2026-12-29 10:31:00','PRIVATE_FUTURE');
INSERT INTO homeserver_reconciliation_state_v246 VALUES(1,0),(3,1);
CREATE TABLE homeserver_releases(id INTEGER,version TEXT,channel TEXT,is_published INTEGER,is_latest INTEGER,published_at TEXT);
INSERT INTO homeserver_releases VALUES(1,'2.5.0','stable',1,1,'2026-12-29');
PRAGMA query_only=ON;
SQL);
$gnm=['version'=>'3.0.0 / v4.0','pack'=>'expression','state'=>'running','percent'=>41,
    'verified'=>['avatar'=>$at-100,'expression'=>$at+300,'PRIVATE_UNKNOWN'=>$at-10],
    'subject'=>'PRIVATE_OWNER','fit'=>'PRIVATE_RECORD','reason'=>'PRIVATE_ERROR'];
$expected='3.0.0 / v4.0 · Avatar tools tested 2026-12-29 10:28 UTC · Expressions installing 41%';
check_status_r7(homeserver_health_gnm_r7($gnm,$at)===$expected,'Unexpected package or private data in GNM status');
check_status_r7(homeserver_health_gnm_r7(['version'=>'PRIVATE_UNKNOWN']+$gnm,$at)==='','Unknown package release');
foreach([-1,100,'50',[],null] as $percent){
    check_status_r7(!str_contains(homeserver_health_gnm_r7(['percent'=>$percent]+$gnm,$at),'%'),'Invalid percentage');
}
check_status_r7(str_ends_with(homeserver_health_gnm_r7(['state'=>'unresolved']+$gnm,$at),
    'Expressions install unresolved · Check Local Apps'),'Uncertain install lost');
$pdo->exec('PRAGMA query_only=OFF');
$q=$pdo->prepare('UPDATE homeserver_https_sessions SET capabilities_json=? WHERE user_id=?');
foreach([1,2,3,5,6,8,9] as $uid){
    $q->execute([json_encode(['inference'=>['available'=>true],'features'=>['agent.chat','agent.delegation.v1'],
        'gnm_install_r7'=>$gnm],JSON_THROW_ON_ERROR),$uid]);
}
$pdo->exec('PRAGMA query_only=ON');
check_surfaces_r7($pdo,2,$at,false,false,'Revoked');
check_surfaces_r7($pdo,3,$at,true,false,'Offline');
check_surfaces_r7($pdo,8,$at,true,true,'Connected');
echo "PASS GNM package evidence only on fresh matching contact, without fit or payload data\n";
$before=$pdo->query('SELECT total_changes()')->fetchColumn();
foreach ([-1,0,1,18] as $offset) {
    [$live,$ddd]=check_surfaces_r7($pdo,1,$at+$offset,true,true,'Connected');
    check_status_r7($ddd['gnm']===$expected,'Missing live GNM package evidence');
    check_status_r7($live['update_available'] && $ddd['update']==='Update available' && $ddd['inventory']
        && $ddd['brain'] && $live['diagnostics']['round_trip_verified'] && !$live['reconciliation']['needs_reconciliation'],
        'Missing update, model, round-trip or reconciliation information');
}
foreach ([3,8] as $owner) {
    $evidence=homeserver_health_snapshot_r7($pdo,$owner,$at);
    check_status_r7(!$evidence['diagnostics']['round_trip_verified'] && $evidence['diagnostics']['last_roundtrip_at']===null
        && $evidence['reconciliation']['needs_reconciliation'],'Failed or future round trip cannot prove success');
}
check_surfaces_r7($pdo,1,$at+19,true,false,'Offline'); // Exactly 20 seconds old.
[$future]=check_surfaces_r7($pdo,1,$at-2,true,false,'Offline');
check_status_r7($future['last_seen_at']===null,'Reject even a one-second future heartbeat');
check_status_r7($pdo->query('SELECT total_changes()')->fetchColumn()===$before,'Passive reads changed records');
foreach (['tomorrow','2026-02-31 10:29:59','2026-12-29 10:30:01','2026-12-29 10:3'.chr(0).':00'] as $time) {
    check_status_r7(homeserver_health_time_r7($time,$at)===null,'Rejected malformed UTC timestamp');
}
echo "PASS exact UTC boundary, privacy, releases and independent evidence on repeated read-only requests\n";

foreach ([
    ["device_id='OTHER'",true],
    ["device_id='PRIVATE_A',status='revoked'",false],
    ["status='active',last_seen_at='now'",true],
] as [$fault,$saved]) {
    $pdo->exec("PRAGMA query_only=OFF; UPDATE homeserver_https_sessions SET $fault WHERE user_id=1; PRAGMA query_only=ON");
    [$invalid]=check_surfaces_r7($pdo,1,$at,$saved,false,$saved?'Offline':'Revoked');
    if (str_contains($fault,'device_id')) check_status_r7(!isset($invalid['diagnostics']),'Do not inherit mismatched proof');
}
$pdo->exec('PRAGMA query_only=OFF; INSERT INTO homeserver_connections SELECT * FROM homeserver_connections WHERE user_id=1; PRAGMA query_only=ON');
foreach (['homeserver_health_snapshot_r7','vp3_ddd_home_v1'] as $view) {
    try { $view($pdo,1,$at); } catch (RuntimeException) { continue; }
    throw new RuntimeException('Ambiguous saved connections cannot prove contact');
}
echo "PASS mismatched, revoked, malformed and ambiguous session handling\n";
