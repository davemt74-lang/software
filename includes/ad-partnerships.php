<?php
declare(strict_types=1);
require_once __DIR__.'/advertising-campaigns-v1.php';
require_once __DIR__.'/music-media.php';
require_once __DIR__.'/stem-mp3-metadata-v1.php';

function ad_track_sql(): string
{
    return " FROM artist_catalog_tracks_v181 t JOIN artist_workspaces_v181 w ON w.id=t.workspace_id
        JOIN users u ON u.id=w.artist_user_id AND u.is_active=1
        WHERE t.is_published=1 AND t.visibility='public' AND LOWER(t.audio_path) LIKE '%.mp3'";
}
function ad_rate(PDO $db,int $artist,int $track,int $render,int $affiliate,bool $listed): void
{
    ad_tx($db,static function()use($db,$artist,$track,$render,$affiliate,$listed){
        $row=ad_row($db,'SELECT t.id'.ad_track_sql().' AND t.id=? AND w.artist_user_id=?'.ad_lock($db),[$track,$artist]);
        if(!$row&&$listed)throw new DomainException('Choose your published MP3.');
        ad_query($db,'DELETE FROM vp3_ad_rates WHERE track=? AND artist=?',[$track,$artist]);
        if($listed)ad_query($db,'INSERT INTO vp3_ad_rates VALUES(?,?,?,?)',[$track,$artist,$render,$affiliate]);
    });
}
/** Return complete MPEG frames entirely within the approved time window. */
function ad_clip_bytes(string $file,int $start,int $seconds): string
{
    if($start<0||$start>43200||$seconds<1||$seconds>90||!is_file($file)||filesize($file)>67108864)throw new DomainException('Choose a 1–90 second excerpt from an MP3 up to 64 MB.');
    $bytes=file_get_contents($file);
    if($bytes===false)throw new DomainException('Recording unavailable.');
    $offset=0;$size=strlen($bytes);
    if(substr($bytes,0,3)==='ID3'&&$size>=10){
        $offset=10;for($i=6;$i<10;$i++)$offset+=(ord($bytes[$i])&127)<<(7*(9-$i));
        if(ord($bytes[3])===4&&(ord($bytes[5])&16))$offset+=10;
    }
    $elapsed=0.0;$first=null;$last=null;
    while($offset+4<=$size&&$elapsed<$start+$seconds){
        $frame=stem_mp3_frame_v1($bytes,$offset);
        if(!$frame||$offset+$frame['length']>$size)break;
        $next=$elapsed+$frame['samples']/$frame['sample_rate'];
        if($elapsed>=$start&&$next<=$start+$seconds){$first??=$offset;$last=$offset+$frame['length'];}
        $offset+=$frame['length'];$elapsed=$next;
    }
    if($first===null||$last===null||$elapsed+0.0001<$start+$seconds)throw new DomainException('The excerpt extends past the readable recording.');
    return substr($bytes,$first,$last-$first);
}
function ad_offer(PDO $db,int $brand,string $campaign,int $track,int $start,int $seconds,int $ppr,int $affiliate,bool $listedRates): string
{
    return ad_tx($db,static function()use($db,$brand,$campaign,$track,$start,$seconds,$ppr,$affiliate,$listedRates){
        $c=ad_row($db,'SELECT id FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?'.ad_lock($db),[$campaign,$brand]);
        if(!$c)throw new DomainException('Choose your own campaign.');
        if(ad_row($db,"SELECT id FROM vp3_ad_deals WHERE campaign=? AND status IN ('offered','countered','accepted')".ad_lock($db),[$campaign]))throw new DomainException('Resolve the current partnership first.');
        $r=ad_row($db,'SELECT t.title,t.audio_path,w.artist_user_id AS artist'.ad_track_sql().' AND t.id=?',[$track]);
        $rates=ad_row($db,'SELECT * FROM vp3_ad_rates WHERE track=? AND artist=?'.ad_lock($db),[$track,$r['artist']??0]);
        if(!$rates||$brand===(int)$r['artist'])throw new DomainException('Choose another artist’s listed recording.');
        $file=music_media_local_path($r['audio_path']);if(!$file)throw new DomainException('Recording unavailable.');
        $clip=ad_clip_bytes($file,$start,$seconds);
        $id=ad_id();$artist=(int)$r['artist'];
        ad_query($db,'INSERT INTO vp3_ad_deals VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$id,$campaign,$brand,$artist,$track,$r['title'],$start,$seconds,
            $listedRates?$rates['render_bp']:$ppr,$listedRates?$rates['affiliate_bp']:$affiliate,$artist,'offered',1,$clip,time()]);
        return $id;
    });
}
function ad_deal_action(PDO $db,int $user,string $id,int $version,string $action,int $render=0,int $affiliate=0): void
{
    ad_tx($db,static function()use($db,$user,$id,$version,$action,$render,$affiliate){
        $r=ad_row($db,'SELECT artist,brand,turn,status,version,render_bp,affiliate_bp FROM vp3_ad_deals WHERE id=?'.ad_lock($db),[$id]);
        if(!$r||$version!==(int)$r['version']||!in_array($user,[(int)$r['brand'],(int)$r['artist']],true))throw new DomainException('Offer changed or unavailable.');
        $waiting=in_array($r['status'],['offered','countered'],true);
        if($action==='end'&&($waiting||$r['status']==='accepted'))$status='ended';
        elseif($waiting&&$user===(int)$r['turn'])$status=match($action){'accept'=>'accepted','counter'=>'countered','decline'=>'declined',default=>throw new DomainException('Choose an offer action.')};
        else throw new DomainException('This offer is awaiting the other party.');
        $turn=$user===(int)$r['artist']?$r['brand']:$r['artist'];
        ad_query($db,'UPDATE vp3_ad_deals SET status=?,turn=?,render_bp=?,affiliate_bp=?,version=version+1 WHERE id=?',[
            $status,$turn,$action==='counter'?$render:$r['render_bp'],$action==='counter'?$affiliate:$r['affiliate_bp'],$id]);
    });
}

function ad_admin_end_deal(PDO $db,int $actor,string $id,int $version,string $reason): void
{
    ad_tx($db,static function()use($db,$actor,$id,$version,$reason){
        $reason=ad_text($reason,250);
        $r=ad_row($db,'SELECT campaign,status,version FROM vp3_ad_deals WHERE id=?'.ad_lock($db),[$id]);
        if(!$r||(int)$r['version']!==$version||!in_array($r['status'],['offered','countered','accepted'],true))throw new DomainException('Partnership changed. Review it again.');
        ad_query($db,"UPDATE vp3_ad_deals SET status='withdrawn',version=version+1 WHERE id=?",[$id]);
        ad_query($db,'INSERT INTO vp3_ad_audit VALUES(?,?,?,?,?,?)',[ad_id(),$r['campaign'],$actor,'withdraw music',$reason,time()]);
    });
}
