<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/companion-contact-card.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
vp3_phone_http_headers_v1();
try{
    vp3_phone_http_transport_v1();
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('Use POST.',405);
    $in=vp3_phone_http_json_v1([],['remote_publish'=>1100000,'card_extract'=>1410000,'card_save'=>2810000]);
    $action=$in['action']??'';$db=db();if(!$db)throw new RuntimeException('Storage unavailable.',503);
    if(defined('VP3_COMPANION_REMOTE_HOLDER')){
        if(!in_array($action,['remote_read','remote_command','remote_search'],true)||($_SERVER['HTTP_X_VP3_PHONE']??'')!=='1'||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin'||(!empty($_SERVER['HTTP_ORIGIN'])&&$_SERVER['HTTP_ORIGIN']!==(vp3_phone_http_secure_v1()?'https://':'http://').$_SERVER['HTTP_HOST']))throw new RuntimeException('Open the remote in your companion.',403);
        $scope=vp3_phone_agent_workspace_scope_v1($db,current_user(),(string)($_COOKIE['vp3_phone_device_v1']??''),vp3_phone_agent_workspace_id_v1($in['device_id']??null));
        $user=$scope['user'];
    }else{
        $user=vp3_phone_agent_workspace_owner_v1($db,current_user());
        if(!is_string($in['csrf']??null)||!hash_equals(csrf_token(),$in['csrf'])||($in['owner']??null)!==(int)$user['id'])throw new RuntimeException('Refresh your owner session.',419);
        if(!in_array($action,['remote_close','remote_publish','card_read','card_match','card_save','card_extract','meeting_note_save','meeting_note_list','event_start','event_finish','event_history','contact_priority_status','contact_draft_status'],true))throw new RuntimeException('Unknown action.',422);
    }
    $owner=(int)$user['id'];if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if($action==='remote_search'){
        $query=$in['query']??null;
        if(!is_string($query)||trim($query)===''||mb_strlen($query)>100)throw new RuntimeException('Enter a title, artist or album.',422);
        $player=vp3_remote_state($db,$owner,'remote_read',$in,time())['player'];
        if(empty($player['editable'])||$player['media']!==($in['media']??null))throw new RuntimeException('The player changed. Open the VP3 Music queue again.',409);
        $rows=[];
        foreach(get_tracks($user) as $track){
            $artist=(string)($track['artist_name']??$track['artist']??'');
            if($artist===''&&(!empty($track['workspace_id'])||!empty($track['catalog_workspace_id']))){
                require_once dirname(__DIR__).'/includes/agent-media-playback-v1.php';
                $artist=vp3_media_track_details_v1($db,$track)['artist'];
            }
            $album=(string)($track['album']??'');$title=(string)$track['title'];
            if(mb_stripos("$title $artist $album",trim($query))===false)continue;
            $rows[]=['id'=>(int)$track['id'],'title'=>$title,'artist'=>$artist,'album'=>$album];
            if(count($rows)>=40)break;
        }
        $out=['tracks'=>$rows];
    }elseif($action==='remote_command'){
        $out=section12_owner_transaction($db,$owner,function()use($db,$owner,$scope,$action,$in){
            vp3_phone_agent_workspace_scope_current_v1($db,$scope,true);
            if(in_array($in['command']??null,['queue_next','queue_end'],true)){
                $allowed=array_column(get_tracks($scope['user']),'id');
                if(!is_int($in['track_id']??null)||!in_array($in['track_id'],array_map('intval',$allowed),true))throw new RuntimeException('This track is unavailable.',409);
            }
            $grant=['device'=>$scope['device']['id'],'grant'=>$scope['enrollment']['grant_id'],'revision'=>(int)$scope['enrollment']['revision']];
            return vp3_remote_state($db,$owner,$action,$in,time(),$grant);
        });
    }elseif(str_starts_with($action,'remote_'))$out=vp3_remote_state($db,$owner,$action,$in,time());
    elseif(in_array($action,['meeting_note_save','meeting_note_list'],true)){
        require_once dirname(__DIR__).'/includes/contact-meeting-notes.php';
        $out=$action==='meeting_note_save'?vp3_meeting_note_save($db,$owner,$in):vp3_meeting_note_list($db,$owner,$in);
    }
    elseif($action==='contact_draft_status'){
        if(!has_permission('chat.access',$user))throw new RuntimeException('Chat access changed.',403);
        require_once dirname(__DIR__).'/includes/contact-email-followup.php';
        $contact=(int)($in['contact_id']??0);$scan=(int)($in['scan_id']??0);
        vp3_contact_followup_source($db,$owner,$contact,$scan);
        $link=vp3_contact_followup_link($db,$owner,$contact,$scan);
        if(!$link)throw new RuntimeException('Draft unavailable.',403);
        vp3_trip_pickup_private_chat_v1($db,$owner,(int)$link['conversation_id'],false);
        $row=agent_connection_email_chat_draft_v1($db,$owner,0,(int)$link['conversation_id'],$link['draft_id']);
        $out=['status'=>$row['status'],'revision'=>agent_connection_email_chat_review_hash_v1($row,false)];
    }
    elseif($action==='contact_priority_status'){
        require_once dirname(__DIR__).'/includes/contact-email-followup.php';
        $source=vp3_contact_followup_source($db,$owner,(int)($in['contact_id']??0),0);
        $model=vp3_contact_followup_priority($db,$user,(string)$source['person']['email']);
        $out=['listed'=>$model['listed']];
    }
    elseif($action==='event_history')$out=vp3_contact_event_history($db,$owner,(int)($in['contact_id']??0),(int)($in['before']??0));
    elseif($action==='event_start'||$action==='event_finish')$out=vp3_card_event_change($db,$owner,$action,$in);
    elseif($action==='card_extract')$out=vp3_card_extract($user,$in['image']??'');
    elseif($action==='card_read')$out=vp3_card_read($db,$owner,(int)($in['contact_id']??0),(int)($in['before']??0),(int)($in['scan_id']??0));
    elseif($action==='card_save')$out=vp3_card_save($db,$owner,$in);
    else{
        $r=vp3_card_match($db,$owner,vp3_card_fields($in),(int)($in['event_id']??0));
        $out=['match'=>$r?['name'=>$r['name'],'company'=>$r['company'],'phone'=>$r['phone'],'email'=>$r['email'],'revision'=>section12_revision($r)]:null];
    }
    vp3_phone_http_send_v1($out);
}catch(Throwable $e){
    $code=(int)$e->getCode();
    if($e instanceof PDOException||!in_array($code,[400,401,403,405,409,413,415,419,422,503],true)){http_response_code(503);echo '{"ok":false,"error":"Storage unavailable. Check Database Upgrade."}';}
    else{http_response_code($code);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);}
}
