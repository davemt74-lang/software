<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/music-provider-bootstrap-v1.php';

try {
    music_provider_http_v1_headers();
    $method=music_provider_http_v1_method(['GET','POST','OPTIONS']);
    $pdo=music_provider_http_v1_db();
    $extended=['operations.sync',...MUSIC_CONNECT_V2_ACTIONS,'connect.progress','artist.read','artist.submit','artist.withdraw','campaign.rehearse','campaign.hold','campaign.resolve','campaign.status','edition.pilot'];
    if ($method==='GET') {
        $toolsReady=music_connect_ready($pdo);
        if($toolsReady&&!sw_ops_ready($pdo))$extended=array_values(array_diff($extended,['operations.sync']));
        $v2Ready=$toolsReady && music_connect_v2_ready($pdo);
        if (!$v2Ready) $extended=array_values(array_diff($extended,MUSIC_CONNECT_V2_ACTIONS));
        if (array_diff(array_keys($_GET),['action'])||!in_array($_GET['action']??'discovery',['discovery'],true))
            music_provider_v1_error('unsupported_action',422,'Use provider discovery or a documented POST operation.');
        header('Access-Control-Allow-Origin: *');
        music_provider_http_v1_reply(['ok'=>true,'installation_id'=>music_provider_v1_installation($pdo)['installation_id'],
            'api_url'=>music_provider_v1_base_url().'/api/music-provider-v1.php','supported_protocols'=>[MUSIC_PROVIDER_V1_PROTOCOL],
            'connect_build'=>'2.0','connection_v2_ready'=>$v2Ready,'connect_tools_ready'=>$toolsReady,
            'capabilities'=>array_merge([...MUSIC_PROVIDER_HOSTED_ACTIONS,'hosted.progress','catalog.read','selection.update','selection.patch','listening.report','import.manifest','playback.begin','playback.renew','playback.events','media.read','artwork.read'],$toolsReady?$extended:[]),
            'visitor_access'=>'selected_public_recordings','uses'=>['public_streaming'],'cookies_required'=>false,
            'source_page_profile'=>'public_music_pages_v2','connection_profile'=>'stoneward_connect_v1',
            'connection_ready'=>music_provider_publish_schema_ready($pdo),'connection_site_format'=>'hostname',
            'site_verification'=>['protocol'=>'vp3_music_site_v1','path'=>'/api/vp3-music-site.php'],
            'limits'=>['media_ticket_seconds'=>300,'session_seconds'=>86400,'selection_recordings'=>500,'catalog_page'=>50],
            'unsupported'=>['private_or_paid_entitlements','downloads','royalty_accrual','listener_identity_import','automatic_catalog_expansion']]);
    }
    if ($method==='OPTIONS') {
        if (array_diff(array_keys($_GET),['site_id'])) music_provider_v1_error('invalid_request',422,'Use the registered site identifier for preflight.');
        $site=music_provider_v1_authorize_site($pdo,music_provider_v1_uuid($_GET['site_id']??null),music_provider_v1_now());
        music_provider_http_v1_cors($site['origin'],['POST'],['content-type','authorization']);
    }
    $input=music_provider_http_v1_input();$token=music_provider_http_v1_bearer();
    if (in_array($input['action'],[...MUSIC_PROVIDER_HOSTED_ACTIONS,'hosted.progress','catalog.read','selection.update','selection.patch','listening.report','import.manifest',...$extended],true)) {
        // This is a server credential. Do not expose a cross-origin browser route
        // that encourages embedding it in public player code.
        if ((string)($_SERVER['HTTP_ORIGIN']??'')!=='') music_provider_v1_error('backend_required',403,'Use the site backend for music catalog management.');
        if ($_GET) music_provider_v1_error('invalid_request',422,'Send management selectors in the JSON request.');
        $action=$input['action'];
        if(in_array($action,$extended,true)&&!music_connect_ready($pdo))
            music_provider_v1_error('schema_unavailable',503,'Run Database Upgrade to enable Connect tools.');
        if (in_array($action,MUSIC_CONNECT_V2_ACTIONS,true)) {
            if (!music_connect_v2_ready($pdo)) music_provider_v1_error('schema_unavailable',503,'Run Database Upgrade on VP3 Cloud to enable Connect 2.');
            music_provider_http_v1_reply(music_connect_v2_action($pdo,$token,$input));
        }
        if($action==='connect.progress')music_provider_http_v1_reply(music_connect_progress($pdo,$input));
        if(str_starts_with($action,'campaign.'))music_provider_http_v1_reply(music_provider_campaign_action($pdo,$token,$input));
        $site=music_provider_v1_authenticate($pdo,$token,music_provider_v1_now());
        if($action==='operations.sync')music_provider_http_v1_reply(sw_ops_receive($pdo,$site,$input));
        if(str_starts_with($action,'artist.')){
            require_once dirname(__DIR__).'/includes/music-connected-artist.php';
            music_provider_http_v1_reply(music_connected_artist_action($pdo,$site,$input));
        }
        if($action==='edition.pilot')music_provider_http_v1_reply(music_edition_pilot($pdo,$site,$input));
        music_provider_http_v1_reply(music_provider_v1_backend_action($pdo,$site,$input));
    }
    if (!in_array($input['action'],['playback.begin','playback.renew','playback.events'],true))
        music_provider_v1_error('unsupported_action',422,'Choose a supported music provider action.');
    if (array_diff(array_keys($_GET),['site_id'])) music_provider_v1_error('invalid_request',422,'This playback URL contains unsupported selectors.');
    $siteId=music_provider_v1_uuid($input['site_id']??null);
    if (isset($_GET['site_id'])&&$_GET['site_id']!==$siteId) music_provider_v1_error('unavailable',404,'This music session is unavailable.');
    $site=music_provider_v1_authorize_site($pdo,$siteId,music_provider_v1_now());
    music_provider_http_v1_cors($site['origin'],['POST'],['content-type','authorization']);
    if ($input['action']==='playback.begin') {
        if ($token!=='') music_provider_v1_error('invalid_credential',401,'Begin a visitor session without a management credential.');
    } elseif (!preg_match('/^mps1_[a-f0-9]{64}$/D',$token)) {
        music_provider_v1_error('invalid_credential',401,'Use this playback session’s visitor credential.');
    }
    music_provider_http_v1_reply(music_provider_v1_playback_action($pdo,$input,[
        'site_id'=>$siteId,'origin'=>(string)($_SERVER['HTTP_ORIGIN']??''),'playback_key'=>$token,
    ]));
} catch (Throwable $error) {music_provider_http_v1_failure($error);}
