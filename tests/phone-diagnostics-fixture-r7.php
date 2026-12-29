<?php
declare(strict_types=1);

// Seed only a disposable test database. No device, account or credential
// from a running service is needed by diagnostic integration tests.
if (PHP_SAPI !== 'cli') exit(1);

function phone_diagnostics_fixture_r7(PDO $db, int $owner = 1, string $name = 'Test phone'): array
{
    $device = bin2hex(random_bytes(16));
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = time();
    $db->prepare("INSERT INTO vp3_phone_devices_v1
        (id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,last_seen_at,expires_at)
        VALUES (?,?,?,?,'owner','approved',2,'off',?,?,?)")
        ->execute([$device,$owner,hash('sha256',$token),$name,$now,$now,$now+1800]);
    return ['device_id'=>$device,'generation'=>2,'token'=>$token];
}

function phone_diagnostics_test_db_r7(): PDO
{
    require_once dirname(__DIR__).'/includes/phone-diagnostics-r7.php';
    require_once dirname(__DIR__).'/includes/permissions.php';
    $db = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, display_name TEXT, is_active INTEGER, role TEXT);
        INSERT INTO users VALUES (1,'Owner',1,'fan'),(2,'Other',1,'fan');
        CREATE TABLE permissions(permission_key TEXT PRIMARY KEY);
        CREATE TABLE role_permissions(role TEXT, permission_key TEXT);
        INSERT INTO role_permissions VALUES ('fan','account.access'),('fan','chat.access');");
    vp3_phone_schema_v1($db);
    $_SERVER = ['REQUEST_METHOD'=>'POST','HTTPS'=>'on','HTTP_HOST'=>'service.test',
        'HTTP_ORIGIN'=>'https://service.test','HTTP_SEC_FETCH_SITE'=>'same-origin','HTTP_X_VP3_PHONE'=>'1'];
    return $db;
}

function phone_diagnostics_assert_r7(bool $value, string $name): void
{
    if (!$value) throw new RuntimeException('Failed '.$name);
    ++$GLOBALS['checks'];
}

function phone_diagnostics_reject_r7(callable $test,string $name): void
{
    try {
        $test();
    } catch (RuntimeException $error) {
        if ($error instanceof PDOException) throw $error;
        phone_diagnostics_assert_r7(true,$name);
        return;
    }
    throw new RuntimeException('Should reject '.$name);
}
