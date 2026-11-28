<?php
declare(strict_types=1);

function vp3_media_playback_secret_v1(): ?string
{
    $secret=$_SESSION['vp3_media_playback_secret_v1']??null;
    if(!is_string($secret)&&session_status()===PHP_SESSION_ACTIVE){
        $secret=$_SESSION['vp3_media_playback_secret_v1']=bin2hex(random_bytes(32));
    }
    return is_string($secret)&&preg_match('/\A[a-f0-9]{64}\z/D',$secret)===1?$secret:null;
}
