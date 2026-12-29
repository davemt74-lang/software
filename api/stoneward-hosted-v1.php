<?php
declare(strict_types=1);
// Authenticated VP3 Chat media only. Never proxy a URL or the listener's artist-site credentials.
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/connected-stoneward-v1.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_once dirname(__DIR__).'/includes/music-provider-v1.php';
require_once dirname(__DIR__).'/includes/music-media.php';
require_once dirname(__DIR__).'/includes/music-provider-http-v1.php';

$media=null;$sent=0;$status=0;
try{
    music_provider_http_v1_headers();
    header('Cross-Origin-Resource-Policy: same-origin');
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    $user=current_user();
    $track=$_GET['track_id']??null;$play=$_GET['play']??null;
    if(!in_array($method,['GET','HEAD'],true)||!$user||!has_permission('chat.access',$user)||!has_permission('account.access',$user)
        ||vp3_participant_scope_v1()!==null||!vp3_stoneward_track_id_v1($track)||!is_string($play)||strlen($play)>180
        ||array_diff(array_keys($_GET),['track_id','play'])||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin')
        throw new RuntimeException('Unavailable');
    $pdo=db();$owner=(int)$user['id'];
    $connection=vp3_stoneward_connection_v1($pdo,$owner,substr($play,0,32));
    $binding=vp3_stoneward_hosted_verify_v1($connection,$track,$play,time());
    // Reuse this user's recent media ticket for HEAD, Range, looping and seeking. The site,
    // recording, selection revision, Chat audience and listener link are checked on every read.
    $cacheKey=hash('sha256',$play);
    $cached=$_SESSION['stoneward_audio_v1'][$cacheKey]??null;
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $renew=!is_array($cached)||($cached['expires']??0)<=time();
    if($renew)$cached=vp3_stoneward_hosted_ticket_v1($pdo,$owner,$connection,$track,$binding);
    else vp3_stoneward_hosted_authorize_v1($pdo,$owner,$connection,$track,$binding,false);
    if(session_id()===''||!session_start())throw new RuntimeException('Unavailable');
    reset_current_user_cache();
    $live=current_user();
    if(($live['id']??null)!==$owner||!has_permission('chat.access',$live)||!has_permission('account.access',$live)
        ||vp3_participant_scope_v1()!==null)throw new RuntimeException('Unavailable');
    if($renew){
        $entries=array_filter($_SESSION['stoneward_audio_v1']??[],static fn($row)=>($row['expires']??0)>time());
        $entries[$cacheKey]=$cached;
        $_SESSION['stoneward_audio_v1']=array_slice($entries,-8,null,true);
    }
    session_write_close();
    $media=music_provider_v1_media($pdo,$cached['ticket'],['hosted_audience'=>'chat','compact_range'=>true,'method'=>$method,
        'range'=>(string)($_SERVER['HTTP_RANGE']??''),'if_range'=>(string)($_SERVER['HTTP_IF_RANGE']??'')]);
    if(vp3_stoneward_connection_v1($pdo,$owner,$connection['id'])!==$connection)throw new RuntimeException('Unavailable');
    @ini_set('zlib.output_compression','0');
    while(ob_get_level()>0)if(!@ob_end_clean())break;
    header_remove('Content-Encoding');
    music_provider_http_v1_headers();
    $range=$media['range'];$status=(int)$range['status'];
    http_response_code($status);
    header('Accept-Ranges: bytes');
    header('ETag: '.$media['etag']);
    if($status===416){
        header('Content-Range: bytes */'.$media['size']);header('Content-Length: 0');
    }else{
        header('Content-Type: '.$media['mime']);
        header('Content-Length: '.$range['length']);
        header('Content-Disposition: inline; filename="music-stream"');
        header('X-Accel-Buffering: no');
        if($status===206)header('Content-Range: bytes '.$range['start'].'-'.$range['end'].'/'.$media['size']);
        if($method==='GET'){
            if(fseek($media['handle'],(int)($media['handle_offset']??$range['start']))!==0)throw new RuntimeException('Unavailable');
            $remaining=(int)$range['length'];
            while($remaining>0&&!feof($media['handle'])){
                $chunk=fread($media['handle'],min(65536,$remaining));
                if($chunk===false||$chunk==='')break;
                echo $chunk;$sent+=strlen($chunk);$remaining-=strlen($chunk);
                if(connection_status()!==CONNECTION_NORMAL)break;
            }
        }
    }
}catch(Throwable){
    if(!headers_sent()){
        foreach(['Content-Length','Content-Range','Content-Disposition','ETag','Accept-Ranges'] as $name)header_remove($name);
        http_response_code(404);
    }
}finally{
    if(is_array($media)){
        if(is_resource($media['handle']??null))fclose($media['handle']);
        try{music_provider_v1_delivery_record($pdo,$media,$method,$media['range']['status'],$sent);}
        catch(Throwable){error_log('Chat music delivery acknowledgement unavailable.');}
    }
}
