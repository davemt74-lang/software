<?php
declare(strict_types=1);
// Only host authentication/navigation seams are synthetic. Pages, shared shells,
// source projections, controllers and dashboard assets are production files.
if(!function_exists('e')){function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}}
if(!function_exists('require_login')){function require_login():void{if(!current_user()){http_response_code(401);exit('Sign in');}}}
if(!function_exists('require_permission')){function require_permission(string $permission):void{require_login();if(!has_permission($permission,current_user(),true)){http_response_code(403);exit('Access required');}}}
if(!function_exists('personal_knowledge_available')){function personal_knowledge_available(?array $user=null):bool{return false;}}
if(!function_exists('member_navigation_menu_links')){function member_navigation_menu_links(?array $user=null):array{return [['label'=>'Connections','url'=>url('/connections.php'),'key'=>'connections','group'=>'workspace']];}}
if(!function_exists('user_role_labels')){function user_role_labels(?array $user=null):array{return [ucfirst(($user??current_user())['role']??'member')];}}
if(!function_exists('user_avatar_url')){function user_avatar_url(?array $user=null):string{return '';}}
if(!function_exists('user_initials')){function user_initials(?array $user=null):string{return 'VP';}}
if(!function_exists('member_agent_voice_enabled')){function member_agent_voice_enabled(?array $user=null):bool{return false;}}
if(!function_exists('member_agent_voice_toggle_html')){function member_agent_voice_toggle_html(?array $user=null):string{return '';}}
if(!function_exists('notification_recent')){function notification_recent(?array $user=null,int $limit=6):array{return [];}}
if(!function_exists('notification_unread_count')){function notification_unread_count(?array $user=null):int{return 0;}}
if(!function_exists('flash')){function flash(string $key):string{return '';}}
if(!function_exists('permission_v105_has')){function permission_v105_has(string $permission,?array $user=null):bool{return false;}}
$GLOBALS['VP3_AGENT_ORB_RENDERED']=true; // Agent/phone providers are outside this isolated dashboard host.
if(!defined('VP3_SPECIALIST_USAGE_READ_ONLY'))define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
if(!function_exists('vp3_phone_workspace_button_v1')){function vp3_phone_workspace_button_v1(?array $user=null):string{return '';}}
