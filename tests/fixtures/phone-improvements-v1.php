<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($pdo,$restored))exit;
require_once dirname(__DIR__,2).'/includes/agent-discovery-improvements-v1.php';

(static function()use($pdo,$ctx,$snapshot,$accepted,$restored,$source,$synthetic,$options,$group,$tasks,$count,$registered,$op,$finish,$d,$key7,$argv){
    $scores=[];
    $check=static function($group,$pass,$title)use(&$scores){
        ppd_check($pass,$group.' · '.$title);
        $scores[$group][]=$title;
    };
    $private=str_repeat('a',64);
    $rows=static fn($b)=>vp3_improve_projects_v1($private,$b);
    $g='Private simulations';$suggestions=$rows($snapshot)[0];
    // On a slower database both steps can cross the clock resolution,
    // adding an independent parallel-preparation offer alongside the checklists.
    $cases=array_values(array_filter($suggestions['options'],static fn($p)=>$p['kind']==='collect'));
    $check($g,count($cases)===3,'Compare a combined checklist and two narrower requests');
    $check($g,$cases[0]['matches']===3&&$cases[0]['total']===3,'Use only eligible completed projects');
    $check($g,$cases[0]['complete']===3&&$cases[0]['hits']===6,'Distinguish complete coverage from individual details');
    $check($g,$cases[1]['complete']===0&&$cases[1]['hits']===3,'Show the limitation of a partial checklist');
    $check($g,array_sum(array_column($cases,'seconds'))===0,'Make no time claim for untested wording');
    $s=vp3_improve_alternatives_v1($synthetic,array_values($options));$by=array_column($s,null,'kind');
    $check($g,($by['timing']['affected']===2&&$by['timing']['seconds']===0),'Count late responses inside a proposed deadline');
    ppd_check(array_column(array_filter($s,static fn($p)=>$p['kind']==='timing'),'hours')===[27,36],'Compare the observed deadline with the next half-day boundary');
    $check($g,$by['parallel']['seconds']===6000,'Estimate independent preparation using the observed dependency graph');
    $check($g,!vp3_improve_alternatives_v1(array_slice($source,0,2),$group['proposals']),'Reject an undersized replay');
    // A slower run can produce a separate parallel option for step 2. Test
    // the minimum sample for the affected step, regardless of elapsed time.
    $firstStep=array_values(array_filter($group['proposals'],static fn($p)=>$p['step']===1));
    $some=array_values($source);$some[1]['steps'][1]['skip']=true;
    $check($g,$firstStep&&!vp3_improve_alternatives_v1($some,$firstStep),'Exclude a skipped step from the required sample');
    // Force measurable overlap, then skip one preparation. Step 1 still has
    // three observations. Only the step 2 preparation must disappear.
    $mixed=$synthetic;$mixed[1]['steps'][2]['skip']=true;
    $remaining=vp3_improve_alternatives_v1($mixed,array_values($options));
    ppd_check(array_values(array_unique(array_column($remaining,'step')))===[1]
        &&array_unique(array_column($remaining,'observed'))===[3]
        &&in_array('collect',array_column($remaining,'kind'),true),
        'Keep eligible checklists while excluding an undersized parallel replay');
    $check($g,!preg_match('/Inspection|Private|Mike|46324|1927/',json_encode([$suggestions['summary'],$cases])),'Exclude private names and answers from the replay summary');

    $g='Recursive optimization';
    $recovery=$rows($restored)[0];$choices=$recovery['options'];
    $check($g,$recovery['stage']==='recovery'&&!$recovery['canStop'],'Restore the original workflow after two setbacks');
    $check($g,str_contains($recovery['reason'],'Both trials needed corrections'),'Explain which setback recurred');
    $check($g,!in_array($cases[0]['instruction'],array_column($choices,'instruction'),true),'Do not repeat the unsuccessful method');
    $numbered=array_search('Numbered checklist',array_column($choices,'label'),true);
    $check($g,$numbered!==false&&str_contains($choices[$numbered]['instruction'],'2. '),'Generate a numbered checklist after the combined request failed');
    $state=vp3_lesson_read_v1($pdo,$ctx);$history=vp3_lesson_history_v1($pdo,$ctx,$state,time());
    $failed=$state['failures'][$key7];
    $check($g,!preg_match('/Inspection|1927|Mike|46324|Private/',json_encode($failed)),'Retain only bounded failure references');
    unset($history[$failed[0]['last'][0]]);
    $check($g,!vp3_improve_failure_reason_v1($failed,$history),'Withdraw the explanation when a supporting result disappears');
    $pdo->exec('CREATE TABLE agent_personal_settings_v1(owner_user_id INT,agent_id INT,specialist VARCHAR(64),setting_name VARCHAR(64),revision INT,body_json TEXT,PRIMARY KEY(owner_user_id,agent_id,specialist,setting_name))');
    $board=static function($p=[])use($pdo,$private){
        $pdo->beginTransaction();
        try{
            $b=vp3_improve_board_v1($pdo,['id'=>1],0,8,$private,$p);
            $pdo->commit();return $b;
        }catch(Throwable $e){$pdo->rollBack();throw $e;}
    };
    $act=static fn($b,$op,$extra=[])=>$board($extra+['decision'=>$op,'revision'=>$b['revision'],'confirmed'=>true]+array_intersect_key($b['items'][0],['id'=>1,'token'=>1]));
    $before=$tasks();$requests=$count('vp3_phone_information_v1');
    $b=$board();
    ppd_check($b['feed']&&($b['items'][0]['stage']??null)==='recovery','Private review includes authorized Main Feed projects');
    $enrolled=$act($b,'trial',['option'=>$numbered]);
    $draft=$act($enrolled,'draft')['draft'];$active=$draft['active'];
    $check($g,$before===$tasks()&&$requests===$count('vp3_phone_information_v1')&&!isset($draft['steps'][0]['recipient'])
        &&$active['instruction']===$choices[$numbered]['instruction'],'Require approval and a fresh unassigned project before sending');
    ppd_reject(409,fn()=>$act($b,'trial',['option'=>1]),'Do not enroll from a stale board');
    $complete=static function()use($registered,$active,$op,$finish,$d){
        $assignment=$registered($active);$assignment['steps'][1]['recipient']=$d;$op('project_start',$assignment);$finish($assignment,false);
    };
    $complete();$complete();$two=$board();
    $check($g,!$two['items'][0]['canKeep']&&$two['items'][0]['results']['recent']===[0,2],'Require three completed assignments before adoption');
    ppd_reject(409,fn()=>$act($two,'keep'),'Reject early adoption on the server');
    $complete();$three=$board();$r=$three['items'][0]['results'];
    $check($g,$three['items'][0]['canKeep']&&$r['recent']===[0,3]&&$r['prior']===[5,6],'Compare observed setbacks on fresh trials against the baseline');
    $kept=$act($three,'keep');$stopped=$act($kept,'stop');
    $check($g,$kept['items'][0]['stage']==='kept'&&!$kept['items'][0]['canKeep']&&!$stopped['items'],'Allow owners to keep and then undo the revised method');
    // Withdraw the independent trial recipient before the original withdrawal checks.
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0,revision=2 WHERE device_id=?',[$d['device_id']]);
    if(in_array('--samples',$argv,true))echo 'PROJECT_IMPROVE_SAMPLES='.json_encode(compact('b','enrolled','draft','three','kept'),JSON_THROW_ON_ERROR)."\n";
    foreach($scores as $tests)ppd_check(count($tests)===10,'Check all ten criteria');
    echo 'PROJECT_IMPROVEMENTS=PASS '.json_encode($scores)."\n";
})();
