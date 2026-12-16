<?php
declare(strict_types=1);

/** UI state belongs to the canonical task/list identity, never a copied task. */
function vp3_task_controls_schema_v1(PDO $pdo): void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_controls_v1(owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,kind VARCHAR(12) NOT NULL,record_id BIGINT NOT NULL,priority_rating INT NOT NULL DEFAULT 5,archived_at VARCHAR(20) NULL,revision INT NOT NULL DEFAULT 1,updated_at VARCHAR(20) NOT NULL,PRIMARY KEY(owner_user_id,agent_scope_id,kind,record_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_reminder_links_v1(owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,kind VARCHAR(12) NOT NULL,record_id BIGINT NOT NULL,reminder_id BIGINT UNSIGNED NOT NULL,pause_reason VARCHAR(20) NOT NULL DEFAULT '',PRIMARY KEY(owner_user_id,agent_scope_id,kind,record_id),UNIQUE(reminder_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(reminder_id) REFERENCES agent_reminders_v1(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_control_requests_v1(owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,request_key VARCHAR(80) NOT NULL,payload_hash VARCHAR(64) NOT NULL,result_json TEXT NOT NULL,created_at VARCHAR(20) NOT NULL,PRIMARY KEY(owner_user_id,agent_scope_id,request_key),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
}
function vp3_task_controls_state_v1(PDO $pdo,int $owner,int $agent,string $kind,int $id): array
{
    $empty=['priority_rating'=>5,'archived_at'=>null,'revision'=>0];
    if(!table_exists('agent_task_controls_v1'))return $empty;
    $q=$pdo->prepare('SELECT priority_rating,archived_at,revision FROM agent_task_controls_v1 WHERE owner_user_id=? AND agent_scope_id=? AND kind=? AND record_id=?');
    $q->execute([$owner,$agent,$kind,$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
    return $r?['priority_rating'=>(int)$r['priority_rating'],'archived_at'=>$r['archived_at'],'revision'=>(int)$r['revision']]:$empty;
}
function vp3_task_controls_active_v1(PDO $pdo,int $owner,int $agent,string $kind,int $id): bool
{
    return vp3_task_controls_state_v1($pdo,$owner,$agent,$kind,$id)['archived_at']===null;
}
function vp3_task_controls_pause_v1(PDO $pdo,int $owner,int $agent,string $kind,int $id,string $reason): void
{
    if(!table_exists('agent_task_reminder_links_v1'))return;
    $q=$pdo->prepare('SELECT reminder_id FROM agent_task_reminder_links_v1 WHERE owner_user_id=? AND agent_scope_id=? AND kind=? AND record_id=?');
    $args=[$owner,$agent,$kind,$id];$q->execute($args);$rid=(int)$q->fetchColumn();if(!$rid)return;
    $pdo->prepare("UPDATE agent_reminders_v1 SET status='paused',revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND status='active'")->execute([gmdate('Y-m-d\TH:i:s\Z'),$rid,$owner]);
    $pdo->prepare('UPDATE agent_task_reminder_links_v1 SET pause_reason=? WHERE owner_user_id=? AND agent_scope_id=? AND kind=? AND record_id=?')->execute([$reason,...$args]);
    $pdo->prepare("UPDATE agent_reminder_occurrences_v1 SET status='dismissed',lease_token='',lease_until=NULL WHERE owner_user_id=? AND reminder_id=? AND status='pending'")->execute([$owner,$rid]);
}
function vp3_task_controls_reminder_current_v1(PDO $pdo,array $reminder): bool
{
    if(!table_exists('agent_task_reminder_links_v1'))return true;
    $q=$pdo->prepare('SELECT * FROM agent_task_reminder_links_v1 WHERE reminder_id=? AND owner_user_id=?');$q->execute([(int)$reminder['id'],(int)$reminder['owner_user_id']]);$link=$q->fetch(PDO::FETCH_ASSOC);if(!$link)return true;
    $owner=(int)$link['owner_user_id'];$agent=(int)$link['agent_scope_id'];$id=(int)$link['record_id'];
    if(!vp3_task_controls_active_v1($pdo,$owner,$agent,$link['kind'],$id))return false;
    if($link['kind']==='task'){
        $q=$pdo->prepare('SELECT metadata_json FROM agent_memory_items WHERE id=? AND user_id=? AND '.($agent?'user_agent_id=?':'user_agent_id IS NULL')." AND is_active=1 AND memory_type IN ('task','commitment')");$q->execute($agent?[$id,$owner,$agent]:[$id,$owner]);$json=$q->fetchColumn();if($json===false)return false;
        $meta=json_decode((string)$json,true);if(!is_array($meta)||in_array($meta['task_status']??'open',['completed','cancelled'],true))return false;
        if($agent&&function_exists('user_data_policy_can_use_v236')&&!user_data_policy_can_use_v236($pdo,['kind'=>'user_agent','agent_id'=>$agent,'owner_user_id'=>$owner],$owner,'knowledge','brain:'.$id,false))return false;
    }else{$q=$pdo->prepare('SELECT id FROM agent_task_lists_v1 WHERE id=? AND owner_user_id=? AND agent_scope_id=?');$q->execute([$id,$owner,$agent]);if(!$q->fetchColumn())return false;}
    return true;
}
/** A linked reminder always inherits its source Agent and current source access. */
function vp3_task_controls_reminder_visible_v1(PDO $pdo,array $row,array $principal): bool
{
    if(!table_exists('agent_task_reminder_links_v1'))return true;
    $q=$pdo->prepare('SELECT * FROM agent_task_reminder_links_v1 WHERE reminder_id=? AND owner_user_id=?');$q->execute([(int)$row['id'],(int)$row['owner_user_id']]);$link=$q->fetch(PDO::FETCH_ASSOC);if(!$link)return true;
    if((int)$link['agent_scope_id']!==(int)($principal['agent_id']??0))return false;
    if($link['kind']==='task'&&(int)$link['agent_scope_id']>0&&(!function_exists('user_data_policy_can_use_v236')||!user_data_policy_can_use_v236($pdo,$principal,(int)$row['owner_user_id'],'knowledge','brain:'.(int)$link['record_id'],false)))return false;
    return !function_exists('vp3_participant_resource_v1')||vp3_participant_resource_v1($pdo,['id'=>(int)$row['owner_user_id']],$principal,$link['kind']==='list'?'task_list':'task',(int)$link['record_id']);
}

/** Keep a response on the existing Task controls receipt. Only the same open item can be quieted. */
function vp3_task_review_key_v1(string $kind,int $id,string $title,string $due,string $state,int $priority=0): string
{
    return hash('sha256',json_encode([$kind,$id,$title,$due,$state,$priority],JSON_THROW_ON_ERROR));
}

function vp3_task_review_holds_v1(PDO $pdo,int $owner,int $agent,DateTimeImmutable $now): array
{
    if(!table_exists('agent_task_control_requests_v1'))return [];
    $q=$pdo->prepare("SELECT result_json FROM agent_task_control_requests_v1
        WHERE owner_user_id=? AND agent_scope_id=? AND request_key LIKE 'feed:%' AND created_at>=?
        ORDER BY created_at DESC LIMIT 200");
    $q->execute([$owner,$agent,reminder_utc_v1($now->modify('-32 days'))]);
    $holds=[];
    while(($raw=$q->fetchColumn())!==false){
        $review=json_decode($raw,true)['review']??null;
        if(is_string($review['key']??null)&&($review['after']??0)>$now->getTimestamp())$holds[$review['key']]=true;
    }
    return $holds;
}
