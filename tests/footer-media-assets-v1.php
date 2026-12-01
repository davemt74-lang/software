<?php
declare(strict_types=1);
function has_permission(string $key,array $user):bool{return empty($GLOBALS['denied']);}
function csrf_token():string{return 'footer-fixture';}
function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES);}
function url(string $path):string{return '/vp3'.$path;}
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_once dirname(__DIR__).'/includes/footer-media-v1.php';
$checks=0;
function media_asset_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
$GLOBALS['denied']=true;media_asset_check(vp3_footer_media_assets_v1(['id'=>1])==='','account and Chat permission are required');$GLOBALS['denied']=false;
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant_id'=>3];media_asset_check(vp3_footer_media_assets_v1(['id'=>1])==='','participant pages receive no private restore configuration');$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=null;
$assets=vp3_footer_media_assets_v1(['id'=>1]);media_asset_check(str_contains($assets,'footer-media-v1.js?v=')&&str_contains($assets,'chat-youtube-v1.js?v=')&&str_contains($assets,'"owner_id":1'),'member, Chat and Admin share versioned account-scoped media assets');
media_asset_check(str_contains($assets,'/vp3/api/phone-camera-v1.php')&&str_contains($assets,'/vp3/api/chat-youtube-playback-v1.php'),'source and viewer requests retain the installation base path');
media_asset_check(!str_contains($assets,'phone_number')&&!str_contains($assets,'captureKey'),'YouTube assets do not require an assigned phone number or expose stored provider credentials');
media_asset_check(vp3_footer_media_assets_v1(['id'=>1])==='','the shared header and footer cannot inject a second runtime');
echo 'FOOTER_MEDIA_ASSETS=PASS ('.$checks.' checks)'.PHP_EOL;
