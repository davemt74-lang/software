<?php
// The task-controls suite supplies the actual native list, Brain, status and revision stores.
// Keep the management policy fixture narrow; the HTTP browser suite checks the real owner roster.
function vp3_specialist_management_begin_v1(PDO $pdo): void { $pdo->beginTransaction(); }
function vp3_specialist_management_owner_v1(PDO $pdo,array $user,bool $lock): array { return $user; }
function vp3_specialist_management_access_v1(PDO $pdo,array $user,string $id): array { return ['allowed'=>empty($GLOBALS['training_denied'])]; }
require_once dirname(__DIR__,2).'/includes/specialist-training-first-list-v1.php';
vp3_training_first_list_install_v1($pdo);
vp3_training_first_list_install_v1($pdo);
$owner=['id'=>1,'is_active'=>1];
$main=['kind'=>'system','owner_user_id'=>1];
$progress=fn()=>vp3_training_first_list_progress_v1($pdo,1);
$advance=function(string $action,string $title='')use($pdo,$owner,$main,$progress){
    vp3_training_first_list_change_v1($pdo,$owner,$main,['revision'=>$progress()['revision'],'step'=>$action,'title'=>$title]);
};
$advance('create','Private training supplies');
$first=$progress();
ck((int)$first['stage']===1 && $first['list_id']>0,'lesson uses the real saved list');
rejects(fn()=>vp3_training_first_list_change_v1($pdo,$owner,$main,['revision'=>'','step'=>'create','title'=>'Duplicate']), 'old training form cannot create a second list',409);
$GLOBALS['training_denied']=true;
rejects(fn()=>$advance('add','Paper'),'revoked specialist access blocks a resumed lesson',403);
unset($GLOBALS['training_denied']);
$pdo->rejectWrite=true;
try {$advance('add','Paper');throw new LogicException('Expected native write to fail');} catch(PDOException $expected) {} finally {$pdo->rejectWrite=false;}
ck($progress()===$first,'a failed native edit rolls back its training progress');
$advance('add','Paper');
$second=$progress();
ck((int)$second['stage']===2 && (int)$second['task_id']>0,'lesson task is bound to its list');
$advance('complete');
$advance('reopen');
ck((int)$progress()['stage']===4 && (int)$progress()['best_stage']===4,'reopening the same completed item earns the final checkpoint');
ck((int)vp3_training_first_list_progress_v1($pdo,2)['best_stage']===0,'other account has independent progress');
$advance('restart');
ck((int)$progress()['stage']===0 && (int)$progress()['best_stage']===4 && vp3_task_controls_record_v1($pdo,$owner,$main,'task',(int)$second['task_id'])['status']==='completed','repeat practice retains earned credit and original task');
