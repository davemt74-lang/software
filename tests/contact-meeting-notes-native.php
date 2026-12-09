<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/companion-tools-schema.php';
require_once dirname(__DIR__).'/includes/companion-contact-card.php';
require_once dirname(__DIR__).'/includes/contact-meeting-notes.php';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$dsn=getenv('VP3_TEST_MYSQL_DSN');
if($dsn){
    $serverDsn=rtrim(preg_replace('/;dbname=[^;]+/i','',$dsn),';');
    $pass=(string)getenv('VP3_TEST_MYSQL_PASS');
    $server=new PDO($serverDsn,'root',$pass,$options);
    $name='meeting_notes_'.bin2hex(random_bytes(6));
    $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    register_shutdown_function(static fn()=>$server->exec("DROP DATABASE `$name`"));
    $db=new PDO("$serverDsn;dbname=$name",'root',$pass,$options+[PDO::ATTR_EMULATE_PREPARES=>false]);
}else{
    $db=new PDO('sqlite::memory:',null,null,$options);
    $db->exec('PRAGMA foreign_keys=ON');
}
function checkNote(bool $ok):void{if(!$ok)throw new RuntimeException('Meeting note assertion failed.');}
$db->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INT NOT NULL)');
$db->exec('CREATE TABLE crm_contacts(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,name VARCHAR(120),status VARCHAR(12))');
$db->exec("INSERT INTO users VALUES (1,1),(2,1)");
$db->exec("INSERT INTO crm_contacts VALUES (10,1,'A','active'),(11,1,'B','active'),(12,2,'C','active')");
vp3_companion_tools_schema($db);
vp3_companion_tools_schema($db);
$input=['contact_id'=>10,'request_id'=>'10000000-6666-4444-8888-000000000001','note'=>'Phoenix café: pistachio paste.'];
$id=vp3_meeting_note_save($db,1,$input)['note_id'];
checkNote($id===vp3_meeting_note_save($db,1,$input)['note_id']);
try{vp3_meeting_note_save($db,2,$input);throw new LogicException('foreign contact');}catch(RuntimeException $e){checkNote($e->getCode()===403);}
try{vp3_meeting_note_save($db,1,['contact_id'=>11]+$input);throw new LogicException('reused key');}catch(RuntimeException $e){checkNote($e->getCode()===409);}
for($i=2;$i<=22;$i++)vp3_meeting_note_save($db,1,['request_id'=>sprintf('10000000-6666-4444-8888-%012d',$i),'note'=>'Other meeting '.$i]+$input);
$page=vp3_meeting_note_list($db,1,$input);
checkNote(count($page['notes'])===20);
$older=vp3_meeting_note_list($db,1,['before'=>$page['before']]+$input);
checkNote(count($older['notes'])===2 && $older['before']===0 && (int)$older['notes'][1]['id']===$id);
$plan=vp3_meeting_note_plan('Who had the pistachio paste?');
checkNote(vp3_meeting_note_matches($db,1,$plan['words'])===[$id]);
checkNote(vp3_meeting_note_matches($db,2,$plan['words'])===[]);
checkNote(vp3_meeting_note_matches($db,1,['café'])===[$id]);
$db->exec("UPDATE crm_contacts SET status='archived' WHERE id=10");
checkNote(vp3_meeting_note_matches($db,1,$plan['words'])===[]);
echo "PASS meeting note upgrade, idempotent writes, history paging, Unicode recall and archived/foreign contact isolation\n";
