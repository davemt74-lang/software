<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-initiative-visual-findings-v1.php';
require_once dirname(__DIR__).'/includes/agent-eyes-photoshoot.php';
require_once dirname(__DIR__).'/includes/agent-initiative-model-v1.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
try{
    if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('POST required.',405);
    $raw=file_get_contents('php://input',false,null,0,1220001);
    if(strlen((string)$raw)>1220000)throw new RuntimeException('Photo is too large.',413);
    $in=json_decode((string)$raw,true);
    $user=current_user();
    if(!$user||!is_array($in)||($in['owner_user_id']??0)!==(int)$user['id']||!has_permission('chat.access',$user)
        ||vp3_participant_scope_v1()!==null||!is_string($in['csrf']??null)||!hash_equals(csrf_token(),$in['csrf']))
        throw new RuntimeException('Open your private Agent Chat.',403);
    $agent=$in['agent_id']??null;$chat=$in['conversation_id']??null;
    if(!is_int($agent)||$agent<0||!is_int($chat)||$chat<1||!vp3_shoot_uuid($in['device']??null))
        throw new RuntimeException('Open a saved private Chat.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $db=db();$key=[(int)$user['id'],$agent,$chat,$in['device']];
    $out=vp3_initiative_in_scope_v1($user,$agent,static function()use($db,$user,$agent,$chat,$key,$in){
        $access=static function(bool $auto,?array $row=null)use($db,$user,$agent,$chat,$key){
            $a=vp3_agent_chat_resolve_agent_v380($db,$user,$agent);
            $live=vp3_capability_live_user_v1($db,$user,vp3_agent_chat_principal_v380($user,$a),[],null);
            if(!has_permission('chat.access',$live)||!vp3_agent_chat_conversation_v380($db,$chat,(int)$live['id'],$a))
                throw new RuntimeException('Chat access changed.',403);
            if($row!==null){
                vp3_shoot_sources_current($db,$live,$key,$row);
                if(!$auto){
                    $plan=vp3_agent_runtime_plan_v420($db,$live,$agent,'chat',['service'=>'conversation','background'=>false]);
                    if(!empty($plan['blocked'])||empty($plan['cloud']['ready'])||($plan['route']!=='vp3_cloud'
                        &&(empty($plan['allow_vp3_fallback'])||!vp3_initiative_cloud_scope_allowed_v1($plan))))
                        throw new RuntimeException('Select an available Cloud vision route in Agent settings.',409);
                }
            }
            if($auto){vp3_shoot_policy($db,$live,$agent,$chat,true);
                vp3_initiative_transient_route_current_v1($db,$live,$agent,'vp3_cloud',true);}
        };
        return vp3_shoot_action($db,$key,$in,static fn($r,$input,$p,$guard)=>vp3_shoot_model($db,$user,$key,$r,$input,$p,$guard),$access);
    });
    echo json_encode(['ok'=>true]+$out,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $code=in_array($e->getCode(),[403,405,409,413,422,502,503],true)?$e->getCode():503;
    http_response_code($code);echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException||$code===503?'Camera service unavailable. Check Database Upgrade, Initiative and AI settings.':$e->getMessage()]);
}
