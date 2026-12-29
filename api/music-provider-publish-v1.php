<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/music-provider-bootstrap-v1.php';
require_once dirname(__DIR__).'/includes/music-provider-publish-v1.php';
try{
    music_provider_http_v1_headers();
    music_provider_http_v1_method(['POST']);
    if($_GET||!empty($_SERVER['HTTP_ORIGIN']))music_provider_v1_error('invalid_request',403,'Server connections only.');
    if(preg_match('~^multipart/form-data;~i',(string)($_SERVER['CONTENT_TYPE']??''))){
        if(empty($_POST)&&empty($_FILES))music_provider_v1_error('upload_too_large',413,'Review the server upload limit.');
        if(array_keys($_POST)!==['request']||!is_string($_POST['request'])||strlen($_POST['request'])>32768)
            music_provider_v1_error('invalid_request',422,'Check the song request.');
        $body=json_decode($_POST['request'],true,16);
        if(!is_array($body)||!in_array($body['action']??'',['publish.create','publish.sync'],true))music_provider_v1_error('invalid_request',422,'Choose a song to publish.');
    }else $body=music_provider_http_v1_input();
    if(($body['action']??'')==='connect.status'&&music_provider_http_v1_bearer()==='')
        music_provider_v1_error('missing_authorization',401,'No Authorization header received.');
    music_provider_http_v1_reply(music_provider_publish_action(music_provider_http_v1_db(),music_provider_http_v1_bearer(),$body,$_FILES));
}catch(Throwable $error){music_provider_http_v1_failure($error);}
