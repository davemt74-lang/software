<?php
declare(strict_types=1);

// The same projection pipeline serves streaming replies and saved history.
// Loading the Main Feed does not need the send and inference stack.
require_once __DIR__.'/agent-chat-boundary-v380.php';
require_once __DIR__.'/participant-chat-v1.php';
require_once __DIR__.'/agent-tool-receipts-v1.php';
require_once __DIR__.'/admin-agent-report-v1.php';
require_once __DIR__.'/phone-tracking-chat-v1.php';
require_once __DIR__.'/agent-connection-youtube-chat-v1.php';
require_once __DIR__.'/music-performance-chat-v1.php';
require_once __DIR__.'/agent-connection-gmail-inbox-initial-v1.php';
require_once __DIR__.'/agent-connection-email-followup-v1.php';
require_once __DIR__.'/agent-coordination-chat-v1.php';
require_once __DIR__.'/agent-gmail-capture-chat-v1.php';
require_once __DIR__.'/chat-sources-chat-v1.php';
require_once __DIR__.'/chat-github-watches-v1.php';

function vp3_agent_chat_history_content_v2160(PDO $pdo,array $user,int $agentId,int $conversationId,array $rows,array $input=[],?Vp3ChatCardTimings $timings=null): array
{
    $timings?->start('admin');
    $rows=vp3_admin_report_history_v1($pdo,$user,$agentId,$conversationId,$rows);
    // Replays can enter here through streaming Chat as well as the history APIs.
    require_once __DIR__.'/agent-initiative-research-canvas-v1.php';
    $timings?->start('phone');
    $rows=vp3_phone_chat_history_v1($pdo,$user,$agentId,$conversationId,$rows,$input);
    $ownerId=(int)$user['id'];
    $timings?->start('youtube');
    $rows=agent_connection_youtube_history_v1($pdo,$ownerId,$agentId,$conversationId,$rows);
    $timings?->start('research_canvas');
    $rows=vp3_initiative_research_canvas_history_v1($pdo,$ownerId,$agentId,$conversationId,$rows);
    require_once __DIR__.'/agent-media-research-chat-v1.php';
    $timings?->start('media_research');
    $rows=vp3_media_research_chat_history_v1($pdo,$user,$agentId,$conversationId,$rows);
    $timings?->start('music');
    $rows=vp3_music_performance_chat_history_v1($pdo,$user,$agentId,$conversationId,$rows);
    $timings?->start('gmail');
    $rows=agent_connection_gmail_inbox_chat_history_v1($pdo,$user,$agentId,$conversationId,$rows,$timings);
    $timings?->start('email_followup');
    $rows=agent_connection_email_followup_history_v1($pdo,$user,$agentId,$conversationId,$rows);
    $timings?->start('coordination');
    $rows=vp3_coordination_chat_history_v1($pdo,$user,$agentId,$conversationId,$rows,true,$timings);
    $timings?->start('gmail_capture');
    $rows=vp3_agent_gmail_capture_history_v1($pdo,$user,$agentId,$conversationId,$rows);
    $timings?->start('reviewed_sources');
    $rows=vp3_chat_sources_history_v1($pdo,$user,$agentId,$conversationId,$rows);
    $timings?->start('github_watches');
    $rows=vp3_chat_github_watches_history_v1($pdo,$user,$agentId,$conversationId,$rows);
    foreach($rows as &$row){
        $timings?->start('card_dispatch');
        if(($row['role']??null)!=='assistant')continue;
        $context=json_decode((string)($row['context_json']??''),true);
        if (($context['source']??null)==='fitness_followup_v28') {
            require_once __DIR__.'/fitness-followups-v28.php';
            $row['message']=vp3_fit_replay_v28($pdo,$user,$agentId,$conversationId,(int)$row['id']);
            continue;
        }
        if(($context['source']??null)==='agent_coding_canvas'){
            $timings?->start('coding_canvas');
            require_once __DIR__.'/coding-canvas-chat-v1.php';
            $row=vp3_coding_canvas_chat_history_v1($pdo,$user,$agentId,$conversationId,$row,$context);
            continue;
        }elseif(($context['source']??null)==='agent_screen_insights'){
            $timings?->start('screen_insights');
            require_once __DIR__.'/agent-screen-chat-report-v1.php';
            try{$view=screen_chat_report_projection_v1($pdo,$user,$agentId,$conversationId,(int)$row['id']);}
            catch(Throwable $error){$view=['report'=>null,'answer'=>'The screen-share wrap-up could not be refreshed.'];}
            $row['message']=$view['answer'];
            $context['screen_insights_v1']=$view['report'];
        }elseif(is_array($context['meeting_action_review_v1']??null)){
            $timings?->start('meeting_action');
            $agent=$agentId>0?vp3_agent_chat_resolve_agent_v380($pdo,$user,$agentId):null;
            $principal=vp3_agent_chat_principal_v380($user,$agent);
            require_once __DIR__.'/agent-meeting-chat-actions-v1.php';
            $view=vp3_meeting_chat_projection_v1($pdo,$user,$principal,$conversationId,$context['meeting_action_review_v1']);
            $row['message']=$view['answer'];$context['meeting_action']=$view['meeting_action'];
            unset($context['meeting_action_review_v1']);
        }elseif(is_array($context['meeting_prep_v1']??null)){
            $timings?->start('meeting_prep');
            $prep=vp3_agent_chat_meeting_prep_projection_v2160($pdo,$user,$agentId,$conversationId,$context['meeting_prep_v1']);
            $row['message']=$prep['answer'];
            foreach(['actions','sources','tool_receipt'] as $key)$context[$key]=$prep[$key];
            unset($context['meeting_prep_v1']);
        }elseif(is_string($context['initiative_meeting_prep']??null)){
            $timings?->start('meeting_prep');
            require_once __DIR__.'/agent-initiative-office-records-v1.php';
            $prep=vp3_initiative_meeting_prep_projection_v1($pdo,$user,$agentId,$conversationId,(int)$row['id']);
            $row['message']=$prep['answer']??'The saved meeting prep is no longer current.';
            $context['actions']=$prep['actions']??[];
            $context['sources']=$prep['sources']??[];
            $context['tool_receipt']=$prep['tool_receipt']??null;
            if($prep===null)unset($context['initiative_followthrough'],$context['initiative_action'],
                $context['initiative_work'],$context['initiative_followthrough_state'],$context['initiative_output']);
            unset($context['initiative_meeting_prep']);
        }else continue;
        $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }
    unset($row);
    $timings?->start('music');
    return vp3_music_performance_history_guard_v1($pdo,$user,$agentId,$conversationId,$rows);
}

function vp3_agent_chat_meeting_prep_projection_v2160(PDO $pdo,array $user,int $agentId,int $conversationId,array $binding): array
{
    require_once __DIR__.'/agent-calendar-prep-v1.php';
    if(($binding['conversation_id']??null)===$conversationId&&is_array($binding['evidence']??null)){
        $prep=vp3_calendar_prep_replay_v1($pdo,$user,$agentId,$conversationId,$binding['evidence']);
        return array_intersect_key($prep,array_flip(['answer','sources','actions','tool_receipt']));
    }
    return ['answer'=>'The saved meeting prep is unavailable. You can ask for current prep in Chat.',
        'sources'=>[],'actions'=>[],'tool_receipt'=>vp3_tool_receipt_v1('calendar.read','list','no_matches')];
}
