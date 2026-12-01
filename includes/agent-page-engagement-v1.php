<?php
declare(strict_types=1);

require_once __DIR__.'/agent-activity-scope-v1.php';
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
