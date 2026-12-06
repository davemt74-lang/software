<?php
declare(strict_types=1);
require_once __DIR__.'/trip-checklist-recap-v1.php';

/** Read explicit whole-list, item-place and next-visit bindings for this trip credential. */
function vp3_route_errands_v1(PDO $pdo,array $d,int $now):array
{
    $uid=(int)$d['owner_user_id'];
    if(!schema_metadata_table_exists($pdo,'agent_trip_checklist_returns_v1'))return [];
    $args=[$uid,$d['id'],$d['token_hash']];
    $rules=vp3_phone_sql_v1($pdo,"SELECT list_id,source_key,conversation_id,0 AS task_id,version AS binding FROM agent_place_lists_v1
        WHERE owner_user_id=? AND device_id=? AND credential_hash=? UNION ALL
        SELECT r.list_id,r.source_key,r.conversation_id,r.task_id,r.checklist_id AS binding FROM agent_trip_checklist_returns_v1 r
        JOIN agent_task_lists_v1 l ON l.id=r.list_id WHERE l.owner_user_id=? AND r.device_id=? AND r.credential_hash=? AND r.delivered=0
        ORDER BY source_key,list_id,conversation_id,task_id",[...$args,...$args])->fetchAll(PDO::FETCH_ASSOC);
    if(schema_metadata_table_exists($pdo,'agent_item_places_v1')){
        $links=vp3_phone_sql_v1($pdo,'SELECT i.list_id,i.source_key,i.conversation_id,i.task_id,i.version FROM agent_item_places_v1 i
            JOIN agent_task_lists_v1 l ON l.id=i.list_id WHERE l.owner_user_id=? AND i.device_id=? AND i.credential_hash=?
            ORDER BY i.source_key,i.list_id,i.conversation_id,i.task_id',$args);
        foreach($links as $r){$r['binding']='item:'.$r['version'];$rules[]=$r;}
    }
    $places=[];$lists=[];
    foreach($rules as $r){
        $cid=(int)$r['conversation_id'];$list=(int)$r['list_id'];$key=$r['source_key'];
        $scope=$list.':'.$cid;
        if(!array_key_exists($scope,$lists)){
            $lists[$scope]=vp3_checklist_recap_allowed_v1($pdo,$uid,$cid,$list)
                ?array_column(vp3_place_list_items_v1($pdo,$uid,$list),null,'id'):[];
        }
        $items=$lists[$scope];$task=(int)$r['task_id'];
        if(!$items||($task&&!isset($items[$task])))continue;
        if(!array_key_exists($key,$places)){
            $p=vp3_place_list_source_v1($pdo,$uid,$key,$now);
            $places[$key]=$p?['name'=>$p['name'],'latitude'=>(float)$p['latitude'],'longitude'=>(float)$p['longitude'],
                'source_key'=>$key,'bindings'=>[],'items'=>[]]:null;
        }
        if(!$places[$key])continue;
        $places[$key]['bindings'][]=[$list,$cid,$task,(string)$r['binding']];
        $places[$key]['items']+=$task?[$task=>$items[$task]['title']]:array_column($items,'title','id');
    }
    $out=[];
    foreach(array_filter($places) as $p){
        $id=substr(hash('sha256',json_encode([$d['id'],$p['source_key'],$p['bindings']],JSON_THROW_ON_ERROR)),0,32);
        $p['id']=$id;$out[$id]=$p;
    }
    return $out;
}

function vp3_route_errand_limit_v1(PDO $pdo,string $ref):int
{
    $row=vp3_phone_drive_schema_v1($pdo)?vp3_phone_drive_row_v1($pdo,$ref):null;
    $settings=json_decode((string)($row['search_json']??''),true);
    return 60*(int)($settings['detour_minutes']??5);
}

function vp3_route_errand_candidate_v1(PDO $pdo,array $d,string $ref,string $id,int $now):array
{
    $p=vp3_route_errands_v1($pdo,$d,$now)[$id]??null;
    if(!$p)throw new RuntimeException('This errand changed. Find errands again.',409);
    return ['name'=>$p['name'],'latitude'=>$p['latitude'],'longitude'=>$p['longitude'],'detour_limit'=>vp3_route_errand_limit_v1($pdo,$ref),
        'errand'=>['key'=>$p['source_key'],'bindings'=>$p['bindings']]];
}

function vp3_route_errand_choices_v1(PDO $pdo,int $uid,?string $device,?string $ref,int $cid=0):array
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Open the account owner’s private trip.',403);
    if($cid)vp3_place_list_scope_v1($pdo,$uid,$cid,false);
    $base=vp3_phone_trip_route_base_v1();
    $empty=static fn(string $message):array=>['message'=>$message,'options'=>[]];
    if(!$base)return $empty('Set up the routing provider to find errands.');
    $snapshot=static function()use($pdo,$uid,$device,$ref,$base,$empty):array{
        vp3_phone_account_v1($pdo,$uid,true);
        $sql="SELECT d.id,d.device_name,t.trip_ref FROM vp3_phone_devices_v1 d JOIN vp3_phone_owner_trips_v1 t
            ON t.owner_user_id=d.owner_user_id AND t.device_id=d.id AND t.credential_hash=d.token_hash
            WHERE d.owner_user_id=? AND d.device_status='approved' AND d.expires_at>? AND t.state IN ('nearby','on_my_way')";
        $args=[$uid,time()];
        if($device!==null){$sql.=' AND d.id=? AND t.trip_ref=?';array_push($args,$device,$ref);}
        $trips=vp3_phone_sql_v1($pdo,$sql.' ORDER BY d.device_name,d.id',$args)->fetchAll(PDO::FETCH_ASSOC);
        if(!$trips)return $empty('Start a trip to a saved destination and share the route to find errands.');
        if(count($trips)>1)return $empty('Choose the trip to search.')+['trips'=>$trips];
        $d=vp3_phone_row_v1($pdo,$uid,$trips[0]['id']);$trip=$trips[0]['trip_ref'];$now=time();
        $ctx=vp3_phone_trip_route_context_v1($pdo,$d,$trip,$base,$now,true);
        if(!$ctx)return $empty('Share the route to your destination and wait for fresh GPS.');
        if(count($ctx['stops'])>=VP3_PHONE_STOP_MAX_V1)return $empty('Your trip already has three stops.');
        $stopRow=vp3_phone_trip_stop_row_v1($pdo,$trip);
        $fields=['device_id'=>$d['id'],'trip_ref'=>$trip,'destination_revision'=>(int)(vp3_phone_trip_controls_row_v1($pdo,$trip)['destination_revision']??0),
            'stop_revision'=>(int)($stopRow['revision']??0)];
        return ['fields'=>$fields,'ctx'=>$ctx,'choices'=>vp3_route_errands_v1($pdo,$d,$now),'limit'=>vp3_route_errand_limit_v1($pdo,$trip)];
    };
    $snap=vp3_phone_transaction_v1($pdo,$snapshot);
    if(!isset($snap['ctx']))return $snap;
    $ctx=$snap['ctx'];$places=$snap['choices'];$limit=$snap['limit'];$ranked=[];$unavailable=false;
    $points=[$ctx['point'],...$ctx['stops'],$ctx['place']];
    $places=array_filter($places,static function($p)use($points){
        foreach($points as $existing)if(vp3_phone_drive_distance_v1($existing,$p)<75)return false;
        return true;
    });
    foreach(array_chunk(array_values($places),32) as $batch){
        $via=$ctx['stops'];$n=count($via);
        $mat=vp3_phone_drive_matrix_v1($base,$ctx['point'],$ctx['place'],[...$via,...$batch]);
        $end=$n+count($batch)+1;
        if(!is_numeric($mat[0][$end]??null)||!is_numeric($mat[$n][$end]??null)){$unavailable=true;continue;}
        $prefix=0;
        for($i=0;$i<$n;$i++){if(!is_numeric($mat[$i][$i+1]??null)){$unavailable=true;continue 2;}$prefix+=$mat[$i][$i+1];}
        foreach($batch as $i=>$p){
            $index=$n+$i+1;$there=$mat[$n][$index]??null;$rest=$mat[$index][$end]??null;
            if(!is_numeric($there)||$there<=0||!is_numeric($rest)||$rest<0||$rest>=$mat[$n][$end])continue;
            $detour=max(0,(int)ceil($prefix+$there+$rest-$mat[0][$end]));
            if($detour<=$limit)$ranked[]=['id'=>$p['id'],'name'=>$p['name'],'eta_seconds'=>(int)ceil($prefix+$there),'detour_seconds'=>$detour];
        }
    }
    // Routing ran outside the lock. Recheck consent, itinerary, current items and location.
    $current=vp3_phone_transaction_v1($pdo,$snapshot);
    if(($current['fields']??null)!==$snap['fields']||$current['limit']!==$limit||
        $current['ctx']['point']['publisher_ref']!==$ctx['point']['publisher_ref']||
        $current['ctx']['route']['sharing_revision']!==$ctx['route']['sharing_revision']||
        vp3_phone_drive_distance_v1($current['ctx']['point'],$ctx['point'])>300)return $empty('Your route changed. Find errands again.');
    usort($ranked,static fn($a,$b)=>[$a['detour_seconds'],$a['eta_seconds'],$a['id']]<=>[$b['detour_seconds'],$b['eta_seconds'],$b['id']]);
    $options=[];
    foreach($ranked as $option){
        $p=$current['choices'][$option['id']]??null;
        if(!$p||vp3_phone_drive_distance_v1($p,$places[$option['id']])>1)continue;
        $names=array_values($p['items']);$reason=implode(', ',array_slice($names,0,3)).(count($names)>3?' and '.(count($names)-3).' more':'');
        $options[]=$option+['reason'=>'On your list: '.$reason.'.'];
        if(count($options)===3)break;
    }
    $message=$options?'Review your errands. Detour limit: '.($limit/60).' min.':($unavailable?'Route estimates are unavailable. Try again.':(!$snap['choices']?'No unfinished place-linked errands for this phone.':'No eligible errand ahead fits your '.($limit/60).'-minute detour limit.'));
    return ['fields'=>$snap['fields'],'limit'=>$limit,'options'=>$options,'message'=>$message];
}

/** Called under the GPS writer lock before a one-time return reminder is consumed. */
function vp3_route_errand_arrival_v1(PDO $pdo,array $d,array $trip,array $stop,int $now,array $point):void
{
    $binding=$stop['errand']??null;
    if(!$binding||vp3_phone_drive_distance_v1($point,$stop)>VP3_PHONE_STOP_RADIUS_V1)return;
    $uid=(int)$d['owner_user_id'];$key=$binding['key'];
    $source=vp3_place_list_source_v1($pdo,$uid,$key,$now);
    if(!$source||vp3_phone_drive_distance_v1($source,$stop)>1)return;
    $processed=[];
    foreach($binding['bindings'] as [$list,$cid,$task,$version]){
        if(!vp3_checklist_recap_allowed_v1($pdo,$uid,$cid,$list))continue;
        $itemPlace=str_starts_with((string)$version,'item:');
        if($itemPlace){
            $exists=vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_item_places_v1 WHERE device_id=? AND credential_hash=? AND list_id=? AND source_key=? AND task_id=? AND conversation_id=? AND version=?',
                [$d['id'],$d['token_hash'],$list,$key,$task,$cid,substr($version,5)])->fetchColumn();
        }elseif($task){
            $exists=vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_trip_checklist_returns_v1 WHERE device_id=? AND credential_hash=? AND list_id=? AND source_key=? AND task_id=? AND conversation_id=? AND checklist_id=? AND delivered=0',
                [$d['id'],$d['token_hash'],$list,$key,$task,$cid,$version])->fetchColumn();
        }else{
            $rule=vp3_place_list_rule_v1($pdo,$uid,$list);
            $exists=($rule['version']??'')===$version;
        }
        if(!$exists)continue;
        $items=vp3_place_list_items_v1($pdo,$uid,$list);
        if(!$items||($task&&!in_array($task,array_column($items,'id'),true)))continue;
        $seen=isset($processed[$list])||vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_trip_checklist_visits_v1 WHERE trip_ref=? AND list_id=? AND conversation_id=? AND source_key=? AND arrived=1 AND departed_epoch=0',[$trip['trip_ref'],$list,$cid,$key])->fetchColumn();
        if(!$seen){
            vp3_place_list_deliver_v1($pdo,$d,$trip,$cid,$list,$key,$source['name'],$items,$now,true);
            if(!$task&&$rule['frequency']==='next')vp3_phone_sql_v1($pdo,'DELETE FROM agent_place_lists_v1 WHERE list_id=? AND version=?',[$list,$version]);
            elseif(!$task)vp3_phone_sql_v1($pdo,'UPDATE agent_place_lists_v1 SET saw_outside=0,inside_since=0,last_fix=?,share_ref=?,publisher_ref=? WHERE list_id=? AND version=?',[$point['fix_at'],$point['share_ref'],$point['publisher_ref'],$list,$version]);
        }
        if($task&&!$itemPlace)vp3_phone_sql_v1($pdo,'UPDATE agent_trip_checklist_returns_v1 SET delivered=1 WHERE device_id=? AND credential_hash=? AND list_id=? AND source_key=? AND task_id=? AND conversation_id=? AND checklist_id=?',
            [$d['id'],$d['token_hash'],$list,$key,$task,$cid,$version]);
        $processed[$list]=true;
    }
}
