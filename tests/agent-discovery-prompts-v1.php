<?php
declare(strict_types=1);
// Reuse real owner, agent, chat, roster and fixture database. This test leaves
// the personal settings collection clean for the cross-browser tests.
$startDash=$checks;
$dashboard=static fn($kind,$args=[])=>$write($full,$args+['action'=>'specialist_dashboard','kind'=>$kind,'operation'=>'open']);
$changePrompt=static fn($state,$key,$args=[])=>$dashboard($state['kind'],$args+[
    'operation'=>'save_prompt','prompt_revision'=>$state['prompts']['revision'],'prompt_id'=>$key,
    'stamp'=>$state['stamp'],'title'=>'My button','text'=>"Review this privately.\nDo not send."]);
$dropPrompt=static fn($state,$key)=>$dashboard($state['kind'],['operation'=>'remove_prompt','prompt_id'=>$key,
    'stamp'=>$state['stamp'],'prompt_revision'=>$state['prompts']['revision']]);
$dashCount=0;
foreach($full['directory']['items'] as $row){
    $key=$row['id'];
    if(!vp3_shared_specialist_home_v1($key)){
        $reject(fn()=>$dashboard($key),422,'Existing dedicated home cannot be overwritten '.$key);
        continue;
    }
    $first=$dashboard($key);
    canvas_pipeline_check($first['prompts']===['editable'=>true,'revision'=>0,'items'=>[]]&&$first['home']['stamp']===$first['stamp'],'Private empty prompts for '.$key);
    $source=$dashboard($key,['operation'=>'source','stamp'=>$first['stamp']]);
    canvas_pipeline_check(!empty($source['source']['groups'])&&!isset($source['prompts']),'Independent scoped source for '.$key);
    if($key==='tasks')canvas_pipeline_check(count($source['source']['groups'][0]['items'])>0,'Saved task reader');
    if($key==='gmail'){
        $batch=$source['source']['groups'][0];
        canvas_pipeline_check($batch['metrics']['Arrivals']>0&&$batch['items']&&isset($batch['at'])
            &&$source['source']['groups'][1]['label']==='Scan health','Real batch preview separate from scan telemetry');
        canvas_pipeline_check(!preg_match('/item_ref|generation|authorization_key|account_email|check_ref|message_body/',json_encode($source['source'])),'No Gmail handles or content');
    }
    $a=$changePrompt($first,'');
    $mine=$a['prompts']['items'][0];
    canvas_pipeline_check(strlen($mine['id'])===32&&$a['prompts']===$dashboard($key)['prompts'],'Create and reopen '.$key);
    $reject(fn()=>$changePrompt($first,''),409,'Concurrent write cannot clobber '.$key);
    $b=$changePrompt($a,$mine['id'],['title'=>'Saved '.$key,'text'=>"Check <tag> & punctuation 😀\nLine 2"]);
    canvas_pipeline_check($b['prompts']['items'][0]['text']==="Check <tag> & punctuation 😀\nLine 2"&&$b['prompts']===$dashboard($key)['prompts'],'Edit, save and reopen '.$key);
    $c=$changePrompt($b,'starter-1');$d=$changePrompt($c,'starter-2');
    canvas_pipeline_check(count($d['prompts']['items'])===3&&$changePrompt($d,'starter-2')===$d,'Both starters can be personalized, idempotent '.$key);
    $restored=$dropPrompt($dropPrompt($d,'starter-2'),'starter-1');
    canvas_pipeline_check($restored['prompts']['items']===$b['prompts']['items'],'Restore both starters '.$key);
    $empty=$dropPrompt($restored,$mine['id']);
    canvas_pipeline_check(!$empty['prompts']['items']&&$first['home']===$dashboard($key)['home'],'Remove custom prompt without touching layout '.$key);
    ++$dashCount;
}
canvas_pipeline_check($dashCount===24,'Exactly 24 independent prompt sets');
$stateDash=$dashboard('tasks');
$reject(fn()=>$dashboard('tasks',['scope'=>'wrong']),409,'Foreign chat scope');
$reject(fn()=>$changePrompt($stateDash,'',['kind'=>'gmail']),409,'Foreign specialist stamp');
$reject(fn()=>$changePrompt($stateDash,'',['prompt_revision'=>'1']),409,'No string revision');
$reject(fn()=>$changePrompt($stateDash,str_repeat('f',32)),422,'No forged custom ID');
$reject(fn()=>$changePrompt($stateDash,'starter-3'),422,'No unsupported starter');
$reject(fn()=>$changePrompt($stateDash,'',['execute'=>true]),422,'No actions in saved drafts');
foreach([['text'=>"\t"],['text'=>"a\x01"],['title'=>str_repeat('a',57)],['title'=>"a\nb"],['title'=>[]],
    ['text'=>str_repeat('🎵',1201)],['text'=>[]],['title'=>'   '],['text'=>null]] as $bad)
    $reject(fn()=>$changePrompt($stateDash,'',$bad),422,'Invalid title or prompt rejected');
foreach([...array_fill(0,10,''),'starter-1','starter-2'] as $token){
    $stateDash=$changePrompt($stateDash,$token,['title'=>str_repeat('😀',56),'text'=>str_repeat('🎵',1200)]);
}
canvas_pipeline_check(count($dashboard('tasks')['prompts']['items'])===12,'Maximum UTF-8 library within TEXT storage');
$reject(fn()=>$changePrompt($stateDash,''),422,'Prompt count limit');
canvas_pipeline_check(!vp3_personal_setting_read_v1($pdo,2,7,'tasks','chat_prompts')['revision']
    &&!vp3_personal_setting_read_v1($pdo,1,8,'tasks','chat_prompts')['revision']&&!$dashboard('gmail')['prompts']['items'],'Owner, agent and specialist isolation');
$pdo->exec("UPDATE agent_personal_settings_v1 SET body_json='{\"format\":2}' WHERE specialist='tasks' AND setting_name='chat_prompts'");
canvas_pipeline_check(!$dashboard('tasks')['prompts']['editable'],'Unsupported format stays read-only');
$reject(fn()=>$changePrompt($stateDash,''),409,'Do not replace future prompt formats');
$pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE setting_name='chat_prompts'");
echo 'SPECIALIST_DASHBOARDS=PASS ('.($checks-$startDash)." checks)\n";
