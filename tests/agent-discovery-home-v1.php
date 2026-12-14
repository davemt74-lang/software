<?php
declare(strict_types=1);

// Run inside the private Education / Curiosity integration fixture.
$homeStart=$checks;
$homes=[];
$beforeDiscovery=vp3_discovery_read_v1($pdo,$owner,$binding);
$beforeTrials=$pdo->query("SELECT * FROM agent_personal_settings_v1 WHERE setting_name<>'home_layout' ORDER BY specialist,setting_name")->fetchAll();
$sendHome=static fn($s,$op,$extra=[])=>$write($s,$extra+['action'=>'personal_home','operation'=>$op,'kind'=>$s['home']['kind'],
    'stamp'=>$s['home']['stamp'],'home_revision'=>$s['home']['revision']]);
foreach(['education','curiosity'] as $kind){
    $screen=static fn()=>$kind==='education'?$edu('home'):$read();
    $startHome=$screen();$initialHome=$startHome['home'];$default=$initialHome['layout'];$order=$default['order'];
    canvas_pipeline_check($initialHome['revision']===0&&$initialHome['kind']===$kind&&count($order)===4&&$initialHome['previous']===null,$kind.' starts with its own four sections');
    $edit=['order'=>[$order[1],$order[0],$order[2],$order[3]],'collapsed'=>[$order[2]],'compact'=>true];
    $saveHome=static fn($snapshot,$layout,$extra=[])=>$sendHome($snapshot,'save',$extra+['layout'=>$layout]);
    $reject(fn()=>$sendHome($startHome,'undo'),409,'Undo requires a prior save');
    $reject(fn()=>$sendHome($startHome,'dial'),422,'Layout commands cannot execute actions');
    $reject(fn()=>$saveHome($startHome,$edit,['scope'=>'old']),409,'Rebound Chat');
    $reject(fn()=>$saveHome($startHome,$edit,['stamp'=>'forged']),409,'Forged permission stamp');
    $reject(fn()=>$saveHome($startHome,$edit,['home_revision'=>'0']),409,'Revision types are strict');
    $reject(fn()=>$saveHome($startHome,$edit,['kind'=>'operator']),422,'No cross-app writes');
    foreach([['order'=>[]],['order'=>[$order[0],$order[0],$order[1],$order[2]]],
        ['order'=>['dial',...array_slice($order,1)]],['order'=>[[],...array_slice($order,1)]],['collapsed'=>$order],
        ['collapsed'=>[$order[0],$order[0]]],['collapsed'=>['../private']],['compact'=>1],['command'=>'post']] as $invalid)
        $reject(fn()=>$saveHome($startHome,$invalid+$edit),422,'Reject invalid or executable layout fields');
    $savedHome=$saveHome($startHome,$edit);
    canvas_pipeline_check($savedHome['home']['layout']===$edit&&$savedHome['home']['previous']===$default&&$savedHome['home']['revision']===1
        &&$screen()['home']===$savedHome['home'],$kind.' saved layout reopens with exact order and density');
    canvas_pipeline_check($sendHome($startHome,'load')===$savedHome,'A second device can read the latest layout');
    $reject(fn()=>$saveHome($startHome,$default),409,'A stale tab cannot override a newer decision');
    canvas_pipeline_check($saveHome($savedHome,$edit)===$savedHome,'No-op save preserves previous layout');
    $undoHome=$sendHome($savedHome,'undo');
    canvas_pipeline_check($undoHome['home']['layout']===$default&&$undoHome['home']['revision']===2,'Undo restores the original arrangement');
    $againHome=$saveHome($undoHome,$edit);
    $resetHome=$sendHome($againHome,'reset');
    canvas_pipeline_check($resetHome['home']['layout']===$default&&$resetHome['home']['previous']===$edit,'Reset is reversible');
    canvas_pipeline_check(!vp3_personal_setting_read_v1($pdo,2,7,$kind,'home_layout')['revision']
        &&!vp3_personal_setting_read_v1($pdo,1,8,$kind,'home_layout')['revision'],'No settings in another account or agent');
    $homes[$kind]=compact('startHome','savedHome','undoHome','againHome','resetHome');
}
canvas_pipeline_check($beforeDiscovery===vp3_discovery_read_v1($pdo,$owner,$binding)
    &&$beforeTrials===$pdo->query("SELECT * FROM agent_personal_settings_v1 WHERE setting_name<>'home_layout' ORDER BY specialist,setting_name")->fetchAll(),
    'Layout updates leave feedback, delivery, example preferences and trial history intact');
$priorHome=$edu('home');$mode('education','on_request');$mode('education','proactive');
$reject(fn()=>$saveHome($priorHome,$homes['education']['savedHome']['home']['layout']),409,'Stale Education entitlement cannot save');
$pdo->exec("UPDATE agent_personal_settings_v1 SET body_json='{\"format\":2}' WHERE setting_name='home_layout' AND specialist='education'");
canvas_pipeline_check($edu('home')['home']===null&&$read()['home']['kind']==='curiosity','A future layout format leaves both apps usable');
$reject(fn()=>$sendHome($priorHome,'reset'),409,'A future layout cannot be overwritten');
$pdo->exec("UPDATE agent_personal_settings_v1 SET body_json='{' WHERE setting_name='home_layout' AND specialist='education'");
canvas_pipeline_check($edu('home')['home']===null&&$read()['home']['kind']==='curiosity','Invalid layout data cannot block either app');
$reject(fn()=>$sendHome($priorHome,'reset'),409,'Invalid layout data cannot be silently replaced');
echo 'DISCOVERY_HOMES=PASS ('.($checks-$homeStart)." checks)\n";
if(in_array('--emit-homes',$argv,true))echo 'HOMES_JSON='.json_encode($homes,JSON_THROW_ON_ERROR)."\n";
