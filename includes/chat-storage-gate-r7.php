<?php
declare(strict_types=1);

/**
 * The existing endpoints only accept ordinary Cloud data. The private composer
 * cannot contact these endpoints. Refuse marked requests from stale clients
 * before traces, chat creation, model selection, storage or dispatch.
 */
function vp3_check_chat_storage_r7(array $input, bool $stream=false): void
{
    $blocked=false;
    foreach ([$input,$_GET,$_POST,['chat_storage'=>$_SERVER['HTTP_X_VP3_CHAT_STORAGE'] ?? 'cloud']] as $source) {
        foreach (['chat_storage','storage_destination','home_storage','private_home'] as $field) {
            if (array_key_exists($field,$source) && $source[$field] !== 'cloud') $blocked=true;
        }
    }
    if (!$blocked) return;
    http_response_code(409);
    header('Cache-Control: private, no-store');
    $error=['ok'=>false,'code'=>'private_destination_required','error'=>'This destination cannot receive private drafts.'];
    if ($stream) $error['type']='error';
    echo json_encode($error, JSON_THROW_ON_ERROR)."\n";
    exit;
}
