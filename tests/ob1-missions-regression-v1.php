<?php
declare(strict_types=1);

/** Local-only fixture. Real Mission reader, evidence builder and OB1 verification. */
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../includes/agent-initiative-runtime-v1.php';
require_once __DIR__.'/../includes/cloud-missions-v1.php';
function has_permission($permission,$user){return in_array($permission,['account.access','chat.access'],true)&&$user['id']===1;}
function table_exists($table){return in_array($table,['agent_cloud_missions_v1','agent_workflow_runs','agent_workflow_actions'],true);}
function column_exists($table,$field){return false;}
function url($path){return $path;}
function agent_brain_schema_ready(){return false;}
function personal_capability_has_v242($key,$user){return false;}
function user_agent_get_v236($db,$uid,$aid){return $uid===1&&$aid===7?['id'=>7,'is_active'=>1]:null;}
function user_agent_principal_v236($user,$agent){
    return ['agent_id'=>$agent['id']??0,'kind'=>$agent?'user_agent':'system','owner_user_id'=>$user['id']];
}
function calendar_schedule_awareness_snapshot_v1330($db,$user,$now,$limit,$includeHomeServer){
    static $start;
    $start??=gmdate('Y-m-d H:i:s',time()+300);
    return ['available'=>true,'timezone'=>'UTC','upcoming'=>[],'current'=>null,'conflicts'=>[],'starts_soon'=>true,
        'next'=>['ref'=>'event-1','title'=>'Independent event','kind'=>'event','id'=>1,'start_local'=>$start]];
}
function check(bool $ok,string $test):void{
    if(!$ok)throw new RuntimeException("FAILED $test");
    echo "OK $test\n";
}
function missionRef(int $id):string{return sprintf('mission:c0000000-0000-0000-0000-%012d',$id);}
function addMission(PDO $db,int $id):void{
    $uuid=substr(missionRef($id),8);
    $db->prepare('INSERT INTO agent_cloud_missions_v1 VALUES (?,1,7,?)')->execute([$uuid,$id]);
    $db->prepare("INSERT INTO agent_workflow_runs VALUES (?,1,7,'cloud_mission',?,'cloud','Private Mission','approval_pending',?)")
        ->execute([$id,$uuid,gmdate('Y-m-d H:i:s',time()-1000+$id)]);
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INT);
    INSERT INTO users VALUES(1,1);
    CREATE TABLE agent_cloud_missions_v1(mission_id TEXT PRIMARY KEY,owner_user_id INT,agent_id INT,run_id INT);
    CREATE TABLE agent_workflow_runs(id INTEGER PRIMARY KEY,owner_user_id INT,agent_id INT,source_kind TEXT,source_key TEXT,execution_target TEXT,title TEXT,status TEXT,updated_at TEXT);
    CREATE TABLE agent_workflow_actions(id INTEGER PRIMARY KEY,run_id INT,owner_user_id INT,sequence_no INT,result_json TEXT);");
$user=['id'=>1];
$principal=user_agent_principal_v236($user,['id'=>7]);
$now=new DateTimeImmutable('now');
for($id=1;$id<=6;$id++)addMission($db,$id);
$refs=['calendar:event-1',...array_map('missionRef',range(1,6))];
$read=fn($refs)=>vp3_initiative_evidence_v1($db,$user,$now,selectedRefs:$refs,agentId:7);
$initial=$read($refs);
check(count($initial)===7,'baseline independent event and six verified Missions');
$sources=array_column($initial,'revision','ref');
for($id=7;$id<=42;$id++)addMission($db,$id);
[$coverage,$page]=vp3_catch_up_missions_v1($db,$user,$principal,$now,true);
check($coverage==='limited'&&count($page)===20&&!in_array(missionRef(1),array_column($page,'id'),true),'bounded discovery');
$verify=fn($sources,$changes=null,$omit=false,$caps=[])=>vp3_initiative_current_sources_v1($db,$user,$sources,false,[],7,$caps,$omit,$changes);
check($verify($sources)===$initial,'exact verification survives a newer page of Missions');
function get_knowledge_item($id){return null;}
$db->exec("UPDATE agent_workflow_runs SET title='Changed private title' WHERE id=2;
    UPDATE agent_workflow_runs SET status='completed' WHERE id=3;");
$action=$db->prepare('INSERT INTO agent_workflow_actions VALUES(?,?,1,1,?)');
$action->execute([4,4,'{"mission_output":"private","source_refs":"knowledge:99"}']);
$action->execute([5,5,'{malformed']);
$action->execute([6,6,'{"mission_output":"private","source_refs":"brain:99"}']); // No Brain table, verification fails.
$changes=new Vp3Ob1PlanChangesV1(str_repeat('a',32),$sources);
$kept=$verify($sources,$changes,true);
check(array_keys($kept)===['calendar:event-1',missionRef(1)],'mixed partial read keeps only independent verified sources');
$payload=['sources'=>$sources,'canonical_sources'=>$sources];
Vp3Ob1PlanChangesV1::narrow($payload,$kept);
check($payload['sources']===$payload['canonical_sources']&&$verify($payload['sources'])===$kept,'narrowed payload survives strict recheck');
check($changes->omittedMissionCount()===5,'Mission omissions counted separately from activity');
$receipt=$changes->receipt();
$record=json_encode(['effect_state'=>'idle','jobs'=>0]+$receipt,JSON_THROW_ON_ERROR);
$row=['status'=>'completed','action_status'=>'completed','error_class'=>'','result_json'=>$record,'receipt_json'=>$record,
    'completed_at'=>gmdate('Y-m-d H:i:s',time()-2),'id'=>100];
$details=vp3_initiative_runtime_assessment_v1($row);
check(vp3_initiative_runtime_assessment_v1(['receipt_json'=>'{}']+$row)===null,'DDD rejects mismatched action and receipt');
foreach(['changed','withdrawn','revoked','invalid','unavailable'] as $reason){
    check(($details['ob1_mission_'.$reason]??0)===1,"scoped count for $reason");
}
check(!preg_match('/private|c0000000|brain:99|knowledge:99|SQLSTATE/i',json_encode([$receipt,$details],JSON_THROW_ON_ERROR)),'no identifier, title, result or exception disclosure');
function rejects(callable $verify,string $reason,string $label):void{
    try{$verify();}
    catch(Vp3InitiativeSourcesChangedV1 $e){check($e->family==='missions'&&$e->change===$reason,$label);return;}
    catch(Vp3InitiativeSourceProofUnavailableV1 $e){check($e->family==='missions'&&$e->coverage===$reason,$label);return;}
    throw new RuntimeException("Expected rejection: $label");
}
foreach([2=>'revised',3=>'removed',4=>'access',5=>'limited',6=>'unavailable'] as $id=>$reason){
    $only=[missionRef($id)=>$sources[missionRef($id)]];
    $mixed=$payload['sources']+$only;
    $plan=new Vp3Ob1PlanChangesV1(str_repeat('a',32),$mixed);
    rejects(fn()=>$verify($only,new Vp3Ob1PlanChangesV1(str_repeat('a',32),$only),true),$reason,"reject empty plan ($reason)");
    rejects(fn()=>$verify($mixed),$reason,"reject changed job ($reason)");
    foreach(['before_request','recheck','before_save'] as $stage){
        $plan->stage=$stage;
        rejects(fn()=>$verify($mixed,$plan,true),$reason,"reject $stage ($reason)");
    }
}
$forged=$payload['sources']+[missionRef(4)=>$sources[missionRef(4)]];
rejects(fn()=>$verify($forged,new Vp3Ob1PlanChangesV1(str_repeat('a',32),$forged),true,[missionRef(4)=>'bound']),'access','cannot remove capability dependency');
$db->exec("UPDATE agent_workflow_runs SET owner_user_id=2 WHERE id=7;
    UPDATE agent_cloud_missions_v1 SET owner_user_id=2 WHERE run_id=7;
    UPDATE agent_workflow_runs SET agent_id=8 WHERE id=8;
    UPDATE agent_cloud_missions_v1 SET agent_id=8 WHERE run_id=8;
    UPDATE agent_workflow_runs SET source_key=upper(source_key) WHERE id=9;
    UPDATE agent_workflow_runs SET execution_target='private' WHERE id=10;");
check(!$read(array_map('missionRef',[7,8,9,10])),'no cross-owner, cross-agent, wrong binding or private result');
check(!$read(array_map('missionRef',range(11,31))),'oversize rechecks never fall back to discovery');
check(!$read([strtoupper(missionRef(1)),missionRef(1)."'",'mission:bad']),'noncanonical references rejected');
check(vp3_catch_up_missions_v1($db,$user,['owner_user_id'=>2]+$principal,$now,true,[missionRef(1)])===['forbidden',[]],'mismatched principal denied');
$db->exec('UPDATE agent_workflow_runs SET agent_id=NULL WHERE id=11;
    UPDATE agent_cloud_missions_v1 SET agent_id=0 WHERE run_id=11;');
$systemRefs=[missionRef(11),missionRef(12)];
$system=vp3_initiative_evidence_v1($db,$user,$now,selectedRefs:$systemRefs,agentId:0);
check(array_keys($system)===[missionRef(11)]&&array_keys($read($systemRefs))===[missionRef(12)],'system and user Agent namespaces remain separate');
$db->exec('DROP TABLE agent_cloud_missions_v1');
$plan=new Vp3Ob1PlanChangesV1(str_repeat('a',32),$payload['sources']);
check(array_keys($verify($payload['sources'],$plan,true))===['calendar:event-1'],'outage leaves independent event available');
rejects(fn()=>$verify($payload['sources']),'unavailable','query failure is retryable, never proof of withdrawal');
// A report-only review is bound independently and has no assignment
// sources. A disappearing Mission may never stand in for its report key.
require_once __DIR__.'/../includes/agent-review-decisions-v8.php';
require_once __DIR__.'/../includes/agent-initiative-specialist-reports-v1.php';
$reports=[['specialist'=>'tasks','state'=>'ready']];
$inputs=vp3_review_inputs_v8(['tasks'=>[],'ob1'=>[]],[],$reports);
check(array_column($inputs,'report_count')===[1,1]&&array_sum(array_column($inputs,'evidence_count'))===0,
    'report-only contract reviews the reporting role and OB1 without Mission evidence');
$binding=['conversation_id'=>41,'agent_id'=>7,'owner_user_id'=>1,'revision'=>str_repeat('a',32)];
try{
    vp3_initiative_specialist_report_only_v1($db,$user,$binding,str_repeat('f',64));
    throw new RuntimeException('Unverified report key accepted.');
}catch(Vp3InitiativeSourcesChangedV1 $error){
    check($error->family==='specialist_reports'&&$error->change==='superseded','unverified report cannot replace missing Mission authority');
}
$db->exec('UPDATE users SET is_active=0');
try{$verify($payload['sources'],$plan,true);throw new RuntimeException('Inactive user accepted.');}
catch(RuntimeException $error){check($error->getCode()===403,'inactive user rejected before narrowed planning');}
