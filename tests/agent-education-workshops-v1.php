<?php
declare(strict_types=1);
require __DIR__.'/agent-education-v1.php';
require_once dirname(__DIR__).'/includes/agent-education-workshops-v1.php';
$firstCheck=$checks;
$startView=$edu('home');$status=$edu('status');$historyCount=canvas_pipeline_count('chat_messages');
canvas_pipeline_check(array_column($startView['workshops'],'kind')===['story','snippet','lab']&&$startView['next']===null,
    'Transcript, Media and Commerce example menu contains three different activities');
canvas_pipeline_check($status['status']['reason']==='cooldown'&&isset($status['status']['worker'],$status['status']['model'])
    &&!str_contains(json_encode($status),'PRIVATE_')&&$edu('home')===$startView,'Delivery diagnostics are read-only and contain no private source text');
$reject(static fn()=>$write($startView,['action'=>'education_workshop','family'=>'media','topic'=>'Fake custom topic']),422,'An example cannot accept model instructions');
$reject(static fn()=>$write($startView,['action'=>'education_workshop','family'=>'media','pick'=>str_repeat('a',64)]),422,'An example cannot retrieve a private source');
$reject(static fn()=>$write($startView,['action'=>'education_workshop','family'=>'gmail']),422,'Unknown workshop rejected');
$before=count($GLOBALS['pipelineInference']??[]);
foreach($startView['workshops'] as $entry){
    $request=['action'=>'education_workshop','family'=>$entry['family']];
    $snapshot=$edu('home');
    $posted=$write($snapshot,$request);
    $invite=$read();$t=$invite['trial'];
    canvas_pipeline_check($t['activity']['title']===$entry['title']&&$t['presentation']===$entry['presentation']
        &&$t['message_id']===$posted['created']&&$t['from']===[$entry['family']]&&!isset($t['material']),
        'Verified Chat post and presentation for '.$entry['family']);
    $reject(static fn()=>$write($snapshot,$request),409,'Retry cannot duplicate the post');
    canvas_pipeline_check($edu('status')['status']['reason']==='active'&&$edu('home')['workshops']===[],'One outstanding exercise hides other invitations');
    if($entry['family']==='media'){
        $demo=['receipt'=>$posted,'read'=>$invite,'home'=>$snapshot,'status'=>$status];
        canvas_pipeline_check(vp3_learning_run_v1($t['activity']['program'],[8,120])==4&&vp3_learning_run_v1($t['activity']['program'],[8,96])==5,
            'Changing the tempo produces a reproducible four versus five second cut');
        $reply=$write($invite,['action'=>'answer','id'=>$t['id'],'choice'=>0,'answer'=>'more','values'=>[8,96]]);
        $next=$edu('home')['next'];
        canvas_pipeline_check($next['label']==='Try a variation'&&$next['title']===$entry['title'],'Next step points to the saved practice');
        $item=$edu('open',['knowledge'=>$next['id']])['item'];
        $attrs=['scope'=>$reply['scope'],'revision'=>$reply['revision'],'knowledge'=>$item['id']];
        $practice=$edu('practice',$attrs+['version'=>$item['version'],'choice'=>1,'values'=>[16,120]]);
        canvas_pipeline_check($edu('home')['next']['label']==='Make a prediction','Practice leads to a prediction');
        $wrong=$edu('check',$attrs+['version'=>$practice['item']['version'],'prediction'=>-1]);
        canvas_pipeline_check($edu('home')['next']['label']==='Review the worked answer','Incorrect prediction offers a worked example');
        $problem=vp3_education_problem_v1($t['activity'],1);
        $right=$edu('check',$attrs+['version'=>$wrong['item']['version'],'prediction'=>$problem['expected']]);
        canvas_pipeline_check($edu('home')['next']['label']==='Apply it to a project','A verified prediction earns an application step');
        $edu('apply',$attrs+['version'=>$right['item']['version'],'reflection'=>'Time the opening shot in my next music video.']);
        canvas_pipeline_check($edu('home')['next']===null,'Completed exercises are excluded from next steps');
        $write($reply,['action'=>'forget','id'=>$t['id']]);
    }else{
        canvas_pipeline_check($posted['presentation']==='modal','Larger activities have a dedicated view');
        $write($invite,['action'=>'skip','id'=>$t['id']]);
    }
}
canvas_pipeline_check(count($GLOBALS['pipelineInference']??[])===$before&&canvas_pipeline_count('chat_messages')===$historyCount+3,
    'Three explicit examples post exactly three messages with no extra AI use');
$paused=$write($read(),['action'=>'pause']);
canvas_pipeline_check($edu('status')['status']['reason']==='paused'&&!$edu('home')['workshops'],'Pause is visible in diagnostics');
$reject(static fn()=>$write($paused,$request),409,'No new examples while paused');
if(in_array('--emit-workshops',$argv,true))echo 'WORKSHOP_JSON='.json_encode($demo,JSON_THROW_ON_ERROR).PHP_EOL;
echo 'WORKSHOPS=PASS ('.($checks-$firstCheck)." checks)\n";
