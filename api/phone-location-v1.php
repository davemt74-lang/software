<?php
declare(strict_types=1);

// The holder cookie only reaches this path. Do not widen its scope for
// diagnostics or route diagnostic requests through ordinary camera actions.
if (array_key_exists('diagnostics_r7', $_GET)) {
    if ($_GET === ['diagnostics_r7'=>'1']) {
        define('VP3_PHONE_DIAGNOSTICS_HOLDER_R7', true);
        require __DIR__.'/phone-diagnostics-r7.php';
    } elseif ($_GET === ['diagnostics_r7'=>'2']) {
        define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
        require_once dirname(__DIR__).'/includes/phone-diagnostics-bootstrap-r7.php';
        require_once dirname(__DIR__).'/includes/phone-signal-r7.php';
        phone_signal_holder_r7();
    } else {
        http_response_code(422);
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json');
        echo '{"ok":false}';
    }
    exit;
}

// Keep the paired credential confined to its original path, including for
// temporary audio and votes. Studio has a separate owner-only endpoint.
if($_GET===['mix_review'=>'1']){
    define('VP3_STEM_MASTER_HOLDER',true);
    require __DIR__.'/stem-mastering.php';
    exit;
}

if(($_GET['companion_remote']??null)==='1'){
    define('VP3_COMPANION_REMOTE_HOLDER',true);
    require __DIR__.'/companion-tools-v1.php';
    exit;
}

// The paired-device cookie is scoped to this exact path. Keep private owner
// routes here without broadening that holder credential's cookie authority.
$workspaceRoutes=array_values(array_intersect(array_keys($_GET),[
    'workspace','workspace_view','workspace_email','workspace_canvas','workspace_image','workspace_media','workspace_calls','workspace_documents',
]));
if ($workspaceRoutes) {
    if (count($workspaceRoutes)!==1 || $_GET[$workspaceRoutes[0]]!=='1') {
        http_response_code(422);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        echo '{"ok":false,"error":"Choose one Phone Agent workspace route."}';
        exit;
    }
    if ($workspaceRoutes[0]==='workspace') require __DIR__.'/phone-agent-workspace-v1.php';
    elseif ($workspaceRoutes[0]==='workspace_view') require dirname(__DIR__).'/includes/phone-agent-workspace-view-v1.php';
    elseif ($workspaceRoutes[0]==='workspace_calls') {
        define('VP3_PHONE_AGENT_EMAIL_CALLS_V1',true);
        require __DIR__.'/agent-email-calls-v1.php';
    }
    else {
        require_once dirname(__DIR__).'/includes/bootstrap.php';
        define('VP3_PHONE_AGENT_NATIVE_V1',substr($workspaceRoutes[0],10));
        require dirname(__DIR__).'/includes/phone-agent-workspace-native-v1.php';
        vp3_phone_agent_native_dispatch_v1(VP3_PHONE_AGENT_NATIVE_V1);
    }
    exit;
}

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-v1.php';

vp3_phone_http_headers_v1();
// Holder credentials and owner web sessions deliberately have different authority.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
try {
    vp3_phone_http_transport_v1();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new RuntimeException('Method not allowed.', 405);
    }
    // A custom header and no CORS grants also protect same-site sibling origins.
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $expected = (vp3_phone_http_secure_v1() ? 'https://' : 'http://').($_SERVER['HTTP_HOST'] ?? '');
    if (($_SERVER['HTTP_X_VP3_PHONE'] ?? '') !== '1' ||
        ($origin !== '' && strcasecmp($expected, $origin) !== 0) ||
        !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['same-origin','none'], true)) {
        throw new RuntimeException('Invalid origin.', 403);
    }
    $multipart=strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'',2)[0]))==='multipart/form-data';
    if ($multipart && (int)($_SERVER['CONTENT_LENGTH']??0)>VP3_PHONE_RECORD_CHUNK_V1+16384) throw new RuntimeException('Recording chunk too large.',413);
    $mediaSubmission=($_GET['media_submit']??null)==='1';
    if ($mediaSubmission && !$multipart) throw new RuntimeException('Use a media file upload.',422);
    $input = $multipart ? ['action'=>$mediaSubmission?'media_submit_chunk':'camera_record_chunk'] : (($_GET['information_file']??null)==='1'?vp3_phone_file_http_json_v1(['information_attach_file']):vp3_phone_http_json_v1(['camera_offer','camera_map_offer','camera_chat_offer','production_question','production_decline'],['information_chunk'=>270336,'video_scene_frame'=>105000,'task_list_reply'=>270336,'task_list_import'=>24576,'transcript_append'=>36000]));
    $action = $input['action'] ?? null;
    unset($input['action']);
    $transcriptAction=in_array($action,['transcript_list','transcript_begin','transcript_append','transcript_ping','transcript_end'],true);
    $cameraAction = in_array($action, ['camera_status','camera_prepare','camera_start','camera_offer','camera_stop','camera_map_offer','camera_chat_offer'],true);
    $chatAction = in_array($action,['chat_status','chat_send'],true);
    $recordAction=in_array($action,['camera_record_accept','camera_record_review','camera_record_decline'],true);
    $mediaAction=in_array($action,['media_submit_discard','media_submit_status'],true);
    $productionAction=in_array($action,['production_tasks','production_task_read','production_accept','production_decline','production_question'],true);
    $taskListAction=in_array($action,['task_lists','task_list_finish','task_recipe_preview','task_list_import','task_list_resume','task_list_read','task_list_check','task_list_add','task_list_remove','task_list_reply','task_list_preferences','task_list_remind','task_list_reminder_cancel'],true);
    $reviewAction=in_array($action,['media_review_list','media_review_read','media_review_file'],true);
    $handoffTargetAction=in_array($action,['handoff_claim','handoff_check','handoff_finish'],true);
    $mealAction=in_array($action,['meal_status','meal_open','connected_apps'],true);
    if ($action!=='video_scene_frame' && !$transcriptAction && !$taskListAction && !$productionAction && !$reviewAction && !$mediaAction && !$handoffTargetAction && !$multipart && !$recordAction && !$chatAction && !$cameraAction && !$mealAction && !in_array($action, ['dashboard_home','claim','status','trip_eta','trip_history','trip_coming_out','trip_pickup','trip_pickup_withdraw','trip_stop_suggest','pickup_request','pickup_request_withdraw','start','fix','stop','denied','disconnect', 'push_preview','push_named_alerts','push_owner_response','push_owner_response_file','push_lock_screen','push_alert_route',
        'accept_history','decline_history','stop_history','set_place_permission','location_checkin','location_checkout','checkin_label','checkin_forget',
        'accept_arrival','decline_arrival','stop_arrival','trip_acknowledge','holder_save_place','save_communication_profile','information_list','information_accept','information_work','information_remind','information_decline','information_ack','information_reply','information_verify','information_discard','information_chunk','information_attach_file','information_download','dialer_preferences','dialer_claim','dialer_handled','dialer_decline','managed_respond','native_dialthrough_issue','managed_recording_withdraw','handoff_offer','handoff_cancel','push_switch','push_register','push_disable','push_test','push_resolve'], true)) {
        throw new RuntimeException('Unknown action.', 422);
    }
    $name = 'vp3_phone_device_v1';
    $token = (string)($_COOKIE[$name] ?? '');
    // Desktop Chat cannot inspect a phone's path-limited HttpOnly cookie.
    // End only its empty discovery probe here. No device read, session-specific
    // camera operation or invalid credential gets an authentication exception.
    if($token===''&&$action==='camera_status'&&$input===[]&&($_SERVER['HTTP_X_VP3_CHAT_DISCOVERY']??'')==='1'){
        http_response_code(204);
        exit;
    }
    $pdo = db();
    if (!$pdo || !vp3_phone_schema_ready_v1($pdo)) throw new RuntimeException('Upgrade required.', 503);
    if ($action !== 'claim' && !$handoffTargetAction && $token === '') throw new RuntimeException('Pair a phone first.', 401);
    if ($mealAction) {
        require_once dirname(__DIR__).'/includes/phone-meal-v1.php';
        $result=vp3_phone_meal_holder_v1($pdo,$token,$action,$input);
    } elseif ($action==='dashboard_home') {
        $result=vp3_phone_dashboard_holder_v1($pdo,$token,$input);
    } elseif ($action==='video_scene_frame') {
        $result=vp3_scene_accept_frame_v1($pdo,$token,$input);
    } elseif ($handoffTargetAction) {
        $result=vp3_phone_handoff_target_v1($pdo,$token,$action,$input,time());
    } elseif ($multipart) {
        $result=$mediaSubmission ? vp3_phone_media_upload_v1($pdo,$token,$_POST,$_FILES) : vp3_phone_record_upload_v1($pdo,$token,$_POST,$_FILES);
    } elseif ($transcriptAction) {
        $result=vp3_phone_transcript_holder($pdo,$token,$action,$input);
    } elseif ($taskListAction) {
        require_once dirname(__DIR__).'/includes/agent-task-controls-v1.php';
        try {
            if($action==='task_recipe_preview'){
                require_once dirname(__DIR__).'/includes/phone-shared-recipe.php';
                $result=vp3_phone_shared_recipe($pdo,$token,$input);
            }else $result=vp3_task_phone_holder_v3($pdo,$token,$action,$input);
        }
        catch(InvalidArgumentException $e) { throw new RuntimeException('Invalid shared list request.',422); }
    } elseif ($productionAction) {
        $result=vp3_production_holder_v1($pdo,$token,$action,$input);
    } elseif ($reviewAction) {
        $result=vp3_phone_media_review_holder_v1($pdo,$token,$action,$input);
        if($action==='media_review_file'){
            $asset=$result['asset'];
            header('Content-Type: '.$asset['mime_type']);
            header('Content-Disposition: inline');
            header('Content-Security-Policy: default-src \'none\'; sandbox');
            readfile(STONEFELLOW_ROOT.'/'.ltrim($asset['file_path'],'/'));
            exit;
        }
    } elseif ($mediaAction) {
        $result=$action==='media_submit_status'?vp3_phone_media_status_v1($pdo,$token,$input):vp3_phone_media_discard_v1($pdo,$token,$input);
    } elseif ($recordAction) {
        $result=vp3_phone_record_holder_v1($pdo,$token,substr($action,14),$input);
    } elseif ($chatAction) {
        require_once dirname(__DIR__).'/includes/paired-phone-agent-v1.php';
        $result = vp3_paired_phone_chat_v1($pdo,$token,$action,$input);
    } elseif ($cameraAction) {
        require_once dirname(__DIR__).'/includes/phone-camera-v1.php';
        require_once dirname(__DIR__).'/includes/phone-camera-http-v1.php';
        $result = vp3_phone_camera_holder_v1($pdo,$token,substr($action,7),$input);
        $result['ice_servers'] = vp3_phone_camera_ice_v1($result['camera'] ?? null);
    } else {
        $result = vp3_phone_device_v1($pdo, $token, $action, $input);
    }
    if ($action === 'claim' || ($action==='handoff_finish'&&isset($result['token']))) {
        // Keep the credential out of script-readable storage. Server-side expiry
        // and revocation remain authoritative throughout the cookie lifetime.
        setcookie($name, $result['token'], ['expires'=>time()+365*86400,
            'path'=>url('/api/phone-location-v1.php'), 'secure'=>vp3_phone_http_secure_v1(),
            'httponly'=>true, 'samesite'=>'Strict']);
    }
    unset($result['token']);
    vp3_phone_http_send_v1($result);
    // The authenticated, committed status response is complete before any CLI wake-up.
    if($action==='status'&&isset($result['device']['push']['delivery'])){
        try{
            require_once dirname(__DIR__).'/includes/phone-push-cron-v1.php';
            vp3_phone_push_after_status_v1($result['device'],time());
        }catch(Throwable){error_log('VP3 notification recovery unavailable. Check the dedicated cron in Admin Phone.');}
    }
} catch (Throwable $error) {
    vp3_phone_http_error_v1($error);
}
