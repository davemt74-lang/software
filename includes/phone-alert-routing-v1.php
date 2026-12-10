<?php
declare(strict_types=1);

function vp3_phone_alert_routes_v1(PDO $pdo,array $device):array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_alert_routes_v1'))return [];
    $routes=['draft'=>'now','activity'=>'now'];
    $q=$pdo->prepare('SELECT category,route FROM vp3_phone_alert_routes_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=?');
    $q->execute([(int)$device['owner_user_id'],$device['id'],$device['token_hash']]);
    foreach($q as $row)if(isset($routes[$row['category']]))$routes[$row['category']]=$row['route'];
    return $routes;
}

function vp3_phone_alert_route_save_v1(PDO $pdo,array $device,array $input,int $now):array
{
    $routes=vp3_phone_alert_routes_v1($pdo,$device);$kind=$input['category']??'';$route=$input['route']??'';
    vp3_phone_push_delivery_need_v1($device['device_status']==='approved'&&($input['device_id']??null)===$device['id'],403);
    vp3_phone_push_delivery_need_v1(count($input)===4 && is_string($kind)&&isset($routes[$kind])&&in_array($route,['now','brief','chat'],true));
    vp3_phone_push_delivery_need_v1($routes[$kind]===($input['expected_route']??null),409);
    $q=$pdo->prepare('DELETE FROM vp3_phone_alert_routes_v1 WHERE owner_user_id=? AND device_id=? AND category=?');
    $q->execute([$device['owner_user_id'],$device['id'],$kind]);
    $q=$pdo->prepare('INSERT INTO vp3_phone_alert_routes_v1(owner_user_id,device_id,credential_hash,category,route,changed_epoch) VALUES(?,?,?,?,?,?)');
    $q->execute([$device['owner_user_id'],$device['id'],$device['token_hash'],$kind,$route,$now]);
    $routes[$kind]=$route;return ['alert_routes'=>$routes];
}

/** Count only currently authorized private sources for this briefing's agent and chat. */
function vp3_phone_alert_brief_v1(PDO $pdo,array $user,int $agent,int $chat,int $now):array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_alert_routes_v1')||!schema_metadata_table_exists($pdo,'vp3_phone_agent_items_v1'))return [];
    $q=$pdo->prepare("SELECT DISTINCT i.item_ref,i.source_kind,i.source_id,e.device_id,r.changed_epoch,e.notifications_since_epoch
        FROM vp3_phone_alert_routes_v1 r JOIN vp3_phone_devices_v1 d ON d.id=r.device_id AND d.owner_user_id=r.owner_user_id AND d.token_hash=r.credential_hash
        JOIN vp3_phone_agent_enrollments_v1 e ON e.owner_user_id=d.owner_user_id AND e.device_id=d.id AND e.credential_hash=d.token_hash
        JOIN vp3_phone_agent_items_v1 i ON i.owner_user_id=e.owner_user_id AND i.agent_id=e.selected_agent_id
        WHERE r.owner_user_id=? AND i.agent_id=? AND i.conversation_id=? AND r.route='brief' AND e.enabled=1 AND e.notifications_enabled=1
        AND e.owner_fingerprint=? AND d.device_status='approved' AND d.expires_at>? AND i.updated_epoch>=?
        AND r.category=CASE WHEN i.source_kind='gmail_draft' THEN 'draft' ELSE 'activity' END ORDER BY i.item_ref LIMIT 120");
    $owner=(int)$user['id'];$q->execute([$owner,$agent,$chat,hash('sha256',$owner.':'.(string)($user['password_hash']??'')),$now,$now-86400]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);$counts=[];$seen=[];
    if($rows)require_once __DIR__.'/phone-agent-workspace-v1.php';
    foreach($rows as $row){
        if(isset($seen[$row['item_ref']]))continue;
        $device=vp3_phone_row_v1($pdo,$owner,$row['device_id']);
        $enrollment=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$device['id']);
        require_once __DIR__.'/call-images-v1.php';
        if(!vp3_call_image_phone_allowed_v1($pdo,$user,$row['source_kind'],$row['source_id'],$device,$enrollment,$now))continue;
        $source=vp3_phone_agent_workspace_source_v1($pdo,$user,$agent,$row['source_kind'],$row['source_id'],$now);
        if(!$source||!in_array($source['state'],['ready','needs_review'],true)||($source['notification_eligible']??true)===false
            ||$source['updated_epoch']<=max($now-86400,(int)$row['changed_epoch'],(int)$row['notifications_since_epoch']))continue;
        $receipt=vp3_phone_agent_workspace_receipt_v1($pdo,['enrollment'=>$enrollment],['item_ref'=>$row['item_ref'],'source_revision'=>$source['source_revision']]);
        if(!empty($receipt['read_epoch'])||!empty($receipt['acknowledged_epoch'])||(int)($receipt['snoozed_until']??0)>$now)continue;
        $kind=$row['source_kind']==='gmail_draft'?'Email drafts':'Agent updates';
        $seen[$row['item_ref']]=true;$counts[$kind]=($counts[$kind]??0)+1;
    }
    return $counts;
}
