<?php
declare(strict_types=1);
require_once __DIR__.'/task-place-lists-v1.php';

function vp3_trip_list_name_v1(string $value):string
{
    $value=mb_strtolower(str_replace(["'","’"],'',$value));
    return trim(preg_replace('/[^\pL\pN]+/u',' ',$value)??'');
}

/** Favor the named store. A category match must identify one open personal list. */
function vp3_trip_list_match_v1(PDO $pdo,int $owner,string $place):?array
{
    $name=vp3_trip_list_name_v1($place);
    $categories=[
        '/\b(costco|frys|aldi|kroger|safeway|grocery|groceries|supermarket|trader joes|whole foods|sprouts)\b/'=>['groceries','grocery','grocery shopping'],
        '/\b(hardware|home depot|lowes|ace hardware)\b/'=>['hardware','hardware supplies','home improvement'],
        '/\b(pharmacy|walgreens|cvs)\b/'=>['pharmacy','prescriptions'],
        '/\b(petco|petsmart|pet supplies)\b/'=>['pets','pet supplies']
    ];
    $category=[];
    foreach($categories as $pattern=>$names)if(preg_match($pattern,$name))$category=array_merge($category,$names);
    $best=null;$rank=0;
    $rows=vp3_phone_sql_v1($pdo,"SELECT l.id,l.name FROM agent_task_lists_v1 l
        LEFT JOIN agent_task_controls_v1 c ON c.record_id=l.id AND c.owner_user_id=l.owner_user_id AND c.agent_scope_id=0 AND c.kind='list'
        WHERE l.owner_user_id=? AND l.agent_scope_id=0 AND c.archived_at IS NULL",[$owner]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $title=trim(preg_replace('/\s+(?:shopping list|list)$/','',vp3_trip_list_name_v1($row['name'])));
        if($title==='')continue;
        $score=$title===$name?3:(mb_strlen($title)>=3&&str_contains(' '.$name.' ',' '.$title.' ')?2:(in_array($title,$category,true)?1:0));
        if(!$score||$score<$rank)continue;
        $row['items']=vp3_place_list_items_v1($pdo,$owner,(int)$row['id']);
        if(!$row['items'])continue;
        if($score===$rank){$best=null;continue;}
        $best=$row;$rank=$score;
    }
    return $best;
}

function vp3_trip_list_offer_v1(PDO $pdo,array $d,array $trip,string $key,string $name,string $origin,int $now):void
{
    $uid=(int)$d['owner_user_id'];
    if(vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_trip_list_offers_v1 WHERE trip_ref=? AND source_key=?',[$trip['trip_ref'],$key])->fetchColumn())return;
    $match=vp3_trip_list_match_v1($pdo,$uid,$name);
    if(!$match)return;
    $id=(int)$match['id'];
    if(vp3_place_list_rule_v1($pdo,$uid,$id)||vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_trip_list_offers_v1 WHERE trip_ref=? AND list_id=?',[$trip['trip_ref'],$id])->fetchColumn())return;
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    try{$cid=vp3_phone_main_chat_v1($pdo,$uid,'Trip lists');vp3_place_list_scope_v1($pdo,$uid,$cid,true);}
    catch(RuntimeException $e){if($e->getCode()===403)return;throw $e;}
    $post=vp3_phone_chat_store_v1($pdo,$uid,0,$cid,'','','listoffer',null,null,$d['id']);
    $mid=(int)$post['assistant_message_id'];
    vp3_phone_sql_v1($pdo,"INSERT INTO agent_trip_list_offers_v1(trip_ref,list_id,source_key,owner_user_id,device_id,conversation_id,message_id,origin,status,created_epoch)
        VALUES(?,?,?,?,?,?,?,?,'offered',?)",[$trip['trip_ref'],$id,$key,$uid,$d['id'],$cid,$mid,$origin,$now]);
    require_once __DIR__.'/notifications.php';
    notification_create_locked($uid,'list_suggestion','A list may be useful for this trip','Review the suggestion in your private Agent Chat.',
        url('/chat.php?agent=system&conversation_id='.$cid.'&message_id='.$mid),'list_suggestion',$mid);
}

function vp3_trip_list_destination_v1(PDO $pdo,array $d,array $trip,int $now):void
{
    if(!schema_metadata_table_exists($pdo,'agent_task_controls_v1'))return;
    $key='saved:'.($trip['destination_place_id']??'');
    vp3_phone_sql_v1($pdo,"DELETE FROM agent_trip_list_offers_v1 WHERE trip_ref=? AND origin='destination' AND source_key<>? AND status='offered'",[$trip['trip_ref'],$key]);
    vp3_phone_sql_v1($pdo,"UPDATE agent_trip_list_offers_v1 SET status='expired' WHERE trip_ref=? AND origin='destination' AND source_key<>? AND status='waiting'",[$trip['trip_ref'],$key]);
    $place=vp3_place_list_source_v1($pdo,(int)$d['owner_user_id'],$key,$now);
    if($place)vp3_trip_list_offer_v1($pdo,$d,$trip,$key,$place['name'],'destination',$now);
}

/** Compare the GPS uncertainty to all nearby known places before assigning a name. */
function vp3_trip_list_near_v1(PDO $pdo,array $d,array $point,int $now):?array
{
    $uid=(int)$d['owner_user_id'];$lat=(float)$point['latitude'];
    $args=[$uid,$lat-0.0015,$lat+0.0015];
    $rows=vp3_phone_sql_v1($pdo,'SELECT id,name,latitude,longitude,accuracy FROM vp3_phone_places_v1
        WHERE owner_user_id=? AND latitude BETWEEN ? AND ? AND accuracy<=50',$args)->fetchAll(PDO::FETCH_ASSOC);
    $near=[];
    foreach($rows as $r)$near[]=['key'=>'saved:'.$r['id']]+$r;
    // A previously confirmed stop can identify the venue even before the owner saves it.
    $stops=vp3_phone_sql_v1($pdo,"SELECT s.stop_ref,s.name,s.latitude,s.longitude FROM vp3_phone_trip_stop_history_v1 s
        LEFT JOIN vp3_phone_trip_history_v1 h ON h.trip_ref=s.trip_ref AND h.owner_user_id=s.owner_user_id AND h.credential_hash=s.credential_hash
        LEFT JOIN vp3_phone_owner_trips_v1 t ON t.trip_ref=s.trip_ref AND t.owner_user_id=s.owner_user_id AND t.device_id=s.device_id AND t.credential_hash=s.credential_hash
        WHERE s.owner_user_id=? AND s.latitude BETWEEN ? AND ? AND s.device_id=? AND s.credential_hash=?
        AND s.parked_epoch>0 AND ((h.ended_epoch>? AND s.finished_epoch>=s.parked_epoch AND s.outcome IN ('visited','stopped')) OR t.state<>'ended') ORDER BY s.parked_epoch DESC",
        [...$args,$d['id'],$d['token_hash'],$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400]);
    foreach($stops as $s)$near[]=['key'=>'stop:'.$s['stop_ref'],'accuracy'=>0]+$s;
    $candidates=[];
    foreach($near as $p){
        $p['distance']=vp3_phone_drive_distance_v1($point,$p);
        if($p['distance']<80)$candidates[]=$p;
    }
    if(!$candidates)return null;
    usort($candidates,static fn($a,$b)=>$a['distance']<=>$b['distance']);
    $place=$candidates[0];$error=(float)$point['accuracy']+(float)$place['accuracy'];
    if($place['distance']+$error>50)return null;
    foreach(array_slice($candidates,1) as $other){
        if(vp3_trip_list_name_v1($other['name'])===vp3_trip_list_name_v1($place['name'])&&vp3_phone_drive_distance_v1($place,$other)<=20){
            if(str_starts_with($other['key'],'saved:'))$place=$other;
            continue;
        }
        if($other['distance']-(float)$other['accuracy']<=$place['distance']+$error+20)return null;
    }
    return $place;
}

function vp3_trip_list_observe_v1(PDO $pdo,array $d,array $point,?array $previous,int $now,bool $start):void
{
    if(!schema_metadata_table_exists($pdo,'agent_task_controls_v1'))return;
    $uid=(int)$d['owner_user_id'];$trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['state']==='ended'||$trip['share_ref']!==$point['share_ref'])return;
    if($start){
        vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_list_offers_v1 WHERE device_id=? AND trip_ref<>?',[$d['id'],$trip['trip_ref']]);
        vp3_trip_list_destination_v1($pdo,$d,$trip,$now);
    }
    $at=(int)$point['fix_at'];
    if(!$start&&$previous&&$previous['publisher_ref']===$point['publisher_ref']&&$at<=(int)$previous['fix_at'])return;
    $recaps=schema_metadata_table_exists($pdo,'agent_trip_checklist_visits_v1');
    if($recaps){
        require_once __DIR__.'/trip-checklist-recap-v1.php';
        vp3_checklist_recap_restore_v1($pdo,$d,$trip,$now);
        vp3_checklist_recap_departure_v1($pdo,$d,$trip,$point,$previous,$now);
    }
    $probe=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_trip_list_dwell_v1 WHERE device_id=?',[$d['id']])->fetch(PDO::FETCH_ASSOC);
    $place=null;
    if(vp3_phone_owner_arrival_inputs_v1($d,$point,$now,$point)&&$point['accuracy']<=25)
        $place=vp3_trip_list_near_v1($pdo,$d,$point,$now);
    $travel=$previous&&$probe?(float)$probe['travel_metres']+vp3_phone_drive_distance_v1($point,$previous):0;
    $continuous=$place&&$probe&&$previous&&$probe['trip_ref']===$trip['trip_ref']&&$probe['source_key']===$place['key']
        &&$probe['publisher_ref']===$point['publisher_ref']&&$at>(int)$probe['last_fix']&&$at-(int)$probe['last_fix']<=30
        &&$travel<=18;
    if(!$continuous){
        if($probe)vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_list_dwell_v1 WHERE device_id=?',[$d['id']]);
        if($place)vp3_phone_sql_v1($pdo,'INSERT INTO agent_trip_list_dwell_v1(device_id,owner_user_id,trip_ref,source_key,publisher_ref,first_fix,last_fix) VALUES(?,?,?,?,?,?,?)',
            [$d['id'],$uid,$trip['trip_ref'],$place['key'],$point['publisher_ref'],$at,$at]);
        return;
    }
    vp3_phone_sql_v1($pdo,'UPDATE agent_trip_list_dwell_v1 SET last_fix=?,travel_metres=? WHERE device_id=?',[$at,$travel,$d['id']]);
    if($at-(int)$probe['first_fix']<20)return;
    if($recaps)vp3_checklist_recap_arrival_v1($pdo,$d,$trip,$place);
    $waiting=vp3_phone_sql_v1($pdo,"SELECT * FROM agent_trip_list_offers_v1 WHERE trip_ref=? AND source_key=? AND status='waiting'",[$trip['trip_ref'],$place['key']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($waiting as $r){
        $cid=(int)$r['conversation_id'];$list=(int)$r['list_id'];
        try{vp3_place_list_scope_v1($pdo,$uid,$cid,true);}catch(RuntimeException $e){if($e->getCode()===403)continue;throw $e;}
        if(vp3_place_list_active_v1($pdo,$uid,$list)!==null&&($items=vp3_place_list_items_v1($pdo,$uid,$list)))
            vp3_place_list_deliver_v1($pdo,$d,$trip,$cid,$list,$place['key'],$place['name'],$items,$now,true);
    }
    vp3_trip_list_offer_v1($pdo,$d,$trip,$place['key'],$place['name'],'stop',$now);
}

function vp3_trip_list_shown_v1(PDO $pdo,array $d,array $trip,int $cid,int $list,string $key,int $now,int $mid):void
{
    $args=[$trip['trip_ref'],$list];
    if(vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_trip_list_offers_v1 WHERE trip_ref=? AND list_id=?',$args)->fetchColumn()){
        vp3_phone_sql_v1($pdo,"UPDATE agent_trip_list_offers_v1 SET status='shown',list_message_id=? WHERE trip_ref=? AND list_id=?",[$mid,...$args]);return;
    }
    vp3_phone_sql_v1($pdo,"INSERT INTO agent_trip_list_offers_v1(trip_ref,list_id,source_key,owner_user_id,device_id,conversation_id,origin,status,created_epoch,list_message_id)
        VALUES(?,?,?,?,?,?,'attached','shown',?,?)",[...$args,$key,(int)$d['owner_user_id'],$d['id'],$cid,$now,$mid]);
}

function vp3_trip_list_view_v1(PDO $pdo,int $uid,int $cid,int $mid):array
{
    $inactive=['active'=>false,'heading'=>'This trip list suggestion has ended.'];
    try{vp3_place_list_scope_v1($pdo,$uid,$cid,false);}catch(RuntimeException $e){if($e->getCode()===403)return $inactive;throw $e;}
    $r=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_trip_list_offers_v1 WHERE owner_user_id=? AND conversation_id=? AND message_id=?',[$uid,$cid,$mid])->fetch(PDO::FETCH_ASSOC);
    if(!$r)return $inactive;
    $title=vp3_place_list_active_v1($pdo,$uid,(int)$r['list_id']);
    $source=vp3_place_list_source_v1($pdo,$uid,$r['source_key'],time());
    if($title===null||!$source)return $inactive;
    $d=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$uid,$r['device_id']])->fetch(PDO::FETCH_ASSOC);$trip=$d?vp3_phone_owner_trip_row_v1($pdo,$d):null;
    $loc=$d?vp3_phone_owner_location_row_v1($pdo,$d):null;
    if(!$d||$d['device_status']!=='approved'||(int)$d['expires_at']<=time()||!$trip||$trip['trip_ref']!==$r['trip_ref']||
        $trip['state']==='ended'||!hash_equals($d['token_hash'],$trip['credential_hash'])||!$loc||$loc['share_ref']!==$trip['share_ref']||$loc['state']!=='active'||(int)$loc['expires_epoch']<=time()||
        ((int)$loc['ends_epoch']>0&&(int)$loc['ends_epoch']<=time()))return $inactive;
    $place=vp3_location_memory_chat_label_v1($source['name']);$label=vp3_location_memory_chat_label_v1($title);
    if($r['status']!=='offered')return ['active'=>false,'heading'=>match($r['status']){
        'skipped'=>'Skipped '.$label.' for this trip.','shown'=>$label.' was shown in Agent Chat.','waiting'=>$label.' is set for arrival at '.$place.'.',default=>$inactive['heading']}];
    if(vp3_place_list_rule_v1($pdo,$uid,(int)$r['list_id']))return $inactive;
    $items=vp3_place_list_items_v1($pdo,$uid,(int)$r['list_id']);if(!$items)return $inactive;
    $heading='Location Specialist · '.($r['origin']==='stop'?'You stopped at ':'Your destination is ').$place.'. '.$label.' has '.count($items).' unchecked '.(count($items)===1?'item.':'items.');
    return ['active'=>true,'heading'=>$heading,'rule'=>$r,'source'=>$source,'device'=>$d,'trip'=>$trip,'items'=>$items];
}

function vp3_trip_list_request_v1(PDO $pdo,array $u,array $principal,int $cid,array $input):array
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    if(vp3_task_list_agent_v1($principal)!==0)throw new RuntimeException('Use your personal main Agent.',403);
    if(!schema_metadata_table_exists($pdo,'agent_trip_list_offers_v1'))throw new RuntimeException('Run Database Upgrade to enable trip suggestions.',503);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$u,$principal,$cid,$input):array{
        $uid=(int)$u['id'];$now=time();
        vp3_phone_account_v1($pdo,$uid,true);
        if(!$cid&&$input['action']==='research_interest')$cid=vp3_phone_main_chat_v1($pdo,$uid,'Task research');
        vp3_place_list_scope_v1($pdo,$uid,$cid,true);
        if($input['action']==='research_interest'){
            $kind=$input['kind']??'';$id=vp3_task_controls_id_v1($input['id']??0);
            if(!in_array($kind,['task','list'],true))throw new InvalidArgumentException('Choose a list or task.');
            $record=vp3_task_controls_record_v1($pdo,$u,$principal,$kind,$id);
            if($record['archived_at']!==null)throw new RuntimeException('This item is archived.',409);
            $args=[$uid,$kind,$id,$cid];
            if(!vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_task_research_interest_v1 WHERE owner_user_id=? AND kind=? AND record_id=? AND conversation_id=?',$args)->fetchColumn()){
                vp3_phone_sql_v1($pdo,'INSERT INTO agent_task_research_interest_v1(owner_user_id,kind,record_id,conversation_id,created_epoch) VALUES(?,?,?,?,?)',[...$args,$now]);
                vp3_phone_chat_store_v1($pdo,$uid,0,$cid,'','Tasks & Lists · Research requested for your '.$kind.' “'.vp3_location_memory_chat_label_v1($record['title']).'”. Research tools are pending.','placecmd');
            }
            return ['ok'=>true,'message'=>'Research interest saved in Agent Chat. Research tools are pending.'];
        }
        $mid=vp3_task_controls_id_v1($input['message_id']??0);$choice=$input['choice']??'';
        $labels=['now'=>'Shown in Agent Chat.','arrival'=>'Set for this arrival.','always'=>'Saved for every visit.','skip'=>'Skipped for this trip.'];
        if(!isset($labels[$choice]))throw new InvalidArgumentException('Choose a trip list action.');
        $prior=vp3_phone_sql_v1($pdo,'SELECT choice,list_message_id FROM agent_trip_list_offers_v1 WHERE owner_user_id=? AND conversation_id=? AND message_id=?',[$uid,$cid,$mid])->fetch(PDO::FETCH_ASSOC);
        $result=static fn($message,$card)=>['ok'=>true,'message'=>$message]+($card?['checklist_url'=>url('/chat.php?agent=system&conversation_id='.$cid.'&message_id='.(int)$card)]:[]);
        if($prior&&$prior['choice']===$choice)return $result($labels[$choice],$prior['list_message_id']);
        $v=vp3_trip_list_view_v1($pdo,$uid,$cid,$mid);
        if(!$v['active'])throw new RuntimeException('This suggestion is no longer available.',409);
        $r=$v['rule'];$id=(int)$r['list_id'];$key=$r['source_key'];$d=$v['device'];
        $status=$choice==='skip'?'skipped':'waiting';
        vp3_phone_sql_v1($pdo,'UPDATE agent_trip_list_offers_v1 SET choice=?,status=? WHERE message_id=?',[$choice,$status,$mid]);
        if($choice==='always')vp3_place_list_save_v1($pdo,$uid,$cid,$id,$key,$d['id'],'every','');
        $arrived=vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_trip_list_dwell_v1 WHERE device_id=? AND trip_ref=? AND source_key=? AND last_fix-first_fix>=20 AND last_fix>?',
            [$d['id'],$r['trip_ref'],$key,$now-30])->fetchColumn();
        if($choice==='now'||($arrived&&$choice!=='skip')){
            vp3_place_list_deliver_v1($pdo,$d,$v['trip'],$cid,$id,$key,$v['source']['name'],$v['items'],$now,(bool)$arrived);
            if($choice==='arrival')$labels[$choice]='You have arrived. Shown in Agent Chat.';
        }
        $card=vp3_phone_sql_v1($pdo,'SELECT list_message_id FROM agent_trip_list_offers_v1 WHERE message_id=?',[$mid])->fetchColumn();
        return $result($labels[$choice],$card);
    });
}

/** Issue a list reference only to the trip phone's existing, credential-bound share. */
function vp3_trip_list_phone_notice_v1(PDO $pdo,array $d,int $list,int $now,?string $arrivalKey=null):void
{
    if(!schema_metadata_table_exists($pdo,'agent_task_phone_shares_v3'))return;
    $uid=(int)$d['owner_user_id'];
    $g=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE owner_user_id=? AND list_id=? AND agent_scope_id=0 AND device_id=? AND credential_hash=? AND enabled=1',
        [$uid,$list,$d['id'],$d['token_hash']])->fetch(PDO::FETCH_ASSOC);
    if(!$g)return;
    require_once __DIR__.'/agent-task-controls-v1.php';
    $settings=$pref=[];$push=vp3_task_ft_ready_v4();
    if($push){$settings=vp3_task_ft_settings_v4($pdo,$uid,0,$list);$pref=vp3_task_ft_pref_v4($pdo,$g);}
    $ref=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,'DELETE FROM agent_place_list_phone_v1 WHERE share_ref=? OR (owner_user_id=? AND created_epoch<?)',[$g['share_ref'],$uid,$now-3600]);
    vp3_phone_sql_v1($pdo,'INSERT INTO agent_place_list_phone_v1(share_ref,notice_ref,created_epoch,setting_revision,preference_revision,owner_user_id) VALUES(?,?,?,?,?,?)',
        [$g['share_ref'],$ref,$now,(int)($settings['revision']??0),(int)($pref['revision']??0),$uid]);
    if($arrivalKey!==null&&schema_metadata_table_exists($pdo,'agent_item_place_notice_v1')){
        vp3_phone_sql_v1($pdo,'INSERT INTO agent_item_place_notice_v1(notice_ref,version)
            SELECT ?,version FROM agent_item_places_v1 WHERE list_id=? AND device_id=? AND credential_hash=? AND source_key=?',
            [$ref,$list,$d['id'],$d['token_hash'],$arrivalKey]);
    }
    if(!empty($settings['alerts'])&&!empty($pref['enabled'])){
        vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'shared_list','id'=>$ref,'revision'=>1,'grant_id'=>$g['share_ref'],'expires_epoch'=>$now+3600],$now);
    }
}

function vp3_trip_list_push_target_v1(PDO $pdo,array $d,array $source,int $now):?array
{
    if(($source['revision']??0)!==1||!vp3_task_ft_ready_v4())return null;
    $uid=(int)$d['owner_user_id'];
    $notice=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_place_list_phone_v1 WHERE owner_user_id=? AND notice_ref=? AND share_ref=? AND created_epoch>?',
        [$uid,$source['id'],$source['grant_id']??'',$now-3600])->fetch(PDO::FETCH_ASSOC);
    if(!$notice)return null;
    try{[$g]=vp3_task_phone_grant_v3($pdo,$d,$notice['share_ref']);}
    catch(RuntimeException $e){if(in_array($e->getCode(),[403,404,409],true))return null;throw $e;}
    $s=vp3_task_ft_settings_v4($pdo,$uid,0,(int)$g['list_id']);$p=vp3_task_ft_pref_v4($pdo,$g);
    if(!(int)$s['alerts']||!(int)$p['enabled']||(int)$s['revision']!==(int)$notice['setting_revision']||
        (int)$p['revision']!==(int)$notice['preference_revision']||vp3_task_daily_quiet_until_v2($s,$s['timezone'],new DateTimeImmutable('@'.$now))>$now)return null;
    return ['tab'=>'requests','shared_list_ref'=>$g['share_ref']];
}

/** Read current records for an explicit research-status question in its original private Chat. */
function vp3_task_research_summary_v1(PDO $pdo,int $uid,int $cid):string
{
    require_once __DIR__.'/agent-task-controls-v1.php';
    $u=vp3_place_list_scope_v1($pdo,$uid,$cid,false);
    if(!schema_metadata_table_exists($pdo,'agent_task_research_interest_v1'))return 'Run Database Upgrade to enable list and item research requests.';
    $requests=vp3_phone_sql_v1($pdo,'SELECT kind,record_id FROM agent_task_research_interest_v1 WHERE owner_user_id=? AND conversation_id=? ORDER BY created_epoch DESC,kind,record_id',[$uid,$cid]);
    $titles=[];
    foreach($requests->fetchAll(PDO::FETCH_ASSOC) as $r){
        try{$item=vp3_task_controls_record_v1($pdo,$u,['kind'=>'system'],$r['kind'],(int)$r['record_id']);}
        catch(RuntimeException $e){if(in_array($e->getCode(),[403,404,409],true))continue;throw $e;}
        if($item['archived_at']!==null)continue;
        $label=$r['kind'].' “'.vp3_location_memory_chat_label_v1($item['title']).'”';
        if($r['kind']==='task'&&schema_metadata_table_exists($pdo,'agent_task_research_questions_v1')){
            $questions=vp3_phone_sql_v1($pdo,'SELECT question FROM agent_task_research_questions_v1 WHERE owner_user_id=? AND conversation_id=? AND task_id=? ORDER BY question',[$uid,$cid,$r['record_id']])->fetchAll(PDO::FETCH_COLUMN);
            if($questions)$label.=' — '.implode(' · ',$questions);
        }
        $titles[]=$label;
        if(count($titles)===20)break;
    }
    return $titles?'Research requested in this Chat: '.implode(', ',$titles).'. Research tools are pending.':'No research requests on active lists or items in this Chat.';
}
