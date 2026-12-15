<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($op,$pdo,$scope))exit;
require_once __DIR__.'/phone-learning-privacy-v1.php';
$privateDevices=[$id,$b['device_id'],$c['device_id'],$d['device_id']];
$ctx=[1,0,8];
$learn=fn($decision='review',$snapshot=[],$args=[])=>$op('project_learn',$args+['decision'=>$decision]+array_intersect_key($snapshot,array_flip(['revision','token'])));
$baseline=fn()=>$plan([$step($scope,'Inspection'),$step($b,'Availability','answer',1)]);
$finish=function($data,$correct=true)use($op,$acceptStep,$reply,$review,$thread,$approve){
    $scope=$data['steps'][0]['recipient'];
    $acceptStep($scope,$data,1);
    $reply($scope,$data,1,'Private response 47287');
    if($correct){
        $op('changes',$review($data,1)+['stamp'=>$thread($data,1)['stamp'],'message'=>'Please include the model number and available times at 1927 Private Way','due'=>time()+7200]);
        $acceptStep($scope,$data,1);
        $reply($scope,$data,1,'Model private 46324 tomorrow');
    }
    $approve($data,1);
    $second=$data['steps'][1]['recipient'];
    $acceptStep($second,$data,2);
    $reply($second,$data,2,'Private answer tomorrow');
    $approve($data,2);
};
$pdo->exec('DROP TABLE vp3_phone_project_learning_v1');
unset(schema_metadata_state($pdo)->tables['vp3_phone_project_learning_v1']);
ppd_check(!vp3_request_thread_ready_v1($pdo)&&!$board()['projects'],'Upgrade detects missing learning storage while existing tasks still load');
ppd_reject(503,fn()=>$learn(),'Learning requests wait for the upgrade');
vp3_request_thread_install_v1($pdo);
vp3_request_thread_install_v1($pdo);
ppd_check(vp3_request_thread_ready_v1($pdo),'Upgrade installs learning storage idempotently');
$empty=$learn();
$cases=[];
for($i=0;$i<3;$i++){
    $data=$baseline();
    if($i===0)$data['project_id']='aa19274728746324'.str_repeat('b',16);
    $data['title'].=' '.($i+1);
    $op('project_start',$data);$finish($data);
    $cases[]=$data;
    $snapshot=$learn();
    ppd_check(learning_fixture_private_v1($snapshot,$privateDevices,true),'Check every observation for embedded answers and device identifiers');
    $snapshots[]=$snapshot;
}
// Reopening Main Feed performs real memory reconciliation. Exercise it with
// multiple completed projects that reused the same two step names.
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
    $pdo->sqliteCreateFunction('DATABASE',static fn()=>'main');
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema;
        CREATE TABLE information_schema.statistics(table_schema TEXT,table_name TEXT,index_name TEXT);
        INSERT INTO information_schema.statistics SELECT 'main',tbl_name,name FROM main.sqlite_master WHERE type='index'");
}
vp3_agent_memory_scope_set_current_v410(1,0);
$nativeTasks=$pdo->query("SELECT id,memory_type FROM agent_memory_items WHERE user_id=1 AND memory_type='task'")->fetchAll(PDO::FETCH_ASSOC);
$pass=agent_memory_v123_reconcile_user(['id'=>1]);
ppd_check($pass['ready']&&$pass['examined']>=6&&$pass['superseded']===0&&$learn()===$snapshot,'Reopening Chat preserves repeated step labels as distinct assignments');
ppd_check(count(agent_memory_v123_project_tasks($pdo,1,0,$nativeTasks))===6
    &&!agent_memory_v123_project_tasks($pdo,2,0,$nativeTasks)&&!agent_memory_v123_project_tasks($pdo,1,9,$nativeTasks),
    'Match project membership only within the original owner and agent');

$group=$snapshot['groups'][0];$key7=$group['key'];$target=['key'=>$key7];
$source=vp3_lesson_history_v1($pdo,$ctx,vp3_lesson_initial_v1(),time());
$counts=[];$scores=[];
$check=static function($section,$assertion,$label)use(&$counts,&$scores){
    ppd_check($assertion,$section.' · '.$label);
    $counts[$section]=($counts[$section]??0)+1;
    $scores[$section][]=$label;
};
$reject=static function($section,$code,$action,$label)use($check){
    try{$action();}catch(RuntimeException $e){$check($section,$e->getCode()===$code,$label);return;}
    throw new RuntimeException('Expected rejection for '.$label);
};
$memory='Project memory';
$check($memory,!$empty['count']&&!$empty['revision'],'An empty account starts without observations');
$check($memory,$snapshot['count']===3&&count($snapshot['groups'])===1,'Match completed work across three project titles');
$check($memory,count(array_unique(array_column($group['observations'],'title')))===3,'Keep individual completion records distinct');
$check($memory,$learn()===$snapshot,'Repeated reads reproduce the same evidence');
$reject($memory,403,fn()=>$learn('review',[],['agent_id'=>2]),'Reject a different agent');
$reject($memory,403,fn()=>$learn('review',[],['conversation_id'=>9]),'Reject a different feed');
$check($memory,!vp3_lesson_history_v1($pdo,[2,0,8],vp3_lesson_initial_v1(),time()),'Separate account histories');
$check($memory,!vp3_lesson_history_v1($pdo,$ctx,vp3_lesson_initial_v1(),time()+VP3_PHONE_INFO_RETENTION_V1+10),'Respect retention expiry');
$check($memory,!preg_match('/\b(?:47287|46324|1927)\b|Mike|Private answer|'.preg_quote($id,'/').'/',json_encode($snapshot)),'Exclude raw directions, replies and recipients from observations');
$check($memory,!$count('vp3_phone_project_learning_v1'),'Reading history does not create a private copy');

$detect='Bottleneck detection';
$check($detect,$group['issues'][0]['corrections']===3,'Count actual owner correction rounds');
$check($detect,$group['issues'][1]['corrections']===0,'Attribute corrections only to the affected step');
$check($detect,!$snapshots[1]['groups'][0]['proposals'],'Require three comparable observations');
$check($detect,$group['proposals'][0]['fields']===['model','schedule'],'Identify repeated missing details');
$check($detect,!vp3_lesson_missing_v1('Do not collect a serial number.'),'Ignore negative instructions');
$synthetic=array_values($source);
foreach($synthetic as $i=>&$case){
    $case['start']=1000;$case['finish']=101000;$case['duration']=100000;
    $case['steps'][1]=['start'=>1000,'finish'=>99000,'work'=>96000,'late'=>$i?900:0,'review'=>2000,
        'questions'=>$i,'blocks'=>$i?1:0,'missing'=>$i?['model']:['serial']]+$case['steps'][1];
    $case['steps'][2]=['start'=>99000,'finish'=>101000,'work'=>2000]+$case['steps'][2];
}
unset($case);
$study=vp3_lesson_analyze_v1($synthetic);
$issues=$study['issues'][0];$options=array_column($study['proposals'],null,'kind');
$check($detect,$issues['questions']===3&&$issues['blocks']===2,'Distinguish questions from blockers');
$check($detect,$issues['work']===96000.0&&$issues['review']===2000.0,'Separate work and owner review time');
$check($detect,$issues['late']===2,'Count only actual deadline misses');
$check($detect,$options['collect']['fields']===['model'],'Ignore details requested only once');
$skipped=$synthetic;$skipped[0]['steps'][1]['skip']=true;
$check($detect,vp3_lesson_analyze_v1($skipped)['issues'][0]['observed']===2,'Skip unperformed steps in denominators');

$build='Workflow generation';
$check($build,str_contains($group['proposals'][0]['instruction'],'model number and available times'),'Turn two missing fields into one request');
$check($build,$options['timing']['hours']===27,'Round a realistic deadline up to whole hours');
$check($build,$options['parallel']['step']===2,'Identify independent availability work');
$check($build,vp3_lesson_template_v1($synthetic[0],$options['parallel'])[1]['after']===0,'Preview concurrent preparation');
$check($build,vp3_lesson_template_v1($synthetic[0],$options['timing'])[0]['hours']===27,'Apply the deadline in a new template');
$guard=$synthetic;
foreach($guard as &$case){$case['steps'][1]['hold']=true;$case['steps'][2]['independent']=false;}
unset($case);
$check($build,!vp3_lesson_analyze_v1($guard)['proposals'],'Protect explicit approval gates');
$check($build,vp3_lesson_shape_v1($guard[0]['steps'])!==$key7,'Keep different approval policies separate');
$check($build,!isset($group['steps'][0]['recipient'])&&!isset($group['steps'][0]['message']),'Start from unassigned steps with blank instructions');
$reject($build,409,fn()=>$learn('approve',$snapshot,$target+['option'=>999]),'Reject invented strategies');
$reject($build,403,fn()=>$learn('approve',$snapshot,$target+['option'=>0,'confirmed'=>false]),'Require owner confirmation');

$test='Private experimentation';
$check($test,$options['parallel']['seconds']===6000,'Replay overlapping time across three examples');
$check($test,$options['timing']['affected']===2,'Replay how many deadlines would fit');
$check($test,$group['proposals'][0]['hits']===6&&$group['proposals'][0]['seconds']===0,'Report checklist coverage without invented time savings');
$check($test,!vp3_lesson_replay_v1($skipped[0],$options['collect'])['covered'],'Ignore skipped steps during replay');
$before=$tasks();$requests=$count('vp3_phone_information_v1');
$reject($test,409,fn()=>$learn('approve',$snapshots[1],$target+['option'=>0]),'Invalidate a preview after new evidence');
$declined=$learn('decline',$snapshot,$target);
$check($test,!$declined['groups'][0]['proposals']&&$declined['groups'][0]['retired']==='declined','Dismiss a suggestion');
$again=$learn('reconsider',$declined,$target);
$check($test,!empty($again['groups'][0]['proposals']),'Reopen suggestions only on request');
$accepted=$learn('approve',$again,$target+['option'=>0,'instruction'=>'forged']);
$active=$accepted['groups'][0]['active'];
$check($test,$active['instruction']===$group['proposals'][0]['instruction'],'Recompute approved instructions on the server');
$reject($test,409,fn()=>$learn('approve',$again,$target+['option'=>0]),'Block stale second-tab approval');
$check($test,$before===$tasks()&&$requests===$count('vp3_phone_information_v1'),'Replaying and approving create no assignments');

$cross='Cross-specialist learning';
$transfer=fn($which,$snap)=>$learn('transfer',$snap,$target+['target'=>$which]);
$reject($cross,409,fn()=>$transfer('tasks',$again),'Require a current approved plan');
$reject($cross,422,fn()=>$transfer('admin',$accepted),'Deny destinations outside the allowed set');
$reject($cross,403,fn()=>$transfer('tasks',$accepted),'Fail closed before specialist migration');
require_once dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';
if(!function_exists('subscription_schema_ready')){
    function subscription_schema_ready(?PDO $pdo=null):bool{return true;}
    function subscription_current_for_user_id(int $uid,?PDO $pdo=null,bool $lock=false):?array{return ['id'=>1,'package_id'=>1,'package_name'=>'Test'];}
    function subscription_current(?array $user=null):?array{return subscription_current_for_user_id(1);}
    function subscription_is_internal_admin(?array $user=null):bool{return false;}
}
$pdo->exec('CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE package_entitlements(package_id INT,capability_key VARCHAR(190),is_enabled INT,limit_value INT,metadata_json TEXT)');
$pdo->exec('CREATE TABLE user_entitlement_grants(id INT PRIMARY KEY,user_id INT,capability_key VARCHAR(190),is_enabled INT,limit_value INT,status VARCHAR(32),starts_at DATETIME,ends_at DATETIME)');
$pdo->exec("INSERT INTO package_entitlements VALUES (1,'main_ai.access',1,NULL,NULL),(1,'specialists.extra_slots',1,5,NULL)");
vp3_specialist_management_ensure_schema_v1($pdo);
$check($cross,str_contains($transfer('tasks',$accepted)['prompt'],'Draft a checklist'),'Build a Tasks & Lists checklist prompt');
$check($cross,str_contains($transfer('planning',$accepted)['prompt'],'project schedule'),'Build a scheduling prompt');
$check($cross,str_contains(vp3_lesson_prompt_v1('operator',$options['timing']),'27 hours'),'Adapt a time allowance to an Operator script');
$reject($cross,403,fn()=>$transfer('operator',$accepted),'Respect an unavailable specialist');
$prompt=$transfer('tasks',$accepted)['prompt'];
$check($cross,!preg_match('/Mike|Private|Inspection|Available tomorrow|46324|1927|repair budget/i',$prompt),'Share only the method without labels or people');
$check($cross,str_contains($prompt,'model number')&&str_contains($prompt,'available times'),'Preserve approved checklist detail');
$check($cross,$before===$tasks()&&$requests===$count('vp3_phone_information_v1')&&$learn()===$accepted,'Drafting is read-only');

$improve='Continuous improvement';
$registered=static function($active)use($baseline,$c){
    $data=$baseline();$data['steps'][0]['recipient']=$c;$data['lesson']=$active['receipt'];
    $data['steps'][0]['message'].=' '.$active['instruction'];
    return $data;
};
if(in_array('--decisions',$argv,true)){require __DIR__.'/phone-project-decisions-v1.php';return;}
$raw=$pdo->query('SELECT preferences FROM vp3_phone_project_learning_v1')->fetchColumn();
$check($improve,!preg_match('/Inspection|Private|Mike|Availability|\b(?:47287|1927)\b|'.preg_quote($id,'/').'/',$raw),'Store only bounded codes, references and digests');
$firstTrial=$registered($active);$wrong=$firstTrial;$wrong['steps'][0]['hold']=true;
ppd_check(learning_fixture_private_v1(json_decode($raw,true,32,JSON_THROW_ON_ERROR),$privateDevices),'Validate private markers in stored keys and values by field');
$reject($improve,409,fn()=>$op('project_start',$wrong),'A changed approval gate invalidates the trial');
$wrong=$firstTrial;$wrong['steps'][0]['message']='No checklist';
$reject($improve,409,fn()=>$op('project_start',$wrong),'A removed checklist cannot count as a trial');
ppd_check($tasks()===$before&&!$rows($wrong),'Invalid trials roll back all new steps');
$op('project_start',$firstTrial);
$check($improve,$op('project_start',$firstTrial)['replayed']&&$tasks()===$before+1,'Retry the same trial without duplicate requests');
$finish($firstTrial,false);
$result=$learn()['groups'][0]['active']['results'];
$check($improve,$result['good']===1&&$result['actual']!==null,'Measure actual results after owner completion');
$secondTrial=$registered($active);$op('project_start',$secondTrial);$finish($secondTrial);
$check($improve,$learn()['groups'][0]['active']['results']['streak']===1,'Keep the strategy available after one setback');
$thirdTrial=$registered($active);$op('project_start',$thirdTrial);$finish($thirdTrial);
$restored=$learn();
$check($improve,!$restored['groups'][0]['active']&&$restored['groups'][0]['retired']==='regression','Restore the standard method after two consecutive setbacks');
$reject($improve,409,fn()=>$op('project_start',$registered($active)),'Reject pre-rollback drafts');
require __DIR__.'/phone-improvements-v1.php';
$redo=$learn('reconsider',$learn(),$target);
$on=$learn('approve',$redo,$target+['option'=>0]);
$undo=$learn('undo',$on,$target);
$check($improve,$undo['groups'][0]['retired']==='undo'&&!$undo['groups'][0]['active'],'Undo an approval manually');
$redo=$learn('reconsider',$undo,$target);$on=$learn('approve',$redo,$target+['option'=>0]);
// Advance beyond the one-second boundary of the last trial.
sleep(1);
$paused=$learn('pause',$on);$resume=$learn('resume',$paused);
$check($improve,!$paused['groups']&&$paused['paused']&&!$resume['paused'],'Pause learning and explicitly resume');
ppd_check($resume['groups'][0]['active']!==null,'Earlier evidence survives a pause');
$live=$resume['groups'][0]['active'];
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0,revision=2 WHERE device_id=?',[$b['device_id']]);
$lost=$learn();
ppd_check(!$lost['count']&&$lost['groups'][0]['suspended']&&!$lost['groups'][0]['active'],'Withdrawal hides the method and removes every affected observation');
ppd_reject(409,fn()=>$transfer('tasks',$lost),'Cannot transfer a suspended method');
$different=$registered($live);$different['steps'][1]['recipient']=$scope;
ppd_reject(409,fn()=>$op('project_start',$different),'Cannot enroll a stale draft after withdrawal');
$cleared=$learn('forget',$lost);
ppd_check(!$cleared['groups']&&!$cleared['count']&&$tasks()===$before+12,'Forget strategies without deleting the original work');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=1,revision=1 WHERE device_id=?',[$b['device_id']]);
ppd_check(!$learn()['count'],'No relearning from pre-reset history');
ppd_check(count($counts)===6&&array_unique(array_values($counts))===[10],'Six suites with ten passing criteria each');
if(in_array('--samples',$argv,true)){
    echo 'SAMPLES='.json_encode(compact('snapshot','accepted','declined','paused','cleared','lost','restored','prompt'),JSON_THROW_ON_ERROR)."\n";
}
echo 'CRITERIA='.json_encode($scores,JSON_THROW_ON_ERROR)."\n";
echo 'PASS Project learning '.array_sum($counts).' criteria on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
