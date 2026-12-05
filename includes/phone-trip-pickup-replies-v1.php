<?php
declare(strict_types=1);

require_once __DIR__.'/private-owner-chat-v1.php';

const VP3_TRIP_PICKUP_LABELS_V1=['outside'=>'I’m outside','coming_out'=>'Coming out','five_minutes'=>'Give me 5 min'];

function vp3_trip_pickup_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_trip_reply_settings_v1 (
        link_ref CHAR(32) PRIMARY KEY, conversation_id BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY(link_ref) REFERENCES vp3_phone_trip_guests_v1(link_ref) ON DELETE CASCADE
    )".$options);
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $index=$mysql?'INDEX idx_trip_reply_delivery_v1(owner_user_id,conversation_id,announced,message_id),':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_trip_pickup_replies_v1 (
        message_id BIGINT UNSIGNED PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL, trip_ref CHAR(32) NOT NULL, link_ref CHAR(32) NOT NULL, revision INT UNSIGNED NOT NULL,
        choice VARCHAR(16) NOT NULL, created_epoch BIGINT NOT NULL, announced SMALLINT NOT NULL DEFAULT 0,
        UNIQUE(link_ref,revision), UNIQUE(trip_ref,message_id), $index FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    if(!$mysql)$pdo->exec('CREATE INDEX IF NOT EXISTS idx_trip_reply_delivery_v1 ON vp3_trip_pickup_replies_v1(owner_user_id,conversation_id,announced,message_id)');
}

function vp3_trip_pickup_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_trip_reply_settings_v1')&&schema_metadata_table_exists($pdo,'vp3_trip_pickup_replies_v1');
}

function vp3_trip_pickup_chat_id_v1(PDO $pdo,string $link):int
{
    return (int)vp3_phone_sql_v1($pdo,'SELECT conversation_id FROM vp3_trip_reply_settings_v1 WHERE link_ref=?',[$link])->fetchColumn();
}

function vp3_trip_pickup_private_chat_v1(PDO $pdo,int $owner,int $cid,bool $lock):void
{
    $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$owner],0,$cid,$lock);
    if(!empty($scope['conversation']['artist_workspace_id']))throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
}

function vp3_phone_main_chat_v1(PDO $pdo,int $owner,string $title):int
{
    $sql='SELECT id FROM chat_conversations WHERE user_id=? AND user_agent_id IS NULL';
    foreach(['artist_workspace_id','team_workspace_id','is_shared'] as $column){
        if(schema_metadata_column_exists($pdo,'chat_conversations',$column))$sql.=" AND COALESCE($column,0)=0";
    }
    $cid=(int)vp3_phone_sql_v1($pdo,$sql.' ORDER BY updated_at DESC,id DESC LIMIT 1',[$owner])->fetchColumn();
    if(!$cid){
        require_once __DIR__.'/agent-chat-boundary-v380.php';
        $cid=(int)vp3_agent_chat_create_conversation_v380($pdo,['id'=>$owner],null,$title)['id'];
    }
    vp3_trip_pickup_private_chat_v1($pdo,$owner,$cid,true);
    return $cid;
}

function vp3_trip_pickup_configure_v1(PDO $pdo,int $owner,string $link,bool $allow):void
{
    if(!vp3_trip_pickup_ready_v1($pdo))throw new RuntimeException('Upgrade required.',503);
    if(!$allow){
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_trip_reply_settings_v1 WHERE link_ref=?',[$link]);
        return;
    }
    if(vp3_trip_pickup_chat_id_v1($pdo,$link))return;
    if(!schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1'))throw new RuntimeException('Upgrade required.',503);
    $cid=vp3_phone_main_chat_v1($pdo,$owner,'Pickup replies');
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_trip_reply_settings_v1(link_ref,conversation_id) VALUES(?,?)',[$link,$cid]);
}

function vp3_trip_pickup_latest_v1(PDO $pdo,string $link):?array
{
    return vp3_phone_sql_v1($pdo,'SELECT revision,choice,created_epoch,conversation_id FROM vp3_trip_pickup_replies_v1 WHERE link_ref=? ORDER BY revision DESC LIMIT 1',[$link])->fetch(PDO::FETCH_ASSOC)?:null;
}

/** The guest capability and live trip were checked under the owner lock. Store both receipts in that transaction. */
function vp3_location_pickup_reply_v1(PDO $pdo,array $row,int $cid,array $reply,?array $last,int $now):void
{
    if(!$cid)throw new RuntimeException('Pickup replies are off.',403);
    $choice=$reply['choice'];$revision=$reply['revision'];
    if(!is_string($choice)||!isset(VP3_TRIP_PICKUP_LABELS_V1[$choice])||!is_int($revision)||$revision<0)
        throw new RuntimeException('Choose a pickup reply.',422);
    $owner=(int)$row['owner_user_id'];
    vp3_trip_pickup_private_chat_v1($pdo,$owner,$cid,true);
    if(($last['choice']??null)===$choice&&(int)$last['conversation_id']===$cid)return;
    if($revision!==(int)($last['revision']??0))throw new RuntimeException('Pickup status changed.',409);
    if($last&&(int)$last['created_epoch']+10>$now)throw new RuntimeException('Please wait before changing your reply.',429);
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    $answer='Location Specialist · Guest reply: '.VP3_TRIP_PICKUP_LABELS_V1[$choice];
    $turn=vp3_phone_chat_store_v1($pdo,$owner,0,$cid,'',$answer,'pickup_reply',null,null,$row['device_id']);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_trip_pickup_replies_v1(message_id,owner_user_id,device_id,conversation_id,trip_ref,link_ref,revision,choice,created_epoch)
        VALUES(?,?,?,?,?,?,?,?,?)',[$turn['assistant_message_id'],$owner,$row['device_id'],$cid,$row['trip_ref'],$row['link_ref'],$revision+1,$choice,$now]);
}

function vp3_location_pickup_pending_v1(PDO $pdo,int $owner,int $aid,int $cid):bool
{
    if($aid!==0||$cid<1||!vp3_trip_pickup_ready_v1($pdo))return false;
    if(!schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1'))return false;
    $q=$pdo->prepare('SELECT 1 FROM vp3_trip_pickup_replies_v1 r JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=r.message_id
        WHERE r.owner_user_id=? AND r.conversation_id=? AND r.announced=0 LIMIT 1');
    $q->execute([$owner,$cid]);
    return (bool)$q->fetchColumn();
}

function vp3_location_pickup_updates_v1(PDO $pdo,int $owner,int $cid):array
{
    try{vp3_trip_pickup_private_chat_v1($pdo,$owner,$cid,true);}catch(Vp3PrivateOwnerChatExceptionV1){return [];}
    $rows=vp3_phone_sql_v1($pdo,"SELECT t.* FROM vp3_trip_pickup_replies_v1 r JOIN vp3_phone_chat_turns_v1 t
        ON t.assistant_message_id=r.message_id AND t.owner_user_id=r.owner_user_id AND t.conversation_id=r.conversation_id AND t.agent_id=0 AND t.map_link='pickup_reply'
        WHERE r.owner_user_id=? AND r.conversation_id=? AND r.announced=0 ORDER BY r.message_id LIMIT 8",[$owner,$cid])->fetchAll(PDO::FETCH_ASSOC);
    $updates=[];
    foreach($rows as $row){
        $claimed=vp3_phone_sql_v1($pdo,'UPDATE vp3_trip_pickup_replies_v1 SET announced=1 WHERE message_id=? AND announced=0',[$row['assistant_message_id']]);
        if($claimed->rowCount())$updates[]=vp3_phone_chat_announcement_v1($row)+['specialist'=>'location'];
    }
    return $updates;
}
