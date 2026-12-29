<?php
declare(strict_types=1);

// No bootstrap, application writes or outbound HTTPS. The DDD projection is
// read-only even on a legacy install with no diagnostic tables.
require_once __DIR__.'/../includes/homeserver-https-relay-v1300.php';
require_once __DIR__.'/../includes/homeserver-vp3.php';
require_once __DIR__.'/../includes/ddd-connections-v1.php';
function db():PDO{return $GLOBALS['pdo'];}
function url(string $path):string{return '/demo'.$path;}
function check_status_r7(bool $condition,string $message):void{
    if(!$condition)throw new RuntimeException($message);
}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE homeserver_https_sessions(user_id INTEGER,status TEXT,last_seen_at TEXT,installed_version TEXT);
CREATE TABLE homeserver_connections(user_id INTEGER,status TEXT,homeserver_token_enc TEXT,relay_token_enc TEXT);
INSERT INTO homeserver_connections VALUES(1,'paired','PRIVATE_A',NULL),(2,'revoked','PRIVATE_B','PRIVATE_C');
INSERT INTO homeserver_https_sessions VALUES(3,'active',datetime('now','-40 seconds'),'2.4'),(4,'active',datetime('now'),'2.4.1');
PRAGMA query_only=ON;");
$lost=vp3_ddd_home_v1($pdo,1);
check_status_r7($lost['saved']&&!$lost['connected']&&!$lost['inventory'],'Saved HTTPS connection must remain saved without a live session');
check_status_r7(!vp3_ddd_home_v1($pdo,2)['saved'],'Revoked credentials cannot establish saved access');
$stale=vp3_ddd_home_v1($pdo,3);
check_status_r7($stale['installed']==='2.4'&&$stale['update']==='Not verified','Keep reported product version independent of release eligibility');
check_status_r7($stale['saved']&&!$stale['connected'],'Stale contact cannot establish availability');
check_status_r7(vp3_ddd_home_v1($pdo,4)['connected'],'Fresh contact must remain available');
check_status_r7(!vp3_ddd_home_v1($pdo,5)['saved'],'Another owner does not inherit a connection');
check_status_r7(!str_contains(json_encode($lost),'PRIVATE_A'),'Connection data leaked');
$missing=vp3_ddd_home_evidence_r7($pdo,4);
check_status_r7(!$missing['diagnostics']['round_trip_verified']&&$missing['reconciliation']['needs_reconciliation'],
    'Missing tables cannot verify a round trip or current sync');
$pdo->exec("PRAGMA query_only=OFF;
CREATE TABLE homeserver_agent_state(user_id INTEGER,last_roundtrip_ok INTEGER,last_roundtrip_at TEXT,last_roundtrip_request_id TEXT);
CREATE TABLE homeserver_reconciliation_state_v246(user_id INTEGER,needs_reconciliation INTEGER);
INSERT INTO homeserver_agent_state VALUES(3,0,datetime('now'),'PRIVATE_A'),(4,1,datetime('now'),'PRIVATE_B');
INSERT INTO homeserver_reconciliation_state_v246 VALUES(3,1),(4,0);
PRAGMA query_only=ON;");
$verified=vp3_ddd_home_evidence_r7($pdo,4);
check_status_r7($verified['diagnostics']['round_trip_verified']&&!$verified['reconciliation']['needs_reconciliation'],'Missing verified evidence');
check_status_r7(!str_contains(json_encode($verified),'PRIVATE_'),'Round-trip details leaked');
$other=vp3_ddd_home_evidence_r7($pdo,3);
check_status_r7($other['diagnostics']['last_roundtrip_at']===null&&$other['reconciliation']['needs_reconciliation'],'Failed round trips must not count');
echo "PASS read-only DDD status, saved identity, stale transport, owner isolation and independent sync evidence\n";

$status=vp3_ddd_gnm_r7(['version'=>'3.0.0 / v4.0','pack'=>'expression','state'=>'running',
    'percent'=>41,'verified'=>['avatar'=>time()-5,'unexpected'=>'private'],'payload'=>'private']);
check_status_r7(str_contains($status,'Avatar tools tested')&&str_contains($status,'Expressions installing 41%')
    &&!str_contains($status,'private'),'Package projection exposed unknown fields.');
check_status_r7(vp3_ddd_gnm_r7(['version'=>'private','verified'=>[]])==='','Unknown package version.');
echo "PASS GNM installation status is bounded and omits fit and owner records\n";

// Exercise the production passive projection with SQLite actively rejecting
// writes, including the case where an earlier write left a saved connection
// but the HTTPS session can no longer corroborate current contact.
require_once __DIR__.'/../includes/homeserver-health-r7.php';
$at=strtotime('2026-12-29 10:30:00 UTC');
$pdo->exec("PRAGMA query_only=OFF;
ALTER TABLE homeserver_connections ADD COLUMN device_id TEXT;
ALTER TABLE homeserver_connections ADD COLUMN last_seen_at TEXT;
ALTER TABLE homeserver_connections ADD COLUMN installed_version TEXT;
ALTER TABLE homeserver_https_sessions ADD COLUMN device_id TEXT;
ALTER TABLE homeserver_https_sessions ADD COLUMN capabilities_json TEXT;
CREATE TABLE homeserver_releases(id INTEGER, version TEXT, channel TEXT, is_published INTEGER, is_latest INTEGER, published_at TEXT);
INSERT INTO homeserver_releases VALUES(1,'2.5.0','stable',1,1,'2026-12-29');
INSERT INTO homeserver_connections VALUES(4,'paired','PRIVATE_CREDENTIAL',NULL,'PRIVATE_DEVICE','2026-12-29 10:29:59','2.4.1');
UPDATE homeserver_https_sessions SET device_id='PRIVATE_DEVICE',last_seen_at='2026-12-29 10:29:59',
    capabilities_json='{\"inference\":{\"available\":true},\"features\":[\"agent.chat\",\"PRIVATE_CAP\"],\"status\":\"PRIVATE_DISK\",\"protection\":\"Protected\"}' WHERE user_id=4;
UPDATE homeserver_agent_state SET last_roundtrip_at='2026-12-28 10:29:55' WHERE user_id=4;
PRAGMA query_only=ON;");
$before=$pdo->query('SELECT total_changes()')->fetchColumn();
for ($i=0;$i<8;$i++) {
    $contact=homeserver_health_snapshot_r7($pdo,4,$at+$i);
    check_status_r7($contact['connected'] && $contact['paired'] && $contact['update_available'] && $contact['agent_brain_ready'],'Contact proof missing');
    check_status_r7($contact['diagnostics']['round_trip_verified'] && !$contact['reconciliation']['needs_reconciliation'],'Independent evidence missing');
    check_status_r7(!preg_match('/PRIVATE_|Protected|backup|zero_loss|protection|capabilities_json/',json_encode($contact)),'Cloud contact leaked private information');
}
check_status_r7($pdo->query('SELECT total_changes()')->fetchColumn()===$before,'Passive reads changed records');
check_status_r7(!homeserver_health_snapshot_r7($pdo,4,$at+19)['connected'],'Expired contact');
check_status_r7(!homeserver_health_snapshot_r7($pdo,4,$at-2)['connected'],'Future contact');
check_status_r7(!homeserver_health_snapshot_r7($pdo,2,$at)['paired'],'Revoked record');
check_status_r7(!homeserver_health_snapshot_r7($pdo,9,$at)['paired'],'Missing connection or wrong owner');
$lost=homeserver_health_snapshot_r7($pdo,1,$at);
check_status_r7($lost['paired'] && !$lost['connected'] && !isset($lost['diagnostics']),'Missing transport must not revoke a saved connection');
foreach (['tomorrow','2026-02-31 10:29:59','2026-12-29 10:30:01','2026-12-29 10:3'.chr(0).':00'] as $time) {
    check_status_r7(homeserver_health_time_r7($time,$at)===null,'Malformed timestamps must not establish contact');
}
foreach (["device_id='OTHER'", "device_id='PRIVATE_DEVICE',status='revoked'", "status='active',last_seen_at='now'"] as $fault) {
    $pdo->exec("PRAGMA query_only=OFF; UPDATE homeserver_https_sessions SET $fault WHERE user_id=4; PRAGMA query_only=ON");
    $invalid=homeserver_health_snapshot_r7($pdo,4,$at);
    check_status_r7(!$invalid['connected'],'Mismatched, revoked or malformed session');
    if (str_contains($fault,'revoked')) check_status_r7(!$invalid['paired'],'Revoked transport cannot establish a saved relationship');
}
$pdo->exec("PRAGMA query_only=OFF; INSERT INTO homeserver_connections SELECT * FROM homeserver_connections WHERE user_id=4; PRAGMA query_only=ON");
$ambiguous=false;
try { homeserver_health_snapshot_r7($pdo,4,$at); } catch (RuntimeException) { $ambiguous=true; }
check_status_r7($ambiguous,'Ambiguous records cannot prove contact');
echo "PASS passive Cloud projection, repeated query-only reads, privacy, malformed times and owner/device isolation\n";

// Keep separate db() fixtures and their temporary rendezvous isolated from
// this projection and from the CI service database.
if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    foreach (['phone-diagnostics-r7.php','phone-signal-r7.php'] as $test) {
        $process=proc_open([PHP_BINARY,__DIR__.'/'.$test],[STDIN,STDOUT,STDERR],$pipes);
        check_status_r7(is_resource($process) && proc_close($process)===0,$test.' failed');
    }
}
