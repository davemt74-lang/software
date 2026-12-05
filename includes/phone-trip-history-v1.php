<?php
declare(strict_types=1);

const VP3_PHONE_TRIP_HISTORY_DAYS_V1=30;

function vp3_phone_trip_history_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_history_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL,
        credential_hash CHAR(64) NOT NULL, destination_label VARCHAR(80) NOT NULL,
        started_epoch BIGINT NOT NULL, ended_epoch BIGINT NOT NULL, ended_reason VARCHAR(24) NOT NULL,
        events_json TEXT NOT NULL,
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_trip_history_ready_v1(PDO $pdo):bool
{return schema_metadata_table_exists($pdo,'vp3_phone_trip_history_v1');}

/** An archive contains labels and event times only. No location or provider projection is copied. */
function vp3_phone_trip_history_record_v1(PDO $pdo,array $d,array $trip,int $now):void
{
    if(!vp3_phone_trip_history_ready_v1($pdo)||!hash_equals($d['token_hash'],$trip['credential_hash'])||$trip['state']!=='ended'
        ||(int)$trip['ended_epoch']<=$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400)return;
    $owner=(int)$d['owner_user_id'];$ref=$trip['trip_ref'];
    vp3_phone_trip_history_prune_v1($pdo,$d,$now);
    $lookup=vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_trip_history_v1 WHERE trip_ref=?',[$ref]);
    $exists=$lookup->fetchColumn();$lookup->closeCursor();if($exists)return;
    $controls=vp3_phone_trip_controls_row_v1($pdo,$ref);
    $target=vp3_phone_trip_target_v1($pdo,$d,$trip,$controls);
    $label=$target['name']??(isset($target['unavailable'])?'Destination removed':'Connected phone’s location');
    $rows=vp3_phone_sql_v1($pdo,'SELECT state,created_epoch FROM vp3_phone_owner_trip_events_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND trip_ref=? ORDER BY revision',
        [$owner,$d['id'],$d['token_hash'],$ref])->fetchAll(PDO::FETCH_ASSOC);
    $events=[];
    foreach($rows as $row)$events[]=['kind'=>$row['state'],'epoch'=>(int)$row['created_epoch']];
    if(!empty($controls['changed_epoch']))$events[]=['kind'=>'destination_changed','epoch'=>(int)$controls['changed_epoch']];
    if(!empty($trip['acknowledged_epoch']))$events[]=['kind'=>'acknowledged','epoch'=>(int)$trip['acknowledged_epoch']];
    if(schema_metadata_table_exists($pdo,'vp3_phone_trip_here_v1')){
        $notices=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_here_v1 WHERE trip_ref=? ORDER BY destination_revision DESC LIMIT 20',[$ref])->fetchAll(PDO::FETCH_ASSOC);
        foreach(array_reverse($notices) as $notice){
            $events[]=['kind'=>'here','epoch'=>(int)$notice['created_epoch']];
            if(!empty($notice['coming_out_epoch']))$events[]=['kind'=>'coming_out','epoch'=>(int)$notice['coming_out_epoch']];
        }
    }
    if(schema_metadata_table_exists($pdo,'vp3_phone_trip_delays_v1')){
        $delays=vp3_phone_sql_v1($pdo,'SELECT minutes,created_epoch FROM vp3_phone_trip_delays_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND trip_ref=? ORDER BY revision DESC LIMIT 20',
            [$owner,$d['id'],$d['token_hash'],$ref])->fetchAll(PDO::FETCH_ASSOC);
        foreach(array_reverse($delays) as $delay){
            $minutes=(int)$delay['minutes'];
            if(in_array($minutes,[5,10,15],true))$events[]=['kind'=>'running_late','epoch'=>(int)$delay['created_epoch'],'minutes'=>$minutes];
        }
    }
    usort($events,static function(array $a,array $b):int{
        return ($a['epoch']<=>$b['epoch'])?:(($a['kind']==='ended')<=>($b['kind']==='ended'));
    });
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_history_v1(trip_ref,owner_user_id,device_id,credential_hash,destination_label,started_epoch,ended_epoch,ended_reason,events_json) VALUES(?,?,?,?,?,?,?,?,?)',
        [$ref,$owner,$d['id'],$d['token_hash'],$label,(int)$trip['started_epoch'],(int)$trip['ended_epoch'],$trip['ended_reason'],json_encode($events,JSON_THROW_ON_ERROR)]);
}

function vp3_phone_trip_history_clear_v1(PDO $pdo,array $d):void
{
    if(schema_metadata_table_exists($pdo,'agent_trip_checklist_visits_v1')){
        vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_checklist_visits_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
        vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_checklist_returns_v1 WHERE device_id=?',[$d['id']]);
    }
    vp3_phone_trip_stop_history_prune_v1($pdo,$d,true);
    vp3_location_memory_clear_v1($pdo,$d);
    vp3_phone_trip_eta_alert_clear_history_v1($pdo,$d);
    if(vp3_phone_trip_history_ready_v1($pdo))vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_history_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
}

function vp3_phone_trip_history_prune_v1(PDO $pdo,array $d,int $now):void
{
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_history_v1 WHERE owner_user_id=? AND device_id=? AND ended_epoch<=?',
        [(int)$d['owner_user_id'],$d['id'],$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400]);
    if(schema_metadata_table_exists($pdo,'agent_trip_checklist_visits_v1'))
        vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_checklist_visits_v1 WHERE owner_user_id=? AND device_id=? AND ((departed_epoch>0 AND departed_epoch<=?) OR (departed_epoch=0 AND created_epoch<=?))',[(int)$d['owner_user_id'],$d['id'],$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400,$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400]);
    vp3_location_memory_prune_v1($pdo,$d);
    vp3_phone_trip_stop_history_prune_v1($pdo,$d);
}

function vp3_phone_trip_history_page_v1(PDO $pdo,array $d,array $input,int $now,bool $ownerView=false):array
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('Phone connection unavailable.',403);
    if(!vp3_phone_trip_history_ready_v1($pdo)||!vp3_phone_owner_trip_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to view trip history.',503);
    if(array_diff(array_keys($input),['before']))throw new RuntimeException('Invalid trip history page.',422);
    $before=$input['before']??null;
    if($before!==null&&(!is_string($before)||!preg_match('/^([1-9][0-9]{0,11}):([a-f0-9]{32})$/D',$before,$match)))
        throw new RuntimeException('Invalid trip history page.',422);
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if($trip)vp3_phone_trip_history_record_v1($pdo,$d,$trip,$now);
    vp3_phone_trip_history_prune_v1($pdo,$d,$now);
    $cutoff=$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400;
    $owner=(int)$d['owner_user_id'];
    $args=[$owner,$d['id'],$d['token_hash'],$cutoff];
    $sql='SELECT trip_ref,destination_label,started_epoch,ended_epoch,ended_reason,events_json FROM vp3_phone_trip_history_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND ended_epoch>?';
    if($before!==null){$sql.=' AND (ended_epoch<? OR (ended_epoch=? AND trip_ref<?))';array_push($args,(int)$match[1],(int)$match[1],$match[2]);}
    $rows=vp3_phone_sql_v1($pdo,$sql.' ORDER BY ended_epoch DESC,trip_ref DESC LIMIT 11',$args)->fetchAll(PDO::FETCH_ASSOC);
    $next=null;
    if(count($rows)>10){array_pop($rows);$last=end($rows);$next=$last['ended_epoch'].':'.$last['trip_ref'];}
    $items=array_map(static function(array $r)use($pdo,$d,$ownerView):array{
        $stops=vp3_phone_trip_stop_history_view_v1($pdo,$d,$r['trip_ref'],$ownerView);
        $recaps=[];
        if($ownerView&&schema_metadata_table_exists($pdo,'agent_trip_checklist_visits_v1')){
            require_once __DIR__.'/trip-checklist-recap-v1.php';
            $rows=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_trip_checklist_visits_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND trip_ref=? AND departed_epoch>0 ORDER BY departed_epoch,checklist_id',[(int)$d['owner_user_id'],$d['id'],$d['token_hash'],$r['trip_ref']]);
            foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $v){
                $cid=(int)$v['conversation_id'];
                if(!vp3_checklist_recap_allowed_v1($pdo,(int)$d['owner_user_id'],$cid,(int)$v['list_id']))continue;
                $recaps[]=['heading'=>vp3_checklist_recap_heading_v1($pdo,$v),'epoch'=>(int)$v['departed_epoch'],
                    'url'=>$v['recap_message_id']?url('/chat.php?agent=system&conversation_id='.$cid.'&message_id='.(int)$v['recap_message_id']):null];
            }
        }
        return ($recaps?['checklists'=>$recaps]:[])+['trip_ref'=>$r['trip_ref'],'destination'=>$r['destination_label'],'started_epoch'=>(int)$r['started_epoch'],
            'ended_epoch'=>(int)$r['ended_epoch'],'ended_reason'=>$r['ended_reason'],'events'=>json_decode($r['events_json'],true)?:[]]+($stops?['stops'=>$stops]:[]);
    },$rows);
    return ['items'=>$items,'next'=>$next];
}

function vp3_phone_trip_history_owner_v1(PDO $pdo,int $owner,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Account owner access required.',403);
    $device=$input['device_id']??null;
    unset($input['device_id']);
    if(!vp3_phone_trip_controls_ref_v1($device))throw new RuntimeException('Choose a connected phone.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$device,$input):array{
        vp3_phone_account_v1($pdo,$owner,true);
        return vp3_phone_trip_history_page_v1($pdo,vp3_phone_row_v1($pdo,$owner,$device),$input,time(),true);
    });
}
