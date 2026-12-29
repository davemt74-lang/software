<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-config-v1.php';

function member_navigation_profile_url(?array $user = null): string
{
    $user ??= current_user();
    if (!$user || (int)($user['id'] ?? 0) < 1) return '';
    $pdo=db();
    if($pdo&&function_exists('profile_agent_schema_ready')&&profile_agent_schema_ready($pdo)){
        try{
            $profile=profile_migrate_artist_identity($pdo,$user);$username=trim((string)($profile['username']??''));
            if($username!==''&&!empty($profile['is_active'])){$profileUrl=profile_public_url($username);if(empty($profile['is_public']))$profileUrl.=(str_contains($profileUrl,'?')?'&':'?').'preview=1';return $profileUrl;}
        }catch(Throwable $e){}
    }
    if(function_exists('artist_workspace_v181_profile_url_for_user')){try{return artist_workspace_v181_profile_url_for_user($user);}catch(Throwable $e){return '';}}
    return '';
}

function member_agent_voice_enabled(?array $user = null): bool
{
    $user??=current_user();if(!$user||(int)($user['id']??0)<1)return false;$pdo=db();if(!$pdo)return false;
    try{
        if(function_exists('chat_settings_agent_voice_enabled_v237'))return chat_settings_agent_voice_enabled_v237($pdo,$user);
        if(!function_exists('chat_settings_get_v237'))return false;$settings=chat_settings_get_v237($pdo,(int)$user['id']);return !empty($settings['agent_voice_enabled']);
    }catch(Throwable $e){return false;}
}

function member_navigation_entitled(?array $user,string $capability,bool $legacyFallback=true): bool
{
    $user??=current_user();if(!$user)return false;
    if(user_has_role('admin',$user))return true;
    if(!function_exists('subscription_schema_ready')||!subscription_schema_ready())return $legacyFallback;
    $sub=subscription_current($user);if(!$sub)return false;
    if(subscription_has_entitlement($user,'legacy.permissions'))return $legacyFallback;
    return subscription_has_entitlement($user,$capability);
}

function member_navigation_package_permission(?array $user,string $permission,bool $legacyFallback): bool
{
    $user??=current_user();if(!$user)return false;
    if(function_exists('subscription_effective_permission'))return subscription_effective_permission($permission,$user);
    return $legacyFallback;
}

/**
 * Resolve the canonical member-navigation key from the executing script.
 * Pages may still provide an explicit sidebar key; this is the safe fallback
 * that keeps active state consistent across legacy and newer VP3 workspaces.
 */
function member_navigation_active_key(?string $scriptName = null): string
{
    $scriptName ??= (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $path='/' . ltrim(str_replace('\\','/',trim($scriptName)),'/');
    if($path==='/')return '';
    if($path==='/admin/index.php')return 'admin';
    if($path==='/admin/team-workspaces.php')return 'team_workspaces';

    $map=[
        'home.php'=>'home',
        'chat.php'=>'chat',
        'contacts.php'=>'contacts',
        'connections.php'=>'connections',
        'profile-agent.php'=>'profile_agent',
        'messages.php'=>'messages',
        'knowledge.php'=>'knowledge',
        'media-library.php'=>'media_library',
        'phone-tracking.php'=>'phone_tracking',
        'canvases.php'=>'canvases',
        'local-knowledge.php'=>'local_knowledge',
        'memory.php'=>'memory',
        'artist-listening.php'=>'transcriptions',
        'calendar.php'=>'calendar',
        'calendar-event.php'=>'calendar',
        'meetings.php'=>'meetings',
        'meeting.php'=>'meetings',
        'account.php'=>'account',
        'settings-homeserver.php'=>'homeserver',
        'workspace-data.php'=>'workspace_data',
        'hosting.php'=>'hosting',
        'apps.php'=>'apps',
        'specialist-training-dashboard.php'=>'specialist_training',
        'client-updates.php'=>'client_updates',
        'plugins.php'=>'plugins',
        'subscription.php'=>'subscription',
        'token-packs.php'=>'token_packs',
        'ai-usage.php'=>'ai_usage',
        'scheduling.php'=>'scheduling',
        'appointment-lifecycle.php'=>'appointment_lifecycle',
        'commerce.php'=>'commerce',
        'campaigns.php'=>'campaigns',
        'advertising.php'=>'advertising',
        'ad-partners.php'=>'advertising',
        'rewards.php'=>'rewards',
        'reward-inbox.php'=>'chat',
        'reward-considering.php'=>'chat',
        'reward-sent.php'=>'chat',
        'reward-claimed.php'=>'chat',
        'rewards-wallet.php'=>'chat',
        'campaign-claim.php'=>'claim_terminal',
        'profile-commerce-products.php'=>'profile_commerce',
        'profile-commerce-delivery.php'=>'profile_commerce_delivery',
        'profile-commerce-refund-requests.php'=>'profile_commerce_refunds',
        'voice-profile.php'=>'voice_profile',
        'team.php'=>'team',
        'team-scheduling.php'=>'team_scheduling',
        'productions.php'=>'productions',
        'production-desk.php'=>'productions',
        'music-workspace.php'=>'music_workspace',
        'music-library.php'=>'music_library',
        'my-soundbase.php'=>'music_soundbase',
        'music-releases.php'=>'music_releases',
        'vp3-builder.php'=>'vp3_builder',
        'player.php'=>'music_player',
    ];
    return $map[basename($path)]??'';
}

function member_navigation_section_label(string $key): string
{
    return match($key){
        'home','chat','profile_agent','voice_profile'=>'Agent',
        'messages','contacts','connections','knowledge','media_library','phone_tracking','canvases','local_knowledge','memory','transcriptions','calendar'=>'Workspace',
        'meetings','scheduling','appointment_lifecycle','commerce','campaigns','advertising','rewards','claim_terminal','profile_commerce','profile_commerce_delivery','profile_commerce_refunds'=>'Business',
        'team','team_scheduling','team_workspaces'=>'Team',
        'music_workspace','music_library','music_soundbase','music_releases','vp3_builder','music_player'=>'Music',
        'account','homeserver','hosting','apps','client_updates','plugins','subscription','token_packs','ai_usage'=>'Account',
        'specialist_training'=>'Build & Host',
        'admin'=>'Administration',
        default=>'Workspace',
    };
}

function member_navigation_group_label(string $group): string
{
    return match($group){
        'primary'=>'Agent',
        'identity'=>'Account & Data',
        'agent'=>'Business & Automation',
        'collaboration'=>'Team',
        'creator'=>'Creator',
        'admin'=>'Administration',
        'session'=>'Session',
        default=>'More',
    };
}

function member_agent_voice_toggle_html(?array $user = null): string
{
    $user??=current_user();
    if(!$user||!member_navigation_package_permission($user,'chat.access',has_permission('chat.access',$user))||!member_navigation_entitled($user,'voice.access',true))return '';
    $checked=member_agent_voice_enabled($user)?' checked':'';
    return '<label class="member-agent-voice-toggle" title="Allow spoken Agent responses and notification announcements"><span class="member-agent-voice-label">Agent Voice</span><input type="checkbox" data-agent-voice-toggle data-vp3-global-agent-voice aria-label="Agent Voice"'.$checked.'><span class="member-agent-voice-switch" aria-hidden="true"><span></span></span></label>';
}

function member_navigation_menu_links(?array $user = null): array
{
    $user??=current_user();if(!$user)return [];$links=[];
    $add=static function(array &$target,string $key,string $label,string $href,string $group,bool $danger=false):void{if($href==='')return;$target[]=['key'=>$key,'label'=>$label,'url'=>$href,'group'=>$group,'danger'=>$danger];};

    $chatAllowed=member_navigation_package_permission($user,'chat.access',has_permission('chat.access',$user))&&member_navigation_entitled($user,'main_ai.access',true);
    $accountAllowed=member_navigation_package_permission($user,'account.access',has_permission('account.access',$user));
    $add($links,'home','Home',url('/home.php'),'primary');
    if($chatAllowed)$add($links,'chat','Main Feed',url('/chat.php'),'primary');
    if($accountAllowed && $chatAllowed && (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1() === null))
        $add($links,'specialist_training','Specialist Training',url('/specialist-training-dashboard.php'),'agent');

    if($chatAllowed && (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1() === null))
        $add($links,'advertising','Advertising',url('/advertising.php'),'agent');

    $profileUrl=member_navigation_profile_url($user);if($profileUrl!=='')$add($links,'profile','View Profile',$profileUrl,'identity');
    if($accountAllowed){
        $add($links,'account','My Account',url('/account.php'),'identity');
        $add($links,'client_updates','Client Updates',url('/client-updates.php'),'identity');
        $add($links,'homeserver','HomeServer',url('/settings-homeserver.php'),'identity');
        $add($links,'workspace_data','HomeServer data',url('/workspace-data.php'),'identity');
        $add($links,'hosting','Cloud Hosting',url('/hosting.php'),'identity');
        $add($links,'apps','Apps',url('/apps.php'),'identity');
        $add($links,'plugins','Plugins',url('/plugins.php'),'identity');
        $add($links,'messages','Messages',url('/messages.php'),'identity');
        $add($links,'subscription','Plan & Usage',url('/subscription.php'),'identity');
        if(function_exists('token_pack_schema_ready')&&token_pack_schema_ready())$add($links,'token_packs','Buy AI Tokens',url('/token-packs.php'),'identity');
        if($chatAllowed)$add($links,'ai_usage','AI Usage History',url('/ai-usage.php'),'identity');
        $add($links,'contacts','My Contacts',url('/contacts.php'),'identity');
        if(has_permission('account.access',$user))$add($links,'connections','Connections',url('/connections.php'),'identity');
        $add($links,'calendar','My Calendar',url('/calendar.php'),'agent');
        if(function_exists('video_meeting_schema_ready_v1800')&&video_meeting_schema_ready_v1800())$add($links,'meetings','Meetings',url('/meetings.php'),'agent');
    }
    if(member_navigation_entitled($user,'knowledge.access',personal_capability_has_v242('personal_knowledge.access',$user)))$add($links,'knowledge','My Knowledge',url('/knowledge.php'),'identity');
    if(has_permission('chat.access',$user)&&has_permission('account.access',$user))$add($links,'phone_tracking','Phone Tracking',url('/phone-tracking.php'),'identity');
    if(has_permission('chat.access',$user)&&has_permission('account.access',$user))$add($links,'productions','Productions',url('/production-desk.php'),'creator');
    if(has_permission('chat.access',$user))$add($links,'media_library','Media Library',url('/media-library.php'),'identity');
    if($accountAllowed&&$chatAllowed&&personal_capability_has_v242('personal_knowledge.access',$user)){
        $add($links,'canvases','Canvases',url('/canvases.php'),'identity');
    }
    if($accountAllowed&&$chatAllowed&&vp3_hardware_builds_enabled_v1()){
        $add($links,'hardware_builds','Hardware Builds',url('/chat.php?hardware_builds=1'),'identity');
    }
    if($accountAllowed&&$chatAllowed&&(!function_exists('setting')||(string)setting('vp3_hardware_store_enabled_v1','1')==='1')){
        $add($links,'hardware_store','VP3 Store',url('/chat.php?hardware_store=1'),'identity');
    }
    if($accountAllowed&&member_navigation_entitled($user,'knowledge.access',personal_capability_has_v242('personal_knowledge.access',$user)))$add($links,'local_knowledge','Local Knowledge',url('/local-knowledge.php'),'identity');
    if(member_navigation_package_permission($user,'chat.access',has_permission('chat.access',$user)))$add($links,'memory','My Memory',url('/memory.php'),'identity');
    if(member_navigation_entitled($user,'profile_agent.access',personal_capability_has_v242('profile_agent.access',$user)))$add($links,'profile_agent','Profile Agent',url('/profile-agent.php'),'identity');
    if($accountAllowed&&function_exists('agent_scheduling_schema_ready_v430')&&agent_scheduling_schema_ready_v430()){
        $add($links,'scheduling','Scheduling',url('/scheduling.php'),'agent');
    }
    if($accountAllowed&&function_exists('agent_appointment_lifecycle_schema_ready_v700')&&agent_appointment_lifecycle_schema_ready_v700())$add($links,'appointment_lifecycle','Appointment Lifecycle',url('/appointment-lifecycle.php'),'agent');
    if($accountAllowed&&function_exists('agent_commerce_schema_ready_v800')&&agent_commerce_schema_ready_v800()){
        $add($links,'commerce','Commerce',url('/commerce.php'),'agent');
        $add($links,'profile_commerce','Profile Commerce',url('/profile-commerce-products.php'),'agent');
        $add($links,'profile_commerce_delivery','Delivery',url('/profile-commerce-delivery.php'),'agent');
        $add($links,'profile_commerce_refunds','Refund Requests',url('/profile-commerce-refund-requests.php'),'agent');
    }
    $pdo=db();
    if($accountAllowed&&$pdo&&function_exists('vp3_plugin_effective_state_v360')){
        try{
            $trackyState=vp3_plugin_effective_state_v360($pdo,$user,'tracky');
            $trackyEnabled=!empty($trackyState['enabled']);
            $add($links,'tracky',$trackyEnabled?'Tracky':'Tracky — Enable',$trackyEnabled?url('/tracky.php'):url('/plugins.php'),'identity');
        }catch(Throwable $e){}
    }
    if($pdo&&function_exists('campaigns_rewards_plugin_state_v100')){
        try{
            $campaignState=campaigns_rewards_plugin_state_v100($user,$pdo);
            $campaignNavVisible=!empty($campaignState['enabled']);
            if(!$campaignNavVisible&&function_exists('campaigns_rewards_user_has_access_v100')){
                $campaignNavVisible=campaigns_rewards_user_has_access_v100($pdo,$user);
            }
            if($campaignNavVisible){
                $add($links,'campaigns','Campaigns',url('/campaigns.php'),'agent');
                $add($links,'rewards','Rewards',url('/rewards.php'),'agent');
                $canClaim=false;
                if(function_exists('campaigns_rewards_schema_ready_v100')&&campaigns_rewards_schema_ready_v100($pdo)){
                    foreach(campaigns_rewards_accessible_merchants_v100($pdo,$user) as $merchant){
                        if(function_exists('campaigns_rewards_platform_can_v100')&&campaigns_rewards_platform_can_v100($pdo,(int)$merchant['id'],(int)$user['id'],'claims.process')){$canClaim=true;break;}
                    }
                }
                if($canClaim)$add($links,'claim_terminal','Claim Terminal',url('/campaign-claim.php'),'agent');
            }
        }catch(Throwable $e){}
    }
    if(member_navigation_entitled($user,'transcription.access',member_navigation_package_permission($user,'artist_listening.access',has_permission('artist_listening.access',$user))))$add($links,'transcriptions','My Transcriptions',url('/artist-listening.php'),'identity');
    if(member_navigation_entitled($user,'voice.access',personal_capability_has_v242('voice_profile.access',$user)))$add($links,'voice_profile','Voice Profile',url('/voice-profile.php'),'agent');

    $teamState=function_exists('team_subscription_state')?team_subscription_state($user):['authorized'=>false];
    if(!empty($teamState['authorized'])){
        $add($links,'team','My Team',url('/team.php'),'collaboration');
        if($accountAllowed&&function_exists('agent_team_scheduling_schema_ready_v600')&&agent_team_scheduling_schema_ready_v600())$add($links,'team_scheduling','Team Scheduling',url('/team-scheduling.php'),'collaboration');
    }

    $musicEnabled=function_exists('music_workspace_enabled_v320')?music_workspace_enabled_v320($user):false;
    $musicWorkspaces=[];
    if($pdo&&function_exists('music_workspace_resources_v330_accessible_workspaces')){
        try{
            if(!function_exists('music_workspace_resources_v330_schema_ready')||music_workspace_resources_v330_schema_ready($pdo)){
                $musicWorkspaces=music_workspace_resources_v330_accessible_workspaces($pdo,$user);
            }
        }catch(Throwable $e){$musicWorkspaces=[];}
    }
    if($musicEnabled||$musicWorkspaces)$add($links,'music_workspace','Music Workspace',url('/music-workspace.php'),'creator');
    if($accountAllowed && (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1()===null)){
        // Prefer the active workspace. A production-only role has no Builder rights.
        $builderWorkspace=null;
        foreach($musicWorkspaces as $studio){
            if((int)$studio['artist_user_id']!==(int)$user['id'] && ($studio['access_role']??'')!=='manager')continue;
            $builderWorkspace??=(int)$studio['id'];
            if((int)$studio['id']===(int)($_SESSION['music_workspace_id']??0)){
                $builderWorkspace=(int)$studio['id'];
                break;
            }
        }
        if($builderWorkspace)$add($links,'vp3_builder','VP3 Builder',url('/vp3-builder.php?workspace='.$builderWorkspace),'creator');
    }

    $memberships=[];if($pdo&&function_exists('artist_workspace_v104_memberships_for_user')){try{$memberships=artist_workspace_v104_memberships_for_user($pdo,(int)$user['id']);}catch(Throwable $e){}}
    if($memberships)$add($links,'team_workspaces','Team Workspaces',url('/admin/team-workspaces.php'),'creator');

    if(user_has_role('admin',$user))$add($links,'admin','Admin Dashboard',url('/admin/index.php'),'admin');
    $add($links,'logout','Log Out',url('/logout.php'),'session',true);
    return $links;
}
