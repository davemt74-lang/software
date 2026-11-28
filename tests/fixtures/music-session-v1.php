<?php
declare(strict_types=1);

require_once __DIR__.'/music-preferences-v1.php';
require_once dirname(__DIR__,2).'/includes/music-session-v1.php';

/** Real source receipts and canonical result/playlist bindings; no session service doubles. */
function music_session_fixture_bindings_v1(PDO $pdo,int $cid=42): array
{
    music_chat_fixture_bootstrap_v1($pdo);
    music_chat_fixture_schema_v1($pdo);
    music_chat_fixture_seed_v1($pdo);
    music_history_fixture_schema_v1($pdo);
    $history=music_history_fixture_seed_v1($pdo,time()-10);
    vp3_music_preferences_schema_v1($pdo);
    $bound=music_preferences_fixture_bindings_v1($pdo,$history,$cid);
    $entries=[];
    foreach(['result_native','result_youtube','result_other'] as $key)$entries[]=$bound['selections'][$key];
    return $bound+compact('history','entries');
}

function music_session_fixture_request_v1(): string
{
    return music_preferences_fixture_uuid_v1();
}

function music_session_fixture_reference_v1(array $payload,int $index): array
{
    return ['kind'=>'session','session_id'=>$payload['session']['id'],
        'revision'=>$payload['session']['revision'],'index'=>$index];
}
