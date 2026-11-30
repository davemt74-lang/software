<?php
declare(strict_types=1);
require_once __DIR__.'/user-agent-system-v236.php';
require_once __DIR__.'/agent-chat-boundary-v380.php';

const VP3_ADMIN_AGENT_KEY_V1='vp3:platform:admin:v1';

function vp3_admin_agent_authorize_v1(PDO $pdo,array $user):array
{
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)($user['id']??0)]);
    $live=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||!has_permission('admin.access',$live)||!has_permission('chat.access',$live)||!has_permission('account.access',$live)
        ||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Current administrator access is required for the Admin Agent.',403);
    return $live;
}

function vp3_admin_agent_find_v1(PDO $pdo,array $user):?array
{
    $live=vp3_admin_agent_authorize_v1($pdo,$user);
    if(!user_agent_system_schema_ready_v236($pdo))throw new RuntimeException('Run Database Upgrade to enable the Admin Agent.',503);
    $q=$pdo->prepare('SELECT * FROM user_agents WHERE owner_user_id=? AND agent_key=?');
    $q->execute([(int)$live['id'],VP3_ADMIN_AGENT_KEY_V1]);$agent=$q->fetch(PDO::FETCH_ASSOC);
    if(!$agent)return null;
    if($agent['agent_role']!=='platform_admin'||empty($agent['is_active'])||!empty($agent['retired_at']))
        throw new RuntimeException('The Admin Agent is inactive. Review its account access before continuing.',403);
    return $agent;
}

/** Explicit first use provisions a private named principal without changing any personal default. */
function vp3_admin_agent_prepare_v1(PDO $pdo,array $user):array
{
    $agent=vp3_admin_agent_find_v1($pdo,$user);if($agent)return $agent;
    if($pdo->inTransaction())throw new RuntimeException('Try opening the Admin Agent again.',409);
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT id FROM users WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([(int)$user['id']]);$q->fetchColumn();$q->closeCursor();
        $agent=vp3_admin_agent_find_v1($pdo,$user);
        if(!$agent){
            $instructions='You are VP3 Admin, the private platform-management Agent for this administrator. Focus on platform operations, users, merchants, locations, products, sales, campaigns, rewards, music/listening analytics, AI usage and worker health. Keep these conversations in this Admin Agent identity. Use current authorized evidence and existing governed tools. Explain unavailable data and distinguish measured counts from estimates. Never claim an action ran without a verified result; administrative permissions and existing confirmation rules still apply.';
            $q=$pdo->prepare("INSERT INTO user_agents(owner_user_id,agent_key,display_name,agent_role,engine_key,instructions,is_default,is_profile_agent,is_active,voice_enabled) VALUES (?,?,'VP3 Admin','platform_admin','stonefellow',?,0,0,1,0)");
            $q->execute([(int)$user['id'],VP3_ADMIN_AGENT_KEY_V1,$instructions]);
            $agent=vp3_admin_agent_find_v1($pdo,$user);
        }
        vp3_admin_agent_authorize_v1($pdo,$user);$pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    return $agent??throw new RuntimeException('The Admin Agent could not be prepared.',503);
}

function vp3_admin_agent_state_v1(PDO $pdo,array $user,array $agent):array
{
    vp3_admin_agent_authorize_v1($pdo,$user);
    $current=vp3_admin_agent_find_v1($pdo,$user);
    if(!$current||(int)$current['id']!==(int)($agent['id']??0))throw new RuntimeException('This Admin Agent context is unavailable.',403);
    $q=$pdo->prepare('SELECT id,title,created_at,updated_at FROM chat_conversations WHERE user_id=? AND user_agent_id=? ORDER BY updated_at DESC,id DESC LIMIT 30');
    $q->execute([(int)$user['id'],(int)$agent['id']]);$threads=$q->fetchAll(PDO::FETCH_ASSOC);
    vp3_admin_agent_authorize_v1($pdo,$user);
    return ['owner_id'=>(int)$user['id'],'agent_id'=>(int)$agent['id'],'agent_name'=>'VP3 Admin',
        'chat_url'=>url('/chat.php?admin_agent=1&agent='.(int)$agent['id'].'&orb_embed=1'),'threads'=>$threads];
}

function vp3_admin_agent_assets_v1(array $user):string
{
    if(!empty($GLOBALS['VP3_ADMIN_AGENT_ASSETS_V1']))return '';
    $GLOBALS['VP3_ADMIN_AGENT_ASSETS_V1']=true;$root=dirname(__DIR__);
    $config=['owner_id'=>(int)$user['id'],'endpoint'=>url('/api/admin-agent-v1.php'),'csrf'=>csrf_token()];
    return '<link rel="stylesheet" href="'.e(url('/agent-composer-v1.css?v='.substr(hash_file('sha256',$root.'/agent-composer-v1.css'),0,12))).'">'
        .'<script>window.VP3_ADMIN_AGENT_V1='.json_encode($config,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR).';</script>'
        .'<script src="'.e(url('/admin/admin-agent-v1.js?v='.substr(hash_file('sha256',$root.'/admin/admin-agent-v1.js'),0,12))).'" defer></script>';
}
