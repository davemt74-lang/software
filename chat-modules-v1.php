<?php
declare(strict_types=1);

// Public assets only. This endpoint neither starts a session nor boots the
// application. Request values never supply paths or executable content.
$groups=require __DIR__.'/includes/chat-module-groups-v1.php';
$id=$_GET['group']??null;
$version=$_GET['v']??null;
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true)||!is_string($id)||!isset($groups[$id])
    ||!is_string($version)||!preg_match('/^[a-f0-9]{16}$/D',$version)){
    http_response_code(404);
    exit;
}
$body='';
foreach($groups[$id] as $file){
    $path=__DIR__.'/'.$file;
    if(is_link($path)||!is_file($path)||($script=@file_get_contents($path))===false){
        http_response_code(503);
        exit;
    }
    // Keep the same failure boundary as separate classic script tags.
    $body.="\n/* ".$file." */\ntry {\n".$script."\n} catch (error) { setTimeout(() => {throw error},0) }\n";
}
header('Content-Type: application/javascript; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=86400');
if($_SERVER['REQUEST_METHOD']==='GET')echo $body;
