<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($pdo,$adopted9))exit;
require_once dirname(__DIR__,2).'/includes/agent-strategy-board-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-initiative-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-learning-activity-v1.php';
$owner=$pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$hash=sha1('v410|agent:0|'.sha1('v122|initiative_policy|owner-opt-in'));
$pdo->prepare("INSERT INTO agent_memory_items(user_id,user_agent_id,subject,memory_text,memory_hash,memory_type,is_active,metadata_json,last_seen_at) VALUES(1,NULL,'owner-opt-in','Enabled',?,'initiative_policy',1,?,CURRENT_TIMESTAMP)")
    ->execute([$hash,json_encode(['enabled'=>true,'conversation_id'=>8,'revision'=>str_repeat('a',32),'owner_user_id'=>1,'agent_id'=>0])]);
$policy=vp3_initiative_policy_v1($owner,0);
$scope10=vp3_improve_hash_v1([$policy['revision'],1,0,8]);
$request10=static function($input=[],int $aid=0,int $cid=8)use($pdo,$owner,$scope10){
    $pdo->beginTransaction();
    try{
        $view=vp3_strategy_board_v1($pdo,$owner,$aid,$cid,$scope10,$input);
        $pdo->commit();return $view;
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
};
$action10=static fn($board,$decision,$row=[],$data=[])=>$request10($data+compact('decision')
    +['revision'=>$board['revision']]+(in_array($decision,['draft','inspect'],true)?[]:['confirmed'=>true])
    +array_intersect_key($row,['id'=>1,'token'=>1,'kind'=>1]));
require_once dirname(__DIR__,2).'/includes/user-agent-system-v236.php';
require_once dirname(__DIR__,2)."/includes/agent-capability-chat-v1.php";
require_once dirname(__DIR__,2)."/includes/agent-initiative-followthrough-v1.php";
$principal=vp3_initiative_principal_v1($pdo,$owner,0);
$trial10=static fn($view,$k='planning')=>array_column($view['trials'],null,'kind')[$k];
$read10=static fn()=>vp3_strategy_read_v1($pdo,1,0,$scope10)['body'];
$post10=static function($text,$flags=[],bool $generate=true)use($pdo,$owner,$principal){
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(8,1,'user',?,CURRENT_TIMESTAMP)")
        ->execute([$text]);
    $mid=(int)$pdo->lastInsertId();
    $turn=vp3_everyday_turn_v1($pdo,$owner,$principal,0,8,$mid,$text);
    $context=$generate?vp3_everyday_context_v1([],$turn):[];
    $metadata=['chat_user_message_id'=>$mid,'everyday_learning_v1'=>$turn]+$flags;
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(8,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")
        ->execute(['Private reply 54321',json_encode($metadata,JSON_THROW_ON_ERROR)]);
    $answer=(int)$pdo->lastInsertId();
    $marker=$turn['strategy_v1']??null;
    return [$marker?->jsonSerialize(),$context,$answer];
};
if(in_array('--preferences',$argv,true)){require __DIR__.'/agent-preferences-v1.php';return;}
if(in_array('--plans',$argv,true)){require __DIR__.'/agent-projects-v1.php';return;}
if(in_array('--library-browser',$argv,true)){
    echo "READY\n";
    while(($line=fgets(STDIN))!==false){
        try{
            $input=json_decode($line,true,16,JSON_THROW_ON_ERROR);
            if(isset($input['simulate'])){
                $result=null;
                for($i=0;$i<$input['simulate'];$i++){
                    [$arm]=$post10('Planning & Scheduling: Routine project. Review the next appointment.');
                    if(!$arm)throw new RuntimeException('No eligible turn');
                    if(!empty($input['rate'])){
                        $view=$request10();$result=$action10($view,'rate',$trial10($view),['helpful'=>$arm['arm']==='B']);
                    }else $result=$arm;
                }
            }else $result=$request10($input);
            echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR)."\n";
        }catch(Throwable $e){echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'status'=>$e->getCode()])."\n";}
    }
    return;
}
$counts=$scores=[];
$g='Shared strategy library';
$open10=$request10();$offer=$open10['methods'][0];
$check($g,!$open10['revision']&&!$open10['trials']&&count($open10['methods'])===1,'Derive an eligible method without changing settings');
$check($g,$offer['context']==='routine'&&$offer['project']&&str_contains($offer['evidence'],'6 of 6'),'Require adopted evidence for the exact project context');
$check($g,!$offer['saved']&&!$offer['targets'],'Wait for the owner before sharing');
$reject($g,403,fn()=>$request10(['decision'=>'save','revision'=>0,'id'=>$offer['id'],'token'=>$offer['token']]),'Reject missing confirmation');
$reject($g,403,fn()=>$request10([],7,8),'Reject a different agent binding');
$reject($g,403,fn()=>$request10([],0,9),'Reject another conversation');
$hidden10=$action10($open10,'dismiss',$offer);
$check($g,!$hidden10['methods']&&$hidden10['dismissed']===1,'Dismiss a suggestion without changing the source');
$openAgain=$action10($hidden10,'restore');
$saved10=$action10($openAgain,'save',$openAgain['methods'][0]);
$check($g,$saved10===$request10()&&$saved10['methods'][0]['saved'],'Restore and persist a private library entry');
$reject($g,409,fn()=>$action10($openAgain,'save',$offer),'Reject stale changes from another tab');
$check($g,!vp3_strategy_read_v1($pdo,2,0,$scope10)['body']['saved']&&!vp3_strategy_read_v1($pdo,1,0,str_repeat('a',64))['body']['saved'],'Isolate owner and policy revisions');

$g='Cross-specialist discovery';
$method=$saved10['methods'][0];$eligible=array_column($method['targets'],null,'kind');
$check($g,array_keys($eligible)===['tasks','planning'],'Order eligible destinations by relevance');
$check($g,!isset($eligible['operator']),'Exclude an unavailable Operator');
$check($g,!isset($eligible['media']),'Exclude unrelated project destinations');
$check($g,$eligible['tasks']['why']!==''&&$eligible['planning']['baseline']==='Standard','Explain fit and display the actual baseline');
[$roles10]=$catalog10=vp3_strategy_catalog_v1($pdo,$owner,0,8,$scope10);
$style10=vp3_response_initial_v1($roles10['research']['stamp']);$style10['style']='proof';
$style10['history'][]=['at'=>time()-200,'decision'=>'kept','from'=>'standard','to'=>'proof','before'=>[1,4],'during'=>[4,4]];
$storeStyle10=static function($body,$kind='research')use($pdo){
    $pdo->beginTransaction();
    $r=vp3_personal_setting_read_v1($pdo,1,0,$kind,'response_learning',true);
    vp3_personal_setting_store_v1($pdo,1,0,$kind,'response_learning',$r['revision'],$body);
    $pdo->commit();
};
$storeStyle10($style10);
$check($g,count($request10()['methods'])===1,'Keep successful unshared styles private');
$style10['progress']=vp3_outcome_empty_v1();$style10['progress']['shared']=true;
$storeStyle10($style10);
$two10=$request10();$styleCard=$two10['methods'][1];
$check($g,$styleCard['from']==='Research'&&str_contains($styleCard['evidence'],'4/4'),'Include a proven, explicitly shared response preference');
$styles10=$action10($two10,'save',$styleCard);
$shared10=array_column(array_column($styles10['methods'],null,'id')[$styleCard['id']]['targets'],null,'kind');
$check($g,!isset($shared10['research'])&&isset($shared10['planning']),'Avoid suggesting the method back to its source');
$check($g,!vp3_strategy_adapt_v1($styleCard,'planning',['base'=>'proof']+$roles10['planning']),'Skip a method already in use');
$check($g,!vp3_strategy_adapt_v1($styleCard,'planning',['avoid'=>['proof'=>'failed']]+$roles10['planning']),'Honor an earlier unsuccessful destination trial');
$ranked10=vp3_strategy_adapt_v1($styleCard,'planning',['choices'=>['proof'=>3]]+$roles10['planning']);
$check($g,$ranked10['score']>1&&str_contains($ranked10['why'],'3 recent ratings'),'Rank a matching repeated request ahead of a generic fit');

$g='Strategy adaptation';
$check($g,str_contains($eligible['tasks']['cue'],'checklist')&&str_contains($eligible['planning']['cue'],'time zones'),'Create distinct task and scheduling instructions');
$check($g,str_contains($eligible['tasks']['cue'],'model number')&&str_contains($eligible['tasks']['cue'],'available times'),'Carry over only the approved field categories');
$mock10=$roles10['tasks'];
$check($g,str_contains(vp3_strategy_adapt_v1($method,'operator',$mock10)['cue'],'unanswered'),'Limit a call script to unresolved questions');
$check($g,str_contains(vp3_strategy_adapt_v1(['method'=>'timing','cue'=>'Allow 36 hours.']+$method,'planning',$mock10)['cue'],'without changing a deadline'),'Treat timing changes as suggestions');
$check($g,str_contains(vp3_strategy_adapt_v1(['method'=>'parallel']+$method,'mission',$mock10)['cue'],'preserving dependencies'),'Keep approval gates for parallel preparation');
$check($g,str_contains($shared10['planning']['cue'],'verified facts')&&str_contains($shared10['planning']['cue'],'time window'),'Adapt a response preference to the receiving role');
// Fixture numbers can occur by chance inside a digest or a timestamp.
$private10=static fn($data)=>preg_match('/Mike|Private|Inspection|\b(?:47287|1927|46324|54321)\b|nonce|project_id/i',json_encode($data,JSON_THROW_ON_ERROR));
ppd_check(!$private10([str_repeat('a',30).'1927'.str_repeat('e',30),1797192730])
    &&$private10('1927 Private Way')&&$private10('Client 54321')&&$private10(['raw'=>47287])&&$private10('46324'),
    'Distinguish private values from coincidental digits inside a digest or timestamp');
$check($g,!$private10($styles10)&&!str_contains(json_encode($styles10),'recipient'),'Exclude people, project labels, answers and internal proof');
$reject($g,422,fn()=>$action10($styles10,'start',$method,['targets'=>['planning'],'cue'=>'injected']),'Reject instructions supplied by the client');
$fake=$method;$fake['token']=str_repeat('0',64);
$reject($g,409,fn()=>$action10($styles10,'start',$fake,['targets'=>['planning']]),'Bind approval to the reviewed adaptations');
$check($g,!vp3_strategy_valid_v1($read10()+['text'=>'private']),'Reject arbitrary text in saved library records');

$g='Coordinated optimization';
$start10=static fn($targets)=>$action10($styles10,'start',$method,compact('targets'));
$reject($g,409,fn()=>$start10(['tasks','operator']),'Reject a batch if any specialist lacks access');
$check($g,!$read10()['trials'],'Leave no partial approvals after a rejected batch');
$reject($g,409,fn()=>$start10(['planning','planning']),'Reject duplicate assignments in the same request');
$reject($g,422,fn()=>$start10([]),'Require an explicit selection');
$beforeMessages=$count('chat_messages');$started10=$start10(['planning','tasks']);
$check($g,count($started10['trials'])===2&&$beforeMessages===$count('chat_messages'),'Approve two trials without sending anything');
$check($g,!array_column($started10['methods'],null,'id')[$method['id']]['targets']&&!in_array('tasks',array_column(array_column($started10['methods'],null,'id')[$styleCard['id']]['targets'],'kind'),true),'Reserve each specialist for a single comparison');
$reject($g,409,fn()=>$action10($started10,'start',array_column($started10['methods'],null,'id')[$styleCard['id']],['targets'=>['planning']]),'Prevent a competing strategy from replacing an active test');
$draft10=$action10($started10,'draft',$trial10($started10));
$check($g,$draft10['prefix']==='Planning & Scheduling: Routine project. '&&$started10===$request10(),'Prepare a scoped draft without consuming a slot');
$check($g,!$post10('Planning & Scheduling: Unfamiliar project. Review it.')[0]&&!$post10('Planning & Scheduling: Check dates.')[0],'Keep unrelated or unfamiliar work outside the routine comparison');
$check($g,!$post10('Research: Review these dates.')[0],'Leave unselected specialists unchanged');

$g='Independent validation';
$ask10=$draft10['prefix'].'Review the next appointment for private client 54321.';
$check($g,!$post10($ask10,[],false)[0],'Count only comparisons used in a generated reply');
$post10($ask10,['stream_partial'=>true]);
$post10($ask10,['participant_id'=>1]);
$check($g,!$trial10($request10())['pending'],'Exclude partial and participant replies');
$reject($g,409,fn()=>$action10($started10,'keep',$trial10($started10)),'Withhold adoption without destination evidence');
$arms=[];$view10=$started10;$agree=true;
for($i=0;$i<12;$i++){
    [$mark,$context,$reply10]=$post10($ask10);
    ppd_check($mark&&$mark['index']===$i,'Issue the next comparison receipt');
    $arm=$arms[]=$mark['arm'];
    $agree=$agree&&($arm==='A'?!$context:str_contains($context[0]['text'],'time zones'));
    $view10=$request10();$pending=$trial10($view10);
    ppd_check($pending['pending']['id']===$reply10,'Bind the result to its private reply');
    if(!$i){
        $rate10=$view10;
        $answer10=$action10($view10,'inspect',$pending);
        $check($g,$answer10['answer']==='Private reply 54321'&&!$private10($view10),'Reveal a reply only on explicit owner inspection');
        $check($g,!$post10($ask10)[0],'Wait for a rating before advancing a trial');
        $reject($g,422,fn()=>$action10($view10,'rate',$pending,['helpful'=>'false']),'Require a real boolean rating');
    }
    $view10=$action10($view10,'rate',$pending,['helpful'=>$arm==='B']);
    if(!$i)$reject($g,409,fn()=>$action10($rate10,'rate',$pending,['helpful'=>true]),'Reject a replayed rating');
    if($i===9)$check($g,!$trial10($view10)['qualified'],'Require more than five settled pairs');
}
$review10=$view10;$ready10=$trial10($review10);
$check($g,$agree&&count(array_filter(array_chunk($arms,2),static fn($pair)=>$pair[0]!==$pair[1]))===6,'Balance six pairs and deliver the adapted cue only on B');
$check($g,$ready10['stage']==='review'&&$ready10['interval']===[60,100]&&$ready10['counts']===['A'=>[0,6],'B'=>[6,6]]
    &&!$trial10($review10,'tasks')['pairs'],'Score real A and B replies separately for each specialist');

$g='Main Feed learning reports';
$report10=static fn()=>vp3_strategy_summaries_v1($pdo,$owner,0,8,$scope10);
$line=$report10()[0]['summary'];
$pref10=vp3_improve_state_v1($pdo,1,0,$scope10);
$check($g,!$pref10['body']['reports']&&!vp3_improve_pending_v1($pdo,$owner,$policy),'Keep the worker silent before opt-in');
$check($g,str_contains($line,'Phone projects · Routine → Planning & Scheduling'),'Name the original method context and destination');
$check($g,str_contains($line,'A 0/6, B 6/6')&&str_contains($line,'+100 percentage points'),'Explain the measured change with both denominators');
$check($g,str_contains($line,'High confidence from 6 pairs')&&str_contains($line,'Review the evidence'),'Give the sample size, confidence and next decision');
$check($g,!$private10([$line,$read10()])&&!str_contains(json_encode([$line,$read10()]),'time zones'),'Leave messages, prompts, project names and people out of reports and storage');
$pdo->beginTransaction();
$notice10=vp3_improve_board_v1($pdo,$owner,0,8,$scope10,['decision'=>'reports','enabled'=>true,'confirmed'=>true,'revision'=>$pref10['revision']]);
$pdo->commit();
$check($g,$notice10['reports']&&!vp3_improve_state_v1($pdo,1,0,str_repeat('a',64))['body']['reports'],'Bind opt-in to the private agent and feed');
$kept10=$action10($review10,'keep',$ready10);
$check($g,$trial10($kept10)['stage']==='kept'&&$trial10($kept10,'tasks')['stage']==='trial','Require a separate owner decision for each destination');
for($i=0;$i<2;$i++){
    [$watch]=$post10($ask10);
    ppd_check($watch['arm']==='B','Reuse the approved adaptation on matching work');
    $observed=$request10();
    $stopped10=$action10($observed,'rate',$trial10($observed),['helpful'=>false]);
}
$recoveredLine=$report10()[0]['summary'];
$check($g,$trial10($stopped10)['stage']==='restored'&&str_contains($recoveredLine,'0/2 helpful')
    &&str_contains($recoveredLine,'previous approach')&&!$post10($ask10)[0],'Restore the original after two setbacks and explain why');
$check($g,$trial10($stopped10,'tasks')['available']&&$context9($board9())['kept'],'Keep the source approval and other trial intact');
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
    $beforeChats=$count('chat_conversations');
    ppd_check(vp3_improve_pending_v1($pdo,$owner,$policy),'Post the recovery result through the real Main Feed worker');
    $posted=$pdo->query("SELECT message,context_json,conversation_id FROM chat_messages WHERE context_json LIKE '%improvement_review_v1%'")->fetchAll(PDO::FETCH_ASSOC);
    ppd_check(count($posted)===1&&(int)$posted[0]['conversation_id']===8&&str_contains($posted[0]['message'],$recoveredLine)
        &&json_decode($posted[0]['context_json'],true)['skip_brain_archive'],'Send only the private report and exclude it from learning');
    ppd_check(!vp3_improve_pending_v1($pdo,$owner,$policy)&&$beforeChats===$count('chat_conversations'),'Do not create a chat or post twice in a day');
}
$removed10=$action10($stopped10,'remove',array_column($stopped10['methods'],null,'id')[$method['id']]);
$check($g,!$removed10['trials']&&!$report10()&&!$post10('Tasks & Lists: Routine project. Review steps.')[0],'Withdraw related instructions and stop future reports on removal');

// A second type of source must actually change a reply, and a source
// revocation must stop the trial even if the recipient never reopens the UI.
$fromStyle=array_column($removed10['methods'],null,'id')[$styleCard['id']];
$borrowed=$action10($removed10,'start',$fromStyle,['targets'=>['planning']]);
$askStyle='Planning & Scheduling: Help me choose a meeting time.';
for($i=0;$i<2;$i++){
    [$mark,$injected,$lastId]=$post10($askStyle);
    ppd_check($mark&&($mark['arm']==='A'?!$injected:str_contains($injected[0]['text'],'verified facts')),'Apply only the live style to the recipient');
    $v=$request10();$borrowed=$action10($v,'rate',$trial10($v),['helpful'=>true]);
}
$pdo->prepare("UPDATE chat_messages SET message='Edited' WHERE id=?")->execute([$lastId]);
ppd_check($trial10($request10())['stage']==='suspended'&&!$post10($askStyle)[0],'Suspend use after a rated reply is edited');
$pdo->prepare("UPDATE chat_messages SET message='Private reply 54321' WHERE id=?")->execute([$lastId]);
$style10['progress']['shared']=false;$storeStyle10($style10);
ppd_check($trial10($request10())['stage']==='suspended'&&!$post10($askStyle)[0],'Recheck source consent on every receiving turn');
$style10['progress']['shared']=true;$storeStyle10($style10);
$row10=vp3_personal_setting_read_v1($pdo,1,0,'research','response_learning');
$pdo->beginTransaction();
vp3_response_learning_v1($pdo,$owner,0,8,$scope10,['operation'=>'share','kind'=>'research','shared'=>false,
    'learning_revision'=>$row10['revision'],'phase'=>'learning','stamp'=>vp3_adapt_stamp_v1($style10['stamp'],'')]);
$pdo->commit();
$storeStyle10($style10);
ppd_check(!$request10()['trials']&&!$read10()['saved']&&!$post10($askStyle)[0],'Re-sharing never resumes a revoked trial');
$cleared=$action10($request10(),'forget');
ppd_check(!$cleared['trials']&&!$read10()['saved']&&$read10()===vp3_strategy_empty_v1($scope10),'Clear saved methods and all evidence references');
ppd_check(count($counts)===6&&array_unique(array_values($counts))===[10],'Exactly ten checks per feature');
if(in_array('--samples',$argv,true))echo 'STRATEGY_SAMPLES='.json_encode(compact('open10','saved10','started10','rate10','answer10','review10','kept10','stopped10','removed10'),JSON_THROW_ON_ERROR)."\n";
echo 'STRATEGY_CRITERIA='.json_encode($scores,JSON_THROW_ON_ERROR)."\n";
echo 'PASS Cross-specialist learning '.array_sum($counts).' criteria on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
