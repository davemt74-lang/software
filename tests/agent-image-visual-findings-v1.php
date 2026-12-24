<?php
declare(strict_types=1);

define('VP3_COORDINATION_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-coordination-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-media-image-schedule-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-visual-findings-v1.php';
require_once dirname(__DIR__).'/includes/participant-creative-images-v1.php';

function get_tracks(): array { return []; }
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$policy=vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null)['initiative_policy'];
coordination_fixture_rule($pdo,$owner,'media','image_concept','watch');
coordination_fixture_prepare_office($pdo,$owner,'task:601',true);
$ref='visual-idea:tasks:specialist:office:task:601';
$onlyTask=static fn()=>vp3_visual_finding($pdo,$owner,$policy,$now,[$ref]);
$task=$onlyTask()[$ref]??null;
canvas_pipeline_check($task!==null&&$task['subject']==='Confirm vendor delivery before rehearsal',
    'a completed Tasks report supplies the actual task subject with no music or YouTube history');
canvas_pipeline_check(vp3_initiative_schedule_media_images_v1($pdo,$owner,$policy,$now)==='no_opportunity',
    'Watch keeps a verified report from scheduling a written concept');
coordination_fixture_rule($pdo,$owner,'media','image_concept','ask');
require_once dirname(__DIR__).'/includes/agent-specialist-creative-v5.php';
$alternate=array_replace($task,['subject'=>'Confirm vendor DELIVERY, before rehearsal!','origin'=>'research']);
canvas_pipeline_check(vp3_visual_subject_key_v5($task,7,11)===vp3_visual_subject_key_v5($alternate,7,11)
    &&vp3_visual_subject_key_v5($task,7,11)!==vp3_visual_subject_key_v5($alternate,7,12),
    'two sources for one brief share a private concept without crossing Chats');
canvas_pipeline_check(vp3_visual_subject_key_v5($task,7,11)!==vp3_visual_subject_key_v5(array_replace($task,['scene'=>'a stage after the audience leaves']),7,11),
    'a different visual treatment of the same subject remains a distinct private idea');
[$coverageD,$reviewD]=vp3_creative_visuals_v5($pdo,['user'=>$owner,'agent_id'=>7,'conversation_id'=>11,'principal'=>$principal],$policy,$now);
canvas_pipeline_check(in_array($coverageD,['ready','limited'],true)&&in_array($task['subject'],array_column($reviewD,'subject'),true)
    &&!coordination_fixture_runs('image.prepare',$ref),'a private review discovers a grounded concept without scheduling a tool');
canvas_pipeline_check(vp3_initiative_schedule_media_images_v1($pdo,$owner,$policy,$now)==='queued',
    'the regular scheduler admits a concept without playback');
$run=coordination_fixture_runs('image.prepare',$ref)[0]??null;
canvas_pipeline_check($run!==null&&$run['goal']['sources']===[$ref=>$task['revision']],
    'the queued job binds the report revision to the correct conversation and Agent');
canvas_pipeline_check(vp3_initiative_schedule_media_images_v1($pdo,$owner,$policy,$now)==='already_handled',
    'repeated scheduler ticks do not create a second pending concept');
require_once dirname(__DIR__).'/includes/agent-image-concept-actions.php';
canvas_pipeline_check(empty(vp3_image_auto_preference($owner,7,11)['enabled']),'new Chats require explicit image approval');
vp3_image_auto_save($pdo,$owner,7,11,true);
$pref=vp3_image_auto_preference($owner,7,11);
canvas_pipeline_check($pref['enabled']===true,'automatic concept generation is opt-in per private Chat');
// A specialist can ask a question after discovery and before the concept worker finishes.
$question=['source'=>'agent_initiative','initiative_output'=>['type'=>'initiative_coordination','state'=>'needs_owner',
    'question'=>'Who can confirm the rehearsal?','situation_id'=>hash('sha256','rehearsal decision')],
    'initiative_work'=>['followthrough'=>['state'=>'open']]];
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant',?,?)")
    ->execute([$question['initiative_output']['question'],json_encode($question,JSON_THROW_ON_ERROR)]);
canvas_pipeline_check(!vp3_initiative_suggestion_delivery_ready_v1($pdo,$owner,$run['goal']),
    'an open specialist question takes precedence over a concept already in the queue');
$mockPrompt='Draw the rehearsal room as a stage plot with a dotted path from the delivery entrance to the waiting equipment cases.';
$mockPurpose='Give the crew a visual handoff plan before rehearsal.';
$model=static function(string $json,string $protocol)use($task,$mockPrompt,$mockPurpose):string{
    $packet=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
    canvas_pipeline_check($protocol==='vp3.initiative-draft.v1'&&$packet['response_kind']==='proactive_image_concept'
        &&$packet['evidence'][0]['title']===$task['subject']&&!str_contains($json,'COORDINATION_TASK_PRIVATE_BODY')
        &&!str_contains($json,'a film set with a camera'),'The creative worker sees the permitted subject without private text or a preset scene');
    return json_encode(['purpose'=>$mockPurpose,'draft'=>$mockPrompt],JSON_THROW_ON_ERROR);
};
$executed=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($run['id']),$model);
canvas_pipeline_check(!empty($executed['ok']),'the production worker prepares a written concept from the exact Tasks report');
$receipt=coordination_fixture_receipt($run['id']);$result=$receipt['initiative_tool_result'];
canvas_pipeline_check($receipt['initiative_delivery']==='pending'&&empty($receipt['initiative_message_id']),
    'the prepared concept stays private while the specialist is awaiting an answer');
$pdo->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(11,1,'user','I confirmed the rehearsal')");
canvas_pipeline_check(vp3_initiative_suggestion_delivery_ready_v1($pdo,$owner,$run['goal']),
    'the next owner turn releases the Chat for the sourced concept');
canvas_pipeline_check($result['output']['origin']==='Tasks & Lists'&&str_starts_with($result['draft'],"Inspired by Tasks & Lists, I prepared this image concept for you.\n\n".$mockPrompt)
    &&str_contains($result['draft'],$mockPurpose)&&!str_contains($result['draft'],'COORDINATION_TASK_PRIVATE_BODY')&&vp3_initiative_image_tool_result_v1($result)===$result,
    'the reviewable concept names the specialist and the actual subject without copying the private task body');
canvas_pipeline_check(vp3_initiative_schedule_media_images_v1($pdo,$owner,$policy,$now)==='already_handled'
    &&count(coordination_fixture_runs('image.prepare',$ref))===1,'a handled topic stays deduplicated after completion');
require_once dirname(__DIR__).'/includes/agent-opportunity-board.php';
$card=array_values(array_filter(vp3_opportunity_board($pdo,$owner,7,11)['items'],static fn($c)=>$c['objective']===$mockPrompt))[0]??null;
canvas_pipeline_check($card!==null&&$card['rationale']===$mockPurpose&&$card['sources'][0]['title']===$task['subject']
    &&$card['contributors']===['Tasks & Lists']&&!$card['can_prepare'],
    'Opportunities shows the actual proposed image and its reason, with no duplicate preparation');
$reply=vp3_initiative_image_proposal_plan_v1(['result'=>$receipt,'goal'=>$run['goal'],'message'=>['message'=>$result['draft']]]);
canvas_pipeline_check(($reply['tool']??'')==='image'&&str_contains($reply['plan']['prompt'],$mockPrompt),'an explicit reply can generate the reviewed image prompt');
coordination_fixture_presence('quiet');
vp3_initiative_deliver_pending_v1($pdo,$owner,7);
$delivered=coordination_fixture_receipt($run['id']);
$message=(int)($delivered['initiative_message_id']??0);
canvas_pipeline_check($message>0,'the current reviewed concept was posted in Chat');
$context=json_decode($pdo->query('SELECT context_json FROM chat_messages WHERE id='.$message)->fetchColumn(),true);
$approval=['message'=>$message]+array_intersect_key($context['initiative_work']['followthrough'],array_flip(['revision','reply_ref']));
if(defined('VP3_IMAGE_SUGGESTION_EXPORT'))return;
canvas_pipeline_check(vp3_image_auto_scan($pdo,$owner,7,11,$pref),'the first scan queues the newly posted concept');
$job=vp3_image_concept_queue($pdo,$owner,7,11,$approval);
canvas_pipeline_check($job['status']==='queued'&&!vp3_image_auto_scan($pdo,$owner,7,11,$pref),'manual approval and repeated scans share the same queued job');
vp3_image_auto_save($pdo,$owner,7,11,false);
$requests=0;
$finished=vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$job['id']),static function()use(&$requests){$requests++;});
canvas_pipeline_check($requests===0&&$finished['status']==='failed','turning auto-create off stops the queued concept before dispatch');
$bad=$result;$bad['output']['origin']='Media';
canvas_pipeline_check(vp3_initiative_image_tool_result_v1($bad)===null,'a mismatched origin fails receipt validation');
coordination_fixture_rule($pdo,$owner,'media','image_concept','watch');
$coverage=[];$pinned=vp3_initiative_evidence_v1($pdo,$owner,$now,false,[],$coverage,[$ref],7);
canvas_pipeline_check(!isset($pinned[$ref]),'disabling scheduled concepts withdraws previously selected evidence');
coordination_fixture_rule($pdo,$owner,'media','image_concept','ask');
coordination_fixture_rule($pdo,$owner,'tasks','waiting_owner','watch');
canvas_pipeline_check($onlyTask()===[],'a watch-only specialist finding is excluded');
coordination_fixture_rule($pdo,$owner,'tasks','waiting_owner','ask');

$reportsProof=[];
$reports=vp3_initiative_specialist_reports_v1($pdo,$owner,$policy,[],$reportsProof,false,false,false);
$reportKeys=vp3_initiative_brainstorm_report_keys_v1($reports);
canvas_pipeline_check($reportKeys!==[],'the Top of Mind assessment has an independent current report to cite');
$hash=hash('sha256','top-of-mind-visual-fixture');
$native='specialist:office:task:601';
$evidence=vp3_initiative_evidence_v1($pdo,$owner,$now,false,[],$coverage,[$native],7);
$source=$evidence[$native];
$goal=['binding'=>$policy,'sources'=>[$native=>$source['revision']],'canonical_sources'=>[$native=>$source['canonical_source_revision']??$source['revision']]];
vp3_initiative_enqueue_v1($pdo,$owner,'initiative.plan',$goal,$hash);
$q=$pdo->prepare('SELECT id FROM agent_workflow_runs WHERE owner_user_id=? AND dedupe_key=?');
$q->execute([(int)$owner['id'],hash('sha256','initiative.plan|'.$hash)]);$id=(int)$q->fetchColumn();
$claim=canvas_pipeline_claim($id);
$assessment=vp3_initiative_execute_v1($pdo,$owner,$claim,static fn()=>json_encode(['jobs'=>[],'finding'=>'The rehearsal could use a film storyboard.'],JSON_THROW_ON_ERROR));
canvas_pipeline_check($assessment['ok'],'a canonical Top of Mind assessment completes with a finding');
$top='visual-idea:top:'.$id;
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$findings=vp3_visual_finding($pdo,$owner,$policy,$now);
canvas_pipeline_check(array_key_first($findings)===$top&&$findings[$top]['subject']==='The rehearsal could use a film storyboard.',
    'the newest verified Top of Mind finding takes precedence over specialist findings');
$inspiration=vp3_participant_creative_inspiration($pdo,$owner,$policy);
canvas_pipeline_check($inspiration['family']==='top'&&$inspiration['ref']===$top&&str_contains($inspiration['scene'],'film set')
    &&!str_contains(json_encode($inspiration),'The rehearsal could use'),'a relevant portrait takes its theme from the verified Top of Mind finding without copying the assessment text');
canvas_pipeline_check(vp3_initiative_schedule_media_images_v1($pdo,$owner,$policy,$now)==='queued','Top of Mind independently queues a written concept');
$topRun=coordination_fixture_runs('image.prepare',$top)[0];
canvas_pipeline_check(vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($topRun['id']),static fn()=>json_encode(['purpose'=>'Preview the rehearsal sequence before filming.', 'draft'=>'A six-panel storyboard follows the same prop from the wings to center stage.']))['ok']
    &&coordination_fixture_receipt($topRun['id'])['initiative_tool_result']['output']['origin']==='Top of Mind',
    'the completed concept attributes its inspiration to Top of Mind');
vp3_initiative_deliver_pending_v1($pdo,$owner,7);
$message=(int)(coordination_fixture_receipt($topRun['id'])['initiative_message_id']??0);
canvas_pipeline_check($message>0,'the Top of Mind concept is available for one-click generation');
$context=json_decode($pdo->query('SELECT context_json FROM chat_messages WHERE id='.$message)->fetchColumn(),true);
$approval=['message'=>$message]+array_intersect_key($context['initiative_work']['followthrough'],array_flip(['revision','reply_ref']));
$job=vp3_image_concept_queue($pdo,$owner,7,11,$approval);
$provider=static function($url,$body)use(&$requests){$requests++;return image_fixture_response_v1($body['size']);};
$finished=vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$job['id']),$provider);
canvas_pipeline_check($requests===1&&$finished['status']==='completed','explicit approval creates one image with auto-create off');
$again=vp3_image_concept_queue($pdo,$owner,7,11,$approval);
canvas_pipeline_check($again['id']===$job['id']&&$again['status']==='completed','replaying the approval returns the completed generation');
$post=$pdo->query('SELECT context_json FROM chat_messages WHERE conversation_id=11 ORDER BY id DESC LIMIT 1')->fetchColumn();
$post=json_decode($post,true);
canvas_pipeline_check($post['image_concept_message_id']===$message&&$post['canvas_media']['asset_ids']===[$finished['asset']['id']],
    'the original private timeline contains the generated asset linked to the reviewed concept');
canvas_pipeline_check(vp3_visual_finding($pdo,$owner,$policy,$now->modify('+31 minutes'),[$top])===[],'an expired assessment cannot inspire a new concept');
$pdo->prepare("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=? AND status='completed'")->execute([$id]);
canvas_pipeline_check(vp3_visual_finding($pdo,$owner,$policy,$now,[$top])===[],'a mismatched completion receipt withdraws the finding');
canvas_pipeline_check(vp3_participant_creative_inspiration($pdo,$owner,$policy,$inspiration)===null
    &&vp3_participant_creative_inspiration($pdo,$owner,$policy)['family']==='tasks','a queued portrait cannot silently substitute another source, and fresh discovery can use the Tasks specialist');
// Replay the reported inputs through the creative contract. A provider can also echo
// an old card it saw in context, which must never turn into another opportunity.
foreach(['Car Title Payment Due'=>'tasks','Production · Songbird'=>'media','Production · Spacebrains'=>'media'] as $subject=>$family){
    $sourceRef='visual-idea:'.$family.':fixture';
    $source=['ref'=>$sourceRef,'origin'=>$family,'kind'=>'visual_finding','subject'=>$subject,
        'title'=>'Specialist finding','detail'=>$family==='media'?'Four stems have readable audio headers.':'A payment reminder is due.',
        'revision'=>hash('sha256',$subject),'scene'=>'a film set with a camera and studio lighting'];
    $job=['primary'=>$sourceRef,'refs'=>[$sourceRef],'focus'=>'Review the finding','assess_visual_opportunity'=>true];
    $out=vp3_initiative_image_prepare_v1($job,[$sourceRef=>$source],static function(string $json)use($source,$subject):string{
        $packet=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
        canvas_pipeline_check($packet['evidence'][0]['title']===$subject&&$packet['evidence'][0]['detail']===$source['detail']
            &&!str_contains($json,$source['scene']),'Creative review receives the actual context for '.$subject);
        return $subject==='Car Title Payment Due'?'{"purpose":"","draft":""}':json_encode([
            'purpose'=>'Illustrate the project.','draft'=>'Create an original editorial illustration inspired by “'.$subject.'”. Use a clear focal point and a text-free composition.']);
    });
    canvas_pipeline_check($out===['image_opportunity'=>'skip'],'An empty decision or echoed stock prompt yields no card for '.$subject);
}
$skipRun=null;
canvas_pipeline_check(vp3_initiative_enqueue_v1($pdo,$owner,'initiative.prepare',$run['goal'],hash('sha256','skip-image-fixture'),$skipRun),
    'A separate creative evaluation can decline to suggest an image');
$messages=canvas_pipeline_count('chat_messages');
$skip=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($skipRun),static fn()=>'{"purpose":"","draft":""}');
$quiet=coordination_fixture_receipt($skipRun);
canvas_pipeline_check($skip['ok']&&$quiet['effect_state']==='idle'&&!isset($quiet['initiative_tool_result'])
    &&canvas_pipeline_count('chat_messages')===$messages,'A skipped image completes without a concept or Chat post');
$pdo->exec("UPDATE agent_memory_items SET is_active=0 WHERE id=601");
canvas_pipeline_check($onlyTask()===[],'removing the task withdraws its image inspiration');
$dir=media_studio_ensure_user_root(1);
foreach(glob($dir.'/generated-*.png') as $file)unlink($file);
rmdir($dir);rmdir(dirname($dir));
echo "Visual finding scheduler checks passed.\n";
