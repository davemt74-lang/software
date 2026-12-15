<?php
declare(strict_types=1);

define('VP3_COORDINATION_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-coordination-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-schedule-v1.php';
require_once dirname(__DIR__).'/includes/agent-morning-brief-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-v1.php';

$owner['timezone']='America/Phoenix';$agent=7;$chat=11;
$binding=vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>$chat],'on',null)['initiative_policy'];
$morning=(new DateTimeImmutable('now',new DateTimeZone('America/Phoenix')))->setTime(8,0);

// The phone ledger is otherwise absent in the coordinator fixture. Exercise
// an unanswered question in a custom agent's private Main Feed with no mail.
$pdo->exec("CREATE TABLE IF NOT EXISTS agent_main_feeds_v1(owner_user_id INT,conversation_id BIGINT)");
$pdo->exec("INSERT INTO agent_main_feeds_v1 VALUES(1,11)");
$pdo->exec("CREATE TABLE vp3_phone_devices_v1(owner_user_id INT,id CHAR(32),device_name VARCHAR(64),device_status VARCHAR(16),expires_at BIGINT)");
$pdo->exec("CREATE TABLE vp3_phone_communication_profiles_v1(owner_user_id INT,device_id CHAR(32),profile_id CHAR(32),revision INT,owner_requests INT,holder_requests INT)");
$pdo->exec("CREATE TABLE vp3_phone_information_v1(owner_user_id INT,device_id CHAR(32),profile_id CHAR(32),exchange_id CHAR(32),
    profile_revision INT,state VARCHAR(32),work_chat BIGINT,created_epoch BIGINT,expires_epoch BIGINT,work_id BIGINT,work_stage VARCHAR(20),
    work_next BIGINT,work_due BIGINT,work_question INT,message TEXT)");
$dev=str_repeat('a',32);$profile=str_repeat('c',32);$ref=str_repeat('d',32);
$at=min(time(),$morning->getTimestamp())-60;
$pdo->prepare("INSERT INTO vp3_phone_devices_v1 VALUES(1,?,'Dave','approved',?)")->execute([$dev,$at+86400]);
$pdo->prepare("INSERT INTO vp3_phone_communication_profiles_v1 VALUES(1,?,?,1,1,1)")->execute([$dev,$profile]);
$pdo->prepare("INSERT INTO vp3_phone_information_v1 VALUES(1,?,?,?,1,'accepted',0,?,?,0,'',0,0,1,'Kitchen fixture')")
    ->execute([$dev,$profile,$ref,$at,$at+86400]);
$posted=agent_commerce_atomic_pa2($pdo,static function()use($pdo,$owner,$binding,$morning):bool{
    vp3_initiative_owner_lock_v1($pdo,$owner);
    return vp3_morning_brief_v1($pdo,$owner,$binding,['items'=>[],'coverage'=>[]],$morning);
});
canvas_pipeline_check($posted,'a pending phone question can trigger the brief');
$row=$pdo->query("SELECT * FROM chat_messages WHERE role='assistant' AND conversation_id=11 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$read=fn($display)=>vp3_coordination_chat_history_v1($pdo,$owner,$agent,$chat,[$row],$display)[0];
$display=$read(true);
canvas_pipeline_check(!str_contains(json_encode($row),'Kitchen fixture'),'no request text in persisted brief');
canvas_pipeline_check(str_contains($display['message'],'Kitchen fixture')&&str_contains($display['message'],'Answer the phone'),'authorized display includes the request and suggested intervention');
canvas_pipeline_check(str_contains($display['context_json'],$ref),'current owner gets the exact request link');
canvas_pipeline_check(!str_contains(json_encode($read(false)),'Kitchen fixture'),'no request text in model history');
$pdo->exec("UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0");
$after=$read(true);
canvas_pipeline_check(!str_contains(json_encode($after),'Kitchen fixture')&&!str_contains(json_encode($after),$ref),'withdrawal removes both the phone text and the link');
echo "PASS authorized Morning Briefing with live phone item and revocation\n";
