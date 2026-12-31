<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-evidence-v5.php';

require_once __DIR__.'/agent-specialist-catalog-v1.php';
require_once __DIR__.'/fitness-reports-v1.php';

define('VP3_CONNECTED_ROLES_V5',array_values(array_intersect(
    ['connected-sites','hardware','location','eyes','fitness'],array_keys(vp3_specialist_catalog_v1()))));

function vp3_connected_discovery_v5(PDO $db,array $user,array $binding,string $role,array $claim,?array $catalog=null):array
{
    return vp3_evidence_discovery_v5($db,$user,$binding,$role,$claim,'vp3_connected_page_v5',$role==='connected-sites',$catalog);
}

function vp3_connected_reports_v5(PDO $db,array $user,array $binding,array &$coverage):array
{
    return vp3_evidence_reports_v5($db,$user,$binding,$coverage,VP3_CONNECTED_ROLES_V5,'vp3_connected_page_v5');
}

function vp3_connected_page_v5(PDO $db,array $user,array $binding,string $role,int $offset,array $stamp):array
{
    return vp3_evidence_private_page_v5($db,$user,$binding,$role,$offset,$stamp,
        static fn(array $scope)=>match($role){
            'connected-sites'=>vp3_connected_site_page_v5($db,$scope,$offset),
            'fitness'=>vp3_fitness_page_v1($db,$scope,$offset),
            'hardware'=>vp3_connected_lab_page_v5($db,$scope,$offset),
            'location'=>vp3_connected_location_page_v5($db,$scope,$offset),
            'eyes'=>vp3_connected_eyes_page_v5($db,$scope,$offset),
        });
}

/** Keep native source identifiers and private content out of the planner and journal. */
function vp3_connected_observation_v5(string $role,string $kind,array $identity,array $revision,string $observed,
    string $check,array $facts=[]):array
{
    $record=['specialist'=>$role,'state'=>'ready','connected_review'=>true,'source_kind'=>$kind,
        'case_ref'=>vp3_role_hash_v3([$role,$kind,$identity]),'source_revision'=>vp3_role_hash_v3($revision),
        'observed'=>$observed,'next_check'=>$check]+$facts;
    return [vp3_role_hash_v3($record)=>$record];
}

function vp3_connected_verification_v5(array $reports):array
{
    $missing=[];
    foreach($reports as $report)if(!empty($report['connected_review']))$missing[]=$report['next_check'];
    return ['open_checks'=>array_values(array_unique($missing)),'current_presence'=>'unverified','physical_result'=>'unverified',
        'handoff'=>'unverified','capture_authorized'=>false,'device_action_authorized'=>false,
        'guidance'=>'Compare only the same property, feed, time window and revision. Treat sales, ticket state, a simulation, '
            .'a phone observation and a saved image separately. Never recover a withdrawn signal from other sources. '
            .'Use these reports privately. Keep independent work moving. No claim of live presence, identity, fulfillment, '
            .'physical success, contact, purchase, site change, device operation or restart of sharing is authorized.'];
}

/** Read only the paired, still granted feed. Direct polling belongs to the native scheduler. */
function vp3_connected_site_page_v5(PDO $db,array $scope,int $offset):array
{
    if(!schema_metadata_table_exists($db,'vp3_gelato_connections_v1'))return ['unconfigured',[],0,[]];
    require_once __DIR__.'/connected-sites-reports-v1.php';
    require_once __DIR__.'/knowledge-retrieval-v162.php';
    $owner=vp3_connected_sites_report_owner_v1($scope['user']);
    if(!knowledge_retrieval_v162_owner_session($scope['user'],$scope['principal']))throw new RuntimeException('Private site scope required.',403);
    if(!vp3_connected_sites_report_ready_v1($db))return ['unavailable',[],0,[]];
    [$rows,$next]=vp3_evidence_rows_v5($db,"SELECT r.* FROM vp3_connected_site_reports_v1 r
        JOIN vp3_gelato_connections_v1 c ON c.id=r.connection_id AND c.owner_user_id=r.owner_user_id
        WHERE r.owner_user_id=? AND r.provider IN ('foodmonster','foodmonster_sales')
        ORDER BY r.connection_id,r.location_id,r.provider",[$owner],$offset);
    if(!$rows&&!$offset)return ['unconfigured',[],0,[]];
    $reports=[];$limited=false;$clock=new DateTimeImmutable('now',new DateTimeZone('UTC'));$now=$clock->getTimestamp();
    foreach($rows as $row){
        try{
            $id=$row['connection_id'];$place=(int)$row['location_id'];
            $connection=vp3_gelato_connection_v1($db,$owner,$id);
            $grant=vp3_connected_sites_report_grant_v1($connection);
            if(!hash_equals($grant,$row['grant_revision']))continue;
            $site=vp3_connected_sites_pairing_v1($connection);
            if(!$site){$limited=true;continue;}
            $location=array_column($site['locations'],null,'id')[$place]??null;
            $sales=$row['provider']==='foodmonster_sales';
            if(!$location||!in_array($sales?'sales.daily.read':'tickets.open.read',$site['scopes'],true))continue;
            $at=(int)$row['verified_at'];$checked=(int)$row['checked_at'];
            $state=vp3_connected_sites_report_state_v1($row,$now);
            $facts=['site_ref'=>vp3_role_hash_v3([$owner,$id]),'location_ref'=>vp3_role_hash_v3([$id,$place])];
            if($sales){
                $date=vp3_connected_sites_sales_date_v1($location,$clock);
                $summary=vp3_connected_sites_sales_projection_v1($row,$grant,$date);
                $state=$summary['state'];
                $facts['business_date']=$date;
            }
            if($checked<=0||$checked>$now||$at>$now||($state==='ready'&&($at<=0||$at<$checked-120||$at>$checked+60)))$state='unavailable';
            if(!in_array($state,['ready','unchecked','partial','missing','stale','authorization_required'],true))$state='unavailable';
            $facts['coverage']=$state;
            if($at>0&&$at<=$now)$facts['last_verified_epoch']=$at;
            if($state==='ready'&&!$sales){
                $entries=vp3_connected_sites_saved_findings_v1($row);
                $active=array_filter($entries,static fn($e)=>$e['status']==='open');
                $count=filter_var($row['tickets_checked'],FILTER_VALIDATE_INT);
                if($count===false||$count<count($active)||$count>50)throw new UnexpectedValueException('Inconsistent site coverage.');
                $facts+=['tickets_checked'=>$count,'exceptions'=>count($active)];
                $observed=$active?'open_ticket_exception':($count?'tickets_checked':'empty_snapshot');
                $check=$active?'verify_ticket_in_pos':'wait_for_next_ticket_scan';
            }elseif($state==='ready'){
                $observed='closed_day_sales_only';$check='compare_authorized_sales_day';
            }else{
                $limited=true;$observed='feed_'.$state;
                $check=$state==='authorization_required'?'request_reconnection':'recheck_affected_feed';
            }
            $reports+=vp3_connected_observation_v5('connected-sites',$sales?'site_sales':'site_tickets',[$owner,$id,$place],
                [$grant,$row['findings_json'],$at,$state],$observed,$check,$facts);
        }catch(PDOException $error){throw $error;}
        catch(Throwable){$limited=true;}
    }
    return vp3_evidence_page_result_v5($reports,$offset,$next,$limited);
}

/** Replay the exact saved model inputs. Neither a preview nor an earlier revision can meet this check. */
function vp3_connected_lab_page_v5(PDO $db,array $scope,int $offset):array
{
    if(!schema_metadata_table_exists($db,'vp3_hardware_prototypes_v1'))return ['unconfigured',[],0,[]];
    require_once __DIR__.'/hardware-builds-v1.php';
    $owner=(int)vp3_hardware_scope_v1($db,$scope['user'])['id'];
    if(!vp3_lab_ready_v1($db))return ['unavailable',[],0,[]];
    [$rows,$next]=vp3_evidence_rows_v5($db,'SELECT id,profile,revision FROM vp3_hardware_prototypes_v1
        WHERE owner_user_id=? AND archived=0 ORDER BY id',[$owner],$offset);
    if(!$rows&&!$offset)return ['unconfigured',[],0,[]];
    $q=$db->prepare("SELECT seq,data_json FROM vp3_hardware_lab_records_v1 WHERE owner_user_id=? AND project_id=?
        AND revision=? AND kind='run' ORDER BY seq DESC LIMIT 1");
    $reports=[];$limited=false;
    foreach($rows as $project){
        try{
            $id=$project['id'];$rev=(int)$project['revision'];
            $saved=vp3_lab_revision_v1($db,$owner,$id,$rev);
            $draft=vp3_lab_draft_v1($saved['draft']);
            if($draft['profile']!==$project['profile'])throw new UnexpectedValueException('Wrong template.');
            $design=vp3_lab_review_v1($draft);
            $q->execute([$owner,$id,$rev]);$last=$q->fetch(PDO::FETCH_ASSOC);
            $facts=['saved_revision'=>$rev,'physical_measurement'=>'unknown','component_issues'=>array_column($design['issues'],'code'),
                'power_margin_ma'=>$design['margin'],'custom_component'=>isset($draft['parts']['custom'])];
            $observed=$design['issues']?'component_conflict':'untested_revision';
            $check=$design['issues']?'resolve_component_conflict':'simulate_saved_revision';
            if($last){
                $record=json_decode($last['data_json'],true,24,JSON_THROW_ON_ERROR);
                $run=$record['run']??null;
                if($record['draft']!==$draft||!is_array($run)||!is_array($run['timeline']??null))
                    throw new UnexpectedValueException('Unmatched run.');
                $steps=array_map(static fn(array $s)=>array_intersect_key($s,array_flip(['level','battery','online','fault'])),$run['timeline']);
                if(vp3_lab_simulate_v1($draft,$design,$steps)!==$run)throw new UnexpectedValueException('Run cannot be reproduced.');
                $facts+=['simulated'=>true,'device_ref'=>vp3_role_hash_v3([$owner,'prototype',$id]),'device_revision'=>$rev];
                $facts+=array_intersect_key($run,array_flip(['blocked','failures','offline','low','events','alerts']));
                $observed=$run['blocked']||$run['failures']||$run['offline']?'simulation_fault':'simulation_only';
                $check=$observed==='simulation_fault'?'repeat_fault_and_recovery':'measure_physical_unit';
            }
            if($facts['custom_component'])$facts['specification_check']='request_exact_revision_tolerances';
            $reports+=vp3_connected_observation_v5('hardware','prototype_lab',[$owner,$id],
                [$rev,$draft,$design,$last['seq']??null,$last['data_json']??null],$observed,$check,$facts);
        }catch(PDOException $error){throw $error;}
        catch(Throwable){$limited=true;}
    }
    return vp3_evidence_page_result_v5($reports,$offset,$next,$limited);
}

/** A phone-to-owner arrival needs an active holder-approved rule in this exact Chat.
 * A saved owner trip shortcut is a separate plan. It grants no use of a live fix. */
function vp3_connected_location_page_v5(PDO $db,array $scope,int $offset):array
{
    $arrivals=schema_metadata_table_exists($db,'vp3_phone_arrival_rules_v1');
    $saved=schema_metadata_table_exists($db,'vp3_phone_trip_shortcuts_v1');
    if(!$arrivals&&!$saved)return ['unconfigured',[],0,[]];
    require_once __DIR__.'/phone-tracking-v1.php';
    $owner=(int)$scope['user']['id'];$now=time();
    vp3_phone_account_v1($db,$owner,false);
    $reports=[];$next=0;$limited=false;$configured=false;
    if($saved){
        [$plans,$next]=vp3_evidence_rows_v5($db,"SELECT s.shortcut_ref,s.device_id,s.place_id,s.duration_minutes,s.created_epoch
            FROM vp3_phone_trip_shortcuts_v1 s JOIN vp3_phone_places_v1 p ON p.owner_user_id=s.owner_user_id AND p.id=s.place_id
            JOIN vp3_phone_devices_v1 d ON d.owner_user_id=s.owner_user_id AND d.id=s.device_id
            WHERE s.owner_user_id=? AND d.device_status='approved' AND d.expires_at>? AND p.accuracy BETWEEN 0 AND 50
            ORDER BY s.created_epoch DESC,s.shortcut_ref",[$owner,$now],$offset);
        foreach($plans as $plan){
            $configured=true;
            if((int)$plan['duration_minutes']<1||(int)$plan['created_epoch']>$now){$limited=true;continue;}
            $reports+=vp3_connected_observation_v5('location','saved_trip',[$owner,$plan['shortcut_ref']],$plan,
                'saved_option_only','verify_trip_intent_and_timing',['duration_minutes'=>(int)$plan['duration_minutes'],
                'direction'=>'owner_to_phone','uses_live_fix'=>false,'trip_started'=>false]);
        }
    }
    if($arrivals&&vp3_phone_arrival_ready_v1($db)){
        [$rules,$after]=vp3_evidence_rows_v5($db,"SELECT r.id,r.version,r.device_id,r.place_id,r.generation,r.accepted_at,r.visit_number,
            r.zone_state,e.id AS arrival_id,e.arrived_at,d.expires_at,d.started_at,d.fix_at,d.latitude,d.longitude,d.accuracy,
            p.latitude AS place_latitude,p.longitude AS place_longitude,p.accuracy AS place_accuracy
            FROM vp3_phone_arrival_rules_v1 r
            JOIN vp3_phone_devices_v1 d ON d.owner_user_id=r.owner_user_id AND d.id=r.device_id AND d.generation=r.generation
            JOIN vp3_phone_places_v1 p ON p.owner_user_id=r.owner_user_id AND p.id=r.place_id
            LEFT JOIN vp3_phone_arrival_events_v1 e ON e.rule_id=r.id AND e.visit_number=r.visit_number
            WHERE r.owner_user_id=? AND r.agent_id=? AND r.conversation_id=? AND r.state='active' AND r.accepted_at IS NOT NULL
            AND d.device_status='approved' AND d.allow_location=1 AND d.location_state='live' AND d.expires_at>?
            ORDER BY r.id",[$owner,$scope['agent_id'],$scope['conversation_id'],$now],$offset);
        $next=max($next,$after);
        foreach($rules as $r){
            $configured=true;
            if(!$r['arrival_id']||$r['zone_state']!=='inside')continue;
            $at=(int)$r['arrived_at'];$fix=(int)$r['fix_at'];
            if($at<=(int)$r['accepted_at']||!$r['started_at']||$at<(int)$r['started_at']||$at>$fix||$fix>$now
                ||$fix<=$now-VP3_PHONE_FRESH_SECONDS_V1||$at<=$now-VP3_PHONE_FRESH_SECONDS_V1)continue;
            foreach(['latitude'=>90,'longitude'=>180,'place_latitude'=>90,'place_longitude'=>180,
                'accuracy'=>VP3_PHONE_ARRIVAL_MAX_ERROR_V1,'place_accuracy'=>VP3_PHONE_ARRIVAL_MAX_ERROR_V1] as $field=>$max){
                if(!is_numeric($r[$field])||!is_finite((float)$r[$field])||abs((float)$r[$field])>$max
                    ||(str_contains($field,'accuracy')&&(float)$r[$field]<0))continue 2;
            }
            if(vp3_phone_arrival_zone_v1($r,$r)!=='inside')continue;
            $reports+=vp3_connected_observation_v5('location','phone_arrival',[$owner,$scope['agent_id'],$scope['conversation_id'],$r['id']],
                [$r['version'],$r['place_id'],$r['device_id'],$r['generation'],$r['accepted_at'],$r['started_at'],$r['arrival_id'],$r['visit_number'],$at],
                'recent_authorized_zone_entry','check_open_errand_before_expiry',['direction'=>'phone_to_owner',
                'accuracy'=>'within_saved_zone','uses_live_fix'=>true,'consent_active'=>true,'delayed_fix'=>false,'expires_epoch'=>min((int)$r['expires_at'],$at+VP3_PHONE_FRESH_SECONDS_V1)]);
        }
    }elseif($arrivals)$limited=true;
    if(!$configured&&!$offset)return [$limited?'unavailable':'unconfigured',[],0,[]];
    return vp3_evidence_page_result_v5($reports,$offset,$next,$limited);
}

/** The only live input is an already consented, time-limited aggregate. No pixels,
 * history replay, recognition, screen access or provider fallback. */
function vp3_connected_camera_v5(PDO $db,array $scope):array
{
    require_once __DIR__.'/agent-initiative-live-context-v1.php';
    $owner=(int)$scope['user']['id'];$agent=$scope['agent_id'];$chat=$scope['conversation_id'];
    $q=$db->prepare('SELECT surface,context_key,activity_state,last_heartbeat_at,details_json FROM agent_activity_state WHERE user_id=?');
    $q->execute([$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return [];
    $now=(int)floor(microtime(true)*1000);
    $packet=vp3_live_context_row_v1($row,$owner,$agent,$chat,null,$now);
    $eyes=$packet['eyes']??null;
    if(!$eyes||!isset($eyes['capture_id'])||vp3_live_context_time_v1($eyes['observed_at'])>$now)return [];
    $route=vp3_initiative_live_route_admit_v1($db,$scope);
    if(isset($eyes['visit_ref'])){
        require_once __DIR__.'/agent-eyes.php';
        $visit=vp3_eyes_visit($db,$scope['user'],$eyes['visit_ref'],$chat,$agent?'agent:'.$agent:'system');
        if(!$visit||($visit['capture_id']??null)!==$eyes['capture_id'])return [];
    }
    // Identical frames do not re-open a report. Each read still verifies the latest
    // sample and receiver clocks, the original capture and the allowed purpose.
    $observation=$eyes['participant_count']>0?'provisional_camera_signal':'no_confirmed_detection';
    return vp3_connected_observation_v5('eyes','camera_context',[$owner,$agent,$chat,$packet['session_id'],$eyes['capture_id']],
        [$packet['activity_tab'],$route,$eyes['visit_ref']??null,$eyes['greetings_allowed'],$eyes['capture_generation']],
        $observation,'verify_with_current_authorized_observation',['scope'=>'aggregate_only','identity_verified'=>false,
            'ephemeral'=>true,'live_presence_verified'=>false]);
}

function vp3_connected_eyes_page_v5(PDO $db,array $scope,int $offset):array
{
    $reports=[];$next=0;$limited=false;
    if(schema_metadata_table_exists($db,'agent_activity_state')){
        try{$reports=vp3_connected_camera_v5($db,$scope);}
        catch(RuntimeException){$limited=true;}
    }
    // A separately saved account reference is usable only in its original Chat.
    // Review the permission and revision, never the image, name or identity.
    // HEX compares the exact consent bytes across legacy table collations.
    if(schema_metadata_table_exists($db,'vp3_eyes_account_looks')&&schema_metadata_table_exists($db,'studio_participants')){
        $args=[(int)$scope['user']['id'],$scope['agent_id'],$scope['conversation_id']];
        [$looks,$next]=vp3_evidence_rows_v5($db,'SELECT l.participant_id,l.visual_revision,l.revision
            FROM vp3_eyes_account_looks l JOIN studio_participants p ON p.id=l.participant_id AND p.owner_user_id=l.owner_id
            WHERE l.owner_id=? AND l.agent_id=? AND l.chat_id=? AND l.photo IS NOT NULL AND LENGTH(l.photo)>0
            AND p.is_active=1 AND p.local_visual_consent=1 AND HEX(p.local_visual_consent_revision)=HEX(l.visual_revision)
            ORDER BY l.participant_id',$args,$offset);
        foreach($looks as $look){
            if(!preg_match('/^[0-9a-f]{32}$/D',$look['revision'])||!preg_match('/^[0-9a-f]{32}$/D',$look['visual_revision'])){
                $limited=true;continue;
            }
            $reports+=vp3_connected_observation_v5('eyes','saved_visual_reference',[...$args,$look['participant_id']],
                [$look['revision'],$look['visual_revision']],'authorized_reference_only','confirm_project_scope_before_comparison',
                ['scope'=>'reference_metadata_only','capture_time'=>'unknown','live_presence_verified'=>false]);
        }
    }
    if(!$reports&&!$next&&!$offset)return [$limited?'unavailable':'unconfigured',[],0,[]];
    return vp3_evidence_page_result_v5($reports,$offset,$next,$limited);
}
