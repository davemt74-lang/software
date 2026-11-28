<?php
declare(strict_types=1);

require_once __DIR__.'/profile-public-media-v174.php';
require_once __DIR__.'/agent-observation-authority-v1.php';

const VP3_PROFILE_WEBMCP_DISCOVERY_V110='profile-webmcp-discovery-v110-20261128';
const VP3_PROFILE_WEBMCP_DISCOVERY_TOOLS_V110=[
    'vp3.profile.links.list','vp3.profile.media.get','vp3.profile.public_state.get','vp3.agent.get',
];

function vp3_profile_webmcp_links_v110(array $profile): array
{
    $links=[];
    foreach(vp3_profile_webmcp_public_profile_v100($profile)['links'] as $label=>$url)$links[]=['label'=>$label,'url'=>$url];
    return $links;
}

function vp3_profile_webmcp_media_v110(array $profile): array
{
    $media=['avatar_url'=>profile_public_media_url_v174((string)($profile['avatar_path']??''),'avatars'),
        'cover_url'=>profile_public_media_url_v174((string)($profile['cover_path']??''),'profile-covers')];
    return array_filter($media,static fn(string $url):bool=>$url!=='');
}

/** Current public authority only; owner/admin access never publishes a private profile. */
function vp3_profile_webmcp_discovery_live_v110(PDO $pdo,array $expected,string $surface,array $transport): array
{
    if($pdo->inTransaction())throw new RuntimeException('Public discovery needs a current independent read.',503);
    $owner=(int)($expected['user_id']??0);
    $profile=$owner>0?profile_for_user($pdo,$owner,false):null;
    if(!$profile||(int)($profile['user_id']??0)!==$owner||empty($profile['is_active'])||empty($profile['is_public'])
        ||empty($profile['username'])||!hash_equals((string)($expected['username']??''),(string)$profile['username'])){
        throw new RuntimeException('This public profile is unavailable.',404);
    }
    if($surface==='external_site'){
        $expectedProperty=is_array($transport['property']??null)?$transport['property']:[];
        $property=vp3_radar_external_property_by_key($pdo,(string)($expectedProperty['public_key']??''));
        if(!$property||(int)$property['id']!==(int)($expectedProperty['id']??0)||(int)$property['owner_user_id']!==$owner){
            throw new RuntimeException('This connected site is unavailable.',404);
        }
        vp3_profile_webmcp_external_origin_v120($property,(string)($transport['origin']??''));
    }
    return $profile;
}

function vp3_profile_webmcp_agent_v110(PDO $pdo,array $profile): array
{
    $owner=(int)$profile['user_id'];$user=profile_user_row($pdo,$owner);
    if(!$user||empty($user['is_active'])||!vp3_observation_personal_permission_v1($pdo,$user,'profile_agent.access')
        ||!vp3_observation_personal_permission_v1($pdo,$user,'profile_chat.access'))throw new RuntimeException('This Profile Agent is unavailable.',404);
    $agent=profile_active_agent($pdo,$profile);
    if(!$agent||empty($agent['is_active'])||(int)($agent['owner_user_id']??0)!==$owner)throw new RuntimeException('This Profile Agent is unavailable.',404);
    return ['id'=>(int)$agent['id'],'name'=>(string)($agent['display_name']??''),'system_name'=>system_agent_name(),
        'greeting'=>trim((string)($profile['profile_agent_greeting']??'')),'ai_representative'=>true];
}

/** Availability flags only; no slots, orders, visitor identities or private state. */
function vp3_profile_webmcp_public_state_v110(PDO $pdo,array $profile,?array $viewer,array $manifest,string $surface): array
{
    $external=(array)($manifest['external']??[]);
    if($surface==='native_profile'&&(int)($viewer['id']??0)>0){
        $viewer=profile_user_row($pdo,(int)$viewer['id']);
        if(!$viewer||empty($viewer['is_active']))$viewer=null;
    }
    $resolution=vp3_profile_webmcp_resolve_capabilities_v190($pdo,$profile,$surface==='external_site'?null:$viewer,[
        'surface'=>$surface,'strict_observation'=>true,'features'=>[
            'stateful_chat'=>!empty($external['stateful_profile_agent']),'scheduling'=>!empty($external['scheduling_enabled']),
            'commerce'=>!empty($external['commerce_enabled']),'campaigns'=>!empty($external['campaigns_enabled']),
        ],
    ]);
    $caps=$resolution['capabilities'];$tools=$resolution['allowed_tools'];$session=$resolution['session'];
    $authenticated=$surface==='native_profile'&&!empty($session['authenticated']);
    return ['profile_agent_available'=>in_array('vp3.agent.get',$tools,true),
        'booking_available'=>in_array('vp3.booking.options.list',$tools,true),'commerce_available'=>in_array('vp3.commerce.products.list',$tools,true),
        'campaigns_available'=>in_array('vp3.campaigns.list',$tools,true),'rewards_available'=>$authenticated&&!empty($caps['rewards']),
        'social_available'=>$authenticated&&!empty($caps['social']),'messaging_available'=>$authenticated&&!empty($caps['messaging']),
        'public_links_available'=>vp3_profile_webmcp_links_v110($profile)!==[],'public_media_available'=>vp3_profile_webmcp_media_v110($profile)!==[],
        'viewer_authenticated'=>$authenticated,'viewer_identity_disclosed'=>$authenticated&&!empty($session['visitor_profile_known'])];
}

/** No chat creation, model call, identity disclosure write, domain action or new store. */
function vp3_profile_webmcp_discover_v110(PDO $pdo,array $profile,?array $viewer,array $manifest,string $surface,string $tool,array $transport=[]): array
{
    if(!in_array($surface,['native_profile','external_site'],true)||!in_array($tool,VP3_PROFILE_WEBMCP_DISCOVERY_TOOLS_V110,true)
        ||!in_array($tool,(array)($manifest['allowed_tools']??[]),true))throw new RuntimeException('Public discovery is unavailable.',403);
    $project=static fn(array $live):array=>match($tool){
        'vp3.profile.links.list'=>['links'=>vp3_profile_webmcp_links_v110($live)],
        'vp3.profile.media.get'=>['media'=>(object)vp3_profile_webmcp_media_v110($live)],
        'vp3.profile.public_state.get'=>['public_state'=>vp3_profile_webmcp_public_state_v110($pdo,$live,$viewer,$manifest,$surface)],
        'vp3.agent.get'=>['agent'=>vp3_profile_webmcp_agent_v110($pdo,$live)],
    };
    $first=$project(vp3_profile_webmcp_discovery_live_v110($pdo,$profile,$surface,$transport));
    $last=$project(vp3_profile_webmcp_discovery_live_v110($pdo,$profile,$surface,$transport));
    if(json_encode($first,JSON_THROW_ON_ERROR)!==json_encode($last,JSON_THROW_ON_ERROR))throw new RuntimeException('Public discovery changed. Refresh before continuing.',409);
    return $last;
}
