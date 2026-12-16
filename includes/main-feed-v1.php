<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';

/** Stable creation order, independent of the visible tab, incoming traffic, or a chat's title. */
function vp3_first_chat_v1(PDO $pdo,int $owner,int $agent,int $workspace=0): ?array
{
    $sql='SELECT c.* FROM chat_conversations c WHERE c.user_id=?';
    $args=[$owner];
    if(schema_metadata_column_exists($pdo,'chat_conversations','user_agent_id')){
        $sql.=$agent?' AND c.user_agent_id=?':' AND c.user_agent_id IS NULL';
        if($agent)$args[]=$agent;
    }elseif($agent)return null;
    foreach(['artist_workspace_id','team_workspace_id','is_shared'] as $column){
        if(schema_metadata_column_exists($pdo,'chat_conversations',$column)){
            $value=$column==='artist_workspace_id'?$workspace:0;
            $sql.=" AND COALESCE(c.$column,0)=".(int)$value;
        }elseif($column==='artist_workspace_id'&&$workspace)return null;
    }
    $stmt=$pdo->prepare($sql.' ORDER BY c.id ASC LIMIT 1');
    $stmt->execute($args);
    return $stmt->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_main_feed_install_v1(PDO $pdo): void
{
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_main_feeds_v1 (
        owner_user_id INT UNSIGNED PRIMARY KEY, conversation_id BIGINT UNSIGNED NOT NULL UNIQUE,
        FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE
    )'.$suffix);
    require_once __DIR__.'/main-feed-push-schema-v1.php';
    vp3_main_push_install_v1($pdo);
}

/** Revalidate the saved owner and private conversation even after agent or sharing settings change. */
function vp3_saved_main_feed_v1(PDO $pdo,int $owner): ?array
{
    $sql='SELECT c.id,COALESCE(c.user_agent_id,0) AS agent_id FROM agent_main_feeds_v1 f
        JOIN chat_conversations c ON c.user_id=f.owner_user_id AND c.id=f.conversation_id WHERE f.owner_user_id=?';
    foreach(['artist_workspace_id','team_workspace_id','is_shared'] as $column){
        if(schema_metadata_column_exists($pdo,'chat_conversations',$column))$sql.=" AND COALESCE(c.$column,0)=0";
    }
    if(schema_metadata_column_exists($pdo,'user_agents','agent_role'))
        $sql.=" AND (c.user_agent_id IS NULL OR EXISTS (SELECT 1 FROM user_agents a WHERE a.id=c.user_agent_id
            AND a.owner_user_id=c.user_id AND a.is_active=1 AND a.agent_role NOT IN ('profile','platform_admin')"
            .(schema_metadata_column_exists($pdo,'user_agents','is_profile_agent')?' AND a.is_profile_agent=0':'')."))";
    $q=$pdo->prepare($sql);$q->execute([$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return $row?['agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['id']]:null;
}

function vp3_main_feed_v1(PDO $pdo,int $owner,bool $remember=true): ?array
{
    if(!schema_metadata_table_exists($pdo,'chat_conversations'))return null;
    $installed=schema_metadata_table_exists($pdo,'agent_main_feeds_v1');
    if($installed){
        $has=$pdo->prepare('SELECT conversation_id FROM agent_main_feeds_v1 WHERE owner_user_id=?');
        $has->execute([$owner]);
        if($has->fetchColumn()!==false)return vp3_saved_main_feed_v1($pdo,$owner);
    }
    $agents=[];
    if(schema_metadata_column_exists($pdo,'user_agents','agent_role')){
        $q=$pdo->prepare("SELECT id FROM user_agents WHERE owner_user_id=? AND is_active=1
            AND agent_role NOT IN ('platform_admin','profile') ".(schema_metadata_column_exists($pdo,'user_agents','is_profile_agent')?' AND is_profile_agent=0':'')." ORDER BY is_default DESC,display_name,id");
        $q->execute([$owner]);
        $agents=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    }
    // An account can add a default agent after its first private system chat.
    $agents[]=0;
    foreach($agents as $agent){
        $row=vp3_first_chat_v1($pdo,$owner,$agent);
        if($row)break;
    }
    if($row&&$installed&&$remember){
        $sql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ?'INSERT INTO agent_main_feeds_v1(owner_user_id,conversation_id) VALUES(?,?) ON DUPLICATE KEY UPDATE owner_user_id=owner_user_id'
            :'INSERT INTO agent_main_feeds_v1(owner_user_id,conversation_id) VALUES(?,?) ON CONFLICT(owner_user_id) DO NOTHING';
        $pdo->prepare($sql)->execute([$owner,$row['id']]);
        return vp3_saved_main_feed_v1($pdo,$owner);
    }
    return $row?['agent_id'=>$agent,'conversation_id'=>(int)$row['id']]:null;
}

function vp3_main_feed_guard_v1(PDO $pdo,int $owner,int $conversation): void
{
    $feedId=vp3_main_feed_v1($pdo,$owner)['conversation_id']??0;
    if(!$feedId && schema_metadata_table_exists($pdo,'agent_main_feeds_v1')){
        $q=$pdo->prepare('SELECT conversation_id FROM agent_main_feeds_v1 WHERE owner_user_id=?');
        $q->execute([$owner]);$feedId=(int)$q->fetchColumn();
    }
    if($conversation>0&&$conversation===$feedId)
        throw new RuntimeException('Main Feed is permanent.',409);
}
