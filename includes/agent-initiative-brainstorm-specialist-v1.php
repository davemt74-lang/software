<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-discovery-capacity-v2.php';

require_once __DIR__.'/agent-discovery-v1.php';
require_once __DIR__.'/agent-specialist-discovery-v5.php';
require_once __DIR__.'/agent-evidence-review-v5.php';

require_once __DIR__.'/agent-initiative-specialist-reports-v1.php';
require_once __DIR__.'/agent-initiative-specialist-registry-v1.php';

function vp3_brainstorm_ref_v1(array $user,array $binding): string
{
    return 'brainstorm-context:'.(int)$user['id'].':'.vp3_initiative_binding_agent_v1($binding);
}

/** Every registered specialist contributes permitted facts, capabilities, or an explicit gap. */
function vp3_brainstorm_briefs_v1(array $catalog,array $evidence,array $reports,array $coverage=[]): array
{
    $briefs=[];
    foreach($catalog as $id=>$entry){
        if(in_array($id,['ob1','brainstorm'],true))continue;
        $briefs[$id]=['label'=>$entry['label'],'state'=>'no_current_context',
            'ready_tools'=>$entry['ready_tools'],'sources'=>[],'reports'=>[]];
        if(in_array($coverage['specialist_'.$id]??null,['unavailable','forbidden','unconfigured'],true)){
            $briefs[$id]['state']=$coverage['specialist_'.$id];
        }
    }
    foreach($evidence as $ref=>$source){
        $id=vp3_initiative_source_specialist_v1($source);
        if(!isset($briefs[$id])||count($briefs[$id]['sources'])>=3)continue;
        $briefs[$id]['sources'][]=$ref;
        $briefs[$id]['state']='current_context';
    }
    foreach($reports as $report){
        $id=($report['specialist']??null)==='email'?'gmail':($report['specialist']??null);
        if(!isset($briefs[$id])||count($briefs[$id]['reports'])>=3)continue;
        $briefs[$id]['reports'][]=$report;
        $briefs[$id]['state']='current_context';
    }
    ksort($briefs);
    return $briefs;
}

/**
 * Restrict by the exact owner, Agent, Chat and policy before applying a page limit.
 * An invalid recent row cannot mask an older verified result on the next page.
 * Every returned row still needs live source and role validation by its reader.
 */
function vp3_brainstorm_receipts_v5(PDO $pdo,array $user,array $binding,bool $ideas):Generator
{
    $binary=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'BLOB':'BINARY';
    $sqlite=$binary==='BLOB';
    $json=static function(string $path)use($sqlite):string{
        $field="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$path')";
        return $sqlite?$field:"JSON_UNQUOTE($field)";
    };
    $cid=$json('$.binding.conversation_id');$revision=$json('$.binding.revision');$tool=$json('$.tool');
    $filter=$ideas?"$tool='brainstorm.explore'":"$tool NOT IN ('brainstorm.explore','curiosity.analyze')";
    $limit=$ideas?3:24;
    $args=[(int)$user['id'],(string)vp3_initiative_binding_agent_v1($binding),(string)$binding['conversation_id'],$binding['revision']];
    // Keep the second read below the first one even if newer jobs finish between them.
    $before=null;
    for($page=0;$page<2;$page++){
        $range=$before===null?'':'AND r.id<?';
        $q=$pdo->prepare("SELECT r.id,r.goal,a.result_json FROM agent_workflow_runs r
        JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
            AND a.sequence_no=1 AND a.status='completed' AND a.capability_key='initiative.prepare'
            AND a.action_key='initiative.prepare' AND a.execution_target='cloud'
        JOIN agent_workflow_receipts p ON p.id=(SELECT MAX(prior.id) FROM agent_workflow_receipts prior
            WHERE prior.run_id=r.id AND prior.action_id=a.id AND prior.owner_user_id=r.owner_user_id
            AND prior.attempt_no=a.attempt_count AND prior.executor='cloud')
        WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=?
            AND r.workflow_type='initiative' AND r.source_kind='agent_initiative' AND r.capability_key='initiative.prepare'
            AND r.execution_target='cloud' AND r.status='completed' AND p.status='completed'
            AND CAST(a.result_json AS $binary)=CAST(p.result_json AS $binary)
            AND CAST($cid AS CHAR)=? AND $revision=? AND $filter $range ORDER BY r.id DESC LIMIT $limit");
        $q->execute($before===null?$args:[...$args,$before]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row)yield $row;
        if(count($rows)<$limit)break;
        $before=(int)end($rows)['id'];
    }
}

/** Existing executors contribute verified results under the same exact source and Agent binding. */
function vp3_brainstorm_completed_reports_v1(PDO $pdo,array $user,array $binding,array $evidence): array
{
    $reports=[];$counts=[];
    foreach(vp3_brainstorm_receipts_v5($pdo,$user,$binding,false) as $row){
        $goal=json_decode((string)$row['goal'],true,16);$saved=json_decode((string)$row['result_json'],true,32);
        if(!is_array($goal)||($goal['binding']??null)!==$binding||($saved['effect_state']??null)!=='private_draft_ready')continue;
        $id=vp3_initiative_goal_specialist_v1($goal);
        if($id===null||($goal['tool']??null)==='curiosity.analyze'||in_array($id,['ob1','brainstorm','operator','gmail'],true)||($counts[$id]??0)>=3
            ||empty($goal['sources'])||!is_array($goal['sources'])||!is_array($saved['initiative_tool_result']??null))continue;
        foreach($goal['sources'] as $ref=>$revision)if(($evidence[$ref]['revision']??null)!==$revision)continue 2;
        if(($saved['initiative_draft']??null)!==($saved['initiative_tool_result']['draft']??null))continue;
        try{
            vp3_initiative_work_sources_v1($pdo,$user,$binding,$goal);
            vp3_initiative_result_current_v1($pdo,$user,$binding,$goal,$saved['initiative_tool_result'],$evidence);
        }catch(PDOException $error){throw $error;}
        catch(RuntimeException $error){if(!in_array($error->getCode(),[403,404,409,503],true))throw $error;continue;}
        $summary=vp3_initiative_brainstorm_text_v1(trim((string)$saved['initiative_draft']),8000);
        if($summary===null)continue;
        $reports[]=['specialist'=>$id,'state'=>'ready','source_ref'=>$goal['primary'],
            'summary'=>mb_substr($summary,0,700)];
        $counts[$id]=($counts[$id]??0)+1;
    }
    return $reports;
}

/** Keep each specialist bounded while preserving current conversation and starter context. */
function vp3_brainstorm_sources_v1(array $base,array $binding,?int $limit=3): array
{
    $chat='chat-history:'.(int)$binding['conversation_id'];
    uasort($base,static fn(array $left,array $right):int=>
        (($left['ref']??null)!==$chat)<=>(($right['ref']??null)!==$chat)
        ?:((($left['priority']??null)!=='high')<=>(($right['priority']??null)!=='high'))
        ?:strcmp((string)($left['ref']??''),(string)($right['ref']??'')));
    $evidence=[];$counts=[];
    foreach($base as $ref=>$source){
        if(in_array($source['kind']??null,['brainstorm_context','live_context','eyes_visit','screen_followup','email_canvas_opportunity'],true)
            ||in_array($source['specialist']??null,['operator','brainstorm','ob1'],true)
            ||(($source['specialist']??null)==='gmail'&&($source['kind']??null)!=='email_capture_finding'))continue;
        $id=vp3_initiative_source_specialist_v1($source)??'context:'.($source['kind']??'unknown');
        // Keep auxiliary conversation history at two entries, including the current Chat.
        $bound=($source['kind']??'')==='chat_history'||str_starts_with($id,'context:')?2:$limit;
        if($bound!==null&&($counts[$id]??0)>=$bound)continue;
        $counts[$id]=($counts[$id]??0)+1;
        $evidence[$ref]=$source;
    }
    return $evidence;
}

/** Reuse authorized adapters. No raw sensing, mailbox content, call data, or self-generated report loop. */
function vp3_brainstorm_snapshot_v1(PDO $pdo,array $user,array $binding,?array $base=null,array $coverage=[],bool $includeCuriosity=true): array
{
    $live=vp3_initiative_access_v1($pdo,$user,$binding);
    $localRead=$base===null;
    if($localRead)$base=vp3_initiative_evidence_v1($pdo,$live,new DateTimeImmutable('now',new DateTimeZone('UTC')),
        false,[],$coverage,null,vp3_initiative_binding_agent_v1($binding),false);
    $evidence=vp3_brainstorm_sources_v1($base,$binding);
    if(!$includeCuriosity){
        // Curiosity's own interpretation cannot manufacture another paid analysis pass.
        foreach($evidence as &$source){
            if(isset($source['gmail_response_native_revision']))$source['revision']=$source['gmail_response_native_revision'];
            unset($source['curiosity_gmail_outcome']);
        }
        unset($source);
    }
    $authority=[];
    $reports=vp3_initiative_specialist_reports_v1($pdo,$live,$binding,$evidence,$authority,false,false);
    $reports=array_merge($reports,vp3_brainstorm_completed_reports_v1($pdo,$live,$binding,$evidence));
    $tools=vp3_initiative_tools_catalog_v1($pdo,$live,$binding,$evidence);
    require_once __DIR__.'/agent-initiative-creative-feedback-v1.php';
    $feedback=vp3_creative_feedback_v1($pdo,$live,$binding,$evidence);
    unset($tools['brainstorm.explore']);
    $catalog=vp3_initiative_specialist_catalog_v1($tools);
    $briefs=vp3_brainstorm_briefs_v1($catalog,$evidence,$reports,$coverage);
    $ordered=$evidence;
    $toolState=[];
    foreach($tools as $id=>$entry)$toolState[$id]=array_intersect_key($entry,array_flip(
        ['ready','reason','source_refs','context_refs','approval_required_source_refs','auto_drafts_enabled']));
    ksort($evidence);ksort($toolState);
    $discovery=vp3_discovery_read_v1($pdo,$live,$binding);
    $direction=vp3_education_direction_v1($pdo,$live,$binding,$discovery);
    $reviews=vp3_evidence_review_v5($pdo,$live,$binding,$evidence);
    if($includeCuriosity){
        require_once __DIR__.'/agent-initiative-curiosity-analysis-v1.php';
        // Curiosity uses this exact native brief without its own reports.
        // A caller-supplied sample or Gmail interpretation needs the separate
        // reader that removes interpreted outcomes and restores native revisions.
        $shared=null;
        if($localRead&&!array_filter($evidence,static fn(array $row):bool=>
            isset($row['gmail_response_native_revision'])||array_key_exists('curiosity_gmail_outcome',$row))){
            $shared=compact('evidence','reports','briefs','tools','feedback','direction')+
                ['evidence_disagreements'=>$reviews,'discovery_ready'=>vp3_discovery_eligible_v1($discovery,time())];
        }
        $analysis=vp3_curiosity_analysis_lookup_v10($pdo,$live,$binding,$shared);
        if($analysis!==null){
            $reports[]=$analysis['report'];
            $briefs=vp3_brainstorm_briefs_v1($catalog,$ordered,$reports,$coverage);
        }
    }
    // Volatile scan timestamps and our own pending/completed work do not invent novelty.
    $revision=vp3_initiative_brainstorm_semantic_v1(['binding'=>$binding,
        'sources'=>array_column($evidence,'revision','ref'),
        ...($reviews?['evidence_disagreements'=>$reviews]:[]),
        'reports'=>vp3_initiative_brainstorm_report_keys_v1($reports),'tools'=>$toolState,'feedback'=>$feedback,...($direction?['direction'=>$direction]:[]),
        'coverage'=>array_map(static fn(array $brief):array=>array_intersect_key($brief,array_flip(['state','sources','ready_tools'])),$briefs)]);
    require_once __DIR__.'/agent-initiative-learning-v1.php';
    $contextCount=count(array_filter($evidence,static fn(array $source):bool=>!in_array($source['kind']??null,
        ['creative_starter','account_readiness','scheduling_readiness','calendar_readiness','product_readiness','business_readiness'],true)));
    return ['revision'=>$revision,'context_mode'=>$contextCount===0?'starter':($contextCount<=3?'light_context':'contextual'),
        'evidence_disagreements'=>$reviews,
        'input_coverage'=>array_filter($coverage,'is_string'),
        'evidence'=>$evidence,'reports'=>$reports,'briefs'=>$briefs,'tools'=>$tools,'feedback'=>$feedback,
        'conversation_id'=>(int)$binding['conversation_id'],'collaborators'=>$includeCuriosity?vp3_learning_roster_v1($pdo,$live)['members']:[],
        'direction'=>$direction,'discovery_ready'=>vp3_discovery_eligible_v1($discovery,time())];
}

/** A private aggregate reference authorizes only the creative worker, never a downstream tool. */
function vp3_brainstorm_evidence_v1(PDO $pdo,array $user,array $binding,?array $selectedRefs,array $base,array $coverage): array
{
    if(empty($binding['enabled'])||(int)($binding['conversation_id']??0)<1)return [];
    $ref=vp3_brainstorm_ref_v1($user,$binding);
    if($selectedRefs!==null&&!in_array($ref,$selectedRefs,true))return [];
    $snapshot=vp3_brainstorm_snapshot_v1($pdo,$user,$binding,$selectedRefs===null?$base:null,$coverage);
    if(!$snapshot['evidence']&&!$snapshot['reports'])return [];
    return [$ref=>['ref'=>$ref,'kind'=>'brainstorm_context','title'=>'Current specialist briefs',
        'detail'=>'Private creative exploration across permitted specialist inputs. Only brainstorm.explore accepts this reference.',
        'url'=>url('/chat.php?agent='.vp3_initiative_binding_agent_v1($binding).'&conversation_id='.$binding['conversation_id']),
        'revision'=>$snapshot['revision'],'brainstorm_context'=>$snapshot]];
}

function vp3_brainstorm_catalog_v1(array $evidence): array
{
    $refs=array_keys(array_filter($evidence,static fn(array $row):bool=>($row['kind']??null)==='brainstorm_context'));
    return $refs?['brainstorm.explore'=>['id'=>'brainstorm.explore','capability'=>'initiative.prepare','mode'=>'private',
        'ready'=>true,'reason'=>'ready','source_refs'=>$refs,'context_refs'=>$refs,
        'description'=>'Ask the separate Brainstorming specialist to explore useful ideas across all permitted specialist briefs. It returns ideas privately to OB1. It cannot dispatch work, generate images, build an app or publish. Set report to false.']]:[];
}

function vp3_brainstorm_draft_v1(array $ideas): string
{
    if(!$ideas)return 'No additional useful opportunities were found in the current specialist briefs.';
    return "Ideas prepared for OB1 review:\n\n".implode("\n\n",array_map(static fn(array $idea):string=>
        $idea['objective']."\n".$idea['rationale'],$ideas));
}

/** Private storage validates the exact schema; source/tool authority is checked separately. */
function vp3_brainstorm_tool_result_v1(array $value): ?array
{
    $out=$value['output']??null;
    if(array_keys($value)!==['draft','output']||!is_array($out)
        ||array_keys($out)!==['type','status','context_ref','context_revision','ideas','input_specialists']
        ||$out['type']!=='initiative_brainstorm_report'
        ||!is_string($out['context_ref'])||!preg_match('/\Abrainstorm-context:[1-9][0-9]{0,15}:[0-9]{1,16}\z/D',$out['context_ref'])
        ||!is_string($out['context_revision'])||!preg_match('/\A[a-f0-9]{64}\z/D',$out['context_revision'])
        ||!is_array($out['ideas'])||!array_is_list($out['ideas'])||count($out['ideas'])>3
        ||$out['status']!==($out['ideas']?'ideas_ready':'no_opportunity')
        ||!is_array($out['input_specialists'])||!array_is_list($out['input_specialists'])
        ||count($out['input_specialists'])>32||count(array_unique($out['input_specialists']))!==count($out['input_specialists']))return null;
    foreach($out['input_specialists'] as $id){
        if(!is_string($id)||!preg_match('/\A[a-z][a-z0-9-]{0,47}\z/D',$id))return null;
    }
    foreach($out['ideas'] as $idea){
        if(!is_array($idea)||array_keys($idea)!==['tool','primary','refs','objective','rationale']
            ||!is_string($idea['tool'])||!preg_match('/\A[a-z][a-z0-9_.]{0,79}\z/D',$idea['tool'])
            ||!is_string($idea['primary'])||strlen($idea['primary'])>190
            ||!is_array($idea['refs'])||!array_is_list($idea['refs'])||!$idea['refs']||count($idea['refs'])>5
            ||!is_string($idea['objective'])||!is_string($idea['rationale'])
            ||vp3_initiative_brainstorm_text_v1($idea['objective'],300)!==$idea['objective']
            ||vp3_initiative_brainstorm_text_v1($idea['rationale'],500)!==$idea['rationale'])return null;
        foreach($idea['refs'] as $ref)if(!is_string($ref)||$ref===''||strlen($ref)>190)return null;
        if(!in_array($idea['primary'],$idea['refs'],true)||count(array_unique($idea['refs']))!==count($idea['refs']))return null;
    }
    if($value['draft']!==vp3_brainstorm_draft_v1($out['ideas']))return null;
    return $value;
}

function vp3_brainstorm_prepare_v1(array $job,array $evidence,callable $infer): array
{
    $primary=$job['primary'];$source=$evidence[$primary]??null;
    if(($source['kind']??null)!=='brainstorm_context'||($job['report']??null)!==false||$job['refs']!==[$primary]){
        throw new InvalidArgumentException('Brainstorming requires its private specialist context.');
    }
    $snapshot=$source['brainstorm_context'];$tools=$snapshot['tools'];
    $allowed=array_keys(array_filter($tools,static fn(array $entry):bool=>($entry['ready']??null)===true));
    $rows=array_map(static fn(array $row):array=>array_diff_key($row,array_flip(['url','revision','canonical_source_revision'])),array_values($snapshot['evidence']));
    $input=['role'=>'brainstorm','context_mode'=>$snapshot['context_mode'],
        'creative_guidance'=>'With little context, favor immediately useful image, playlist or small functional Canvas possibilities from ready tools. A generic starter is an optional general idea, not an inferred personal preference. Never invent history or ready capabilities.',
        'evidence'=>$rows,'tools'=>$tools,'specialists'=>$snapshot['briefs'],
        'evidence_disagreements'=>$snapshot['evidence_disagreements']??[],
        'specialist_reports'=>$snapshot['reports'],'creative_feedback'=>$snapshot['feedback'],
        'quality_guidance'=>'Prefer a small number of useful, distinct ideas supported by the current sources. For each source ask what it adds to the present opportunity, or whether it reveals a different opportunity. '
            .'For each option explain the expected gain, the condition that rules it out and the cheapest private comparison. '
            .'When sources disagree keep both accounts open. Preserve the owner’s constraints, mark dependencies and never assume a booking, payment or consent. '
            .'Use only contributors that change the interpretation, intended audience, timing, destination or action. Describe that contribution in the rationale. '
            .'A repeated account of one event is one observation. Creative analogy is not factual evidence. For music artwork use the exact track lyrics when available; distinguish one track from an album theme. '
            .'Use past edits and outcomes in their original project context; silence is not a preference. '
            .'Name the intended change and target in each objective. Keep distinct alternatives separate. Merge paraphrases. '
            .'Honor exact declined, deferred or owner-closed situations. A prepared continuation is not a completed owner objective. '
            .'Treat failed or unverified preparation as a reason to reassess, not as success or permission to retry automatically. Return no ideas when nothing useful is supported.',
        'budget'=>['max_jobs'=>0,'max_opportunities'=>3,'max_refs'=>5],
        'objective'=>$job['focus']];
    $input+=vp3_discovery_hint_v1($snapshot['direction']??[]);
    require_once __DIR__.'/agent-initiative-learning-v1.php';
    $input+=vp3_learning_guidance_v1($snapshot['direction']??[]);
    $input+=vp3_learning_brainstorm_v1($snapshot,['members'=>$snapshot['collaborators']??[]],(int)($snapshot['conversation_id']??0));
    $input['creative_guidance'].=' When Curiosity supplies a lesson, distinguish a stated learning goal from a hypothesis. Consider a concrete teaching artifact or demonstration the owner can use immediately, and respect prior feedback. Consider visual, business, problem-solving, cross-project, product and experimental approaches. Use the one that best advances an actual need. When the owner shared a trial choice, develop that direction into one concrete next step only with the right current evidence and tools.';
    $answer=$infer(json_encode($input,JSON_THROW_ON_ERROR),'vp3.initiative-plan.v1');
    $answer=vp3_creative_feedback_response_v1($answer,$snapshot['feedback'],$snapshot['evidence'],true);
    $plan=vp3_initiative_assessment_v1($answer,$snapshot['evidence'],$allowed,$tools,$snapshot['reports']);
    if($plan['jobs']||count($plan['opportunities'])>3||!empty($plan['opportunities_discarded'])){
        throw new InvalidArgumentException('Brainstorming may return only verified ideas, not assignments.');
    }
    $ideas=array_values(array_filter($plan['opportunities'],static fn(array $idea):bool=>
        vp3_creative_feedback_allows_v1($idea,$snapshot['feedback'],$snapshot['evidence'])));
    $result=['draft'=>vp3_brainstorm_draft_v1($ideas),'output'=>[
        'type'=>'initiative_brainstorm_report','status'=>$ideas?'ideas_ready':'no_opportunity',
        'context_ref'=>$primary,'context_revision'=>$source['revision'],'ideas'=>$ideas,
        'input_specialists'=>array_keys(array_filter($snapshot['briefs'],static fn(array $brief):bool=>$brief['state']==='current_context'))]];
    return vp3_brainstorm_tool_result_v1($result)??throw new InvalidArgumentException('Invalid Brainstorming report.');
}

function vp3_brainstorm_result_current_v1(PDO $pdo,array $user,array $binding,array $goal,array $result,?array &$verifiedEvidence=null): array
{
    $snapshot=null;
    return vp3_brainstorm_compare_v10($pdo,$user,$binding,$goal,$result,$snapshot,$verifiedEvidence);
}

/** Reuse one newly collected brief across historical candidates within this
 * lookup only. Execution, pre-inference and save each start from scratch. */
function vp3_brainstorm_compare_v10(PDO $pdo,array $user,array $binding,array $goal,array $result,
    ?array &$snapshot,?array &$verifiedEvidence): array
{
    $normalized=vp3_brainstorm_tool_result_v1($result);
    if($normalized===null||($goal['report']??null)!==false)throw new Vp3InitiativeSourcesChangedV1();
    $out=$normalized['output'];
    if($out['context_ref']!==vp3_brainstorm_ref_v1($user,$binding)
        ||($goal['sources']??null)!==[$out['context_ref']=>$out['context_revision']])throw new Vp3InitiativeSourcesChangedV1();
    $snapshot??=vp3_brainstorm_snapshot_v1($pdo,$user,$binding);
    if(!hash_equals($snapshot['revision'],$out['context_revision']))throw new Vp3InitiativeSourcesChangedV1();
    $tools=$snapshot['tools'];$discarded=0;
    $ideas=vp3_initiative_brainstorm_opportunities_v1(array_map(static fn(array $idea):object=>(object)$idea,$out['ideas']),
        $snapshot['evidence'],array_keys(array_filter($tools,static fn(array $entry):bool=>($entry['ready']??null)===true)),$tools,$discarded);
    $inputs=array_keys(array_filter($snapshot['briefs'],static fn(array $brief):bool=>$brief['state']==='current_context'));
    if($discarded||$ideas!==$out['ideas']||$inputs!==$out['input_specialists']
        ||array_filter($ideas,static fn(array $idea):bool=>!vp3_creative_feedback_allows_v1($idea,$snapshot['feedback'],$snapshot['evidence'])))throw new Vp3InitiativeSourcesChangedV1();
    $verifiedEvidence=$snapshot['evidence'];
    return $normalized;
}

/** Return one receipt-verified, currently authorized creative report to OB1. */
function vp3_brainstorm_report_v1(PDO $pdo,array $user,array $binding,?array &$verifiedEvidence=null,?array &$privateOptions=null,?array &$published=null): ?array
{
    if(!function_exists('agent_job_engine_schema_ready_v1900')||!agent_job_engine_schema_ready_v1900($pdo))return null;
    $snapshot=null;
    foreach(vp3_brainstorm_receipts_v5($pdo,$user,$binding,true) as $row){
        $goal=json_decode((string)$row['goal'],true,16);$saved=json_decode((string)$row['result_json'],true,32);
        if(($goal['binding']??null)!==$binding||($saved['effect_state']??null)!=='private_draft_ready'
            ||!is_array($saved['initiative_tool_result']??null)
            ||($saved['initiative_draft']??null)!==($saved['initiative_tool_result']['draft']??null))continue;
        try{$result=vp3_brainstorm_compare_v10($pdo,$user,$binding,$goal,$saved['initiative_tool_result'],$snapshot,$verifiedEvidence);}
        catch(PDOException $error){throw $error;}
        catch(RuntimeException $error){if(!in_array($error->getCode(),[403,404,409,503],true))throw $error;continue;}
        // A private comparison may exist while it remains ineligible for the opportunity board.
        $reviews=vp3_evidence_review_v5($pdo,$user,$binding,$verifiedEvidence);
        $ideas=array_values(array_filter($result['output']['ideas'],static fn($idea)=>vp3_review_eligible_v5($reviews,$idea)));
        if(count($ideas)<count($result['output']['ideas'])){
            // Never return a disputed proposal as a report, verified fact or board item.
            // The supervisor may compare it privately against this exact pair of revisions.
            foreach($reviews as $review){
                $key=vp3_role_hash_v3([$review]);
                if(isset($privateOptions[$key]))continue;
                foreach($result['output']['ideas'] as $idea){
                    if(vp3_review_eligible_v5([$review],$idea))continue;
                    $privateOptions[$key][]=array_intersect_key($idea,array_flip(['objective','rationale','refs']));
                }
            }
        }
        if(!$ideas&&$result['output']['ideas'])continue;
        // A dismissed proposal must not return through a different invitation or
        // OB1's private input. A board-only revisit still allows private review.
        if($ideas){
            require_once __DIR__.'/agent-opportunity-board.php';
            $ideas=array_values(array_filter($ideas,static function(array $idea)use($verifiedEvidence,$row,$user,$binding,&$published):bool{
                $card=vp3_opportunity_card($idea,$verifiedEvidence,(int)$row['id']);
                if(!$card)return false;
                $choice=vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($binding),
                    static fn()=>vp3_opportunity_controls($user,$binding,$card['id'])
                        ?:vp3_opportunity_controls($user,$binding,$card['previous']['id']));
                $active=empty($choice['closed'])&&($choice['until']??0)<=time();
                // Private historical display may match a previously delivered
                // card. It never re-enters a new report or the review queue.
                if(!$active&&$published!==null&&!$card['native'])$published[]=$card;
                return $active;
            }));
            if(!$ideas)return null;
        }
        return ['run_id'=>(int)$row['id'],'key'=>hash('sha256',json_encode([$row['id'],$result],JSON_THROW_ON_ERROR)),
            'report'=>['specialist'=>'brainstorm','state'=>'ready','outcome'=>$result['output']['status'],
                'summary'=>vp3_brainstorm_draft_v1($ideas),'ideas'=>$ideas]];
    }
    return null;
}

/** One stable context has one canonical private Brainstorming assignment. */
function vp3_brainstorm_schedule_v1(PDO $pdo,array $user,array $binding,?array $superseded=null,?int &$queuedRun=null,?int $replacesRun=null): string
{
    $queuedRun=null;
    $result=vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$binding,$superseded,$replacesRun):string|int{
        vp3_initiative_owner_lock_v1($pdo,$user);
        $slots=vp3_discovery_capacity_v2($pdo,(int)$user['id'],$binding,'brainstorm');
        if($slots['full'])return 'capacity';
        $live=vp3_initiative_access_v1($pdo,$user,$binding);
        $ref=vp3_brainstorm_ref_v1($live,$binding);
        if(isset($slots['paused'][$ref]))return 'blocked';
        $evidence=vp3_initiative_in_scope_v1($live,vp3_initiative_binding_agent_v1($binding),
            static fn()=>vp3_brainstorm_evidence_v1($pdo,$live,$binding,[$ref],[],[]));
        $source=$evidence[$ref]??null;
        if($source===null)return 'no_opportunity';
        if(vp3_discovery_occupied_v2($slots,$ref,$source['revision']))return 'already_handled';
        if(vp3_brainstorm_hold_v5($pdo,$live,$binding,$source['revision']))return 'held_for_new_brief';
        $goal=['binding'=>$binding,'tool'=>'brainstorm.explore','primary'=>$ref,'sources'=>[$ref=>$source['revision']],
            'canonical_sources'=>[$ref=>$source['revision']],'report'=>false,'opportunity_lane'=>'brainstorm',
            'brainstorm_clock'=>vp3_brainstorm_clock_v5($source['brainstorm_context'],time()),
            'focus'=>'Explore useful connections and creative opportunities across the permitted specialist briefs.'];
        if($superseded!==null){
            // A replacement is a new job, built from authorized inputs under the owner lock.
            // Never replay the old prompt or make a new key for identical evidence.
            $depth=$superseded['brainstorm_rebuild']??0;
            if(!is_int($depth)||$depth<0||($superseded['sources']??null)===$goal['sources']
                ||($superseded['primary']??null)!==$ref||($superseded['binding']??null)!==$binding
                ||($superseded['tool']??null)!=='brainstorm.explore'||($superseded['opportunity_lane']??null)!=='brainstorm'
                ||($superseded['report']??null)!==false)return 'already_handled';
            if($depth>=2){
                vp3_brainstorm_hold_v5($pdo,$live,$binding,$source['revision'],true);
                return 'held_for_new_brief';
            }
            $goal['brainstorm_rebuild']=$depth+1;
            if($replacesRun>0)$goal['replaces_run_id']=$replacesRun;
        }
        $key=hash('sha256',json_encode([$binding,'brainstorm.explore',$ref,$goal['sources']],JSON_THROW_ON_ERROR));
        return vp3_initiative_enqueue_v1($pdo,$live,'initiative.prepare',$goal,$key,$id)?$id:'already_handled';
    });
    if(!is_int($result))return $result;
    $queuedRun=$result; // Only publish a new identity after a successful commit.
    return 'queued';
}
