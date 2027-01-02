<?php
declare(strict_types=1);

require_once __DIR__.'/private-owner-chat-v1.php';

function vp3_connected_card_private_v1(array $user):bool
{
    return (int)($user['id']??0)>0&&!empty($user['is_active'])&&empty($user['participant_id'])
        &&(!function_exists('vp3_participant_scope_v1')||vp3_participant_scope_v1()===null)
        &&has_permission('account.access',$user)&&has_permission('chat.access',$user);
}

/** Re-check the current private surface after network I/O too. Never accept an owner or link from the browser. */
function vp3_connected_card_scope_v1(PDO $db,array $actor,int $agent,int $chat):array
{
    if(!vp3_connected_card_private_v1($actor)||$chat<0)throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    if($chat>0){
        $scope=vp3_private_owner_chat_scope_v1($db,$actor,$agent,$chat,false,true);
        $selected=$scope['agent'];
        $owner=$scope['user'];
    }else{
        // Blank private Chat before its first message. Do not create a conversation for a refresh.
        $q=$db->prepare('SELECT * FROM users WHERE id=?');
        $q->execute([(int)$actor['id']]);
        $owner=$q->fetch(PDO::FETCH_ASSOC);
        if(!$owner||!vp3_connected_card_private_v1($owner))throw new Vp3PrivateOwnerChatExceptionV1('owner_unavailable');
        $selected=vp3_private_owner_agent_v1($db,$owner,$agent);
    }
    if(in_array($selected['agent_role']??'',['profile','platform_admin'],true))
        throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    return $owner;
}

// Fixed server callbacks only. A request can never choose the provider, owner or connection.
function vp3_connected_card_request_v1(callable $sync):void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $deny=static function(int $status):never{
        http_response_code($status);
        exit('{"ok":false}');
    };
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')$deny(405);
    try{
        $user=current_user();
        if(!$user)$deny(401);
        if(!is_string($_POST['csrf_token']??null)||!verify_csrf())$deny(419);
        if(($_POST['action']??'')!=='sync')$deny(400);
        foreach(['owner_id','agent_id','conversation_id'] as $field){
            if(!is_string($_POST[$field]??null)||!preg_match('/^(?:0|[1-9]\d{0,17})$/D',$_POST[$field]))$deny(400);
        }
        if((int)$_POST['owner_id']!==(int)$user['id'])$deny(403);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $data=$sync(db(),$user,(int)$_POST['agent_id'],(int)$_POST['conversation_id']);
        echo json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    }catch(Vp3PrivateOwnerChatExceptionV1){
        $deny(403);
    }catch(Throwable){
        $deny(503);
    }
}
