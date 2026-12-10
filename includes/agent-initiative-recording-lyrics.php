<?php
declare(strict_types=1);

/** Read only the lyrics attached to this exact, already visibility-checked owner recording. */
function vp3_initiative_recording_lyrics(array $track,int $owner):string
{
    if($owner<1||(int)($track['owner_user_id']??0)!==$owner||!is_string($track['lyrics']??null))return '';
    $text=preg_replace('/[\p{Cf}\p{Cc}\s]+/u',' ',strip_tags($track['lyrics']));
    return mb_substr(trim($text??''),0,600);
}
