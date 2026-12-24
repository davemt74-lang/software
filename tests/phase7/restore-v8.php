<?php
declare(strict_types=1);

// Exercise upgrades and recovery only on a second copy of the disposable team's database.
if(PHP_SAPI!=='cli'||function_exists('db')||!getenv('VP3_REHEARSAL_TICKET'))exit(64);
require_once dirname(__DIR__,2).'/includes/specialist-events-v1.php';
$dir=realpath(sys_get_temp_dir());
if(!$dir||$dir!==realpath((string)getenv('TMPDIR')))exit(64);
$file=$dir.'/snapshot.sqlite';
$copy=$dir.'/upgrade-copy.sqlite';
if(!is_file($file)||is_link($file)||file_exists($copy)||is_link($copy))exit(65);
$hash=hash_file('sha256',$file);
if(!copy($file,$copy))throw new RuntimeException('Disposable copy unavailable');
$open=static fn()=>new PDO('sqlite:'.$copy,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db=$open();
if($db->query('SELECT ticket FROM rehearsal_origin_v8')->fetchColumn()!==getenv('VP3_REHEARSAL_TICKET'))exit(66);
$records=static function(PDO $db):array{
    $evidence=[];
    foreach(['users','user_agents','chat_conversations','chat_messages','agent_memory_items','agent_workflow_runs',
        'agent_workflow_actions','agent_workflow_receipts','vp3_role_journal_v3','vp3_owner_decisions_v6',
        'vp3_owner_evidence_v8','vp3_specialist_events_v1','vp3_production_tasks_v1'] as $table){
        $rows=$db->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
        $evidence[$table]=[count($rows),hash('sha256',serialize($rows))];
    }
    return $evidence;
};
$original=$records($db);
for($pass=1;$pass<=2;$pass++){
    vp3_specialist_events_install_v1($db);
    if(!vp3_owner_evidence_ready_v8($db)||$records($db)!==$original)
        throw new RuntimeException('Upgrade changed retained records');
}
// Simulate process loss during an uncommitted journal transition. No worker can
// observe this controller, and no application credentials or live DB are loaded.
$db->beginTransaction();
if(!$db->exec("UPDATE vp3_role_journal_v3 SET ob1_epoch=0 WHERE owner_id=1 AND kind='inspection' AND ob1_epoch>0"))
    throw new RuntimeException('No completed handoff to interrupt');
$db=null;
$restored=$open();
if($restored->query('PRAGMA quick_check')->fetchColumn()!=='ok'||$original!==$records($restored)
    ||!hash_equals($hash,hash_file('sha256',$file)))throw new RuntimeException('Interrupted write changed the original or restored data');
echo "RESTORE_V8=PASS installations=2 table_sets=".count($original)." interrupted=1\n";
