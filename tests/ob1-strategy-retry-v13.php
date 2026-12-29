<?php
declare(strict_types=1);

// Force a genuine interruption after the activity checkpoint using a
// disposable SQLite trigger. No provider, browser or live worker required.
if(PHP_SAPI!=='cli'||!in_array($argv[1]??null,['--open','--closed'],true))exit(64);
$mode=substr($argv[1],2);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/ob1-management-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-v1.php';
if($mode==='open')$pdo->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
    ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
[$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($pdo,$one,$binding);
$before=scope_messages();
$run=static fn()=>vp3_agent_loop_pass_v1($pdo,$one,$binding,time(),'timer');
$load=static fn()=>vp3_loop_load_v1($pdo,$scope,$epochs);
$pdo->exec("CREATE TEMP TRIGGER interrupted BEFORE INSERT ON agent_memory_items
    WHEN NEW.subject=".$pdo->quote(VP3_MGMT_KEY_V1)." BEGIN SELECT RAISE(ABORT,'test interruption'); END");
$first=$run();
$loop=$load();
scope_check(in_array($first['productivity'],['saved','partial'],true)&&$first['management']==='unavailable'
    &&!isset($loop['management'])&&count($loop['roles'])===29&&$loop['presence']===($mode==='open'?'recent':'away'),
    '2.09 All roles have observations with no completed management decision');
$pdo->exec('DROP TRIGGER interrupted');
$second=$run();
$restored=$load();
scope_check(in_array($second['management_retry']??null,['saved','partial'],true)
    &&$restored['management']['at']===$loop['at']&&$restored['cycles']===$loop['cycles']
    &&count(vp3_mgmt_load_v1($pdo,$scope,$epochs)['reviews'])===29,
    '2.09 Restart completes exactly the interrupted version before a fresh inspection');
scope_check(!isset($run()['management_retry'])&&$restored===$load(),'2.09 Replaying the same observation has no effect');
$changed=$loop;
$changed['version_v13']=str_repeat('f',64);
agent_brain_v122_upsert_system_memory($live,'initiative_sweep',VP3_LOOP_SUBJECT_V1,'Private specialist activity and handoffs.',$changed);
scope_check(($run()['management_retry']??null)==='superseded'&&!isset($load()['management'])
    &&!isset($run()['management_retry'])&&scope_messages()===$before,
    '2.09 A superseded version gets no action and no further retry');
echo "OB1_STRATEGY_RETRY_V13=PASS mode=$mode roles=29\n";
