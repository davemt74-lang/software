<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require_once dirname(__DIR__).'/includes/specialist-events-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-v1.php';

$checks=0;
function installation_v8(bool $ok,string $description):void
{
    global $checks;
    if(!$ok)throw new LogicException($description);
    ++$checks;
    echo "PASS $description\n";
}

$upgrade=file_get_contents(dirname(__DIR__).'/upgrade.php');
installation_v8(str_contains($upgrade,'&& vp3_role_delivery_schema_ready_v8($schemaConnection)'),
    'The normal upgrade page checks delivery readiness');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE vp3_main_receipts_v2(
    event_ref CHAR(32) PRIMARY KEY,installation CHAR(32) NOT NULL,proof_hash CHAR(64) NULL,
    category VARCHAR(50) NOT NULL,post_epoch BIGINT NOT NULL,attempt_epoch BIGINT NOT NULL,
    accepted_epoch BIGINT NOT NULL DEFAULT 0,observed_epoch BIGINT NOT NULL DEFAULT 0,
    outcome VARCHAR(24) NOT NULL DEFAULT 'uncertain',message_id BIGINT NOT NULL DEFAULT 0,
    open_hash CHAR(64) NULL,opened_epoch BIGINT NOT NULL DEFAULT 0);
    INSERT INTO vp3_main_receipts_v2(event_ref,installation,category,post_epoch,attempt_epoch,message_id)
        VALUES('past','device','chat',10,20,242)");
vp3_specialist_events_install_v1($db);
$db->exec('DROP TABLE vp3_report_attention_v8');
installation_v8(!vp3_attention_ready_v8($db)&&str_contains($upgrade,'&& vp3_attention_ready_v8($schemaConnection)'),
    'An earlier installation requests the additive attention upgrade');
vp3_specialist_events_install_v1($db);
installation_v8(vp3_attention_ready_v8($db)&&schema_metadata_index_exists($db,'vp3_report_attention_v8','attention_due_v8'),
    'Repeated installation restores the private decision review and due index');
$before=$db->query('PRAGMA schema_version')->fetchColumn();
installation_v8(!vp3_role_delivery_schema_ready_v8($db)&&$db->query('PRAGMA schema_version')->fetchColumn()===$before,
    'Checking an existing installation detects missing receipt storage without running DDL');
vp3_main_feed_install_v1($db);
installation_v8(vp3_role_delivery_schema_ready_v8($db),'The normal installers satisfy the preflight');
foreach(['role_objective_v8','role_delivery_v8','main_receipt_source'] as $index){
    $db->exec("DROP INDEX $index");
    installation_v8(!vp3_role_delivery_schema_ready_v8($db),"A partial upgrade missing $index is detected");
    vp3_specialist_events_install_v1($db);
    vp3_main_feed_install_v1($db);
    installation_v8(vp3_role_delivery_schema_ready_v8($db),"Running the installers again restores $index");
}
installation_v8($db->query('SELECT event_ref,outcome,message_id,source_ref FROM vp3_main_receipts_v2')
    ->fetchAll(PDO::FETCH_NUM)===[['past','uncertain',242,null]],'A legacy receipt survives unchanged without a fabricated origin');
$fresh=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
vp3_main_feed_install_v1($fresh);
vp3_specialist_events_install_v1($fresh);
installation_v8(vp3_role_delivery_schema_ready_v8($fresh),'A new installation works in reverse installation order');
echo "SPECIALIST_DELIVERY_UPGRADE_V8=PASS ($checks checks)\n";
