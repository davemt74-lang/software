<?php
declare(strict_types=1);

/** An account-bound Chat URL identifies a public song. It never contains a provider or listener grant. */
const VP3_STONEWARD_HOSTED_PATH='/api/stoneward-hosted-v1.php';
const VP3_STONEWARD_HOSTED_LIFETIME=7200;

function vp3_stoneward_hosted_binding_v1(mixed $binding): string
{
    if(!is_array($binding))throw new RuntimeException('Missing hosted recording.',502);
    if(!in_array($binding['mode']??null,['preview','full'],true))throw new RuntimeException('Invalid listening mode.',502);
    $ids=[$binding['mode']];
    foreach(['installation_id','site_id','recording_id','asset_id'] as $key){
        $value=$binding[$key]??null;
        if(!is_string($value)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$value))
            throw new RuntimeException('Invalid hosted recording.',502);
        $ids[]=$value;
    }
    return hash('sha256',implode('|',$ids));
}

function vp3_stoneward_hosted_signature_v1(array $connection,string $track,string $payload): string
{
    $secret=ai_master_key();
    if(!$secret)throw new RuntimeException('The private player is unavailable.',503);
    return hash_hmac('sha256',json_encode(['stoneward-hosted-v1',(int)$connection['owner_user_id'],$connection['id'],
        $connection['instance_id'],$connection['remote_connection_id'],$connection['origin'],$connection['token_ciphertext'],
        $track,$payload],JSON_THROW_ON_ERROR),$secret);
}

function vp3_stoneward_hosted_url_v1(array $connection,string $track,array $binding,int $now): string
{
    $payload=$connection['id'].'.'.($now+VP3_STONEWARD_HOSTED_LIFETIME).'.'.vp3_stoneward_hosted_binding_v1($binding);
    return VP3_STONEWARD_HOSTED_PATH.'?track_id='.$track.'&play='.$payload.'.'.vp3_stoneward_hosted_signature_v1($connection,$track,$payload);
}

function vp3_stoneward_hosted_verify_v1(array $connection,string $track,string $play,int $now): string
{
    if(!vp3_stoneward_track_id_v1($track)||!preg_match('/^([a-f0-9]{32})\.(\d{10})\.([a-f0-9]{64})\.([a-f0-9]{64})$/D',$play,$parts)
        ||$parts[1]!==$connection['id']||(int)$parts[2]<=$now||(int)$parts[2]>$now+VP3_STONEWARD_HOSTED_LIFETIME
        ||!hash_equals(vp3_stoneward_hosted_signature_v1($connection,$track,substr($play,0,-65)),$parts[4]))
        throw new RuntimeException('Refresh the song in Chat.',403);
    return $parts[3];
}

/** Verify consent, visibility, preview policy and the same recording on each request. */
function vp3_stoneward_hosted_authorize_v1(PDO $pdo,int $owner,array $connection,string $track,string $binding,bool $issue,?callable $transport=null): array
{
    $field=$issue?'hostedTrackId':'publicTrackId';
    [,$data,$current]=vp3_stoneward_playback_response_v1($pdo,$owner,$connection['id'],
        [$field=>$track],VP3_STONEWARD_PLAY_V1,$transport);
    $row=$data['track']??null;
    if($current!==$connection||!is_array($row)||($row['trackId']??null)!==$track
        ||!hash_equals($binding,vp3_stoneward_hosted_binding_v1($row['hosted']??null)))
        throw new RuntimeException('The recording changed. Refresh Chat.',409);
    return $row;
}

/** Keep a ticket within its signed lifetime, leaving headroom for a final
 * authorization round trip. Reusing a ticket never bypasses the listener and
 * origin checks on each request, or the provider's signed media checks. */
function vp3_stoneward_hosted_cache_expiry_v1(int $expiresMs,int $now):int
{
    $expires=min($now+300,intdiv($expiresMs,1000))-15;
    if($expires<=$now)throw new RuntimeException('The private stream expired.',503);
    return $expires;
}

/** The artist's short-lived grant is consumed within VP3, never returned to Chat. */
function vp3_stoneward_hosted_ticket_v1(PDO $pdo,int $owner,array $connection,string $track,string $binding,?callable $transport=null): array
{
    require_once __DIR__.'/music-provider-v1.php';
    $row=vp3_stoneward_hosted_authorize_v1($pdo,$owner,$connection,$track,$binding,true,$transport);
    $source=$row['hosted'];$grant=$row['grant']??[];
    $site=music_provider_v1_authorize_site($pdo,$source['site_id'],music_provider_v1_now());
    if($site['origin']!==$connection['origin']||music_provider_v1_installation($pdo)['installation_id']!==$source['installation_id']
        ||!is_string($grant['hosted_grant']??null)||($grant['mode']??null)!==$source['mode'])
        throw new RuntimeException('This origin or grant changed.',403);
    $recording=music_provider_v1_public_recording($pdo,$site,$source['recording_id']);
    if($recording['asset_id']!==$source['asset_id']||$recording['availability']!=='ready')
        throw new RuntimeException('The selected audio changed.',409);
    $receipt=music_provider_v1_playback_action($pdo,['protocol'=>MUSIC_PROVIDER_V1_PROTOCOL,'action'=>'playback.begin',
        'site_id'=>$site['site_id'],'recording_id'=>$source['recording_id'],'play_id'=>music_provider_v1_uuid($grant['play_id']??null),
        'playback_key'=>'mps1_'.bin2hex(random_bytes(32)),'hosted_grant'=>$grant['hosted_grant'],
        'source_surface'=>'agent','source_url'=>'','position_ms'=>0,'playback_rate'=>1],['hosted_audience'=>'chat']);
    if(($receipt['mode']??null)!==$source['mode'])throw new RuntimeException('The listening mode changed.',409);
    parse_str((string)parse_url($receipt['media']['url'],PHP_URL_QUERY),$query);
    if(!is_string($query['ticket']??null))throw new RuntimeException('The stream could not be verified.',502);
    return ['ticket'=>$query['ticket'],'expires'=>vp3_stoneward_hosted_cache_expiry_v1((int)$receipt['media']['ticket_expires_ms'],time())];
}
