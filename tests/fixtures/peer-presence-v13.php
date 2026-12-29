<?php
declare(strict_types=1);

function vp3_test_peer_presence_v13(PDO $db,array $scope,string $mode):void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'
        ||!in_array($mode,['--open','--closed'],true))throw new LogicException('Disposable SQLite presence fixture only.');
    $db->exec('CREATE TABLE IF NOT EXISTS agent_activity_state(user_id INTEGER PRIMARY KEY,surface TEXT,context_key TEXT,
        activity_state TEXT,last_heartbeat_at TEXT,idle_since_at TEXT,details_json TEXT);
        CREATE TABLE IF NOT EXISTS agent_activity_events(id INTEGER PRIMARY KEY);DELETE FROM agent_activity_state');
    $chat=$scope['conversation_id'];
    if($mode==='--open'){
        $db->prepare("INSERT INTO agent_activity_state VALUES(?,'chat',?,'paused',CURRENT_TIMESTAMP,NULL,?)")->execute(
            [(int)$scope['user']['id'],'chat:'.$chat,json_encode(['visible'=>true,'conversation_id'=>$chat,'chat_focused'=>true,'chat_busy'=>false])]);
    }
    if(vp3_initiative_owner_present_v1($db,$scope['user'],$chat)!==($mode==='--open'))
        throw new RuntimeException('Unexpected owner presence.');
}
