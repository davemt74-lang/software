<?php
require __DIR__.'/includes/bootstrap.php';
function has_permission($perm,$user):bool{return !empty($user['is_active']);}
require_once __DIR__.'/includes/agent-capability-chat-v1.php';
require_once __DIR__.'/includes/agent-chat-boundary-v380.php';
require_once __DIR__.'/includes/media-studio-v86.php';
require_once __DIR__.'/includes/agent-try-on-v1.php';
if($_SERVER['REQUEST_METHOD']==='POST'){
    $in=json_decode(file_get_contents('php://input'),true);
    if(!hash_equals(csrf_token(),$in['csrf_token']??'')){http_response_code(403);exit;}
    header('Content-Type: application/json');
    try{
        $u=current_user();$principal=['kind'=>'system','owner_user_id'=>$u['id'],'agent_id'=>0];
        if($in['action']==='sources'&&$in['tool']==='marketing'){
            $result=['owner_key'=>(string)$u['id'],'agent_id'=>0,'conversation_id'=>11,'tool'=>'marketing',
                'sources'=>ad_query(db(),'SELECT id source_id,title source_title FROM user_media_assets WHERE user_id=?',[$u['id']])->fetchAll(),
                'products'=>ad_query(db(),'SELECT id,title FROM agent_commerce_products_v800 WHERE is_active=1 AND owner_user_id=?',[$u['id']])->fetchAll()];
        }elseif($in['action']==='try_on_portraits')$result=['portraits'=>[],'likeness'=>vp3_ad_likeness(db(),$u['id'])];
        else $result=vp3_try_on_action(db(),$u,$principal,['conversation_id'=>11],$in);
        echo json_encode(['ok'=>true]+$result);
    }catch(Throwable $e){http_response_code(409);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);}
    exit;
}
?><html><body><div id="chatToolsContent"></div><script>
window.STONEFELLOW_CHAT={userId:1,agentId:0,workingAttentionBinding:'fixture-chat'};
window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,conversationId:()=>11,syncConversation:()=>{}};
window.VP3_IMAGE_COMPOSER_V1={ownerKey:'1',agentId:0,csrf:<?=json_encode(csrf_token())?>,endpoint:'/chat.php',uploadEndpoint:'/unused'};
window.VP3_INITIATIVE_WORKBENCH=window.VP3_IMAGE_COMPOSER_V1;
</script><script src="/chat-marketing-creative-render-v1.js"></script><script src="/chat-campaign-test.js"></script><script src="/chat-initiative-workbench-v1.js"></script><script src="/chat-try-on.js"></script></body></html>
