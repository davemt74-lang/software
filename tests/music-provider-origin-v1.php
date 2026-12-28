<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../includes/music-provider-v1.php';
function check_music_origin(?string $expected,string $server,string $host,string $base='',string $path=''):void {
    global $config;
    $config=['site'=>['base_url'=>$base,'base_path'=>$path]];
    $_SERVER['SERVER_NAME']=$server;
    $_SERVER['HTTP_HOST']=$host;
    $_SERVER['HTTP_X_FORWARDED_HOST']='vp3.me';
    try{$actual=music_provider_v1_base_url();}
    catch(MusicProviderV1Exception $e){
        if($e->publicCode!=='provider_unconfigured'||$e->httpStatus!==503)throw $e;
        $actual=null;
    }
    if($actual!==$expected)throw new RuntimeException('Unexpected music origin for '.$server.' / '.$host);
}
check_music_origin('https://vp3.me','vp3.me','vp3.me');
check_music_origin('https://vp3.me','VP3.ME','VP3.ME:443','  ');
check_music_origin('https://vp3.me','vp3.me','vp3.me','http://vp3.me/');
check_music_origin('https://vp3.me','www.vp3.me','vp3.me','vp3.me');
check_music_origin('https://vp3.me/app','vp3.me','vp3.me','','/app');
check_music_origin('https://music.example.com/cloud','vp3.me','vp3.me','https://music.example.com/','cloud/');
check_music_origin('https://music.example.com','other.example.com','fake.example.com','https://music.example.com');
check_music_origin(null,'other.example.com','vp3.me');
check_music_origin(null,'vp3.me','vp3.me.example.com');
check_music_origin(null,'vp3.me','vp3.me:8080');
check_music_origin(null,'vp3.me','vp3.me','http://other.example.com');
check_music_origin(null,'vp3.me','vp3.me','https://vp3.me/one','/two');
check_music_origin(null,'','','');
echo "PASS canonical provider identity, legacy Cloud settings, explicit custom installs and wrong hosts\n";
