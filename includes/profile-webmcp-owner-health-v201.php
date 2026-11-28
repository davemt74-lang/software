<?php
declare(strict_types=1);

require_once __DIR__.'/profile-webmcp-health-v201.php';
require_once __DIR__.'/profile-webmcp-analytics-v130.php';
require_once __DIR__.'/agent-observation-authority-v1.php';

const VP3_PROFILE_WEBMCP_OWNER_HEALTH_V201='vp3.profile.webmcp.owner-health.v1';
const VP3_PROFILE_WEBMCP_HEALTH_FRESH_SECONDS_V201=3600;

/** The HTTP session stays locked; canonical identity and grants are read again before release. */
function vp3_profile_webmcp_health_authority_v201(PDO $pdo,array $profile,?array $viewer): array
{
    if($pdo->inTransaction())throw new RuntimeException('Health diagnostics need a current independent read.',503);
    $owner=(int)($viewer['id']??0);
    if($owner<1||(int)($profile['user_id']??0)!==$owner
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)){
        throw new RuntimeException('Private Profile owner access is required.',403);
    }
    if(!function_exists('has_permission')||!function_exists('personal_capability_has_v242')||!function_exists('profile_for_user')){
        throw new RuntimeException('Profile permissions are unavailable.',503);
    }
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);$live=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||empty($live['is_active'])||!has_permission('account.access',$live)
        ||!vp3_observation_personal_permission_v1($pdo,$live,'profile_agent.access'))throw new RuntimeException('Private Profile access changed.',403);
    $current=profile_for_user($pdo,$owner,false);
    if(!is_array($current)||(int)($current['user_id']??0)!==$owner)throw new RuntimeException('Profile unavailable.',404);
    return ['user'=>$live,'profile'=>$current];
}

/** Lookup only: a health read must not create or reactivate a native property. */
function vp3_profile_webmcp_health_property_v201(PDO $pdo,int $owner,int $propertyId): ?array
{
    if(!function_exists('vp3_radar_schema_ready')||!vp3_radar_schema_ready($pdo)){
        if($propertyId>0)throw new RuntimeException('Profile diagnostics storage is unavailable.',503);
        return null;
    }
    $q=$pdo->prepare($propertyId>0
        ?'SELECT * FROM vp3_radar_properties WHERE id=? AND owner_user_id=?'
        :"SELECT * FROM vp3_radar_properties WHERE owner_user_id=? AND property_type='native' ORDER BY id LIMIT 1");
    $q->execute($propertyId>0?[$propertyId,$owner]:[$owner]);$property=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if($propertyId>0&&(!$property||!in_array($property['property_type']??null,['native','external'],true))){
        throw new RuntimeException('Profile property unavailable.',404);
    }
    return $property;
}

function vp3_profile_webmcp_health_text_v201(mixed $value,int $limit=160): string
{
    return is_string($value)?mb_substr(preg_replace('/[^A-Za-z0-9._:-]/','_',$value)??'',0,$limit):'';
}

/** One bounded, exact property/surface sample of the existing canonical Radar ledger. */
function vp3_profile_webmcp_health_recent_v201(PDO $pdo,int $owner,?array $property,string $surface,int $now,int $currentExpected): array
{
    $out=['sample_limit'=>80,'sample_size'=>0,'completed_count'=>0,'failure_count'=>0,
        'last_call'=>null,'last_success'=>null,'last_failure'=>null,'registration'=>[
            'state'=>'not_observed','evidence'=>'client_reported_counts','actual_registration_verified'=>false,
            'registered_tool_count'=>null,'client_expected_tool_count'=>null,'server_expected_tool_count'=>null,'current_server_expected_tool_count'=>$currentExpected,
            'count_mismatch'=>null,'occurred_at'=>null,'age_seconds'=>null,'runtime_build'=>'','release_version'=>'',
        ]];
    if(!$property)return $out;
    $q=$pdo->prepare("SELECT event_type,details_json,occurred_at FROM vp3_radar_events
        WHERE owner_user_id=? AND property_id=? AND event_type IN
        ('webmcp_tool_called','webmcp_tool_completed','webmcp_tool_failed','webmcp_tool_denied','webmcp_manifest_loaded','webmcp_discovered','webmcp_tool_registered')
        ORDER BY occurred_at DESC,id DESC LIMIT 80");
    $q->execute([$owner,(int)$property['id']]);
    $registrationSeen=false;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $details=json_decode((string)($row['details_json']??''),true);
        if(!is_array($details)||($details['surface']??null)!==$surface)continue;
        $out['sample_size']++;$event=(string)$row['event_type'];
        $item=['event_name'=>$event,'tool'=>vp3_profile_webmcp_tool_name_v130((string)($details['tool']??'')),
            'status'=>vp3_profile_webmcp_health_text_v201($details['status']??'',40),'surface'=>$surface,
            'result_code'=>vp3_profile_webmcp_health_text_v201($details['result_code']??'',80),
            'duration_ms'=>max(0,min(3600000,(int)($details['duration_ms']??0))),
            'occurred_at'=>(string)$row['occurred_at']];
        if($event==='webmcp_tool_called'&&$out['last_call']===null)$out['last_call']=$item;
        if($event==='webmcp_tool_completed'){$out['completed_count']++;$out['last_success']??=$item;}
        if(in_array($event,['webmcp_tool_failed','webmcp_tool_denied'],true)){$out['failure_count']++;$out['last_failure']??=$item;}
        // A newer missing/invalid report must not borrow a healthy older client's counts.
        if($registrationSeen)continue;$registrationSeen=true;
        $registered=vp3_profile_webmcp_health_count_v201($details['client_registered_tool_count']??null);
        $expected=vp3_profile_webmcp_health_count_v201($details['server_expected_tool_count']??null);
        if($registered===null||$expected===null)continue;
        $clientExpected=vp3_profile_webmcp_health_count_v201($details['client_expected_tool_count']??null);
        $at=strtotime((string)$row['occurred_at'].' UTC');
        $age=$at===false?null:max(0,$now-$at);
        $stale=$at===false||$at>$now+300||$age>VP3_PROFILE_WEBMCP_HEALTH_FRESH_SECONDS_V201;
        $mismatch=$registered!==$expected||$expected!==$currentExpected||($clientExpected!==null&&$clientExpected!==$currentExpected);
        $out['registration']=['state'=>$stale?'stale':($mismatch?'count_mismatch':'counts_match'),
            'evidence'=>'client_reported_counts','actual_registration_verified'=>false,
            'registered_tool_count'=>$registered,'client_expected_tool_count'=>$clientExpected,'server_expected_tool_count'=>$expected,'current_server_expected_tool_count'=>$currentExpected,
            'count_mismatch'=>$stale?null:$mismatch,'occurred_at'=>(string)$row['occurred_at'],'age_seconds'=>$age,
            'runtime_build'=>vp3_profile_webmcp_health_text_v201($details['client_runtime_build']??''),
            'release_version'=>vp3_profile_webmcp_health_text_v201($details['client_release_version']??'')];
    }
    return $out;
}

function vp3_profile_webmcp_health_scope_key_v201(array $authority,?array $property): string
{
    $profile=$authority['profile'];
    return hash('sha256',json_encode([(int)$authority['user']['id'],(string)($authority['user']['role']??''),
        (string)($profile['username']??''),(bool)($profile['is_public']??false),
        $property?array_intersect_key($property,array_flip(['id','owner_user_id','property_type','is_active','verified_at'])):null],JSON_THROW_ON_ERROR));
}

/** Private service; no owner selector, model call, token issue, DDL or domain mutation. */
function vp3_profile_webmcp_health_snapshot_v201(PDO $pdo,array $profile,?array $viewer,int $propertyId=0): array
{
    if($propertyId<0)throw new InvalidArgumentException('Choose a valid property.',400);
    $authority=vp3_profile_webmcp_health_authority_v201($pdo,$profile,$viewer);$profile=$authority['profile'];
    $owner=(int)$authority['user']['id'];$property=vp3_profile_webmcp_health_property_v201($pdo,$owner,$propertyId);
    $scopeKey=vp3_profile_webmcp_health_scope_key_v201($authority,$property);
    $surface=($property['property_type']??null)==='external'?'external_site':'native_profile';
    if(!function_exists('vp3_profile_webmcp_resolve_capabilities_v190')||!function_exists('vp3_profile_webmcp_negotiate_v200')
        ||!function_exists('vp3_profile_webmcp_protocol_descriptor_v200'))throw new RuntimeException('Profile runtime unavailable.',503);
    $resolution=vp3_profile_webmcp_resolve_capabilities_v190($pdo,$profile,null,['surface'=>$surface,'strict_observation'=>true,
        'features'=>['stateful_chat'=>true,'scheduling'=>true,'commerce'=>true,'campaigns'=>true]]);
    $protocol=vp3_profile_webmcp_protocol_descriptor_v200($surface);
    $manifest=['allowed_tools'=>$resolution['allowed_tools'],'resolver'=>['version'=>$resolution['resolver_version']],
        'negotiation'=>vp3_profile_webmcp_negotiate_v200($surface,[
            'manifest_versions'=>$protocol['supported_manifest_versions']??[],
            'release_versions'=>$protocol['supported_release_versions']??[],
            'runtime_build'=>$protocol['current_runtime_build']??'','negotiation_contract'=>$protocol['contract']??'',
        ])];
    $readiness=vp3_profile_webmcp_health_readiness_v201($pdo,$profile,$authority['user'],$surface,$manifest,$property);
    $propertyReady=$property&&!empty($property['is_active'])&&!empty($property['verified_at'])&&!empty($profile['is_public']);
    $readiness['components']['property']=vp3_profile_webmcp_health_component_v201((bool)$propertyReady,'',$surface);
    $componentsReady=$readiness['healthy']&&(bool)$propertyReady;
    $recent=vp3_profile_webmcp_health_recent_v201($pdo,$owner,$property,$surface,time(),count($resolution['allowed_tools']));
    $countsMatch=$recent['registration']['state']==='counts_match';
    $status=!$componentsReady||$recent['registration']['state']==='count_mismatch'?'degraded':($countsMatch?'healthy':'unknown');
    $after=vp3_profile_webmcp_health_authority_v201($pdo,$profile,$viewer);
    $propertyAfter=vp3_profile_webmcp_health_property_v201($pdo,$owner,$propertyId);
    if(!hash_equals($scopeKey,vp3_profile_webmcp_health_scope_key_v201($after,$propertyAfter))){
        throw new RuntimeException('Profile diagnostic scope changed. Refresh before continuing.',409);
    }
    return ['contract'=>VP3_PROFILE_WEBMCP_OWNER_HEALTH_V201,'private'=>true,'status'=>$status,
        'healthy'=>$componentsReady&&$countsMatch,'components_ready'=>$componentsReady,'surface'=>$surface,
        'property'=>$property?['id'=>(int)$property['id'],'type'=>(string)$property['property_type'],
            'active'=>!empty($property['is_active']),'verified'=>!empty($property['verified_at'])]:null,
        'components'=>$readiness['components'],'release_ok'=>$readiness['release_ok'],
        'server_contract_compatible'=>$readiness['negotiation_compatible'],
        'current_anonymous_tool_count'=>count($resolution['allowed_tools']),
        'registration'=>$recent['registration'],'recent'=>array_diff_key($recent,['registration'=>true]),
        'contains_sensitive_payload'=>false];
}
