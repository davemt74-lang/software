<?php
declare(strict_types=1);

/**
 * Only the two pages which negotiated this peer may replace it. Each surface
 * has a lock-protected, short-lived pair of SDP columns. Store the generation
 * and hashed page bindings with the offer, erase them on the same stop/expiry
 * and unwrap before returning SDP to the browser. Legacy SDP stays immutable.
 */
function vp3_camera_exchange_v1(array $slot): array
{
    $offer=$slot['offer_sdp']??null;
    $answer=$slot['answer_sdp']??null;
    $source=$receiver='-';
    $version=0;
    $refresh=false;
    if ($offer!==null && str_starts_with($offer,'vp3-camera/1 ')) {
        [$header,$offer]=explode("\n",$offer,2);
        [,$source,$receiver,$generation,$pending]=explode(' ',$header);
        $version=(int)$generation;
        $refresh=$pending==='1';
    }
    $ref=$version ? hash('sha256',$version."\n".$offer) : null;
    return compact('offer','answer','source','receiver','version','refresh','ref');
}

function vp3_camera_signal_view_v1(array $slot,bool $holder): array
{
    $peer=vp3_camera_exchange_v1($slot);
    $sdp=$peer[$holder?'answer':'offer'];
    $view=$sdp===null ? [] : [($holder?'answer_sdp':'offer_sdp')=>$sdp];
    if ($peer['ref']!==null) {
        $view['offer_id']=$peer['ref'];
        $view['recoverable']=$peer['receiver']!=='-';
        if ($holder && $peer['refresh']) $view['refresh_requested']=true;
        if (!$holder && $peer['version']>1 && $peer['answer']===null) $view['awaiting_answer']=true;
    }
    return $view;
}

function vp3_camera_page_key_v1(array $input,string $key):string
{
    if (!array_key_exists($key,$input)) return '-';
    return hash('sha256',vp3_phone_camera_id_v1($input[$key]));
}

/** Called after the device, scope, session and viewer leases pass under the account lock. */
function vp3_camera_exchange_update_v1(array $slot,string $action,array $input):array
{
    $peer=vp3_camera_exchange_v1($slot);
    $offer=$peer['offer'];
    $answer=$peer['answer'];
    $source=$peer['source'];
    $receiver=$peer['receiver'];
    $version=$peer['version'];
    $refresh=$peer['refresh'];
    $reject=static function():never { throw new RuntimeException('The private camera connection changed.',409); };
    if ($action==='offer') {
        $key=vp3_camera_page_key_v1($input,'source_key');
        $audio=($input['audio_enabled']??false)===true;
        if($audio&&$key==='-')$reject();
        $sdp=vp3_phone_camera_sdp_v1($input['sdp']??null,'sendonly',$audio);
        if ($offer===null) {
            if (array_key_exists('replace_offer',$input)) $reject();
            $source=$key;
            $version=$source==='-' ? 0 : 1;
        } else {
            if (!hash_equals($source,$key)) $reject();
            if (!hash_equals($offer,$sdp)) {
                if (!$version || $receiver==='-' || $answer===null || ($input['replace_offer']??null)!==$peer['ref']) $reject();
                ++$version;
                $answer=null;
                $refresh=false;
            }
        }
        $offer=$sdp;
    } elseif ($action==='answer') {
        // The viewer cannot add a microphone or send media back to the phone.
        $audio=$offer!==null&&preg_match('/^m=audio /m',$offer)===1;
        $sdp=vp3_phone_camera_sdp_v1($input['sdp']??null,'recvonly',$audio);
        if ($offer===null || ($answer!==null && !hash_equals($answer,$sdp))) $reject();
        if ($version) {
            $key=vp3_camera_page_key_v1($input,'receiver_key');
            if($audio&&$key==='-')$reject();
            if ($receiver!=='-' && !hash_equals($receiver,$key)) $reject();
            if ($key!=='-' || array_key_exists('offer_id',$input)) {
                if (($input['offer_id']??null)!==$peer['ref'] || $key==='-') $reject();
                if ($answer===null) $receiver=$key;
            }
        }
        $answer=$sdp;
    } elseif ($action==='refresh') {
        if (!$version || $answer===null || $receiver==='-' || ($input['refresh_offer']??null)!==$peer['ref']
            || !hash_equals($receiver,vp3_camera_page_key_v1($input,'receiver_key'))) $reject();
        $refresh=true;
    } else {
        throw new LogicException('Unknown camera negotiation step.');
    }
    if ($version) $offer="vp3-camera/1 $source $receiver $version ".(int)$refresh."\n".$offer;
    return ['offer_sdp'=>$offer,'answer_sdp'=>$answer];
}
