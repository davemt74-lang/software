<?php
declare(strict_types=1);

// Isolated, real SQLite settings and question writes, with and without a
// visible Chat signal. Actual elapsed browser exits are measured separately.
if(PHP_SAPI!=='cli'||!in_array($argv[1]??'',['--open','--closed'],true))exit(64);
$mode=substr($argv[1],2);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
foreach(['review-decisions-v8','owner-decisions-v6','discovery-learning-v1','initiative-style-v2','initiative-followthrough-v1',
    'project-board-v1','task-lists-v1','stoneward-cases-v1','finding-engagement-v1','coordination-work-v1'] as $module)
    require_once dirname(__DIR__).'/includes/agent-'.$module.'.php';
vp3_role_install_v3($pdo);
vp3_owner_install_v6($pdo);
$pdo->exec("ALTER TABLE users ADD COLUMN role TEXT");
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
if($mode==='closed')$pdo->exec('DELETE FROM agent_activity_state');
$binding=vp3_initiative_policy_v1($one,17);
vp3_agent_memory_scope_set_current_v410(1,17);
$catalog=vp3_specialist_catalog_v1();
foreach($catalog as $id=>$def)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
$access=vp3_specialist_cycle_access_v1($pdo,$one);
$pdo->exec('CREATE TABLE agent_personal_settings_v1(owner_user_id INTEGER,agent_id INTEGER,specialist TEXT,setting_name TEXT,body_json TEXT)');
$scope=hash('sha256',json_encode([$binding['revision'],1,17,170],JSON_THROW_ON_ERROR));
$now=time();
$ledger=[];$checks=0;
$assert=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException($label);
    ++$checks;
};
$check=static function(string $id,string $kind,bool $pass,string $case)use($mode,&$ledger,$assert):void{
    $assert(!isset($ledger[$id][$kind])&&$pass,$id.' / '.$kind.' / '.$case);
    $ledger[$id][$kind]=['result'=>'pass','case'=>$case];
};
$insert=$pdo->prepare("INSERT INTO agent_personal_settings_v1 VALUES(1,17,?,'response_learning',?)");
$update=$pdo->prepare("UPDATE agent_personal_settings_v1 SET body_json=? WHERE specialist=?");
$roleSet=[];$activities=0;
foreach($catalog as $id=>$def){
    $assert($access[$id]['allowed']&&$access[$id]['ready'],'Fixture access '.$id);
    $body=vp3_response_initial_v1(vp3_response_stamp_v1($scope,$access[$id]));
    $roleSet[$id]=['name'=>$def['label'],'busy'=>false,'stamp'=>$body['stamp']];
    foreach(vp3_adapt_activities_v1($id) as $task=>$label){
        $entry=vp3_adapt_select_v1($body,$task);
        $entry['follow']=false;$entry['style']='detail';
        $body['activities'][$task]=$entry;$activities++;
    }
    $insert->execute([$id,json_encode($body,JSON_THROW_ON_ERROR)]);
    $cue=static fn($activity)=>vp3_response_planner_v1($pdo,$one,$binding,[$id=>$access[$id]],$now,$id,$activity)[$id]??null;
    $only=static fn()=>vp3_response_planner_v1($pdo,$one,$binding,[$id=>$access[$id]],$now);
    $seen=[];$paused=$body;
    foreach($body['activities'] as $activity=>$profile){
        $seen[$activity]=$cue($activity);
        $assert($seen[$activity]===vp3_adapt_styles_v1($id,$activity)['detail']['cue'],'Activity selection '.$id.' '.$activity);
        $paused['activities'][$activity]['paused']=true;
    }
    $check($id,'authorized',$seen&&!$only()&&$cue('')===null,'Specialist-only activity cues');
    $update->execute([json_encode($paused),$id]);
    $denied=0;
    foreach($seen as $task=>$expected)if($cue($task)===null)$denied++;
    $check($id,'withheld',$denied===count($seen)&&!$only(),'Paused tasks remain private');
    $update->execute([json_encode($body),$id]);
    $repeat=[];
    foreach($seen as $task=>$expected)$repeat[$task]=$cue($task);
    $check($id,'replay',$repeat===$seen&&$cue('unknown')===null,'Re-read saved instructions without extra learning');
}
$assert($activities===58,'All supported task activities');
$assert(vp3_adapt_task_v1('research','compare sources')===''&&vp3_adapt_task_v1('research',"compare\nsources")===''
    &&vp3_adapt_task_v1('research','compare')==='compare','No private prose guess');
$assert(vp3_initiative_activity_v14('tasks',['tool'=>'tasks.lists.read'])==='list'
    &&vp3_initiative_activity_v14('research',['tool'=>'work.prepare_private','focus'=>'compare sources'])==='','Typed drafts');
$assert((int)$pdo->query("SELECT count(*) FROM agent_activity_state WHERE user_id=1")->fetchColumn()===($mode==='open'?1:0),'Visibility state');
$ctx=['tool'=>'coordination.review','binding'=>$binding,'primary'=>'task:1','coordination_priority'=>'normal',
    'coordination_route'=>['action'=>'ask','specialist'=>'tasks']];
$question=['state'=>'needs_owner','type'=>'initiative_coordination','question'=>'Should I proceed?','situation_id'=>'first',
    'next_step'=>'Draft a review','evidence_revisions'=>['task:1'=>'v1','calendar:event:1'=>'shared']];
$gate=static fn($goal,$q)=>vp3_coordination_question_gate_v1($pdo,$goal,$q,$now,$one);
$check('ob1','authorized',$gate($ctx,$question)==='ready','Current owner choice');
$seed=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
    VALUES(170,NULL,'assistant',?,?,?)");
for($i=1;$i<=85;$i++){
    $key='task:'.$i;
    $out=['evidence_revisions'=>[$key=>'v1','calendar:event:1'=>'shared']]+$question;
    $identity=vp3_coordination_identity_v14(['primary'=>$key]+$ctx,$out);
    $metadata=['source'=>'agent_initiative','initiative_work'=>['agent_id'=>17,'question_v14'=>$identity],
        'initiative_followthrough_state'=>['state'=>'open'],'initiative_output'=>$out];
    $seed->execute([$out['question'],json_encode($metadata),gmdate('Y-m-d H:i:s',$now-($i===1?8*86400:360))]);
}
$other=['primary'=>'task:999']+$ctx;
$otherQuestion=['evidence_revisions'=>['task:999'=>'v1','calendar:event:1'=>'shared']]+$question;
$assert($gate($other,$otherQuestion)==='ready','Shared reference is not a duplicate');
$minute=(int)gmdate('G',$now)*60+(int)gmdate('i',$now);
$pdo->prepare("INSERT INTO vp3_owner_quiet_v6 VALUES(?,?,?,?,?,?,'UTC',1)")->execute([...vp3_role_scope_v3($one,$binding),$minute,($minute+30)%1440]);
$check('ob1','withheld',$gate($other,$otherQuestion)==='question_spacing','Respect owner hours');
$check('ob1','replay',$gate($ctx,$question)==='duplicate','Eighty-fifth question survives eight days and delayed read');
$pdo->exec('DELETE FROM vp3_owner_quiet_v6');
$assert($gate($ctx,$question)==='duplicate'&&$gate($other,$otherQuestion)==='ready','Release rechecks duplicate identity');
$assert(vp3_engagement_quiet_end_v13(['active'=>true,'timezone'=>'America/New_York','start'=>'00:00','end'=>'02:00'],strtotime('2026-11-01 05:30:00 UTC'))===strtotime('2026-11-01 07:00:00 UTC'),'Repeated local hour');
$rule=vp3_ob1_repeat_rule_v14('Skip today','America/Phoenix',strtotime('2026-12-29 06:59:00 UTC'));
$assert($rule['until']===strtotime('2026-12-29 07:00:00 UTC')
    &&vp3_ob1_repeat_rule_v14('Do not suggest this again','UTC',$now)['type']==='standing'
    &&vp3_ob1_repeat_rule_v14('Ask when the evidence changes','UTC',$now)['type']==='changed'
    &&vp3_ob1_repeat_rule_v14('Skip today but confirm tomorrow','UTC',$now)===null,'Owner scope and midnight');
$chain=[];
for($i=1;$i<=13;$i++){
    $text='Revision '.$i;
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(170,1,'user',?,'{}',CURRENT_TIMESTAMP)")->execute([$text]);
    $chain[]=['id'=>(int)$pdo->lastInsertId(),'digest'=>hash('sha256',$text)];
}
$review=static fn($list)=>vp3_ob1_instructions_v13($pdo,1,170,['continuation_reply_message_id'=>PHP_INT_MAX,'instruction_chain_v13'=>$list],'Do not proceed');
$valid=array_slice($chain,0,12);
$assert(str_contains($review($valid),'Do not proceed'),'Twelve corrections preserve latest instruction');
$pdo->exec("DELETE FROM chat_messages WHERE id=".$chain[4]['id']);
foreach([$chain,$valid,array_reverse(array_slice($valid,0,3))] as $broken){
    try{$review($broken);throw new LogicException('Accepted broken history');}catch(RuntimeException $e){$assert($e->getCode()===409,'Broken history withheld');}
}
$case=['kind'=>'album_trend','state'=>'open','scope'=>'music','album_title'=>'Same title','album_results'=>['media'],
    'key'=>hash('sha256','release1'),'episode'=>hash('sha256','ep1'),'revision'=>hash('sha256','r1')];
$site=['scopes'=>'music','status'=>'current','incomplete'=>[]];
$getRefs=static fn($cases)=>vp3_plan_release_refs_v2([['cases'=>$cases]+$site],$scope);
$releaseRefs=$getRefs([$case,['key'=>hash('sha256','release2')]+$case]);
$ref=array_key_first($releaseRefs);
$assert(count($releaseRefs)===2&&count(array_unique($releaseRefs))===2,'Distinguish same title releases');
$assert(!$getRefs([['album_hold'=>true]+$case,['album_results'=>[]]+$case,['uncertain'=>true]+$case]),'No unsupported campaign');
$assert(!isset($getRefs([['revision'=>hash('sha256','r2')]+$case])[$ref]),'Changed release invalidates approval');
$plan=['goal'=>'Album campaign','extra'=>['Review the booklet','Compare two proposals','Review facts'],'due'=>$now+10*86400,'release_ref'=>$ref];
$preview=vp3_plan_preview_v1($plan,$roleSet,['load'=>[],'history'=>[]],$now);
$assert($preview['spec']['kind']==='release'&&count($preview['steps'])===10&&$preview['ready'],'Mixed release plan preview');
$pool=array_unique(array_merge(...array_map(static fn($s)=>array_column($s['options'],'kind'),$preview['steps'])));
$assert(!array_diff(['media','research','marketing','commerce','planning','image-generator'],$pool),'Supported review participants');
try{vp3_plan_input_v1(['extra'=>[...$plan['extra'],'Step eleven']]+$plan,$now);throw new LogicException('Accepted eleventh step');}
catch(RuntimeException $e){$assert($e->getCode()===422,'Oversized project withheld');}
foreach($catalog as $id=>$def){
    $input=['goal'=>'Test project','extra'=>[$def['label'].': Review milestone'],'due'=>$plan['due']];
    $p=vp3_plan_preview_v1($input,$roleSet,['load'=>[],'history'=>[]],$now);
    $options=array_column($p['steps'][4]['options'],'kind');
    $assert(in_array($id,$options,true),'Eligible milestone '.$id);
    $without=$roleSet;unset($without[$id]);
    $q=vp3_plan_preview_v1($input,$without,['load'=>[],'history'=>[]],$now);
    $assert(!in_array($id,array_column($q['steps'][4]['options'],'kind'),true),'Withhold assignment '.$id);
}
$project=['spec'=>$preview['spec'],'list'=>1,'start'=>$now,'due'=>$plan['due'],'mode'=>'parallel',
    'original'=>'parallel','changes'=>0,'paused'=>false,'steps'=>[],'undo'=>null];
$facts=['load'=>[],'tasks'=>[],'history'=>[],'releases'=>$releaseRefs];
foreach($preview['steps'] as $i=>$step){
    $task=$i+101;
    $t=['key'=>'task:'.$task,'title'=>$step['label'],'status'=>$i===0?'completed':'open'];
    $t['completion']=hash('sha256','completed');
    $facts['tasks'][$task]=$t;
    $project['steps'][]=['role'=>$step['role'],'stamp'=>$step['stamp'],'hours'=>$step['hours'],'due'=>$step['due'],
        'step_id'=>$step['step_id'],'forecast_due'=>$step['due'],'task'=>$task,'key'=>vp3_plan_task_key_v1($t),
        'done'=>$i<2?$now:0,'cost'=>0,'issue'=>'','revised'=>false,'used'=>false]+($i<2?['completion'=>$t['completion']]:[]);
}
$id=str_repeat('a',32);
$board=vp3_plan_empty_v1($scope);
$board['projects'][$id]=$project;
$assert(vp3_plan_valid_v1($board),'Versioned steps survive restart');
$bad=$board;$bad['projects'][$id]['steps'][3]['step_id']=$project['steps'][2]['step_id'];
$assert(!vp3_plan_valid_v1($bad),'Never transfer a step receipt by position');
$v=vp3_plan_view_v1($id,$project,$facts,$roleSet,$now);
$assert($v['steps'][1]['state']==='missing'&&$v['steps'][5]['state']==='waiting'&&$v['steps'][2]['state']==='ready'
    &&$v['accepted']===1&&$v['evidence_missing'],'Reopened step blocks descendants only');
$reconfirmed=$facts;
$reconfirmed['tasks'][102]['status']='completed';
$reconfirmed['tasks'][102]['completion']=hash('sha256','reopened and completed');
$revisionView=vp3_plan_view_v1($id,$project,$reconfirmed,$roleSet,$now);
$assert($revisionView['steps'][1]['can_reconfirm']&&$revisionView['steps'][5]['state']==='waiting','Re-completion requires fresh approval');
$serial=vp3_plan_view_v1($id,['mode'=>'sequence']+$project,$facts,$roleSet,$now);
$assert(!$serial['next']&&$serial['status']==='suspended','Respect serial order');
$changed=vp3_plan_view_v1($id,$project,['releases'=>[]]+$facts,$roleSet,$now);
$assert(!$changed['next']&&$changed['status']==='suspended','Withdrawn release suspends the linked project');
$legacy=$project;unset($legacy['spec']['graph_version'],$legacy['spec']['release_ref']);
$legacy['spec']['kind']='launch';
foreach(vp3_plan_graph_v1('launch',$plan['extra']) as $i=>$node){
    unset($legacy['steps'][$i]['step_id'],$legacy['steps'][$i]['forecast_due'],$legacy['steps'][$i]['completion']);
    $legacy['steps'][$i]['role']=$node['roles'][0];
}
$board['projects'][$id]=$legacy;
$assert(vp3_plan_valid_v1($board)&&vp3_plan_cohort_v1($legacy['spec'])!==vp3_plan_cohort_v1($project['spec']),'Legacy graph has separate evidence');
$assert(count($ledger)===29&&array_sum(array_map('count',$ledger))===87,'Complete control ledger');
echo 'P4_CONTROLS='.json_encode(['phase'=>4,'state'=>$mode,'roles'=>$ledger],JSON_THROW_ON_ERROR)."\n";
echo "PASS Phase 4 $mode · 29 roles, 87 controls, $activities activities, $checks assertions\n";
