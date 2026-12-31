<?php
declare(strict_types=1);

define('VP3_BRAINSTORM_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-initiative-brainstorm-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-brainstorm-specialist-v1.php';
$creativeStart=$checks;
// The reusable fixture may have discovered independent creative work while
// proving other executors. Cancel only those synthetic jobs before this section.
foreach(canvas_pipeline_runs('initiative.prepare') as $prior){
    if((json_decode($prior['goal'],true)['tool']??null)==='brainstorm.explore'){
        $pdo->prepare("UPDATE agent_workflow_runs SET status='cancelled' WHERE id=?")->execute([$prior['id']]);
    }
}

$binding=vp3_initiative_policy_v1($owner,7);
require_once dirname(__DIR__).'/includes/specialist-events-v1.php';
vp3_specialist_events_install_v1($pdo);
$pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_controls_v1(owner_user_id INT NOT NULL,agent_scope_id BIGINT NOT NULL,
    kind VARCHAR(12) NOT NULL,record_id BIGINT NOT NULL,priority_rating INT NOT NULL DEFAULT 5,archived_at VARCHAR(20),
    revision INT NOT NULL DEFAULT 1,updated_at VARCHAR(20) NOT NULL,PRIMARY KEY(owner_user_id,agent_scope_id,kind,record_id))");
$pdo->prepare("INSERT INTO agent_task_controls_v1(owner_user_id,agent_scope_id,kind,record_id,priority_rating,updated_at)
    VALUES(1,7,'task',11001,10,?)")->execute([gmdate('Y-m-d H:i:s')]);
$pdo->prepare("UPDATE agent_memory_items SET metadata_json=JSON_SET(metadata_json,'$.due_at',?) WHERE id=11001")
    ->execute([gmdate('Y-m-d H:i:s',time()+2700)]);
$snapshot=vp3_initiative_in_scope_v1($owner,7,static fn()=>vp3_brainstorm_snapshot_v1(db(),$GLOBALS['owner'],$GLOBALS['binding']));
$catalog=vp3_initiative_specialist_catalog_v1([]);
canvas_pipeline_check(array_keys($snapshot['briefs'])===array_values(array_diff(array_keys($snapshot['briefs']),['ob1','brainstorm']))
    &&count($snapshot['briefs'])===count($catalog)-2,
    'Every registered domain specialist has a permitted brief or an explicit context gap');
canvas_pipeline_check(isset($snapshot['briefs']['image-generator'],$snapshot['briefs']['coding'],$snapshot['briefs']['media'],
    $snapshot['briefs']['operator'],$snapshot['briefs']['transcripts']),
    'Creative, media, communication and operational specialists participate in the same input contract');
$ref=vp3_brainstorm_ref_v1($owner,$binding);
$ideaRef=array_key_first(array_filter($snapshot['evidence'],static fn(array $source):bool=>in_array($source['kind'],['task','open_task'],true)));
canvas_pipeline_check($ideaRef!==null,'The real private task adapters supply current source-backed creative context');
$beforeMessages=canvas_pipeline_count('chat_messages');
$beforeRuns=count(canvas_pipeline_runs('initiative.prepare'));
vp3_initiative_in_scope_v1($owner,7,static function()use($owner,$binding):void{
    $lanes=[];
    foreach(VP3_INITIATIVE_OPPORTUNITY_LANES_V1 as $lane){
        if($lane!=='brainstorm')$lanes[$lane]=['checked_at'=>time(),'state'=>'no_opportunity'];
    }
    vp3_initiative_opportunity_save_v1($owner,$binding,$lanes);
    vp3_initiative_schedule_opportunities_v1(db(),$owner,$binding);
});
canvas_pipeline_check(count(canvas_pipeline_runs('initiative.prepare'))===$beforeRuns+1,
    'The creative specialist receives a canonical private assignment in the existing workflow engine');
$runs=canvas_pipeline_runs('initiative.prepare');$run=(int)end($runs)['id'];
$row=agent_workflow_row_v1400($pdo,1,$run);
canvas_pipeline_check(vp3_initiative_runtime_job_specialist_v1($row)==='brainstorm'
    &&json_decode($row['goal'],true)['sources']===[$ref=>$snapshot['revision']],
    'The saved Brainstorming job has its own identity and stores hashes rather than copied briefs');
canvas_pipeline_check(vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='already_handled',
    'Unchanged context does not enqueue another creative assignment');
$calls=0;
$model=static function(string $prompt,string $protocol)use(&$calls,$ideaRef):string{
    ++$calls;$packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
    canvas_pipeline_check($protocol==='vp3.initiative-plan.v1'&&$packet['role']==='brainstorm'
        &&$packet['budget']['max_jobs']===0&&$packet['budget']['max_opportunities']===3&&!db()->inTransaction(),
        'Brainstorming receives its bounded creative role outside database locks');
    canvas_pipeline_check(isset($packet['specialists']['image-generator'],$packet['specialists']['media'])
        &&!str_contains($prompt,'brainstorm_context'),
        'The worker receives specialist briefs without a recursive supervisor or creative snapshot');
    $main=defined('VP3_IMAGE_OPPORTUNITY_FIXTURE')
        ?['tool'=>'image.prepare','objective'=>'Prepare one original illustrative concept representing the Songbird and Spacebrains stem files that need relinking, as a private visual prompt for review.',
          'rationale'=>'Both production findings share a clear theme of missing files.']
        :['tool'=>'work.prepare_private','objective'=>'Review the launch schedule risk for the reusable preparation workflow',
          'rationale'=>'Check whether preparing the equipment early will protect the launch deadline.'];
    return json_encode(['jobs'=>[],'opportunities'=>[$main+['primary'=>$ideaRef,'refs'=>[$ideaRef]],
        ['tool'=>'work.prepare_private','primary'=>$ideaRef,'refs'=>[$ideaRef],
            'objective'=>'Design a cover for the launch','rationale'=>'This is a separate visual alternative for the same preparation.'],
        ['tool'=>'work.prepare_private','primary'=>$ideaRef,'refs'=>[$ideaRef],
            'objective'=>'Create launch cover artwork','rationale'=>'Equivalent wording should not cause another suggestion.']]],JSON_THROW_ON_ERROR);
};
// A crashed worker claimed the fresh brief and never produced a result.
require_once dirname(__DIR__).'/includes/agent-initiative-response-v1.php';
// Reproduce the deployed action policy, including on the minimal SQLite schema.
$pdo->exec("UPDATE agent_workflow_actions SET max_attempts=3 WHERE run_id=$run");
$lost=canvas_pipeline_claim($run);
$retryRows=static fn()=>array_values(array_filter(vp3_response_brief_candidates_v1(db()),
    static fn($row)=>(int)$row['id']===$run));
canvas_pipeline_check(!$retryRows(),'A live private lease is never a retry candidate');
$pdo->exec("UPDATE agent_workflow_runs SET lease_expires_at='2001-01-01 00:00:00' WHERE id=$run");
$old=$retryRows()[0];
canvas_pipeline_check(!vp3_response_brief_retry_v1($pdo,['id'=>2],$old)&&count($retryRows())===1,'Another owner cannot recover a brief');
canvas_pipeline_check(!vp3_response_brief_retry_v1($pdo,$owner,$old)&&!$retryRows()
    &&!agent_worker_cloud_active_row_v1910($pdo,$owner,$lost),'A lost lease returns to backoff without authorizing the old worker');
$briefStatus=static function(array $policy)use($pdo,$run):?array{
    $proof=vp3_response_checkpoint_v1($pdo,1,7,$policy,time());
    return array_column($proof,null,'run_id')[$run]??null;
};
$waiting=$briefStatus($binding);
canvas_pipeline_check(($waiting['retry']??null)==='lease_expired'&&!$waiting['receipt']&&isset($waiting['due_at']),
    'A stalled dashboard gets the actual pending retry and its deadline');
canvas_pipeline_check(!$briefStatus(['conversation_id'=>9999]+$binding),'Another Chat cannot see the retry');
$pdo->exec("UPDATE agent_workflow_runs SET next_attempt_at='2001-01-01 00:00:00' WHERE id=$run");
canvas_pipeline_check(count($retryRows())===1,'The recovered lease is discoverable once the run deadline passes');
$due=$retryRows()[0];
canvas_pipeline_check(!vp3_response_brief_retry_v1($pdo,$owner,$due),'The separate action deadline still applies');
$pdo->exec("UPDATE agent_workflow_actions SET available_at='2001-01-01 00:00:00' WHERE run_id=$run");
$retry=vp3_response_brief_retry_v1($pdo,$owner,$due);
canvas_pipeline_check($retry&&$retry[3]===$run&&$retry[1]===$binding,'A due retry targets the exact original private Chat');
$reclaimed=canvas_pipeline_claim($run);
canvas_pipeline_check(!vp3_response_brief_retry_v1($pdo,$owner,$due)&&!$retryRows(),'An overlapping worker cannot claim again');
// Force a conflict after the private result was prepared. The same
// approved input must survive without another model request or lease.
$injectSaveConflict=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
if($injectSaveConflict){
    $saveAttempts=0;
    $pdo->sqliteCreateFunction('brainstorm_conflict',static function()use(&$saveAttempts):int{
        if(++$saveAttempts<=2){
            $e=new PDOException('Fixture rollback');
            $e->errorInfo=['40001',1213,'fixture'];throw $e;
        }
        return 1;
    });
    $pdo->exec("CREATE TEMP TRIGGER brainstorm_conflict BEFORE UPDATE OF status ON agent_workflow_runs
        WHEN NEW.id=$run AND NEW.status='completed' BEGIN SELECT brainstorm_conflict(); END");
}
$result=vp3_initiative_execute_v1($pdo,$owner,$reclaimed,$model,null,false);
if($injectSaveConflict){
    $pdo->exec('DROP TRIGGER brainstorm_conflict');
    canvas_pipeline_check($saveAttempts===3&&$calls===1&&$result['ok']
        &&(int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_receipts WHERE run_id=$run")->fetchColumn()===1,
        'Two save conflicts preserve a single Brainstorm model call and one private receipt');
    canvas_pipeline_check(vp3_initiative_committed_v1($pdo,$owner,$reclaimed,$result['receipt'])
        &&!vp3_initiative_committed_v1($pdo,['id'=>2],$reclaimed,$result['receipt'])
        &&!vp3_initiative_committed_v1($pdo,$owner,$reclaimed,['receipt_id'=>999999]),
        'Only the exact completed owner and attempt can confirm a lost commit response');
}
canvas_pipeline_check(!$retryRows()&&$calls===1,'Recovered private work finishes once and leaves the retry queue');
canvas_pipeline_check($result['ok']&&$calls===1,'One leased creative assignment commits one verified report');
$finished=$briefStatus($binding);
canvas_pipeline_check(($finished['delivery']??null)==='private'&&$finished['receipt']&&!isset($finished['retry'])
    &&!isset($finished['goal'])&&!isset($finished['result_json']),'DDD verifies a single private result without exposing its contents');
$saved=canvas_pipeline_result($run);
canvas_pipeline_check(($saved['initiative_tool_result']['output']['type']??null)==='initiative_brainstorm_report'
    &&$saved['initiative_delivery']==='private'&&canvas_pipeline_count('chat_messages')===$beforeMessages,
    'Brainstorming returns ideas privately without posting every thought in Chat or executing an idea');
$authority=[];
$reports=vp3_initiative_specialist_reports_v1($pdo,$owner,$binding,$snapshot['evidence'],$authority);
$creative=array_values(array_filter($reports,static fn(array $report):bool=>$report['specialist']==='brainstorm'));
canvas_pipeline_check(count($creative)===1&&$creative[0]['ideas'][0]['primary']===$ideaRef
    &&$authority['brainstorm']['run_id']===$run,
    'OB1 receives the same receipt-verified ideas with the exact original source references');
require_once dirname(__DIR__).'/includes/agent-opportunity-board.php';
$track=['owner_user_id'=>1,'lyrics'=>"Midnight waves\non the shore"];
$lyrics=vp3_initiative_recording_lyrics($track,1);
canvas_pipeline_check($lyrics==='Midnight waves on the shore'&&vp3_initiative_recording_lyrics($track,2)==='',
    'The recording adapter supplies bounded lyrics only for the owner of that exact track');
$play='media-image:music:45';$place='saved-place:'.str_repeat('a',32);
$music=['ref'=>$play,'kind'=>'media_image_play','title'=>'Evergreen','revision'=>str_repeat('b',64),'specialist'=>'media',
    'visual_context'=>['music'=>true,'album'=>'Rehearsal','lyric_excerpt'=>$lyrics]];
$location=['ref'=>$place,'kind'=>'saved_place','title'=>'The stage','specialist'=>'location','revision'=>str_repeat('c',64)];
$cover=vp3_initiative_image_prepare_v1(['primary'=>$play,'refs'=>[$play],'focus'=>'Consider artwork','assess_visual_opportunity'=>true],
    [$play=>$music],static function(string $json)use($lyrics):string{
        $input=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
        canvas_pipeline_check($input['response_kind']==='proactive_image_concept'&&$input['evidence'][0]['lyric_excerpt']===$lyrics,
            'A single recording goes through creative review with the exact lyrics');
        return json_encode(['purpose'=>'Translate the midnight shore lyric into a cover for this recording.',
            'draft'=>'A moonlit tideline etched into a sleeve of dark blue glass.']);
    });
canvas_pipeline_check($cover['output']['prompt']==='A moonlit tideline etched into a sleeve of dark blue glass.',
    'The model chooses the cover composition');
$concept=vp3_initiative_image_prepare_v1(['primary'=>$play,'refs'=>[$play,$place],'focus'=>'Design cover artwork'],
    [$play=>$music,$place=>$location],static function(string $json)use($lyrics):string{
        $input=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
        canvas_pipeline_check($input['evidence'][0]['lyric_excerpt']===$lyrics&&$input['evidence'][0]['album']==='Rehearsal'
            &&$input['evidence'][1]['title']==='The stage','The concept worker receives the exact lyrics, album and selected place together');
        return json_encode(['draft'=>'A square cover illustration with indigo water surrounding a solitary amber stage.']);
    });
canvas_pipeline_check(count($concept['output']['source_revisions'])===2&&$concept['output']['media']['service']==='music',
    'The written concept binds both contributors and retains its verified playback identity');
$chat=$binding['conversation_id'];
$board=vp3_opportunity_board($pdo,$owner,7,$chat);
$covers=array_values(array_filter($board['items'],static fn($item)=>str_contains($item['objective'],'cover')));
canvas_pipeline_check(count($covers)===1&&$covers[0]['priority']==='low','Two wordings of one cover collapse without inheriting the high priority of the underlying task');
$cover=$covers[0];
vp3_opportunity_action($pdo,$owner,7,$chat,['action'=>'dismiss','id'=>$cover['id'],'revision'=>$cover['revision']]);
$board=vp3_opportunity_board($pdo,$owner,7,$chat);
canvas_pipeline_check(!in_array($cover['id'],array_column($board['items'],'id'),true),'A saved dismissal survives the next board read');
$idea=array_values(array_filter($board['items'],static fn($item)=>$item['objective']===$creative[0]['ideas'][0]['objective']))[0]??null;
canvas_pipeline_check($idea!==null&&$idea['sources']&&$idea['contributors'],'Opportunities includes the verified creative result and its contributors');
canvas_pipeline_check(!isset(vp3_opportunity_public_board($board)['items'][0]['work']),'Public projection keeps the internal queue payload private');
canvas_pipeline_check($idea['priority']==='high'&&$idea['id']!==$cover['id']&&$idea['revision']!==$cover['revision'],'The actionable task keeps the priority the owner set');
vp3_opportunity_announce($pdo,$owner,$binding);
vp3_opportunity_announce($pdo,$owner,$binding);
canvas_pipeline_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_specialist_events_v1 WHERE kind='opportunity'")->fetchColumn()===1,
    'Repeated scans enqueue a single high-priority announcement');
$pdo->exec('CREATE TABLE IF NOT EXISTS agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER UNIQUE)');
$pdo->exec('DELETE FROM agent_main_feeds_v1');
$pdo->exec('INSERT INTO agent_main_feeds_v1 VALUES(1,9999)');
$blocked=vp3_specialist_events_drain_v1($pdo,10);
canvas_pipeline_check($blocked['retry']===1&&!(int)$pdo->query("SELECT message_id FROM vp3_specialist_events_v1 WHERE kind='opportunity'")->fetchColumn(),
    'An unverified Main Feed leaves the original opportunity pending');
$pdo->prepare('UPDATE agent_main_feeds_v1 SET conversation_id=? WHERE owner_user_id=1')->execute([$chat]);
$pdo->exec("UPDATE vp3_specialist_events_v1 SET next_epoch=0 WHERE kind='opportunity'");
$stats=vp3_specialist_events_drain_v1($pdo,10);
$event=$pdo->query("SELECT * FROM vp3_specialist_events_v1 WHERE kind='opportunity'")->fetch(PDO::FETCH_ASSOC);
$post=$pdo->query('SELECT * FROM chat_messages WHERE id='.(int)$event['message_id'])->fetch(PDO::FETCH_ASSOC);
canvas_pipeline_check($stats['posted']===1&&$post&&str_contains(vp3_specialist_event_history_v1($pdo,$owner,7,$chat,$post,
    json_decode($post['context_json'],true)),$idea['objective']),'The worker delivers one verified opportunity in the correct private Chat');
if(defined('VP3_IMAGE_OPPORTUNITY_FIXTURE'))return;
$ownerRow=vp3_owner_lookup_v6($pdo,vp3_role_scope_v3($owner,$binding),vp3_owner_event_id_v6($event));
canvas_pipeline_check($ownerRow['report_id']===vp3_owner_opportunity_ref_v6($idea)
    &&(int)$ownerRow['message_id']===(int)$post['id'],'A posted opportunity carries the exact evidence revision');
require_once dirname(__DIR__).'/includes/agent-owner-experience-v6.php';
$ownerScope=vp3_role_scope_v3($owner,$binding);
$feedback=static fn($action,$version)=>vp3_initiative_in_scope_v1($owner,7,
    static fn()=>vp3_owner_change_v6($pdo,$owner,['agent_id'=>7,'conversation_id'=>$chat,'revision'=>$binding['revision'],
        'decision_id'=>$ownerRow['decision_id'],'version'=>$version,'action'=>$action]));
$version=$feedback('decline',(int)$ownerRow['version_no']);
$newRef=vp3_owner_opportunity_ref_v6(array_replace($idea,['revision'=>'later']));
$later=vp3_owner_record_v6($pdo,$ownerScope,'brainstorm','opportunity',$newRef,$idea['id'],$ownerRow['authority'],
    'opportunity','high',time(),time()+3600);
$other=vp3_owner_record_v6($pdo,$ownerScope,'brainstorm','opportunity',hash('sha256','unrelated'),'unrelated',
    $ownerRow['authority'],'opportunity','high',time(),time()+3600);
canvas_pipeline_check(vp3_owner_gate_v6($pdo,$ownerScope,$later,time())==='prior_decline'
    &&vp3_owner_gate_v6($pdo,$ownerScope,$other,time())==='','A declined offer holds its next revision and leaves unrelated work available');
$feedback('forget',$version);
canvas_pipeline_check(vp3_owner_gate_v6($pdo,$ownerScope,$later,time())===''
    &&!(int)$pdo->query('SELECT COUNT(*) FROM vp3_owner_feedback_v6')->fetchColumn(),'Forgetting a choice removes retained feedback and restores eligibility');
$beforeMessages++;
vp3_opportunity_action($pdo,$owner,7,$chat,['action'=>'alerts','enabled'=>false]);
canvas_pipeline_check(!vp3_opportunity_board($pdo,$owner,7,$chat)['alerts']&&vp3_opportunity_digest($pdo,$owner,7,$chat)===[],
    'Owner can silence opportunity announcements while keeping the opportunity visible');
vp3_opportunity_action($pdo,$owner,7,$chat,['action'=>'revisit','id'=>$idea['id'],'revision'=>$idea['revision']]);
canvas_pipeline_check(!in_array($idea['id'],array_column(vp3_opportunity_board($pdo,$owner,7,$chat)['items'],'id'),true),
    'Wait for a change suppresses the exact current opportunity');
canvas_pipeline_check(vp3_owner_rows_v6($pdo,$ownerScope,time(),$ownerRow['decision_id'])===[],
    'The native revisit control removes the same revision from owner review');
$conflict=false;
try{vp3_opportunity_action($pdo,$owner,7,$chat,['action'=>'dismiss','id'=>$idea['id'],'revision'=>$idea['revision']]);}
catch(RuntimeException $error){$conflict=$error->getCode()===409;}
canvas_pipeline_check($conflict,'A stale review cannot dismiss a different opportunity');
require_once dirname(__DIR__).'/includes/agent-specialist-invitations-v1.php';
$invitationReports=vp3_specialist_invitation_reports_v1($pdo,vp3_agent_activity_scope_v1($pdo,$owner,7,(int)$binding['conversation_id']),$binding);
canvas_pipeline_check(count(array_filter($invitationReports,static fn(array $row):bool=>$row['family']==='brainstorm'
    &&$row['key']===$authority['brainstorm']['key']))===1
    &&vp3_specialist_invitation_connection_v1('Reusable preparation workflow',$invitationReports)!==null,
    'Invitations reuse the exact current verified Brainstorming idea only for related topics');
$q=$pdo->prepare('SELECT id,result_json FROM agent_workflow_receipts WHERE run_id=? ORDER BY id DESC LIMIT 1');
$q->execute([$run]);$receipt=$q->fetch(PDO::FETCH_ASSOC);
$pdo->prepare('UPDATE agent_workflow_receipts SET result_json=? WHERE id=?')->execute([$receipt['result_json'].' ',$receipt['id']]);
canvas_pipeline_check(vp3_brainstorm_report_v1($pdo,$owner,$binding)===null,
    'A byte-mismatched receipt cannot become an OB1 input under MySQL text collation');
$pdo->prepare('UPDATE agent_workflow_receipts SET result_json=? WHERE id=?')->execute([$receipt['result_json'],$receipt['id']]);
vp3_initiative_specialist_reports_current_v1($pdo,$owner,$binding,$authority);
// Exercise the actual supervising assessment, not only a report-reader unit.
$planGoal=['binding'=>$binding,'sources'=>array_column($snapshot['evidence'],'revision','ref'),
    'canonical_sources'=>array_column($snapshot['evidence'],'revision','ref')];
vp3_initiative_enqueue_v1($pdo,$owner,'initiative.plan',$planGoal,hash('sha256','creative-to-supervisor-regression'));
$plans=canvas_pipeline_runs('initiative.plan');$supervisor=(int)end($plans)['id'];
$review=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($supervisor),
    static function(string $prompt,string $protocol)use($ideaRef):string{
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        $ideas=array_values(array_filter($packet['specialist_reports']??[],static fn(array $report):bool=>$report['specialist']==='brainstorm'));
        canvas_pipeline_check($protocol==='vp3.initiative-plan.v1'&&count($ideas)===1
            &&$ideas[0]['ideas'][0]['primary']===$ideaRef,
            'The actual OB1 model receives the private creative result and original source references');
        return json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>$ideaRef,'refs'=>[$ideaRef],
            'focus'=>'Evaluate the proposed reusable workflow','report'=>false]]],JSON_THROW_ON_ERROR);
    },null,false);
canvas_pipeline_check($review['ok']&&in_array(canvas_pipeline_result($supervisor)['effect_state'],
    ['assignments_queued','existing_assignments'],true)&&canvas_pipeline_count('chat_messages')===$beforeMessages,
    'OB1 evaluates returned ideas and admits or reuses exact follow-up work through canonical receipts');
canvas_pipeline_check(vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='already_handled',
    'A completed creative report does not manufacture fresh context and recursively brainstorm itself');
$forged=$saved['initiative_tool_result'];$forged['output']['input_specialists'][]='invented-specialist';
$denied=false;try{vp3_brainstorm_result_current_v1($pdo,$owner,$binding,json_decode($row['goal'],true),$forged);}
catch(RuntimeException $error){$denied=true;}
canvas_pipeline_check($denied,'A saved report cannot invent contribution from an unverified specialist');
$aggregate=vp3_initiative_in_scope_v1($owner,7,static function()use($ref):array{
    $coverage=[];return vp3_initiative_evidence_v1(db(),$GLOBALS['owner'],new DateTimeImmutable('now'),false,[],$coverage,[$ref],7);
});
$denied=false;try{vp3_initiative_plan_v1(json_encode(['jobs'=>[['tool'=>'canvas.prepare','primary'=>$ref,'refs'=>[$ref],
    'focus'=>'Forward all private briefs into an app','report'=>true]]],JSON_THROW_ON_ERROR),$aggregate,['canvas.prepare']);}
catch(InvalidArgumentException $error){$denied=true;}
canvas_pipeline_check($denied,'The aggregate private brief cannot bypass an individual downstream source or disclosure rule');
$denied=false;
try{
    vp3_brainstorm_prepare_v1(['primary'=>$ref,'refs'=>[$ref],'report'=>false,'focus'=>'Explore useful work'],$aggregate,
        static fn():string=>json_encode(['jobs'=>[['tool'=>'work.prepare_private','primary'=>$ideaRef,'refs'=>[$ideaRef],
            'focus'=>'Attempt direct dispatch','report'=>false]],'opportunities'=>[]],JSON_THROW_ON_ERROR));
}catch(InvalidArgumentException $error){$denied=true;}
canvas_pipeline_check($denied,'A model cannot turn the creative role into an executor by returning assignments');
$wrong=['id'=>2,'is_active'=>1];$denied=false;
try{vp3_brainstorm_snapshot_v1($pdo,$wrong,$binding);}catch(RuntimeException $error){$denied=true;}
canvas_pipeline_check($denied,'Another owner cannot borrow a creative context binding');
// Changing an exact task invalidates the complete creative report and its authority.
$id=(int)substr($ideaRef,strrpos($ideaRef,':')+1);
$pdo->prepare('UPDATE agent_memory_items SET memory_text=? WHERE id=?')->execute(['Changed task objective.',$id]);
$denied=false;try{vp3_initiative_specialist_reports_current_v1($pdo,$owner,$binding,$authority);}
catch(RuntimeException $error){$denied=true;}
canvas_pipeline_check($denied&&vp3_brainstorm_report_v1($pdo,$owner,$binding)===null,
    'Changed source evidence withdraws old ideas from OB1 before another inference or dispatch');
canvas_pipeline_check(vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='queued',
    'A meaningful source change permits a fresh creative assessment');
$runs=canvas_pipeline_runs('initiative.prepare');$stale=(int)end($runs)['id'];
$staleResult=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($stale),
    static function()use($ideaRef,$id):string{
        db()->prepare('UPDATE agent_memory_items SET memory_text=? WHERE id=?')->execute(['Changed during creative inference.',$id]);
        return json_encode(['jobs'=>[],'opportunities'=>[['tool'=>'work.prepare_private','primary'=>$ideaRef,'refs'=>[$ideaRef],
            'objective'=>'Never commit this stale idea','rationale'=>'This result was prepared from superseded context.']]],JSON_THROW_ON_ERROR);
    },null,false);
$q=$pdo->prepare('SELECT result_json FROM agent_workflow_actions WHERE run_id=?');$q->execute([$stale]);
canvas_pipeline_check(!$staleResult['ok']&&!str_contains((string)$q->fetchColumn(),
    'Never commit this stale idea'),'A mid-inference source change cannot persist or dispatch a stale creative idea');
canvas_pipeline_check(!isset($staleResult['receipt']['replacement_run_id']),'a change after inference never invites a second model call');
canvas_pipeline_check(($staleResult['receipt']['source_refresh']??'')==='queued',
    'changed private context queues a new snapshot after rejecting the stale result');
$next=canvas_pipeline_runs('initiative.prepare');$fresh=end($next);
$replacement=json_decode($fresh['goal'],true,32,JSON_THROW_ON_ERROR);
canvas_pipeline_check($fresh['id']>$stale&&($replacement['brainstorm_rebuild']??0)===1&&$replacement['report']===false
    &&($replacement['replaces_run_id']??null)===$stale
    &&vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='already_handled','one private replacement per revision');
foreach([2,3] as $depth){
    $pdo->prepare('UPDATE agent_memory_items SET memory_text=? WHERE id=?')->execute(['Changed again '.$depth,$id]);
    $paid=false;
    $retry=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim((int)$fresh['id']),
        static function()use(&$paid):string{$paid=true;return '{}';},null,false);
    canvas_pipeline_check(!$paid&&!$retry['ok']&&($retry['receipt']['source_refresh']??null)===($depth===2?'queued':'held_for_new_brief'),
        'stale inputs detected before inference, at most two automatic replacements');
    $next=canvas_pipeline_runs('initiative.prepare');$fresh=end($next);
}
$clock=vp3_brainstorm_progress_v5($pdo,$owner,$binding,time());
canvas_pipeline_check($clock['state']==='held_for_new_brief'&&$clock['replacement_count']===2
    &&vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='held_for_new_brief'
    &&count(canvas_pipeline_runs('initiative.prepare'))===count($next),
    'the next ordinary sweep preserves the explicit hold instead of opening a fresh retry chain');
$pdo->prepare('UPDATE agent_memory_items SET memory_text=? WHERE id=?')->execute(['A different source after the hold.',$id]);
canvas_pipeline_check(vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='queued'
    &&vp3_brainstorm_schedule_v1($pdo,$owner,$binding)==='already_handled','a changed brief releases exactly one successor');
$updated=canvas_pipeline_runs('initiative.prepare');$scheduled=end($updated);
$pdo->prepare('UPDATE agent_workflow_runs SET created_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',time()-54),$scheduled['id']]);
$clock=vp3_brainstorm_progress_v5($pdo,$owner,$binding,time());
canvas_pipeline_check(is_int($clock['queued_seconds'])&&$clock['queued_seconds']>=54&&array_key_exists('oldest_dated_source_seconds',$clock)
    &&vp3_brainstorm_clock_v5(['reports'=>[['checked_at'=>gmdate(DATE_ATOM,time()-900)]],'evidence'=>[]],time())['oldest_dated_source']<=time()-900,
    'time waiting in the queue is distinct from the age of the dated evidence');
echo 'INITIATIVE_BRAINSTORM_SPECIALIST=PASS ('.($checks-$creativeStart).' cases)'.PHP_EOL;
