<?php
declare(strict_types=1);

/** Exact private owner/Agent/Chat authority, usable by both requests and workers. */
final class Vp3PrivateOwnerChatExceptionV1 extends RuntimeException
{
    public function __construct(public readonly string $reason)
    { parent::__construct('The original private Chat is unavailable.',403); }
}

function vp3_private_owner_chat_lock_v1(PDO $pdo,bool $currentRead):string
{
    return $currentRead&&$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
}

function vp3_private_owner_agent_v1(PDO $pdo,array $user,int $agent,bool $currentRead=false):?array
{
    if($agent<0||(int)($user['id']??0)<1)throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    if($agent===0)return null;
    $q=$pdo->prepare('SELECT * FROM user_agents WHERE owner_user_id=? AND id=?'.vp3_private_owner_chat_lock_v1($pdo,$currentRead));
    $q->execute([(int)$user['id'],$agent]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$row||empty($row['is_active'])||!empty($row['is_profile_agent'])||!empty($row['retired_at']))
        throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    if(($row['agent_role']??'')==='platform_admin'){
        require_once __DIR__.'/admin-agent-v1.php';
        $admin=vp3_admin_agent_find_v1($pdo,$user);
        if(($row['agent_key']??'')!==VP3_ADMIN_AGENT_KEY_V1||$admin===null||(int)$admin['id']!==$agent||!has_permission('admin.access',$user,true))
            throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    }
    return $row;
}

function vp3_private_owner_chat_scope_v1(PDO $pdo,array $actor,int $agent,int $conversation,bool $currentRead=false,bool $excludeArtistWorkspace=false):array
{
    $owner=(int)($actor['id']??0);
    if($owner<1)throw new Vp3PrivateOwnerChatExceptionV1('owner_unavailable');
    $suffix=vp3_private_owner_chat_lock_v1($pdo,$currentRead);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?'.$suffix);$q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$user||empty($user['is_active'])||!has_permission('account.access',$user,true)||!has_permission('chat.access',$user,true)
        ||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new Vp3PrivateOwnerChatExceptionV1('owner_unavailable');
    if($agent<0||$conversation<1)throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    $selected=vp3_private_owner_agent_v1($pdo,$user,$agent,$currentRead);
    $q=$pdo->prepare('SELECT * FROM chat_conversations WHERE id=? AND user_id=?'.$suffix);$q->execute([$conversation,$owner]);$chat=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$chat||($agent===0?$chat['user_agent_id']!==null:(int)$chat['user_agent_id']!==$agent)||!empty($chat['team_workspace_id'])||!empty($chat['is_shared'])
        ||($excludeArtistWorkspace&&!empty($chat['artist_workspace_id'])))
        throw new Vp3PrivateOwnerChatExceptionV1('chat_unavailable');
    return ['user'=>$user,'owner_user_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$conversation,'agent'=>$selected];
}
