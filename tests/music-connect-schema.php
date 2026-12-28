<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require dirname(__DIR__).'/includes/music-provider-v1.php';
$dsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'sqlite::memory:';
$db=new PDO($dsn,getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($dsn!=='sqlite::memory:'&&(!str_starts_with($dsn,'mysql:')||
    !preg_match('/^vp3_music_test[a-zA-Z0-9_]*$/D',$db->query('SELECT DATABASE()')->fetchColumn())||
    $db->query('SHOW TABLES')->fetchColumn()!==false))throw new RuntimeException('Use an empty disposable music test database.');
function verify_schema(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
verify_schema(!music_connect_ready($db),'Empty install is pending');
music_connect_install($db);
verify_schema(music_connect_v2_ready($db),'V2 request and binding tables ready');
$db->exec('DROP TABLE music_provider_requests_v2');
$db->exec('DROP TABLE music_provider_bindings_v2');
verify_schema(music_connect_ready($db)&&!music_connect_v2_ready($db),'Earlier Connect tools stay available before v2 upgrade');
$db->exec("INSERT INTO music_provider_progress_v1 VALUES ('stable','approved',1,2)");
music_connect_install($db);
verify_schema(music_connect_ready($db)&&$db->query('SELECT phase FROM music_provider_progress_v1')->fetchColumn()==='approved','Upgrade repeat preserves prior approval');
verify_schema(music_connect_v2_ready($db),'V2 upgrade adds both tables');
$db->exec('ALTER TABLE music_provider_requests_v2 RENAME TO saved_requests');
$db->exec('CREATE TABLE music_provider_requests_v2 AS SELECT * FROM saved_requests WHERE 1=0');
verify_schema(!music_connect_v2_ready($db),'Missing unique request hash blocks new approvals');
$db->exec('DROP TABLE music_provider_requests_v2');
$db->exec('ALTER TABLE saved_requests RENAME TO music_provider_requests_v2');
$db->exec('ALTER TABLE music_film_receipts_v1 RENAME TO saved_receipts');
$db->exec('CREATE TABLE music_film_receipts_v1 AS SELECT * FROM saved_receipts WHERE 1=0');
verify_schema(!music_connect_ready($db),'Missing compound receipt key blocks duplicate settlement');
$db->exec('CREATE UNIQUE INDEX wrong_scope ON music_film_receipts_v1(opportunity)');
verify_schema(!music_connect_ready($db),'An unrelated unique key does not satisfy site scope');
$db->exec('DROP TABLE music_film_receipts_v1');
$db->exec('ALTER TABLE saved_receipts RENAME TO music_film_receipts_v1');
$db->exec('ALTER TABLE music_provider_units_v1 DROP COLUMN payment_ref');
verify_schema(!music_connect_ready($db),'Missing payment field blocks readiness');
try{music_connect_install($db);throw new LogicException('Damaged schema accepted');}
catch(MusicProviderV1Exception $e){verify_schema($e->publicCode==='schema_unavailable','Incomplete restore requires explicit repair');}
verify_schema($db->query('SELECT phase FROM music_provider_progress_v1')->fetchColumn()==='approved','Prior records survive a refused upgrade');
