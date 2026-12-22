<?php
declare(strict_types=1);

// Real Mission preparation, scheduling, workers, receipts and public-source checks, using fixture transports.
require __DIR__.'/agent-initiative-mission-evidence-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';

$readMission=static function(PDO $connection,array $scope):array{
    $offset=0;$all=[];
    do{
        [$status,$page,$offset]=vp3_delivery_mission_v5($connection,$scope,$offset);
        $all+=$page;
    }while($offset>0);
    return $all;
};
$refFor=static fn($id)=>vp3_role_hash_v3(['mission',[1,7,11,$id]]);
$byCase=static fn()=>array_column($readMission($reader,$scope),null,'case_ref');
$all=$byCase();
$pending=$refFor($unfinished['id']);
$verified=$refFor($multi['id']);
mission_capability_check($all[$verified]['observed']==='steps_receipted'&&$all[$verified]['verified_steps']===2
    &&$all[$pending]['observed']==='next_step_pending'&&$all[$pending]['verified_steps']===0&&count($all)>4,
    'receipt-backed work advances independently while another assignment remains pending across the page boundary');
mission_capability_check(!$readMission($reader,array_replace($scope,['conversation_id'=>12]))
    &&!str_contains(json_encode($all),'research.example.org'),'other Chats receive no Mission findings and excerpts stay private');
$mid=cloud_mission_row_v1($writer,$scope['user'],$multi['id']);
$rid=(int)$mid['run_id'];
$job=cloud_mission_row_v1($writer,$scope['user'],$unfinished['id']);
$waiting=(int)$job['run_id'];
$first=agent_workflow_actions_v1400($writer,1,$waiting)[0];
$writer->prepare("UPDATE agent_workflow_runs SET status='executing',current_action_id=?,lease_owner='fixture',
    lease_token='fixture',lease_expires_at=? WHERE id=?")->execute([$first['id'],gmdate('Y-m-d H:i:s',time()+300),$waiting]);
$writer->exec("UPDATE agent_workflow_actions SET status='executing' WHERE run_id=$waiting AND sequence_no=1");
mission_capability_check($byCase()[$pending]['observed']==='worker_busy','a live worker lease is distinct from a failed assignment');
$writer->exec("UPDATE agent_workflow_runs SET lease_expires_at='2000-01-01 00:00:00' WHERE id=$waiting");
$restart=new MissionCapabilityReadPDO('sqlite:'.$fixtureFile,null,null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$recovered=array_column($readMission($restart,$scope),null,'case_ref');
mission_capability_check($recovered[$pending]['observed']==='lease_needs_recovery'&&$recovered[$verified]===$all[$verified],
    'restart identifies an expired lease without reissuing the step or disturbing the verified Mission');
$success=$writer->query("SELECT * FROM agent_workflow_receipts WHERE run_id=$rid AND status='completed' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$copy=$success;unset($copy['id']);$copy['receipt_key']=hash('sha256','duplicate-success');
$writer->prepare('INSERT INTO agent_workflow_receipts('.implode(',',array_keys($copy)).')
    VALUES ('.implode(',',array_fill(0,count($copy),'?')).')')->execute(array_values($copy));
$secondReceipt=(int)$writer->lastInsertId();
mission_capability_check($byCase()[$verified]['observed']==='evidence_gap','two successful receipts cannot certify one step');
mission_capability_reject(fn()=>initiative_work_mission_evidence_v1($reader,1,$scope,$multi['id']),409,
    'the original decision brief also rejects duplicate success');
$writer->exec("DELETE FROM agent_workflow_receipts WHERE id=$secondReceipt");
$writer->prepare("UPDATE agent_workflow_receipts SET result_json='{}' WHERE id=?")->execute([$success['id']]);
mission_capability_check($byCase()[$verified]['observed']==='evidence_gap','a mismatched result cannot certify completion');
$writer->prepare("UPDATE agent_workflow_receipts SET result_json=? WHERE id=?")->execute([$success['result_json'],$success['id']]);
mission_capability_check($byCase()[$verified]===$all[$verified]&&$reader->writeAttempts===0&&$restart->writeAttempts===0
    &&$GLOBALS['missionCapabilityWebReads']===$webBefore&&count($GLOBALS['modelContexts']??[])===$modelsBefore,
    'only the original proof restores the finding with no dispatch, inference, web reads or database changes by either reader');
echo "GROUP_F_MISSIONS_V5=PASS\n";
