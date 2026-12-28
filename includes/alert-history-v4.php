<?php
declare(strict_types=1);
require_once __DIR__.'/profile-alert-trace-v1.php';

/** The projection used in Activity Center never returns a recipient key, token,
 * message, endpoint, exception, payload or provider response body. */
function vp3_alert_projection_v4(array $r):array
{
    $out=[];
    foreach(['kind','stage','reason'] as $field){
        if(preg_match('/^[a-z][a-z0-9_]{0,63}$/D',(string)($r[$field]??'')))$out[$field]=$r[$field];
    }
    foreach(['created','queued','worker','attempt','accepted','shown','opened','retry','failed'] as $field)
        if((int)($r[$field]??0)>0)$out[$field]=(int)$r[$field];
    if(isset($r['attempts']))$out['attempts']=(int)$r['attempts'];
    if(!empty($r['provider_http_status']))$out['http']=(int)$r['provider_http_status'];
    if(!empty($r['expires']))$out['expires']=(int)$r['expires'];
    if(!empty($r['event_ref']))$out['trace']=substr(hash('sha256','alert:'.$r['event_ref']),0,10);
    return $out;
}

/** Resolve categories without changing delivery keys, loading message text
 * or exporting the source metadata. Only inspect the current private feed. */
function vp3_alert_label_posts_v4(PDO $db,int $owner,int $feed,array &$rows,bool $profileOnly=false):void
{
    $ids=[];
    foreach($rows as $i=>$r){
        if(!in_array($r['kind'],['agent_post','chat'],true))continue;
        $mid=(int)($r['message_id']??0);
        if($mid>0)$ids[$mid][]=$i;
    }
    if(!$ids||!$feed)return;
    try{
        $markers=implode(',',array_fill(0,count($ids),'?'));
        $q=vp3_phone_sql_v1($db,"SELECT m.id,m.user_id,m.context_json FROM chat_messages m JOIN chat_conversations c ON m.conversation_id=c.id
            WHERE c.user_id=? AND c.id=? AND m.id IN ($markers) AND m.role='assistant' AND (m.user_id IS NULL OR m.user_id=?)",
            [$owner,$feed,...array_keys($ids),$owner]);
        foreach($q as $post){
            $ctx=json_decode((string)$post['context_json'],true);
            if(!is_array($ctx))continue;
            $kind=match($ctx['source']??''){
                'agent_connection_gmail_inbox_update'=>'gmail_arrival',
                'private_phone_tracking'=>'eyes_report',
                'agent_initiative'=>match($ctx['initiative_output']['type']??''){
                    'initiative_image_concept'=>'image_concept',
                    'initiative_youtube_offer'=>'youtube',
                    'initiative_chat_check_in'=>'check_in',
                    'initiative_starter_playlist'=>'playlist',
                    default=>!empty($ctx['youtube_search_results_v1'])?'youtube':'initiative'
                },
                default=>!empty($ctx['youtube_search_results_v1'])?'youtube':null
            };
            if(!$kind&&$post['user_id']===null)$kind=vp3_profile_alert_kind_v1($ctx);
            if($profileOnly&&!in_array($kind,['profile_visit','profile_message','profile_call'],true))continue;
            if($kind)foreach($ids[(int)$post['id']] as $i)$rows[$i]['kind']=$kind;
        }
    }catch(Throwable){/* Keep the recorded generic category if metadata is unavailable. */}
}

function vp3_alert_history_v4(PDO $db,int $owner,string $channel,string $id,int $now,int $next=0,string $grant='',int $feed=0):array
{
    $events=[];$tests=[];$since=$now-86400;
    $journal=schema_metadata_table_exists($db,'vp3_alert_targets_v4');
    if($id!==''&&$channel==='main'&&schema_metadata_column_exists($db,'vp3_main_receipts_v2','opened_epoch')){
        $code=schema_metadata_column_exists($db,'vp3_main_receipts_v2','delivery_code')?'delivery_code':'NULL';
        $message=schema_metadata_column_exists($db,'vp3_main_receipts_v2','message_id')?'message_id':'NULL AS message_id';
        $sql="SELECT event_ref,$message,category AS kind,outcome AS stage,post_epoch AS created,
            attempt_epoch AS attempt,accepted_epoch AS accepted,opened_epoch AS opened,$code AS reason,
            CASE WHEN outcome='not_displayed' THEN observed_epoch ELSE 0 END AS failed,
            CASE WHEN outcome IN ('shown','opened') THEN observed_epoch ELSE 0 END AS shown
            FROM vp3_main_receipts_v2 WHERE installation=? AND attempt_epoch>=? AND category {OP} 'test'
            ORDER BY attempt_epoch DESC,event_ref DESC LIMIT 8";
    }
    $params=$channel==='main'?[$id,$since]:[$owner,$id,$since];
    if($channel==='owner'){
        if($id===''||$grant==='')throw new InvalidArgumentException('Missing phone approval.');
        $params=[$owner,$id,$grant,$since];
        $preview=schema_metadata_column_exists($db,'vp3_phone_push_outbox_v1','preview_result')?'preview_result':'NULL';
        $sql="SELECT event_ref,source_id,source_type AS kind,state AS stage,created_epoch AS created,
            send_started_epoch AS attempt,provider_accepted_epoch AS accepted,client_observed_epoch AS shown,
            opened_epoch AS opened,last_code AS reason,$preview AS preview,attempts,provider_http_status,expires_epoch AS expires,
            CASE WHEN state='retry' THEN available_epoch ELSE 0 END AS retry
            FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_grant_id=?
            AND created_epoch>=? AND source_type IN ('owner_feed','test') AND source_type {OP} 'test'
            ORDER BY created_epoch DESC,event_ref DESC LIMIT 8";
    }
    if($id!==''&&$channel==='phone'&&schema_metadata_table_exists($db,'vp3_phone_push_outbox_v1')){
        $items=schema_metadata_table_exists($db,'vp3_phone_agent_items_v1');
        $notices=schema_metadata_table_exists($db,'vp3_phone_owner_notices_v1');
        $preview=schema_metadata_column_exists($db,'vp3_phone_push_outbox_v1','preview_result')?'o.preview_result':'NULL';
        $kind=($items?'i.source_kind,':'').($notices?'n.kind,':'').'o.source_type';
        $join=$items?" LEFT JOIN vp3_phone_agent_items_v1 i ON o.source_type='agent_item' AND i.owner_user_id=o.owner_user_id AND i.item_ref=o.source_id":'';
        if($notices)$join.=" LEFT JOIN vp3_phone_owner_notices_v1 n ON o.source_type='owner_notice' AND n.owner_user_id=o.owner_user_id AND n.notice_ref=o.source_id";
        if($items||$notices)$kind="COALESCE($kind)";
        $sql="SELECT o.event_ref,$kind AS kind,o.state AS stage,o.created_epoch AS created,
            o.send_started_epoch AS attempt,o.provider_accepted_epoch AS accepted,o.client_observed_epoch AS shown,
            o.opened_epoch AS opened,o.last_code AS reason,$preview AS preview,o.attempts,o.provider_http_status,o.expires_epoch AS expires,
            CASE WHEN o.state='retry' THEN o.available_epoch ELSE 0 END AS retry
            FROM vp3_phone_push_outbox_v1 o $join WHERE o.owner_user_id=? AND o.device_id=?
            AND o.created_epoch>=? AND o.source_type<>'owner_feed' AND (o.source_type<>'test' OR o.source_grant_id IS NULL) AND o.source_type {OP} 'test' ORDER BY o.created_epoch DESC,o.event_ref DESC LIMIT 8";
    }
    if(isset($sql)){
        foreach(['<>','='] as $op){
            $q=$db->prepare(str_replace('{OP}',$op,$sql));
            $q->execute($params);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if($op==='<>'){
                if($channel==='owner')foreach($rows as $i=>$r){
                    [$rows[$i]['kind'],$rows[$i]['message_id']]=array_pad(explode(':',$r['source_id'],2),2,'');
                    // The owner outbox window starts at capture, before routing.
                    $origin=(int)$r['expires']-3600;
                    if($origin>0&&$origin<=(int)$r['created']){
                        $rows[$i]['queued']=$r['created'];
                        $rows[$i]['created']=$origin;
                    }
                }
                vp3_alert_label_posts_v4($db,$owner,$feed,$rows);
            }
            foreach($rows as $r){
                if(!empty($r['expires'])&&(int)$r['expires']<=$now&&in_array($r['stage'],['queued','retry'],true)){
                    $r['stage']='expired';$r['retry']=0;
                }
                if($r['opened'])$r['stage']='opened';
                elseif($r['shown'])$r['stage']='shown';
                elseif(in_array($r['stage'],['accepted','uncertain'],true)&&in_array($r['preview']??null,['display_failed','preview_failed'],true)){
                    $r['stage']='not_displayed';$r['reason']=$r['preview'];
                }
                if($channel==='main'&&$r['stage']==='retry'&&$next>$now)$r['retry']=$next;
                if($op==='='){$tests[]=vp3_alert_projection_v4($r);continue;}
                $events[]=vp3_alert_projection_v4($r);
            }
        }
    }
    if($id!==''&&$channel==='main'&&schema_metadata_table_exists($db,'vp3_main_pending_v2')){
        $q=$db->prepare("SELECT kind,source_ref AS message_id,created_epoch AS created,'queued' AS stage FROM vp3_main_pending_v2
            WHERE installation=? ORDER BY created_epoch DESC LIMIT 5");
        $q->execute([$id]);
        $pending=$q->fetchAll(PDO::FETCH_ASSOC);
        vp3_alert_label_posts_v4($db,$owner,$feed,$pending,true);
        foreach($pending as $r)$events[]=vp3_alert_projection_v4($r);
    }
    if($journal){
        $bound=$channel==='owner'?' AND grant_ref=?':'';
        $args=[$owner,$channel,$id,$since];
        if($bound)$args[]=$grant;
        $q=$db->prepare("SELECT kind,source_ref AS message_id,reason,created_epoch AS created,checked_epoch AS attempt,next_epoch AS retry,
            CASE WHEN next_epoch>0 THEN 'queued' ELSE 'skipped' END AS stage FROM vp3_alert_targets_v4
            WHERE owner_user_id=? AND channel=? AND destination=? AND created_epoch>=?$bound
            AND reason NOT IN ('outbox','canvas_inbox') ORDER BY created_epoch DESC LIMIT 6");
        $q->execute($args);
        $pending=$q->fetchAll(PDO::FETCH_ASSOC);
        vp3_alert_label_posts_v4($db,$owner,$feed,$pending,true);
        $missed=[];
        foreach($pending as $r){
            if($channel==='main'&&$r['kind']==='test'&&$r['reason']==='expired_before_pickup'){
                $missed[]=vp3_alert_projection_v4(['kind'=>'test','stage'=>$r['reason'],'created'=>$r['created'],
                    'worker'=>$r['attempt'],'attempts'=>0]);
            }else $events[]=vp3_alert_projection_v4($r);
        }
        if($missed){
            $tests=array_merge($tests,$missed);
            usort($tests,static fn($a,$b)=>($b['attempt']??$b['created'])<=>($a['attempt']??$a['created']));
            $tests=array_slice($tests,0,8);
        }
    }
    usort($events,static fn($a,$b)=>($b['attempt']??$b['created']??0)<=>($a['attempt']??$a['created']??0));
    return ['activity'=>array_slice($events,0,6),'test'=>$tests[0]??null,'tests'=>$tests];
}
