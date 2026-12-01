<?php
function current_user(){return ['id'=>1,'display_name'=>'Dave','role'=>'admin'];}
function user_has_role($role,$user){return ($user['role']??'')===$role;}
function has_permission($key,$user){return in_array($key,['chat.access','account.access'],true);}
function personal_knowledge_available($user){return false;}
function user_role_labels($user){return ['Admin'];}
function system_agent_name(){return 'VP3';}
function url($value){return $value;}
function e($value){return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function csrf_token(){return 'layout-fixture';}
function db(){return null;}
function notification_recent($user,$limit){return [];}
function notification_unread_count($user){return 31;}
function member_agent_voice_enabled($user){return false;}
function member_agent_voice_toggle_html($user){return '';}
function user_avatar_url($user){return '';}
function user_initials($user){return 'D';}
function member_navigation_section_label($key){return 'Workspace';}
function member_navigation_group_label($key){return ucfirst($key);}
function member_navigation_menu_links($user){
 $items=['home'=>'Home','chat'=>'Agent Chat','profile_agent'=>'Profile Agent','messages'=>'Messages',
  'contacts'=>'Contacts','connections'=>'Connections','knowledge'=>'My Knowledge','media_library'=>'Media Library',
  'canvases'=>'Canvases','hardware_builds'=>'Hardware Builds','transcriptions'=>'My Transcriptions','calendar'=>'My Calendar','scheduling'=>'Scheduling','profile_commerce'=>'Products',
  'campaigns'=>'Campaigns','rewards'=>'Rewards','team'=>'Team','account'=>'Account','ai_usage'=>'AI Usage History'];
 $out=[];foreach($items as $key=>$label)$out[]=['key'=>$key,'label'=>$label,'url'=>'/'.$key.'.php','group'=>'identity'];return $out;
}
$root=dirname(__DIR__,2);$mainSidebarActive='chat';$mainSidebarUseNewChatButton=true;
$mainSidebarHistoryRows=[['id'=>42,'title'=>'Workshop research','updated_at'=>'2026-11-10 08:00:00'],
 ['id'=>43,'title'=>'Ideas for the next project','updated_at'=>'2026-11-09 14:00:00']];
ob_start();require $root.'/includes/main-sidebar.php';$sidebar=ob_get_clean();
$memberHeaderTitle='Agent Chat';$memberHeaderSubtitle='Longfellow';$memberHeaderActiveKey='chat';$memberHeaderShowAgentOrb=false;
$memberHeaderActions='<button type="button" class="chat-transcription-canvas-button" aria-label="Open Transcription Intelligence"></button>';
ob_start();require $root.'/includes/member-header.php';$header=ob_get_clean();
echo json_encode(['sidebar'=>$sidebar,'header'=>$header],JSON_THROW_ON_ERROR);
