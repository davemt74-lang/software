<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/includes/agent-specialist-connected-v5.php';
require_once dirname(__DIR__,2).'/includes/connected-sites-reports-v1.php';
require_once dirname(__DIR__,2).'/includes/hardware-builds-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-tracking-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-eyes-photoshoot.php';
require_once dirname(__DIR__,2).'/includes/agent-live-context-v1.php';

function connected_setup_v5(PDO $db):void
{
    vp3_gelato_schema_v1($db);vp3_connected_sites_report_schema_v1($db);
    vp3_hardware_builds_install_v1($db);
    vp3_phone_schema_v1($db);vp3_phone_trip_shortcuts_install_v1($db,'');
    if(!schema_metadata_column_exists($db,'users','display_name'))$db->exec("ALTER TABLE users ADD COLUMN display_name VARCHAR(32) DEFAULT 'Owner'");
    $db->exec("CREATE TABLE IF NOT EXISTS studio_participants(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT,is_active INT,
        local_visual_consent INT,local_visual_consent_revision CHAR(32))");
    vp3_shoot_install($db);
}

function connected_property_v5(PDO $db,int $number,bool $sales=false,string $state='ready'):string
{
    $now=time();$id=sprintf('%032x',$number);
    $location=['id'=>$number,'name'=>'PRIVATE LOCATION','timezone'=>'UTC'];
    $db->prepare('INSERT INTO vp3_gelato_connections_v1
        (id,owner_user_id,instance_id,remote_connection_id,origin,label,agent_name,scopes_json,locations_json,token_ciphertext,created_at)
        VALUES(?,1,?,?,?,?,?,?,?,?,?)')->execute([$id,$id,$id,'https://example.invalid','PRIVATE SITE','Shop',
        json_encode([$sales?'sales.daily.read':'tickets.open.read']),json_encode([$location]),'PRIVATE TOKEN',gmdate('c')]);
    $grant=vp3_connected_sites_report_grant_v1(vp3_gelato_connection_v1($db,1,$id));
    $date=gmdate('Y-m-d',time()-86400);
    $data=$sales?['businessDate'=>$date,'history'=>[$date=>['verified_at'=>$now,'totals'=>['netSales'=>'9432.10']]]]:
        [hash('sha256',$id)=>['kind'=>'pos_kitchen_target','status'=>'open','verified_at'=>$now,'generation'=>1,'ticket_number'=>'PRIVATE-TICKET']];
    $db->prepare('INSERT INTO vp3_connected_site_reports_v1
        (owner_user_id,provider,connection_id,location_id,grant_revision,checked_at,verified_at,state,tickets_checked,findings_json)
        VALUES(1,?,?,?,?,?,?,?,?,?)')->execute([$sales?'foodmonster_sales':'foodmonster',$id,$number,$grant,$now,
            $state==='ready'?$now:$now-1200,$state,$sales?null:1,json_encode($data)]);
    return $id;
}

function connected_design_v5(PDO $db,array $user,bool $fault=true):array
{
    $id='ff000000-1111-4111-8111-000000000001';
    $draft=vp3_lab_catalog_v1()['profiles']['mat']['draft'];$draft['notes']='PRIVATE PROTOTYPE';
    $base=['id'=>$id,'owner_id'=>1];
    vp3_hardware_request_v1($db,$user,$base+['action'=>'lab_save','expected_revision'=>0,
        'request_id'=>'ff000000-1111-4111-8111-000000000002','draft'=>$draft]);
    $step=['online'=>true,'level'=>96,'battery'=>80,'fault'=>$fault?'sensor':''];
    vp3_hardware_request_v1($db,$user,$base+['action'=>'lab_run','expected_revision'=>1,
        'request_id'=>'ff000000-1111-4111-8111-000000000003','steps'=>[$step]]);
    return [$base,$draft];
}

function connected_arrival_v5(PDO $db,bool $save=false):array
{
    $phone=str_repeat('b',32);$place=str_repeat('c',32);$rule=str_repeat('d',32);$now=time();
    $db->prepare("INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,
        allow_location,generation,location_state,latitude,longitude,accuracy,fix_at,started_at,created_at,expires_at,last_seen_at)
        VALUES(?,1,?,'PRIVATE PHONE','guest','approved',1,3,'live',34.67893,-111.78554,9,?,?,?,?,?)")
        ->execute([$phone,hash('sha256',$phone),$now-1,$now-150,$now-400,$now+900,$now]);
    $db->prepare("INSERT INTO vp3_phone_places_v1(owner_user_id,id,name,name_hash,latitude,longitude,accuracy,created_at)
        VALUES(1,?,'PRIVATE PLACE',?,34.67893,-111.78554,10,?)")->execute([$place,hash('sha256',$place),$now-300]);
    $db->prepare("INSERT INTO vp3_phone_arrival_rules_v1
        (id,owner_user_id,device_id,place_id,generation,agent_id,conversation_id,task_query,state,version,zone_state,accepted_at,visit_number)
        VALUES(?,1,?,?,3,17,170,'PRIVATE ERRAND','active',2,'outside',?,0)")->execute([$rule,$phone,$place,$now-90]);
    $db->beginTransaction();
    vp3_phone_arrival_fix_v1($db,vp3_phone_row_v1($db,1,$phone),['arrival_grants'=>[$rule=>2]],$now);
    $db->commit();
    if($save)$db->prepare('INSERT INTO vp3_phone_trip_shortcuts_v1 VALUES(1,?,?,30,?,?)')
        ->execute([$phone,$place,str_repeat('a',32),$now-200]);
    return [$phone,$rule];
}

function connected_reference_v5(PDO $db):void
{
    $visual=str_repeat('8',32);
    $db->prepare("INSERT INTO studio_participants(id,owner_user_id,is_active,local_visual_consent,local_visual_consent_revision)
        VALUES(501,1,1,1,?)")->execute([$visual]);
    $db->prepare("INSERT INTO vp3_eyes_account_looks VALUES(1,17,170,501,?,?,'PRIVATE IMAGE BYTES')")->execute([$visual,str_repeat('1',32)]);
}

function connected_live_v5(PDO $db,int $age=0,int $generation=1):void
{
    $at=gmdate('Y-m-d\TH:i:s\Z',time()-$age);
    $binding=['owner_user_id'=>1,'agent_id'=>17,'conversation_id'=>170,'activity_tab'=>str_repeat('9',32),'visible'=>true,'focused'=>true];
    $raw=$binding+['contract'=>VP3_LIVE_CONTEXT_V1,'session_id'=>'bbbbbbbb-1111-4111-8111-111111111111','observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),
        'eyes'=>['capture_id'=>'22222222-1111-4111-8111-111111111111','capture_generation'=>$generation,'active'=>true,
            'context_allowed'=>true,'participant_count'=>1,'known_count'=>0,'unknown_count'=>1,'observed_at'=>$at]];
    $details=$binding+['chat_focused'=>true,'live_context'=>vp3_live_context_sanitize_v1($raw,$binding)];
    $db->prepare("UPDATE agent_activity_state SET last_heartbeat_at=?,details_json=? WHERE user_id=1")
        ->execute([gmdate('Y-m-d H:i:s'),json_encode($details)]);
}
