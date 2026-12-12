<?php
declare(strict_types=1);
define('VP3_CURIOSITY_ANALYSIS_FIXTURE',true);
require __DIR__.'/agent-curiosity-analysis-v1.php';
require_once dirname(__DIR__).'/includes/agent-discovery-controls-v1.php';
require_once dirname(__DIR__).'/includes/agent-decision-priority-v1.php';

$start=$checks;
$pdo->exec('ALTER TABLE knowledge_items ADD COLUMN track_id BIGINT NULL');
$pdo->exec('ALTER TABLE knowledge_items ADD COLUMN file_path VARCHAR(200) NULL');
$pdo->exec('CREATE TABLE IF NOT EXISTS knowledge_chunks(knowledge_id BIGINT,chunk_index INT,chunk_text TEXT)');
vp3_discovery_install_v1($pdo);
vp3_discovery_install_v1($pdo);
canvas_pipeline_check(vp3_discovery_ready_v1($pdo),'Database Upgrade is idempotent');
$read=static fn()=>vp3_discovery_controls_v1($pdo,$owner,7,11,['action'=>'read']);
$write=static fn($prev,$change)=>vp3_discovery_controls_v1($pdo,$owner,7,11,$change+array_intersect_key($prev,['scope'=>1,'revision'=>1]));
$reject=static function(callable $f,int $status,string $label):void{
    try{$f();}catch(Throwable $e){if($e->getCode()!==$status)throw $e;canvas_pipeline_check(true,$label);return;}
    throw new RuntimeException('Unexpected success '.$label);
};
$initial=$read();
canvas_pipeline_check(!$initial['trial']&&!$initial['goal']&&$initial['revision']===0,'Opening the Chat does not write or require a goal');
$reject(static fn()=>vp3_discovery_controls_v1($pdo,$owner,7,12,['action'=>'read']),409,'An unrelated Chat has no access');
$reject(static fn()=>vp3_discovery_controls_v1($pdo,$owner,8,11,['action'=>'read']),409,'Another Agent cannot read this activity');
$reject(static fn()=>$write($initial,['action'=>'focus','topic'=>'<script>','seconds'=>3600]),422,'Malformed focus rejected');
$turn=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(11,1,'user',?,?,CURRENT_TIMESTAMP)");
$turn->execute(['PRIVATE_OTHER_PERSON_TEXT',json_encode(['participant_id'=>2])]);
$turn->execute(['How do I choose a microphone for recording my vocals at home?',null]);
$turn->execute(['I want to understand room noise and vocal clarity.',null]);
$pdo->exec("INSERT INTO chat_messages(conversation_id,role,message,created_at) VALUES(11,'assistant','SYNTHETIC_INTEREST',CURRENT_TIMESTAMP)");
$before=canvas_pipeline_count('chat_messages');
$lesson=['learn_about_owner'=>'Do you prefer close vocal recordings or live room sound?',
    'share'=>'Moving a microphone closer raises the direct voice level relative to room reflections.',
    'learning_goal'=>'Are you exploring how to record clearer vocals at home?',
    'teach'=>'Increase the weight for room rejection. Notice which setup becomes a better fit.'];
$trial=['kind'=>'lab','topic'=>'Vocal recording','title'=>'Try two microphone setups','why'=>'Hear less room noise in an untreated space.',
    'question'=>'Which setup would you try?','axes'=>['Room rejection','Room sound'],
    'choices'=>[['label'=>'Close mic','ratings'=>[9,2],'result'=>'Start close with a pop filter. Listen for extra bass.'],
        ['label'=>'Distant mic','ratings'=>[2,9],'result'=>'Back up and listen for reflections.']]];
$story=['kind'=>'story','topic'=>'Vocal recording','title'=>'A rehearsal in a warehouse','why'=>'Hear the room','question'=>'Where do you place the singer?',
    'choices'=>[['label'=>'Near a wall','result'=>'An early reflection can color the vocal.'],['label'=>'In the center','result'=>'Try moving a few feet and compare.']]];
$visual=array_replace($story,['kind'=>'visual','background'=>'#0B3946','shapes'=>[
    ['ellipse',260,120,140,140,0,'#E4F7BA'],['triangle',165,230,290,150,0,'#428271'],['rect',300,330,600,60,0,'#16364F']]]);
foreach([$trial,$story,$visual] as $spec)canvas_pipeline_check(vp3_discovery_trial_v1($spec)!==null,'Accept a bounded '.$spec['kind'].' activity');
foreach([$trial+['code'=>'bad'],array_replace($story,['question'=>'https://example.invalid']),array_replace($visual,['background'=>'url(bad)']),
    array_replace_recursive($visual,['shapes'=>[[0=>'script']]]),array_replace_recursive($trial,['choices'=>[['ratings'=>[17,4]]]])] as $bad){
    canvas_pipeline_check(vp3_discovery_trial_v1($bad)===null,'Reject unsafe or malformed model output');
}
canvas_pipeline_check(vp3_discovery_basis_v1(['missing'],['evidence'=>[]])===[],'Fabricated lesson sources have no authority');
canvas_pipeline_check(vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='queued','Normal opportunity scheduler queues Curiosity with no manual goal');
$runs=canvas_pipeline_runs('initiative.prepare');$run=(int)end($runs)['id'];
$task='';$calls=0;
$done=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($run),static function($prompt,$protocol)use($trial,$lesson,&$task,&$calls){
    ++$calls;$input=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);
    $from=$input['learning_sources']??[];
    $task=array_key_first(array_filter($from,static fn($row)=>$row['from']==='tasks'));
    canvas_pipeline_check($task&&($from['chat-history:11']['from']??null)==='chat'&&str_contains($prompt,'microphone for recording my vocals')
        &&!str_contains($prompt,'PRIVATE_OTHER_PERSON_TEXT')&&!str_contains($prompt,'SYNTHETIC_INTEREST'),
        'Real owner turns and specialist activity inform a single private assessment');
    canvas_pipeline_check(array_keys($input['curiosity_questions'])===array_keys($lesson)&&isset($input['discovery_design']),
        'Curiosity addresses all four learning questions and can design its own trial');
    return json_encode(['draft'=>'Try a room noise comparison.','lesson'=>$lesson,'lesson_sources'=>['chat-history:11',$task],'discovery'=>$trial]);
},['gmail_http'=>$http],false);
canvas_pipeline_check($done['ok']&&$calls===1&&canvas_pipeline_count('chat_messages')===$before,'Worker publishes one private activity without sending or creating a second request');
canvas_pipeline_check(vp3_initiative_deliver_pending_v1($pdo,$owner,7),'Deferred delivery creates a post when enabled');
$view=$read();
$demoBasis=vp3_discovery_read_v1($pdo,$owner,$binding)['body']['trial']['basis'];
$post=$pdo->query('SELECT * FROM chat_messages ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
canvas_pipeline_check($post['role']==='assistant'&&(int)$post['conversation_id']===11&&(int)$post['id']===$view['trial']['message_id']
    &&$view['trial']['presentation']==='inline'&&json_decode($post['context_json'],true)['source']==='agent_curiosity_activity'
    &&!str_contains(json_encode($post),'room noise')&&!str_contains(json_encode($post),'chat-history:'),'A private invitation is bound to its exact saved post without leaking the assessment');
canvas_pipeline_check(!vp3_initiative_deliver_pending_v1($pdo,$owner,7)&&canvas_pipeline_count('chat_messages')===$before+1,'A worker retry cannot duplicate the post');
canvas_pipeline_check(($view['trial']['from']??[])===['chat','tasks']&&$view['trial']['activity']['title']===$trial['title']
    &&!str_contains(json_encode($view),'chat-history:')&&!str_contains(json_encode($view),'microphone for recording my vocals'),
    'Only a verified lesson and source labels reach the owner');
canvas_pipeline_check($read()===$view&&vp3_curiosity_analysis_schedule_v1($pdo,$owner,$binding)==='already_handled','Silence, viewing and worker replay cannot create interest or another job');
$brain=vp3_brainstorm_snapshot_v1($pdo,$owner,$binding);
$findings=array_filter($brain['reports'],static fn($r)=>isset($r['lesson']));
canvas_pipeline_check(count($findings)===1&&reset($findings)['lesson']===$lesson,'Brainstorm receives the same teaching brief through a verified receipt');
$missing=$pdo->prepare("UPDATE chat_messages SET message=? WHERE conversation_id=11 AND role='user' AND message=?");
$original='I want to understand room noise and vocal clarity.';
$missing->execute(['Edited private question',$original]);
canvas_pipeline_check(!$read()['trial'],'A changed supporting Chat removes the old exercise on the next read');
$missing->execute([$original,'Edited private question']);
canvas_pipeline_check($read()['trial']['id']===$view['trial']['id'],'The authorized original source can verify again');
$answer=['action'=>'answer','answer'=>'more','choice'=>0,'weights'=>[9,1],'id'=>$view['trial']['id']];
$reject(static fn()=>$write($view,array_replace($answer,['weights'=>[-1,6]])),422,'The API rejects invalid weights');
$reject(static fn()=>$write($view,array_replace($answer,['id'=>'other'])),409,'A different activity cannot receive the answer');
$saved=$write($view,$answer);
$noteRow=static fn()=>$pdo->query("SELECT * FROM knowledge_items WHERE created_by_user_id=1 AND description LIKE 'Learning exercise%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$note=$noteRow();
canvas_pipeline_check($saved['filing']&&$note&&$note['knowledge_scope']==='personal'&&$note['visibility']==='private'&&!(int)$note['is_published']
    &&str_contains($note['content_text'],'Illustrative fit  83%')&&str_contains($note['content_text'],'Room rejection  9/10')
    &&!str_contains($note['content_text'],'PRIVATE_')&&!str_contains($note['content_text'],'microphone for recording my vocals')
    &&!isset($saved['responses'][0]['archive'])&&str_contains($saved['responses'][0]['knowledge_url'],'folder='.$note['folder_id']),
    'Only validated choices, scores and teaching material are filed in a private Knowledge note');
[$parents,$children]=vp3_learning_tree_v1($pdo,1);
$leaf=(int)$note['folder_id'];$root=$parents[$leaf];
canvas_pipeline_check($children[$root]===[$leaf]&&shared_folders_v161_get($pdo,$owner,$root)['folder_name']==='Learning exercises'
    &&shared_folders_v161_get($pdo,$owner,$leaf)['folder_name']===$trial['title']&&vp3_learning_tree_v1($pdo,2)===[[],[]],
    'The parent and exercise subfolder are real owner folders and respect account boundaries');
canvas_pipeline_check(!$saved['trial']&&$saved['responses'][0]['choice']==='Close mic'&&$saved['responses'][0]['priorities'][0]['weight']===9,'Only an explicit choice is shared');
$reject(static fn()=>$write($view,$answer),409,'Stale tab cannot duplicate a shared response');
$brain=vp3_brainstorm_snapshot_v1($pdo,$owner,$binding);
$review=vp3_curiosity_analysis_snapshot_v1($pdo,$owner,$binding);
canvas_pipeline_check($brain['direction']===$review['direction']&&$brain['direction']['feedback'][0]['choice']==='Close mic'
    &&empty($review['discovery_ready']),'Curiosity and Brainstorm receive the same feedback without a second immediate activity');
$changed=$write($saved,['action'=>'revise','answer'=>'pass','id'=>$answer['id']]);
canvas_pipeline_check(!isset($changed['responses'][0]['priorities'])&&!isset($changed['responses'][0]['choice']),'A correction removes prior interaction details');
canvas_pipeline_check((int)$noteRow()['id']===(int)$note['id']&&!str_contains($noteRow()['content_text'],'Room rejection  9/10')
    &&!str_contains($noteRow()['content_text'],'Illustrative fit')&&str_contains($noteRow()['content_text'],'Pass'),'Corrections replace the private result in place');
$clean=$write($changed,['action'=>'forget','id'=>$answer['id']]);
canvas_pipeline_check(!$clean['responses']&&!vp3_discovery_context_v1(vp3_discovery_read_v1($pdo,$owner,$binding),time()),'Forget removes the signal from model context');
canvas_pipeline_check(!$noteRow()&&!$pdo->query('SELECT COUNT(*) FROM knowledge_chunks WHERE knowledge_id='.(int)$note['id'])->fetchColumn(),
    'Forget removes the generated note and searchable fragments');
$focused=$write($clean,['action'=>'focus','topic'=>'VP3 Cloud','seconds'=>3600]);
$record=vp3_discovery_read_v1($pdo,$owner,$binding);
canvas_pipeline_check(vp3_discovery_context_v1($record,time())['focus']==='VP3 Cloud'&&!vp3_discovery_context_v1($record,time()+3601),'Focus expires independently of activity');
$paused=$write($focused,['action'=>'pause']);
canvas_pipeline_check($paused['paused']&&!vp3_discovery_eligible_v1(vp3_discovery_read_v1($pdo,$owner,$binding),time()+86401),'Pause blocks new activities');
$override=$write($paused,['action'=>'goal','topic'=>'Acoustic treatment']);
canvas_pipeline_check($override['goal']==='Acoustic treatment','An optional correction is distinct from focus');
$automatic=$write($override,['action'=>'clear_goal']);
canvas_pipeline_check(!$automatic['goal']&&$automatic['focus']['topic']==='VP3 Cloud','Automatic discovery resumes without losing focus');
$old=$binding;$old['revision']=str_repeat('a',32);
canvas_pipeline_check(vp3_discovery_read_v1($pdo,$owner,$old)['body']===[],'An old policy cannot resurrect private responses');
$items=[];
foreach(['tasks','media','marketing','profile','canvas','gmail','planning','research'] as $i=>$family){
    $items[]=['id'=>$family,'open_engagements'=>[['message_id'=>$i+1,'question'=>$i===2?'Develop VP3?':'Continue?',
        'decision'=>['priority'=>$i===5?'high':'normal','due'=>$i===6?50:null,'anchors'=>in_array($i,[1,7])?['same']:[]]]]];
}
$rank=vp3_decision_rank_v1($items,'VP3 Cloud',100);
canvas_pipeline_check(array_slice(array_column($rank,'id'),0,3)===[7,6,3]&&count($rank)===7,'Deadline and high priority outrank matching focus, even beyond the first five');
canvas_pipeline_check($rank[4]['specialists']===['media','research'],'Exact related evidence groups once');
$state=['trial'=>['expires'=>200,'id'=>'x','activity'=>$story]];
canvas_pipeline_check(vp3_discovery_change_v1($state,['action'=>'skip','id'=>'x'],100)===[],'Skip saves no feedback');
$reject(static fn()=>vp3_discovery_change_v1($state,['action'=>'answer','id'=>'x'],201),409,'Expired trial cannot teach a preference');
$program=array_replace($story,['kind'=>'snippet','title'=>'How long is a four-bar loop?',
    'inputs'=>[['label'=>'Bars','min'=>1,'max'=>8,'initial'=>4],['label'=>'Tempo','min'=>0,'max'=>200,'initial'=>120]],
    'program'=>['x0',240,'*','x1','/'],'output'=>'Seconds','question'=>'Which tempo would you explore?',
    'choices'=>[['label'=>'Slow','result'=>'Stretch the time between beats.'],['label'=>'Fast','result'=>'Shorten each beat.']]]);
$extended=array_replace($program,['inputs'=>[...$program['inputs'],['label'=>'Repeats','min'=>1,'max'=>4,'initial'=>2]],
    'program'=>[...$program['program'],'x2','*']]);
canvas_pipeline_check(vp3_learning_run_v1($program['program'],[4,120])===8.0
    &&vp3_learning_run_v1($program['program'],[4,0])===null&&vp3_learning_mode_v1($program)==='inline'
    &&vp3_learning_mode_v1($extended)==='modal','The bounded calculator supports both layouts and rejects division by zero');
foreach([['x0','x1','fetch'],['x0',1,'+'],['x0','x1'],['x0','x1','+',1],['x0','x1','*',0,'/'],
    ['x0','x1','*',100000,'*',100000,'*'],array_fill(0,33,'x0')] as $bad){
    canvas_pipeline_check(vp3_discovery_trial_v1(array_replace($program,['program'=>$bad]))===null,'Invalid, oversized or non-arithmetic programs cannot run');
}
$demoLesson=array_replace($lesson,['share'=>'Four beats at 120 beats per minute take two seconds.','teach'=>'Change tempo and notice how the loop length changes.']);
$emit=[];
foreach([$program,$extended] as $i=>$exercise){
    $now=time();
    $payload=['output'=>['discovery'=>$exercise,'lesson'=>$demoLesson,'lesson_sources'=>$demoBasis]];
    $row=vp3_discovery_read_v1($pdo,$owner,$binding);
    $row['body']['next_at']=0;$row['body']['paused']=false;unset($row['body']['trial']);
    $pdo->beginTransaction();
    vp3_discovery_store_v1($pdo,$owner,$binding,$row['revision'],$row['body']);
    $n=canvas_pipeline_count('chat_messages');
    vp3_discovery_publish_v1($pdo,$owner,$binding,$payload,$run+2+$i,$now,true);
    vp3_discovery_publish_v1($pdo,$owner,$binding,$payload,$run+2+$i,$now,true);
    $pdo->commit();
    $beforeShare=$read();$exerciseId=$beforeShare['trial']['id'];
    $invitation=$pdo->query("SELECT id,role,message,context_json,created_at FROM chat_messages ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    canvas_pipeline_check(canvas_pipeline_count('chat_messages')===$n+1&&(int)$invitation['id']===$beforeShare['trial']['message_id']
        &&$beforeShare['trial']['presentation']===($i?'modal':'inline'),'Verified immediate publication posts once, even after replay');
    $reply=['action'=>'answer','choice'=>1,'id'=>$exerciseId,'answer'=>'more','values'=>$i?[8,120,2]:[8,120]];
    foreach([[8,0],[-1,120],[8,'120'],[8,120,2,0],[]] as $invalid){
        $reject(static fn()=>$write($beforeShare,array_replace($reply,['values'=>$invalid])),422,'Reject invalid calculation inputs before filing');
    }
    if(!$i&&!$mysql){
        $pdo->exec("CREATE TRIGGER stop_learning_write BEFORE INSERT ON knowledge_items BEGIN SELECT RAISE(ABORT, 'fixture storage failure'); END");
        try{$write($beforeShare,$reply);throw new RuntimeException('Expected rollback');}catch(PDOException $e){
            canvas_pipeline_check(str_contains($e->getMessage(),'fixture storage failure')&&$read()===$beforeShare&&!$noteRow()&&vp3_learning_tree_v1($pdo,1)===[$parents,$children],
                'A failed Knowledge write rolls back the answer and folder together for a safe retry');
        }
        $pdo->exec('DROP TRIGGER stop_learning_write');
    }
    $afterShare=$write($beforeShare,$reply+['result'=>'FORGED']);
    $result=$noteRow();
    $seconds=$i?32:16;
    canvas_pipeline_check(str_contains($result['content_text'],'Seconds  '.$seconds)&&str_contains($result['content_text'],'Bars  8')
        &&str_contains($result['content_text'],'x0 * 240')&&!str_contains($result['content_text'],'FORGED')
        &&!str_contains($result['content_text'],'chat-history:')&&!isset($afterShare['responses'][0]['archive']),
        'The server calculates the saved output from submitted values and stores a readable formula');
    $emit[]=['post'=>$invitation,'before'=>$beforeShare,'after'=>$afterShare];
    if(!$i){
        $pdo->prepare("UPDATE knowledge_items SET content_text='Owner edited' WHERE id=?")->execute([$result['id']]);
        $write($afterShare,['action'=>'forget','id'=>$exerciseId]);
        canvas_pipeline_check($noteRow()['content_text']==='Owner edited','Forget preserves an owner-edited note');
    }
}
[$parents2,$children2]=vp3_learning_tree_v1($pdo,1);
canvas_pipeline_check(count($children2)===1&&count($children2[$root])===3&&count(array_unique($children2[$root]))===3,
    'Different snippets with the same title get separate child folders and reuse the parent');
canvas_pipeline_check(shared_folders_v161_get($pdo,$owner,(int)$result['folder_id'])['folder_name']===$program['title'].' (2)',
    'Two same-title snippets use readable numbering without changing the original folder');
$GLOBALS['initiativeScreenAccess']=false;
$limited=$read();
canvas_pipeline_check(!$limited['filing']&&!isset($limited['responses'][0]['knowledge_url'])&&!isset($limited['responses'][0]['archive']),
    'A lost Knowledge permission removes private folder links and note identifiers');
$GLOBALS['initiativeScreenAccess']=true;
$write($afterShare,['action'=>'clear_feedback']);
canvas_pipeline_check($noteRow()['content_text']==='Owner edited','Clear feedback removes unedited result notes only');
if(in_array('--emit-learning-chat',$argv,true))echo 'LEARNING_CHAT='.json_encode($emit,JSON_THROW_ON_ERROR)."\n";
echo 'DISCOVERY=PASS ('.($checks-$start).' checks, '.($mysql?'mysql':'sqlite').")\n";
