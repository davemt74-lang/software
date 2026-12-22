<?php
declare(strict_types=1);
require __DIR__.'/agent-discovery-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-souls-v1.php';
$start=$checks;
canvas_pipeline_check(str_contains(vp3_specialist_default_soul_v1('education'),'demonstrated')&&vp3_specialist_catalog_v1()['education']['kind']==='basic',
    'Education has its own managed identity and teaching instructions');
$edu=static fn($action,$attrs=[])=>vp3_discovery_controls_v1($pdo,$owner,7,11,['action'=>'education_'.$action]+$attrs);
$home=$edu('home');
canvas_pipeline_check($home['available']&&$home['items']===[],'Forgotten and cleared reactions cannot be replayed');
$row=vp3_discovery_read_v1($pdo,$owner,$binding);
$pdo->beginTransaction();
$row['body']['next_at']=0;
vp3_discovery_store_v1($pdo,$owner,$binding,$row['revision'],$row['body']);
vp3_discovery_publish_v1($pdo,$owner,$binding,['output'=>['lesson'=>$demoLesson,'discovery'=>$program,'lesson_sources'=>$demoBasis]],$run+9,time(),true);
$pdo->commit();
$invite=$read();
$sharing=$write($invite,['action'=>'answer','id'=>$invite['trial']['id'],'choice'=>0,'answer'=>'more','values'=>[4,120]]);
$home=$edu('home');$id=$home['items'][0]['id'];
$ref=['knowledge'=>$id,'scope'=>$home['scope'],'revision'=>$home['revision']];
$opened=$edu('open',$ref);
$pack=['read'=>$sharing,'home'=>$home,'open'=>$opened];
canvas_pipeline_check(count($home['items'])===1&&!$sharing['trial']&&$opened['item']['lesson']['activity']['program']===$program['program']
    &&$opened['item']['progress']['initial']['result']==='Seconds  8','A saved snippet survives closing the Chat invitation');
canvas_pipeline_check(!str_contains(json_encode($opened),'chat-history:')&&!str_contains(json_encode($opened),'PRIVATE_')&&!str_contains(json_encode($opened),'learn_about_owner')
    &&!isset($opened['problem']['expected']),'Replays omit the private assessment, source keys and answer key');
$links=vp3_education_note_links_v1($pdo,1,[$noteRow()]);
canvas_pipeline_check(str_contains($links[$id],'?agent=7&conversation_id=11&education='.$id)&&!vp3_education_note_links_v1($pdo,2,[$noteRow()]),'Deep link is bound to this owner, Agent, Chat and private note');
canvas_pipeline_check(!vp3_education_lessons_v1($pdo,$owner,8,11)&&!vp3_education_lessons_v1($pdo,$owner,7,12),'No cross-Agent or cross-Chat exercises');
// Leave one unfinished lesson behind thirteen recent completions and an unreadable record.
$copy=$pdo->prepare("INSERT INTO knowledge_items(id,file_name,file_type,visibility,is_published,created_by_user_id,knowledge_scope)
    SELECT ?,file_name,file_type,visibility,is_published,created_by_user_id,knowledge_scope FROM knowledge_items WHERE id=?");
$clone=$pdo->prepare("INSERT INTO agent_education_lessons_v1
    SELECT ?,owner_user_id,agent_id,conversation_id,revision,lesson_json,?,updated_epoch+1 FROM agent_education_lessons_v1 WHERE knowledge_id=?");
for($i=5010;$i<=5023;++$i){
    $copy->execute([$i,$id]);
    $clone->execute([$i,$i===5023?'{':json_encode(['attempts'=>[],'checks'=>1,'correct'=>1,'reflection'=>'done']),$id]);
}
$older=$edu('home');
canvas_pipeline_check($older['more']&&$older['coverage']['history']['invalid']===1&&$older['next']['id']===$id
    &&!in_array($id,array_column($older['items'],'id'),true),'Resume the exact unfinished practice beyond completed history and a damaged neighbor');
$pdo->exec('DELETE FROM agent_education_lessons_v1 WHERE knowledge_id BETWEEN 5010 AND 5023');
$pdo->exec('DELETE FROM knowledge_items WHERE id BETWEEN 5010 AND 5023');
$reject(static fn()=>$edu('check',$ref+['version'=>1,'prediction'=>4]),422,'Opening a lesson does not count as practice');
$reject(static fn()=>$edu('practice',$ref+['version'=>1,'choice'=>1,'values'=>[8,0]]),422,'Invalid inputs do not create an attempt');
$attempt=$ref+['version'=>1,'choice'=>1,'values'=>[8,120],'result'=>'FORGED'];
$practiced=$edu('practice',$attempt);
$pack['practice']=$practiced;
canvas_pipeline_check($practiced['item']['progress']['attempts'][0]['result']==='Seconds  16'&&$practiced['item']['stage']==='check',
    'A saved practice run compares the verified output with the first result');
$reject(static fn()=>$edu('practice',$attempt),409,'Another tab cannot save a duplicate attempt');
$reject(static fn()=>$edu('apply',$ref+['version'=>2,'reflection'=>'Trying to skip ahead']),422,'Application requires a successful check');
$missed=$edu('check',$ref+['version'=>2,'prediction'=>-100]);
$pack['missed']=$missed;
canvas_pipeline_check(!$missed['item']['correct']&&$missed['item']['stage']==='check'&&$missed['item']['progress']['last_check']['answer']==4,'Wrong prediction returns a worked answer without granting progress');
$expected=vp3_education_problem_v1($program,1)['expected'];
$right=$edu('check',$ref+['version'=>3,'prediction'=>$expected]);
$pack['right']=$right;
canvas_pipeline_check($right['item']['correct']===1&&$right['item']['checks']===2&&$right['item']['stage']==='apply','An accurate prediction earns one verified result');
$reflection='I can time two loops for a transition.';
$applied=$edu('apply',$ref+['version'=>4,'reflection'=>$reflection]);
$pack['apply']=$applied;
canvas_pipeline_check($applied['item']['stage']==='completed'&&$edu('open',$ref)['item']['progress']['reflection']===$reflection,'Reopen restores the completed application');
canvas_pipeline_check(vp3_education_problem_v1($trial,0)['expected']===90&&vp3_education_problem_v1($story,0)['expected']===0
    &&vp3_education_problem_v1($visual,1)['expected']===1,'Comparison, scenario and visual checks use the authored outcomes');
canvas_pipeline_check(!$applied['item']['fresh_example'],'A guided response and a reflection cannot stand in for new independent practice');
$another=vp3_education_problem_v1($program,2,$applied['item']['progress']);
$recheck=$edu('check',$ref+['version'=>5,'prediction'=>$another['expected']]);
canvas_pipeline_check($recheck['item']['fresh_example']&&$edu('open',$ref)['item']['fresh_example'],
    'An independently solved fresh example survives reopening the exercise');
$pdo->exec('UPDATE knowledge_items SET is_published=1 WHERE id='.$id);
$reject(static fn()=>$edu('open',$ref),403,'A published note cannot project private practice');
$pdo->exec('UPDATE knowledge_items SET is_published=0 WHERE id='.$id);
$GLOBALS['initiativeScreenAccess']=false;
$reject(static fn()=>$edu('open',$ref),403,'Knowledge revocation takes effect on the next read');
$GLOBALS['initiativeScreenAccess']=true;
$write($sharing,['action'=>'forget','id'=>$invite['trial']['id']]);
canvas_pipeline_check(!$edu('home')['items']&&!$pdo->query('SELECT COUNT(*) FROM agent_education_lessons_v1')->fetchColumn(),'Forgetting the answer removes runnable data and progress');
if(in_array('--emit-education',$argv,true))echo 'EDUCATION_JSON='.json_encode($pack,JSON_THROW_ON_ERROR)."\n";
echo 'EDUCATION=PASS ('.($checks-$start)." checks)\n";
