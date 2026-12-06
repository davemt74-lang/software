<?php
declare(strict_types=1);
require_once __DIR__.'/task-place-lists-v1.php';

function vp3_item_places_selection_v1(PDO $pdo,array $device,int $list,int $task):array
{
    $rows=vp3_phone_sql_v1($pdo,'SELECT source_key,version FROM agent_item_places_v1 WHERE list_id=? AND task_id=? AND device_id=? AND credential_hash=? ORDER BY source_key',
        [$list,$task,$device['id'],$device['token_hash']])->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['keys'=>array_keys($rows),'revision'=>hash('sha256',json_encode([$device['token_hash'],$rows],JSON_THROW_ON_ERROR))];
}

function vp3_item_places_request_v1(PDO $pdo,array $u,array $p,int $cid,array $in):array
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    if(vp3_task_list_agent_v1($p)!==0)throw new RuntimeException('Open your private main Agent to edit item places.',403);
    if(!schema_metadata_table_exists($pdo,'agent_item_places_v1'))throw new RuntimeException('Run Database Upgrade to use item places.',503);
    $uid=(int)$u['id'];$list=vp3_task_controls_id_v1($in['list_id']??0);$task=vp3_task_controls_id_v1($in['id']??0);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$u,$p,$uid,$cid,$list,$task,$in):array{
        vp3_phone_account_v1($pdo,$uid,true);vp3_task_controls_scope_v1($pdo,$u,$p,$cid);
        // A workspace with no selected conversation uses the private system Agent.
        if(!$cid)$cid=vp3_phone_main_chat_v1($pdo,$uid,'Item places');
        vp3_place_list_scope_v1($pdo,$uid,$cid,true);
        if(vp3_place_list_active_v1($pdo,$uid,$list)===null||!vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_task_list_items_v1 WHERE list_id=? AND task_id=?',[$list,$task])->fetchColumn())
            throw new RuntimeException('This item is no longer on the list.',409);
        $record=vp3_task_controls_record_v1($pdo,$u,$p,'task',$task);
        if($record['archived_at']!==null)throw new RuntimeException('Restore the item to edit its places.',409);
        $catalog=vp3_place_list_catalog_v1($pdo,$uid,time());
        if($in['action']==='item_places_read'){
            $selections=[];
            foreach($catalog['devices'] as $device)$selections[$device['id']]=vp3_item_places_selection_v1($pdo,vp3_phone_row_v1($pdo,$uid,$device['id']),$list,$task);
            return ['ok'=>true,'selections'=>$selections]+$catalog;
        }
        $device=$in['device_id']??null;
        if(!in_array($device,array_column($catalog['devices'],'id'),true))throw new RuntimeException('Choose a current trip connection.',409);
        $d=vp3_phone_row_v1($pdo,$uid,$device);
        $keys=$in['source_keys']??null;$request=$in['request_id']??null;
        if(!is_array($keys)||!array_is_list($keys)||!is_string($request)||!preg_match('/^[A-Za-z0-9:_-]{8,80}$/D',$request))throw new InvalidArgumentException('Choose places and save again.');
        $selected=[];
        foreach($keys as $key){
            if(!is_string($key)||!preg_match('/^(saved|stop):[a-f0-9]{32}$/D',$key))throw new InvalidArgumentException('Choose a saved place or confirmed stop.');
            $selected[$key]=true;
        }
        $hash=hash('sha256',json_encode([$cid,$in],JSON_THROW_ON_ERROR));
        $prior=vp3_phone_sql_v1($pdo,'SELECT payload_hash FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=0 AND request_key=?',[$uid,$request])->fetchColumn();
        if($prior!==false){
            if(!hash_equals($prior,$hash))throw new RuntimeException('This save request changed.',409);
            return ['ok'=>true,'message'=>'Item places saved.'];
        }
        $old=vp3_item_places_selection_v1($pdo,$d,$list,$task);
        if(($in['rule_version']??null)!==$old['revision'])throw new RuntimeException('These places changed. Reopen Add places to review them.',409);
        foreach(array_keys($selected) as $key){
            $place=vp3_place_list_source_v1($pdo,$uid,$key,time());
            if(!$place||isset($place['device_id'])&&$place['device_id']!==$device)throw new RuntimeException('This place is unavailable for that trip connection.',409);
        }
        // Clear obsolete credentials as well. Keep unchanged binding versions for existing stop approvals.
        vp3_phone_sql_v1($pdo,'DELETE FROM agent_item_places_v1 WHERE list_id=? AND task_id=? AND device_id=? AND credential_hash<>?',[$list,$task,$device,$d['token_hash']]);
        foreach(array_diff($old['keys'],array_keys($selected)) as $key)
            vp3_phone_sql_v1($pdo,'DELETE FROM agent_item_places_v1 WHERE list_id=? AND task_id=? AND device_id=? AND source_key=?',[$list,$task,$device,$key]);
        foreach(array_diff(array_keys($selected),$old['keys']) as $key)
            vp3_phone_sql_v1($pdo,'INSERT INTO agent_item_places_v1(list_id,task_id,device_id,credential_hash,source_key,conversation_id,version) VALUES(?,?,?,?,?,?,?)',
                [$list,$task,$device,$d['token_hash'],$key,$cid,bin2hex(random_bytes(16))]);
        vp3_phone_sql_v1($pdo,'INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,0,?,?,?,?)',
            [$uid,$request,$hash,'{}',gmdate('Y-m-d\TH:i:s\Z')]);
        return ['ok'=>true,'message'=>'Item places saved.'];
    });
}
