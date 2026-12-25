<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
require_once dirname(__DIR__).'/includes/phone-managed-ui-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';

vp3_phone_http_headers_v1();
try {
    vp3_phone_http_transport_v1();
    $user = current_user();
    if (!$user) throw new RuntimeException('Sign in.', 401);
    if (!has_permission('account.access', $user) || !has_permission('chat.access', $user)
        || !hash_equals(vp3_catch_up_page_binding_v1($user),
        (string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'] ?? ''))) throw new RuntimeException('Session changed.', 403);

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        $action = $_GET['action'] ?? 'state';
        if (!in_array($action,['dashboard','dashboard_catalog','dashboard_transcripts','state','history','trip_history','location_memory','places','information_list','push_notice','push_status'],true)) throw new RuntimeException('Unknown action.',422);
        $input = [];
        if($action==='push_status'||$action==='dashboard_transcripts')$input=['device_id'=>$_GET['device_id']??null];
        if ($action === 'push_notice') $input=['notice_ref'=>$_GET['notice_ref']??null];
        if ($action === 'information_list') $input=['device_id'=>$_GET['device_id']??null,'focus_exchange_id'=>$_GET['focus_exchange_id']??null];
        if ($action === 'trip_history') $input=['device_id'=>$_GET['device_id']??null,'before'=>$_GET['before']??null];
        if ($action === 'history') {
            $deviceId = $_GET['device_id'] ?? null;
            if (!is_string($deviceId) || !preg_match('/^[0-9a-f]{32}$/D',$deviceId)) throw new RuntimeException('Choose a phone.',422);
            $before = $_GET['before'] ?? null;
            if ($before !== null && (!is_string($before) || !preg_match('/^[1-9][0-9]{0,11}$/D',$before))) {
                throw new RuntimeException('Invalid history page.',422);
            }
            $input = ['device_id'=>$deviceId,'before'=>$before === null ? null : (int)$before];
        }
    } elseif ($method === 'POST') {
        $input = ($_GET['information_file']??null)==='1'?vp3_phone_file_http_json_v1(['information_create_file']):vp3_phone_http_json_v1([],['phone_response'=>12288]);
        if (!is_string($input['csrf_token'] ?? null) || !hash_equals(csrf_token(), $input['csrf_token'])) {
            throw new RuntimeException('Session expired.', 419);
        }
        $action = $input['action'] ?? null;
        if (!in_array($action, ['dashboard_send','dashboard_access','dashboard_budget','dashboard_approve','dashboard_notify','dashboard_revoke','transcript_settings','transcript_configure','media_review_get','media_review_mark','media_review_approve','media_review_retake','media_review_cancel','media_review_replace_preview','media_review_replace','phone_assist','phone_followup','phone_response','push_test_owner','invite','approve','deny','request_start','stop','revoke','set_preferences','editor_access','editor_destination','push_location','owner_trip_start','owner_trip_end','owner_trip_pause','owner_trip_resume','owner_location_fix','owner_location_stop',
            'owner_trip_change_destination','owner_trip_dismiss_pickup','owner_trip_save_shortcut','owner_trip_remove_shortcut','owner_trip_route_set','owner_trip_eta_alerts_set','owner_trip_eta_refresh',
            'owner_pickup_request_dismiss','owner_trip_here','owner_trip_delay','route_errands','drive_discovery_set','drive_discovery_scan','drive_discovery_search','location_memory_write','owner_trip_stop_preview','owner_trip_stop_set','owner_trip_stop_suggestion','owner_trip_guest_set','owner_trip_guest_toggle','owner_trip_stop_remember',
            'set_holder_place_access','request_history','stop_history','delete_history','save_place','delete_place','save_destination','favorite_destination','save_communication_grants','agent_access','agent_notifications','information_create','information_work','information_cancel','information_remind','information_delete','information_create_file','information_download','dialer_send','dialer_cancel','managed_prepare','managed_cancel','managed_reconcile','managed_end','managed_pilot_dispatch','managed_recording_withdraw','handoff_approve','handoff_owner_cancel'], true)) {
            throw new RuntimeException('Unknown action.', 422);
        }
        unset($input['action'], $input['csrf_token']);
    } else {
        header('Allow: GET, POST');
        throw new RuntimeException('Method not allowed.', 405);
    }
    $pdo = db();
    if (!$pdo || !vp3_phone_schema_ready_v1($pdo)) throw new RuntimeException('Upgrade required.', 503);
    $owner = (int)$user['id'];
    // These versioned settings use expected_revision; the shared UI also sends a request nonce.
    if(in_array($action,['editor_access','editor_destination','owner_trip_eta_refresh'],true))unset($input['request_id']);
    if(in_array($action,['phone_response','route_errands','drive_discovery_scan','owner_trip_eta_refresh','owner_trip_stop_preview'],true)&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if($action==='route_errands'){
        require_once dirname(__DIR__).'/includes/phone-route-errands-v1.php';
        $device=$input['device_id']??null;$trip=$input['trip_ref']??null;
        if(array_diff(array_keys($input),['device_id','trip_ref','request_id'])||
            (($device!==null||$trip!==null)&&(!vp3_phone_trip_controls_ref_v1($device)||!vp3_phone_trip_controls_ref_v1($trip))))throw new RuntimeException('Choose an active trip.',422);
    }
    $result = match ($action) {
        'dashboard','dashboard_catalog','dashboard_transcripts','dashboard_send','dashboard_access','dashboard_budget','dashboard_approve','dashboard_notify','dashboard_revoke'=>vp3_phone_dashboard_owner_v1($pdo,$user,$action,$input),
        'transcript_settings','transcript_configure'=>vp3_phone_transcript_owner($pdo,$user,$action,$input),
        'route_errands'=>['errands'=>vp3_route_errand_choices_v1($pdo,$owner,$device,$trip)],
        'location_memory','location_memory_write'=>vp3_location_memory_owner_v1($pdo,$owner,$action,$input),
        'drive_discovery_set','drive_discovery_scan','drive_discovery_search'=>vp3_phone_drive_owner_v1($pdo,$owner,$action,$input),
        'media_review_get','media_review_mark','media_review_approve','media_review_retake','media_review_cancel','media_review_replace_preview','media_review_replace'
            =>vp3_phone_media_review_owner_v1($pdo,$owner,$action,$input,static fn()=>vp3_phone_agent_workspace_owner_v1($pdo,$user,true)),
        'push_location','owner_trip_start','owner_trip_end','owner_trip_pause','owner_trip_resume','owner_location_fix','owner_location_stop'=>vp3_phone_owner_location_action_v1($pdo,$owner,$action,$input),
        'owner_trip_delay'=>vp3_phone_trip_delay_owner_v1($pdo,$owner,$input),
        'owner_trip_route_set'=>vp3_phone_trip_route_owner_v1($pdo,$owner,$input),
        'owner_trip_eta_alerts_set'=>vp3_phone_trip_route_owner_v1($pdo,$owner,$input,true),
        'owner_trip_eta_refresh'=>vp3_phone_trip_route_owner_refresh_v1($pdo,$owner,$input),
        'owner_trip_stop_preview','owner_trip_stop_set'=>vp3_phone_trip_stop_owner_v1($pdo,$owner,$action,$input),
        'owner_trip_stop_suggestion'=>vp3_phone_trip_stop_suggestion_owner_v1($pdo,$owner,$input),
        'owner_trip_guest_toggle'=>vp3_phone_trip_guest_toggle_v1($pdo,$owner,$input),
        'owner_trip_guest_set'=>vp3_phone_trip_guest_owner_v1($pdo,$owner,$input),
        'owner_trip_stop_remember'=>vp3_phone_trip_stop_history_owner_v1($pdo,$owner,$input),
        'owner_trip_change_destination','owner_trip_dismiss_pickup'=>vp3_phone_trip_destination_owner_v1($pdo,$owner,$action,$input),
        'owner_pickup_request_dismiss','owner_trip_here'=>vp3_phone_trip_meetup_owner_v1($pdo,$owner,$action,$input),
        'owner_trip_save_shortcut','owner_trip_remove_shortcut'=>vp3_phone_trip_shortcut_owner_v1($pdo,$owner,$action,$input),
        'phone_response'=>vp3_reply_action_v1($pdo,$owner,$input),
        'phone_followup'=>vp3_followup_action_v1($pdo,$owner,$input),
        'phone_assist'=>vp3_phone_assist_owner_v1($pdo,$owner,$input),
        'push_notice','push_status','push_test_owner'=>vp3_phone_notification_owner_v1($pdo,$owner,$action,$input,time()),
        'editor_access'=>vp3_phone_editor_owner_v1($pdo,$owner,$input,static fn()=>vp3_phone_agent_workspace_owner_v1($pdo,$user,true)),
        'editor_destination'=>vp3_phone_project_owner_v1($pdo,$owner,$input,static fn()=>vp3_phone_agent_workspace_owner_v1($pdo,$user,true)),
        'agent_notifications'=>vp3_phone_owner_agent_notifications_v1($pdo,$user,$input),
        'agent_access'=>vp3_phone_agent_device_owner_action_v1($pdo,$user,$input),
        'information_list','information_create','information_work','information_cancel','information_remind','information_delete','information_create_file','information_download' => vp3_phone_information_owner_v1($pdo,$owner,$action,['with_progress'=>true]+$input),
        'dialer_send','dialer_cancel' => vp3_phone_dialer_owner_v1($pdo,$owner,$action,$input),
        'managed_prepare','managed_cancel','managed_reconcile','managed_end','managed_pilot_dispatch','managed_recording_withdraw' => vp3_managed_ui_owner_action_v1($pdo,$user,$action,$input,time()),
        'handoff_approve','handoff_owner_cancel' => vp3_phone_handoff_owner_v1($pdo,$user,$action,$input,time()),
        'save_communication_grants' => vp3_phone_communication_owner_v1($pdo,$owner,$input),
        'trip_history' => ['trip_history'=>vp3_phone_trip_history_owner_v1($pdo,$owner,$input)],
        'history' => vp3_phone_history_read_v1($pdo,$owner,$input['device_id'],$input['before']),
        'places','save_place','delete_place','save_destination','favorite_destination' => vp3_phone_places_owner_v1($pdo,$owner,$action,$input),
        'approve','request_start' => isset($input['chat_origin']) ? vp3_phone_chat_map_command_v1($pdo,$user,$action,$input)
            : vp3_phone_owner_v1($pdo,$owner,$action,$input),
        default => vp3_phone_owner_v1($pdo,$owner,$action,$input)
    };
    if ($action === 'state') {
        $result['editor_projects']=[];
        if(vp3_participant_scope_v1()===null&&schema_metadata_table_exists($pdo,'video_editor_projects')){
            foreach(vp3_phone_sql_v1($pdo,'SELECT id,title FROM video_editor_projects WHERE user_id=? ORDER BY updated_at DESC,id DESC LIMIT 100',[$owner])->fetchAll(PDO::FETCH_ASSOC) as $p)
                $result['editor_projects'][]=['id'=>(int)$p['id'],'title'=>(string)$p['title']];
        }
        $result['agent_choices']=[vp3_phone_agent_workspace_agent_v1($pdo,$owner,0)];
        if(schema_metadata_table_exists($pdo,'user_agents'))foreach(vp3_phone_sql_v1($pdo,'SELECT id,display_name FROM user_agents WHERE owner_user_id=? AND is_active=1 ORDER BY display_name,id LIMIT 100',[$owner])->fetchAll(PDO::FETCH_ASSOC) as $candidate)$result['agent_choices'][]=['id'=>(int)$candidate['id'],'name'=>$candidate['display_name']];
        $result['devices']=vp3_paired_phone_owner_links_v1($pdo,$owner,$result['devices']);
        if (vp3_participant_scope_v1()===null) {
            require_once dirname(__DIR__).'/includes/owner-phone-alerts-v1.php';
            $personal=array_flip(array_column(vp3_owner_pwa_devices_v1($pdo,$owner,time()),'id'));
            $result['devices']=vp3_phone_camera_map_devices_v1($pdo,$owner,$result['devices']);
            $result['devices']=vp3_phone_communication_map_v1($pdo,$owner,$result['devices'],time());
            if(vp3_phone_handoff_ready_v1($pdo)||vp3_phone_push_ready_v1($pdo)||vp3_phone_agent_workspace_ready_v1($pdo)||vp3_phone_editor_ready_v1($pdo)){
                foreach($result['devices'] as &$public){
                    if(isset($personal[$public['id']]))$public['owner_pwa']=true;
                    $q=$pdo->prepare('SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?');$q->execute([$owner,$public['id']]);$d=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
                    if($d){$public['handoff']=vp3_phone_handoff_view_v1($pdo,$d,time(),true);$public['push']=vp3_phone_push_view_v1($pdo,$d,time(),false);$public['agent_access']=vp3_phone_agent_device_owner_view_v1($pdo,$d);$public['editor_access']=vp3_phone_editor_view_v1($pdo,$d);}
                }unset($public);
            }
        }
    }
    if ($action === 'invite' && !empty($result['invite'])) {
        $result['phone_url'] = url('/phone-location.php').'#invite='.rawurlencode($result['invite']);
    }
    vp3_phone_http_send_v1($result);
} catch (Throwable $error) {
    vp3_phone_http_error_v1($error);
}
