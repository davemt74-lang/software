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
