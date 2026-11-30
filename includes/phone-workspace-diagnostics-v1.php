<?php
declare(strict_types=1);

/** Closed metadata only: never publish an exception message, query or argument. */
function vp3_phone_workspace_failure_v1(Throwable $error): array
{
    $components=[
        'vp3_phone_workspace_scope_v1'=>'access', 'vp3_phone_workspace_live_user_v1'=>'access',
        'vp3_phone_workspace_numbers_v1'=>'connections', 'vp3_phone_workspace_selected_v1'=>'connections',
        'vp3_phone_workspace_contacts_ready_v1'=>'contacts', 'vp3_phone_workspace_contacts_v1'=>'contacts',
        'vp3_phone_workspace_legacy_calls_v1'=>'call_history', 'vp3_phone_workspace_caller_first_v1'=>'caller_history',
        'vp3_phone_browser_live_call_v1'=>'active_call', 'vp3_phone_recording_workspace_v1'=>'voicemail',
        'vp3_phone_recording_policy_v1'=>'recording_settings', 'vp3_phone_voicemail_settings_v1'=>'voicemail_settings',
        'vp3_operator_live_view_v1'=>'live_assistance', 'vp3_phone_companion_cards_v1'=>'call_companion',
        'vp3_phone_browser_config_state_v1'=>'calling_configuration', 'vp3_phone_workspace_state_v1'=>'state',
    ];
    $component='request';
    foreach($error->getTrace() as $frame){
        if(isset($components[$frame['function']??''])){$component=$components[$frame['function']];break;}
    }
    $failure='unexpected_error';
    if($error instanceof PDOException){
        $driver=(int)($error->errorInfo[1]??0);$state=(string)$error->getCode();
        $failure=match(true){
            $state==='42S22'||$driver===1054=>'missing_column',
            $state==='42S02'||$driver===1146=>'missing_table',
            in_array($driver,[1205,1213],true)||$state==='40001'=>'storage_busy',
            in_array($driver,[1040,2002,2003,2006,2013],true)||str_starts_with($state,'08')=>'storage_connection',
            in_array($driver,[1044,1045,1142,1143],true)||$state==='28000'=>'storage_permission',
            in_array($driver,[1267,1270,1271],true)=>'storage_collation',
            default=>'storage_query',
        };
    }elseif($error instanceof Error)$failure='runtime_error';
    $source=basename($error->getFile());
    if(!in_array($source,['phone-workspace-v1.php','phone-browser-v1.php','phone-cloud-v100.php',
        'phone-recording-pipeline-v1.php','phone-voicemail-v1.php','phone-call-companion-v1.php',
        'agent-operator-live-v1.php','phone-managed-control-v1.php','ai-settings.php','db.php'],true))$source='';
    return ['component'=>$component,'failure'=>$failure,'source'=>$source,'line'=>$source!==''?max(0,$error->getLine()):0];
}

/** Readable in ddd without cloning a private response body. */
function vp3_phone_workspace_failure_json_v1(Throwable $error): string
{
    $diagnostic=vp3_phone_workspace_failure_v1($error);
    header('X-VP3-Phone-Component: '.$diagnostic['component']);
    header('X-VP3-Phone-Failure: '.$diagnostic['failure']);
    if($diagnostic['source']!==''){
        header('X-VP3-Phone-Source: '.$diagnostic['source']);
        header('X-VP3-Phone-Line: '.$diagnostic['line']);
    }
    return json_encode(['ok'=>false,'error'=>'phone_unavailable','message'=>'Phone is temporarily unavailable.',
        'diagnostic'=>$diagnostic],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
}
