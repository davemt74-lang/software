<?php
declare(strict_types=1);

// Two exchanges with the native worker over stdin/stdout. No application
// bootstrap, deployment configuration or network endpoint is involved.
if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args','1');
$dsn=(string)getenv('VP3_CONNECTION_MYSQL_DSN');
if (!preg_match('/^mysql:host=127\.0\.0\.1(?:;port=\d+)?(?:;dbname=\w+|;charset=utf8mb4)*$/D',$dsn)) {
    throw new RuntimeException('Use the disposable loopback MySQL fixture.');
}
function receive(): array {
    return json_decode((string)fgets(STDIN),true,64,JSON_THROW_ON_ERROR);
}
function reply(array $value): void {
    echo json_encode($value,JSON_THROW_ON_ERROR)."\n";
    flush();
}
function db(): PDO {return $GLOBALS['pdo'];}
function homeserver_vp3_ensure_schema(PDO $pdo): void {}
function homeserver_vp3_decrypt(string $value): string {
    if ($value!=='fixture') throw new LogicException('Unexpected device.');
    return $GLOBALS['seed']['token'];
}
const VP3_HOMESERVER_RELEASE_VERSION='fixture';
require_once __DIR__.'/../includes/homeserver-https-relay-v1300.php';

$seed=receive();
$pdo=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',(string)getenv('VP3_CONNECTION_MYSQL_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$schema='hs_approval_joint_'.bin2hex(random_bytes(8));
$pdo->exec("CREATE DATABASE $schema");
register_shutdown_function(static fn()=>$pdo->exec("DROP DATABASE $schema"));
$pdo->exec("USE $schema");
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT) ENGINE=InnoDB');
$pdo->exec('INSERT INTO users VALUES(1,1)');
$pdo->exec('CREATE TABLE homeserver_connections(user_id INT UNSIGNED PRIMARY KEY,device_id VARCHAR(100),status VARCHAR(20),
    relay_token_enc TEXT,homeserver_token_enc TEXT,installed_version VARCHAR(64),last_seen_at DATETIME,
    last_checked_at DATETIME,last_error TEXT,capabilities_json TEXT) ENGINE=InnoDB');
$device='hs-'.bin2hex(random_bytes(12));
$pdo->prepare("INSERT INTO homeserver_connections(user_id,device_id,status,homeserver_token_enc) VALUES(1,?,'paired','fixture')")
    ->execute([$device]);
homeserver_https_v1300_ensure_schema($pdo);
$pdo->prepare("INSERT INTO homeserver_https_sessions(user_id,device_id,session_token_hash,last_seen_at) VALUES(1,?,?,UTC_TIMESTAMP())")
    ->execute([$device,hash('sha256',$seed['session'])]);
$session=homeserver_https_v1300_authenticate($seed['session'],$device);
foreach ($seed['operations'] as $request=>$operation) {
    $last=homeserver_https_v1300_queue(1,$operation,['request_id'=>$request]);
}
if (homeserver_https_v1300_poll($session,[])['requests']) throw new LogicException('Legacy poll claimed a decision.');
reply(homeserver_https_v1300_poll($session,receive()));

// Advance only the third decision to its deadline, without sleeping for 120s.
$results=receive();
$pdo->prepare('UPDATE homeserver_https_requests SET expires_at=UTC_TIMESTAMP() WHERE public_id=?')->execute([$last]);
reply(homeserver_https_v1300_poll($session,$results));
reply(array_map(static fn($id)=>homeserver_decision_r7_receipt(1,$id)['state'],array_keys($seed['operations'])));
