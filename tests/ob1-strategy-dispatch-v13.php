<?php
declare(strict_types=1);
require __DIR__.'/agent-scheduler-dispatch-v9.php';
$db->exec('DELETE FROM agent_workflow_runs; DELETE FROM agent_workflow_actions');
$native(1,'commerce',3600,20,1200);
$db->exec("UPDATE agent_workflow_runs SET goal=json_set(goal,'$.tool','coordination.review',
    '$.coordination_priority','high') WHERE id=1");
$native(2,'planning',540,18,20);
$native(3,'tasks',599,18,800);
$native(4,'media',2000,10,5);
check($open()[0]===2&&$waiting()===2&&$claim()===2,'2.01 An imminent setup deadline overrides automatic high coordination before claim');
check($open()[0]===3&&$waiting()===3&&$claim()===3,'2.02 The next earliest setup still precedes automatic high priority');
check($open()[0]===1&&$waiting()===1&&$claim()===1,'2.01 Existing commitments retain their turn after urgent setup');
check($claim()===4,'2.03 Independent listening analysis remains available');
echo "OB1_STRATEGY_DISPATCH_V13=PASS\n";
