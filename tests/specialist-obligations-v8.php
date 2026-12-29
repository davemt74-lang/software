<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
function agent_runtime_v125_trace(string $event,array $detail):void
{
    if($event==='initiative.delivery_failed')throw new LogicException($event.json_encode($detail));
}
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require_once dirname(__DIR__).'/includes/agent-review-access-v8.php';
require_once dirname(__DIR__).'/includes/agent-review-decisions-v8.php';
require_once dirname(__DIR__).'/includes/agent-coordination-rules-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';
vp3_role_install_v3($pdo);
if(($argv[1]??'')==='--worker'){
    // Each process has its own PHP globals and connection. Only the disposable
    // database and the synchronization barrier are shared.
    $file=$argv[2]??'';
    if(!preg_match('/^vp3-initiative-scope-[a-zA-Z0-9]+$/D',$file))exit(65);
    $pdo=new InitiativeScopePDO('sqlite:'.sys_get_temp_dir().'/'.$file,null,null,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    foreach(['NOW','UTC_TIMESTAMP'] as $clock)$pdo->sqliteCreateFunction($clock,static fn()=>gmdate('Y-m-d H:i:s'));
    $pdo->sqliteCreateFunction('DATABASE',static fn()=>'main');
    $pdo->sqliteCreateFunction('IF',static fn($condition,$yes,$no)=>$condition?$yes:$no);
    echo "ready\n";fflush(STDOUT);fgets(STDIN);
    $saved=vp3_initiative_delivery_sweep_v1($pdo,4);
    echo $saved."\n";exit(0);
}
$binding=vp3_initiative_policy_v1($one,17);
$ev=vp3_initiative_evidence_v1($pdo,$one,new DateTimeImmutable(),agentId:17);
function request_work(bool $report,string $focus='Prepare the next step.',string $ref='calendar:event:1',string $tool='work.prepare_private'): array
{
    global $pdo,$one,$binding,$ev;
    return vp3_initiative_in_scope_v1($one,17,static function()use($pdo,$one,$binding,$ev,$focus,$report,$ref,$tool){
        $payload=['binding'=>$binding,'tool'=>$tool,'primary'=>$ref,'sources'=>[$ref=>$ev[$ref]['revision']],
            'canonical_sources'=>[],'capability_sources'=>vp3_initiative_capability_source_map_v1($ev,[$ref]),'focus'=>$focus,'report'=>$report];
        $hash=hash('sha256',json_encode([$binding,$tool,$ref,$payload['sources']],JSON_THROW_ON_ERROR));
        $pdo->beginTransaction();
        try{
            vp3_initiative_owner_lock_v1($pdo,$one);
            $queued=vp3_initiative_enqueue_v1($pdo,$one,'initiative.prepare',$payload,$hash,$run,$answer);
            $pdo->commit();
            return [$queued,$run,$answer];
        }catch(Throwable $error){$pdo->rollBack();throw $error;}
    });
}

function prepare_work_v8(int $run,string $text):void
{
    global $pdo,$one;
    $out=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
        static fn()=>json_encode(['draft'=>$text],JSON_THROW_ON_ERROR));
    scope_check($out['ok'],'Native execution succeeded for run '.$run);
}
if(defined('VP3_PHASE4_FIXTURE'))return;
$scope=vp3_role_scope_v3($one,$binding);
[$ok,$run]=request_work(false);
scope_check($ok&&$run>0,'First private calendar preparation admitted');
prepare_work_v8($run,'CONFIDENTIAL preparation. Do not share.');
$prior=vp3_review_proof_v8($pdo,$scope,$run);
$calendarReceipt=$prior['result'];
scope_check(vp3_review_calendar_draft_v8($calendarReceipt)&&isset($calendarReceipt['initiative_tool_result']['preparation_history_revision']),
    'An empty decision history is guarded on a calendar draft');
unset($calendarReceipt['initiative_tool_result']['preparation_history_revision']);
scope_check(vp3_review_calendar_draft_v8($calendarReceipt),'A pre-upgrade draft remains readable');
$calendarReceipt['initiative_tool_result']['preparation_history_revision']='invalid';
scope_check(!vp3_review_calendar_draft_v8($calendarReceipt),'Malformed history guards are rejected');
$calendarReceipt=$prior['result'];
$calendarReceipt['initiative_tool_result']['extra']='unexpected';
scope_check(!vp3_review_calendar_draft_v8($calendarReceipt),'Ancillary private data cannot be admitted to a summary');
scope_check(!scope_messages()&&$prior['result']['initiative_delivery']==='private','A private completion has no message');
scope_check(request_work(true)===[false,null,null]&&count(scope_runs(1,17,'initiative.prepare'))===1,
    'The same preparation can support an outstanding request without a repeat inference');
$identity=vp3_review_identity_v8($prior['goal']);
$duty=static fn()=>vp3_review_obligation_v8(db(),$scope,$identity);
scope_check($duty()['status']==='summary_due'&&!$duty()['message_id'],'Requested report remains open');
$pdo->exec('DELETE FROM agent_activity_state');
foreach(['decision'=>"BEFORE INSERT ON vp3_owner_decisions_v6",'chat'=>"BEFORE INSERT ON chat_messages",
    'link'=>"BEFORE UPDATE ON vp3_owner_decisions_v6",'summary'=>"BEFORE INSERT ON vp3_role_journal_v3 WHEN NEW.kind='summary'",
    'event'=>"BEFORE INSERT ON agent_workflow_events"] as $point=>$failure){
    $pdo->exec("CREATE TRIGGER crash_v8 $failure BEGIN SELECT RAISE(ABORT,'interrupted'); END");
    $failed=false;
    try{vp3_initiative_deliver_pending_v1($pdo,$one,17);}
    catch(PDOException $error){$failed=str_contains($error->getMessage(),'interrupted');}
    $pdo->exec('DROP TRIGGER crash_v8');
    scope_check($failed&&!scope_messages()&&$duty()['status']==='summary_due'&&!$duty()['message_id']
        &&!$pdo->query("SELECT COUNT(*) FROM vp3_owner_decisions_v6 WHERE run_id=$run")->fetchColumn(),
        'Interruption at '.$point.' preserves the request with no partial post or decision');
}
$workers=[];
foreach([1,2] as $n){
    $proc=proc_open([PHP_BINARY,'-d','allow_url_fopen=0',__FILE__,'--worker',basename($scopeFile)],
        [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    if(!is_resource($proc)||trim((string)fgets($pipes[1]))!=='ready')throw new RuntimeException('Worker did not start.');
    $workers[]=[$proc,$pipes];
}
foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
$total=0;
foreach($workers as [$proc,$pipes]){
    $reply=trim(stream_get_contents($pipes[1]));$err=stream_get_contents($pipes[2]);
    if(proc_close($proc)!==0||!in_array($reply,['0','1'],true))throw new RuntimeException($err.$reply);
    $total+=(int)$reply;
}
$mid=(int)$duty()['message_id'];
scope_check($total===1&&$mid&&count(scope_messages())===1&&$duty()['status']==='answered',
    'Two closed-Chat workers save one approved answer');
scope_check(request_work(true)===[false,null,$mid]&&!vp3_initiative_deliver_pending_v1($pdo,$one,17),
    'Open Chat replays the original answer without a second message');
$body=scope_messages()[0]['message'];
scope_check(str_contains($body,'Owner one launch')&&!str_contains($body,'CONFIDENTIAL')
    &&vp3_review_proof_v8($pdo,$scope,$run)['proof']===$prior['proof'],'Summary uses fresh evidence while the original receipt stays private');
$loaded=vp3_initiative_followthrough_load_v1($pdo,$one,scope_principal($one,17),170,$mid);
scope_check(!str_contains(json_encode($loaded['result']),'CONFIDENTIAL')&&$loaded['result']['initiative_draft']===$body,
    'Replies can see only the public summary');
$post=$pdo->query("SELECT * FROM chat_messages WHERE id=$mid")->fetch();
$ctx=json_decode($post['context_json'],true,32,JSON_THROW_ON_ERROR);
$feed=['agent_id'=>17,'conversation_id'=>170];
scope_check(vp3_review_push_v8($pdo,$one,$feed,$post,$ctx)!==null&&vp3_review_push_v8($pdo,$two,$feed,$post,$ctx)===null,
    'Only the authorized owner can receive the summary alert');
scope_check(vp3_owner_channels_v6($pdo,$scope,[$mid])[$mid]['work']==='verified',
    'Native decision, proof, scope and Chat receipt join on the saved message');


$decision=$ctx['owner_decision_id'];
$feedback=$pdo->prepare("UPDATE vp3_owner_decisions_v6 SET response=?,snooze_until=? WHERE decision_id=?");
foreach(['declined','dismissed','accepted','deferred'] as $choice){
    $feedback->execute([$choice,$choice==='deferred'?time()+600:0,$decision]);
    scope_check(vp3_review_push_v8($pdo,$one,$feed,$post,$ctx)===null,"An owner choice of $choice stops the pending alert");
}
$feedback->execute(['suggested',0,$decision]);
scope_check(vp3_review_push_v8($pdo,$one,$feed,$post,$ctx)!==null,'Restoring the decision rechecks the same proof');

[$fresh,$different]=request_work(true,'Prepare a different alternative.');
scope_check($fresh&&$different!==$run,'Changing the requested purpose admits different work on the same event');
prepare_work_v8($different,'A second approved alternative.');
$second=request_work(true,'Prepare a different alternative.');
scope_check(!$second[0]&&$second[2]>$mid&&count(scope_messages())===2,'Direct delivery and delayed summary have independently replayable IDs');
[, $failed]=request_work(false,'Check for another time.');
$pdo->exec("UPDATE agent_workflow_runs SET status='failed' WHERE id=$failed");
[$new,$replacement]=request_work(true,'Check for another time.');
scope_check($new&&$replacement>$failed&&request_work(true,'Check for another time.')===[false,null,null],
    'A terminal failure cannot satisfy the requested report or duplicate the replacement');
[, $old]=request_work(false,'Review travel time.');
prepare_work_v8($old,'An expired private preparation.');
$pdo->exec("UPDATE agent_workflow_runs SET completed_at='2001-01-01 00:00:00' WHERE id=$old");
[$new,$replacement]=request_work(true,'Review travel time.');
scope_check($new&&$replacement>$old,'Expired work is replaced before delivery');
[, $stale]=request_work(false,'Review attendees.');
prepare_work_v8($stale,'A stale private preparation.');
request_work(true,'Review attendees.');
$pdo->exec("UPDATE initiative_scope_calendar SET title='Revised owner launch' WHERE owner_id=1");
scope_check(!vp3_initiative_deliver_pending_v1($pdo,$one,17)&&count(scope_messages())===2
    &&$pdo->query("SELECT status FROM vp3_role_journal_v3 WHERE run_id=$stale AND kind='obligation'")->fetchColumn()==='withdrawn'
    &&vp3_review_push_v8($pdo,$one,$feed,$post,$ctx)===null,
    'A revised event withdraws the dependent summary and its old alert');
$ev=vp3_initiative_evidence_v1($pdo,$one,new DateTimeImmutable(),agentId:17);
scope_check(request_work(true)[0],'An updated event is a new evidence revision');
[, $pending]=request_work(false,'Review for tomorrow.');
request_work(true,'Review for tomorrow.');
prepare_work_v8($pending,'Private draft from an in-progress assignment.');
scope_check(vp3_initiative_deliver_pending_v1($pdo,$one,17)&&count(scope_messages())===3,
    'A request made while preparing survives completion of the private job');
[, $unproven]=request_work(false,'Review action items.');
prepare_work_v8($unproven,'Private proof mismatch.');
request_work(true,'Review action items.');
$pdo->exec("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=$unproven");
scope_check(!vp3_initiative_deliver_pending_v1($pdo,$one,17)&&count(scope_messages())===3,'Mismatched attempt proof never authorizes a summary');

// Late arrivals must remain individually addressable even when a newer receipt was consumed first.
$access=vp3_specialist_cycle_access_v1($pdo,$one);
$epoch=vp3_role_epoch_v3($one,'tasks',$access['tasks']);
$native=[];$keys=[];$now=time();
foreach([1,3,2] as $index){
    $digest=hash('sha256','revision-'.$index);
    $native[$digest]=['specialist'=>'tasks','summary'=>'DO NOT PERSIST'];
    $keys[$index]=vp3_role_record_v3($pdo,$scope,'tasks','report',$digest,$epoch,$digest,'verified',1,
        $now-10+$index,$now,$now+86400);
    foreach(['ob1','mind'] as $reader){
        $batch=vp3_role_select_v3($pdo,$one,$binding,$native,['tasks'=>$epoch],$reader);
        scope_check($batch===[$digest=>$keys[$index]],"$reader sees only revision $index");
        vp3_role_accept_v3($pdo,$scope,array_values($batch),$reader,$now,911);
        scope_check(!vp3_role_select_v3($pdo,$one,$binding,$native,['tasks'=>$epoch],$reader),"$reader consumes revision $index once");
    }
}
$independent=array_key_first($native);
$partial=['report_keys'=>[$independent=>$native[$independent]],'coverage'=>['tasks'=>'limited']];
vp3_role_stage_v3($pdo,$one,$binding,$partial,$now);
$status=static fn()=>db()->query("SELECT entry_key,status FROM vp3_role_journal_v3 WHERE kind='report'")->fetchAll(PDO::FETCH_KEY_PAIR);
scope_check($status()[$keys[2]]==='verified','A partial scan does not revoke an omitted fact');
$partial['coverage']['tasks']='complete';
vp3_role_stage_v3($pdo,$one,$binding,$partial,$now);
scope_check($status()[$keys[2]]==='withdrawn'&&$status()[$keys[1]]==='verified','An authoritative withdrawal leaves independent evidence intact');
vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>[],'coverage'=>[]],$now+8*86400);
scope_check(!$status()&&$duty()['message_id']==$mid,'Expiring inspection evidence cannot erase or reopen a completed answer');
echo "SPECIALIST_OBLIGATIONS_V8=PASS ($checks checks)\n";
