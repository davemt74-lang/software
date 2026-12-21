<?php
declare(strict_types=1);
require __DIR__.'/agent-initiative-task-lists-v1.php';
require_once dirname(__DIR__).'/includes/agent-ob1-review-v4.php';
require_once dirname(__DIR__).'/includes/agent-initiative-errors-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-office-entry-source-v1.php';
vp3_role_install_v3($pdo);
$policy=office_binding($scope)+['revision'=>str_repeat('4',32)];
$uid=$scope['user'];
$key='specialist:office:task-list:95000';
$pdo->exec("UPDATE agent_memory_items SET memory_text='Reserve a separate 20 amp power circuit.' WHERE id=51200");
$inventory=vp3_initiative_office_entry_source_v1($pdo,$scope,$policy,'task-list:95000');
task_lists_check($inventory['limited']&&$inventory['record']['progress']['total']===201
    &&!in_array(51200,array_column($inventory['record']['items'],'id'),true),'the first review cannot certify 201 members from the sample');
$epochs=['tasks'=>hash('sha256','current task permission')];
$source=[$key=>['ref'=>$key,'kind'=>'specialist_finding','specialist'=>'tasks','status'=>'ready',
    'coverage'=>'limited','inventory_revision'=>$inventory['revision']]];
$read=static fn()=>vp3_ob1_task_page_v4($pdo,$uid,$policy,$epochs,$source);
$ack=static fn($row,$run)=>vp3_ob1_task_ack_v4($pdo,vp3_role_scope_v3($uid,$policy),$epochs['tasks'],$row,$run);
$original=$read();
$pdo->beginTransaction();$ack($original,900);$pdo->rollBack();
task_lists_check($read()===$original,'a rolled-back worker receipt leaves the same detail page due');
$seen=[];$turn=0;
while($page=$read()){
    if(++$turn>60)throw new RuntimeException('No progress on list.');
    foreach($page['page']['items'] as $member)$seen[]=$member;
    $pdo->beginTransaction();$ack($page,900+$turn);$pdo->commit();
    $last=$page;
}
task_lists_check(array_column($seen,'position')===range(1,201)&&$seen[200]['id']===51200
    &&str_contains($seen[200]['text'],'power circuit'),'the planner reaches the power requirement at position 201 exactly once');
task_lists_check($last['status']==='shortened'&&!str_contains(json_encode($pdo->query("SELECT * FROM vp3_role_journal_v3")->fetchAll()),'power circuit'),
    'early multibyte excerpts keep text coverage partial even after all positions, with no saved task text');
$pdo->beginTransaction();
try{$ack($original,999);throw new LogicException('Duplicate accepted.');}
catch(Vp3InitiativeSourcesChangedV1){$pdo->rollBack();}
$pdo->exec("UPDATE agent_memory_items SET memory_text='Revised power requirement' WHERE id=51200");
try{$read();throw new LogicException('Old inventory accepted.');}
catch(Vp3InitiativeSourcesChangedV1){}
$source[$key]['inventory_revision']=vp3_initiative_office_entry_source_v1($pdo,$scope,$policy,'task-list:95000')['revision'];
$review=vp3_ob1_task_page_v4($pdo,$uid,$policy,$epochs,$source);
task_lists_check($review['page']['after']===0,'a new inventory starts a separate reading position');
echo "OB1_TASKS_V4=PASS ($turn detail pages)\n";
