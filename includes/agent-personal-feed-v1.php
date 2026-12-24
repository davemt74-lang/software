<?php
declare(strict_types=1);
require_once __DIR__.'/agent-customization-v1.php';
require_once __DIR__.'/main-feed-v1.php';

/** One narrowly scoped invitation per phase. A message is never authority to apply a change. */
function vp3_personal_notices_v1(PDO $pdo,array $user,array $policy,array $discovery,bool $deliver=false): array
{
    if(!empty($discovery['paused'])||!table_exists('agent_personal_settings_v1'))return [];
    $owner=(int)$user['id'];$aid=vp3_initiative_binding_agent_v1($policy);$cid=(int)$policy['conversation_id'];
    $q=$pdo->prepare("SELECT specialist,agent_id,body_json,revision FROM agent_personal_settings_v1
        WHERE owner_user_id=? AND setting_name='presentation_trial' AND specialist IN ('operator','education')"
        .($aid?' AND agent_id=?':'').' ORDER BY specialist,agent_id LIMIT 52'
        .($deliver&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute($aid?[$owner,$aid]:[$owner]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $now=time();$candidates=[];
    foreach($rows as $row){
        $t=json_decode($row['body_json'],true,12);
        if(($t['format']??0)!==1||empty($t['ticket'])||!empty($t['disabled']))continue;
        if($row['specialist']==='education'&&(int)$row['agent_id']!==$aid)continue;
        if(isset($t['until'])&&$t['until']>$now)continue;
        if(!isset($t['until'])&&$now-$t['offered']>VP3_PERSONAL_WEEK_V1)continue;
        if($deliver&&!empty($t['post']))continue;
        $candidates[]=['kind'=>$row['specialist'],'agent'=>(int)$row['agent_id'],'body'=>$t,'revision'=>(int)$row['revision']];
    }
    if(!$candidates)return [];
    $feed=$deliver?vp3_main_feed_v1($pdo,$owner):
        (schema_metadata_table_exists($pdo,'agent_main_feeds_v1')?vp3_saved_main_feed_v1($pdo,$owner):null);
    if(($feed&&($feed['conversation_id']!==$cid||$feed['agent_id']!==$aid))||(!$feed&&$deliver)
        ||!vp3_specialist_runtime_access_v1($pdo,$user,'curiosity',true)['allowed']
        ||vp3_initiative_report_gate_v1($pdo,$user,$cid,$aid)!=='ready')return [];
    if($deliver&&(!$pdo->inTransaction()||!vp3_agent_chat_conversation_v380($pdo,$cid,$owner,$aid?['id'=>$aid]:null,$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')))return [];
    $notices=[];
    foreach($candidates as $r){
        $t=$r['body'];$kind=$r['kind'];$review=isset($t['until']);$target=0;
        $access=vp3_specialist_runtime_access_v1($pdo,$user,$kind,true);
        if(!$access['allowed'])continue;
        if($kind==='operator'){
            require_once __DIR__.'/phone-workspace-v1.php';
            try{
                $scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid,'conversation_id'=>$cid]);
                $lines=vp3_phone_workspace_numbers_v1($pdo,$scope);
                $line=array_column($lines,null,'id')[vp3_phone_workspace_selected_v1($pdo,$scope,$lines)]??null;
                if(!$line||!$line['operator_review_ready']||$line['agent_id']!==$r['agent'])continue;
            }catch(VP3PhoneWorkspaceException){continue;}
            $saved=vp3_personal_setting_read_v1($pdo,$owner,$r['agent'],$kind,'app_layout');
            if($saved['revision']!==$t['base']||($saved['body']['format']??1)!==1)continue;
            $text='You opened Voicemail first on '.$t['before'][0].' of your last five Operator visits. Would you like to try it at the top for a week?';
        }else{
            require_once __DIR__.'/agent-education-v1.php';
            $scope=hash('sha256',json_encode([$policy['revision'],$user['id'],$aid,$cid],JSON_THROW_ON_ERROR));
            $stamp=hash('sha256',json_encode([$scope,vp3_specialist_runtime_stamp_v1($access)],JSON_THROW_ON_ERROR));
            if($t['stamp']!==$stamp||!vp3_learning_can_file_v1($pdo,$user))continue;
            $saved=vp3_personal_setting_read_v1($pdo,$owner,$aid,$kind,'example_order');
            if($saved['revision']!==$t['base']||($saved['body']['format']??1)!==1)continue;
            if(!$review){
                $target=$t['lesson'];
                $item=vp3_education_lessons_v1($pdo,$user,$aid,$cid,$target)[0]??null;
                if(!$item||!vp3_education_order_v1($pdo,$user,['scope'=>$scope,'agent'=>$aid,'cid'=>$cid,
                    'revision'=>0,'filing'=>true],$access,$item,['action'=>'education_open'])['suggest'])continue;
            }
            $text='You asked for worked examples on more than one question. Want to try seeing an example first in Education for a week?';
        }
        if($review)$text='Your '.ucfirst($kind).' trial ended. '.vp3_trial_summary_v1($kind,$t).' Your original setting is back. Would you like to keep the change?';
        if($deliver){
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
                VALUES (?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")->execute([$cid,$text,json_encode(['source'=>'personal_trial_v1','specialist'=>$kind],JSON_THROW_ON_ERROR)]);
            $t['post']=(int)$pdo->lastInsertId();
            require_once __DIR__.'/owner-alert-events-v3.php';
            vp3_owner_alert_event_v3($pdo,$owner,'agent_post',(string)$t['post']);
            $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$cid,$owner]);
            vp3_trial_write_v1($pdo,$owner,$r['agent'],$kind,$r,$t);
        }
        $notices[]=['kind'=>$kind,'review'=>$review,'lesson'=>$target,'message_id'=>$t['post']??0];
        if($deliver)break;
    }
    return $notices;
}

function vp3_personal_pending_v1(PDO $pdo,array $user,array $policy,array $row): bool
{
    if($pdo->inTransaction()||!array_filter(vp3_personal_notices_v1($pdo,$user,$policy,$row['body']),static fn($n)=>!$n['message_id']))return false;
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy){
        vp3_initiative_owner_lock_v1($pdo,$user);
        if(vp3_initiative_policy_v1($user,vp3_initiative_binding_agent_v1($policy))!==$policy)return false;
        $live=vp3_initiative_access_v1($pdo,$user,$policy);
        $row=vp3_discovery_read_v1($pdo,$live,$policy,true);
        return $row&&(bool)vp3_personal_notices_v1($pdo,$live,$policy,$row['body'],true);
    });
}
