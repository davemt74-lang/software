<?php
declare(strict_types=1);

require_once __DIR__.'/agent-activity-scope-v1.php';
require_once __DIR__.'/agent-page-specialists-v1.php';
require_once __DIR__.'/agent-initiative-runtime-v1.php';
require_once __DIR__.'/agent-initiative-voice-v1.php';

/** Reuse the opted-in Agent's existing destination. Visiting a page never
 * creates a conversation or turns Initiative on. */
function vp3_agent_page_scope_v1(PDO $pdo,array $user,int $agentId): array
{
    $scope=vp3_agent_activity_scope_v1($pdo,$user,$agentId,0);
    $policy=vp3_initiative_policy_v1($scope['user'],$agentId);
    $cid=($policy['enabled']??null)===true?(int)($policy['conversation_id']??0):0;
    if($cid>0&&!vp3_agent_chat_conversation_v380($pdo,$cid,(int)$scope['user']['id'],$scope['agent']))
        throw new RuntimeException('The Agent conversation changed.',403);
    return array_replace($scope,['conversation_id'=>$cid,'policy'=>$policy]);
}

function vp3_agent_page_state_v1(PDO $pdo,array $scope): array
{
    $cid=$scope['conversation_id'];$latest=0;
    if($cid>0){$q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM chat_messages WHERE conversation_id=?');$q->execute([$cid]);$latest=(int)$q->fetchColumn();}
    return ['contract'=>'vp3.agent.page-engagement.v1','owner_user_id'=>(int)$scope['user']['id'],
        'agent_id'=>$scope['agent_id'],'conversation_id'=>$cid,'enabled'=>$cid>0,
        'policy_revision'=>$cid>0?(string)$scope['policy']['revision']:'','latest_id'=>$latest];
}

/** Select the newest dated current finding, preserving the specialist's priority order for ties. */
function vp3_agent_page_finding_v1(array $rows): ?array
{
    $best=null;$bestTime=-1;
    foreach($rows as $row){
        if(!empty($row['held'])||in_array($row['state'],['closed','resolved','dismissed'],true)
            ||in_array($row['proposed_action'],['prepare','ignore','silent'],true)
            ||in_array($row['scan_disposition']??null,['already_handled','already_offered','handoff_cancelled','handoff_paused'],true))continue;
        $time=is_string($row['source_at']??null)?(strtotime($row['source_at'])?:0):0;
        foreach($row['timeline'] as $stage=>$at){
            if($stage==='Last scan of this version')continue;
            if(is_string($at))$time=max($time,strtotime($at)?:0);
        }
        if($time>$bestTime){$best=$row+['activity_epoch'=>$time];$bestTime=$time;}
    }
    return $best;
}

/** Speech for a posted finding goes through the same live voice claim as Chat. */
function vp3_agent_page_post_voice_v1(PDO $pdo,int $cid,string $href): ?array
{
    parse_str((string)parse_url($href,PHP_URL_QUERY),$params);
    $id=(int)($params['message_id']??0);
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE conversation_id=? AND id=? AND role='assistant' AND user_id IS NULL");
    $q->execute([$cid,$id]);$post=json_decode((string)$q->fetchColumn(),true);
    $out=$post['initiative_output']??[];
    if(($post['source']??null)!=='agent_initiative'||!is_int($post['initiative_run_id']??null)
        ||in_array($out['delivery_preference']??null,['text','silent'],true)
        ||(($out['type']??null)==='initiative_chat_check_in'&&($out['delivery_preference']??null)!=='voice'))return null;
    return ['message_id'=>$id,'run_id'=>$post['initiative_run_id'],'voice_allowed'=>true];
}

function vp3_agent_page_opener_v1(PDO $pdo,array $scope,string $page): ?array
{
    $family=vp3_agent_page_specialist_v1($page);
    if($family===null||$scope['conversation_id']<1)return null;
    require_once __DIR__.'/agent-finding-report-v1.php';
    $agent=$scope['agent_id'];$cid=$scope['conversation_id'];
    try{
        $permission=vp3_specialist_runtime_assert_v1($pdo,$scope['user'],$family,true);
        $report=vp3_finding_report_v1($pdo,$scope['user'],$agent,$cid,$family);
        vp3_specialist_runtime_assert_v1($pdo,$scope['user'],$family,true,vp3_specialist_runtime_stamp_v1($permission));
    }
    catch(RuntimeException $e){if(in_array($e->getCode(),[403,404,409],true))return null;throw $e;}
    if(!in_array($report['coverage'],['ready','limited'],true))return null;
    $finding=vp3_agent_page_finding_v1($report['rows']);
    $query=http_build_query(['agent_id'=>$agent,'conversation_id'=>$cid,'specialist'=>$family]);
    $opener=['page'=>$page,'name'=>$permission['display_name']?:$report['name'],'report_url'=>url('/agent-finding-report.php?'.$query),
        'chat_url'=>null,'speech_enabled'=>false];
    $autoVoice=chat_settings_agent_auto_greet_enabled_v237($pdo,$scope['user'])&&chat_settings_agent_voice_enabled_v237($pdo,$scope['user']);
    // A newer unanswered Chat question takes precedence over a standing catalog or calendar finding.
    // Re-use the exact reply verifier and never revive a held/private finding through this second path.
    $blocked=false;
    foreach($report['rows'] as $row)if(vp3_agent_page_finding_v1([$row])===null){$blocked=true;break;}
    if(!$blocked){
        $engagements=vp3_top_of_mind_open_engagements_v1($pdo,$scope['user'],$scope['principal'],$agent,$cid,$family);
        $latest=$engagements[$family]['open_engagements'][0]??null;
        if($latest){
            $q=$pdo->prepare('SELECT created_at FROM chat_messages WHERE conversation_id=? AND id=?');
            $q->execute([$cid,$latest['message_id']]);$at=$q->fetchColumn();
            if($at&&(!$finding||(strtotime($at.' UTC')?:0)>=$finding['activity_epoch'])){
                $opener['chat_url']=$latest['result_url'];
                if($autoVoice)$opener['post_voice']=vp3_agent_page_post_voice_v1($pdo,$cid,$latest['result_url']);
                $text=trim($latest['title'].' '.$latest['question']);
                return $opener+['token'=>hash('sha256',$latest['message_id'].'|'.$text),'text'=>vp3_agent_activity_text_v1($text,720)];
            }
        }
    }
    if(!$finding){
        if($report['coverage']!=='ready')return null;
        $opener['speech_enabled']=$autoVoice;
        $prompt=match($family){
            'planning'=>'Would you like to review your schedule or plan something new?',
            'media'=>'Would you like to revisit a recent listen or find something new?',
            'canvas'=>'Which canvas would you like to work on?',
            'transcripts'=>'Which transcript would you like to review?',
        };
        return $opener+['token'=>hash('sha256',$family.'|quiet'),'text'=>$prompt];
    }
    $summary=$finding['result']?:$finding['summary'];
    $parts=array_unique(array_filter([$finding['title'],$summary,$finding['question']]));
    $text=implode(' ',array_map(static fn($part)=>preg_match('/[.!?]$/u',trim($part))?trim($part):trim($part).'.',$parts));
    $opener['report_url'].='#finding-'.$finding['token'];
    $opener['chat_url']=$finding['url'];
    if($autoVoice&&$finding['url'])$opener['post_voice']=vp3_agent_page_post_voice_v1($pdo,$cid,$finding['url']);
    $opener['speech_enabled']=$autoVoice
        &&in_array($finding['proposed_action'],['ask','report'],true)&&$finding['url']===null;
    return $opener+['token'=>$finding['token'],'text'=>vp3_agent_activity_text_v1($text,720)];
}

/** Only current, receipt-backed proactive results, never a raw unread backlog
 * or routine Gmail digest. Validation is shared with Chat's native delivery. */
function vp3_agent_page_updates_v1(PDO $pdo,array $scope,int $after): array
{
    if($scope['conversation_id']<1)return [];
    $q=$pdo->prepare("SELECT id,context_json FROM chat_messages WHERE conversation_id=? AND id>?
        AND role='assistant' AND user_id IS NULL ORDER BY id DESC LIMIT 15");
    $q->execute([$scope['conversation_id'],$after]);$updates=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $post=json_decode((string)$row['context_json'],true);
        $notice=in_array($post['source']??null,['agent_initiative_morning_brief','agent_initiative_reminder'],true);
        if(!$notice&&($post['source']??null)!=='agent_initiative')continue;
        $id=(int)$row['id'];$run=$notice?$id:($post['initiative_run_id']??0);
        if(!is_int($run)||$run<1)continue;
        $context=['scope'=>$scope,'policy'=>$scope['policy'],'live_notice'=>$notice];
        try{$verified=vp3_initiative_voice_live_record_v1($pdo,$context,$run,$id,true);}
        catch(Vp3InitiativeVoiceRefusalV1|Vp3InitiativeSourcesChangedV1|Vp3InitiativeSourceProofUnavailableV1){continue;}
        // A source may explicitly request text-only presentation.
        $preference=$post['initiative_output']['delivery_preference']??null;
        $updates[]=['message_id'=>$id,'run_id'=>$run,'live_notice'=>$notice,
            'text'=>vp3_agent_activity_text_v1($verified['text'],600),
            'voice_allowed'=>($post['initiative_output']['type']??null)==='initiative_chat_check_in'
                ?$preference==='voice':!in_array($preference,['text','silent'],true),
            'url'=>vp3_agent_activity_chat_href_v1($scope['agent_id'],$scope['conversation_id']).'&message_id='.$id];
        break; // One useful engagement, even if several specialists finish together.
    }
    return $updates;
}

function vp3_agent_page_pulse_v1(PDO $pdo,array $scope,array $input): array
{
    $cid=$scope['conversation_id'];$revision=$scope['policy']['revision']??'';
    if($cid<1||($input['conversation_id']??null)!==$cid||($input['policy_revision']??null)!==$revision)
        throw new RuntimeException('The Agent destination changed.',409);
    foreach(['visible','focused','page_busy'] as $key)if(!is_bool($input[$key]??null))throw new RuntimeException('Invalid page observation.',422);
    $tab=$input['activity_tab']??null;$at=$input['activity_observed_at']??null;$sequence=$input['activity_sequence']??null;
    $after=$input['after_id']??null;
    if(!is_string($tab)||!preg_match('/\A[a-f0-9]{32}\z/D',$tab)||!is_int($at)||abs($at-(int)floor(microtime(true)*1000))>90000
        ||!is_int($sequence)||$sequence<1||$sequence>2147483647||!is_int($after)||$after<0)
        throw new RuntimeException('Invalid page observation.',422);
    $binding=['owner_user_id'=>(int)$scope['user']['id'],'agent_id'=>$scope['agent_id'],
        'conversation_id'=>$cid,'policy_revision'=>$revision];
    // Never store a full URL, page text, form values or a client-supplied Agent binding.
    agent_activity_v94_record($scope['user'],'agent_page','idle',[
        'conversation_id'=>$cid,'visible'=>$input['visible'],'focused'=>$input['focused'],'page_busy'=>$input['page_busy'],
        'activity_tab'=>$tab,'activity_observed_at'=>$at,'activity_sequence'=>$sequence,
        'task_title'=>'VP3 member page','task_kind'=>'agent_page'], 'member_page_presence',$binding);
    $state=vp3_agent_page_state_v1($pdo,$scope);
    $state['updates']=$input['visible']&&$input['focused']&&!$input['page_busy']
        &&vp3_initiative_owner_present_v1($pdo,$scope['user'],$cid,true)?vp3_agent_page_updates_v1($pdo,$scope,$after):[];
    return $state;
}
