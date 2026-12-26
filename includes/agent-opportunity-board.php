<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-opportunity-view-v1.php';
require_once __DIR__.'/agent-initiative-brainstorm-specialist-v1.php';
require_once __DIR__.'/agent-initiative-creative-feedback-v1.php';
require_once __DIR__.'/agent-initiative-followthrough-v1.php';

/** One decision keeps its owner disposition across scans, source corrections and contributors. */
function vp3_opportunity_card(array $idea,array $evidence,int $run): ?array
{
    $primary=$evidence[$idea['primary']]??null;
    if(!is_array($primary)||empty($idea['refs']))return null;
    $catalog=vp3_initiative_specialist_catalog_v1([]);
    $lead=vp3_initiative_tool_specialist_v1($idea['tool']);
    if($lead==='ob1')$lead=vp3_initiative_source_specialist_v1($primary)??$lead;
    $sources=[];$contributors=[];$revisions=[];$canonical=[];
    foreach($idea['refs'] as $ref){
        $source=$evidence[$ref]??null;
        if(!is_array($source)||!isset($source['revision'],$source['title']))return null;
        $revisions[$ref]=$source['revision'];
        $canonical[$ref]=$source['canonical_source_revision']??$source['revision'];
        $identity=$source['canonical_ref']??$ref;
        if(isset($sources[$identity]))continue;
        $family=vp3_initiative_source_specialist_v1($source);
        $title=$source['title'];
        if(($source['kind']??null)==='visual_finding'){
            $family=$source['origin'];
            $label=VP3_VISUAL_ORIGINS[$family];
            $title=$source['subject'];
        }else $label=$catalog[$family]['label']??null;
        if($label!==null)$contributors[$family]=$label;
        $sources[$identity]=['title'=>$title,'url'=>$source['url']??'','specialist'=>$label];
    }
    // Match the source order used by the native preparation queue.
    $revisions=array_intersect_key(array_column($evidence,'revision','ref'),$revisions);
    $capabilities=vp3_initiative_capability_source_map_v1($evidence,array_keys($revisions));
    $priority=vp3_idea_priority_v8($idea,$primary,time());
    $origin=[$idea['tool'],$primary['canonical_ref']??$idea['primary']];
    $legacy=hash('sha256',json_encode($origin,JSON_THROW_ON_ERROR));
    $key=hash('sha256',json_encode([...$origin,vp3_idea_intent_v8($idea['objective'])['key']],JSON_THROW_ON_ERROR));
    $previous=vp3_initiative_brainstorm_identity_v1($idea['tool'],$idea['primary'],$revisions);
    $state=$idea['status']??'considered';
    $native=$state!=='considered'||!empty($primary['presentation_owner'])||!empty($primary['profile_presentation_owned'])
        ||(($primary['routing']??'')==='ask'&&$idea['tool']==='work.prepare_private')||in_array($idea['tool'],['gmail.prepare_reply','chat.check_in','youtube.playback_offer','reminders.read','tasks.read','tasks.lists.read','playlist.prepare'],true);
    return ['id'=>$key,'revision'=>vp3_initiative_brainstorm_identity_v1($idea['tool'],$idea['primary'],$revisions,$idea['objective']),
        'previous'=>['id'=>$legacy,'revision'=>$previous],
        'objective'=>$idea['objective'],'rationale'=>$idea['rationale'],'priority'=>$priority,'state'=>$state,
        'lead'=>$catalog[$lead]['label']??'Main Agent','contributors'=>array_values($contributors),'sources'=>array_values($sources),
        'can_prepare'=>$idea['tool']==='image.prepare'&&$state==='considered','run'=>$run,'native'=>$native,
        'work'=>['tool'=>$idea['tool'],'primary'=>$idea['primary'],'sources'=>$revisions,'canonical_sources'=>$canonical,'capability_sources'=>$capabilities]];
}

function vp3_opportunity_controls(array $user,array $binding,string $key):array
{
    $subject='opportunities:'.$binding['conversation_id'].':'.$key;
    $memory=agent_brain_v122_memory($user,'initiative_sweep',$subject);
    return ($memory['metadata']['policy']??null)===$binding['revision']?$memory['metadata']:[];
}

function vp3_opportunity_save_control(array $user,array $binding,string $key,array $values):void
{
    $subject='opportunities:'.$binding['conversation_id'].':'.$key;
    if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep',$subject,'Opportunity review.',
        ['policy'=>$binding['revision']]+$values)<1)throw new RuntimeException('Opportunity review could not be saved.',503);
}

/** Include prepared visual ideas with a verified purpose and still-current source evidence. */
function vp3_opportunity_image_reports(PDO $pdo,array $user,int $agent,array $binding):array
{
    $runs=vp3_initiative_runtime_runs_v1($pdo,(int)$user['id'],$agent,$binding,opportunityLane:'media_images',completedOnly:true);
    $runs=array_column(array_filter($runs,static fn($run)=>$run['status']==='completed'),'goal','id');
    if(!$runs)return [];
    $ids=implode(',',array_fill(0,count($runs),'?'));
    $read=$pdo->prepare("SELECT a.run_id,a.result_json,(SELECT CASE WHEN p.status='completed' THEN p.result_json END FROM agent_workflow_receipts p
        WHERE p.run_id=a.run_id AND p.action_id=a.id AND p.owner_user_id=a.owner_user_id AND p.attempt_no=a.attempt_count
        AND p.executor='cloud' ORDER BY p.id DESC LIMIT 1) AS receipt
        FROM agent_workflow_actions a WHERE a.owner_user_id=? AND a.run_id IN ($ids) AND a.sequence_no=1
        AND a.capability_key='initiative.prepare' AND a.action_key='initiative.prepare' AND a.execution_target='cloud'
        AND a.status='completed' ORDER BY a.run_id DESC");
    $read->execute([(int)$user['id'],...array_keys($runs)]);
    $groups=[];
    foreach($read->fetchAll(PDO::FETCH_ASSOC) as $row){
        if(!is_string($row['receipt'])||$row['receipt']!==$row['result_json'])continue;
        $saved=json_decode($row['receipt'],true);
        $work=$saved['initiative_tool_result']??[];$out=$work['output']??[];
        if(empty($out['purpose'])||($saved['effect_state']??null)!=='private_draft_ready'
            ||!in_array($saved['initiative_delivery']??null,['pending','delivered'],true)
            ||($saved['initiative_draft']??null)!==($work['draft']??null))continue;
        $id=(int)$row['run_id'];$goal=json_decode($runs[$id],true);
        try{
            vp3_initiative_image_result_current_v1($goal,$work);
            $sources=vp3_initiative_work_sources_v1($pdo,$user,$binding,$goal);
        }catch(PDOException $error){throw $error;}
        catch(RuntimeException $error){if(!in_array($error->getCode(),[403,404,409,503],true))throw $error;continue;}
        $idea=['tool'=>'image.prepare','primary'=>$out['primary'],'refs'=>array_keys($out['source_revisions']),
            'objective'=>$out['prompt'],'rationale'=>$out['purpose'],'status'=>'concept_ready'];
        $groups[]=[[$idea],$sources,$id];
        if(count($groups)>=5)break;
    }
    return $groups;
}

/** Project only receipt-verified ideas whose evidence still belongs to this private Chat. */
function vp3_opportunity_board(PDO $pdo,array $user,int $agent,int $chat,?array &$published=null):array
{
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$chat,&$published):array{
        $binding=vp3_initiative_policy_v1($user,$agent);
        if(vp3_participant_scope_v1()!==null||empty($binding['enabled'])||$chat<1||$binding['conversation_id']!==$chat)
            throw new RuntimeException('Open the private Initiative conversation.',403);
        $live=vp3_initiative_access_v1($pdo,$user,$binding);
        try{$general=vp3_initiative_verified_opportunities_v1($pdo,$live,$agent);}
        catch(Vp3InitiativeSourcesChangedV1 $error){$general=[];}
        $evidence=[];
        $creative=vp3_specialist_runtime_access_v1($pdo,$live,'brainstorm',true)['allowed']?vp3_brainstorm_report_v1($pdo,$live,$binding,$evidence,published:$published):null;
        $groups=[[$general['rows']??[],$general['evidence']??[],$general['run_id']??0],
            [$creative['report']['ideas']??[],$evidence,$creative['run_id']??0],
            ...vp3_opportunity_image_reports($pdo,$live,$agent,$binding)];
        $cards=[];
        $feedback=empty($general['rows'])?[]:vp3_creative_feedback_v1($pdo,$live,$binding,$general['evidence']);
        foreach($groups as [$ideas,$sources,$run]){
            foreach($ideas as $idea){
                if(!vp3_creative_feedback_allows_v1($idea,$feedback,$sources))continue;
                $card=vp3_opportunity_card($idea,$sources,$run);
                if(!$card)continue;
                // A closed board item can still be read in its original private
                // post. Collect only verified cards, before presentation filters.
                if($published!==null&&!$card['native'])$published[]=$card;
                $key=$card['id'];
                if(isset($cards[$key])&&($cards[$key]['state']!=='considered'||$cards[$key]['run']>=$run))continue;
                $control=vp3_opportunity_controls($live,$binding,$key);
                // Before intent identities the owner could only close the entire source/tool pair.
                if(!$control){
                    $legacy=$card['previous'];
                    $prior=$legacyControls[$legacy['id']]??=vp3_opportunity_controls($live,$binding,$legacy['id']);
                    if(!empty($prior['closed'])||($prior['until']??0)>time()
                        ||($prior['await_revision']??null)===$legacy['revision'])continue;
                }
                if(!empty($control['closed'])||($control['until']??0)>time()
                    ||($control['await_revision']??null)===$card['revision'])continue;
                $cards[$key]=$card;
            }
        }
        $rank=['high'=>0,'normal'=>1,'low'=>2];
        uasort($cards,static fn($a,$b)=>$rank[$a['priority']]<=>$rank[$b['priority']]?:$b['run']<=>$a['run']?:strcmp($a['id'],$b['id']));
        return ['alerts'=>vp3_opportunity_controls($live,$binding,'settings')['alerts']??true,'items'=>array_values($cards)];
    });
}

function vp3_opportunity_public_board(array $board):array
{
    foreach($board['items'] as &$card)unset($card['work'],$card['native'],$card['run'],$card['previous']);
    return $board;
}

/** All controls apply only to the board. A native task, campaign or reminder is never mutated. */
function vp3_opportunity_action(PDO $pdo,array $user,int $agent,int $chat,array $input):void
{
    vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$agent,$chat,$input):void{
        vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$agent,$chat,$input):void{
            vp3_initiative_owner_lock_v1($pdo,$user);
            $binding=vp3_initiative_policy_v1($user,$agent);
            $live=vp3_initiative_access_v1($pdo,$user,$binding);
            if($binding['conversation_id']!==$chat||vp3_participant_scope_v1()!==null)throw new RuntimeException('Chat changed.',403);
            $action=$input['action']??'';
            if($action==='alerts'&&is_bool($input['enabled']??null)){
                vp3_opportunity_save_control($live,$binding,'settings',['alerts'=>$input['enabled']]);return;
            }
            $items=vp3_opportunity_board($pdo,$live,$agent,$chat)['items'];
            foreach($items as $card){
                if($card['id']!==($input['id']??null)||$card['revision']!==($input['revision']??null))continue;
                $control=match($action){
                    'snooze'=>['until'=>time()+86400], 'revisit'=>['await_revision'=>$card['revision']],
                    'dismiss'=>['closed'=>true], 'prepare'=>['await_revision'=>$card['revision']],
                    default=>throw new InvalidArgumentException('Unknown opportunity action.'),
                };
                if($action==='prepare'){
                    if(!$card['can_prepare'])throw new RuntimeException('This idea cannot be prepared.',409);
                    $work=$card['work']+['binding'=>$binding,'report'=>true,'focus'=>$card['objective']];
                    $key=hash('sha256',json_encode([$binding,$work['tool'],$work['primary'],$work['sources'],$card['id']],JSON_THROW_ON_ERROR));
                    if(!vp3_initiative_enqueue_v1($pdo,$live,'initiative.prepare',$work,$key))throw new RuntimeException('Preparation is already queued or unavailable.',409);
                }
                // Keep the native opportunity board and owner review on the same occurrence.
                require_once __DIR__.'/agent-owner-decisions-v6.php';
                if(vp3_owner_ready_v6($pdo)&&!$card['native']){
                    $scope=vp3_role_scope_v3($live,$binding);
                    $id=vp3_owner_key_v6($scope,'brainstorm','opportunity',vp3_owner_opportunity_ref_v6($card));
                    if($action==='snooze'){
                        $pdo->prepare("UPDATE vp3_owner_decisions_v6 SET response='deferred',snooze_until=?,changed_epoch=?,
                            version_no=version_no+1 WHERE ".VP3_ROLE_WHERE_V3.' AND decision_id=?')
                            ->execute([$control['until'],time(),...$scope,$id]);
                    }else{
                        $pdo->prepare("UPDATE vp3_owner_decisions_v6 SET expiry_epoch=?,changed_epoch=?,version_no=version_no+1
                            WHERE ".VP3_ROLE_WHERE_V3.' AND decision_id=?')->execute([time(),time(),...$scope,$id]);
                    }
                }
                vp3_opportunity_save_control($live,$binding,$card['id'],$control);
                return;
            }
            throw new RuntimeException('The opportunity changed. Refresh before reviewing it.',409);
        });
    });
}

function vp3_opportunity_announce(PDO $pdo,array $user,array $binding):void
{
    $agent=vp3_initiative_binding_agent_v1($binding);$chat=$binding['conversation_id'];
    if(!schema_metadata_table_exists($pdo,'vp3_specialist_events_v1'))return;
    $board=vp3_opportunity_board($pdo,$user,$agent,$chat);
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    $track=vp3_owner_ready_v6($pdo);
    if(!$track&&!$board['alerts'])return;
    $now=time();
    foreach($board['items'] as $card){
        if($card['native'])continue;
        $ref=$card['id'];
        if($track){
            require_once __DIR__.'/agent-role-continuity-v3.php';
            require_once __DIR__.'/agent-specialist-runtime-v1.php';
            $access??=vp3_specialist_runtime_access_v1($pdo,$user,'brainstorm',true);
            if(empty($access['allowed']))return;
            $scope??=vp3_role_scope_v3($user,$binding);
            $authority??=vp3_role_epoch_v3($user,'brainstorm',$access);
            $ref=vp3_owner_opportunity_ref_v6($card);
            // An in-place upgrade may already have delivered the previous stable-ID event.
            $prior??=$pdo->prepare("SELECT message_id FROM vp3_specialist_events_v1 WHERE ".VP3_ROLE_WHERE_V3."
                AND specialist='brainstorm' AND kind='opportunity' AND source_key IN (?,?,?)
                AND state IN ('pending','posted','recovered') LIMIT 1");
            $prior->execute([...$scope,$card['id'],$card['previous']['id'],vp3_owner_opportunity_ref_v6($card['previous'])]);
            if($prior->fetchColumn()!==false)continue;
            vp3_owner_record_v6($pdo,$scope,'brainstorm','opportunity',$ref,$card['id'],$authority,
                'opportunity',$card['priority'],$now,$now+604800,(int)$card['run'],
                sources:$card['work']['sources'],primary:$card['work']['primary']);
        }
        if(!$board['alerts']||$card['priority']!=='high')continue;
        require_once __DIR__.'/specialist-events-v1.php';
        vp3_specialist_event_record_v1($pdo,(int)$user['id'],'brainstorm','opportunity',$ref,$ref,
            ['agent'=>$agent,'chat'=>$chat,'revision'=>$binding['revision']]);
    }
}

function vp3_opportunity_event_card(PDO $pdo,array $row,array $user):?array
{
    $board=vp3_opportunity_board($pdo,$user,(int)$row['agent_id'],(int)$row['chat_id']);
    return $board['alerts']?vp3_opportunity_match_event_v1($row,$board['items']):null;
}

function vp3_opportunity_match_event_v1(array $row,array $items):?array
{
    $counts=array_count_values(array_column(array_column($items,'previous'),'id'));
    foreach($items as $card){
        require_once __DIR__.'/agent-owner-decisions-v6.php';
        $keys=[$card['id'],vp3_owner_opportunity_ref_v6($card)];
        $legacy=$card['previous'];
        if($counts[$legacy['id']]===1)array_push($keys,$legacy['id'],vp3_owner_opportunity_ref_v6($legacy));
        if(in_array($row['source_key'],$keys,true)&&$card['priority']==='high'&&!$card['native']){
            $binding=['agent'=>(int)$row['agent_id'],'chat'=>(int)$row['chat_id'],'revision'=>$row['policy_revision']];
            $hash=hash('sha256',json_encode([(int)$row['owner_id'],'brainstorm','opportunity',$row['source_key'],$binding],JSON_THROW_ON_ERROR));
            if(hash_equals($hash,$row['dedupe']))return $card;
        }
    }
    return null;
}

function vp3_opportunity_digest(PDO $pdo,array $user,int $agent,int $chat):array
{
    $board=vp3_opportunity_board($pdo,$user,$agent,$chat);
    if(!$board['alerts'])return [];
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    $track=vp3_owner_ready_v6($pdo);$out=[];$now=time();
    foreach($board['items'] as $card){
        if($card['native']||$card['priority']!=='normal')continue;
        if($track){
            $scope??=vp3_role_scope_v3($user,vp3_initiative_policy_v1($user,$agent));
            $id=vp3_owner_key_v6($scope,'brainstorm','opportunity',vp3_owner_opportunity_ref_v6($card));
            $row=vp3_owner_lookup_v6($pdo,$scope,$id);
            if($row&&(vp3_owner_hold_v6($row,$now)!=='private'||vp3_owner_preference_v6($pdo,$scope,$row,$now)
                ||vp3_owner_corrections_v8($pdo,$scope,$user,[$id],$now)
                ||vp3_owner_importance_v6($row['owner_priority']?:$row['importance'])!=='medium'))continue;
        }
        $out[]=$card;
        if(count($out)===3)break;
    }
    return $out;
}
